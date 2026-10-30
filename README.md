# community_store_order_editor

Full CRUD for [Community Store](https://github.com/concretecms-community-store/community_store) orders.
The store's own Orders page only lets an admin change the fulfilment status and the paid / refunded / cancelled
flags; this package adds **Dashboard › Store › Order Editor** (next to Orders, which stays untouched):

- **List**: all orders with search (order id, transaction reference, customer details), payment state filter
  and a customer filter; links into the store's order page and into the editor.
- **Create**: a new order for any customer (or no account), with date, payment method, shipping method,
  status, notes, contact details and totals. Items are added afterwards on the edit page.
- **Edit**:
  - header: customer, date, payment method (a configured one or free text), shipping method and
    instructions, transaction reference, notes, contact / billing / shipping text attributes;
  - items: add store products (with an optional price override) or free-text lines without a product,
    change name, SKU, quantity and price of every line, remove lines;
  - totals: shipping, tax, included tax, tax label and the order total, which can be set by hand or
    recalculated from items + shipping + tax;
  - payment state: mark paid (fires the store's payment events, like the store's own "Mark Paid"), reverse,
    mark refunded with reason, reverse, mark cancelled (fires the cancel event), reverse;
  - fulfilment status with comment and the status history.
- **Delete**: removes the order with its items, item options, attributes, discounts and status history.
- **Bulk-create** (like the credit manager's "Bulk Add Transactions"): the same order for every active user of a
  group or for all active users, with a label, date, payment method, status, notes and any number of product or
  free-text lines, optionally marked paid right away. Each run carries a batch id; the created orders are
  recorded in `csOrderEditorBulkOrders` (unique per batch and user), so a double submit or a re-run after an
  error creates every user's order once. The order list can be filtered by batch and shows the batch on each
  order; past batches are listed on the bulk page.

- **Automatic fulfilment status** (Dashboard › Store › Order Editor › Automatic fulfilment status), so the store's
  starting status can serve as the team's to-do list: every product type can name the order status its items reach
  once the order is paid (e.g. *Delivered* for tickets), or keep manual fulfilment (e.g. meals that are handed out).
  With "already when ordered" a type reaches its status as soon as the order is placed, paid or not (fees, debts:
  nothing to hand out, the payment state is shown on its own). One more rule covers items without a product type
  (untyped or deleted products, free-text lines). On `on_community_store_order_created` and
  `on_community_store_payment_complete` (and after a bulk run without "mark paid"), an order that still has the
  starting status moves on only if every item has a rule that applies; mixed orders get the least advanced status
  (status sort order), orders with a manually fulfilled item stay. Cancelled and refunded orders are left alone, so
  are orders whose status was already changed (Quick POS, event tabs). A button applies the rules once to the
  existing orders. Config keys: `community_store_order_editor.fulfilment.after_payment` (product type ID, 0 = no
  type → status handle) and `….fulfilment.on_placement` (type IDs).

Every change is a token-protected POST. Nothing is sent to the customer by the editor itself; marking an order
paid runs the store's post-payment steps exactly as the store's Orders page does.

API: `CommunityStoreOrderEditor\Service\OrderEditor`.

## Upstream candidate (TODO)

The automatic fulfilment status is meant to be offered to
[Community Store](https://github.com/concretecms-community-store/community_store) as a pull request.
`CommunityStoreOrderEditor\Service\FulfilmentStatus` does not depend on the editor; in the store it would become:

- two columns on `ProductType` (e.g. `ptFulfilmentStatus`, an order status handle, and `ptFulfilmentOnPlacement`)
  edited on the product type form, plus store settings for items without a type, instead of our config keys;
- `apply()` called at the end of `Order::add()` and `Order::completePayment()` instead of the event listeners;
- the "apply to existing orders" button on the store's order status settings.

Separate upstream bug found on the way (worth its own PR): `OrderStatusHistory::getForOrder()` sorts by `oshDate`
only. A second status change within the same second (order created and paid in one request) is then not seen as
the current one, and `updateOrderStatusHistory()` → `Order::updateStatus()` keeps writing identical rows until the
clock moves on (~80 rows in a test). Fix: `ORDER BY oshDate DESC, oshID DESC`. `FulfilmentStatus::recordStatus()`
works around it by dating its entry at least one second after the previous one.
