<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

// W68_PAID_UNPAID_REPORT_TYPE_20261212
class PaidInvoiceReportExport implements FromArray, WithEvents, WithTitle
{
    private array $report;

    /** @var array<int,string> */
    private array $metaHeaderRows = [];

    /** @var int[] */
    private array $tableHeaderRows = [];

    /** @var int[] */
    private array $dataRows = [];

    private ?int $grandTotalRow = null;

    public function __construct(array $report)
    {
        $this->report = $report;
    }

    public function title(): string
    {
        return ($this->report['report_type'] ?? 'sales_order') === 'purchase_order'
            ? 'Purchase Order Report'
            : 'Sales Order Report';
    }

    public function array(): array
    {
        $isPurchase = ($this->report['report_type'] ?? 'sales_order') === 'purchase_order';
        $colCount = $isPurchase ? 5 : 6;
        $paymentStatus = ($this->report['payment_status'] ?? 'both') === 'paid' ? 'paid' : 'both';

        $title = (string) ($this->report['report_title'] ?? ($isPurchase ? 'PURCHASE ORDER REPORT' : 'SALES ORDER REPORT'));
        $paymentStatusLabel = trim((string) ($this->report['payment_status_label']
            ?? ($paymentStatus === 'paid' ? 'PAID ONLY' : 'BOTH (PAID & UNPAID)')));
        $dateLine = trim((string) ($this->report['date_type_label'] ?? 'ANNUAL'));
        $dateVal = trim((string) ($this->report['date_value_label'] ?? ''));
        if ($dateVal !== '') {
            $dateLine .= ' : ' . $dateVal;
        }
        if ($paymentStatusLabel !== '') {
            $dateLine .= '  |  ' . $paymentStatusLabel;
        }

        $rows = [];
        $rows[] = self::padRow([$title], $colCount);
        $rows[] = self::padRow([$dateLine], $colCount);
        $rows[] = self::padRow([], $colCount);

        $groups = is_array($this->report['groups'] ?? null) ? $this->report['groups'] : [];

        if ($groups === []) {
            $emptyText = $paymentStatus === 'paid'
                ? 'No paid invoices found for the selected filters.'
                : 'No paid, partially paid, or unpaid orders found for the selected filters.';
            $rows[] = self::padRow([$emptyText], $colCount);
            return $rows;
        }

        foreach ($groups as $groupIndex => $group) {
            if ($groupIndex > 0) {
                $rows[] = self::padRow([], $colCount);
            }

            $nameLabel = $isPurchase ? 'SUPPLIER NAME:' : 'CUSTOMER NAME:';
            $entityName = $isPurchase
                ? (string) ($group['supplier_name'] ?? 'Unknown Supplier')
                : (string) ($group['customer_name'] ?? 'Unknown Customer');
            $totalAmount = round((float) ($group['total_amount'] ?? 0), 2);
            $totalPaid = round((float) ($group['total_paid'] ?? 0), 2);
            $totalBalance = round((float) ($group['total_balance'] ?? 0), 2);
            $totalInvoices = (int) ($group['total_invoices'] ?? count($group['rows'] ?? []));

            // Customer / Supplier Header Block
            $metaRow1 = count($rows) + 1;
            $this->metaHeaderRows[$metaRow1] = 'entity';
            if ($isPurchase) {
                $rows[] = self::padRow([$nameLabel, $entityName, 'TOTAL INVOICE: ' . $totalInvoices], $colCount);
            } else {
                $rows[] = self::padRow([$nameLabel, $entityName, 'TOTAL INVOICE:', $totalInvoices], $colCount);
            }

            $metaRow2 = count($rows) + 1;
            $this->metaHeaderRows[$metaRow2] = 'total';
            $rows[] = self::padRow(['Total Amount', $totalAmount], $colCount);

            $metaRow3 = count($rows) + 1;
            $this->metaHeaderRows[$metaRow3] = 'paid-total';
            $rows[] = self::padRow(['Total Paid', $totalPaid, 'Balance', $totalBalance], $colCount);

            // Table Columns Header
            $tableHeaderRowNum = count($rows) + 1;
            $this->tableHeaderRows[] = $tableHeaderRowNum;
            $rows[] = $isPurchase
                ? ['date', 'invoice', 'AMOUNT', 'BALANCE', 'STATUS']
                : ['date', 'invoice', 'salesman', 'AMOUNT', 'BALANCE', 'STATUS'];

            // Invoice Rows
            foreach ((array) ($group['rows'] ?? []) as $item) {
                $dataRowNum = count($rows) + 1;
                $this->dataRows[] = $dataRowNum;

                if ($isPurchase) {
                    $rows[] = [
                        (string) ($item['date'] ?? '---'),
                        (string) ($item['invoice'] ?? '---'),
                        round((float) ($item['amount'] ?? 0), 2),
                        round((float) ($item['balance'] ?? 0), 2),
                        strtoupper((string) ($item['status'] ?? 'PAID')),
                    ];
                } else {
                    $rows[] = [
                        (string) ($item['date'] ?? '---'),
                        (string) ($item['invoice'] ?? '---'),
                        (string) ($item['salesman'] ?? 'Unassigned'),
                        round((float) ($item['amount'] ?? 0), 2),
                        round((float) ($item['balance'] ?? 0), 2),
                        strtoupper((string) ($item['status'] ?? 'PAID')),
                    ];
                }
            }
        }

        // Grand Total Row
        $rows[] = self::padRow([], $colCount);
        $this->grandTotalRow = count($rows) + 1;
        $grandAmount = round((float) ($this->report['grand_total_amount'] ?? 0), 2);
        $grandPaid = round((float) ($this->report['grand_total_paid'] ?? 0), 2);
        $grandBalance = round((float) ($this->report['grand_total_balance'] ?? 0), 2);
        $grandInvoices = (int) ($this->report['grand_total_invoices'] ?? 0);

        if ($isPurchase) {
            $rows[] = ['GRAND TOTAL', 'Total Invoices: ' . $grandInvoices, $grandAmount, $grandBalance, ''];
        } else {
            $rows[] = ['GRAND TOTAL', '', 'Total Invoices: ' . $grandInvoices, $grandAmount, $grandBalance, ''];
        }

        return $rows;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $isPurchase = ($this->report['report_type'] ?? 'sales_order') === 'purchase_order';
                $lastCol = $isPurchase ? 'E' : 'F';
                $amountCol = $isPurchase ? 'C' : 'D';
                $balanceCol = $isPurchase ? 'D' : 'E';

                // Report Title Banner
                $sheet->mergeCells("A1:{$lastCol}1");
                $sheet->mergeCells("A2:{$lastCol}2");

                $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
                    'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => '111827']],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_CENTER,
                        'vertical' => Alignment::VERTICAL_CENTER,
                    ],
                ]);
                $sheet->getStyle("A2:{$lastCol}2")->applyFromArray([
                    'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => '374151']],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_CENTER,
                        'vertical' => Alignment::VERTICAL_CENTER,
                    ],
                ]);
                $sheet->getRowDimension(1)->setRowHeight(24);
                $sheet->getRowDimension(2)->setRowHeight(20);

                // Entity / Total meta rows
                foreach ($this->metaHeaderRows as $rowNum => $kind) {
                    $sheet->getStyle("A{$rowNum}:{$lastCol}{$rowNum}")->applyFromArray([
                        'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '111827']],
                        'fill' => [
                            'fillType' => Fill::FILL_SOLID,
                            'startColor' => ['rgb' => $kind === 'entity' ? 'F3F4F6' : 'F9FAFB'],
                        ],
                        'borders' => [
                            'allBorders' => [
                                'borderStyle' => Border::BORDER_THIN,
                                'color' => ['rgb' => 'D1D5DB'],
                            ],
                        ],
                    ]);
                    if ($kind === 'total') {
                        $sheet->getStyle("B{$rowNum}")->getNumberFormat()
                            ->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED2);
                        $sheet->getStyle("B{$rowNum}")->getAlignment()
                            ->setHorizontal(Alignment::HORIZONTAL_LEFT);
                    }
                    if ($kind === 'paid-total') {
                        foreach (['B', 'D'] as $paidBalanceCol) {
                            $sheet->getStyle("{$paidBalanceCol}{$rowNum}")->getNumberFormat()
                                ->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED2);
                            $sheet->getStyle("{$paidBalanceCol}{$rowNum}")->getAlignment()
                                ->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                        }
                    }
                    if ($kind === 'entity' && !$isPurchase) {
                        $sheet->getStyle("D{$rowNum}")->getAlignment()
                            ->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                    }
                }

                // Table header rows
                foreach ($this->tableHeaderRows as $rowNum) {
                    $sheet->getStyle("A{$rowNum}:{$lastCol}{$rowNum}")->applyFromArray([
                        'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
                        'fill' => [
                            'fillType' => Fill::FILL_SOLID,
                            'startColor' => ['rgb' => '1E293B'],
                        ],
                        'alignment' => [
                            'horizontal' => Alignment::HORIZONTAL_CENTER,
                            'vertical' => Alignment::VERTICAL_CENTER,
                        ],
                        'borders' => [
                            'allBorders' => [
                                'borderStyle' => Border::BORDER_THIN,
                                'color' => ['rgb' => '1E293B'],
                            ],
                        ],
                    ]);
                    foreach ([$amountCol, $balanceCol] as $numCol) {
                        $sheet->getStyle("{$numCol}{$rowNum}")->getAlignment()
                            ->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                    }
                    $sheet->getRowDimension($rowNum)->setRowHeight(20);
                }

                // Detail data rows
                foreach ($this->dataRows as $rowNum) {
                    $sheet->getStyle("A{$rowNum}:{$lastCol}{$rowNum}")->applyFromArray([
                        'borders' => [
                            'allBorders' => [
                                'borderStyle' => Border::BORDER_THIN,
                                'color' => ['rgb' => 'E5E7EB'],
                            ],
                        ],
                    ]);
                    foreach ([$amountCol, $balanceCol] as $numCol) {
                        $sheet->getStyle("{$numCol}{$rowNum}")->getNumberFormat()
                            ->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED2);
                        $sheet->getStyle("{$numCol}{$rowNum}")->getAlignment()
                            ->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                    }
                }

                // Grand total row
                if ($this->grandTotalRow !== null) {
                    $r = $this->grandTotalRow;
                    $sheet->getStyle("A{$r}:{$lastCol}{$r}")->applyFromArray([
                        'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => '111827']],
                        'fill' => [
                            'fillType' => Fill::FILL_SOLID,
                            'startColor' => ['rgb' => 'DBEAFE'],
                        ],
                        'borders' => [
                            'allBorders' => [
                                'borderStyle' => Border::BORDER_THIN,
                                'color' => ['rgb' => '93C5FD'],
                            ],
                        ],
                    ]);
                    foreach ([$amountCol, $balanceCol] as $numCol) {
                        $sheet->getStyle("{$numCol}{$r}")->getNumberFormat()
                            ->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED2);
                        $sheet->getStyle("{$numCol}{$r}")->getAlignment()
                            ->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                    }
                    $sheet->getRowDimension($r)->setRowHeight(22);
                }

                // Column widths
                $colWidths = $isPurchase
                    ? [1 => 18, 2 => 36, 3 => 18, 4 => 18, 5 => 14]
                    : [1 => 18, 2 => 26, 3 => 24, 4 => 18, 5 => 18, 6 => 14];

                foreach ($colWidths as $colIdx => $width) {
                    $colLetter = Coordinate::stringFromColumnIndex($colIdx);
                    $sheet->getColumnDimension($colLetter)->setWidth($width);
                }
            },
        ];
    }

    /**
     * @param mixed[] $row
     * @return mixed[]
     */
    private static function padRow(array $row, int $width): array
    {
        return array_pad(array_slice($row, 0, $width), $width, '');
    }
}
