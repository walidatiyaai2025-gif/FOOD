<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ArkanManagedProductGuard
{
    public const OWNERSHIP_ARKAN = 'ARKAN_OWNED';

    public const OWNERSHIP_FOODEX = 'FOODEX_OWNED';

    public const OWNERSHIP_DERIVED = 'DERIVED';

    /** @var array<string, list<string>> */
    private const ARKAN_OWNED_FIELDS = [
        'products' => ['price', 'cost_price', 'sku', 'barcode', 'unit_id', 'quantity', 'stock', 'category_id'],
        'customers' => ['credit_limit', 'opening_balance', 'balance'],
        'b2b_customers' => ['credit_limit', 'opening_balance', 'balance'],
        'b2b_accounts' => ['credit_limit', 'opening_balance', 'balance'],
        'warehouses' => ['code', 'name'],
    ];

    /** @var array<string, list<string>> */
    private const DERIVED_FIELDS = [
        'products' => ['available_stock', 'sellable_stock'],
        'customers' => ['computed_balance', 'reconciliation_diff'],
    ];

    public function __construct(
        private readonly ArkanPriceAuthority $priceAuthority,
        private readonly ArkanIntegrationSettings $settings,
    ) {}

    /**
     * Classify field ownership for an entity record (ARKAN_OWNED, FOODEX_OWNED, or DERIVED).
     * Independent B2C/native records not linked in arkan_import_links remain FOODEX_OWNED.
     *
     * @return array{managed_by_arkan:bool,source_table:string|null,source_key:string|null,last_synced_at:string|null,arkan_owned_fields:list<string>,derived_fields:list<string>}
     */
    public function ownershipSummary(string $targetTable, int $targetId): array
    {
        $link = DB::table('arkan_import_links')
            ->where('source_system', 'foodex_sqlserver')
            ->where('target_table', $targetTable)
            ->where('target_id', $targetId)
            ->first(['source_table', 'source_key', 'updated_at']);

        if ($link === null) {
            return [
                'managed_by_arkan' => false,
                'source_table' => null,
                'source_key' => null,
                'last_synced_at' => null,
                'arkan_owned_fields' => [],
                'derived_fields' => [],
            ];
        }

        return [
            'managed_by_arkan' => true,
            'source_table' => (string) $link->source_table,
            'source_key' => (string) $link->source_key,
            'last_synced_at' => $link->updated_at !== null ? (string) $link->updated_at : null,
            'arkan_owned_fields' => self::ARKAN_OWNED_FIELDS[$targetTable] ?? [],
            'derived_fields' => self::DERIVED_FIELDS[$targetTable] ?? [],
        ];
    }

    /**
     * Enforce centralized field-level write protection for Arkan-linked B2B records.
     * Ownership locks remain active even during outages, paused sync, or failed jobs.
     */
    public function assertFieldEditable(string $targetTable, int $targetId, string $field): void
    {
        $summary = $this->ownershipSummary($targetTable, $targetId);
        if (! $summary['managed_by_arkan']) {
            return;
        }

        if (in_array($field, self::DERIVED_FIELDS[$targetTable] ?? [], true)
            || in_array($field, self::ARKAN_OWNED_FIELDS[$targetTable] ?? [], true)) {
            throw ValidationException::withMessages([
                $field => [__('arkan_integration.managed_price_edit_blocked')],
            ]);
        }
    }

    public function assertPriceEditable(int $productId): void
    {
        if ($this->priceAuthority->isAuthoritative($productId)) {
            throw ValidationException::withMessages([
                'price' => [__('arkan_integration.managed_price_edit_blocked')],
            ]);
        }
    }

    public function assertQuantityEditable(int $productId): void
    {
        $state = $this->settings->snapshot();
        if (! app(ArkanGateService::class)->allowsRuntimeAuthority()
            || ! $state['enabled'] || ! $state['products_enabled'] || ! $state['stock_authority_enabled']) {
            return;
        }

        $linked = DB::table('arkan_import_links')
            ->where('source_system', 'foodex_sqlserver')
            ->where('source_table', 'wh_Items')
            ->where('target_table', 'products')
            ->where('target_id', $productId)->exists();

        // An empty/unavailable source snapshot is *not* permission to modify
        // native FOODEX stock while Arkan authority is enabled.
        if ($linked) {
            throw ValidationException::withMessages([
                'quantity' => [__('arkan_integration.managed_quantity_edit_blocked')],
            ]);
        }
    }
}
