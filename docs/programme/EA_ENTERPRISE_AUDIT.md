# Enterprise readiness audit: Phase 1 baseline and remediation plan (Dot.Finance)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26).
- Run on Dot.Finance on 2026-12-01 (EA-0).
- The structure follows InfoDot R-72 (`InfoDot/docs/programme/R72_ENTERPRISE_AUDIT.md`) and the Dot.Files and Dot.Design EA runs. Every finding here was measured afresh.

**What was audited:** `main` at `961961d`.
- `gh repo view` confirms `main` is the default branch.
- `961961d` is also what production runs: deploy run 46034691261 (2026-11-27) logged `Deployed: 961961d`. Every deploy step passed; only the last step, the app-folder probe, went red (see O-13).
- Live site: `https://finance.infodot.co.za`.
- Deploys are manual only (`deploy.yml`, `workflow_dispatch` with a typed confirm), so merging does not deploy.

**Extra weight.** Dot.Finance holds accounting, tax, bank and money data. As the owner asked, this audit gave extra weight to:
- tenant isolation;
- the integrity of money calculations (rounding, currency, double-entry balance);
- audit trails;
- protection of imported bank data and tax records.

**Method:**
- Four read-only audits in parallel:
  - security, tenancy and privacy;
  - money integrity, functional correctness and code quality;
  - email, notifications, cron, operations and CI;
  - a rendered UX, accessibility and performance pass.
- Every High was then re-checked against the code by the lead auditor.
- Tooling: the full PHPUnit suite on SQLite, PHPStan, Pint, `composer audit`, `composer validate`, `npm audit` and the frontend build.
- Live checks from an ordinary client: headers, cookies, status codes, the SSO path, exposure probes and mail DNS. Plus the logs of the last deploy and InfoDot's backup inventory.
- Throwaway probe tests ran in separate copies of the repository on SQLite files. They reproduced the money defects and the separation-of-duties gaps.
- The rendered pass ran on a local copy (SQLite, demo data from `finance:demo-all`):
  - 156 signed-in pages at 1440 px with axe-core (WCAG 2.2 A/AA), plus 26 key pages at 390 px and in dark mode, and the 21 tax pages;
  - a keyboard walk;
  - a scaled dataset: 53,700 extra cash rows, 75,300 journal lines and 8,400 sales documents.

Nothing in production was changed and no real data was touched. The repository is public, so reproduction detail for the security and integrity findings is kept out of it, in the owner's private audit folder (`~/Dot/finance-audit-private/`).

## 1. Measured baseline

| Measure | Value | Source |
| --- | --- | --- |
| Size | 697 PHP files in `app/`, 314 test files, 421 routes. No custom Livewire components: Livewire is used only by Jetstream (teams, profile) | file counts, `route:list` |
| PHP tests | **2,803 tests: 2,789 pass, 13 skipped, 1 error**, 301,403 assertions, 17 min 42 s on SQLite. The error is `BankDemoSeedTest`, which fails on the 1st of any month (F-03). CI also runs the suite on PostgreSQL | `phpunit` |
| Static analysis | **Does not run.** `phpstan.neon.dist` excludes `app/Console/Kernel.php`, which no longer exists, so PHPStan stops before analysing anything. With that line removed, larastan level 5 reports **862 errors**. Not run in CI | `phpstan analyse` |
| Style | `pint --test` passes. Not run in CI | `pint --test` |
| Dependencies | `composer audit`: **6 advisories in 4 packages**: symfony/mailer ×2 (`require_tls` bypass, injected replies), symfony/routing ×2 (URLs to another host), symfony/http-kernel ×1, laravel/framework ×1 (low). `npm audit`: 0 in production dependencies, 2 moderate in dev dependencies. Dependabot alerts are off | audits, GitHub API |
| Frontend build | Succeeds. app.css 154.6 KB (26.4 KB gzip), app.js 13.3 KB | `npm run build` |
| **Production database** | **SQLite** (2.0 MB). The CI comments, the backup runbook and the restore drill all say production is PostgreSQL | InfoDot `backups.yml` inventory run 46668648838 (2026-12-01) |
| Live headers | CSP **enforced**, nonce-based (with `'unsafe-eval'`). HSTS 180 days without `includeSubDomains`. `X-Frame-Options: DENY`, nosniff, Referrer-Policy, Permissions-Policy | `curl -I` |
| Live cookies | `dotfinance-session` and `XSRF-TOKEN`: secure | `curl -I` |
| Live sign-in | `/login`, `/forgot-password`, `/user/profile` and `/dashboard` 302 to SSO or login. `/register` 302 to `/sso/login?screen=register`. `/sso/login` 302 to InfoDot's authorize URL with state, nonce and PKCE S256. `/api/user` 401 | `curl` |
| Live exposure | Not readable from outside: `/finance/.env` and `/.env` return 403; `/finance/database/database.sqlite` and `/finance/storage/logs/laravel.log` return 403; `artisan` and `composer.json` return 404. The deploy's own runner probe reported 200s; that is the host's bot protection answering the GitHub runner (O-13). `/.well-known/security.txt` returns 404. `/up` takes 2–4 s; the first probe timed out at 20 s | `curl` |
| Mail DNS (infodot.co.za) | SPF `~all` (softfail). DMARC `p=none` with no reporting address. DKIM `default._domainkey` present | `dig` |
| Production mail driver | **Unverified.** No deploy log or preflight prints it. `.env.example` and the `config/mail.php` default are `log` | deploy logs |
| Accessibility (axe) | **3 rule types in total** across the swept pages: dashboard muted-text contrast (light 4.16–4.39:1, dark 3.62:1); label-in-name on the account button (every signed-in page); one scrollable table not reachable by keyboard. No missing labels, alt text or landmark errors | axe sweep |
| Response times (local SQLite, scaled data) | 60 pages measured. Most warm pages take 25–210 ms, with query counts flat as data grows. Exceptions: dashboard **737 queries** (650 ms), receivables 653, planning cash 657, ageing 645, all from one N+1 (P-01) | `PagesPerfTest` and timing script |
| Backups | InfoDot's nightly host backup covers the Finance SQLite file; the newest set was 11 h old on 2026-12-01. The app's own backup scheduler job is paused | inventory run 46668648838 |

