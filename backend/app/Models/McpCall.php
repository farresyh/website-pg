<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

/** ADR-155 decision 13: one MCP tool call, kept 90 days. */
class McpCall extends Model
{
    use Prunable;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['arguments' => 'array', 'created_at' => 'datetime'];
    }

    public function prunable()
    {
        return static::query()->where('created_at', '<', now()->subDays(90));
    }
}
