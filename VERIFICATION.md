# Verification

End to end verification of the plugin in a local WordPress + WooCommerce store, paying on the checkout
page of the payment service **test environment** with the credentials configured in the store. Every
change to the payment flow, the order statuses or the stock must pass it before it is committed.

## Run

Requirements: a local store with WooCommerce and the gateway configured with test credentials, PHP 8.1+
CLI that can load the store (`wp-load.php`), `composer`, and Node with Playwright and Chromium
(`npm i -g playwright && npx playwright install chromium`).

```bash
tests/e2e/verify.sh --wp-path=/path/to/wordpress            # build, install and run every scenario
tests/e2e/verify.sh --wp-path=/path/to/wordpress --skip-install --only=approved_on_return,rejected_then_retry
```

`E2E_WP_PATH` can replace `--wp-path`, `--client` selects the white label build (default `placetopay-colombia`)
and `--headed` shows the browser while it pays, slowed down to follow each step.

The buyer uses a real browser (Playwright): logs in, adds the product to the cart, fills the checkout
form, selects the gateway, places the order, pays on the checkout page of the service with the test card
of the scenario and goes back to the store, where the runner reads the payment details shown to the buyer.

What the run does in the store:
- Disables the WooCommerce "coming soon" mode, it shows a "coming soon" page instead of the store to customers.
- Builds the plugin from the working tree with `generate-white-label.sh` (on a copy, `builds/` is kept)
  and replaces the installed plugin. The previous one is moved to `wp-content/e2e-backups/`.
- Uses the hidden product `e2e-verification-product` (stock reset to 10 on each scenario) and the
  customer `e2e-verification-customer`, it creates them if they do not exist. The orders are kept.
- Changes the gateway settings it needs (partial payments, pending orders, limits, return page) and
  restores the merchant settings when it ends. Credentials and environment are not changed.
- Runs the cron and the unpaid order cancellation only for its own orders.

Results: PASS/FAIL per check in the console, `tests/e2e/.state/report.json` and screenshots of the
checkout form, the payment page and the page the buyer lands on in `tests/e2e/.state/screenshots/`.

Test cards are in `tests/e2e/cards.json`.

## Scenarios

Every scenario starts the same way: the gateway is offered in the checkout, placing the order sends the
buyer to the checkout page of the service with the session of the order and, **while paying**, the order
is `pending`, the stock is not reduced and the cart is kept.

When the buyer goes back to the order received page it must show, matching the order: a message for the
payment status, the order status, the order number, the total, the payment method and, when approved,
the authorization. The run prints what the page shows as `INFO`.

| Scenario | Buyer / service | Expected |
|---|---|---|
| `approved_on_return` | Pays with the approved card and goes back to the store | Order received page with the payment details, order `processing`, stock reduced once, one approval note, transaction id saved |
| `approved_then_notification` | Approved, then the notification arrives | The notification is accepted and nothing is applied twice (one note, stock reduced once) |
| `approved_by_notification_only` | Pays and closes the browser, only the notification arrives | Order `pending` until the notification, then approved |
| `approved_by_cron_only` | Pays and closes the browser, no notification | The cron approves the order |
| `rejected_then_retry` | Pays with the rejected card, then places the order again and pays with the approved card | Sent back to the checkout with the rejection message, order `failed` with the reason in the notes, stock not reduced, cart kept; the retry is approved |
| `pending_payment` | Pays with the pending card | Order received page with the pending status, order `on-hold`, stock reserved; the notification and the cron keep it on hold or resolve it with consistent stock |
| `partial_payment_then_balance` | Pays half, goes back, then pays the balance with the same session | Order `pending` with `APPROVED_PARTIAL`, the page shows the amount paid and the balance, stock reduced with the first payment; `processing` after the balance, stock reduced once |
| `buyer_cancels_payment` | Clicks "No deseo continuar" | Sent back to the checkout with the rejection message, order `failed`, stock not reduced, cart kept |
| `unpaid_order_with_open_session` | Does not pay, the hold stock time is over | The order is not cancelled while the session can be paid |
| `notification_invalid_signature` | A notification with a wrong signature arrives | Rejected, the order does not change |
| `pending_orders_blocked` | "Allow pending orders" disabled, an order is on hold and the buyer places another order | The checkout shows a message and the buyer does not reach the payment service |
| `maximum_amount_blocked` | The order is above the maximum amount | The checkout shows a message and the buyer does not reach the payment service |
| `saved_card_of_another_gateway` | The buyer has a default saved card of another gateway (WooCommerce preselects it), pays with this gateway and the cart is updated while paying (another checkout tab, a late request of the checkout block) | The order keeps this gateway as its payment method while paying and after the approval, and the order received page is the one of this gateway |
| `approved_return_to_my_orders` | The redirect page setting is "My Orders", pays with the approved card and goes back to the store | Order `processing` and the cart emptied (WooCommerce empties it only on the order received page) |

## Not covered by the run (check by hand when the change touches them)

- **Notifications sent by the service**: the test environment cannot reach a local store, the runner sends
  the notification signed with the store credentials. The service still answers the session query.
- **Pending payments resolved by the service**: the result depends on when the test environment resolves
  them, the scenario accepts `on-hold`, `processing` or `failed` with consistent stock.
- **Expired sessions**: they depend on the expiration time of the session.
- **Classic (shortcode) checkout, lightbox, emails, "My account" orders and the admin order page.**
- **HPOS**: the run reports whether it is enabled; switch it in WooCommerce > Settings > Advanced >
  Features and run again when the change touches order storage.
