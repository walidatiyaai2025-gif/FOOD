<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SystemMapSettings;
use App\Support\AdminNavigation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Validation\Rule;

final class SystemMapSettingsController extends Controller
{
    public function __construct(
        private readonly SystemMapSettings $maps,
        private readonly AdminNavigation $navigation,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): View
    {
        $user = $this->authorizeAccess($request);
        App::setLocale(in_array($user->locale, ['ar', 'en'], true) ? $user->locale : 'ar');

        return view('admin.system-maps', [
            'user' => $user,
            'navGroups' => $this->navigation->groupsFor($user),
            'navContext' => 'administration_hub',
            'settings' => $this->maps->get(),
            'providers' => SystemMapSettings::PROVIDERS,
            'activeTab' => in_array($request->query('tab'), ['config', 'preview'], true) ? (string) $request->query('tab') : 'config',
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $this->authorizeAccess($request);
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'provider' => ['required', 'string', Rule::in(array_merge([''], array_keys(SystemMapSettings::PROVIDERS)))],
            'fallback_provider' => ['required', 'string', Rule::in(['carto_light', 'osm', 'none'])],
            'tile_url' => ['nullable', 'string', 'max:500', 'regex:/^(|https:\/\/.+)$/'],
            'attribution' => ['nullable', 'string', 'max:250'],
            'default_lat' => ['required', 'numeric', 'between:-90,90'],
            'default_lng' => ['required', 'numeric', 'between:-180,180'],
            'default_zoom' => ['required', 'integer', 'between:1,19'],
            'max_zoom' => ['required', 'integer', 'between:1,22'],
            'language' => ['required', Rule::in(['ar', 'en'])],
            'geocode_url' => ['nullable', 'string', 'max:500', 'regex:/^(|https:\/\/.+)$/'],
            'api_key' => ['nullable', 'string', 'max:512'],
            'clear_api_key' => ['sometimes', 'boolean'],
        ]);

        $data['enabled'] = $request->boolean('enabled');
        $before = $this->maps->get();
        $this->maps->save(
            $data,
            isset($data['api_key']) ? (string) $data['api_key'] : null,
            $request->boolean('clear_api_key'),
        );
        $after = $this->maps->get();

        $this->audit->record('system.maps.updated', $user, null, $before, $after, $request);

        return redirect()->route('admin.system.maps.index')
            ->with('maps_status', __('system_maps.saved'));
    }

    public function test(Request $request): RedirectResponse
    {
        $user = $this->authorizeAccess($request);
        $result = $this->maps->testConnection();

        $this->audit->record('system.maps.tested', $user, null, null, [
            'ok' => $result['ok'],
            'status' => $result['status'],
            'http_status' => $result['http_status'],
        ], $request);

        return redirect()->route('admin.system.maps.index', ['tab' => 'preview'])
            ->with($result['ok'] ? 'maps_status' : 'maps_error', $result['message']);
    }

    public function reset(Request $request): RedirectResponse
    {
        $user = $this->authorizeAccess($request);
        $this->maps->reset();
        $this->audit->record('system.maps.reset', $user, null, null, ['reset' => true], $request);

        return redirect()->route('admin.system.maps.index')
            ->with('maps_status', __('system_maps.reset_done'));
    }

    private function authorizeAccess(Request $request): User
    {
        $user = $request->user();
        abort_unless(
            $user instanceof User && ($user->hasRole('SUPER_ADMIN') || $user->can('platform.manage')),
            403,
        );

        return $user;
    }
}
