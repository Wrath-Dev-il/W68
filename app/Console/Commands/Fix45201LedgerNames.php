<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class Fix45201LedgerNames extends Command
{
    // W68_FIX_45201_LEDGER_NAMES_20261212

    private const PRODUCT_ID = 36930; // 45201-68H02-RH ( 10MM X 10MM Bushing )

    protected $signature = 'ledger:fix-45201-ledger-names
        {--apply : Actually update the ledger rows (default is dry-run)}';

    protected $description = 'Fill in missing entity_name (and customer_id/supplier_id) on 4 product_ledgers rows for product 45201-68H02-RH only. Quantities and balances are NOT changed.';

    /**
     * Ledger id => [entity_name, extra columns to set].
     */
    private const FIXES = [
        812385 => ['entity_name' => '1HYREAL AUTO PARTS CO.,', 'supplier_id' => 320],
        1229927 => ['entity_name' => 'RED SEA AUTO SUPPLY', 'customer_id' => 51],
        1232386 => ['entity_name' => 'PHIL. ALL TRAC MOTORS CORP.', 'customer_id' => 21],
        1497149 => ['entity_name' => '1HYREAL AUTO PARTS CO.,', 'supplier_id' => 320, 'cost' => 300.00],
    ];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $connection = DB::connection('ledger');

        $ids = array_keys(self::FIXES);

        $rows = $connection->table('product_ledgers')
            ->where('product_id', self::PRODUCT_ID)
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        $this->line('');
        $this->line($apply ? 'APPLY mode — rows WILL be updated.' : 'DRY RUN — no changes will be saved. Add --apply to save.');
        $this->line(str_repeat('-', 90));

        $pending = 0;
        $skipped = 0;

        foreach (self::FIXES as $id => $fix) {
            $row = $rows->get($id);

            if (! $row) {
                $this->error("Ledger id {$id}: NOT FOUND for product_id ".self::PRODUCT_ID.' — skipped.');
                $skipped++;
                continue;
            }

            $alreadySet = $row->entity_name === $fix['entity_name']
                && (! isset($fix['customer_id']) || (int) $row->customer_id === $fix['customer_id'])
                && (! isset($fix['supplier_id']) || (int) $row->supplier_id === $fix['supplier_id'])
                && (! isset($fix['cost']) || (float) $row->cost === (float) $fix['cost']);

            $this->line("#{$id} {$row->transaction_type} {$row->date} txn={$row->transaction_number} ref={$row->reference_number}");
            $this->line("   now : entity_name=".($row->entity_name ?? 'NULL')." supplier_id=".($row->supplier_id ?? 'NULL')." customer_id=".($row->customer_id ?? 'NULL')." cost={$row->cost} balance_stock={$row->balance_stock}");

            if ($alreadySet) {
                $this->line('   -> already fixed, skipped.');
                $skipped++;
                continue;
            }

            $pending++;
            $this->info('   -> '.($apply ? 'WILL SET' : 'WOULD SET').": entity_name='{$fix['entity_name']}'"
                .(isset($fix['supplier_id']) ? " supplier_id={$fix['supplier_id']}" : '')
                .(isset($fix['customer_id']) ? " customer_id={$fix['customer_id']}" : '')
                .(isset($fix['cost']) ? ' cost='.number_format((float) $fix['cost'], 2) : ''));

            if ($apply) {
                try {
                    $connection->table('product_ledgers')
                        ->where('product_id', self::PRODUCT_ID)
                        ->where('id', $id)
                        ->update($fix);
                } catch (Throwable $e) {
                    $this->error('   FAILED: '.$e->getMessage());
                    Log::error('W68_FIX_45201_LEDGER_NAMES_20261212 failed', ['id' => $id, 'error' => $e->getMessage()]);
                    return self::FAILURE;
                }
            }
        }

        $this->line(str_repeat('-', 90));
        $this->line("Pending: {$pending} | Skipped/already fixed: {$skipped}");

        if ($apply && $pending > 0) {
            $this->line('');
            $this->line('After update:');
            $after = $connection->table('product_ledgers')
                ->where('product_id', self::PRODUCT_ID)
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->get();
            foreach ($after as $row) {
                $this->line("#{$row->id} entity_name={$row->entity_name} supplier_id=".($row->supplier_id ?? 'NULL')." customer_id=".($row->customer_id ?? 'NULL')." balance_stock={$row->balance_stock}");
            }
        }

        if (! $apply && $pending > 0) {
            $this->line('');
            $this->line('Run again with --apply to save these changes.');
        }

        Log::info('W68_FIX_45201_LEDGER_NAMES_20261212', ['apply' => $apply, 'pending' => $pending, 'skipped' => $skipped]);

        return self::SUCCESS;
    }
}
