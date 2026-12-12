<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class Fix1368786Remarks extends Command
{
    // W68_FIX_1368786_REMARKS_CHGRR_20261212

    private const LEDGER_ID = 1368786;

    private const PRODUCT_ID = 36930; // 45201-68H02-RH ( 10MM X 10MM Bushing )

    private const REMARKS = 'CHGRR';

    protected $signature = 'ledger:fix-1368786-remarks
        {--apply : Actually update the remarks (default is dry-run)}';

    protected $description = 'Set remarks back to CHGRR on ledger id 1368786 (product 45201-68H02-RH) only. Nothing else is changed.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $connection = DB::connection('ledger');

        $row = $connection->table('product_ledgers')
            ->where('product_id', self::PRODUCT_ID)
            ->where('id', self::LEDGER_ID)
            ->first();

        $this->line('');
        $this->line($apply ? 'APPLY mode — remarks WILL be updated.' : 'DRY RUN — no changes will be saved. Add --apply to save.');
        $this->line(str_repeat('-', 90));

        if (! $row) {
            $this->error('Ledger id '.self::LEDGER_ID.' NOT FOUND for product_id '.self::PRODUCT_ID.'. Aborted.');

            return self::FAILURE;
        }

        $this->line("#{$row->id} {$row->transaction_type} {$row->date} txn={$row->transaction_number} ref={$row->reference_number} in={$row->quantity_in} out={$row->quantity_out} balance_stock={$row->balance_stock}");
        $this->line('   now    : remarks='.($row->remarks ?? 'NULL'));

        if ($row->remarks === self::REMARKS) {
            $this->line('   -> already CHGRR, nothing to do.');

            return self::SUCCESS;
        }

        $this->info('   -> '.($apply ? 'WILL SET' : 'WOULD SET').": remarks='".self::REMARKS."'");

        if ($apply) {
            try {
                $connection->table('product_ledgers')
                    ->where('product_id', self::PRODUCT_ID)
                    ->where('id', self::LEDGER_ID)
                    ->update(['remarks' => self::REMARKS]);
            } catch (Throwable $e) {
                $this->error('FAILED: '.$e->getMessage());
                Log::error('W68_FIX_1368786_REMARKS_CHGRR_20261212 failed', ['error' => $e->getMessage()]);

                return self::FAILURE;
            }

            $after = $connection->table('product_ledgers')
                ->where('product_id', self::PRODUCT_ID)
                ->where('id', self::LEDGER_ID)
                ->first();
            $this->line('   after  : remarks='.($after->remarks ?? 'NULL'));
        } else {
            $this->line('');
            $this->line('Run again with --apply to save this change.');
        }

        Log::info('W68_FIX_1368786_REMARKS_CHGRR_20261212', ['apply' => $apply]);

        return self::SUCCESS;
    }
}
