<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AccountsReceivableController extends Controller
{
    private const DOCUMENT_CHUNK_SIZE = 1000;
    private const ONLINE_REPORT_CHUNK_SIZE = 200;
    private const RETURN_CHUNK_SIZE = 2000;
    private const LOOKUP_LIMIT = 25;
    private const LOOKUP_TTL_SECONDS = 60;
    private const SEARCH_TTL_SECONDS = 30;
    private const SHOPEE_CUSTOMER_IDS = [1029, 1433];

    /**
     * Search active customer names for the Accounts Receivable and Sales Report filters.
     */
    public function customers(Request $request): JsonResponse
    {
        if (!$this->isAuthorized($request)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $this->prepareHeavyRequest();

        $query = trim((string) $request->query('query', ''));
        $ttl = $query === '' ? self::LOOKUP_TTL_SECONDS : self::SEARCH_TTL_SECONDS;
        $cacheKey = 'w68_ar_customers_v1:' . md5(mb_strtolower($query));

        try {
            $customers = Cache::remember($cacheKey, $ttl, function () use ($query) {
                $builder = DB::connection('masterlist')
                    ->table('customers')
                    ->select(['id', 'name'])
                    ->whereNotNull('name')
                    ->whereRaw("TRIM(name) <> ''")
                    ->orderBy('name')
                    ->limit(self::LOOKUP_LIMIT);

                if ($query !== '') {
                    $builder->where('name', 'like', '%' . $this->escapeLike($query) . '%');
                }

                $rows = $builder->get();
                $result = [];
                foreach ($rows as $row) {
                    $result[] = [
                        'id' => (int) $row->id,
                        'name' => (string) $row->name,
                    ];
                }

                return $result;
            });

            return response()->json($customers);
        } catch (Throwable $e) {
            Log::error('Accounts receivable customer lookup error.', [
                'message' => $e->getMessage(),
                'exception' => $e::class,
            ]);

            return response()->json([]);
        }
    }

    /**
     * Search distinct salesman names for the Accounts Receivable and Sales Report filters.
     */
    public function agents(Request $request): JsonResponse
    {
        if (!$this->isAuthorized($request)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $this->prepareHeavyRequest();

        $query = trim((string) $request->query('query', ''));
        $ttl = $query === '' ? self::LOOKUP_TTL_SECONDS : self::SEARCH_TTL_SECONDS;
        $cacheKey = 'w68_ar_agents_v1:' . md5(mb_strtolower($query));

        try {
            $agents = Cache::remember($cacheKey, $ttl, function () use ($query) {
                $builder = DB::connection('sales')
                    ->table('sales_notes')
                    ->select('salesman')
                    ->whereNotNull('salesman')
                    ->whereRaw("TRIM(salesman) <> ''")
                    ->distinct()
                    ->orderBy('salesman')
                    ->limit(self::LOOKUP_LIMIT);

                if ($query !== '') {
                    $builder->where('salesman', 'like', '%' . $this->escapeLike($query) . '%');
                }

                $rows = $builder->pluck('salesman');
                $seen = [];
                $result = [];

                foreach ($rows as $name) {
                    $trimmed = trim((string) $name);
                    if ($trimmed === '') {
                        continue;
                    }
                    $key = mb_strtolower($trimmed);
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $result[] = $trimmed;
                }

                return $result;
            });

            return response()->json($agents);
        } catch (Throwable $e) {
            Log::error('Accounts receivable agent lookup error.', [
                'message' => $e->getMessage(),
                'exception' => $e::class,
            ]);

            return response()->json([]);
        }
    }

    /**
     * Build grouped Accounts Receivable balances aligned with Accounting > Payments
     * and Sales Report > Print SOA while streaming all queries in bounded chunks.
     */
    public function printData(Request $request): JsonResponse
    {
        if (!$this->isAuthorized($request)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $this->prepareHeavyRequest();

        try {
            $dateType = (string) $request->input('date_type', 'monthly');
            $date = trim((string) $request->input('date', ''));
            $dateFrom = trim((string) $request->input('date_from', ''));
            $dateTo = trim((string) $request->input('date_to', ''));
            $customerId = (int) $request->input('customer_id', 0);
            $customer = trim((string) $request->input('customer', 'Select All'));
            $agent = trim((string) $request->input('agent', 'Select All'));

            $dateBounds = self::resolveDateBounds($dateType, $date, $dateFrom, $dateTo);
            $hasCustomerNameFilter = $customerId <= 0 && $customer !== '' && strtoupper($customer) !== 'SELECT ALL';
            $hasAgentFilter = $agent !== '' && strtoupper($agent) !== 'SELECT ALL';
            $customerNeedle = $hasCustomerNameFilter ? strtolower($customer) : '';
            $agentNeedle = $hasAgentFilter ? strtolower($agent) : '';

            $grouped = [];
            $returnIndex = null;
            $ensureReturnsLoaded = function () use (&$returnIndex): void {
                if ($returnIndex === null) {
                    $returnIndex = $this->loadReturnIndex();
                }
            };

            $accumulateDue = function (string $salesman, int $docCustomerId, string $docCustomerName, float $dueAmount) use (&$grouped): void {
                if ($dueAmount <= 0 || $docCustomerId <= 0) {
                    return;
                }

                $bucketCustomerId = self::normalizeCustomerGroupId($docCustomerId);
                if (!isset($grouped[$salesman][$bucketCustomerId])) {
                    $displayName = $bucketCustomerId === 1029 && $docCustomerId === 1433
                        ? 'SHOPEE ONLINE BUYERS'
                        : $docCustomerName;

                    $grouped[$salesman][$bucketCustomerId] = [
                        'customer_id' => $bucketCustomerId,
                        'customer_name' => $displayName,
                        'due_sum' => 0.0,
                    ];
                }

                $grouped[$salesman][$bucketCustomerId]['due_sum'] += $dueAmount;
            };

            $matchesDocFilters = function (
                int $docCustomerId,
                string $docCustomerName,
                string $salesman,
                $documentDate
            ) use (
                $customerId,
                $hasCustomerNameFilter,
                $customerNeedle,
                $hasAgentFilter,
                $agentNeedle,
                $dateType,
                $date,
                $dateFrom,
                $dateTo
            ): bool {
                if ($customerId > 0) {
                    $allowedIds = in_array($customerId, self::SHOPEE_CUSTOMER_IDS, true)
                        ? self::SHOPEE_CUSTOMER_IDS
                        : [$customerId];
                    if (!in_array($docCustomerId, $allowedIds, true)) {
                        return false;
                    }
                }

                if ($hasCustomerNameFilter && !str_contains(strtolower($docCustomerName), $customerNeedle)) {
                    return false;
                }

                if ($hasAgentFilter && !str_contains(strtolower($salesman), $agentNeedle)) {
                    return false;
                }

                return self::matchesDocumentDate($documentDate, $dateType, $date, $dateFrom, $dateTo);
            };

            $processLocalOrConsignment = function (string $sourceType, $baseQuery, string $alias, string $dateExpr) use (
                $dateBounds,
                $customerId,
                $hasCustomerNameFilter,
                $customer,
                $hasAgentFilter,
                $agent,
                $matchesDocFilters,
                $ensureReturnsLoaded,
                $accumulateDue,
                &$returnIndex
            ): void {
                $this->applyDocumentSqlFilters(
                    $baseQuery,
                    $alias,
                    $dateExpr,
                    $dateBounds,
                    $customerId,
                    $hasCustomerNameFilter ? $customer : '',
                    $hasAgentFilter ? $agent : ''
                );

                $includeSalesNoteReturnKey = $sourceType === 'sales_order';
                $lastId = 0;

                while (true) {
                    $rows = (clone $baseQuery)
                        ->where("{$alias}.id", '>', $lastId)
                        ->orderBy("{$alias}.id")
                        ->limit(self::DOCUMENT_CHUNK_SIZE)
                        ->get()
                        ->all();

                    if ($rows === []) {
                        break;
                    }

                    $lastRow = end($rows);
                    $lastId = (int) $lastRow->source_id;

                    $filteredRows = [];
                    $sourceIds = [];

                    foreach ($rows as $doc) {
                        $docCustomerId = (int) ($doc->customer_id ?? 0);
                        $docAmount = (float) ($doc->amount ?? 0);
                        if ($docCustomerId <= 0 || $docAmount <= 0) {
                            continue;
                        }

                        $docCustomerName = (string) ($doc->customer_name ?? '');
                        $rawSalesman = trim((string) ($doc->salesman ?? ''));
                        $salesman = $rawSalesman !== '' ? $rawSalesman : 'Unassigned';

                        if (!$matchesDocFilters($docCustomerId, $docCustomerName, $salesman, $doc->document_date ?? null)) {
                            continue;
                        }

                        $doc->resolved_salesman = $salesman;
                        $filteredRows[] = $doc;
                        $sourceIds[] = (int) $doc->source_id;
                    }

                    unset($rows);

                    if ($filteredRows === []) {
                        continue;
                    }

                    $ensureReturnsLoaded();
                    $settlementMap = $this->loadSettlementsForSourceIds($sourceType, $sourceIds);

                    foreach ($filteredRows as $doc) {
                        $sourceId = (int) $doc->source_id;
                        $amount = (float) ($doc->amount ?? 0);
                        $settlement = $settlementMap[$sourceId] ?? ['paid' => 0.0, 'adjustment' => 0.0];
                        $paid = (float) $settlement['paid'];
                        $recordedAdjustment = (float) $settlement['adjustment'];
                        $returned = self::sumDocumentReturns(
                            $doc,
                            $returnIndex['records'],
                            $returnIndex['keys'],
                            $includeSalesNoteReturnKey,
                            false
                        );
                        $salesNoteAmount = $includeSalesNoteReturnKey ? (float) ($doc->sales_note_amount ?? 0) : 0.0;

                        $dueAmount = self::computeDueAmount(
                            $amount,
                            $paid,
                            $returned,
                            $recordedAdjustment,
                            $salesNoteAmount,
                            true
                        );

                        $accumulateDue(
                            $doc->resolved_salesman,
                            (int) $doc->customer_id,
                            (string) ($doc->customer_name ?? ''),
                            $dueAmount
                        );
                    }

                    unset($filteredRows, $settlementMap, $sourceIds);
                }
            };

            // 1. Local finalized Sales Orders (exclude ONL-% so Online orders use online_report settlements)
            $localSalesOrdersQuery = DB::connection('sales')->table('sales_orders as so')
                ->leftJoin('sales_notes as sn', 'sn.id', '=', 'so.sales_note_id')
                ->where(function ($query) {
                    $query->whereNull('so.order_number')
                        ->orWhere('so.order_number', 'NOT LIKE', 'ONL-%');
                })
                ->where(function ($query) {
                    $query->whereIn('so.status', ['Closed', 'Confirmed'])
                        ->orWhere('sn.status', 'Closed');
                })
                ->select(
                    DB::raw("'sales_order' as source_type"),
                    'so.id as source_id',
                    'so.customer_id',
                    'so.customer_name',
                    'so.total_amount as amount',
                    'so.order_number as po_no',
                    'sn.sales_number as sales_note_no',
                    'sn.net_total as sales_note_amount',
                    DB::raw("COALESCE(NULLIF(so.invoice_numbers, ''), so.order_number) as invoice_no"),
                    DB::raw("COALESCE(NULLIF(sn.salesman, ''), 'Unassigned') as salesman"),
                    DB::raw('COALESCE(so.created_at, sn.order_date) as document_date')
                );

            $processLocalOrConsignment('sales_order', $localSalesOrdersQuery, 'so', 'COALESCE(so.created_at, sn.order_date)');

            // 2. Consignment Invoices (match Payments return behavior: no sales_note_no cross-matching)
            $consignmentQuery = DB::connection('sales')->table('consignment_invoices as ci')
                ->leftJoin('sales_notes as sn', 'sn.id', '=', 'ci.sales_note_id')
                ->whereNotIn('ci.status', ['Cancelled', 'Canceled', 'Void'])
                ->select(
                    DB::raw("'consignment_invoice' as source_type"),
                    'ci.id as source_id',
                    'ci.customer_id',
                    'ci.customer_name',
                    'ci.total_amount as amount',
                    'ci.invoice_number as po_no',
                    DB::raw('NULL as sales_note_no'),
                    DB::raw('0 as sales_note_amount'),
                    'ci.invoice_number as invoice_no',
                    DB::raw("COALESCE(NULLIF(sn.salesman, ''), 'Unassigned') as salesman"),
                    DB::raw('COALESCE(ci.created_at, sn.order_date) as document_date')
                );

            $processLocalOrConsignment('consignment_invoice', $consignmentQuery, 'ci', 'COALESCE(ci.created_at, sn.order_date)');

            // 3. Online Invoices (finalized ONL-% orders + uncovered online_reports), using online_report settlement keys
            $this->processOnlineInvoices(
                $dateBounds,
                $customerId,
                $hasCustomerNameFilter ? $customer : '',
                $hasAgentFilter ? $agent : '',
                $matchesDocFilters,
                $ensureReturnsLoaded,
                $accumulateDue,
                $returnIndex
            );

            unset($returnIndex);

            $grouped = $this->applyCanonicalCustomerNames($grouped);
            $groups = self::finalizeGroups($grouped);
            [$dateTypeLabel, $dateValueLabel] = self::buildDateLabels($dateType, $date, $dateFrom, $dateTo);

            return response()->json([
                'success' => true,
                'date_type_label' => $dateTypeLabel,
                'date_value_label' => $dateValueLabel,
                'groups' => $groups,
            ]);
        } catch (Throwable $e) {
            Log::error('Accounts receivable print data error: ' . $e->getMessage(), [
                'exception' => $e::class,
            ]);

            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Stream finalized ONL-% Sales Orders and any uncovered generated/migrated online_reports
     * without duplicating invoices or buffering whole online_reports JSON snapshots in memory.
     */
    private function processOnlineInvoices(
        array $dateBounds,
        int $customerId,
        string $customerName,
        string $agentName,
        callable $matchesDocFilters,
        callable $ensureReturnsLoaded,
        callable $accumulateDue,
        &$returnIndex
    ): void {
        // 3A. Stream finalized ONL-% Sales Orders matching user filters
        $onlineOrderQuery = DB::connection('sales')->table('sales_orders as so')
            ->leftJoin('sales_notes as sn', 'sn.id', '=', 'so.sales_note_id')
            ->where('so.order_number', 'LIKE', 'ONL-%')
            ->where(function ($query) {
                $query->whereIn('so.status', ['Closed', 'Confirmed'])
                    ->orWhere('sn.status', 'Closed');
            })
            ->select(
                DB::raw("'online_report' as source_type"),
                'so.id as so_id',
                'so.order_number',
                'so.invoice_numbers',
                'so.customer_id',
                'so.customer_name',
                'so.total_amount as amount',
                DB::raw("COALESCE(NULLIF(sn.salesman, ''), 'Unassigned') as salesman"),
                DB::raw('COALESCE(so.created_at, sn.order_date) as document_date')
            );

        $this->applyDocumentSqlFilters(
            $onlineOrderQuery,
            'so',
            'COALESCE(so.created_at, sn.order_date)',
            $dateBounds,
            $customerId,
            $customerName,
            $agentName
        );

        $seenOnlineInvoiceKeys = [];
        $lastId = 0;

        while (true) {
            $rows = (clone $onlineOrderQuery)
                ->where('so.id', '>', $lastId)
                ->orderBy('so.id')
                ->limit(self::DOCUMENT_CHUNK_SIZE)
                ->get()
                ->all();

            if ($rows === []) {
                break;
            }

            $lastRow = end($rows);
            $lastId = (int) $lastRow->so_id;

            $filteredRows = [];
            $reportIds = [];
            $soIds = [];

            foreach ($rows as $doc) {
                $docCustomerId = (int) ($doc->customer_id ?? 0);
                $docAmount = (float) ($doc->amount ?? 0);
                if ($docCustomerId <= 0 || $docAmount <= 0) {
                    continue;
                }

                $docCustomerName = (string) ($doc->customer_name ?? '');
                $rawSalesman = trim((string) ($doc->salesman ?? ''));
                $salesman = $rawSalesman !== '' ? $rawSalesman : 'Unassigned';

                if (!$matchesDocFilters($docCustomerId, $docCustomerName, $salesman, $doc->document_date ?? null)) {
                    continue;
                }

                $reportId = 0;
                if (preg_match('/^ONL-(\d+)-/', (string) ($doc->order_number ?? ''), $m)) {
                    $reportId = (int) $m[1];
                }

                $invoiceValues = self::parseInvoiceValues($doc->invoice_numbers ?? null, (string) ($doc->order_number ?? ''));
                $doc->resolved_salesman = $salesman;
                $doc->resolved_report_id = $reportId;
                $doc->resolved_invoice_values = $invoiceValues;
                $doc->invoice_no = implode(', ', $invoiceValues);
                $doc->po_no = (string) ($doc->order_number ?? '');
                $doc->sales_note_no = null;

                $filteredRows[] = $doc;
                if ($reportId > 0) {
                    $reportIds[] = $reportId;
                }
                $soIds[] = (int) $doc->so_id;
            }

            unset($rows);

            if ($filteredRows === []) {
                continue;
            }

            $ensureReturnsLoaded();
            $onlineSettlementMap = $this->loadOnlineSettlementsForReportIds($reportIds);
            $legacySoSettlementMap = $this->loadSettlementsForSourceIds('sales_order', $soIds);

            foreach ($filteredRows as $doc) {
                $reportId = (int) $doc->resolved_report_id;
                $soId = (int) $doc->so_id;
                $amount = (float) ($doc->amount ?? 0);

                $paid = 0.0;
                $recordedAdjustment = 0.0;
                $matchedOnlineRow = false;

                if ($reportId > 0) {
                    foreach ($doc->resolved_invoice_values as $invVal) {
                        $normInv = self::normalizeInvoiceKey($invVal);
                        if ($normInv === '') {
                            continue;
                        }
                        $seenOnlineInvoiceKeys[$normInv] = true;
                        $onlineKey = $reportId . ':' . $normInv;
                        if (isset($onlineSettlementMap[$onlineKey])) {
                            $paid += (float) $onlineSettlementMap[$onlineKey]['paid'];
                            $recordedAdjustment += (float) $onlineSettlementMap[$onlineKey]['adjustment'];
                            $matchedOnlineRow = true;
                        }
                    }
                }

                if (!$matchedOnlineRow && isset($legacySoSettlementMap[$soId])) {
                    $paid = (float) $legacySoSettlementMap[$soId]['paid'];
                    $recordedAdjustment = (float) $legacySoSettlementMap[$soId]['adjustment'];
                }

                $returned = self::sumDocumentReturns(
                    $doc,
                    $returnIndex['records'],
                    $returnIndex['keys'],
                    false,
                    true
                );

                $dueAmount = self::computeDueAmount(
                    $amount,
                    $paid,
                    $returned,
                    $recordedAdjustment,
                    0.0,
                    false
                );

                $accumulateDue(
                    $doc->resolved_salesman,
                    (int) $doc->customer_id,
                    (string) ($doc->customer_name ?? ''),
                    $dueAmount
                );
            }

            unset($filteredRows, $onlineSettlementMap, $legacySoSettlementMap, $reportIds, $soIds);
        }

        // 3B. Legacy / uncovered online_reports only affect Unassigned when no named agent excludes Unassigned
        $agentLower = mb_strtolower($agentName);
        if ($agentName !== '' && !str_contains('unassigned', $agentLower)) {
            return;
        }

        $coveredReportInvoices = $this->loadFinalizedOnlineReportCoverage();
        $fallbackReportIds = $this->findUncoveredOnlineReportIds($coveredReportInvoices, $customerId);
        if ($fallbackReportIds === []) {
            unset($coveredReportInvoices);
            return;
        }

        foreach (array_chunk($fallbackReportIds, self::ONLINE_REPORT_CHUNK_SIZE) as $reportIdBatch) {
            $reports = DB::connection('sales')->table('online_reports')
                ->whereIn('id', $reportIdBatch)
                ->get(['id', 'status', 'prices', 'invoice_numbers', 'notes_data', 'created_at', 'updated_at']);

            if ($reports->isEmpty()) {
                continue;
            }

            $productIds = [];
            $ledgerFallbackReportIds = [];

            foreach ($reports as $report) {
                $reportId = (int) $report->id;
                $reportInvoices = self::parseInvoiceValues($report->invoice_numbers ?? null);
                $notesData = json_decode((string) ($report->notes_data ?? '[]'), true);
                if (!is_array($notesData)) {
                    $notesData = [];
                }

                $hasPositiveSnapshot = false;
                foreach ($notesData as $note) {
                    if (!is_array($note)) {
                        continue;
                    }
                    if ((float) ($note['net_total'] ?? 0) > 0) {
                        $hasPositiveSnapshot = true;
                    }
                    foreach ((array) ($note['items'] ?? []) as $item) {
                        if (!is_array($item)) {
                            continue;
                        }
                        $pid = (int) ($item['product_id'] ?? 0);
                        if ($pid > 0) {
                            $productIds[$pid] = true;
                        }
                        if ((float) ($item['subtotal'] ?? 0) > 0) {
                            $hasPositiveSnapshot = true;
                        }
                    }
                }

                if ($reportInvoices === [] || !$hasPositiveSnapshot) {
                    $ledgerFallbackReportIds[] = $reportId;
                }
            }

            $productPrices = $this->loadOnlineProductPrices(array_keys($productIds));
            $ledgerByReport = $this->loadOnlineLedgerFallback($ledgerFallbackReportIds);

            $candidateDocs = [];
            $batchReportIds = [];

            foreach ($reports as $report) {
                $reportId = (int) $report->id;
                $invoiceNumbers = self::parseInvoiceValues($report->invoice_numbers ?? null);
                $notesData = json_decode((string) ($report->notes_data ?? '[]'), true);
                $prices = json_decode((string) ($report->prices ?? '[]'), true);
                if (!is_array($notesData)) {
                    $notesData = [];
                }
                if (!is_array($prices)) {
                    $prices = [];
                }

                $count = max(count($invoiceNumbers), count($notesData));
                for ($noteIndex = 0; $noteIndex < $count; $noteIndex++) {
                    $note = $notesData[$noteIndex] ?? (count($notesData) === 1 ? $notesData[0] : null);
                    $note = is_array($note) ? $note : null;

                    $invoiceNo = trim((string) (
                        $note['invoice_no']
                        ?? $note['invoice_number']
                        ?? ($invoiceNumbers[$noteIndex] ?? '')
                    ));

                    $ledgerCandidates = $ledgerByReport[$reportId] ?? [];
                    $ledgerInfo = null;
                    if ($ledgerCandidates !== []) {
                        $normInv = self::normalizeInvoiceKey($invoiceNo);
                        if ($normInv !== '' && isset($ledgerCandidates[$normInv])) {
                            $ledgerInfo = $ledgerCandidates[$normInv];
                        } elseif (count($ledgerCandidates) === 1) {
                            $ledgerInfo = reset($ledgerCandidates);
                        } elseif ($invoiceNo === '') {
                            $values = array_values($ledgerCandidates);
                            $ledgerInfo = $values[$noteIndex] ?? ($values[0] ?? null);
                        }
                    }

                    if ($invoiceNo === '' && $ledgerInfo) {
                        $invoiceNo = trim((string) ($ledgerInfo['invoice_no'] ?? ''));
                    }
                    if ($invoiceNo === '') {
                        continue;
                    }

                    $normInvoice = self::normalizeInvoiceKey($invoiceNo);
                    if ($normInvoice === '' || isset($coveredReportInvoices[$reportId][$normInvoice]) || isset($seenOnlineInvoiceKeys[$normInvoice])) {
                        continue;
                    }

                    $docCustomerId = (int) (($note['customer_id'] ?? 0) ?: ($ledgerInfo['customer_id'] ?? 0));
                    if ($docCustomerId <= 0) {
                        continue;
                    }

                    $docCustomerName = trim((string) (($note['customer_name'] ?? '') ?: ($note['customer'] ?? '') ?: ($ledgerInfo['customer_name'] ?? '')));
                    $historicalDate = is_array($note) ? ($note['order_date'] ?? null) : null;
                    $documentDate = $historicalDate ?: ($ledgerInfo['created_at'] ?? ($report->created_at ?? null));

                    if (!$matchesDocFilters($docCustomerId, $docCustomerName, 'Unassigned', $documentDate)) {
                        continue;
                    }

                    $amount = self::resolveOnlineSnapshotAmount($note, $noteIndex, $prices, $productPrices, (float) ($ledgerInfo['amount'] ?? 0.0));
                    if ($amount <= 0) {
                        continue;
                    }

                    $seenOnlineInvoiceKeys[$normInvoice] = true;
                    $batchReportIds[] = $reportId;
                    $candidateDocs[] = (object) [
                        'report_id' => $reportId,
                        'customer_id' => $docCustomerId,
                        'customer_name' => $docCustomerName !== '' ? $docCustomerName : ('Customer #' . $docCustomerId),
                        'invoice_no' => $invoiceNo,
                        'norm_invoice' => $normInvoice,
                        'po_no' => $invoiceNo,
                        'sales_note_no' => null,
                        'amount' => round($amount, 2),
                    ];
                }
            }

            unset($reports, $productPrices, $ledgerByReport);

            if ($candidateDocs === []) {
                continue;
            }

            $ensureReturnsLoaded();
            $onlineSettlementMap = $this->loadOnlineSettlementsForReportIds($batchReportIds);

            foreach ($candidateDocs as $doc) {
                $onlineKey = $doc->report_id . ':' . $doc->norm_invoice;
                $settlement = $onlineSettlementMap[$onlineKey] ?? ['paid' => 0.0, 'adjustment' => 0.0];
                $paid = (float) $settlement['paid'];
                $recordedAdjustment = (float) $settlement['adjustment'];
                $returned = self::sumDocumentReturns(
                    $doc,
                    $returnIndex['records'],
                    $returnIndex['keys'],
                    false,
                    true
                );

                $dueAmount = self::computeDueAmount(
                    (float) $doc->amount,
                    $paid,
                    $returned,
                    $recordedAdjustment,
                    0.0,
                    false
                );

                $accumulateDue('Unassigned', (int) $doc->customer_id, (string) $doc->customer_name, $dueAmount);
            }

            unset($candidateDocs, $onlineSettlementMap, $batchReportIds);
        }

        unset($coveredReportInvoices);
    }

    /**
     * @return array<int,array<string,true>>
     */
    private function loadFinalizedOnlineReportCoverage(): array
    {
        $covered = [];
        $lastId = 0;

        while (true) {
            $rows = DB::connection('sales')->table('sales_orders as so')
                ->leftJoin('sales_notes as sn', 'sn.id', '=', 'so.sales_note_id')
                ->where('so.order_number', 'LIKE', 'ONL-%')
                ->where('so.id', '>', $lastId)
                ->where(function ($query) {
                    $query->whereIn('so.status', ['Closed', 'Confirmed'])
                        ->orWhere('sn.status', 'Closed');
                })
                ->select('so.id', 'so.order_number', 'so.invoice_numbers')
                ->orderBy('so.id')
                ->limit(self::DOCUMENT_CHUNK_SIZE)
                ->get()
                ->all();

            if ($rows === []) {
                break;
            }

            $lastId = (int) end($rows)->id;

            foreach ($rows as $row) {
                if (!preg_match('/^ONL-(\d+)-/', (string) ($row->order_number ?? ''), $m)) {
                    continue;
                }
                $reportId = (int) $m[1];
                foreach (self::parseInvoiceValues($row->invoice_numbers ?? null) as $invVal) {
                    $norm = self::normalizeInvoiceKey($invVal);
                    if ($norm !== '') {
                        $covered[$reportId][$norm] = true;
                    }
                }
            }

            unset($rows);
        }

        return $covered;
    }

    /**
     * @param array<int,array<string,true>> $coveredReportInvoices
     * @return int[]
     */
    private function findUncoveredOnlineReportIds(array $coveredReportInvoices, int $customerId): array
    {
        $fallbackIds = [];
        $allowedCustomerIds = $customerId > 0
            ? (in_array($customerId, self::SHOPEE_CUSTOMER_IDS, true) ? self::SHOPEE_CUSTOMER_IDS : [$customerId])
            : [];

        $baseQuery = DB::connection('sales')->table('online_reports')
            ->whereIn('status', ['generated', 'migrated'])
            ->select('id', 'invoice_numbers');

        if ($allowedCustomerIds !== []) {
            $baseQuery->where(function ($q) use ($allowedCustomerIds) {
                foreach ($allowedCustomerIds as $idx => $cid) {
                    $method = $idx === 0 ? 'where' : 'orWhere';
                    $q->{$method}(function ($sub) use ($cid) {
                        $sub->where('notes_data', 'LIKE', '%"customer_id":' . $cid . '%')
                            ->orWhere('notes_data', 'LIKE', '%"customer_id": ' . $cid . '%')
                            ->orWhere('notes_data', 'LIKE', '%"customer_id":"' . $cid . '"%')
                            ->orWhere('notes_data', 'LIKE', '%"customer_id": "' . $cid . '"%');
                    });
                }
            });
        }

        $lastId = 0;
        while (true) {
            $headers = (clone $baseQuery)
                ->where('id', '>', $lastId)
                ->orderBy('id')
                ->limit(500)
                ->get()
                ->all();

            if ($headers === []) {
                break;
            }

            $lastId = (int) end($headers)->id;

            foreach ($headers as $header) {
                $reportId = (int) $header->id;
                $reportInvoices = self::parseInvoiceValues($header->invoice_numbers ?? null);
                if ($reportInvoices === []) {
                    $fallbackIds[] = $reportId;
                    continue;
                }

                $coverage = $coveredReportInvoices[$reportId] ?? [];
                foreach ($reportInvoices as $invVal) {
                    $norm = self::normalizeInvoiceKey($invVal);
                    if ($norm === '' || !isset($coverage[$norm])) {
                        $fallbackIds[] = $reportId;
                        break;
                    }
                }
            }

            unset($headers);
        }

        return $fallbackIds;
    }

    /**
     * @param int[] $productIds
     * @return array<int,array{price_online:float,selling_price:float}>
     */
    private function loadOnlineProductPrices(array $productIds): array
    {
        $map = [];
        foreach (array_chunk(array_filter(array_map('intval', $productIds)), 1000) as $chunk) {
            $rows = DB::connection('masterlist')->table('products')
                ->whereIn('id', $chunk)
                ->get(['id', 'price_online', 'selling_price']);
            foreach ($rows as $row) {
                $map[(int) $row->id] = [
                    'price_online' => (float) ($row->price_online ?? 0),
                    'selling_price' => (float) ($row->selling_price ?? 0),
                ];
            }
        }

        return $map;
    }

    /**
     * @param int[] $reportIds
     * @return array<int,array<string,array{invoice_no:string,customer_id:int,customer_name:string,amount:float,created_at:?string}>>
     */
    private function loadOnlineLedgerFallback(array $reportIds): array
    {
        $byReport = [];
        foreach (array_chunk(array_values(array_unique(array_filter($reportIds))), 1000) as $chunk) {
            $rows = DB::connection('ledger')->table('product_ledgers')
                ->where('source_type', 'online_report')
                ->whereIn('source_id', $chunk)
                ->get(['source_id', 'reference_number', 'customer_id', 'entity_name', 'quantity_out', 'price', 'created_at']);

            foreach ($rows as $row) {
                $reportId = (int) $row->source_id;
                $refNo = trim((string) ($row->reference_number ?? ''));
                $invKey = self::normalizeInvoiceKey($refNo);
                if ($invKey === '') {
                    $invKey = '__NO_INVOICE__';
                }

                if (!isset($byReport[$reportId][$invKey])) {
                    $byReport[$reportId][$invKey] = [
                        'invoice_no' => $refNo,
                        'customer_id' => (int) ($row->customer_id ?? 0),
                        'customer_name' => trim((string) ($row->entity_name ?? '')),
                        'amount' => 0.0,
                        'created_at' => $row->created_at ?? null,
                    ];
                }

                $byReport[$reportId][$invKey]['amount'] += (float) ($row->quantity_out ?? 0) * (float) ($row->price ?? 0);
            }
        }

        return $byReport;
    }

    /**
     * @param array<string,mixed>|null $note
     * @param array<string,mixed> $prices
     * @param array<int,array{price_online:float,selling_price:float}> $productPrices
     */
    private static function resolveOnlineSnapshotAmount(?array $note, int $noteIndex, array $prices, array $productPrices, float $ledgerAmount): float
    {
        $noteItems = ($note && isset($note['items']) && is_array($note['items'])) ? $note['items'] : [];
        $amount = 0.0;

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
            $product = $productId > 0 ? ($productPrices[$productId] ?? null) : null;
            $resolvedPrice = 0.0;

            if ($productId > 0 && isset($prices[(string) $productId]) && (float) $prices[(string) $productId] > 0) {
                $resolvedPrice = (float) $prices[(string) $productId];
            }
            if ($resolvedPrice <= 0 && $itemId !== null) {
                $itemPriceKey = $noteIndex . '-' . $itemId;
                if (isset($prices[$itemPriceKey]) && (float) $prices[$itemPriceKey] > 0) {
                    $resolvedPrice = (float) $prices[$itemPriceKey];
                }
            }
            if ($resolvedPrice <= 0 && $product && $product['price_online'] > 0) {
                $resolvedPrice = $product['price_online'];
            }
            if ($resolvedPrice <= 0 && (float) ($item['unit_price'] ?? 0) > 0) {
                $resolvedPrice = (float) $item['unit_price'];
            }
            if ($resolvedPrice <= 0 && $product && $product['selling_price'] > 0) {
                $resolvedPrice = $product['selling_price'];
            }

            $amount += $quantity * $resolvedPrice;
        }

        if ($amount <= 0 && $note) {
            $amount = (float) (($note['net_total'] ?? 0) ?: 0);
        }

        if ($amount <= 0 && $noteItems !== []) {
            foreach ($noteItems as $item) {
                if (is_array($item)) {
                    $amount += (float) ($item['subtotal'] ?? 0);
                }
            }
        }

        if ($amount <= 0 && $ledgerAmount > 0) {
            $amount = $ledgerAmount;
        }

        return $amount;
    }

    /**
     * Push scalar customer, agent, amount, and date range filters directly into SQL.
     *
     * @param array{start:?string,end:?string,invalid_range?:bool} $dateBounds
     */
    private function applyDocumentSqlFilters(
        $query,
        string $alias,
        string $dateExpr,
        array $dateBounds,
        int $customerId,
        string $customerName,
        string $agentName
    ): void {
        $query->whereNotNull("{$alias}.customer_id")
            ->where("{$alias}.customer_id", '>', 0)
            ->where("{$alias}.total_amount", '>', 0);

        if ($customerId > 0) {
            if (in_array($customerId, self::SHOPEE_CUSTOMER_IDS, true)) {
                $query->whereIn("{$alias}.customer_id", self::SHOPEE_CUSTOMER_IDS);
            } else {
                $query->where("{$alias}.customer_id", $customerId);
            }
        } elseif ($customerName !== '') {
            $escapedCustomer = '%' . $this->escapeLike(mb_strtolower($customerName)) . '%';
            $query->whereRaw("LOWER(COALESCE({$alias}.customer_name, '')) LIKE ?", [$escapedCustomer]);
        }

        if ($agentName !== '') {
            $agentLower = mb_strtolower($agentName);
            $escapedAgent = '%' . $this->escapeLike($agentLower) . '%';

            if (str_contains('unassigned', $agentLower)) {
                $query->whereRaw("LOWER(COALESCE(NULLIF(TRIM(sn.salesman), ''), 'Unassigned')) LIKE ?", [$escapedAgent]);
            } else {
                $query->whereNotNull('sn.salesman')
                    ->whereRaw("TRIM(sn.salesman) <> ''")
                    ->whereRaw('LOWER(sn.salesman) LIKE ?', [$escapedAgent]);
            }
        }

        if (!empty($dateBounds['invalid_range'])) {
            $query->whereRaw('1 = 0');
            return;
        }

        if ($dateBounds['start'] !== null) {
            $query->whereRaw("{$dateExpr} >= ?", [$dateBounds['start']]);
        }

        if ($dateBounds['end'] !== null) {
            $query->whereRaw("{$dateExpr} < ?", [$dateBounds['end']]);
        }
    }

    /**
     * Query summed posted payments and recorded adjustments using the indexed
     * (source_type, source_id) composite key strictly for the active document chunk.
     *
     * @param int[] $sourceIds
     * @return array<int,array{paid:float,adjustment:float}>
     */
    private function loadSettlementsForSourceIds(string $sourceType, array $sourceIds): array
    {
        $uniqueIds = array_values(array_unique($sourceIds));
        if ($uniqueIds === []) {
            return [];
        }

        $settlements = [];
        foreach (array_chunk($uniqueIds, 1000) as $idBatch) {
            $rows = DB::connection('accounting')
                ->table('process_payment_invoices as ppi')
                ->leftJoin('process_payments as pp', 'pp.id', '=', 'ppi.process_payment_id')
                ->where('ppi.source_type', $sourceType)
                ->whereIn('ppi.source_id', $idBatch)
                ->where(function ($q) {
                    $q->whereNull('pp.id')
                        ->orWhereRaw("UPPER(TRIM(COALESCE(pp.status, 'POSTED'))) = 'POSTED'");
                })
                ->select(
                    'ppi.source_id',
                    DB::raw('SUM(ppi.paid_amount) as paid_total'),
                    DB::raw('SUM(COALESCE(ppi.adjustment, 0)) as adjustment_total')
                )
                ->groupBy('ppi.source_id')
                ->get();

            foreach ($rows as $row) {
                $id = (int) $row->source_id;
                if (!isset($settlements[$id])) {
                    $settlements[$id] = ['paid' => 0.0, 'adjustment' => 0.0];
                }
                $settlements[$id]['paid'] += (float) ($row->paid_total ?? 0);
                $settlements[$id]['adjustment'] += (float) ($row->adjustment_total ?? 0);
            }
        }

        return $settlements;
    }

    /**
     * @param int[] $reportIds
     * @return array<string,array{paid:float,adjustment:float}>
     */
    private function loadOnlineSettlementsForReportIds(array $reportIds): array
    {
        $uniqueIds = array_values(array_unique(array_filter(array_map('intval', $reportIds))));
        if ($uniqueIds === []) {
            return [];
        }

        $settlements = [];
        foreach (array_chunk($uniqueIds, 1000) as $idBatch) {
            $rows = DB::connection('accounting')
                ->table('process_payment_invoices as ppi')
                ->leftJoin('process_payments as pp', 'pp.id', '=', 'ppi.process_payment_id')
                ->where('ppi.source_type', 'online_report')
                ->whereIn('ppi.source_id', $idBatch)
                ->where(function ($q) {
                    $q->whereNull('pp.id')
                        ->orWhereRaw("UPPER(TRIM(COALESCE(pp.status, 'POSTED'))) = 'POSTED'");
                })
                ->select(
                    'ppi.source_id',
                    'ppi.invoice_no',
                    DB::raw('SUM(ppi.paid_amount) as paid_total'),
                    DB::raw('SUM(COALESCE(ppi.adjustment, 0)) as adjustment_total')
                )
                ->groupBy('ppi.source_id', 'ppi.invoice_no')
                ->get();

            foreach ($rows as $row) {
                $key = ((int) $row->source_id) . ':' . self::normalizeInvoiceKey((string) ($row->invoice_no ?? ''));
                if (!isset($settlements[$key])) {
                    $settlements[$key] = ['paid' => 0.0, 'adjustment' => 0.0];
                }
                $settlements[$key]['paid'] += (float) ($row->paid_total ?? 0);
                $settlements[$key]['adjustment'] += (float) ($row->adjustment_total ?? 0);
            }
        }

        return $settlements;
    }

    /**
     * Stream non-cancelled sales returns in bounded keyset batches keyed by sales_return_id
     * so multi-alias return numbers (e.g. "INV-100 / SN-50") never double count on one document.
     *
     * @return array{records:array<int,array{customer_id:int,total:float,completed:bool}>,keys:array<string,int[]>}
     */
    private function loadReturnIndex(): array
    {
        $records = [];
        $keys = [];
        $lastReturnId = 0;

        while (true) {
            $rows = DB::connection('sales')->table('sales_returns as sr')
                ->join('sales_return_items as sri', 'sri.sales_return_id', '=', 'sr.id')
                ->where('sr.id', '>', $lastReturnId)
                ->whereNotNull('sr.invoice_no')
                ->whereRaw("UPPER(TRIM(COALESCE(sr.status, ''))) NOT IN ('CANCELLED', 'CANCELED', 'VOID')")
                ->select(
                    'sr.id',
                    'sr.customer_id',
                    'sr.invoice_no',
                    'sr.status',
                    DB::raw('SUM(COALESCE(sri.return_amount, sri.subtotal, 0)) as return_total')
                )
                ->groupBy('sr.id', 'sr.customer_id', 'sr.invoice_no', 'sr.status')
                ->orderBy('sr.id')
                ->limit(self::RETURN_CHUNK_SIZE)
                ->get()
                ->all();

            if ($rows === []) {
                break;
            }

            $lastRow = end($rows);
            $lastReturnId = (int) $lastRow->id;

            foreach ($rows as $row) {
                self::indexReturnRow(
                    $records,
                    $keys,
                    (int) $row->id,
                    (int) ($row->customer_id ?? 0),
                    (string) ($row->invoice_no ?? ''),
                    (string) ($row->status ?? ''),
                    (float) ($row->return_total ?? 0)
                );
            }

            unset($rows);
        }

        return ['records' => $records, 'keys' => $keys];
    }

    /**
     * @param array<int,array{customer_id:int,total:float,completed:bool}> $records
     * @param array<string,int[]> $keys
     */
    public static function indexReturnRow(
        array &$records,
        array &$keys,
        int $returnId,
        int $customerId,
        string $rawInvoice,
        string $status,
        float $total
    ): void {
        if ($returnId <= 0 || $rawInvoice === '' || $total <= 0) {
            return;
        }

        $isCompleted = strtoupper(trim($status)) === 'COMPLETED';
        $records[$returnId] = [
            'customer_id' => $customerId,
            'total' => $total,
            'completed' => $isCompleted,
        ];

        foreach (self::extractReturnKeys($rawInvoice) as $key) {
            $keys[$key][] = $returnId;
        }
    }

    /**
     * @param array<int,array<int,array{customer_id:int,customer_name:string,due_sum:float}>> $grouped
     * @return array<int,array<int,array{customer_id:int,customer_name:string,due_sum:float}>>
     */
    private function applyCanonicalCustomerNames(array $grouped): array
    {
        $customerIds = [];
        foreach ($grouped as $buckets) {
            foreach (array_keys($buckets) as $cid) {
                $customerIds[(int) $cid] = true;
            }
        }

        if ($customerIds === []) {
            return $grouped;
        }

        $canonicalNames = [];
        foreach (array_chunk(array_keys($customerIds), 1000) as $idBatch) {
            $rows = DB::connection('masterlist')->table('customers')
                ->whereIn('id', $idBatch)
                ->get(['id', 'name']);

            foreach ($rows as $row) {
                $name = trim((string) ($row->name ?? ''));
                if ($name !== '') {
                    $canonicalNames[(int) $row->id] = $name;
                }
            }
        }

        foreach ($grouped as $salesman => &$buckets) {
            foreach ($buckets as $cid => &$bucket) {
                if (isset($canonicalNames[(int) $cid])) {
                    $bucket['customer_name'] = $canonicalNames[(int) $cid];
                }
            }
            unset($bucket);
        }
        unset($buckets);

        return $grouped;
    }

    public static function normalizeCustomerGroupId(int $customerId): int
    {
        return in_array($customerId, self::SHOPEE_CUSTOMER_IDS, true) ? 1029 : $customerId;
    }

    public static function normalizeInvoiceKey(string $value): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', trim($value)));
    }

    /**
     * Parse either JSON arrays/strings or comma-separated invoice lists.
     *
     * @return string[]
     */
    public static function parseInvoiceValues(?string $raw, string $fallback = ''): array
    {
        $trimmed = trim((string) ($raw ?? ''));
        $values = [];

        if ($trimmed !== '') {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $values = $decoded;
            } elseif (is_string($decoded) && trim($decoded) !== '') {
                $values = [$decoded];
            } else {
                $values = preg_split('/[,\r\n]+/', $trimmed) ?: [];
            }
        }

        $seen = [];
        $result = [];
        foreach ($values as $value) {
            $item = trim((string) $value);
            if ($item === '' || isset($seen[$item])) {
                continue;
            }
            $seen[$item] = true;
            $result[] = $item;
        }

        if ($result === [] && trim($fallback) !== '') {
            $result[] = trim($fallback);
        }

        return $result;
    }

    /**
     * Extract normalized lookup keys for a sales_returns.invoice_no entry (full string,
     * comma/space/slash tokens, and embedded SN-### references).
     *
     * @return string[]
     */
    public static function extractReturnKeys(string $rawInvoice): array
    {
        $seen = [];
        $addKey = static function (string $candidate) use (&$seen): void {
            $normalized = self::normalizeInvoiceKey($candidate);
            if ($normalized !== '') {
                $seen[$normalized] = true;
            }
        };

        $addKey($rawInvoice);

        $tokens = preg_split('/[,\s\/]+/', $rawInvoice);
        if (is_array($tokens)) {
            foreach ($tokens as $token) {
                $trimmed = trim((string) $token);
                if ($trimmed !== '') {
                    $addKey($trimmed);
                }
            }
        }

        if (preg_match_all('/SN-\d+/i', $rawInvoice, $matches) && !empty($matches[0])) {
            foreach ($matches[0] as $sn) {
                $trimmed = trim((string) $sn);
                if ($trimmed !== '') {
                    $addKey($trimmed);
                }
            }
        }

        return array_keys($seen);
    }

    /**
     * Sum matching return totals across a document's invoice keys, deduplicated strictly
     * by sales_return_id and scoped to compatible customer ownership.
     *
     * @param array<int,array{customer_id:int,total:float,completed:bool}> $returnRecords
     * @param array<string,int[]> $returnKeys
     */
    public static function sumDocumentReturns(
        object $doc,
        array $returnRecords,
        array $returnKeys,
        bool $includeSalesNoteKey = true,
        bool $completedOnly = false
    ): float {
        $candidates = self::parseInvoiceValues((string) ($doc->invoice_no ?? ''));
        $candidates[] = (string) ($doc->po_no ?? '');
        if ($includeSalesNoteKey) {
            $candidates[] = (string) ($doc->sales_note_no ?? '');
        }

        $docGroupCustomerId = self::normalizeCustomerGroupId((int) ($doc->customer_id ?? 0));
        $seenCandidateKeys = [];
        $seenReturnIds = [];
        $returned = 0.0;

        foreach ($candidates as $candidate) {
            $key = self::normalizeInvoiceKey((string) $candidate);
            if ($key === '' || isset($seenCandidateKeys[$key])) {
                continue;
            }
            $seenCandidateKeys[$key] = true;

            foreach ($returnKeys[$key] ?? [] as $returnId) {
                if (isset($seenReturnIds[$returnId])) {
                    continue;
                }

                $record = $returnRecords[$returnId] ?? null;
                if ($record === null) {
                    continue;
                }

                if ($completedOnly && !$record['completed']) {
                    continue;
                }

                $retCustomerId = (int) $record['customer_id'];
                if ($retCustomerId > 0 && $docGroupCustomerId > 0) {
                    if (self::normalizeCustomerGroupId($retCustomerId) !== $docGroupCustomerId) {
                        continue;
                    }
                }

                $seenReturnIds[$returnId] = true;
                $returned += (float) $record['total'];
            }
        }

        return $returned;
    }

    public static function computeDueAmount(
        float $amount,
        float $paid,
        float $returned,
        float $recordedAdjustment = 0.0,
        float $salesNoteAmount = 0.0,
        bool $allowAutoSettledByReturn = true
    ): float {
        $effectiveAdjustment = max($returned, $recordedAdjustment);
        $autoSettledByReturn = $allowAutoSettledByReturn && $returned > 0 && (
            $returned >= $amount
            || ($salesNoteAmount > 0 && $returned >= $salesNoteAmount)
            || $paid >= ($amount / 2)
        );

        return $autoSettledByReturn ? 0.0 : max($amount - $paid - $effectiveAdjustment, 0.0);
    }

    /**
     * Resolve half-open [start, end) SQL datetime bounds matching legacy matchesDocumentDate semantics.
     *
     * @return array{start:?string,end:?string,invalid_range:bool}
     */
    public static function resolveDateBounds(string $dateType, string $date, string $dateFrom, string $dateTo): array
    {
        if ($dateType === 'annual' && preg_match('/^\d{4}$/', $date)) {
            $year = (int) $date;
            return [
                'start' => sprintf('%04d-01-01 00:00:00', $year),
                'end' => sprintf('%04d-01-01 00:00:00', $year + 1),
                'invalid_range' => false,
            ];
        }

        if ($dateType === 'monthly' && preg_match('/^(\d{4})-(\d{2})$/', $date, $m)) {
            $year = (int) $m[1];
            $month = (int) $m[2];
            if ($month >= 1 && $month <= 12) {
                $start = Carbon::create($year, $month, 1, 0, 0, 0);
                return [
                    'start' => $start->format('Y-m-d H:i:s'),
                    'end' => $start->copy()->addMonth()->format('Y-m-d H:i:s'),
                    'invalid_range' => false,
                ];
            }
        }

        if ($dateType === 'as-of' && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
            if (checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                $nextDay = Carbon::create((int) $m[1], (int) $m[2], (int) $m[3], 0, 0, 0)->addDay();
                return [
                    'start' => null,
                    'end' => $nextDay->format('Y-m-d H:i:s'),
                    'invalid_range' => false,
                ];
            }
        }

        if (
            $dateType === 'from-to'
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dateFrom, $mFrom)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dateTo, $mTo)
            && checkdate((int) $mFrom[2], (int) $mFrom[3], (int) $mFrom[1])
            && checkdate((int) $mTo[2], (int) $mTo[3], (int) $mTo[1])
        ) {
            $from = Carbon::create((int) $mFrom[1], (int) $mFrom[2], (int) $mFrom[3], 0, 0, 0);
            $to = Carbon::create((int) $mTo[1], (int) $mTo[2], (int) $mTo[3], 0, 0, 0);

            if ($from->gt($to)) {
                return ['start' => null, 'end' => null, 'invalid_range' => true];
            }

            return [
                'start' => $from->format('Y-m-d H:i:s'),
                'end' => $to->copy()->addDay()->format('Y-m-d H:i:s'),
                'invalid_range' => false,
            ];
        }

        return ['start' => null, 'end' => null, 'invalid_range' => false];
    }

    public static function matchesDocumentDate($value, string $dateType, string $date, string $dateFrom, string $dateTo): bool
    {
        if (empty($value)) {
            return $dateType === '' || ($date === '' && $dateFrom === '' && $dateTo === '');
        }

        try {
            $docDate = Carbon::parse($value);
        } catch (Throwable $e) {
            return false;
        }

        if ($dateType === 'annual' && preg_match('/^\d{4}$/', $date)) {
            return (int) $docDate->format('Y') === (int) $date;
        }

        if ($dateType === 'monthly' && preg_match('/^\d{4}-\d{2}$/', $date)) {
            return $docDate->format('Y-m') === $date;
        }

        if ($dateType === 'as-of' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return $docDate->toDateString() <= $date;
        }

        if ($dateType === 'from-to' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $from = Carbon::parse($dateFrom)->startOfDay();
            $to = Carbon::parse($dateTo)->endOfDay();
            return $docDate->between($from, $to, true);
        }

        return true;
    }

    /**
     * @param array<string,array<int,array{customer_id?:int,customer_name:string,due_sum:float}>> $grouped
     * @return array<int,array{salesman:string,customers:array<int,array{customer_name:string,total_credit:float}>,agent_total:float}>
     */
    public static function finalizeGroups(array $grouped): array
    {
        $groups = [];

        foreach ($grouped as $salesman => $customerBuckets) {
            $customers = [];
            $agentTotal = 0.0;

            foreach ($customerBuckets as $bucket) {
                $credit = round((float) $bucket['due_sum'], 2);
                $customers[] = [
                    'customer_name' => (string) $bucket['customer_name'],
                    'total_credit' => $credit,
                ];
                $agentTotal += $credit;
            }

            usort($customers, static fn (array $a, array $b) => strnatcasecmp($a['customer_name'], $b['customer_name']));

            $groups[] = [
                'salesman' => (string) $salesman,
                'customers' => $customers,
                'agent_total' => round($agentTotal, 2),
            ];
        }

        usort($groups, static fn (array $a, array $b) => strnatcasecmp($a['salesman'], $b['salesman']));

        return $groups;
    }

    /**
     * @return array{0:string,1:string}
     */
    public static function buildDateLabels(string $dateType, string $date, string $dateFrom, string $dateTo): array
    {
        $dateTypeLabel = match ($dateType) {
            'annual' => 'Annual',
            'monthly' => 'Monthly',
            'as-of' => 'As of',
            'from-to' => 'From TO',
            default => 'Date Type',
        };

        $dateValueLabel = match ($dateType) {
            'annual', 'monthly', 'as-of' => $date !== '' ? $date : '—',
            'from-to' => trim(($dateFrom !== '' ? $dateFrom : '—') . ' to ' . ($dateTo !== '' ? $dateTo : '—')),
            default => '—',
        };

        return [$dateTypeLabel, $dateValueLabel];
    }

    private function isAuthorized(Request $request): bool
    {
        $user = session('user');
        if (!$user) {
            return false;
        }

        if (is_array($user)) {
            $user = (object) $user;
        }

        $allowedTypes = $request->route()?->defaults['allowed_types'] ?? null;
        if (is_array($allowedTypes) && $allowedTypes !== []) {
            return in_array((int) ($user->account_type ?? 0), $allowedTypes, true);
        }

        return true;
    }

    private function prepareHeavyRequest(): void
    {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(180);

        if (function_exists('gc_enable')) {
            gc_enable();
        }

        foreach (['mysql', 'system', 'masterlist', 'ledger', 'accounting', 'purchase', 'sales'] as $connection) {
            try {
                DB::connection($connection)->disableQueryLog();
            } catch (Throwable $ignored) {
            }
        }

        if (function_exists('gc_collect_cycles')) {
            gc_collect_cycles();
        }
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
