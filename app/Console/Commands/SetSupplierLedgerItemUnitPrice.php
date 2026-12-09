<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class SetSupplierLedgerItemUnitPrice extends Command
{
    protected $signature = 'w68:supplier-ledger:set-unit-price
        {--item-id= : supplier_ledger_items.id}
        {--unit-price= : New unit price}
        {--expected-current-price= : Optional guard: abort unless the current unit price matches}
        {--expected-product-code= : Optional guard: abort unless the product code matches}
        {--expected-transaction-code= : Optional guard: abort unless the supplier ledger transaction code matches}
        {--apply : Apply the update (default is dry-run)}';

    protected $description = 'Set the unit_price of one supplier_ledger_items row, with a backup, without changing subtotal or other columns.';

    public function handle(): int
    {
        $itemId = (int) $this->option('item-id');
        $unitPriceOption = $this->option('unit-price');

        if ($itemId < 1) {
            $this->error('Provide a valid --item-id.');

            return self::FAILURE;
        }

        if ($unitPriceOption === null || $unitPriceOption === '' || ! is_numeric($unitPriceOption)) {
            $this->error('Provide a numeric --unit-price.');

            return self::FAILURE;
        }

        $newUnitPrice = round((float) $unitPriceOption, 2);

        if ($newUnitPrice < 0) {
            $this->error('--unit-price cannot be negative.');

            return self::FAILURE;
        }

        $item = DB::connection('ledger')
            ->table('supplier_ledger_items')
            ->where('id', $itemId)
            ->first();

        if (! $item) {
            $this->error("Supplier ledger item {$itemId} was not found.");

            return self::FAILURE;
        }

        $ledger = DB::connection('ledger')
            ->table('supplier_ledgers')
            ->where('id', $item->supplier_ledger_id)
            ->first();

        if (! $ledger) {
            $this->error("Supplier ledger {$item->supplier_ledger_id} was not found.");

            return self::FAILURE;
        }

        $expectedCurrent = $this->option('expected-current-price');

        if ($expectedCurrent !== null && $expectedCurrent !== '' && is_numeric($expectedCurrent)
            && abs((float) $item->unit_price - (float) $expectedCurrent) > 0.00001) {
            $this->error("Current unit price is {$item->unit_price}, not {$expectedCurrent}. Aborted.");

            return self::FAILURE;
        }

        $expectedProductCode = (string) $this->option('expected-product-code');

        if ($expectedProductCode !== '' && (string) $item->product_code !== $expectedProductCode) {
            $this->error("Product code is {$item->product_code}, not {$expectedProductCode}. Aborted.");

            return self::FAILURE;
        }

        $expectedTransactionCode = (string) $this->option('expected-transaction-code');

        if ($expectedTransactionCode !== '' && (string) $ledger->transaction_code !== $expectedTransactionCode) {
            $this->error("Transaction code is {$ledger->transaction_code}, not {$expectedTransactionCode}. Aborted.");

            return self::FAILURE;
        }

        $supplierName = null;
        $productDescription = null;

        try {
            $supplierName = DB::connection('masterlist')
                ->table('suppliers')
                ->where('id', $ledger->supplier_id)
                ->value('name');

            $productDescription = DB::connection('masterlist')
                ->table('products')
                ->where('id', $item->product_id)
                ->value('description');
        } catch (Throwable) {
            // Names are display-only; the ledger row is still validated above.
        }

        $oldUnitPrice = (float) $item->unit_price;
        $quantity = (float) $item->quantity;
        $subtotal = (float) $item->subtotal;
        $calculatedSubtotal = round($quantity * $newUnitPrice, 2);
        $subtotalMatches = abs($subtotal - $calculatedSubtotal) < 0.01;

        $this->info('Supplier ledger item unit price');
        $this->line("Item ID: {$item->id}");
        $this->line("Supplier ledger ID: {$item->supplier_ledger_id}");
        $this->line("Invoice / transaction code: {$ledger->transaction_code}");
        $this->line('Supplier: '.$ledger->supplier_id.($supplierName ? " | {$supplierName}" : ''));
        $this->line("Date: {$ledger->date}");
        $this->line("Product: {$item->product_id} | {$item->product_code}".($productDescription ? " | {$productDescription}" : ''));
        $this->line("Unit: {$item->unit}");
        $this->line('Quantity: '.number_format($quantity, 2, '.', ''));
        $this->line('Current unit price: '.number_format($oldUnitPrice, 2, '.', ''));
        $this->line('New unit price: '.number_format($newUnitPrice, 2, '.', ''));
        $this->line('Existing subtotal: '.number_format($subtotal, 2, '.', ''));
        $this->line('Quantity x new price: '.number_format($calculatedSubtotal, 2, '.', ''));
        $this->line('Subtotal matches: '.($subtotalMatches ? 'YES' : 'NO'));

        if (! $subtotalMatches) {
            $this->warn('The existing subtotal does not match quantity x new unit price. This command will NOT change the subtotal.');
        }

        $this->line('Only unit_price will be changed. Subtotal, header totals, stock, and other rows are not touched.');

        if (abs($oldUnitPrice - $newUnitPrice) < 0.00001) {
            $this->info('Unit price is already the requested value. Nothing to do.');

            return self::SUCCESS;
        }

        if (! $this->option('apply')) {
            $this->warn('DRY RUN only. Re-run with --apply to update this row.');

            return self::SUCCESS;
        }

        $backupTable = 'supplier_ledger_item_price_bak_'.now()->format('Ymd_His').'_'.Str::lower(Str::random(8));
        $id = (int) $item->id;

        DB::connection('ledger')->statement(
            "CREATE TABLE `{$backupTable}` AS
             SELECT * FROM `supplier_ledger_items`
             WHERE `id` = {$id}"
        );

        $affected = DB::connection('ledger')
            ->table('supplier_ledger_items')
            ->where('id', $id)
            ->update(['unit_price' => $newUnitPrice]);

        $updated = DB::connection('ledger')
            ->table('supplier_ledger_items')
            ->where('id', $id)
            ->first();

        $headerAfter = DB::connection('ledger')
            ->table('supplier_ledgers')
            ->where('id', $item->supplier_ledger_id)
            ->first();

        $this->info("Updated {$affected} supplier ledger item row(s).");
        $this->line("Backup table: {$backupTable}");
        $this->line('Unit price now: '.number_format((float) $updated->unit_price, 2, '.', ''));
        $this->line('Subtotal now: '.number_format((float) $updated->subtotal, 2, '.', '').' (unchanged)');
        $this->line('Header credit_amount now: '.number_format((float) $headerAfter->credit_amount, 2, '.', '').' (unchanged)');

        Log::info('W68 supplier ledger item unit price updated', [
            'item_id' => $id,
            'supplier_ledger_id' => $item->supplier_ledger_id,
            'transaction_code' => $ledger->transaction_code,
            'product_code' => $item->product_code,
            'old_unit_price' => $oldUnitPrice,
            'new_unit_price' => $newUnitPrice,
            'quantity' => $quantity,
            'subtotal' => $subtotal,
            'backup_table' => $backupTable,
        ]);

        return self::SUCCESS;
    }
}
