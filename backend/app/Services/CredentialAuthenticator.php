<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class CredentialAuthenticator
{
    /**
     * Phone identifiers are permitted only for explicitly mapped Arkan B2B
     * drivers. No customer, administrator or Van phone login is enabled here.
     */
    public function authenticateArkanDriver(string $identifier, string $password): ?User
    {
        if (! preg_match('/^\+?[0-9]{8,15}$/D', $identifier)) {
            return null;
        }
        $number = ltrim($identifier, '+');
        $users = User::query()
            ->whereIn('phone_e164', [$number, '+'.$number])
            ->where('is_active', true)
            ->whereExists(function ($query): void {
                $query->selectRaw('1')->from('drivers')
                    ->join('legacy_import_mappings', 'legacy_import_mappings.target_id', '=', 'drivers.id')
                    ->whereColumn('drivers.user_id', 'users.id')
                    ->where('drivers.driver_type', 'b2b')
                    ->where('drivers.is_active', true)
                    ->where('legacy_import_mappings.source_system', 'foodex_sqlserver')
                    ->where('legacy_import_mappings.source_table', 'wh_SalesReps')
                    ->where('legacy_import_mappings.target_table', 'drivers');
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
