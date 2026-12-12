<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class UpdateNewSystemSalesLedgerRemarks extends Command
{
    private const OLD_PREFIX = 'NEW_SYSTEM_SALES|%';

    private const OLD_LOCAL = '%|LOCAL';

    private const OLD_ONLINE = '%|ONLINE%';

    private const NEW_LOCAL = 'Sales Order Processing - reconciled from saved invoice item';

    private const NEW_ONLINE = 'Online Report Generation';

    protected $signature = 'w68:product-ledger:update-new-system-sales-remarks
        {--expected-local= : Optional expected number of LOCAL rows to update}
        {--expected-online= : Optional expected number of ONLINE rows to update}
        {--apply : Apply the update (default is dry-run)}';

    protected $description = 'Replace NEW_SYSTEM_SALES LOCAL/ONLINE remarks in product_ledgers with the standard ledger remarks, with a backup.';

    public function handle(): int
    {
        $expectedLocal = $this->option('expected-local');
        $expectedOnline = $this->option('expected-online');

        if (! $this->isValidExpected($expectedLocal) || ! $this->isValidExpected($expectedOnline)) {
            $this->error('--expected-local and --expected-online must be non-negative integers when provided.');

            return self::FAILURE;
        }

        $connection = DB::connection('ledger');

        $counts = $connection->selectOne(
            'SELECT
                SUM(remarks LIKE ? AND remarks LIKE ?) AS local_rows,
                SUM(remarks LIKE ? AND remarks LIKE ?) AS online_rows,
                SUM(remarks LIKE ? AND remarks NOT LIKE ? AND remarks NOT LIKE ?) AS other_rows,
                SUM(remarks LIKE ? AND remarks LIKE ? AND remarks LIKE ?) AS both_rows
             FROM product_ledgers',
            [
                self::OLD_PREFIX, self::OLD_LOCAL,
                self::OLD_PREFIX, self::OLD_ONLINE,
                self::OLD_PREFIX, self::OLD_LOCAL, self::OLD_ONLINE,
                self::OLD_PREFIX, self::OLD_LOCAL, self::OLD_ONLINE,
            ]
        );

        $local = (int) ($counts->local_rows ?? 0);
        $online = (int) ($counts->online_rows ?? 0);
        $other = (int) ($counts->other_rows ?? 0);
        $both = (int) ($counts->both_rows ?? 0);

        if ($other > 0 || $both > 0) {
            $this->error("Found {$other} OTHER row(s) and {$both} row(s) matching both LOCAL and ONLINE. Aborted so no ambiguous remark is changed.");
            $this->line("Inspect with: SELECT id, remarks FROM product_ledgers WHERE remarks LIKE 'NEW_SYSTEM_SALES|%' AND remarks NOT LIKE '%|LOCAL' AND remarks NOT LIKE '%|ONLINE%';");

            return self::FAILURE;
        }

        if ($local === 0 && $online === 0) {
            $this->info('No NEW_SYSTEM_SALES LOCAL/ONLINE rows found. Nothing to do.');

            return self::SUCCESS;
        }

        if ($expectedLocal !== null && $expectedLocal !== '' && (int) $expectedLocal !== $local) {
            $this->error("Expected {$expectedLocal} LOCAL row(s), found {$local}. Aborted.");

            return self::FAILURE;
        }

        if ($expectedOnline !== null && $expectedOnline !== '' && (int) $expectedOnline !== $online) {
            $this->error("Expected {$expectedOnline} ONLINE row(s), found {$online}. Aborted.");

            return self::FAILURE;
        }

        $existingLocal = $connection->table('product_ledgers')->where('remarks', self::NEW_LOCAL)->count();
        $existingOnline = $connection->table('product_ledgers')->where('remarks', self::NEW_ONLINE)->count();

        $this->info('Product ledger remark update');
        $this->line('Old prefix: NEW_SYSTEM_SALES|');
        $this->line("LOCAL rows: {$local}");
        $this->line('  New remark: '.self::NEW_LOCAL);
        $this->line("ONLINE rows: {$online}");
        $this->line('  New remark: '.self::NEW_ONLINE);
        $this->line("OTHER rows: {$other} (not changed)");
        $this->line("Existing rows already using new LOCAL remark: {$existingLocal}");
        $this->line("Existing rows already using new ONLINE remark: {$existingOnline}");
        $this->line('Only product_ledgers.remarks will be updated. Source fields, quantities, prices, dates, stock, and other tables are not touched.');
        $this->line('Note: source_type/source_id/source_item_id are not changed; only remarks are reclassified.');

        $this->printSamples($connection, 'LOCAL', self::OLD_LOCAL, 3);
        $this->printSamples($connection, 'ONLINE', self::OLD_ONLINE, 3);

        if (! $this->option('apply')) {
            $this->warn('DRY RUN only. Re-run with --apply to update these remarks.');

            return self::SUCCESS;
        }

        $backupTable = 'product_ledgers_remarks_bak_'.now()->format('Ymd_His').'_'.Str::lower(Str::random(8));

        try {
            $connection->statement(
                "CREATE TABLE `{$backupTable}` AS
                 SELECT * FROM `product_ledgers`
                 WHERE `remarks` LIKE 'NEW_SYSTEM_SALES|%'"
            );

            [$updatedLocal, $updatedOnline] = $connection->transaction(function () use ($connection) {
                $updatedLocal = $connection->table('product_ledgers')
                    ->where('remarks', 'like', self::OLD_PREFIX)
                    ->where('remarks', 'like', self::OLD_LOCAL)
                    ->update(['remarks' => self::NEW_LOCAL]);

                $updatedOnline = $connection->table('product_ledgers')
                    ->where('remarks', 'like', self::OLD_PREFIX)
                    ->where('remarks', 'like', self::OLD_ONLINE)
                    ->update(['remarks' => self::NEW_ONLINE]);

                return [$updatedLocal, $updatedOnline];
            });

            $verification = $connection->selectOne(
                "SELECT
                    SUM(CASE WHEN remarks = ? THEN 1 ELSE 0 END) AS local_new,
                    SUM(CASE WHEN remarks = ? THEN 1 ELSE 0 END) AS online_new,
                    SUM(CASE WHEN remarks LIKE 'NEW_SYSTEM_SALES|%' THEN 1 ELSE 0 END) AS old_remaining
                 FROM product_ledgers
                 WHERE id IN (SELECT id FROM `{$backupTable}`)",
                [self::NEW_LOCAL, self::NEW_ONLINE]
            );

            $oldRemaining = $connection->table('product_ledgers')
                ->where('remarks', 'like', self::OLD_PREFIX)
                ->count();

            $backupRows = (int) ($connection->selectOne("SELECT COUNT(*) AS c FROM `{$backupTable}`")->c ?? 0);

            $this->info("Updated LOCAL rows: {$updatedLocal}");
            $this->info("Updated ONLINE rows: {$updatedOnline}");
            $this->line("Backup table: {$backupTable} ({$backupRows} row(s))");
            $this->line("Old prefix rows remaining in product_ledgers: {$oldRemaining}");
            $this->line('Backup IDs verification: local_new='.(int) ($verification->local_new ?? 0).', online_new='.(int) ($verification->online_new ?? 0).', old_remaining='.(int) ($verification->old_remaining ?? 0));

            if ($updatedLocal !== $local || $updatedOnline !== $online) {
                $this->warn('Updated counts differ from the dry-run counts. Review the backup and verification output.');
            }

            if ($oldRemaining !== 0) {
                $this->warn('Some NEW_SYSTEM_SALES| rows remain. Review them before assuming the update is complete.');
            }

            Log::info('W68 NEW_SYSTEM_SALES product ledger remarks updated', [
                'local_count' => $updatedLocal,
                'online_count' => $updatedOnline,
                'dry_run_local_count' => $local,
                'dry_run_online_count' => $online,
                'backup_table' => $backupTable,
                'backup_rows' => $backupRows,
                'new_local_remark' => self::NEW_LOCAL,
                'new_online_remark' => self::NEW_ONLINE,
                'old_remaining' => $oldRemaining,
            ]);
        } catch (Throwable $e) {
            $this->error('Update failed: '.$e->getMessage());
            $this->line("Backup table (if created): {$backupTable}");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function isValidExpected($value): bool
    {
        if ($value === null || $value === '') {
            return true;
        }

        return is_string($value) && ctype_digit($value);
    }

    private function printSamples($connection, string $label, string $pattern, int $limit): void
    {
        $rows = $connection->table('product_ledgers')
            ->select(['id', 'remarks'])
            ->where('remarks', 'like', self::OLD_PREFIX)
            ->where('remarks', 'like', $pattern)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        if ($rows->isEmpty()) {
            return;
        }

        $this->line("Sample {$label} rows:");
        foreach ($rows as $row) {
            $this->line("  {$row->id} | {$row->remarks}");
        }
    }
}
