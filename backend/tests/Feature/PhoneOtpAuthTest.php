<?php

namespace Tests\Feature;

use App\Models\SmsProviderSetting;
use App\Models\User;
use App\Services\CredentialAuthenticator;
use App\Services\PhoneNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PhoneOtpAuthTest extends TestCase
{
    use RefreshDatabase;

    private ?string $sentCode = null;

    public function test_phone_normalizer_cases(): void
    {
        $n = new PhoneNormalizer;
        $this->assertSame('+201012345678', $n->normalize('010 1234-5678'));
        $this->assertSame('+201012345678', $n->normalize('+20 101 234 5678'));
        $this->assertSame('+201012345678', $n->normalize('00201012345678'));
        $this->assertSame('+201012345678', $n->normalize('1012345678'));
        $this->assertSame('+96598765432', $n->normalize('98765432'));
        $this->assertSame('+96598765432', $n->normalize('+965 9876 5432'));
        $this->assertSame('+96598765432', $n->normalize('0096598765432'));
        $this->assertSame('+14155552671', $n->normalize('+1 (415) 555-2671'));
        $this->assertNull($n->normalize('010123'));
        $this->assertNull($n->normalize('not-a-phone'));
        $this->assertNull($n->normalize('+201312345678')); // invalid EG prefix
        $this->assertNull($n->normalize(''));
    }

    public function test_customer_phone_and_email_login(): void
    {
        $user = $this->customer('+201012345678');
        $this->postJson('/api/v1/auth/login', [
            'identifier' => '01012345678', 'password' => 'correct-password', 'app' => 'customer',
        ])->assertOk()->assertJsonPath('user.id', $user->id)->assertJsonPath('user.can_order', true);
        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email, 'password' => 'correct-password', 'app' => 'customer',
        ])->assertOk();
        $this->postJson('/api/v1/auth/login', [
            'identifier' => '01012345678', 'password' => 'wrong', 'app' => 'customer',
        ])->assertUnprocessable();
    }

    public function test_ambiguous_phone_rejected(): void
    {
        $this->customer('+201012345678');
        $other = User::query()->create([
            'name' => 'Other', 'email' => 'other@example.test',
            'password' => Hash::make('correct-password'), 'locale' => 'ar', 'is_active' => true,
        ]);
        DB::table('customers')->insert([
            'user_id' => $other->id, 'type' => 'b2c', 'name' => 'Other',
            'phone' => '01012345678', 'email' => $other->email,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->postJson('/api/v1/auth/login', [
            'identifier' => '+201012345678', 'password' => 'correct-password', 'app' => 'customer',
        ])->assertUnprocessable()
            ->assertJsonPath('errors.identifier.0', CredentialAuthenticator::AMBIGUOUS_PHONE_MESSAGE);
    }

    public function test_otp_disabled_then_enabled_flow_single_use(): void
    {
        $user = $this->customer('+201012345678');
        $this->postJson('/api/v1/auth/otp/request', ['phone' => '01012345678', 'app' => 'customer'])
            ->assertUnprocessable();
        $this->enableSms();
        $this->postJson('/api/v1/auth/otp/request', ['phone' => '01012345678', 'app' => 'customer'])
            ->assertOk()->assertJsonPath('sent', true);
        $this->assertNotNull($this->sentCode);
        $this->assertDatabaseMissing('phone_otp_codes', ['code_hash' => $this->sentCode]);
        $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => '+201012345678', 'code' => $this->sentCode, 'app' => 'customer',
        ])->assertOk()->assertJsonPath('token_type', 'Bearer')->assertJsonPath('user.id', $user->id);
        // Single use.
        $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => '+201012345678', 'code' => $this->sentCode, 'app' => 'customer',
        ])->assertUnprocessable();
    }

    public function test_otp_wrong_attempts_and_expiry(): void
    {
        $this->customer('+201012345678');
        $this->enableSms();
        $this->postJson('/api/v1/auth/otp/request', ['phone' => '01012345678', 'app' => 'customer'])->assertOk();
        $wrong = $this->sentCode === '000000' ? '111111' : '000000';
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/otp/verify', [
                'phone' => '01012345678', 'code' => $wrong, 'app' => 'customer',
            ])->assertUnprocessable();
        }
        // Attempts exhausted: even the right code fails.
        $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => '01012345678', 'code' => $this->sentCode, 'app' => 'customer',
        ])->assertUnprocessable();

        $this->postJson('/api/v1/auth/otp/request', ['phone' => '01012345678', 'app' => 'customer'])->assertOk();
        DB::table('phone_otp_codes')->whereNull('consumed_at')->update(['expires_at' => now()->subMinute()]);
        $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => '01012345678', 'code' => $this->sentCode, 'app' => 'customer',
        ])->assertUnprocessable();
    }

    public function test_otp_unknown_phone_creates_no_account(): void
    {
        $this->enableSms();
        $this->postJson('/api/v1/auth/otp/request', ['phone' => '01099998888', 'app' => 'customer'])
            ->assertOk()->assertJsonPath('sent', true);
        $this->assertSame(0, User::query()->count());
        $this->assertDatabaseCount('phone_otp_codes', 0);
    }

    private function customer(string $phone): User
    {
        $user = User::query()->create([
            'name' => 'Customer', 'email' => 'customer'.uniqid().'@example.test',
            'phone_e164' => $phone,
            'password' => Hash::make('correct-password'), 'locale' => 'ar', 'is_active' => true,
        ]);
        DB::table('customers')->insert([
            'user_id' => $user->id, 'type' => 'b2c', 'name' => 'Customer',
            'phone' => $phone, 'email' => $user->email,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $user;
    }

    private function enableSms(): void
    {
        SmsProviderSetting::query()->create([
            'provider' => 'advansys_bulk_sms', 'environment' => 'production', 'enabled' => true,
            'api_base_url' => 'https://hub.advansystelecom.com',
            'endpoint_path' => '/generalapiv12/api/bulkSMS/ForwardSMS',
            'api_token_encrypted' => 'secret-token', 'default_sender_name' => 'FOODEX',
            'default_country_code' => '20', 'operator_resolution_mode' => 'automatic',
            'request_timeout' => 5, 'retry_count' => 0, 'retry_backoff_seconds' => 0,
            'delivery_logging' => true, 'otp_sender_enabled' => true,
            'notification_sender_enabled' => false,
        ]);
        Http::fake(function ($request) {
            if (preg_match('/([0-9]{6})/', (string) $request['Message'], $m)) {
                $this->sentCode = $m[1];
            }

            return Http::response('1', 200);
        });
    }
}
