<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Arkan\ArkanArabicRepairService;
use App\Services\Arkan\ArkanConvergence;
use App\Services\Arkan\ArkanDiagnosticReportService;
use App\Services\Arkan\ArkanGateService;
use App\Services\Arkan\ArkanImportWizardService;
use App\Services\Arkan\ArkanIntegrationSettings;
use App\Services\Arkan\ArkanManualSyncJob;
use App\Services\Arkan\ArkanOperationalAccess;
use App\Services\Arkan\ArkanOperationalSync;
use App\Services\Arkan\ArkanParityEngineService;
use App\Services\Arkan\ArkanReadinessService;
use App\Services\Arkan\ArkanReconciliationService;
use App\Services\Arkan\ArkanReferenceSync;
use App\Services\Arkan\ArkanReportRegistry;
use App\Services\Arkan\ArkanRuntimeOrchestrator;
use App\Services\Arkan\ArkanSourceFactory;
use App\Services\Arkan\ArkanSyncCoordinator;
use App\Services\Arkan\ArkanSyncScheduleService;
use App\Services\AuditLogger;
use App\Services\WholesalePrincipal;
use App\Support\AdminNavigation;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class ArkanIntegrationController extends Controller
{
    public const TABS = [
        'overview',
        'connection',
        'wizard',
        'schedules',
        'reconciliation',
        'customers',
        'catalog',
        'representatives',
        'reports',
        'data_integrity',
        'advanced',
        'discovery', // legacy alias mapped to advanced panel
    ];

    public function __construct(
        private readonly ArkanIntegrationSettings $settings,
        private readonly ArkanSourceFactory $sources,
        private readonly AdminNavigation $navigation,
        private readonly AuditLogger $audit,
        private readonly ArkanSyncCoordinator $coordinator,
        private readonly ArkanSyncScheduleService $schedules,
        private readonly ArkanGateService $gate,
        private readonly ArkanReadinessService $readinessService,
        private readonly ArkanImportWizardService $wizard,
        private readonly ArkanReconciliationService $reconciler,
        private readonly ArkanDiagnosticReportService $diagnostics,
    ) {}

    public function index(Request $request): View
    {
        $user = $this->authorizeSuperAdmin($request);
        App::setLocale(in_array($user->locale, ['ar', 'en'], true) ? $user->locale : 'ar');

        $requestedTab = (string) $request->query('tab', 'overview');
        $activeTab = in_array($requestedTab, self::TABS, true) ? $requestedTab : 'overview';

        $state = $this->settings->snapshot(is_string($request->query('environment'))
            ? $request->query('environment')
            : null);
        $env = $state['environment'];

        $schedulesQuery = DB::table('arkan_sync_schedules')
            ->join('stores', 'stores.id', '=', 'arkan_sync_schedules.store_id')
            ->select('arkan_sync_schedules.*', 'stores.name as store_name');
        $selectedSchedule = $request->integer('edit') > 0
            ? (clone $schedulesQuery)->where('arkan_sync_schedules.id', $request->integer('edit'))->first()
            : null;
        $schedules = $schedulesQuery
            ->orderBy('environment')->orderBy('domain')->orderBy('store_name')
            ->paginate(12, ['*'], 'schedule_page')->withQueryString();

        $runQuery = DB::table('arkan_sync_runs')
            ->leftJoin('stores', 'stores.id', '=', 'arkan_sync_runs.store_id')
            ->select('arkan_sync_runs.*', 'stores.name as store_name');
        $filters = $request->validate([
            'report_environment' => ['nullable', 'in:local,production'],
            'report_store' => ['nullable', 'integer', 'min:1'],
            'report_domain' => ['nullable', Rule::in(ArkanSyncScheduleService::DOMAINS)],
            'report_status' => ['nullable', 'in:running,completed,failed'],
            'report_from' => ['nullable', 'date_format:Y-m-d'],
            'report_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:report_from'],
        ]);
        if (! empty($filters['report_environment'])) {
            $runQuery->where('arkan_sync_runs.environment', $filters['report_environment']);
        }
        if (! empty($filters['report_store'])) {
            $runQuery->where('arkan_sync_runs.store_id', (int) $filters['report_store']);
        }
        if (! empty($filters['report_domain'])) {
            $runQuery->where('arkan_sync_runs.domain', $filters['report_domain']);
        }
        if (! empty($filters['report_status'])) {
            $runQuery->where('arkan_sync_runs.status', $filters['report_status']);
        }
        if (! empty($filters['report_from'])) {
            $runQuery->where('arkan_sync_runs.created_at', '>=',
                CarbonImmutable::parse($filters['report_from'].' 00:00:00', 'Asia/Kuwait')->utc());
        }
        if (! empty($filters['report_to'])) {
            $runQuery->where('arkan_sync_runs.created_at', '<=',
                CarbonImmutable::parse($filters['report_to'].' 23:59:59', 'Asia/Kuwait')->utc());
        }

        $reportCounts = (clone $runQuery)->select('arkan_sync_runs.status')
            ->selectRaw('COUNT(*) as run_count')->groupBy('arkan_sync_runs.status')
            ->pluck('run_count', 'status');
        $reportRuns = $runQuery->orderByDesc('arkan_sync_runs.created_at')
            ->paginate(15, ['*'], 'runs_page')->withQueryString();

        $readiness = $this->readinessService->evaluate($env, runLiveProbe: false);
        $gateDiagnostics = $this->gate->diagnostics($readiness);
        $operationalControl = $this->operationalSummary();
        $kpis = $this->buildKpis($env, $readiness, $gateDiagnostics, $operationalControl);

        $wizardRun = null;
        $previewCounts = [];
        if (in_array($activeTab, ['wizard', 'overview'], true)) {
            $wizardRun = $this->wizard->latestRun($env);
            $previewCounts = $this->wizard->computePreviewCounts($env);
        }

        $reconciliationReport = $this->reconciler->cachedReport($env);
        $reconciliationStale = $reconciliationReport === null || ! empty($reconciliationReport['stale']);

        $arabicRepair = app(ArkanArabicRepairService::class);
        $arabicRepairRun = $arabicRepair->latestRun($env);
        $arabicScan = $arabicRepair->cachedScan($env);
        $parityHistory = in_array($activeTab, ['overview', 'reconciliation'], true)
            ? app(ArkanParityEngineService::class)->historyComparison($env)
            : ['runs' => [], 'previous' => null, 'current' => null, 'discrepancy_delta' => 0];
        $parityActiveDiscrepancyCount = Schema::hasTable('arkan_reconciliation_discrepancies')
            ? DB::table('arkan_reconciliation_discrepancies')
                ->where('environment', $env)
                ->whereIn('lifecycle_status', ['new', 'persistent', 'reopened'])
                ->count()
            : null;
        $reportCoverage = ArkanReportRegistry::coverage();
        $canonicalWarehouses = $this->settings->mappedCanonicalWarehouses(app(WholesalePrincipal::class)->storeId());
        $canonicalWarehouseKey = $this->settings->canonicalWarehouseSourceKey();
        $canonicalWarehouseWarning = $canonicalWarehouseKey === ''
            || ! in_array($canonicalWarehouseKey, array_column($canonicalWarehouses, 'source_key'), true);

        return view('admin.arkan-integration', [
            'activeTab' => $activeTab,
            'scheduleOptions' => ArkanSyncScheduleService::INTERVALS,
            'schedules' => $schedules,
            'selectedSchedule' => $selectedSchedule,
            'reportCounts' => $reportCounts,
            'reportRuns' => $reportRuns,
            'user' => $user,
            'navGroups' => $this->navigation->groupsFor($user),
            'navContext' => 'administration_hub',
            'state' => $state,
            'readiness' => $readiness,
            'gateDiagnostics' => $gateDiagnostics,
            'kpis' => $kpis,
            'wizardRun' => $wizardRun,
            'wizardSteps' => ArkanImportWizardService::STEPS,
            'previewCounts' => $previewCounts,
            'reconciliationReport' => $reconciliationReport,
            'reconciliationStale' => $reconciliationStale,
            'parityActiveDiscrepancyCount' => $parityActiveDiscrepancyCount,
            'b2bStores' => DB::table('stores')
                ->join('store_types', 'store_types.id', '=', 'stores.store_type_id')
                ->where('store_types.code', 'B2B')
                ->select(['stores.id', 'stores.name'])->orderBy('stores.name')->get(),
            'catalogs' => DB::table('catalogs')->where('channel', 'b2b')
                ->where('is_migration_quarantine', false)->where('is_active', true)
                ->orderBy('name')->get(['id', 'store_id', 'name']),
            'units' => DB::table('units')->orderBy('name')->get(['id', 'name']),
            'latestRuns' => DB::table('arkan_sync_runs')->orderByDesc('created_at')
                ->limit(12)->get(),
            'representativeRows' => DB::table('arkan_sales_representatives')
                ->orderBy('name')->limit(50)->get(['id', 'source_key', 'name', 'code', 'is_active_at_import']),
            'assignmentRows' => DB::table('arkan_rep_assignment_events as history')
                ->join('b2b_customers', 'b2b_customers.id', '=', 'history.b2b_customer_id')
                ->leftJoin('arkan_sales_representatives as representatives',
                    'representatives.id', '=', 'history.representative_id')
                ->orderByDesc('history.id')->limit(25)->get([
                    'b2b_customers.name as customer_name',
                    'representatives.name as representative_name',
                    'history.sequence',
                    'history.observed_at',
                ]),
            'operationalControl' => $operationalControl,
            'arabicRepairRun' => $arabicRepairRun,
            'arabicScan' => $arabicScan,
            'parityHistory' => $parityHistory,
            'reportCoverage' => $reportCoverage,
            'canonicalWarehouses' => $canonicalWarehouses,
            'canonicalWarehouseKey' => $canonicalWarehouseKey,
            'canonicalWarehouseWarning' => $canonicalWarehouseWarning,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate([
            'environment' => ['required', 'in:local,production'],
            'mode' => ['required', 'in:direct_sql,connector_api'],
            'host' => ['nullable', 'string', 'max:160', 'regex:/^[A-Za-z0-9._\\\\-]+$/'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'database' => ['nullable', 'string', 'max:128', 'regex:/^[A-Za-z0-9_-]+$/'],
            'username' => ['nullable', 'string', 'max:128'],
            'password' => ['nullable', 'string', 'max:500'],
            'endpoint' => ['nullable', 'string', 'url', 'max:500'],
            'token' => ['nullable', 'string', 'max:500'],
            'trust_server_certificate' => ['sometimes', 'boolean'],
            'enabled' => ['sometimes', 'boolean'],
            'customers_enabled' => ['sometimes', 'boolean'],
            'products_enabled' => ['sometimes', 'boolean'],
            'representatives_enabled' => ['sometimes', 'boolean'],
            'assignments_enabled' => ['sometimes', 'boolean'],
            'price_authority_enabled' => ['sometimes', 'boolean'],
            'stock_authority_enabled' => ['sometimes', 'boolean'],
            'stock_allocation_percent' => ['sometimes', 'integer', 'between:0,100'],
            'canonical_warehouse_source_key' => ['nullable', 'string', 'max:128'],
            'integrated_b2b_offers_disabled' => ['sometimes', 'boolean'],
        ]);

        $selectedWarehouse = trim((string) ($input['canonical_warehouse_source_key'] ?? ''));
        if ($selectedWarehouse !== '') {
            $mappedKeys = array_column(
                $this->settings->mappedCanonicalWarehouses(app(WholesalePrincipal::class)->storeId()),
                'source_key',
            );
            if (! in_array($selectedWarehouse, $mappedKeys, true)) {
                throw ValidationException::withMessages([
                    'canonical_warehouse_source_key' => [__('arkan_integration.canonical_warehouse_invalid')],
                ]);
            }
        }
        $input['canonical_warehouse_source_key'] = $selectedWarehouse;

        $before = $this->settings->snapshot();
        foreach (['enabled', 'trust_server_certificate', 'customers_enabled', 'products_enabled',
            'representatives_enabled', 'assignments_enabled',
            'price_authority_enabled', 'stock_authority_enabled', 'integrated_b2b_offers_disabled'] as $toggle) {
            $input[$toggle] = $request->boolean($toggle);
        }
        $this->settings->save($input);
        $after = $this->settings->snapshot();

        $this->audit->record('arkan.connection.settings.updated', $user, null, $before, $after, $request);

        return redirect()->route('admin.arkan-integration.index')
            ->with('arkan_status', __('arkan_integration.saved'));
    }

    public function readiness(Request $request): RedirectResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate(['environment' => ['required', 'in:local,production']]);
        $result = $this->readinessService->evaluate($input['environment'], runLiveProbe: true);

        $this->audit->record('arkan.readiness.checked', $user, null, null, [
            'environment' => $input['environment'],
            'connection_ok' => (bool) ($result['connection_ok'] ?? false),
            'score' => (int) ($result['score'] ?? 0),
            'total' => (int) ($result['total_checks'] ?? 0),
        ], $request);

        return redirect()->route('admin.arkan-integration.index', [
            'tab' => $request->input('return_tab', 'overview'),
            'environment' => $input['environment'],
        ])->with('arkan_status', __('arkan_integration.readiness_completed', [
            'score' => (int) ($result['score'] ?? 0),
            'total' => (int) ($result['total_checks'] ?? 0),
        ]))->with('arkan_readiness', $result);
    }

    public function updateGate(Request $request): RedirectResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate([
            'gate_action' => ['nullable', Rule::in(['update', 'revoke_all'])],
            'real_source_trials_approved' => ['sometimes', 'boolean'],
            'operational_reads_approved' => ['sometimes', 'boolean'],
            'scheduled_apply_approved' => ['sometimes', 'boolean'],
            'native_materialization_approved' => ['sometimes', 'boolean'],
            'runtime_authority_approved' => ['sometimes', 'boolean'],
            'shared_hosting_cron_approved' => ['sometimes', 'boolean'],
        ]);

        foreach (['real_source_trials_approved', 'operational_reads_approved', 'scheduled_apply_approved', 'native_materialization_approved', 'runtime_authority_approved', 'shared_hosting_cron_approved'] as $key) {
            $input[$key] = $request->boolean($key);
        }

        $this->gate->updateFromSuperAdmin($input, $user, $this->readinessService, $request);
        $message = ($input['gate_action'] ?? 'update') === 'revoke_all'
            ? __('arkan_integration.gate_revoked_msg')
            : __('arkan_integration.gate_updated_msg');

        return redirect()->route('admin.arkan-integration.index', ['tab' => $request->input('return_tab', 'overview')])
            ->with('arkan_status', $message);
    }

    public function wizardAction(Request $request): RedirectResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate([
            'wizard_action' => ['required', Rule::in(['start', 'step', 'pause', 'resume', 'retry'])],
            'environment' => ['nullable', 'in:local,production'],
            'run_id' => ['nullable', 'string', 'max:64'],
            'step' => ['nullable', Rule::in(ArkanImportWizardService::STEPS)],
            'store_id' => ['nullable', 'integer', 'min:1'],
            'catalog_id' => ['nullable', 'integer', 'min:1'],
            'unit_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $env = (string) ($input['environment'] ?? $this->settings->snapshot()['environment']);
        $action = (string) $input['wizard_action'];

        try {
            $msg = match ($action) {
                'start' => (function () use ($env, $user, $input): string {
                    $this->wizard->startOrCreate($env, (int) $user->getKey(), [
                        'store_id' => $input['store_id'] ?? null,
                        'catalog_id' => $input['catalog_id'] ?? null,
                        'unit_id' => $input['unit_id'] ?? null,
                    ]);

                    return __('arkan_integration.wizard_step_started');
                })(),
                'step' => (function () use ($input): string {
                    $this->wizard->executeStep((string) $input['run_id'], (string) $input['step'], $input);

                    return __('arkan_integration.wizard_step_completed');
                })(),
                'pause' => (function () use ($input): string {
                    $this->wizard->pause((string) $input['run_id']);

                    return __('arkan_integration.wizard_paused_msg');
                })(),
                'resume' => (function () use ($input): string {
                    $this->wizard->resume((string) $input['run_id']);

                    return __('arkan_integration.wizard_resumed_msg');
                })(),
                'retry' => (function () use ($input): string {
                    $this->wizard->retryFailed((string) $input['run_id']);

                    return __('arkan_integration.wizard_retried_msg');
                })(),
            };

            $this->audit->record('arkan.wizard.'.$action, $user, null, null, ['environment' => $env, 'step' => $input['step'] ?? null], $request);

            return redirect()->route('admin.arkan-integration.index', ['tab' => 'wizard', 'environment' => $env])
                ->with('arkan_status', $msg);
        } catch (Throwable $exception) {
            return redirect()->route('admin.arkan-integration.index', ['tab' => 'wizard', 'environment' => $env])
                ->with('arkan_error', $exception->getMessage());
        }
    }

    public function diagnosticReport(Request $request): Response
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate([
            'environment' => ['nullable', 'in:local,production'],
            'format' => ['nullable', 'in:json,csv'],
        ]);
        $env = (string) ($input['environment'] ?? $this->settings->snapshot()['environment']);
        $format = (string) ($input['format'] ?? 'json');

        $this->audit->record('arkan.diagnostic_report.exported', $user, null, null, ['environment' => $env, 'format' => $format], $request);

        if ($format === 'csv') {
            $csv = $this->diagnostics->toCsv($env);

            return response($csv, 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="FOODEX-Arkan-Reconciliation-'.$env.'.csv"',
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $json = json_encode($this->diagnostics->build($env), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return response($json, 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="FOODEX-Arkan-Diagnostic-'.$env.'.json"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function saveSchedule(Request $request): RedirectResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate([
            'environment' => ['required', 'in:local,production'],
            'domain' => ['required', Rule::in(ArkanSyncScheduleService::DOMAINS)],
            'store_id' => ['required', 'integer', 'min:1'],
            'catalog_id' => ['nullable', 'integer', 'min:1'],
            'unit_id' => ['nullable', 'integer', 'min:1'],
            'mode' => ['required', 'in:preview,apply'],
            'interval_minutes' => ['required', 'integer', Rule::in(ArkanSyncScheduleService::INTERVALS)],
            'first_run_at' => ['nullable', 'date_format:Y-m-d\\TH:i'],
            'enabled' => ['sometimes', 'boolean'],
        ]);
        $input['enabled'] = $request->boolean('enabled');
        $this->schedules->save($input, (int) $user->id);

        $this->audit->record('arkan.sync.schedule.configured', $user, null, null, [
            'environment' => $input['environment'],
            'domain' => $input['domain'],
            'store_id' => (int) $input['store_id'],
            'interval_minutes' => (int) $input['interval_minutes'],
            'mode' => $input['mode'],
            'enabled' => $input['enabled'],
        ], $request);

        return redirect()->route('admin.arkan-integration.index', ['tab' => 'schedules'])
            ->with('arkan_status', __('arkan_integration.schedule_saved'));
    }

    public function test(Request $request): RedirectResponse
    {
        $this->authorizeSuperAdmin($request);
        $input = $request->validate(['environment' => ['required', 'in:local,production']]);

        if (! $this->gate->allowsRealSourceTrials()) {
            return redirect()->route('admin.arkan-integration.index')
                ->with('arkan_error', __('arkan_integration.sync_unavailable'));
        }

        try {
            $connection = $this->settings->connection($input['environment']);
            $probe = $this->sources->for($connection)->probe($connection);
            if (($probe['healthy'] ?? false) !== true) {
                throw new \RuntimeException('Arkan probe was not healthy.');
            }

            return redirect()->route('admin.arkan-integration.index')->with('arkan_probe', [
                'database' => (string) ($probe['database'] ?? ''),
                'mode' => (string) ($probe['mode'] ?? ''),
            ]);
        } catch (Throwable) {
            return redirect()->route('admin.arkan-integration.index')
                ->with('arkan_error', __('arkan_integration.connection_failed'));
        }
    }

    public function schema(Request $request): RedirectResponse
    {
        $this->authorizeSuperAdmin($request);
        $input = $request->validate(['environment' => ['required', 'in:local,production']]);

        if (! $this->gate->allowsRealSourceTrials()) {
            return redirect()->route('admin.arkan-integration.index')
                ->with('arkan_error', __('arkan_integration.sync_unavailable'));
        }

        try {
            $connection = $this->settings->connection($input['environment']);
            $source = $this->sources->for($connection);
            $probe = $source->probe($connection);
            if (($probe['healthy'] ?? false) !== true) {
                throw new \RuntimeException('Arkan probe was not healthy.');
            }

            return redirect()->route('admin.arkan-integration.index')
                ->with('arkan_schema', $source->schema($connection));
        } catch (Throwable) {
            return redirect()->route('admin.arkan-integration.index')
                ->with('arkan_error', __('arkan_integration.discovery_failed'));
        }
    }

    public function sync(Request $request): RedirectResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate([
            'environment' => ['required', 'in:local,production'],
            'domain' => ['required', 'in:customers,products,representatives,assignments,categories'],
            'mode' => ['required', 'in:preview,apply'],
            'store_id' => ['required', 'integer', 'min:1'],
            'catalog_id' => ['nullable', 'integer', 'min:1'],
            'unit_id' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $runId = $this->coordinator->enqueueManual(
                $input['domain'],
                $input['environment'],
                $input['mode'],
                (int) $input['store_id'],
                isset($input['catalog_id']) ? (int) $input['catalog_id'] : null,
                isset($input['unit_id']) ? (int) $input['unit_id'] : null,
                (int) $user->id,
            );

            $queueDriver = (string) config('queue.default', 'sync');
            if ($queueDriver === 'database' || ($queueDriver === 'redis' && (int) config('queue.connections.redis.retry_after', 0) > 250)) {
                ArkanManualSyncJob::dispatch($runId)->onConnection($queueDriver);
            }

            $this->audit->record('arkan.additive_sync.queued', $user, null, null, [
                'run_id' => $runId,
                'domain' => $input['domain'],
                'mode' => $input['mode'],
            ], $request);

            return redirect()->route('admin.arkan-integration.index', ['tab' => 'reports'])
                ->with('arkan_sync', ['run_id' => $runId, 'status' => 'queued']);
        } catch (Throwable) {
            return redirect()->route('admin.arkan-integration.index')
                ->with('arkan_error', __('arkan_integration.sync_unavailable'));
        }
    }

    public function control(Request $request): RedirectResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $data = $request->validate([
            'action' => ['required', Rule::in(['pause', 'resume', 'retry_errors', 'retry_review', 'bootstrap_step'])],
        ]);

        $action = (string) $data['action'];
        $convergence = app(ArkanConvergence::class);

        if ($action === 'pause' || $action === 'resume') {
            $current = $convergence->state('operational.control');
            $paused = $action === 'pause';
            $convergence->save('operational.control', [
                ...$current,
                'enabled' => ! $paused,
                'paused' => $paused,
                'updated_by' => (int) $user->getKey(),
                'updated_at' => now()->toIso8601String(),
            ]);
            $this->audit->record('arkan.operational.control.updated', $user, null, null, ['action' => $action, 'paused' => $paused], $request);

            return redirect()->route('admin.arkan-integration.index')
                ->with('arkan_status', __($paused ? 'arkan_integration.control_paused_msg' : 'arkan_integration.control_resumed_msg'));
        }

        if ($action === 'retry_errors' || $action === 'retry_review') {
            $statuses = $action === 'retry_errors' ? ['error'] : ['review'];
            $count = app(ArkanOperationalSync::class)->retryJobs($statuses);
            $this->audit->record('arkan.operational.jobs.retried', $user, null, null, ['action' => $action, 'retried' => $count], $request);

            return redirect()->route('admin.arkan-integration.index')
                ->with('arkan_status', __('arkan_integration.control_retried_msg', ['count' => $count]));
        }

        if (! app()->environment('local')
            && (! $this->gate->allowsRealSourceTrials() || ! app(ArkanOperationalAccess::class)->canRead())) {
            return redirect()->route('admin.arkan-integration.index')
                ->with('arkan_error', __('arkan_integration.sync_unavailable'));
        }

        try {
            $result = app(ArkanReferenceSync::class)->run(['wh_TransHeader', 'wh_TransDetails', 'wh_PrTrans'], 15);
            $this->audit->record('arkan.operational.bootstrap_step', $user, null, null, ['tables' => array_keys($result)], $request);

            return redirect()->route('admin.arkan-integration.index')
                ->with('arkan_status', __('arkan_integration.control_bootstrap_msg'));
        } catch (Throwable) {
            return redirect()->route('admin.arkan-integration.index')
                ->with('arkan_error', __('arkan_integration.connection_failed'));
        }
    }

    /** @return array<string,mixed> */
    private function buildKpis(string $env, array $readiness, array $gateDiag, array $ops): array
    {
        $importedCustomers = Schema::hasTable('arkan_import_links')
            ? DB::table('arkan_import_links')->where('source_table', 'wh_Customers')->where('target_table', 'customers')->count()
            : 0;
        $importedProducts = Schema::hasTable('arkan_import_links')
            ? DB::table('arkan_import_links')->where('source_table', 'wh_Items')->where('target_table', 'products')->count()
            : 0;
        $importedInvoices = Schema::hasTable('legacy_import_mappings')
            ? DB::table('legacy_import_mappings')->where('source_table', 'wh_TransHeader')->where('target_table', 'invoices')->count()
            : 0;
        $importedReps = Schema::hasTable('arkan_sales_representatives')
            ? DB::table('arkan_sales_representatives')->count()
            : 0;
        $runningRuns = Schema::hasTable('arkan_sync_runs')
            ? DB::table('arkan_sync_runs')->where('status', 'running')->count()
            : 0;
        $lastRun = Schema::hasTable('arkan_sync_runs')
            ? DB::table('arkan_sync_runs')->where('status', 'completed')->orderByDesc('updated_at')->first(['created_at', 'updated_at'])
            : null;
        $nextSchedule = Schema::hasTable('arkan_sync_schedules')
            ? DB::table('arkan_sync_schedules')->where('enabled', true)->whereNotNull('next_due_at')->orderBy('next_due_at')->value('next_due_at')
            : null;
        $durationSec = $lastRun !== null
            ? max(0, CarbonImmutable::parse($lastRun->created_at)->diffInSeconds(CarbonImmutable::parse($lastRun->updated_at)))
            : null;

        return [
            'connection_ok' => (bool) ($readiness['connection_ok'] ?? false),
            'readiness_score' => ($readiness['score'] ?? 0).'/'.($readiness['total_checks'] ?? 0),
            'last_sync' => $lastRun?->updated_at ? CarbonImmutable::parse($lastRun->updated_at, 'UTC')->timezone('Asia/Kuwait')->format('Y-m-d H:i') : __('arkan_integration.status_never'),
            'next_sync' => $nextSchedule ? CarbonImmutable::parse($nextSchedule, 'UTC')->timezone('Asia/Kuwait')->format('Y-m-d H:i') : __('arkan_integration.schedule_not_due'),
            'imported_customers' => $importedCustomers,
            'imported_products' => $importedProducts,
            'imported_invoices' => $importedInvoices,
            'imported_reps' => $importedReps,
            'pending_jobs' => (int) ($ops['jobs_pending'] ?? 0),
            'running_jobs' => $runningRuns,
            'failed_jobs' => (int) ($ops['jobs_error'] ?? 0),
            'blocked_ops' => (int) ($ops['outbox_blocked'] ?? 0),
            'scheduler_healthy' => (bool) ($readiness['checks']['scheduler_heartbeat']['passed'] ?? false),
            'sync_duration' => $durationSec !== null ? $durationSec.'s' : '—',
            'gate_approved' => (bool) ($gateDiag['approved'] ?? false),
            'environment' => $env,
        ];
    }

    /** @return array<string,mixed> */
    private function operationalSummary(): array
    {
        $convergence = Schema::hasTable('arkan_convergence_state') ? app(ArkanConvergence::class) : null;
        $control = $convergence ? $convergence->state('operational.control') : [];
        $bootstrap = $convergence ? $convergence->state('operational.production_bootstrap') : [];
        $currentStock = $convergence ? $convergence->state('current.stock') : [];

        $jobCounts = Schema::hasTable('arkan_operational_jobs')
            ? DB::table('arkan_operational_jobs')->select('status')->selectRaw('COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->all()
            : [];
        $customerOutboxBlocked = Schema::hasTable('arkan_customer_outbox')
            ? DB::table('arkan_customer_outbox')->where('status', 'blocked')->count()
            : 0;
        $orderOutboxBlocked = Schema::hasTable('arkan_order_outbox')
            ? DB::table('arkan_order_outbox')->where('status', 'blocked')->count()
            : 0;
        $pendingDrivers = Schema::hasTable('legacy_import_mappings')
            ? DB::table('legacy_import_mappings')
                ->join('drivers', 'drivers.id', '=', 'legacy_import_mappings.target_id')
                ->where('legacy_import_mappings.source_system', 'foodex_sqlserver')
                ->where('legacy_import_mappings.source_table', 'wh_SalesReps')
                ->where('legacy_import_mappings.target_table', 'drivers')
                ->where('drivers.is_active', false)
                ->count()
            : 0;

        return [
            'paused' => (bool) ($control['paused'] ?? false),
            'enabled' => (bool) ($control['enabled'] ?? false),
            'bootstrap_complete_at' => $bootstrap['complete_at'] ?? null,
            'current_stock_at' => $currentStock['last_success'] ?? null,
            'jobs_pending' => (int) ($jobCounts['pending'] ?? 0),
            'jobs_applied' => (int) ($jobCounts['applied'] ?? 0) + (int) ($jobCounts['unchanged'] ?? 0),
            'jobs_review' => (int) ($jobCounts['review'] ?? 0),
            'jobs_error' => (int) ($jobCounts['error'] ?? 0),
            'outbox_blocked' => $customerOutboxBlocked + $orderOutboxBlocked,
            'pending_drivers' => $pendingDrivers,
        ];
    }

    public function enqueueProbe(Request $request, ArkanRuntimeOrchestrator $orchestrator): JsonResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate(['environment' => ['required', 'in:local,production']]);
        $jobId = $orchestrator->enqueueProbe($input['environment'], (int) $user->getKey());

        $this->audit->record('arkan.probe.queued', $user, null, null, [
            'job_id' => $jobId,
            'environment' => $input['environment'],
        ], $request);

        return response()->json([
            'ok' => true,
            'job_id' => $jobId,
            'status' => 'queued',
            'status_url' => route('admin.arkan-integration.probe-status', ['jobId' => $jobId]),
        ], 202);
    }

    public function probeStatus(Request $request, string $jobId, ArkanRuntimeOrchestrator $orchestrator): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        $job = $orchestrator->probeStatus($jobId);
        if ($job === null) {
            return response()->json(['ok' => false, 'status' => 'not_found'], 404);
        }

        return response()->json(['ok' => true, ...$job]);
    }

    public function runStatus(Request $request, string $runId): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        $run = Schema::hasTable('arkan_sync_runs')
            ? DB::table('arkan_sync_runs')->where('id', $runId)->first()
            : null;
        if ($run === null) {
            return response()->json(['ok' => false, 'status' => 'not_found'], 404);
        }

        return response()->json([
            'ok' => true,
            'id' => $run->id,
            'domain' => $run->domain,
            'mode' => $run->mode,
            'status' => $run->status,
            'read_count' => (int) ($run->read_count ?? 0),
            'created_count' => (int) ($run->created_count ?? 0),
            'updated_count' => (int) ($run->updated_count ?? 0),
            'error_code' => $run->error_code,
            'updated_at' => $run->updated_at,
        ]);
    }

    public function reconciliationSnapshot(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        $env = (string) ($request->query('environment') ?: $this->settings->snapshot()['environment']);
        if (! in_array($env, ['local', 'production'], true)) {
            $env = 'production';
        }

        return response()->json([
            'ok' => true,
            'environment' => $env,
            'report' => $this->reconciler->cachedReport($env),
        ]);
    }

    public function reconcileAsync(Request $request): JsonResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate(['environment' => ['required', 'in:local,production']]);
        $jobId = $this->reconciler->enqueueAsync($input['environment'], (int) $user->getKey());

        $this->audit->record('arkan.reconciliation.queued', $user, null, null, [
            'job_id' => $jobId,
            'environment' => $input['environment'],
        ], $request);

        return response()->json([
            'ok' => true,
            'job_id' => $jobId,
            'status' => 'queued',
            'status_url' => route('admin.arkan-integration.reconcile-status', ['jobId' => $jobId]),
        ], 202);
    }

    public function reconcileStatus(Request $request, string $jobId): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        $job = $this->reconciler->asyncStatus($jobId);
        if ($job === null) {
            return response()->json(['ok' => false, 'status' => 'not_found'], 404);
        }

        return response()->json(['ok' => true, ...$job]);
    }

    public function arabicRepairAction(Request $request, ArkanArabicRepairService $repair): RedirectResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate([
            'repair_action' => ['required', Rule::in(['scan', 'start', 'step', 'pause', 'resume', 'retry', 'cancel'])],
            'environment' => ['nullable', 'in:local,production'],
            'run_id' => ['nullable', 'string', 'max:64'],
        ]);

        $env = (string) ($input['environment'] ?? $this->settings->snapshot()['environment']);
        $action = (string) $input['repair_action'];

        try {
            $message = match ($action) {
                'scan' => (function () use ($repair, $env, $user): string {
                    $repair->enqueueScan($env, (int) $user->getKey());

                    return __('arkan_integration.arabic_repair_scan_queued');
                })(),
                'start' => (function () use ($repair, $env, $user): string {
                    $repair->start($env, (int) $user->getKey());

                    return __('arkan_integration.arabic_repair_queued');
                })(),
                'step' => (function () use ($repair, $input): string {
                    $repair->transition((string) ($input['run_id'] ?? ''), 'resume');

                    return __('arkan_integration.arabic_repair_queued');
                })(),
                'pause', 'resume', 'retry', 'cancel' => (function () use ($repair, $input, $action): string {
                    $repair->transition((string) ($input['run_id'] ?? ''), $action);

                    return __('arkan_integration.arabic_repair_updated');
                })(),
            };
            $this->audit->record('arkan.arabic_repair.'.$action, $user, null, null, ['environment' => $env], $request);

            return redirect()->route('admin.arkan-integration.index', ['tab' => 'data_integrity', 'environment' => $env])
                ->with('arkan_status', $message);
        } catch (Throwable $e) {
            return redirect()->route('admin.arkan-integration.index', ['tab' => 'data_integrity', 'environment' => $env])
                ->with('arkan_error', $e->getMessage());
        }
    }

    public function arabicRepairStatus(Request $request, ArkanArabicRepairService $repair): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        $env = (string) ($request->query('environment') ?: $this->settings->snapshot()['environment']);
        if (! in_array($env, ['local', 'production'], true)) {
            $env = 'production';
        }

        return response()->json([
            'ok' => true,
            'environment' => $env,
            'scan' => $repair->cachedScan($env),
            'run' => $repair->latestRun($env),
        ]);
    }

    public function arabicRepairReport(Request $request, ArkanArabicRepairService $repair): Response
    {
        $this->authorizeSuperAdmin($request);
        $env = (string) ($request->query('environment') ?: $this->settings->snapshot()['environment']);
        if (! in_array($env, ['local', 'production'], true)) {
            $env = 'production';
        }
        $payload = [
            'environment' => $env,
            'scan' => $repair->cachedScan($env),
            'latest_run' => $repair->latestRun($env),
        ];

        return response(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="FOODEX-Arkan-Arabic-Repair-'.$env.'.json"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function parityDiagnosticJson(Request $request, ArkanParityEngineService $parity): Response
    {
        $user = $this->authorizeSuperAdmin($request);
        $env = (string) ($request->query('environment') ?: $this->settings->snapshot()['environment']);
        if (! in_array($env, ['local', 'production'], true)) {
            $env = 'production';
        }
        $payload = $parity->exportDiagnosticJson($env);
        $this->audit->record('arkan.parity.diagnostic_exported', $user, null, null, ['environment' => $env, 'run_id' => $payload['run_id']], $request);

        return response(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="FOODEX-Arkan-Reconciliation.json"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function correctiveResyncAction(Request $request, ArkanParityEngineService $parity): RedirectResponse|JsonResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate([
            'resync_action' => ['required', Rule::in(['reconcile_now', 'plan', 'execute'])],
            'environment' => ['nullable', 'in:local,production'],
            'scope' => ['nullable', Rule::in(['full', 'accounting', 'stock', 'pricing', 'encoding', 'customers'])],
        ]);
        $env = (string) ($input['environment'] ?? $this->settings->snapshot()['environment']);
        $action = (string) $input['resync_action'];
        $scope = (string) ($input['scope'] ?? 'full');

        try {
            if ($action === 'plan') {
                $plan = $parity->generateResyncPlan($env);
                $msg = __('arkan_integration.parity_plan_ready', ['count' => (int) $plan['total_affected']]);
                $this->audit->record('arkan.parity.plan', $user, null, null, ['environment' => $env, 'plan_id' => $plan['plan_id']], $request);

                if ($request->expectsJson()) {
                    return response()->json(['ok' => true, 'status' => 'completed', 'plan' => $plan, 'message' => $msg]);
                }

                return redirect()->route('admin.arkan-integration.index', ['tab' => 'reconciliation', 'environment' => $env])
                    ->with('arkan_status', $msg);
            }

            $jobId = $parity->enqueueCorrectiveResync($env, $action, (int) $user->getKey(), $scope);
            $msg = __('arkan_integration.parity_resync_queued', ['job_id' => $jobId]);
            $this->audit->record('arkan.parity.'.$action.'.queued', $user, null, null, ['environment' => $env, 'job_id' => $jobId], $request);

            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => true,
                    'job_id' => $jobId,
                    'status' => 'queued',
                    'status_url' => route('admin.arkan-integration.corrective-resync-status', ['jobId' => $jobId]),
                ], 202);
            }

            return redirect()->route('admin.arkan-integration.index', ['tab' => 'reconciliation', 'environment' => $env, 'resync_job' => $jobId])
                ->with('arkan_status', $msg);
        } catch (Throwable $e) {
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
            }

            return redirect()->route('admin.arkan-integration.index', ['tab' => 'reconciliation', 'environment' => $env])
                ->with('arkan_error', $e->getMessage());
        }
    }

    public function correctiveResyncStatus(Request $request, string $jobId, ArkanParityEngineService $parity): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        $job = $parity->resyncJobStatus($jobId);
        if ($job === null) {
            return response()->json(['ok' => false, 'status' => 'not_found'], 404);
        }

        return response()->json(['ok' => true, ...$job]);
    }

    private function authorizeSuperAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasRole('SUPER_ADMIN'), 403);

        return $user;
    }
}
