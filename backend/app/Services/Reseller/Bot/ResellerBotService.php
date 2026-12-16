<?php

namespace App\Services\Reseller\Bot;

use App\Models\Game;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\PlatformSettings;
use App\Models\PlayerRegionMapping;
use App\Models\PlayerValidation;
use App\Models\Reseller;
use App\Models\ResellerBotCommandLog;
use App\Models\ResellerBotOrderNotification;
use App\Models\ResellerBotWalletTopup;
use App\Services\Checkout\CheckoutInputValidator;
use App\Services\Ledger\InsufficientBalanceException;
use App\Services\Notification\WhatsAppOutbox;
use App\Services\Order\PlacedVia;
use App\Services\Payment\PaymentSurface;
use App\Services\PlayerValidation\PlayerValidatorRegistry;
use App\Services\PlayerValidation\ProviderUnavailableException;
use App\Services\PlayerValidation\UnsupportedPlayerValidatorException;
use App\Services\PlayerValidation\ZoneCheck;
use App\Services\Pricing\OrderPricingResolver;
use App\Services\Region\Region;
use App\Services\Reseller\InvalidWalletTopupAmountException;
use App\Services\Reseller\NoResellerTierAssignedException;
use App\Services\Reseller\PendingWalletTopupAlreadyExistsException;
use App\Services\Reseller\PriceAboveMaxException;
use App\Services\Reseller\ResellerAccountStatus;
use App\Services\Reseller\ResellerCatalogService;
use App\Services\Reseller\ResellerInactiveException;
use App\Services\Reseller\ResellerOrderPlacementRequest;
use App\Services\Reseller\ResellerOrderPlacementService;
use App\Services\Reseller\ResellerWalletService;
use App\Services\Reseller\ResellerWalletTopupService;
use App\Services\Reseller\WalletBalanceCapExceededException;
use App\Services\Reseller\WalletTopupCancelOutcome;
use App\Services\Reseller\WalletTopupCheckoutFailedException;
use App\Services\Reseller\WalletTopupEndCause;
use App\Services\Reseller\WalletTopupOverMaximumException;
use App\Services\WhatsApp\WhatsAppGroupService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * ADR-075 / PR-F build addendum — the Reseller Bot channel's command
 * orchestrator. `OpenWaWebhookController` calls `handle()` for every
 * inbound group message; this is the one place that resolves the
 * reseller (via group mapping), enforces the per-reseller rate limit
 * (ADR-073 decision 9, restated by ADR-075 decision 5), and dispatches
 * to the same `ResellerCatalogService`/`ResellerOrderPlacementService`/
 * `ResellerWalletService` seams the Reseller API (PR-E) already calls —
 * this channel adds no new money/catalog logic of its own.
 *
 * ADR-076 adds `.trackorder`/`.checkid`/`.info` and the two-stage order
 * lifecycle (message 1 here at placement; message 2 is
 * `SendResellerBotOrderNotification`, a separate `OrderStatusUpdated`
 * listener — this class only creates the `ResellerBotOrderNotification`
 * row that listener needs). All reply copy lives in
 * `ResellerBotReplyFormatter`, not inline here.
 */
final class ResellerBotService
{
    public function __construct(
        private readonly WhatsAppGroupService $groups,
        private readonly ResellerBotCommandParser $parser,
        private readonly ResellerCatalogService $catalog,
        private readonly OrderPricingResolver $pricingResolver,
        private readonly ResellerOrderPlacementService $placement,
        private readonly ResellerWalletService $wallet,
        private readonly ResellerWalletTopupService $topups,
        private readonly PlayerValidatorRegistry $validators,
        private readonly WhatsAppOutbox $outbox,
        private readonly CheckoutInputValidator $checkoutInputValidator,
        private readonly ResellerAccountStatus $accountStatus,
    ) {}

    /** ADR-075 2026-11-14 addendum, decision 2: commands that move money or a payment. */
    private const MONEY_COMMANDS = [
        ResellerBotCommandType::Order,
        ResellerBotCommandType::TopupBaki,
        ResellerBotCommandType::BatalBaki,
    ];

