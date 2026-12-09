<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ConvertPcToSetRoundUp extends Command
{
    protected $signature = 'w68:ledger:pc-to-set-round-up
        {--codes= : Comma-separated exact product codes}
        {--from=2023-01-01 : Start date (inclusive)}
        {--to=2025-12-31 : End date (inclusive)}
        {--pc-per-set=4 : Number of PC/PCS per SET}
        {--apply : Apply the update (default is dry-run)}';

    protected $description = 'Convert remaining PC/PCS OUT and SALRTN IN ledger rows to SET using ceiling division, without changing stock balances.';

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
            $this->error('--pc-per-set must be a positive integer (for example 4).');

            return self::FAILURE;
        }

        $codes = array_values(array_unique(array_filter(
            array_map('trim', explode(',', (string) $this->option('codes'))),
            fn (string $code) => $code !== ''
        )));

        if ($codes === []) {
            $this->error('Provide --codes as a comma-separated list of exact product codes.');
            $this->line('Example: --codes="INCOS-0010,INCOS-8034"');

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
        $productIds = $products->pluck('id')->map(fn ($id) => (int) $id)->all();

        $rows = $this->matchingQuery($productIds, $from, $to)
            ->orderBy('product_id')
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty()) {
            $this->info("No remaining PC/PCS OUT or SALRTN IN rows were found for the selected products from {$from} to {$to}.");
            $this->line('Nothing to update. 2026+ rows are outside this command range.');

            return self::SUCCESS;
        }

        $plan = [];
        $outIds = [];
        $inIds = [];
        $totalPc = 0;
        $totalSet = 0;

        foreach ($rows as $row) {
            $isOut = $row->transaction_type === 'OUT';
            $oldQuantity = (int) ($isOut ? $row->quantity_out : $row->quantity_in);
            $newQuantity = (int) ceil($oldQuantity / $pcPerSet);

            $totalPc += $oldQuantity;
            $totalSet += $newQuantity;

            if ($isOut) {
                $outIds[] = (int) $row->id;
            } else {
                $inIds[] = (int) $row->id;
            }

            $plan[] = [
                'product_id' => (int) $row->product_id,
                'product_code' => (string) ($productById[$row->product_id]->product_code ?? ''),
                'direction' => $isOut ? 'OUT' : 'IN (SALRTN)',
                'ledger_id' => (int) $row->id,
                'date' => (string) $row->date,
                'oum' => (string) $row->oum,
                'quantity' => $oldQuantity,
                'new_quantity' => $newQuantity,
                'balance_stock' => (int) $row->balance_stock,
            ];
        }

        $this->info('PC-to-SET round-up conversion');
        $this->line("Scope: {$from} to {$to} | ratio: {$pcPerSet} PC = 1 SET | products found: ".count($products).' | missing: '.count($missingCodes));
        $this->line("Rows to convert: {$rows->count()} | total PC/PCS: {$totalPc} -> SET: {$totalSet}");
        $this->line('Quantity rule: CEIL(PC/PCS quantity / '.$pcPerSet.')');
        $this->line('Balance stock, junk, the opposite quantity column, and 2026+ rows will NOT be changed.');
        $this->newLine();

        $this->table(
            ['Product ID', 'Product Code', 'Dir', 'Ledger ID', 'Date', 'OUM', 'Qty', 'New Qty', 'Balance'],
            array_map(fn (array $row) => [
                $row['product_id'],
                $row['product_code'],
                $row['direction'],
                $row['ledger_id'],
                $row['date'],
                $row['oum'],
                $row['quantity'],
                $row['new_quantity'],
                $row['balance_stock'],
            ], $plan)
        );

        if (! $this->option('apply')) {
            $this->warn('DRY RUN only. Re-run with --apply to update these rows.');

            return self::SUCCESS;
        }

        $backupTable = 'pl_pc_to_set_roundup_'.now()->format('Ymd_His').'_'.Str::lower(Str::random(8));
        $ids = $rows->pluck('id')->map(fn ($id) => (int) $id)->all();
        $idList = implode(',', $ids);

        DB::connection('ledger')->statement(
            "CREATE TABLE `{$backupTable}` AS
             SELECT * FROM `product_ledgers`
             WHERE `id` IN ({$idList})"
        );

        $latestBefore = $this->latestBalances($productIds);

        $affected = DB::connection('ledger')->transaction(function () use ($outIds, $inIds, $pcPerSet) {
            $affected = 0;

            if ($outIds !== []) {
                $affected += DB::connection('ledger')
                    ->table('product_ledgers')
                    ->whereIn('id', $outIds)
                    ->update([
                        'oum' => 'SET',
                        'quantity_out' => DB::raw('CEIL(quantity_out / '.(int) $pcPerSet.')'),
                    ]);
            }

            if ($inIds !== []) {
                $affected += DB::connection('ledger')
                    ->table('product_ledgers')
                    ->whereIn('id', $inIds)
                    ->update([
                        'oum' => 'SET',
                        'quantity_in' => DB::raw('CEIL(quantity_in / '.(int) $pcPerSet.')'),
                    ]);
            }

            return $affected;
        });

        $latestAfter = $this->latestBalances($productIds);
        $balancesUnchanged = $latestBefore === $latestAfter;
        $remaining = $this->matchingQuery($productIds, $from, $to)->count();

        $this->info("Updated {$affected} ledger row(s).");
        $this->line("Backup table: {$backupTable}");
        $this->line("Remaining PC/PCS OUT/SALRTN IN rows in range: {$remaining}");
        $this->line('Latest balances unchanged: '.($balancesUnchanged ? 'YES' : 'NO'));

        if (! $balancesUnchanged) {
            $this->warn('One or more latest balances changed. Review immediately.');
            $this->table(
                ['Product ID', 'Before', 'After'],
                collect($latestBefore)->map(fn ($before, $productId) => [
                    $productId,
                    $before,
                    $latestAfter[$productId] ?? null,
                ])->values()->all()
            );
        }

        Log::info('W68 PC/PCS OUT and SALRTN IN converted to SET using ceiling division', [
            'product_ids' => $productIds,
            'from' => $from,
            'to' => $to,
            'pc_per_set' => $pcPerSet,
            'rows_updated' => $affected,
            'pc_total' => $totalPc,
            'set_total' => $totalSet,
            'backup_table' => $backupTable,
            'balances_unchanged' => $balancesUnchanged,
        ]);

        return self::SUCCESS;
    }

    private function matchingQuery(array $productIds, string $from, string $to)
    {
        return DB::connection('ledger')
            ->table('product_ledgers')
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
            });
    }

    private function latestBalances(array $productIds): array
    {
        $balances = [];

        foreach ($productIds as $productId) {
            $row = DB::connection('ledger')
                ->table('product_ledgers')
                ->where('product_id', $productId)
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->first();

            $balances[(int) $productId] = $row ? (int) $row->balance_stock : null;
        }

        ksort($balances);

        return $balances;
    }

    private function isValidDate(string $value): bool
    {
        $date = \DateTimeImmutable::createFromFormat('Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }
}
