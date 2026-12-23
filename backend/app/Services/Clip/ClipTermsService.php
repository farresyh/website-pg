<?php

namespace App\Services\Clip;

use App\Models\AdminUser;
use App\Models\Campaign;
use App\Models\CampaignClipKolOk;
use App\Models\CampaignClipTerms;
use App\Models\Clip;
use App\Models\LedgerEntry;
use App\Services\Accounting\AccountingFileStore;
use App\Services\Clip\Platform\ClipPlatformRegistry;
use App\Services\Ledger\LedgerOwnerType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * ADR-148 PR 3: the one writer of a campaign's clip terms and its KOL OK files.
 *
 * Lock order: campaign row, then the terms row. Clip credits (PR 5) lock only the terms row
 * (S10), so this order never inverts against them.
 */
final class ClipTermsService
{
    public const PLATFORMS = ['tiktok', 'youtube'];

    /** Decision 5: the rate a campaign may set, per 1,000 verified views. */
    public const MIN_RATE_SEN = 100;

    public const MAX_RATE_SEN = 500;

    /** Decisions 4, 5 and 24, 2026-12-24 addendum M5: what a new campaign's form starts from. */
    public const DEFAULTS = ['budget_sen' => 100_000, 'rate_per_1k_sen' => 100, 'min_views' => 5_000, 'max_per_clip_sen' => 10_000, 'hashtags' => ['#PekanGame'], 'platforms' => self::PLATFORMS];

    /**
     * DEFAULTS with only the platforms that take clips now (TikTok first, Y1): a campaign that
     * lists an unconnected one invites clips every submit then refuses.
     *
     * @return array<string, mixed>
     */
    public function formDefaults(): array
    {
        $open = array_values(array_filter(self::PLATFORMS, fn (string $p) => app(ClipPlatformRegistry::class)->for($p) !== null));

        return [...self::DEFAULTS, 'platforms' => $open ?: ['tiktok']];
    }

    /**
     * Create or replace the terms. Opening needs the KOL's OK on file (decision 27), a budget
     * above what is already used, and a campaign that has not ended (B5). Closing always works.
     *
     * @param  array<string, mixed>  $data  validated by UpdateClipTermsRequest
     */
    public function save(Campaign $campaign, array $data, AdminUser $by): CampaignClipTerms
    {
        return DB::transaction(function () use ($campaign, $data, $by) {
            $campaign = Campaign::query()->lockForUpdate()->findOrFail($campaign->id);
            $terms = CampaignClipTerms::query()->where('campaign_id', $campaign->id)->lockForUpdate()->first()
                ?? (new CampaignClipTerms)->forceFill(['campaign_id' => $campaign->id, 'created_by' => $by->id]);

            $used = $terms->exists ? $this->usedSen($terms) : 0;
            if ($data['budget_sen'] < $used) {
                $this->reject('budget_sen', sprintf('The budget cannot go below RM%s, already credited to clippers.', number_format($used / 100, 2)));
            }

            // M2: a cap below what the minimum views are worth would never pay the rate shown.
            $atMinimum = intdiv($data['min_views'] * $data['rate_per_1k_sen'], 1000);
            if ($data['max_per_clip_sen'] > 0 && $data['max_per_clip_sen'] < $atMinimum) {
                $this->reject('max_per_clip_sen', sprintf('The most a clip can earn cannot be below RM%s, what the minimum views are worth.', number_format($atMinimum / 100, 2)));
            }

            if ($data['is_open']) {
                match (true) {
                    ! $campaign->clipKolOks()->exists() => $this->reject('is_open', "Upload the KOL's written OK before opening for clips."),
                    $campaign->hasEnded() => $this->reject('is_open', 'This campaign has ended. Un-end it first to open it for clips.'),
                    $data['budget_sen'] <= $used => $this->reject('is_open', 'Set a budget above what is already used to open for clips.'),
                    default => null,
                };
            }

            $terms->forceFill([
                'title' => $data['title'],
                'kol_name' => $data['kol_name'],
                'cover_image_url' => $data['cover_image_url'] ?? null,
                'brief' => $data['brief'],
                'must_include' => $data['must_include'] ?? null,
                'source_links' => array_values($data['source_links']),
                'hashtags' => array_values($data['hashtags']),
                'platforms' => array_values($data['platforms']),
                'budget_sen' => $data['budget_sen'],
                'rate_per_1k_sen' => $data['rate_per_1k_sen'],
                'min_views' => $data['min_views'],
                'max_per_clip_sen' => $data['max_per_clip_sen'],
                'is_open' => $data['is_open'],
                // Decision 30: clips must be posted after the first opening; a later close and reopen keeps it.
                'opened_at' => $terms->opened_at ?? ($data['is_open'] ? now() : null),
                'updated_by' => $by->id,
            ])->save();

            return $terms;
        });
    }

    /** Decision 27, S22: a new OK file; the old ones stay. Stored before the row, removed if the row fails (T17). */
    public function addKolOk(Campaign $campaign, UploadedFile $file, string $okOn, AdminUser $by): CampaignClipKolOk
    {
        return AccountingFileStore::storeThen($file, config('filesystems.accounting_disk'), 'clips/kol-ok', $okOn,
            function (?string $path) use ($campaign, $file, $okOn, $by) {
                $ok = (new CampaignClipKolOk)->forceFill([
                    'campaign_id' => $campaign->id,
                    'path' => $path,
                    'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'ok_on' => $okOn,
                    'uploaded_by' => $by->id,
                ]);
                $ok->save();

                return $ok;
            });
    }

    public function downloadKolOk(CampaignClipKolOk $ok): StreamedResponse
    {
        $extension = pathinfo($ok->path, PATHINFO_EXTENSION);

        return Storage::disk(config('filesystems.accounting_disk'))->download($ok->path, "campaign-{$ok->campaign_id}-kol-ok-{$ok->id}.{$extension}");
    }

    /** Whether a clipper can submit to this campaign now; the campaign's end is read live (B5). */
    public function acceptingClips(?CampaignClipTerms $terms, Campaign $campaign): bool
    {
        return $terms !== null && $terms->is_open && ! $campaign->hasEnded() && $terms->budget_sen > $this->usedSen($terms);
    }

    /**
     * Budget used = the campaign's clip credits net of reversals (T3), computed, never a counter,
     * so a reversal gives its budget back. Money paths read it after locking the terms row (T2).
     */
    public function usedSen(CampaignClipTerms $terms): int
    {
        return (int) LedgerEntry::query()
            ->where('owner_type', LedgerOwnerType::Clipper->value)
            ->where('reference_type', 'clip')
            ->whereIn('reference_id', Clip::query()->select('id')->where('campaign_id', $terms->campaign_id))
            ->sum('amount');
    }

    private function reject(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
