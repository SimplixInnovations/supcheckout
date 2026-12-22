=== SUPCheckout for UPayments ===
Contributors: simplixinnovations
Tags: woocommerce, payments, payment gateway, upayments
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.0
License: MIT
License URI: https://opensource.org/license/mit/

Take UPayments payments in WooCommerce: Classic and Block checkout, saved cards and subscription checkout.

== Description ==

**SUPCheckout for UPayments** adds UPayments as a payment method to your WooCommerce checkout. Shoppers pay on UPayments' hosted payment page, and SUPCheckout confirms every payment with the UPayments API before it marks the order paid.

SUPCheckout is developed and maintained by Simplix Innovations. UPayments is the external payment provider; its names and trademarks remain the property of their respective owners.

= Features =

* KNET, credit and debit cards, Apple Pay, Google Pay and Samsung Pay, as enabled on your UPayments account.
* Classic checkout and the Cart and Checkout blocks.
* High-Performance Order Storage (HPOS) and the classic order storage.
* Saved cards for logged-in shoppers (optional).
* Subscription products, paid at checkout. Automatic renewal charges are paused for now: SUPCheckout sends no automatic renewal charge, so collect renewals manually or by payment link.
* One additional merchant (multi-merchant split) with its own commission settings (optional).
* Test Mode against the UPayments sandbox.
* Arabic translation included.

Not supported: automatic WooCommerce refunds (refund in your UPayments dashboard) and splits across more than one additional merchant.

== Installation ==

1. Install and activate WooCommerce.
2. Install and activate SUPCheckout for UPayments.
3. Go to WooCommerce > Settings > Payments and open UPayments.
4. Enter the API Key and the Secret Key (HMAC) from your UPayments dashboard (Payment Gateway Details > Merchant API Detail). UPayments rejects requests that are not signed with the Secret Key. In live mode the payment method is not offered at checkout until both are saved.
5. Turn on Test Mode first and place a test order. With UPayments' published public sandbox API key, SUPCheckout signs with UPayments' published sandbox secret, so you can try it before you have an account.
6. Turn off Test Mode, enter your live keys and enable the payment method.

== Frequently Asked Questions ==

= Does SUPCheckout process payments itself? =

No. UPayments processes the payment on its hosted page. SUPCheckout connects your WooCommerce store to it.

= Is SUPCheckout made by UPayments? =

No. Simplix Innovations develops and maintains SUPCheckout. UPayments is responsible for its payment platform, merchant accounts and settlement.

= Why is a payment method missing at checkout? =

SUPCheckout shows only the methods your UPayments account has enabled, and some wallets need a supported device or browser. In live mode the payment method also needs both the API Key and the Secret Key (HMAC).

= Are refunds automatic? =

No. Refund the payment in your UPayments dashboard and record it in WooCommerce.

= Are subscription renewals charged automatically? =

Not at the moment. SUPCheckout sends no automatic renewal charge; collect renewals manually or by payment link.

= Why does a subscription say "Card needed"? =

UPayments does not tell the store which new card a payment saved. When SUPCheckout cannot be certain, it stores no card for renewals and pauses the subscription. The first payment stays valid and nothing is charged for a renewal. To continue the subscription, the customer buys it again.

= I used the UPayments plugin before. What happens to my orders and saved cards? =

They keep working. SUPCheckout pauses itself while the UPayments plugin is active, and tells you to deactivate UPayments on the Plugins screen. It never activates or deactivates another plugin, and never deletes the UPayments plugin's own settings, tables or pages; Finalize removes only the legacy copies SUPCheckout shares with it once they verify equal, and WordPress's Erase Personal Data tool erases the UPayments tokens on the shopper's orders on request. The switch (`wp supcheckout takeover`) copies your UPayments settings and payment data to SUPCheckout's own names and keeps the originals, and the old UPayments callback address keeps working. A new store without UPayments data uses SUPCheckout's own names from the start.

= What happens to my data when I delete the plugin? =

Uninstall keeps your settings, orders, saved-card tokens and subscription data. Nothing is deleted silently.

== External services ==

SUPCheckout connects to the UPayments payment API, operated by UPayments (Kuwait), to create and verify payments. It is required: the payment method cannot work without it. Nothing is sent on activation, and nothing is sent until an administrator saves UPayments credentials and enables the payment method, or runs a setup check, the self-test or the switch from the UPayments plugin.

