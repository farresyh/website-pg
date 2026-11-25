<?php

namespace App\Services\Campaign;

use App\Models\CampaignMonthStatement;
use App\Models\PlatformSettings;
use App\Support\MalaysiaTime;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Str;

/**
 * ADR-118 V30 (Q13–Q15): a closed month's Sales Statement PDF, rendered from
 * the frozen row. One renderer for the campaign page's download and the
 * month-end pack (ADR-083 2026-11-25 addendum).
 */
final class CampaignStatementPdf
{
    /** @return array{filename: string, bytes: string} */
    public static function render(CampaignMonthStatement $statement): array
    {
        $statement->loadMissing('campaign');
        $settings = PlatformSettings::current();
        $replaced = CampaignMonthStatement::query()
            ->where('campaign_id', $statement->campaign_id)->whereDate('period_month', $statement->period_month)
            ->where('id', '<', $statement->id)->latest('id')->first();

        $pdf = Pdf::loadView('statements.campaign-month', [
            's' => $statement,
            'campaign' => $statement->campaign->name,
            'month' => $statement->period_month,
            'lines' => $statement->lines,
            'closed_at' => $statement->created_at->setTimezone(MalaysiaTime::TIMEZONE),
            'replaces' => $replaced?->created_at->setTimezone(MalaysiaTime::TIMEZONE),
            'voided' => $statement->voided_at !== null,
            'seller' => ['name' => $settings->company_legal_name, 'reg_no' => $settings->company_reg_no],
        ]);

        return [
            'filename' => sprintf('statement-%s-%s.pdf', Str::slug($statement->campaign->name), $statement->period_month->format('Y-m')),
            'bytes' => $pdf->output(),
        ];
    }
}
