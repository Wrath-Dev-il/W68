<?php

namespace App\Services;

use App\Models\OnlineProduct;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ShopeeStockSyncService
{
    /**
     * Deferred product IDs accumulated while DB transactions are open or
     * across intermediate steps in a request/command lifecycle.
     *
     * @var array<int, string>
     */
    private static array $deferredProductIds = [];

    private static bool $terminatingRegistered = false;

    /**
     * Track last successfully pushed stock per product ID within the current
     * PHP execution so back-to-back observer + explicit sync calls do not emit
     * redundant API calls for the same unchanged balance.
     *
     * @var array<int, int>
     */
    private static array $pushedStockByProductId = [];

    /**
     * Reset in-memory batch state (useful in automated tests or workers).
     */
    public static function resetRuntimeState(): void
    {
        self::$deferredProductIds = [];
        self::$pushedStockByProductId = [];
    }

    public static function isAutoSyncEnabled(): bool
    {
        return (bool) config('services.shopee.auto_stock_sync', true);
    }

    /**
     * Extract the numeric Shopee item_id from a linked online_products row.
     */
    public static function extractItemId(OnlineProduct $connection): ?int
    {
        foreach ([$connection->product_code, $connection->sku] as $value) {
            if (preg_match('/^SHOPEE-(\d+)$/i', trim((string) $value), $match)) {
                $itemId = (int) $match[1];
                if ($itemId > 0) {
                    return $itemId;
                }
            }
        }

        return null;
    }

    /**
     * Queue product IDs for Shopee stock push; pushes immediately once all
     * relevant database transactions have committed, or defers until commit /
     * application termination.
     */
    public static function queueProducts(iterable $productIds, string $reason = 'system_update', bool $force = false): array
    {
        if (!$force && !self::isAutoSyncEnabled()) {
            return [
                'success' => true,
                'skipped' => true,
                'reason' => 'auto_stock_sync_disabled',
                'queued' => 0,
                'pushed' => 0,
            ];
        }

        $ids = self::normalizeProductIds($productIds);
        if ($ids === []) {
            return [
                'success' => true,
                'queued' => 0,
                'pushed' => 0,
            ];
        }

        foreach ($ids as $productId) {
            self::$deferredProductIds[$productId] = $reason;
        }

        self::registerTerminatingFlush();

        if (!self::hasOpenInventoryTransaction()) {
            return self::flushQueuedSyncs($force);
        }

        return [
            'success' => true,
            'deferred' => true,
            'queued' => count(self::$deferredProductIds),
            'pushed' => 0,
        ];
    }

    /**
     * Flush any queued Shopee stock syncs once all DB transactions are committed.
     */
    public static function flushQueuedSyncs(bool $force = false): array
    {
        if (self::$deferredProductIds === []) {
            return [
                'success' => true,
                'queued' => 0,
                'pushed' => 0,
            ];
        }

        if (self::hasOpenInventoryTransaction()) {
            return [
                'success' => true,
                'deferred' => true,
                'queued' => count(self::$deferredProductIds),
                'pushed' => 0,
            ];
        }

        $queued = self::$deferredProductIds;
        self::$deferredProductIds = [];
        $reasons = array_values(array_unique(array_values($queued)));
        $reason = implode(',', $reasons) ?: 'queued_flush';

        return self::syncProducts(array_keys($queued), $reason, $force);
    }

    /**
     * Synchronously push the authoritative system On Hand stock for every
     * Shopee-linked online_products entry matching the given product IDs.
     */
    public static function syncProducts(iterable $productIds, string $reason = 'system_update', bool $force = false): array
    {
        if (!$force && !self::isAutoSyncEnabled()) {
            return [
                'success' => true,
                'skipped' => true,
                'reason' => 'auto_stock_sync_disabled',
                'checked' => 0,
                'pushed' => 0,
                'errors' => [],
            ];
        }

        $ids = self::normalizeProductIds($productIds);
        if ($ids === []) {
            return [
                'success' => true,
                'checked' => 0,
                'pushed' => 0,
                'errors' => [],
            ];
        }

        // Remove any just-synced IDs from the deferred map so terminating()
        // won't repeat the same push cleanly when called directly.
        foreach ($ids as $id) {
            unset(self::$deferredProductIds[$id]);
        }

        try {
            $connections = self::linkedConnectionsForProductIds($ids);
        } catch (\Throwable $e) {
            Log::warning('[SHOPEE STOCK SYNC] Failed to query linked online_products.', [
                'reason' => $reason,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'checked' => 0,
                'pushed' => 0,
                'errors' => [$e->getMessage()],
            ];
        }

        if ($connections->isEmpty()) {
            return [
                'success' => true,
                'checked' => 0,
                'pushed' => 0,
                'errors' => [],
            ];
        }

        $linkedProductIds = $connections->pluck('product_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $stocks = self::resolveAuthoritativeStocks($linkedProductIds);

        if (!$force) {
            $pendingConnections = $connections->filter(function (OnlineProduct $conn) use ($stocks) {
                $pid = (int) $conn->product_id;
                $target = $stocks[$pid] ?? 0;

                return !array_key_exists($pid, self::$pushedStockByProductId)
                    || self::$pushedStockByProductId[$pid] !== $target;
            })->values();

            if ($pendingConnections->isEmpty()) {
                return [
                    'success' => true,
                    'checked' => $connections->count(),
                    'pushed' => 0,
                    'deduped' => true,
                    'errors' => [],
                ];
            }

            $connections = $pendingConnections;
        }

        try {
            /** @var ShopeeService $service */
            $service = app(ShopeeService::class);
            if (!$service->isReady()) {
                $msg = 'Shopee API is not configured. Missing: ' . implode(', ', $service->getMissingCredentials());
                Log::warning('[SHOPEE STOCK SYNC] Push skipped: ' . $msg, ['reason' => $reason]);

                return [
                    'success' => false,
                    'checked' => $connections->count(),
                    'pushed' => 0,
                    'errors' => [$msg],
                ];
            }

            if ($service->requiresReauthorization()) {
                $msg = 'Shopee authorization has expired. Please reauthorize at /admin/shopee/authorization.';
                Log::warning('[SHOPEE STOCK SYNC] Push skipped: ' . $msg, ['reason' => $reason]);

                return [
                    'success' => false,
                    'checked' => $connections->count(),
                    'pushed' => 0,
                    'reauthorization_required' => true,
                    'errors' => [$msg],
                ];
            }
        } catch (\Throwable $e) {
            Log::warning('[SHOPEE STOCK SYNC] ShopeeService initialization failed.', [
                'reason' => $reason,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'checked' => $connections->count(),
                'pushed' => 0,
                'errors' => [$e->getMessage()],
            ];
        }

        $checked = 0;
        $pushed = 0;
        $errors = [];
        $pushedByProduct = [];
        $failedProductIds = [];

        foreach ($connections as $connection) {
            $checked++;
            $pid = (int) $connection->product_id;
            $target = $stocks[$pid] ?? 0;

            $result = self::pushOnlineProductConnection($connection, $target, $service);
            if (($result['success'] ?? false) === true) {
                $pushed++;
                $pushedByProduct[$pid] = $target;
            } else {
                $failedProductIds[$pid] = true;
                $errors[] = (string) ($result['message'] ?? $result['error'] ?? ('Product #' . $pid . ' update failed'));
                if (!empty($result['reauthorization_required'])) {
                    break;
                }
            }
        }

        foreach ($pushedByProduct as $pid => $target) {
            if (!isset($failedProductIds[$pid])) {
                self::$pushedStockByProductId[$pid] = $target;
            }
        }

        if ($pushed > 0 || $errors !== []) {
            Log::info('[SHOPEE STOCK SYNC] Synchronized linked product stock.', [
                'reason' => $reason,
                'checked' => $checked,
                'pushed' => $pushed,
                'errors' => array_slice($errors, 0, 10),
            ]);
        }

        return [
            'success' => $errors === [],
            'checked' => $checked,
            'pushed' => $pushed,
            'errors' => $errors,
        ];
    }

    /**
     * Push a single OnlineProduct row's target On Hand stock (or resolved
     * authoritative stock if $targetStock is omitted) to Shopee.
     */
    public static function pushOnlineProductConnection(
        OnlineProduct $onlineProduct,
        ?int $targetStock = null,
        ?ShopeeService $service = null
    ): array {
        if (empty($onlineProduct->product_id)) {
            return [
                'success' => false,
                'skipped' => true,
                'message' => 'Online product is not linked to a system product.',
            ];
        }

        $itemId = self::extractItemId($onlineProduct);
        if (!$itemId) {
            return [
                'success' => false,
                'message' => 'Linked online product has no SHOPEE-{item_id} code.',
            ];
        }

        $productId = (int) $onlineProduct->product_id;
        if ($targetStock === null) {
            $stocks = self::resolveAuthoritativeStocks([$productId]);
            $stock = $stocks[$productId] ?? 0;
        } else {
            $stock = max(0, $targetStock);
        }

        /** @var ShopeeService $service */
        $service = $service ?: app(ShopeeService::class);
        if (!$service->isReady()) {
            return [
                'success' => false,
                'message' => 'Shopee API is not configured. Missing: ' . implode(', ', $service->getMissingCredentials()),
                'item_id' => $itemId,
                'stock' => $stock,
            ];
        }

        $preferredModelId = !empty($onlineProduct->shopee_model_id)
            ? (int) $onlineProduct->shopee_model_id
            : null;
        $localSku = trim((string) ($onlineProduct->sku ?? ''));

        $result = $service->updateItemStock($itemId, $stock, $preferredModelId);
        if (($result['success'] ?? false) === true) {
            self::$pushedStockByProductId[$productId] = $stock;

            return array_merge($result, [
                'item_id' => $itemId,
                'stock' => $stock,
                'model_id' => $preferredModelId,
            ]);
        }

        // If auth expired or HTTP transport failed, return cleanly without redundant fallback requests.
        $errorMessage = (string) ($result['error'] ?? '');
        if (!empty($result['reauthorization_required']) || str_starts_with($errorMessage, 'Connection to Shopee failed:')) {
            return array_merge($result, [
                'message' => $errorMessage ?: 'Shopee stock update failed.',
                'item_id' => $itemId,
                'stock' => $stock,
                'model_id' => $preferredModelId,
            ]);
        }

        // Fallback: inspect raw item base info for location_id (multi-warehouse)
        // or Shopee variation models when the simple single-SKU payload fails.
        $itemInfo = $service->getRawItemBaseInfo($itemId);
        if (($itemInfo['success'] ?? false) !== true || empty($itemInfo['item'])) {
            return array_merge($result, [
                'message' => $errorMessage ?: 'Shopee stock update failed.',
                'item_id' => $itemId,
                'stock' => $stock,
                'model_id' => $preferredModelId,
            ]);
        }

        $itemData = (array) $itemInfo['item'];
        $locationId = self::extractLocationId($itemData);
        $hasModels = !empty($itemData['has_model']) || !empty($itemData['tier_variation']);

        if ($hasModels && $preferredModelId === null) {
            $modelListResult = $service->getModelList($itemId);
            if (($modelListResult['success'] ?? false) !== true) {
                $modelErr = (string) ($modelListResult['error'] ?? $errorMessage ?: 'Unable to fetch Shopee variations.');
                return [
                    'success' => false,
                    'error' => $modelErr,
                    'message' => 'SHOPEE-' . $itemId . ': ' . $modelErr,
                    'item_id' => $itemId,
                    'stock' => $stock,
                ];
            }

            $models = (array) ($modelListResult['models'] ?? []);
            $candidateCodes = [];
            try {
                $productRow = DB::connection('masterlist')
                    ->table('products')
                    ->where('id', $productId)
                    ->first(['product_code', 'product_code2', 'part_number', 'pricelist_code', 'pricelist_code2']);
                if ($productRow) {
                    $candidateCodes = [
                        (string) ($productRow->product_code ?? ''),
                        (string) ($productRow->product_code2 ?? ''),
                        (string) ($productRow->part_number ?? ''),
                        (string) ($productRow->pricelist_code ?? ''),
                        (string) ($productRow->pricelist_code2 ?? ''),
                    ];
                }
            } catch (\Throwable) {
                $candidateCodes = [];
            }
            $resolvedModel = self::matchVariationModel($models, $localSku, $candidateCodes);

            if ($resolvedModel === null) {
                $msg = count($models) > 1
                    ? 'SHOPEE-' . $itemId . ': item has multiple variations and no matching model_id/SKU.'
                    : 'SHOPEE-' . $itemId . ': variation model could not be resolved.';
                return [
                    'success' => false,
                    'error' => $msg,
                    'message' => $msg,
                    'item_id' => $itemId,
                    'stock' => $stock,
                ];
            }

            $resolvedModelId = (int) ($resolvedModel['model_id'] ?? 0);
            $resolvedLocationId = self::extractLocationId($resolvedModel) ?: $locationId;
            $retryResult = $service->updateItemStock($itemId, $stock, $resolvedModelId, $resolvedLocationId);

            if (($retryResult['success'] ?? false) === true) {
                self::$pushedStockByProductId[$productId] = $stock;
            }

            return array_merge($retryResult, [
                'message' => ($retryResult['success'] ?? false) ? 'OK' : ($retryResult['error'] ?? 'Shopee variation stock update failed.'),
                'item_id' => $itemId,
                'stock' => $stock,
                'model_id' => $resolvedModelId,
            ]);
        }

        if ($locationId !== null) {
            $retryResult = $service->updateItemStock($itemId, $stock, $preferredModelId, $locationId);
            if (($retryResult['success'] ?? false) === true) {
                self::$pushedStockByProductId[$productId] = $stock;
            }

            return array_merge($retryResult, [
                'message' => ($retryResult['success'] ?? false) ? 'OK' : ($retryResult['error'] ?? 'Shopee stock update failed.'),
                'item_id' => $itemId,
                'stock' => $stock,
                'model_id' => $preferredModelId,
                'location_id' => $locationId,
            ]);
        }

        return array_merge($result, [
            'message' => $errorMessage ?: 'Shopee stock update failed.',
            'item_id' => $itemId,
            'stock' => $stock,
            'model_id' => $preferredModelId,
        ]);
    }

    /**
     * Compare linked online_products against live Shopee stock and push
     * any product whose Shopee stock differs from the authoritative system On Hand
     * (or all matching linked products when $forcePush is true).
     */
    public static function reconcileAllLinkedProducts(
        ?ShopeeService $service = null,
        int $maxUpdates = 0,
        ?int $onlyProductId = null,
        ?string $search = null,
        bool $forcePush = false,
        ?callable $onItem = null
    ): array {
        $service = $service ?: app(ShopeeService::class);
        if (!$service->isReady()) {
            throw new \RuntimeException(
                'Shopee API is not configured. Missing: ' . implode(', ', $service->getMissingCredentials())
            );
        }

        if ($service->requiresReauthorization()) {
            throw new \RuntimeException(
                'Shopee authorization has expired. Please reauthorize at /admin/shopee/authorization.'
            );
        }

        $query = OnlineProduct::on('masterlist')->whereNotNull('product_id');
        if ($onlyProductId !== null && $onlyProductId > 0) {
            $query->where('product_id', $onlyProductId);
        }
        $connections = $query->get(['id', 'product_id', 'product_code', 'name', 'sku', 'is_converted']);

        $allProductIds = $connections->pluck('product_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $systemProductsById = $allProductIds === []
            ? collect()
            : DB::connection('masterlist')
                ->table('products')
                ->whereIn('id', $allProductIds)
                ->get(['id', 'product_code', 'part_number', 'description', 'on_hand', 'actual_qty'])
                ->keyBy('id');

        $searchNeedle = mb_strtolower(trim((string) ($search ?? '')));

        $linkedEntries = [];
        $linkedProductIds = [];
        foreach ($connections as $connection) {
            $itemId = self::extractItemId($connection);
            $pid = (int) ($connection->product_id ?? 0);
            if (!$itemId || $pid <= 0) {
                continue;
            }

            $sysProduct = $systemProductsById->get($pid);
            if ($searchNeedle !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    (string) $pid,
                    (string) ($sysProduct->product_code ?? ''),
                    (string) ($sysProduct->part_number ?? ''),
                    (string) ($sysProduct->description ?? ''),
                    (string) ($connection->product_code ?? ''),
                    (string) ($connection->sku ?? ''),
                    (string) ($connection->name ?? ''),
                    (string) $itemId,
                ]));
                if (!str_contains($haystack, $searchNeedle)) {
                    continue;
                }
            }

            $linkedEntries[] = [
                'item_id' => $itemId,
                'connection' => $connection,
                'product' => $sysProduct,
            ];
            $linkedProductIds[$pid] = $pid;
        }

        $ledgerBalances = ProductStockSyncService::latestBalances(array_values($linkedProductIds));
        $stocks = self::resolveAuthoritativeStocks(array_values($linkedProductIds), $ledgerBalances);
        $itemIds = array_values(array_unique(array_map(fn ($e) => (string) $e['item_id'], $linkedEntries)));

        [$shopeeStock, $lookupErrorsByItem, $lookupGlobalWarning] = $itemIds === []
            ? [[], [], null]
            : self::fetchShopeeStockMapForItemIds($service, $itemIds);

        $checked = 0;
        $updated = 0;
        $inSync = 0;
        $pending = 0;
        $ledgerMismatchCount = 0;
        $errors = [];

        foreach ($linkedEntries as $entry) {
            $itemId = (int) $entry['item_id'];
            /** @var OnlineProduct $connection */
            $connection = $entry['connection'];
            $sysProduct = $entry['product'];
            $pid = (int) $connection->product_id;
            $checked++;

            $target = $stocks[$pid] ?? 0;
            $current = $shopeeStock[(string) $itemId] ?? null;
            $masterOnHand = $sysProduct ? (int) ($sysProduct->on_hand ?? 0) : null;
            $ledgerBalance = array_key_exists($pid, $ledgerBalances) ? (int) $ledgerBalances[$pid] : null;
            if ($masterOnHand !== null && $ledgerBalance !== null && $masterOnHand !== $ledgerBalance) {
                $ledgerMismatchCount++;
            }

            $detailBase = [
                'product_id' => $pid,
                'product_code' => (string) ($sysProduct->product_code ?? ''),
                'description' => (string) ($sysProduct->description ?? ''),
                'on_hand' => $masterOnHand,
                'ledger_balance' => $ledgerBalance,
                'target_stock' => $target,
                'shopee_item_id' => $itemId,
                'shopee_stock' => $current,
            ];

            if (!$forcePush && $current !== null && $current === $target) {
                $inSync++;
                if ($onItem !== null) {
                    $onItem($detailBase + ['action' => 'in_sync', 'model_id' => null, 'error' => null]);
                }
                continue;
            }

            if ($maxUpdates > 0 && $updated >= $maxUpdates) {
                $pending++;
                if ($onItem !== null) {
                    $onItem($detailBase + ['action' => 'pending', 'model_id' => null, 'error' => null]);
                }
                continue;
            }

            $result = self::pushOnlineProductConnection($connection, $target, $service);
            unset($lookupErrorsByItem[(string) $itemId]);
            if (($result['success'] ?? false) === true) {
                $updated++;
                if ($onItem !== null) {
                    $onItem($detailBase + [
                        'action' => 'updated',
                        'model_id' => $result['model_id'] ?? null,
                        'location_id' => $result['location_id'] ?? null,
                        'error' => null,
                    ]);
                }
            } else {
                $errMsg = (string) ($result['message'] ?? $result['error'] ?? 'update failed');
                $errors[] = str_starts_with($errMsg, 'SHOPEE-' . $itemId) ? $errMsg : ('SHOPEE-' . $itemId . ': ' . $errMsg);
                if ($onItem !== null) {
                    $onItem($detailBase + ['action' => 'failed', 'model_id' => $result['model_id'] ?? null, 'error' => $errMsg]);
                }
                if (!empty($result['reauthorization_required'])) {
                    break;
                }
            }
        }

        foreach ($lookupErrorsByItem as $itemIdKey => $lookupError) {
            $errors[] = 'SHOPEE-' . $itemIdKey . ': ' . $lookupError;
        }
        if ($lookupGlobalWarning !== null && $errors === [] && $updated === 0) {
            $errors[] = $lookupGlobalWarning;
        }

        $message = "checked {$checked}, updated {$updated}, in sync {$inSync}";
        if ($pending > 0) {
            $message .= ", {$pending} pending";
        }
        if ($errors !== []) {
            $message .= ', ' . count($errors) . ' failed';
        }

        $isFiltered = ($onlyProductId !== null && $onlyProductId > 0) || $searchNeedle !== '';
        $status = [
            'success' => $errors === [],
            'message' => $message,
            'summary' => [
                'linked_items_checked' => $checked,
                'updated_shopee_items' => $updated,
                'in_sync_items' => $inSync,
                'pending_items' => $pending,
                'on_hand_ledger_mismatches' => $ledgerMismatchCount,
                'errors' => array_slice($errors, 0, 10),
            ],
            'mode' => 'stock',
            'finished_at' => now('Asia/Manila')->toDateTimeString(),
            'timezone' => 'Asia/Manila',
        ];

        if (!$isFiltered) {
            app(ShopeePriceSyncService::class)->storeStatus($status, 'fallback');
        }

        Log::info('[SHOPEE STOCK SYNC] Full reconciliation finished.', $status['summary']);

        return $status;
    }

    /**
     * Resolve authoritative On Hand quantities for product IDs:
     * uses latest product_ledgers.balance_stock when present, falling back to
     * masterlist.products.on_hand only for products with no ledger entries.
     *
     * @param  array<int,int>  $productIds
     * @param  array<int,int>|null  $preloadedBalances
     * @return array<int,int>
     */
    public static function resolveAuthoritativeStocks(array $productIds, ?array $preloadedBalances = null): array
    {
        $ids = self::normalizeProductIds($productIds);
        if ($ids === []) {
            return [];
        }

        $balances = $preloadedBalances !== null
            ? $preloadedBalances
            : ProductStockSyncService::latestBalances($ids);
        $missingLedgerIds = array_values(array_diff($ids, array_map('intval', array_keys($balances))));

        $fallbackOnHand = [];
        if ($missingLedgerIds !== []) {
            $fallbackOnHand = DB::connection('masterlist')
                ->table('products')
                ->whereIn('id', $missingLedgerIds)
                ->pluck('on_hand', 'id')
                ->mapWithKeys(fn ($val, $id) => [(int) $id => max(0, (int) $val)])
                ->all();
        }

        $resolved = [];
        foreach ($ids as $pid) {
            if (array_key_exists($pid, $balances)) {
                $resolved[$pid] = max(0, (int) $balances[$pid]);
            } else {
                $resolved[$pid] = max(0, (int) ($fallbackOnHand[$pid] ?? 0));
            }
        }

        return $resolved;
    }

    /**
     * @param  array<int,int>  $productIds
     */
    private static function linkedConnectionsForProductIds(array $productIds): Collection
    {
        return OnlineProduct::on('masterlist')
            ->whereIn('product_id', $productIds)
            ->get(['id', 'product_id', 'product_code', 'sku', 'is_converted'])
            ->filter(fn (OnlineProduct $conn) => self::extractItemId($conn) !== null)
            ->values();
    }

    /**
     * Fetch live Shopee stock per item_id in chunks, splitting failing chunks so
     * a single deleted or problematic Shopee listing does not abort the rest.
     *
     * @param  array<int,string>  $itemIds
     * @return array{0:array<string,int>,1:array<string,string>,2:?string}
     */
    private static function fetchShopeeStockMapForItemIds(ShopeeService $service, array $itemIds): array
    {
        $shopeeStock = [];
        $itemErrors = [];
        $globalWarning = null;

        foreach (array_chunk($itemIds, 25) as $chunk) {
            $fetched = $service->getProductsByItemIds($chunk);
            if (($fetched['success'] ?? false) === true) {
                self::recordFetchedProducts($shopeeStock, $fetched['products'] ?? []);
                continue;
            }

            if (!empty($fetched['reauthorization_required'])) {
                throw new \RuntimeException((string) ($fetched['error'] ?? 'Shopee reauthorization required.'));
            }

            // Split failed chunks down to sub-batches of 5 so one bad item_id is isolated.
            $subSuccessCount = 0;
            $failedSubChunks = [];
            foreach (array_chunk($chunk, 5) as $subChunk) {
                $subFetched = $service->getProductsByItemIds($subChunk);
                if (($subFetched['success'] ?? false) === true) {
                    $subSuccessCount++;
                    self::recordFetchedProducts($shopeeStock, $subFetched['products'] ?? []);
                    continue;
                }

                if (!empty($subFetched['reauthorization_required'])) {
                    throw new \RuntimeException((string) ($subFetched['error'] ?? 'Shopee reauthorization required.'));
                }

                $failedSubChunks[] = [
                    'ids' => $subChunk,
                    'error' => (string) ($subFetched['error'] ?? 'Shopee item lookup failed.'),
                ];
            }

            // If every single sub-chunk failed, Shopee's batch read API is transiently degraded;
            // skip extra batch pre-reads and let per-item stock pushes proceed directly.
            if ($subSuccessCount === 0 && count($failedSubChunks) > 1) {
                $globalWarning = (string) ($fetched['error'] ?? $failedSubChunks[0]['error'] ?? 'Failed to fetch current Shopee stock.');
                Log::warning('[SHOPEE STOCK SYNC] Bulk base-info read degraded; continuing with direct stock pushes.', [
                    'error' => $globalWarning,
                ]);
                break;
            }

            foreach ($failedSubChunks as $failedSub) {
                if (count($failedSub['ids']) === 1) {
                    $singleId = (string) $failedSub['ids'][0];
                    $itemErrors[$singleId] = $failedSub['error'];
                    continue;
                }

                foreach ($failedSub['ids'] as $singleId) {
                    $singleFetched = $service->getProductsByItemIds([(string) $singleId]);
                    if (($singleFetched['success'] ?? false) === true) {
                        self::recordFetchedProducts($shopeeStock, $singleFetched['products'] ?? []);
                    } elseif (!empty($singleFetched['reauthorization_required'])) {
                        throw new \RuntimeException((string) ($singleFetched['error'] ?? 'Shopee reauthorization required.'));
                    } else {
                        $itemErrors[(string) $singleId] = (string) ($singleFetched['error'] ?? 'Shopee item lookup failed.');
                    }
                }
            }
        }

        return [$shopeeStock, $itemErrors, $globalWarning];
    }

    /**
     * @param  array<string,int>  $shopeeStock
     * @param  array<int,array<string,mixed>>  $products
     */
    private static function recordFetchedProducts(array &$shopeeStock, array $products): void
    {
        foreach ($products as $shopeeProduct) {
            if (isset($shopeeProduct['id'])) {
                $shopeeStock[(string) ((int) $shopeeProduct['id'])] = (int) ($shopeeProduct['stock'] ?? 0);
            }
        }
    }

    /**
     * @return array<int,int>
     */
    private static function normalizeProductIds(iterable $productIds): array
    {
        return collect($productIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    private static function hasOpenInventoryTransaction(): bool
    {
        foreach (['mysql', 'system', 'masterlist', 'ledger', 'sales', 'purchase'] as $connectionName) {
            try {
                if (DB::connection($connectionName)->transactionLevel() > 0) {
                    return true;
                }
            } catch (\Throwable) {
                // Ignore unconfigured or unused connection names.
            }
        }

        return false;
    }

    private static function registerTerminatingFlush(): void
    {
        if (self::$terminatingRegistered) {
            return;
        }

        self::$terminatingRegistered = true;

        try {
            app()->terminating(function (): void {
                try {
                    self::flushQueuedSyncs();
                } catch (\Throwable $e) {
                    Log::warning('[SHOPEE STOCK SYNC] Terminating flush failed.', [
                        'error' => $e->getMessage(),
                    ]);
                }
            });
        } catch (\Throwable) {
            self::$terminatingRegistered = false;
        }
    }

    private static function extractLocationId(array $data): ?string
    {
        foreach ((array) ($data['stock_info_v2']['seller_stock'] ?? []) as $sellerStockRow) {
            if (is_array($sellerStockRow)) {
                $loc = trim((string) ($sellerStockRow['location_id'] ?? ''));
                if ($loc !== '') {
                    return $loc;
                }
            }
        }

        return null;
    }

    private static function matchVariationModel(array $models, string $localSku, array $candidateCodes = []): ?array
    {
        if ($models === []) {
            return null;
        }

        $needles = [];
        foreach (array_merge([$localSku], $candidateCodes) as $candidate) {
            $clean = trim((string) $candidate);
            if ($clean !== '' && !preg_match('/^SHOPEE-\d+$/i', $clean)) {
                $needles[] = mb_strtolower($clean);
            }
        }
        $needles = array_values(array_unique($needles));

        foreach ($needles as $needle) {
            foreach ($models as $model) {
                if (!is_array($model)) {
                    continue;
                }
                $modelSku = mb_strtolower(trim((string) ($model['model_sku'] ?? '')));
                if ($modelSku !== '' && $modelSku === $needle) {
                    return $model;
                }
            }
        }

        if (count($models) === 1 && is_array($models[0]) && !empty($models[0]['model_id'])) {
            return $models[0];
        }

        return null;
    }
}
