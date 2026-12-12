<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class Fix45201RemarksCost extends Command
{
    // W68_FIX_45201_REMARKS_COST_20261212

    private const PRODUCT_ID = 36930; // 45201-68H02-RH ( 10MM X 10MM Bushing )

    private const ANCHOR_LEDGER_ID = 1368786;

    private const ANCHOR_BALANCE = 30;

    protected $signature = 'ledger:fix-45201-remarks-cost
        {--apply : Actually update remarks/cost (default is dry-run)}';

    protected $description = 'Set remarks=CHGRR on ledger 812385, remarks=CHGRR + cost=300 on ledger 1368786, anchor balance_stock=30 at 1368786 and recalculate balance_stock for later rows of product 45201-68H02-RH only. Quantities are NOT changed.';

    /**
     * Ledger id => columns to set.
     */
    private const FIXES = [
        812385 => [
            'remarks' => 'CHGRR',
        ],
        1368786 => [
            'remarks' => 'CHGRR',
            'cost' => 300.00,
        ],
    ];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $connection = DB::connection('ledger');

        $this->line('');
        $this->line($apply ? 'APPLY mode — rows WILL be updated.' : 'DRY RUN — no changes will be saved. Add --apply to save.');
        $this->line(str_repeat('-', 90));

        $pending = 0;
        $skipped = 0;

        foreach (self::FIXES as $id => $fix) {
            $row = $connection->table('product_ledgers')
                ->where('product_id', self::PRODUCT_ID)
                ->where('id', $id)
                ->first();

            if (! $row) {
                $this->error("Ledger id {$id}: NOT FOUND for product_id ".self::PRODUCT_ID.' — skipped.');
                $skipped++;
                continue;
            }

            $alreadySet = true;
            foreach ($fix as $column => $value) {
                $current = $row->{$column};
                $matches = $column === 'cost'
                    ? (float) $current === (float) $value
                    : (string) $current === (string) $value;
                if (! $matches) {
                    $alreadySet = false;
                    break;
                }
            }

            $this->line("#{$id} {$row->transaction_type} {$row->date} txn={$row->transaction_number} ref={$row->reference_number} in={$row->quantity_in} out={$row->quantity_out} balance_stock={$row->balance_stock}");
            $this->line('   now    : remarks='.($row->remarks ?? 'NULL').' cost='.$row->cost);

            if ($alreadySet) {
                $this->line('   -> already fixed, skipped.');
                $skipped++;
                continue;
            }

            $pending++;
            $this->info('   -> '.($apply ? 'WILL SET' : 'WOULD SET').': '.$this->describeFix($fix));

            if ($apply) {
                try {
                    $connection->table('product_ledgers')
                        ->where('product_id', self::PRODUCT_ID)
                        ->where('id', $id)
                        ->update($fix);
                } catch (Throwable $e) {
                    $this->error('   FAILED: '.$e->getMessage());
                    Log::error('W68_FIX_45201_REMARKS_COST_20261212 failed', ['id' => $id, 'error' => $e->getMessage()]);

                    return self::FAILURE;
                }

                $after = $connection->table('product_ledgers')
                    ->where('product_id', self::PRODUCT_ID)
                    ->where('id', $id)
                    ->first();
                $this->line('   after  : remarks='.($after->remarks ?? 'NULL').' cost='.$after->cost);
            }
        }

        $this->line(str_repeat('-', 90));
        $this->line("Pending: {$pending} | Skipped/already fixed: {$skipped}");

        if (! $apply && $pending > 0) {
            $this->line('');
            $this->line('Run again with --apply to save these changes.');
        }

        // Recalculate balance_stock from the anchor row onward (this item only).
        $this->line('');
        $this->line('Balance recalculation from ledger #'.self::ANCHOR_LEDGER_ID.' (anchor stock = '.self::ANCHOR_BALANCE.'):');
        $recalcRows = $connection->table('product_ledgers')
            ->where('product_id', self::PRODUCT_ID)
            ->where('id', '>=', self::ANCHOR_LEDGER_ID)
            ->orderBy('id')
            ->get();

        $running = self::ANCHOR_BALANCE;
        $recalcPending = 0;
        $latest = null;

        foreach ($recalcRows as $row) {
            if ((int) $row->id === self::ANCHOR_LEDGER_ID) {
                $computed = self::ANCHOR_BALANCE;
            } else {
                $computed = $running + (int) $row->quantity_in - (int) $row->quantity_out - (int) $row->junk;
            }
            $running = $computed;
            $latest = $computed;

            $changed = (int) $row->balance_stock !== $computed;
            if ($changed) {
                $recalcPending++;
            }

            $this->line("#{$row->id} {$row->date} {$row->transaction_number}: balance_stock {$row->balance_stock} -> {$computed}".($changed ? '' : ' (unchanged)'));

            if ($apply && $changed) {
                try {
                    $connection->table('product_ledgers')
                        ->where('product_id', self::PRODUCT_ID)
                        ->where('id', $row->id)
                        ->update(['balance_stock' => $computed]);
                } catch (Throwable $e) {
                    $this->error('   FAILED: '.$e->getMessage());
                    Log::error('W68_FIX_45201_REMARKS_COST_20261212 failed', ['id' => $row->id, 'error' => $e->getMessage()]);

                    return self::FAILURE;
                }
            }
        }

        $this->line("Recalculation pending: {$recalcPending} | Latest stock for this item after recalculation: {$latest}");

        Log::info('W68_FIX_45201_REMARKS_COST_20261212', ['apply' => $apply, 'pending' => $pending, 'skipped' => $skipped, 'recalc_pending' => $recalcPending, 'latest_stock' => $latest]);

        return self::SUCCESS;
    }

    private function describeFix(array $fix): string
    {
        $parts = [];
        foreach ($fix as $column => $value) {
            $parts[] = $column === 'cost'
                ? 'cost='.number_format((float) $value, 2)
                : "{$column}='{$value}'";
        }

        return implode(' ', $parts);
    }
}
