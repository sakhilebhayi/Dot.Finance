# Enterprise readiness audit: final report (Dot.Finance)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26). Baseline: the EA-0 audit (PR #54, `docs/programme/EA_ENTERPRISE_AUDIT.md` on its branch).

This repository is public. Exploit detail is kept in the owner's private audit folder, and this report describes findings at the level of what was
wrong and what was done.

## 1. Executive summary

| | |
| --- | --- |
| Baseline (EA-0) | **6.3 / 10**, no Critical, several High |
| Independent re-score (EA-9, `09edb92`, main plus #79 and #82) | **8.3 / 10**, scored by three reviewers who had not seen this report or any earlier audit note |
| After the re-score | The findings code can close are fixed and retested in the EA-9 fixes PR. Not re-scored again |
| Target | 9.5 to 10. **Not reached**, and not claimed |

No Critical is open. The reviewers' attacks held on sign-in (OIDC with code, PKCE, state, nonce, RS256 only), ledger scope and policies (a foreign id is a
404), separation of duties on approvals, Paystack signatures with event dedupe, hashed and expiring share links, the attachment allow-list, and the
append-only, hash-chained journal. Invoice numbers stayed gap-free under six parallel issuers, a closed period refused posting, and the mail path survived an
SMTP outage with retries and a clean recovery. The full suite passed (2,937 of 2,947 with 10 skipped) and the worst of 63 pages took 1.1 s on 12,000
transactions and 18,000 journal entries.

**Why the target is not reached.**

1. **Backups (O-1, the weakest area at 7.4).** Production is SQLite, but the app's own backup and restore scripts are PostgreSQL-centred. The nightly backup
   and its watchdog are paused by the essential-only cron order, and the only copies sit on the same host. A restore test (2 Dec 2026) proved the archive
   restores in 6.8 s; it did not prove the journal's hash chain or an application boot on the restored copy.
2. **Scheduled protection is paused (O-2, E-6).** `finance:gl:verify`, the balance checks, the weekly digest, the findings scan, the tax calendar, recurring
   invoices and the receivables check do not run under the essential-only order; the notification run then works from stale data.
3. **Tax tables end soon (F-2, F-3).** Personal-tax bands end 28 Feb 2027, small-business and company tables 31 Mar 2027, and only the 2026 ITR12 season is
   loaded. The mechanism to load more, and the warning, are built; a tax practitioner has to confirm the figures.
4. **Code quality (8.2).** PHPStan passes only against an 867-error baseline (312 are missing model property docs), no file declares `strict_types`.
5. **Deploy safety (O-3).** A failed deploy leaves the site down on purpose; there is no automatic rollback and the rollback copies sit on the same host.

## 2. Phases delivered

| Phase | PR | What it closed |
| --- | --- | --- |
| EA-0 audit and plan | #54 | Baseline 6.3, findings register, plan |
| EA-1 money integrity | #57 | Import sign flips, FX without a rate, rounding |
| EA-2 SQLite in production | #60 | Immediate transactions, busy timeout, database-level guarantees on SQLite |
| EA-3 separation of duties and access | #58 | Approvals, capabilities, access |
| EA-4 broken screens, SSO-aware profile, axe gate | #59 | A 500 on tax documents, dead-end SSO profile, accessibility in CI |
| Deploy reuse of a passed CI run | #61 | Deploy pinned to the tested commit |
| EA-5 email and notifications | #62 | Queued, retried, tracked sends; unsubscribe link; invitation as one step; paused-jobs notice; export pruning scheduled |
| EA-6 operations and CI | #63, #79 | PHPStan, Pint and audit gates, Dependabot, watchdog probe and heartbeats, deep `/up`, database copy at deploy, SQLite runbook, security.txt |
| EA-7 privacy | #65 (policy draft #64) | Download my data; policy rewrite awaiting the owner |
| EA-8 tax data | #82 | ITR12 season as data, a watch for tables that end, a practitioner note |
| EA-9 independent re-score and fixes | this PR | Re-score by three fresh reviewers; their fixable findings closed |

## 3. Final scorecard

Scores are the independent reviewers' scores on `09edb92`. The EA-9 fixes landed after scoring and are not credited.

| Area | Weight | Final | Reviewer | Evidence |
| --- | ---: | ---: | --- | --- |
| Security and data protection | 20% | **8.3** | Security and operations | Strong sign-in, scope and approvals; deducted for a gig-escrow signature that did not bind method and path, approval policies for journals and period close that nothing enforced, never-expiring unsubscribe links, fail-open entitlement checks |
| Functional correctness | 15% | **8.3** | Functional | Numbering, payments, credit notes, periods and the journal held; a Unicode minus in a bank amount read as positive, only one ITR12 season, one failing ledger aborting a batch |
| UX/UI quality | 15% | **8.6** | UX and code | A coherent ledger design; the tax page scrolled sideways at phone width and showed developer rule keys, mixed date formats |
| Accessibility | 10% | **8.8** | UX and code | axe clean once content settles across 115 pages; 320 px reflow on four pages, a confirm dialog that focused the destructive button |
| Email and notifications | 10% | **8.0** | Functional | Retries, dedupe, unsubscribe and recovery worked; a missed day lost a reminder, the overdue summary mixed currencies, the invitation email ran inside a transaction |
| Performance and scalability | 10% | **8.2** | Functional | Worst page 1.1 s at 12,000 transactions; the reconciliation workspace took 4.3 s at 3,600 unmatched lines |
| Code quality and architecture | 10% | **8.2** | UX and code | Pint clean, 2,947 tests; an 867-error PHPStan baseline, no `strict_types`, README out of date |
| Infrastructure and operations | 10% | **7.4** | Security and operations | Probes, pinned deploys, a recorded restore test; backups paused and on one host, scripts for the wrong engine |
| **Weighted total** | 100% | **8.3** | | 6.3 at baseline |

