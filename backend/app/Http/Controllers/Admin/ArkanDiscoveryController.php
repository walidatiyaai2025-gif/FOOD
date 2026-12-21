<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Arkan\ArkanDatabaseDiscovery;
use App\Services\Arkan\ArkanIntegrationSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class ArkanDiscoveryController extends Controller
{
    public function download(
        Request $request,
        ArkanIntegrationSettings $settings,
        ArkanDatabaseDiscovery $discovery,
    ): \Symfony\Component\HttpFoundation\Response {
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasRole('SUPER_ADMIN') && $user->is_active, 403);
        $input = $request->validate(['environment' => ['required', 'in:local,production']]);
        abort_unless(config('arkan.allow_real_source_trials', false), 403);

        $connection = $settings->connection($input['environment']);
        try {
            if (($connection['mode'] ?? 'direct_sql') === 'connector_api') {
                $report = $this->fromConnector($connection);
            } else {
                $report = $discovery->inspect($connection);
            }
        } catch (Throwable $exception) {
            report(new RuntimeException('Arkan metadata discovery failed.', 0, $exception));
            return redirect()->route('admin.arkan-integration.index', ['tab' => 'discovery'])
                ->with('arkan_error', __('arkan_integration.discovery_failed'));
        }

        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return response($json, 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="FOODEX-Arkan-Database-Discovery.json"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @param array<string, mixed> $connection */
    private function fromConnector(array $connection): array
    {
        $endpoint = rtrim(trim((string) ($connection['endpoint'] ?? '')), '/');
        $parts = parse_url($endpoint);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || (string) ($connection['token'] ?? '') === '') {
            throw new RuntimeException('Invalid secure Arkan Connector configuration.');
        }
        $response = Http::acceptJson()->withToken((string) $connection['token'])
            ->timeout(30)->connectTimeout(5)->withoutRedirecting()
            ->get($endpoint.'/v1/discovery');
        if (! $response->successful() || strlen($response->body()) > 8_000_000) {
            throw new RuntimeException('Arkan Connector discovery response failed.');
        }
        $report = $response->json();
        if (! is_array($report) || ($report['format'] ?? '') !== 'foodex-arkan-discovery-v1'
            || ($report['database'] ?? '') !== 'Foodex'
            || ($report['read_only'] ?? false) !== true
            || ($report['data_rows_included'] ?? true) !== false
            || ! is_array($report['tables'] ?? null)) {
            throw new RuntimeException('Invalid Arkan metadata report.');
        }
        return $report;
    }
}
