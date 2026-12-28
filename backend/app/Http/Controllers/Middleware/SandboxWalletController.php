<?php

namespace App\Http\Controllers\Middleware;

use App\Http\Controllers\Controller;
use App\Models\Reseller;
use App\Services\Sandbox\SandboxWallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** ADR-160 decision 3: the play money of each reseller. Never its real wallet. */
class SandboxWalletController extends Controller
{
    public function __construct(private readonly SandboxWallet $wallet) {}

    public function index(): JsonResponse
    {
        $resellers = Reseller::query()->with('tier:id,name')->orderBy('business_name')->get(['id', 'business_name', 'reseller_tier_id', 'is_active']);
        $balances = $this->wallet->balances($resellers->modelKeys());

        return response()->json(['data' => $resellers->map(fn (Reseller $reseller) => [
            'id' => $reseller->id,
            'business_name' => $reseller->business_name,
            'tier_name' => $reseller->tier?->name,
            'is_active' => $reseller->is_active,
            'test_balance_sen' => $balances[$reseller->id],
        ])]);
    }

    public function update(Request $request, Reseller $reseller): JsonResponse
    {
        $validated = $request->validate(['balance_sen' => ['required', 'integer', 'min:0', 'max:'.SandboxWallet::MAX_BALANCE_SEN]]);

        $this->wallet->setBalance($reseller, $validated['balance_sen'], $request->user()->id);

        return response()->json(['test_balance_sen' => $this->wallet->balance($reseller)]);
    }
}
