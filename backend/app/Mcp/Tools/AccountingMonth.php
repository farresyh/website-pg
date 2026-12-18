<?php

namespace App\Mcp\Tools;

use App\Services\Accounting\AccountingOverviewService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('The admin Accounting Overview for one month, as the panel shows it (AccountingOverviewService): revenue, costs, profit, cash and whether the month is closed. Money is integer MYR sen.')]
class AccountingMonth extends AdminTool
{
    protected function answer(Request $request): array
    {
        $input = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        return app(AccountingOverviewService::class)->forMonth((int) $input['year'], (int) $input['month']);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['year' => $schema->integer()->required(), 'month' => $schema->integer()->description('1–12')->required()];
    }
}
