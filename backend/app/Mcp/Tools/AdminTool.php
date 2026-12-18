<?php

namespace App\Mcp\Tools;

use App\Models\McpCall;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Throwable;

/**
 * ADR-155: every admin MCP tool. Read-only by contract (decision 8): a tool
 * only answers. Each call is logged with its arguments, row count and time
 * (decision 13); an error is logged and returned as a tool error, never a
 * stack trace.
 */
abstract class AdminTool extends Tool
{
    /** The answer, as plain data. A list counts as its rows. */
    abstract protected function answer(Request $request): array;

    /** Every admin tool tells the client it only reads (decision 8). */
    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
    }

    final public function handle(Request $request): Response
    {
        $started = hrtime(true);
        $rows = null;
        $error = null;

        try {
            $data = McpRedactor::clean($this->answer($request));
            $rows = array_is_list($data) ? count($data) : null;

            return Response::json($data);
        } catch (ToolRefusal|ValidationException $e) {
            $error = $e->getMessage();

            return Response::error($error);
        } catch (Throwable $e) {
            report($e);
            $error = class_basename($e);

            return Response::error('The tool failed. It has been logged.');
        } finally {
            McpCall::query()->create([
                'admin_user_id' => $request->user()?->getAuthIdentifier(),
                'client_id' => $request->user()?->token()?->client_id,
                'tool' => $this->name(),
                'arguments' => $request->all(),
                'row_count' => $rows,
                'error' => $error === null ? null : mb_substr($error, 0, 255),
                'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
                'created_at' => now(),
            ]);
        }
    }
}