    /**
     * `$sentAt` is the inbound message's own time (OpenWA `timestamp`, epoch
     * seconds), null when the payload carried none.
     */
    public function handle(string $whatsappGroupId, string $rawText, string $whatsappMessageId, ?int $sentAt = null): void
    {
        $reseller = $this->groups->resolveReseller($whatsappGroupId);

        if ($reseller === null) {
            // Item 36 (2026-09-26 audit, founder-revised scope): an
            // unlinked group stays fully silent, including a dot-prefixed
            // attempted command — a reply here would train an unlinked
            // group's members to expect bot chatter before an admin has
            // even linked it. Still captures/bumps the pending-link row
            // (the "send a test message" onboarding flow).
            $this->groups->capturePending($whatsappGroupId, $rawText);

            return;
        }

        $command = $this->parser->parse($rawText);

        // Item 36 (2026-09-26 audit): a linked group only interacts with
        // `.`-prefixed commands — ordinary chat ("ok tq", "haha") parses
        // as Unrecognized same as a typo'd command, but must stay silent
        // rather than spam the full command list back. A dot-prefixed
        // but malformed/unknown command (".xyz") still gets the helpful
        // reply below.
        if ($command->type === ResellerBotCommandType::Unrecognized && ! str_starts_with(trim($rawText), '.')) {
            return;
        }

        $isMoney = in_array($command->type, self::MONEY_COMMANDS, true);
        $reply = fn (string|array $text, ?int $orderId = null) => $this->reply($whatsappGroupId, $whatsappMessageId, $text, $isMoney, $orderId);

        // ADR-142 decision 17: a deactivated reseller gets one reply, the same for every
        // command (it replaced a list of three, which let `.topupbaki` through), except
        // `.batalbaki`: cancelling a top-up only reduces exposure (ADR-135 decision 8).
        if ($command->type !== ResellerBotCommandType::BatalBaki && ($denial = $this->accountStatus->denial($reseller)) !== null) {
            $this->logFailure($reseller, $whatsappGroupId, $command->raw, 'reseller_inactive');
            $reply($denial->messageMs);

            return;
        }

        // ADR-075 2026-11-14 addendum, decision 2: before the limiters and any
        // checker call, so a reconnect backlog costs nothing.
        if ($this->isStale($sentAt, $isMoney)) {
            $this->handleStale($reseller, $command, $whatsappGroupId, $whatsappMessageId, $sentAt, $isMoney, $reply);

            return;
        }

        if (! RateLimiter::attempt("reseller-bot:{$reseller->id}", 60, fn () => true, 60)) {
            $reply('Terlalu banyak permintaan. Sila cuba sebentar lagi.');

            return;
        }

        // ADR-076 decision 8 — a separate, stricter limit for `.checkid`
        // specifically: every other command here is a plain DB read,
        // this one can call an external provider (isan/UniPlay/RedxGame)
        // per invocation.
        if ($command->type === ResellerBotCommandType::CheckId
            && ! RateLimiter::attempt("reseller-bot-checkid:{$reseller->id}", 10, fn () => true, 60)) {
            $reply('Terlalu banyak permintaan semakan ID. Sila cuba sebentar lagi.');

            return;
        }

        // ADR-076 PR-H decision 4 — a stricter limit still for
        // `.topupbaki` (5/min): every successful call mints a real CHIP
        // payment reference, the most financially-sensitive command in
        // this set. A genuinely independent counter from the 60/min and
        // checkid 10/min keys (distinct namespace).
        if ($command->type === ResellerBotCommandType::TopupBaki
            && ! RateLimiter::attempt("reseller-bot-topupbaki:{$reseller->id}", 5, fn () => true, 60)) {
            $reply('Terlalu banyak permintaan tambah baki. Sila cuba sebentar lagi.');

            return;
        }

        // ADR-135 decision 8: each `.batalbaki` makes two CHIP calls (cancel, re-read).
        if ($command->type === ResellerBotCommandType::BatalBaki
            && ! RateLimiter::attempt("reseller-bot-batalbaki:{$reseller->id}", 5, fn () => true, 60)) {
            $reply('Terlalu banyak permintaan batal baki. Sila cuba sebentar lagi.');

            return;
        }

        if ($command->type === ResellerBotCommandType::Order) {
            [$text, $orderId] = $this->handleOrder($reseller, $command, $whatsappGroupId, $whatsappMessageId);
            $reply($text, $orderId);

            return;
        }

        $reply(match ($command->type) {
            ResellerBotCommandType::ListGames => $this->handleListGames(),
            ResellerBotCommandType::ListGamePackages => $this->handleListGamePackages($reseller, $command, $whatsappGroupId),
            ResellerBotCommandType::Balance => $this->handleBalance($reseller),
            ResellerBotCommandType::TrackOrder => $this->handleTrackOrder($reseller, $command, $whatsappGroupId),
            ResellerBotCommandType::CheckId => $this->handleCheckId($reseller, $command, $whatsappGroupId),
            ResellerBotCommandType::Info => ResellerBotReplyFormatter::commandList(),
            ResellerBotCommandType::TopupBaki => $this->handleTopupBaki($reseller, $command, $whatsappGroupId),
            ResellerBotCommandType::BatalBaki => $this->handleBatalBaki($reseller, $command, $whatsappGroupId),
            ResellerBotCommandType::Unrecognized => $this->handleUnrecognized($reseller, $command, $whatsappGroupId),
        });
    }