## 2. Initial scorecard (brief's weights)

| Area | Weight | Initial | Basis |
| --- | ---: | ---: | --- |
| Security and data protection | 20% | **7.5** | **No Critical or High.** Tenant isolation is strong and fails closed:<br>• a ledger-context global scope that adds `1 = 0` when no ledger is set;<br>• the context is resolved before route binding, so another ledger's id returns 404;<br>• no `withoutGlobalScope` anywhere in `app/`;<br>• ledger-scoped `exists` rules on request ids;<br>• a save-time guard that every foreign key stays inside the ledger;<br>• queued jobs carry the context.<br>Bank details and payroll names are encrypted. Downloads are signed and policy-checked. CSV exports neutralise formulas; OFX is parsed without an XML parser. Strict OIDC (RS256, PKCE, nonce, `jti`). HMAC webhooks with replay protection.<br>Points lost on:<br>• three separation-of-duties gaps on money (S-01, S-02, S-03);<br>• a privacy policy that misdescribes the product (D-01);<br>• an audit log that is append-only in code only (D-03);<br>• 6 framework advisories (O-09). |
| Functional correctness and regression stability | 15% | **6.0** | 2,789 tests are green on SQLite and the suite also runs on PostgreSQL, including randomised ledger property tests and money attack tests. Money is integer cents throughout, VAT rounding is exact, posting is idempotent, numbering has no gaps, and balances are derived rather than stored.<br>Points lost on:<br>• two reproduced money defects: bank and CSV imports turn trailing-minus and "DR" amounts into income (M-01), and a foreign-currency row can be written into a closed month (M-02);<br>• the cron pause silently stops recurring invoices, transactions and bills and the nightly ledger checks (F-01);<br>• a crashing Tax Documents tab (U-01);<br>• tax tables that expire within three months (M-06);<br>• a test that fails on the 1st of every month (F-03). |
| UX/UI quality and usability | 15% | **6.5** (partially verified) | One coherent "Tie-Out" design across about 150 screens in light and dark. Honest copy, useful empty states, mobile tables that become cards, and almost no overflow at 390 px.<br>Points lost on:<br>• the Tax Documents 500 (U-01);<br>• password, 2FA, sessions and delete settings that dead-end for every SSO user (U-02);<br>• sidebar highlighting on Reports and Tax that marks the wrong pages (U-03);<br>• a raw validation error on a fresh invoice form (U-04);<br>• two pages with horizontal scroll (U-05). |
| Accessibility | 10% | **7.0** (partially verified) | Near-clean automated results. A skip link, visible focus everywhere tested, a modal focus trap, reduced motion honoured, touch targets fine.<br>Points lost on:<br>• dashboard contrast failures, worse in dark mode (A-01);<br>• label-in-name failing on every signed-in page (A-02);<br>• wrong `aria-current` (A-04);<br>• no accessibility check in CI and no screen-reader pass (A-05). |
| Email and notification reliability | 10% | **4.5** | The design is good:<br>• a real in-app notification centre with unread counts, mark-read and per-kind preferences;<br>• dedupe keys with race-safe savepoints;<br>• customer reminders logged once per stage;<br>• honest "handed to the mailer" states, never "delivered".<br>But:<br>• delivery in production is unverified and the shipped default is `log` (E-01);<br>• every send is synchronous, with no queue or retry, so a transient failure loses the message for good (E-04, E-05);<br>• the weekly digest and both notification feeders are paused (E-02, E-03);<br>• DMARC is `p=none` (E-06). |
| Performance and scalability | 10% | **6.0** | Assets are lean. Big lists are paginated or capped. Query counts stay flat as data grows on all but four pages.<br>But:<br>• an N+1 makes the dashboard and three receivables pages grow to about 650 queries with data (P-01);<br>• production runs an untuned SQLite file (no busy timeout, no WAL) shared by web requests, the queue worker and the scheduler; local runs with 4 workers logged "database is locked" errors (P-02);<br>• R-44's 200k-row figures were measured on PostgreSQL, not on the production engine (P-03). |
| Code quality and architecture | 10% | **6.5** | Clean layering:<br>• one journal writer;<br>• pure tax maths;<br>• a dated rule book;<br>• derived balances;<br>• database triggers as defence in depth;<br>• only one file over 500 lines.<br>Points lost on:<br>• a broken static-analysis gate hiding 862 errors (Q-01);<br>• data-integrity guarantees that hold only on PostgreSQL while production is SQLite (M-04);<br>• a hash chain that never recomputes entry content (M-03);<br>• stray backup files tracked in git (Q-02). |
| Infrastructure and operational reliability | 10% | **5.0** | The deploy engineering is careful:<br>• a typed confirm, the CI gate on SQLite, PostgreSQL and a route-cached smoke test;<br>• maintenance mode with an error trap;<br>• a rollback tar;<br>• flocked, read-back crontab writes;<br>• smoke checks;<br>• APP_DEBUG forced off;<br>• a fresh nightly host backup.<br>Points lost on:<br>• deploy not pinned to the commit CI tested (O-06);<br>• no watchdog, failure alert or deep health check (O-02, O-17);<br>• runbooks and the restore drill written for PostgreSQL, with no SQLite restore evidence (O-14);<br>• push CI cancelled by the deploy's own gate (O-07);<br>• no required checks or Dependabot (O-08, O-09);<br>• a deploy probe that reports false failures (O-13). |
| **Weighted total** | 100% | **6.3 / 10** | |

