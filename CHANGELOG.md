## Changelog

[Unreleased] - Stock model and PHP 8.1
- Require PHP 8.1, WordPress 6.5 and WooCommerce 9.3. Stores on PHP 7.4 or 8.0 can keep using the 3.x versions.
- Reduce the stock when the payment is approved instead of when the payment session is created. While the buyer pays, WooCommerce holds the stock for the time set in "Hold stock".
- Keep the cart while the buyer pays, WooCommerce empties it when the payment is approved.
- Keep the order pending while the buyer pays and set it on hold only when the payment is waiting for confirmation (PSE, cash), so buyers no longer get the "order on hold" email just by going to pay.
- Set rejected payments as failed instead of cancelled, with the rejection reason in the order notes, and send the buyer back to the checkout to try again.
- Reduce the stock with the first approved payment of a partial payment.
- Query the payment session before WooCommerce cancels an unpaid order, so orders that can still be paid are not cancelled.
- Count only the orders of this gateway waiting for payment confirmation in the "allow pending orders" setting.
- Stop adding a "Payment pending" note on every cron run.
- Show the rejection message in the checkout block when the buyer comes back from a rejected or cancelled payment.
- Keep the payment method of the order while the buyer pays: WooCommerce replaced it with the default saved card of the buyer when the cart or the checkout was refreshed.
- Empty the cart after the payment also when the buyer is sent back to a page other than the order received page.
- Send the buyer straight to the payment service when the lightbox is not used, without going through the order pay page.

[Unreleased] - HPOS
- Support WooCommerce High-Performance Order Storage (HPOS): order data is read and written through the order CRUD and the plugin declares `custom_order_tables` compatibility.
- Read the payment meta written by previous versions in `wp_postmeta` on HPOS stores and move it to the order on the next save.
- Save the internal reference of the approved payment as the order transaction id.
- Fix the block checkout compatibility declaration, it used a wrong plugin file.
- Log warnings and errors in production, they failed because the logger was only created in test mode.
- Process in the cron task only the pending orders of this gateway, when several white label plugins are installed each one queried the orders of the others.
- Register the payment hooks once, the order pay page queried the session once per gateway instance.
- Remove the amount validation of the payment result, it compared the amount sent in the session request and never stopped the payment.
- Show one row per authorization code of partial payments in my account orders.
- Validate the classic checkout fields only when this gateway is the selected payment method.
- Use `wp_add_inline_script` for the redirection script, `wc_enqueue_js` is deprecated since WooCommerce 10.4.
- Split the gateway class into services: settings, order meta and queries, checkout validation, payment request, payment result, notification and cron.

## [3.2.7] - 2026-10-07
- Support host in cron process pending orders.

## [3.2.6] - 2026-09-01
- Resolve current component.

## [3.2.5] - 2026-08-24
- Resolve vulnerabilities.

## [3.2.4] - 2026-07-23
- Fix generate white label, keep polyfill file.

## [3.2.3] - 2026-07-23
- Fix reflected XSS on the receipt page: the process url is now read from the order meta and encoded before being inlined. [CVE-2026-11324]

