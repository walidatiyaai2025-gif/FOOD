<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\PerformanceProfilerService;
use App\Support\AdminNavigation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

final class PerformanceMonitorController extends Controller
{
    public function __construct(
        private readonly PerformanceProfilerService $profiler,
        private readonly AdminNavigation $navigation,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): View
    {
        $user = $this->authorizeSuperAdmin($request);
        App::setLocale(in_array($user->locale, ['ar', 'en'], true) ? $user->locale : 'ar');

        return view('admin.system-performance', [
            'user' => $user,
            'navGroups' => $this->navigation->groupsFor($user),
            'navContext' => 'administration_hub',
            'summary' => $this->profiler->summary(),
        ]);
    }

    public function toggle(Request $request): RedirectResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $enabled = $request->boolean('enabled');
        $this->profiler->setEnabled($enabled);
        $this->audit->record('system.performance_profiler.toggled', $user, null, null, ['enabled' => $enabled], $request);

        return redirect()->route('admin.system.performance.index')
            ->with('perf_status', __($enabled ? 'system_performance.enabled_msg' : 'system_performance.disabled_msg'));
    }

    public function clear(Request $request): RedirectResponse
    {
        $user = $this->authorizeSuperAdmin($request);
        $this->profiler->clear();
        $this->audit->record('system.performance_profiler.cleared', $user, null, null, ['cleared' => true], $request);

        return redirect()->route('admin.system.performance.index')
            ->with('perf_status', __('system_performance.cleared_msg'));
    }

    public function export(Request $request): Response
    {
        $user = $this->authorizeSuperAdmin($request);
        $format = $request->query('format') === 'csv' ? 'csv' : 'json';
        $summary = $this->profiler->summary();
        $this->audit->record('system.performance_profiler.exported', $user, null, null, ['format' => $format], $request);

        if ($format === 'csv') {
            $lines = ['route,hits,avg_ms,p95_ms,max_ms,avg_queries,avg_sql_ms,duplicate_queries,last_at'];
            foreach ($summary['routes'] as $row) {
                $lines[] = implode(',', [
                    '"'.str_replace('"', '""', (string) $row['route']).'"',
                    $row['hits'],
                    $row['avg_ms'],
                    $row['p95_ms'],
                    $row['max_ms'],
                    $row['avg_queries'],
                    $row['avg_sql_ms'],
                    $row['duplicate_queries'],
                    '"'.($row['last_at'] ?? '').'"',
                ]);
            }

            return response(implode("\n", $lines)."\n", 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="FOODEX-Performance-Report.csv"',
                'Cache-Control' => 'no-store, private',
            ]);
        }

        return response(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="FOODEX-Performance-Report.json"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function authorizeSuperAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasRole('SUPER_ADMIN'), 403);

        return $user;
    }
}
