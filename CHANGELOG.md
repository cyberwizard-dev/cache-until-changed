# Changelog

## [1.3.2] - 2026-11-27

- Combined global versions, scoped versions and scope definitions into one indexed lookup for all watched tables.

## [1.3.1] - 2026-11-27

- Scoped versioning now falls back to global counters for watched tables without matching scoped triggers, supporting mixed tenant/shared dependencies.
- Detects conflicting installed scope definitions and adds regression coverage for mixed scoped/global watches.

## [1.3.0] - 2026-11-27

- Added scoped version counters for tenant and compound-scope cache invalidation.
- Added trigger support for scoped inserts, updates, deletes and rows moving between scopes.
- Preserved global version counters for backward compatibility.
- Added an upgrade migration for existing version tables and expanded scoped-version tests.

## [1.2.0] - 2026-11-27

- Added opt-in `versioned()` fingerprints backed by database-maintained table versions.
- Added a migration for the version table and an Artisan command to install MySQL/MariaDB and SQLite triggers.
- Version validation now checks all watched tables with one compact indexed lookup and detects inserts, updates, deletes and bulk SQL.
- Triggers increment versions for every affected row to guarantee that rapid writes are never missed.
- Preserved the existing aggregate fingerprint as the default and fallback strategy.


## [1.1.0] - 2026-11-17

- `checkEvery($seconds)` and the `check_every` config: reuse a fingerprint for a
  few seconds instead of querying it on every read.

## [1.0.0] - 2026-11-17

- First release: `watch()`, `watchQuery()`, `scope()`, `key()`, `remember()`,
  `fingerprint()`, `withoutOverlapping()`, same-second grace window, Octane-safe
  stateless singleton and immutable builders.
