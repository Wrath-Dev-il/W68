<?php

/**
 * Script: delete_supplier_ledger_19134_item_54058_1hyreal_20180908.php
 *
 * Purpose:
 * Delete ONLY the supplier ledger transaction and line item for:
 *   - Supplier: 1HYREAL AUTO PARTS CO., (supplier_id 320)
 *   - Product:  YC-S9 / 23217-21211 (product_id 28115)
 *   - Date:     September 08, 2018 (2018-09-08)
 *   - Unit price: 320.00
 *   - Subtotal: 64,000.00 (200.00 x 320.00)
 *
 * Tables affected (core4_ledger):
 *   - supplier_ledger_items (id 54058, supplier_ledger_id 19134)
 *   - supplier_ledgers      (id 19134, supplier_id 320)
 *
 * Safety:
 *   - Defaults to dry-run when no --run / --execute option is provided.
 *   - Aborts unless all expected values match exactly.
 *   - Aborts if supplier ledger 19134 has any items other than item 54058.
 *   - Deletes the item first, then the parent ledger, inside one transaction.
 *   - Saves a JSON backup of the deleted rows before making changes.
 *
 * Usage:
 *   php scripts/delete_supplier_ledger_19134_item_54058_1hyreal_20180908.php --dry-run
 *   php scripts/delete_supplier_ledger_19134_item_54058_1hyreal_20180908.php --run
 */

require __DIR__ . '/../vendor/autoload.php';

$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

const TARGET_LEDGER_ID = 19134;
const TARGET_ITEM_ID = 54058;
const TARGET_SUPPLIER_ID = 320;
const TARGET_SUPPLIER_NAME = '1HYREAL AUTO PARTS CO.,';
const TARGET_PRODUCT_ID = 28115;
const TARGET_PRODUCT_CODE = 'YC-S9 / 23217-21211';
const TARGET_DATE = '2018-09-08';
const TARGET_UNIT_PRICE = '320.00';
const TARGET_SUBTOTAL = '64000.00';
const TARGET_QUANTITY = '200.0000';

$options = getopt('', [
    'dry-run',
    'run',
    'execute',
]);

$dryRun = isset($options['dry-run']) || (!isset($options['run']) && !isset($options['execute']));

$normalize = static fn ($value): string => mb_strtolower(trim((string) $value));
$money = static fn ($value): string => number_format((float) $value, 2, '.', '');
$quantity = static fn ($value): string => number_format((float) $value, 4, '.', '');

echo "====================================================================\n";
echo "  DELETE 1HYREAL SUPPLIER LEDGER 19134 / ITEM 54058 (2018-09-08)\n";
echo "====================================================================\n";
echo "Mode: " . ($dryRun ? 'PREVIEW / DRY-RUN (no changes will be saved)' : 'LIVE EXECUTION (rows will be deleted)') . "\n";
echo "Connection: ledger\n";
echo "Target ledger ID: " . TARGET_LEDGER_ID . "\n";
echo "Target item ID: " . TARGET_ITEM_ID . "\n";
echo "Target supplier: " . TARGET_SUPPLIER_ID . " - " . TARGET_SUPPLIER_NAME . "\n";
echo "Target product: " . TARGET_PRODUCT_ID . " - " . TARGET_PRODUCT_CODE . "\n";
echo "Target date: " . TARGET_DATE . "\n";
echo "Target unit price: " . TARGET_UNIT_PRICE . "\n";
echo "Target subtotal: " . TARGET_SUBTOTAL . "\n";
echo "--------------------------------------------------------------------\n";

$ledger = DB::connection('ledger');

$ledgerRow = $ledger->table('supplier_ledgers')
    ->where('id', TARGET_LEDGER_ID)
    ->first();

if (!$ledgerRow) {
    echo "ERROR: supplier_ledgers row ID " . TARGET_LEDGER_ID . " was not found. No changes made.\n";
    exit(1);
}

$items = $ledger->table('supplier_ledger_items')
    ->where('supplier_ledger_id', TARGET_LEDGER_ID)
    ->orderBy('id')
    ->get();

$itemRow = $items->firstWhere('id', TARGET_ITEM_ID);

