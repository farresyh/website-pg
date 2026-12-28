<?php

namespace App\Mcp\Tools;

use App\Models\Order;
use App\Services\Order\DeliveryStatus;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('Paid orders that are not finished: needs review, failed or partly delivered and not yet compensated, or still pending/processing. An order already made good (voucher or wallet refund) is left out. Newest first, 100 a page.')]
class OrdersNeedingAttention extends AdminTool
{
    private const STATUSES = [DeliveryStatus::NeedsReview, DeliveryStatus::Failed, DeliveryStatus::PartiallyDelivered, DeliveryStatus::Pending, DeliveryStatus::Processing, DeliveryStatus::NotStarted];

    protected function answer(Request $request): array
    {
        $input = $request->validate([
            'status' => ['nullable', 'in:'.implode(',', array_map(fn ($s) => $s->value, self::STATUSES))],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $statuses = isset($input['status']) ? [$input['status']] : array_map(fn ($s) => $s->value, self::STATUSES);

        $page = Order::query()->paidAndReal()->with(['game', 'package', 'supplier'])
            ->whereIn('delivery_status', $statuses)
            ->whereNot(fn (Builder $q) => $q->compensated())
            ->orderByDesc('paid_at')->orderByDesc('id')
            ->paginate(100, page: (int) ($input['page'] ?? 1));

        return [
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'orders' => $page->getCollection()->map(OrderSummary::of(...))->all(),
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(array_map(fn ($s) => $s->value, self::STATUSES))->description('Only this delivery status.'),
            'page' => $schema->integer(),
        ];
    }
}
