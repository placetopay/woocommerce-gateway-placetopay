# WooCommerce functions

WooCommerce functions and hooks used by the plugin whose behavior is not obvious from their name. When
one of them is used in the code, its description and the reason the plugin uses it are here, so the code
does not need to repeat the explanation in every place it is used.

Functions whose name already says what they do (`wc_get_order`, `wc_get_orders`, `wc_add_notice`,
`wc_get_logger`, `$order->has_status()`, ...) are not described.

## Orders

### `$order->update_status($status, $note)`
Changes the order status, adds the note to the order and saves the order.

Saving the new status fires the `woocommerce_order_status_{status}` hooks, so besides the status change
WooCommerce sends the emails of that status and changes the stock (see [Stock](#stock)): it is not only a
status change.

### `$order->payment_complete($transactionId)`
Marks the order as paid: saves the transaction id and the paid date, changes the status to `processing`
(or `completed` when every item is virtual and downloadable) and reduces the stock.

It only works when the order is `pending`, `on-hold`, `failed` or `cancelled`, for any other status it
does nothing and returns `false`.

Used by the plugin in:
- `src/Payment/PaymentResultHandler.php`: when the payment is approved, with the internal reference of
  the approved transaction as transaction id.

### `$order->is_paid()`
Returns `true` when the order status is one of the paid statuses, by default `processing` and
`completed`. It does not check the payments of the order.

Used by the plugin in:
- `src/Payment/PaymentResultHandler.php`: a rejected or failed result does not change an order already
  paid to `failed`.

## Stock

WooCommerce marks an order once its stock is reduced, so the stock functions are idempotent: reducing
an order already reduced, or increasing an order that was not reduced, does nothing. They also do
nothing when stock management is disabled in the store settings.

### `wc_maybe_reduce_stock_levels($orderId)`
Reduces the stock of the order items if it was not reduced yet.

WooCommerce calls it on its own when the payment is completed (`$order->payment_complete()`) and when
the order changes to `processing`, `completed` or `on-hold`.

Used by the plugin in:
- `src/Payment/PaymentResultHandler.php`: when a partial payment is approved. The order goes back to
  `pending` so the buyer can pay the balance with the same session, and WooCommerce restores the stock
  of `pending` orders, so it is reduced again after the status change to keep the stock for the buyer
  from the first approved payment.

### `wc_maybe_increase_stock_levels($orderId)`
Restores the stock of the order items if it was reduced.

WooCommerce calls it on its own when the order changes to `cancelled` or `pending`, and to `failed`
only since WooCommerce 11.0.

Used by the plugin in:
- `src/Payment/PaymentResultHandler.php`: when the payment is rejected and the order changes to
  `failed`. In WooCommerce versions before 11.0 the stock is not restored for `failed` orders, and it
  may have been reduced by a partial payment or by versions of the plugin that reduced it when the
  payment session was created.

## Hooks

### Gateway instances
WooCommerce creates the payment gateways from the `woocommerce_payment_gateways` filter more than once
per request, and the plugin creates its own instances too, so everything registered in the gateway
constructor is registered once per instance.

Used by the plugin in:
- `src/GatewayMethod.php`: `init()` registers the payment hooks only for the first instance
  (`$paymentHooksRegistered`), otherwise every callback would run once per instance.

### `woocommerce_receipt_{gatewayId}`
Action fired on the order pay page (`$order->get_checkout_payment_url(true)`) for the gateway of the
order. It can run more than once in the same request.

Used by the plugin in:
- `src/GatewayMethod.php`: with the lightbox, `process_payment()` sends the buyer to the order pay page and
  `receiptPage()` opens the payment there. With redirection the buyer goes straight to the payment service.
- `src/Checkout/RedirectionScript.php`: the script is added only if it is not already enqueued, because
  the hook can run more than once.

### `woocommerce_api_{name}`
Action fired when a request reaches `/?wc-api={name}` (or `/wc-api/{name}/`). WooCommerce ends the
request after the action runs.

Used by the plugin in:
- `src/GatewayMethod.php`: `checkResponse()` receives the buyer when returning from the payment session.

### `woocommerce_cancel_unpaid_order`
Filter applied by WooCommerce before cancelling a `pending` order that was not paid within the
"Hold stock (minutes)" setting (WooCommerce > Settings > Products > Inventory). Cancelling the order
restores its stock. The filter receives whether the order will be cancelled (by default only orders
created in the checkout) and the order.

Used by the plugin in:
- `src/Order/UnpaidOrderGuard.php`: before WooCommerce cancels an order of the gateway, its session is
  queried and the result applied, so an order paid or with a payment in process is not cancelled.

### `woocommerce_store_api_cart_update_order_from_request` and `woocommerce_store_api_checkout_update_order_meta`
Actions fired by the Store API (cart and checkout blocks) after it refreshed the order of the checkout in the
session: the first one after a cart update, the second one when the checkout is read (opening the checkout
page), updated or placed. A `pending` or `failed` order stays the order of the checkout while the cart does
not change, also while the buyer is paying on the payment service. The refresh
(`OrderController::update_order_from_cart()`) sets the payment method id of the order to the default one of
the buyer: the default saved card, else the method chosen in the session, else the first enabled gateway.
The title is not changed. The order is saved before the action.

Used by the plugin in:
- `src/GatewayMethod.php` (`keepPaymentMethodWhilePaying`): the order of a payment session of the gateway
  keeps the gateway as its payment method, otherwise the order received page, My account and the plugins
  of other gateways treat it as an order of the default saved card's gateway.
