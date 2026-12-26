<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Arkan\ArkanIntegrationSettings;
use App\Services\Arkan\ArkanSystemDiagnosticService;
use App\Services\AuditLogger;
use App\Support\AdminNavigation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

final class ArkanDiagnosticCenterController extends Controller
{
    public function __construct(
        private readonly AdminNavigation $navigation,
        private readonly ArkanIntegrationSettings $settings,
        private readonly ArkanSystemDiagnosticService $diagnostics,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): View
    {
        $user = $this->authorizeSuperAdmin($request);
        $env = (string) ($request->query('environment') ?: $this->settings->snapshot()['environment']);
        if (! in_array($env, ['local', 'production'], true)) {
            $env = 'production';
        }
        $tab = (string) $request->query('tab', 'overview');
        if (! in_array($tab, ArkanSystemDiagnosticService::TABS, true)) {
            $tab = 'overview';
        }

        $snapshot = $this->diagnostics->cachedSnapshot($env)
            ?? $this->diagnostics->collectSnapshot($env, runLiveProbe: false);

        return view('admin.arkan-diagnostics', [
            'user' => $user,
            'navGroups' => $this->navigation->groupsFor($user),
            'navContext' => 'administration_hub',
            'environment' => $env,
            'activeTab' => $tab,
            'tabs' => ArkanSystemDiagnosticService::TABS,
            'domainTests' => ArkanSystemDiagnosticService::DOMAIN_TESTS,
            'snapshot' => $snapshot,
            'activeJobId' => $request->query('diag_job'),
        ]);
    }

    public function runFull(Request $request): RedirectResponse|JsonResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate(['environment' => ['nullable', 'in:local,production']]);
        $env = (string) ($input['environment'] ?? $this->settings->snapshot()['environment']);
        $jobId = $this->diagnostics->enqueueFullDiagnostic($env, (int) $user->getKey());

        $this->audit->record('arkan.diagnostics.full_queued', $user, null, null, [
            'environment' => $env,
            'job_id' => $jobId,
        ], $request);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'job_id' => $jobId,
                'status' => 'queued',
                'status_url' => route('admin.arkan-diagnostics.status', ['jobId' => $jobId]),
            ], 202);
        }

        return redirect()->route('admin.arkan-diagnostics.index', ['environment' => $env, 'diag_job' => $jobId])
            ->with('arkan_status', __('arkan_integration.diag_queued', ['job_id' => $jobId]));
    }

    public function status(Request $request, string $jobId): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        $job = $this->diagnostics->jobStatus($jobId);
        if ($job === null) {
            return response()->json(['ok' => false, 'status' => 'not_found'], 404);
        }

        return response()->json(['ok' => true, ...$job]);
    }

    public function runDomainTest(Request $request): RedirectResponse|JsonResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate([
            'environment' => ['nullable', 'in:local,production'],
            'domain' => ['required', Rule::in(ArkanSystemDiagnosticService::DOMAIN_TESTS)],
        ]);
        $env = (string) ($input['environment'] ?? $this->settings->snapshot()['environment']);
        $jobId = $this->diagnostics->enqueueDomainTest($env, (string) $input['domain'], (int) $user->getKey());

        $this->audit->record('arkan.diagnostics.domain_test_queued', $user, null, null, [
            'environment' => $env,
            'domain' => $input['domain'],
            'job_id' => $jobId,
        ], $request);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'job_id' => $jobId,
                'status' => 'queued',
                'status_url' => route('admin.arkan-diagnostics.status', ['jobId' => $jobId]),
            ], 202);
        }

        return redirect()->route('admin.arkan-diagnostics.index', ['environment' => $env, 'tab' => 'synchronization', 'diag_job' => $jobId])
            ->with('arkan_status', __('arkan_integration.diag_queued', ['job_id' => $jobId]));
    }

    public function repair(Request $request): RedirectResponse|JsonResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate([
            'environment' => ['nullable', 'in:local,production'],
            'issue_id' => ['nullable', Rule::in(ArkanSystemDiagnosticService::SAFE_REPAIR_ALLOWLIST)],
        ]);
        $env = (string) ($input['environment'] ?? $this->settings->snapshot()['environment']);
        $result = $this->diagnostics->runSafeRepair($env, (int) $user->getKey(), $input['issue_id'] ?? null);

        $this->audit->record('arkan.diagnostics.safe_repair', $user, null, null, [
            'environment' => $env,
            'applied' => $result['applied'],
        ], $request);

        if ($request->expectsJson()) {
            return response()->json($result);
        }

        return redirect()->route('admin.arkan-diagnostics.index', ['environment' => $env, 'tab' => 'repair_center'])
            ->with('arkan_status', __('arkan_integration.diag_repair_done', ['count' => count($result['applied'])]));
    }

    public function exportJson(Request $request): Response
    {
        $user = $this->authorizeSuperAdmin($request);
        $env = (string) ($request->query('environment') ?: $this->settings->snapshot()['environment']);
        if (! in_array($env, ['local', 'production'], true)) {
            $env = 'production';
        }
        $payload = $this->diagnostics->exportSystemDiagnosticJson($env);
        $this->audit->record('arkan.diagnostics.exported', $user, null, null, [
            'environment' => $env,
            'run_id' => $payload['run_id'],
        ], $request);

        return response(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="FOODEX-System-Diagnostics-v1.0.142.json"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function exportGoLiveJson(Request $request): Response
    {
        $user = $this->authorizeSuperAdmin($request);
        $env = (string) ($request->query('environment') ?: $this->settings->snapshot()['environment']);
        if (! in_array($env, ['local', 'production'], true)) {
            $env = 'production';
        }
        $payload = $this->diagnostics->exportGoLiveJson($env);
        $this->audit->record('arkan.diagnostics.go_live_exported', $user, null, null, [
            'environment' => $env,
            'overall_state' => $payload['overall_state'] ?? 'unknown',
        ], $request);

        return response(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="FOODEX-Production-GoLive-v1.0.142.json"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function cliRuntimeTest(Request $request): RedirectResponse|JsonResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $input = $request->validate(['environment' => ['nullable', 'in:local,production']]);
        $env = (string) ($input['environment'] ?? $this->settings->snapshot()['environment']);
        $jobId = $this->diagnostics->enqueueCliRuntimeTest($env, (int) $user->getKey());

        $this->audit->record('arkan.diagnostics.cli_runtime_queued', $user, null, null, [
            'environment' => $env,
            'job_id' => $jobId,
        ], $request);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'job_id' => $jobId,
                'status' => 'queued',
                'status_url' => route('admin.arkan-diagnostics.status', ['jobId' => $jobId]),
            ], 202);
        }

        return redirect()->route('admin.arkan-diagnostics.index', ['environment' => $env, 'tab' => 'go_live', 'diag_job' => $jobId])
            ->with('arkan_status', __('arkan_integration.diag_queued', ['job_id' => $jobId]));
    }

    private function authorizeSuperAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->is_active && $user->hasRole('SUPER_ADMIN'), 403);

        return $user;
    }
}
