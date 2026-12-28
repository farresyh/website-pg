<?php

namespace App\Http\Controllers\Middleware;

use App\Http\Controllers\Controller;
use App\Http\Requests\ConfirmOrderDeliveryFailedRequest;
use App\Http\Requests\MarkOrderDeliveredRequest;
use App\Http\Requests\Middleware\CreateSandboxOrderRequest;
use App\Http\Requests\Middleware\ReplaySandboxOrderRequest;
use App\Models\Order;
use App\Models\Package;
use App\Models\Reseller;
use App\Services\Fulfillment\OrderFulfillmentException;
use App\Services\Fulfillment\OrderFulfillmentService;
use App\Services\Fulfillment\OrderResendService;
use App\Services\Fulfillment\OrderSettlementService;
use App\Services\Ledger\InsufficientBalanceException;
use App\Services\Order\AdminOrderDetail;
use App\Services\Order\DeliveryStatus;
use App\Services\Reseller\NoResellerTierAssignedException;
use App\Services\Reseller\ResellerInactiveException;
use App\Services\Sandbox\SandboxOrderService;
use App\Services\Sandbox\SandboxScenario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The admin sandbox (ADR-018, on the ADR-160 engine): places a test order
 * with a chosen scenario and plays it through the services a real order
 * uses. Every action refuses a real order; Admin\OrderController refuses a
 * test one.
 */
class SandboxOrderController extends Controller
{
    public function __construct(
        private readonly SandboxOrderService $sandbox,
        private readonly AdminOrderDetail $detail,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Order::query()->where('is_test', true)
            ->with(['game:id,name', 'package:id,name', 'walletReseller:id,business_name', 'sandbox:id,order_id,scenario']);

        if ($search = $request->query('search')) {
            $query->where('order_number', 'like', "%{$search}%");
        }

        return response()->json(
            $query->orderByDesc('created_at')->orderByDesc('id')->paginate(25)->withQueryString(),
        );
    }

    public function show(Order $order): JsonResponse
    {
        $this->assertTestOrder($order);

        return $this->detailOf($order);
    }

    public function store(CreateSandboxOrderRequest $request): JsonResponse
    {
        $reseller = $request->validated('reseller_id') === null ? null : Reseller::query()->findOrFail($request->validated('reseller_id'));

        try {
            $order = $this->sandbox->place(
                Package::query()->findOrFail($request->validated('package_id')),
                SandboxScenario::from($request->validated('scenario')),
                $reseller,
                $request->validated('player_id') ?? 'sandbox-player',
                $request->validated('server_id'),
            );
        } catch (InsufficientBalanceException) {
            throw $this->refused('reseller_id', 'The test balance of this reseller is too low for this package.');
        } catch (NoResellerTierAssignedException) {
            throw $this->refused('reseller_id', 'This reseller has no tier, so it has no price.');
        } catch (ResellerInactiveException) {
            throw $this->refused('reseller_id', 'This reseller is switched off.');
        }

        return $this->detailOf($order)->setStatusCode(201);
    }

    /** Plays the next step now, not at the next sweep. */
    public function advance(Order $order): JsonResponse
    {
        $this->assertTestOrder($order);

        return $this->detailOf($this->sandbox->advance($order));
    }

    public function replay(ReplaySandboxOrderRequest $request, Order $order): JsonResponse
    {
        $this->assertTestOrder($order);

        return $this->detailOf($this->sandbox->replay(
            $order,
            SandboxScenario::from($request->validated('scenario')),
            $request->validated('package_id') === null ? null : Package::query()->findOrFail($request->validated('package_id')),
            $request->validated('override_reason'),
            $request->user()->name,
        ));
    }

    /** ADR-105 2026-10-06 decision 15: the packages this order can be sent again as. */
    public function resendOptions(Order $order, OrderResendService $resend): JsonResponse
    {
        $this->assertTestOrder($order);

        return response()->json(['data' => $resend->options($order)]);
    }

    /** The admin's Refund to Wallet, into the test balance. */
    public function refund(Request $request, Order $order, OrderSettlementService $settlement): JsonResponse
    {
        $this->assertTestOrder($order);

        try {
            $settlement->settle($order, $request->user()->id, 'Sandbox: refunded by an admin');
        } catch (OrderFulfillmentException $e) {
            throw $this->refused('delivery_status', $e->getMessage());
        }

        return $this->detailOf($order->fresh());
    }

    /** ADR-026 decision 4a on a test order. */
    public function markDelivered(MarkOrderDeliveredRequest $request, Order $order, OrderFulfillmentService $fulfillment): JsonResponse
    {
        $this->assertNeedsReview($order);

        // Same rule as the real screen: one answer cannot stand for every part of a combo.
        if ($order->isCombo()) {
            throw $this->refused('delivery_status', 'A combo is resolved part by part. Send it again instead.');
        }

        return $this->detailOf($fulfillment->markDeliveredManually(
            $order,
            $request->validated('supplier_ref'),
            (float) $request->validated('supplier_price'),
            $request->validated('note'),
            $request->user()->name,
        )->fresh());
    }

    /** ADR-026 addendum (2026-09-16) on a test order. */
    public function confirmFailed(ConfirmOrderDeliveryFailedRequest $request, Order $order, OrderFulfillmentService $fulfillment): JsonResponse
    {
        $this->assertNeedsReview($order);

        return $this->detailOf($fulfillment->confirmDeliveryFailed(
            $order,
            $request->validated('note'),
            $request->user()->name,
        )->fresh());
    }

    /** Legs, attempts and the scenario go with it (foreign keys). Test balance entries stay. */
    public function destroy(Order $order): JsonResponse
    {
        $this->assertTestOrder($order);

        $order->delete();

        return response()->json(['message' => 'Test order deleted.']);
    }

    /** Ours only: a partner's own test orders (ADR-161) stay for their 30 days. */
    public function destroyAll(): JsonResponse
    {
        $count = Order::query()->where('is_test', true)->whereNot(fn ($q) => $q->partnerTest())->delete();

        return response()->json(['message' => "Deleted {$count} test order(s)."]);
    }

    /** The admin order detail, plus what this test order plays and what it is waiting for. */
    private function detailOf(Order $order): JsonResponse
    {
        $response = $this->detail->response($order);

        return $response->setData([
            ...$response->getData(true),
            'sandbox' => [
                'scenario' => $order->sandbox?->scenario->value,
                'next_step' => $this->sandbox->nextStep($order)?->value,
            ],
        ]);
    }

    private function assertNeedsReview(Order $order): void
    {
        $this->assertTestOrder($order);

        if ($order->delivery_status !== DeliveryStatus::NeedsReview) {
            throw $this->refused('delivery_status', 'Only a test order that needs review can be resolved this way.');
        }
    }

    /** Route-model binding knows only the id: this is what keeps a real order out. */
    private function assertTestOrder(Order $order): void
    {
        abort_unless($order->is_test, 404);
    }

    private function refused(string $field, string $message): ValidationException
    {
        return ValidationException::withMessages([$field => [$message]]);
    }
}