    /**
     * ADR-075 2026-11-14 addendum, decision 2. A money command with no time
     * is stale (fail safe); a read command with none is answered. A time in
     * the future (a phone clock running fast) is never stale.
     */
    private function isStale(?int $sentAt, bool $isMoney): bool
    {
        if ($sentAt === null) {
            return $isMoney;
        }

        $maxAgeSeconds = 60 * (int) PlatformSettings::current()->bot_command_max_age_minutes;

        return now()->getTimestamp() - $sentAt > $maxAgeSeconds;
    }

    /**
     * A read command is dropped silently. A money command is not run; an
     * `.order` that already placed its order (a redelivered webhook) gets
     * that order's real status instead, because the durable idempotency
     * key, not the clock, decides whether money moved.
     *
     * @param  callable(string|list<string>, ?int=): void  $reply
     */
    private function handleStale(Reseller $reseller, ResellerBotCommand $command, string $groupId, string $whatsappMessageId, ?int $sentAt, bool $isMoney, callable $reply): void
    {
        Log::warning('Reseller bot: stale command not run', [
            'reseller_id' => $reseller->id,
            'command' => $command->type->name,
            'sent_at' => $sentAt,
        ]);

        if (! $isMoney) {
            return;
        }

        if ($command->type === ResellerBotCommandType::Order) {
            $order = $this->placement->findByIdempotencyKey($reseller, self::orderIdempotencyKey($groupId, $whatsappMessageId));

            if ($order !== null) {
                $reply(ResellerBotReplyFormatter::trackOrder($order), $order->id);

                return;
            }
        }

        $this->logFailure($reseller, $groupId, $command->raw, 'stale_command');
        $reply(ResellerBotReplyFormatter::commandArrivedLate(strtok(trim($command->raw), ' ') ?: $command->raw, $sentAt));
    }

    /**
     * ADR-116 2026-11-14 addendum: every bot reply is an outbox row. Its key
     * names the inbound message it answers, so a redelivered webhook never
     * answers twice.
     *
     * @param  string|list<string>  $text
     */
    private function reply(string $groupId, string $whatsappMessageId, string|array $text, bool $isMoney, ?int $orderId = null): void
    {
        $event = $isMoney ? WhatsAppOutbox::EVENT_BOT_MONEY_REPLY : WhatsAppOutbox::EVENT_BOT_REPLY;
        $ref = substr(hash('sha256', $groupId."\n".$whatsappMessageId), 0, 32);

        foreach (array_values(is_array($text) ? $text : [$text]) as $part => $message) {
            $this->outbox->reply($event, "reply:{$ref}:{$part}", $groupId, $message, $orderId);
        }
    }

    /**
     * ADR-075 decision 5: a chat command carries no client key of its own,
     * and OpenWA can redeliver the same inbound message.
     */
    private static function orderIdempotencyKey(string $groupId, string $whatsappMessageId): string
    {
        return "wa:{$groupId}:{$whatsappMessageId}";
    }

    private function handleUnrecognized(Reseller $reseller, ResellerBotCommand $command, string $groupId): string
    {
        $this->logFailure($reseller, $groupId, $command->raw, 'unrecognized_command');

        return ResellerBotReplyFormatter::unrecognized();
    }

    private function handleListGames(): string
    {
        $games = Game::query()
            ->whereNotNull('reseller_code')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['name', 'reseller_code']);

        if ($games->isEmpty()) {
            return 'Tiada game tersedia buat masa ini.';
        }

