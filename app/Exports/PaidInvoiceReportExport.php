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
        $colCount = $isPurchase ? 3 : 4;

        $title = $isPurchase ? 'PURCHASE ORDER REPORT' : 'SALES ORDER REPORT';
        $dateLine = trim((string) ($this->report['date_type_label'] ?? 'ANNUAL'));
        $dateVal = trim((string) ($this->report['date_value_label'] ?? ''));
        if ($dateVal !== '') {
            $dateLine .= ' : ' . $dateVal;
        }

        $rows = [];
        $rows[] = self::padRow([$title], $colCount);
        $rows[] = self::padRow([$dateLine], $colCount);
        $rows[] = self::padRow([], $colCount);

        $groups = is_array($this->report['groups'] ?? null) ? $this->report['groups'] : [];

        if ($groups === []) {
            $rows[] = self::padRow(['No paid invoices found for the selected filters.'], $colCount);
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
            $totalInvoices = (int) ($group['total_invoices'] ?? count($group['rows'] ?? []));

            // Customer / Supplier Header Block
            $metaRow1 = count($rows) + 1;
            $this->metaHeaderRows[$metaRow1] = 'entity';
            if ($isPurchase) {
                $rows[] = [$nameLabel, $entityName, 'TOTAL INVOICE: ' . $totalInvoices];
            } else {
                $rows[] = [$nameLabel, $entityName, 'TOTAL INVOICE:', $totalInvoices];
            }

            $metaRow2 = count($rows) + 1;
            $this->metaHeaderRows[$metaRow2] = 'total';
            if ($isPurchase) {
                $rows[] = ['Total Amount', $totalAmount, ''];
            } else {
                $rows[] = ['Total Amount', $totalAmount, '', ''];
            }

            // Table Columns Header
            $tableHeaderRowNum = count($rows) + 1;
            $this->tableHeaderRows[] = $tableHeaderRowNum;
            $rows[] = $isPurchase
                ? ['date', 'invoice', 'AMOUNT']
                : ['date', 'invoice', 'salesman', 'AMOUNT'];

            // Invoice Rows
            foreach ((array) ($group['rows'] ?? []) as $item) {
                $dataRowNum = count($rows) + 1;
                $this->dataRows[] = $dataRowNum;

                if ($isPurchase) {
                    $rows[] = [
                        (string) ($item['date'] ?? '---'),
                        (string) ($item['invoice'] ?? '---'),
                        round((float) ($item['amount'] ?? 0), 2),
                    ];
                } else {
                    $rows[] = [
                        (string) ($item['date'] ?? '---'),
                        (string) ($item['invoice'] ?? '---'),
                        (string) ($item['salesman'] ?? 'Unassigned'),
                        round((float) ($item['amount'] ?? 0), 2),
                    ];
                }
            }
        }

        // Grand Total Row
        $rows[] = self::padRow([], $colCount);
        $this->grandTotalRow = count($rows) + 1;
        $grandAmount = round((float) ($this->report['grand_total_amount'] ?? 0), 2);
        $grandInvoices = (int) ($this->report['grand_total_invoices'] ?? 0);

        if ($isPurchase) {
            $rows[] = ['GRAND TOTAL', 'Total Invoices: ' . $grandInvoices, $grandAmount];
        } else {
            $rows[] = ['GRAND TOTAL', '', 'Total Invoices: ' . $grandInvoices, $grandAmount];
        }

        return $rows;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $isPurchase = ($this->report['report_type'] ?? 'sales_order') === 'purchase_order';
                $lastCol = $isPurchase ? 'C' : 'D';
                $amountCol = $lastCol;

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
                    $sheet->getStyle("{$amountCol}{$rowNum}")->getAlignment()
                        ->setHorizontal(Alignment::HORIZONTAL_RIGHT);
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
                    $sheet->getStyle("{$amountCol}{$rowNum}")->getNumberFormat()
                        ->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED2);
                    $sheet->getStyle("{$amountCol}{$rowNum}")->getAlignment()
                        ->setHorizontal(Alignment::HORIZONTAL_RIGHT);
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
                    $sheet->getStyle("{$amountCol}{$r}")->getNumberFormat()
                        ->setFormatCode(NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED2);
                    $sheet->getStyle("{$amountCol}{$r}")->getAlignment()
                        ->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                    $sheet->getRowDimension($r)->setRowHeight(22);
                }

                // Column widths
                $colWidths = $isPurchase
                    ? [1 => 18, 2 => 36, 3 => 20]
                    : [1 => 18, 2 => 26, 3 => 26, 4 => 20];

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
