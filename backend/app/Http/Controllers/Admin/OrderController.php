<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\ConfirmOrderDeliveryFailedRequest;
use App\Http\Requests\MarkOrderDeliveredRequest;
use App\Http\Requests\ReopenAfterLateFailureRequest;
use App\Http\Requests\ResendOrderDeliveryRequest;
use App\Jobs\FulfillOrderJob;
use App\Jobs\ResendOrderDeliveryJob;
use App\Models\CredentialReveal;
use App\Models\JokiAssignment;
use App\Models\JokiProgressUpdate;
use App\Models\JokiTier;
use App\Models\LateSupplierResult;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\OrderCredential;
use App\Models\Package;
use App\Models\PaymentMethod;
use App\Models\SettledTransaction;
use App\Models\WhatsappContact;
use App\Services\Checkout\CheckoutInputValidator;
use App\Services\Fulfillment\LateFailureReopenService;
use App\Services\Fulfillment\OrderFulfillmentException;
use App\Services\Fulfillment\OrderFulfillmentService;
use App\Services\Fulfillment\OrderResendService;
use App\Services\Fulfillment\OrderSettlementService;
use App\Services\Fulfillment\SupplierDeliveryCheckService;
use App\Services\Order\DeliveryStatus;
use App\Services\Order\OrdersWorkbook;
use App\Services\Order\PaymentStatus;
use App\Services\Payment\PaymentGatewayFactory;
use App\Services\Payment\PaymentReconciliationService;
use App\Services\Region\Region;
use App\Services\Report\ReportService;
use App\Services\Supplier\SupplierAdapterFactory;
use App\Support\MalaysiaTime;
use App\Support\ManualCheckCooldown;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * ORD-1..7 — read-only list + detail, plus retryDelivery (ORD-7's
 * resolve action — ADR-014) and resend (ADR-017's richer, package-swap
 * counterpart). Voucher issuance itself is VoucherController::storeFromOrder()
 * (its own controller) — show() only eager-loads the `voucher` relation
 * so the Admin Panel knows whether one's already been issued for this
 * order. Export (ORD-5) remains out of scope here. See docs/prd.md §14.
 */
class OrderController extends Controller
{
    /**
     * `status` (ORD-2): need_action (paid but delivery failed —
     * customer's money is in, credits never arrived), needs_review
     * (ADR-026/ORD-10 — an ambiguous delivery outcome, distinct from
     * need_action: "Issue Voucher" is deliberately not available here,
     * only "Mark as Delivered" or "Resend Delivery"), processing (in
     * progress: an attempt in flight or an async supplier's `pending`,
     * DeliveryStatus::inProgress()), completed (delivered), failed (every
     * failed delivery, compensated or not), today, or omitted for all.
     * `payment` (ADR-092 2026-11-26 addendum): paid, pending or failed;
     * omitted for every order. Pending is ADR-021's "may have paid, CHIP
     * hasn't said", never auto-failed.
     */
    public function index(Request $request): JsonResponse
    {
        // ADR-018 decision #2: permanent, unconditional — never an
        // admin-toggleable filter. This screen must be 100%
        // trustworthy at a glance (e.g. the "Need Action" count); a
        // sandbox order can only ever be seen/acted on via
        // Middleware\SandboxOrderController's own is_test=true scope.
        // `affiliate`/`walletReseller` — which brand's storefront (or,
        // for a wallet order, which Reseller API/Bot account) this order
        // came from. Founder-requested visibility: the list previously
        // loaded neither, so there was no way to tell at a glance.
        // ADR-108 decision 5 — `is_primary` rides along so the frontend can
        // tell a genuine partner Affiliate apart from the primary brand's
        // own orders (both carry a non-null affiliate_id — see
        // applyFilters()'s own 'source' branch for the same distinction
        // made query-side).
        $query = Order::query()->where('is_test', false)->with([
            'game:id,name', 'package:id,name',
            'affiliate:id,business_name,is_primary', 'walletReseller:id,business_name',
        ])
            // ADR-102 decision 12 — cheap correlated-subquery booleans
            // (never an N+1 per row) powering the list's compensation
            // badges: 🎫 Used Voucher / 🎟️ Voucher Issued. `wallet_refunded`'s
            // own badge is computed separately below (no plain
            // relation exists for it — see the batched query there).
            ->withExists([
                'voucher as has_compensation_voucher',
                // ADR-024 2026-10-04 addendum decision 11: "paid with a
                // voucher" means a redemption exists, not just voucher_id —
                // a checkout that failed closed keeps its voucher_id
                // snapshot but spent nothing.
                'voucherRedemption as has_used_voucher',
                // ADR-024 addendum (2026-09-17, restore-only) — the 4th
                // badge, mirroring show()'s own has_voucher_restored.
                'voucherRedemption as has_voucher_restored' => fn ($query) => $query->where('status', 'restored'),
            ]);

        $this->applyFilters($query, $request);

        $perPage = (int) $request->query('per_page', 25);

        $page = $query->orderBy('created_at', 'desc')->paginate($perPage)->withQueryString();

        // ADR-102 decision 12 — one batched query for the 💰 Refunded to
        // Wallet badge, not a per-row lookup: no plain Eloquent relation
        // exists from Order to its wallet-refund LedgerEntry (see
        // Order::walletRefundLedgerEntry()'s own correlated-query
        // reasoning), and this page's order ids are already known after
        // pagination, so a single whereIn() covers the whole page.
        $walletRefundedOrderIds = LedgerEntry::query()
            ->where('type', 'wallet_refund')
            ->where('reference_type', 'order')
            ->whereIn('reference_id', $page->getCollection()->pluck('id'))
            ->pluck('reference_id')
            ->all();

        // Which method took each payment (GrabPay vs Touch 'n Go, not just "e-wallet"), one query for the page.
        $channels = PaymentMethod::channelIndex();
        $page->getCollection()->each(function (Order $order) use ($walletRefundedOrderIds, $channels) {
            $order->setAttribute('has_wallet_refund', in_array($order->id, $walletRefundedOrderIds, true));
            $order->setAttribute('payment_channel_label', PaymentMethod::paidThroughLabel($channels, $order->channel_code, $order->payment_method) ?? PaymentMethod::orderMethodLabel($order->payment_method));
        });

        return response()->json($page);
    }

