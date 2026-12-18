<?php

namespace App\Mcp\Tools;

use App\Models\Order;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('One order by its order number (e.g. PG-FK4E5SY1HGA2): status, payment, game, package, supplier and money in MYR sen. Customer contact is masked; a login order shows only a masked login.')]
class GetOrder extends AdminTool
{
    protected function answer(Request $request): array
    {
        $number = strtoupper(trim((string) $request->validate(['order_number' => ['required', 'string', 'max:40']])['order_number']));
        $order = Order::query()->with(['game', 'package', 'supplier'])->where('order_number', $number)->first()
            ?? throw new ToolRefusal("No order {$number}.");

        return OrderSummary::of($order);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['order_number' => $schema->string()->required()];
    }
}
