<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('data-ups:run', function () {
    $backupDir = storage_path('app/data-ups');
    File::ensureDirectoryExists($backupDir);

    $connections = ['masterlist', 'purchase', 'sales', 'accounting', 'ledger'];
    $excludeTables = ['migrations', 'cache', 'cache_locks', 'failed_jobs', 'jobs', 'job_batches', 'password_reset_tokens', 'sessions'];
    $createdFiles = [];

    foreach ($connections as $connection) {
        try {
            $tables = collect(DB::connection($connection)->select('SHOW TABLES'))
                ->map(fn ($row) => array_values((array) $row)[0] ?? null)
                ->filter()
                ->reject(fn ($t) => in_array($t, $excludeTables))
                ->values();

            $payload = [
                'connection' => $connection,
                'database' => config("database.connections.{$connection}.database"),
                'created_at' => now('Asia/Manila')->toDateTimeString(),
                'timezone' => 'Asia/Manila',
                'tables' => [],
            ];

            foreach ($tables as $table) {
                $payload['tables'][$table] = DB::connection($connection)->table($table)->get()->toArray();
            }

            $fileName = now('Asia/Manila')->format('Y-m-d_His')."_{$connection}.json";
            $filePath = $backupDir.DIRECTORY_SEPARATOR.$fileName;

            File::put($filePath, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $createdFiles[] = $fileName;
        } catch (\Throwable $e) {
            $this->error("{$connection} backup failed: {$e->getMessage()}");
        }
    }

    $deleteBefore = now('Asia/Manila')->subDays(7)->timestamp;
    $deletedCount = 0;

    foreach (File::files($backupDir) as $file) {
        if ($file->getMTime() < $deleteBefore) {
            File::delete($file->getPathname());
            $deletedCount++;
        }
    }

    $this->info('Created data-up files: '.(count($createdFiles) ? implode(', ', $createdFiles) : 'none'));
    $this->info("Deleted expired data-up files: {$deletedCount}");

    return count($createdFiles) > 0 ? 0 : 1;
})->purpose('Back up core system data and remove data-up files older than 7 days.');

Artisan::command('shopee:sync-prices {--dry-run : Fetch and match Shopee prices without saving changes} {--full : Fetch the full Shopee catalog instead of linked items only} {--page-size=50 : Shopee API page size for --full mode, max 50}', function () {
    @set_time_limit(0);

    $lock = Cache::lock('shopee-price-sync', 600);
    if (!$lock->get()) {
        $this->warn('Shopee price sync is already running. Skipped this run.');
        return 0;
    }

    try {
        $service = app(\App\Services\ShopeePriceSyncService::class);
        $result = $this->option('full')
            ? $service->syncFullCatalogFromShopee((int) $this->option('page-size'), (bool) $this->option('dry-run'))
            : $service->syncFromShopee((int) $this->option('page-size'), (bool) $this->option('dry-run'));
        $summary = $result['summary'] ?? [];

        $this->info($result['message'] ?? 'Shopee price sync finished.');
        $this->line('Mode: '.($result['mode'] ?? ($this->option('full') ? 'full' : 'fallback')));
        $this->line('Linked Shopee items checked: '.($result['linked_items_checked'] ?? 'n/a'));
        $this->line('Items fetched: '.($summary['total_shopee_items_fetched'] ?? 0));
        $this->line('Matched online products: '.($summary['matched_online_products'] ?? 0));
        $this->line('Updated online_products: '.($summary['updated_online_product_prices'] ?? 0));
        $this->line('Updated linked products.price_online: '.($summary['updated_linked_system_product_prices'] ?? 0));
        $this->line('Skipped/unmatched: '.($summary['skipped_unmatched_items'] ?? 0));

        foreach (($summary['errors'] ?? []) as $error) {
            $this->error($error);
        }

        return ($result['success'] ?? false) ? 0 : 1;
    } finally {
        $lock->release();
    }
})->purpose('Pull latest Shopee prices into online_products and linked products.price_online.');

Artisan::command('shopee:sync-inventory-reconciliation {--product-id= : Sync/inspect one system product ID} {--search= : Filter linked items by code, part number, description, or Shopee ID/name} {--force : Push stock to Shopee even when current Shopee stock appears equal}', function () {
    if (!\App\Services\ShopeeStockSyncService::isAutoSyncEnabled()) {
        $this->warn('Shopee auto stock sync is disabled (SHOPEE_AUTO_STOCK_SYNC=false).');
        return 0;
    }

    $productIdOpt = $this->option('product-id');
    $onlyProductId = ($productIdOpt !== null && $productIdOpt !== '') ? (int) $productIdOpt : null;
    $searchOpt = trim((string) ($this->option('search') ?? ''));
    $search = $searchOpt !== '' ? $searchOpt : null;
    $forcePush = (bool) $this->option('force');
    $verboseItems = $onlyProductId !== null || $search !== null;

    $lock = Cache::lock('shopee-inventory-reconciliation', 600);
    if (!$lock->get()) {
        $this->warn('Inventory reconciliation is already running. Skipped this run.');
        return 0;
    }

    try {
        $onItem = null;
        if ($verboseItems) {
            $onItem = function (array $row): void {
                $onHand = $row['on_hand'] ?? 'null';
                $ledger = $row['ledger_balance'] ?? 'null';
                $shopeeStock = $row['shopee_stock'] ?? 'null';
                $extra = [];
                if (!empty($row['model_id'])) {
                    $extra[] = 'model=' . $row['model_id'];
                }
                if (!empty($row['location_id'])) {
                    $extra[] = 'loc=' . $row['location_id'];
                }
                if (!empty($row['error'])) {
                    $extra[] = 'err=' . $row['error'];
                }
                $suffix = $extra !== [] ? ' (' . implode(', ', $extra) . ')' : '';
                $this->line(sprintf(
                    '[%s] pid=%d code="%s" desc="%s" | products.on_hand=%s ledger_bal=%s push=%d | SHOPEE-%d live_stock=%s%s',
                    strtoupper((string) $row['action']),
                    (int) $row['product_id'],
                    (string) $row['product_code'],
                    mb_substr((string) $row['description'], 0, 40),
                    (string) $onHand,
                    (string) $ledger,
                    (int) $row['target_stock'],
                    (int) $row['shopee_item_id'],
                    (string) $shopeeStock,
                    $suffix
                ));
            };
        }

        $status = \App\Services\ShopeeStockSyncService::reconcileAllLinkedProducts(
            null,
            0,
            $onlyProductId,
            $search,
            $forcePush,
            $onItem
        );
        $summary = is_array($status['summary'] ?? null) ? $status['summary'] : [];
        $checked = (int) ($summary['linked_items_checked'] ?? 0);
        $updated = (int) ($summary['updated_shopee_items'] ?? 0);
        $inSync = (int) ($summary['in_sync_items'] ?? 0);
        $mismatches = (int) ($summary['on_hand_ledger_mismatches'] ?? 0);
        $errors = is_array($summary['errors'] ?? null) ? $summary['errors'] : [];

        $this->info("Inventory reconciliation complete. Checked: {$checked}, Updated: {$updated}, In sync: {$inSync}, Errors: " . count($errors));
        if ($mismatches > 0) {
            $this->warn("Notice: {$mismatches} linked item(s) have masterlist products.on_hand != ledger balance_stock (run with --search=... to inspect or products:sync-ledger-stock to resync on_hand).");
        }
        if (!empty($status['message'])) {
            $this->line('Status: ' . $status['message']);
        }
        foreach ($errors as $error) {
            $this->warn(' - ' . $error);
        }

        return ($status['success'] ?? false) ? 0 : 1;
    } finally {
        $lock->release();
    }
})->purpose('Reconcile Shopee inventory synchronously for all linked products.');

Artisan::command('products:sync-ledger-stock {--product-id= : Sync one product id only} {--product-ids= : Comma-separated product IDs to sync} {--chunk=1000 : Products per update batch}', function () {
    @set_time_limit(0);
    $startTime = microtime(true);

    $productId = $this->option('product-id');
    $productIds = $this->option('product-ids');
    $chunkSize = max(1, (int) $this->option('chunk'));

    if ($productId !== null && $productId !== '') {
        $balance = \App\Services\ProductStockSyncService::syncProduct((int) $productId);

        if ($balance === null) {
            $this->warn("No ledger balance found for product_id {$productId}. Setting on_hand to 0.");
            return 1;
        }

        $this->info("Synced product_id {$productId} to on_hand {$balance}.");
        return 0;
    }

    if ($productIds !== null && $productIds !== '') {
        $ids = array_map('intval', array_filter(explode(',', $productIds), fn ($v) => is_numeric(trim($v))));
        if (empty($ids)) {
            $this->warn('No valid product IDs provided.');
            return 1;
        }
        $this->line("Syncing " . count($ids) . " specific product IDs...");
        $synced = \App\Services\ProductStockSyncService::syncProducts($ids);
        $duration = round(microtime(true) - $startTime, 2);
        $this->info("Done. {$synced} products updated in {$duration}s.");
        return 0;
    }

    $lastReported = 0;
    $result = \App\Services\ProductStockSyncService::syncAllLedgerProducts($chunkSize, function ($processed, $total, $synced) use (&$lastReported) {
        if ($processed === $total || $processed - $lastReported >= 5000) {
            $this->line("Processed {$processed}/{$total} ledger products; updated {$synced} master products.");
            $lastReported = $processed;
        }
    });

    $duration = round(microtime(true) - $startTime, 2);
    $alreadyCorrect = max(0, $result['ledger_products'] - $result['synced_products']);
    $this->info("Ledger stock sync complete in {$duration}s.");
    $this->line("  Products checked:  {$result['ledger_products']}");
    $this->line("  Products updated:  {$result['synced_products']}");
    $this->line("  Already correct:   {$alreadyCorrect}");
    $this->line("  Missing products:  {$result['missing_products']}");

    return 0;
})->purpose('Sync products.on_hand from the latest product ledger balance_stock.');

Artisan::command('ledger:repair-sales-order-stock {--dry-run : Preview changes without modifying data} {--from= : Only process items created after this date (Y-m-d)} {--product-id= : Only process a specific product ID} {--order-id= : Only process a specific sales order ID} {--exclude-transaction= : Comma-separated transaction/item IDs to exclude}', function () {
    @set_time_limit(0);
    $dryRun = (bool) $this->option('dry-run');
    $fromDate = $this->option('from');
    $filterProductId = $this->option('product-id') ? (int) $this->option('product-id') : null;
    $filterOrderId = $this->option('order-id') ? (int) $this->option('order-id') : null;
    $excludeTransaction = $this->option('exclude-transaction');

    $this->info('========================================');
    $this->info('  SALES ORDER STOCK REPAIR');
    $this->info('========================================');
    if ($dryRun) $this->warn('  DRY RUN - no changes will be made');
    $this->line('');

    // Build query for processed sales order items
    $soItemsQuery = DB::connection('sales')->table('sales_order_items as soi')
        ->join('sales_orders as so', 'soi.sales_order_id', '=', 'so.id')
        ->where('soi.actual_qty', '>', 0)
        ->select([
            'soi.id as item_id',
            'soi.sales_order_id',
            'soi.product_id',
            'soi.actual_qty',
            'soi.quantity as ordered_qty',
            'soi.oum',
            'soi.unit_price',
            'soi.subtotal',
            'so.customer_id',
            'so.customer_name',
            'so.order_number',
            'so.invoice_numbers',
            'soi.created_at',
        ])
        ->orderBy('soi.id');

    if ($filterProductId) $soItemsQuery->where('soi.product_id', $filterProductId);
    if ($filterOrderId) $soItemsQuery->where('soi.sales_order_id', $filterOrderId);
    if ($fromDate) $soItemsQuery->where('soi.created_at', '>=', $fromDate . ' 00:00:00');
    if ($excludeTransaction) {
        $excludeIds = array_map('intval', array_filter(explode(',', $excludeTransaction), fn ($v) => is_numeric(trim($v))));
        if (!empty($excludeIds)) $soItemsQuery->whereNotIn('soi.id', $excludeIds);
    }

    // Use chunking to avoid memory blowup
    $processedCount = 0;
    $missingCount = 0;
    $correctCount = 0;
    $insertedCount = 0;
    $incorrectOutCount = 0;
    $unresolvedCount = 0;
    $affectedProducts = [];
    $unresolvedDetails = [];

    $this->info('Scanning sales order items for missing ledger rows...');

    $soItemsQuery->chunk(500, function ($items) use ($dryRun, &$processedCount, &$missingCount, &$correctCount, &$insertedCount, &$incorrectOutCount, &$unresolvedCount, &$affectedProducts, &$unresolvedDetails) {
        $itemIds = $items->pluck('item_id')->toArray();

        // Batch-load existing ledger rows
        $ledgerRows = DB::connection('ledger')->table('product_ledgers')
            ->where('source_type', 'sales_order')
            ->whereIn('source_item_id', $itemIds)
            ->orderBy('id')
            ->get()
            ->groupBy('source_item_id');

        foreach ($items as $item) {
            $processedCount++;
            $pid = (int) $item->product_id;
            $itemId = (int) $item->item_id;
            $actualQty = (float) $item->actual_qty;

            if ($pid <= 0) continue;

            $existingLedgers = $ledgerRows->get($itemId);
            $rowCount = $existingLedgers ? count($existingLedgers) : 0;

            if ($rowCount === 0) {
                $missingCount++;
                // For proceed mode, each item is processed once per invoice
                // so expected previous_actual_qty = 0, movementOut = actual_qty
                $movementOut = $actualQty;

                if (!$dryRun) {
                    $latestLedger = DB::connection('ledger')->table('product_ledgers')
                        ->where('product_id', $pid)
                        ->orderByDesc('date')
                        ->orderByDesc('created_at')
                        ->orderByDesc('id')
                        ->first();

                    $previousBalance = $latestLedger ? (float) $latestLedger->balance_stock : 0;
                    $newBalance = $previousBalance - $movementOut;
                    $firstInvoice = explode(',', $item->invoice_numbers ?? '')[0];

                    DB::connection('ledger')->table('product_ledgers')->insert([
                        'product_id' => $pid,
                        'customer_id' => $item->customer_id,
                        'source_type' => 'sales_order',
                        'source_id' => $item->sales_order_id,
                        'source_item_id' => $itemId,
                        'processed_actual_qty' => $actualQty,
                        'idempotency_key' => SalesOrderLedgerService::buildIdempotencyKey(
                            'sales_order', (int) $item->sales_order_id, $itemId, $actualQty
                        ),
                        'transaction_type' => 'OUT',
                        'date' => now()->toDateString(),
                        'transaction_number' => $item->order_number ?? '',
                        'reference_number' => trim($firstInvoice),
                        'entity_name' => $item->customer_name ?? '',
                        'quantity_in' => 0,
                        'quantity_out' => $movementOut,
                        'balance_stock' => $newBalance,
                        'oum' => $item->oum ?? 'PCS',
                        'price' => $item->unit_price ?? 0,
                        'cost' => 0,
                        'remarks' => 'Repaired: missing Sales Order stock movement - Invoice: ' . trim($firstInvoice),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                $insertedCount++;
                $affectedProducts[] = $pid;
                if ($dryRun) {
                    $this->line("  WOULD INSERT product #{$pid}, OUT={$movementOut} (SO item #{$itemId})");
                }
            } else {
                // Verify cumulative OUT matches actual_qty
                $totalOut = $existingLedgers->sum('quantity_out');
                if ((float) $totalOut === $actualQty) {
                    $correctCount++;
                } else {
                    $incorrectOutCount++;
                    $unresolvedCount++;
                    $unresolvedDetails[] = "Item #{$itemId}: product #{$pid}, total ledger OUT={$totalOut}, actual_qty={$actualQty}";
                    if ($dryRun) {
                        $this->warn("  INCORRECT product #{$pid}: ledger OUT={$totalOut}, expected={$actualQty} (SO item #{$itemId})");
                    }
                }
            }
        }
    });

    $this->line('');
    $this->line("Checked {$processedCount} processed items.");

    // Recalculate balance_stock for affected products
    $affectedProducts = array_unique($affectedProducts);
    if (!empty($affectedProducts) && !$dryRun) {
        $this->info('Recalculating balance_stock for affected products...');
        $recalcCount = 0;
        foreach ($affectedProducts as $rpId) {
            $firstRow = DB::connection('ledger')->table('product_ledgers')
                ->where('product_id', $rpId)
                ->orderBy('date')
                ->orderBy('id')
                ->first();
            if ($firstRow) {
                SalesOrderLedgerService::recalculateFrom($rpId, $firstRow->date);
                $recalcCount++;
            }
        }
        $this->info("Recalculated {$recalcCount} product ledgers.");
    }

    // Sync products.on_hand
    if (!empty($affectedProducts) && !$dryRun) {
        $this->info('Syncing products.on_hand...');
        $syncCount = 0;
        foreach ($affectedProducts as $spId) {
            try {
                ProductStockSyncService::syncProduct($spId);
                $syncCount++;
            } catch (\Throwable $e) {
                $this->warn("  Failed to sync product #{$spId}: {$e->getMessage()}");
            }
        }
        $this->info("Synced {$syncCount} products.");
    }

    // Report
    $this->line('');
    $this->info('========================================');
    $this->info('  REPAIR SUMMARY');
    $this->info('========================================');
    $this->line("  Total items checked:     {$processedCount}");
    $this->line("  Correct ledger rows:     {$correctCount}");
    $this->line("  Missing ledger rows:     {$missingCount}");
    $this->line("  Missing rows inserted:   {$insertedCount}");
    $this->line("  Incorrect OUT values:    {$incorrectOutCount}");
    $this->line("  Unresolved:              {$unresolvedCount}");
    $this->line("  Products affected:       " . count($affectedProducts));
    if (!empty($unresolvedDetails)) {
        $this->warn('Unresolved details:');
        foreach (array_slice($unresolvedDetails, 0, 50) as $detail) {
            $this->warn("  - {$detail}");
        }
        if (count($unresolvedDetails) > 50) {
            $this->warn("  ... and " . (count($unresolvedDetails) - 50) . " more unresolved items (see log for full list)");
        }
    }

    return 0;
})->purpose('Detect and repair missing or incorrect Product Ledger entries for Sales Order stock movements.');


/* W68_FIX_LEGACY_RETURN_ONLY_PAYABLES_20261001 */
Artisan::command('payables:fix-legacy-return-only
    {--from=2015-01-01 : Earliest purchase invoice date}
    {--to=2026-07-30 : Latest purchase invoice date, inclusive}
    {--reference=BULK-OLD-PO-20260725 : Historical bulk PCV reference}
    {--payment-date=2026-07-25 : Date assigned to legacy accounting rows}
    {--dry-run : Preview only}', function () {
    @set_time_limit(0);

    $from = (string) $this->option('from');
    $to = (string) $this->option('to');
    $reference = (string) $this->option('reference');
    $paymentDate = (string) $this->option('payment-date');
    $dryRun = (bool) $this->option('dry-run');

    $purchase = DB::connection('purchase');
    $accounting = DB::connection('accounting');
    $masterlist = DB::connection('masterlist');

    $orders = $purchase->table('purchase_orders')
        ->whereDate('date', '>=', $from)
        ->whereDate('date', '<=', $to)
        ->whereNotIn('status', ['Cancelled', 'Void'])
        ->where('supplier_id', '>', 0)
        ->get();

    if ($orders->isEmpty()) {
        $this->info('No purchase orders found in the requested date range.');
        return 0;
    }

    $orderIds = $orders->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

    $itemTotals = $purchase->table('purchase_order_items')
        ->whereIn('purchase_order_id', $orderIds)
        ->select('purchase_order_id')
        ->selectRaw('SUM(COALESCE(NULLIF(actual_subtotal, 0), subtotal, 0)) AS total')
        ->groupBy('purchase_order_id')
        ->pluck('total', 'purchase_order_id');

    $paidTotals = $accounting->table('payable_cheque_voucher_invoices')
        ->whereIn('purchase_order_id', $orderIds)
        ->whereNotNull('purchase_order_id')
        ->select('purchase_order_id')
        ->selectRaw('SUM(COALESCE(amount_paid,0) + COALESCE(amount_due * discount_1 / 100,0) + COALESCE(amount_due * discount_2 / 100,0)) AS total')
        ->groupBy('purchase_order_id')
        ->pluck('total', 'purchase_order_id');

    $suddenReturnTotals = $accounting->table('payable_cheque_voucher_sudden_returns as sr')
        ->join('payable_cheque_voucher_invoices as i', 'i.id', '=', 'sr.payable_cheque_voucher_invoice_id')
        ->whereIn('i.purchase_order_id', $orderIds)
        ->selectRaw('i.purchase_order_id, COALESCE(SUM(sr.return_amount),0) AS total')
        ->groupBy('i.purchase_order_id')
        ->pluck('total', 'purchase_order_id');

    $purchaseReturns = $purchase->table('purchase_returns')
        ->whereIn('po_id', $orderIds)
        ->orderBy('id')
        ->get(['id', 'po_id', 'return_number', 'total_amount']);

    $allReturnTotals = $purchaseReturns->groupBy('po_id')
        ->map(fn ($rows) => (float) $rows->sum(fn ($row) => (float) ($row->total_amount ?? 0)));

    $usedReturnKeys = [];
    foreach ($accounting->table('payable_cheque_voucher_invoices')
        ->whereIn('purchase_order_id', $orderIds)
        ->whereNotNull('return_number')
        ->where('return_number', '!=', '')
        ->get(['purchase_order_id', 'return_number']) as $row) {
        foreach (preg_split('/\s*,\s*/', (string) $row->return_number, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $number) {
            $number = mb_strtolower(trim((string) $number));
            if ($number !== '') {
                $usedReturnKeys[(int) $row->purchase_order_id . '|' . $number] = true;
            }
        }
    }

    $ordersById = $orders->keyBy(fn ($row) => (int) $row->id);
    $todoByPo = collect();

    foreach ($purchaseReturns as $return) {
        $poId = (int) $return->po_id;
        $order = $ordersById->get($poId);
        if (!$order) continue;

        $amount = (float) ($order->actual_total_amount ?: $order->total_amount ?: ($itemTotals[$poId] ?? 0));
        $paid = (float) ($paidTotals[$poId] ?? 0) + (float) ($suddenReturnTotals[$poId] ?? 0);
        $returnsTotal = (float) ($allReturnTotals[$poId] ?? 0);
        $due = max($amount - $paid - $returnsTotal, 0);

        // Legacy records can have a zero/missing stored invoice amount.
        // Proceed Voucher still treats them as active when an unused return exists,
        // so the repair criterion is the same effective rule: no remaining due.
        if ($due > 0.005) {
            continue;
        }

        $oldNumber = trim((string) ($return->return_number ?? ''));
        $effectiveNumber = $oldNumber !== '' ? $oldNumber : 'LEGACY-PR-' . (int) $return->id;
        $key = $poId . '|' . mb_strtolower($effectiveNumber);

        if ($oldNumber !== '' && isset($usedReturnKeys[$key])) {
            continue;
        }

        $todoByPo->push([
            'po_id' => $poId,
            'return_id' => (int) $return->id,
            'old_return_number' => $oldNumber,
            'return_number' => $effectiveNumber,
            'return_amount' => (float) ($return->total_amount ?? 0),
        ]);
    }

    if ($todoByPo->isEmpty()) {
        $this->info('No legacy return-only payable records need repair.');
        return 0;
    }

    $grouped = $todoByPo->groupBy('po_id');

    $this->info('Legacy return-only POs to repair: ' . $grouped->count());
    $this->line('Unused Purchase Returns to link: ' . $todoByPo->count());

    if ($dryRun) {
        foreach ($grouped->take(20) as $poId => $rows) {
            $order = $ordersById->get((int) $poId);
            $this->line(
                ($order->po_number ?? ('PO#' . $poId))
                . ' | returns: '
                . $rows->pluck('return_number')->implode(', ')
            );
        }
        if ($grouped->count() > 20) {
            $this->line('... and ' . ($grouped->count() - 20) . ' more PO(s).');
        }
        return 0;
    }

    $backupDir = storage_path('app/backups');
    File::ensureDirectoryExists($backupDir);
    $backupFile = $backupDir . DIRECTORY_SEPARATOR
        . 'legacy-return-only-fix-' . now('Asia/Manila')->format('Ymd_His') . '.json';

    File::put($backupFile, json_encode([
        'reference' => $reference,
        'from' => $from,
        'to' => $to,
        'payment_date' => $paymentDate,
        'created_at' => now('Asia/Manila')->toDateTimeString(),
        'records' => $todoByPo->values()->all(),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    $supplierNames = $masterlist->table('suppliers')
        ->whereIn('id', $orders->pluck('supplier_id')->unique()->values()->all())
        ->pluck('name', 'id');

    $voucherBySupplier = $accounting->table('payable_cheque_vouchers')
        ->where('reference_no', $reference)
        ->orderBy('id')
        ->get(['id', 'supplier_id'])
        ->groupBy('supplier_id')
        ->map(fn ($rows) => (int) $rows->first()->id);

    $maxVoucherNumber = $accounting->table('payable_cheque_vouchers')
        ->where('voucher_no', 'like', 'PCV-%')
        ->pluck('voucher_no')
        ->map(fn ($value) => preg_match('/^PCV-(\d+)$/', (string) $value, $m) ? (int) $m[1] : 0)
        ->max();
    $nextVoucherNumber = ((int) $maxVoucherNumber) + 1;

    $createdRows = 0;
    $createdZeroVouchers = 0;
    $assignedLegacyNumbers = 0;

    foreach ($grouped as $poId => $returnRows) {
        $poId = (int) $poId;
        $order = $ordersById->get($poId);
        if (!$order) continue;

        $supplierId = (int) $order->supplier_id;
        $voucherId = (int) ($voucherBySupplier[$supplierId] ?? 0);

        if ($voucherId <= 0) {
            $voucherNo = 'PCV-' . str_pad((string) $nextVoucherNumber++, 7, '0', STR_PAD_LEFT);
            $voucherId = $accounting->table('payable_cheque_vouchers')->insertGetId([
                'voucher_no' => $voucherNo,
                'supplier_id' => $supplierId,
                'supplier_name' => (string) ($supplierNames[$supplierId] ?? ('Supplier #' . $supplierId)),
                'voucher_date' => $paymentDate,
                'reference_no' => $reference,
                'particulars' => 'Legacy return-only historical settlement',
                'payment_method' => 'Cash',
                'total_paid' => 0,
                'global_discount' => 0,
                'global_discount_amount' => 0,
                'additional_discount' => 0,
                'additional_discount_amount' => 0,
                'status' => 'Posted',
                'is_draft' => false,
                'created_at' => $paymentDate . ' 12:00:00',
                'updated_at' => $paymentDate . ' 12:00:00',
            ]);
            $voucherBySupplier[$supplierId] = $voucherId;
            $createdZeroVouchers++;
        }

        foreach ($returnRows as $row) {
            if ($row['old_return_number'] === '') {
                $purchase->table('purchase_returns')
                    ->where('id', $row['return_id'])
                    ->update(['return_number' => $row['return_number']]);
                $assignedLegacyNumbers++;
            }
        }

        $returnNumbers = $returnRows->pluck('return_number')->unique()->implode(', ');
        $returnAmount = round((float) $returnRows->sum('return_amount'), 2);
        $invoiceAmount = (float) ($order->actual_total_amount ?: $order->total_amount ?: ($itemTotals[$poId] ?? 0));

        $accounting->table('payable_cheque_voucher_invoices')->insert([
            'payable_cheque_voucher_id' => $voucherId,
            'purchase_order_id' => $poId,
            'purchase_no' => (string) $order->po_number,
            'invoice_no' => (string) ($order->supplier_invoice_number ?: $order->po_number),
            'invoice_amount' => $invoiceAmount,
            'amount_due' => 0,
            'amount_paid' => 0,
            'discount_1' => 0,
            'discount_2' => 0,
            'return_amount' => $returnAmount,
            'total_returns' => $returnRows->count(),
            'return_number' => $returnNumbers,
            'rs_details' => null,
            'remarks' => 'Legacy return-only settlement - July 25, 2026',
            'payment_status' => 'Full',
            'created_at' => $paymentDate . ' 12:00:00',
            'updated_at' => $paymentDate . ' 12:00:00',
        ]);

        $createdRows++;
    }

    $this->info('LEGACY RETURN-ONLY DATA FIX COMPLETE');
    $this->line('PCV invoice rows created: ' . $createdRows);
    $this->line('Zero-value PCV vouchers created: ' . $createdZeroVouchers);
    $this->line('Blank legacy Return Nos. assigned: ' . $assignedLegacyNumbers);
    $this->line('No new cash payment rows were created.');
    $this->line('Backup: ' . $backupFile);

    return 0;
})->purpose('Repair legacy fully settled purchase-return invoices that have no accounting return link.');

/* W68_ARCHIVE_PURGE_SCHEDULER_20261003 */
Artisan::command('archive:purge-expired', function () {
    $ledger = DB::connection('ledger');

    if (!Schema::connection('ledger')->hasTable('archived_records')) {
        $this->info('Archive table not found.');
        return 0;
    }

    $totalDeleted = 0;

    do {
        $ids = $ledger->table('archived_records')
            ->whereNull('restored_at')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->limit(250)
            ->pluck('id');

        if ($ids->isEmpty()) {
            break;
        }

        $deleted = $ledger->table('archived_records')
            ->whereIn('id', $ids->all())
            ->delete();

        $totalDeleted += (int) $deleted;
    } while ($deleted > 0);

    $this->info('Expired archived records deleted: ' . $totalDeleted);
    return 0;
})->purpose('Delete expired archived records in small batches without blocking the Archived page.');

Schedule::command('archive:purge-expired')
    ->everyTenMinutes()
    ->timezone('Asia/Manila')
    ->withoutOverlapping(15);

/* W68_AUDIT_TRAIL_AUTO_PURGE_20261126 */
Artisan::command('audit-trail:purge-due', function () {
    $result = \App\Support\AuditTrailPurge::purgeIfDue();

    $this->info(
        'Audit trail purge check complete. Purged: '
        . (!empty($result['purged']) ? 'yes' : 'no')
        . ', Deleted: ' . (int) ($result['deleted_count'] ?? 0)
        . ', Next due: ' . ($result['due_at'] ?? 'n/a')
    );

    return 0;
})->purpose('Delete expired Audit Trail rows up to month-end 10:00 PM Manila time (catching up missed prior months).');

Schedule::command('audit-trail:purge-due')
    ->everyTenMinutes()
    ->timezone('Asia/Manila')
    ->withoutOverlapping(10);

Schedule::command('data-ups:run')
    ->dailyAt('18:00')
    ->timezone('Asia/Manila')
    ->withoutOverlapping();

// W68_SHOPEE_STOCK_ONLY_SYNC_20261106
// The scheduled Shopee PRICE pull was replaced by stock synchronization. On Hand
// is now the value synced to Shopee inventory (see the Online Product
// Configuration sync and shopee:sync-inventory-reconciliation). The
// shopee:sync-prices command remains available for manual use only.

// Schedule::command('shopee:sync-prices')
//     ->everyMinute()
//     ->timezone('Asia/Manila')
//     ->withoutOverlapping();

// Product stock synchronization is event-driven and runs immediately after
// Product Ledger transactions commit. The Artisan command remains available
// only for an explicit manual repair or one-time reconciliation.

Schedule::command('shopee:sync-inventory-reconciliation')
    ->cron('0 */6 * * *')
    ->timezone('Asia/Manila')
    ->withoutOverlapping();


/* W68_CUSTOMER_SOA_AUTO_SCHEDULER_20260918 */
Artisan::command('soa:auto-send', function () {
    try {
        $result = app(\App\Services\CustomerAutoSoaService::class)->runDueReminders();

        $this->info('SOA(AUTO) run complete.');
        $this->line('Linked customers checked: ' . ($result['checked'] ?? 0));
        $this->line('Customers emailed: ' . ($result['sent_customers'] ?? 0));
        $this->line('Invoice reminders marked sent: ' . ($result['sent_invoices'] ?? 0));
        $this->line('Skipped: ' . ($result['skipped'] ?? 0));

        foreach (($result['errors'] ?? []) as $error) {
            $this->error($error);
        }

        return empty($result['errors']) ? 0 : 1;
    } catch (\Throwable $exception) {
        $this->error($exception->getMessage());
        report($exception);
        return 1;
    }
})->purpose('Send automatic Statements of Account to all linked customers using one global lead-time configuration.');

Schedule::command('soa:auto-send')
    ->everyMinute()
    ->withoutOverlapping(10);

Artisan::command('ledger:fix-product-48674 {--dry-run : Preview changes without modifying data} {--product-code=48674-26040-N : Target product code} {--product-id= : Target product ID override} {--all-sh-lz : Also update all other SH and LZ invoices across product_ledgers}', function () {
    $dryRun = (bool) $this->option('dry-run');
    $targetProductCode = trim((string) ($this->option('product-code') ?? '48674-26040-N'));
    $forcedProductId = $this->option('product-id') ? (int) $this->option('product-id') : null;
    $updateAllShLz = (bool) $this->option('all-sh-lz');

    $this->info('====================================================================');
    $this->info('  W68 PRODUCT LEDGER ADJUSTMENT & RECALCULATION');
    $this->info('====================================================================');
    $this->line('Mode: ' . ($dryRun ? 'DRY-RUN (preview only, no changes written)' : 'LIVE EXECUTION (changes will be saved)'));
    $this->line("Target Product Code: {$targetProductCode}");

    $productId = $forcedProductId;
    if (!$productId) {
        $product = null;
        try {
            $product = DB::connection('masterlist')->table('products')
                ->where(function ($q) use ($targetProductCode) {
                    $q->whereRaw('LOWER(TRIM(product_code)) = ?', [strtolower($targetProductCode)])
                      ->orWhereRaw('LOWER(TRIM(part_number)) = ?', [strtolower($targetProductCode)])
                      ->orWhereRaw('LOWER(TRIM(product_code2)) = ?', [strtolower($targetProductCode)])
                      ->orWhereRaw('LOWER(TRIM(pricelist_code)) = ?', [strtolower($targetProductCode)]);
                })
                ->first();
        } catch (\Throwable $e) {}

        if (!$product) {
            try {
                $product = DB::table('products')
                    ->where(function ($q) use ($targetProductCode) {
                        $q->whereRaw('LOWER(TRIM(product_code)) = ?', [strtolower($targetProductCode)])
                          ->orWhereRaw('LOWER(TRIM(part_number)) = ?', [strtolower($targetProductCode)]);
                    })
                    ->first();
            } catch (\Throwable $e) {}
        }

        if ($product) {
            $productId = (int) $product->id;
        }
    }

    if (!$productId) {
        $this->error("ERROR: Product '{$targetProductCode}' not found. Please provide --product-id=<ID>.");
        return 1;
    }

    $this->line("Target Product ID: {$productId}");

    // Resolve Customers
    $shopeeCustomer = null;
    $lazadaCustomer = null;
    try {
        $shopeeCustomer = DB::connection('masterlist')->table('customers')
            ->where(function ($q) {
                $q->whereRaw('LOWER(TRIM(name)) = ?', ['shopee online buyers'])
                  ->orWhereRaw('LOWER(TRIM(name)) LIKE ?', ['%shopee online%']);
            })->first();

        $lazadaCustomer = DB::connection('masterlist')->table('customers')
            ->where(function ($q) {
                $q->whereRaw('LOWER(TRIM(name)) = ?', ['lazada online buyers'])
                  ->orWhereRaw('LOWER(TRIM(name)) LIKE ?', ['%lazada online%']);
            })->first();
    } catch (\Throwable $e) {}

    $shopeeCustomerId = $shopeeCustomer ? (int) $shopeeCustomer->id : null;
    $shopeeCustomerName = 'SHOPEE ONLINE BUYERS';
    $lazadaCustomerId = $lazadaCustomer ? (int) $lazadaCustomer->id : null;
    $lazadaCustomerName = 'LAZADA ONLINE BUYERS';

    $rows = DB::connection('ledger')->table('product_ledgers')
        ->where('product_id', $productId)
        ->orderBy('date', 'asc')
        ->orderBy('id', 'asc')
        ->get();

    if ($rows->isEmpty()) {
        $this->warn("No ledger entries found for product #{$productId}.");
        return 0;
    }

    $qtyOutAdjustedCount = 0;
    $zeroTo1Count = 0;
    $shopeeUpdatedCount = 0;
    $lazadaUpdatedCount = 0;
    $balanceUpdatedCount = 0;
    $runningBalance = 0;
    $updates = [];

    foreach ($rows as $row) {
        $rowId = (int) $row->id;
        $date = (string) $row->date;
        $year = (int) date('Y', strtotime($date));
        $refNum = trim((string) ($row->reference_number ?? ''));
        $transNum = trim((string) ($row->transaction_number ?? ''));
        $currentName = trim((string) ($row->entity_name ?? ''));
        $currentOum = trim((string) ($row->oum ?? ''));
        $currentQtyIn = (float) ($row->quantity_in ?? 0);
        $currentQtyOut = (float) ($row->quantity_out ?? 0);
        $currentBalance = (float) ($row->balance_stock ?? 0);
        $remarks = (string) ($row->remarks ?? '');

        $newQtyOut = $currentQtyOut;
        $newOum = $currentOum;
        $newName = $currentName;
        $newCustomerId = $row->customer_id ?? null;
        $newRemarks = $remarks;

        $isOut = ($currentQtyOut > 0) || (strtoupper(trim((string) $row->transaction_type)) === 'OUT');
        $is2023or2024 = ($year === 2023 || $year === 2024);
        $isModified = false;

        // Invoice SH / LZ check
        $isCashWord = preg_match('/\b(cash|gcash)\b/i', $refNum) || preg_match('/\b(cash|gcash)\b/i', $transNum);
        $hasSh = !$isCashWord && (
            stripos($refNum, 'SH') !== false ||
            stripos($transNum, 'SH') !== false ||
            stripos($remarks, 'shopee') !== false
        );

        $hasLz = (
            stripos($refNum, 'LZ') !== false ||
            stripos($transNum, 'LZ') !== false ||
            stripos($remarks, 'lazada') !== false
        );

        // 2023-2024 OUT: 4 = 1, 0 = 1, and OUM = 'SET'
        $isOutMovement = $isOut
            || str_contains($remarks, '[4=1 SET]')
            || str_contains($remarks, 'qty_out')
            || ($currentQtyIn == 0 && ($refNum !== '' || $transNum !== '' || $hasSh || $hasLz));

        if ($is2023or2024 && $isOutMovement) {
            $alreadyAdjusted = str_contains($remarks, '[4=1 SET]') || str_contains($remarks, '[0=1 SET]');

            if ($currentQtyOut <= 0) {
                // Rule: 0 = 1 in 2023 and 2024
                $newQtyOut = 1;
                $newOum = 'SET';
                if (!str_contains($remarks, '[0=1 SET]')) {
                    $newRemarks = trim($remarks . " [0=1 SET]");
                }
                $zeroTo1Count++;
                $isModified = true;
            } elseif (!$alreadyAdjusted && $currentQtyOut > 0) {
                // Rule: 4 = 1, minimum 1 (0 = 1)
                $calculated = round($currentQtyOut / 4, 4);
                $newQtyOut = max(1, (int) round($calculated));
                $newOum = 'SET';
                $newRemarks = trim($remarks . " [4=1 SET: qty_out {$currentQtyOut} -> {$newQtyOut}]");
                $qtyOutAdjustedCount++;
                $isModified = true;
            } elseif ($alreadyAdjusted && $newOum !== 'SET') {
                $newOum = 'SET';
                $isModified = true;
            }
        }

        if ($hasSh && $newName !== $shopeeCustomerName) {
            $newName = $shopeeCustomerName;
            $newCustomerId = $shopeeCustomerId ?? $row->customer_id;
            $shopeeUpdatedCount++;
            $isModified = true;
        } elseif ($hasLz && $newName !== $lazadaCustomerName) {
            $newName = $lazadaCustomerName;
            $newCustomerId = $lazadaCustomerId ?? $row->customer_id;
            $lazadaUpdatedCount++;
            $isModified = true;
        }

        $runningBalance = $runningBalance + $currentQtyIn - $newQtyOut;
        $newBalanceStock = (int) round($runningBalance);

        if ((int) round($currentBalance) !== $newBalanceStock) {
            $balanceUpdatedCount++;
            $isModified = true;
        }

        $updates[] = [
            'id' => $rowId,
            'quantity_out' => $newQtyOut,
            'oum' => $newOum,
            'entity_name' => $newName,
            'customer_id' => $newCustomerId,
            'balance_stock' => $newBalanceStock,
            'remarks' => $newRemarks,
            'is_modified' => $isModified,
        ];
    }

    $this->line('');
    $this->info("Summary for product #{$productId}:");
    $this->line("  2023-2024 OUT transactions adjusted (OUM=SET, Qty/4): {$qtyOutAdjustedCount}");
    $this->line("  2023-2024 OUT transactions adjusted (0 = 1, OUM=SET): {$zeroTo1Count}");
    $this->line("  Invoices with SH set to 'SHOPEE ONLINE BUYERS':        {$shopeeUpdatedCount}");
    $this->line("  Invoices with LZ set to 'LAZADA ONLINE BUYERS':        {$lazadaUpdatedCount}");
    $this->line("  Ledger Balance Stock recalculations:                  {$balanceUpdatedCount}");
    $this->line("  Final Stock Balance:                                  {$runningBalance}");

    if ($dryRun) {
        $this->warn("\n[DRY RUN] No records were modified. Run without --dry-run to commit changes.");
        return 0;
    }

    DB::connection('ledger')->transaction(function () use ($updates, $updateAllShLz, $shopeeCustomerName, $shopeeCustomerId, $lazadaCustomerName, $lazadaCustomerId) {
        $now = now();
        $count = 0;
        foreach ($updates as $u) {
            if (!$u['is_modified']) continue;
            DB::connection('ledger')->table('product_ledgers')->where('id', $u['id'])->update([
                'quantity_out' => $u['quantity_out'],
                'oum' => $u['oum'],
                'entity_name' => $u['entity_name'],
                'customer_id' => $u['customer_id'],
                'balance_stock' => $u['balance_stock'],
                'remarks' => $u['remarks'],
                'updated_at' => $now,
            ]);
            $count++;
        }

        if ($updateAllShLz) {
            DB::connection('ledger')->table('product_ledgers')
                ->where(function ($q) {
                    $q->where('reference_number', 'LIKE', '%SH%')->orWhere('transaction_number', 'LIKE', '%SH%');
                })
                ->where('reference_number', 'NOT LIKE', '%CASH%')
                ->where('transaction_number', 'NOT LIKE', '%CASH%')
                ->where(function ($q) use ($shopeeCustomerName) {
                    $q->whereNull('entity_name')->orWhere('entity_name', '!=', $shopeeCustomerName);
                })
                ->update(['entity_name' => $shopeeCustomerName, 'customer_id' => $shopeeCustomerId, 'updated_at' => $now]);

            DB::connection('ledger')->table('product_ledgers')
                ->where(function ($q) {
                    $q->where('reference_number', 'LIKE', '%LZ%')->orWhere('transaction_number', 'LIKE', '%LZ%');
                })
                ->where(function ($q) use ($lazadaCustomerName) {
                    $q->whereNull('entity_name')->orWhere('entity_name', '!=', $lazadaCustomerName);
                })
                ->update(['entity_name' => $lazadaCustomerName, 'customer_id' => $lazadaCustomerId, 'updated_at' => $now]);
        }
    });

    $finalOnHand = (int) round($runningBalance);
    try {
        DB::connection('masterlist')->table('products')->where('id', $productId)->update([
            'on_hand' => $finalOnHand,
            'updated_at' => now(),
        ]);
        \App\Services\ProductStockSyncService::clearProductMasterStatsCache();
        $this->info("Synced products.on_hand to {$finalOnHand}.");
    } catch (\Throwable $e) {}

    $this->info('SUCCESS! Product ledger adjusted and stock balance recalculated.');
    return 0;
})->purpose('Fix 2023-2024 OUT transactions (OUM=SET, Qty/4), map SH/LZ invoices to Shopee/Lazada Online Buyers, and recalculate running stock balance for product 48674-26040-N.');

Artisan::command('ledger:fix-product-mr589597 {--dry-run : Preview changes without modifying data} {--product-code=mr-589597 : Target product code} {--product-id= : Target product ID override}', function () {
    $dryRun = (bool) $this->option('dry-run');
    $targetProductCode = trim((string) ($this->option('product-code') ?? 'mr-589597'));
    $forcedProductId = $this->option('product-id') ? (int) $this->option('product-id') : null;

    $this->info('====================================================================');
    $this->info("  W68 PRODUCT LEDGER ADJUSTMENT: {$targetProductCode} (2023-2024)");
    $this->info('====================================================================');
    $this->line('Mode: ' . ($dryRun ? 'DRY-RUN (preview only, no changes written)' : 'LIVE EXECUTION (changes will be saved)'));
    $this->line("Target Product Code: {$targetProductCode}");

    $productId = $forcedProductId;
    if (!$productId) {
        $product = null;
        try {
            $clean = strtolower($targetProductCode);
            $noDash = str_replace('-', '', $clean);
            $product = DB::connection('masterlist')->table('products')
                ->where(function ($q) use ($clean, $noDash) {
                    $q->whereRaw('LOWER(TRIM(product_code)) = ?', [$clean])
                      ->orWhereRaw('LOWER(TRIM(part_number)) = ?', [$clean])
                      ->orWhereRaw('LOWER(TRIM(product_code2)) = ?', [$clean])
                      ->orWhereRaw('LOWER(TRIM(pricelist_code)) = ?', [$clean])
                      ->orWhereRaw("REPLACE(LOWER(TRIM(product_code)), '-', '') = ?", [$noDash])
                      ->orWhereRaw("REPLACE(LOWER(TRIM(part_number)), '-', '') = ?", [$noDash]);
                })
                ->first();
        } catch (\Throwable $e) {}

        if (!$product) {
            try {
                $product = DB::table('products')
                    ->where(function ($q) use ($clean) {
                        $q->whereRaw('LOWER(TRIM(product_code)) = ?', [$clean])
                          ->orWhereRaw('LOWER(TRIM(part_number)) = ?', [$clean]);
                    })
                    ->first();
            } catch (\Throwable $e) {}
        }

        if ($product) {
            $productId = (int) $product->id;
        }
    }

    if (!$productId) {
        $this->error("ERROR: Product '{$targetProductCode}' not found. Please provide --product-id=<ID>.");
        return 1;
    }

    $onHandCurrent = $product->on_hand ?? 'N/A';
    $this->line("Target Product ID: {$productId} (Current On Hand: {$onHandCurrent} - PRESERVED)");

    $prevRow = DB::connection('ledger')->table('product_ledgers')
        ->where('product_id', $productId)
        ->where('date', '<', '2023-01-01')
        ->orderByDesc('date')
        ->orderByDesc('id')
        ->first();

    $runningBalance = $prevRow ? (float) $prevRow->balance_stock : 0;
    $this->line("Baseline balance before 2023: {$runningBalance}");

    $rows = DB::connection('ledger')->table('product_ledgers')
        ->where('product_id', $productId)
        ->where('date', '>=', '2023-01-01')
        ->where('date', '<=', '2024-12-31')
        ->orderBy('date', 'asc')
        ->orderBy('id', 'asc')
        ->get();

    if ($rows->isEmpty()) {
        $this->warn("No ledger entries found in 2023-2024 for product #{$productId}.");
        return 0;
    }

    $matchedCount = 0;
    $qtyOutAdjustedCount = 0;
    $oumAdjustedCount = 0;
    $balanceUpdatedCount = 0;
    $updates = [];

    foreach ($rows as $row) {
        $rowId = (int) $row->id;
        $date = (string) $row->date;
        $refNum = trim((string) ($row->reference_number ?? ''));
        $transNum = trim((string) ($row->transaction_number ?? ''));
        $currentOum = trim((string) ($row->oum ?? ''));
        $currentQtyIn = (float) ($row->quantity_in ?? 0);
        $currentQtyOut = (float) ($row->quantity_out ?? 0);
        $currentBalance = (float) ($row->balance_stock ?? 0);
        $remarks = (string) ($row->remarks ?? '');
        $sourceType = strtolower(trim((string) ($row->source_type ?? '')));
        $transType = strtoupper(trim((string) ($row->transaction_type ?? '')));

        $newQtyOut = $currentQtyOut;
        $newOum = $currentOum;
        $newRemarks = $remarks;
        $isModified = false;

        $isOnlineReport = (stripos($remarks, 'Online Report Generation') !== false)
            || in_array($sourceType, ['online_report', 'online-report'], true);

        $isChginvc = ($transType === 'CHGINVC')
            || (stripos($remarks, 'CHGINVC') !== false)
            || (stripos($transNum, 'CHGINVC') !== false)
            || (stripos($refNum, 'CHGINVC') !== false);

        $isTargetType = ($isOnlineReport || $isChginvc);
        $isOut = ($currentQtyOut > 0) || ($transType === 'OUT') || ($transType === 'CHGINVC');
        $isOumPc = (strtolower($currentOum) === 'pc');

        if ($isTargetType && $isOut) {
            $matchedCount++;
            if ($isOumPc) {
                $newOum = 'SET';
                $oumAdjustedCount++;
                if (!str_contains($remarks, '[2=1 SET]')) {
                    if ($currentQtyOut > 0) {
                        $calculated = round($currentQtyOut / 2, 4);
                        $newQtyOut = max(1, (int) round($calculated));
                        $newRemarks = trim($remarks . " [2=1 SET: qty_out {$currentQtyOut} -> {$newQtyOut}]");
                        $qtyOutAdjustedCount++;
                    }
                }
                $isModified = true;
            } elseif (strtolower($currentOum) === 'set' && !str_contains($remarks, '[2=1 SET]')) {
                if ($currentQtyOut == 2) {
                    $newQtyOut = 1;
                    $newRemarks = trim($remarks . " [2=1 SET: qty_out {$currentQtyOut} -> 1]");
                    $qtyOutAdjustedCount++;
                    $isModified = true;
                }
            }
        }

        $runningBalance = $runningBalance + $currentQtyIn - $newQtyOut;
        $newBalanceStock = (int) round($runningBalance);

        if ((int) round($currentBalance) !== $newBalanceStock) {
            $balanceUpdatedCount++;
            $isModified = true;
        }

        $updates[] = [
            'id' => $rowId,
            'quantity_out' => $newQtyOut,
            'oum' => $newOum,
            'balance_stock' => $newBalanceStock,
            'remarks' => $newRemarks,
            'is_modified' => $isModified,
        ];
    }

    $this->line('');
    $this->info("Summary for product #{$productId} (2023-2024):");
    $this->line("  Matched Online Report / CHGINVC OUT rows: {$matchedCount}");
    $this->line("  Rows with OUM changed from PC/pc to SET:   {$oumAdjustedCount}");
    $this->line("  Rows with Quantity OUT adjusted (2 = 1):  {$qtyOutAdjustedCount}");
    $this->line("  2023-2024 Balance Stock recalculated:     {$balanceUpdatedCount}");
    $this->line("  2025-2026 rows affected:                  0 (EXPLICITLY UNTOUCHED)");
    $this->line("  Latest balance on_hand:                   {$onHandCurrent} (EXPLICITLY PRESERVED)");

    if ($dryRun) {
        $this->warn("\n[DRY RUN] No records were modified. Run without --dry-run to commit changes.");
        return 0;
    }

    DB::connection('ledger')->transaction(function () use ($updates) {
        $now = now();
        $count = 0;
        foreach ($updates as $u) {
            if (!$u['is_modified']) continue;
            DB::connection('ledger')->table('product_ledgers')->where('id', $u['id'])->update([
                'quantity_out' => $u['quantity_out'],
                'oum' => $u['oum'],
                'balance_stock' => $u['balance_stock'],
                'remarks' => $u['remarks'],
                'updated_at' => $now,
            ]);
            $count++;
        }
        echo "Updated {$count} rows in 2023-2024.\n";
    });

    $this->info('SUCCESS! 2023-2024 ledger adjustments completed. 2025-2026 rows and on_hand were NOT touched.');
    return 0;
})->purpose('Adjust 2023-2024 Online Report & CHGINVC OUT transactions (OUM PC->SET, 2=1) for product mr-589597 and recalculate 2023-2024 balance only.');

