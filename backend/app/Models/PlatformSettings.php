<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * ADR-028 decision 4: platform-wide ops config, one singleton row.
 * `current()` is a `firstOrCreate` safety net for any environment that
 * skipped seeding. `membership_enabled` here is the global master
 * kill-switch (ADR-061 decision 4) — the per-brand toggle lives on
 * `affiliates.membership_enabled`; both must be true for Membership to
 * be live on a storefront (`Affiliate::membershipEnabledEffective()`).
 */
class PlatformSettings extends Model
{
    /** ADR-124 decision 8: the consent a credential order snapshots, until an admin edits it. */
    public const DEFAULT_CREDENTIAL_CONSENT_TEXT = 'I allow this store to use my game login only to complete this order. It is deleted once the order is finished, and I will change my password afterwards.';

    /** ADR-140 2026-11-22 addendum (2): what a game without its own delivery text shows, and the storefront's delivery promise. */
    public const DEFAULT_DELIVERY_ESTIMATE = 'Average delivery: 1–5 minutes';

    protected $table = 'platform_settings';

    protected $fillable = [
        'currency',
        'vip_spend_threshold_sen',
        'maintenance_mode',
        'maintenance_message',
        'membership_enabled',
        'membership_reward_game_id',
        'whatsapp_notifications_enabled',
        'payment_receipt_email_enabled',
        'email_plunk_enabled',
        'credential_close_grace_hours',
        'credential_unpaid_hours',
        'credential_max_days',
        'credential_reveal_limit_per_hour',
        'credential_consent_text',
        'topup_max_sen',
        'balance_cap_default_sen',
        'bot_topup_payment_method_id',
        'bot_command_max_age_minutes',
        'company_legal_name',
        'company_reg_no',
        'company_address',
        'partner_applications_open',
        'clipper_signups_open',
        'clip_youtube_open',
        'clip_review_first_n',
        'clip_review_sample_percent',
        'clip_review_earnings_sen',
        'clip_spike_hold_sen',
        'clip_spike_like_pass_bp',
        'clip_payout_min_my_sen',
        'clip_payout_min_foreign_sen',
        'clip_tt_fee_sen',
        'clip_payout_envelope_id',
        // ADR-153 decisions 3-4: where a marketing voucher is charged, and its default expiry.
        'marketing_voucher_envelope_id',
        'marketing_voucher_expiry_months',
        'first_financial_year_end',
        'mcp_enabled',
        'campaign_min_margin_percent',
        'campaign_qualified_min_sen',
        'campaign_target_cac_sen',
        'campaign_trial_months',
        'reseller_dormancy_enabled',
        'reseller_dormancy_enabled_at',
        'reseller_dormancy_days',
        'reseller_dormancy_warning_days',
        'portal_ordering_open',
        'delivery_estimate',
        'support_hours',
        'opt_in_checkout_on_order_message',
        'membership_whatsapp_reminders_enabled',
        'recent_purchases_ticker_enabled',
        'night_market_enabled',
        'night_market_min_cut_permille',
        'night_market_max_cut_permille',
        'night_market_combo_max_cut_permille',
        'night_market_min_profit_bps',
        'night_market_min_saving_sen',
        'night_market_alert_saving_sen',
        'buyer_promo_enabled',
        'buyer_promo_whatsapp_enabled',
        'buyer_promo_min_saving_sen',
        // ADR-039 2026-12-20 addendum: where every ops alert goes; null = every active admin.
        'ops_alert_emails',
    ];

    protected $casts = [
        'vip_spend_threshold_sen' => 'integer',
        'maintenance_mode' => 'boolean',
        'membership_enabled' => 'boolean',
        'membership_reward_game_id' => 'integer',
        'whatsapp_notifications_enabled' => 'boolean',
        'payment_receipt_email_enabled' => 'boolean',
        'email_plunk_enabled' => 'boolean',
        'ops_alert_emails' => 'array',
        'buyer_promo_enabled' => 'boolean',
        'mcp_enabled' => 'boolean',
        'buyer_promo_whatsapp_enabled' => 'boolean',
        'buyer_promo_min_saving_sen' => 'integer',
        'credential_close_grace_hours' => 'integer',
        'credential_unpaid_hours' => 'integer',
        'credential_max_days' => 'integer',
        'credential_reveal_limit_per_hour' => 'integer',
        'topup_max_sen' => 'integer',
        'balance_cap_default_sen' => 'integer',
        'bot_topup_payment_method_id' => 'integer',
        'bot_command_max_age_minutes' => 'integer',
        'partner_applications_open' => 'boolean',
        'clipper_signups_open' => 'boolean',
        'clipper_launched_at' => 'datetime',
        'clip_youtube_open' => 'boolean',
        'clip_review_first_n' => 'integer',
        'clip_review_sample_percent' => 'integer',
        'clip_review_earnings_sen' => 'integer',
        'clip_spike_hold_sen' => 'integer',
        'clip_spike_like_pass_bp' => 'integer',
        'clip_payout_min_my_sen' => 'integer',
        'clip_payout_min_foreign_sen' => 'integer',
        'clip_tt_fee_sen' => 'integer',
        'clip_payout_envelope_id' => 'integer',
        'marketing_voucher_envelope_id' => 'integer',
        'marketing_voucher_expiry_months' => 'integer',
        'first_financial_year_end' => 'date:Y-m-d',
        'campaign_min_margin_percent' => 'decimal:2',
        'campaign_qualified_min_sen' => 'integer',
        'campaign_target_cac_sen' => 'integer',
        'campaign_trial_months' => 'integer',
        'reseller_dormancy_enabled' => 'boolean',
        'opt_in_checkout_on_order_message' => 'boolean',
        'membership_whatsapp_reminders_enabled' => 'boolean',
        'recent_purchases_ticker_enabled' => 'boolean',
        'night_market_enabled' => 'boolean',
        'night_market_min_cut_permille' => 'integer',
        'night_market_max_cut_permille' => 'integer',
        'night_market_combo_max_cut_permille' => 'integer',
        'night_market_min_profit_bps' => 'integer',
        'night_market_min_saving_sen' => 'integer',
        'night_market_alert_saving_sen' => 'integer',
        'reseller_dormancy_enabled_at' => 'datetime',
        'reseller_dormancy_days' => 'integer',
        'reseller_dormancy_warning_days' => 'integer',
        'portal_ordering_open' => 'boolean',
    ];