## [3.2.2] - 2026-04-21
- Validate the taxes value to build the information. [#PT-19783](https://app.clickup.com/t/31051369/PT-19783)

## [3.2.1] - 2026-02-26
- Add logger adapter to use in gateway logs.

## [3.2.0] - 2026-02-24
- Set expiration time to 30 minutes by default.
- Update tracing information in logs (level and context).

## [3.1.4] - 2026-02-18
- Fix resolve translation.
- Add UAT Environment (when it applies).

## [3.1.3] - 2026-02-13
- Fix warning message when DEV endpoint not is defined on tenant config.

## [3.1.2] - 2026-02-02
- Enable custom endpoint in default client(colombia).

## [3.1.1] - 2026-01-23
- Get personalized image correctly.
- Always parse requestId to integer

## [3.1.0] - 2026-01-15
- Use sha256 as default hash algorithm in notifications.

## [3.0.0] - 2025-12-20
- Generate zips by tenant config

## [2.24.7] - 2025-03-29
- Update branding for clients

## [2.24.6] - 2025-02-24
- Add definition in cron job from HTTP_HOST to localhost, avoid notices in Multi-Sites configurations for other plugins.

## [2.24.5] - 2024-10-29
- Add dynamic plugin name.
- Ensures that the order's creation date is accessed properly [#47](https://github.com/placetopay/woocommerce-gateway-placetopay/issues/47)

## [2.24.4] - 2024-09-26
- Add manage error blocks messages.
- Add brand image in payment option.

## [2.24.3] - 2024-06-20
- Add information in the readme.

## [2.24.2] - 2024-05-16
- Change path to declare blocks compatibility.

## [2.24.1] - 2024-02-20
- Change method to get installments of the payment.

## [2.24.0] - 2024-02-07
- Support payments by blocks (required in WooCommerce >= 8.3).

## [2.23.1] - 2024-02-06
- Add fields with default configuration by tenant.

## [2.23.0] - 2023-12-20
- Allow setup default configuration (values and fields) by tenant.

## [2.22.0] - 2023-06-14
- Add branding by client country.
- Add modifiers support: UY.
- Remove time expiration for months and weeks.
- Remove customization for title and description.

## [2.21.1] - 2023-03-30
- Add UY country as option in country list.

## [2.21.0] - 2023-03-08
- Add support to use Lightbox.
- Update the payment description sent to the gateway.
- Update the validation rule for the payer's first and last name field, do not allow numbers.
- Fix messages in order detail

## [2.20.0] - 2022-10-24
- Update debug mode, allow use in PROD enviroments.
- Resolve reverse payments when the transaction is pending.
- Added Panama to countries list.
- Remove the Installment amount from the order detail.
- Support customizable app name.
- Add Honduras to countries list.
- Add Belize to countries list.
- Add validation and control the length and special characters in the description of the order sent to the gateway.
- Update plugin site information url.
- Update the message information when there are pending payments, do not show the payment authorization number.
- Fix getting payment installments.
- Remove support for custom translations of payment status. Use default translations.

## [2.19.7] - 2022-07-12
- Update headers when processing pending transactions.
- Fix error when canceling the payment process when mixed payments are inactive.
- Fix error in sonda process: undefined REQUEST_METHOD.
- Fix error when acquirer don't use installments.

## [2.19.6] - 2022-05-09
- Update dnetix/redirection package.
- Add headers when processing pending transactions.

## [2.19.5] - 2022-05-05
- Fix error with taxes.
- Add reference to order note.

## [2.19.4] - 2022-04-18
- Change payment method name on order note.
- Change Chile endpoint for test.

## [2.19.3] - 2022-04-12
- Add payment detail note.
- Fix note duplication on payment flow.

## [2.19.2] - 2022-03-24
- Change ecuador endpoint.
- Fix bug on payment result.
- Add custom notes (WIP).

## [2.19.1] - 2021-11-22
- Fix ecuador test endpoint.
- Remove country form validation.

## [2.19.0] - 2021-11-08
- Added Puerto Rico to Countries list.

## [2.18.9] - 2021-10-27
- Fixed cron job path.

## [2.18.8] - 2021-09-22
- Changed production endpoints.

## [2.18.7] - 2021-08-31
- Changed branding.

## [2.18.6] - 2021-08-19
- Updated dnetix/redirection package.

## [2.18.5] - 2021-08-19
- Updated Chile endpoints.

## [2.18.1] - 2021-05-06
- Added sonda path on admin panel.
- Fixed translations on custom image and url.

## [2.18.0] - 2021-05-06
- Added custom connection url.
- Added custom payment button image.

## [2.17.5] - 2021-04-27
- Added Chile payment gateway.

## [2.17.1] - 2020-10.23
- Updated dnetix/redirection plugin.

## [2.17.0] - 2020-10.23
- Added ico tax rate.
- Added base devolution amount to tax detail object.
- Changed PlacetoPay text to Placetopay.
- Fixed authorization code problem.

## [2.16.1] - 2020-09-02
- Fixed placetopay production url.
- Added Costa Rica to countries list.

## [2.16.0] - 2020-09-02
- Added skip result to admin panel.
- Added skip result to payment request.
- Added support to php 7.4.
- Added default status to payment order.
- Fixed notification sonda error.
- Added Costa Rica to countries list.
- Updated placetopay endpoint for production environment.

## [2.15.1] - 2019-09-23
- Update dnetix library in composer.json.

## [2.14.5] - 2019-07-10
- Added support to partial payments.
- Fix transactions detail for partial payments.
- Fix order reference number.

## [2.14.0] - 2019-06-06
- Add support for partial payments.
- Improve admin form.

## [2.13.1] - 2018-05-22
- Upgraded redirection dependency for support multiples currencies in validation.
- Added support for cancelled orders.
- Added support for countries Colombia, Ecuador(CO, EC).

## [2.11.6] - 2017-12-01
- Added status order to the page of return and a link to PlacetoPay for view order detail.
- Updated the file of translations `es_CO`.
- Added field list in configuration for the expiration in minutes.
- Added product names to the description of the request for PlacetoPay.
- Added validations to field of the checkout.
- Updated logo PlacetoPay.
- Added link in the logo to PlacetoPay site.

## [2.6.6] - 2017-11-01
- Fixed alert message was displayed in debug mode of WordPress.
