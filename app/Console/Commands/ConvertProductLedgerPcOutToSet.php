<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ConvertProductLedgerPcOutToSet extends Command
{
    protected $signature = 'w68:ledger:pc-out-to-set
        {--product-id= : Product ID to update}
        {--product-code= : Exact product code to resolve}
        {--from=2023-01-01 : Start date (inclusive)}
        {--to=2025-12-31 : End date (inclusive)}
        {--skip-odd : Skip odd quantities instead of aborting; skipped rows remain PC/PCS}
        {--apply : Apply the update (default is dry-run)}';

    protected $description = 'Convert PC/PCS OUT ledger rows to SET using 2 PC = 1 SET without changing stock balances.';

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
            $this->info("No PC/PCS OUT ledger rows found for product {$product->product_code} ({$productId}) from {$from} to {$to}.");
            $this->line('Nothing to update. 2026+ rows are outside this command range.');

            return self::SUCCESS;
        }

        $oddRows = $allRows->filter(fn ($row) => ((int) $row->quantity_out % 2) !== 0)->values();
        $skipOdd = (bool) $this->option('skip-odd');

        if ($oddRows->isNotEmpty() && ! $skipOdd) {
            $this->error('Aborted: some OUT quantities are odd and cannot be converted with 2 PC = 1 SET.');
            $this->line('Use --skip-odd to convert only the even rows and leave the odd rows as PC/PCS.');
            $this->table(
                ['ID', 'Date', 'OUM', 'Quantity Out', 'Balance Stock'],
                $oddRows->map(fn ($row) => [
                    $row->id,
                    $row->date,
                    $row->oum,
                    $row->quantity_out,
                    $row->balance_stock,
                ])->all()
            );

            return self::FAILURE;
        }

        $rows = $skipOdd
            ? $allRows->filter(fn ($row) => ((int) $row->quantity_out % 2) === 0)->values()
            : $allRows;

        if ($rows->isEmpty()) {
            $this->warn("No even-quantity PC/PCS OUT rows to convert for {$product->product_code} ({$productId}).");
            $this->line("All {$oddRows->count()} matching row(s) have odd quantities and were skipped.");

            return self::SUCCESS;
        }

        if ($oddRows->isNotEmpty()) {
            $this->warn("Skipping {$oddRows->count()} odd-quantity row(s). They will remain PC/PCS.");
            $this->table(
                ['ID', 'Date', 'OUM', 'Quantity Out (skipped)', 'Balance Stock'],
                $oddRows->map(fn ($row) => [
                    $row->id,
                    $row->date,
                    $row->oum,
                    $row->quantity_out,
                    $row->balance_stock,
                ])->all()
            );
        }

        $totalPcOut = (int) $rows->sum('quantity_out');
        $totalSetOut = $totalPcOut / 2;

        $latestBefore = DB::connection('ledger')
            ->table('product_ledgers')
            ->where('product_id', $productId)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->first();

        $this->info("Product: {$product->product_code} | {$product->description}");
        $this->line("Current master unit: {$product->unit}");
        $this->line("Date range: {$from} to {$to}");
        $this->line("Matching PC/PCS OUT rows: {$rows->count()}");
        $this->line("Total OUT quantity: {$totalPcOut} PC/PCS -> {$totalSetOut} SET");
        $this->line('Balance stock, quantity_in, junk, and 2026+ rows will NOT be changed.');

        $this->table(
            ['ID', 'Date', 'OUM', 'Qty Out', 'New Qty Out', 'Balance (unchanged)'],
            $rows->map(fn ($row) => [
                $row->id,
                $row->date,
                $row->oum,
                $row->quantity_out,
                (int) $row->quantity_out / 2,
                $row->balance_stock,
            ])->all()
        );

        if (! $this->option('apply')) {
            $this->warn('DRY RUN only. Re-run with --apply to update these rows.');

            return self::SUCCESS;
        }

        $backupTable = 'product_ledgers_pc_out_backup_'.$productId.'_'.now()->format('Ymd_His');
        $ids = $rows->pluck('id')->map(fn ($id) => (int) $id)->all();
        $idList = implode(',', $ids);

        DB::connection('ledger')->statement(
            "CREATE TABLE `{$backupTable}` AS
             SELECT * FROM `product_ledgers`
             WHERE `id` IN ({$idList})"
        );

        $affected = DB::connection('ledger')->transaction(function () use ($ids) {
            return DB::connection('ledger')
                ->table('product_ledgers')
                ->whereIn('id', $ids)
                ->update([
                    'oum' => 'SET',
                    'quantity_out' => DB::raw('quantity_out / 2'),
                ]);
        });

        $remaining = $this->matchingQuery($productId, $from, $to)->count();
        $remainingSkipped = $skipOdd ? $oddRows->count() : 0;

        $latestAfter = DB::connection('ledger')
            ->table('product_ledgers')
            ->where('product_id', $productId)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->first();

        $this->info("Updated {$affected} ledger row(s).");
        $this->line("Backup table: {$backupTable}");
        $this->line("Remaining PC/PCS OUT rows in range: {$remaining}".($remainingSkipped > 0 ? " (includes {$remainingSkipped} skipped odd row(s))" : ''));
        $this->line('Latest balance before: '.($latestBefore->balance_stock ?? 'n/a'));
        $this->line('Latest balance after: '.($latestAfter->balance_stock ?? 'n/a'));

        Log::info('W68 product ledger PC/PCS OUT converted to SET', [
            'product_id' => $productId,
            'product_code' => $product->product_code,
            'from' => $from,
            'to' => $to,
            'rows_updated' => $affected,
            'rows_skipped_odd' => $remainingSkipped,
            'pc_out_total' => $totalPcOut,
            'set_out_total' => $totalSetOut,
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
            ->where('transaction_type', 'OUT')
            ->where('quantity_out', '>', 0)
            ->whereRaw("UPPER(TRIM(oum)) IN ('PC', 'PCS')")
            ->where('date', '>=', $from)
            ->where('date', '<=', $to);
    }

    private function isValidDate(string $value): bool
    {
        $date = \DateTime::createFromFormat('Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }
}