    /**
     * The issuing company on every PDF document (ADR-152 decision 9).
     *
     * @return array{name: ?string, reg_no: ?string, address: ?string}
     */
    public function sellerBlock(): array
    {
        return ['name' => $this->company_legal_name, 'reg_no' => $this->company_reg_no, 'address' => $this->company_address];
    }

    /**
     * ADR-148 SEO/GEO addendum G3: the first opening of PekanClip sign-ups is its launch, set
     * here so every writer of the switch records it, and never cleared (not fillable).
     */
    protected static function booted(): void
    {
        static::saving(function (self $settings) {
            if ($settings->clipper_signups_open && $settings->clipper_launched_at === null) {
                $settings->clipper_launched_at = now();
            }
        });
    }

    public function pekanClipLaunched(): bool
    {
        return $this->clipper_launched_at !== null;
    }

    public static function current(): self
    {
        // Every default is given explicitly, not left to the column's
        // DB DEFAULT — Eloquent never re-fetches a server-applied default
        // after INSERT, so a freshly-created row would read back null in
        // memory (ADR-049's VIP threshold needs an int, not null; ADR-027's
        // membership_enabled needs a real false, not null, per its own
        // 2026-08-29 addendum decision 20).
        return static::query()->firstOrCreate([], [
            'currency' => 'MYR',
            'vip_spend_threshold_sen' => 500000,
            'membership_enabled' => false,
            'whatsapp_notifications_enabled' => false,
            'payment_receipt_email_enabled' => false,
            // ADR-027 2026-12-19 addendum, decision 4.
            'email_plunk_enabled' => true,
            // ADR-055 2026-12-08 addendum (item 150).
            'buyer_promo_enabled' => true,
            'buyer_promo_whatsapp_enabled' => true,
            'buyer_promo_min_saving_sen' => 200,
            'credential_close_grace_hours' => 24,
            'credential_unpaid_hours' => 24,
            'credential_max_days' => 14,
            'credential_reveal_limit_per_hour' => 20,
            'credential_consent_text' => self::DEFAULT_CREDENTIAL_CONSENT_TEXT,
            'topup_max_sen' => 1_000_000,
            'marketing_voucher_expiry_months' => 3,
            // ADR-083 2026-12-09 addendum, decision 25: 31 December 2026 until the company secretary confirms.
            'first_financial_year_end' => '2026-12-31',
            'mcp_enabled' => false,
            'balance_cap_default_sen' => 10_000_000,
            'partner_applications_open' => false,
            // ADR-148 S6: PekanClip sign-ups stay closed until the founder opens them.
            'clipper_signups_open' => false,
            // Y10: YouTube stays with test clippers until its two reviews pass.
            'clip_youtube_open' => false,
            // ADR-148 decision 30 (a), (d): a clipper's first clips, then a sample, go to review.
            'clip_review_first_n' => 3,
            'clip_review_sample_percent' => 10,
            // Decision 30 (b) and consent addendum C5.
            'clip_review_earnings_sen' => 1000,
            'clip_spike_hold_sen' => 2000,
            // C6 (TikTok's 2026-12-06 grant): a spike at 3% likes per view or more is not held.
            'clip_spike_like_pass_bp' => 300,
            'clip_payout_min_my_sen' => 2000,
            'clip_payout_min_foreign_sen' => 10000,
            'clip_tt_fee_sen' => 1468,
            'campaign_min_margin_percent' => 2.00,
            'campaign_qualified_min_sen' => 1000,
            // ADR-075 2026-11-14 addendum: read back as null it would be a
            // 0-minute limit, and every bot money command would be stale.
            'bot_command_max_age_minutes' => 3,
            // ADR-142 decision 25: off until the founder turns it on.
            'reseller_dormancy_enabled' => false,
            'reseller_dormancy_days' => 7,
            'reseller_dormancy_warning_days' => 3,
            // ADR-159 decision 17: portal ordering opens for one reseller first, then here for all.
            'portal_ordering_open' => false,
            'delivery_estimate' => self::DEFAULT_DELIVERY_ESTIMATE,
            // ADR-116 second 2026-11-26 addendum, decision 6: on by default.
            'opt_in_checkout_on_order_message' => true,
            // ADR-068 2026-11-29 addendum, decision 20: off until the founder turns it on.
            'membership_whatsapp_reminders_enabled' => false,
            // ADR-141 decision 34 (2026-11-27 addendum): the ticker is on until the founder turns it off.
            'recent_purchases_ticker_enabled' => true,
            // ADR-141 decisions 13 and 18: off until the founder opens it; the grilled defaults.
            'night_market_enabled' => false,
            'night_market_min_cut_permille' => 600,
            'night_market_max_cut_permille' => 900,
            'night_market_combo_max_cut_permille' => 800,
            'night_market_min_profit_bps' => 150,
            'night_market_min_saving_sen' => 50,
            'night_market_alert_saving_sen' => 10_000,
        ]);
    }
}
