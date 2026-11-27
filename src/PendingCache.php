<?php

namespace Cyberwizard\CacheUntilChanged;

use Closure;
use DateInterval;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Date;
use LogicException;

/**
 * One cached result and the tables it depends on.
 *
 * Immutable: every method returns a copy, so a builder kept in a property or
 * static (and so shared across Octane requests) is never changed by a later
 * call. The cache, database and config are resolved from the current
 * container when the result is read, never captured, so an Octane worker
 * always uses the request's own instances.
 */
final class PendingCache
{
    private const HIT = 'v';

    /**
     * @param  array<string, array{column: ?string, query: ?Closure}>  $sources
     * @param  array<string, mixed>|null  $scope
     * @param  array{0: string, 1: list<mixed>}|null  $key
     */
    public function __construct(
        private readonly array $sources = [],
        private readonly ?array $scope = null,
        private readonly ?array $key = null,
        private readonly DateTimeInterface|DateInterval|int|null $ttl = null,
        private readonly ?string $store = null,
        private readonly ?string $connection = null,
        private readonly ?int $graceSeconds = null,
        private readonly ?int $lockSeconds = null,
        private readonly ?int $checkEverySeconds = null,
        private readonly bool $versioned = false,
    ) {}

    /**
     * Tables whose rows the result depends on. Pass 'table' to use the
     * configured column, or ['table' => 'changed_at'] to name one.
     *
     * @param  string|array<int|string, string>  ...$tables
     */
    public function watch(string|array ...$tables): self
    {
        $sources = $this->sources;

        foreach ($tables as $table) {
            foreach ((array) $table as $name => $column) {
                is_int($name)
                    ? $sources[$column] = ['column' => null, 'query' => null]
                    : $sources[$name] = ['column' => $column, 'query' => null];
            }
        }

        return $this->with(sources: $sources);
    }

    /**
     * A table that needs its own query, such as a join to reach the scope.
     * The closure receives a query on $table and the scope value, and may
     * return a new query. The scope is not applied to it automatically.
     */
    public function watchQuery(string $table, Closure $query, ?string $column = null): self
    {
        return $this->with(sources: [...$this->sources, $table => ['column' => $column, 'query' => $query]]);
    }

    /**
     * Limits every table passed to watch() to rows where $column = $value.
     */
    public function scope(string|array $column, mixed $value = null): self
    {
        $scopes = is_array($column) ? $column : [$column => $value];

        if ($scopes === []) {
            throw new LogicException('At least one scope column is required.');
        }

        foreach ($scopes as $name => $scopeValue) {
            if (! is_string($name) || ! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
                throw new LogicException('Scope columns must be valid column names.');
            }

            if (! is_string($scopeValue) && ! is_int($scopeValue) && ! is_bool($scopeValue) && $scopeValue !== null) {
                throw new LogicException('Scope values must be strings, integers, booleans or null.');
            }
        }

        ksort($scopes);

        return $this->with(scope: $scopes);
    }

    /**
     * Names the result. Everything in $parts (filters, page, user, day) goes
     * into the key, so each combination is cached on its own.
     */
    public function key(string $name, mixed ...$parts): self
    {
        return $this->with(key: [$name, array_values($parts)]);
    }

    public function ttl(DateTimeInterface|DateInterval|int $ttl): self
    {
        return $this->with(ttl: $ttl);
    }

    public function store(?string $store): self
    {
        return $this->with(store: $store);
    }

    public function connection(?string $connection): self
    {
        return $this->with(connection: $connection);
    }

    public function grace(int $seconds): self
    {
        return $this->with(graceSeconds: max(0, $seconds));
    }

    /**
     * Lets one request compute a missing result while the others wait for
     * it, instead of all computing it at once. Needs a store with locks.
     */
    public function withoutOverlapping(int $seconds = 10): self
    {
        return $this->with(lockSeconds: max(1, $seconds));
    }

    /**
     * Reuses a fingerprint for this many seconds instead of querying it on
     * every read, for results read many times a second. A change can then
     * take up to this long to show.
     */
    public function checkEvery(int $seconds): self
    {
        return $this->with(checkEverySeconds: max(0, $seconds));
    }

