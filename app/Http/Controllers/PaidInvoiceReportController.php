<?php

namespace App\Http\Controllers;

use App\Exports\PaidInvoiceReportExport;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class PaidInvoiceReportController extends Controller
{
    private const DOCUMENT_CHUNK_SIZE = 1000;
    private const PAYMENT_CHUNK_SIZE = 1000;
    private const SHOPEE_CUSTOMER_IDS = [1029, 1433];
    private const ONLINE_CUSTOMER_IDS = [931, 1029, 1144, 1160, 1433];

    public function customers(Request $request): JsonResponse
    {
        if (!$this->authorizeRole($request)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        try {
            $q = trim((string) $request->input('q', ''));
            $query = DB::connection('masterlist')->table('customers')
                ->whereNotIn('id', [1433])
                ->select('id', 'name');

            if ($q !== '') {
                $query->where('name', 'LIKE', '%' . $q . '%');
            }

            $rows = $query->orderBy('name')
                ->get()
                ->map(fn ($row) => [
                    'id' => (int) $row->id,
                    'name' => trim((string) ($row->name ?? '')),
                ])
                ->filter(fn (array $row) => $row['id'] > 0 && $row['name'] !== '')
                ->values()
                ->all();

            return response()->json(['customers' => $rows]);
        } catch (Throwable $e) {
            Log::error('Paid invoice report customers error: ' . $e->getMessage());

            return response()->json([
                'customers' => [],
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function agents(Request $request): JsonResponse
    {
        if (!$this->authorizeRole($request)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        try {
            $q = trim((string) $request->input('q', ''));
            $rows = DB::connection('sales')->table('sales_notes')
                ->whereNotNull('salesman')
                ->whereRaw("TRIM(salesman) != ''")
                ->distinct()
                ->orderBy('salesman')
                ->pluck('salesman')
                ->map(fn ($name) => trim((string) $name))
                ->filter(fn ($name) => $name !== '')
                ->unique(fn ($name) => mb_strtoupper($name))
                ->values()
                ->all();

            if (!in_array('UNASSIGNED', array_map('mb_strtoupper', $rows), true)) {
                $rows[] = 'Unassigned';
            }

            if ($q !== '') {
                $needle = mb_strtolower($q);
                $rows = array_values(array_filter(
                    $rows,
                    fn (string $name) => str_contains(mb_strtolower($name), $needle)
                ));
            }

            return response()->json(['agents' => $rows]);
        } catch (Throwable $e) {
            Log::error('Paid invoice report agents error: ' . $e->getMessage());

            return response()->json([
                'agents' => [],
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function suppliers(Request $request): JsonResponse
    {
        if (!$this->authorizeRole($request)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        try {
            $q = trim((string) $request->input('q', ''));
            $query = DB::connection('masterlist')->table('suppliers')
                ->whereRaw("UPPER(TRIM(COALESCE(status, 'Active'))) != 'INACTIVE'")
                ->select('id', 'name');

            if ($q !== '') {
                $query->where('name', 'LIKE', '%' . $q . '%');
            }

            $rows = $query->orderBy('name')
                ->get()
                ->map(fn ($row) => [
                    'id' => (int) $row->id,
                    'name' => trim((string) ($row->name ?? '')),
                ])
                ->filter(fn (array $row) => $row['id'] > 0 && $row['name'] !== '')
                ->values()
                ->all();

            return response()->json(['suppliers' => $rows]);
        } catch (Throwable $e) {
            Log::error('Paid invoice report suppliers error: ' . $e->getMessage());

            return response()->json([
                'suppliers' => [],
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function data(Request $request): JsonResponse
    {
        if (!$this->authorizeRole($request)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        try {
            $report = $this->buildReportData($request);

            return response()->json($report);
        } catch (Throwable $e) {
            Log::error('Paid invoice report data error: ' . $e->getMessage(), [
                'exception' => $e::class,
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function exportExcel(Request $request): BinaryFileResponse|JsonResponse
    {
        if (!$this->authorizeRole($request)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        try {
            $report = $this->buildReportData($request);
            $isPaidOnly = ($report['payment_status'] ?? 'both') === 'paid';
            $prefix = $report['report_type'] === 'purchase_order'
                ? ($isPaidOnly ? 'purchase-order-paid-report-' : 'purchase-order-report-')
                : ($isPaidOnly ? 'sales-order-paid-report-' : 'sales-order-report-');

            $filename = $prefix . Carbon::now('Asia/Manila')->format('Ymd-His') . '.xlsx';

            return Excel::download(new PaidInvoiceReportExport($report), $filename);
        } catch (Throwable $e) {
            Log::error('Paid invoice report Excel export error: ' . $e->getMessage(), [
                'exception' => $e::class,
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    private function authorizeRole(Request $request): bool
    {
        $user = session('user');
        if (!$user) {
            return false;
        }

        if (is_array($user)) {
            $user = (object) $user;
        }

        $allowedTypes = $request->route()?->defaults['allowed_types'] ?? null;
        if (!is_array($allowedTypes) || $allowedTypes === []) {
            return true;
        }

        return in_array((int) ($user->account_type ?? 0), array_map('intval', $allowedTypes), true);
    }

    // W68_PAID_UNPAID_REPORT_TYPE_20261212
    public function buildReportData(Request $request): array
    {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(300);

        foreach (['sales', 'accounting', 'purchase', 'masterlist'] as $connName) {
            try {
                DB::connection($connName)->disableQueryLog();
            } catch (Throwable) {
                // Ignore unconfigured connections in unit/mock environments.
            }
        }

        $reportType = self::normalizeReportType((string) $request->input('report_type', 'sales_order'));
        $paymentStatus = self::normalizePaymentStatus((string) $request->input('payment_status', 'both'));
        $includeUnpaid = $paymentStatus === 'both';
        $dateType = self::normalizeDateType((string) $request->input('date_type', 'annual'));
        $date = trim((string) $request->input('date', ''));
        $dateFrom = trim((string) $request->input('date_from', ''));
        $dateTo = trim((string) $request->input('date_to', ''));

        $dateBounds = self::resolveDateBounds($dateType, $date, $dateFrom, $dateTo);
        [$dateTypeLabel, $dateValueLabel] = self::buildDateLabels($dateType, $date, $dateFrom, $dateTo);

        if ($reportType === 'purchase_order') {
            $supplierIds = self::parseIdList($request->input('supplier_ids', []), $request->input('supplier_id'));
            $supplierNames = self::parseNameList($request->input('supplier_names', []), $request->input('supplier'));
            $groups = $this->buildPaidPurchaseOrderGroups($dateBounds, $supplierIds, $supplierNames, $includeUnpaid);
        } else {
            $customerIds = self::parseIdList($request->input('customer_ids', []), $request->input('customer_id'));
            $customerNames = self::parseNameList($request->input('customer_names', []), $request->input('customer'));
            $salesman = trim((string) ($request->input('salesman', $request->input('agent', '')) ?? ''));
            $groups = $this->buildPaidSalesOrderGroups($dateBounds, $customerIds, $customerNames, $salesman, $includeUnpaid);
        }

        $grandTotalAmount = 0.0;
        $grandTotalPaid = 0.0;
        $grandTotalBalance = 0.0;
        $grandTotalInvoices = 0;

        foreach ($groups as $group) {
            $grandTotalAmount += (float) ($group['total_amount'] ?? 0);
            $grandTotalPaid += (float) ($group['total_paid'] ?? 0);
            $grandTotalBalance += (float) ($group['total_balance'] ?? 0);
            $grandTotalInvoices += (int) ($group['total_invoices'] ?? 0);
        }

        return [
            'success' => true,
            'report_type' => $reportType,
            'payment_status' => $paymentStatus,
            'payment_status_label' => $paymentStatus === 'paid' ? 'PAID ONLY' : 'BOTH (PAID & UNPAID)',
            'report_title' => $reportType === 'purchase_order' ? 'PURCHASE ORDER REPORT' : 'SALES ORDER REPORT',
            'date_type' => $dateType,
            'date_type_label' => $dateTypeLabel,
            'date_value_label' => $dateValueLabel,
            'groups' => $groups,
            'grand_total_amount' => round($grandTotalAmount, 2),
            'grand_total_paid' => round($grandTotalPaid, 2),
            'grand_total_balance' => round($grandTotalBalance, 2),
            'grand_total_invoices' => $grandTotalInvoices,
        ];
    }

    /**
     * @param array{start:?string,end:?string} $dateBounds
     * @param int[] $customerIds
     * @param string[] $customerNames
     * @return array<int,array<string,mixed>>
     */
    private function buildPaidSalesOrderGroups(
        array $dateBounds,
        array $customerIds,
        array $customerNames,
        string $salesman,
        bool $includeUnpaid = false
    ): array {
        $canonicalCustomers = $this->loadCustomerMasterMap();
        $canonicalCustomerNameToIds = self::buildCanonicalNameIndex($canonicalCustomers);

        $normalizedCustomerIds = [];
        foreach ($customerIds as $cid) {
            self::addSelectedIdWithSameNameSiblings(
                $normalizedCustomerIds,
                (int) $cid,
                $canonicalCustomers,
                $canonicalCustomerNameToIds,
                true
            );
        }

        $exactNameLookup = [];
        $namesCoveredBySelectedIds = [];
        foreach ($normalizedCustomerIds as $normId => $_) {
            if (isset($canonicalCustomers[$normId])) {
                $normName = self::normalizeEntityNameKey($canonicalCustomers[$normId]);
                if ($normName !== '') {
                    $exactNameLookup[$normName] = true;
                    $namesCoveredBySelectedIds[$normName] = true;
                }
            }
        }

        $partialNameTerms = [];
        foreach ($customerNames as $cname) {
            $key = self::normalizeEntityNameKey($cname);
            if ($key === '' || $key === 'SELECT ALL' || $key === 'ALL') {
                continue;
            }
            $exactNameLookup[$key] = true;
            if (isset($namesCoveredBySelectedIds[$key])) {
                continue;
            }
            if (isset($canonicalCustomerNameToIds[$key])) {
                foreach ($canonicalCustomerNameToIds[$key] as $matchedId) {
                    $normalizedCustomerIds[$matchedId] = true;
                }
            }
            // Also check substring matches when the name was typed without an explicit ID
            // (e.g., typing "LAZADA" matches "LAZADA ONLINE BUYERS" as well as "LAZADA").
            $partialNameTerms[$key] = $key;
        }

        $hasCustomerFilter = $normalizedCustomerIds !== [] || $exactNameLookup !== [] || $partialNameTerms !== [];

        $salesmanClean = trim($salesman);
        $hasSalesmanFilter = $salesmanClean !== ''
            && strcasecmp($salesmanClean, 'Select All') !== 0
            && strcasecmp($salesmanClean, 'All') !== 0;
        $salesmanLower = mb_strtolower($salesmanClean);

        $matchesSalesman = static function (string $docSalesman) use ($hasSalesmanFilter, $salesmanLower): bool {
            if (!$hasSalesmanFilter) {
                return true;
            }
            return str_contains(mb_strtolower($docSalesman), $salesmanLower);
        };

        $resolveCustomerIdentity = static function (int $docCustomerId, string $docCustomerName) use (
            $canonicalCustomers,
            $canonicalCustomerNameToIds
        ): array {
            $normCid = self::normalizeCustomerGroupId($docCustomerId);
            $rawTrimmed = trim($docCustomerName);

            if ($normCid > 0 && isset($canonicalCustomers[$normCid])) {
                return [
                    'customer_id' => $normCid,
                    'customer_name' => $canonicalCustomers[$normCid],
                    'group_key' => 'id:' . $normCid,
                ];
            }

            $rawNormKey = self::normalizeEntityNameKey($rawTrimmed);
            if ($rawNormKey !== '' && $rawNormKey !== 'UNKNOWN' && isset($canonicalCustomerNameToIds[$rawNormKey])) {
                $resolvedId = (int) $canonicalCustomerNameToIds[$rawNormKey][0];
                return [
                    'customer_id' => $resolvedId,
                    'customer_name' => $canonicalCustomers[$resolvedId] ?? $rawTrimmed,
                    'group_key' => 'id:' . $resolvedId,
                ];
            }

            $displayCustomer = $rawTrimmed !== ''
                ? $rawTrimmed
                : ($normCid > 0 && $normCid !== 1 ? ('Customer #' . $normCid) : 'Unknown Customer');

            return [
                'customer_id' => ($normCid > 1) ? $normCid : 0,
                'customer_name' => $displayCustomer,
                'group_key' => 'name:' . self::normalizeEntityNameKey($displayCustomer),
            ];
        };

        $matchesCustomer = static function (int $docCustomerId, string $docCustomerName) use (
            $hasCustomerFilter,
            $normalizedCustomerIds,
            $exactNameLookup,
            $partialNameTerms,
            $resolveCustomerIdentity
        ): bool {
            if (!$hasCustomerFilter) {
                return true;
            }

            $resolved = $resolveCustomerIdentity($docCustomerId, $docCustomerName);
            $resolvedCid = (int) $resolved['customer_id'];
            if ($resolvedCid > 0 && isset($normalizedCustomerIds[$resolvedCid])) {
                return true;
            }

            $resolvedNameKey = self::normalizeEntityNameKey((string) $resolved['customer_name']);
            if ($resolvedNameKey !== '' && isset($exactNameLookup[$resolvedNameKey])) {
                return true;
            }

            $rawNameKey = self::normalizeEntityNameKey($docCustomerName);
            if ($rawNameKey !== '' && isset($exactNameLookup[$rawNameKey])) {
                return true;
            }

            foreach ($partialNameTerms as $term) {
                if (
                    ($resolvedNameKey !== '' && str_contains($resolvedNameKey, $term))
                    || ($rawNameKey !== '' && str_contains($rawNameKey, $term))
                ) {
                    return true;
                }
            }

            return false;
        };

        $returnIndex = null;
        $ensureReturnsLoaded = function () use (&$returnIndex): void {
            if ($returnIndex === null) {
                $returnIndex = $this->loadReturnIndex();
            }
        };

        $grouped = [];
        $addPaidRow = static function (
            int $customerId,
            string $customerName,
            string $rawDate,
            string $invoice,
            string $resolvedSalesman,
            float $amount,
            float $paid,
            int $sortId
        ) use (&$grouped, $resolveCustomerIdentity): void {
            $resolved = $resolveCustomerIdentity($customerId, $customerName);
            $groupKey = $resolved['group_key'];

            if (!isset($grouped[$groupKey])) {
                $grouped[$groupKey] = [
                    'customer_id' => (int) $resolved['customer_id'],
                    'customer_name' => (string) $resolved['customer_name'],
                    'rows' => [],
                ];
            }

            $grouped[$groupKey]['rows'][] = [
                'raw_date' => $rawDate,
                'date' => self::formatDisplayDate($rawDate),
                'invoice' => $invoice !== '' ? $invoice : '---',
                'salesman' => $resolvedSalesman !== '' ? $resolvedSalesman : 'Unassigned',
                'amount' => round($amount, 2),
                'paid' => round($paid, 2),
                'balance' => 0.0,
                'status' => 'PAID',
                '_sort_id' => $sortId,
            ];
        };

        // 1. Local & Consignment settled invoices driven by posted process_payment_invoices
        foreach (['sales_order', 'consignment_invoice'] as $sourceType) {
            $settlements = $this->loadPostedSettlementsBySourceType($sourceType);
            if ($settlements === []) {
                continue;
            }

            $sourceIds = array_keys($settlements);
            sort($sourceIds, SORT_NUMERIC);

            foreach (array_chunk($sourceIds, self::DOCUMENT_CHUNK_SIZE) as $idBatch) {
                if ($sourceType === 'sales_order') {
                    $docs = DB::connection('sales')->table('sales_orders as so')
                        ->leftJoin('sales_notes as sn', 'sn.id', '=', 'so.sales_note_id')
                        ->whereIn('so.id', $idBatch)
                        ->where(function ($query) {
                            $query->whereNull('so.order_number')
                                ->orWhere('so.order_number', 'NOT LIKE', 'ONL-%');
                        })
                        ->whereRaw("UPPER(TRIM(COALESCE(so.status, ''))) NOT IN ('CANCELLED', 'CANCELED', 'VOID')")
                        ->where('so.total_amount', '>', 0)
                        ->select(
                            'so.id as source_id',
                            'so.customer_id',
                            'so.customer_name',
                            'so.total_amount as amount',
                            'so.order_number as po_no',
                            'so.invoice_numbers',
                            'sn.sales_number as sales_note_no',
                            'sn.net_total as sales_note_amount',
                            DB::raw("COALESCE(NULLIF(sn.salesman, ''), 'Unassigned') as salesman"),
                            DB::raw("COALESCE(NULLIF(so.created_at, '0000-00-00 00:00:00'), sn.order_date, so.waybill_date) as document_date")
                        )
                        ->get();
                } else {
                    $docs = DB::connection('sales')->table('consignment_invoices as ci')
                        ->leftJoin('sales_notes as sn', 'sn.id', '=', 'ci.sales_note_id')
                        ->whereIn('ci.id', $idBatch)
                        ->whereRaw("UPPER(TRIM(COALESCE(ci.status, ''))) NOT IN ('CANCELLED', 'CANCELED', 'VOID')")
                        ->where('ci.total_amount', '>', 0)
                        ->select(
                            'ci.id as source_id',
                            'ci.customer_id',
                            'ci.customer_name',
                            'ci.total_amount as amount',
                            'ci.invoice_number as po_no',
                            DB::raw('ci.invoice_number as invoice_numbers'),
                            DB::raw('NULL as sales_note_no'),
                            DB::raw('0 as sales_note_amount'),
                            DB::raw("COALESCE(NULLIF(sn.salesman, ''), 'Unassigned') as salesman"),
                            DB::raw("COALESCE(NULLIF(ci.created_at, '0000-00-00 00:00:00'), sn.order_date, ci.waybill_date) as document_date")
                        )
                        ->get();
                }

                if ($docs->isEmpty()) {
                    continue;
                }

                $ensureReturnsLoaded();

                foreach ($docs as $doc) {
                    $docCustomerId = (int) ($doc->customer_id ?? 0);
                    $docCustomerName = (string) ($doc->customer_name ?? '');
                    if ($docCustomerId <= 0 && trim($docCustomerName) === '') {
                        continue;
                    }

                    if (!$matchesCustomer($docCustomerId, $docCustomerName)) {
                        continue;
                    }

                    $resolvedSalesman = trim((string) ($doc->salesman ?? '')) ?: 'Unassigned';
                    if (!$matchesSalesman($resolvedSalesman)) {
                        continue;
                    }

                    $sourceId = (int) $doc->source_id;
                    $settlement = $settlements[$sourceId] ?? null;
                    if (!$settlement) {
                        continue;
                    }

                    $paid = (float) ($settlement['paid'] ?? 0);
                    $recordedAdjustment = (float) ($settlement['adjustment'] ?? 0);
                    if ($paid <= 0.005) {
                        continue;
                    }

                    $rawDate = self::normalizeDateString($doc->document_date ?? null)
                        ?? self::normalizeDateString($settlement['latest_payment_date'] ?? null);
                    if (!self::matchesDocumentDate($rawDate, $dateBounds)) {
                        continue;
                    }

                    $invoiceValues = self::parseInvoiceValues($doc->invoice_numbers ?? null, (string) ($doc->po_no ?? ''));
                    $doc->invoice_no = $invoiceValues !== [] ? implode(', ', $invoiceValues) : (string) ($doc->po_no ?? '');
                    $doc->norm_invoice = self::normalizeInvoiceKey($doc->invoice_no);

                    $amount = (float) ($doc->amount ?? 0);
                    $includeSalesNoteReturnKey = $sourceType === 'sales_order';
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

                    if ($dueAmount > 0.005) {
                        continue;
                    }

                    $addPaidRow(
                        $docCustomerId,
                        $docCustomerName,
                        $rawDate ?? '',
                        $doc->invoice_no,
                        $resolvedSalesman,
                        $amount,
                        $paid,
                        $sourceId
                    );
                }
            }
        }

        // 2. Online settled invoices (finalized ONL-% sales_orders + online_reports settlements)
        $hasOnlineCustomerInFilter = !$hasCustomerFilter;
        if ($hasCustomerFilter) {
            foreach (self::ONLINE_CUSTOMER_IDS as $onlineCid) {
                $normOnlineCid = self::normalizeCustomerGroupId($onlineCid);
                if (isset($normalizedCustomerIds[$normOnlineCid])) {
                    $hasOnlineCustomerInFilter = true;
                    break;
                }
                $onlineNameKey = self::normalizeEntityNameKey((string) ($canonicalCustomers[$normOnlineCid] ?? ''));
                if ($onlineNameKey !== '' && isset($exactNameLookup[$onlineNameKey])) {
                    $hasOnlineCustomerInFilter = true;
                    break;
                }
                if ($onlineNameKey !== '') {
                    foreach ($partialNameTerms as $term) {
                        if (str_contains($onlineNameKey, $term)) {
                            $hasOnlineCustomerInFilter = true;
                            break 2;
                        }
                    }
                }
            }
        }

        if ($hasOnlineCustomerInFilter) {
            $onlineSettlements = $this->loadOnlineSettlementRows();
            if ($onlineSettlements !== []) {
                $ensureReturnsLoaded();
                $onlOrdersByKey = $this->loadFinalizedOnlineOrdersByReportAndInvoice($onlineSettlements);

                // Pre-filter candidate missing report IDs by payment + selected customer before querying online_reports
                $missingReportIds = [];
                foreach ($onlineSettlements as $key => $settlement) {
                    if ((float) ($settlement['paid'] ?? 0) <= 0.005) {
                        continue;
                    }
                    if (!isset($onlOrdersByKey[$key])) {
                        $candCid = (int) ($settlement['customer_id'] ?? 0);
                        $candCname = (string) ($settlement['customer_name'] ?? '');
                        if (!$matchesCustomer($candCid, $candCname)) {
                            continue;
                        }
                        if ((int) ($settlement['source_id'] ?? 0) > 0) {
                            $missingReportIds[(int) $settlement['source_id']] = true;
                        }
                    }
                }

                $onlineReportsById = $this->loadOnlineReportsMetaByIds(array_keys($missingReportIds));

                foreach ($onlineSettlements as $key => $settlement) {
                    $paid = (float) ($settlement['paid'] ?? 0);
                    $recordedAdjustment = (float) ($settlement['adjustment'] ?? 0);
                    if ($paid <= 0.005) {
                        continue;
                    }

                    $onlOrder = $onlOrdersByKey[$key] ?? null;
                    if ($onlOrder !== null) {
                        if (!empty($onlOrder['cancelled'])) {
                            continue;
                        }
                        $docCustomerId = (int) $onlOrder['customer_id'];
                        $docCustomerName = (string) $onlOrder['customer_name'];
                        $resolvedSalesman = $onlOrder['salesman'];
                        $amount = (float) $onlOrder['amount'];
                        $rawDate = $onlOrder['raw_date'] ?? self::normalizeDateString($settlement['latest_payment_date'] ?? null);
                        $invoiceDisplay = $onlOrder['invoice_no'];
                        $sortId = 1000000 + (int) $onlOrder['so_id'];
                    } else {
                        $reportId = (int) ($settlement['source_id'] ?? 0);
                        $reportMeta = $onlineReportsById[$reportId] ?? null;

                        $docCustomerId = (int) ($settlement['customer_id'] ?? 0);
                        $docCustomerName = (string) ($settlement['customer_name'] ?? '');
                        $invoiceDisplay = trim((string) ($settlement['invoice_no'] ?? ''));
                        $normInv = self::normalizeInvoiceKey($invoiceDisplay);

                        $noteMeta = $reportMeta['notes'][$normInv] ?? null;
                        $resolvedSalesman = trim((string) ($noteMeta['salesman'] ?? ($reportMeta['default_salesman'] ?? ''))) ?: 'Unassigned';
                        $rawDate = self::normalizeDateString($noteMeta['order_date'] ?? null)
                            ?? self::normalizeDateString($reportMeta['default_order_date'] ?? null)
                            ?? self::normalizeDateString($reportMeta['created_at'] ?? null)
                            ?? self::normalizeDateString($settlement['latest_payment_date'] ?? null);

                        $amount = (float) ($settlement['invoice_amount'] ?? 0);
                        $sortId = 2000000 + $reportId;
                    }

                    if ($amount <= 0) {
                        continue;
                    }
                    if (!$matchesCustomer($docCustomerId, $docCustomerName)) {
                        continue;
                    }
                    if (!$matchesSalesman($resolvedSalesman)) {
                        continue;
                    }
                    if (!self::matchesDocumentDate($rawDate, $dateBounds)) {
                        continue;
                    }

                    $pseudoDoc = (object) [
                        'customer_id' => $docCustomerId,
                        'invoice_no' => $invoiceDisplay,
                        'norm_invoice' => self::normalizeInvoiceKey($invoiceDisplay),
                        'po_no' => $invoiceDisplay,
                        'sales_note_no' => null,
                    ];

                    $returned = self::sumDocumentReturns(
                        $pseudoDoc,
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

                    if ($dueAmount > 0.005) {
                        continue;
                    }

                    $addPaidRow(
                        $docCustomerId,
                        $docCustomerName,
                        $rawDate ?? '',
                        $invoiceDisplay,
                        $resolvedSalesman,
                        $amount,
                        $paid,
                        $sortId
                    );
                }
            }
        }

        // 3. Legacy unmatched posted settlements (if any match filters)
        if ($matchesSalesman('Unassigned')) {
            $legacyRows = $this->loadLegacyUnmatchedSettlements();
            foreach ($legacyRows as $row) {
                $paid = (float) ($row->paid_amount ?? 0);
                $adj = (float) ($row->adjustment ?? 0);
                $amount = (float) ($row->invoice_amount ?? 0);
                if ($amount <= 0 || $paid <= 0.005) {
                    continue;
                }
                if (max($amount - $paid - $adj, 0) > 0.005) {
                    continue;
                }

                $docCustomerId = (int) ($row->customer_id ?? 0);
                $docCustomerName = (string) ($row->customer_name ?? '');
                if (!$matchesCustomer($docCustomerId, $docCustomerName)) {
                    continue;
                }

                $rawDate = self::normalizeDateString($row->payment_date ?? null);
                if (!self::matchesDocumentDate($rawDate, $dateBounds)) {
                    continue;
                }

                $addPaidRow(
                    $docCustomerId,
                    $docCustomerName,
                    $rawDate ?? '',
                    trim((string) ($row->invoice_no ?? '---')),
                    'Unassigned',
                    $amount,
                    $paid,
                    3000000 + (int) ($row->id ?? 0)
                );
            }
        }

        if ($includeUnpaid) {
            $this->appendUnpaidSalesOrdersToGroups(
                $dateBounds,
                $grouped,
                $matchesCustomer,
                $matchesSalesman,
                $resolveCustomerIdentity,
                function () use (&$returnIndex, $ensureReturnsLoaded): array {
                    $ensureReturnsLoaded();
                    return $returnIndex ?? ['records' => [], 'keys' => []];
                }
            );
        }

        return self::finalizeSalesGroups($grouped);
    }

    /**
     * @param array{start:?string,end:?string} $dateBounds
     * @param int[] $supplierIds
     * @param string[] $supplierNames
     * @return array<int,array<string,mixed>>
     */
    private function buildPaidPurchaseOrderGroups(
        array $dateBounds,
        array $supplierIds,
        array $supplierNames,
        bool $includeUnpaid = false
    ): array {
        $canonicalSuppliers = $this->loadSupplierMasterMap();
        $canonicalSupplierNameToIds = self::buildCanonicalNameIndex($canonicalSuppliers);

        $selectedIds = [];
        foreach ($supplierIds as $sid) {
            self::addSelectedIdWithSameNameSiblings(
                $selectedIds,
                (int) $sid,
                $canonicalSuppliers,
                $canonicalSupplierNameToIds,
                false
            );
        }

        $namesCoveredBySelectedIds = [];
        foreach ($selectedIds as $sid => $_) {
            if (isset($canonicalSuppliers[$sid])) {
                $normName = self::normalizeEntityNameKey($canonicalSuppliers[$sid]);
                if ($normName !== '') {
                    $namesCoveredBySelectedIds[$normName] = true;
                }
            }
        }

        $partialNameTerms = [];
        foreach ($supplierNames as $sname) {
            $key = self::normalizeEntityNameKey($sname);
            if ($key === '' || $key === 'SELECT ALL' || $key === 'ALL') {
                continue;
            }
            if (isset($namesCoveredBySelectedIds[$key])) {
                continue;
            }
            if (isset($canonicalSupplierNameToIds[$key])) {
                foreach ($canonicalSupplierNameToIds[$key] as $matchedId) {
                    $selectedIds[$matchedId] = true;
                }
            }
            $partialNameTerms[$key] = $key;
        }

        // Resolve partial typed supplier names to matching canonical supplier IDs
        if ($partialNameTerms !== []) {
            foreach ($canonicalSuppliers as $sid => $sname) {
                $normSname = self::normalizeEntityNameKey($sname);
                if ($normSname === '') {
                    continue;
                }
                foreach ($partialNameTerms as $term) {
                    if (str_contains($normSname, $term)) {
                        $selectedIds[(int) $sid] = true;
                        break;
                    }
                }
            }
        }

        $hasSupplierFilter = $selectedIds !== [] || $partialNameTerms !== [];
        if ($hasSupplierFilter && $selectedIds === []) {
            return [];
        }

        $grouped = [];

        if ($hasSupplierFilter) {
            $candidateOrders = DB::connection('purchase')->table('purchase_orders as po')
                ->whereIn('po.supplier_id', array_keys($selectedIds))
                ->whereRaw("UPPER(TRIM(COALESCE(po.status, ''))) NOT IN ('CANCELLED', 'CANCELED', 'VOID')")
                ->get([
                    'po.id',
                    'po.po_number',
                    'po.supplier_invoice_number',
                    'po.supplier_id',
                    'po.date',
                    'po.total_amount',
                    'po.actual_total_amount',
                    'po.created_at',
                ])
                ->filter(function ($order) use ($dateBounds): bool {
                    $rawDate = self::normalizeDateString($order->date ?? null)
                        ?? self::normalizeDateString($order->created_at ?? null);
                    return self::matchesDocumentDate($rawDate, $dateBounds);
                })
                ->values();

            if ($candidateOrders->isEmpty()) {
                return [];
            }

            foreach ($candidateOrders->chunk(self::DOCUMENT_CHUNK_SIZE) as $orderBatch) {
                $batchPoIds = $orderBatch->pluck('id')->map(fn ($id) => (int) $id)->all();
                $settlementsByPo = $this->loadPostedPoVoucherSettlements($batchPoIds);
                if ($settlementsByPo === []) {
                    continue;
                }
                $this->appendPaidPurchaseOrdersToGroups(
                    $orderBatch,
                    $dateBounds,
                    $canonicalSuppliers,
                    $settlementsByPo,
                    $grouped
                );
            }

            if ($includeUnpaid) {
                $this->appendUnpaidPurchaseOrdersToGroups(
                    $dateBounds,
                    $canonicalSuppliers,
                    array_keys($selectedIds),
                    true,
                    $grouped
                );
            }

            return self::finalizePurchaseGroups($grouped);
        }

        $settlementsByPo = $this->loadPostedPoVoucherSettlements();
        if ($settlementsByPo === []) {
            if ($includeUnpaid) {
                $this->appendUnpaidPurchaseOrdersToGroups($dateBounds, $canonicalSuppliers, [], false, $grouped);
            }
            return self::finalizePurchaseGroups($grouped);
        }

        $poIds = array_keys($settlementsByPo);
        sort($poIds, SORT_NUMERIC);

        foreach (array_chunk($poIds, self::DOCUMENT_CHUNK_SIZE) as $idBatch) {
            $orders = DB::connection('purchase')->table('purchase_orders as po')
                ->whereIn('po.id', $idBatch)
                ->where('po.supplier_id', '>', 0)
                ->whereRaw("UPPER(TRIM(COALESCE(po.status, ''))) NOT IN ('CANCELLED', 'CANCELED', 'VOID')")
                ->get([
                    'po.id',
                    'po.po_number',
                    'po.supplier_invoice_number',
                    'po.supplier_id',
                    'po.date',
                    'po.total_amount',
                    'po.actual_total_amount',
                    'po.created_at',
                ]);

            if ($orders->isEmpty()) {
                continue;
            }

            $this->appendPaidPurchaseOrdersToGroups(
                $orders,
                $dateBounds,
                $canonicalSuppliers,
                $settlementsByPo,
                $grouped
            );
        }

        if ($includeUnpaid) {
            $this->appendUnpaidPurchaseOrdersToGroups($dateBounds, $canonicalSuppliers, [], false, $grouped);
        }

        return self::finalizePurchaseGroups($grouped);
    }

    /**
     * @param \Illuminate\Support\Collection<int,object> $orders
     * @param array{start:?string,end:?string} $dateBounds
     * @param array<int,string> $canonicalSuppliers
     * @param array<int,float> $settlementsByPo
     * @param array<int,array{supplier_id:int,supplier_name:string,rows:array<int,array<string,mixed>>}> $grouped
     */
    private function appendPaidPurchaseOrdersToGroups(
        $orders,
        array $dateBounds,
        array $canonicalSuppliers,
        array $settlementsByPo,
        array &$grouped
    ): void {
        $batchPoIds = $orders->pluck('id')->map(fn ($id) => (int) $id)->all();
        $suddenReturns = $this->loadPoSuddenReturns($batchPoIds);
        $purchaseReturns = $this->loadPoPurchaseReturns($batchPoIds);
        $itemTotals = null;

        foreach ($orders as $order) {
            $poId = (int) $order->id;
            $supplierId = (int) $order->supplier_id;
            $supplierName = trim((string) ($canonicalSuppliers[$supplierId] ?? ('Supplier #' . $supplierId)));

            $rawDate = self::normalizeDateString($order->date ?? null)
                ?? self::normalizeDateString($order->created_at ?? null);
            if (!self::matchesDocumentDate($rawDate, $dateBounds)) {
                continue;
            }

            $actualAmount = (float) ($order->actual_total_amount ?? 0);
            $totalAmount = (float) ($order->total_amount ?? 0);
            $amount = $actualAmount > 0 ? $actualAmount : $totalAmount;
            if ($amount <= 0) {
                if ($itemTotals === null) {
                    $itemTotals = $this->loadPoItemTotals($batchPoIds);
                }
                $amount = (float) ($itemTotals[$poId] ?? 0);
            }
            if ($amount <= 0) {
                continue;
            }

            $paidEff = (float) ($settlementsByPo[$poId] ?? 0);
            if ($paidEff <= 0.005) {
                continue;
            }

            $srAmt = (float) ($suddenReturns[$poId] ?? 0);
            $prAmt = (float) ($purchaseReturns[$poId] ?? 0);
            $dueAmount = max($amount - $paidEff - $srAmt - $prAmt, 0.0);

            if ($dueAmount > 0.005) {
                continue;
            }

            $invoiceNo = trim((string) ($order->supplier_invoice_number ?: ''));
            if ($invoiceNo === '') {
                $invoiceNo = trim((string) ($order->po_number ?: '---'));
            }

            if (!isset($grouped[$supplierId])) {
                $grouped[$supplierId] = [
                    'supplier_id' => $supplierId,
                    'supplier_name' => $supplierName,
                    'rows' => [],
                ];
            }

            $grouped[$supplierId]['rows'][] = [
                'raw_date' => $rawDate ?? '',
                'date' => self::formatDisplayDate($rawDate),
                'invoice' => $invoiceNo !== '' ? $invoiceNo : '---',
                'amount' => round($amount, 2),
                'paid' => round($paidEff, 2),
                'balance' => 0.0,
                'status' => 'PAID',
                '_sort_id' => $poId,
            ];
        }
    }

    /**
     * Adds only documents that still have a balance, so fully paid rows from the
     * existing paid-invoice passes are never duplicated.
     *
     * @param array{start:?string,end:?string} $dateBounds
     * @param array<string,array{customer_id:int,customer_name:string,rows:array<int,array<string,mixed>>}> $grouped
     * @param callable(int,string):bool $matchesCustomer
     * @param callable(string):bool $matchesSalesman
     * @param callable(int,string):array{group_key:string,customer_id:int,customer_name:string} $resolveCustomerIdentity
     * @param callable():array{records:array<int,array<string,mixed>>,keys:array<string,int[]>} $getReturnIndex
     */
    private function appendUnpaidSalesOrdersToGroups(
        array $dateBounds,
        array &$grouped,
        callable $matchesCustomer,
        callable $matchesSalesman,
        callable $resolveCustomerIdentity,
        callable $getReturnIndex
    ): void {
        $returnIndex = $getReturnIndex();

        $addRow = static function (
            int $customerId,
            string $customerName,
            string $rawDate,
            string $invoice,
            string $resolvedSalesman,
            float $amount,
            float $paid,
            float $balance,
            string $status,
            int $sortId
        ) use (&$grouped, $resolveCustomerIdentity): void {
            $resolved = $resolveCustomerIdentity($customerId, $customerName);
            $groupKey = $resolved['group_key'];

            if (!isset($grouped[$groupKey])) {
                $grouped[$groupKey] = [
                    'customer_id' => (int) $resolved['customer_id'],
                    'customer_name' => (string) $resolved['customer_name'],
                    'rows' => [],
                ];
            }

            $grouped[$groupKey]['rows'][] = [
                'raw_date' => $rawDate,
                'date' => self::formatDisplayDate($rawDate),
                'invoice' => $invoice !== '' ? $invoice : '---',
                'salesman' => $resolvedSalesman !== '' ? $resolvedSalesman : 'Unassigned',
                'amount' => round($amount, 2),
                'paid' => round($paid, 2),
                'balance' => round($balance, 2),
                'status' => $status,
                '_sort_id' => $sortId,
            ];
        };

        // Local sales orders and consignment invoices with an outstanding balance.
        foreach (['sales_order', 'consignment_invoice'] as $sourceType) {
            $settlements = $this->loadPostedSettlementsBySourceType($sourceType);
            $lastId = 0;

            while (true) {
                if ($sourceType === 'sales_order') {
                    $query = DB::connection('sales')->table('sales_orders as so')
                        ->leftJoin('sales_notes as sn', 'sn.id', '=', 'so.sales_note_id')
                        ->where('so.id', '>', $lastId)
                        ->where(function ($q) {
                            $q->whereNull('so.order_number')
                                ->orWhere('so.order_number', 'NOT LIKE', 'ONL-%');
                        })
                        ->whereRaw("UPPER(TRIM(COALESCE(so.status, ''))) NOT IN ('CANCELLED', 'CANCELED', 'VOID')")
                        ->where('so.total_amount', '>', 0)
                        ->select(
                            'so.id as source_id',
                            'so.customer_id',
                            'so.customer_name',
                            'so.total_amount as amount',
                            'so.order_number as po_no',
                            'so.invoice_numbers',
                            'sn.sales_number as sales_note_no',
                            'sn.net_total as sales_note_amount',
                            DB::raw("COALESCE(NULLIF(sn.salesman, ''), 'Unassigned') as salesman"),
                            DB::raw("COALESCE(NULLIF(so.created_at, '0000-00-00 00:00:00'), sn.order_date, so.waybill_date) as document_date")
                        );
                    self::applyDocumentDateBounds(
                        $query,
                        "COALESCE(NULLIF(so.created_at, '0000-00-00 00:00:00'), sn.order_date, so.waybill_date)",
                        $dateBounds
                    );
                } else {
                    $query = DB::connection('sales')->table('consignment_invoices as ci')
                        ->leftJoin('sales_notes as sn', 'sn.id', '=', 'ci.sales_note_id')
                        ->where('ci.id', '>', $lastId)
                        ->whereRaw("UPPER(TRIM(COALESCE(ci.status, ''))) NOT IN ('CANCELLED', 'CANCELED', 'VOID')")
                        ->where('ci.total_amount', '>', 0)
                        ->select(
                            'ci.id as source_id',
                            'ci.customer_id',
                            'ci.customer_name',
                            'ci.total_amount as amount',
                            'ci.invoice_number as po_no',
                            DB::raw('ci.invoice_number as invoice_numbers'),
                            DB::raw('NULL as sales_note_no'),
                            DB::raw('0 as sales_note_amount'),
                            DB::raw("COALESCE(NULLIF(sn.salesman, ''), 'Unassigned') as salesman"),
                            DB::raw("COALESCE(NULLIF(ci.created_at, '0000-00-00 00:00:00'), sn.order_date, ci.waybill_date) as document_date")
                        );
                    self::applyDocumentDateBounds(
                        $query,
                        "COALESCE(NULLIF(ci.created_at, '0000-00-00 00:00:00'), sn.order_date, ci.waybill_date)",
                        $dateBounds
                    );
                }

                $docs = $query
                    ->orderBy($sourceType === 'sales_order' ? 'so.id' : 'ci.id')
                    ->limit(self::DOCUMENT_CHUNK_SIZE)
                    ->get();

                if ($docs->isEmpty()) {
                    break;
                }

                $lastId = (int) $docs->last()->source_id;
                $includeSalesNoteReturnKey = $sourceType === 'sales_order';

                foreach ($docs as $doc) {
                    $docCustomerId = (int) ($doc->customer_id ?? 0);
                    $docCustomerName = (string) ($doc->customer_name ?? '');
                    if ($docCustomerId <= 0 && trim($docCustomerName) === '') {
                        continue;
                    }
                    if (!$matchesCustomer($docCustomerId, $docCustomerName)) {
                        continue;
                    }

                    $resolvedSalesman = trim((string) ($doc->salesman ?? '')) ?: 'Unassigned';
                    if (!$matchesSalesman($resolvedSalesman)) {
                        continue;
                    }

                    $rawDate = self::normalizeDateString($doc->document_date ?? null);
                    if (!self::matchesDocumentDate($rawDate, $dateBounds)) {
                        continue;
                    }

                    $amount = (float) ($doc->amount ?? 0);
                    if ($amount <= 0) {
                        continue;
                    }

                    $sourceId = (int) $doc->source_id;
                    $settlement = $settlements[$sourceId] ?? null;
                    $paid = (float) ($settlement['paid'] ?? 0);
                    $recordedAdjustment = (float) ($settlement['adjustment'] ?? 0);

                    $invoiceValues = self::parseInvoiceValues($doc->invoice_numbers ?? null, (string) ($doc->po_no ?? ''));
                    $invoiceNo = $invoiceValues !== [] ? implode(', ', $invoiceValues) : (string) ($doc->po_no ?? '');
                    $doc->invoice_no = $invoiceNo;
                    $doc->norm_invoice = self::normalizeInvoiceKey($invoiceNo);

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

                    if ($dueAmount <= 0.005) {
                        continue;
                    }

                    $addRow(
                        $docCustomerId,
                        $docCustomerName,
                        $rawDate ?? '',
                        $invoiceNo,
                        $resolvedSalesman,
                        $amount,
                        $paid,
                        $dueAmount,
                        $paid > 0.005 ? 'PARTIAL' : 'UNPAID',
                        ($sourceType === 'sales_order' ? 4000000 : 5000000) + $sourceId
                    );
                }
            }
        }

        // Online ONL-% orders with no settled amount still owe their full balance.
        $onlineSettlements = $this->loadOnlineSettlementRows();
        $lastId = 0;

        while (true) {
            $query = DB::connection('sales')->table('sales_orders as so')
                ->leftJoin('sales_notes as sn', 'sn.id', '=', 'so.sales_note_id')
                ->where('so.order_number', 'LIKE', 'ONL-%')
                ->where('so.id', '>', $lastId)
                ->whereRaw("UPPER(TRIM(COALESCE(so.status, ''))) NOT IN ('CANCELLED', 'CANCELED', 'VOID')")
                ->where('so.total_amount', '>', 0)
                ->select(
                    'so.id as source_id',
                    'so.order_number',
                    'so.invoice_numbers',
                    'so.customer_id',
                    'so.customer_name',
                    'so.total_amount as amount',
                    DB::raw("COALESCE(NULLIF(sn.salesman, ''), 'Unassigned') as salesman"),
                    DB::raw("COALESCE(NULLIF(so.created_at, '0000-00-00 00:00:00'), sn.order_date, so.waybill_date) as document_date")
                );
            self::applyDocumentDateBounds(
                $query,
                "COALESCE(NULLIF(so.created_at, '0000-00-00 00:00:00'), sn.order_date, so.waybill_date)",
                $dateBounds
            );

            $docs = $query->orderBy('so.id')->limit(self::DOCUMENT_CHUNK_SIZE)->get();
            if ($docs->isEmpty()) {
                break;
            }

            $lastId = (int) $docs->last()->source_id;

            foreach ($docs as $doc) {
                if (!preg_match('/^ONL-(\d+)-/', (string) ($doc->order_number ?? ''), $matches)) {
                    continue;
                }

                $docCustomerId = (int) ($doc->customer_id ?? 0);
                $docCustomerName = (string) ($doc->customer_name ?? '');
                if ($docCustomerId <= 0 && trim($docCustomerName) === '') {
                    continue;
                }
                if (!$matchesCustomer($docCustomerId, $docCustomerName)) {
                    continue;
                }

                $resolvedSalesman = trim((string) ($doc->salesman ?? '')) ?: 'Unassigned';
                if (!$matchesSalesman($resolvedSalesman)) {
                    continue;
                }

                $rawDate = self::normalizeDateString($doc->document_date ?? null);
                if (!self::matchesDocumentDate($rawDate, $dateBounds)) {
                    continue;
                }

                $amount = (float) ($doc->amount ?? 0);
                if ($amount <= 0) {
                    continue;
                }

                $reportId = (int) $matches[1];
                $invoiceValues = self::parseInvoiceValues($doc->invoice_numbers ?? null, (string) ($doc->order_number ?? ''));
                $invoiceNo = $invoiceValues !== [] ? implode(', ', $invoiceValues) : (string) ($doc->order_number ?? '');

                $paid = 0.0;
                $recordedAdjustment = 0.0;
                foreach ($invoiceValues as $invoiceValue) {
                    $settlementKey = $reportId . ':' . self::normalizeInvoiceKey((string) $invoiceValue);
                    if (!isset($onlineSettlements[$settlementKey])) {
                        continue;
                    }
                    $paid += (float) ($onlineSettlements[$settlementKey]['paid'] ?? 0);
                    $recordedAdjustment += (float) ($onlineSettlements[$settlementKey]['adjustment'] ?? 0);
                }

                $pseudoDoc = (object) [
                    'customer_id' => $docCustomerId,
                    'invoice_no' => $invoiceNo,
                    'norm_invoice' => self::normalizeInvoiceKey($invoiceNo),
                    'po_no' => $invoiceNo,
                    'sales_note_no' => null,
                ];

                $returned = self::sumDocumentReturns(
                    $pseudoDoc,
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

                if ($dueAmount <= 0.005) {
                    continue;
                }

                $addRow(
                    $docCustomerId,
                    $docCustomerName,
                    $rawDate ?? '',
                    $invoiceNo,
                    $resolvedSalesman,
                    $amount,
                    $paid,
                    $dueAmount,
                    $paid > 0.005 ? 'PARTIAL' : 'UNPAID',
                    6000000 + (int) $doc->source_id
                );
            }
        }
    }

    /**
     * @param array{start:?string,end:?string} $dateBounds
     * @param array<int,string> $canonicalSuppliers
     * @param int[] $selectedIds
     * @param array<int,array{supplier_id:int,supplier_name:string,rows:array<int,array<string,mixed>>}> $grouped
     */
    private function appendUnpaidPurchaseOrdersToGroups(
        array $dateBounds,
        array $canonicalSuppliers,
        array $selectedIds,
        bool $hasSupplierFilter,
        array &$grouped
    ): void {
        if ($hasSupplierFilter && $selectedIds === []) {
            return;
        }

        $lastId = 0;

        while (true) {
            $query = DB::connection('purchase')->table('purchase_orders as po')
                ->where('po.id', '>', $lastId)
                ->where('po.supplier_id', '>', 0)
                ->whereRaw("UPPER(TRIM(COALESCE(po.status, ''))) NOT IN ('CANCELLED', 'CANCELED', 'VOID')");

            if ($hasSupplierFilter) {
                $query->whereIn('po.supplier_id', $selectedIds);
            }

            self::applyDocumentDateBounds(
                $query,
                "COALESCE(NULLIF(po.date, '0000-00-00'), po.created_at)",
                $dateBounds
            );

            $orders = $query
                ->orderBy('po.id')
                ->limit(self::DOCUMENT_CHUNK_SIZE)
                ->get([
                    'po.id',
                    'po.po_number',
                    'po.supplier_invoice_number',
                    'po.supplier_id',
                    'po.date',
                    'po.total_amount',
                    'po.actual_total_amount',
                    'po.created_at',
                ]);

            if ($orders->isEmpty()) {
                break;
            }

            $lastId = (int) $orders->last()->id;
            $batchPoIds = $orders->pluck('id')->map(fn ($id) => (int) $id)->all();
            $settlementsByPo = $this->loadPostedPoVoucherSettlements($batchPoIds);
            $suddenReturns = $this->loadPoSuddenReturns($batchPoIds);
            $purchaseReturns = $this->loadPoPurchaseReturns($batchPoIds);
            $itemTotals = null;

            foreach ($orders as $order) {
                $poId = (int) $order->id;
                $supplierId = (int) $order->supplier_id;
                $supplierName = trim((string) ($canonicalSuppliers[$supplierId] ?? ('Supplier #' . $supplierId)));

                $rawDate = self::normalizeDateString($order->date ?? null)
                    ?? self::normalizeDateString($order->created_at ?? null);
                if (!self::matchesDocumentDate($rawDate, $dateBounds)) {
                    continue;
                }

                $actualAmount = (float) ($order->actual_total_amount ?? 0);
                $totalAmount = (float) ($order->total_amount ?? 0);
                $amount = $actualAmount > 0 ? $actualAmount : $totalAmount;
                if ($amount <= 0) {
                    if ($itemTotals === null) {
                        $itemTotals = $this->loadPoItemTotals($batchPoIds);
                    }
                    $amount = (float) ($itemTotals[$poId] ?? 0);
                }
                if ($amount <= 0) {
                    continue;
                }

                $paid = (float) ($settlementsByPo[$poId] ?? 0);
                $srAmt = (float) ($suddenReturns[$poId] ?? 0);
                $prAmt = (float) ($purchaseReturns[$poId] ?? 0);
                $dueAmount = max($amount - $paid - $srAmt - $prAmt, 0.0);

                if ($dueAmount <= 0.005) {
                    continue;
                }

                $invoiceNo = trim((string) ($order->supplier_invoice_number ?: ''));
                if ($invoiceNo === '') {
                    $invoiceNo = trim((string) ($order->po_number ?: '---'));
                }

                if (!isset($grouped[$supplierId])) {
                    $grouped[$supplierId] = [
                        'supplier_id' => $supplierId,
                        'supplier_name' => $supplierName,
                        'rows' => [],
                    ];
                }

                $grouped[$supplierId]['rows'][] = [
                    'raw_date' => $rawDate ?? '',
                    'date' => self::formatDisplayDate($rawDate),
                    'invoice' => $invoiceNo !== '' ? $invoiceNo : '---',
                    'amount' => round($amount, 2),
                    'paid' => round($paid, 2),
                    'balance' => round($dueAmount, 2),
                    'status' => $paid > 0.005 ? 'PARTIAL' : 'UNPAID',
                    '_sort_id' => $poId,
                ];
            }
        }
    }

    /**
     * @param array{start:?string,end:?string} $dateBounds
     */
    private static function applyDocumentDateBounds($query, string $dateExpression, array $dateBounds): void
    {
        $start = $dateBounds['start'] ?? null;
        $end = $dateBounds['end'] ?? null;

        if ($start !== null && $end !== null) {
            $query->whereRaw("DATE({$dateExpression}) BETWEEN ? AND ?", [$start, $end]);
        } elseif ($start !== null) {
            $query->whereRaw("DATE({$dateExpression}) >= ?", [$start]);
        } elseif ($end !== null) {
            $query->whereRaw("DATE({$dateExpression}) <= ?", [$end]);
        }
    }

    /**
     * @return array<int,string>
     */
    private function loadCustomerMasterMap(): array
    {
        $map = [];
        $rows = DB::connection('masterlist')->table('customers')->get(['id', 'name']);
        foreach ($rows as $row) {
            $id = (int) ($row->id ?? 0);
            $name = trim((string) ($row->name ?? ''));
            if ($id > 0 && $name !== '') {
                $map[$id] = $name;
            }
        }

        if (isset($map[1029])) {
            $map[1433] = $map[1029];
        }

        return $map;
    }

    /**
     * @return array<int,string>
     */
    private function loadSupplierMasterMap(): array
    {
        $map = [];
        $rows = DB::connection('masterlist')->table('suppliers')->get(['id', 'name']);
        foreach ($rows as $row) {
            $id = (int) ($row->id ?? 0);
            $name = trim((string) ($row->name ?? ''));
            if ($id > 0 && $name !== '') {
                $map[$id] = $name;
            }
        }

        return $map;
    }

    /**
     * @return array<int,array{paid:float,adjustment:float,latest_payment_date:?string}>
     */
    private function loadPostedSettlementsBySourceType(string $sourceType): array
    {
        $settlements = [];
        $lastId = 0;

        while (true) {
            $rows = DB::connection('accounting')
                ->table('process_payment_invoices as ppi')
                ->leftJoin('process_payments as pp', 'pp.id', '=', 'ppi.process_payment_id')
                ->where('ppi.source_type', $sourceType)
                ->where('ppi.id', '>', $lastId)
                ->where(function ($q) {
                    $q->whereNull('pp.id')
                        ->orWhereRaw("UPPER(TRIM(COALESCE(pp.status, 'POSTED'))) = 'POSTED'");
                })
                ->select(
                    'ppi.id',
                    'ppi.source_id',
                    'ppi.paid_amount',
                    'ppi.adjustment',
                    'pp.payment_date'
                )
                ->orderBy('ppi.id')
                ->limit(self::PAYMENT_CHUNK_SIZE)
                ->get()
                ->all();

            if ($rows === []) {
                break;
            }

            $lastId = (int) end($rows)->id;

            foreach ($rows as $row) {
                $sourceId = (int) ($row->source_id ?? 0);
                if ($sourceId <= 0) {
                    continue;
                }
                if (!isset($settlements[$sourceId])) {
                    $settlements[$sourceId] = [
                        'paid' => 0.0,
                        'adjustment' => 0.0,
                        'latest_payment_date' => null,
                    ];
                }
                $settlements[$sourceId]['paid'] += (float) ($row->paid_amount ?? 0);
                $settlements[$sourceId]['adjustment'] += (float) ($row->adjustment ?? 0);
                $payDate = self::normalizeDateString($row->payment_date ?? null);
                if ($payDate !== null && ($settlements[$sourceId]['latest_payment_date'] === null || $payDate > $settlements[$sourceId]['latest_payment_date'])) {
                    $settlements[$sourceId]['latest_payment_date'] = $payDate;
                }
            }
        }

        return $settlements;
    }

    /**
     * @return array<string,array{source_id:int,invoice_no:string,customer_id:int,customer_name:string,invoice_amount:float,paid:float,adjustment:float,latest_payment_date:?string}>
     */
    private function loadOnlineSettlementRows(): array
    {
        $settlements = [];
        $lastId = 0;

        while (true) {
            $rows = DB::connection('accounting')
                ->table('process_payment_invoices as ppi')
                ->leftJoin('process_payments as pp', 'pp.id', '=', 'ppi.process_payment_id')
                ->where('ppi.source_type', 'online_report')
                ->where('ppi.id', '>', $lastId)
                ->where(function ($q) {
                    $q->whereNull('pp.id')
                        ->orWhereRaw("UPPER(TRIM(COALESCE(pp.status, 'POSTED'))) = 'POSTED'");
                })
                ->select(
                    'ppi.id',
                    'ppi.source_id',
                    'ppi.invoice_no',
                    'ppi.invoice_amount',
                    'ppi.paid_amount',
                    'ppi.adjustment',
                    'pp.customer_id',
                    'pp.customer_name',
                    'pp.payment_date'
                )
                ->orderBy('ppi.id')
                ->limit(self::PAYMENT_CHUNK_SIZE)
                ->get()
                ->all();

            if ($rows === []) {
                break;
            }

            $lastId = (int) end($rows)->id;

            foreach ($rows as $row) {
                $reportId = (int) ($row->source_id ?? 0);
                $rawInv = trim((string) ($row->invoice_no ?? ''));
                $normInv = self::normalizeInvoiceKey($rawInv);
                if ($reportId <= 0 || $normInv === '') {
                    continue;
                }
                $key = $reportId . ':' . $normInv;

                if (!isset($settlements[$key])) {
                    $settlements[$key] = [
                        'source_id' => $reportId,
                        'invoice_no' => $rawInv,
                        'customer_id' => (int) ($row->customer_id ?? 0),
                        'customer_name' => trim((string) ($row->customer_name ?? '')),
                        'invoice_amount' => (float) ($row->invoice_amount ?? 0),
                        'paid' => 0.0,
                        'adjustment' => 0.0,
                        'latest_payment_date' => null,
                    ];
                }

                $settlements[$key]['paid'] += (float) ($row->paid_amount ?? 0);
                $settlements[$key]['adjustment'] += (float) ($row->adjustment ?? 0);
                $settlements[$key]['invoice_amount'] = max(
                    $settlements[$key]['invoice_amount'],
                    (float) ($row->invoice_amount ?? 0)
                );
                $payDate = self::normalizeDateString($row->payment_date ?? null);
                if ($payDate !== null && ($settlements[$key]['latest_payment_date'] === null || $payDate > $settlements[$key]['latest_payment_date'])) {
                    $settlements[$key]['latest_payment_date'] = $payDate;
                }
            }
        }

        return $settlements;
    }

    /**
     * @param array<string,mixed> $onlineSettlements
     * @return array<string,array<string,mixed>>
     */
    private function loadFinalizedOnlineOrdersByReportAndInvoice(array $onlineSettlements): array
    {
        $map = [];
        $lastId = 0;

        while (true) {
            $rows = DB::connection('sales')->table('sales_orders as so')
                ->leftJoin('sales_notes as sn', 'sn.id', '=', 'so.sales_note_id')
                ->where('so.order_number', 'LIKE', 'ONL-%')
                ->where('so.id', '>', $lastId)
                ->select(
                    'so.id',
                    'so.order_number',
                    'so.invoice_numbers',
                    'so.customer_id',
                    'so.customer_name',
                    'so.total_amount',
                    'so.status',
                    DB::raw("COALESCE(NULLIF(sn.salesman, ''), 'Unassigned') as salesman"),
                    DB::raw("COALESCE(NULLIF(so.created_at, '0000-00-00 00:00:00'), sn.order_date, so.waybill_date) as document_date")
                )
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
                $statusUpper = strtoupper(trim((string) ($row->status ?? '')));
                $isCancelled = in_array($statusUpper, ['CANCELLED', 'CANCELED', 'VOID'], true);

                foreach (self::parseInvoiceValues($row->invoice_numbers ?? null, (string) ($row->order_number ?? '')) as $invVal) {
                    $normInv = self::normalizeInvoiceKey($invVal);
                    if ($normInv === '') {
                        continue;
                    }
                    $key = $reportId . ':' . $normInv;
                    if (!isset($onlineSettlements[$key])) {
                        continue;
                    }

                    $map[$key] = [
                        'so_id' => (int) $row->id,
                        'customer_id' => (int) ($row->customer_id ?? 0),
                        'customer_name' => (string) ($row->customer_name ?? ''),
                        'amount' => (float) ($row->total_amount ?? 0),
                        'salesman' => trim((string) ($row->salesman ?? '')) ?: 'Unassigned',
                        'raw_date' => self::normalizeDateString($row->document_date ?? null),
                        'invoice_no' => $invVal,
                        'cancelled' => $isCancelled,
                    ];
                }
            }
        }

        return $map;
    }

    /**
     * @param int[] $reportIds
     * @return array<int,array{created_at:?string,default_order_date:?string,default_salesman:string,notes:array<string,array{order_date:?string,salesman:?string}>}>
     */
    private function loadOnlineReportsMetaByIds(array $reportIds): array
    {
        $uniqueIds = array_values(array_unique(array_filter(array_map('intval', $reportIds))));
        if ($uniqueIds === []) {
            return [];
        }

        $parsedReports = [];
        $salesNoteIdsToFetch = [];

        foreach (array_chunk($uniqueIds, self::DOCUMENT_CHUNK_SIZE) as $idBatch) {
            $reports = DB::connection('sales')->table('online_reports')
                ->whereIn('id', $idBatch)
                ->get(['id', 'sales_note_ids', 'created_at']);

            foreach ($reports as $report) {
                $reportId = (int) $report->id;
                $noteIds = array_values(array_filter(array_map('intval', preg_split('/[,\s]+/', (string) ($report->sales_note_ids ?? '')) ?: [])));
                foreach ($noteIds as $snId) {
                    if ($snId > 0) {
                        $salesNoteIdsToFetch[$snId] = true;
                    }
                }

                $parsedReports[$reportId] = [
                    'created_at' => $report->created_at ?? null,
                    'note_ids' => $noteIds,
                ];
            }
        }

        $notesById = [];
        if ($salesNoteIdsToFetch !== []) {
            foreach (array_chunk(array_keys($salesNoteIdsToFetch), self::DOCUMENT_CHUNK_SIZE) as $snBatch) {
                $noteRows = DB::connection('sales')->table('sales_notes')
                    ->whereIn('id', $snBatch)
                    ->get(['id', 'sales_number', 'order_date', 'salesman']);

                foreach ($noteRows as $sn) {
                    $notesById[(int) $sn->id] = [
                        'sales_number' => trim((string) ($sn->sales_number ?? '')),
                        'order_date' => $sn->order_date ?? null,
                        'salesman' => trim((string) ($sn->salesman ?? '')),
                    ];
                }
            }
        }

        $result = [];
        foreach ($parsedReports as $reportId => $meta) {
            $defaultSalesman = 'Unassigned';
            $defaultOrderDate = null;
            $notesByInv = [];

            foreach ($meta['note_ids'] as $snId) {
                if (!isset($notesById[$snId])) {
                    continue;
                }
                $sn = $notesById[$snId];
                if ($defaultSalesman === 'Unassigned' && $sn['salesman'] !== '') {
                    $defaultSalesman = $sn['salesman'];
                }
                if ($defaultOrderDate === null && $sn['order_date'] !== null && trim((string) $sn['order_date']) !== '') {
                    $defaultOrderDate = $sn['order_date'];
                }
                if ($sn['sales_number'] !== '') {
                    $norm = self::normalizeInvoiceKey($sn['sales_number']);
                    if ($norm !== '') {
                        $notesByInv[$norm] = [
                            'order_date' => $sn['order_date'],
                            'salesman' => $sn['salesman'] !== '' ? $sn['salesman'] : 'Unassigned',
                        ];
                    }
                }
            }

            $result[$reportId] = [
                'created_at' => $meta['created_at'],
                'default_order_date' => $defaultOrderDate,
                'default_salesman' => $defaultSalesman,
                'notes' => $notesByInv,
            ];
        }

        return $result;
    }

    private function loadLegacyUnmatchedSettlements()
    {
        return DB::connection('accounting')
            ->table('process_payment_invoices as ppi')
            ->leftJoin('process_payments as pp', 'pp.id', '=', 'ppi.process_payment_id')
            ->where('ppi.source_type', 'legacy_unmatched')
            ->where(function ($q) {
                $q->whereNull('pp.id')
                    ->orWhereRaw("UPPER(TRIM(COALESCE(pp.status, 'POSTED'))) = 'POSTED'");
            })
            ->get([
                'ppi.id',
                'ppi.invoice_no',
                'ppi.invoice_amount',
                'ppi.paid_amount',
                'ppi.adjustment',
                'pp.customer_id',
                'pp.customer_name',
                'pp.payment_date',
            ]);
    }

    /**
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
                    DB::raw('COALESCE(SUM(COALESCE(sri.return_amount, sri.subtotal, 0)), 0) as return_total')
                )
                ->groupBy('sr.id', 'sr.customer_id', 'sr.invoice_no', 'sr.status')
                ->orderBy('sr.id')
                ->limit(1000)
                ->get()
                ->all();

            if ($rows === []) {
                break;
            }

            foreach ($rows as $row) {
                $returnId = (int) $row->id;
                $lastReturnId = $returnId;
                $total = (float) ($row->return_total ?? 0);
                if ($total <= 0) {
                    continue;
                }

                $status = strtoupper(trim((string) ($row->status ?? '')));
                $records[$returnId] = [
                    'customer_id' => (int) ($row->customer_id ?? 0),
                    'total' => $total,
                    'completed' => $status === 'COMPLETED',
                ];

                foreach (self::extractReturnKeys((string) ($row->invoice_no ?? '')) as $key) {
                    $keys[$key][] = $returnId;
                }
            }
        }

        return [
            'records' => $records,
            'keys' => $keys,
        ];
    }

    /**
     * @param int[]|null $poIds
     * @return array<int,float>
     */
    private function loadPostedPoVoucherSettlements(?array $poIds = null): array
    {
        if ($poIds === []) {
            return [];
        }

        $query = DB::connection('accounting')
            ->table('payable_cheque_voucher_invoices as pcvi')
            ->join('payable_cheque_vouchers as pcv', 'pcv.id', '=', 'pcvi.payable_cheque_voucher_id')
            ->where('pcv.is_draft', false)
            ->whereRaw("UPPER(TRIM(COALESCE(pcv.status, 'Posted'))) NOT IN ('CANCELLED', 'CANCELED', 'VOID')");

        if ($poIds !== null) {
            $query->whereIn('pcvi.purchase_order_id', $poIds);
        } else {
            $query->whereNotNull('pcvi.purchase_order_id');
        }

        $rows = $query->select(
            'pcvi.purchase_order_id',
            DB::raw('SUM(pcvi.amount_paid + COALESCE(pcvi.amount_due * pcvi.discount_1 / 100, 0) + COALESCE(pcvi.amount_due * pcvi.discount_2 / 100, 0)) as paid_total')
        )
            ->groupBy('pcvi.purchase_order_id')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $poId = (int) ($row->purchase_order_id ?? 0);
            if ($poId > 0) {
                $map[$poId] = (float) ($row->paid_total ?? 0);
            }
        }

        return $map;
    }

    /**
     * @param int[] $poIds
     * @return array<int,float>
     */
    private function loadPoSuddenReturns(array $poIds): array
    {
        if ($poIds === []) {
            return [];
        }

        $rows = DB::connection('accounting')
            ->table('payable_cheque_voucher_sudden_returns as sr')
            ->join('payable_cheque_voucher_invoices as i', 'sr.payable_cheque_voucher_invoice_id', '=', 'i.id')
            ->join('payable_cheque_vouchers as pcv', 'pcv.id', '=', 'i.payable_cheque_voucher_id')
            ->where('pcv.is_draft', false)
            ->whereRaw("UPPER(TRIM(COALESCE(pcv.status, 'Posted'))) NOT IN ('CANCELLED', 'CANCELED', 'VOID')")
            ->whereIn('i.purchase_order_id', $poIds)
            ->select('i.purchase_order_id', DB::raw('COALESCE(SUM(sr.return_amount), 0) as sr_total'))
            ->groupBy('i.purchase_order_id')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->purchase_order_id] = (float) ($row->sr_total ?? 0);
        }

        return $map;
    }

    /**
     * @param int[] $poIds
     * @return array<int,float>
     */
    private function loadPoPurchaseReturns(array $poIds): array
    {
        if ($poIds === []) {
            return [];
        }

        $rows = DB::connection('purchase')
            ->table('purchase_returns')
            ->whereIn('po_id', $poIds)
            ->select('po_id', DB::raw('COALESCE(SUM(total_amount), 0) as return_amount'))
            ->groupBy('po_id')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->po_id] = (float) ($row->return_amount ?? 0);
        }

        return $map;
    }

    /**
     * @param int[] $poIds
     * @return array<int,float>
     */
    private function loadPoItemTotals(array $poIds): array
    {
        if ($poIds === []) {
            return [];
        }

        $rows = DB::connection('purchase')
            ->table('purchase_order_items')
            ->whereIn('purchase_order_id', $poIds)
            ->select('purchase_order_id', DB::raw('SUM(COALESCE(NULLIF(actual_subtotal, 0), subtotal, 0)) as item_total'))
            ->groupBy('purchase_order_id')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->purchase_order_id] = (float) ($row->item_total ?? 0);
        }

        return $map;
    }

    public static function normalizeReportType(string $raw): string
    {
        $clean = strtolower(trim($raw));
        if (in_array($clean, ['purchase_order', 'purchase-order', 'purchase order', 'po'], true)) {
            return 'purchase_order';
        }

        return 'sales_order';
    }

    public static function normalizePaymentStatus(string $raw): string
    {
        $clean = strtolower(trim($raw));

        return in_array($clean, ['paid', 'paid_only', 'paid-only'], true) ? 'paid' : 'both';
    }

    public static function normalizeDateType(string $raw): string
    {
        $clean = strtolower(trim($raw));
        $clean = str_replace(['_', ' '], '-', $clean);
        $clean = preg_replace('/-+/', '-', $clean) ?? $clean;

        return match ($clean) {
            'annual' => 'annual',
            'from-to', 'fromto', 'range' => 'from-to',
            'as-of', 'asof' => 'as-of',
            default => 'annual',
        };
    }

    /**
     * @return array{start:?string,end:?string}
     */
    public static function resolveDateBounds(string $dateType, string $date, string $dateFrom, string $dateTo): array
    {
        $today = Carbon::now('Asia/Manila')->format('Y-m-d');
        $currentYear = Carbon::now('Asia/Manila')->format('Y');

        if ($dateType === 'annual') {
            $year = $date !== '' ? $date : $currentYear;
            if (!preg_match('/^\d{4}$/', $year)) {
                throw new \InvalidArgumentException('Please enter a valid 4-digit year (e.g. 2026).');
            }

            return [
                'start' => $year . '-01-01',
                'end' => $year . '-12-31',
            ];
        }

        if ($dateType === 'from-to') {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
                throw new \InvalidArgumentException('Please select both From Date and To Date.');
            }
            if ($dateFrom > $dateTo) {
                throw new \InvalidArgumentException('From Date cannot be later than To Date.');
            }

            return [
                'start' => $dateFrom,
                'end' => $dateTo,
            ];
        }

        if ($dateType === 'as-of') {
            $asOfDate = $date !== '' ? $date : $today;
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOfDate)) {
                throw new \InvalidArgumentException('Please select a valid As-Of date.');
            }

            return [
                'start' => null,
                'end' => $asOfDate,
            ];
        }

        throw new \InvalidArgumentException('Invalid date type selected.');
    }

    /**
     * @return array{0:string,1:string}
     */
    public static function buildDateLabels(string $dateType, string $date, string $dateFrom, string $dateTo): array
    {
        $today = Carbon::now('Asia/Manila')->format('Y-m-d');
        $currentYear = Carbon::now('Asia/Manila')->format('Y');

        if ($dateType === 'annual') {
            $year = $date !== '' ? $date : $currentYear;
            return ['ANNUAL', $year];
        }

        if ($dateType === 'from-to') {
            return [
                'FROM - TO',
                Carbon::parse($dateFrom)->format('M d, Y') . ' to ' . Carbon::parse($dateTo)->format('M d, Y'),
            ];
        }

        $asOfDate = $date !== '' ? $date : $today;
        return ['AS OF', Carbon::parse($asOfDate)->format('M d, Y')];
    }

    public static function matchesDocumentDate(?string $docDate, array $dateBounds): bool
    {
        if ($docDate === null) {
            return $dateBounds['start'] === null && $dateBounds['end'] === null;
        }

        $dateOnly = self::normalizeDateString($docDate);
        if ($dateOnly === null) {
            return false;
        }

        if ($dateBounds['start'] !== null && $dateOnly < $dateBounds['start']) {
            return false;
        }

        if ($dateBounds['end'] !== null && $dateOnly > $dateBounds['end']) {
            return false;
        }

        return true;
    }

    public static function normalizeDateString($rawDate): ?string
    {
        $clean = trim((string) ($rawDate ?? ''));
        if ($clean === '' || str_starts_with($clean, '0000-00-00')) {
            return null;
        }

        $dateOnly = substr($clean, 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateOnly)) {
            return null;
        }

        return $dateOnly;
    }

    public static function formatDisplayDate(?string $rawDate): string
    {
        $dateOnly = self::normalizeDateString($rawDate);
        if ($dateOnly === null) {
            return '---';
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $dateOnly)->format('M j, Y');
        } catch (Throwable) {
            return $dateOnly;
        }
    }

    public static function computeDueAmount(
        float $amount,
        float $paid,
        float $returned,
        float $recordedAdjustment,
        float $salesNoteAmount = 0.0,
        bool $applyPartialConversionCredit = true
    ): float {
        $effectiveAdjustment = max($returned, $recordedAdjustment);
        $partialConversionCredit = ($applyPartialConversionCredit && $salesNoteAmount > $amount)
            ? ($salesNoteAmount - $amount)
            : 0.0;

        return round(max($amount - $paid - $effectiveAdjustment - $partialConversionCredit, 0.0), 2);
    }

    /**
     * @param array<int,array{customer_id:int,total:float,completed:bool}> $returnRecords
     * @param array<string,int[]> $returnKeys
     */
    public static function sumDocumentReturns(
        object $doc,
        array $returnRecords,
        array $returnKeys,
        bool $includeSalesNoteKey = false,
        bool $matchOnlineKeys = false
    ): float {
        $matchedIds = [];
        $docCustomerId = self::normalizeCustomerGroupId((int) ($doc->customer_id ?? 0));

        $collectByKey = static function (string $key) use (&$matchedIds, $returnKeys, $returnRecords, $docCustomerId, $matchOnlineKeys): void {
            if ($key === '' || empty($returnKeys[$key])) {
                return;
            }
            foreach ($returnKeys[$key] as $returnId) {
                $rec = $returnRecords[$returnId] ?? null;
                if ($rec === null) {
                    continue;
                }
                if (!$matchOnlineKeys) {
                    $retCid = self::normalizeCustomerGroupId((int) $rec['customer_id']);
                    if ($docCustomerId > 0 && $retCid > 0 && $retCid !== $docCustomerId) {
                        continue;
                    }
                }
                $matchedIds[$returnId] = true;
            }
        };

        $invoiceStr = (string) ($doc->invoice_no ?? '');
        if ($invoiceStr !== '') {
            foreach (preg_split('/[\s,]+/', $invoiceStr) ?: [] as $part) {
                $collectByKey(self::normalizeInvoiceKey((string) $part));
            }
        }

        if (!empty($doc->norm_invoice)) {
            $collectByKey((string) $doc->norm_invoice);
        }

        $poStr = (string) ($doc->po_no ?? '');
        if ($poStr !== '') {
            $collectByKey(self::normalizeInvoiceKey($poStr));
        }

        if ($includeSalesNoteKey && !empty($doc->sales_note_no)) {
            $collectByKey(self::normalizeInvoiceKey((string) $doc->sales_note_no));
        }

        if ($matchedIds === []) {
            return 0.0;
        }

        $total = 0.0;
        foreach (array_keys($matchedIds) as $returnId) {
            $total += (float) ($returnRecords[$returnId]['total'] ?? 0);
        }

        return $total;
    }

    /**
     * @param array<int,bool> $selectedMap
     * @param array<int,string> $canonicalMap
     * @param array<string,int[]> $nameIndex
     */
    private static function addSelectedIdWithSameNameSiblings(
        array &$selectedMap,
        int $id,
        array $canonicalMap,
        array $nameIndex,
        bool $normalizeShopee
    ): void {
        if ($id <= 0) {
            return;
        }
        $normId = $normalizeShopee ? self::normalizeCustomerGroupId($id) : $id;
        $selectedMap[$normId] = true;

        if (!isset($canonicalMap[$normId])) {
            return;
        }
        $normName = self::normalizeEntityNameKey($canonicalMap[$normId]);
        if ($normName === '' || $normName === 'UNKNOWN') {
            return;
        }
        foreach ($nameIndex[$normName] ?? [] as $dupId) {
            $selectedMap[$dupId] = true;
        }
    }

    public static function normalizeEntityNameKey(string $name): string
    {
        $collapsed = preg_replace('/\s+/', ' ', trim($name)) ?? trim($name);
        return mb_strtoupper($collapsed);
    }

    /**
     * @param array<int,string> $canonicalMap
     * @return array<string,int[]>
     */
    private static function buildCanonicalNameIndex(array $canonicalMap): array
    {
        $nameToIds = [];
        foreach ($canonicalMap as $id => $name) {
            $id = (int) $id;
            $key = self::normalizeEntityNameKey((string) $name);
            if ($id <= 0 || $key === '') {
                continue;
            }
            $nameToIds[$key][] = $id;
        }

        foreach ($nameToIds as &$ids) {
            sort($ids, SORT_NUMERIC);
            $ids = array_values(array_unique($ids));
        }
        unset($ids);

        return $nameToIds;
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
     * @return string[]
     */
    public static function extractReturnKeys(string $rawInvoice): array
    {
        $trimmed = trim($rawInvoice);
        if ($trimmed === '') {
            return [];
        }

        $parts = preg_split('/[\s,\/]+/', $trimmed) ?: [];
        $parts[] = $trimmed;

        if (preg_match_all('/SN-\d+/i', $trimmed, $matches) && !empty($matches[0])) {
            $parts = array_merge($parts, $matches[0]);
        }

        $keys = [];
        foreach ($parts as $part) {
            $normalized = self::normalizeInvoiceKey((string) $part);
            if ($normalized !== '') {
                $keys[$normalized] = true;
            }
        }

        return array_keys($keys);
    }

    /**
     * @return int[]
     */
    public static function parseIdList($multiInput, $singleInput): array
    {
        $rawList = is_array($multiInput) ? $multiInput : ($multiInput !== null && $multiInput !== '' ? [$multiInput] : []);
        if ($singleInput !== null && $singleInput !== '') {
            $rawList[] = $singleInput;
        }

        $ids = [];
        foreach ($rawList as $val) {
            foreach (explode(',', (string) $val) as $piece) {
                $id = (int) trim($piece);
                if ($id > 0) {
                    $ids[$id] = true;
                }
            }
        }

        return array_keys($ids);
    }

    /**
     * @return string[]
     */
    public static function parseNameList($multiInput, $singleInput): array
    {
        $rawList = is_array($multiInput) ? $multiInput : ($multiInput !== null && $multiInput !== '' ? [$multiInput] : []);
        if ($singleInput !== null && $singleInput !== '') {
            $rawList[] = $singleInput;
        }

        $seen = [];
        $names = [];
        foreach ($rawList as $val) {
            $trimmed = trim((string) $val);
            if ($trimmed === '') {
                continue;
            }
            $upper = mb_strtoupper($trimmed);
            if ($upper === 'SELECT ALL' || $upper === 'ALL' || isset($seen[$upper])) {
                continue;
            }
            $seen[$upper] = true;
            $names[] = $trimmed;
        }

        return $names;
    }

    /**
     * @param array<string,array{customer_id:int,customer_name:string,rows:array<int,array<string,mixed>>}> $grouped
     * @return array<int,array<string,mixed>>
     */
    private static function finalizeSalesGroups(array $grouped): array
    {
        $groups = array_values($grouped);

        usort($groups, static fn (array $a, array $b) => strnatcasecmp($a['customer_name'], $b['customer_name']));

        foreach ($groups as &$group) {
            usort($group['rows'], static function (array $a, array $b): int {
                $cmp = strcmp((string) $a['raw_date'], (string) $b['raw_date']);
                if ($cmp !== 0) {
                    return $cmp;
                }

                return ((int) $a['_sort_id']) <=> ((int) $b['_sort_id']);
            });

            $totalAmount = 0.0;
            $totalPaid = 0.0;
            $totalBalance = 0.0;
            $cleanRows = [];
            foreach ($group['rows'] as $row) {
                $status = strtoupper(trim((string) ($row['status'] ?? 'PAID')));
                $paid = (float) ($row['paid'] ?? ($status === 'PAID' ? (float) $row['amount'] : 0.0));
                $balance = (float) ($row['balance'] ?? 0.0);

                $totalAmount += (float) $row['amount'];
                $totalPaid += $paid;
                $totalBalance += $balance;
                $cleanRows[] = [
                    'raw_date' => $row['raw_date'],
                    'date' => $row['date'],
                    'invoice' => $row['invoice'],
                    'salesman' => $row['salesman'],
                    'amount' => round((float) $row['amount'], 2),
                    'paid' => round($paid, 2),
                    'balance' => round($balance, 2),
                    'status' => $status,
                ];
            }

            $group['rows'] = $cleanRows;
            $group['total_amount'] = round($totalAmount, 2);
            $group['total_paid'] = round($totalPaid, 2);
            $group['total_balance'] = round($totalBalance, 2);
            $group['total_invoices'] = count($cleanRows);
        }
        unset($group);

        return $groups;
    }

    /**
     * @param array<int,array{supplier_id:int,supplier_name:string,rows:array<int,array<string,mixed>>}> $grouped
     * @return array<int,array<string,mixed>>
     */
    private static function finalizePurchaseGroups(array $grouped): array
    {
        $groups = array_values($grouped);

        usort($groups, static fn (array $a, array $b) => strnatcasecmp($a['supplier_name'], $b['supplier_name']));

        foreach ($groups as &$group) {
            usort($group['rows'], static function (array $a, array $b): int {
                $cmp = strcmp((string) $a['raw_date'], (string) $b['raw_date']);
                if ($cmp !== 0) {
                    return $cmp;
                }

                return ((int) $a['_sort_id']) <=> ((int) $b['_sort_id']);
            });

            $totalAmount = 0.0;
            $totalPaid = 0.0;
            $totalBalance = 0.0;
            $cleanRows = [];
            foreach ($group['rows'] as $row) {
                $status = strtoupper(trim((string) ($row['status'] ?? 'PAID')));
                $paid = (float) ($row['paid'] ?? ($status === 'PAID' ? (float) $row['amount'] : 0.0));
                $balance = (float) ($row['balance'] ?? 0.0);

                $totalAmount += (float) $row['amount'];
                $totalPaid += $paid;
                $totalBalance += $balance;
                $cleanRows[] = [
                    'raw_date' => $row['raw_date'],
                    'date' => $row['date'],
                    'invoice' => $row['invoice'],
                    'amount' => round((float) $row['amount'], 2),
                    'paid' => round($paid, 2),
                    'balance' => round($balance, 2),
                    'status' => $status,
                ];
            }

            $group['rows'] = $cleanRows;
            $group['total_amount'] = round($totalAmount, 2);
            $group['total_paid'] = round($totalPaid, 2);
            $group['total_balance'] = round($totalBalance, 2);
            $group['total_invoices'] = count($cleanRows);
        }
        unset($group);

        return $groups;
    }
}
