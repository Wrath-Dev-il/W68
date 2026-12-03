<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaidInvoiceReportController extends Controller
{
    private function ensureAuthenticated(): void
    {
        if (!session('user')) {
            abort(403, 'Unauthorized');
        }
    }

    public function customers(Request $request)
    {
        $this->ensureAuthenticated();

        $query = trim((string) $request->query('query', ''));

        $customers = DB::connection('masterlist')
            ->table('customers')
            ->when($query !== '', function ($q) use ($query) {
                $q->where('name', 'like', '%' . $query . '%');
            })
            ->orderBy('name')
            ->limit(50)
            ->get(['id', 'name'])
            ->map(fn ($customer) => [
                'id' => (int) $customer->id,
                'name' => (string) $customer->name,
            ])
            ->values();

        return response()->json($customers);
    }

    public function suppliers(Request $request)
    {
        $this->ensureAuthenticated();

        $query = trim((string) $request->query('query', ''));

        $suppliers = DB::connection('masterlist')
            ->table('suppliers')
            ->when($query !== '', function ($q) use ($query) {
                $q->where(function ($w) use ($query) {
                    $w->where('name', 'like', '%' . $query . '%')
                        ->orWhere('supplier_code', 'like', '%' . $query . '%');
                });
            })
            ->orderBy('name')
            ->limit(50)
            ->get(['id', 'name', 'supplier_code'])
            ->map(fn ($supplier) => [
                'id' => (int) $supplier->id,
                'name' => (string) $supplier->name,
                'supplier_code' => (string) ($supplier->supplier_code ?? ''),
            ])
            ->values();

        return response()->json($suppliers);
    }

    public function salesmen(Request $request)
    {
        $this->ensureAuthenticated();

        $query = trim((string) $request->query('query', ''));

        $salesmen = DB::connection('sales')
            ->table('sales_notes')
            ->whereNotNull('salesman')
            ->where('salesman', '!=', '')
            ->when($query !== '', function ($q) use ($query) {
                $q->where('salesman', 'like', '%' . $query . '%');
            })
            ->distinct()
            ->orderBy('salesman')
            ->limit(50)
            ->pluck('salesman')
            ->map(fn ($value) => trim((string) $value))
            ->filter()
            ->unique()
            ->values();

        return response()->json($salesmen);
    }

    public function data(Request $request)
    {
        $this->ensureAuthenticated();
        @ini_set('memory_limit', '512M');
        @set_time_limit(120);

        $validated = $request->validate([
            'report_type' => 'required|in:sales,purchase',
            'date_type' => 'required|in:annual,range,asof',
            'year' => 'nullable|integer|min:2000|max:2100',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'date_as_of' => 'nullable|date',
            'customer_ids' => 'nullable|array',
            'customer_ids.*' => 'integer',
            'supplier_ids' => 'nullable|array',
            'supplier_ids.*' => 'integer',
            'salesman' => 'nullable|string|max:255',
        ]);

        try {
            [$dateType, $from, $to, $periodLabel] = $this->resolvePeriod($validated);

            $reportType = $validated['report_type'];
            $result = $reportType === 'sales'
                ? $this->buildSalesReport($validated, $from, $to)
                : $this->buildPurchaseReport($validated, $from, $to);

            return response()->json([
                'success' => true,
                'report_type' => $reportType,
                'date_type' => $dateType,
                'period_label' => $periodLabel,
                'groups' => $result['groups'],
                'grand_total' => $result['grand_total'],
                'grand_invoices' => $result['grand_invoices'],
                'generated_at' => now()->format('Y-m-d H:i:s'),
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('Paid invoice report error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to generate the report. Please try again.',
            ], 500);
        }
    }

    /**
     * @return array{0:string,1:Carbon,2:Carbon,3:string}
     */
    private function resolvePeriod(array $data): array
    {
        $dateType = (string) $data['date_type'];

        if ($dateType === 'annual') {
            $year = (int) ($data['year'] ?? now()->year);
            if ($year < 2000 || $year > 2100) {
                throw new \InvalidArgumentException('Please provide a valid report year.');
            }

            return [
                $dateType,
                Carbon::create($year, 1, 1)->startOfDay(),
                Carbon::create($year, 12, 31)->endOfDay(),
                (string) $year,
            ];
        }

        if ($dateType === 'range') {
            if (empty($data['date_from']) || empty($data['date_to'])) {
                throw new \InvalidArgumentException('Please provide both the From and To dates.');
            }

            $from = Carbon::parse($data['date_from'])->startOfDay();
            $to = Carbon::parse($data['date_to'])->endOfDay();

            if ($from->greaterThan($to)) {
                throw new \InvalidArgumentException('The From date must not be after the To date.');
            }

            return [
                $dateType,
                $from,
                $to,
                $from->format('M j, Y') . ' - ' . $to->format('M j, Y'),
            ];
        }

        if (empty($data['date_as_of'])) {
            throw new \InvalidArgumentException('Please provide an As Of date.');
        }

        $asOf = Carbon::parse($data['date_as_of'])->endOfDay();

        return [
            $dateType,
            Carbon::create(2000, 1, 1)->startOfDay(),
            $asOf,
            'As of ' . $asOf->format('M j, Y'),
        ];
    }

    private function buildSalesReport(array $data, Carbon $from, Carbon $to): array
    {
        $rows = DB::connection('accounting')
            ->table('process_payment_invoices as ppi')
            ->join('process_payments as pp', 'pp.id', '=', 'ppi.process_payment_id')
            ->whereIn('ppi.source_type', ['sales_order', 'online_report', 'consignment_invoice'])
            ->where('ppi.paid_amount', '>', 0)
            ->where(function ($q) {
                $q->whereRaw("UPPER(TRIM(COALESCE(ppi.payment_status, ''))) = 'FULL'")
                    ->orWhere(function ($legacy) {
                        $legacy->whereRaw("UPPER(TRIM(COALESCE(ppi.payment_status, ''))) NOT IN ('PARTIAL', 'CANCELLED', 'VOID')")
                            ->whereRaw('ppi.paid_amount >= (ppi.due_amount - 0.005)');
                    });
            })
            ->whereRaw("UPPER(TRIM(COALESCE(pp.status, 'POSTED'))) NOT IN ('CANCELLED', 'VOID')")
            ->when(!empty($data['customer_ids']), function ($q) use ($data) {
                $q->whereIn('pp.customer_id', array_map('intval', $data['customer_ids']));
            })
            ->orderByRaw('COALESCE(pp.payment_date, DATE(ppi.created_at))')
            ->orderBy('ppi.id')
            ->get([
                'ppi.id',
                'ppi.source_type',
                'ppi.source_id',
                'ppi.invoice_no',
                'ppi.invoice_amount',
                'ppi.due_amount',
                'ppi.paid_amount',
                'ppi.adjustment',
                'ppi.payment_status',
                'ppi.created_at',
                'pp.id as payment_id',
                'pp.customer_id',
                'pp.customer_name',
                'pp.payment_date',
            ]);

        $salesOrderIds = $rows->where('source_type', 'sales_order')->pluck('source_id')->map(fn ($id) => (int) $id)->unique()->values();
        $consignmentIds = $rows->where('source_type', 'consignment_invoice')->pluck('source_id')->map(fn ($id) => (int) $id)->unique()->values();
        $onlineReportIds = $rows->where('source_type', 'online_report')->pluck('source_id')->map(fn ($id) => (int) $id)->unique()->values();

        $salesOrders = $salesOrderIds->isEmpty()
            ? collect()
            : DB::connection('sales')
                ->table('sales_orders as so')
                ->leftJoin('sales_notes as sn', 'sn.id', '=', 'so.sales_note_id')
                ->whereIn('so.id', $salesOrderIds->all())
                ->get([
                    'so.id',
                    'so.customer_id',
                    'so.customer_name',
                    'so.order_number',
                    'so.invoice_numbers',
                    'so.sales_note_id',
                    'so.created_at',
                    'so.updated_at',
                    'sn.sales_number',
                    'sn.order_date',
                    'sn.salesman',
                ])
                ->keyBy('id');

        $consignments = $consignmentIds->isEmpty()
            ? collect()
            : DB::connection('sales')
                ->table('consignment_invoices as ci')
                ->leftJoin('sales_notes as sn', 'sn.id', '=', 'ci.sales_note_id')
                ->whereIn('ci.id', $consignmentIds->all())
                ->get([
                    'ci.id',
                    'ci.customer_id',
                    'ci.customer_name',
                    'ci.invoice_number',
                    'ci.waybill_date',
                    'ci.created_at',
                    'ci.updated_at',
                    'sn.sales_number',
                    'sn.order_date',
                    'sn.salesman',
                ])
                ->keyBy('id');

        $onlineReports = $onlineReportIds->isEmpty()
            ? collect()
            : DB::connection('sales')
                ->table('online_reports')
                ->whereIn('id', $onlineReportIds->all())
                ->get(['id', 'created_at', 'updated_at', 'sales_note_ids'])
                ->keyBy('id');

        $onlineReportSalesmanMap = $this->buildOnlineReportSalesmanMap($onlineReports);
        $onlineOrderMap = $this->buildOnlineOrderMap($onlineReportIds->all());

        $resolvedRows = $rows->map(function ($row) use ($salesOrders, $consignments, $onlineReports, $onlineReportSalesmanMap, $onlineOrderMap) {
            $sourceType = (string) $row->source_type;
            $sourceId = (int) $row->source_id;
            $invoiceNo = trim((string) ($row->invoice_no ?? ''));
            $documentDate = null;
            $salesman = '';
            $customerName = trim((string) ($row->customer_name ?? ''));

            if ($sourceType === 'sales_order') {
                $order = $salesOrders->get($sourceId);
                if ($order) {
                    $customerName = trim((string) ($order->customer_name ?? $customerName));
                    $salesman = trim((string) ($order->salesman ?? ''));
                    $documentDate = $order->order_date ?: $order->created_at;
                    if ($invoiceNo === '') {
                        $invoiceNo = $this->firstInvoiceNumber($order->invoice_numbers ?? '');
                    }
                }
            } elseif ($sourceType === 'consignment_invoice') {
                $invoice = $consignments->get($sourceId);
                if ($invoice) {
                    $customerName = trim((string) ($invoice->customer_name ?? $customerName));
                    $salesman = trim((string) ($invoice->salesman ?? ''));
                    $documentDate = $invoice->order_date ?: ($invoice->waybill_date ?: $invoice->created_at);
                    if ($invoiceNo === '') {
                        $invoiceNo = trim((string) ($invoice->invoice_number ?? ''));
                    }
                }
            } elseif ($sourceType === 'online_report') {
                $onlineOrder = $this->findOnlineOrderMatch($onlineOrderMap, $sourceId, $invoiceNo);

                if ($onlineOrder) {
                    $salesman = trim((string) ($onlineOrder['salesman'] ?? ''));
                    $documentDate = $onlineOrder['date'] ?? null;
                }

                if (!$documentDate) {
                    $report = $onlineReports->get($sourceId);
                    $documentDate = $report->created_at ?? null;
                }

                if ($salesman === '') {
                    $salesman = trim((string) ($onlineReportSalesmanMap[$sourceId] ?? ''));
                }
            }

            $effectiveDate = $documentDate ?: ($row->payment_date ?: $row->created_at);

            return (object) [
                'customer_id' => (int) $row->customer_id,
                'customer_name' => $customerName !== '' ? $customerName : '---',
                'invoice_no' => $invoiceNo !== '' ? $invoiceNo : ('PAY-' . (int) $row->payment_id),
                'salesman' => $salesman,
                'date' => $effectiveDate ? Carbon::parse($effectiveDate)->format('Y-m-d') : '',
                'sort_date' => $effectiveDate ? Carbon::parse($effectiveDate)->timestamp : 0,
                'amount' => round((float) ($row->invoice_amount ?: $row->paid_amount), 2),
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'payment_id' => (int) $row->payment_id,
            ];
        })->filter(function ($row) use ($from, $to) {
            if ($row->date === '') {
                return false;
            }

            $date = Carbon::parse($row->date)->startOfDay();

            return $date->greaterThanOrEqualTo($from) && $date->lessThanOrEqualTo($to);
        });

        $salesmanFilter = strtolower(trim((string) ($data['salesman'] ?? '')));
        if ($salesmanFilter !== '') {
            $resolvedRows = $resolvedRows->filter(
                fn ($row) => strtolower(trim((string) $row->salesman)) === $salesmanFilter
            );
        }

        // One fully-paid invoice should appear once even when both an Online Report
        // and a generated local Sales Order carry the same invoice number.
        $deduped = [];
        foreach ($resolvedRows->sortBy([['sort_date', 'asc'], ['payment_id', 'asc']]) as $row) {
            $invoiceKey = $this->normalizeInvoiceKey($row->invoice_no);
            $key = $invoiceKey !== ''
                ? $row->customer_id . '|' . $invoiceKey
                : $row->source_type . '|' . $row->source_id . '|' . $row->payment_id;
            $deduped[$key] = $row;
        }

        $rowsByCustomer = collect($deduped)->groupBy('customer_id');
        $customerIds = collect($data['customer_ids'] ?? [])->map(fn ($id) => (int) $id)->filter()->unique()->values();

        $customerNames = $customerIds->isEmpty()
            ? collect()
            : DB::connection('masterlist')
                ->table('customers')
                ->whereIn('id', $customerIds->all())
                ->pluck('name', 'id');

        $groupOrder = $customerIds->isNotEmpty()
            ? $customerIds
            : $rowsByCustomer->keys()->map(fn ($id) => (int) $id)->values();

        $groups = [];
        foreach ($groupOrder as $customerId) {
            $customerRows = $rowsByCustomer->get($customerId, collect())
                ->sortBy([['sort_date', 'asc'], ['invoice_no', 'asc']])
                ->values();

            if ($customerRows->isEmpty() && $customerIds->isEmpty()) {
                continue;
            }

            $name = trim((string) ($customerNames->get($customerId) ?? ''));
            if ($name === '') {
                $firstCustomerRow = $customerRows->first();
                $name = $firstCustomerRow ? trim((string) ($firstCustomerRow->customer_name ?? '')) : '';
            }

            $groups[] = [
                'id' => (int) $customerId,
                'name' => $name !== '' ? $name : '---',
                'total_amount' => round((float) $customerRows->sum('amount'), 2),
                'total_invoices' => $customerRows->count(),
                'rows' => $customerRows->map(fn ($row) => [
                    'date' => $row->date,
                    'invoice_no' => $row->invoice_no,
                    'salesman' => $row->salesman,
                    'amount' => round((float) $row->amount, 2),
                ])->values()->all(),
            ];
        }

        return [
            'groups' => $groups,
            'grand_total' => round((float) collect($groups)->sum('total_amount'), 2),
            'grand_invoices' => (int) collect($groups)->sum('total_invoices'),
        ];
    }

    private function buildPurchaseReport(array $data, Carbon $from, Carbon $to): array
    {
        $rows = DB::connection('accounting')
            ->table('payable_cheque_voucher_invoices as pvi')
            ->join('payable_cheque_vouchers as pv', 'pv.id', '=', 'pvi.payable_cheque_voucher_id')
            ->where('pv.is_draft', false)
            ->where('pvi.amount_paid', '>', 0)
            ->where(function ($q) {
                $q->whereRaw("UPPER(TRIM(COALESCE(pvi.payment_status, ''))) = 'FULL'")
                    ->orWhere(function ($legacy) {
                        $legacy->whereRaw("UPPER(TRIM(COALESCE(pvi.payment_status, ''))) NOT IN ('PARTIAL', 'CANCELLED', 'VOID')")
                            ->whereRaw('pvi.amount_paid >= (pvi.amount_due - 0.005)');
                    });
            })
            ->whereRaw("UPPER(TRIM(COALESCE(pv.status, 'POSTED'))) NOT IN ('CANCELLED', 'VOID')")
            ->when(!empty($data['supplier_ids']), function ($q) use ($data) {
                $q->whereIn('pv.supplier_id', array_map('intval', $data['supplier_ids']));
            })
            ->orderByRaw('COALESCE(pv.voucher_date, DATE(pvi.created_at))')
            ->orderBy('pvi.id')
            ->get([
                'pvi.id',
                'pvi.purchase_order_id',
                'pvi.purchase_no',
                'pvi.invoice_no',
                'pvi.invoice_amount',
                'pvi.amount_due',
                'pvi.amount_paid',
                'pvi.payment_status',
                'pvi.created_at',
                'pv.id as voucher_id',
                'pv.voucher_no',
                'pv.supplier_id',
                'pv.supplier_name',
                'pv.voucher_date',
            ]);

        $purchaseOrderIds = $rows->pluck('purchase_order_id')->filter()->map(fn ($id) => (int) $id)->unique()->values();

        $purchaseOrders = $purchaseOrderIds->isEmpty()
            ? collect()
            : DB::connection('purchase')
                ->table('purchase_orders')
                ->whereIn('id', $purchaseOrderIds->all())
                ->get(['id', 'po_number', 'supplier_invoice_number', 'date', 'total_amount', 'actual_total_amount', 'created_at'])
                ->keyBy('id');

        $resolvedRows = $rows->map(function ($row) use ($purchaseOrders) {
            $po = $purchaseOrders->get((int) $row->purchase_order_id);
            $invoiceNo = trim((string) ($row->invoice_no ?? ''));

            if ($invoiceNo === '' && $po) {
                $invoiceNo = trim((string) ($po->supplier_invoice_number ?? ''));
            }
            if ($invoiceNo === '' && $po) {
                $invoiceNo = trim((string) ($po->po_number ?? ''));
            }
            if ($invoiceNo === '') {
                $invoiceNo = trim((string) ($row->purchase_no ?? ''));
            }

            $amount = $po ? (float) ($po->actual_total_amount ?? 0) : 0;
            if ($amount <= 0) {
                $amount = $po ? (float) ($po->total_amount ?? 0) : 0;
            }
            if ($amount <= 0) {
                $amount = (float) ($row->invoice_amount ?: $row->amount_paid);
            }

            $documentDate = $po ? ($po->date ?? null) : null;
            if (!$documentDate) {
                $documentDate = $row->voucher_date ?: $row->created_at;
            }

            return (object) [
                'supplier_id' => (int) $row->supplier_id,
                'supplier_name' => trim((string) ($row->supplier_name ?? '')) ?: '---',
                'invoice_no' => $invoiceNo !== '' ? $invoiceNo : ('PVI-' . (int) $row->id),
                'date' => $documentDate ? Carbon::parse($documentDate)->format('Y-m-d') : '',
                'sort_date' => $documentDate ? Carbon::parse($documentDate)->timestamp : 0,
                'amount' => round($amount, 2),
                'purchase_order_id' => (int) $row->purchase_order_id,
                'voucher_id' => (int) $row->voucher_id,
            ];
        })->filter(function ($row) use ($from, $to) {
            if ($row->date === '') {
                return false;
            }

            $date = Carbon::parse($row->date)->startOfDay();

            return $date->greaterThanOrEqualTo($from) && $date->lessThanOrEqualTo($to);
        });

        $deduped = [];
        foreach ($resolvedRows->sortBy([['sort_date', 'asc'], ['voucher_id', 'asc']]) as $row) {
            $invoiceKey = $this->normalizeInvoiceKey($row->invoice_no);
            $key = $invoiceKey !== ''
                ? $row->supplier_id . '|' . $invoiceKey
                : $row->supplier_id . '|PO|' . $row->purchase_order_id;
            $deduped[$key] = $row;
        }

        $rowsBySupplier = collect($deduped)->groupBy('supplier_id');
        $supplierIds = collect($data['supplier_ids'] ?? [])->map(fn ($id) => (int) $id)->filter()->unique()->values();

        $supplierNames = $supplierIds->isEmpty()
            ? collect()
            : DB::connection('masterlist')
                ->table('suppliers')
                ->whereIn('id', $supplierIds->all())
                ->pluck('name', 'id');

        $groupOrder = $supplierIds->isNotEmpty()
            ? $supplierIds
            : $rowsBySupplier->keys()->map(fn ($id) => (int) $id)->values();

        $groups = [];
        foreach ($groupOrder as $supplierId) {
            $supplierRows = $rowsBySupplier->get($supplierId, collect())
                ->sortBy([['sort_date', 'asc'], ['invoice_no', 'asc']])
                ->values();

            if ($supplierRows->isEmpty() && $supplierIds->isEmpty()) {
                continue;
            }

            $name = trim((string) ($supplierNames->get($supplierId) ?? ''));
            if ($name === '') {
                $firstSupplierRow = $supplierRows->first();
                $name = $firstSupplierRow ? trim((string) ($firstSupplierRow->supplier_name ?? '')) : '';
            }

            $groups[] = [
                'id' => (int) $supplierId,
                'name' => $name !== '' ? $name : '---',
                'total_amount' => round((float) $supplierRows->sum('amount'), 2),
                'total_invoices' => $supplierRows->count(),
                'rows' => $supplierRows->map(fn ($row) => [
                    'date' => $row->date,
                    'invoice_no' => $row->invoice_no,
                    'salesman' => '',
                    'amount' => round((float) $row->amount, 2),
                ])->values()->all(),
            ];
        }

        return [
            'groups' => $groups,
            'grand_total' => round((float) collect($groups)->sum('total_amount'), 2),
            'grand_invoices' => (int) collect($groups)->sum('total_invoices'),
        ];
    }

    private function buildOnlineOrderMap(array $reportIds): array
    {
        if (empty($reportIds)) {
            return [];
        }

        $orders = DB::connection('sales')
            ->table('sales_orders as so')
            ->leftJoin('sales_notes as sn', 'sn.id', '=', 'so.sales_note_id')
            ->whereIn('so.status', ['Confirmed', 'Closed'])
            ->where(function ($q) use ($reportIds) {
                foreach ($reportIds as $reportId) {
                    $q->orWhere('so.order_number', 'like', 'ONL-' . (int) $reportId . '-%');
                }
            })
            ->orderByDesc('so.id')
            ->get([
                'so.id',
                'so.order_number',
                'so.invoice_numbers',
                'so.created_at',
                'so.updated_at',
                'sn.order_date',
                'sn.salesman',
            ]);

        $normalize = static fn ($value): string => strtoupper(preg_replace('/\s+/', '', trim((string) $value)) ?? '');
        $map = [];

        foreach ($orders as $order) {
            if (!preg_match('/^ONL-(\d+)-/', (string) $order->order_number, $match)) {
                continue;
            }

            $reportId = (int) $match[1];
            $invoiceValues = json_decode((string) ($order->invoice_numbers ?? ''), true);
            if (!is_array($invoiceValues)) {
                $invoiceValues = preg_split('/[,\n\r]+/', (string) ($order->invoice_numbers ?? '')) ?: [];
            }

            foreach ($invoiceValues as $invoiceValue) {
                $invoiceNo = $normalize($invoiceValue);
                if ($invoiceNo === '') {
                    continue;
                }

                $key = $reportId . ':' . $invoiceNo;
                if (!isset($map[$key])) {
                    $map[$key] = [
                        'date' => $order->order_date ?: $order->created_at,
                        'salesman' => trim((string) ($order->salesman ?? '')),
                    ];
                }
            }
        }

        return $map;
    }

    private function findOnlineOrderMatch(array $map, int $reportId, string $invoiceNo): ?array
    {
        $normalized = $this->normalizeInvoiceKey($invoiceNo);
        if ($normalized === '') {
            return null;
        }

        return $map[$reportId . ':' . $normalized] ?? null;
    }

    private function buildOnlineReportSalesmanMap($onlineReports): array
    {
        if ($onlineReports->isEmpty()) {
            return [];
        }

        $reportNoteIds = [];
        $allNoteIds = [];
        foreach ($onlineReports as $report) {
            $ids = $this->decodeIds($report->sales_note_ids ?? '');
            $reportNoteIds[(int) $report->id] = $ids;
            foreach ($ids as $id) {
                $allNoteIds[$id] = $id;
            }
        }

        if (empty($allNoteIds)) {
            return [];
        }

        $salesmanByNote = DB::connection('sales')
            ->table('sales_notes')
            ->whereIn('id', array_values($allNoteIds))
            ->whereNotNull('salesman')
            ->where('salesman', '!=', '')
            ->pluck('salesman', 'id');

        $map = [];
        foreach ($reportNoteIds as $reportId => $noteIds) {
            foreach ($noteIds as $noteId) {
                $salesman = trim((string) ($salesmanByNote->get($noteId) ?? ''));
                if ($salesman !== '') {
                    $map[$reportId] = $salesman;
                    break;
                }
            }
        }

        return $map;
    }

    private function firstInvoiceNumber($value): string
    {
        $decoded = json_decode((string) $value, true);
        if (is_array($decoded)) {
            foreach ($decoded as $invoice) {
                $invoice = trim((string) $invoice);
                if ($invoice !== '') {
                    return $invoice;
                }
            }
            return '';
        }

        $parts = preg_split('/[,\n\r]+/', (string) $value) ?: [];
        foreach ($parts as $part) {
            $part = trim((string) $part);
            if ($part !== '') {
                return $part;
            }
        }

        return '';
    }

    private function decodeIds($value): array
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map('intval', $value), fn ($id) => $id > 0));
        }

        $decoded = json_decode((string) $value, true);
        if (is_array($decoded)) {
            return array_values(array_filter(array_map('intval', $decoded), fn ($id) => $id > 0));
        }

        return array_values(array_filter(
            array_map('intval', preg_split('/[,\s]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY) ?: []),
            fn ($id) => $id > 0
        ));
    }

    private function normalizeInvoiceKey($value): string
    {
        return strtoupper(preg_replace('/\s+/', '', trim((string) $value)) ?? '');
    }
}
