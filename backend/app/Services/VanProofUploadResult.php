<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderVanAssignment;
use App\Models\OrderVanExecutionEvent;
use App\Models\OrderVanExecutionState;

final readonly class VanProofUploadResult
{
    public function __construct(
        public OrderVanAssignment $assignment,
        public OrderVanExecutionState $state,
        public Order $order,
        public OrderVanExecutionEvent $event,
        public bool $replayed,
    ) {}
}
