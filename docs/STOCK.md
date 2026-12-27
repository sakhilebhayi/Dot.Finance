# Stock

Off by default: `FINANCE_STOCK_ENABLED=true` turns it on. While it is off the pages answer 404 and nothing in the menus, the search or an
order mentions it. Deliveries reach it only when purchase orders are on too (`docs/PURCHASE_ORDERS.md`).

## What it does

A business lists the things it uses up or sells, says how many it has today, and the count follows from there.

- **How many there are is the sum of the movements.** Nobody types a new number over an old one, and a movement is never edited or deleted.
- **Went out**: used, sold, damaged, lost or stolen. No more can go out than is on record: count first if there are more on the shelf.
- **Came in**: delivered on an order, bought without an order, came back.
- **Counted**: someone says what is on the shelf, and the difference is recorded. This is also how a mistake is put right. A count that agrees is
  kept, because it shows someone looked.
- **Low at**: at or under this level the item is marked, and the dashboard says so.
- An item that is no longer kept leaves the lists. Its history stays.

## Deliveries

Once a request is approved, its page asks whoever enters bills **where the goods go**, for each line:

| Choice | What happens when it arrives |
| --- | --- |
| Not kept count of | nothing, as before |
| A stock item | what arrived is added, in the same transaction as the delivery |
| Equipment we keep | nothing is counted: it belongs in an asset register, not in stock |

This can be said after the goods came. What already arrived is counted then, once. A line with the same name as an item has that item suggested,
and nothing is saved until the button is pressed. A line whose goods are counted cannot be moved to another item until its delivery is undone.

Undoing a delivery takes back exactly what it added. If some of it was used in the meantime the count can fall below none. That is not hidden:
the item says it needs a count.

The switch closes the pages. An order line that was already pointed at an item keeps counting its deliveries, so the record is right when stock is
turned on again.

## Equipment and Dot.Assets

Off by default: `FINANCE_ASSETS_LINK_ENABLED=true`, with purchase orders, stock and Dot Connect on, here and in Dot.Assets.

When equipment has arrived, the order's page offers **Add to Dot.Assets** for that line. The link carries a reference and nothing else. Dot.Assets
asks `GET /api/connect/v1/equipment/{uuid}` for the details in the person's own name, so only someone who may read these books gets them: the
description, how many are here, when the last came, the supplier, the order number and the price on the order. Dot.Assets fills in a new asset
with them. The person checks it, and someone else approves it there, like any other asset.

- Dot.Assets does not register more of a line than arrived.
- The price is what the order says. The supplier's bill can differ, and Dot.Assets says so beside the amount.
- Nothing is written here, and undoing a delivery does not remove an asset that was already made from it.

## Who may do what

Anyone who may read the books sees the stock. Whoever may enter bills (owner, finance manager, accountant, bookkeeper) keeps it. The person who
asked for the goods may say what arrived, which counts it, without seeing the stock. An ordinary member sees none of it.

## What it does not do

- **Nothing is posted to the books, and no value is shown.** A supplier's bill can already be charged to Inventory (1350); posting a delivery as well
  would count the same goods twice. Valuing stock and moving its cost to Cost of sales when it is sold is a decision for the owner and their
  accountant.
- **A sales invoice does not take anything out.** Its lines are free text and name no stock item. Record what was sold on the item.
