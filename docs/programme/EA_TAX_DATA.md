# Dot.Finance: tax data that goes out of date (EA-8, M-06)

Dot.Finance does not file with SARS. It prepares, and a person files. But its estimates and deadlines are only as current as the tables behind them,
and those are **data**, not code: each rate, band table, threshold and filing date is a row in `tax_rules` or `tax_rates`, with the dates it is valid
for, its source and how sure we are. Rows are never edited or deleted: a new version is a new row and the old one is closed with `valid_to`.

## What the watch says today

`php artisan finance:tax:rules-watch` lists every rule or rate that ends within 120 days (or has ended) with no successor, and exits with an error when it
finds any. The Tax page shows the same list to a person who can manage tax. At the time of writing, from the seed data:

| Table | Ends | What stops |
| --- | --- | --- |
| Personal income-tax bands and rebates, 2026/27 | 28 Feb 2027 | The personal estimate for any later tax year |
| Small-business-corporation bands and the 27% company rate | 31 Mar 2027 | Company tax estimates after that date |
| ITR12 filing season (the tax year ended Feb 2026) | one season only | No ITR12 deadline for any other year, until its dates are loaded |

Also missing: the **prior** personal-tax year for the current filing season (so a return for the year just ended cannot be estimated with its own tables).

## What changed in EA-8

- The ITR12 season is no longer looked up for one year written into the code. The generator asks for each tax year around today (last, this and next), so
  **a filing season loaded as a rule is picked up with no code change**, and a year with no rule on record is skipped and said so.
- The watch (`TaxRuleWatch`, the command, the Tax page notice) tells you before a calculation stops.

## What a tax practitioner must confirm, then someone loads as data

I have not entered figures that nobody has confirmed. To load a year, a practitioner confirms each of these against the SARS source and the Budget Tax Guide;
then it is added as a seeder row (see `database/seeders/TaxRulesSeeder.php` and `TaxModuleRulesSeeder.php` for the shape: key, value, `valid_from`,
`valid_to`, source URL, source reference, confidence, legal status):

1. Personal income-tax bands, rebates, thresholds and the medical credit for the **prior** year and the **next** year.
2. The small-business-corporation bands and the company rate for the year after 31 March 2027.
3. The ITR12 filing-season dates (non-provisional, and provisional and trusts) for each season, with `qualifier` set to the year the tax year ends in
   (for the year ended 28 February 2027 the qualifier is `2027`).
4. Anything the watch lists.

Close the old version's `valid_to` only when the successor starts the day after; the append-only guard refuses overlapping versions.
