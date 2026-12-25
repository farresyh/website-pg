<?php

namespace App\Mcp\Tools;

use App\Services\Region\Region;
use App\Services\Report\CampaignReport;
use App\Services\Report\ReportBreakdowns;
use App\Services\Report\ReportBridges;
use App\Services\Report\ReportScope;
use App\Services\Report\ReportService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('Sales, profit and order figures for a period, exactly as the admin Reports and Dashboard pages show them (ReportService). Pick one section. Money is integer MYR sen (divide by 100). Dates are Malaysia days; leave both out for all time.')]
class SalesReport extends AdminTool
{
    /** section => [report class, method, takes a scope] */
    private const SECTIONS = [
        'summary' => [ReportService::class, 'summary', true],
        'highlights' => [ReportService::class, 'highlights', true],
        'daily' => [ReportBreakdowns::class, 'dailyBreakdown', true],
        'games' => [ReportBreakdowns::class, 'gameBreakdown', true],
        'products' => [ReportBreakdowns::class, 'productBreakdown', true],
        'payment_methods' => [ReportBreakdowns::class, 'paymentMethodBreakdown', true],
        'channels' => [ReportBreakdowns::class, 'channelBreakdown', true],
        'affiliates' => [ReportBreakdowns::class, 'affiliateBreakdown', true],
        'resellers' => [ReportBreakdowns::class, 'resellerBreakdown', true],
        'delivery_by_game' => [ReportBreakdowns::class, 'deliveryByGame', true],
        'membership' => [ReportBreakdowns::class, 'membershipBreakdown', true],
        'order_status_funnel' => [ReportService::class, 'orderStatusFunnel', true],
        'failed_and_compensated' => [ReportService::class, 'failedAndCompensated', true],
        'busy_hours' => [ReportService::class, 'busyHours', true],
        'foreign_exchange' => [ReportService::class, 'foreignExchange', true],
        'campaigns' => [CampaignReport::class, 'campaignBreakdown', false],
        'accounting_bridge' => [ReportBridges::class, 'accountingBridge', false],
        'profit_bridge' => [ReportBridges::class, 'profitBridge', false],
    ];

    protected function answer(Request $request): array
    {
        $input = $request->validate([
            'section' => ['required', Rule::in(array_keys(self::SECTIONS))],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'region' => ['nullable', Rule::enum(Region::class)],
            'affiliate_id' => ['nullable', 'integer'],
        ]);
        [$from, $toExclusive] = app(ReportService::class)->dateRangeFromDates($input['from'] ?? null, $input['to'] ?? null);
        [$report, $method, $scoped] = self::SECTIONS[$input['section']];
        $scope = new ReportScope(
            affiliateId: isset($input['affiliate_id']) ? (int) $input['affiliate_id'] : null,
            region: isset($input['region']) ? Region::from($input['region']) : null,
        );

        $result = app($report)->{$method}(...($scoped ? [$from, $toExclusive, $scope] : [$from, $toExclusive]));

        return ['section' => $input['section'], 'from' => $input['from'] ?? null, 'to' => $input['to'] ?? null, 'data' => $result];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'section' => $schema->string()->enum(array_keys(self::SECTIONS))->required(),
            'from' => $schema->string()->description('First Malaysia day, YYYY-MM-DD.'),
            'to' => $schema->string()->description('Last Malaysia day, YYYY-MM-DD (inclusive).'),
            'region' => $schema->string()->enum(array_map(fn (Region $r) => $r->value, Region::cases()))->description('Only this storefront region.'),
            'affiliate_id' => $schema->integer()->description('Only this affiliate brand.'),
        ];
    }
}
