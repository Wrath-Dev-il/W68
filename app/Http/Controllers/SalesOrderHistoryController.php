<?php

namespace App\Http\Controllers;

use App\Models\OnlineReport;
use App\Models\SalesNote;
use App\Models\SalesOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class SalesOrderHistoryController extends Controller
{
    private const ALLOWED_PER_PAGE = [25, 50, 100, 200, 250, 500];

    private const ONLINE_CUSTOMER_NAMES = [
        'LAZADA ONLINE BUYERS',
        'SHOPEE ONLINE BUYERS',
        'SHOPPE ONLINE',
        'SHOPPEE ONLINE',
        'TIKTOK SHOP',
        'TIKTOK ONLINE BUYERS',
        'ONLINE',
        'VARIOUS ONLINE SHOPEE',
        'VARIOUS ONLINE LAZADA',
    ];

    /**
     * Server-paginated Sales Order History supporting simultaneous per-column search
     * across Date Issue, Invoice No., Waybill No, Waybill Date, Name, Total Amount, and Remarks.
     */
    public function historyData(Request $request): JsonResponse
    {
        if (!$this->isAuthorized($request)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        try {
            $perPage = $this->resolvePerPage($request);
            $page = max(1, (int) $request->query('page', 1));
            $searchFields = $this->normalizeSearchFields((array) $request->query('search_fields', []));
            $rawSearch = $request->query('search', '');
            $search = is_string($rawSearch) ? trim($rawSearch) : '';

            $query = SalesOrder::on('sales');
            $hasDateRange = false;

            if ($searchFields !== []) {
                $hasDateRange = $this->applyHistoryFieldFilters($query, $searchFields);
            } elseif ($search !== '') {
                $this->applyHistoryFallbackSearch($query, $search);
            }

            $total = (clone $query)->count();
            $filteredTotalAmount = $hasDateRange
                ? (float) ((clone $query)->sum('total_amount') ?? 0)
                : null;
            $orders = $query->orderBy('created_at', 'desc')
                ->orderBy('id', 'desc')
                ->skip(($page - 1) * $perPage)
                ->take($perPage)
                ->get();

            $historyOnlineReportIds = $orders
                ->map(static function ($so) {
                    return preg_match('/^ONL-(\d+)-(\d+)$/i', (string) ($so->order_number ?? ''), $match)
                        ? (int) $match[1]
                        : 0;
                })
                ->filter()
                ->unique()
                ->values();

            $historyOnlineReports = $historyOnlineReportIds->isNotEmpty()
                ? OnlineReport::on('sales')
                    ->whereIn('id', $historyOnlineReportIds->all())
                    ->get(['id', 'addresses'])
                    ->keyBy('id')
                : collect();

            $mappedOrders = $orders->map(function ($so) use ($historyOnlineReports) {
                $historyRemarks = (string) ($so->remarks ?? '');

                if (preg_match('/^ONL-(\d+)-(\d+)$/i', (string) ($so->order_number ?? ''), $match)) {
                    $onlineReport = $historyOnlineReports->get((int) $match[1]);
                    $addresses = $onlineReport && is_array($onlineReport->addresses)
                        ? $onlineReport->addresses
                        : [];
                    $onlineAddress = trim((string) ($addresses[(int) $match[2]] ?? ''));

                    if ($onlineAddress !== '') {
                        $historyRemarks = $onlineAddress;
                    }
                }

                $createdDate = !empty($so->created_at)
                    ? date('Y-m-d', strtotime((string) $so->created_at))
                    : '';

                return [
                    'id' => $so->id,
                    'sales_number' => $so->order_number,
                    'customer_name' => $so->customer_name,
                    'order_date' => $createdDate,
                    'date_issue' => $createdDate,
                    'invoice_no' => $so->invoice_numbers ?? '',
                    'waybill_no' => $so->waybill_no ?? '',
                    'waybill_date' => $so->waybill_date ?? '',
                    'total_amount' => $so->total_amount,
                    'remarks' => $historyRemarks,
                    'status' => $so->status ?? 'Confirmed',
                    'is_online' => str_starts_with(strtoupper(trim((string) ($so->order_number ?? ''))), 'ONL-')
                        || in_array(strtoupper(trim((string) ($so->customer_name ?? ''))), self::ONLINE_CUSTOMER_NAMES, true)
                        || stripos((string) ($so->customer_name ?? ''), 'online') !== false
                        || stripos((string) ($so->remarks ?? ''), 'online') !== false,
                ];
            });

            return response()->json([
                'success' => true,
                'orders' => $mappedOrders,
                'total' => $total,
                'has_date_range' => $hasDateRange,
                'filtered_total_amount' => $filteredTotalAmount !== null ? round($filteredTotalAmount, 2) : null,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Server-paginated All Orders (Sales Notes) supporting multi-column search.
     */
    public function allOrdersData(Request $request): JsonResponse
    {
        if (!$this->isAuthorized($request)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        try {
            $perPage = $this->resolvePerPage($request);
            $page = max(1, (int) $request->query('page', 1));
            $statusFilter = trim((string) $request->query('status', ''));
            $searchFields = $this->normalizeSearchFields((array) $request->query('search_fields', []));
            $rawSearch = $request->query('search', '');
            $search = is_string($rawSearch) ? trim($rawSearch) : '';

            $query = SalesNote::on('sales')->where('so_type', 'Sales Order');

            if ($statusFilter !== '' && $statusFilter !== 'All') {
                $statuses = array_map('trim', explode(',', $statusFilter));
                $query->whereIn('status', $statuses);
            } else {
                $query->whereIn('status', ['Open', 'Partial', 'Closed']);
            }

            if ($searchFields !== []) {
                $this->applyDateRangeMap($query, $searchFields, [
                    'order_date' => ['column' => 'order_date', 'hasTime' => false],
                ]);
                $hasOrderDateRange = isset($searchFields['order_date_from']) || isset($searchFields['order_date_to']);
                foreach ($searchFields as $field => $term) {
                    if ($field === 'sales_number') {
                        $query->where('sales_number', 'like', '%' . $this->escapeLike($term) . '%');
                    } elseif ($field === 'customer_name') {
                        foreach ($this->tokenize($term) as $token) {
                            $query->where('customer_name', 'like', '%' . $this->escapeLike($token) . '%');
                        }
                    } elseif ($field === 'order_date' && !$hasOrderDateRange) {
                        $this->applyDateLikeFilter($query, 'order_date', $term, 'where', false);
                    } elseif ($field === 'salesman') {
                        $query->where('salesman', 'like', '%' . $this->escapeLike($term) . '%');
                    } elseif ($field === 'status') {
                        $query->where('status', 'like', '%' . $this->escapeLike($term) . '%');
                    }
                }
            } elseif ($search !== '') {
                foreach ($this->tokenize($search) as $token) {
                    $like = '%' . $this->escapeLike($token) . '%';
                    $query->where(function ($q) use ($like, $token) {
                        $q->where('sales_number', 'like', $like)
                            ->orWhere('customer_name', 'like', $like)
                            ->orWhere('salesman', 'like', $like)
                            ->orWhere('status', 'like', $like);
                        $this->applyDateLikeFilter($q, 'order_date', $token, 'orWhere');
                    });
                }
            }

            $noteToOnlineReport = [];
            $onlineReports = OnlineReport::on('sales')
                ->where('status', 'migrated')
                ->get(['id', 'sales_note_ids']);
            foreach ($onlineReports as $or) {
                foreach (explode(',', (string) $or->sales_note_ids) as $nid) {
                    $nid = trim($nid);
                    if ($nid !== '') {
                        $noteToOnlineReport[(int) $nid] = $or->id;
                    }
                }
            }

            $total = $query->count();
            $notes = $query->orderBy('created_at', 'desc')
                ->orderBy('id', 'desc')
                ->skip(($page - 1) * $perPage)
                ->take($perPage)
                ->get()
                ->map(function ($note) use ($noteToOnlineReport) {
                    $hasOnlineReport = isset($noteToOnlineReport[$note->id]);

                    return [
                        'id' => $note->id,
                        'sales_number' => $note->sales_number,
                        'customer_name' => $note->customer_name,
                        'net_total' => $note->net_total,
                        'order_date' => $note->order_date,
                        'salesman' => $note->salesman,
                        'status' => $note->status,
                        'source_type' => $hasOnlineReport ? 'online_report' : 'sales_order',
                        'online_report_id' => $hasOnlineReport ? $noteToOnlineReport[$note->id] : null,
                    ];
                });

            return response()->json([
                'success' => true,
                'notes' => $notes,
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * Server-paginated Online Invoices aligned across Admin, Regular, and Special users
     * with multi-column search_fields support and tokenized search fallback.
     */
    public function onlineInvoicesData(Request $request): JsonResponse
    {
        if (!$this->isAuthorized($request)) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        try {
            $perPage = $this->resolvePerPage($request);
            $page = max(1, (int) $request->query('page', 1));
            $searchFields = $this->normalizeSearchFields((array) $request->query('search_fields', []));
            $rawSearch = $request->query('search', '');
            $search = is_string($rawSearch) ? trim($rawSearch) : '';

            $query = DB::connection('sales')->table('online_reports')
                ->select('id', 'created_at', 'created_by', 'invoice_numbers', 'sales_note_ids', 'notes_data', 'status');

            $hasSearch = false;

            if ($searchFields !== []) {
                if ($this->applyDateRangeMap($query, $searchFields, [
                    'date' => ['column' => 'created_at', 'hasTime' => true],
                ])) {
                    $hasSearch = true;
                }
                $hasDateRange = isset($searchFields['date_from']) || isset($searchFields['date_to']);
                foreach ($searchFields as $field => $term) {
                    if ($field === 'date' && !$hasDateRange) {
                        $hasSearch = true;
                        $this->applyDateLikeFilter($query, 'created_at', $term, 'where', true);
                    } elseif ($field === 'invoice') {
                        $hasSearch = true;
                        $query->where('invoice_numbers', 'like', '%' . $this->escapeLike($term) . '%');
                    } elseif ($field === 'creator') {
                        $hasSearch = true;
                        $query->where('created_by', 'like', '%' . $this->escapeLike($term) . '%');
                    } elseif ($field === 'customer' || $field === 'sales_note') {
                        $hasSearch = true;
                        $column = $field === 'customer' ? 'sales_notes.customer_name' : 'sales_notes.sales_number';
                        foreach ($this->tokenize($term) as $token) {
                            $like = '%' . $this->escapeLike($token) . '%';
                            $query->where(function ($q) use ($like, $column) {
                                $q->where('notes_data', 'like', $like)
                                    ->orWhereExists(function ($sub) use ($like, $column) {
                                        $sub->select(DB::raw(1))
                                            ->from('sales_notes')
                                            ->whereRaw('FIND_IN_SET(sales_notes.id, online_reports.sales_note_ids) > 0')
                                            ->where($column, 'like', $like);
                                    });
                            });
                        }
                    }
                }
            } elseif ($search !== '') {
                $hasSearch = true;
                foreach ($this->tokenize($search) as $token) {
                    $like = '%' . $this->escapeLike($token) . '%';
                    $query->where(function ($q) use ($like, $token) {
                        $this->applyDateLikeFilter($q, 'created_at', $token, 'orWhere');
                        $q->orWhere('created_by', 'like', $like)
                            ->orWhere('status', 'like', $like)
                            ->orWhere('invoice_numbers', 'like', $like)
                            ->orWhere('notes_data', 'like', $like)
                            ->orWhereExists(function ($sub) use ($like) {
                                $sub->select(DB::raw(1))
                                    ->from('sales_notes')
                                    ->whereRaw('FIND_IN_SET(sales_notes.id, online_reports.sales_note_ids) > 0')
                                    ->where(function ($inner) use ($like) {
                                        $inner->where('sales_notes.customer_name', 'like', $like)
                                            ->orWhere('sales_notes.sales_number', 'like', $like);
                                    });
                            });
                    });
                }
            }

            $total = $hasSearch ? null : (clone $query)->count();

            $rows = $query->orderByDesc('id')
                ->skip(($page - 1) * $perPage)
                ->take($perPage + 1)
                ->get();

            $hasMore = $rows->count() > $perPage;
            $rows = $rows->take($perPage)->values();

            $fallbackNoteIds = [];
            $decodedRows = $rows->map(function ($report) use (&$fallbackNoteIds) {
                $invoiceNumbers = json_decode((string) ($report->invoice_numbers ?? '[]'), true);
                $notesData = json_decode((string) ($report->notes_data ?? '[]'), true);

                if (!is_array($invoiceNumbers)) {
                    $invoiceNumbers = [];
                }
                if (!is_array($notesData)) {
                    $notesData = [];
                }

                if ($notesData === []) {
                    $ids = array_filter(array_map('trim', explode(',', (string) $report->sales_note_ids)));
                    $fallbackNoteIds = array_merge($fallbackNoteIds, $ids);
                }

                return compact('report', 'invoiceNumbers', 'notesData');
            });

            $fallbackNotes = collect();
            if ($fallbackNoteIds !== []) {
                $fallbackNotes = DB::connection('sales')->table('sales_notes')
                    ->whereIn('id', array_unique($fallbackNoteIds))
                    ->get(['id', 'sales_number', 'customer_name', 'net_total'])
                    ->keyBy('id');
            }

            $reportIds = $decodedRows
                ->map(fn ($row) => (int) ($row['report']->id ?? 0))
                ->filter()
                ->unique()
                ->values();

            $reportSalesOrderTotals = collect();
            if ($reportIds->isNotEmpty()) {
                foreach (array_chunk($reportIds->all(), 200) as $reportIdChunk) {
                    $linkedOrderQuery = DB::connection('sales')->table('sales_orders')
                        ->select(['order_number', 'total_amount'])
                        ->where(function ($q) use ($reportIdChunk) {
                            foreach ($reportIdChunk as $reportId) {
                                $q->orWhere('order_number', 'like', 'ONL-' . $reportId . '-%');
                            }
                        });

                    foreach ($linkedOrderQuery->get() as $linkedOrder) {
                        if (preg_match('/^ONL-(\d+)-/i', (string) $linkedOrder->order_number, $match)) {
                            $reportId = (int) $match[1];
                            $reportSalesOrderTotals->put(
                                $reportId,
                                (float) $reportSalesOrderTotals->get($reportId, 0)
                                    + (float) ($linkedOrder->total_amount ?? 0)
                            );
                        }
                    }
                }
            }

            $allInvoiceNumbers = $decodedRows
                ->flatMap(fn ($row) => $row['invoiceNumbers'] ?? [])
                ->map(fn ($invoice) => trim((string) $invoice))
                ->filter(fn ($invoice) => $invoice !== '')
                ->unique()
                ->values();

            $invoiceSalesOrderTotals = collect();
            if ($allInvoiceNumbers->isNotEmpty()) {
                $linkedInvoices = DB::connection('sales')->table('sales_orders')
                    ->whereIn('invoice_numbers', $allInvoiceNumbers->all())
                    ->get(['invoice_numbers', 'total_amount']);

                foreach ($linkedInvoices as $linkedInvoice) {
                    $invoiceNo = trim((string) ($linkedInvoice->invoice_numbers ?? ''));
                    if ($invoiceNo === '') {
                        continue;
                    }

                    $invoiceSalesOrderTotals->put(
                        $invoiceNo,
                        (float) $invoiceSalesOrderTotals->get($invoiceNo, 0)
                            + (float) ($linkedInvoice->total_amount ?? 0)
                    );
                }
            }

            $reports = $decodedRows->map(function ($row) use (
                $fallbackNotes,
                $reportSalesOrderTotals,
                $invoiceSalesOrderTotals
            ) {
                $report = $row['report'];
                $invoiceNumbers = collect($row['invoiceNumbers'] ?? [])
                    ->map(fn ($invoice) => trim((string) $invoice))
                    ->filter(fn ($invoice) => $invoice !== '')
                    ->unique()
                    ->values();

                $notesData = $row['notesData'];
                $invoiceDisplay = $invoiceNumbers->join(', ');

                $salesNotes = [];
                $customers = [];
                $totalItems = 0;
                $fallbackTotalAmount = 0.0;

                if (!empty($notesData)) {
                    foreach ($notesData as $note) {
                        $salesNotes[] = $note['sales_number'] ?? '';
                        $customers[] = $note['customer_name'] ?? '';
                        $fallbackTotalAmount += (float) ($note['net_total'] ?? 0);

                        $noteItems = $note['items'] ?? [];
                        if (is_string($noteItems)) {
                            $noteItems = json_decode($noteItems, true) ?? [];
                        }

                        foreach ((array) $noteItems as $item) {
                            $totalItems++;
                            $fallbackTotalAmount += (float) ($item['subtotal'] ?? 0);
                        }
                    }
                } else {
                    $ids = array_filter(array_map('trim', explode(',', (string) $report->sales_note_ids)));
                    foreach ($ids as $id) {
                        $note = $fallbackNotes->get((int) $id);
                        if (!$note) {
                            continue;
                        }

                        $salesNotes[] = $note->sales_number ?? '';
                        $customers[] = $note->customer_name ?? '';
                        $fallbackTotalAmount += (float) ($note->net_total ?? 0);
                    }
                }

                if ($reportSalesOrderTotals->has((int) $report->id)) {
                    $totalAmount = (float) $reportSalesOrderTotals->get((int) $report->id);
                } else {
                    $invoiceBasedTotal = 0.0;
                    $hasInvoiceSalesOrder = false;

                    foreach ($invoiceNumbers as $invoiceNo) {
                        if ($invoiceSalesOrderTotals->has($invoiceNo)) {
                            $hasInvoiceSalesOrder = true;
                            $invoiceBasedTotal += (float) $invoiceSalesOrderTotals->get($invoiceNo);
                        }
                    }

                    $totalAmount = $hasInvoiceSalesOrder
                        ? $invoiceBasedTotal
                        : $fallbackTotalAmount;
                }

                return [
                    'id' => $report->id,
                    'created_at' => $report->created_at
                        ? date('Y-m-d h:i A', strtotime((string) $report->created_at))
                        : '',
                    'created_by' => $report->created_by ?? '---',
                    'invoice_display' => $invoiceDisplay ?: '---',
                    'sales_notes' => collect($salesNotes)->filter()->unique()->join(', '),
                    'customers' => collect($customers)->filter()->unique()->join(', '),
                    'total_items' => $totalItems,
                    'total_amount' => $totalAmount,
                ];
            });

            $lastPage = $total === null
                ? ($hasMore ? $page + 1 : max(1, $page))
                : max(1, (int) ceil($total / $perPage));

            return response()->json([
                'success' => true,
                'reports' => $reports,
                'total' => $total ?? (($page - 1) * $perPage + $reports->count() + ($hasMore ? 1 : 0)),
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => $lastPage,
                'has_more' => $hasMore,
            ]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    /**
     * @param array<string,string> $searchFields
     */
    private function applyHistoryFieldFilters($query, array $searchFields): bool
    {
        $hasDateRange = $this->applyDateRangeMap($query, $searchFields, [
            'date_issue' => ['column' => 'created_at', 'hasTime' => true],
            'waybill_date' => ['column' => 'waybill_date', 'hasTime' => false],
        ]);
        $hasDateIssueRange = isset($searchFields['date_issue_from']) || isset($searchFields['date_issue_to']);
        $hasWaybillDateRange = isset($searchFields['waybill_date_from']) || isset($searchFields['waybill_date_to']);

        foreach ($searchFields as $field => $term) {
            if ($field === 'date_issue' && !$hasDateIssueRange) {
                if ($this->applyDateLikeFilter($query, 'created_at', $term, 'where', true)) {
                    $hasDateRange = true;
                }
            } elseif ($field === 'waybill_date' && !$hasWaybillDateRange) {
                if ($this->applyDateLikeFilter($query, 'waybill_date', $term, 'where', false)) {
                    $hasDateRange = true;
                }
            } elseif ($field === 'invoice_no') {
                $like = '%' . $this->escapeLike($term) . '%';
                $query->where(function ($q) use ($like) {
                    $q->where('invoice_numbers', 'like', $like)
                        ->orWhere('order_number', 'like', $like);
                });
            } elseif ($field === 'waybill_no') {
                $query->where('waybill_no', 'like', '%' . $this->escapeLike($term) . '%');
            } elseif ($field === 'customer_name') {
                foreach ($this->tokenize($term) as $token) {
                    $query->where('customer_name', 'like', '%' . $this->escapeLike($token) . '%');
                }
            } elseif ($field === 'total_amount') {
                $this->applyAmountFilter($query, $term);
            } elseif ($field === 'remarks') {
                foreach ($this->tokenize($term) as $token) {
                    $like = '%' . $this->escapeLike($token) . '%';
                    $onlineOrderNumbers = $this->resolveOnlineAddressOrderNumbers($token);
                    $query->where(function ($q) use ($like, $onlineOrderNumbers) {
                        $q->where('remarks', 'like', $like);
                        if ($onlineOrderNumbers !== []) {
                            $q->orWhereIn('order_number', $onlineOrderNumbers);
                        }
                    });
                }
            }
        }

        return $hasDateRange;
    }

    /**
     * Fallback for legacy single-string `search` callers: require every whitespace-delimited
     * token to match at least one searchable History column.
     */
    private function applyHistoryFallbackSearch($query, string $search): void
    {
        foreach ($this->tokenize($search) as $token) {
            $like = '%' . $this->escapeLike($token) . '%';
            $onlineOrderNumbers = $this->resolveOnlineAddressOrderNumbers($token);
            $cleanAmount = self::normalizeAmountSearch($token);

            $query->where(function ($q) use ($like, $token, $cleanAmount, $onlineOrderNumbers) {
                $q->where('order_number', 'like', $like)
                    ->orWhere('customer_name', 'like', $like)
                    ->orWhere('invoice_numbers', 'like', $like)
                    ->orWhere('waybill_no', 'like', $like)
                    ->orWhere('remarks', 'like', $like);

                $this->applyDateLikeFilter($q, 'created_at', $token, 'orWhere');
                $this->applyDateLikeFilter($q, 'waybill_date', $token, 'orWhere');

                if ($cleanAmount !== '' && is_numeric($cleanAmount)) {
                    $q->orWhereRaw('CAST(total_amount AS CHAR) LIKE ?', ['%' . $this->escapeLike($cleanAmount) . '%']);
                }

                if ($onlineOrderNumbers !== []) {
                    $q->orWhereIn('order_number', $onlineOrderNumbers);
                }
            });
        }
    }

    /**
     * @return bool True if an inline two-date range was applied.
     */
    private function applyDateLikeFilter(
        $query,
        string $column,
        string $term,
        string $booleanMethod = 'where',
        bool $hasTime = false
    ): bool {
        if (
            $booleanMethod === 'where'
            && preg_match('/^(\d{4}[\/\-]\d{1,2}[\/\-]\d{1,2}|\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})\s*(?:to|~|–|—|\s-\s)\s*(\d{4}[\/\-]\d{1,2}[\/\-]\d{1,2}|\d{1,2}[\/\-]\d{1,2}[\/\-]\d{4})$/i', trim($term), $rangeMatch)
        ) {
            $fromIso = self::normalizeIsoDate($rangeMatch[1]);
            $toIso = self::normalizeIsoDate($rangeMatch[2]);
            if ($fromIso !== null || $toIso !== null) {
                $this->applyDateRangeFilter($query, $column, $fromIso, $toIso, $hasTime);
                return true;
            }
        }

        $like = '%' . $this->escapeLike($term) . '%';

        $query->{$booleanMethod}(function ($q) use ($column, $like) {
            $q->whereRaw("CAST({$column} AS CHAR) LIKE ?", [$like])
                ->orWhereRaw("DATE_FORMAT(NULLIF(CAST({$column} AS CHAR), ''), '%m-%d-%Y') LIKE ?", [$like])
                ->orWhereRaw("DATE_FORMAT(NULLIF(CAST({$column} AS CHAR), ''), '%m/%d/%Y') LIKE ?", [$like])
                ->orWhereRaw("DATE_FORMAT(NULLIF(CAST({$column} AS CHAR), ''), '%m-%Y') LIKE ?", [$like])
                ->orWhereRaw("DATE_FORMAT(NULLIF(CAST({$column} AS CHAR), ''), '%m/%Y') LIKE ?", [$like]);
        });

        return false;
    }

    /**
     * @param array<string,string> $searchFields
     * @param array<string,array{column:string,hasTime:bool}> $rangeMap
     */
    private function applyDateRangeMap($query, array $searchFields, array $rangeMap): bool
    {
        $applied = false;
        foreach ($rangeMap as $field => $config) {
            $fromRaw = $searchFields[$field . '_from'] ?? null;
            $toRaw = $searchFields[$field . '_to'] ?? null;
            if ($fromRaw === null && $toRaw === null) {
                continue;
            }
            $from = $fromRaw !== null ? self::normalizeIsoDate($fromRaw) : null;
            $to = $toRaw !== null ? self::normalizeIsoDate($toRaw) : null;
            if ($from !== null || $to !== null) {
                $this->applyDateRangeFilter($query, $config['column'], $from, $to, $config['hasTime']);
                $applied = true;
            }
        }

        return $applied;
    }

    private function applyDateRangeFilter(
        $query,
        string $column,
        ?string $fromIso,
        ?string $toIso,
        bool $hasTime = false
    ): void {
        if ($fromIso === null && $toIso === null) {
            return;
        }

        if ($fromIso !== null && $toIso !== null && $fromIso > $toIso) {
            [$fromIso, $toIso] = [$toIso, $fromIso];
        }

        if ($hasTime) {
            if ($fromIso !== null) {
                $query->whereNotNull($column)->where($column, '>=', $fromIso . ' 00:00:00');
            }
            if ($toIso !== null) {
                $query->whereNotNull($column)->where($column, '<=', $toIso . ' 23:59:59');
            }
            return;
        }

        if ($fromIso !== null) {
            $query->whereRaw("DATE(NULLIF(CAST({$column} AS CHAR), '')) >= ?", [$fromIso]);
        }

        if ($toIso !== null) {
            $query->whereRaw("DATE(NULLIF(CAST({$column} AS CHAR), '')) <= ?", [$toIso]);
        }
    }

    public static function normalizeIsoDate(string $raw): ?string
    {
        $trimmed = trim($raw);
        if (preg_match('/^(\d{4})[\/\-](\d{1,2})[\/\-](\d{1,2})$/', $trimmed, $m)) {
            $y = (int) $m[1];
            $mo = (int) $m[2];
            $d = (int) $m[3];
            return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
        }
        if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/', $trimmed, $m)) {
            $mo = (int) $m[1];
            $d = (int) $m[2];
            $y = (int) $m[3];
            return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
        }

        return null;
    }

    private function resolvePerPage(Request $request): int
    {
        $requested = (int) $request->query('perPage', 50);
        return in_array($requested, self::ALLOWED_PER_PAGE, true) ? $requested : 50;
    }

    private function applyAmountFilter($query, string $term): void
    {
        $rawLike = '%' . $this->escapeLike($term) . '%';
        $clean = self::normalizeAmountSearch($term);

        $query->where(function ($q) use ($term, $rawLike, $clean) {
            $q->whereRaw('CAST(total_amount AS CHAR) LIKE ?', [$rawLike]);
            if ($clean !== '' && $clean !== $term) {
                $q->orWhereRaw('CAST(total_amount AS CHAR) LIKE ?', ['%' . $this->escapeLike($clean) . '%']);
            }
        });
    }

    /**
     * @return string[]
     */
    private function resolveOnlineAddressOrderNumbers(string $term): array
    {
        $escaped = $this->escapeLike($term);
        if ($escaped === '') {
            return [];
        }

        $matchingReports = OnlineReport::on('sales')
            ->where('addresses', 'like', '%' . $escaped . '%')
            ->get(['id', 'addresses']);

        $orderNumbers = [];
        foreach ($matchingReports as $report) {
            $addresses = is_array($report->addresses) ? $report->addresses : [];
            foreach ($addresses as $index => $address) {
                if (stripos((string) $address, $term) !== false) {
                    $orderNumbers['ONL-' . (int) $report->id . '-' . (int) $index] = true;
                }
            }
        }

        return array_keys($orderNumbers);
    }

    /**
     * @param array<string,mixed> $rawFields
     * @return array<string,string>
     */
    public static function normalizeSearchFields(array $rawFields): array
    {
        $normalized = [];
        foreach ($rawFields as $key => $value) {
            $field = trim((string) $key);
            if ($field === '' || !is_scalar($value)) {
                continue;
            }
            $term = trim((string) $value);
            if ($term !== '') {
                $normalized[$field] = $term;
            }
        }

        return $normalized;
    }

    /**
     * @return string[]
     */
    public static function tokenize(string $text): array
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return [];
        }

        $parts = preg_split('/\s+/', $trimmed);
        if (!is_array($parts)) {
            return [$trimmed];
        }

        $tokens = array_values(array_filter(array_map('trim', $parts), static fn ($t) => $t !== ''));
        return array_slice($tokens, 0, 6);
    }

    public static function normalizeAmountSearch(string $term): string
    {
        return trim((string) preg_replace('/[₱,\s]/u', '', $term));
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

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
