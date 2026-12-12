<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class RestoreAse0k72aAdjustment extends Command
{
    // W68_RESTORE_ASE0K72A_ADJUSTMENT_20261212
    // W68_RESTORE_ASE0K72A_ADJUSTMENT_V2_ANCHOR86_20261212

    private const PRODUCT_ID = 2394; // ASE-0K72A / 0K72A-32-240

    private const ADJUSTMENT_ID = 2290626;

    private const TRANSACTION_NUMBER = 'ADJ-ASE-0K72A / 0K72A-32-240-20260909162443';

    private const QUANTITY_OUT = 78;

    // Balance before the adjustment per the Dec 8 backup (86). On production the
    // previous row's stored balance_stock is 66 because the +20 opening offset
    // present in the Dec 8 backup was lost — anchoring at 86 gives the
    // user-confirmed physical stock: adjustment OUT 78 leaves 8 pcs.
    private const ANCHOR_BALANCE_BEFORE_ADJUSTMENT = 86;

    protected $signature = 'ledger:restore-ase0k72a-adjustment
        {--apply : Actually insert/recalculate (default is dry-run)}';

    protected $description = 'Restore the deleted ASE-0K72A inventory adjustment (OUT 78) in the ledger and recalculate balance_stock for that item only from the adjustment onward.';

    public function handle(): int
    {
        $connection = DB::connection('ledger');

        $adjustment = $connection->table('product_ledgers')
            ->where('transaction_number', self::TRANSACTION_NUMBER)
            ->first();

        $idOwner = $connection->table('product_ledgers')
            ->where('id', self::ADJUSTMENT_ID)
            ->first();

        if ($idOwner && $idOwner->transaction_number !== self::TRANSACTION_NUMBER) {
            $this->error('Ledger id '.self::ADJUSTMENT_ID.' is already used by transaction "'.$idOwner->transaction_number.'". Aborted — do not force this restore.');
            $this->line('Ask for a revised command that inserts without the explicit id.');

            return self::FAILURE;
        }

        $previous = $connection->table('product_ledgers')
            ->where('product_id', self::PRODUCT_ID)
            ->where('id', '<', self::ADJUSTMENT_ID)
            ->orderByDesc('id')
            ->first();

        if (! $previous) {
            $this->error('No ledger row found before the adjustment for product_id '.self::PRODUCT_ID.'. Aborted.');

            return self::FAILURE;
        }

        $startingBalance = self::ANCHOR_BALANCE_BEFORE_ADJUSTMENT;
        $storedPreviousBalance = (int) $previous->balance_stock;

        $this->info('Restore deleted ASE-0K72A adjustment (product_id '.self::PRODUCT_ID.' only)');
        $this->line('Adjustment id: '.self::ADJUSTMENT_ID);
        $this->line('Transaction: '.self::TRANSACTION_NUMBER);
        $this->line('Row before adjustment: id '.$previous->id.', date '.$previous->date.', stored balance_stock '.$storedPreviousBalance);
        if ($storedPreviousBalance !== $startingBalance) {
            $this->warn('Stored previous balance differs from the anchored '.$startingBalance.' (Dec 8 backup). Recalculation will anchor at '.$startingBalance.' so the adjustment OUT '.self::QUANTITY_OUT.' leaves '.($startingBalance - self::QUANTITY_OUT).' pcs.');
        }
        if ($adjustment && (int) $adjustment->quantity_out !== self::QUANTITY_OUT) {
            $this->warn('Existing adjustment quantity_out is '.$adjustment->quantity_out.'; --apply will normalize it to '.self::QUANTITY_OUT.'.');
        }
        $this->line($adjustment
            ? 'Adjustment already exists (id '.$adjustment->id.', quantity_out '.$adjustment->quantity_out.', balance_stock '.$adjustment->balance_stock.'). Insert will be skipped.'
            : 'Adjustment is missing. It will be inserted with quantity_out '.self::QUANTITY_OUT.'.');
        $this->line('Only balance_stock of product_id '.self::PRODUCT_ID.' rows with id >= '.self::ADJUSTMENT_ID.' will be recalculated. No other product/table is touched.');

        $previewRows = $connection->table('product_ledgers')
            ->where('product_id', self::PRODUCT_ID)
            ->where('id', '>=', self::ADJUSTMENT_ID)
            ->orderBy('id')
            ->get(['id', 'date', 'transaction_number', 'entity_name', 'quantity_in', 'quantity_out', 'junk', 'balance_stock']);

        if (! $adjustment) {
            $previewRows->prepend((object) [
                'id' => self::ADJUSTMENT_ID,
                'date' => '2026-09-09',
                'transaction_number' => self::TRANSACTION_NUMBER,
                'entity_name' => 'JHEM',
                'quantity_in' => 0,
                'quantity_out' => self::QUANTITY_OUT,
                'junk' => 0,
                'balance_stock' => null,
            ]);
        }

        $balance = $startingBalance;
        $this->line('Preview (balance_stock after recalculation):');
        foreach ($previewRows as $row) {
            $effectiveOut = ((int) $row->id === self::ADJUSTMENT_ID) ? self::QUANTITY_OUT : (int) $row->quantity_out;
            $balance += (int) $row->quantity_in - $effectiveOut - (int) $row->junk;
            $this->line("  {$row->id} | {$row->date} | {$row->transaction_number} | in={$row->quantity_in} out={$effectiveOut} junk={$row->junk} | balance_stock={$balance}");
        }

        if (! $this->option('apply')) {
            $this->warn('DRY RUN only. Nothing was changed. Re-run with --apply to restore the adjustment.');

            return self::SUCCESS;
        }

        try {
            $connection->transaction(function () use ($connection, $adjustment, $startingBalance) {
                if ($adjustment && (int) $adjustment->quantity_out !== self::QUANTITY_OUT) {
                    $connection->table('product_ledgers')
                        ->where('id', self::ADJUSTMENT_ID)
                        ->update(['quantity_out' => self::QUANTITY_OUT]);
                }

                if (! $adjustment) {
                    $connection->table('product_ledgers')->insert([
                        'id' => self::ADJUSTMENT_ID,
                        'product_id' => self::PRODUCT_ID,
                        'supplier_id' => null,
                        'customer_id' => null,
                        'source_type' => null,
                        'source_id' => null,
                        'source_item_id' => null,
                        'processed_actual_qty' => 0,
                        'transaction_type' => 'OUT',
                        'date' => '2026-09-09',
                        'transaction_number' => self::TRANSACTION_NUMBER,
                        'reference_number' => 'INVENTORY-ADJUSTMENT',
                        'entity_name' => 'JHEM',
                        'quantity_in' => 0,
                        'quantity_out' => self::QUANTITY_OUT,
                        'junk' => 0,
                        'balance_stock' => $startingBalance - self::QUANTITY_OUT,
                        'oum' => 'PC',
                        'price' => 620,
                        'cost' => 0,
                        'remarks' => 'Inventory adjustment via admin panel',
                        'idempotency_key' => null,
                        'created_at' => '2026-09-09 16:24:43',
                        'updated_at' => '2026-09-09 16:24:43',
                    ]);
                }

                $rows = $connection->table('product_ledgers')
                    ->where('product_id', self::PRODUCT_ID)
                    ->where('id', '>=', self::ADJUSTMENT_ID)
                    ->orderBy('id')
                    ->get(['id', 'quantity_in', 'quantity_out', 'junk']);

                $running = $startingBalance;
                foreach ($rows as $row) {
                    $running += (int) $row->quantity_in - (int) $row->quantity_out - (int) $row->junk;
                    $connection->table('product_ledgers')
                        ->where('id', $row->id)
                        ->update(['balance_stock' => $running]);
                }
            });
        } catch (Throwable $e) {
            $this->error('Restore failed and was rolled back: '.$e->getMessage());

            return self::FAILURE;
        }

        $lastRows = $connection->table('product_ledgers')
            ->where('product_id', self::PRODUCT_ID)
            ->orderByDesc('id')
            ->limit(3)
            ->get(['id', 'date', 'transaction_number', 'entity_name', 'quantity_in', 'quantity_out', 'junk', 'balance_stock']);

        $this->info('Done. Latest rows for ASE-0K72A (product_id '.self::PRODUCT_ID.'):');
        foreach ($lastRows->reverse() as $row) {
            $this->line("  {$row->id} | {$row->date} | {$row->transaction_number} | in={$row->quantity_in} out={$row->quantity_out} junk={$row->junk} | balance_stock={$row->balance_stock}");
        }
        $this->line('Expected with starting balance '.$startingBalance.': adjustment balance_stock='.($startingBalance - self::QUANTITY_OUT).', latest balance is the last row above.');

        Log::info('W68 ASE-0K72A deleted adjustment restored', [
            'product_id' => self::PRODUCT_ID,
            'adjustment_id' => self::ADJUSTMENT_ID,
            'transaction_number' => self::TRANSACTION_NUMBER,
            'quantity_out' => self::QUANTITY_OUT,
            'starting_balance' => $startingBalance,
            'inserted' => ! $adjustment,
        ]);

        return self::SUCCESS;
    }
}