        return ResellerBotReplyFormatter::listGames($games);
    }

    /** @return string|list<string> */
    private function handleListGamePackages(Reseller $reseller, ResellerBotCommand $command, string $groupId): string|array
    {
        $gameCode = (string) $command->gameCode;
        $game = Game::query()->where('reseller_code', $gameCode)->first();

        if ($game === null) {
            $this->logFailure($reseller, $groupId, $command->raw, 'unknown_game_code');

            return "Kod game '{$gameCode}' tidak dijumpai. Guna .listharga untuk senarai kod yang sah.";
        }

        $prefix = $gameCode.'-';
        // Already sorted ascending by denomination (ADR-076 decision 1,
        // `Package::cheapestActivePerGame()`) — no re-sort needed here.
        $items = $this->catalog->listAvailable()->filter(fn (array $row) => str_starts_with($row['code'], $prefix));

        if ($items->isEmpty()) {
            $this->logFailure($reseller, $groupId, $command->raw, 'no_packages_available');

            return "Tiada package tersedia untuk '{$gameCode}' buat masa ini.";
        }

        $tier = $reseller->tier;

        // Item 37 (2026-09-26 audit): `.order` already rejects a reseller
        // with no tier assigned via NoResellerTierAssignedException — this
        // handler had no equivalent guard, so a 0% markup silently applied
        // and `.list` showed the exact cost price as the "price".
        if ($tier === null) {
            $this->logFailure($reseller, $groupId, $command->raw, 'no_tier_assigned');

            return 'Senarai harga tidak dapat dipaparkan: akaun anda belum ditetapkan tier harga. Sila hubungi admin.';
        }

        // ADR-060 PR-4b: the same seam ResellerOrderPlacementService
        // charges through, so the listed price can never drift from the
        // debited price.
        $sellingPriceSen = fn ($package) => $this->pricingResolver->resolveResellerWallet(
            $package->cost_price,
            $package->standard_selling_price,
            (float) $tier->markup_percent,
        )->sellingPriceSen;

        return ResellerBotReplyFormatter::listPackages($game, $items, $sellingPriceSen);
    }

    /** @return array{0: string, 1: ?int} the reply and, once placed, the order it reports */
    private function handleOrder(Reseller $reseller, ResellerBotCommand $command, string $groupId, string $whatsappMessageId): array
    {
        $package = $this->catalog->resolveByCode((string) $command->productCode);

        if ($package === null) {
            $this->logFailure($reseller, $groupId, $command->raw, 'unknown_product_code');

            return ["Kod produk '{$command->productCode}' tidak dijumpai atau tidak tersedia.", null];
        }

        $game = Game::query()->find($package->game_id);

        if ($game !== null && $rejection = $this->rejectInput($reseller, $groupId, $command, $game, (string) $command->productCode, '.order')) {
            return [$rejection, null];
        }

        if ($game !== null && $game->player_validator_enabled && $game->player_validator_profile_id !== null) {
            $rejection = $this->validatePlayerForOrder($reseller, $command, $groupId, $game);
            if ($rejection !== null) {
                return [$rejection, null];
            }
        }

        // ADR-075 decision 5: idempotency key derived from
        // (whatsapp_message_id, group_id) — a chat command carries no
        // client-generated key of its own, and OpenWA's webhook can
        // redeliver the same inbound message.
        //
        // E7 hardening (2026-09-10 reseller-family audit, `docs/build-log.md`):
        // this formula's safety depends on `$whatsappMessageId` staying
        // identical across a redelivery of the *same* event — verified
        // against OpenWA's own published changelog (docs.open-wa.org,
        // checked 2026-09-12): webhook delivery is a documented
        // at-least-once contract, and "deliveries are now recorded
        // before they are attempted, and a bounded sweep replays
        // whatever is stranded under its stored idempotency key" — i.e.
        // a redelivery replays the same persisted payload, not a
        // regenerated one, so `data.id` is stable across it. No code
        // change follows from this — it confirms the existing formula
        // was already correct.
        $idempotencyKey = self::orderIdempotencyKey($groupId, $whatsappMessageId);

        try {
            $order = $this->placement->placeOrder($reseller, new ResellerOrderPlacementRequest(
                // ADR-147 decision 7: never debit more than `.list` shows now.
                maxPriceSen: $this->listedPriceSen($reseller, (string) $command->productCode),
                playerId: (string) $command->playerId,
                serverId: $command->serverId,
                costPriceSen: $package->cost_price,
                standardSellingPriceSen: $package->standard_selling_price,
                idempotencyKey: $idempotencyKey,
                placedVia: PlacedVia::ResellerBot,
                supplierProductRef: $package->supplier_package_ref,
                gameId: $package->game_id,
                packageId: $package->id,
                supplierId: $package->supplier_id,
            ))->order;
        } catch (ResellerInactiveException $e) {
            $this->logFailure($reseller, $groupId, $command->raw, 'reseller_inactive');

            return [$e->denial->messageMs, null];
        } catch (NoResellerTierAssignedException $e) {
            $this->logFailure($reseller, $groupId, $command->raw, 'order_rejected: '.$e->getMessage());

            return ['Order tidak dapat diproses: '.$e->getMessage(), null];
        } catch (InsufficientBalanceException) {
            $this->logFailure($reseller, $groupId, $command->raw, 'insufficient_balance');

            return ['Baki Pembelian tidak mencukupi.', null];
        } catch (PriceAboveMaxException $e) {
            $this->logFailure($reseller, $groupId, $command->raw, 'price_changed');

            return ['Harga baru berubah kepada RM'.ResellerBotReplyFormatter::formatSen($e->currentPriceSen).'. Order tidak diproses dan Baki Pembelian tidak ditolak. Sila hantar .order semula dalam seminit.', null];
        }

        // ADR-076 decision 4 — capture the exact originating group now,
        // at placement time, so message 2 (SendResellerBotOrderNotification)
        // knows where to reply once delivery resolves. `updateOrCreate`
        // rather than `create`: `placeOrder()`'s own idempotency check
        // above means this is normally a fresh order, but a redelivered
        // webhook resolving to the same existing order must not throw on
        // the table's `order_id` uniqueness.
        ResellerBotOrderNotification::query()->updateOrCreate(
            ['order_id' => $order->id],
            ['whatsapp_group_id' => $groupId],
        );

        return [ResellerBotReplyFormatter::orderPlaced($order), $order->id];
    }

    /** The price `.list` shows this reseller for the code right now; null when it lists nothing for it. */
    private function listedPriceSen(Reseller $reseller, string $code): ?int
    {
        $listed = $this->catalog->listAvailable()->firstWhere('code', strtoupper(trim($code)));
        $tier = $reseller->tier;

        return $listed === null || $tier === null ? null : $this->pricingResolver->resolveResellerWallet(
            $listed['package']->cost_price,
            $listed['package']->standard_selling_price,
            (float) $tier->markup_percent,
        )->sellingPriceSen;
    }

    /**
     * ADR-093 decision 2 — auto-runs the same PlayerValidatorRegistry
     * check `.checkid` already uses, before placeOrder() is called, so
     * a caught problem never reaches the debit. Mirrors handleCheckId()'s
     * own validate-then-resolve-region logic (reuse, not a parallel
     * implementation) — the one deliberate difference is that both an
     * invalid ID *and* a wrong-region match are logged as `.order`
     * rejection reasons here (handleCheckId() only logs the invalid
     * case), since this is blocking a real order attempt, not just
     * answering an informational query. Returns null to let the order
     * proceed, or a reply string to reject it.
     */
    private function validatePlayerForOrder(Reseller $reseller, ResellerBotCommand $command, string $groupId, Game $game): ?string
    {
        // Decision 3 — the exact same bucket/limit ADR-076 decision 8
        // already gives `.checkid` (10/min per reseller); exhausting it
        // here behaves identically to exhausting it via `.checkid`
        // directly, not a silent skip of this safety check.
        if (! RateLimiter::attempt("reseller-bot-checkid:{$reseller->id}", 10, fn () => true, 60)) {
            return 'Terlalu banyak permintaan semakan ID. Sila cuba sebentar lagi.';
        }

        $profile = $game->playerValidatorProfile()->firstOrFail();

        try {
            $result = $this->validators->resolve($profile->key)->validate((string) $command->playerId, $command->serverId);
        } catch (UnsupportedPlayerValidatorException|ProviderUnavailableException) {
            // Decision 2 — fail-open: an outage or misconfiguration in an
            // unofficial third-party integration must never block a
            // legitimate paid order. Degrades to exactly today's
            // no-validator behaviour, not worse.
            return null;
        }

        $wrongRegionGame = null;
        if ($result->valid && $result->countryCode !== null) {
            $mapping = PlayerRegionMapping::query()
                ->where('player_validator_profile_id', $profile->id)
                ->where('country_code', $result->countryCode)
                ->with('game:id,name,reseller_code')
                ->first();

            if ($mapping !== null && $mapping->game_id !== $game->id) {
                $wrongRegionGame = $mapping->game;
            }
        }

        $zoneState = ZoneCheck::state($result, $command->serverId, $game->zoneOptions());

        // Same audit trail handleCheckId() already writes for every
        // attempt — this is the identical underlying check, just
        // triggered from .order instead of .checkid.
        PlayerValidation::query()->create([
            'game_id' => $game->id,
            'player_id' => (string) $command->playerId,
            'server_id' => $command->serverId,
            'status' => $this->checkIdStatus($result->valid, $wrongRegionGame, $zoneState),
            'country_code' => $result->countryCode,
            'nickname' => $result->nickname,
            'provider' => $result->provider,
            'validated_at' => now(),
        ]);

        if (! $result->valid) {
            $this->logFailure($reseller, $groupId, $command->raw, 'invalid_player_id');

            return ResellerBotReplyFormatter::checkIdInvalid();
        }

        if ($wrongRegionGame !== null) {
            $this->logFailure($reseller, $groupId, $command->raw, 'wrong_region_player_id');

            return ResellerBotReplyFormatter::checkIdWrongRegion($result, $wrongRegionGame);
        }

        if ($zoneState === 'wrong_zone') {
            $this->logFailure($reseller, $groupId, $command->raw, 'wrong_zone_player_id');

            return ResellerBotReplyFormatter::checkIdWrongZone($result, ZoneCheck::sellableZone($result, $game->zoneOptions()));
        }

        return null;
    }

    private function handleTrackOrder(Reseller $reseller, ResellerBotCommand $command, string $groupId): string
    {
        $order = Order::query()->where('order_number', (string) $command->orderNumber)->first();

        // ADR-076 decision 7 — a wrong order number and a real order
        // belonging to a different Reseller return the identical reply,
        // deliberately: this command must never confirm another
        // reseller's order number exists.
        if ($order === null || $order->wallet_reseller_id !== $reseller->id) {
            $this->logFailure($reseller, $groupId, $command->raw, 'order_not_found_or_not_owned');

            return ResellerBotReplyFormatter::orderNotFound();
        }

        return ResellerBotReplyFormatter::trackOrder($order);
    }

    private function handleCheckId(Reseller $reseller, ResellerBotCommand $command, string $groupId): string
    {
        $gameCode = (string) $command->gameCode;
        $game = Game::query()->where('reseller_code', $gameCode)->first();

        if ($game === null) {
            $this->logFailure($reseller, $groupId, $command->raw, 'unknown_game_code');

            return "Kod game '{$gameCode}' tidak dijumpai. Guna .listharga untuk senarai kod yang sah.";
        }

        if ($rejection = $this->rejectInput($reseller, $groupId, $command, $game, $gameCode, '.checkid')) {
            return $rejection;
        }

        if (! $game->player_validator_enabled || $game->player_validator_profile_id === null) {
            return ResellerBotReplyFormatter::checkIdUnsupported();
        }

        $profile = $game->playerValidatorProfile()->firstOrFail();

        try {
            $result = $this->validators->resolve($profile->key)->validate((string) $command->playerId, $command->serverId);
        } catch (UnsupportedPlayerValidatorException|ProviderUnavailableException) {
            $this->logFailure($reseller, $groupId, $command->raw, 'player_validator_unavailable');

            return ResellerBotReplyFormatter::checkIdUnavailable();
        }

        // ADR-076 decision 8's own "skip region resolution" was revised
        // after live-testing: `.checkid mlid <a Malaysian player's id>`
        // replied "valid, MY" — technically true (the id resolves) but
        // misleading, since that player can't be topped up through the
        // Indonesia game code. The region check mirrors
        // `PlayerValidationController::resolveState()`: if the player's
        // country maps (in `player_region_mappings`, admin-curated per
        // profile) to a *different* game than the one whose `reseller_code`
        // was used, tell the reseller which code to use instead. Degrades
        // gracefully to the plain "valid + country" reply when no mapping
        // row exists (data not set up) — no worse than before.
        $wrongRegionGame = null;
        if ($result->valid && $result->countryCode !== null) {
            $mapping = PlayerRegionMapping::query()
                ->where('player_validator_profile_id', $profile->id)
                ->where('country_code', $result->countryCode)
                ->with('game:id,name,reseller_code')
                ->first();

            if ($mapping !== null && $mapping->game_id !== $game->id) {
                $wrongRegionGame = $mapping->game;
            }
        }

        $zoneState = ZoneCheck::state($result, $command->serverId, $game->zoneOptions());

        // Same audit trail every other validation attempt writes to
        // (`PlayerValidationController::record()`).
        PlayerValidation::query()->create([
            'game_id' => $game->id,
            'player_id' => (string) $command->playerId,
            'server_id' => $command->serverId,
            'status' => $this->checkIdStatus($result->valid, $wrongRegionGame, $zoneState),
            'country_code' => $result->countryCode,
            'nickname' => $result->nickname,
            'provider' => $result->provider,
            'validated_at' => now(),
        ]);

        if (! $result->valid) {
            $this->logFailure($reseller, $groupId, $command->raw, 'invalid_player_id');

            return ResellerBotReplyFormatter::checkIdInvalid();
        }

        if ($wrongRegionGame !== null) {
            return ResellerBotReplyFormatter::checkIdWrongRegion($result, $wrongRegionGame);
        }

        if ($zoneState === 'wrong_zone') {
            return ResellerBotReplyFormatter::checkIdWrongZone($result, ZoneCheck::sellableZone($result, $game->zoneOptions()));
        }

        return ResellerBotReplyFormatter::checkIdValid($result);
    }

    /**
     * ADR-097 decision 19 + 2026-10-05 addendum (decisions 27-32) — the
     * same per-game contract every channel enforces, plus this channel's
     * own extra-token rule; the reply carries the game's real format.
     * Returns null when the input is acceptable.
     */
    private function rejectInput(Reseller $reseller, string $groupId, ResellerBotCommand $command, Game $game, string $code, string $verb): ?string
    {
        if ($command->extraArguments) {
            $this->logFailure($reseller, $groupId, $command->raw, 'extra_arguments');

            return ResellerBotReplyFormatter::extraArguments($game, $code, $verb);
        }

        $error = $this->checkoutInputValidator->validate($game, $command->playerId, $command->serverId);
        if ($error === null) {
            return null;
        }

        $this->logFailure($reseller, $groupId, $command->raw, match (true) {
            $error['field'] === 'server_id' && $error['reason'] === 'required' => 'missing_server_id',
            $error['reason'] === 'invalid_zone' => 'invalid_zone_id',
            default => "{$error['field']}_{$error['reason']}",
        });

        return ResellerBotReplyFormatter::inputRejected($error, $game, $code, $verb);
    }

    private function checkIdStatus(bool $valid, ?Game $wrongRegionGame, ?string $zoneState): string
    {
        if (! $valid) {
            return 'invalid';
        }

        if ($zoneState !== null) {
            return $zoneState;
        }

        return $wrongRegionGame !== null ? 'wrong_region' : 'valid';
    }

    private function handleBalance(Reseller $reseller): string
    {
        return ResellerBotReplyFormatter::balance($this->wallet->balance($reseller), $this->topups->currentPending($reseller));
    }

    /**
     * ADR-076 PR-H — self-serve wallet top-up over WhatsApp. Reuses
     * `ResellerWalletTopupService::initiate()` (PR-G's portal flow) with
     * zero changes: parse the RM amount, pre-check it against the
     * service's own minimum (no wasted CHIP call below it), pick the
     * same default payment channel the portal Wallet screen defaults to
     * (first active method, `PaymentMethodCatalogController`'s own
     * `category`/`label` ordering), then record a
     * `ResellerBotWalletTopup` row so message 2 (the webhook-confirmed
     * "berjaya") knows which group to reply into.
     */
    private function handleTopupBaki(Reseller $reseller, ResellerBotCommand $command, string $groupId): string
    {
        $raw = (string) $command->amount;

        // RM, up to 2 decimals. A bare integer ("50") or "50.50" — never
        // a currency symbol, thousands separator, or negative.
        if (preg_match('/^\d{1,7}(\.\d{1,2})?$/', $raw) !== 1) {
            $this->logFailure($reseller, $groupId, $command->raw, 'topup_invalid_amount');

            return ResellerBotReplyFormatter::topupInvalidAmount();
        }

        $amountSen = (int) round(((float) $raw) * 100);

        if ($amountSen < ResellerWalletTopupService::MIN_AMOUNT_SEN) {
            $this->logFailure($reseller, $groupId, $command->raw, 'topup_below_minimum');

            return ResellerBotReplyFormatter::topupBelowMinimum();
        }

        // ADR-076 2026-11-12 addendum: the method chosen in Settings →
        // Purchase Balance while it is offered; otherwise the first method
        // the portal offers too. The reply names whichever was used.
        $chosen = PlatformSettings::current()->bot_topup_payment_method_id;
        $method = ($chosen !== null ? PaymentMethod::query()->offered(PaymentSurface::ResellerTopup, Region::MY->currency())->find($chosen) : null)
            ?? PaymentMethod::query()->offered(PaymentSurface::ResellerTopup, Region::MY->currency())->first();

        if ($method === null) {
            $this->logFailure($reseller, $groupId, $command->raw, 'topup_no_active_payment_method');

            return ResellerBotReplyFormatter::topupUnavailable();
        }

        try {
            $attempt = $this->topups->initiate($reseller, $amountSen, $method->channel_code, []);
        } catch (ResellerInactiveException $e) {
            $this->logFailure($reseller, $groupId, $command->raw, 'reseller_inactive');

            return $e->denial->messageMs;
        } catch (NoResellerTierAssignedException) {
            $this->logFailure($reseller, $groupId, $command->raw, 'topup_no_tier_assigned');

            return ResellerBotReplyFormatter::topupNoTier();
        } catch (WalletTopupOverMaximumException $e) {
            // ADR-131 decision 7: own sentence for each limit, never the "minimum" reply.
            $this->logFailure($reseller, $groupId, $command->raw, 'topup_over_maximum');

            return ResellerBotReplyFormatter::topupOverMaximum($e->maxSen);
        } catch (WalletBalanceCapExceededException $e) {
            $this->logFailure($reseller, $groupId, $command->raw, 'topup_over_balance_cap');

            return ResellerBotReplyFormatter::topupOverCap($e->capSen, $e->headroomSen);
        } catch (InvalidWalletTopupAmountException) {
            // Defensive — the pre-check above already covers this.
            return ResellerBotReplyFormatter::topupBelowMinimum();
        } catch (PendingWalletTopupAlreadyExistsException $e) {
            // ADR-076 PR-H decision 3 — hand back the existing attempt's
            // own link rather than a plain rejection. ADR-135 decision 4:
            // the attempt the wallet lock found, not a second query.
            return $e->attempt->checkout_url !== null
                ? ResellerBotReplyFormatter::topupAlreadyPending($e->attempt)
                : ResellerBotReplyFormatter::topupBeingSetUp($e->attempt);
        } catch (WalletTopupCheckoutFailedException) {
            $this->logFailure($reseller, $groupId, $command->raw, 'topup_checkout_failed');

            return ResellerBotReplyFormatter::topupCheckoutFailed();
        }

        if ($attempt->checkout_url === null) {
            $this->logFailure($reseller, $groupId, $command->raw, 'topup_checkout_url_missing');

            return ResellerBotReplyFormatter::topupCheckoutFailed();
        }

        ResellerBotWalletTopup::query()->updateOrCreate(
            ['wallet_topup_attempt_id' => $attempt->id],
            ['reseller_id' => $reseller->id, 'whatsapp_group_id' => $groupId],
        );

        return ResellerBotReplyFormatter::topupInitiated($attempt, $method->label);
    }

    /**
     * ADR-135 decision 8: cancel this reseller's one pending top-up through the
     * portal's own cancel, so CHIP's re-read answer decides. Allowed for a
     * deactivated reseller: it only reduces exposure.
     */
    private function handleBatalBaki(Reseller $reseller, ResellerBotCommand $command, string $groupId): string
    {
        $pending = $this->topups->currentPending($reseller);

        if ($pending === null) {
            $this->logFailure($reseller, $groupId, $command->raw, 'topup_cancel_none');

            return ResellerBotReplyFormatter::topupNoneToCancel();
        }

        $outcome = $this->topups->cancel($reseller, $pending->reference, WalletTopupEndCause::BotCancel);

        if ($outcome === WalletTopupCancelOutcome::InFlight) {
            $this->logFailure($reseller, $groupId, $command->raw, 'topup_cancel_in_flight');
        }

        return match ($outcome) {
            WalletTopupCancelOutcome::Cancelled => ResellerBotReplyFormatter::topupCancelled($pending),
            WalletTopupCancelOutcome::AlreadyPaid => ResellerBotReplyFormatter::topupCancelAlreadyPaid($pending),
            WalletTopupCancelOutcome::AlreadyEnded => ResellerBotReplyFormatter::topupCancelAlreadyEnded($pending),
            WalletTopupCancelOutcome::InFlight => ResellerBotReplyFormatter::topupCancelInFlight($pending),
            WalletTopupCancelOutcome::NoPurchaseYet => ResellerBotReplyFormatter::topupBeingSetUp($pending),
        };
    }

    private function logFailure(Reseller $reseller, string $groupId, string $raw, string $reason): void
    {
        ResellerBotCommandLog::query()->create([
            'reseller_id' => $reseller->id,
            'whatsapp_group_id' => $groupId,
            'raw_command' => Str::limit($raw, 250, ''),
            'failure_reason' => $reason,
        ]);

        Log::info('Reseller Bot command failed', ['reseller_id' => $reseller->id, 'reason' => $reason]);
    }
}
