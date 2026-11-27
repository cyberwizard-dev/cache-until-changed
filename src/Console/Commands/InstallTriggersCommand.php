<?php

namespace Cyberwizard\CacheUntilChanged\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;

class InstallTriggersCommand extends Command
{
    protected $signature = 'cache-until-changed:install-triggers {tables?* : Tables to track; defaults to configured versioned_tables} {--scope= : Comma-separated scope columns to track on every selected table}';

    protected $description = 'Install database triggers for global and scoped version-based cache invalidation';

    public function handle(): int
    {
        if (! Schema::hasTable('cache_until_changed_versions') || ! Schema::hasColumn('cache_until_changed_versions', 'scope_key')) {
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

        $optionScopes = $this->option('scope');
        $optionScopes = is_string($optionScopes) && trim($optionScopes) !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $optionScopes))))
            : null;

        try {
            foreach ($tables as $table) {
                if (! is_string($table) || ! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table)) {
                    throw new InvalidArgumentException('Invalid table name: '.(string) $table);
                }

                if (! Schema::hasTable($table)) {
                    throw new InvalidArgumentException("Table [{$table}] does not exist.");
                }

                $scopes = $optionScopes ?? config("cache-until-changed.scoped_tables.{$table}", []);
                $scopes = array_values(array_unique($scopes));
                sort($scopes);

                foreach ($scopes as $column) {
                    if (! is_string($column) || ! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $column) || ! Schema::hasColumn($table, $column)) {
                        throw new InvalidArgumentException("Invalid scope column [{$column}] for table [{$table}].");
                    }
                }

                DB::table('cache_until_changed_versions')->insertOrIgnore([
                    'table_name' => $table,
                    'scope_key' => '*',
                    'version' => 0,
                    'changed_at' => null,
                ]);

                $definitionRaw = collect($scopes)->map(fn (string $column): string => strlen($column).':'.$column)->implode('');
                $definitionKey = $scopes === [] ? null : '@scope:'.strtoupper(bin2hex($definitionRaw));
                $existingDefinitions = DB::table('cache_until_changed_versions')
                    ->where('table_name', $table)
                    ->where('scope_key', 'like', '@scope:%')
                    ->pluck('scope_key')
                    ->all();

                if (array_diff($existingDefinitions, $definitionKey === null ? [] : [$definitionKey]) !== []) {
                    throw new InvalidArgumentException("Scoped trigger columns for [{$table}] differ from the previously installed definition. Keep the existing columns or clear the package's scoped cache/version data before reinstalling with a new scope.");
                }

                foreach (['insert', 'update', 'delete'] as $event) {
                    $name = $this->triggerName($table, $event);
                    $this->dropTrigger($driver, $name);
                    $this->createTrigger($driver, $table, $event, $name, $scopes);
                }

                if ($scopes !== []) {
                    $this->seedExistingScopes($driver, $table, $scopes);
                }

                if ($definitionKey !== null) {
                    DB::table('cache_until_changed_versions')->insertOrIgnore([
                        'table_name' => $table,
                        'scope_key' => $definitionKey,
                        'version' => 0,
                        'changed_at' => null,
                    ]);
                }

                $scopeLabel = $scopes === [] ? 'global only' : 'global + '.implode(', ', $scopes);
                $this->info("Installed change tracking for {$table} ({$scopeLabel}).");
            }
        } catch (\Illuminate\Database\QueryException $e) {
            if (str_contains($e->getMessage(), '1419') || str_contains($e->getMessage(), 'log_bin_trust_function_creators')) {
                $this->newLine();
                $this->error('MySQL binary logging is enabled and requires either SUPER privileges or log_bin_trust_function_creators = 1 to create triggers.');
                $this->line('To enable trigger creation on your MySQL server, execute this once as root:');
                $this->comment('    SET GLOBAL log_bin_trust_function_creators = 1;');
                $this->line('Or add log_bin_trust_function_creators=1 to your MySQL configuration (my.cnf).');
                $this->newLine();
                $this->line('Alternatively, use the aggregate strategy by omitting ->versioned().');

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
        $quoted = $driver === 'mysql' ? '`'.$name.'`' : '"'.$name.'"';
        DB::unprepared('DROP TRIGGER IF EXISTS '.$quoted);
    }

    private function createTrigger(string $driver, string $table, string $event, string $name, array $scopes): void
    {
        $quotedTable = $driver === 'mysql' ? '`'.$table.'`' : '"'.$table.'"';
        $quotedTrigger = $driver === 'mysql' ? '`'.$name.'`' : '"'.$name.'"';
        $eventName = strtoupper($event);
        $global = $this->incrementSql($driver, $table, $this->quote('*'));

        if ($scopes === []) {
            $body = $global;
        } elseif ($event === 'insert') {
            $body = $global.' '.$this->incrementSql($driver, $table, $this->scopeExpression($driver, $scopes, 'NEW'));
        } elseif ($event === 'delete') {
            $body = $global.' '.$this->incrementSql($driver, $table, $this->scopeExpression($driver, $scopes, 'OLD'));
        } elseif ($driver === 'mysql') {
            $old = $this->scopeExpression($driver, $scopes, 'OLD');
            $new = $this->scopeExpression($driver, $scopes, 'NEW');
            $body = $global.' '.$this->incrementSql($driver, $table, $old).' IF NOT ('.$old.' <=> '.$new.') THEN '.$this->incrementSql($driver, $table, $new).' END IF;';
        } else {
            $old = $this->scopeExpression($driver, $scopes, 'OLD');
            $new = $this->scopeExpression($driver, $scopes, 'NEW');
            $body = $global.' '.$this->incrementSql($driver, $table, $old).' INSERT INTO cache_until_changed_versions (table_name, scope_key, version, changed_at) SELECT '.$this->quote($table).', '.$new.', 1, strftime(\'%Y-%m-%d %H:%M:%f\', \'now\') WHERE '.$old.' IS NOT '.$new.' ON CONFLICT(table_name, scope_key) DO UPDATE SET version = version + 1, changed_at = excluded.changed_at;';
        }

        $sql = $driver === 'mysql'
            ? "CREATE TRIGGER {$quotedTrigger} AFTER {$eventName} ON {$quotedTable} FOR EACH ROW BEGIN {$body} END"
            : "CREATE TRIGGER {$quotedTrigger} AFTER {$eventName} ON {$quotedTable} BEGIN {$body} END";

        DB::unprepared($sql);
    }

    private function incrementSql(string $driver, string $table, string $scopeExpression): string
    {
        $tableValue = $this->quote($table);

        if ($driver === 'mysql') {
            return "INSERT INTO cache_until_changed_versions (table_name, scope_key, version, changed_at) VALUES ({$tableValue}, {$scopeExpression}, 1, CURRENT_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE version = version + 1, changed_at = CURRENT_TIMESTAMP(6);";
        }

        return "INSERT INTO cache_until_changed_versions (table_name, scope_key, version, changed_at) VALUES ({$tableValue}, {$scopeExpression}, 1, strftime('%Y-%m-%d %H:%M:%f', 'now')) ON CONFLICT(table_name, scope_key) DO UPDATE SET version = version + 1, changed_at = excluded.changed_at;";
    }

    private function scopeExpression(string $driver, array $columns, string $row): string
    {
        $parts = [];

        foreach ($columns as $column) {
            $quoted = $driver === 'mysql' ? '`'.$column.'`' : '"'.$column.'"';
            $reference = $row.'.'.$quoted;

            $columnPart = strlen($column).':'.$column;
            $columnLiteral = $this->quote($columnPart);

            $parts[] = $driver === 'mysql'
                ? "CONCAT({$columnLiteral}, IF({$reference} IS NULL, '-1:', CONCAT(OCTET_LENGTH(CAST({$reference} AS CHAR)), ':', CAST({$reference} AS CHAR))))"
                : "({$columnLiteral} || CASE WHEN {$reference} IS NULL THEN '-1:' ELSE length(CAST({$reference} AS BLOB)) || ':' || CAST({$reference} AS TEXT) END)";
        }

        return $driver === 'mysql'
            ? 'HEX(CONCAT('.implode(', ', $parts).'))'
            : 'hex(CAST(('.implode(' || ', $parts).') AS BLOB))';
    }

    private function seedExistingScopes(string $driver, string $table, array $columns): void
    {
        $quotedColumns = array_map(fn (string $column): string => $driver === 'mysql' ? '`'.$column.'`' : '"'.$column.'"', $columns);
        $expression = $this->scopeExpression($driver, $columns, 'seed_row');
        $tableValue = $this->quote($table);

        if ($driver === 'mysql') {
            $sql = "INSERT IGNORE INTO cache_until_changed_versions (table_name, scope_key, version, changed_at) SELECT {$tableValue}, {$expression}, 0, NULL FROM `{$table}` AS seed_row GROUP BY ".implode(', ', $quotedColumns);
        } else {
            $sql = "INSERT OR IGNORE INTO cache_until_changed_versions (table_name, scope_key, version, changed_at) SELECT {$tableValue}, {$expression}, 0, NULL FROM \"{$table}\" AS seed_row GROUP BY ".implode(', ', $quotedColumns);
        }

        DB::statement($sql);
    }

    private function quote(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }
}
