# EA-2: SQLite in production, measured

Measured on 2026-12-02 on a developer laptop (PHP 8.5, SQLite 3.54, local disk), not on the production host. Timings are good to
about 20 per cent; query counts are exact. Production host speed was not measured (owner item).

## Fixture

`tests/Support/Perf/seed.php` now also runs on SQLite (a throwaway file whose path contains `perf`; foreign keys off while it bulk
inserts). Scaled to about a fifth of the R-44 ledger: 46,434 cash rows, 57,477 journal entries, 126,046 journal lines, 5,533 invoices,
5,519 bills, 9,290 payments, 1,205 parties, four bank statements (17,856 lines). The "credit-heavy" variant adds 400 customers who each hold one
unapplied credit note (an invoice paid in full, then credited), the shape that triggered the N+1 in the audit.

"Before" is `main` with the old connection settings on a database that never had the new triggers. "After" is this branch on a copy of
the same data with the migration applied. Pages are requested through the real HTTP kernel by `tests/Perf/PagesPerfTest.php`
(`PERF=1`, cold then warm).

## Heaviest pages, warm (ms, queries): before > after

| Page | Normal data | Credit-heavy data |
|---|---|---|
| dashboard | 844 ms, 151 q > 868 ms, 153 q | 993 ms, **551 q** > 965 ms, **153 q** |
| planning: cash | 778 ms, 73 q > 693 ms, 74 q | 781 ms, **473 q** > 737 ms, **74 q** |
| sales: receivables | 274 ms, 53 q > 273 ms, 50 q | 431 ms, **483 q** > 349 ms, **50 q** |
| report: ageing receivables | 411 ms, 41 q > 422 ms, 42 q | 490 ms, **441 q** > 465 ms, **42 q** |
| sales: customers | 66 ms, 30 q > 67 ms, 31 q | 85 ms, **60 q** > 93 ms, **31 q** |
| report: ageing payables, purchases AP | about 500 ms, unchanged | unchanged |

Query counts are now flat in the number of customers holding credit (a test pins this). SQLite runs a query in well under a millisecond
here, so the saved queries show up as fewer round trips rather than seconds; on a slower disk or a busier host each saved query is a
saved wait. The receivables credit list is capped at 100 rows (`SALES_CREDIT_LIST_CAP`), the totals still count every credit.

Not changed: the ageing payables, payables (AP) and dashboard pages cost about 500 to 850 ms on this data because of the work they
do, not because of N+1; they are left for a later phase.

## Concurrency: 4 writers and 2 readers, one SQLite file

Each writer drafts and issues an invoice (the credit-limit check reads the customer's open items inside the issue transaction); each
reader builds the receivables ageing. Four writers x 25 invoices, two readers x 10 ageing runs, started together.

| Settings | Writes that succeeded | "database is locked" |
|---|---|---|
| Before (journal delete, DEFERRED, no tuned timeout) | 20 of 100 | 80 of 100 (0 of 20 reads) |
| After (WAL, busy_timeout 15 s, IMMEDIATE, synchronous NORMAL) | 100 of 100, three repeat runs also 300 of 300 | 0 |

After: slowest single write 0.9 s, median 10 to 22 ms; the database passes `PRAGMA integrity_check`. The same difference shows in the
test suite (`SqliteProductionTest`), which fails under the old settings and passes under the new.

## What the lock policy means

- IMMEDIATE transactions take the write lock when they begin, so a transaction that reads and then writes can no longer fail halfway
  with "database is locked". The cost is that a write transaction holds the lock for its whole length; none of the audited write
  transactions does a ledger-wide scan (the new guards read only the lines of the one entry being written).
- WAL keeps readers out of the writer's way. Backups must copy the database with its `-wal` file or checkpoint first
  (`PRAGMA wal_checkpoint(TRUNCATE)`), which EA-6 must cover in the backup runbook.
