<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CredentialAuthenticator
{
    public const AMBIGUOUS_PHONE_MESSAGE = 'برجاء الاتصال بخدمة العملاء لحل المشكلة';

    public function __construct(private readonly PhoneNormalizer $phones = new PhoneNormalizer) {}

    /** Distinct user ids owning this canonical phone across user/customer records. @return list<int> */
    public function phoneOwnerIds(string $canonical): array
    {
        $variants = $this->phones->variants($canonical);
        $suffix = substr(ltrim($canonical, '+'), -8);
        $ids = [];
        $sources = [
            'users' => ['id', 'phone_e164'],
            'customers' => ['user_id', 'phone'],
            'b2b_customers' => ['user_id', 'phone'],
            'b2c_customers' => ['user_id', 'phone'],
            'platform_customers' => ['user_id', 'phone'],
        ];
        foreach ($sources as $table => [$idColumn, $phoneColumn]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $phoneColumn)) {
                continue;
            }
            $rows = DB::table($table)
                ->whereNotNull($idColumn)->whereNotNull($phoneColumn)
                ->where(function ($q) use ($phoneColumn, $variants, $suffix): void {
                    $q->whereIn($phoneColumn, $variants)->orWhere($phoneColumn, 'like', '%'.$suffix);
                })
                ->limit(50)->get([$idColumn.' as owner_id', $phoneColumn.' as phone']);
            foreach ($rows as $row) {
                if ($this->phones->normalize((string) $row->phone) === $canonical) {
                    $ids[(int) $row->owner_id] = true;
                }
            }
        }

        return array_keys($ids);
    }

    /** Single active user for a phone, or null; ambiguous phones are rejected. */
    public function resolvePhoneUser(string $canonical): ?User
    {
        $ids = $this->phoneOwnerIds($canonical);
        if (count($ids) > 1) {
            throw ValidationException::withMessages([
                'identifier' => [self::AMBIGUOUS_PHONE_MESSAGE],
                'email' => [self::AMBIGUOUS_PHONE_MESSAGE],
                'phone' => [self::AMBIGUOUS_PHONE_MESSAGE],
            ]);
        }
        if ($ids === []) {
            return null;
        }
        $user = User::query()->find($ids[0]);

        return $user instanceof User && $user->is_active ? $user : null;
    }

    public function authenticatePhone(string $canonical, string $password): ?User
    {
        $user = $this->resolvePhoneUser($canonical);

        return $user && Hash::check($password, $user->password) ? $user : null;
    }

    /**
     * Phone identifiers are permitted only for explicitly mapped Arkan B2B
     * drivers. No customer, administrator or Van phone login is enabled here.
     */
    public function authenticateArkanDriver(string $identifier, string $password): ?User
    {
        $normalized = preg_replace('/[\s()-]+/', '', trim($identifier)) ?? '';
        if (! preg_match('/^\+?[0-9]{8,15}$/D', $normalized)) {
            return null;
        }
        $number = ltrim($normalized, '+');
        $users = User::query()
            ->whereIn('phone_e164', [$number, '+'.$number])
            ->where('is_active', true)
            ->whereExists(function ($query): void {
                $query->selectRaw('1')->from('drivers')
                    ->whereColumn('drivers.user_id', 'users.id')
                    ->where('drivers.driver_type', 'b2b')
                    ->where('drivers.is_active', true)
                    ->where(function ($mapped): void {
                        $mapped->whereExists(function ($legacy): void {
                            $legacy->selectRaw('1')->from('legacy_import_mappings')
                                ->whereColumn('legacy_import_mappings.target_id', 'drivers.id')
                                ->where('legacy_import_mappings.source_system', 'foodex_sqlserver')
                                ->where('legacy_import_mappings.source_table', 'wh_SalesReps')
                                ->where('legacy_import_mappings.target_table', 'drivers');
                        })->orWhereExists(function ($links): void {
                            $links->selectRaw('1')->from('arkan_import_links')
                                ->whereColumn('arkan_import_links.target_id', 'drivers.id')
                                ->where('arkan_import_links.source_system', 'foodex_sqlserver')
                                ->where('arkan_import_links.source_table', 'wh_SalesReps')
                                ->where('arkan_import_links.target_table', 'drivers');
                        });
                    });
            })
            ->whereExists(function ($roleQuery): void {
                $roleQuery->selectRaw('1')->from('role_user')
                    ->join('roles', 'roles.id', '=', 'role_user.role_id')
                    ->whereColumn('role_user.user_id', 'users.id')
                    ->where('roles.code', 'B2B_DRIVER')
                    ->where('roles.is_active', true);
            })
            ->limit(2)->get();
        if ($users->count() !== 1) {
            return null;
        }
        $user = $users->first();

        return $user && Hash::check($password, $user->password) ? $user : null;
    }

    public function authenticate(string $email, string $password): ?User
    {
        $user = User::query()
            ->whereRaw('LOWER(email) = ?', [Str::lower($email)])
            ->first();

        if (! $user || ! $user->is_active || ! Hash::check($password, $user->password)) {
            return null;
        }

        return $user;
    }
}
