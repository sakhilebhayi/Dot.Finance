# InfoDot and Dot.Finance: the payment contract

Commercial readiness brief (`~/Dot/briefs/INFODOT_COMMERCIAL_READINESS.md`), phases C1 and C2, written 2026-12-09 from the code on
InfoDot main `05c92437` and Dot.Finance main `7005cb5`. The same file lives in both repositories (InfoDot
`docs/programme/COMMERCIAL_FINANCE_CONTRACT.md`, Dot.Finance `docs/COMMERCIAL_FINANCE_CONTRACT.md`). Change both together.

The R-53 build notes this contract replaces (`r53/CONTRACT.md`, `docs/R53_FINANCE.md`) were never committed to either repository.

## Who does what

- **InfoDot** owns the business account, the commercial mode, seat counts, licence batches, platform plans and entitlements. It never
  talks to Paystack and holds no Paystack key.
- **Dot.Finance** owns Paystack: checkout, the webhook, renewals, refunds, invoices and credit notes in its books. It tells InfoDot what
  happened through a signed outbox.
- **Paystack** takes the card and runs the renewals on its plans. Finance grants nothing on a webhook alone: it verifies each
  transaction with Paystack (status, amount and currency) before telling InfoDot.

## Signing

Every call between the two is HMAC-SHA256, sent as `X-InfoDot-Timestamp` (unix seconds) and `X-InfoDot-Signature` (`sha256=` and hex),
accepted inside 300 seconds.

- A write signs `"{timestamp}.{raw body}"`.
- A read of one company's data, and the commercial mode read, sign `"{timestamp}.{METHOD}.{path}.{body}"` (path without host or query),
  so a captured signature cannot be replayed at another address. InfoDot: `Signature::readHeaders` and `Signature::validRead`. Finance:
  `LicenceSignature::signRead` and `LicenceSignature::valid(..., bindPath: true)`.

Secrets (names only):

| Purpose | InfoDot | Dot.Finance |
|---|---|---|
| InfoDot's calls to Finance, Finance's reads of the commercial mode | `FINANCE_ENTITLEMENT_SECRET` | `LICENCE_INFODOT_SECRET` (falls back to `FINANCE_ENTITLEMENT_SECRET`) |
| Finance's confirmations to InfoDot, InfoDot's reconcile read | `PLATFORM_SUBSCRIPTION_CALLBACK_SECRET` | `LICENCE_PUSH_SECRET` (falls back to `PLATFORM_SUBSCRIPTION_CALLBACK_SECRET`) |
| Paystack | none | `PAYSTACK_SECRET_KEY` |

An unset secret refuses every call that needs it.

## Calls

### InfoDot to Finance

- `POST /api/licences/checkout`: starts a licence purchase. Body: `batch_uuid`, `team_uuid`, `quantity` (1 to 1000), `interval`,
  `total_minor`, `currency` (ZAR), `customer {name, email, address?}`, `vat_treatment?`. Idempotent on `batch_uuid`: the same terms
  replay the same checkout link, different terms answer 409. Answers 200 `{checkout_url, batch_uuid, status, replayed}`, 401, 409, 413,
  422, 502 `provider_unavailable`, 503 `payments_unavailable`.
- `POST /api/licences/cancel`: `{batch_uuid, team_uuid, mode: "at_period_end"}`. Disables the Paystack subscription, then marks the
  batch cancelled. 404 for an unknown batch or another company's. InfoDot keeps it off until `LICENCE_FINANCE_CANCEL_ENABLED`.
- `GET /api/entitlements/{team_uuid}`: path-bound read of a company's seat limit. Counts licence purchases only; a platform plan is never a seat.
- `GET /api/licences/payments/{team_uuid}` (C4): path-bound, read-only. The company's licence payments, newest first, at most 50:
  `{team_uuid, payments: [{paid_at, kind, amount_minor, refunded_minor, currency, status, period_start, period_end, batch_uuid,
  quantity, interval, invoice: {number, status} | null}]}`. No card, payer or Paystack reference leaves Finance; money no batch could be
  tied to is left out. A company with nothing answers 200 with an empty list. For the business billing page only.
- Platform plans (C8) use the same two calls. Checkout adds `product: "platform_plan"`, `platform` and `plan` (lower-case keys), with
  `quantity` 1; `platform` and `plan` are refused without that product. Finance keeps a Paystack plan per product, so a plan and a
  licence purchase of the same amount never share one, and the Paystack reference starts `pln_` (licences keep `lic_`). InfoDot's
  `batch_uuid` for a plan is its plan order's uuid. Stopping a plan is the same cancel call with that uuid and `mode: "at_period_end"`.
- `POST /api/gig-escrow/*`: gig escrow (R-76), its own contract in Finance `docs/GIG_ESCROW_CONTRACT.md`.

### Finance to InfoDot

