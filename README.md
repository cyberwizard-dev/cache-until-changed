# Cache Until Changed

Cache expensive Laravel results until the database rows they depend on change. The package supports two fingerprint strategies: a portable aggregate strategy and a fast, database-triggered version strategy.

- No Eloquent observers or model events are required.
- Query-builder writes, raw SQL, bulk updates, imports and writes from other applications can invalidate results.
- Immutable builders are safe to reuse in Laravel Octane workers.
- Existing installations keep the aggregate strategy unless `versioned()` is explicitly enabled.

## Requirements

- PHP 8.2+
- Laravel 11, 12 or 13
- MySQL/MariaDB or SQLite for trigger-based version tracking

## Installation

```bash
composer require cyberwizard/cache-until-changed
php artisan vendor:publish --tag=cache-until-changed-config
```

The config publish is optional. The package works with its defaults without publishing it.

## Basic usage

```php
use Cyberwizard\CacheUntilChanged\Facades\CacheUntilChanged;

$report = CacheUntilChanged::watch('attendance', 'leave', 'shifts')
    ->scope('business_id', $businessId)
    ->key('monthly-report', $businessId, $month, $year, $filters)
    ->ttl(now()->addDay())
    ->remember(fn () => $this->buildReport($businessId, $month, $year, $filters));
```

The callback runs when no matching cached result exists or when the watched fingerprint changes. The result is then cached against that fingerprint.

## Fingerprint strategies

### Aggregate strategy (default)

The default strategy runs one `UNION ALL` query with a `COUNT(*)` and `MAX(updated_at)` aggregate for each watched table. Inserts and deletes change the count; updates and soft deletes change the timestamp.

This strategy requires no migration or database triggers. Its cost grows with the number of rows in the watched scope, so it is best for small and medium tables or infrequently checked results.

### Version strategy (recommended for large or frequently checked tables)

The version strategy replaces watched-table aggregates with one indexed lookup in a compact `cache_until_changed_versions` table. Database triggers increment a global table version whenever a row is inserted, updated or deleted. The watched tables are not scanned during cache validation. Scoped version counters can additionally isolate changes by tenant, organisation, branch or another application-defined dimension.

Run the migration (migrations load automatically, or you can publish them if you want to customize them):

```bash
php artisan migrate
```

Install triggers for the tables used by versioned cache definitions:

```bash
php artisan cache-until-changed:install-triggers attendance leave shifts

# Install global + business-scoped counters
php artisan cache-until-changed:install-triggers activity_logs attendance kiosk_devices settings --scope=business_id
```

Alternatively, set `versioned_tables` in `config/cache-until-changed.php` and run the command without table arguments:

```php
'versioned_tables' => [
    'attendance',
    'leave',
    'shifts',
],
'scoped_tables' => [
    'activity_logs' => ['business_id'],
    'attendance' => ['business_id'],
    'kiosk_devices' => ['business_id'],
    'settings' => ['business_id'],
],
```

Opt in on each cache definition:

```php
$report = CacheUntilChanged::watch('attendance', 'leave', 'shifts')
    ->scope('business_id', $businessId)
    ->key('monthly-report', $businessId, $month, $year, $filters)
    ->versioned()
    ->ttl(now()->addDay())
    ->remember(fn () => $this->buildReport($businessId, $month, $year, $filters));
```

**Important behaviour and trade-offs:**

- Global version counters remain table-wide for backward compatibility. Scoped counters are isolated by the scope columns and values supplied to `scope()`.
- To install scoped counters, pass the same scope columns to the installer for every selected table, or configure them under `scoped_tables`. For example, `--scope=tenant_id,branch_id` installs a compound scope. The installer creates both global and scoped counters, so existing global consumers continue to work.
- The installer seeds scope counters for existing distinct scope combinations. New combinations are created automatically by triggers.
- Triggers run for every affected row. A bulk update affecting 10,000 rows increments the version 10,000 times. This preserves correctness even when multiple statements execute within the same timestamp precision. The trigger adds write-side work and a small amount of contention on the version row for heavily written tables.
- Trigger changes participate in the same database transaction as the original write. A rollback also rolls back the version increment. Updates that move a row between scope combinations increment both the old and new scope counters.
- Install triggers on the same database connection used by the versioned cache definition. The Artisan command uses the application's default connection.
- The installer supports MySQL/MariaDB and SQLite. Other drivers can continue using the aggregate strategy.
- Re-running the installer with the same scope definition safely replaces the package's triggers. Changing a table's installed scope columns requires clearing its scoped version/cache data before reinstalling; the command refuses a mismatched definition rather than silently leaving stale scoped caches.
- Do not drop or truncate the version table while versioned caches are in use. If it is rebuilt, reinstall triggers and allow existing result entries to expire or clear the relevant cache store.

## Watching tables

