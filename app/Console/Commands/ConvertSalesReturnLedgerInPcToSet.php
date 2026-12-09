<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ConvertSalesReturnLedgerInPcToSet extends Command
{
    protected $signature = 'w68:ledger:salrtn-in-to-set
        {--product-id= : Product ID to update}
        {--product-code= : Exact product code to resolve}
        {--from=2023-01-01 : Start date (inclusive)}
        {--to=2025-12-31 : End date (inclusive)}
        {--pc-per-set=2 : Number of PC/PCS per SET (for example 2 or 4)}
        {--skip-odd : Skip rows not divisible by --pc-per-set; skipped rows remain PC/PCS}
        {--skip-non-divisible : Alias for --skip-odd}
        {--apply : Apply the update (default is dry-run)}';

    protected $description = 'Convert PC/PCS SALRTN (sales return) IN ledger rows to SET using a configurable PC-per-SET ratio without changing stock balances.';

    public function handle(): int
    {
        $productId = $this->resolveProductId();

        if ($productId === null) {
            return self::FAILURE;
        }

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

        $product = DB::connection('masterlist')
            ->table('products')
            ->select('id', 'product_code', 'description', 'unit')
            ->where('id', $productId)
            ->first();

        if (! $product) {
            $this->error("Product ID {$productId} was not found in masterlist.products.");

            return self::FAILURE;
        }

        $allRows = $this->matchingQuery($productId, $from, $to)
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        if ($allRows->isEmpty()) {
            $this->info("No SALRTN PC/PCS IN ledger rows found for product {$product->product_code} ({$productId}) from {$from} to {$to}.");
            $this->line('Nothing to update. 2026+ rows are outside this command range.');

            return self::SUCCESS;
        }

        $nonDivisibleRows = $allRows->filter(fn ($row) => ((int) $row->quantity_in % $pcPerSet) !== 0)->values();
        $skipNonDivisible = (bool) ($this->option('skip-odd') || $this->option('skip-non-divisible'));

        if ($nonDivisibleRows->isNotEmpty() && ! $skipNonDivisible) {
            $this->error("Aborted: some SALRTN IN quantities are not divisible by {$pcPerSet} and cannot be converted with {$pcPerSet} PC = 1 SET.");
            $this->line('Use --skip-odd (or --skip-non-divisible) to convert only divisible rows and leave the rest as PC/PCS.');
            $this->table(
                ['ID', 'Date', 'OUM', 'Quantity In', 'Balance Stock'],
                $nonDivisibleRows->map(fn ($row) => [
                    $row->id,
                    $row->date,
                    $row->oum,
                    $row->quantity_in,
                    $row->balance_stock,
                ])->all()
            );

            return self::FAILURE;
        }

        $rows = $skipNonDivisible
            ? $allRows->filter(fn ($row) => ((int) $row->quantity_in % $pcPerSet) === 0)->values()
            : $allRows;

        if ($rows->isEmpty()) {
            $this->warn("No divisible SALRTN PC/PCS IN rows to convert for {$product->product_code} ({$productId}).");
            $this->line("All {$nonDivisibleRows->count()} matching row(s) are not divisible by {$pcPerSet} and were skipped.");

            return self::SUCCESS;
        }

        if ($nonDivisibleRows->isNotEmpty()) {
            $this->warn("Skipping {$nonDivisibleRows->count()} row(s) whose quantity is not divisible by {$pcPerSet}. They will remain PC/PCS.");
            $this->table(
                ['ID', 'Date', 'OUM', 'Quantity In (skipped)', 'Balance Stock'],
                $nonDivisibleRows->map(fn ($row) => [
                    $row->id,
                    $row->date,
                    $row->oum,
                    $row->quantity_in,
                    $row->balance_stock,
                ])->all()
            );
        }

        $totalPcIn = (int) $rows->sum('quantity_in');
        $totalSetIn = $totalPcIn / $pcPerSet;

        $latestBefore = DB::connection('ledger')
            ->table('product_ledgers')
            ->where('product_id', $productId)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->first();

        $this->info("Product: {$product->product_code} | {$product->description}");
        $this->line("Current master unit: {$product->unit}");
        $this->line("Date range: {$from} to {$to}");
        $this->line("Conversion ratio: {$pcPerSet} PC/PCS = 1 SET");
        $this->line("Matching SALRTN PC/PCS IN rows: {$rows->count()}");
        $this->line("Total SALRTN IN quantity: {$totalPcIn} PC/PCS -> {$totalSetIn} SET");
        $this->line('Balance stock, quantity_out, junk, and 2026+ rows will NOT be changed.');

        $this->table(
            ['ID', 'Date', 'OUM', 'Qty In', 'New Qty In', 'Balance (unchanged)'],
            $rows->map(fn ($row) => [
                $row->id,
                $row->date,
                $row->oum,
                $row->quantity_in,
                (int) $row->quantity_in / $pcPerSet,
                $row->balance_stock,
            ])->all()
        );

        if (! $this->option('apply')) {
            $this->warn('DRY RUN only. Re-run with --apply to update these rows.');

            return self::SUCCESS;
        }

        $backupTable = 'product_ledgers_salrtn_in_backup_'.$productId.'_div'.$pcPerSet.'_'.now()->format('Ymd_His');
        $ids = $rows->pluck('id')->map(fn ($id) => (int) $id)->all();
        $idList = implode(',', $ids);

        DB::connection('ledger')->statement(
            "CREATE TABLE `{$backupTable}` AS
             SELECT * FROM `product_ledgers`
             WHERE `id` IN ({$idList})"
        );

        $affected = DB::connection('ledger')->transaction(function () use ($ids, $pcPerSet) {
            return DB::connection('ledger')
                ->table('product_ledgers')
                ->whereIn('id', $ids)
                ->update([
                    'oum' => 'SET',
                    'quantity_in' => DB::raw('quantity_in / '.(int) $pcPerSet),
                ]);
        });

        $remaining = $this->matchingQuery($productId, $from, $to)->count();
        $remainingSkipped = $skipNonDivisible ? $nonDivisibleRows->count() : 0;

        $latestAfter = DB::connection('ledger')
            ->table('product_ledgers')
            ->where('product_id', $productId)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->first();

        $this->info("Updated {$affected} ledger row(s).");
        $this->line("Backup table: {$backupTable}");
        $this->line("Remaining SALRTN PC/PCS IN rows in range: {$remaining}".($remainingSkipped > 0 ? " (includes {$remainingSkipped} skipped non-divisible row(s))" : ''));
        $this->line('Latest balance before: '.($latestBefore->balance_stock ?? 'n/a'));
        $this->line('Latest balance after: '.($latestAfter->balance_stock ?? 'n/a'));

        Log::info('W68 product ledger SALRTN PC/PCS IN converted to SET', [
            'product_id' => $productId,
            'product_code' => $product->product_code,
            'from' => $from,
            'to' => $to,
            'pc_per_set' => $pcPerSet,
            'rows_updated' => $affected,
            'rows_skipped_non_divisible' => $remainingSkipped,
            'salrtn_in_total' => $totalPcIn,
            'set_in_total' => $totalSetIn,
            'backup_table' => $backupTable,
        ]);

        return self::SUCCESS;
    }

    private function resolveProductId(): ?int
    {
        $productId = $this->option('product-id');
        $productCode = $this->option('product-code');

        if ($productId !== null && $productId !== '') {
            if (! ctype_digit((string) $productId)) {
                $this->error('--product-id must be numeric.');

                return null;
            }

            return (int) $productId;
        }

        if ($productCode === null || $productCode === '') {
            $this->error('Provide either --product-id or --product-code.');

            return null;
        }

        $matches = DB::connection('masterlist')
            ->table('products')
            ->select('id', 'product_code', 'description')
            ->where('product_code', $productCode)
            ->get();

        if ($matches->isEmpty()) {
            $this->error("No product found with product_code exactly equal to \"{$productCode}\".");

            return null;
        }

        if ($matches->count() > 1) {
            $this->error('Multiple products matched that product_code. Use --product-id instead.');
            $this->table(
                ['ID', 'Product Code', 'Description'],
                $matches->map(fn ($row) => [$row->id, $row->product_code, $row->description])->all()
            );

            return null;
        }

        return (int) $matches->first()->id;
    }

    private function matchingQuery(int $productId, string $from, string $to)
    {
        return DB::connection('ledger')
            ->table('product_ledgers')
            ->where('product_id', $productId)
            ->where('transaction_type', 'IN')
            ->where('quantity_in', '>', 0)
            ->whereRaw("UPPER(TRIM(oum)) IN ('PC', 'PCS')")
            ->whereRaw("UPPER(COALESCE(remarks, '')) LIKE '%SALRTN%'")
            ->where('date', '>=', $from)
            ->where('date', '<=', $to);
    }

    private function isValidDate(string $value): bool
    {
        $date = \DateTime::createFromFormat('Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }
}
