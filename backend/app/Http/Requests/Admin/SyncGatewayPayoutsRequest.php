<?php

namespace App\Http\Requests\Admin;

use App\Services\Accounting\GatewayPayoutSyncService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** ADR-022 2026-12-10 addendum, decision 5: Sync now, for one synced gateway. */
class SyncGatewayPayoutsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'gateway' => ['required', 'string', Rule::in(app(GatewayPayoutSyncService::class)->syncedGateways())],
        ];
    }
}