    /**
     * Uses database-maintained table versions instead of scanning watched rows.
     * Install triggers for every watched table with the package Artisan command.
     */
    public function versioned(): self
    {
        return $this->with(versioned: true);
    }

    public function fingerprint(): Fingerprint
    {
        if ($this->sources === []) {
            throw new LogicException('Watch at least one table before reading a fingerprint.');
        }

        $seconds = $this->checkEverySeconds ?? (int) $this->config('check_every', 0);

        if ($seconds <= 0) {
            return Fingerprint::fromRows($this->fingerprintRows());
        }

        return Fingerprint::fromRows($this->cache()->remember(
            $this->fingerprintKey(),
            $seconds,
            fn (): array => $this->fingerprintRows(),
        ));
    }

    /**
     * @return list<array{n: mixed, m: mixed}>
     */
    private function fingerprintRows(): array
    {
        $db = $this->db();

        if ($this->versioned) {
            $scopeKey = $this->scope === null ? '*' : $this->scopeKey();
            $scopeDefinitionKey = $this->scope === null ? null : $this->scopeDefinitionKey();
            $scopeKeys = $this->scope === null ? ['*'] : ['*', $scopeKey, $scopeDefinitionKey];
            $tables = array_keys($this->sources);
            $versionQuery = $db->table('cache_until_changed_versions')->whereIn('table_name', $tables);

            if ($this->scope === null) {
                $versionQuery->where('scope_key', '*');
            } else {
                $versionQuery->where(function ($query) use ($scopeKeys): void {
                    $query->whereIn('scope_key', $scopeKeys)->orWhere('scope_key', 'like', '@scope:%');
                });
            }

            $rows = $versionQuery
                ->get(['table_name', 'scope_key', 'version', 'changed_at'])
                ->keyBy(fn (object $row): string => $row->table_name.'|'.$row->scope_key);
            $definitions = $this->scope === null
                ? collect()
                : $rows->filter(fn (object $row): bool => str_starts_with($row->scope_key, '@scope:'))
                    ->keyBy('table_name')
                    ->map(fn (object $row): string => $row->scope_key);
            $scopedTables = [];

            foreach ($tables as $table) {
                $definition = $definitions->get($table);

                if ($this->scope === null || $this->sources[$table]['query'] !== null || $definition === null) {
                    $scopedTables[$table] = false;

                    continue;
                }

                if ($definition !== $scopeDefinitionKey) {
                    throw new LogicException("Scoped version definition for [{$table}] does not match the requested scope columns. Reinstall triggers with the matching --scope columns.");
                }

                $scopedTables[$table] = true;
            }

            $missing = array_filter($tables, function (string $table) use ($rows, $scopedTables, $scopeDefinitionKey): bool {
                return ! $rows->has($table.'|*') || ($scopedTables[$table] && ! $rows->has($table.'|'.$scopeDefinitionKey));
            });

            if ($missing !== []) {
                throw new LogicException('Version tracking is not installed for: '.implode(', ', $missing).'. Run cache-until-changed:install-triggers.');
            }

            return collect($tables)
                ->map(function (string $table) use ($rows, $scopeKey, $scopedTables): array {
                    $tableScopeKey = $scopedTables[$table] ? $scopeKey : '*';
                    $row = $rows->get($table.'|'.$tableScopeKey);

                    return [
                        'n' => $row?->version ?? 0,
                        'm' => $row?->changed_at,
                    ];
                })
                ->all();
        }
        $union = null;
        $index = 0;

        foreach ($this->sources as $table => $source) {
            $query = $db->table($table);

            if ($source['query'] !== null) {
                $query = ($source['query'])($query, $this->scopeValue()) ?? $query;
            } elseif ($this->scope !== null) {
                foreach ($this->scope as $column => $value) {
                    $query->where($column, $value);
                }
            }

            $column = $source['column'] ?? ($source['query'] !== null ? $table.'.' : '').$this->config('column', 'updated_at');
            $query->select($db->raw($index.' as s, COUNT(*) as n, MAX('.$query->getGrammar()->wrap($column).') as m'));

            $union === null ? $union = $query : $union->unionAll($query);
            $index++;
        }

        return collect($union->get())
            ->sortBy(fn (object $row): int => (int) $row->s)
            ->map(fn (object $row): array => ['n' => $row->n, 'm' => $row->m])
            ->values()
            ->all();
    }