    /**
     * ADR-108 — the full filter set shared between index() (paginated
     * screen) and export() (unpaginated CSV stream) so the two can never
     * disagree about what "the current view" means. Decision 4 (search
     * widened to game name), 5 (source: reseller/affiliate/direct — an
     * affiliate order and the primary brand's own order both carry a
     * non-null affiliate_id, only `is_primary` tells them apart), 6
     * (game_id, exact match), 7 (date_from/date_to on created_at, KL
     * calendar-date strings, both inclusive — same shape as the Reports
     * page's own `@/lib/date-range`, ADR-088).
     */
    private function applyFilters(Builder $query, Request $request): void
    {
        $this->applyStatus($query, $request->query('status'));

        // ADR-092 2026-11-26 addendum: applied only when sent, so a caller
        // that doesn't send it (an old link, Reports) sees every order.
        $payment = PaymentStatus::tryFrom((string) $request->query('payment'));
        $query->when($payment, fn ($q) => $q->where('payment_status', $payment->value));

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                    ->orWhere('customer_email', 'like', "%{$search}%")
                    ->orWhereHas('game', fn ($gq) => $gq->where('name', 'like', "%{$search}%"));
            });
        }

        match ($request->query('source')) {
            'reseller' => $query->whereNotNull('wallet_reseller_id'),
            'affiliate' => $query
                ->whereNull('wallet_reseller_id')
                ->whereNotNull('affiliate_id')
                ->whereDoesntHave('affiliate', fn ($aq) => $aq->where('is_primary', true)),
            'direct' => $query
                ->whereNull('wallet_reseller_id')
                ->where(function ($q) {
                    $q->whereNull('affiliate_id')
                        ->orWhereHas('affiliate', fn ($aq) => $aq->where('is_primary', true));
                }),
            default => null,
        };

        // ADR-126 decision 25: a login order has a credential row; joki is Fixed.
        $hasLogin = fn ($q) => $q->selectRaw('1')->from('order_credentials')->whereColumn('order_credentials.order_id', 'orders.id');
        match ($request->query('type')) {
            'joki' => $query->joki(),
            'login' => $query->notJoki()->whereExists($hasLogin),
            'topup' => $query->notJoki()->whereNotExists($hasLogin),
            default => null,
        };

        // ADR-154 decision 28. Refused when unknown, never ignored: an ignored filter shows every order as if filtered.
        $request->validate(['region' => ['nullable', Rule::enum(Region::class)]]);
        $query->when($request->query('region'), fn ($q, $region) => $q->where('region', $region));

        if ($gameId = $request->query('game_id')) {
            $query->where('game_id', (int) $gameId);
        }

        // ADR-108 2026-10-04 addendum: KL calendar days, the same day
        // bounds Reports uses — a plain string compare against the UTC
        // column used to cut days at UTC midnight (08:00 KL).
        [$from, $toExclusive] = app(ReportService::class)->dateRangeFromDates(
            $this->validDate($request->query('date_from')),
            $this->validDate($request->query('date_to')),
        );
        $query->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($toExclusive, fn ($q) => $q->where('created_at', '<', $toExclusive));
    }

    /**
     * The status pills, and through summary() the KPI cards: one definition
     * per bucket, so a card's count is the list its click opens (ADR-092
     * 2026-11-26 addendum).
     */
    private function applyStatus(Builder $query, mixed $status): void
    {
        match ($status) {
            // ADR-108 decision 1 — shares Order::scopeNeedsAction() with
            // summary(), so an already-compensated order (voucher/
            // wallet-refund/restore) never shows up asking for one.
            // ADR-126 F4: a joki is on the Joki board's "needs voucher".
            'need_action' => $query->needsAction()->notJoki(),
            // ADR-108 addendum 2026-10-09 — every failed delivery, compensated
            // or not; Reports' "View failed orders" opens this.
            'failed' => $query->where('delivery_status', DeliveryStatus::Failed->value),
            'needs_review' => $query->where('delivery_status', DeliveryStatus::NeedsReview->value),
            'processing' => $query->whereIn('delivery_status', DeliveryStatus::inProgress()),
            'completed' => $query->where('delivery_status', DeliveryStatus::Delivered->value),
            'today' => $query->where('created_at', '>=', $this->todayKl()[0])->where('created_at', '<', $this->todayKl()[1]),
            default => null,
        };
    }

    private function validDate(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }

    /**
     * Today in Kuala Lumpur, as UTC bounds.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function todayKl(): array
    {
        $today = now(MalaysiaTime::TIMEZONE)->toDateString();

        return app(ReportService::class)->dateRangeFromDates($today, $today);
    }

    /**
     * ADR-108 decision 9 (ORD-5) — every order matching the current
     * filter set, not just the current page. Since the 2026-10-04 addendum
     * it is a 2-sheet Excel workbook (OrdersWorkbook): a formula-driven
     * Summary over an Orders sheet with earned (ledger) and expected
     * profit side by side. ADR-111's single "Cost Price" + "Cost Basis"
     * columns are kept.
     */
    public function export(Request $request, OrdersWorkbook $workbook): BinaryFileResponse
    {
        $query = Order::query()->where('is_test', false)->orderBy('created_at', 'desc');
        $this->applyFilters($query, $request);

        // XLSX is a zip — it is built in a temp file, then sent and deleted.
        $path = tempnam(sys_get_temp_dir(), 'orders-export-');
        $workbook->write($query, $path, $this->exportScope($request));

        return response()->download($path, 'orders-'.now(MalaysiaTime::TIMEZONE)->format('Y-m-d-His').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    /** A plain-language line for the Summary sheet: which orders this export holds. */
    private function exportScope(Request $request): string
    {
        $parts = array_filter([
            $request->query('status') ? 'tab: '.$request->query('status') : null,
            PaymentStatus::tryFrom((string) $request->query('payment')) ? 'payment: '.$request->query('payment') : null,
            $request->query('source') ? 'source: '.$request->query('source') : null,
            in_array($request->query('type'), ['joki', 'login', 'topup'], true) ? 'type: '.$request->query('type') : null,
            $request->query('game_id') ? 'game #'.$request->query('game_id') : null,
            Region::tryFrom((string) $request->query('region'))?->label(),
            $request->query('search') ? 'search: "'.$request->query('search').'"' : null,
            $this->validDate($request->query('date_from')) ? 'created from '.$request->query('date_from') : null,
            $this->validDate($request->query('date_to')) ? 'created to '.$request->query('date_to') : null,
        ]);

        return $parts === [] ? 'All orders (no filter)' : implode(', ', $parts).' — dates in Kuala Lumpur time';
    }

    /**
     * ADR-092: the six Orders KPI-card counts, kept off index()'s paginated
     * response (a card's count shouldn't be recomputed by typing). Since
     * the 2026-11-26 addendum each card is counted through applyStatus(),
     * the same code as its pill, over paid orders only, the list a card
     * click opens (status + payment=paid). Six small indexed counts on a
     * 60 s poll; OrderFiltersTest asserts card = list for every card.
     */
    public function summary(): JsonResponse
    {
        $count = function (?string $status): int {
            $query = Order::query()->where('is_test', false)->where('payment_status', PaymentStatus::Paid->value);
            $this->applyStatus($query, $status);

            return $query->count();
        };

        return response()->json([
            'need_action' => $count('need_action'),
            'needs_review' => $count('needs_review'),
            'processing' => $count('processing'),
            'completed' => $count('completed'),
            'today' => $count('today'),
            'all' => $count(null),
        ]);
    }

    /**
     * ORD-6: customer info, game/package, payment info, supplier
     * response — everything needed to confirm a specific order's
     * outcome. Status-history timeline is deferred (would need its
     * own audit table; not built yet).
     */
    public function show(Order $order): JsonResponse
    {
        // ADR-018 decision #2: route-model binding alone can't scope by
        // is_test (it only knows the primary key) — this stops a
        // sandbox order id from ever being read through this
        // real-money-facing controller.
        if ($order->is_test) {
            abort(404);
        }

        return $this->orderDetailResponse($order);
    }

    /**
     * ORD-7 / ADR-014: the manual counterpart to FulfillOrderJob's own
     * automated retries — for when those are exhausted (or the
     * failure was a genuine data/validation issue an admin fixed) and
     * an operator wants to try again. Queued, same as the webhook
     * path, so this request never blocks on a live Gamevion call
     * either. OrderStatusService::startDelivery() already allows a
     * Failed → Processing transition (that's how the very first retry
     * attempt inside fulfill() itself works) — this only adds an
     * admin-facing trigger for it, guarded here so a request against a
     * non-Failed/non-needs_review order gets an immediate, clear
     * rejection instead of a job that's silently a no-op. needs_review
     * added by ADR-026 decision 4b — same retry mechanism resolves it.
     */
    public function retryDelivery(Request $request, Order $order): JsonResponse
    {
        // ADR-018 decision #2: a sandbox order id must never reach the
        // real, queued GamevionAdapter path — it exists only for the
        // sandbox's own synchronous FakeSupplierAdapter flow
        // (Middleware\SandboxOrderController::resend()).
        if ($order->is_test) {
            abort(404);
        }

        // ADR-094 decision 29: a PartiallyDelivered combo retries its failed legs.
        if (! in_array($order->delivery_status, [DeliveryStatus::Failed, DeliveryStatus::NeedsReview, DeliveryStatus::PartiallyDelivered], true)) {
            throw ValidationException::withMessages([
                'delivery_status' => ['Only an order with a failed, partial or needs-review delivery can be retried.'],
            ]);
        }

        // ADR-024 decision #8 / ADR-102 decision 1: once this order is
        // already compensated — a voucher issued (the admin's own
        // "give up" decision — VoucherController::storeFromOrder()) OR
        // a reseller-wallet refund already paid out — Resend Delivery
        // must never succeed again: a later successful resend would
        // double-compensate the customer (goods delivered *and*
        // compensation already in hand). `isAlreadyCompensated()` is
        // the single source of truth every one of these guards reads,
        // closing a real gap the voucher-only check never covered
        // (order `PG-CGDZOLEHAIR8`, wallet-refunded, `failed`, resend
        // was never blocked).
        if ($order->isAlreadyCompensated()) {
            throw ValidationException::withMessages([
                'delivery_status' => ['This order has already been compensated (voucher issued/restored or wallet refunded) — it cannot be resent.'],
            ]);
        }

        // ADR-102 2026-11-05 addendum: a retry from NeedsReview re-submits the
        // stored reference, which the supplier forgets after its window.
        // ADR-103 decision 16: a combo past it sends nothing from any status.
        if (($order->delivery_status === DeliveryStatus::NeedsReview || $order->isCombo()) && ! $order->sameReferenceWithinWindow()) {
            throw ValidationException::withMessages([
                'delivery_status' => [Order::PAST_WINDOW_MESSAGE],
            ]);
        }

        $this->guardResendUnsafeOverride($request, $order);
        $this->guardLoginNotWiped($order);

        // ADR-106 addendum (2026-09-21) — retry-delivery has no separate
        // `note` field of its own (unlike resend()); override_reason is
        // the only free text an admin can supply here, so it doubles as
        // this attempt's durable note (grill Q7).
        FulfillOrderJob::dispatch(
            $order,
            $request->user()->name,
            trim((string) $request->input('override_reason', '')) ?: null,
        );

        return response()->json(['message' => 'Delivery retry queued.']);
    }

    /**
     * ADR-102 decision 3 — an admin can still click Resend/Retry on a
     * scoped-unsafe order (Order::resendUnsafeToOverride()), but only
     * with a mandatory free-text reason, logged: this is money-critical
     * (the resubmit really is unlikely to change anything), so an
     * override needs an audit trail, not a silent bypass. Shared by
     * both retryDelivery() and resend() so the two never drift on this
     * rule.
     *
     * ADR-105 2026-10-06 decision 12: the loss check that used to live
     * here too now belongs to `OrderResendService::preflight()`, which
     * resend() calls — it covered the Standard basis only.
     */
    /**
     * ADR-125 decision 44: a login order whose secrets were wiped can't be
     * sent to the supplier again until the login is replaced.
     */
    private function guardLoginNotWiped(Order $order): void
    {
        if (OrderCredential::isWipedFor($order->id)) {
            throw ValidationException::withMessages(['delivery_status' => [
                'This order\'s login was wiped. Replace it (Customer Login card) before sending it again.',
            ]]);
        }
    }

    /**
     * ADR-125 decision 43: correcting a login's identifier is checked here
     * against the game's form (the job re-checks under the lock) and
     * audited beside reveals and replaces.
     */
    private function auditLoginIdentifierCorrection(ResendOrderDeliveryRequest $request, Order $order): void
    {
        $playerId = $request->validated('player_id');
        if (blank($playerId) || ! $order->isLoginOrder()) {
            return;
        }

        if ($order->game === null || ($error = app(CheckoutInputValidator::class)->validate($order->game, $playerId, $request->validated('server_id')))) {
            throw ValidationException::withMessages(['player_id' => [$error['message'] ?? 'This login game no longer has a login form.']]);
        }

        CredentialReveal::query()->create([
            'order_id' => $order->id,
            'actor_type' => CredentialReveal::ACTOR_ADMIN,
            'actor_id' => $request->user()->id,
            'action' => CredentialReveal::ACTION_IDENTIFIER,
            'field_key' => $order->game->identifierField()['key'],
            'ip' => $request->ip(),
            'created_at' => now(),
        ]);
    }

    private function guardResendUnsafeOverride(Request $request, Order $order): void
    {
        if (! $order->resendUnsafeToOverride()) {
            return;
        }

        $reason = trim((string) $request->input('override_reason', ''));

        if ($reason === '') {
            throw ValidationException::withMessages(['override_reason' => [
                'This order already has a final, confirmed result for its reference — a package swap does not escape this either. Provide a reason to override and resend anyway.',
            ]]);
        }

        Log::warning('Admin overrode a resend guard', [
            'order_number' => $order->order_number,
            'admin' => $request->user()->name,
            'override_reason' => $reason,
            'guard' => 'resend_unsafe_reference',
        ]);
    }

    /**
     * ADR-105 2026-10-06 decision 15 — what ResendDeliveryModal shows:
     * the game's active packages, each with preflight()'s impact. The
     * modal renders this and computes nothing itself.
     */
    public function resendOptions(Order $order, OrderResendService $resend): JsonResponse
    {
        if ($order->is_test) {
            abort(404);
        }

        return response()->json(['data' => $resend->options($order)]);
    }

    /**
     * ADR-017: the richer, package-swap counterpart to retryDelivery()
     * above. Same-request guards here exist purely for fast, clear
     * admin feedback (a bad request never even reaches the queue) —
     * OrderResendService re-checks every one of them itself at actual
     * attempt time (ResendOrderDeliveryJob), since state can change
     * between "admin clicked the button" and "the job actually ran".
     */
    public function resend(ResendOrderDeliveryRequest $request, Order $order, OrderResendService $resend): JsonResponse
    {
        // ADR-018 decision #2: same reasoning as retryDelivery() above.
        if ($order->is_test) {
            abort(404);
        }

        $targetPackage = Package::query()->findOrFail($request->validated('package_id'));

        // ADR-105 2026-10-06 decision 12 — the same preflight() the job
        // re-runs under the row lock: every guard and the loss check, so
        // an admin gets a 422 now rather than a silently refused job.
        $resend->preflight($order, $targetPackage)->assertAllowed($request->input('override_reason'));
        $this->guardResendUnsafeOverride($request, $order);
        $this->guardLoginNotWiped($order);
        $this->auditLoginIdentifierCorrection($request, $order);

        ResendOrderDeliveryJob::dispatch(
            $order,
            $targetPackage->id,
            $request->validated('note'),
            $request->user()->name,
            // ADR-102 decision 10 — the optional Player ID/Server ID correction.
            $request->validated('player_id'),
            $request->validated('server_id'),
            trim((string) $request->input('override_reason', '')) ?: null,
        );

        return response()->json(['message' => 'Resend queued.']);
    }

    /**
     * ADR-096 decision 5 — a deliberate, scoped exception to ADR-014's
     * "never call the supplier synchronously" rule: a single short
     * read-only status-check call, admin-initiated, so the raw response
     * can be shown immediately rather than via a queued job's delayed
     * result. Shares SupplierDeliveryCheckService with the scheduled
     * CheckSupplierDeliveryJob (decision 7) — same finalize path, same
     * combo per-leg loop, never a second copy of that logic.
     */
    public function checkSupplier(Order $order, SupplierAdapterFactory $supplierAdapters, OrderFulfillmentService $fulfillment, ManualCheckCooldown $cooldown): JsonResponse
    {
        if ($order->is_test) {
            abort(404);
        }

        // ADR-102 2026-10-05 addendum, decision 6: NeedsReview too, when
        // the supplier can safely be asked (replays the stored result,
        // the order reached it, inside the age limit).
        // ADR-125 decision 2: never a manual supplier (no API to ask).
        $askable = SupplierDeliveryCheckService::canAsk($order) && (
            ($order->delivery_status === DeliveryStatus::Pending && $order->sameReferenceWithinWindow())
            || ($order->delivery_status === DeliveryStatus::NeedsReview && SupplierDeliveryCheckService::canAskAboutNeedsReview($order))
        );

        if (! $askable) {
            throw ValidationException::withMessages([
                'delivery_status' => ['Only a Pending delivery, or a needs-review one this supplier can safely be asked about, can be checked from the supplier. A manual supplier\'s order is confirmed in the Manual Queue.'],
            ]);
        }

        $cooldownKey = "manual-check:supplier:{$order->id}";
        $remaining = $cooldown->remainingSeconds($cooldownKey);

        if ($remaining > 0) {
            return response()->json(['message' => 'Checked too recently — please wait before checking again.', 'retry_after_seconds' => $remaining], 422);
        }

        // ADR-032 decision 6 / ADR-096 decision 8 — a combo order has no
        // supplier of its own (decision 3); its cooldown (and any
        // future per-supplier override) is keyed on the first
        // component's supplier, mirroring ReconcilePendingDeliveriesCommand's
        // own checkStalePending() resolution.
        $supplier = $order->fulfilmentSupplier();
        $cooldownSeconds = $supplier?->api_config['manual_check_cooldown_seconds'] ?? config('services.manual_check.cooldown_seconds');

        try {
            $result = (new SupplierDeliveryCheckService($supplierAdapters, $fulfillment))->check($order);
        } catch (\Throwable $e) {
            $cooldown->start($cooldownKey, $cooldownSeconds);
            Log::error('Manual supplier check failed', ['order_number' => $order->order_number, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'Supplier check failed: '.$e->getMessage()], 502);
        }

        $cooldown->start($cooldownKey, $cooldownSeconds);

        $fresh = $order->fresh();

        return response()->json([
            'result' => $result,
            'delivery_status' => $fresh->delivery_status->value,
            'delivered_at' => $fresh->delivered_at?->toISOString(),
            'supplier_ref' => $fresh->supplier_ref,
        ]);
    }

    /**
     * ADR-096 decision 5/7 — the payment-side counterpart to
     * checkSupplier() above. Shares PaymentReconciliationService with
     * the scheduled ReconcilePendingPaymentsCommand.
     */
    public function checkGateway(Order $order, PaymentReconciliationService $reconciliation, ManualCheckCooldown $cooldown): JsonResponse
    {
        if ($order->is_test) {
            abort(404);
        }

        if ($order->payment_status !== PaymentStatus::Pending) {
            throw ValidationException::withMessages([
                'payment_status' => ['Only an order with a Pending payment can be checked from the gateway.'],
            ]);
        }

        $cooldownKey = "manual-check:gateway:{$order->id}";
        $remaining = $cooldown->remainingSeconds($cooldownKey);

        if ($remaining > 0) {
            return response()->json(['message' => 'Checked too recently — please wait before checking again.', 'retry_after_seconds' => $remaining], 422);
        }

        // ADR-096 decision 8 — no per-gateway cooldown override exists
        // (unlike the supplier side); the global default applies to
        // every gateway uniformly.
        $cooldownSeconds = config('services.manual_check.cooldown_seconds');

        try {
            $result = $reconciliation->reconcileOrder($order);
        } catch (\Throwable $e) {
            $cooldown->start($cooldownKey, $cooldownSeconds);
            Log::error('Manual gateway check failed', ['order_number' => $order->order_number, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'Gateway check failed: '.$e->getMessage()], 502);
        }

        $cooldown->start($cooldownKey, $cooldownSeconds);

        $fresh = $order->fresh();

        return response()->json([
            'result' => $result,
            'payment_status' => $fresh->payment_status->value,
            'paid_at' => $fresh->paid_at?->toISOString(),
        ]);
    }

    /**
     * ADR-026 decision 4a — the one exit from needs_review that isn't a
     * retry. Synchronous (not queued): this makes no supplier call at
     * all, only a DB write + ledger credit, same as
     * OrderFulfillmentService::fulfill()'s own success branch.
     */
    public function markDelivered(MarkOrderDeliveredRequest $request, Order $order, OrderFulfillmentService $fulfillment): JsonResponse
    {
        // ADR-018 decision #2: same reasoning as retryDelivery()/resend() above.
        if ($order->is_test) {
            abort(404);
        }

        if ($order->delivery_status !== DeliveryStatus::NeedsReview) {
            throw ValidationException::withMessages([
                'delivery_status' => ['Only an order in needs-review can be manually marked delivered.'],
            ]);
        }

        // ADR-125 decision 28: this path skips the real cost, the profit
        // reconcile and the drawdown, which a manual supplier's "Owed" and
        // COGS depend on. Its orders go through the Manual Queue.
        if ($order->supplier !== null && ! $order->supplier->isApiBacked()) {
            throw ValidationException::withMessages([
                'delivery_status' => ['This is a manual supplier\'s order — confirm it in the Manual Queue.'],
            ]);
        }

        // ADR-094's 2026-09-21 addendum decision 24 — this action force-sets
        // the WHOLE order Delivered with no per-leg awareness at all, which
        // is never safe for a multi-leg entity: a combo order can only ever
        // become genuinely fully-delivered through its own per-leg tracking
        // (resolveComboOutcome() already reaches Delivered on its own once
        // every leg does). A leg still outstanding here needs Retry Delivery
        // (resolves it automatically) or Confirm Failed (rolls up to
        // PartiallyDelivered, ADR-094 decision 31) — never this button.
        if ($order->isCombo()) {
            throw ValidationException::withMessages([
                'delivery_status' => ['This order is a combo — use Retry Delivery to resolve outstanding legs, or Confirm Failed.'],
            ]);
        }

        // ADR-024 decision #8 / ADR-102 decision 1 — see retryDelivery()'s
        // identical guard for the full reasoning. Structurally shouldn't
        // be reachable (Issue Voucher is blocked from needs_review, ADR-026
        // decision 4c), kept as the same defensive check its siblings carry.
        if ($order->isAlreadyCompensated()) {
            throw ValidationException::withMessages([
                'delivery_status' => ['This order has already been compensated (voucher issued/restored or wallet refunded) — it cannot be marked delivered.'],
            ]);
        }

        $result = $fulfillment->markDeliveredManually(
            $order,
            $request->validated('supplier_ref'),
            (float) $request->validated('supplier_price'),
            $request->validated('note'),
            $request->user()->name,
        );

        // Same relations as show() — the frontend's OrderDetail type
        // requires game/package/voucher/resend_attempts, and
        // markDeliveredManually() returns a bare $locked->fresh() with
        // none of them loaded. Found live: without this, the admin
        // panel's own setSelected(updated) crashes rendering
        // DeliveryLogsTable on the now-undefined resend_attempts.
        return $this->orderDetailResponse($result);
    }

    /**
     * ADR-026 addendum (2026-09-16, found shipping ADR-098) — the
     * NeedsReview exit decision 4c's own rationale always assumed
     * existed but was never built. Lands on plain Failed; Issue Voucher
     * (VoucherController::storeFromOrder(), Failed-only gate, unchanged)
     * is a deliberately separate admin-triggered second step.
     * Explicitly excludes a genuine partial-combo-delivery needs_review
     * order (ADR-094 decision 9 already has its own custom-amount
     * voucher path there — some legs DID deliver, so confirming the
     * WHOLE order "failed" would be wrong).
     */
    public function confirmFailed(ConfirmOrderDeliveryFailedRequest $request, Order $order, OrderFulfillmentService $fulfillment, SupplierAdapterFactory $supplierAdapters, ManualCheckCooldown $cooldown): JsonResponse
    {
        // ADR-018 decision #2: same reasoning as retryDelivery()/resend() above.
        if ($order->is_test) {
            abort(404);
        }

        if ($order->delivery_status !== DeliveryStatus::NeedsReview) {
            throw ValidationException::withMessages([
                'delivery_status' => ['Only an order in needs-review can be confirmed failed.'],
            ]);
        }

        // ADR-024 decision #8 / ADR-102 decision 1 — see retryDelivery()'s
        // identical guard for the full reasoning. Structurally shouldn't
        // be reachable, kept as the same defensive check its siblings carry.
        if ($order->isAlreadyCompensated()) {
            throw ValidationException::withMessages([
                'delivery_status' => ['This order has already been compensated (voucher issued/restored or wallet refunded).'],
            ]);
        }

        // ADR-102 2026-10-05 addendum, decision 4: a replay-safe supplier
        // is asked first, under checkSupplier()'s cooldown (Digiflazz's
        // "don't re-check within 1 minute"). ADR-094 decision 31: on a
        // combo the service flips the ambiguous legs to Failed and rolls
        // up to Failed or PartiallyDelivered.
        $asksSupplier = SupplierDeliveryCheckService::canAskAboutNeedsReview($order);
        $cooldownKey = "manual-check:supplier:{$order->id}";

        if ($asksSupplier && ($remaining = $cooldown->remainingSeconds($cooldownKey)) > 0) {
            throw ValidationException::withMessages([
                'delivery_status' => ["The supplier was checked too recently — try again in {$remaining} seconds."],
            ]);
        }

        try {
            $result = (new SupplierDeliveryCheckService($supplierAdapters, $fulfillment))->confirmFailed(
                $order,
                $request->validated('note'),
                $request->user()->name,
            );
        } catch (OrderFulfillmentException $e) {
            Log::warning('Confirm Failed refused: supplier has no final answer', ['order_number' => $order->order_number, 'reason' => $e->getMessage()]);

            throw ValidationException::withMessages([
                'delivery_status' => ['The supplier has not confirmed this order failed — it is still processing it, or could not be reached. Nothing was changed; check again later.'],
            ]);
        } finally {
            if ($asksSupplier) {
                $cooldown->start($cooldownKey, $order->supplier?->api_config['manual_check_cooldown_seconds'] ?? config('services.manual_check.cooldown_seconds'));
            }
        }

        return $this->orderDetailResponse($result);
    }

    /**
     * ADR-102 2026-12-01 addendum (PRD §16 item 211): Delivered → Failed after
     * the supplier failed it late. Super admin only (route); the service owns
     * the gate, the lock and the money it undoes.
     */
    public function reopenAfterLateFailure(ReopenAfterLateFailureRequest $request, Order $order, LateFailureReopenService $reopen): JsonResponse
    {
        // ADR-018 decision #2: a sandbox order has no real money to undo.
        if ($order->is_test) {
            abort(404);
        }

        $legId = $request->validated('leg_id');

        return $this->orderDetailResponse($legId === null
            ? $reopen->reopen($order, $request->validated('note'), $request->user())
            : $reopen->reopenLeg($order, (int) $legId, $request->validated('note'), $request->user()));
    }

    /**
     * ADR-073 decision 7: Refund to Wallet replaces Issue Voucher for a
     * Reseller-wallet order — a thin caller of OrderSettlementService
     * (ADR-094 2026-10-04 addendum), which owns the gate (Failed or
     * PartiallyDelivered), the formula amount, the lock, and the Bot and
     * webhook notices. Not a reopening of ADR-004: no cash leaves the
     * platform, this is an internal credit back into a balance we hold.
     */
    public function refundToWallet(Request $request, Order $order, OrderSettlementService $settlement): JsonResponse
    {
        if ($order->is_test) {
            abort(404);
        }

        if ($order->wallet_reseller_id === null) {
            throw ValidationException::withMessages([
                'order' => ['This order was not placed against a Reseller wallet.'],
            ]);
        }

        if (! $order->delivery_status->isCompensable()) {
            throw ValidationException::withMessages([
                'order' => ['A wallet refund can only be issued for an order with a failed or partial delivery.'],
            ]);
        }

        try {
            $settlement->settle($order, $request->user()->id);
        } catch (OrderFulfillmentException|UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'order' => ['This order has already been compensated (voucher issued/restored or wallet refunded).'],
            ]);
        }

        return $this->orderDetailResponse($order->fresh());
    }

    /** Null when no amount is derivable (a leg without a frozen price) — settle() refuses those too. */
    private function compensationPreview(Order $order): ?array
    {
        try {
            return app(OrderSettlementService::class)->preview($order);
        } catch (OrderFulfillmentException) {
            return null;
        }
    }

    /**
     * The one shape every order-detail response returns — show() and
     * every mutating action that hands back the updated order
     * (markDelivered, refundToWallet) all funnel through here so they
     * can never drift apart on which relations/fields the frontend's
     * `OrderDetail` type expects (the exact bug markDelivered()'s own
     * doc comment already records once).
     */
    private function orderDetailResponse(Order $order): JsonResponse
    {
        $order->load([
            'game', 'package', 'supplier', 'affiliate', 'voucher', 'voucherRedemption',
            // ADR-102 decision 11 (a) — the voucher this order was PAID
            // WITH, distinct from `voucher` above (the compensation
            // voucher issued because this order failed). Powers the
            // Order Detail "Voucher Used to Pay" refund-information card.
            'paidWithVoucher',
            // ADR-118 V18: the KOL code behind `promo_discount_sen`.
            'promoCode:id,code',
            'attributedPromoCode:id,code,campaign_id',
            'attributedPromoCode.campaign:id,name',
            // ADR-073 decision 7: which Reseller (wallet) account placed
            // this order, if any — the admin detail screen swaps "Issue
            // Voucher" for "Refund to Wallet" when this is set.
            'walletReseller:id,business_name',
            // ADR-027 Phase 6: the member (if any) this order priced
            // against — email + tier name, so admin can see who and
            // which plan without a separate lookup. Note this
            // membership's own email can genuinely differ from the
            // order's own customer_email (identity comes from the
            // session token, not the checkout contact form).
            'membership.membershipPlan',
            // ADR-141 decision 27: the card's week, dealt cut and upsize flag for the Night Market block.
            'nightMarketCard:id,week_key,cut_permille,is_upsize',
            // ADR-017 decision #4: "Delivery Logs" — every resend
            // attempt, most recent first, alongside the package it
            // actually used (may differ from the order's own).
            'resendAttempts' => fn ($query) => $query->with('package:id,name')->latest(),
            // ADR-094 decision 12 (2026-09-15 Phase 4): empty for every
            // ordinary single-supplier order — populated only for a
            // combo order, one row per real outbound supplier call,
            // for the detail screen's leg-breakdown table.
            // supplier_package_ref (2026-09-16 addendum): the leg
            // breakdown's own "Supplier Ref" column is the leg's
            // supplier_reference (the supplier's transaction/response
            // id), which doesn't tell admin WHICH product SKU was
            // submitted for that leg — real gap when two components
            // share a denomination across suppliers.
            // ADR-111 addendum: cost_price added — Order::costBasis()/
            // effectiveCostPriceSen() need each leg's live catalog cost
            // as the fallback figure alongside its own real_cost_price_sen.
            'deliveryLegs.componentPackage:id,name,denomination,standard_selling_price,supplier_package_ref,cost_price',
            'deliveryLegs.supplier:id,name',
            // ADR-116 decision 9: every WhatsApp message sent (or not) to the
            // customer about this order, so the admin knows when to step in.
            'customerNotifications' => fn ($query) => $query->select(['id', 'order_id', 'session', 'event', 'phone', 'chat_id', 'status', 'attempts', 'error', 'sent_at', 'created_at'])->oldest(),
            // ADR-116 2026-12-06 addendum, decision 12 (Q21): the payment receipt email's status.
            'paymentReceipt:id,order_id,email,after_failure,status,attempts,error,sent_at,created_at',
        ]);

        // §16 item 84: the Refund cards show `display_status` (expiry is `expires_at` alone).
        $order->voucher?->append('display_status');
        $order->paidWithVoucher?->append('display_status');

        // ADR-116 2026-11-03 addendum decision 8: a chat now tied to a phone shows it.
        $chatIds = $order->customerNotifications->pluck('chat_id')->filter()->unique();
        $verified = $chatIds->isEmpty() ? collect() : WhatsappContact::query()->whereIn('chat_id', $chatIds)->whereNotNull('phone')->pluck('phone', 'chat_id');
        $order->customerNotifications->each(fn ($row) => $row->setAttribute('verified_phone', $row->chat_id !== null ? $verified->get($row->chat_id) : null));

        return response()->json([
            ...$order->toArray(),
            // ADR-073 decision 7: computed, not a stored column — lets
            // the frontend disable/hide the Refund to Wallet button on
            // a fresh page load too, not just right after a successful
            // action in the same session.
            'wallet_refunded' => $order->isAlreadyRefundedToWallet(),
            // ADR-022 multi-gateway review addendum, decision 13: which gateway took the payment, by name.
            'payment_gateway_name' => $order->payment_gateway !== null ? app(PaymentGatewayFactory::class)->displayName($order->payment_gateway) : null,
            'payment_channel_label' => PaymentMethod::paidThroughLabel(PaymentMethod::channelIndex(), $order->channel_code, $order->payment_method) ?? PaymentMethod::orderMethodLabel($order->payment_method),
            // ADR-154 decision 28: a foreign order's money as the customer paid it (the RM columns are its MYR book),
            // and what the gateway paid for it with its FX difference once settled. Null for a Malaysian order.
            'charge' => $order->currency === 'MYR' ? null : array_map(Money::format(...), $order->chargeMoney()),
            'settlement' => SettledTransaction::forOrders([$order->id])[$order->id] ?? null,
            // ADR-124: the customer's game login, never a secret value
            // (those come only from OrderCredentialController::reveal()).
            'customer_login' => OrderCredential::query()->where('order_id', $order->id)->first()?->adminSummary(),
            // ADR-125 decisions 8/42 + 47: drives the Manual Queue actions
            // and hides "Check from Supplier" for a supplier with no API.
            'is_manual_supplier' => $order->supplier !== null && ! $order->supplier->isApiBacked(),
            // ADR-102 decision 11 (b) — the underlying LedgerEntry's own
            // amount/created_at, not just the boolean above: the "Wallet
            // Refund" card needs to show more than a yes/no.
            'wallet_refund' => ($entry = $order->walletRefundLedgerEntry()) !== null ? [
                'amount' => $entry->amount,
                'created_at' => $entry->created_at?->toISOString(),
            ] : null,
            // ADR-102 decision 12 — the same three badge booleans
            // index() computes via cheap correlated subqueries, mirrored
            // here from already-loaded relations/values (free — no
            // extra query) so OrderDetail (which extends the list's
            // shape) never has to special-case a field only present on
            // one of the two endpoints.
            'has_used_voucher' => $order->voucherRedemption !== null,
            'has_compensation_voucher' => $order->voucher !== null,
            'has_wallet_refund' => $entry !== null,
            // ADR-024 addendum (2026-09-17, restore-only) — the 4th
            // compensation badge: true once this order's own redemption
            // is 'restored', independent of has_compensation_voucher
            // (a full-cover-by-voucher order restores but mints no new
            // voucher, so that one alone would stay false forever).
            'has_voucher_restored' => $order->voucherRedemption?->status === 'restored',
            // ADR-094 decision 30 — gates Issue Voucher / Refund to Wallet;
            // the preview is the exact amount settle() would use.
            'compensable' => $compensable = $order->delivery_status->isCompensable() && ! $order->isAlreadyCompensated(),
            'compensation_preview' => $compensable ? $this->compensationPreview($order) : null,
            // ADR-026 addendum (2026-09-16), renamed by ADR-102 decision
            // 3/5 — drives the "Resending is unlikely to change this
            // outcome" warning next to the Resend Delivery button,
            // computed server-side so the frontend never hand-copies
            // Digiflazz's own rc table.
            'delivery_retry_unsafe_with_same_reference' => $order->deliveryRetryUnsafeWithSameReference(),
            // ADR-102 decision 3 — the SCOPED rule (non-combo: NeedsReview
            // only; combo: regardless of Failed/NeedsReview) that
            // actually disables the Resend/Retry button and requires a
            // logged override reason to proceed anyway.
            'resend_unsafe_to_override' => $order->resendUnsafeToOverride(),
            // ADR-103 decision 17: true with or without seeded legs, so the
            // panel never offers a plain order's actions on a combo.
            'is_combo' => $order->isCombo(),
            // ADR-102 2026-10-05 addendum, decisions 4/6 — a needs_review
            // order the supplier can safely be asked about: shows Check
            // from Supplier, and Confirm Failed asks the supplier first.
            'supplier_askable' => $order->delivery_status === DeliveryStatus::NeedsReview
                && SupplierDeliveryCheckService::canAskAboutNeedsReview($order),
            // ADR-107 decision 3, generalized by ADR-111 decision 7 — true
            // once ANY order (not just combo) delivered with a reconciled
            // negative platform_profit, or a material drift from the
            // pre-reconciliation estimate (never blocks delivery; this is
            // the after-the-fact visibility signal instead). Drives the
            // Order Detail "Profit Adjusted" info card.
            'profit_reconciled_flagged' => $order->hasReconciledProfitFlag(),
            // ADR-102 2026-11-15 addendum: supplier results that arrived after
            // the order or a combo leg was final. Drives the Order Detail
            // banner and the warning in the settle and resend modals.
            'late_supplier_results' => $order->lateSupplierResults()->with('leg:id,leg_number')->orderBy('id')->get()
                ->map(fn (LateSupplierResult $r) => [
                    'outcome' => $r->outcome->value,
                    'leg_id' => $r->order_delivery_leg_id,
                    'leg_number' => $r->leg?->leg_number,
                    'supplier_reference' => $r->supplier_reference,
                    'created_at' => $r->created_at?->toISOString(),
                ])->all(),
            // ADR-108 2026-10-04 addendum — what the ledger holds for this
            // order (null: earned nothing). platform_profit/affiliate_profit
            // above stay the expected figures.
            'earned_profit' => $order->earnedProfit(),
            // ADR-102 2026-12-01 addendum: shows Reopen on the late-result banner.
            'reopenable_after_late_failure' => $order->delivery_status === DeliveryStatus::Delivered
                && ! $order->isCombo()
                && LateFailureReopenService::evidence($order) !== null,
            // ADR-102 2026-12-01 combo addendum (C5): the legs Reopen shows on.
            'reopenable_leg_ids' => $order->isCombo() ? LateFailureReopenService::reopenableLegIds($order) : [],
            // ADR-111 addendum — one "Cost Price" figure, not two
            // competing columns (raw `cost_price` catalog snapshot vs
            // `real_cost_price_sen`): whichever cost actually went into
            // the currently-stored `platform_profit`, plus a basis label
            // so the figure is never ambiguous to read. Reverse-calculate
            // Selling Price − Cost Price − Affiliate Profit and it always
            // equals Platform Profit.
            'effective_cost_price' => $order->effectiveCostPriceSen(),
            'cost_basis' => $order->costBasis(),
            // ADR-106 2026-11-02 addendum: Delivery Logs' "Cost vs checkout", per delivered unit.
            'cost_vs_checkout' => $order->costVsCheckout(),
            // ADR-134 decision 13: the rate that cost is at — `market` (before ADR-134) or `landed` (what the deposit cost).
            'cost_rate' => $order->cost_rate,
            // ADR-126 decisions 10, 16: the Joki card — what was bought, who
            // has it, every Assign and progress update, and the rank model
            // for the progress picker.
            'joki' => $order->isJoki() ? $this->jokiDetail($order) : null,
        ]);
    }

    /** @return array<string, mixed> */
    private function jokiDetail(Order $order): array
    {
        $joki = $order->jokiOrder;

        return [
            'from_rank' => $joki?->from_rank,
            'to_rank' => $joki?->to_rank,
            'current_rank' => $joki?->current_rank,
            'current_rank_at' => $joki?->current_rank_at?->toISOString(),
            'is_express' => (bool) $joki?->is_express,
            'role' => $joki?->role,
            'hero_request' => $joki?->hero_request,
            'play_window' => $joki?->play_window,
            'payout_share_pct' => $joki?->payout_share_pct,
            'is_with_penjoki' => (bool) $order->supplier?->isPenjoki(),
            'assignments' => $order->jokiAssignments()->with(['fromSupplier:id,name', 'toSupplier:id,name'])->get()->map(fn (JokiAssignment $a) => [
                'from' => $a->fromSupplier?->name,
                'to' => $a->toSupplier?->name,
                'by' => $a->assigned_by,
                'at' => $a->created_at?->toISOString(),
            ]),
            'progress' => JokiProgressUpdate::query()->where('order_id', $order->id)->oldest('id')->get()->map(fn (JokiProgressUpdate $u) => [
                'rank' => $u->rank['label'] ?? null,
                'by' => $u->actor,
                'channel' => $u->channel,
                'at' => $u->created_at?->toISOString(),
            ]),
            'tiers' => JokiTier::query()->orderBy('sort_order')->get(['id', 'name', 'kind', 'divisions', 'stars_per_division', 'mythic_from_stars']),
        ];
    }
}
