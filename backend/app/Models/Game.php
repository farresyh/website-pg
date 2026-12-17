<?php

namespace App\Models;

use App\Services\Region\Region;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Game extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'reseller_code',
        'category',
        'family',
        'region_label',
        'is_active',
        'sort_order',
        'image_url',
        'banner_url',
        'description',
        'important_notes',
        'delivery_mode',
        'delivery_subtext',
        'supplier_mappings',
        'validation_rules',
        'player_validator_profile_id',
        'player_validator_enabled',
        'member_pricing_enabled',
        'credential_max_days',
        'is_joki',
        'seo_title',
        'seo_description',
        'seo_og_image',
        'schema_brand',
        'schema_category',
        'no_index',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'credential_max_days' => 'integer',
        'is_joki' => 'boolean',
        'sort_order' => 'integer',
        'important_notes' => 'array',
        'supplier_mappings' => 'array',
        'validation_rules' => 'array',
        'player_validator_enabled' => 'boolean',
        'member_pricing_enabled' => 'boolean',
        'no_index' => 'boolean',
    ];

    public static function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);
        $slug = $base;
        $suffix = 2;

        while (self::query()->where('slug', $slug)->exists()) {
            $slug = "{$base}-{$suffix}";
            $suffix++;
        }

        return $slug;
    }

    public function packages(): HasMany
    {
        return $this->hasMany(Package::class);
    }

    public function playerRegionMappings(): HasMany
    {
        return $this->hasMany(PlayerRegionMapping::class);
    }

    public function playerValidatorProfile(): BelongsTo
    {
        return $this->belongsTo(PlayerValidatorProfile::class);
    }

    /**
     * ADR-097 decision 15 — single source of truth for this array-key
     * read, called identically at every SupplierOrderRequest/
     * SupplierStatusCheckRequest call site instead of each one
     * repeating the raw `validation_rules['customer_no_separator']`
     * literal (typo-drift risk across the 4 real call sites).
     * Digiflazz-specific; meaningless for any other supplier, but this
     * accessor doesn't know or care who the game's current supplier
     * is — the adapter that never reads it (Gamevion) just ignores it.
     */
    public function customerNoSeparatorOverride(): ?string
    {
        return $this->validation_rules['customer_no_separator'] ?? null;
    }

    /**
     * ADR-097 2026-10-05 addendum, decision 29 — `numeric` unless an
     * admin opted the game into `text` (e.g. a Riot ID).
     *
     * @return 'numeric'|'text'
     */
    public function playerIdFormat(): string
    {
        return ($this->validation_rules['player_id_format'] ?? null) === 'text' ? 'text' : 'numeric';
    }

    /**
     * ADR-097 decision 6/7 — the admin-curated Zone ID picklist. Empty
     * array normalizes to null (same "unset preserves free text"
     * behavior either way, one less shape for a caller to check).
     *
     * @return list<string>|null
     */
    public function zoneOptions(): ?array
    {
        $options = $this->validation_rules['zone_options'] ?? null;

        return is_array($options) && $options !== [] ? $options : null;
    }

    /**
     * ADR-109 decision 1 — `delivery_subtext` stays nullable at the DB
     * layer, but every reader (CatalogController, admin edit form)
     * sees the same default text ProductHeaderCard hardcoded before
     * this column existed, so no admin action is required for any
     * existing game to keep behaving exactly as it does today.
     */
    /**
     * ADR-125 decision 6: a login game's per-game form,
     * `[{key, label, type, options?, required, secret, is_identifier}]`,
     * written only by GameCredentialSchemaController (GameFulfilmentRule).
     * Empty for a UID game.
     *
     * @return list<array<string, mixed>>
     */
    public function credentialFields(): array
    {
        $fields = $this->validation_rules['credential_fields'] ?? null;

        return is_array($fields) ? array_values($fields) : [];
    }

    /**
     * ADR-140 decision 8: the games the sitemap lists and the SEO admin counts —
     * what the primary brand's catalog lists (active, not hidden there, which also
     * leaves out every joki game: `AffiliateGame::hiddenGameIdsFor`), minus `noindex`.
     * The storefront's `indexableGames()` drops `noindex` from that same listing.
     */
    public function scopeTracked(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->whereNotIn('id', AffiliateGame::hiddenGameIdsFor(Affiliate::primary()->id, Region::MY))
            ->where('no_index', false);
    }

    /**
     * ADR-140 2026-12-17 addendum: the game's content, one row per locale.
     *
     * @return HasMany<GameContent, $this>
     */
    public function contents(): HasMany
    {
        return $this->hasMany(GameContent::class);
    }

    /** The content in one locale, from the loaded relation (eager-load `contents` for a list). */
    public function contentIn(string $locale): ?GameContent
    {
        return $this->contents->firstWhere('locale', $locale);
    }

    /** ADR-140 decision 6: derived, never stored; no row is `empty`. */
    public function contentStatus(string $locale): string
    {
        return $this->contentIn($locale)?->status() ?? 'empty';
    }

    /**
     * ADR-140 decision 7 and its 2026-12-17 addendum, decision 3: the one seam
     * that decides who sees a game's content. Only the primary brand, only the
     * region's locale, and only once that locale is published; anything else
     * gets null, so no surface (page, index summary, llms.txt, JSON-LD, sitemap
     * lastmod) can leak a draft, reach an affiliate, or show another language.
     * Plain arrays only, so it is safe in a cache.
     *
     * @return array{locale: string, summary: ?string, about: ?string, faq: list<array{question: string, answer: string}>, published_at: string}|null
     */
    public function publishedContentFor(Affiliate $brand, Region $region): ?array
    {
        $content = $brand->is_primary ? $this->contentIn($region->locale()) : null;

        if ($content?->published_at === null) {
            return null;
        }

        return [
            'locale' => $content->locale,
            'summary' => $content->summary,
            'about' => $content->about,
            'faq' => array_values($content->faq ?? []),
            'published_at' => $content->published_at->toISOString(),
        ];
    }

    /** ADR-126 decision 2: a joki game, sold only through `/joki`, never listed in a catalog. */
    public function scopeJoki(Builder $query): Builder
    {
        return $query->where('is_joki', true);
    }

    public function scopeNotJoki(Builder $query): Builder
    {
        return $query->where('is_joki', false);
    }

    /** ADR-125 decision 5: derived from the schema, never a second flag. */
    public function isLoginGame(): bool
    {
        return $this->credentialFields() !== [];
    }

    /**
     * The one non-secret field that fills `player_id` (decision 6).
     *
     * @return array<string, mixed>|null
     */
    public function identifierField(): ?array
    {
        foreach ($this->credentialFields() as $field) {
            if (! empty($field['is_identifier'])) {
                return $field;
            }
        }

        return null;
    }

    /**
     * ADR-125 decisions 7/35/37: the one gate for a member price on this
     * game. Read where the membership id is resolved (CheckoutController),
     * the public package price and the savings-badge sample. A row
     * inserted without the column (seeder) reads as on, the DB default.
     */
    public function memberPricingApplies(): bool
    {
        return $this->member_pricing_enabled ?? true;
    }

    /** ADR-140 2026-11-22 addendum (2): the default is the platform's delivery estimate, set in Settings → Platform. */
    public function effectiveDeliverySubtext(): string
    {
        return $this->delivery_subtext ?? self::defaultDeliverySubtext();
    }

    /** Static, so `once()` reads the setting once per request, not once per game instance. */
    private static function defaultDeliverySubtext(): string
    {
        return once(fn () => PlatformSettings::current()->delivery_estimate);
    }
}
