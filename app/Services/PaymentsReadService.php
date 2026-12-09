<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;

class PaymentsReadService
{
    private const INDEX_TABLE = 'w68_online_report_payment_index';
    private const META_TABLE = 'w68_online_report_payment_meta';
    private const SCHEMA_CACHE_KEY = 'w68_payments_perf_schema_v2';
    private const VERSION_CACHE_KEY = 'w68_payments_read_version_v1';
    private const INDEX_VERSION = 2;
    private const SHOPEE_CUSTOMER_IDS = [1029, 1433];

    private static bool $schemaEnsuredInProcess = false;

    /**
     * Bump shared Payments cache version after writes or deletes.
     */
    public static function bumpCacheVersion(): int
    {
        try {
            $next = ((int) Cache::get(self::VERSION_CACHE_KEY, 1)) + 1;
            Cache::forever(self::VERSION_CACHE_KEY, $next);
            return $next;
        } catch (\Throwable $ignored) {
            // Watermark checks still detect DB changes even if Cache write fails.
            return 1;
        }
    }

    /**
     * Reset in-process and cached schema readiness flags (e.g. after table drop).
     */
    public static function resetSchemaFlag(): void
    {
        self::$schemaEnsuredInProcess = false;
        try {
            Cache::forget(self::SCHEMA_CACHE_KEY);
        } catch (\Throwable $ignored) {
        }
    }

