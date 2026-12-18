<?php

namespace App\Mcp\Tools;

use App\Services\Ops\HealthChecks;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('PekanGame backend health right now: database, queue workers (Horizon), the scheduler and the PHP code cache, as /api/health reports them.')]
class SystemHealth extends AdminTool
{
    protected function answer(Request $request): array
    {
        return app(HealthChecks::class)->run();
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
