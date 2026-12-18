<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateMcpSettingsRequest;
use App\Models\McpCall;
use App\Models\PlatformSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Client;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;

/**
 * ADR-155 decisions 13 and 14, in Admin → Settings: the MCP switch, the
 * agents that were allowed (with their last call), and Revoke.
 */
class McpSettingsController extends Controller
{
    public function show(): JsonResponse
    {
        $allowed = Token::query()->selectRaw('client_id, user_id, MIN(created_at) AS allowed_at, MAX(expires_at) AS expires_at')
            ->where('revoked', false)->groupBy('client_id', 'user_id')->get();
        $clients = Client::query()->whereIn('id', $allowed->pluck('client_id'))->get()->keyBy('id');
        $lastCalls = McpCall::query()->selectRaw('client_id, MAX(created_at) AS last_call_at, COUNT(*) AS calls')
            ->whereIn('client_id', $allowed->pluck('client_id'))->groupBy('client_id')->get()->keyBy('client_id');

        return response()->json([
            'mcp_enabled' => (bool) PlatformSettings::current()->mcp_enabled,
            'agents' => $allowed->map(fn ($t) => [
                'client_id' => $t->client_id,
                'name' => $clients[$t->client_id]->name ?? 'Unknown client',
                'admin_user_id' => $t->user_id,
                'allowed_at' => $t->allowed_at,
                'last_call_at' => $lastCalls[$t->client_id]->last_call_at ?? null,
                'calls_90d' => (int) ($lastCalls[$t->client_id]->calls ?? 0),
            ])->filter(fn ($a) => isset($clients[$a['client_id']]))->values(),
        ]);
    }

    public function update(UpdateMcpSettingsRequest $request): JsonResponse
    {
        PlatformSettings::current()->update(['mcp_enabled' => $request->boolean('mcp_enabled')]);

        return $this->show();
    }

    /** Ends the agent at once: every token and refresh token, and the client itself. */
    public function revoke(string $clientId): JsonResponse
    {
        $client = Client::query()->findOrFail($clientId);

        DB::transaction(function () use ($client) {
            $tokens = Token::query()->where('client_id', $client->getKey());
            RefreshToken::query()->whereIn('access_token_id', (clone $tokens)->pluck('id'))->update(['revoked' => true]);
            $tokens->update(['revoked' => true]);
            $client->delete();
        });

        return $this->show();
    }
}