**Gate:** no Critical finding is open, so the score stands. The brief still requires every High to be resolved before the target can be claimed.

**Accepted owner decisions** (recorded, not scored as defects):
- **Cron:** every platform runs only essential jobs (email and notification) until the ecosystem is built.
  - Here the essential list is **not empty and is correct as far as it goes**: `finance:notifications:run` and `sales:send-reminders` both exist, match their scheduled jobs, and are pinned by `EssentialCronTest`.
  - The cost of the pause is larger on Finance than on other platforms. F-01 and E-02/E-03 set out what stops and ask the owner to decide.
- **Backups:** the app's own backup check is paused. InfoDot's nightly `dot-backup` covers the SQLite file, and InfoDot's `backups.yml` (mode=run, then mode=verify) is the pre-deploy backup for every EA deploy.
- **Branch protection** is the owner's call.

## 3. Findings register

Severity follows the brief. "Owner" marks an item that needs the owner's access, credentials, DNS or a decision.

### Money integrity
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| M-01 | **High** | Bank statement and CSV imports reverse the sign of amounts written with a trailing minus or a "DR"/"CR" suffix (`1,200.00-`, `35.00 DR`): the parser strips trailing text before it reads the sign. Reproduced: two expenses in a CSV were imported, and journalled, as income. No test covers these formats, which several South African bank exports use | `app/Support/Money.php:191`; used by `StatementInterpreter.php:119,134-135`, `TransactionImporter.php:275`, `OfxStatementParser.php:104`; private file |
| M-02 | **High** | A foreign-currency cash row with no exchange rate on its date can be saved into a **closed** month. The missing-rate error is caught as "post later" before the closed-period check runs. Reproduced: the closed month's balance changed and `finance:gl:verify` then fails. The row can never be journalled afterwards | `app/Services/Accounting/GlSync.php:72,280-287`; `PostingRules.php:214-215`; `JournalPoster.php:61`; private file |
| M-03 | Medium | The journal hash chain checks the links between entries but never recomputes an entry's hash from its content, and the hash leaves out memo, party, tax code and description. With the triggers lifted (direct database access), a line moved between accounts still verifies as OK | `GlVerifier.php:81-99`; `JournalPoster.php:272-283`; private file |
| M-04 | **High** | Production is SQLite, but the code's database-level guarantees are PostgreSQL-only:<br>• the debits-equal-credits trigger exists only on PostgreSQL;<br>• on SQLite nothing blocks an insert into an already-posted entry;<br>• `lockForUpdate` does nothing on SQLite;<br>• the concurrency tests are skipped on SQLite.<br>Combined with the untuned settings (P-02), two concurrent postings fail with a 500 instead of waiting. The application checks still hold, so no imbalance has been shown, but the safety net is missing on the engine that holds real money | `create_accounting_core_tables.php:227-229,296-325`; `JournalPoster.php:48`; `ConcurrencyTest.php`; inventory run 46668648838 |
| M-05 | Medium | When accounting is off, the income-tax estimate adds cents of different currencies together (USD + ZAR). Other ledger sums filter by currency | `IncomeTaxEstimator.php:80-82` |
| M-06 | Medium | Tax data goes stale soon:<br>• personal income-tax bands hold only 2026/27 (valid to 2027-02-28); the prior year for the current filing season is missing;<br>• small-business bands and the 27% company rate end 2027-03-31;<br>• the ITR12 season is looked up with a hard-coded `'2026'`.<br>Rates are data-driven and nothing claims to file with SARS | `TaxRulesSeeder.php:231,243-245,285-299`; `DeadlineGenerator.php:204`; `TaxModuleRulesSeeder.php:42` (**Owner**: tax practitioner to confirm next year's tables) |
| M-07 | Medium | Licence refund webhooks are deduplicated only against the latest refund id. A redelivered earlier partial refund is applied again, which inflates `refunded_minor` and can queue a duplicate credit note | `LicenceWebhookProcessor.php:353` |
| M-08 | Low | Bank re-import duplicate matching can drop a genuine line when an overlapping statement holds only part of a day's identical lines and the bank gives no external id | `StatementImporter.php:367-383` |
| M-09 | Low | Leftover float handling off the ledger path: `Money::fromDecimal()` float branch, `(float)` guard in supplier payments, and a hard-coded 15% check in receipt extraction | `Money.php:62-73`; `SupplierPaymentController.php:98`; `RuleBasedExtractor.php:125` |
| M-10 | Low | `JournalEntry.total_cents` is not hashed, and the PostgreSQL trigger does not compare it with the lines (only the verifier does) | `GlVerifier.php:59` |

### Security and data protection
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| S-01 | Medium | A user with only the Approver role (described as "records nothing") can record a customer refund, which is money out of a bank account, on their own. No approval policy, spend limit or second person is checked. The project's capability test lists this as allowed | `Sales/PaymentController.php:136-150`; `ReceiptService.php:143-215`; `SalesCapabilityMatrixTest.php:144`; private file |
| S-02 | Medium | Jetstream's local add, invite and role change still work on company teams. A local owner can give any Dot.Finance user up to Finance Manager without InfoDot, which breaks the "InfoDot is the ceiling" rule and gets round the R-53 seat model; sign-in never removes them. Also, whichever InfoDot owner or admin signs in first becomes the local team owner | `Actions/Jetstream/AddTeamMember.php`, `InviteTeamMember.php`; `TeamPolicy.php:48-66`; `SyncTeamsFromInfoDot.php` `apply()`; private file (confirmed by test) |
| S-03 | Medium | Separation of duties compares the approver only with the person who **submitted**, not with the person who **prepared**. A Finance Manager can prepare a bill, have a bookkeeper submit it, then approve it. The same shape applies to invoices, claims and payment runs | `ApprovalService.php:258`; `BillWorkflow.php:213-228`; private file (confirmed by test) |
| S-04 | Low | Central sign-in is not forced by configuration. `DOTSSO_ENABLED` defaults to false and is not in `.env.example`. Production has it on (verified live), but a host `.env` that loses the line falls back to local password login. 2FA is optional for a finance app. The deploy smoke test accepts either a login form or the SSO redirect | `packages/dot-sso-client/config/dotsso.php`; `deploy.yml:521-535` |
| S-05 | Low | The licence-entitlement signature covers the timestamp and an empty body, not the path, so a captured signed read can be replayed within 300 s against another team (read-only data) | `LicenceSignature.php`; `LicenceEntitlementController.php:19`; private file |
| S-06 | Low | Customer statement CSV and PDF exports need only `view-finance`, while the receivables CSV needs `export-reports` | `CustomerController.php:109,125`; `ReceivablesController.php:34` |
| S-07 | Low | The CSP allows `'unsafe-eval'` (Alpine and Livewire). HSTS has no `includeSubDomains` | `SecurityHeaders.php`; live headers |
| S-08 | Low | A GET with `?context=<id>` switches the active ledger for the session, so another site can switch it (only between the person's own ledgers). The risk is entries made into the wrong books | `ResolveLedgerContext.php` |
| S-09 | Low | Each integration (Dot.HR payroll, Dot.Emall) uses one HMAC secret for every company. A leaked secret can write drafts into any company | `PayrollImport.php:44-52,68`; `SignedRequest.php` |
| S-10 | Low | The `verified` middleware does nothing because `User` does not implement `MustVerifyEmail`. The entitlement check fails open, by design | `User.php:5,15`; `EnsureCompanyEntitled.php` |
| D-01 | Medium | The privacy policy (POPIA s18 notice) misdescribes the product:<br>• it says "single-user", but company books are shared with members;<br>• it says nothing is shared with other platforms, but per-company totals go to Dot.Analytics, Paystack handles payments, Dot.HR and Dot.Emall push data in, and invoices are emailed to customers;<br>• it says deleting the account removes all data, but deletion is refused while retained records exist;<br>• the optional AI document extraction is not disclosed | `resources/markdown/policy.md:28,36,40,44`; `MetricsCollector.php`; `DeleteUser.php`; `ModelExtractor.php:10-19` |
| D-02 | Low | No self-service personal-data export, although a code comment says the profile page offers one | `EnsureCompanyEntitled.php` doc block; `resources/views/profile/*` |
| D-03 | Low | `finance_audit_log` is append-only in the application only: no database trigger and no hash chain, unlike the journals | `FinanceAuditLog.php`; `2026_10_18_210000_*audit_log*.php:71` |
| D-04 | Low | Leftover files with secrets sit in the app folder on the host (not web-served; the docroot is `public/`) and are inside every rollback tar: `.env.before-dotsso.*`, `.htaccess.guard-disabled`, a `.cynet` test copy | deploy run 46034691261 "files on the host that main does not have" (**Owner**: move them out) |

### Functional correctness
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| F-01 | **High** (Owner decision) | The cron pause stops money and integrity jobs, silently and with no end date:<br>• recurring transactions (00:05), repeating invoices (01:30) and recurring bills (03:00): customers are not billed, payables are understated;<br>• `finance:gl:post-pending` and `finance:gl:verify`, the nightly proof that the books tie out;<br>• the receivables-to-ledger check;<br>• quote expiry;<br>• the tax calendar refresh.<br>Recurring schedules still show "Active" with a next date, and no screen says they are paused | `config/dot_cron.php:8`; `EssentialCron.php:23-33`; `dot:cron-status`; `recurring/index.blade.php`, `sales/recurring/index.blade.php` |
| F-02 | Medium | One occurrence that cannot post (closed period) rolls back a whole recurring catch-up, so later occurrences in open months are never written; the rule fails and logs every run | `TransactionRecurrenceService.php:46-57` |
| F-03 | Medium | `BankDemoSeedTest` fails on the 1st of every month: the demo bank seeder has no open month to build on that day. Reproduced at 2026-12-01 (fails), 12-02 and 11-27 (pass). CI on any PR is red on the 1st | `BankDemoSeed.php:74-79,109-115`; `BankDemoSeedTest.php:28` |
| F-04 | Low | `finance:reports:prune-exports` is in the schedule map comment but never scheduled, so report exports (financial files) are never pruned | `routes/console.php:31` |

### UX/UI and accessibility
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| U-01 | **High** | The Tax "Documents" tab returns a 500 whenever the ledger has a tax document. The view calls `periodText()`, which `TaxDocument` does not define | `resources/views/tax/documents/index.blade.php:20`; linked from `tax/_tabs.blade.php:10` |
| U-02 | **High** | Every SSO user is offered update password, 2FA, log out other sessions and delete account. All four ask for a password the person never had (they get a random one), so each is a dead end. Email is also editable locally although InfoDot owns identity. The copy is stock Jetstream Title Case | `profile/show.blade.php`; `ProvisionUserFromInfoDot.php:85`; screenshot `/user/profile` |
| U-03 | Medium | The sidebar marks the wrong items as the current page. On every report page, five items get `aria-current="page"` and the actual page is not one of them. `/tax` marks two items | rendered DOM; screenshots of `/reports/profit-loss` |
| U-04 | Medium | A fresh "New tax invoice" form shows the raw error "The party id field is required." before the user has done anything. The validity panel is empty and "Amount" has no value | screenshot `sales/invoices/create` |
| U-05 | Medium | Page-level horizontal scroll: the claim lines table is 1,508 px wide at a 1,440 px viewport; the audit log is 1,058 px wide at 390 px | overflow probe |
| U-06 | Low | No branded 409 page (an approved plan's edit URL shows Laravel's default page) | `PlanBudgetController.php:96` |
| U-07 | Low | Dates are written three different ways across tables, the dashboard and reconciliation | screenshots |
| U-08 | Low | Copy and layout nits: a repeated empty-state line, a P&L with no Income heading, a 4,040 px dashboard that shows the "needs you" items twice, and Delete next to Edit on every mobile transaction card | screenshots |
| U-09 | Low | The customer-facing print view of invoices triggers 4 CSP inline-style violations, so some print styling is probably dropped (not checked on paper) | console on `sales/documents/{id}/print` |
| A-01 | Medium | Dashboard muted text fails contrast (WCAG 1.4.3): 4.16–4.39:1 in light, **3.62:1 in dark** | axe `color-contrast` |
| A-02 | Medium | Label-in-name (2.5.3) fails on every signed-in page: the account button shows initials but is named "Account menu: …" | axe, 139/139 pages |
| A-03 | Low | The plan detail table wrapper is scrollable but not keyboard-reachable | axe `scrollable-region-focusable` |
| A-04 | Medium | Wrong `aria-current` (same cause as U-03) | DOM |
| A-05 | Medium | No accessibility check runs in CI, the repository has no a11y or e2e scripts, and no screen-reader or 200–400% zoom pass is recorded | `ci.yml` |

### Email and notifications
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| E-01 | **High** (Owner) | The production mail driver is unverified, and the shipped default is `log`. If it is `log`, SSO claim codes, invitations, customer invoices and reminders reach nobody, and the claim flow cannot complete. Codes and invoice PDFs would also sit in `laravel.log` in plain text | `.env.example:38`; `config/mail.php:17`; `docs/deployment.md:38` (**Owner**: confirm `MAIL_MAILER=smtp` with the `no-reply@infodot.co.za` account used by Dot.Doc and Dot.Files, run `config:cache`, send one test) |
| E-02 | Medium | `finance:generate-insights` sends the weekly digest email but is not on the essential list, so the digest is paused | `GenerateInsights.php:111`; `config/dot_cron.php:19-22` |
| E-03 | Medium | The notification feeders are paused: `finance:tax:calendar` makes the deadline records and `finance:intel:scan` refreshes warnings. The 07:00 notification run then has stale data, and tax-deadline emails stop once the generated horizon passes | `routes/console.php:71,107`; `NotificationRules.php:77-100,139-150` |
| E-04 | Medium | Failed sends are never retried. The dedupe row is written before the send, so a transient SMTP failure loses that reminder or notification for good | `Reminders.php:146-176`; `FinanceNotifier.php:62-90` |
| E-05 | Medium | Every email is sent inside the request or the scheduler run (no queued mailables) on a host where pages take 2–4 s. An SMTP stall blocks the user; sending a document also renders its PDF in the request | `app/Mail/*` |
| E-06 | Medium | DMARC `p=none` with no `rua`; SPF softfail. infodot.co.za sends customer invoices, so spoofing is not discouraged and failures are invisible | `dig` (**Owner**: DNS) |
| E-07 | Low | Team invitations: the row is written, then a synchronous send; a mail error gives a 500 and leaves an orphan invitation | `InviteTeamMember.php:30-37` |
| E-08 | Low | Customer reminder emails have no opt-out link or `List-Unsubscribe` header (opt-out exists only inside the app) | `app/Mail`, `resources/views/emails` |
| E-09 | Low | A failed reminder stores the raw exception text (possibly SMTP server text) in `sales_reminders.detail` | `Reminders.php:174` |

### Performance and scalability
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| P-01 | Medium | N+1 on parties for unapplied credit notes, uncapped. On scaled data, the dashboard went from 131 to 737 queries (54 to 650 ms) and receivables, planning cash and ageing to about 650 each | `ReceivablesLedger.php:183-184`; `sales/receivables/index.blade.php` |
| P-02 | **High** | SQLite in production is untuned: `busy_timeout`, `journal_mode` and `synchronous` unset, `DEFERRED` transactions, with cache, sessions and the queue in the same file. A local run with 4 workers logged 22 "database is locked" errors and one 500. Paired with M-04 | `config/database.php:41-44` |
| P-03 | Medium | No response-time or concurrency figure exists for the production engine. R-44's 200k-row figures are PostgreSQL and `PerfSeeder` refuses anything else | `docs/R44_QA_perf.md` |

### Code quality
| ID | Sev | Finding | Evidence |
| --- | --- | --- | --- |
| Q-01 | **High** | The PHPStan configuration is broken: it excludes a file that no longer exists, so analysis stops at once. With that fixed, larastan level 5 reports 862 errors. CI does not run PHPStan or Pint | `phpstan.neon.dist:8-9`; `ci.yml` |
| Q-02 | Low | Stray backup files tracked in git: three `*.php-e` and one `*.php.bak` under `tests/` | `git ls-files` |
| Q-03 | Low | One file over 500 lines (`TaxReturnService.php`, 528). Legacy decimal money columns remain (`transactions.amount`, `accounts.balance`) | migrations |
| Q-04 | Low | The docs contradict production: CI, `R44_AUDIT.md` and the runbooks call PostgreSQL "the production engine" | `ci.yml:63`; `docs/R44_AUDIT.md:17` |

### Operations and CI
| ID | Sev | Finding | Owner |
| --- | --- | --- | --- |
| O-01 | — | Merged into F-01 | |
| O-02 | **High** | No scheduler watchdog, heartbeat, failed-job alert or `onFailure` hook. Comments mention a watchdog that does not exist in `app/`. Failures go to cron logs only | |
| O-03 | Medium | Failed jobs pile up in `failed_jobs` with no alert, prune or retry routine. `PushLicenceEvent` has `tries=1` and relies on the paused outbox sweep (O-20) | |
| O-05 | Low | The `deploy.yml` header says nothing is queued; four queued jobs exist and the deploy installs a worker | |
| O-06 | **High** | Deploy is not pinned to the commit CI tested. The gate and the frontend build use the dispatched ref, then the host runs `git reset --hard origin/main` about 50 minutes later (run 46034691261: 16:34 to 17:25). A merge in that window ships untested PHP with assets from another commit (`deploy.yml:122,276-279`) | |
| O-07 | Medium | Pushes to `main` cancel their own CI: the push run and the deploy's `workflow_call` share the `ci-${{ github.ref }}` group with `cancel-in-progress` | |
| O-08 | Medium | Branch protection on `main` has no required status checks and no required reviews | **Owner** |
| O-09 | Medium | No Dependabot, `composer audit` or `npm audit` in CI; the deploy uses `npm ci --no-audit`. 6 open advisories | **Owner** (turn on Dependabot alerts) |
| O-11 | Medium | The deploy takes no database backup of its own. The rollback tar (which includes the SQLite file) is taken while the site is live, before maintenance mode, so it can capture a half-written file. Nothing requires a fresh `backups.yml` run first | |
| O-12 | Low | Actions are pinned by tag, not SHA; `ci.yml` has no `permissions:` block | |
| O-13 | Low | The app-folder probe reports false "EXPOSED 200" lines (the host's bot protection answering the runner) and turns a good deploy red. From outside the same paths return 403 or 404 | |
| O-14 | **High** | The backup and restore runbook and the restore drill target PostgreSQL; production is SQLite. There is no SQLite restore evidence for Finance, and restoring also depends on the `APP_KEY` that decrypts bank details and payroll names | partly: InfoDot `backups.yml` `restore-test` |
| O-15 | — | See P-02 | |
| O-16 | Medium | Logging defaults to one `laravel.log` at `debug` level with no rotation unless the host `.env` overrides it | **Owner** (host `.env`) |
| O-17 | Medium | `/up` is Laravel's boot check only: no database, queue, scheduler or disk check, and no external uptime monitor or alerting | |
| O-18 | Low | No `security.txt` (live 404), no `SECURITY.md`, no incident-response document | |
| O-20 | Medium | Licences (R-53) are real but dormant (no Paystack key). If switched on during the cron pause, a licence confirmation to InfoDot that fails once is never retried | |
| O-21 | Low | Notify and Analytics integrations are inert until their env values are set | **Owner** |

## 4. What is solid (credited in the scores)

- **Tenant isolation:** fail-closed ledger scope, context resolved before binding, ledger-scoped `exists`, a save-time ownership guard, explicit context on queued jobs, bank ids re-checked against the reconciliation's account, staged imports tied to user, ledger and a token.
- **Money:**
  - integer cents everywhere on the ledger; FX in `rate_e8`; strict regex parsing with no floats;
  - exact VAT with a largest-remainder split, and server-recomputed totals;
  - a single journal writer that checks balance and refuses one-sided lines;
  - idempotent posting on source and version; gap-free numbering under a lock;
  - immutability triggers on both engines; reversals only;
  - derived balances; cash tie-out in the verifier; payment and recurring idempotency keys.
- **Bank data:**
  - locale-aware amount parsing that refuses ambiguous formats;
  - file-hash re-import detection;
  - reconciled rows locked;
  - supplier bank-detail changes need a second approver and are versioned and encrypted;
  - restore drill proves `APP_KEY` still decrypts.
- **Files and exports:**
  - private storage under server-chosen paths;
  - content-sniffed allow-list;
  - signed, policy-checked downloads served sandboxed;
  - formula-safe CSV and XLSX;
  - Dompdf with remote fetching off.
- **Authentication and webhooks:**
  - strict OIDC: PKCE S256, single-use state, nonce, RS256 only, `iss`/`aud`/`azp` checked;
  - back-channel logout with `jti` replay guard;
  - hashed claim codes with attempt counting;
  - HMAC webhooks with timestamps, replay caches, size caps and throttles;
  - Paystack event idempotency.
- **Tests:** 2,803 tests, randomised ledger property tests, money attack tests, a sales capability matrix across every route and role, the full suite on PostgreSQL in CI, and a route-cached signed-in smoke test.
- **Deploy:** typed confirm, serialised, maintenance mode with an error trap, rollback tar (mode 600, last 3 kept), flocked crontab writes with read-back, smoke checks, APP_DEBUG forced off, `public/` docroot.

## 5. Remediation plan

One PR per phase, merged on green CI with the owner's go-ahead. Each phase is deployed alone, never overlapping another Dot deploy, after an InfoDot `backups.yml` run (mode=run, then mode=verify). Order follows the brief: integrity and access first.

Lessons carried over from earlier EA runs:
- a fix must not add a new problem; on Dot.Design a whole-workspace scan inside a SQLite write transaction locked out concurrent saves. Every EA-1 and EA-2 change is tested for concurrent writers on SQLite;
- the essential cron list must never become empty;
- the final re-score is done by fresh, independent reviewers.

| Phase | Scope | Findings | Done when |
| --- | --- | --- | --- |
| **EA-1** Money integrity | Read a trailing `-`, `DR` or `CR` as a sign (or refuse the row), with tests for every SA bank format. Check the closed period before deferring a missing-rate row. Recompute each entry's hash from content in the verifier and hash memo and totals (versioned, so existing chains still verify). Filter the income-tax base by currency. Dedupe refunds by every refund id. Let recurring catch-up skip a blocked occurrence instead of rolling back the rest | M-01, M-02, M-03, M-05, M-07, M-10, F-02 | regression tests that fail before and pass after; `finance:gl:verify` clean on the demo and a copy of production data shape |
| **EA-2** SQLite in production | WAL, `busy_timeout`, `synchronous=NORMAL` and IMMEDIATE transactions for SQLite. A SQLite balance trigger and an insert-into-posted guard to match PostgreSQL. A concurrency test that runs on SQLite (parallel postings wait and both succeed). Fix the N+1 and cap the credit list. Measure the heavy pages on SQLite | M-04, P-02, P-01, P-03 | concurrency test green on SQLite; no "database is locked" in a 4-worker run; query counts flat |
| **EA-3** Separation of duties and access | Refunds need `record-payment` plus the payment approval policy. Approver may not be the preparer or the submitter. Disable local Jetstream add/invite/role changes on company teams (InfoDot is the ceiling) and remove members InfoDot does not know; give team ownership to the real InfoDot owner. Sign the path in licence reads. One export capability for statements. Make the context switch a POST. Database trigger on `finance_audit_log`. Force `DOTSSO_ENABLED` in production and smoke-test only the SSO redirect | S-01..S-06, S-08, S-10, D-03 | role-matrix tests updated; private repros fail |
| **EA-4** Broken screens and accessibility | Fix the Tax Documents 500. SSO-aware profile (hide password, 2FA, sessions and password-confirmed delete for SSO users; email read-only). Correct sidebar `aria-current`. No validation on an untouched invoice form. Fix the two overflowing tables. Branded 409. One date format. Contrast tokens, account-button name, keyboard-reachable table wrapper. Fix the month-boundary test. Add an axe sweep script and wire it into CI | U-01..U-09, A-01..A-05, F-03 | axe clean on the swept set at 1440 and 390, light and dark; screenshots; impeccable check passed (design skills used) |
| **EA-5** Email and notifications | Queue every mailable with retries and backoff; write the dedupe row as "pending" and mark sent or failed, with a retry command. Invitation send inside a guarded flow. Sanitised failure text. `List-Unsubscribe` on customer reminders. A visible "scheduled jobs paused" notice on recurring screens. Propose to the owner the cron additions in F-01, E-02 and E-03 | E-02..E-05, E-07..E-09, F-01 (visibility), F-04 | the chain user action → record → queue → send or recorded failure is tested end to end; essential list still non-empty and pinned by test |
| **EA-6** Operations and CI | Pin the deploy to the CI-tested SHA. Separate the CI concurrency groups. Fix `phpstan.neon.dist`, add a baseline for the 862 errors and run it in CI so nothing new gets in (then burn the baseline down). Pint, `composer audit` and `npm audit` in CI; Dependabot config; update the advised packages. A deep `/up` (database, queue age, last scheduler run, disk). Failed-job and scheduler-failure alerts. `security.txt` and `SECURITY.md`. Rewrite the backup runbook and restore drill for SQLite and record a `restore-test` result. Retire or relocate the false-positive probe. Back up the database inside maintenance mode before the tar | Q-01, Q-02, Q-04, O-02, O-03, O-05..O-07, O-09, O-11..O-14, O-17, O-18 | CI shows the new gates; a recorded SQLite restore test; one deploy run fully green |
| **EA-7** Privacy | Rewrite the privacy policy to match the product (members, integrations, Paystack, AI extraction, retention, refusal of deletion while records must be kept). Self-service personal-data export. Retention for staged imports and report exports | D-01, D-02, F-04 | policy reviewed against the code; export tested |
| **EA-8** Tax data | Load the prior and next personal-tax years and the next company and small-business years once confirmed. Remove the hard-coded ITR12 year. A warning when a rule's validity is about to end | M-06 | **Owner**: practitioner confirms the tables |
| **EA-9** Independent re-score | Fresh reviewers who did not build the fixes re-run the full audit and score against this baseline | all | report `EA_FINAL_REPORT.md` |

## 6. Owner items (not done by the audit)

1. **Mail:** confirm `MAIL_MAILER=smtp` in the Finance host `.env` (the `no-reply@infodot.co.za` account), run `php artisan config:cache`, and send one test (E-01).
2. **Cron decision:** whether repeating invoices, recurring transactions and bills, `finance:gl:post-pending`, `finance:gl:verify`, the tax calendar, `finance:intel:scan` and the weekly digest join the essential list during the pause (F-01, E-02, E-03). The digest sends email, so it already meets the owner's rule.
3. **DNS:** DMARC `rua=` then `p=quarantine`; SPF `-all` once senders are confirmed (E-06).
4. **GitHub:** require the `tests`, `tests-postgres` and `signed-in-smoke` checks on `main`; turn on Dependabot alerts and security updates (O-08, O-09).
5. **Host `.env`:** `LOG_STACK=daily`, `LOG_LEVEL=warning`; keep `DOTSSO_ENABLED=true`; back up `APP_KEY` separately (it decrypts supplier bank details and payroll names) (O-16, S-04).
6. **Host files:** move `.env.before-dotsso.*`, `.htaccess.guard-disabled` and the `.cynet` test copy out of the app folder (D-04).
7. **Tax:** a practitioner confirms next year's personal, company and small-business tables (M-06).
8. **Paystack and bank keys** stay with the owner; licences remain dormant until then (O-20).
