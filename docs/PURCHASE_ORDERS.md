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
| Ask for something | yes | yes | yes | yes | no |
| Approve | yes | no | yes | no | no |
| Order, send, close | yes | yes | no | no | no |

An ordinary member of the business sees only their own expense claims in Dot.Finance, and that is unchanged here.

## Still to build

- **Receiving**: what arrived, how many, by whom and when, with part deliveries.
- **Matching**: a bill opened from an order starts with its lines, and whoever approves the bill sees any difference in quantity or price.
- **From InfoDot**: a process step asking for a purchase request, as it asks for a bill today. The kind would be `purchase_request`, needing the
  capability `request-purchase`, opened at `purchases.orders.create` and shown at `purchases.orders.show`. The step is finished when the order is
  `ordered` or `closed`; a cancelled one is not finished. Not accepted yet: InfoDot must not send this kind until this page says so.
