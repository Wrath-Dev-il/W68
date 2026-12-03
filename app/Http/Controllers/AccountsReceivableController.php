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
    private const RETURN_CHUNK_SIZE = 2000;
    private const LOOKUP_LIMIT = 25;
    private const LOOKUP_TTL_SECONDS = 60;
    private const SEARCH_TTL_SECONDS = 30;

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

                $rows = $builder->toBase()->get();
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

                $rows = $builder->toBase()->pluck('salesman');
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
     * Build grouped Accounts Receivable balances using SQL-filtered keyset chunks
     * so large datasets remain well under tight PHP memory limits.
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
            $returnMap = null;

            $processSource = function (string $sourceType, $baseQuery, string $alias, string $dateExpr) use (
                $dateType,
                $date,
                $dateFrom,
                $dateTo,
                $dateBounds,
                $customerId,
                $hasCustomerNameFilter,
                $customer,
                $customerNeedle,
                $hasAgentFilter,
                $agent,
                $agentNeedle,
                &$grouped,
                &$returnMap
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

                $lastId = 0;

                while (true) {
                    $rows = (clone $baseQuery)
                        ->where("{$alias}.id", '>', $lastId)
                        ->orderBy("{$alias}.id")
                        ->limit(self::DOCUMENT_CHUNK_SIZE)
                        ->toBase()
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

                        if ($customerId > 0 && $docCustomerId !== $customerId) {
                            continue;
                        }

                        $docCustomerName = (string) ($doc->customer_name ?? '');
                        if ($hasCustomerNameFilter && !str_contains(strtolower($docCustomerName), $customerNeedle)) {
                            continue;
                        }

                        $rawSalesman = trim((string) ($doc->salesman ?? ''));
                        $salesman = $rawSalesman !== '' ? $rawSalesman : 'Unassigned';
                        if ($hasAgentFilter && !str_contains(strtolower($salesman), $agentNeedle)) {
                            continue;
                        }

                        if (!self::matchesDocumentDate($doc->document_date ?? null, $dateType, $date, $dateFrom, $dateTo)) {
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

                    if ($returnMap === null) {
                        $returnMap = $this->loadReturnMap();
                    }

                    $paidMap = $this->loadPaidAmountsForSourceIds($sourceType, $sourceIds);

                    foreach ($filteredRows as $doc) {
                        $sourceId = (int) $doc->source_id;
                        $amount = (float) ($doc->amount ?? 0);
                        $paid = (float) ($paidMap[$sourceId] ?? 0.0);
                        $returned = self::sumDocumentReturns($doc, $returnMap);
                        $salesNoteAmount = (float) ($doc->sales_note_amount ?? 0);

                        $dueAmount = self::computeDueAmount($amount, $paid, $returned, $salesNoteAmount);
                        if ($dueAmount <= 0) {
                            continue;
                        }

                        $salesman = $doc->resolved_salesman;
                        $docCustomerId = (int) $doc->customer_id;
                        $docCustomerName = (string) ($doc->customer_name ?? '');
                        $customerKey = $docCustomerId . '|' . trim($docCustomerName);

                        if (!isset($grouped[$salesman][$customerKey])) {
                            $grouped[$salesman][$customerKey] = [
                                'customer_name' => $docCustomerName,
                                'due_sum' => 0.0,
                            ];
                        }

                        $grouped[$salesman][$customerKey]['due_sum'] += $dueAmount;
                    }

                    unset($filteredRows, $paidMap, $sourceIds);
                }
            };

            $salesOrdersQuery = DB::connection('sales')->table('sales_orders as so')
                ->leftJoin('sales_notes as sn', 'sn.id', '=', 'so.sales_note_id')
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

            $processSource('sales_order', $salesOrdersQuery, 'so', 'COALESCE(so.created_at, sn.order_date)');

            $consignmentQuery = DB::connection('sales')->table('consignment_invoices as ci')
                ->leftJoin('sales_notes as sn', 'sn.id', '=', 'ci.sales_note_id')
                ->whereNotIn('ci.status', ['Cancelled', 'Void'])
                ->select(
                    DB::raw("'consignment_invoice' as source_type"),
                    'ci.id as source_id',
                    'ci.customer_id',
                    'ci.customer_name',
                    'ci.total_amount as amount',
                    'ci.invoice_number as po_no',
                    'sn.sales_number as sales_note_no',
                    'sn.net_total as sales_note_amount',
                    'ci.invoice_number as invoice_no',
                    DB::raw("COALESCE(NULLIF(sn.salesman, ''), 'Unassigned') as salesman"),
                    DB::raw('COALESCE(ci.created_at, sn.order_date) as document_date')
                );

            $processSource('consignment_invoice', $consignmentQuery, 'ci', 'COALESCE(ci.created_at, sn.order_date)');

            unset($returnMap);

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
            $query->where("{$alias}.customer_id", $customerId);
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
     * Query summed payments using the indexed (source_type, source_id) composite key
     * strictly for the active document chunk.
     *
     * @param int[] $sourceIds
     * @return array<int,float>
     */
    private function loadPaidAmountsForSourceIds(string $sourceType, array $sourceIds): array
    {
        $uniqueIds = array_values(array_unique($sourceIds));
        if ($uniqueIds === []) {
            return [];
        }

        $paidMap = [];
        foreach (array_chunk($uniqueIds, 1000) as $idBatch) {
            $rows = DB::connection('accounting')
                ->table('process_payment_invoices')
                ->where('source_type', $sourceType)
                ->whereIn('source_id', $idBatch)
                ->select('source_id', DB::raw('SUM(paid_amount) as paid_total'))
                ->groupBy('source_id')
                ->toBase()
                ->get();

            foreach ($rows as $row) {
                $id = (int) $row->source_id;
                $paidMap[$id] = (float) ($paidMap[$id] ?? 0.0) + (float) $row->paid_total;
            }
        }

        return $paidMap;
    }

    /**
     * Stream non-cancelled sales returns in bounded keyset batches into a compact key => amount map.
     *
     * @return array<string,float>
     */
    private function loadReturnMap(): array
    {
        $returnMap = [];
        $lastReturnId = 0;

        while (true) {
            $rows = DB::connection('sales')->table('sales_returns as sr')
                ->join('sales_return_items as sri', 'sri.sales_return_id', '=', 'sr.id')
                ->where('sr.id', '>', $lastReturnId)
                ->whereNotNull('sr.invoice_no')
                ->whereRaw("UPPER(TRIM(COALESCE(sr.status, ''))) NOT IN ('CANCELLED', 'VOID')")
                ->select(
                    'sr.id',
                    'sr.invoice_no',
                    DB::raw('SUM(COALESCE(sri.return_amount, sri.subtotal, 0)) as return_total')
                )
                ->groupBy('sr.id', 'sr.invoice_no')
                ->orderBy('sr.id')
                ->limit(self::RETURN_CHUNK_SIZE)
                ->toBase()
                ->get()
                ->all();

            if ($rows === []) {
                break;
            }

            $lastRow = end($rows);
            $lastReturnId = (int) $lastRow->id;

            foreach ($rows as $row) {
                self::accumulateReturnEntry($returnMap, (string) ($row->invoice_no ?? ''), (float) ($row->return_total ?? 0));
            }

            unset($rows);
        }

        return $returnMap;
    }

    /**
     * @param array<string,float> $returnMap
     */
    public static function accumulateReturnEntry(array &$returnMap, string $rawInvoice, float $total): void
    {
        if ($rawInvoice === '' || $total <= 0) {
            return;
        }

        $keys = self::extractReturnKeys($rawInvoice);
        foreach ($keys as $key) {
            $returnMap[$key] = (float) ($returnMap[$key] ?? 0.0) + $total;
        }
    }

    public static function normalizeInvoiceKey(string $value): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', trim($value)));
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
     * Sum matching return totals across invoice_no list, po_no, and sales_note_no without double counting.
     *
     * @param object $doc
     * @param array<string,float> $returnMap
     */
    public static function sumDocumentReturns(object $doc, array $returnMap): float
    {
        $candidates = explode(',', (string) ($doc->invoice_no ?? ''));
        $candidates[] = (string) ($doc->po_no ?? '');
        $candidates[] = (string) ($doc->sales_note_no ?? '');

        $seen = [];
        $returned = 0.0;

        foreach ($candidates as $candidate) {
            $key = self::normalizeInvoiceKey((string) $candidate);
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $returned += (float) ($returnMap[$key] ?? 0.0);
        }

        return $returned;
    }

    public static function computeDueAmount(float $amount, float $paid, float $returned, float $salesNoteAmount): float
    {
        $autoSettledByReturn = $returned > 0 && (
            $returned >= $amount
            || ($salesNoteAmount > 0 && $returned >= $salesNoteAmount)
            || $paid >= ($amount / 2)
        );

        return $autoSettledByReturn ? 0.0 : max($amount - $paid - $returned, 0.0);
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
     * @param array<string,array<string,array{customer_name:string,due_sum:float}>> $grouped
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
