<?php

use App\Providers\AdminMcpServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\PaymentServiceProvider;
use App\Providers\PlayerValidationServiceProvider;
use App\Providers\RateLimitServiceProvider;
use App\Providers\SupplierServiceProvider;

return [
    AppServiceProvider::class,
    SupplierServiceProvider::class,
    PaymentServiceProvider::class,
    PlayerValidationServiceProvider::class,
    RateLimitServiceProvider::class,
    HorizonServiceProvider::class,
    AdminMcpServiceProvider::class,
];
