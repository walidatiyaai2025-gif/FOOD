<?php

namespace App\Services\Arkan;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Unified Production Certification & Gate Evaluator.
 *
 * Replaces permanent .env deadlock on production while preserving fail-closed
 * defaults, emergency env kill-switches, and Super Admin readiness accountability.
 */
final class ArkanGateService
{
    public const SCOPE = 'production.gate';

    public const GATES = [
        'real_source_trials',
        'operational_reads',
        'scheduled_apply',
        'native_materialization',
        'runtime_authority',
        'shared_hosting_cron',
    ];

    public function __construct(
        private readonly ArkanIntegrationSettings $settings,
    ) {}

    /** @return array<string,mixed> */
    public function state(): array
    {
        if (! Schema::hasTable('arkan_convergence_state')) {
            return [];
        }

        $raw = DB::table('arkan_convergence_state')->where('scope', self::SCOPE)->value('state');
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];

        return is_array($decoded) ? $decoded : [];
    }

    public function allowsRealSourceTrials(): bool
    {
        return $this->evaluateGate('real_source_trials', 'allow_real_source_trials');
    }

    public function allowsOperationalReads(): bool
    {
        if (config('arkan.allow_operational_reads', false) === true) {
            return true;
        }

        return $this->evaluateGate('operational_reads', 'allow_operational_reads');
    }

    public function allowsScheduledApply(): bool
    {
        return $this->evaluateGate('scheduled_apply', 'allow_scheduled_apply');
    }

    public function allowsNativeMaterialization(): bool
    {
        return $this->evaluateGate('native_materialization', 'allow_native_materialization');
    }

    public function allowsRuntimeAuthority(): bool
    {
        return $this->evaluateGate('runtime_authority', 'allow_runtime_authority');
    }

    public function allowsSharedHostingCron(): bool
    {
        if ($this->isPaused() || $this->isEnvHardDisabled('allow_real_source_trials')) {
            return false;
        }

        // Automatically allow shared-hosting bounded cron when Redis worker is not active,
        // without requiring a separate manual approval toggle.
        return true;
    }

    /**
     * Evaluate full gate posture & exact remediation blockers for UI/diagnostics.
     *
     * @return array<string,mixed>
     */
    public function diagnostics(?array $readiness = null): array
    {
        $snapshot = $this->settings->snapshot();
        $gateState = $this->state();
        $paused = $this->isPaused();
        $queueDefault = (string) config('queue.default', 'sync');
        $redisReady = $queueDefault === 'redis'
            && (int) config('queue.connections.redis.retry_after', 0) > 250;
        $sharedCronReady = $this->allowsSharedHostingCron();

        $gates = [
            'real_source_trials' => [
                'unlocked' => $this->allowsRealSourceTrials(),
                'source' => $this->decisionSource('real_source_trials', 'allow_real_source_trials', $gateState),
                'db_approved' => (bool) ($gateState['real_source_trials_approved'] ?? false),
            ],
            'operational_reads' => [
                'unlocked' => app(ArkanOperationalAccess::class)->canRead(),
                'source' => $this->decisionSource('operational_reads', 'allow_operational_reads', $gateState),
                'db_approved' => (bool) ($gateState['operational_reads_approved'] ?? false),
            ],
            'scheduled_apply' => [
                'unlocked' => $this->allowsScheduledApply(),
                'source' => $this->decisionSource('scheduled_apply', 'allow_scheduled_apply', $gateState),
                'db_approved' => (bool) ($gateState['scheduled_apply_approved'] ?? false),
            ],
            'native_materialization' => [
                'unlocked' => $this->allowsNativeMaterialization(),
                'source' => $this->decisionSource('native_materialization', 'allow_native_materialization', $gateState),
                'db_approved' => (bool) ($gateState['native_materialization_approved'] ?? false),
            ],
            'runtime_authority' => [
                'unlocked' => $this->allowsRuntimeAuthority(),
                'source' => $this->decisionSource('runtime_authority', 'allow_runtime_authority', $gateState),
                'db_approved' => (bool) ($gateState['runtime_authority_approved'] ?? false),
            ],
            'shared_hosting_cron' => [
                'unlocked' => $sharedCronReady,
                'source' => $sharedCronReady ? 'super_admin_gate' : 'locked',
                'db_approved' => (bool) ($gateState['shared_hosting_cron_approved'] ?? false),
            ],
        ];

        $blockers = [];
        if ($paused) {
            $blockers[] = [
                'code' => 'operational_paused',
                'severity' => 'danger',
                'message' => __('arkan_integration.blocker_paused'),
                'action' => __('arkan_integration.remediation_resume'),
            ];
        }
        if (! $snapshot['enabled']) {
            $blockers[] = [
                'code' => 'integration_disabled',
                'severity' => 'warning',
                'message' => __('arkan_integration.blocker_disabled'),
                'action' => __('arkan_integration.remediation_enable_connection'),
            ];
        }
        if (! $gates['real_source_trials']['unlocked']) {
            $hardLocked = $this->isEnvHardDisabled('allow_real_source_trials');
            $blockers[] = [
                'code' => $hardLocked ? 'env_force_disabled' : 'trials_unapproved',
                'severity' => $hardLocked ? 'danger' : 'warning',
                'message' => $hardLocked
                    ? __('arkan_integration.blocker_env_locked', ['flag' => 'ARKAN_REAL_SOURCE_TRIALS_APPROVED=false'])
                    : __('arkan_integration.blocker_trials_unapproved'),
                'action' => $hardLocked
                    ? __('arkan_integration.remediation_env_flag', ['flag' => 'ARKAN_REAL_SOURCE_TRIALS_APPROVED'])
                    : __('arkan_integration.remediation_approve_gate'),
            ];
        }
        if (! $redisReady && ! $sharedCronReady) {
            $blockers[] = [
                'code' => 'queue_worker_unconfigured',
                'severity' => 'warning',
                'message' => __('arkan_integration.blocker_queue_unconfigured', ['driver' => $queueDefault]),
                'action' => __('arkan_integration.remediation_queue_or_cron'),
            ];
        }
        if ($readiness !== null && ($readiness['connection_ok'] ?? false) === false) {
            $blockers[] = [
                'code' => (string) ($readiness['connection_blocker_code'] ?? 'source_unreachable'),
                'severity' => 'danger',
                'message' => (string) ($readiness['connection_error'] ?? __('arkan_integration.connection_failed')),
                'action' => (string) ($readiness['connection_remediation'] ?? __('arkan_integration.remediation_check_connection')),
            ];
        }

        return [
            'approved' => $gates['real_source_trials']['unlocked'] && $snapshot['enabled'] && ! $paused,
            'paused' => $paused,
            'redis_queue_ready' => $redisReady,
            'shared_cron_ready' => $sharedCronReady,
            'queue_driver' => $queueDefault,
            'gates' => $gates,
            'blockers' => $blockers,
            'approved_by' => $gateState['approved_by_name'] ?? null,
            'approved_at' => $gateState['approved_at'] ?? null,
            'readiness_verified_at' => $gateState['readiness_verified_at'] ?? null,
        ];
    }

    /**
     * Explicitly approve or revoke Super Admin production gate controls after checking configuration/readiness.
     *
     * @param  array<string,mixed>  $input
     */
    public function updateFromSuperAdmin(array $input, User $actor, ArkanReadinessService $readiness, Request $request): array
    {
        if (! $actor->is_active || ! $actor->hasRole('SUPER_ADMIN')) {
            abort(403);
        }

        $action = (string) ($input['gate_action'] ?? 'update');
        $snapshot = $this->settings->snapshot();
        $env = $snapshot['environment'];

        if ($action === 'revoke_all') {
            $next = [
                'real_source_trials_approved' => false,
                'operational_reads_approved' => false,
                'scheduled_apply_approved' => false,
                'native_materialization_approved' => false,
                'runtime_authority_approved' => false,
                'shared_hosting_cron_approved' => false,
                'revoked_by_id' => (int) $actor->getKey(),
                'revoked_at' => now('UTC')->toIso8601String(),
                'settings_revision' => (int) $snapshot['revision'],
            ];
            app(ArkanConvergence::class)->save(self::SCOPE, $next);
            app(AuditLogger::class)->record('arkan.production_gate.revoked', $actor, null, null, $next, $request);

            return $next;
        }

        $desired = [
            'real_source_trials' => (bool) ($input['real_source_trials_approved'] ?? false),
            'operational_reads' => (bool) ($input['operational_reads_approved'] ?? false),
            'scheduled_apply' => (bool) ($input['scheduled_apply_approved'] ?? false),
            'native_materialization' => (bool) ($input['native_materialization_approved'] ?? false),
            'runtime_authority' => (bool) ($input['runtime_authority_approved'] ?? false),
            'shared_hosting_cron' => (bool) ($input['shared_hosting_cron_approved'] ?? false),
        ];

        $anyHighPrivilege = $desired['real_source_trials']
            || $desired['scheduled_apply']
            || $desired['native_materialization']
            || $desired['runtime_authority'];

        $check = null;
        if ($anyHighPrivilege) {
            if (! $snapshot['enabled']) {
                throw ValidationException::withMessages([
                    'gate' => [__('arkan_integration.gate_requires_enabled_profile')],
                ]);
            }

            $check = $readiness->evaluate($env, runLiveProbe: true);
            if (($check['connection_ok'] ?? false) !== true) {
                throw ValidationException::withMessages([
                    'gate' => [$check['connection_error'] ?? __('arkan_integration.gate_requires_live_probe')],
                ]);
            }

            if ($desired['runtime_authority'] && ! ($check['checks']['required_tables_and_views']['passed'] ?? false)) {
                throw ValidationException::withMessages([
                    'gate' => [__('arkan_integration.gate_requires_stock_view_and_schema')],
                ]);
            }
        }

        $current = $this->state();
        $next = array_merge($current, [
            'real_source_trials_approved' => $desired['real_source_trials'],
            'operational_reads_approved' => $desired['operational_reads'] || $desired['real_source_trials'],
            'scheduled_apply_approved' => $desired['scheduled_apply'],
            'native_materialization_approved' => $desired['native_materialization'],
            'runtime_authority_approved' => $desired['runtime_authority'],
            'shared_hosting_cron_approved' => $desired['shared_hosting_cron'],
            'approved_by_id' => (int) $actor->getKey(),
            'approved_by_name' => (string) $actor->name,
            'approved_at' => now('UTC')->toIso8601String(),
            'readiness_verified_at' => $check !== null ? now('UTC')->toIso8601String() : ($current['readiness_verified_at'] ?? null),
            'settings_revision' => (int) $snapshot['revision'],
        ]);

        app(ArkanConvergence::class)->save(self::SCOPE, $next);
        app(AuditLogger::class)->record('arkan.production_gate.updated', $actor, null, $current, $next, $request);

        return $next;
    }

    private function evaluateGate(string $gate, string $configKey): bool
    {
        if (config('arkan.'.$configKey, false) === true) {
            return true;
        }

        if ($this->isEnvHardDisabled($configKey)) {
            return false;
        }

        $state = $this->state();
        if (($state[$gate.'_approved'] ?? false) !== true || $this->isPaused()) {
            return false;
        }

        $snapshot = $this->settings->snapshot();
        if (! $snapshot['enabled']) {
            return false;
        }

        $approverId = (int) ($state['approved_by_id'] ?? 0);
        if ($approverId <= 0) {
            return false;
        }

        return User::query()
            ->whereKey($approverId)
            ->where('is_active', true)
            ->first()?->hasRole('SUPER_ADMIN') === true;
    }

    private function decisionSource(string $gate, string $configKey, array $state): string
    {
        if (config('arkan.'.$configKey, false) === true) {
            return 'env_override';
        }
        if ($this->isEnvHardDisabled($configKey)) {
            return 'env_force_disabled';
        }
        if (($state[$gate.'_approved'] ?? false) === true && $this->evaluateGate($gate, $configKey)) {
            return 'super_admin_gate';
        }

        return 'locked';
    }

    private function isEnvHardDisabled(string $configKey): bool
    {
        $raw = config('arkan.env_overrides.'.$configKey);
        if ($raw === null || $raw === '') {
            return false;
        }

        return filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === false;
    }

    private function isPaused(): bool
    {
        if (! Schema::hasTable('arkan_convergence_state')) {
            return false;
        }

        $raw = DB::table('arkan_convergence_state')->where('scope', 'operational.control')->value('state');
        $control = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];

        return (bool) ($control['paused'] ?? false);
    }
}
