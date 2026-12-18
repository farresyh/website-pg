<?php

namespace App\Console\Commands;

use App\Models\McpCall;
use Illuminate\Console\Command;
use Laravel\Passport\Client;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;

/**
 * ADR-155 decision 17: client registration is open, so a client never
 * allowed is deleted after a day; expired or revoked tokens and refresh
 * tokens go; MCP calls past 90 days go.
 */
class PruneMcpOAuth extends Command
{
    protected $signature = 'app:prune-mcp-oauth';

    protected $description = 'Delete never-allowed MCP clients, dead OAuth tokens and old MCP call logs';

    public function handle(): int
    {
        $clients = Client::query()->where('created_at', '<', now()->subDay())
            ->whereNotIn('id', Token::query()->select('client_id'))->delete();
        $refresh = RefreshToken::query()->where(fn ($q) => $q->where('revoked', true)->orWhere('expires_at', '<', now()))->delete();
        $tokens = Token::query()->where(fn ($q) => $q->where('revoked', true)->orWhere('expires_at', '<', now()->subDays(30)))
            ->whereNotIn('id', RefreshToken::query()->select('access_token_id'))->delete();
        $calls = McpCall::query()->where('created_at', '<', now()->subDays(90))->delete();

        $this->info("Deleted {$clients} clients, {$tokens} tokens, {$refresh} refresh tokens, {$calls} calls.");

        return self::SUCCESS;
    }
}
