<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ConvertSelectedLedgerPcToSet extends Command
{
    protected $signature = 'w68:ledger:pc-to-set-selected
        {--ledger-ids= : Comma-separated product_ledgers.id values}
        {--from=2023-01-01 : Start date (inclusive)}
        {--to=2025-12-31 : End date (inclusive)}
        {--apply : Apply the update (default is dry-run)}';

    protected $description = 'Convert selected 2023-2025 PC/PCS ledger rows to SET at 1 PC = 1 SET without changing quantities or stock';

    public function handle(): int
    {
        $ids = collect(explode(',', (string) $this->option('ledger-ids')))
            ->map(fn ($id) => trim($id))
            ->filter(fn ($id) => $id !== '')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            $this->error('Provide --ledger-ids with comma-separated product_ledgers.id values.');

            return self::FAILURE;
        }

        $from = (string) $this->option('from');
        $to = (string) $this->option('to');

        $rows = DB::connection('ledger')
            ->table('product_ledgers')
            ->whereIn('id', $ids->all())
            ->orderBy('id')
            ->get([
                'id',
                'product_id',
                'date',
                'transaction_type',
                'oum',
                'quantity_in',
                'quantity_out',
                'balance_stock',
                'junk',
                'transaction_number',
                'reference_number',
                'remarks',
            ]);

        $products = DB::connection('masterlist')
            ->table('products')
            ->whereIn('id', $rows->pluck('product_id')->unique()->values()->all())
            ->get(['id', 'product_code', 'description'])
            ->keyBy('id');

        foreach ($rows as $row) {
            $product = $products->get($row->product_id);
            $row->product_code = $product->product_code ?? null;
            $row->description = $product->description ?? null;
        }

        if ($rows->count() !== $ids->count()) {
            $found = $rows->pluck('id')->map(fn ($id) => (int) $id)->all();
            $missing = $ids->diff($found)->values()->all();

            $this->error('Aborted: some ledger IDs were not found.');
            $this->line('Missing IDs: '.implode(', ', $missing));

            return self::FAILURE;
        }

        $alreadySet = $rows->filter(fn ($row) => strtoupper(trim((string) $row->oum)) === 'SET');

        if ($alreadySet->count() === $rows->count()) {
            $this->info('All selected rows are already OUM SET. Nothing to do.');

            return self::SUCCESS;
        }

        if ($alreadySet->isNotEmpty()) {
            $this->error('Aborted: some selected rows are already SET while others are still PC/PCS.');
            $this->table(
                ['ID', 'Product Code', 'Dir', 'Date', 'OUM', 'Qty In', 'Qty Out'],
                $alreadySet->map(fn ($row) => [
                    $row->id,
                    $row->product_code,
                    $row->transaction_type,
                    $row->date,
                    $row->oum,
                    $row->quantity_in,
                    $row->quantity_out,
                ])->all()
            );

            return self::FAILURE;
        }

        $ineligible = $rows->filter(function ($row) use ($from, $to) {
            $date = substr((string) $row->date, 0, 10);
            $oum = strtoupper(trim((string) $row->oum));

            if ($date < $from || $date > $to) {
                return true;
            }

            if (! in_array($oum, ['PC', 'PCS'], true)) {
                return true;
            }

            if ($row->transaction_type === 'OUT') {
                return (int) $row->quantity_out !== 1;
            }

            if ($row->transaction_type === 'IN') {
                return (int) $row->quantity_in !== 1
                    || ! str_contains(strtoupper((string) $row->remarks), 'SALRTN');
            }

            return true;
        });

        if ($ineligible->isNotEmpty()) {
            $this->error('Aborted: some selected rows are not eligible for this 1 PC = 1 SET conversion.');
            $this->line('Eligibility: date within range, OUM PC/PCS, OUT quantity_out=1, or IN quantity_in=1 with SALRTN remarks.');
            $this->table(
                ['ID', 'Product Code', 'Dir', 'Date', 'OUM', 'Qty In', 'Qty Out', 'Remarks'],
                $ineligible->map(fn ($row) => [
                    $row->id,
                    $row->product_code,
                    $row->transaction_type,
                    $row->date,
                    $row->oum,
                    $row->quantity_in,
                    $row->quantity_out,
                    $row->remarks,
                ])->all()
            );

            return self::FAILURE;
        }

        $this->info('Selected rows: '.$rows->count()." | range {$from} to {$to} | ratio 1 PC = 1 SET (quantity unchanged)");
        $this->table(
            ['ID', 'Product ID', 'Product Code', 'Dir', 'Date', 'OUM', 'Qty', 'Balance', 'Trans No'],
            $rows->map(fn ($row) => [
                $row->id,
                $row->product_id,
                $row->product_code,
                $row->transaction_type,
                $row->date,
                $row->oum,
                $row->transaction_type === 'IN' ? $row->quantity_in : $row->quantity_out,
                $row->balance_stock,
                $row->transaction_number,
            ])->all()
        );

        if (! $this->option('apply')) {
            $this->warn('DRY RUN: no changes written. Re-run with --apply to update OUM only.');

            return self::SUCCESS;
        }

        $idList = $ids->implode(',');
        $backupTable = 'product_ledgers_pc_to_set_1to1_backup_'.now()->format('Ymd_His').'_'.substr(md5($idList), 0, 8);

        DB::connection('ledger')->statement(
            "CREATE TABLE `{$backupTable}` AS
             SELECT * FROM `product_ledgers`
             WHERE `id` IN ({$idList})"
        );

        $affected = DB::connection('ledger')->transaction(function () use ($ids) {
            return DB::connection('ledger')
                ->table('product_ledgers')
                ->whereIn('id', $ids->all())
                ->update(['oum' => 'SET']);
        });

        $this->info("Updated {$affected} ledger row(s) to OUM SET. Quantity in/out and balance_stock were not changed.");
        $this->line("Backup table: {$backupTable}");

        Log::info('W68 selected PC/PCS ledger rows converted 1 PC = 1 SET', [
            'ledger_ids' => $ids->all(),
            'from' => $from,
            'to' => $to,
            'rows_updated' => $affected,
            'backup_table' => $backupTable,
        ]);

        return self::SUCCESS;
    }
}