Hosts: https://apiv2api.upayments.com/api/v1/ (live) and https://sandboxapi.upayments.com/api/v1/ (Test Mode). Every request carries the merchant's API Key and is signed with the merchant's Secret Key (HMAC) in the X-Signature and X-Timestamp headers.

When data is sent, and what:

* Checkout page shown, at most about once a minute per store (check-payment-button-status): which payment methods the merchant account has enabled. Sent: the API Key only.
* Place order (charge): the payment is created. Sent: the order ID (also as the payment reference ID) and description, amount and currency, line item names, prices and quantities, the shopper's name, email and phone, a customer ID made of the billing phone number and the WordPress user ID (customer.uniqueId), the store's return, cancel and notification URLs, the selected payment method, the order language, and, when the shopper saves or uses a card or buys a subscription, the customer token and card token. With multi-merchant on, the additional merchant's IBAN and commissions.
* Saved cards and subscriptions, logged-in shoppers only (create-customer-unique-token, retrieve-customer-cards): when a shopper saves a card (with saved cards on) or buys a subscription, a random customer token is registered with UPayments, and that shopper's saved cards are listed. After a subscription is paid with a new card, the list is read up to three more times within about 7 hours, to find the card for renewals. Sent: the customer token.
* Payment status (get-payment-status/{track ID}): when the shopper returns from UPayments, when UPayments notifies the store, again after 1, 2, 4 and 8 minutes when an answer is unclear, and hourly for unpaid UPayments orders up to 48 hours old. Sent: the UPayments track ID.
* Payment status by session (get-payment-status?session_id={session ID}): hourly (every five minutes while many are waiting), from 45 minutes to 48 hours after a payment request, when neither the shopper's return nor the UPayments notification has reached the store. Sent: the UPayments payment session ID.
* Administrator checks: the switch from the UPayments plugin, and the setup checks and self-test an administrator runs (REST or WP-CLI), run the same payment-method check (check-payment-button-status) with the saved credentials, one signed request per run, even when the payment method is not enabled yet. Sent: the API Key only.
* Subscription renewals (auto-deduct): paused, nothing is sent. When a future version enables them, a renewal sends the amount, the customer and card tokens, and the shopper's name, email and phone.

UPayments terms of service: https://upayments.com/en/terms-of-service
UPayments publishes no separate privacy policy page; its privacy terms are part of the same Terms of Service.

== Privacy ==

SUPCheckout adds no analytics, tracking or advertising, and never stores card numbers. It stores the UPayments references of each order (such as the UPayments order and track IDs) and, for shoppers who save a card or buy a subscription, the UPayments customer token and card token. For a subscription paid with a new card, the card token is stored only when it is certain which card it is; until then the order keeps keyed digests of the shopper's saved cards, never the cards themselves, and the erase tool removes them. For at most 48 hours an order also keeps the UPayments payment session ID or track ID of each payment request, to find a payment whose confirmation never reached the store; the erase tool removes it. WordPress' personal data tools (Tools > Export Personal Data and Erase Personal Data) export the customer and card tokens, shown masked, and erase them. The order references are not exported by SUPCheckout and are kept by the erase tool, as the payment record of the order; the erase tool also keeps a token an active subscription still needs. A customer token in a shopper's profile that SUPCheckout did not save (`customer_unique_token`, a name the UPayments plugin uses) is another plugin's data: the export tool lists it, masked, and the erase tool keeps it; the administrator or the plugin that saved it removes it. Its report says what it kept and why.

== Credits ==

SUPCheckout began as a fork of the MIT-licensed UPayments WooCommerce plugin by UPayments Company (https://github.com/upaymentskwt/woocommerce). It has since been rewritten and is maintained by Simplix Innovations. It is not affiliated with or endorsed by UPayments.

== Source code and build ==

The full source is public at https://github.com/SimplixInnovations/supcheckout. The JavaScript and CSS in this package are not minified. The repository also holds the admin interface under development (TypeScript in `assets/admin/src/`, not part of this package yet). To build it, use Node.js 24.21.0 and npm 11.19.0 (pinned in `.nvmrc` and the `engines` field of `package.json`; `engine-strict` in `.npmrc` refuses any other version) and run `npm ci --ignore-scripts && npm run build` in a clone of the repository.

== Changelog ==

= 0.1.0 =
* Initial release.
