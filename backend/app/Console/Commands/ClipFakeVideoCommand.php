<?php

namespace App\Console\Commands;

use App\Models\AffiliateUser;
use App\Models\Clipper;
use App\Services\Auth\AccountOwnerType;
use App\Services\Clip\ClipperPlatformAccountService;
use App\Services\Clip\Platform\FakeClipPlatform;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Local development only (ADR-148 PR 4): connect a fake TikTok account to a clipper and
 * publish a fake video, so the submit flow and the review queue can be tried without TikTok.
 * Needs CLIP_TIKTOK_DRIVER=fake; refused in production.
 */
class ClipFakeVideoCommand extends Command
{
    protected $signature = 'clip:fake-video {email : the clipper login email} {--caption=#PekanGame clip} {--private}';

    protected $description = 'Local only: publish a fake TikTok video for a clipper and print its link';

    public function handle(ClipperPlatformAccountService $accounts): int
    {
        if (app()->isProduction() || config('clip.drivers.tiktok') !== 'fake') {
            $this->error('Only with CLIP_TIKTOK_DRIVER=fake outside production.');

            return self::FAILURE;
        }

        $login = AffiliateUser::query()->where('owner_type', AccountOwnerType::Clipper->value)->where('email', $this->argument('email'))->first();
        $clipper = $login === null ? null : Clipper::query()->find($login->owner_id);
        if ($clipper === null) {
            $this->error('No clipper with that email.');

            return self::FAILURE;
        }

        $account = $accounts->connect($clipper, 'tiktok', 'fake-open-id-'.$clipper->id, $clipper->display_name, null);
        $videoId = (string) ((CarbonImmutable::now()->getTimestamp() << 32) | random_int(1, 2_000_000_000));
        FakeClipPlatform::publish($account, $videoId, (string) $this->option('caption'), ! $this->option('private'));

        $this->line("https://www.tiktok.com/@fake/video/{$videoId}");

        return self::SUCCESS;
    }
}