echo "Found supplier_ledgers row:\n";
echo "  ID:             {$ledgerRow->id}\n";
echo "  Supplier ID:    {$ledgerRow->supplier_id}\n";
echo "  Date:           {$ledgerRow->date}\n";
echo "  Transaction:    {$ledgerRow->transaction_code}\n";
echo "  Module/Title:   {$ledgerRow->module_type} / {$ledgerRow->title}\n";
echo "  Credit amount:  {$ledgerRow->credit_amount}\n";
echo "  Debit amount:   {$ledgerRow->debit_amount}\n";
echo "  Reference no:   " . ($ledgerRow->reference_no ?? 'NULL') . "\n";
echo "Linked supplier_ledger_items found for ledger " . TARGET_LEDGER_ID . ": {$items->count()}\n";

foreach ($items as $row) {
    echo "  - Item ID {$row->id} | Product ID {$row->product_id} | Code {$row->product_code}";
    echo " | Qty {$row->quantity} | Unit price {$row->unit_price} | Subtotal {$row->subtotal} | Date {$row->date}\n";
}
echo "--------------------------------------------------------------------\n";

$errors = [];

if ((int) $ledgerRow->supplier_id !== TARGET_SUPPLIER_ID) {
    $errors[] = "Supplier ledger supplier_id is {$ledgerRow->supplier_id}, expected " . TARGET_SUPPLIER_ID . ".";
}

if (substr((string) $ledgerRow->date, 0, 10) !== TARGET_DATE) {
    $errors[] = "Supplier ledger date is {$ledgerRow->date}, expected " . TARGET_DATE . ".";
}

if ($money($ledgerRow->credit_amount) !== TARGET_SUBTOTAL) {
    $errors[] = "Supplier ledger credit_amount is {$ledgerRow->credit_amount}, expected " . TARGET_SUBTOTAL . ".";
}

if ($money($ledgerRow->debit_amount) !== '0.00') {
    $errors[] = "Supplier ledger debit_amount is {$ledgerRow->debit_amount}, expected 0.00.";
}

if ($items->count() !== 1) {
    $errors[] = "Supplier ledger " . TARGET_LEDGER_ID . " has {$items->count()} linked item(s); expected exactly 1 item (ID " . TARGET_ITEM_ID . ").";
}

if (!$itemRow) {
    $errors[] = "supplier_ledger_items ID " . TARGET_ITEM_ID . " was not found under supplier ledger " . TARGET_LEDGER_ID . ".";
} else {
    if ((int) $itemRow->product_id !== TARGET_PRODUCT_ID) {
        $errors[] = "Item product_id is {$itemRow->product_id}, expected " . TARGET_PRODUCT_ID . ".";
    }

    if ($normalize($itemRow->product_code) !== $normalize(TARGET_PRODUCT_CODE)) {
        $errors[] = "Item product_code is [{$itemRow->product_code}], expected [" . TARGET_PRODUCT_CODE . "].";
    }

    if (substr((string) $itemRow->date, 0, 10) !== TARGET_DATE) {
        $errors[] = "Item date is {$itemRow->date}, expected " . TARGET_DATE . ".";
    }

    if ($money($itemRow->unit_price) !== TARGET_UNIT_PRICE) {
        $errors[] = "Item unit_price is {$itemRow->unit_price}, expected " . TARGET_UNIT_PRICE . ".";
    }

    if ($money($itemRow->subtotal) !== TARGET_SUBTOTAL) {
        $errors[] = "Item subtotal is {$itemRow->subtotal}, expected " . TARGET_SUBTOTAL . ".";
    }

    if ($quantity($itemRow->quantity) !== TARGET_QUANTITY) {
        $errors[] = "Item quantity is {$itemRow->quantity}, expected " . TARGET_QUANTITY . ".";
    }
}

