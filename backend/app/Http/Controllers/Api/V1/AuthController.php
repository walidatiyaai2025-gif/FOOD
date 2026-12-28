<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\PhoneOtpCode;
use App\Models\SmsProviderSetting;
use App\Models\User;
use App\Services\Arkan\ArkanConvergence;
use App\Services\CredentialAuthenticator;
use App\Services\LoginAttemptThrottle;
use App\Services\PhoneNormalizer;
use App\Services\PlatformCustomerService;
use App\Services\RetailMerchantIdentityService;
use App\Services\Sms\SmsGateway;
use App\Services\Sms\SmsMessage;
use App\Services\VanRuntimeContextResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class AuthController extends Controller
{
    public function __construct(
        private readonly CredentialAuthenticator $credentials,
        private readonly LoginAttemptThrottle $loginThrottle,
        private readonly PlatformCustomerService $platformCustomers,
        private readonly RetailMerchantIdentityService $retailMerchants,
        private readonly VanRuntimeContextResolver $vanContexts,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'identifier' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'app' => ['nullable', 'string', 'in:customer,driver,van'],
            'van_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $identifier = trim((string) ($validated['identifier'] ?? $validated['email'] ?? ''));
        if ($identifier === '') {
            throw ValidationException::withMessages(['identifier' => ['The identifier field is required.']]);
        }
        $app = $validated['app'] ?? null;
        $phones = app(PhoneNormalizer::class);
        $isPhone = ! str_contains($identifier, '@');
        $canonical = $isPhone ? $phones->normalize($identifier) : null;
        if ($isPhone && ($canonical === null || ! in_array($app, ['customer', 'driver'], true))) {
            throw ValidationException::withMessages(['identifier' => ['The provided credentials are invalid.']]);
        }
        if (! $isPhone && filter_var($identifier, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages(['identifier' => ['The provided credentials are invalid.']]);
        }

        $throttleKey = $canonical ?? strtolower($identifier);
        $this->loginThrottle->ensureAllowed($request, $throttleKey);
        $user = $isPhone
            ? $this->credentials->authenticatePhone($canonical, $validated['password'])
            : $this->credentials->authenticate($identifier, $validated['password']);
        if (! $user) {
            $this->loginThrottle->hit($request, $throttleKey);
            throw ValidationException::withMessages(['email' => ['The provided credentials are invalid.']]);
        }
        $this->loginThrottle->clear($request, $throttleKey);
        if ($isPhone) {
            $this->assertPhoneAppAccess($user, $app);
        }

        return $this->issueToken($user, $app, isset($validated['van_id']) ? (int) $validated['van_id'] : null);
    }

    public function requestOtp(Request $request, SmsGateway $gateway): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['nullable', 'string', 'max:40'],
            'identifier' => ['nullable', 'string', 'max:40'],
            'app' => ['required', 'string', 'in:customer,driver'],
        ]);
        $this->assertOtpEnabled();
        $canonical = app(PhoneNormalizer::class)->normalize((string) ($validated['phone'] ?? $validated['identifier'] ?? ''));
        if ($canonical === null) {
            throw ValidationException::withMessages(['phone' => ['The phone number is invalid.']]);
        }
        if (! RateLimiter::attempt('otp-request:'.hash('sha256', $canonical.'|'.$request->ip()), 5, static fn (): bool => true, 600)) {
            throw ValidationException::withMessages(['phone' => ['Too many verification requests. Please try again later.']]);
        }
        // Ambiguous phones are rejected; unknown/ineligible phones get the same
        // generic response (no account creation, no enumeration).
        $user = $this->credentials->resolvePhoneUser($canonical);
        if ($user === null || ! $this->phoneAppAccessAllowed($user, $validated['app'])) {
            return response()->json(['sent' => true, 'expires_in' => 300]);
        }
        $code = (string) random_int(100000, 999999);
        PhoneOtpCode::query()->where('phone_e164', $canonical)->where('app', $validated['app'])
            ->whereNull('consumed_at')->update(['consumed_at' => now()]);
        $record = PhoneOtpCode::query()->create([
            'user_id' => $user->id,
            'phone_e164' => $canonical,
            'app' => $validated['app'],
            'code_hash' => Hash::make($code),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(5),
            'request_ip_hash' => hash('sha256', (string) $request->ip()),
        ]);
        try {
            $locale = in_array($user->locale, ['ar', 'en'], true) ? $user->locale : 'ar';
            $template = (string) config('sms.templates.otp.'.$locale, 'Your FOODEX verification code is :code.');
            $gateway->send(new SmsMessage(
                recipient: $canonical,
                message: str_replace(':code', $code, $template),
                purpose: 'otp',
                locale: $locale,
                createdBy: $user->id,
            ));
        } catch (\Throwable $e) {
            $record->delete();
            throw $e;
        }

        return response()->json(['sent' => true, 'expires_in' => 300]);
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['nullable', 'string', 'max:40'],
            'identifier' => ['nullable', 'string', 'max:40'],
            'code' => ['required', 'string', 'regex:/^[0-9]{6}$/D'],
            'app' => ['required', 'string', 'in:customer,driver'],
        ]);
        $this->assertOtpEnabled();
        $canonical = app(PhoneNormalizer::class)->normalize((string) ($validated['phone'] ?? $validated['identifier'] ?? ''));
        if ($canonical === null) {
            throw ValidationException::withMessages(['phone' => ['The phone number is invalid.']]);
        }
        $this->credentials->resolvePhoneUser($canonical); // ambiguous check
        $record = PhoneOtpCode::query()
            ->where('phone_e164', $canonical)->where('app', $validated['app'])
            ->whereNull('consumed_at')->latest('id')->first();
        $invalid = static fn (): ValidationException => ValidationException::withMessages(
            ['code' => ['The verification code is invalid or expired.']]
        );
        if (! $record instanceof PhoneOtpCode || $record->expires_at->isPast() || $record->attempts >= 5) {
            throw $invalid();
        }
        if (! Hash::check($validated['code'], $record->code_hash)) {
            $record->increment('attempts');
            throw $invalid();
        }
        $record->forceFill(['consumed_at' => now()])->save();
        $user = User::query()->find($record->user_id);
        if (! $user instanceof User || ! $user->is_active) {
            throw $invalid();
        }
        $this->assertPhoneAppAccess($user, $validated['app']);

        return $this->issueToken($user, $validated['app']);
    }

    private function assertOtpEnabled(): void
    {
        $setting = Schema::hasTable('sms_provider_settings')
            ? SmsProviderSetting::query()->where('provider', 'advansys_bulk_sms')->where('environment', 'production')->first()
            : null;
        if (! $setting instanceof SmsProviderSetting || ! $setting->enabled || ! $setting->otp_sender_enabled) {
            throw ValidationException::withMessages(['otp' => ['SMS verification is not available.']]);
        }
    }

    private function phoneAppAccessAllowed(User $user, string $app): bool
    {
        if ($app === 'driver') {
            $channel = strtolower((string) DB::table('drivers')->where('user_id', $user->id)
                ->whereIn('driver_type', ['b2b', 'b2c'])->where('is_active', true)->value('driver_type'));

            return in_array($channel, ['b2b', 'b2c'], true)
                && $user->hasRole($channel === 'b2b' ? 'B2B_DRIVER' : 'B2C_DRIVER')
                && $user->hasPermission('deliveries.'.$channel.'.execute');
        }

        return collect(['customers', 'b2b_customers', 'b2c_customers', 'platform_customers', 'user_store_roles'])
            ->contains(fn (string $table): bool => Schema::hasTable($table)
                && DB::table($table)->where('user_id', $user->id)->exists());
    }

    private function assertPhoneAppAccess(User $user, ?string $app): void
    {
        if ($app !== null && ! $this->phoneAppAccessAllowed($user, $app)) {
            throw ValidationException::withMessages(['email' => ['The provided credentials are invalid.']]);
        }
    }

    private function issueToken(User $user, ?string $app, ?int $vanId = null): JsonResponse
    {
        if ($app === 'driver') {
            $driver = DB::table('drivers')
                ->where('user_id', $user->id)
                ->whereIn('driver_type', ['b2b', 'b2c'])
                ->where('is_active', true)
                ->first(['driver_type']);
            $driverChannel = strtolower((string) ($driver->driver_type ?? ''));
            $driverRole = $driverChannel === 'b2b' ? 'B2B_DRIVER' : 'B2C_DRIVER';
            abort_unless(
                $driver !== null
                    && in_array($driverChannel, ['b2b', 'b2c'], true)
                    && $user->hasRole($driverRole)
                    && $user->hasPermission('deliveries.'.$driverChannel.'.execute'),
                403,
                'This account is not authorized for the Driver app.',
            );
        }
        if ($app === 'van') {
            $context = $this->vanContexts->resolve($user, $vanId);
            abort_unless($context['selected'] !== null, 403, 'No effective Van assignment is available for this account.');
            abort_unless(
                $this->vanContexts->canUseRuntime($user, $context['selected']),
                403,
                'This account is not authorized for the Van app.',
            );
        }
        $tokenAbilities = $app === null ? ['*'] : ['app:'.$app];

        return response()->json([
            'token' => $user->createToken('foodex-'.($app ?? 'client'), $tokenAbilities)->plainTextToken,
            'token_type' => 'Bearer',
            'user' => $this->identity($user, $vanId),
        ]);
    }

    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:40'],
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
            'locale' => ['nullable', 'string', 'in:ar,en'],
            'store_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $user = $this->platformCustomers->register($validated, 'customer_app');
        foreach (DB::table('customers')->where('user_id', $user->id)->where('type', 'b2b')->pluck('id') as $customerId) {
            app(ArkanConvergence::class)->enqueue((int) $customerId);
        }

        return response()->json([
            'token' => $user->createToken('foodex-platform-customer')->plainTextToken,
            'token_type' => 'Bearer',
            'platform_customer' => true,
            'user' => $this->identity($user),
        ], 201);
    }

    public function mobileTrialLogin(Request $request): JsonResponse
    {
        abort_unless((bool) config('foodex.mobile_trial_username_login', false), 404);

        $validated = $request->validate([
            'username' => ['required', 'string', 'max:120'],
            'app' => ['required', 'string', 'in:customer,driver'],
        ]);

        $username = strtolower(trim((string) $validated['username']));
        $user = User::query()
            ->where('is_active', true)
            ->whereRaw('LOWER(username) = ?', [$username])
            ->first();

        if (! $user instanceof User) {
            throw ValidationException::withMessages([
                'username' => ['The provided username is invalid.'],
            ]);
        }

        if ($validated['app'] === 'driver') {
            $driver = DB::table('drivers')
                ->where('user_id', $user->id)
                ->whereIn('driver_type', ['b2b', 'b2c'])
                ->where('is_active', true)
                ->first(['driver_type']);
            $driverChannel = strtolower((string) ($driver->driver_type ?? ''));
            $driverRole = $driverChannel === 'b2b' ? 'B2B_DRIVER' : 'B2C_DRIVER';

            if (
                $driver === null
                || ! in_array($driverChannel, ['b2b', 'b2c'], true)
                || ! $user->hasRole($driverRole)
                || ! $user->hasPermission('deliveries.'.$driverChannel.'.execute')
            ) {
                throw ValidationException::withMessages([
                    'username' => ['This username is not authorized for the Driver app.'],
                ]);
            }
        } else {
            $customerExists = DB::table('customers')->where('user_id', $user->id)->exists()
                || DB::table('b2b_customers')->where('user_id', $user->id)->exists()
                || DB::table('b2c_customers')->where('user_id', $user->id)->exists()
                || DB::table('user_store_roles')->where('user_id', $user->id)->exists();

            if (! $customerExists) {
                throw ValidationException::withMessages([
                    'username' => ['This username is not authorized for the Customer app.'],
                ]);
            }
        }

        return response()->json([
            'token' => $user->createToken('foodex-'.$validated['app'].'-trial')->plainTextToken,
            'token_type' => 'Bearer',
            'trial_username_login' => true,
            'user' => $this->identity($user),
        ]);
    }

    public function logout(Request $request): Response
    {
        $accessToken = $request->user()?->currentAccessToken();

        if ($accessToken instanceof PersonalAccessToken) {
            $accessToken->delete();
        }

        return response()->noContent();
    }

    public function profile(Request $request): JsonResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        return response()->json($this->identity($user));
    }

    /** @return array<string,mixed> */
    private function identity(User $user, ?int $preferredVanId = null): array
    {
        $roles = $user->roles()
            ->orderBy('roles.code')
            ->pluck('roles.code')
            ->map(static fn ($code): string => (string) $code)
            ->values()
            ->all();

        $storeIds = $user->storeRoleAssignments()
            ->select('store_id')
            ->distinct()
            ->orderBy('store_id')
            ->pluck('store_id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();

        $driver = Driver::query()
            ->where('user_id', $user->getKey())
            ->where('is_active', true)
            ->first();

        $driverScope = $driver instanceof Driver ? [
            'driver_id' => (int) $driver->getKey(),
            'channel' => strtolower((string) $driver->driver_type),
            'store_id' => $driver->store_id === null ? null : (int) $driver->store_id,
        ] : null;

        $resolvedVanScope = $this->vanContexts->resolve($user, $preferredVanId);
        $canUseVan = $resolvedVanScope['selected'] !== null
            && $this->vanContexts->canUseRuntime($user, $resolvedVanScope['selected']);
        $vanScope = $canUseVan
            ? $resolvedVanScope
            : ['selected' => null, 'available' => [], 'selection_reason' => 'van_login_not_granted'];

        $effectivePermissions = $user->effectivePermissionCodes();
        if ($canUseVan && ! in_array('van.login', $effectivePermissions, true)) {
            $effectivePermissions[] = 'van.login';
            sort($effectivePermissions);
        }

        return [
            'id' => (int) $user->getKey(),
            'name' => (string) $user->name,
            'username' => $user->username === null ? null : (string) $user->username,
            'email' => (string) $user->email,
            'locale' => (string) $user->locale,
            'roles' => $roles,
            'permissions' => $effectivePermissions,
            'store_ids' => $storeIds,
            'driver_scope' => $driverScope,
            'van_scope' => $vanScope['selected'],
            'van_contexts' => $vanScope['available'],
            'van_context_selection_reason' => $vanScope['selection_reason'],
            'platform_customer' => $this->platformCustomers->isPlatformCustomer($user),
            'can_order' => (bool) $user->is_active && ! (Schema::hasTable('platform_customers')
                && DB::table('platform_customers')->where('user_id', $user->getKey())->where('is_active', false)->exists()),
            ...$this->retailMerchants->identityPayload($user),
        ];
    }
}
