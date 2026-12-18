<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** ADR-155 decision 14: the MCP switch. */
class UpdateMcpSettingsRequest extends FormRequest
{
    public function rules(): array
    {
        return ['mcp_enabled' => ['required', 'boolean']];
    }
}
