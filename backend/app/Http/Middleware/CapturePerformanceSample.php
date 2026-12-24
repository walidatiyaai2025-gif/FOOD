<?php

namespace App\Http\Middleware;

use App\Services\PerformanceProfilerService;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class CapturePerformanceSample
{
    public function __construct(private readonly PerformanceProfilerService $profiler) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->profiler->isEnabled() || app()->runningUnitTests()) {
            return $next($request);
        }

        $started = microtime(true);
        $queries = [];
        try {
            DB::listen(function (QueryExecuted $query) use (&$queries): void {
                if (count($queries) >= 150) {
                    return;
                }
                $queries[] = [
                    'fingerprint' => $this->profiler->fingerprintSql($query->sql),
                    'time_ms' => (float) $query->time,
                ];
            });
        } catch (Throwable) {
            // Non-fatal
        }

        $response = $next($request);

        try {
            $durationMs = (microtime(true) - $started) * 1000.0;
            $routeName = (string) ($request->route()?->getName() ?: $request->path());
            $this->profiler->recordSample($routeName, $request->method(), $durationMs, $queries);
        } catch (Throwable) {
            // Never break HTTP response
        }

        return $response;
    }
}
