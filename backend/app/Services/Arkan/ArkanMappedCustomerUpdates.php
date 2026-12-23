<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\DB;

final class ArkanMappedCustomerUpdates
{
    private function text(mixed $v): ?string
    {
        $s = mb_substr(trim((string) $v), 0, 255);

        return $s === '' ? null : $s;
    }

    private function sourceProfile(array $r): array
    {
        $name = $this->text($r['Name_Ar'] ?? null);
        if (! $name) {
            $name = $this->text($r['Name_En'] ?? null);
        }

        return ['name' => $name, 'phone' => $this->text($r['Mobile'] ?? null) ?? $this->text($r['Phone1'] ?? null), 'email' => $this->text($r['email'] ?? null), 'address' => $this->text($r['Address'] ?? null), 'address2' => $this->text($r['Address2'] ?? null)];
    }

    public function apply(array $row): string
    {
        if (! app(ArkanOperationalAccess::class)->canMaterialize()) {
            throw new \RuntimeException('Local only');
        }
        $key = (string) ($row['ID'] ?? '');
        if (! preg_match('/^[1-9][0-9]*$/D', $key)) {
            return 'invalid';
        }

        return DB::transaction(function () use ($row, $key) {
            $links = DB::table('arkan_import_links')->where('source_system', 'foodex_sqlserver')->where('source_table', 'wh_Customers')->where('source_key', $key)->where('scope_key', 'global')->get()->keyBy('target_table');
            $id = $links->get('customers')->target_id ?? null;
            if (! $id) {
                return 'unmapped';
            }
            $customer = DB::table('customers')->where('id', $id)->where('type', 'b2b')->lockForUpdate()->first();
            if (! $customer) {
                return 'conflict';
            }
            $native = ['customers' => $customer];
            foreach (['b2b_customers', 'platform_customers'] as $table) {
                $target = $links->get($table)->target_id ?? null;
                $p = $target ? DB::table($table)->where('id', $target)->where('legacy_customer_id', $id)->lockForUpdate()->first() : null;
                if (! $p) {
                    return 'conflict';
                }$native[$table] = $p;
            }
            $state = app(ArkanConvergence::class);
            $scope = 'customer.profile.'.$key;
            $old = $state->state($scope);
            if (! $old) {
                $raw = DB::table('legacy_import_mappings')->where('source_system', 'foodex_sqlserver')->where('source_table', 'wh_Customers')->where('source_key', $key)->where('target_table', 'customers')->value('metadata');
                $prior = json_decode($raw ?? '{}', true);
                if (isset($prior['source'])) {
                    $prior = $prior['source'];
                }
                if ($prior) {
                    $old = $this->sourceProfile($prior);
                }
            }
            $next = $this->sourceProfile($row);
            if (! $next['name']) {
                return 'invalid';
            }
            $conflicts = [];
            $stateNext = $old;
            foreach (['name', 'phone', 'email'] as $field) {
                $desired = $next[$field];
                $base = $old[$field] ?? null;
                if ($field === 'email' && $desired !== null && ! filter_var($desired, FILTER_VALIDATE_EMAIL)) {
                    $conflicts[] = $field;

                    continue;
                }
                if ($field === 'phone' && $desired !== null && strlen($desired) > 40) {
                    $conflicts[] = $field;

                    continue;
                }
                $same = true;
                $safe = true;
                foreach ($native as $table => $p) {
                    $value = $p->$field === null ? null : (string) $p->$field;
                    if ($value !== $desired) {
                        $same = false;
                    }
                    if ($value !== $desired && (! array_key_exists($field, $old) || $value !== $base)) {
                        $safe = false;
                    }
                    if ($field !== 'name' && $p->user_id !== null && $value !== $desired) {
                        $safe = false;
                    }
                    if ($field !== 'name' && $desired !== null && $value !== $desired && DB::table($table)->where($field, $desired)->where('id', '!=', $p->id)->exists()) {
                        $safe = false;
                    }
                }
                if ($same) {
                    $stateNext[$field] = $desired;

                    continue;
                }
                if (! $safe) {
                    $conflicts[] = $field;

                    continue;
                }
                foreach ($native as $table => $p) {
                    DB::table($table)->where('id', $p->id)->update([$field => $desired, 'updated_at' => now()]);
                }
                if ($field === 'name') {
                    $account = DB::table('b2b_accounts')->where('customer_id', $id)->where('b2b_customer_id', $native['b2b_customers']->id)->lockForUpdate()->first();
                    if ($account && $account->company_name === $base) {
                        DB::table('b2b_accounts')->where('id', $account->id)->update(['company_name' => $desired, 'updated_at' => now()]);
                    }
                }
                $stateNext[$field] = $desired;
            }
            $addressId = DB::table('arkan_import_links')->where('source_system', 'foodex_sqlserver')->where('source_table', 'wh_Customers.Address')->where('source_key', $key.':primary')->where('target_table', 'addresses')->where('scope_key', 'global')->value('target_id');
            if ($addressId) {
                $address = DB::table('addresses')->where('id', $addressId)->where('customer_id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
                if ($address) {
                    foreach (['address' => 'line1', 'address2' => 'line2'] as $field => $column) {
                        $desired = $next[$field];
                        $current = $address->$column;
                        if ($current === $desired) {
                            $stateNext[$field] = $desired;

                            continue;
                        }
                        if (($column === 'line1' && $desired === null) || ! array_key_exists($field, $old) || $current !== $old[$field]) {
                            $conflicts[] = $field;

                            continue;
                        }
                        DB::table('addresses')->where('id', $addressId)->update([$column => $desired, 'updated_at' => now()]);
                        $stateNext[$field] = $desired;
                    }
                }
            }
            $stateNext['conflicts'] = $conflicts;
            $state->save($scope, $stateNext);

            return $conflicts ? 'conflict' : 'applied';
        }, 3);
    }
}
