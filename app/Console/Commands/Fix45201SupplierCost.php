<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// W68_FIX_45201_SUPPLIER_COST_300_20261212
// One-off fix: set unit cost 300 for 45201-68H02-RH (10MM X 10MM) and
// 45201-68H03-LH (10MM X 10MM) in supplier_ledger_items, and recompute
// credit_amount in the affected supplier_ledgers. Scoped to supplier
// 1HYREAL AUTO PARTS CO. (id=320), invoices 00012381 and 00013644 only.
// Dry-run by default; use --apply to write.

class Fix45201SupplierCost extends Command
{
    protected $signature = 'ledger:fix-45201-supplier-cost {--apply}';

    protected $description = 'Set cost 300 for 45201-68H02-RH and 45201-68H03-LH (10MM X 10MM) in supplier ledger tables, 1HYREAL invoices 00012381/00013644 only.';

    private const SUPPLIER_ID = 320;
    private const COST = 300.00;
    private const INVOICES = ['00012381', '00013644'];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $conn = DB::connection('ledger');

        $this->info($apply
            ? 'APPLY mode: writing changes...'
            : 'DRY-RUN mode: no changes will be saved. Add --apply to write.');

        $ledgers = $conn->table('supplier_ledgers')
            ->where('supplier_id', self::SUPPLIER_ID)
            ->whereIn('transaction_code', self::INVOICES)
            ->orderBy('id')
            ->get();

        if ($ledgers->isEmpty()) {
            $this->error('No supplier_ledgers found for supplier 320 invoices '.implode(', ', self::INVOICES).'. Nothing to do.');

            return self::FAILURE;
        }

        $ledgerIds = $ledgers->pluck('id')->map(fn ($v) => (int) $v)->all();

        $items = $conn->table('supplier_ledger_items')
            ->whereIn('supplier_ledger_id', $ledgerIds)
            ->where(function ($q) {
                $q->where('product_code', 'like', '45201-68H02-RH%')
                    ->orWhere('product_code', 'like', '45201-68H03-LH%');
            })
            ->orderBy('supplier_ledger_id')
            ->orderBy('id')
            ->get();

        $this->line('Supplier ledgers:');
        foreach ($ledgers as $l) {
            $this->line("  ledger_id={$l->id} txn={$l->transaction_code} date={$l->date} credit={$l->credit_amount} debit={$l->debit_amount}");
        }

        $this->line('Supplier ledger items to fix (cost '.self::COST.'):');
        $newSubtotalByItem = [];
        $changes = 0;
        foreach ($items as $it) {
            $qty = (float) $it->quantity;
            $discount = (float) $it->discount_amount;
            $newSubtotal = round($qty * self::COST - $discount, 2);
            $newSubtotalByItem[(int) $it->id] = $newSubtotal;

            $changed = bccomp((string) $it->unit_price, '300.00', 2) !== 0
                || bccomp((string) $it->subtotal, (string) $newSubtotal, 2) !== 0;
            if ($changed) {
                $changes++;
            }

            $this->line(
                '  item_id='.$it->id
                .' ledger='.$it->supplier_ledger_id
                .' product_id='.$it->product_id
                .' code='.$it->product_code
                .' qty='.$it->quantity
                .' unit_price '.$it->unit_price.' -> '.number_format(self::COST, 2)
                .' subtotal '.$it->subtotal.' -> '.$newSubtotal
                .($changed ? ' [CHANGED]' : ' [already ok]')
            );
        }

        // Recompute credit_amount per affected ledger from ALL its items
        // (new subtotals for fixed items, stored subtotals for the rest).
        $allItems = $conn->table('supplier_ledger_items')
            ->whereIn('supplier_ledger_id', $ledgerIds)
            ->get()
            ->groupBy('supplier_ledger_id');

        $creditChanges = [];
        foreach ($ledgers as $l) {
            $sum = 0.00;
            foreach ($allItems[$l->id] ?? [] as $it) {
                $sum += $newSubtotalByItem[(int) $it->id] ?? (float) $it->subtotal;
            }
            $sum = round($sum, 2);
            if (bccomp((string) $l->credit_amount, (string) $sum, 2) !== 0 && bccomp((string) $l->debit_amount, '0.00', 2) === 0) {
                $creditChanges[(int) $l->id] = $sum;
                $changes++;
                $this->line("  ledger_id={$l->id} credit_amount {$l->credit_amount} -> {$sum} [CHANGED]");
            } else {
                $this->line("  ledger_id={$l->id} credit_amount {$l->credit_amount} (unchanged)");
            }
        }

        // Also set cost=300 on product_ledgers purchase (IN) rows of both
        // items from 1HYREAL (e.g. LH id 1368787 was cost 0). RH rows and
        // LH 1390975 are already 300 locally; this normalizes any other.
        $plRows = $conn->table('product_ledgers')
            ->whereIn('product_id', [36930, 36931])
            ->where('transaction_type', 'IN')
            ->where('entity_name', '1HYREAL AUTO PARTS CO.,')
            ->orderBy('id')
            ->get();

        $plChanges = [];
        $this->line('Product ledger purchase rows (cost '.self::COST.'):');
        foreach ($plRows as $r) {
            $changed = bccomp((string) $r->cost, '300.00', 2) !== 0;
            if ($changed) {
                $plChanges[] = (int) $r->id;
                $changes++;
            }
            $this->line("  ledger_id={$r->id} product_id={$r->product_id} txn={$r->transaction_number} qty_in={$r->quantity_in} cost {$r->cost} -> 300.00".($changed ? ' [CHANGED]' : ' [already ok]'));
        }

        $this->info($changes === 0
            ? 'No changes needed; cost is already 300 for both items.'
            : "{$changes} change(s) " . ($apply ? 'to apply.' : 'needed (dry-run).'));

        if ($apply && $changes > 0) {
            $conn->transaction(function () use ($conn, $items, $newSubtotalByItem, $creditChanges, $plChanges) {
                foreach ($items as $it) {
                    $conn->table('supplier_ledger_items')
                        ->where('id', $it->id)
                        ->update([
                            'unit_price' => self::COST,
                            'subtotal' => $newSubtotalByItem[(int) $it->id],
                        ]);
                }
                foreach ($creditChanges as $ledgerId => $credit) {
                    $conn->table('supplier_ledgers')
                        ->where('id', $ledgerId)
                        ->update(['credit_amount' => $credit]);
                }
                foreach ($plChanges as $plId) {
                    $conn->table('product_ledgers')
                        ->where('id', $plId)
                        ->update(['cost' => self::COST]);
                }
            });

            $this->info('Changes applied.');

            $after = $conn->table('supplier_ledger_items')
                ->whereIn('supplier_ledger_id', $ledgerIds)
                ->where(function ($q) {
                    $q->where('product_code', 'like', '45201-68H02-RH%')
                        ->orWhere('product_code', 'like', '45201-68H03-LH%');
                })
                ->orderBy('supplier_ledger_id')
                ->orderBy('id')
                ->get();

            $this->line('After:');
            foreach ($after as $it) {
                $this->line("  item_id={$it->id} code={$it->product_code} qty={$it->quantity} unit_price={$it->unit_price} subtotal={$it->subtotal}");
            }
        }

        Log::info('W68_FIX_45201_SUPPLIER_COST_300_20261212 '.($apply ? 'apply' : 'dry-run')." changes={$changes}");

        return self::SUCCESS;
    }
}