Use the configured timestamp column:

```php
CacheUntilChanged::watch('attendance', 'leave');
```

Override the timestamp column for a table:

```php
CacheUntilChanged::watch(['events' => 'modified_at']);
```

`scope()` adds one or more `where($column, $value)` constraints to every table passed to `watch()`. Pass a single column/value pair or an associative array for compound scopes. The scope columns should be indexed for the aggregate strategy. For versioned tracking, install triggers for the same scope columns, for example `php artisan cache-until-changed:install-triggers activity_logs --scope=business_id`. Scope values must be strings, integers, booleans or null. Use the same scalar representation as the corresponding database column. The encoded combination of scope columns and values must fit within 256 bytes.

## Tables that need a join

Use `watchQuery()` when the table does not contain the scope column:

```php
CacheUntilChanged::watchQuery('users', fn ($query, $businessId) => $query
        ->join('business_user', 'business_user.user_id', '=', 'users.id')
        ->where('business_user.business_id', $businessId))
    ->watch('attendance', 'business_user')
    ->scope('business_id', $businessId)
    ->key('employees', $filters)
    ->remember(fn () => $this->buildEmployeeList($businessId, $filters));
```

The query closure receives a query builder for the named table and the scope value. For compound scopes it receives an associative array of column/value pairs. The scope is not automatically applied to a `watchQuery()` source. The timestamp column is qualified with the source table unless explicitly overridden.

With `versioned()`, triggers track the named tables themselves. The query closure is not run for version validation. Without `scope()`, changes anywhere in each watched table invalidate the result. With `scope()`, a watched table uses a scoped counter when matching scoped triggers are installed for that table; otherwise it safely falls back to that table’s global counter. This allows one cache to watch tenant-owned tables alongside shared tables such as `users`. A `watchQuery()` source remains globally versioned because its join predicate cannot be inferred by database triggers; install global triggers for that source and scoped triggers for directly scoped tables.

## Cache keys

`key($name, ...$parts)` identifies the result. Include every input that changes the callback result, such as tenant, user, filters, pagination, reporting period and the current date for date-relative calculations.

## Options

| Method | Purpose |
| --- | --- |
| `ttl($seconds)` | Upper bound on result lifetime; also reclaims old entries after fingerprints change. Accepts seconds, a `DateInterval` or a date/time value. |
| `store('redis')` | Cache store for result and fingerprint entries. |
| `connection('mysql')` | Database connection used to read fingerprints. |
| `grace(1)` | Bypass storing/serving a result when the latest detected change is within this many seconds. |
| `withoutOverlapping(10)` | Use a cache lock so one request computes a missing result while concurrent requests wait. Requires a lock-capable cache store. |
| `checkEvery(5)` | Reuse a fingerprint for this many seconds. A database change can take up to this long to be detected. |
| `versioned()` | Use the trigger-maintained version table instead of watched-table aggregates. Requires the migration and triggers. Respects `scope()` when matching scoped triggers are installed. |
| `scope('tenant_id', $id)` | Isolate fingerprints to a scope. Accepts one column/value pair or an associative array of multiple columns. |
| `fingerprint()` | Return the `Fingerprint` value (hash, per-table values and latest change) without reading or writing the result cache. |

`null` and `false` callback results are cached like other values.

## Laravel Octane

The package is designed to avoid request state leaking between Octane requests:

- The registered `CacheUntilChanged` singleton has no mutable properties.
- Builders are immutable; each method returns a new builder.
- Cache, database and configuration services are resolved when the result is read, not captured when the singleton is created.

Keep request-specific scope and key values at the call site rather than storing them in long-lived singletons or static properties.

## Performance guidance

| Workload | Suggested strategy |
| --- | --- |
| Small tables and occasional reads | Default aggregate strategy |
| Large tables or frequent polling | `versioned()` |
| Frequently repeated reads where a short delay is acceptable | Add `checkEvery(5)` |
| Expensive concurrent cache misses | Add `withoutOverlapping(10)` |

The aggregate strategy's `COUNT(*)` can visit every row in the selected scope. Index the scope column and timestamp column together where the database query plan benefits from it, for example `(business_id, updated_at)`.

The version strategy validates all watched tables with one indexed lookup that retrieves the required global counters, matching scoped counters and installed scope definitions together; it does not scan the watched rows or issue a separate version query per table. For a scoped cache, tables with matching scoped triggers use tenant-isolated counters, while tables without matching scoped triggers safely use their global counters. This supports mixed dependencies such as tenant-owned attendance records plus shared users or settings tables. Global counters retain table-wide invalidation. Triggers add write-side work and a small amount of contention on the relevant global and scoped version rows. Benchmark both strategies against your application's read/write pattern before enabling version tracking on extremely write-heavy tables.

## Testing

```bash
composer test
```

## License

MIT
