<?php

namespace App\Mcp\Tools;

use App\Services\Region\Region;
use App\Services\Report\ReportScope;
use App\Services\Report\ReportService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('Sales, profit and order figures for a period, exactly as the admin Reports and Dashboard pages show them (ReportService). Pick one section. Money is integer MYR sen (divide by 100). Dates are Malaysia days; leave both out for all time.')]
class SalesReport extends AdminTool
{
    /** section => [ReportService method, takes a scope] */
    private const SECTIONS = [
        'summary' => ['summary', true],
        'highlights' => ['highlights', true],
        'daily' => ['dailyBreakdown', true],
        'games' => ['gameBreakdown', true],
        'products' => ['productBreakdown', true],
        'payment_methods' => ['paymentMethodBreakdown', true],
        'channels' => ['channelBreakdown', true],
        'affiliates' => ['affiliateBreakdown', true],
        'resellers' => ['resellerBreakdown', true],
        'delivery_by_game' => ['deliveryByGame', true],
        'membership' => ['membershipBreakdown', true],
        'order_status_funnel' => ['orderStatusFunnel', true],
        'failed_and_compensated' => ['failedAndCompensated', true],
        'busy_hours' => ['busyHours', true],
        'foreign_exchange' => ['foreignExchange', true],
        'campaigns' => ['campaignBreakdown', false],
        'accounting_bridge' => ['accountingBridge', false],
        'profit_bridge' => ['profitBridge', false],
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
        $reports = app(ReportService::class);
        [$from, $toExclusive] = $reports->dateRangeFromDates($input['from'] ?? null, $input['to'] ?? null);
        [$method, $scoped] = self::SECTIONS[$input['section']];
        $scope = new ReportScope(
            affiliateId: isset($input['affiliate_id']) ? (int) $input['affiliate_id'] : null,
            region: isset($input['region']) ? Region::from($input['region']) : null,
        );

        $result = $scoped ? $reports->{$method}($from, $toExclusive, $scope) : $reports->{$method}($from, $toExclusive);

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
