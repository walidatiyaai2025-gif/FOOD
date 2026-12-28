<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Validation\ValidationException;

final class FulfillmentActorPolicy
{
    public const VAN = 'van';

    public const DRIVER = 'driver';

    /**
     * Primary actor for new orders. B2B uses the responsible driver first;
     * Van is only a fallback when no eligible driver is available.
     */
    public function actorForChannel(string $channel): string
    {
        return match (strtolower(trim($channel))) {
            'b2b', 'b2c' => self::DRIVER,
            default => throw ValidationException::withMessages([
                'channel' => ['Unsupported order channel for fulfillment.'],
            ]),
        };
    }

    public function fallbackActorForChannel(string $channel): ?string
    {
        return match (strtolower(trim($channel))) {
            'b2b' => self::VAN,
            'b2c' => null,
            default => throw ValidationException::withMessages([
                'channel' => ['Unsupported order channel for fulfillment.'],
            ]),
        };
    }

    /** @return list<string> */
    public function allowedActorsForChannel(string $channel): array
    {
        $primary = $this->actorForChannel($channel);
        $fallback = $this->fallbackActorForChannel($channel);

        return $fallback === null ? [$primary] : [$primary, $fallback];
    }

    public function assertOrderActor(Order $order, string $actor): void
    {
        $expected = $this->actorForChannel((string) $order->channel);
        $actual = strtolower(trim($actor));

        if ($actual !== $expected) {
            throw ValidationException::withMessages([
                'assignee_type' => [
                    sprintf(
                        'New %s orders must prefer %s; %s is fallback-only.',
                        strtolower((string) $order->channel),
                        $expected,
                        $actual === '' ? 'unknown' : $actual,
                    ),
                ],
            ]);
        }
    }

    public function assertManualDispatchActor(Order $order, string $actor): void
    {
        $channel = strtolower(trim((string) $order->channel));
        $actual = strtolower(trim($actor));
        $allowed = $this->allowedActorsForChannel($channel);

        if (! in_array($actual, $allowed, true)) {
            throw ValidationException::withMessages([
                'assignee_type' => [
                    sprintf(
                        'Order channel %s cannot be manually dispatched to %s.',
                        $channel,
                        $actual === '' ? 'unknown' : $actual,
                    ),
                ],
            ]);
        }
    }
}