## 4. Findings from the re-score, and what happened

| ID | Sev | Finding | Status |
| --- | --- | --- | --- |
| F-1 | High | A bank amount with a Unicode minus or dash parsed as positive, so a debit became a credit | **Fixed**: every minus and dash variant is a minus. Test added |
| S-1 | Medium | The gig-escrow signature did not name the method or path, so a captured call could be replayed against another gig | **Fixed on our side**: a path-bound signature is accepted, and `GIG_ESCROW_REQUIRE_PATH_BINDING=true` refuses the old form. **Owner:** switch it on once InfoDot signs gig calls that way. Test added |
| S-2 | Medium | Approval policies for "Manual journal" and "Period close" could be created and did nothing | **Fixed by not pretending**: those two cannot have a policy (and the three presets for them are gone); an existing one is marked "not enforced". Real enforcement (a pending state and an approval flow for journals and period close) is **open** design work. Test added |
| E-1 | Medium | A reminder was lost for good if the scheduler skipped its day | **Fixed**: an overdue reminder is still sent within two days of its day, once, and the email states the real days late. Test added |
| E-2 | Medium | The overdue summary added amounts in different currencies | **Fixed**: each currency on its own |
| E-3 | Medium | The team invitation email was sent inside a database transaction | **Fixed**: the row is saved, the email sent outside, and the row removed if it fails |
| E-4 | Medium | The failure text promised a retry the paused cron does not run | **Fixed**: the text says what is true |
| U-1, U-2 | Medium | The tax page showed developer rule keys and scrolled sideways | **Fixed for the tax notice**: readable names and wrapping. Test added |
| A-2 | Low-Med | The confirm dialog focused the destructive button | **Fixed**: Cancel has focus. Test added |
| U-3, C-2, C-3, C-8 | Low | "1 days"; README promised `?context=` links; `tax.php` required twice; README named PostgreSQL | **Fixed** |
| O-1, O-2, O-3 | High/Med | Backups paused, same host, scripts for the wrong engine; paused checks; no automatic rollback | **Owner**: cron scope, an off-host copy, a restore drill that includes the hash chain; the app's backup scripts for SQLite are **open** |
| F-2, F-3 | Medium | Only the 2026 ITR12 season is loaded; the rules watch is not scheduled | **Owner**: a practitioner confirms the tables (`docs/programme/EA_TAX_DATA.md`). Scheduling the watch is open |
| P-1 | Medium | The reconciliation workspace classifies every open line on every view (4.3 s at 3,600 lines) | **Open**: classify only the lines on the page |
| A-1 | Medium | 320 px reflow fails on `/accounting/periods`, `/audit`, `/tax/vat/review` | **Open** |
| F-4, F-5, E-5 to E-9, P-2 to P-4, S-3 to S-9, U-4 to U-7, A-3 to A-7, C-1, C-4 to C-7 | Low/Med | Batch aborts on one bad ledger, one email per invoice, worker timeout equal to `retry_after`, unexpiring unsubscribe links, no password re-confirmation on export, mixed dates, a 867-error baseline and no `strict_types`, and the rest in the reviewers' reports | Open |

## 5. Regression check

The Unicode normalisation runs before the existing sign handling and changes nothing for ASCII input. The gig middleware accepts either signature form unless
the switch is on. Refusing a policy for journals and period closes does not touch any other subject. The reminder catch-up is bounded by the log's unique key.
The invitation change removes a lock hold. The full suite (2,953 tests, 10 skipped), PHPStan against its baseline and Pint pass. Not re-measured: the
reconciliation and dashboard timings, and the new behaviour on a copy of the host database.

## 6. What the owner needs to do

1. Decide the cron scope so the nightly checks run (`finance:gl:verify`, the balance checks, the digest, the findings scan, the tax calendar, recurring invoices, `finance:mail:retry`); set up an off-host copy of the backups and a restore drill that includes the journal's hash chain and an application boot.
2. Have your tax practitioner confirm the next tax tables (`docs/programme/EA_TAX_DATA.md`).
3. Approve the privacy policy rewrite (draft PR #64) and the retention periods in it.
4. Ask InfoDot to sign gig escrow calls with the method and path, then set `GIG_ESCROW_REQUIRE_PATH_BINDING=true`.
5. Turn on required checks and reviews for `main`, DMARC enforcement and an outside uptime monitor on `/up`.
6. Decide whether a failed InfoDot entitlement lookup should keep failing open, and whether manual journals and period closes should get a real approval flow.
7. Run a screen-reader pass on the invoice and reconciliation screens.
