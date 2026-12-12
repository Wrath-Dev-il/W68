<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Marker: W68_FIX_45201_SALES_REMARKS_CHGINVC_20261212
// One-off fix for product 45201-68H02-RH (product_id=36930):
// Developer Control Panel overwrote the remarks of two SALES ledger rows
// (ids 1229927 and 1232386) with
// 'Developer Control Panel manual SALES ledger entry | channel=LOCAL | CHGINVC'.
// This command changes ONLY their remarks back to 'CHGINVC'.
// Price, cost and balance_stock are NOT touched (the user already
// corrected their prices in the panel, and those are now correct).
// Id 1368786 is not handled here: its remarks are fixed by
// Fix1368786Remarks and its cost is already 300 (confirmed by user).

class Fix45201SalesRemarks extends Command
{
    protected $signature = 'ledger:fix-45201-sales-remarks {--apply}';

    protected $description = 'One-off: set remarks=CHGINVC for ledger ids 1229927 and 1232386 (product 45201-68H02-RH). Remarks only.';

    private const PRODUCT_ID = 36930;

    private const IDS = [1229927, 1232386];

    private const TARGET_REMARKS = 'CHGINVC';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $db = DB::connection('ledger');

        $rows = $db->table('product_ledgers')
            ->where('product_id', self::PRODUCT_ID)
            ->whereIn('id', self::IDS)
            ->orderBy('id')
            ->get(['id', 'remarks'])
            ->keyBy('id');

        $this->info('45201-68H02-RH sales remarks fix (marker W68_FIX_45201_SALES_REMARKS_CHGINVC_20261212)');
        $this->line('Mode: ' . ($apply ? 'APPLY' : 'DRY RUN (no writes)'));

        $pending = 0;
        foreach (self::IDS as $id) {
            if (! $rows->has($id)) {
                $this->warn("id {$id}: NOT FOUND for product_id " . self::PRODUCT_ID . ' - skipped');
                continue;
            }
            $current = (string) ($rows[$id]->remarks ?? '');
            $status = ($current === self::TARGET_REMARKS) ? 'already CHGINVC' : 'needs fix';
            if ($current !== self::TARGET_REMARKS) {
                $pending++;
            }
            $this->line("id {$id}: [{$current}] -> [" . self::TARGET_REMARKS . "] ({$status})");
        }

        if (! $apply) {
            $this->info("Dry run complete. {$pending} row(s) would be updated. Re-run with --apply to write.");
            return self::SUCCESS;
        }

        try {
            $db->transaction(function () use ($db, $rows) {
                foreach (self::IDS as $id) {
                    if (! $rows->has($id)) {
                        continue;
                    }
                    $current = (string) ($rows[$id]->remarks ?? '');
                    if ($current !== self::TARGET_REMARKS) {
                        $db->table('product_ledgers')
                            ->where('id', $id)
                            ->where('product_id', self::PRODUCT_ID)
                            ->update(['remarks' => self::TARGET_REMARKS]);
                    }
                }
            });
        } catch (\Throwable $e) {
            $this->error('Failed: ' . $e->getMessage());
            Log::error('W68_FIX_45201_SALES_REMARKS_CHGINVC_20261212 failed: ' . $e->getMessage());
            return self::FAILURE;
        }

        $after = $db->table('product_ledgers')
            ->where('product_id', self::PRODUCT_ID)
            ->whereIn('id', self::IDS)
            ->orderBy('id')
            ->get(['id', 'remarks', 'price', 'cost', 'balance_stock']);

        $this->info('Done. Remarks now:');
        foreach ($after as $row) {
            $this->line("id {$row->id}: remarks=[{$row->remarks}] price={$row->price} cost={$row->cost} balance_stock={$row->balance_stock}");
        }

        Log::info('W68_FIX_45201_SALES_REMARKS_CHGINVC_20261212 applied for product ' . self::PRODUCT_ID);

        return self::SUCCESS;
    }
}
