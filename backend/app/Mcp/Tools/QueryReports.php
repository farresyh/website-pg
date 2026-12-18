<?php

namespace App\Mcp\Tools;

use App\Services\ReportAssistant\ReportAssistantService;
use App\Services\ReportAssistant\UnsafeSqlException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

/**
 * ADR-155 decision 11: one SELECT over the llm_report_* views, through the
 * Report Assistant's own guard and read-only credential.
 */
class QueryReports extends AdminTool
{
    public const ROW_LIMIT = 500;

    public function description(): string
    {
        return 'Run one read-only SQL SELECT over the PekanGame report views, for questions the other tools do not answer. '
            .'At most '.self::ROW_LIMIT.' rows and 10 seconds; aggregate in SQL. '
            ."The views:\n".ReportAssistantService::describeViews();
    }

    protected function answer(Request $request): array
    {
        $sql = (string) $request->validate(['sql' => ['required', 'string', 'max:4000']])['sql'];

        try {
            return app(ReportAssistantService::class)->runQuery($sql, self::ROW_LIMIT)['rows'];
        } catch (UnsafeSqlException $e) {
            throw new ToolRefusal($e->getMessage());
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return ['sql' => $schema->string()->description('One SELECT statement over the views above.')->required()];
    }
}
