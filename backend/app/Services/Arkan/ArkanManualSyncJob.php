<?php

namespace App\Services\Arkan;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class ArkanManualSyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 250;

    public function __construct(
        public readonly string $runId,
    ) {}

    public function handle(ArkanSyncCoordinator $coordinator): void
    {
        $coordinator->runQueued($this->runId);
    }
}
