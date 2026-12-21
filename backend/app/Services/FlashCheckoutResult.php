<?php

namespace App\Services;

use App\Models\Order;

final readonly class FlashCheckoutResult
{
    public function __construct(
        public Order $order,
        public bool $created,
    ) {}
}
