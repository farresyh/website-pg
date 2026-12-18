<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** ADR-155 decision 13: one MCP tool call, kept 90 days. */
class McpCall extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['arguments' => 'array', 'created_at' => 'datetime'];
    }
}