try {
    $supplier = DB::connection('masterlist')->table('suppliers')
        ->where('id', TARGET_SUPPLIER_ID)
        ->first(['id', 'name']);

    if (!$supplier) {
        $errors[] = "Masterlist supplier ID " . TARGET_SUPPLIER_ID . " was not found.";
    } elseif ($normalize($supplier->name) !== $normalize(TARGET_SUPPLIER_NAME)) {
        $errors[] = "Supplier ID " . TARGET_SUPPLIER_ID . " name is [{$supplier->name}], expected [" . TARGET_SUPPLIER_NAME . "].";
    } else {
        echo "Verified masterlist supplier: {$supplier->id} - {$supplier->name}\n";
    }
} catch (Throwable $e) {
    $errors[] = "Unable to verify supplier in masterlist connection: " . $e->getMessage();
}

if ($errors) {
    echo "VALIDATION FAILED - no changes made:\n";
    foreach ($errors as $error) {
        echo "  - {$error}\n";
    }
    exit(1);
}

if ($dryRun) {
    echo "DRY-RUN: Validation passed. The script would delete:\n";
    echo "  1. supplier_ledger_items ID " . TARGET_ITEM_ID . " (supplier_ledger_id " . TARGET_LEDGER_ID . ")\n";
    echo "  2. supplier_ledgers ID " . TARGET_LEDGER_ID . " (supplier_id " . TARGET_SUPPLIER_ID . ")\n";
    echo "No changes were made. Re-run with --run to execute the deletion.\n";
    exit(0);
}

$now = now('Asia/Manila');
$backupDir = storage_path('app/backups');
File::ensureDirectoryExists($backupDir);
$backupFile = $backupDir . '/delete-supplier-ledger-' . TARGET_LEDGER_ID . '-item-' . TARGET_ITEM_ID . '-' . $now->format('Ymd_His') . '.json';

File::put($backupFile, json_encode([
    'created_at' => $now->toDateTimeString(),
    'supplier_ledgers_before' => (array) $ledgerRow,
    'supplier_ledger_items_before' => (array) $itemRow,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

echo "Backup saved: {$backupFile}\n";

try {
    $deleted = $ledger->transaction(function () use ($ledger) {
        $deletedItems = $ledger->table('supplier_ledger_items')
            ->where('id', TARGET_ITEM_ID)
            ->where('supplier_ledger_id', TARGET_LEDGER_ID)
            ->where('product_id', TARGET_PRODUCT_ID)
            ->delete();

        if ($deletedItems !== 1) {
            throw new RuntimeException("Expected to delete exactly 1 supplier_ledger_items row, deleted {$deletedItems}. Rolling back.");
        }

        $deletedLedgers = $ledger->table('supplier_ledgers')
            ->where('id', TARGET_LEDGER_ID)
            ->where('supplier_id', TARGET_SUPPLIER_ID)
            ->delete();

        if ($deletedLedgers !== 1) {
            throw new RuntimeException("Expected to delete exactly 1 supplier_ledgers row, deleted {$deletedLedgers}. Rolling back.");
        }

        return [
            'items' => $deletedItems,
            'ledgers' => $deletedLedgers,
        ];
    });
} catch (Throwable $e) {
    echo "ERROR: Deletion failed and was rolled back: " . $e->getMessage() . "\n";
    exit(1);
}

$remainingItemCount = $ledger->table('supplier_ledger_items')
    ->where('supplier_ledger_id', TARGET_LEDGER_ID)
    ->count();

$remainingLedgerExists = $ledger->table('supplier_ledgers')
    ->where('id', TARGET_LEDGER_ID)
    ->exists();

echo "Deleted supplier_ledger_items rows: {$deleted['items']}\n";
echo "Deleted supplier_ledgers rows: {$deleted['ledgers']}\n";
echo "Post-check remaining items for ledger " . TARGET_LEDGER_ID . ": {$remainingItemCount}\n";
echo "Post-check ledger " . TARGET_LEDGER_ID . " still exists: " . ($remainingLedgerExists ? 'YES' : 'NO') . "\n";

if ($remainingItemCount !== 0 || $remainingLedgerExists) {
    echo "ERROR: Post-check failed - target rows are still present.\n";
    exit(1);
}

echo "SUCCESS: Supplier ledger " . TARGET_LEDGER_ID . " and item " . TARGET_ITEM_ID . " deleted successfully.\n";
exit(0);