    /**
     * Query sources are identified by table name, so the result's name is
     * part of the key: two results watching the same table through different
     * queries never share a fingerprint.
     */
    private function scopeValue(): mixed
    {
        if ($this->scope === null) {
            return null;
        }

        return count($this->scope) === 1 ? array_values($this->scope)[0] : $this->scope;
    }

    private function scopeDefinitionKey(): string
    {
        $raw = collect($this->scope)->keys()->map(fn (string $column): string => strlen($column).':'.$column)->implode('');

        return '@scope:'.strtoupper(bin2hex($raw));
    }

    private function scopeKey(): string
    {
        $raw = collect($this->scope)->map(function (mixed $value, string $column): string {
            $columnPart = strlen($column).':'.$column;

            if ($value === null) {
                return $columnPart.'-1:';
            }

            $value = is_bool($value) ? ($value ? '1' : '0') : (string) $value;

            return $columnPart.strlen($value).':'.$value;
        })->implode('');

        if (strlen($raw) > 256) {
            throw new LogicException('The combined scope key cannot exceed 256 bytes.');
        }

        return strtoupper(bin2hex($raw));
    }

    private function fingerprintKey(): string
    {
        $sources = array_map(fn (array $source): array => [$source['column'], $source['query'] !== null], $this->sources);

        return implode(':', [
            $this->config('prefix', 'cache-until-changed'),
            'fingerprint',
            md5(serialize([$this->key[0] ?? null, $this->connection ?? $this->config('connection'), $this->scope, $sources])),
        ]);
    }

    /**
     * The cached result while none of the watched rows changed since it was
     * stored; otherwise $callback's result, which is then cached.
     */
    public function remember(Closure $callback): mixed
    {
        if ($this->key === null) {
            throw new LogicException('Name the result with key() before remember().');
        }

        $fingerprint = $this->fingerprint();

        if ($fingerprint->changedWithin($this->graceSeconds ?? (int) $this->config('grace_seconds', 1), Date::now())) {
            return $callback();
        }

        $cache = $this->cache();
        $key = $this->cacheKey($fingerprint);

        if (($hit = $this->read($cache, $key)) !== null) {
            return $hit[self::HIT];
        }

        if ($this->lockSeconds === null || ! $cache->getStore() instanceof LockProvider) {
            return $this->compute($cache, $key, $callback);
        }

        try {
            return $cache->getStore()->lock($key.':lock', $this->lockSeconds)->block(
                $this->lockSeconds,
                fn (): mixed => ($hit = $this->read($cache, $key)) !== null ? $hit[self::HIT] : $this->compute($cache, $key, $callback),
            );
        } catch (LockTimeoutException) {
            return $callback();
        }
    }

    public function cacheKey(?Fingerprint $fingerprint = null): string
    {
        if ($this->key === null) {
            throw new LogicException('Name the result with key() first.');
        }

        return implode(':', [
            $this->config('prefix', 'cache-until-changed'),
            $this->key[0],
            md5(serialize($this->key[1])),
            ($fingerprint ?? $this->fingerprint())->hash,
        ]);
    }

    /**
     * @return array{v: mixed}|null
     */
    private function read(Repository $cache, string $key): ?array
    {
        $stored = $cache->get($key);

        return is_array($stored) && array_key_exists(self::HIT, $stored) ? $stored : null;
    }

    private function compute(Repository $cache, string $key, Closure $callback): mixed
    {
        $value = $callback();
        $cache->put($key, [self::HIT => $value], $this->ttl ?? (int) $this->config('ttl', 86400));

        return $value;
    }

    private function cache(): Repository
    {
        return Container::getInstance()->make('cache')->store($this->store ?? $this->config('store'));
    }

    private function db(): ConnectionInterface
    {
        return Container::getInstance()->make('db')->connection($this->connection ?? $this->config('connection'));
    }

    private function config(string $key, mixed $default = null): mixed
    {
        return Container::getInstance()->make('config')->get('cache-until-changed.'.$key, $default);
    }

    private function with(mixed ...$changes): self
    {
        return new self(...[...get_object_vars($this), ...$changes]);
    }
}
