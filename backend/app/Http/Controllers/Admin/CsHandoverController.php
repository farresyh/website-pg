<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\LinkWhatsAppGroupRequest;
use App\Http\Requests\Admin\UpdateResellerStatusRequest;
use App\Models\CsHandover;
use App\Models\WhatsAppGroup;
use App\Services\WhatsApp\WhatsAppGroupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * ADR-136 2026-12-26 addendum, decisions 8 and 9, super_admin only: the chats
 * handed to staff (read only; staff close one by replying to the customer)
 * and the CS Staff WhatsApp group.
 */
class CsHandoverController extends Controller
{
    public function __construct(private readonly WhatsAppGroupService $groups) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate(['status' => ['nullable', 'in:open,closed'], 'page' => ['nullable', 'integer', 'min:1']]);

        $page = CsHandover::query()
            ->with('affiliate:id,business_name')
            // Waiting ones oldest first: the longest wait is the most urgent.
            ->when($request->query('status') === 'closed', fn ($q) => $q->whereNotNull('closed_at')->latest('closed_at'), fn ($q) => $q->open()->oldest('opened_at'))
            ->paginate(25);

        return response()->json([
            'data' => collect($page->items())->map(fn (CsHandover $h) => $h->only([
                'id', 'reason', 'order_number', 'customer_name', 'phone_last4', 'summary', 'opened_at', 'reminded_at', 'closed_at', 'closed_by',
            ]) + ['brand' => $h->affiliate?->business_name]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function groups(): JsonResponse
    {
        return response()->json(
            WhatsAppGroup::query()->where('owner_type', WhatsAppGroup::OWNER_CS_STAFF)->orderByDesc('is_active')->latest()->get()
                ->map(fn (WhatsAppGroup $group) => $this->publicGroup($group))
        );
    }

    public function linkGroup(LinkWhatsAppGroupRequest $request): JsonResponse
    {
        $group = $this->groups->linkCsStaff($request->validated('whatsapp_group_id'));

        Log::info('CS Staff WhatsApp group linked', ['whatsapp_group_id' => $group->whatsapp_group_id]);

        return response()->json($this->publicGroup($group), 201);
    }

    public function updateGroupStatus(UpdateResellerStatusRequest $request, WhatsAppGroup $group): JsonResponse
    {
        abort_unless($group->owner_type === WhatsAppGroup::OWNER_CS_STAFF, 404);

        $isActive = $request->validated('is_active');
        $isActive ? $this->groups->reactivate($group) : $this->groups->unlink($group);

        Log::info('CS Staff WhatsApp group status changed', ['whatsapp_group_id' => $group->whatsapp_group_id, 'is_active' => $isActive]);

        return response()->json($this->publicGroup($group->fresh()));
    }

    /** @return array<string, mixed> */
    private function publicGroup(WhatsAppGroup $group): array
    {
        return [
            'id' => $group->id,
            'whatsapp_group_id' => $group->whatsapp_group_id,
            'is_active' => $group->is_active,
            'created_at' => $group->created_at?->toIso8601String(),
        ];
    }
}