    /**
     * Idempotently create missing B-tree indexes and the online-report summary
     * index tables once per deployment/cache lifetime.
     */
    public function ensurePerformanceSchema(): void
    {
        if (self::$schemaEnsuredInProcess) {
            return;
        }

        try {
            if (Cache::get(self::SCHEMA_CACHE_KEY) === true) {
                self::$schemaEnsuredInProcess = true;
                return;
            }
        } catch (\Throwable $ignored) {
        }

        $salesConn = DB::connection('sales');
        $accountingConn = DB::connection('accounting');

        try {
            $salesConn->statement(sprintf(
                'CREATE TABLE IF NOT EXISTS `%s` (
                    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    `report_id` BIGINT UNSIGNED NOT NULL,
                    `note_index` INT NOT NULL,
                    `note_customer_id` BIGINT NOT NULL DEFAULT 0,
                    `note_customer_name` VARCHAR(255) NOT NULL DEFAULT "",
                    `report_invoice_no` VARCHAR(255) NOT NULL DEFAULT "",
                    `candidate_invoice_no` VARCHAR(255) NOT NULL DEFAULT "",
                    `candidate_normalized_invoice` VARCHAR(255) NOT NULL DEFAULT "",
                    `candidate_amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
                    `resolved_amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
                    `uses_masterlist_price` TINYINT(1) NOT NULL DEFAULT 0,
                    `needs_ledger_fallback` TINYINT(1) NOT NULL DEFAULT 0,
                    `report_status` VARCHAR(32) NOT NULL DEFAULT "generated",
                    `report_created_at` DATETIME NULL,
                    `report_updated_at` DATETIME NULL,
                    UNIQUE KEY `uq_w68_or_pay_report_note` (`report_id`, `note_index`),
                    KEY `idx_w68_or_pay_customer` (`note_customer_id`),
                    KEY `idx_w68_or_pay_cust_created` (`note_customer_id`, `report_created_at`, `report_id`, `note_index`),
                    KEY `idx_w68_or_pay_norm_inv` (`candidate_normalized_invoice`(120)),
                    KEY `idx_w68_or_pay_master_price` (`uses_masterlist_price`),
                    KEY `idx_w68_or_pay_ledger_fallback` (`needs_ledger_fallback`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                self::INDEX_TABLE
            ));

            $salesConn->statement(sprintf(
                'CREATE TABLE IF NOT EXISTS `%s` (
                    `id` TINYINT UNSIGNED NOT NULL PRIMARY KEY,
                    `last_max_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    `last_max_updated_at` DATETIME NULL,
                    `last_active_count` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    `last_generated_count` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    `last_index_version` INT UNSIGNED NOT NULL DEFAULT 1,
                    `synced_at` DATETIME NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                self::META_TABLE
            ));

            $metaCol = $salesConn->select("SHOW COLUMNS FROM `" . self::META_TABLE . "` LIKE 'last_index_version'");
            if (empty($metaCol)) {
                $salesConn->statement("ALTER TABLE `" . self::META_TABLE . "` ADD COLUMN `last_index_version` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `last_generated_count`");
            }
        } catch (\Throwable $ignored) {
            // Read paths handle missing summary tables gracefully if DDL is restricted.
        }

        // Targeted secondary indexes across sales + accounting for Payments & Overdue scans.
        $indexes = [
            ['sales', self::INDEX_TABLE, 'idx_w68_or_pay_cust_created', '`note_customer_id`, `report_created_at`, `report_id`, `note_index`'],
            ['sales', 'sales_orders', 'idx_w68_so_cust_status', '`customer_id`, `status`(50)'],
            ['sales', 'sales_orders', 'idx_w68_so_status_order', '`status`(50), `order_number`(64)'],
            ['sales', 'sales_orders', 'idx_w68_so_order_status', '`order_number`(64), `status`(50)'],
            ['sales', 'sales_orders', 'idx_w68_so_sales_note', '`sales_note_id`'],
            ['sales', 'sales_orders', 'idx_w68_so_updated_at', '`updated_at`'],
            ['sales', 'sales_order_items', 'idx_w68_soi_sales_order', '`sales_order_id`'],
            ['sales', 'sales_notes', 'idx_w68_sn_status_rush_created', '`status`(50), `is_rush`, `created_at`'],
            ['sales', 'sales_notes', 'idx_w68_sn_updated_at', '`updated_at`'],
            ['sales', 'online_reports', 'idx_w68_or_status_upd_id', '`status`(50), `updated_at`, `id`'],
            ['sales', 'online_reports', 'idx_w68_or_updated_at', '`updated_at`'],
            ['sales', 'sales_returns', 'idx_w68_sr_invoice_status', '`invoice_no`(120), `status`(50)'],
            ['sales', 'sales_returns', 'idx_w68_sr_updated_at', '`updated_at`'],
            ['sales', 'consignment_invoices', 'idx_w68_ci_cust_status', '`customer_id`, `status`(50)'],
            ['accounting', 'process_payment_invoices', 'idx_w68_ppi_source_inv', '`source_type`(50), `source_id`, `invoice_no`(100)'],
            ['accounting', 'process_payment_invoices', 'idx_w68_ppi_updated_at', '`updated_at`'],
        ];

        foreach ($indexes as [$connName, $table, $indexName, $columnsSql]) {
            $this->ensureIndex($connName, $table, $indexName, $columnsSql);
        }

        self::$schemaEnsuredInProcess = true;
        try {
            Cache::put(self::SCHEMA_CACHE_KEY, true, now()->addHours(12));
        } catch (\Throwable $ignored) {
        }
    }

    private function ensureIndex(string $connection, string $table, string $indexName, string $columnsSql): void
    {
        try {
            $conn = DB::connection($connection);
            $existing = $conn->select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$indexName]);
            if (empty($existing)) {
                $conn->statement("ALTER TABLE `{$table}` ADD INDEX `{$indexName}` ({$columnsSql})");
            }
        } catch (\Throwable $ignored) {
            // Skip safely if table is missing or DB user lacks ALTER privilege.
        }
    }

    /**
     * Keep w68_online_report_payment_index synchronized with sales.online_reports
     * via an O(1) indexed watermark check on steady-state requests.
     */
    public function syncOnlineReportIndex(): bool
    {
        $this->ensurePerformanceSchema();

        $sales = DB::connection('sales');

        try {
            $liveStats = $sales->selectOne(
                "SELECT COALESCE(MAX(id), 0) AS max_id, MAX(updated_at) AS max_updated_at, COUNT(*) AS active_count, SUM(CASE WHEN status = 'generated' THEN 1 ELSE 0 END) AS generated_count FROM `online_reports` WHERE `status` IN ('generated', 'migrated')"
            );
            $meta = $sales->table(self::META_TABLE)->where('id', 1)->first();
        } catch (\Throwable $e) {
            self::resetSchemaFlag();
            return false;
        }

        $liveMaxId = (int) ($liveStats->max_id ?? 0);
        $liveMaxUpdated = $liveStats->max_updated_at ? (string) $liveStats->max_updated_at : null;
        $liveActiveCount = (int) ($liveStats->active_count ?? 0);
        $liveGeneratedCount = (int) ($liveStats->generated_count ?? 0);

        if (
            $meta
            && (int) ($meta->last_index_version ?? 1) === self::INDEX_VERSION
            && (int) $meta->last_max_id === $liveMaxId
            && ($meta->last_max_updated_at ? (string) $meta->last_max_updated_at : null) === $liveMaxUpdated
            && (int) $meta->last_active_count === $liveActiveCount
            && (int) $meta->last_generated_count === $liveGeneratedCount
        ) {
            return true;
        }

        $runSync = function () use ($sales): bool {
            $stats = $sales->selectOne(
                "SELECT COALESCE(MAX(id), 0) AS max_id, MAX(updated_at) AS max_updated_at, COUNT(*) AS active_count, SUM(CASE WHEN status = 'generated' THEN 1 ELSE 0 END) AS generated_count FROM `online_reports` WHERE `status` IN ('generated', 'migrated')"
            );
            $maxId = (int) ($stats->max_id ?? 0);
            $maxUpdated = $stats->max_updated_at ? (string) $stats->max_updated_at : null;
            $activeCount = (int) ($stats->active_count ?? 0);
            $generatedCount = (int) ($stats->generated_count ?? 0);

            $meta = $sales->table(self::META_TABLE)->where('id', 1)->first();
            $indexReportCount = (int) ($sales->selectOne(
                'SELECT COUNT(DISTINCT `report_id`) AS cnt FROM `' . self::INDEX_TABLE . '`'
            )->cnt ?? 0);

            $needsFullBuild = !$meta
                || (int) ($meta->last_index_version ?? 1) !== self::INDEX_VERSION
                || ($activeCount > 0 && $indexReportCount === 0);

            if ($needsFullBuild) {
                $sales->table(self::INDEX_TABLE)->delete();

                $sales->table('online_reports')
                    ->whereIn('status', ['generated', 'migrated'])
                    ->orderBy('id')
                    ->select('id', 'status', 'prices', 'invoice_numbers', 'notes_data', 'created_at', 'updated_at')
                    ->chunkById(1000, function ($chunk) use ($sales) {
                        $rows = $this->extractIndexRowsForReports($chunk);
                        if (!empty($rows)) {
                            foreach (array_chunk($rows, 1000) as $insertBatch) {
                                $sales->table(self::INDEX_TABLE)->insert($insertBatch);
                            }
                        }
                    });
            } else {
                $prevMaxId = (int) $meta->last_max_id;
                $prevMaxUpdated = $meta->last_max_updated_at ? (string) $meta->last_max_updated_at : null;

                $dirtyQuery = $sales->table('online_reports')
                    ->whereIn('status', ['generated', 'migrated'])
                    ->where(function ($q) use ($prevMaxId, $prevMaxUpdated) {
                        $q->where('id', '>', $prevMaxId);
                        if ($prevMaxUpdated !== null) {
                            $q->orWhere('updated_at', '>=', $prevMaxUpdated);
                        } else {
                            $q->orWhereNotNull('updated_at');
                        }
                    })
                    ->orderBy('id')
                    ->select('id', 'status', 'prices', 'invoice_numbers', 'notes_data', 'created_at', 'updated_at');

                $dirtyReports = $dirtyQuery->get();
                if ($dirtyReports->isNotEmpty()) {
                    $dirtyIds = $dirtyReports->pluck('id')->map(fn ($id) => (int) $id)->all();
                    foreach (array_chunk($dirtyIds, 1000) as $delChunk) {
                        $sales->table(self::INDEX_TABLE)->whereIn('report_id', $delChunk)->delete();
                    }
                    $rows = $this->extractIndexRowsForReports($dirtyReports);
                    foreach (array_chunk($rows, 1000) as $insertBatch) {
                        $sales->table(self::INDEX_TABLE)->insert($insertBatch);
                    }
                }

                // Reconcile deletions or status changes out of generated/migrated.
                $afterCount = (int) ($sales->selectOne(
                    'SELECT COUNT(DISTINCT `report_id`) AS cnt FROM `' . self::INDEX_TABLE . '`'
                )->cnt ?? 0);

                if ($afterCount !== $activeCount || (int) $meta->last_generated_count !== $generatedCount) {
                    $liveRows = $sales->select(
                        "SELECT `id`, `status` FROM `online_reports` WHERE `status` IN ('generated', 'migrated')"
                    );
                    $liveStatusById = [];
                    foreach ($liveRows as $lr) {
                        $liveStatusById[(int) $lr->id] = (string) $lr->status;
                    }

                    $cachedRows = $sales->select(
                        'SELECT DISTINCT `report_id`, `report_status` FROM `' . self::INDEX_TABLE . '`'
                    );
                    $deleteIds = [];
                    $cachedStatusById = [];
                    foreach ($cachedRows as $cr) {
                        $rid = (int) $cr->report_id;
                        if (!isset($liveStatusById[$rid]) || $liveStatusById[$rid] !== (string) $cr->report_status) {
                            $deleteIds[] = $rid;
                        } else {
                            $cachedStatusById[$rid] = true;
                        }
                    }

                    $readdIds = [];
                    foreach ($liveStatusById as $rid => $st) {
                        if (!isset($cachedStatusById[$rid])) {
                            $readdIds[] = $rid;
                        }
                    }

                    $toDelete = array_values(array_unique(array_merge($deleteIds, $readdIds)));
                    foreach (array_chunk($toDelete, 1000) as $delChunk) {
                        $sales->table(self::INDEX_TABLE)->whereIn('report_id', $delChunk)->delete();
                    }
                    foreach (array_chunk($readdIds, 1000) as $addChunk) {
                        $missingReports = $sales->table('online_reports')
                            ->whereIn('id', $addChunk)
                            ->select('id', 'status', 'prices', 'invoice_numbers', 'notes_data', 'created_at', 'updated_at')
                            ->get();
                        $rows = $this->extractIndexRowsForReports($missingReports);
                        foreach (array_chunk($rows, 1000) as $insertBatch) {
                            $sales->table(self::INDEX_TABLE)->insert($insertBatch);
                        }
                    }
                }
            }

            $sales->table(self::META_TABLE)->updateOrInsert(
                ['id' => 1],
                [
                    'last_max_id' => $maxId,
                    'last_max_updated_at' => $maxUpdated,
                    'last_active_count' => $activeCount,
                    'last_generated_count' => $generatedCount,
                    'last_index_version' => self::INDEX_VERSION,
                    'synced_at' => now()->format('Y-m-d H:i:s'),
                ]
            );

            return true;
        };

        try {
            return Cache::lock('w68_online_report_payment_sync_lock', 60)->block(30, $runSync);
        } catch (\Throwable $ignored) {
            return $runSync();
        }
    }

    /**
     * Extract flattened invoice-level index rows from a collection of online_reports.
     * Preserves both candidate-discovery snapshot totals and resolved online-print totals.
     *
     * @param iterable<int, object> $reports
     * @return array<int, array<string, mixed>>
     */
    private function extractIndexRowsForReports(iterable $reports): array
    {
        $reportList = [];
        $productIdSet = [];

        foreach ($reports as $report) {
            $notesData = json_decode((string) ($report->notes_data ?? '[]'), true);
            if (!is_array($notesData)) {
                $notesData = [];
            }

            foreach ($notesData as $note) {
                if (!is_array($note) || !isset($note['items']) || !is_array($note['items'])) {
                    continue;
                }
                foreach ($note['items'] as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $pid = (int) ($item['product_id'] ?? 0);
                    if ($pid > 0) {
                        $productIdSet[$pid] = true;
                    }
                }
            }

            $reportList[] = [$report, $notesData];
        }

        $productMap = [];
        if (!empty($productIdSet)) {
            foreach (array_chunk(array_keys($productIdSet), 1000) as $chunkIds) {
                $products = DB::connection('masterlist')->table('products')
                    ->whereIn('id', $chunkIds)
                    ->get(['id', 'price_online', 'selling_price']);
                foreach ($products as $p) {
                    $productMap[(int) $p->id] = $p;
                }
            }
        }

        $rows = [];
        foreach ($reportList as [$report, $notesData]) {
            $reportId = (int) $report->id;
            $invoiceNumbers = $this->parseInvoiceValues($report->invoice_numbers ?? null);
            $prices = json_decode((string) ($report->prices ?? '[]'), true);
            if (!is_array($prices)) {
                $prices = [];
            }

            $hasPositiveSnapshot = false;
            foreach ($notesData as $note) {
                if (!is_array($note)) {
                    continue;
                }
                if ((float) ($note['net_total'] ?? 0) > 0) {
                    $hasPositiveSnapshot = true;
                    break;
                }
                if (isset($note['items']) && is_array($note['items'])) {
                    foreach ($note['items'] as $item) {
                        if (is_array($item) && (float) ($item['subtotal'] ?? 0) > 0) {
                            $hasPositiveSnapshot = true;
                            break 2;
                        }
                    }
                }
            }

            $needsLedgerFallback = (empty($invoiceNumbers) || !$hasPositiveSnapshot) ? 1 : 0;
            $count = max(count($invoiceNumbers), count($notesData));

            if ($count === 0) {
                $rows[] = [
                    'report_id' => $reportId,
                    'note_index' => -1,
                    'note_customer_id' => 0,
                    'note_customer_name' => '',
                    'report_invoice_no' => '',
                    'candidate_invoice_no' => '',
                    'candidate_normalized_invoice' => '',
                    'candidate_amount' => 0.0,
                    'resolved_amount' => 0.0,
                    'uses_masterlist_price' => 0,
                    'needs_ledger_fallback' => 1,
                    'report_status' => mb_substr((string) ($report->status ?? 'generated'), 0, 32),
                    'report_created_at' => $report->created_at ?? null,
                    'report_updated_at' => $report->updated_at ?? null,
                ];
                continue;
            }

            for ($noteIndex = 0; $noteIndex < $count; $noteIndex++) {
                $note = $notesData[$noteIndex] ?? (count($notesData) === 1 ? $notesData[0] : null);
                $note = is_array($note) ? $note : null;

                $noteCustomerId = $note ? (int) ($note['customer_id'] ?? 0) : 0;
                $noteCustomerName = $note
                    ? trim((string) (($note['customer_name'] ?? '') ?: ($note['customer'] ?? '')))
                    : '';

                $reportInvoiceNo = trim((string) ($invoiceNumbers[$noteIndex] ?? ''));
                $candidateInvoiceNo = $note
                    ? trim((string) ($note['invoice_no'] ?? $note['invoice_number'] ?? $reportInvoiceNo))
                    : $reportInvoiceNo;

                $candidateAmount = $note ? (float) ($note['net_total'] ?? 0) : 0.0;
                $noteItems = ($note && isset($note['items']) && is_array($note['items'])) ? $note['items'] : [];
                if ($candidateAmount <= 0 && !empty($noteItems)) {
                    $sumSub = 0.0;
                    foreach ($noteItems as $it) {
                        if (is_array($it)) {
                            $sumSub += (float) ($it['subtotal'] ?? 0);
                        }
                    }
                    $candidateAmount = $sumSub;
                }

                [$resolvedAmount, $usesMasterlistPrice] = $this->computeReportNoteAmount(
                    $note,
                    $noteItems,
                    $prices,
                    $noteIndex,
                    $productMap
                );

                $rows[] = [
                    'report_id' => $reportId,
                    'note_index' => $noteIndex,
                    'note_customer_id' => $noteCustomerId,
                    'note_customer_name' => mb_substr($noteCustomerName, 0, 255),
                    'report_invoice_no' => mb_substr($reportInvoiceNo, 0, 255),
                    'candidate_invoice_no' => mb_substr($candidateInvoiceNo, 0, 255),
                    'candidate_normalized_invoice' => mb_substr($this->normalizeInvoiceKey($candidateInvoiceNo), 0, 255),
                    'candidate_amount' => round($candidateAmount, 2),
                    'resolved_amount' => round($resolvedAmount, 2),
                    'uses_masterlist_price' => $usesMasterlistPrice ? 1 : 0,
                    'needs_ledger_fallback' => $needsLedgerFallback,
                    'report_status' => mb_substr((string) ($report->status ?? 'generated'), 0, 32),
                    'report_created_at' => $report->created_at ?? null,
                    'report_updated_at' => $report->updated_at ?? null,
                ];
            }
        }

        return $rows;
    }

    /**
     * Mirror online-print fallback amount resolution for one Online Report note.
     *
     * @return array{0: float, 1: bool} [amount, usesMasterlistPrice]
     */
    private function computeReportNoteAmount(
        ?array $note,
        array $noteItems,
        array $prices,
        int $noteIndex,
        array $productMap
    ): array {
        $reportAmount = 0.0;
        $usesMasterlistPrice = false;

        foreach ($noteItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $quantity = (float) ($item['quantity'] ?? 0);
            if ($quantity <= 0) {
                continue;
            }

            $productId = (int) ($item['product_id'] ?? 0);
            $itemId = $item['id'] ?? null;
            $product = $productId > 0 ? ($productMap[$productId] ?? null) : null;
            $resolvedPrice = 0.0;
            $hasExplicitZeroPrice = false;

            if ($productId > 0 && array_key_exists((string) $productId, $prices)) {
                if ((float) $prices[(string) $productId] > 0) {
                    $resolvedPrice = (float) $prices[(string) $productId];
                } else {
                    $hasExplicitZeroPrice = true;
                }
            }
            if ($resolvedPrice <= 0 && $itemId !== null) {
                $itemPriceKey = $noteIndex . '-' . $itemId;
                if (array_key_exists($itemPriceKey, $prices)) {
                    if ((float) $prices[$itemPriceKey] > 0) {
                        $resolvedPrice = (float) $prices[$itemPriceKey];
                    } else {
                        $hasExplicitZeroPrice = true;
                    }
                }
            }
            if ($resolvedPrice <= 0 && !$hasExplicitZeroPrice && $product && (float) ($product->price_online ?? 0) > 0) {
                $resolvedPrice = (float) $product->price_online;
                $usesMasterlistPrice = true;
            }
            if ($resolvedPrice <= 0 && (float) ($item['unit_price'] ?? 0) > 0) {
                $resolvedPrice = (float) $item['unit_price'];
                $hasExplicitZeroPrice = false;
            }
            if ($resolvedPrice <= 0 && !$hasExplicitZeroPrice && $product && (float) ($product->selling_price ?? 0) > 0) {
                $resolvedPrice = (float) $product->selling_price;
                $usesMasterlistPrice = true;
            }

            $reportAmount += $quantity * $resolvedPrice;
        }

        if ($reportAmount <= 0 && $note) {
            $reportAmount = (float) (($note['net_total'] ?? 0) ?: 0);
        }

        if ($reportAmount <= 0 && !empty($noteItems)) {
            $sumSub = 0.0;
            foreach ($noteItems as $item) {
                if (is_array($item)) {
                    $sumSub += (float) ($item['subtotal'] ?? 0);
                }
            }
            $reportAmount = $sumSub;
        }

        return [$reportAmount, $usesMasterlistPrice];
    }

    /**
     * Indexed replacement for hatdogBuildPaymentOnlineInvoices($customerId, $search).
     * Never runs full-table `notes_data LIKE` scans when customer filter is provided.
     *
     * @return array<int, object>
     */
    public function buildPaymentOnlineInvoices($customerId = null, string $search = ''): array
    {
        $indexSynced = $this->syncOnlineReportIndex();

        $rows = [];
        $rowAuthority = [];
        $rowTimestamp = [];
        $searchLower = mb_strtolower(trim($search));
        $isSourceSearch = $searchLower === 'online' || $searchLower === 'local';

        $hasCustomerFilter = $customerId !== null;
        $requestedCustomerIds = $customerId === null
            ? []
            : (is_array($customerId) ? $customerId : [$customerId]);
        $requestedCustomerIds = array_values(array_unique(array_filter(array_map(
            static fn ($id) => (int) $id,
            $requestedCustomerIds
        ), static fn ($id) => $id > 0)));

        if ($hasCustomerFilter && empty($requestedCustomerIds)) {
            return [];
        }

        $paymentCustomerIds = [];
        foreach ($requestedCustomerIds as $requestedCustomerId) {
            if (in_array($requestedCustomerId, self::SHOPEE_CUSTOMER_IDS, true)) {
                array_push($paymentCustomerIds, ...self::SHOPEE_CUSTOMER_IDS);
            } else {
                $paymentCustomerIds[] = $requestedCustomerId;
            }
        }
        $paymentCustomerIds = array_values(array_unique($paymentCustomerIds));
        $preferredShopeeCustomerId = null;
        foreach ($requestedCustomerIds as $rid) {
            if (in_array((int) $rid, self::SHOPEE_CUSTOMER_IDS, true)) {
                $preferredShopeeCustomerId = (int) $rid;
                break;
            }
        }

        $onlineOrdersQ = DB::connection('sales')->table('sales_orders')
            ->where('order_number', 'LIKE', 'ONL-%')
            ->whereIn('status', ['Confirmed', 'Closed']);

        if ($hasCustomerFilter) {
            $onlineOrdersQ->whereIn('customer_id', $paymentCustomerIds);
        }

        $onlineOrders = $onlineOrdersQ->get([
            'id',
            'order_number',
            'customer_id',
            'customer_name',
            'invoice_numbers',
            'total_amount',
            'status',
            'created_at',
            'updated_at',
        ]);

        $onlineOrdersByReportIndex = [];
        $orderReportIds = [];
        $onlineOrderIds = [];

        foreach ($onlineOrders as $order) {
            if (!preg_match('/^ONL-(\d+)-(\d+)/', (string) $order->order_number, $matches)) {
                continue;
            }

            $reportId = (int) $matches[1];
            $orderIndex = (int) $matches[2];

            $onlineOrdersByReportIndex[$reportId][$orderIndex] = $order;
            $orderReportIds[$reportId] = true;
            $onlineOrderIds[(int) $order->id] = true;
        }

        // Load Sales Order item totals upfront so rank 3 amounts are available cleanly.
        $onlineOrderItemTotals = [];
        foreach (array_chunk(array_keys($onlineOrderIds), 1000) as $orderIdChunk) {
            $itemTotals = DB::connection('sales')->table('sales_order_items')
                ->whereIn('sales_order_id', $orderIdChunk)
                ->select('sales_order_id', DB::raw('SUM(subtotal) as subtotal_total'))
                ->groupBy('sales_order_id')
                ->get();

            foreach ($itemTotals as $itemTotal) {
                $onlineOrderItemTotals[(int) $itemTotal->sales_order_id] = (float) ($itemTotal->subtotal_total ?? 0);
            }
        }

        if (!$indexSynced) {
            // Defensive fallback if DDL failed in an external environment.
            return $this->buildPaymentOnlineInvoicesFallback(
                $hasCustomerFilter,
                $paymentCustomerIds,
                $preferredShopeeCustomerId,
                $search,
                $searchLower,
                $isSourceSearch,
                $onlineOrdersByReportIndex,
                $orderReportIds,
                $onlineOrderItemTotals
            );
        }

        $sales = DB::connection('sales');
        $salesPdo = $sales->getPdo();
        $reportIdsFromOrders = array_keys($orderReportIds);

        $indexCols = 'report_id, note_index, note_customer_id, note_customer_name, report_invoice_no, resolved_amount, uses_masterlist_price, needs_ledger_fallback, report_status, report_created_at, report_updated_at';
        $rawIndexedRows = [];

        if ($hasCustomerFilter) {
            // Fast indexed lookup using customer_id and ONL- order report_id, plus
            // any rare damaged ledger-only report referencing these customers.
            $ledgerReportIds = DB::connection('ledger')->table('product_ledgers')
                ->where('source_type', 'online_report')
                ->whereIn('customer_id', $paymentCustomerIds)
                ->distinct()
                ->pluck('source_id')
                ->map(fn ($id) => (int) $id)
                ->filter(fn ($id) => $id > 0)
                ->all();

            $extraReportIds = array_values(array_unique(array_merge($reportIdsFromOrders, $ledgerReportIds)));
            $seenRowIds = [];

            if (!empty($paymentCustomerIds)) {
                $custPh = implode(',', array_fill(0, count($paymentCustomerIds), '?'));
                $st = $salesPdo->prepare(
                    "SELECT id, {$indexCols} FROM `" . self::INDEX_TABLE . "` WHERE note_customer_id IN ({$custPh})"
                );
                $st->execute($paymentCustomerIds);
                while ($r = $st->fetch(PDO::FETCH_NUM)) {
                    $seenRowIds[(int) $r[0]] = true;
                    $rawIndexedRows[] = $r;
                }
            }

            if (!empty($extraReportIds)) {
                foreach (array_chunk($extraReportIds, 1000) as $chunkIds) {
                    $repPh = implode(',', array_fill(0, count($chunkIds), '?'));
                    $st = $salesPdo->prepare(
                        "SELECT id, {$indexCols} FROM `" . self::INDEX_TABLE . "` WHERE report_id IN ({$repPh})"
                    );
                    $st->execute($chunkIds);
                    while ($r = $st->fetch(PDO::FETCH_NUM)) {
                        if (!isset($seenRowIds[(int) $r[0]])) {
                            $seenRowIds[(int) $r[0]] = true;
                            $rawIndexedRows[] = $r;
                        }
                    }
                }
            }

            // Sort in PHP to avoid InnoDB filesort while preserving exact legacy
            // created_at DESC, id ASC, note_index ASC tie-breaking.
            usort($rawIndexedRows, static function (array $a, array $b): int {
                $ca = (string) ($a[10] ?? '');
                $cb = (string) ($b[10] ?? '');
                if ($ca !== $cb) {
                    return strcmp($cb, $ca);
                }
                $ra = (int) $a[1];
                $rb = (int) $b[1];
                if ($ra !== $rb) {
                    return $ra <=> $rb;
                }
                return ((int) $a[2]) <=> ((int) $b[2]);
            });
        } else {
            $st = $salesPdo->query(
                "SELECT id, {$indexCols} FROM `" . self::INDEX_TABLE . "` ORDER BY report_created_at DESC, report_id ASC, note_index ASC"
            );
            $rawIndexedRows = $st->fetchAll(PDO::FETCH_NUM);
        }

        // Any row that used masterlist.products prices needs live product prices in case
        // masterlist prices were updated after index sync (typically <= 10 reports total).
        $masterlistReportIds = [];
        $ledgerFallbackReportIds = [];
        $groupedIndex = [];
        $reportMetaById = [];

        foreach ($rawIndexedRows as $idxRow) {
            $rid = (int) $idxRow[1];
            $nIdx = (int) $idxRow[2];

            if (!isset($reportMetaById[$rid])) {
                $reportMetaById[$rid] = [
                    'status' => $idxRow[9],
                    'created_at' => $idxRow[10],
                    'updated_at' => $idxRow[11],
                ];
            }

            if ($nIdx >= 0) {
                $groupedIndex[$rid][$nIdx] = [
                    (int) $idxRow[3],   // note_customer_id
                    (string) $idxRow[4], // note_customer_name
                    (string) $idxRow[5], // report_invoice_no
                    (float) $idxRow[6],  // resolved_amount
                ];
            }

            if ((int) $idxRow[7] === 1 && !isset($onlineOrdersByReportIndex[$rid][$nIdx])) {
                $masterlistReportIds[$rid] = true;
            }

            if ((int) $idxRow[8] === 1 && !isset($onlineOrdersByReportIndex[$rid])) {
                $ledgerFallbackReportIds[$rid] = true;
            }
        }
        unset($rawIndexedRows);

        // Synthesize reports for historical finalized ONL Sales Orders with no online_reports row.
        foreach ($onlineOrdersByReportIndex as $reportId => $ordersForReport) {
            if (isset($reportMetaById[$reportId])) {
                continue;
            }
            $firstOrder = collect($ordersForReport)->sortKeys()->first();
            $reportMetaById[$reportId] = [
                'status' => 'generated',
                'created_at' => $firstOrder->created_at ?? null,
                'updated_at' => $firstOrder->updated_at ?? $firstOrder->created_at ?? null,
            ];
            $groupedIndex[$reportId] = [];
        }

        // Live-refresh only the tiny subset of reports that relied on masterlist prices.
        $liveMasterlistAmounts = [];
        if (!empty($masterlistReportIds)) {
            $rawMasterReports = $sales->table('online_reports')
                ->whereIn('id', array_keys($masterlistReportIds))
                ->get(['id', 'prices', 'invoice_numbers', 'notes_data']);
            $reextracted = $this->extractIndexRowsForReports($rawMasterReports);
            foreach ($reextracted as $reRow) {
                if ((int) $reRow['note_index'] >= 0) {
                    $liveMasterlistAmounts[(int) $reRow['report_id']][(int) $reRow['note_index']] = (float) $reRow['resolved_amount'];
                }
            }
        }

        // Load ledger fallback only for damaged reports without finalized ONL orders.
        $ledgerFallbackByReport = [];
        foreach (array_chunk(array_keys($ledgerFallbackReportIds), 1000) as $reportIdChunk) {
            $ledgerRows = DB::connection('ledger')->table('product_ledgers')
                ->where('source_type', 'online_report')
                ->whereIn('source_id', $reportIdChunk)
                ->get([
                    'source_id',
                    'reference_number',
                    'customer_id',
                    'entity_name',
                    'quantity_out',
                    'price',
                    'created_at',
                ]);

            foreach ($ledgerRows as $ledgerRow) {
                $reportId = (int) $ledgerRow->source_id;
                $referenceNo = trim((string) ($ledgerRow->reference_number ?? ''));
                $invoiceKey = $this->normalizeInvoiceKey($referenceNo);
                if ($invoiceKey === '') {
                    $invoiceKey = '__NO_INVOICE__';
                }

                if (!isset($ledgerFallbackByReport[$reportId][$invoiceKey])) {
                    $ledgerFallbackByReport[$reportId][$invoiceKey] = [
                        'invoice_no' => $referenceNo,
                        'customer_id' => (int) ($ledgerRow->customer_id ?? 0),
                        'customer_name' => trim((string) ($ledgerRow->entity_name ?? '')),
                        'amount' => 0.0,
                        'created_at' => $ledgerRow->created_at ?? null,
                    ];
                }

                $ledgerFallbackByReport[$reportId][$invoiceKey]['amount'] +=
                    (float) ($ledgerRow->quantity_out ?? 0) * (float) ($ledgerRow->price ?? 0);
            }
        }

        foreach ($reportMetaById as $reportId => $reportMeta) {
            $indexSlots = $groupedIndex[$reportId] ?? [];
            $ordersForReport = $onlineOrdersByReportIndex[$reportId] ?? [];
            $slotMax = empty($indexSlots) ? 0 : (max(array_keys($indexSlots)) + 1);
            $orderMax = empty($ordersForReport) ? 0 : (max(array_keys($ordersForReport)) + 1);
            $count = max($slotMax, $orderMax);

            for ($noteIndex = 0; $noteIndex < $count; $noteIndex++) {
                $order = $ordersForReport[$noteIndex] ?? null;
                $slot = $indexSlots[$noteIndex] ?? null;
                $orderInvoiceValues = $order ? $this->parseInvoiceValues($order->invoice_numbers ?? null) : [];

                $invoiceNo = trim((string) ($orderInvoiceValues[0] ?? ($slot !== null ? $slot[2] : '')));

                $ledgerCandidates = $ledgerFallbackByReport[$reportId] ?? [];
                $ledgerInfo = null;
                if (!empty($ledgerCandidates)) {
                    $invoiceKey = $this->normalizeInvoiceKey($invoiceNo);
                    if ($invoiceKey !== '' && isset($ledgerCandidates[$invoiceKey])) {
                        $ledgerInfo = $ledgerCandidates[$invoiceKey];
                    } elseif (count($ledgerCandidates) === 1) {
                        $ledgerInfo = reset($ledgerCandidates);
                    } elseif ($invoiceNo === '') {
                        $ledgerList = array_values($ledgerCandidates);
                        $ledgerInfo = $ledgerList[$noteIndex] ?? ($ledgerList[0] ?? null);
                    }
                }

                if ($invoiceNo === '' && $ledgerInfo) {
                    $invoiceNo = trim((string) ($ledgerInfo['invoice_no'] ?? ''));
                }
                if ($invoiceNo === '') {
                    continue;
                }

                $resolvedCustomerId = $order && (int) ($order->customer_id ?? 0) > 0
                    ? (int) $order->customer_id
                    : (int) (($slot !== null ? $slot[0] : 0) ?: ($ledgerInfo['customer_id'] ?? 0));

                $resolvedCustomerName = $order && trim((string) ($order->customer_name ?? '')) !== ''
                    ? trim((string) $order->customer_name)
                    : trim((string) (($slot !== null ? $slot[1] : '') ?: ($ledgerInfo['customer_name'] ?? '')));

                if ($hasCustomerFilter && !in_array($resolvedCustomerId, $paymentCustomerIds, true)) {
                    continue;
                }

                $outputCustomerId = $resolvedCustomerId;
                if (in_array($resolvedCustomerId, self::SHOPEE_CUSTOMER_IDS, true)) {
                    $outputCustomerId = $hasCustomerFilter && $preferredShopeeCustomerId
                        ? (int) $preferredShopeeCustomerId
                        : 1029;

                    if ($outputCustomerId === 1029 && $resolvedCustomerId === 1433) {
                        $resolvedCustomerName = 'SHOPEE ONLINE BUYERS';
                    }
                }

                if ($search !== '' && !$isSourceSearch) {
                    $documentDate = $order->created_at ?? $reportMeta['created_at'] ?? null;
                    $displayDate = $documentDate ? date('m/d/Y', strtotime($documentDate)) : '';
                    $haystack = mb_strtolower(
                        $invoiceNo . '|' .
                        $resolvedCustomerName . '|' .
                        ($order->order_number ?? '') . '|' .
                        ($documentDate ?? '') . '|' .
                        $displayDate
                    );
                    if (mb_strpos($haystack, $searchLower) === false) {
                        continue;
                    }
                }

                $reportAmount = isset($liveMasterlistAmounts[$reportId][$noteIndex])
                    ? (float) $liveMasterlistAmounts[$reportId][$noteIndex]
                    : ($slot !== null ? (float) $slot[3] : 0.0);

                $amount = 0.0;
                $authorityRank = 0;

                $salesOrderTotal = $order ? (float) ($order->total_amount ?? 0) : 0.0;
                $salesOrderItemTotal = $order ? (float) ($onlineOrderItemTotals[(int) $order->id] ?? 0) : 0.0;
                $ledgerAmount = (float) ($ledgerInfo['amount'] ?? 0);

                if ($order && $salesOrderTotal > 0) {
                    $amount = $salesOrderTotal;
                    $authorityRank = 4;
                } elseif ($order && $salesOrderItemTotal > 0) {
                    $amount = $salesOrderItemTotal;
                    $authorityRank = 3;
                } elseif ($reportAmount > 0) {
                    $amount = $reportAmount;
                    $authorityRank = 2;
                } elseif ($ledgerAmount > 0) {
                    $amount = $ledgerAmount;
                    $authorityRank = 1;
                }

                $rowKey = $this->normalizeInvoiceKey($invoiceNo);
                if ($rowKey === '') {
                    continue;
                }

                $candidateTimestamp = strtotime((string) (
                    $order->updated_at
                    ?? $order->created_at
                    ?? $reportMeta['updated_at']
                    ?? $reportMeta['created_at']
                    ?? '1970-01-01'
                )) ?: 0;

                if (isset($rows[$rowKey])) {
                    $existingRank = (int) ($rowAuthority[$rowKey] ?? 0);
                    $existingTimestamp = (int) ($rowTimestamp[$rowKey] ?? 0);
                    if (
                        $authorityRank < $existingRank
                        || ($authorityRank === $existingRank && $candidateTimestamp <= $existingTimestamp)
                    ) {
                        continue;
                    }
                }

                $rows[$rowKey] = (object) [
                    'source_type' => 'online_report',
                    'source_id' => (int) $reportId,
                    'invoice_index' => $noteIndex,
                    'po_no' => $invoiceNo,
                    'sales_note_no' => null,
                    'sales_note_amount' => null,
                    'invoice_no' => $invoiceNo,
                    'customer_id' => $outputCustomerId,
                    'customer_name' => $resolvedCustomerName !== '' ? $resolvedCustomerName : '---',
                    'amount' => round($amount, 2),
                    'status' => $order->status ?? $reportMeta['status'],
                    'created_at' => $order->created_at ?? $ledgerInfo['created_at'] ?? $reportMeta['created_at'],
                    'updated_at' => $order->updated_at
                        ?? $order->created_at
                        ?? $reportMeta['updated_at']
                        ?? $reportMeta['created_at'],
                    'order_date' => null,
                    'waybill_date' => null,
                ];
                $rowAuthority[$rowKey] = $authorityRank;
                $rowTimestamp[$rowKey] = $candidateTimestamp;
            }
        }

        return array_values($rows);
    }

    /**
     * Exact fallback path matching the legacy query when DDL/summary tables are unavailable.
     *
     * @return array<int, object>
     */
    private function buildPaymentOnlineInvoicesFallback(
        bool $hasCustomerFilter,
        array $paymentCustomerIds,
        ?int $preferredShopeeCustomerId,
        string $search,
        string $searchLower,
        bool $isSourceSearch,
        array $onlineOrdersByReportIndex,
        array $orderReportIds,
        array $onlineOrderItemTotals
    ): array {
        $rows = [];
        $rowAuthority = [];
        $rowTimestamp = [];

        $reportsQ = DB::connection('sales')->table('online_reports')
            ->select('id', 'status', 'prices', 'invoice_numbers', 'notes_data', 'created_at', 'updated_at')
            ->whereIn('status', ['generated', 'migrated']);

        if ($hasCustomerFilter) {
            $reportIdsFromOrders = array_keys($orderReportIds);
            $reportsQ->where(function ($q) use ($reportIdsFromOrders, $paymentCustomerIds) {
                if (!empty($reportIdsFromOrders)) {
                    $q->whereIn('id', $reportIdsFromOrders);
                }
                $q->orWhere(function ($notesQ) use ($paymentCustomerIds) {
                    foreach ($paymentCustomerIds as $index => $candidateId) {
                        $method = $index === 0 ? 'where' : 'orWhere';
                        $notesQ->{$method}(function ($idQ) use ($candidateId) {
                            $idQ->where('notes_data', 'LIKE', '%"customer_id":' . $candidateId . '%')
                                ->orWhere('notes_data', 'LIKE', '%"customer_id": ' . $candidateId . '%');
                        });
                    }
                });
            });
        }

        $reports = $reportsQ->orderBy('created_at', 'desc')->get();
        $reportIdsLoaded = $reports->pluck('id')->map(fn ($id) => (int) $id)->flip();
        foreach ($onlineOrdersByReportIndex as $reportId => $ordersForReport) {
            if ($reportIdsLoaded->has((int) $reportId)) {
                continue;
            }
            $firstOrder = collect($ordersForReport)->sortKeys()->first();
            $reports->push((object) [
                'id' => (int) $reportId,
                'status' => 'generated',
                'prices' => '[]',
                'invoice_numbers' => '[]',
                'notes_data' => '[]',
                'created_at' => $firstOrder->created_at ?? null,
                'updated_at' => $firstOrder->updated_at ?? $firstOrder->created_at ?? null,
            ]);
        }

        $extractedRows = [];
        $ledgerFallbackReportIds = [];
        foreach ($reports as $report) {
            $rid = (int) $report->id;
            $extractedRows[$rid] = $report;
            $invVals = $this->parseInvoiceValues($report->invoice_numbers ?? null);
            $notesData = json_decode((string) ($report->notes_data ?? '[]'), true);
            $hasPos = false;
            if (is_array($notesData)) {
                foreach ($notesData as $note) {
                    if (!is_array($note)) {
                        continue;
                    }
                    if ((float) ($note['net_total'] ?? 0) > 0) {
                        $hasPos = true;
                        break;
                    }
                    if (isset($note['items']) && is_array($note['items'])) {
                        foreach ($note['items'] as $it) {
                            if (is_array($it) && (float) ($it['subtotal'] ?? 0) > 0) {
                                $hasPos = true;
                                break 2;
                            }
                        }
                    }
                }
            }
            if (!isset($onlineOrdersByReportIndex[$rid]) && (empty($invVals) || !$hasPos)) {
                $ledgerFallbackReportIds[$rid] = true;
            }
        }

        $ledgerFallbackByReport = [];
        foreach (array_chunk(array_keys($ledgerFallbackReportIds), 1000) as $reportIdChunk) {
            $ledgerRows = DB::connection('ledger')->table('product_ledgers')
                ->where('source_type', 'online_report')
                ->whereIn('source_id', $reportIdChunk)
                ->get(['source_id', 'reference_number', 'customer_id', 'entity_name', 'quantity_out', 'price', 'created_at']);
            foreach ($ledgerRows as $lr) {
                $rid = (int) $lr->source_id;
                $ref = trim((string) ($lr->reference_number ?? ''));
                $invKey = $this->normalizeInvoiceKey($ref) ?: '__NO_INVOICE__';
                if (!isset($ledgerFallbackByReport[$rid][$invKey])) {
                    $ledgerFallbackByReport[$rid][$invKey] = [
                        'invoice_no' => $ref,
                        'customer_id' => (int) ($lr->customer_id ?? 0),
                        'customer_name' => trim((string) ($lr->entity_name ?? '')),
                        'amount' => 0.0,
                        'created_at' => $lr->created_at ?? null,
                    ];
                }
                $ledgerFallbackByReport[$rid][$invKey]['amount'] += (float) ($lr->quantity_out ?? 0) * (float) ($lr->price ?? 0);
            }
        }

        $productIds = [];
        foreach ($reports as $report) {
            $notes = json_decode((string) ($report->notes_data ?? '[]'), true);
            if (!is_array($notes)) {
                continue;
            }
            foreach ($notes as $note) {
                if (!is_array($note) || !isset($note['items']) || !is_array($note['items'])) {
                    continue;
                }
                foreach ($note['items'] as $it) {
                    if (is_array($it) && (int) ($it['product_id'] ?? 0) > 0) {
                        $productIds[(int) $it['product_id']] = true;
                    }
                }
            }
        }
        $productMap = [];
        foreach (array_chunk(array_keys($productIds), 1000) as $chunkIds) {
            foreach (DB::connection('masterlist')->table('products')->whereIn('id', $chunkIds)->get(['id', 'price_online', 'selling_price']) as $p) {
                $productMap[(int) $p->id] = $p;
            }
        }

        foreach ($reports as $report) {
            $reportId = (int) $report->id;
            $invoiceNumbers = $this->parseInvoiceValues($report->invoice_numbers ?? null);
            $notesData = json_decode((string) ($report->notes_data ?? '[]'), true);
            $prices = json_decode((string) ($report->prices ?? '[]'), true);
            if (!is_array($notesData)) {
                $notesData = [];
            }
            if (!is_array($prices)) {
                $prices = [];
            }

            $ordersForReport = $onlineOrdersByReportIndex[$reportId] ?? [];
            $orderCount = empty($ordersForReport) ? 0 : (max(array_keys($ordersForReport)) + 1);
            $count = max(count($invoiceNumbers), count($notesData), $orderCount);

            for ($noteIndex = 0; $noteIndex < $count; $noteIndex++) {
                $order = $ordersForReport[$noteIndex] ?? null;
                $orderInvoiceValues = $order ? $this->parseInvoiceValues($order->invoice_numbers ?? null) : [];
                $invoiceNo = trim((string) ($orderInvoiceValues[0] ?? ($invoiceNumbers[$noteIndex] ?? '')));

                $note = $notesData[$noteIndex] ?? (count($notesData) === 1 ? $notesData[0] : null);
                $note = is_array($note) ? $note : null;
                $noteItems = ($note && isset($note['items']) && is_array($note['items'])) ? $note['items'] : [];

                $ledgerCandidates = $ledgerFallbackByReport[$reportId] ?? [];
                $ledgerInfo = null;
                if (!empty($ledgerCandidates)) {
                    $invoiceKey = $this->normalizeInvoiceKey($invoiceNo);
                    if ($invoiceKey !== '' && isset($ledgerCandidates[$invoiceKey])) {
                        $ledgerInfo = $ledgerCandidates[$invoiceKey];
                    } elseif (count($ledgerCandidates) === 1) {
                        $ledgerInfo = reset($ledgerCandidates);
                    } elseif ($invoiceNo === '') {
                        $ledgerList = array_values($ledgerCandidates);
                        $ledgerInfo = $ledgerList[$noteIndex] ?? ($ledgerList[0] ?? null);
                    }
                }
                if ($invoiceNo === '' && $ledgerInfo) {
                    $invoiceNo = trim((string) ($ledgerInfo['invoice_no'] ?? ''));
                }
                if ($invoiceNo === '') {
                    continue;
                }

                $resolvedCustomerId = $order && (int) ($order->customer_id ?? 0) > 0
                    ? (int) $order->customer_id
                    : (int) (($note['customer_id'] ?? 0) ?: ($ledgerInfo['customer_id'] ?? 0));

                $resolvedCustomerName = $order && trim((string) ($order->customer_name ?? '')) !== ''
                    ? trim((string) $order->customer_name)
                    : trim((string) (($note['customer_name'] ?? '') ?: ($ledgerInfo['customer_name'] ?? '')));

                if ($hasCustomerFilter && !in_array($resolvedCustomerId, $paymentCustomerIds, true)) {
                    continue;
                }

                $outputCustomerId = $resolvedCustomerId;
                if (in_array($resolvedCustomerId, self::SHOPEE_CUSTOMER_IDS, true)) {
                    $outputCustomerId = $hasCustomerFilter && $preferredShopeeCustomerId
                        ? (int) $preferredShopeeCustomerId
                        : 1029;
                    if ($outputCustomerId === 1029 && $resolvedCustomerId === 1433) {
                        $resolvedCustomerName = 'SHOPEE ONLINE BUYERS';
                    }
                }

                if ($search !== '' && !$isSourceSearch) {
                    $documentDate = $order->created_at ?? $report->created_at ?? null;
                    $displayDate = $documentDate ? date('m/d/Y', strtotime($documentDate)) : '';
                    $haystack = mb_strtolower($invoiceNo . '|' . $resolvedCustomerName . '|' . ($order->order_number ?? '') . '|' . ($documentDate ?? '') . '|' . $displayDate);
                    if (mb_strpos($haystack, $searchLower) === false) {
                        continue;
                    }
                }

                [$reportAmount] = $this->computeReportNoteAmount($note, $noteItems, $prices, $noteIndex, $productMap);

                $amount = 0.0;
                $authorityRank = 0;
                $salesOrderTotal = $order ? (float) ($order->total_amount ?? 0) : 0.0;
                $salesOrderItemTotal = $order ? (float) ($onlineOrderItemTotals[(int) $order->id] ?? 0) : 0.0;
                $ledgerAmount = (float) ($ledgerInfo['amount'] ?? 0);

                if ($order && $salesOrderTotal > 0) {
                    $amount = $salesOrderTotal;
                    $authorityRank = 4;
                } elseif ($order && $salesOrderItemTotal > 0) {
                    $amount = $salesOrderItemTotal;
                    $authorityRank = 3;
                } elseif ($reportAmount > 0) {
                    $amount = $reportAmount;
                    $authorityRank = 2;
                } elseif ($ledgerAmount > 0) {
                    $amount = $ledgerAmount;
                    $authorityRank = 1;
                }

                $rowKey = $this->normalizeInvoiceKey($invoiceNo);
                if ($rowKey === '') {
                    continue;
                }

                $candidateTimestamp = strtotime((string) ($order->updated_at ?? $order->created_at ?? $report->updated_at ?? $report->created_at ?? '1970-01-01')) ?: 0;
                if (isset($rows[$rowKey])) {
                    $existingRank = (int) ($rowAuthority[$rowKey] ?? 0);
                    $existingTimestamp = (int) ($rowTimestamp[$rowKey] ?? 0);
                    if ($authorityRank < $existingRank || ($authorityRank === $existingRank && $candidateTimestamp <= $existingTimestamp)) {
                        continue;
                    }
                }

                $rows[$rowKey] = (object) [
                    'source_type' => 'online_report',
                    'source_id' => $reportId,
                    'invoice_index' => $noteIndex,
                    'po_no' => $invoiceNo,
                    'sales_note_no' => null,
                    'sales_note_amount' => null,
                    'invoice_no' => $invoiceNo,
                    'customer_id' => $outputCustomerId,
                    'customer_name' => $resolvedCustomerName !== '' ? $resolvedCustomerName : '---',
                    'amount' => round($amount, 2),
                    'status' => $order->status ?? $report->status,
                    'created_at' => $order->created_at ?? $ledgerInfo['created_at'] ?? $report->created_at,
                    'updated_at' => $order->updated_at ?? $order->created_at ?? $report->updated_at ?? $report->created_at,
                    'order_date' => null,
                    'waybill_date' => null,
                ];
                $rowAuthority[$rowKey] = $authorityRank;
                $rowTimestamp[$rowKey] = $candidateTimestamp;
            }
        }

        return array_values($rows);
    }

    /**
     * Serve `/admin/payments/data` (and Regular/Special proxies) cleanly using
     * watermark-validated caching + indexed cold candidate discovery.
     *
     * @return array<string, mixed>
     */
    public function getActivePayorsData(Request $request): array
    {
        $indexSynced = $this->syncOnlineReportIndex();

        $page = max((int) $request->query('page', 1), 1);
        $perPage = 15;
        $activePayorSearch = mb_strtolower(trim((string) $request->query('search', '')));
        $today = now()->startOfDay();
        $todayString = $today->toDateString();

        $watermark = $this->computePaymentsWatermark($todayString);
        $pageCacheKey = 'w68_payments_page_v3_' . md5($watermark . '|' . $page . '|' . $perPage . '|' . $activePayorSearch);

        try {
            $cachedPage = Cache::get($pageCacheKey);
            if (is_array($cachedPage) && isset($cachedPage['payors'], $cachedPage['aging_stats'])) {
                return $cachedPage;
            }
        } catch (\Throwable $ignored) {
        }

        // Cache active candidates (with oldest_ymd) independently of pagination/search.
        $candidateCacheKey = 'w68_payments_candidates_v3_' . $watermark;
        $candidateData = null;
        try {
            $candidateData = Cache::get($candidateCacheKey);
        } catch (\Throwable $ignored) {
        }

        $returnMaps = null;
        if (!is_array($candidateData) || !isset($candidateData['payors'])) {
            $returnMaps = $this->loadReturnMaps();
            [$paidMap, $onlinePaidMap] = $this->loadAllSettlementMaps();

            $candidateData = $this->buildActiveCandidatesAndAging(
                $paidMap,
                $onlinePaidMap,
                $returnMaps['returnMap'],
                $returnMaps['onlineReturnMap'],
                $today,
                $indexSynced
            );

            try {
                Cache::put($candidateCacheKey, $candidateData, now()->addSeconds(180));
            } catch (\Throwable $ignored) {
            }
        }

        $activeCandidatePayors = $candidateData['payors'];

        if ($activePayorSearch !== '') {
            $activeCandidatePayors = array_values(array_filter(
                $activeCandidatePayors,
                static function (array $row) use ($activePayorSearch): bool {
                    $payorName = mb_strtolower(trim((string) ($row['name'] ?? '')));
                    return $payorName !== '' && mb_strpos($payorName, $activePayorSearch) !== false;
                }
            ));
        }

        $agingStats = $this->computeAgingStats($activeCandidatePayors, $today);

        $total = count($activeCandidatePayors);
        $lastPage = max((int) ceil($total / $perPage), 1);
        $page = min($page, $lastPage);
        $pageSlice = array_slice($activeCandidatePayors, ($page - 1) * $perPage, $perPage);
        $pageCustomerIds = array_values(array_map(static fn (array $r) => (int) $r['customer_id'], $pageSlice));

        if (empty($pageCustomerIds)) {
            $payload = [
                'success' => true,
                'payors' => [],
                'aging_stats' => $agingStats,
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
            ];
            try {
                Cache::put($pageCacheKey, $payload, now()->addSeconds(180));
            } catch (\Throwable $ignored) {
            }
            return $payload;
        }

        $sourceCustomerIds = $pageCustomerIds;
        if (in_array(1029, $sourceCustomerIds, true)) {
            $sourceCustomerIds[] = 1433;
        }
        if (in_array(1433, $sourceCustomerIds, true)) {
            $sourceCustomerIds[] = 1029;
        }
        $sourceCustomerIds = array_values(array_unique($sourceCustomerIds));

        $salesOrders = DB::connection('sales')->table('sales_orders as so')
            ->leftJoin('sales_notes as sn', 'sn.id', '=', 'so.sales_note_id')
            ->where('so.order_number', 'NOT LIKE', 'ONL-%')
            ->whereIn('so.customer_id', $sourceCustomerIds)
            ->where(function ($query) {
                $query->whereIn('so.status', ['Closed', 'Confirmed'])
                    ->orWhere('sn.status', 'Closed');
            })
            ->select(
                DB::raw("'sales_order' as source_type"),
                'so.id as source_id',
                'so.order_number as po_no',
                'sn.sales_number as sales_note_no',
                'sn.net_total as sales_note_amount',
                'sn.order_date',
                DB::raw("COALESCE(NULLIF(so.invoice_numbers, ''), so.order_number) as invoice_no"),
                'so.customer_id',
                'so.customer_name',
                'so.total_amount as amount',
                'so.status',
                'so.created_at',
                'so.updated_at',
                'so.waybill_date'
            )
            ->orderBy('so.id')
            ->get();

        $consignmentInvoices = DB::connection('sales')->table('consignment_invoices')
            ->whereIn('customer_id', $sourceCustomerIds)
            ->whereNotIn('status', ['Cancelled', 'Void'])
            ->select(
                DB::raw("'consignment_invoice' as source_type"),
                'id as source_id',
                DB::raw('invoice_number as po_no'),
                'invoice_number as invoice_no',
                'customer_id',
                'customer_name',
                'total_amount as amount',
                'status',
                'created_at',
                'updated_at',
                DB::raw('NULL as order_date'),
                DB::raw('NULL as waybill_date')
            )
            ->orderBy('id')
            ->get();

        $onlineInvoices = $this->buildPaymentOnlineInvoices($pageCustomerIds);

        // Reuse full settlement maps when cold-rebuilt; otherwise fetch scoped to this page's IDs.
        if (!isset($paidMap) || !isset($onlinePaidMap)) {
            [$paidMap, $onlinePaidMap] = $this->loadScopedSettlementMaps(
                $salesOrders,
                $consignmentInvoices,
                $onlineInvoices
            );
        }

        if ($returnMaps === null) {
            $returnMaps = $this->loadReturnMaps();
        }
        $returnMap = $returnMaps['returnMap'];
        $returnQtyMap = $returnMaps['returnQtyMap'];
        $onlineReturnMap = $returnMaps['onlineReturnMap'];
        $onlineReturnQtyMap = $returnMaps['onlineReturnQtyMap'];

        $allDocs = [];
        $docCustomerIds = [];
        foreach ([$salesOrders, $consignmentInvoices, $onlineInvoices] as $group) {
            foreach ($group as $doc) {
                $cid = (int) ($doc->customer_id ?? 0);
                if ($cid <= 0 || (float) ($doc->amount ?? 0) <= 0) {
                    continue;
                }
                $allDocs[] = $doc;
                $docCustomerIds[$cid] = true;
            }
        }

        $customerTermsMap = !empty($docCustomerIds)
            ? DB::connection('masterlist')->table('customers')
                ->whereIn('id', array_keys($docCustomerIds))
                ->pluck('terms', 'id')
                ->all()
            : [];

        $todayMidnightTs = $today->timestamp;
        $dayAgeCache = [];
        $docsByCustomer = [];

        foreach ($allDocs as $doc) {
            $isOnline = $doc->source_type === 'online_report';
            if ($isOnline) {
                $paidKey = 'online_report:' . $doc->source_id . ':' . $doc->invoice_no;
                $paidRow = $onlinePaidMap[$paidKey] ?? null;
            } else {
                $paidKey = $doc->source_type . ':' . $doc->source_id;
                $paidRow = $paidMap[$paidKey] ?? null;
            }

            $paid = $paidRow ? (float) $paidRow[0] : 0.0;
            $recordedAdjustment = $paidRow ? (float) $paidRow[1] : 0.0;
            $latestPayment = $paidRow ? $paidRow[2] : null;
            $amount = (float) $doc->amount;

            if ($paid >= $amount) {
                // Fully paid by cash: due_amount and remaining_return_adjustment are always 0.
                // Skip expensive return-token expansion and 4-date parsing across ~80k settled docs.
                $doc->paid_amount = $paid;
                $doc->recorded_adjustment = $recordedAdjustment;
                $doc->return_amount = 0.0;
                $doc->return_qty = 0;
                $doc->remaining_return_adjustment = 0.0;
                $doc->due_amount = 0.0;
                $doc->latest_payment_at = $latestPayment;
                $doc->effective_ymd = null;
                $doc->effective_ts = 0;
                $docsByCustomer[(int) $doc->customer_id][] = $doc;
                continue;
            }

            $activeReturnMap = $isOnline ? $onlineReturnMap : $returnMap;
            $activeReturnQtyMap = $isOnline ? $onlineReturnQtyMap : $returnQtyMap;

            [$returned, $returnedQty] = $this->sumDocReturnsFast(
                (string) ($doc->invoice_no ?? ''),
                (string) ($doc->po_no ?? ''),
                (string) ($doc->sales_note_no ?? ''),
                $activeReturnMap,
                $activeReturnQtyMap
            );

            $salesNoteAmount = (float) ($doc->sales_note_amount ?? 0);
            $effectiveAdjustment = max($returned, $recordedAdjustment);
            $remainingReturnAdjustment = min(max($returned - $recordedAdjustment, 0.0), max($amount - $paid, 0.0));
            $autoSettledByReturn = $returned > 0 && (
                $returned >= $amount
                || ($salesNoteAmount > 0 && $returned >= $salesNoteAmount)
                || $paid >= ($amount / 2)
            );

            $effectiveYmd = $this->earliestDateYmd(
                $doc->order_date ?? null,
                $doc->waybill_date ?? null,
                $doc->created_at ?? null,
                $doc->updated_at ?? null
            );

            $dueAmount = $isOnline
                ? max($amount - $paid - $returned, 0.0)
                : ($autoSettledByReturn ? 0.0 : max($amount - $paid - $effectiveAdjustment, 0.0));

            $doc->paid_amount = $paid;
            $doc->recorded_adjustment = $recordedAdjustment;
            $doc->return_amount = $returned;
            $doc->return_qty = $returnedQty;
            $doc->remaining_return_adjustment = $remainingReturnAdjustment;
            $doc->due_amount = $dueAmount;
            $doc->latest_payment_at = $latestPayment;
            $doc->effective_ymd = $effectiveYmd;
            $doc->effective_ts = $effectiveYmd !== null ? $this->ymdToMidnightTs($effectiveYmd) : 0;

            $docsByCustomer[(int) $doc->customer_id][] = $doc;
        }

        $payors = [];
        foreach ($docsByCustomer as $cid => $docs) {
            $unpaidDocs = [];
            $actionableDocs = [];
            $partialDocs = [];
            $paidDocs = [];

            foreach ($docs as $doc) {
                if ($doc->due_amount > 0) {
                    $unpaidDocs[] = $doc;
                }
                if ($doc->due_amount > 0 || (float) ($doc->remaining_return_adjustment ?? 0) > 0) {
                    $actionableDocs[] = $doc;
                }
                if ($doc->paid_amount > 0 && $doc->due_amount > 0) {
                    $partialDocs[] = $doc;
                }
                if ($doc->paid_amount > 0 && $doc->due_amount <= 0) {
                    $paidDocs[] = $doc;
                }
            }

            if (empty($actionableDocs)) {
                continue;
            }

            $first = $docs[0];

            // Latest actionable doc by effective timestamp (matches sortByDesc->first()).
            $latest = $actionableDocs[0];
            foreach ($actionableDocs as $ad) {
                $adTs = $ad->effective_raw_ts ?? $this->earliestRawTs(
                    $ad->order_date ?? null,
                    $ad->waybill_date ?? null,
                    $ad->created_at ?? null,
                    $ad->updated_at ?? null
                );
                $ad->effective_raw_ts = $adTs;
                $curTs = $latest->effective_raw_ts ?? $this->earliestRawTs(
                    $latest->order_date ?? null,
                    $latest->waybill_date ?? null,
                    $latest->created_at ?? null,
                    $latest->updated_at ?? null
                );
                $latest->effective_raw_ts = $curTs;
                if ($adTs > $curTs) {
                    $latest = $ad;
                }
            }

            $partialTodayCount = 0;
            $latestPartialPayment = null;
            foreach ($partialDocs as $pd) {
                if ($pd->latest_payment_at) {
                    if ($this->paymentDateYmd($pd->latest_payment_at) === $todayString) {
                        $partialTodayCount++;
                    }
                    if ($latestPartialPayment === null || strcmp((string) $pd->latest_payment_at, (string) $latestPartialPayment) > 0) {
                        $latestPartialPayment = $pd->latest_payment_at;
                    }
                }
            }

            $paidTodayCount = 0;
            $latestPaidPayment = null;
            foreach ($paidDocs as $pd) {
                if ($pd->latest_payment_at) {
                    if ($this->paymentDateYmd($pd->latest_payment_at) === $todayString) {
                        $paidTodayCount++;
                    }
                    if ($latestPaidPayment === null || strcmp((string) $pd->latest_payment_at, (string) $latestPaidPayment) > 0) {
                        $latestPaidPayment = $pd->latest_payment_at;
                    }
                }
            }

            $termsValue = $customerTermsMap[$cid] ?? null;
            $termsDays = is_numeric($termsValue) ? max((int) $termsValue, 0) : null;

            $overdueCount = 0;
            $oldestOverdueAgeDays = null;
            $oldestOverdueRawTs = PHP_INT_MAX;

            if ($termsDays !== null) {
                foreach ($unpaidDocs as $ud) {
                    if ($ud->effective_ymd === null) {
                        continue;
                    }
                    if (!isset($dayAgeCache[$ud->effective_ymd])) {
                        $dayAgeCache[$ud->effective_ymd] = Carbon::parse($ud->effective_ymd . ' 00:00:00')->diffInDays($today);
                    }
                    $ageDays = $dayAgeCache[$ud->effective_ymd];
                    if ($ageDays > $termsDays) {
                        $overdueCount++;
                        $rawTs = $ud->effective_raw_ts ?? $this->earliestRawTs(
                            $ud->order_date ?? null,
                            $ud->waybill_date ?? null,
                            $ud->created_at ?? null,
                            $ud->updated_at ?? null
                        );
                        if ($rawTs < $oldestOverdueRawTs) {
                            $oldestOverdueRawTs = $rawTs;
                            $oldestOverdueAgeDays = $ageDays;
                        }
                    }
                }
            }

            $poNumbers = [];
            $totalDue = 0.0;
            foreach ($actionableDocs as $ad) {
                $po = $ad->po_no ?? null;
                if ($po) {
                    $poNumbers[] = $po;
                }
            }
            $poNumbers = array_values(array_unique($poNumbers, SORT_REGULAR));
            foreach ($unpaidDocs as $ud) {
                $totalDue += $ud->due_amount;
            }

            $latestFormatted = null;
            if (!empty($latest->effective_ymd)) {
                $latestFormatted = str_replace('-', '/', $latest->effective_ymd);
            }

            $payors[] = [
                'customer_id' => $first->customer_id,
                'name' => $first->customer_name,
                'po_numbers' => $poNumbers,
                'invoice_count' => count($docs),
                'partial_count' => count($partialDocs),
                'partial_new_count' => $partialTodayCount,
                'partial_latest_date' => $latestPartialPayment ? $this->paymentDateYmd($latestPartialPayment) : null,
                'paid_count' => count($paidDocs),
                'paid_new_count' => $paidTodayCount,
                'paid_latest_date' => $latestPaidPayment ? $this->paymentDateYmd($latestPaidPayment) : null,
                'total_due' => $totalDue,
                'latest_date' => $latestFormatted,
                'terms_days' => $termsDays,
                'has_overdue' => $overdueCount > 0,
                'overdue_invoice_count' => $overdueCount,
                'oldest_overdue_days' => $oldestOverdueAgeDays,
                'oldest_overdue_by_days' => ($termsDays !== null && $oldestOverdueAgeDays !== null)
                    ? max($oldestOverdueAgeDays - $termsDays, 0)
                    : null,
            ];
        }

        usort($payors, static fn (array $a, array $b) => strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));

        $payload = [
            'success' => true,
            'payors' => $payors,
            'aging_stats' => $agingStats,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => $lastPage,
        ];

        try {
            Cache::put($pageCacheKey, $payload, now()->addSeconds(180));
        } catch (\Throwable $ignored) {
        }

        return $payload;
    }

    /**
     * Serve `/admin/payments/customer/{customerId}` (and Regular/Special proxies)
     * with scoped settlement lookups and indexed online report resolution.
     *
     * @return array<string, mixed>
     */
    public function getCustomerInvoicesData(int $customerId): array
    {
        $indexSynced = $this->syncOnlineReportIndex();

        $customer = DB::connection('masterlist')->table('customers')->where('id', $customerId)->first();
        if (!$customer) {
            $customer = DB::connection('sales')->table('sales_orders')
                ->where('customer_id', $customerId)
                ->select('customer_id as id', 'customer_name as name')
                ->first();
        }
        if (!$customer) {
            if ($indexSynced) {
                $onlineSlot = DB::connection('sales')->table(self::INDEX_TABLE)
                    ->where('note_customer_id', $customerId)
                    ->orderByDesc('report_created_at')
                    ->orderByDesc('report_id')
                    ->first(['note_customer_id', 'note_customer_name']);
                if ($onlineSlot) {
                    $customer = (object) [
                        'id' => $customerId,
                        'name' => trim((string) $onlineSlot->note_customer_name) ?: 'Online Buyer',
                    ];
                }
            } else {
                $onlineBuyer = DB::connection('sales')->table('online_reports')
                    ->where(function ($q) use ($customerId) {
                        $q->where('notes_data', 'LIKE', '%"customer_id":' . $customerId . ',%')
                            ->orWhere('notes_data', 'LIKE', '%"customer_id":' . $customerId . '}%');
                    })
                    ->orderBy('created_at', 'desc')
                    ->first();
                if ($onlineBuyer) {
                    $buyerNotes = json_decode($onlineBuyer->notes_data ?? '[]', true);
                    $buyerName = 'Online Buyer';
                    if (is_array($buyerNotes)) {
                        foreach ($buyerNotes as $buyerNote) {
                            if (is_array($buyerNote) && (int) ($buyerNote['customer_id'] ?? 0) === $customerId) {
                                $buyerName = (string) ($buyerNote['customer_name'] ?? 'Online Buyer');
                                break;
                            }
                        }
                    }
                    $customer = (object) ['id' => $customerId, 'name' => $buyerName];
                }
            }
        }
        if (!$customer) {
            throw new \Exception('Customer not found.');
        }

        $banks = DB::connection('masterlist')->table('customer_bank_accounts')
            ->where('customer_id', $customerId)
            ->orderBy('id')
            ->get();

        $salesOrders = DB::connection('sales')->table('sales_orders as so')
            ->leftJoin('sales_notes as sn', 'sn.id', '=', 'so.sales_note_id')
            ->where('so.customer_id', $customerId)
            ->where('so.order_number', 'NOT LIKE', 'ONL-%')
            ->where(function ($query) {
                $query->whereIn('so.status', ['Closed', 'Confirmed'])
                    ->orWhere('sn.status', 'Closed');
            })
            ->select(
                DB::raw("'sales_order' as source_type"),
                'so.id as source_id',
                'so.order_number as po_no',
                'sn.sales_number as sales_note_no',
                'sn.net_total as sales_note_amount',
                'sn.order_date',
                DB::raw("COALESCE(NULLIF(so.invoice_numbers, ''), so.order_number) as invoice_no"),
                'so.total_amount as amount',
                'so.status',
                'so.created_at',
                'so.updated_at',
                'so.waybill_date'
            )
            ->orderBy('so.id')
            ->get();

        $consignmentInvoices = DB::connection('sales')->table('consignment_invoices')
            ->where('customer_id', $customerId)
            ->whereNotIn('status', ['Cancelled', 'Void'])
            ->select(
                DB::raw("'consignment_invoice' as source_type"),
                'id as source_id',
                DB::raw('invoice_number as po_no'),
                'invoice_number as invoice_no',
                'total_amount as amount',
                'status',
                'created_at',
                'updated_at',
                DB::raw('NULL as order_date'),
                DB::raw('NULL as waybill_date')
            )
            ->orderBy('id')
            ->get();

        $onlineInvoices = $this->buildPaymentOnlineInvoices($customerId);

        [$paidMap, $onlinePaidMap] = $this->loadScopedSettlementMaps(
            $salesOrders,
            $consignmentInvoices,
            $onlineInvoices
        );

        $returnMaps = $this->loadReturnMaps();
        $returnMap = $returnMaps['returnMap'];
        $returnQtyMap = $returnMaps['returnQtyMap'];
        $onlineReturnMap = $returnMaps['onlineReturnMap'];
        $onlineReturnQtyMap = $returnMaps['onlineReturnQtyMap'];

        $termsDays = is_numeric($customer->terms ?? null) ? max((int) $customer->terms, 0) : null;
        $today = now()->startOfDay();
        $dayAgeCache = [];

        $invoices = [];
        foreach ([$salesOrders, $consignmentInvoices, $onlineInvoices] as $group) {
            foreach ($group as $doc) {
                $isOnline = $doc->source_type === 'online_report';
                $settlementRow = $isOnline
                    ? ($onlinePaidMap['online_report:' . $doc->source_id . ':' . $doc->invoice_no] ?? null)
                    : ($paidMap[$doc->source_type . ':' . $doc->source_id] ?? null);

                $paid = $settlementRow ? (float) $settlementRow[0] : 0.0;
                $recordedAdjustment = $settlementRow ? (float) $settlementRow[1] : 0.0;
                $amount = (float) ($doc->amount ?? 0);

                if ($paid >= $amount) {
                    continue;
                }

                $activeReturnMap = $isOnline ? $onlineReturnMap : $returnMap;
                $activeReturnQtyMap = $isOnline ? $onlineReturnQtyMap : $returnQtyMap;

                [$returned, $returnedQty] = $this->sumDocReturnsFast(
                    (string) ($doc->invoice_no ?? ''),
                    (string) ($doc->po_no ?? ''),
                    (string) ($doc->sales_note_no ?? ''),
                    $activeReturnMap,
                    $activeReturnQtyMap
                );

                $salesNoteAmount = (float) ($doc->sales_note_amount ?? 0);
                $effectiveAdjustment = max($returned, $recordedAdjustment);
                $remainingReturnAdjustment = min(max($returned - $recordedAdjustment, 0.0), max($amount - $paid, 0.0));
                $autoSettledByReturn = $returned > 0 && (
                    $returned >= $amount
                    || ($salesNoteAmount > 0 && $returned >= $salesNoteAmount)
                    || $paid >= ($amount / 2)
                );

                $due = $isOnline
                    ? max($amount - $paid - $returned, 0.0)
                    : ($autoSettledByReturn ? 0.0 : max($amount - $paid - $effectiveAdjustment, 0.0));

                if ($due <= 0 && $remainingReturnAdjustment <= 0) {
                    continue;
                }

                $effectiveYmd = $this->earliestDateYmd(
                    $doc->order_date ?? null,
                    $doc->waybill_date ?? null,
                    $doc->created_at ?? null,
                    $doc->updated_at ?? null
                );

                $invoiceYmd = null;
                if (!empty($doc->created_at)) {
                    $ts = strtotime((string) $doc->created_at);
                    if ($ts !== false) {
                        $invoiceYmd = date('Y-m-d', $ts);
                    }
                }

                $ageDays = null;
                if ($effectiveYmd !== null) {
                    if (!isset($dayAgeCache[$effectiveYmd])) {
                        $dayAgeCache[$effectiveYmd] = Carbon::parse($effectiveYmd . ' 00:00:00')->diffInDays($today);
                    }
                    $ageDays = $dayAgeCache[$effectiveYmd];
                }

                $hasExceededTerms = $termsDays !== null && $ageDays !== null && $ageDays > $termsDays;

                $invoices[] = [
                    'source_type' => $doc->source_type,
                    'source_id' => $doc->source_id,
                    'po_no' => $doc->po_no,
                    'invoice_no' => $doc->invoice_no,
                    'amount' => $amount,
                    'paid_to_date' => $paid,
                    'returned_amount' => $returned,
                    'returned_qty' => $returnedQty,
                    'adjustment' => $remainingReturnAdjustment,
                    'recorded_adjustment' => $recordedAdjustment,
                    'due' => $due,
                    'status' => $doc->status,
                    'date' => $invoiceYmd,
                    'invoice_date' => $invoiceYmd,
                    'aging_date' => $effectiveYmd,
                    'terms_days' => $termsDays,
                    'age_days' => $ageDays,
                    'has_exceeded_terms' => $hasExceededTerms,
                    'overdue_days' => $hasExceededTerms ? max($ageDays - $termsDays, 0) : 0,
                ];
            }
        }

        $maxNum = DB::connection('accounting')->table('process_payments')
            ->max(DB::raw('CAST(SUBSTRING(payment_no, 5) AS UNSIGNED)'));
        $paymentNo = 'PAY-' . str_pad(((int) $maxNum) + 1, 7, '0', STR_PAD_LEFT);

        return [
            'success' => true,
            'payment_no' => $paymentNo,
            'customer' => $customer,
            'banks' => $banks,
            'terms_days' => $termsDays,
            'invoices' => $invoices,
        ];
    }

    /**
     * Cache expensive notification read responses using lightweight DB watermarks.
     *
     * @return mixed
     */
    public function rememberOverdueNotifications(string $scope, int $ttlSeconds, callable $builder)
    {
        $this->ensurePerformanceSchema();
        $todayManila = now('Asia/Manila')->toDateString();

        $salesStats = DB::connection('sales')->selectOne(
            "SELECT
                (SELECT COALESCE(MAX(id),0) FROM `sales_orders`) AS so_m,
                (SELECT MAX(`updated_at`) FROM `sales_orders`) AS so_u,
                (SELECT COALESCE(MAX(id),0) FROM `sales_returns`) AS sr_m,
                (SELECT MAX(`updated_at`) FROM `sales_returns`) AS sr_u"
        );
        $ppiStats = DB::connection('accounting')->selectOne(
            "SELECT COALESCE(MAX(id),0) AS ppi_m, MAX(`updated_at`) AS ppi_u, COUNT(*) AS ppi_c FROM `process_payment_invoices`"
        );
        $custStats = DB::connection('masterlist')->selectOne(
            "SELECT MAX(`updated_at`) AS cust_u, COUNT(*) AS cust_c FROM `customers`"
        );

        $key = 'w68_notif_v2_' . $scope . '_' . md5(json_encode([
            $todayManila,
            (int) ($salesStats->so_m ?? 0),
            (string) ($salesStats->so_u ?? ''),
            (int) ($salesStats->sr_m ?? 0),
            (string) ($salesStats->sr_u ?? ''),
            (int) ($ppiStats->ppi_m ?? 0),
            (string) ($ppiStats->ppi_u ?? ''),
            (int) ($ppiStats->ppi_c ?? 0),
            (string) ($custStats->cust_u ?? ''),
            (int) ($custStats->cust_c ?? 0),
            (int) Cache::get(self::VERSION_CACHE_KEY, 1),
        ]));

        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        // Normalize Collections/Carbon objects to plain JSON arrays before caching
        // because Cache store deserialization rejects arbitrary classes on read.
        $payload = json_decode(json_encode($builder(), JSON_UNESCAPED_SLASHES), true);
        Cache::put($key, $payload, now()->addSeconds($ttlSeconds));
        return $payload;
    }

    /**
     * Cache rush-order notifications against `sales_notes` watermark.
     *
     * @return mixed
     */
    public function rememberRushNotifications(int $ttlSeconds, callable $builder)
    {
        $this->ensurePerformanceSchema();
        $snStats = DB::connection('sales')->selectOne(
            "SELECT COALESCE(MAX(id),0) AS m, MAX(`updated_at`) AS u, COUNT(*) AS c FROM `sales_notes`"
        );
        $key = 'w68_notif_rush_v2_' . md5(json_encode([
            now()->toDateString(),
            (int) ($snStats->m ?? 0),
            (string) ($snStats->u ?? ''),
            (int) ($snStats->c ?? 0),
        ]));

        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $payload = json_decode(json_encode($builder(), JSON_UNESCAPED_SLASHES), true);
        Cache::put($key, $payload, now()->addSeconds($ttlSeconds));
        return $payload;
    }

    /**
     * Compute composite DB watermark for Payments read caching.
     */
    private function computePaymentsWatermark(string $todayString): string
    {
        $salesRows = DB::connection('sales')->select(
            "SELECT 'so' AS k, COUNT(*) AS c, COALESCE(MAX(id),0) AS m, COALESCE(MAX(`updated_at`),'') AS u FROM `sales_orders`
             UNION ALL
             SELECT 'sn', COUNT(*), COALESCE(MAX(id),0), COALESCE(MAX(`updated_at`),'') FROM `sales_notes`
             UNION ALL
             SELECT 'ci', COUNT(*), COALESCE(MAX(id),0), COALESCE(MAX(`updated_at`),'') FROM `consignment_invoices`
             UNION ALL
             SELECT 'or', COUNT(*), COALESCE(MAX(id),0), COALESCE(MAX(`updated_at`),'') FROM `online_reports`
             UNION ALL
             SELECT 'sr', COUNT(*), COALESCE(MAX(id),0), COALESCE(MAX(`updated_at`),'') FROM `sales_returns`"
        );

        $ppi = DB::connection('accounting')->selectOne(
            "SELECT COUNT(*) AS c, COALESCE(MAX(id),0) AS m, COALESCE(MAX(`updated_at`),'') AS u FROM `process_payment_invoices`"
        );
        $cust = DB::connection('masterlist')->selectOne(
            "SELECT COUNT(*) AS c, COALESCE(MAX(id),0) AS m, COALESCE(MAX(`updated_at`),'') AS u FROM `customers`"
        );

        $parts = [$todayString, 'v' . (int) Cache::get(self::VERSION_CACHE_KEY, 1)];
        foreach ($salesRows as $sr) {
            $parts[] = "{$sr->k}:{$sr->c}:{$sr->m}:{$sr->u}";
        }
        $parts[] = "ppi:{$ppi->c}:{$ppi->m}:{$ppi->u}";
        $parts[] = "cu:{$cust->c}:{$cust->m}:{$cust->u}";

        return md5(implode('|', $parts));
    }

    /**
     * Build active payor candidates + 30/60/90/120/150 aging stats using indexed data
     * and skipping expensive return/date work on settled orders.
     *
     * @return array{payors: array<int, array<string, mixed>>, aging_stats: array<string, int>}
     */
    private function buildActiveCandidatesAndAging(
        array $paidMap,
        array $onlinePaidMap,
        array $returnMap,
        array $onlineReturnMap,
        Carbon $today,
        bool $indexSynced
    ): array {
        $activeCandidatePayors = [];
        $dayAgeCache = [];

        $registerCandidate = static function ($customerId, $customerName, ?string $effectiveYmd) use (&$activeCandidatePayors): void {
            $cid = in_array((int) $customerId, self::SHOPEE_CUSTOMER_IDS, true) ? 1029 : (int) $customerId;
            if ($cid <= 0) {
                return;
            }

            $name = trim((string) $customerName);
            if ($cid === 1029 && ($name === '' || stripos($name, 'shop') !== false)) {
                $name = 'SHOPEE ONLINE BUYERS';
            }

            if (!isset($activeCandidatePayors[$cid])) {
                $activeCandidatePayors[$cid] = [
                    'customer_id' => $cid,
                    'name' => $name,
                    'oldest_ymd' => $effectiveYmd,
                ];
                return;
            }

            if ($activeCandidatePayors[$cid]['name'] === '' && $name !== '') {
                $activeCandidatePayors[$cid]['name'] = $name;
            }
            if ($effectiveYmd !== null) {
                $curOldest = $activeCandidatePayors[$cid]['oldest_ymd'];
                if ($curOldest === null || strcmp($effectiveYmd, $curOldest) < 0) {
                    $activeCandidatePayors[$cid]['oldest_ymd'] = $effectiveYmd;
                }
            }
        };

        $salesPdo = DB::connection('sales')->getPdo();

        // 1. LOCAL Sales Orders.
        $localStmt = $salesPdo->query(
            "SELECT so.id, so.order_number, sn.sales_number, sn.net_total, sn.order_date,
                    COALESCE(NULLIF(so.invoice_numbers, ''), so.order_number) AS invoice_no,
                    so.customer_id, so.customer_name, so.total_amount, so.created_at, so.updated_at, so.waybill_date
             FROM sales_orders so
             LEFT JOIN sales_notes sn ON sn.id = so.sales_note_id
             WHERE so.order_number NOT LIKE 'ONL-%'
               AND (so.status IN ('Closed', 'Confirmed') OR sn.status = 'Closed')
               AND so.customer_id IS NOT NULL"
        );
        while ($row = $localStmt->fetch(PDO::FETCH_NUM)) {
            $sourceId = (int) $row[0];
            $amount = (float) ($row[8] ?? 0);
            if ($amount <= 0) {
                continue;
            }

            $paidRow = $paidMap['sales_order:' . $sourceId] ?? null;
            $paid = $paidRow ? (float) $paidRow[0] : 0.0;
            // When paid >= amount, both due and remainingReturnAdjustment evaluate to 0.
            if ($paid >= $amount) {
                continue;
            }

            $recordedAdjustment = $paidRow ? (float) $paidRow[1] : 0.0;
            $returned = $this->sumAmountReturnsFast((string) ($row[5] ?? ''), (string) ($row[1] ?? ''), (string) ($row[2] ?? ''), $returnMap);
            $salesNoteAmount = (float) ($row[3] ?? 0);
            $effectiveAdjustment = max($returned, $recordedAdjustment);
            $remainingReturnAdjustment = min(max($returned - $recordedAdjustment, 0.0), max($amount - $paid, 0.0));
            $autoSettledByReturn = $returned > 0 && (
                $returned >= $amount
                || ($salesNoteAmount > 0 && $returned >= $salesNoteAmount)
                || $paid >= ($amount / 2)
            );
            $due = $autoSettledByReturn ? 0.0 : max($amount - $paid - $effectiveAdjustment, 0.0);
            if ($due <= 0 && $remainingReturnAdjustment <= 0) {
                continue;
            }

            $effectiveYmd = $this->earliestDateYmd($row[4], $row[11], $row[9], $row[10]);
            $registerCandidate($row[6], $row[7], $effectiveYmd);
        }

        // 2. Consignment Invoices.
        $consStmt = $salesPdo->query(
            "SELECT id, invoice_number, customer_id, customer_name, total_amount, created_at, updated_at
             FROM consignment_invoices
             WHERE status NOT IN ('Cancelled', 'Void') AND customer_id IS NOT NULL"
        );
        while ($row = $consStmt->fetch(PDO::FETCH_NUM)) {
            $sourceId = (int) $row[0];
            $amount = (float) ($row[4] ?? 0);
            if ($amount <= 0) {
                continue;
            }
            $paidRow = $paidMap['consignment_invoice:' . $sourceId] ?? null;
            $paid = $paidRow ? (float) $paidRow[0] : 0.0;
            if ($paid >= $amount) {
                continue;
            }

            $recordedAdjustment = $paidRow ? (float) $paidRow[1] : 0.0;
            $returned = $this->sumAmountReturnsFast((string) ($row[1] ?? ''), '', '', $returnMap);
            $effectiveAdjustment = max($returned, $recordedAdjustment);
            $remainingReturnAdjustment = min(max($returned - $recordedAdjustment, 0.0), max($amount - $paid, 0.0));
            $due = max($amount - $paid - $effectiveAdjustment, 0.0);
            if ($due <= 0 && $remainingReturnAdjustment <= 0) {
                continue;
            }

            $effectiveYmd = $this->earliestDateYmd($row[5], $row[6]);
            $registerCandidate($row[2], $row[3], $effectiveYmd);
        }

        // 3. Finalized ONL-% Sales Orders + coverage tracking.
        $modernOnlineInvoiceCoverage = [];
        $onlStmt = $salesPdo->query(
            "SELECT order_number, customer_id, customer_name, invoice_numbers, total_amount, created_at, updated_at
             FROM sales_orders
             WHERE order_number LIKE 'ONL-%' AND status IN ('Confirmed', 'Closed') AND customer_id IS NOT NULL"
        );
        while ($row = $onlStmt->fetch(PDO::FETCH_NUM)) {
            if (!preg_match('/^ONL-(\d+)-(\d+)/', (string) $row[0], $m)) {
                continue;
            }
            $reportId = (int) $m[1];
            $invoiceValues = $this->parseInvoiceValues($row[3]);

            foreach ($invoiceValues as $invoiceValue) {
                $normalizedInvoice = $this->normalizeInvoiceKey($invoiceValue);
                if ($normalizedInvoice !== '') {
                    $modernOnlineInvoiceCoverage[$reportId][$normalizedInvoice] = true;
                }
            }

            $amount = (float) ($row[4] ?? 0);
            $isActionable = $amount <= 0 || empty($invoiceValues);
            if (!$isActionable) {
                $paid = 0.0;
                $recordedAdjustment = 0.0;
                foreach ($invoiceValues as $invoiceValue) {
                    $inv = trim((string) $invoiceValue);
                    if ($inv === '') {
                        continue;
                    }
                    $paidRow = $onlinePaidMap['online_report:' . $reportId . ':' . $inv] ?? null;
                    if ($paidRow) {
                        $paid += (float) $paidRow[0];
                        $recordedAdjustment += (float) $paidRow[1];
                    }
                }
                if ($paid >= $amount) {
                    continue;
                }
                $returned = $this->sumAmountReturnsListFast($invoiceValues, $onlineReturnMap);
                $due = max($amount - $paid - $returned, 0.0);
                $remainingReturnAdjustment = min(max($returned - $recordedAdjustment, 0.0), max($amount - $paid, 0.0));
                $isActionable = $due > 0 || $remainingReturnAdjustment > 0;
            }

            if ($isActionable) {
                $effectiveYmd = $this->earliestDateYmd($row[5], $row[6]);
                $registerCandidate($row[1], $row[2], $effectiveYmd);
            }
        }

        // 4. Online Report uncovered fallback discovery using indexed table (0 JSON decodes).
        if ($indexSynced) {
            $idxStmt = $salesPdo->query(
                "SELECT report_id, note_customer_id, note_customer_name, candidate_invoice_no, candidate_normalized_invoice,
                        candidate_amount, report_created_at, report_updated_at
                 FROM `" . self::INDEX_TABLE . "`
                 WHERE note_customer_id > 0"
            );
            while ($row = $idxStmt->fetch(PDO::FETCH_NUM)) {
                $reportId = (int) $row[0];
                $normInv = (string) ($row[4] ?? '');
                if ($normInv !== '' && isset($modernOnlineInvoiceCoverage[$reportId][$normInv])) {
                    continue;
                }

                $amount = (float) ($row[5] ?? 0);
                $invNo = (string) ($row[3] ?? '');
                $isActionable = $amount <= 0 || $invNo === '';

                if (!$isActionable) {
                    $paidRow = $onlinePaidMap['online_report:' . $reportId . ':' . $invNo] ?? null;
                    $paid = $paidRow ? (float) $paidRow[0] : 0.0;
                    if ($paid >= $amount) {
                        continue;
                    }
                    $recordedAdjustment = $paidRow ? (float) $paidRow[1] : 0.0;
                    $returned = $this->sumAmountReturnsFast($invNo, '', '', $onlineReturnMap);
                    $due = max($amount - $paid - $returned, 0.0);
                    $remainingReturnAdjustment = min(max($returned - $recordedAdjustment, 0.0), max($amount - $paid, 0.0));
                    $isActionable = $due > 0 || $remainingReturnAdjustment > 0;
                }

                if ($isActionable) {
                    $effectiveYmd = $this->earliestDateYmd($row[6], $row[7]);
                    $registerCandidate($row[1], $row[2], $effectiveYmd);
                }
            }
        } else {
            // Fallback if index table could not be created.
            $repStmt = $salesPdo->query("SELECT id, invoice_numbers, notes_data, created_at, updated_at FROM online_reports WHERE status IN ('generated','migrated')");
            while ($r = $repStmt->fetch(PDO::FETCH_NUM)) {
                $reportId = (int) $r[0];
                $invoiceValues = $this->parseInvoiceValues($r[1]);
                $notes = json_decode((string) ($r[2] ?? '[]'), true);
                if (!is_array($notes)) {
                    continue;
                }
                foreach ($notes as $idx => $note) {
                    if (!is_array($note)) {
                        continue;
                    }
                    $cid = (int) ($note['customer_id'] ?? 0);
                    if ($cid <= 0) {
                        continue;
                    }
                    $inv = trim((string) ($note['invoice_no'] ?? $note['invoice_number'] ?? ($invoiceValues[$idx] ?? '')));
                    $norm = $this->normalizeInvoiceKey($inv);
                    if ($norm !== '' && isset($modernOnlineInvoiceCoverage[$reportId][$norm])) {
                        continue;
                    }
                    $amt = (float) ($note['net_total'] ?? 0);
                    if ($amt <= 0 && isset($note['items']) && is_array($note['items'])) {
                        foreach ($note['items'] as $it) {
                            if (is_array($it)) {
                                $amt += (float) ($it['subtotal'] ?? 0);
                            }
                        }
                    }
                    $isActionable = $amt <= 0 || $inv === '';
                    if (!$isActionable) {
                        $paidRow = $onlinePaidMap['online_report:' . $reportId . ':' . $inv] ?? null;
                        $paid = $paidRow ? (float) $paidRow[0] : 0.0;
                        if ($paid >= $amt) {
                            continue;
                        }
                        $recAdj = $paidRow ? (float) $paidRow[1] : 0.0;
                        $ret = $this->sumAmountReturnsFast($inv, '', '', $onlineReturnMap);
                        $due = max($amt - $paid - $ret, 0.0);
                        $remAdj = min(max($ret - $recAdj, 0.0), max($amt - $paid, 0.0));
                        $isActionable = $due > 0 || $remAdj > 0;
                    }
                    if ($isActionable) {
                        $cname = trim((string) (($note['customer_name'] ?? '') ?: ($note['customer'] ?? '')));
                        $registerCandidate($cid, $cname, $this->earliestDateYmd($r[3], $r[4]));
                    }
                }
            }
        }

        // Fill missing names from masterlist.customers.
        $missingNameIds = [];
        foreach ($activeCandidatePayors as $cid => $candidate) {
            if (trim((string) $candidate['name']) === '') {
                $missingNameIds[] = $cid;
            }
        }
        if (!empty($missingNameIds)) {
            $masterNames = DB::connection('masterlist')->table('customers')
                ->whereIn('id', $missingNameIds)
                ->pluck('name', 'id');
            foreach ($missingNameIds as $cid) {
                $activeCandidatePayors[$cid]['name'] = trim((string) ($masterNames[$cid] ?? '')) ?: ('Customer #' . $cid);
            }
        }

        $payorsList = array_values($activeCandidatePayors);
        usort($payorsList, static function (array $a, array $b): int {
            return strcmp(mb_strtolower((string) ($a['name'] ?? '')), mb_strtolower((string) ($b['name'] ?? '')));
        });

        return [
            'payors' => $payorsList,
        ];
    }

    /**
     * Compute 30/60/90/120/150 aging bucket counts for the matching payors list.
     *
     * @param array<int, array<string, mixed>> $payorsList
     * @return array<string, int>
     */
    private function computeAgingStats(array $payorsList, Carbon $today): array
    {
        $dayAgeCache = [];
        $agingStats = ['30' => 0, '60' => 0, '90' => 0, '120' => 0, '150' => 0];
        foreach ($payorsList as $candidate) {
            $oldestYmd = $candidate['oldest_ymd'] ?? null;
            if ($oldestYmd !== null) {
                if (!isset($dayAgeCache[$oldestYmd])) {
                    $dayAgeCache[$oldestYmd] = Carbon::parse($oldestYmd . ' 00:00:00')->diffInDays($today);
                }
                $ageDays = $dayAgeCache[$oldestYmd];
            } else {
                $ageDays = 0;
            }

            $bucket = match (true) {
                $ageDays <= 31 => '30',
                $ageDays <= 61 => '60',
                $ageDays <= 91 => '90',
                $ageDays <= 121 => '120',
                default => '150',
            };
            $agingStats[$bucket]++;
        }

        return $agingStats;
    }

    /**
     * Load all process_payment_invoices aggregates once via single-pass PDO streaming
     * (nearly 7x faster than InnoDB GROUP BY temp-tables on prefixed invoice_no index).
     *
     * @return array{0: array<string, array{0: float, 1: float, 2: ?string}>, 1: array<string, array{0: float, 1: float, 2: ?string}>}
     */
    private function loadAllSettlementMaps(): array
    {
        $pdo = DB::connection('accounting')->getPdo();
        $paidMap = [];
        $onlinePaidMap = [];

        $stmt = $pdo->query(
            "SELECT source_type, source_id, invoice_no, paid_amount, adjustment, created_at
             FROM process_payment_invoices"
        );

        while ($r = $stmt->fetch(PDO::FETCH_NUM)) {
            $paid = (float) $r[3];
            $adj = (float) $r[4];
            $createdAt = $r[5];

            if ($r[0] === 'online_report') {
                $k = 'online_report:' . $r[1] . ':' . $r[2];
                if (!isset($onlinePaidMap[$k])) {
                    $onlinePaidMap[$k] = [$paid, $adj, $createdAt];
                } else {
                    $onlinePaidMap[$k][0] += $paid;
                    $onlinePaidMap[$k][1] += $adj;
                    if ($createdAt !== null && ($onlinePaidMap[$k][2] === null || strcmp((string) $createdAt, (string) $onlinePaidMap[$k][2]) > 0)) {
                        $onlinePaidMap[$k][2] = $createdAt;
                    }
                }
            } else {
                $k = $r[0] . ':' . $r[1];
                if (!isset($paidMap[$k])) {
                    $paidMap[$k] = [$paid, $adj, $createdAt];
                } else {
                    $paidMap[$k][0] += $paid;
                    $paidMap[$k][1] += $adj;
                    if ($createdAt !== null && ($paidMap[$k][2] === null || strcmp((string) $createdAt, (string) $paidMap[$k][2]) > 0)) {
                        $paidMap[$k][2] = $createdAt;
                    }
                }
            }
        }

        // Round summed decimals to 2 places to match MySQL SUM(DECIMAL(15,2))
        // and eliminate IEEE 754 drift (e.g. 20000.00 + 20914.37 = 40914.369999999995).
        foreach ($paidMap as &$entry) {
            $entry[0] = round($entry[0], 2);
            $entry[1] = round($entry[1], 2);
        }
        unset($entry);
        foreach ($onlinePaidMap as &$entry) {
            $entry[0] = round($entry[0], 2);
            $entry[1] = round($entry[1], 2);
        }
        unset($entry);

        return [$paidMap, $onlinePaidMap];
    }

    /**
     * Load process_payment_invoices aggregates scoped to a single page or customer's documents.
     *
     * @return array{0: array<string, array{0: float, 1: float, 2: ?string}>, 1: array<string, array{0: float, 1: float, 2: ?string}>}
     */
    private function loadScopedSettlementMaps($salesOrders, $consignmentInvoices, $onlineInvoices): array
    {
        $soIds = [];
        foreach ($salesOrders as $so) {
            $soIds[(int) $so->source_id] = true;
        }
        $ciIds = [];
        foreach ($consignmentInvoices as $ci) {
            $ciIds[(int) $ci->source_id] = true;
        }
        $orIds = [];
        foreach ($onlineInvoices as $oi) {
            $orIds[(int) $oi->source_id] = true;
        }

        if (count($orIds) > 5000) {
            // High-volume accounts (e.g. legacy cid=1) stream once in PHP directly (~828ms vs 6s SQL GROUP BY).
            return $this->loadAllSettlementMaps();
        }

        $pdo = DB::connection('accounting')->getPdo();
        $paidMap = [];
        $onlinePaidMap = [];

        $fetchBySourceIds = static function (string $sourceType, array $ids) use ($pdo, &$paidMap): void {
            foreach (array_chunk($ids, 1000) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '?'));
                $stmt = $pdo->prepare(
                    "SELECT source_id, SUM(paid_amount), SUM(adjustment), MAX(created_at)
                     FROM process_payment_invoices
                     WHERE source_type = ? AND source_id IN ({$placeholders})
                     GROUP BY source_id"
                );
                $stmt->execute(array_merge([$sourceType], $chunk));
                while ($r = $stmt->fetch(PDO::FETCH_NUM)) {
                    $paidMap[$sourceType . ':' . $r[0]] = [(float) $r[1], (float) $r[2], $r[3]];
                }
            }
        };

        if (!empty($soIds)) {
            $fetchBySourceIds('sales_order', array_keys($soIds));
        }
        if (!empty($ciIds)) {
            $fetchBySourceIds('consignment_invoice', array_keys($ciIds));
        }

        if (!empty($orIds)) {
            foreach (array_chunk(array_keys($orIds), 1000) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '?'));
                $stmt = $pdo->prepare(
                    "SELECT source_id, invoice_no, SUM(paid_amount), SUM(adjustment), MAX(created_at)
                     FROM process_payment_invoices
                     WHERE source_type = 'online_report' AND source_id IN ({$placeholders})
                     GROUP BY source_id, invoice_no"
                );
                $stmt->execute($chunk);
                while ($r = $stmt->fetch(PDO::FETCH_NUM)) {
                    $onlinePaidMap['online_report:' . $r[0] . ':' . $r[1]] = [(float) $r[2], (float) $r[3], $r[4]];
                }
            }
        }

        return [$paidMap, $onlinePaidMap];
    }

    /**
     * Load normalized return lookup maps, cached by sales_returns watermark.
     *
     * @return array{returnMap: array<string, float>, returnQtyMap: array<string, int>, onlineReturnMap: array<string, float>, onlineReturnQtyMap: array<string, int>}
     */
    private function loadReturnMaps(): array
    {
        $srStats = DB::connection('sales')->selectOne(
            "SELECT COUNT(*) AS c, COALESCE(MAX(id),0) AS m, COALESCE(MAX(`updated_at`),'') AS u FROM `sales_returns`"
        );
        $cacheKey = 'w68_payments_return_maps_v1_' . md5("{$srStats->c}:{$srStats->m}:{$srStats->u}");

        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && isset($cached['returnMap'], $cached['onlineReturnMap'])) {
                return $cached;
            }
        } catch (\Throwable $ignored) {
        }

        $rawReturnRows = DB::connection('sales')->table('sales_returns as sr')
            ->join('sales_return_items as sri', 'sri.sales_return_id', '=', 'sr.id')
            ->whereNotNull('sr.invoice_no')
            ->whereRaw("UPPER(TRIM(COALESCE(sr.status, ''))) NOT IN ('CANCELLED', 'VOID')")
            ->select(
                'sr.invoice_no',
                'sr.status',
                DB::raw('SUM(COALESCE(sri.return_amount, sri.subtotal, 0)) as return_total'),
                DB::raw('SUM(sri.quantity) as return_qty')
            )
            ->groupBy('sr.invoice_no', 'sr.status')
            ->get();

        $returnMap = [];
        $returnQtyMap = [];
        $onlineReturnMap = [];
        $onlineReturnQtyMap = [];

        foreach ($rawReturnRows as $row) {
            $rawInvoice = (string) ($row->invoice_no ?? '');
            $total = (float) ($row->return_total ?? 0);
            if ($rawInvoice === '' || $total <= 0) {
                continue;
            }
            $qty = (int) ($row->return_qty ?? 0);
            $isCompletedReturn = strtoupper(trim((string) ($row->status ?? ''))) === 'COMPLETED';

            $keys = $this->expandInvoiceTokens($rawInvoice);
            foreach ($keys as $k) {
                $returnMap[$k] = (float) ($returnMap[$k] ?? 0) + $total;
                $returnQtyMap[$k] = (int) ($returnQtyMap[$k] ?? 0) + $qty;

                if ($isCompletedReturn) {
                    $onlineReturnMap[$k] = (float) ($onlineReturnMap[$k] ?? 0) + $total;
                    $onlineReturnQtyMap[$k] = (int) ($onlineReturnQtyMap[$k] ?? 0) + $qty;
                }
            }
        }

        $result = [
            'returnMap' => $returnMap,
            'returnQtyMap' => $returnQtyMap,
            'onlineReturnMap' => $onlineReturnMap,
            'onlineReturnQtyMap' => $onlineReturnQtyMap,
        ];

        try {
            Cache::put($cacheKey, $result, now()->addMinutes(5));
        } catch (\Throwable $ignored) {
        }

        return $result;
    }

    /**
     * Expand invoice string tokens identically to legacy return matching without Collection churn.
     *
     * @return array<int, string>
     */
    private function expandInvoiceTokens(string $raw): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return [];
        }

        $direct = $this->normalizeInvoiceKey($trimmed);
        $hasDelims = strpbrk($trimmed, ",/ \t\r\n") !== false;
        $hasSn = stripos($trimmed, 'SN-') !== false;

        if (!$hasDelims && !$hasSn) {
            return $direct !== '' ? [$direct] : [];
        }

        $seen = [];
        if ($direct !== '') {
            $seen[$direct] = true;
        }
        if ($hasDelims) {
            foreach (preg_split('/[,\s\/]+/', $trimmed) ?: [] as $token) {
                $norm = $this->normalizeInvoiceKey($token);
                if ($norm !== '') {
                    $seen[$norm] = true;
                }
            }
        }
        if ($hasSn && preg_match_all('/SN-\d+/i', $trimmed, $m) && !empty($m[0])) {
            foreach ($m[0] as $sn) {
                $norm = $this->normalizeInvoiceKey($sn);
                if ($norm !== '') {
                    $seen[$norm] = true;
                }
            }
        }

        return array_keys($seen);
    }

    private function sumAmountReturnsFast(string $invNo, string $poNo, string $snNo, array $map): float
    {
        $seen = [];
        foreach ([$invNo, $poNo, $snNo] as $val) {
            if ($val === '') {
                continue;
            }
            foreach ($this->expandInvoiceTokens($val) as $k) {
                $seen[$k] = true;
            }
        }
        $sum = 0.0;
        foreach ($seen as $k => $_) {
            if (isset($map[$k])) {
                $sum += (float) $map[$k];
            }
        }
        return $sum;
    }

    private function sumAmountReturnsListFast(array $values, array $map): float
    {
        $seen = [];
        foreach ($values as $val) {
            $str = (string) $val;
            if ($str === '') {
                continue;
            }
            foreach ($this->expandInvoiceTokens($str) as $k) {
                $seen[$k] = true;
            }
        }
        $sum = 0.0;
        foreach ($seen as $k => $_) {
            if (isset($map[$k])) {
                $sum += (float) $map[$k];
            }
        }
        return $sum;
    }

    /**
     * Match legacy document-side return lookup: split invoice_no on commas only
     * and include whole normalized po_no and sales_note_no keys.
     *
     * @return array{0: float, 1: int}
     */
    private function sumDocReturnsFast(string $invNo, string $poNo, string $snNo, array $amountMap, array $qtyMap): array
    {
        $seen = [];
        if ($invNo !== '') {
            foreach (explode(',', $invNo) as $part) {
                $k = $this->normalizeInvoiceKey($part);
                if ($k !== '') {
                    $seen[$k] = true;
                }
            }
        }
        if ($poNo !== '') {
            $k = $this->normalizeInvoiceKey($poNo);
            if ($k !== '') {
                $seen[$k] = true;
            }
        }
        if ($snNo !== '') {
            $k = $this->normalizeInvoiceKey($snNo);
            if ($k !== '') {
                $seen[$k] = true;
            }
        }
        $sumAmt = 0.0;
        $sumQty = 0;
        foreach ($seen as $k => $_) {
            if (isset($amountMap[$k])) {
                $sumAmt += (float) $amountMap[$k];
            }
            if (isset($qtyMap[$k])) {
                $sumQty += (int) $qtyMap[$k];
            }
        }
        return [$sumAmt, $sumQty];
    }

    private function normalizeInvoiceKey($value): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', trim((string) $value)));
    }

    /**
     * @return array<int, string>
     */
    private function parseInvoiceValues($value): array
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $v) {
                $t = trim((string) $v);
                if ($t !== '') {
                    $out[] = $t;
                }
            }
            return $out;
        }

        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $out = [];
            foreach ($decoded as $v) {
                $t = trim((string) $v);
                if ($t !== '') {
                    $out[] = $t;
                }
            }
            return $out;
        }

        $out = [];
        foreach (explode(',', $raw) as $v) {
            $t = trim((string) $v);
            if ($t !== '') {
                $out[] = $t;
            }
        }
        return $out;
    }

    /**
     * Pick earliest non-empty date string formatted as Y-m-d without allocating Carbon instances.
     */
    private function earliestDateYmd(?string ...$candidates): ?string
    {
        $minTs = null;
        foreach ($candidates as $raw) {
            if ($raw === null || $raw === '') {
                continue;
            }
            $trimmed = trim($raw);
            if ($trimmed === '') {
                continue;
            }
            $ts = strtotime($trimmed);
            if ($ts === false) {
                continue;
            }
            if ($minTs === null || $ts < $minTs) {
                $minTs = $ts;
            }
        }

        return $minTs !== null ? date('Y-m-d', $minTs) : null;
    }

    private function earliestRawTs(?string ...$candidates): int
    {
        $minTs = null;
        foreach ($candidates as $raw) {
            if ($raw === null || $raw === '') {
                continue;
            }
            $trimmed = trim($raw);
            if ($trimmed === '') {
                continue;
            }
            $ts = strtotime($trimmed);
            if ($ts === false) {
                continue;
            }
            if ($minTs === null || $ts < $minTs) {
                $minTs = $ts;
            }
        }

        return $minTs ?? 0;
    }

    private function ymdToMidnightTs(string $ymd): int
    {
        return strtotime($ymd . ' 00:00:00') ?: 0;
    }

    private function paymentDateYmd(?string $raw): string
    {
        $str = trim((string) ($raw ?? ''));
        if ($str === '') {
            return '';
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $str, $m)) {
            return $m[1];
        }
        $ts = strtotime($str);
        return $ts !== false ? date('Y-m-d', $ts) : $str;
    }
}
