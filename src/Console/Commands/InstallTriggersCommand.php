<?php

namespace Cyberwizard\CacheUntilChanged\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

class InstallTriggersCommand extends Command
{
    protected $signature = 'cache-until-changed:install-triggers {tables?* : Tables to track; defaults to configured versioned_tables}';

    protected $description = 'Install database triggers for version-based cache invalidation';

    public function handle(): int
    {
        if (! Schema::hasTable('cache_until_changed_versions')) {
            $this->error('Run migrations before installing change-tracking triggers.');

            return self::FAILURE;
        }

        $tables = array_values(array_unique($this->argument('tables') ?: config('cache-until-changed.versioned_tables', [])));

        if ($tables === []) {
            $this->error('Provide table names or configure versioned_tables.');

            return self::FAILURE;
        }

        $connection = DB::connection();
        $driver = $connection->getDriverName();

        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException("Trigger installation currently supports MySQL and SQLite; {$driver} is not supported yet.");
        }

        if ($driver === 'mysql') {
            try {
                DB::statement('SET GLOBAL log_bin_trust_function_creators = 1');
            } catch (\Throwable) {
            }
        }

        try {
            foreach ($tables as $table) {
                if (! is_string($table) || ! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table)) {
                    throw new InvalidArgumentException('Invalid table name: '.(string) $table);
                }

                if (! Schema::hasTable($table)) {
                    throw new InvalidArgumentException("Table [{$table}] does not exist.");
                }

                DB::table('cache_until_changed_versions')->insertOrIgnore([
                    'table_name' => $table,
                    'version' => 0,
                    'changed_at' => null,
                ]);

                foreach (['insert', 'update', 'delete'] as $event) {
                    $name = $this->triggerName($table, $event);
                    $this->dropTrigger($driver, $name);
                    $this->createTrigger($driver, $table, $event, $name);
                }

                $this->info("Installed change tracking for {$table}.");
            }
        } catch (\Illuminate\Database\QueryException $e) {
            if (str_contains($e->getMessage(), '1419') || str_contains($e->getMessage(), 'log_bin_trust_function_creators')) {
                $this->newLine();
                $this->error('MySQL binary logging is enabled and requires either SUPER privileges or log_bin_trust_function_creators = 1 to create triggers.');
                $this->line('To enable trigger creation on your MySQL server, execute this once as root:');
                $this->comment('    SET GLOBAL log_bin_trust_function_creators = 1;');
                $this->line('Or add log_bin_trust_function_creators=1 to your MySQL configuration (my.cnf).');
                $this->newLine();
                $this->line('Alternatively, you can use the package default aggregate strategy (omit ->versioned()), which requires zero triggers.');

                return self::FAILURE;
            }

            throw $e;
        }

        return self::SUCCESS;
    }

    private function triggerName(string $table, string $event): string
    {
        return 'cuc_'.substr(hash('sha256', $table), 0, 12).'_'.$event;
    }

    private function dropTrigger(string $driver, string $name): void
    {
        if ($driver === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS `'.$name.'`');

            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS "'.$name.'"');
    }

    private function createTrigger(string $driver, string $table, string $event, string $name): void
    {
        $quotedTable = $driver === 'mysql' ? '`'.$table.'`' : '"'.$table.'"';
        $quotedTrigger = $driver === 'mysql' ? '`'.$name.'`' : '"'.$name.'"';
        $eventName = strtoupper($event);

        if ($driver === 'mysql') {
            $sql = "CREATE TRIGGER {$quotedTrigger} AFTER {$eventName} ON {$quotedTable} FOR EACH ROW INSERT INTO cache_until_changed_versions (table_name, version, changed_at) VALUES ('{$table}', 1, CURRENT_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE version = version + 1, changed_at = CURRENT_TIMESTAMP(6)";
        } else {
            $sql = "CREATE TRIGGER {$quotedTrigger} AFTER {$eventName} ON {$quotedTable} BEGIN INSERT INTO cache_until_changed_versions (table_name, version, changed_at) VALUES ('{$table}', 1, strftime('%Y-%m-%d %H:%M:%f', 'now')) ON CONFLICT(table_name) DO UPDATE SET version = version + 1, changed_at = excluded.changed_at; END";
        }

        DB::unprepared($sql);
    }
}
