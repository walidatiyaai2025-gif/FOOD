<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ArkanPriceAuthority
{
    public function __construct(private readonly ArkanIntegrationSettings $settings) {}

    public function isAuthoritative(int $productId): bool
    {
        $state = $this->settings->snapshot();
        if (! app(ArkanGateService::class)->allowsRuntimeAuthority()
            || ! $state['enabled'] || ! $state['products_enabled']
            || ! $state['price_authority_enabled'] || ! Schema::hasTable('arkan_import_links')) {
            return false;
        }

        return DB::table('arkan_import_links')
            ->where('source_system', 'foodex_sqlserver')
            ->where('source_table', 'wh_Items')
            ->where('target_table', 'products')
            ->where('target_id', $productId)->exists();
    }

    /**
     * Overlay current selected Arkan prices without mutating FOODEX price rules.
     * A normal OFF toggle returns all original results unmodified.
     *
     * @param  array<string,array<string,mixed>>  $resolved
     * @param  list<array{store_id:int,product_id:int}>  $targets
     * @return array<string,array<string,mixed>>
     */
    public function apply(array $resolved, array $targets, ?int $priceTierId, ?int $b2bCustomerId = null): array
    {
        $state = $this->settings->snapshot();
        if (! app(ArkanGateService::class)->allowsRuntimeAuthority()
            || ! $state['enabled'] || ! $state['products_enabled']
            || ! $state['price_authority_enabled'] || $targets === []) {
            return $resolved;
        }

        $ids = array_values(array_unique(array_column($targets, 'product_id')));
        $links = DB::table('arkan_import_links')
            ->where('source_system', 'foodex_sqlserver')
            ->where('source_table', 'wh_Items')
            ->where('target_table', 'products')
            ->whereIn('target_id', $ids)
            ->get(['target_id', 'source_key']);
        $sourceKeysByProduct = [];
        foreach ($links as $link) {
            $productId = (int) $link->target_id;
            if (isset($sourceKeysByProduct[$productId])
                && $sourceKeysByProduct[$productId] !== (string) $link->source_key) {
                throw new HttpException(409, 'Arkan product has conflicting source identities.');
            }
            $sourceKeysByProduct[$productId] = (string) $link->source_key;
        }
        if ($sourceKeysByProduct === []) {
            return $resolved;
        }
        if (app(ArkanSourceIdentityGuard::class)->conflictingProductIds($sourceKeysByProduct) !== []) {
            throw new HttpException(409, 'Arkan product source mapping conflicts with import provenance.');
        }

        $tier = $this->resolveSourceTier($priceTierId);

        $observations = DB::table('arkan_price_observations')
            ->whereIn('product_id', array_keys($sourceKeysByProduct))
            ->where('package_number', 1)
            ->where('tier_number', $tier)
            ->orderByDesc('id')
            ->get(['product_id', 'source_item_key', 'source_price']);

        $currentPrices = [];
        foreach ($observations as $observation) {
            $productId = (int) $observation->product_id;
            if ((string) ($sourceKeysByProduct[$productId] ?? '') !== (string) $observation->source_item_key) {
                continue;
            }
            $currentPrices[$productId] ??= (float) $observation->source_price;
        }

        $customerPrices = $this->customerContractPrices($b2bCustomerId, $sourceKeysByProduct, 1);

        foreach ($targets as $target) {
            $productId = (int) $target['product_id'];
            $storeId = (int) $target['store_id'];
            $allowed = DB::table('products')
                ->join('catalogs', 'catalogs.id', '=', 'products.catalog_id')
                ->where('products.id', $productId)
                ->where('catalogs.store_id', $storeId)
                ->whereRaw('LOWER(catalogs.channel) = ?', ['b2b'])
                ->where('catalogs.is_active', true)
                ->where('catalogs.is_migration_quarantine', false)
                ->exists();

            if (! $allowed) {
                continue;
            }

            $authoritativePrice = $customerPrices[$productId] ?? $currentPrices[$productId] ?? null;
            if (isset($sourceKeysByProduct[$productId]) && ($authoritativePrice === null || $authoritativePrice <= 0.0)) {
                // A linked product with missing or zero price for the approved source
                // and customer tier cannot silently fall back or sell at zero.
                throw new HttpException(409, 'Arkan price observation is missing or zero for the approved source and tier.');
            }
            if ($authoritativePrice === null) {
                continue;
            }

            $key = $storeId.':'.$productId;
            $native = $resolved[$key] ?? [
                'minimum_quantity' => 1.0,
                'ordering_increment' => 1.0,
                'pack_size' => 1.0,
                'case_size' => null,
                'pack_label' => null,
                'retail_reference_price' => null,
            ];
            $resolved[$key] = ['price' => $authoritativePrice, ...$native];
            // Native payload may already contain price: the Arkan authority MUST win.
            $resolved[$key]['price'] = $authoritativePrice;
        }

        return $resolved;
    }

    public function resolvePackagePrice(int $productId, ?int $priceTierId, ?int $b2bCustomerId, int $packageNumber): ?float
    {
        if (! $this->isAuthoritative($productId) || $packageNumber < 1 || $packageNumber > 5) {
            return null;
        }

        $sourceKeys = DB::table('arkan_import_links')
            ->where('source_system', 'foodex_sqlserver')
            ->where('source_table', 'wh_Items')
            ->where('target_table', 'products')
            ->where('target_id', $productId)
            ->distinct()->limit(2)->pluck('source_key');
        if ($sourceKeys->count() !== 1) {
            throw new HttpException(409, 'Arkan product has conflicting source identities.');
        }
        $sourceKey = (string) $sourceKeys->first();
        if (app(ArkanSourceIdentityGuard::class)->conflicts('wh_Items', $sourceKey, 'products', $productId)) {
            throw new HttpException(409, 'Arkan product source mapping conflicts with import provenance.');
        }

        $customerPrices = $this->customerContractPrices($b2bCustomerId, [$productId => $sourceKey], $packageNumber);
        if (isset($customerPrices[$productId])) {
            return $customerPrices[$productId];
        }

        $tier = $this->resolveSourceTier($priceTierId);
        $observation = DB::table('arkan_price_observations')
            ->where('product_id', $productId)
            ->where('source_item_key', $sourceKey)
            ->where('package_number', $packageNumber)
            ->where('tier_number', $tier)
            ->orderByDesc('id')
            ->value('source_price');

        if ($observation === null || (float) $observation <= 0.0) {
            throw new HttpException(409, 'Arkan package price observation is missing or zero for the approved source and tier.');
        }

        return round((float) $observation, 3);
    }

    private function resolveSourceTier(?int $priceTierId): int
    {
        if ($priceTierId === null) {
            return 5;
        }

        $sourceTiers = [];
        foreach (['arkan_import_links', 'legacy_import_mappings'] as $mappingTable) {
            if (! Schema::hasTable($mappingTable)) {
                continue;
            }
            foreach (DB::table($mappingTable)
                ->where('source_system', 'foodex_sqlserver')
                ->where('source_table', 'wh_PriceTypes')
                ->where('target_table', 'b2b_price_tiers')
                ->where('target_id', $priceTierId)
                ->distinct()->limit(3)->pluck('source_key') as $key) {
                $sourceTiers[(string) $key] = true;
            }
        }
        $distinctKeys = array_keys($sourceTiers);
        $sourceTier = count($distinctKeys) === 1 ? (string) $distinctKeys[0] : null;
        if ($sourceTier === null || ! ctype_digit($sourceTier)
            || (int) $sourceTier < 1 || (int) $sourceTier > 5) {
            // Never silently bill an assigned B2B tier using Arkan tier 5.
            throw new HttpException(409, 'Arkan price tier mapping is not approved for this B2B account.');
        }

        return (int) $sourceTier;
    }

    /**
     * @param  array<int,string>  $sourceKeysByProduct
     * @return array<int,float>
     */
    private function customerContractPrices(?int $b2bCustomerId, array $sourceKeysByProduct, int $packageNumber): array
    {
        if ($b2bCustomerId === null || $sourceKeysByProduct === [] || ! Schema::hasTable('arkan_customer_item_prices')) {
            return [];
        }

        $sourceCustomerKeys = [];
        foreach (['arkan_import_links', 'legacy_import_mappings'] as $mappingTable) {
            if (! Schema::hasTable($mappingTable)) {
                continue;
            }
            foreach (DB::table($mappingTable)
                ->where('source_system', 'foodex_sqlserver')
                ->where('source_table', 'wh_Customers')
                ->where('target_table', 'b2b_customers')
                ->where('target_id', $b2bCustomerId)
                ->pluck('source_key') as $key) {
                $sourceCustomerKeys[] = (string) $key;
            }
        }

        $rows = DB::table('arkan_customer_item_prices')
            ->where('package_number', $packageNumber)
            ->where(function ($query) use ($b2bCustomerId, $sourceCustomerKeys): void {
                $query->where('b2b_customer_id', $b2bCustomerId);
                if ($sourceCustomerKeys !== []) {
                    $query->orWhereIn('source_customer_id', array_values(array_unique(array_filter(array_map('intval', $sourceCustomerKeys)))));
                }
            })
            ->where(function ($query) use ($sourceKeysByProduct): void {
                $query->whereIn('product_id', array_keys($sourceKeysByProduct))
                    ->orWhereIn('source_item_id', array_values(array_filter(array_map('intval', $sourceKeysByProduct))));
            })
            ->orderByDesc('observed_at')
            ->get(['product_id', 'source_item_id', 'item_price', 'discount_percent']);

        $keyToProductId = array_flip($sourceKeysByProduct);
        $prices = [];
        foreach ($rows as $row) {
            $productId = $row->product_id !== null
                ? (int) $row->product_id
                : ($keyToProductId[(string) $row->source_item_id] ?? null);
            if ($productId === null || ! isset($sourceKeysByProduct[$productId])) {
                continue;
            }
            $net = (float) $row->item_price;
            if ($row->discount_percent !== null && (float) $row->discount_percent > 0 && (float) $row->discount_percent <= 100) {
                $net = round($net * (1 - ((float) $row->discount_percent / 100)), 3);
            }
            $prices[$productId] ??= max(0.0, round($net, 3));
        }

        return $prices;
    }
}
