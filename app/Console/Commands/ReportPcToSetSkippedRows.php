<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReportPcToSetSkippedRows extends Command
{
    protected $signature = 'w68:ledger:pc-to-set-skipped
        {--codes= : Comma-separated exact product codes from the checklist}
        {--from=2023-01-01 : Start date (inclusive)}
        {--to=2025-12-31 : End date (inclusive)}
        {--pc-per-set=2 : PC/PCS per SET used by the conversion}
        {--csv= : Optional CSV path; relative paths are written under storage/app}';

    protected $description = 'Report remaining PC/PCS OUT and SALRTN IN ledger rows in a PC-to-SET conversion scope (read-only).';

    public function handle(): int
    {
        $from = (string) $this->option('from');
        $to = (string) $this->option('to');

        if (! $this->isValidDate($from) || ! $this->isValidDate($to)) {
            $this->error('Invalid date. Use YYYY-MM-DD for --from and --to.');

            return self::FAILURE;
        }

        if ($from > $to) {
            $this->error('--from must be on or before --to.');

            return self::FAILURE;
        }

        $pcPerSet = (int) $this->option('pc-per-set');

        if ($pcPerSet < 1) {
            $this->error('--pc-per-set must be a positive integer (for example 2 or 4).');

            return self::FAILURE;
        }

        $codes = array_values(array_unique(array_filter(
            array_map('trim', explode(',', (string) $this->option('codes'))),
            fn (string $code) => $code !== ''
        )));

        if ($codes === []) {
            $this->error('Provide --codes as a comma-separated list of exact product codes.');
            $this->line('Example: --codes="4056A219/4056A249,BP4K-28-156"');

            return self::FAILURE;
        }

        $products = DB::connection('masterlist')
            ->table('products')
            ->select('id', 'product_code', 'description')
            ->whereIn('product_code', $codes)
            ->orderBy('product_code')
            ->get();

        if ($products->isEmpty()) {
            $this->error('No products matched the provided product codes.');

            return self::FAILURE;
        }

        $foundCodes = $products->pluck('product_code')->all();
        $missingCodes = array_values(array_diff($codes, $foundCodes));

        if ($missingCodes !== []) {
            $this->warn('Product code(s) not found and skipped: '.implode(' | ', $missingCodes));
        }

        $productById = $products->keyBy('id');
        $productIds = $products->pluck('id')->all();

        $rows = DB::connection('ledger')
            ->table('product_ledgers')
            ->select([
                'id',
                'product_id',
                'date',
                'transaction_type',
                'oum',
                'quantity_in',
                'quantity_out',
                'balance_stock',
                'transaction_number',
                'reference_number',
                'remarks',
            ])
            ->whereIn('product_id', $productIds)
            ->whereBetween('date', [$from, $to])
            ->whereRaw("UPPER(TRIM(oum)) IN ('PC', 'PCS')")
            ->where(function ($query) {
                $query->where(function ($out) {
                    $out->where('transaction_type', 'OUT')
                        ->where('quantity_out', '>', 0);
                })->orWhere(function ($in) {
                    $in->where('transaction_type', 'IN')
                        ->where('quantity_in', '>', 0)
                        ->whereRaw("UPPER(COALESCE(remarks, '')) LIKE '%SALRTN%'");
                });
            })
            ->orderBy('product_id')
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        $report = [];

        foreach ($rows as $row) {
            $isOut = $row->transaction_type === 'OUT';
            $quantity = (int) ($isOut ? $row->quantity_out : $row->quantity_in);
            $remainder = $quantity % $pcPerSet;

            $report[] = [
                'product_id' => (int) $row->product_id,
                'product_code' => (string) ($productById[$row->product_id]->product_code ?? ''),
                'description' => (string) ($productById[$row->product_id]->description ?? ''),
                'direction' => $isOut ? 'OUT' : 'IN (SALRTN)',
                'ledger_id' => (int) $row->id,
                'date' => (string) $row->date,
                'oum' => (string) $row->oum,
                'quantity' => $quantity,
                'remainder' => $remainder,
                'status' => $remainder === 0 ? 'NOT CONVERTED' : 'SKIPPED',
                'transaction_number' => (string) ($row->transaction_number ?? ''),
                'reference_number' => (string) ($row->reference_number ?? ''),
                'remarks' => (string) ($row->remarks ?? ''),
                'balance_stock' => (int) $row->balance_stock,
            ];
        }

        usort($report, function (array $a, array $b): int {
            return [$a['product_code'], $a['direction'], $a['date'], $a['ledger_id']]
                <=> [$b['product_code'], $b['direction'], $b['date'], $b['ledger_id']];
        });

        $this->info('PC-to-SET skipped-row report (read-only)');
        $this->line("Scope: {$from} to {$to} | ratio: {$pcPerSet} PC = 1 SET | products found: ".count($products).' | missing: '.count($missingCodes));

        if ($report === []) {
            $this->info('No remaining PC/PCS OUT or SALRTN IN rows were found in this scope.');

            return self::SUCCESS;
        }

        $this->table(
            ['Product ID', 'Product Code', 'Dir', 'Ledger ID', 'Date', 'OUM', 'Qty', 'Qty % '.$pcPerSet, 'Status', 'Trans No', 'Remarks', 'Balance'],
            array_map(fn (array $row) => [
                $row['product_id'],
                $row['product_code'],
                $row['direction'],
                $row['ledger_id'],
                $row['date'],
                $row['oum'],
                $row['quantity'],
                $row['remainder'],
                $row['status'],
                $row['transaction_number'],
                Str::limit($row['remarks'], 28),
                $row['balance_stock'],
            ], $report)
        );

        $skipped = array_values(array_filter($report, fn (array $row) => $row['status'] === 'SKIPPED'));
        $notConverted = array_values(array_filter($report, fn (array $row) => $row['status'] === 'NOT CONVERTED'));

        $this->newLine();
        $this->line('Total remaining rows: '.count($report));
        $this->line("Skipped because quantity is not divisible by {$pcPerSet}: ".count($skipped).' row(s) / '.array_sum(array_column($skipped, 'quantity')).' PC');
        $this->line("Still PC/PCS but divisible by {$pcPerSet}: ".count($notConverted).' row(s) / '.array_sum(array_column($notConverted, 'quantity')).' PC');

        if ($notConverted !== []) {
            $this->warn('Rows in the second group are divisible, so the conversion may not have been applied to them yet.');
        }

        $csvPath = trim((string) $this->option('csv'));

        if ($csvPath !== '') {
            $path = $this->isAbsolutePath($csvPath) ? $csvPath : storage_path('app/'.$csvPath);
            $directory = dirname($path);

            if (! is_dir($directory)) {
                mkdir($directory, 0755, true);
            }

            $handle = fopen($path, 'w');

            if ($handle === false) {
                $this->error("Unable to write CSV: {$path}");

                return self::FAILURE;
            }

            fputcsv($handle, [
                'product_id',
                'product_code',
                'description',
                'direction',
                'ledger_id',
                'date',
                'oum',
                'quantity',
                'remainder',
                'status',
                'transaction_number',
                'reference_number',
                'remarks',
                'balance_stock',
            ]);

            foreach ($report as $row) {
                fputcsv($handle, $row);
            }

            fclose($handle);
            $this->line("CSV written: {$path}");
        }

        return self::SUCCESS;
    }

    private function isValidDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1;
    }
}
