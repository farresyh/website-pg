<?php

namespace App\Services\CsAssistant;

use App\Models\CsKnowledgeEntry;
use App\Models\Supplier;
use App\Rules\SharedBrandText;
use App\Support\BrandIdentity;

/**
 * ADR-136 decisions 4 and 25, and the 2026-11-30 addendum (1): the one check
 * on text the assistant may say. A model reply is checked before it may be
 * sent; a knowledge entry is checked when it is saved and again whenever the
 * prompt is built, so a rule added later applies to every existing entry.
 * A hit on a reply means it is not sent and the chat goes to staff; a hit on
 * an entry leaves it out of the prompt and flags it on the CS knowledge page.
 */
final class CsTextCheck
{
    /** Words that reveal cost structure; matched as whole words, any case. */
    private const DENY = ['kos', 'modal', 'margin', 'untung', 'keuntungan', 'markup', 'supplier', 'pembekal', 'harga borong', 'borong', 'profit', 'cost', 'wholesale', 'digiflazz', 'gamevion'];

    /**
     * A reply for one brand. A null host means the brand is unknown, so no
     * storefront link is allowed, except one the approved knowledge spells out:
     * that exact page or email address was checked with its entry.
     *
     * @param  string  $knowledge  the approved knowledge the reply was written from
     * @return list<string> what the text broke; empty when it is safe
     */
    public function reply(string $text, ?string $brandHost, string $knowledge = ''): array
    {
        $text = self::withoutApprovedAddresses($text, $knowledge);
        $found = [];
        $lower = mb_strtolower($text);

        foreach ([...self::DENY, ...$this->supplierNames()] as $word) {
            if ($word !== '' && preg_match('/(?<![\p{L}\p{N}])'.preg_quote($word, '/').'(?![\p{L}\p{N}])/u', $lower)) {
                $found[] = "word: {$word}";
            }
        }

        if (preg_match('/\d+(?:[.,]\d+)?\s?%/', $text)) {
            $found[] = 'percentage';
        }

        // A link: a scheme, or a host ending in a common top-level domain ("akaun.Semak" is not one).
        preg_match_all('~(?:https?://([^\s/()<>,;!?"\']+))|\b((?:[a-z0-9-]+\.)+(?:com|my|net|org|space|store|shop|io|co|gg|app|xyz|id|sg|me|link|ly))\b~i', $text, $m);
        $allowed = $this->allowedHosts($brandHost);
        foreach (array_unique(array_filter([...$m[1], ...$m[2]])) as $host) {
            $host = self::bareHost((string) $host);
            if (! in_array($host, $allowed, true)) {
                $found[] = "link: {$host}";
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * A knowledge entry: its answer is checked as a reply for its own brand.
     * An entry for every brand may carry no storefront link and may not name
     * the primary brand, in its answer or its questions.
     *
     * @param  list<string>  $questions
     * @return list<string>
     */
    public function entry(string $answer, array $questions, ?int $affiliateId): array
    {
        $found = $this->reply($answer, $affiliateId === null ? null : BrandIdentity::of($affiliateId)->host());

        if ($affiliateId === null && collect([$answer, ...$questions])->contains(fn (string $t) => SharedBrandText::names($t))) {
            $found[] = 'names the primary brand';
        }

        return $found;
    }

    /** @return list<string> */
    public function entryProblems(CsKnowledgeEntry $entry): array
    {
        return $this->entry($entry->answer, $entry->questions, $entry->affiliate_id);
    }

    /**
     * The brand's own storefront (when known), the reseller application
     * (ADR-133) and the Reseller API docs (ADR-084).
     *
     * @return list<string>
     */
    private function allowedHosts(?string $brandHost): array
    {
        return array_values(array_map(self::bareHost(...), array_filter([
            $brandHost,
            (string) parse_url((string) config('services.onboarding.url'), PHP_URL_HOST),
            (string) parse_url((string) config('services.docs_site.url'), PHP_URL_HOST),
        ])));
    }

    private static function withoutApprovedAddresses(string $text, string $knowledge): string
    {
        preg_match_all('~https?://[^\s()<>"\']+[^\s()<>"\'.,;:!?]|[\w.+-]+@[\w-]+(?:\.[\w-]+)+~u', $knowledge, $m);

        foreach (array_unique($m[0]) as $address) {
            $bare = preg_replace('~^https?://~', '', $address);
            $text = (string) preg_replace('~(?<![\w.@-])(?:https?://)?'.preg_quote($bare, '~').'(?![\w/@-])~iu', '', $text);
        }

        return $text;
    }

    private static function bareHost(string $host): string
    {
        return mb_strtolower((string) preg_replace(['/^www\./i', '/:\d+$/', '/\.+$/'], '', $host));
    }

    /** @return list<string> */
    private function supplierNames(): array
    {
        return Supplier::query()->get(['name', 'slug'])
            ->flatMap(fn (Supplier $s) => [mb_strtolower((string) $s->name), mb_strtolower((string) $s->slug)])
            ->filter(fn (string $n) => mb_strlen($n) >= 3)
            ->unique()->values()->all();
    }
}
