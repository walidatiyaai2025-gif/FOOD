<?php

namespace App\Services\Arkan;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ArkanScheduledSyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120, 300];

    public int $timeout = 250;

    public function __construct(
        public readonly int $scheduleId,
        public readonly string $token,
        public readonly int $settingsRevision,
    ) {}

    public function handle(
        ArkanSyncScheduleService $schedules,
        ArkanIntegrationSettings $settings,
        ArkanSyncCoordinator $coordinator,
    ): void {
        $schedule = DB::table('arkan_sync_schedules')->where('id', $this->scheduleId)->first();
        $state = $settings->snapshot();
        if ($schedule === null || $schedule->dispatch_token !== $this->token
            || $schedule->last_status !== 'queued'
            || (int) $state['revision'] !== $this->settingsRevision
            || ! $schedules->isAllowed($schedule, $state)) {
            return;
        }

        $claimed = DB::table('arkan_sync_schedules')
            ->where('id', $this->scheduleId)->where('dispatch_token', $this->token)
            ->where('last_status', 'queued')
            ->update(['last_status' => 'running', 'updated_at' => now()]);
        if ($claimed !== 1) {
            return;
        }

        $status = 'completed';
        $errorCode = null;
        $runId = null;
        $retryable = true;

        try {
            $resumeAfter = 0;
            if (is_string($schedule->last_run_id) && $schedule->last_run_id !== '') {
                $prevSummary = json_decode((string) (DB::table('arkan_sync_runs')->where('id', $schedule->last_run_id)->where('status', 'failed')->value('summary') ?? '{}'), true);
                $resumeAfter = max(0, (int) ($prevSummary['last_completed_cursor'] ?? 0));
            }
            $result = $coordinator->run(
                $schedule->domain,
                $schedule->environment,
                $schedule->mode,
                (int) $schedule->store_id,
                $schedule->catalog_id === null ? null : (int) $schedule->catalog_id,
                $schedule->unit_id === null ? null : (int) $schedule->unit_id,
                (int) $schedule->updated_by,
                (int) $schedule->id,
                $this->token,
                $resumeAfter,
            );
            $runId = $result['run_id'] ?? null;
        } catch (Throwable $exception) {
            $status = 'failed';
            $latestRun = DB::table('arkan_sync_runs')
                ->where('schedule_id', $this->scheduleId)
                ->orderByDesc('created_at')
                ->first(['id', 'error_code', 'summary']);
            $runId = $latestRun?->id;
            $classified = ArkanConnectionFailureClassifier::classify($exception->getMessage());
            $summary = $latestRun !== null ? json_decode((string) ($latestRun->summary ?? '{}'), true) : null;
            $failure = is_array($summary) ? ($summary['failure'] ?? null) : null;
            $errorCode = (string) ($latestRun?->error_code ?: ($classified['category'] ?: 'sync_failed'));
            $retryable = is_array($failure) && array_key_exists('retryable', $failure)
                ? (bool) $failure['retryable']
                : (bool) $classified['retryable'];

            Log::warning('Arkan scheduled synchronization halted.', [
                'schedule_id' => $this->scheduleId,
                'run_id' => $runId,
                'error_code' => $errorCode,
                'stage' => is_array($failure) ? ($failure['stage'] ?? 'unknown') : 'preflight',
                'correlation_id' => is_array($failure) ? ($failure['correlation_id'] ?? null) : null,
                'exception_type' => $exception::class,
                'sapi' => PHP_SAPI,
            ]);
        } finally {
            $nextDue = $status === 'completed'
                ? ArkanSyncScheduleService::nextDueAt(
                    $schedule->first_run_at, (int) $schedule->interval_minutes,
                )
                : ($retryable ? now()->addMinutes(max(5, (int) $schedule->interval_minutes)) : now()->addMinutes(30));

            DB::table('arkan_sync_schedules')
                ->where('id', $this->scheduleId)->where('dispatch_token', $this->token)
                ->update([
                    'last_status' => $status, 'last_error_code' => $errorCode,
                    'last_run_id' => $runId, 'last_finished_at' => now(),
                    'next_due_at' => $nextDue,
                    'updated_at' => now(),
                ]);
        }
    }
}