- `POST /api/finance/platform-subscription-events` with `kind: licence_batch`: `paid`, `renewed`, `payment_failed`, `refunded`,
  `cancelled`. `event_id` is unique; InfoDot applies each once, in a transaction, and stores a late, out-of-order event as `ignored`.
  Finance retries from 30 seconds up to 6 hours, at most `LICENCE_PUSH_MAX_ATTEMPTS` (12) times, then parks the row as dead. A 400 or
  422 answer parks it as rejected.
- The same address without `kind`, for a platform plan: R-50's platform shape, `event_id`, `event` (`paid`, `renewed`, `payment_failed`,
  `refunded`, `cancelled`), `company_uuid`, `platform`, `plan`, `reference`, `occurred_at`; `amount_minor` and `currency` on paid,
  renewed and refunded; `period_end` on paid and renewed. A paid event marks InfoDot's plan order paid. Same retries as licences.
- `GET /api/licences/reconcile/{team_uuid}`: path-bound, read-only. What InfoDot holds for one company's paid batches (no person, email
  or price). Used by Finance's `licences:reconcile`.
- `GET /api/commercial/mode`: path-bound, read-only. `{mode, live, forced_off}`. See below.

### Paystack to Finance

- `POST /api/paystack/webhook`: HMAC-SHA512 of the raw body with the Paystack key, in `x-paystack-signature`. Each event is stored once;
  a duplicate answers 200. Handled: `charge.success`, `invoice.update` (paid), `subscription.create`, `invoice.payment_failed`,
  `subscription.disable`, `subscription.not_renew`, `refund.processed`, `refund.failed` (logged).

## The commercial mode (C2)

InfoDot holds one of three modes, chosen by a platform administrator at `/admin/platforms/commercial`. Each change needs the mode's name
typed and a reason, and is an append-only row in the admin audit trail. No deploy, migration or env value can choose a mode.

| Mode | New payments | What still works |
|---|---|---|
| preparation (default, and what an empty record means) | none | everything free; renewals, refunds and confirmations of payments already made |
| ready | none | as above; plans, prices and keys can be set and checked |
| live | yes | everything |

Live is reached only from ready. Any mode can step back.

**Where it is enforced:**

- InfoDot, before any payment starts: licence purchase (`LicenceBatches::startPurchase`, and the buy button through
  `SeatLedger::summary()['can_buy']`), seminar tickets (`SeminarService::startCheckout`) and gigs (`GigPayments::charge`).
- Dot.Finance, before Paystack is asked to start a charge (`CommercialGate`, in `HttpPaystackGateway::initializeTransaction` and
  `createSubscription`, the licence checkout and gig escrow charges):
  - a Paystack **test** key (`sk_test_`) may start payments at any time: Paystack's test mode moves no money;
  - a **live** key (`sk_live_`) only while `GET {COMMERCIAL_MODE_URL}` answers `live`. No address, no answer or any other answer means no;
  - any other key, or none, starts nothing.

  A live answer is held for 30 seconds; a refusal is never held.

**Emergency stop:** `COMMERCIAL_FORCE_OFF=true` in InfoDot's `.env`, then `php artisan config:cache`. InfoDot then reports preparation
whatever was chosen, and Finance stops starting live charges within 30 seconds. Remove the line and cache again to lift it; the chosen
mode returns.

**What stepping back never does:** end a paid licence or entitlement, stop a renewal Paystack runs on its own, stop a refund, or lock a
person out. People over the free allowance are never removed; the company just cannot add more until it pays or frees a place.

## Settings to switch on later (names only)

- InfoDot: `LICENCE_FINANCE_CONNECTED`, `LICENCE_FINANCE_URL`, `FINANCE_ENTITLEMENT_SECRET`, `PLATFORM_SUBSCRIPTION_CALLBACK_SECRET`,
  `LICENCE_SEAT_PRICE_MINOR`, `LICENCE_SEAT_PRICE_ANNUAL_MINOR`, `LICENCE_INCLUDED_SEATS`, `LICENCE_FINANCE_CANCEL_ENABLED`.
- Dot.Finance: `PAYSTACK_SECRET_KEY`, `COMMERCIAL_MODE_URL` (`https://infodot.co.za/api/commercial/mode`), `LICENCE_INFODOT_SECRET`,
  `LICENCE_PUSH_URL`, `LICENCE_PUSH_SECRET`, `LICENCE_CHECKOUT_RETURN_URL`, `LICENCE_SELLER_TEAM_UUID`, `LICENCE_SELLER_USER_EMAIL`,
  `LICENCE_CASH_ACCOUNT_ID`, `LICENCE_RECONCILE_INFODOT_URL`.

## Not yet verified

The Paystack endpoint paths and payloads in `HttpPaystackGateway` were written without Paystack's documentation and have never run
against Paystack's test mode. Phase C7 checks them with a test key before any live use.
