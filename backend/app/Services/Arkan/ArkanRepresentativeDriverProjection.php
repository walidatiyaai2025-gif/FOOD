<?php

namespace App\Services\Arkan;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Provision a pending native driver identity for each Arkan representative.
 * Never merge by name, make up a telephone number, or authorize an account.
 */
final class ArkanRepresentativeDriverProjection
{
    public function apply(array $row): string
    {
        app(ArkanOperationalAccess::class)->assertMaterialization();
        $key = (string) ($row['ID'] ?? '');
        $name = trim((string) ($row['Name_Ar'] ?? $row['Name_En'] ?? ''));
        if (! preg_match('/^[1-9][0-9]*$/D', $key) || $name === '') {
            return 'invalid_source_identity';
        }
        if (! in_array((string) ($row['Status'] ?? ''), ['0', '1'], true)) {
            return 'unknown_source_status';
        }

        return DB::transaction(function () use ($key, $name, $row): string {
            $map = DB::table('legacy_import_mappings')
                ->where('source_system', 'foodex_sqlserver')
                ->where('source_table', 'wh_SalesReps')
                ->where('source_key', $key);
            $driverId = (clone $map)->where('target_table', 'drivers')->lockForUpdate()->value('target_id');
            if ($driverId !== null) {
                $driver = DB::table('drivers')->where('id', $driverId)->where('driver_type', 'b2b')->lockForUpdate()->first();
                if ($driver === null
                    || app(ArkanSourceIdentityGuard::class)->conflicts('wh_SalesReps', $key, 'drivers', (int) $driverId)
                    || (int) (clone $map)->where('target_table', 'users')->value('target_id') !== (int) $driver->user_id) {
                    return 'identity_conflict';
                }
                if ((string) $row['Status'] === '0') {
                    DB::table('drivers')->where('id', $driverId)->update(['is_active' => false, 'is_available' => false, 'updated_at' => now()]);
                    DB::table('users')->where('id', $driver->user_id)->update(['is_active' => false, 'updated_at' => now()]);
                    DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $driver->user_id)->delete();
                }

                return 'linked';
            }
            if (DB::table('arkan_import_links')->where('source_system', 'foodex_sqlserver')
                ->where('source_table', 'wh_SalesReps')->where('source_key', $key)
                ->whereIn('target_table', ['users', 'drivers'])->exists()
                || (clone $map)->where('target_table', 'users')->exists()) {
                return 'identity_conflict';
            }

            $stores = DB::table('stores')->join('store_types', 'store_types.id', '=', 'stores.store_type_id')
                ->where('store_types.code', 'B2B')->where('stores.is_active', true)->pluck('stores.id');
            $roles = DB::table('roles')->where('code', 'B2B_DRIVER')->where('is_active', true)->where('scope', 'global')->pluck('id');
            if ($stores->count() !== 1 || $roles->count() !== 1) {
                return 'ambiguous_store_or_role';
            }

            // The source has no telephone column. Reserve an internal, non-routable
            // email only to satisfy the required unique field; an admin must set
            // the real telephone/credentials before the account can be enabled.
            $email = 'arkan-rep-'.$key.'@drivers.invalid';
            if (DB::table('users')->where('email', $email)->exists()) {
                return 'identity_conflict';
            }
            $sourcePhone = trim((string) ($row['Mobile'] ?? $row['Phone1'] ?? ''));
            $userId = DB::table('users')->insertGetId([
                'name' => mb_substr($name, 0, 255),
                'email' => $email,
                'password' => Hash::make(Str::random(64)),
                'locale' => 'ar',
                'is_active' => false,
                'is_platform_customer' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('role_user')->insert(['role_id' => (int) $roles->first(), 'user_id' => $userId]);
            $driverId = DB::table('drivers')->insertGetId([
                'user_id' => $userId,
                'store_id' => (int) $stores->first(),
                'driver_type' => 'b2b',
                'is_active' => false,
                'is_available' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $metadata = json_encode([
                'source_key' => $key,
                'source_status' => (string) $row['Status'],
                'source_phone_hint' => $sourcePhone !== '' ? mb_substr($sourcePhone, 0, 40) : null,
                'pending_contact_verification' => true,
            ], JSON_THROW_ON_ERROR);
            foreach (['users' => $userId, 'drivers' => $driverId] as $target => $id) {
                DB::table('legacy_import_mappings')->insert([
                    'source_system' => 'foodex_sqlserver', 'source_table' => 'wh_SalesReps',
                    'source_key' => $key, 'target_table' => $target, 'target_id' => $id,
                    'source_hash' => hash('sha256', $metadata), 'metadata' => $metadata,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return 'created_pending_contact';
        }, 3);
    }

    public function synchronize(): array
    {
        app(ArkanOperationalAccess::class)->assertMaterialization();
        $result = [];
        DB::table('arkan_preview_rows')->where('environment', 'production')
            ->where('source_table', 'wh_SalesReps')
            ->select('id', 'payload')->chunkById(100, function ($rows) use (&$result): void {
                foreach ($rows as $row) {
                    $status = $this->apply(json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR));
                    $result[$status] = ($result[$status] ?? 0) + 1;
                }
            });

        return $result;
    }
}
