<?php

namespace App\Services\Supplier\Digiflazz;

use App\Models\SupplierProduct;
use App\Services\Supplier\RequestLog\DeveloperTestContext;
use App\Services\Supplier\SupplierOrderRequest;
use App\Services\Supplier\SupplierResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * ADR-054 2026-12-28 addendum: the only order the API tester can send. The
 * product, the number and `testing: true` are fixed here, whatever mode the
 * supplier is in, so nothing an admin types can buy a real product.
 */
final class DigiflazzTestOrders
{
    public const PRODUCT = 'xld10';

    public const REFERENCE_PATTERN = '/^DEVTEST-[0-9A-Z]{26}$/';

    /** Digiflazz asks not to repeat a transaction within a minute (ADR-030). */
    private const REPEAT_SECONDS = 60;

    /** @param  ?DigiflazzAdapter  $adapter  in testing mode, on the development key, outside the order circuit breaker; null while that key is not set */
    public function __construct(private readonly ?DigiflazzAdapter $adapter) {}

    /**
     * @param  ?string  $reference  of an earlier test order, to ask for its answer again; null sends a new one
     *
     * @throws DigiflazzTestOrderRefused before anything is sent
     */
    public function send(DigiflazzTestCase $case, ?string $reference = null): DigiflazzTestOrderResult
    {
        // Digiflazz refuses a test order signed with the production key.
        if ($this->adapter === null) {
            throw new DigiflazzTestOrderRefused('Add the Development Key under Suppliers, Digiflazz, Edit first. Digiflazz does not accept a test order with the production key.');
        }

        // A buyer names their own codes. If ours ever has this one, a `testing` flag
        // Digiflazz ignored would buy it; while it has not, there is nothing to buy.
        if (SupplierProduct::query()->where('external_ref', self::PRODUCT)->whereHas('supplier', fn ($q) => $q->where('driver', 'digiflazz'))->exists()) {
            throw new DigiflazzTestOrderRefused('Our Digiflazz catalog has a real product with the test code '.self::PRODUCT.', so a test order could buy it. Rename or remove that code first.');
        }

        $isRepeat = $reference !== null;
        $reference ??= 'DEVTEST-'.Str::ulid();

        if (! Cache::add("digiflazz-test-order:{$reference}", true, self::REPEAT_SECONDS)) {
            throw new DigiflazzTestOrderRefused('Digiflazz allows one question a minute about the same order. Wait a moment and ask again.');
        }

        return new DigiflazzTestOrderResult($reference, DeveloperTestContext::runIn(fn (): SupplierResponse => $this->adapter->createOrder(new SupplierOrderRequest(
            productRef: self::PRODUCT,
            referenceNumber: $reference,
            playerId: $case->customerNo(),
            resubmit: $isRepeat,
        ))));
    }
}
