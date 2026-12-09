<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class PurgeLedgerConversionBackups extends Command
{
    protected $signature = 'w68:ledger:purge-conversion-backups
        {--table= : Only purge this specific backup table (must match a known backup prefix)}
        {--apply : Dump and drop the backup tables (default is dry-run)}
        {--no-dump : Skip the SQL dump (not recommended)}';

    protected $description = 'Safely list, dump, and drop only known ledger backup tables.';

    private const PREFIXES = [
        'product_ledgers_pc_out_backup_',
        'product_ledgers_salrtn_in_backup_',
        'product_ledgers_pc_to_set_1to1_backup_',
        'pl_pc_to_set_roundup_',
        'supplier_ledger_item_price_bak_',
    ];

    public function handle(): int
    {
        $connection = DB::connection('ledger');
        $database = $connection->selectOne('SELECT DATABASE() AS db')->db ?? null;

        if (! $database) {
            $this->error('Could not determine the current ledger database.');

            return self::FAILURE;
        }

        $requestedTable = trim((string) $this->option('table'));

        if ($requestedTable !== '' && ! $this->isBackupTable($requestedTable)) {
            $this->error("`{$requestedTable}` is not a recognized backup table.");
            $this->line('Recognized prefixes: '.implode(', ', self::PREFIXES));

            return self::FAILURE;
        }

        $backups = $this->findBackups(
            $connection,
            $database,
            $requestedTable !== '' ? $requestedTable : null
        );

        if ($backups === []) {
            if ($requestedTable !== '') {
                $this->error("Backup table `{$requestedTable}` was not found in `{$database}`.");

                return self::FAILURE;
            }

            $this->info("No backup tables found in `{$database}`.");

            return self::SUCCESS;
        }

        $totalRows = array_sum(array_column($backups, 'rows'));

        $this->info("Database: {$database}");
        $this->line('Backup tables to process: '.count($backups)." | rows: {$totalRows}");
        $this->table(
            ['Table', 'Rows', 'Created'],
            array_map(fn (array $backup) => [
                $backup['name'],
                $backup['rows'],
                $backup['created'] ?? '',
            ], $backups)
        );

        if (! $this->option('apply')) {
            $this->warn('DRY RUN only. Re-run with --apply to dump and drop these tables.');
            $this->line('The main `product_ledgers` table and non-backup tables are not included.');

            return self::SUCCESS;
        }

        $dumpPath = null;

        if (! $this->option('no-dump')) {
            $dumpPath = $this->createDump($connection, $backups);

            if ($dumpPath === null) {
                $this->error('Backup dump failed. Aborting without dropping any table.');

                return self::FAILURE;
            }

            $this->line("Dump: {$dumpPath} (".number_format((int) filesize($dumpPath)).' bytes)');
        } else {
            $this->warn('--no-dump was used. No restore file will be created.');
        }

        $dropped = 0;
        $errors = [];

        foreach ($backups as $backup) {
            $name = $backup['name'];

            try {
                $connection->statement("DROP TABLE IF EXISTS `{$name}`");
                $dropped++;
                $this->line("Dropped: {$name}");
            } catch (Throwable $e) {
                $errors[] = "{$name}: {$e->getMessage()}";
                $this->error("Failed: {$name}");
            }
        }

        $remaining = $this->findBackups(
            $connection,
            $database,
            $requestedTable !== '' ? $requestedTable : null
        );

        $this->info("Dropped {$dropped} of ".count($backups).' table(s).');
        $this->line(
            ($requestedTable !== '' ? 'Remaining matching backup tables: ' : 'Remaining backup tables: ')
            .count($remaining)
        );

        Log::info('W68 ledger backup purge', [
            'database' => $database,
            'requested_table' => $requestedTable !== '' ? $requestedTable : null,
            'found' => count($backups),
            'dropped' => $dropped,
            'dump_path' => $dumpPath,
            'errors' => $errors,
        ]);

        if ($errors !== []) {
            $this->error('Some tables could not be dropped. See errors above.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function findBackups($connection, string $database, ?string $only = null): array
    {
        $tables = $connection->select(
            'SELECT table_name, create_time FROM information_schema.tables WHERE table_schema = ? ORDER BY table_name',
            [$database]
        );

        $backups = [];

        foreach ($tables as $table) {
            $name = $table->table_name ?? $table->TABLE_NAME ?? null;

            if (! $name || ! $this->isBackupTable($name)) {
                continue;
            }

            if ($only !== null && $name !== $only) {
                continue;
            }

            $count = (int) ($connection->selectOne("SELECT COUNT(*) AS c FROM `{$name}`")->c ?? 0);

            $backups[] = [
                'name' => $name,
                'rows' => $count,
                'created' => $table->create_time ?? $table->CREATE_TIME ?? null,
            ];
        }

        return $backups;
    }

    private function isBackupTable(string $name): bool
    {
        if (! preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            return false;
        }

        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function createDump($connection, array $backups): ?string
    {
        try {
            $pdo = $connection->getPdo();
            $sql = "SET FOREIGN_KEY_CHECKS=0;\n\n";

            foreach ($backups as $backup) {
                $name = $backup['name'];
                $create = $connection->select("SHOW CREATE TABLE `{$name}`");
                $createSql = $create[0]->{'Create Table'} ?? null;

                if (! $createSql) {
                    throw new \RuntimeException("SHOW CREATE TABLE failed for {$name}");
                }

                $sql .= "DROP TABLE IF EXISTS `{$name}`;\n";
                $sql .= $createSql.";\n\n";

                $rows = $connection->select("SELECT * FROM `{$name}`");

                foreach ($rows as $row) {
                    $values = [];

                    foreach (get_object_vars($row) as $value) {
                        $values[] = $value === null ? 'NULL' : $pdo->quote((string) $value);
                    }

                    $sql .= "INSERT INTO `{$name}` VALUES (".implode(',', $values).");\n";
                }

                $sql .= "\n";
            }

            $sql .= "SET FOREIGN_KEY_CHECKS=1;\n";

            $path = storage_path(
                'app/ledger_conversion_backups_'.now()->format('Ymd_His').'_'.Str::lower(Str::random(4)).'.sql'
            );

            file_put_contents($path, $sql);

            return $path;
        } catch (Throwable $e) {
            $this->error('Dump error: '.$e->getMessage());

            return null;
        }
    }
}
