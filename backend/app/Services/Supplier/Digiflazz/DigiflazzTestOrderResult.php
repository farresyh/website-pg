<?php

namespace App\Services\Supplier\Digiflazz;

use App\Services\Supplier\SupplierResponse;

final readonly class DigiflazzTestOrderResult
{
    public function __construct(public string $reference, public SupplierResponse $response) {}
}
