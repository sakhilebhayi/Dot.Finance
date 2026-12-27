# Purchase requests and orders

Off by default: `FINANCE_PURCHASE_ORDERS_ENABLED=true` turns it on. While it is off the pages answer 404 and nothing in the menus, the
search, the approval rules or the list of roles mentions it.

## What it does

One record with one life.

| Stage | What it means | What can happen next |
| --- | --- | --- |
| Draft | Someone wrote down what is needed, why, how many and the expected price | change, delete, send on |
| Awaiting approval | The business's approval rule covers the amount, or the person asking may not enter bills | approve, reject (back to draft with the reason), take back |
| Approved | It may be ordered | place the order, cancel |
| Ordered | It has a number (`PO-2026-00001`) and a supplier, and the details of both sides as they were that day | download, email, close, cancel |
| Closed, cancelled | Finished, with a reason. It stays on record | copy to a new request |

Rules the code keeps:

- Nothing is posted to the ledger. A purchase order promises money; only the supplier's bill moves it. Accounting need not be on.
- What was approved is what is ordered. An approved request and an order are never edited: they are copied to a new request, which is approved
  again. If the request named a supplier, the order goes to that supplier.
- The person who asked, and the person who sent it on, cannot approve it. The approvals engine enforces this for `purchase` as for every other kind.
- With no approval rule, someone who may enter bills needs no approval. Anyone else always does. It is the person who sends the request on
  that counts, not the one who wrote it: a bookkeeper who sends on a viewer's draft has decided to buy it, as they could have written it themselves.
- The reason for the purchase is the business's own: it is not on the PDF or in the email. The approval label carries only the record's number.
- The email is queued. The order says it was sent only once the mail system has taken it.

## Who may do what

| | Owner, finance manager | Accountant, bookkeeper | Approver | Viewer | Ordinary member |
| --- | --- | --- | --- | --- | --- |
| Ask for something | yes | yes | yes | yes | if the business allows it |
| Approve | yes | no | yes | no | no |
| Order, send, close | yes | yes | no | no | no |
| Record what arrived | yes | yes | their own requests | their own requests | their own requests, if allowed |

An ordinary member of the business sees only their own expense claims in Dot.Finance. A business can also let them ask for something to be
bought: **Controls, Members and roles, Purchase requests from ordinary members**, off until the owner or a finance manager ticks it
(`purchase_settings.members_may_request`; the change is in the audit log). Then a member:

- writes, sends, takes back and cancels their own requests, and says what arrived; every request waits for an approver;
- sees nobody else's request, and no suppliers list, bills or order PDF. They cannot name a supplier: whoever places the order chooses one;
- can still do nothing else in the ledger (`OwnClaimsOnly::OPEN_FOR_REQUESTS` is the list of pages this opens).

Turning it off closes those pages again. What was already asked for stays on record and can still be approved and ordered by the others.

## Receiving

An open order has **Has something arrived?**: how many of each line came, on which day, with a note. Whoever enters bills can record it, and
so can the person who asked for the goods. Deliveries may come in parts, and more than was ordered may be recorded, because it happens.

A delivery is never edited or deleted. A wrong one is undone with a reason and stays on record. An order with a delivery cannot be cancelled:
it is closed, saying what did not come. Nothing goes into stock and nothing is posted.

## The supplier's bill

**Enter the supplier's bill** on an order opens a bill that starts with what arrived and is not billed yet (or, when no delivery was recorded,
what was ordered and is not billed yet). Everything on it can be changed to say what the invoice says. The bill keeps its order
(`bills.purchase_order_id`), and each line knows which line of the order it bills (`bill_lines.purchase_order_line_id`). It must be from the
order's supplier.

The bill is then compared with the order and the deliveries. These are said, in words, on the bill and on the approvals page:

- more billed than arrived, or than ordered, counting earlier bills for the same order that were sent on and are not void;
- a different price for one, after any discount (not compared when the currency or VAT treatment differs, and the page says so);
- something billed that is not on the order;
- a bill for an order that was cancelled.

A difference never stops a bill, because the supplier may be right. **Save and submit** does stop at the draft when there is one, so it is read
before the bill goes on. When an approval rule covers the bill, the approver sees the same list. A business that wants a second person to look
at every bill sets a rule for bills. Supplier credit notes are not counted against the order.

## Still to build

- **Stock**: what arrived does not change a stock count.
- **From InfoDot**: a process step asking for a purchase request, as it asks for a bill today. The kind would be `purchase_request`, needing the
  capability `request-purchase`, opened at `purchases.orders.create` and shown at `purchases.orders.show`. The step is finished when the order is
  `ordered` or `closed`; a cancelled one is not finished. Built 2026-12-27, and accepted only while purchase orders are switched on. The step is
  answered by the person it is given to, or by someone who enters bills; an ordinary member needs the business's own setting too. InfoDot has
  its own switch, `CONNECT_PURCHASE_REQUEST_STEPS`: turn it on only after purchase orders are on here.
