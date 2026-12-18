<?php

namespace App\Mcp\Tools;

use App\Services\ReportAssistant\ReportAssistantService;
use App\Services\ReportAssistant\UnsafeSqlException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\QueryException;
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
            .'MySQL 8 SQL: LIKE (already case-insensitive), not ILIKE; DATE_FORMAT, not to_char; no :: casts. '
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
        } catch (QueryException $e) {
            // The driver's own message (syntax, unknown column, timeout) lets the
            // agent fix its query; never Laravel's, which names the host and user.
            // Values in it come only from the views the agent may already read.
            throw new ToolRefusal('The database refused the query: '.($e->errorInfo[2] ?? 'unknown error'));
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return ['sql' => $schema->string()->description('One SELECT statement over the views above.')->required()];
    }
}
