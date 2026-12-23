# Changelog

All notable **SUPCheckout for UPayments** product changes are documented here.

The project is still in pre-release engineering hardening. Entries below are engineering milestones and do not imply a merchant-facing stable release. The independent Simplix development line is `0.x`; `1.0.0` remains reserved for the first release that satisfies the stable-release gates.

## [Unreleased]

### A second payment for the same order

- **A second real payment is no longer overlooked.** A customer can pay two payment pages of one order. When the notification of one payment came while UPayments could not be reached, and the other payment was then recorded, SUPCheckout deleted the first notification without ever checking it. The order showed one payment, and nobody was told about the second one. Now that track ID goes to the queue of automatic checks before the other payment is recorded. If it was paid too, the order gets the existing private note about an additional payment, once, and the merchant can refund it. The order stays paid once: no second email, stock change or status change.
- **It does not matter how the first payment is recorded:** by a notification, the customer's return, an automatic check or the lookup of the payment session. The same holds for two tries on one payment page, for a second notification that arrives while the first payment is being recorded, and for a payment page that UPayments had reported as not paid yet or as declined, but not finally.
- **A check no longer works with an old copy of the order.** SUPCheckout can wait up to 15 seconds for an answer from UPayments. When the merchant refunded the order in that time, or another payment of it was recorded, a check of an earlier payment page could set the order back to paid or replace the recorded payment without telling anyone, and a customer who paid again could be sent to a new payment page for an order that was already paid. Now SUPCheckout reads the order again from the database after the wait: a refund stays, and the first payment stays.
- **A payment that SUPCheckout was asking about is not forgotten when the order changes in that time.** Unless UPayments has given a final answer, SUPCheckout asks again within minutes, as far as the usual limits allow. When the customer has opened another payment page, a payment on the earlier one is still recorded with its own plan. When the payment method was changed, or the order is already paid, the payment is noted for the merchant and the order stays as it is. When the order total was changed, the order is not marked as paid and a private note names the payment. When the final answer is that the payment was captured only in part, voided or refunded, the order gets one private note about it, whatever changed in the meantime, and its status stays. An order that was deleted stays deleted.
- **An order that is cancelled while the customer starts to pay** now shows "Your order was cancelled." at the checkout instead of the "Thank you" page, and the cart stays.
- **What this costs:** an ordinary payment is saved as often as before; the order is read again from the database just before and just after it is recorded, and once more when a customer starts a payment. When another payment page is still open at UPayments, its track is asked about up to four more times. The same goes for a try that was declined, not finally, followed by a successful try on the same page: one more save of the order, one queue check and up to four more status requests. When UPayments refuses a status check, for example with HTTP 403, it is now asked up to four more times too.
- **Limits:** the queue holds three tracks per order. When it is full, the oldest check is dropped and a private note asks the merchant to look in the UPayments dashboard. The payment that is being recorded is not dropped for another one: it stands beside the three until it is recorded. After a stop at that moment four tracks wait. If UPayments then does not answer the next check, or another track arrives first, the oldest one is dropped with the same general note, and that can be this payment. When WooCommerce cannot record several real payments of one order, more than four can wait for a while. When two server processes work on one order at the same instant, a second notification can still be lost: both must read and write the order's list of tracks within the same few milliseconds. The UPayments dashboard then shows that payment, but the order does not. On a refunded order nothing is checked, as before. A payment whose notification never arrived and whose payment page cannot be looked up stays unknown.

### A server that stops while a payment is being saved

- **A payment is no longer lost when the server stops in the middle of saving it.** WooCommerce writes an order row by row. SUPCheckout removed the track ID the notification had brought in the same step that stored the confirmed one. A process killed between these rows left an order without any track: it stayed unpaid, no automatic check found it again, WooCommerce could cancel it, and the customer could pay a second time. Now the first copy stays until the confirmed one is stored, so the hourly check finishes the payment, once. With the classic order storage this could happen to every payment, with WooCommerce's own order tables (HPOS) to one that UPayments first reported as not paid yet or as a decline that is not final.
- **The same for a payment of an earlier attempt, or a second try on the same payment page.** Its confirmed track ID is saved before the payment is recorded. This is one more save of the order, for these payments only.
- **A check of such a payment that never ran is scheduled again.** When the server stops before the check is scheduled, or while it runs, the next hourly check schedules it anew, for orders of the last 48 hours. This adds one order search per hour and asks UPayments nothing by itself. A check that is cut off every time ends after eight, with a note, and an order that another plugin stops from being saved gets no new check. When a plugin refuses to save the paid status, WooCommerce has already sent its emails, so the payment is not run a second time, also when the plugin refuses every later save. The order then stays unpaid, with WooCommerce's own notes.
- **Starting another payment no longer risks the earlier one.** When a customer went back and paid again, SUPCheckout deleted the UPayments order ID of the order and inserted the new one. A server that stopped in between left the order without it, and a payment on the earlier payment page was then refused, or recorded without the subscription plan it was made with. Now the earlier attempts and their plans are saved first, and the order ID is changed in place. This is one more save of the order's fields, only for a second or later attempt. The customer sees the new payment page only after everything is saved; after a stop the checkout shows an error and the customer can try again.
- **Nothing else changes:** a payment is still recorded only after UPayments confirms it, and its emails, notes and stock are the same. An ordinary payment is saved as often as before, with one exception: when a check was already waiting and UPayments then reports the payment as not paid yet, or as a decline that is not final, the order is saved once more.
- **Limits:** a stop after WooCommerce has written the paid status can still leave out the stock reduction or an email, as with every payment method. A stop before the notification is kept is like a notification that never came: the lookup of the payment session then finds the payment, except for a second try on the same payment page.

### The signature of UPayments notifications

- **SUPCheckout now checks the UPayments signature of a payment notification, as extra protection.** It never decides a payment: every payment is still confirmed by asking UPayments directly. A notification without a signature, or with a wrong or expired one, is processed and answered exactly as before, because UPayments does not send a notification again.
- **Made-up notifications no longer use up the status checks a real one needs.** SUPCheckout sends at most 30 status checks a minute. A notification with a valid signature can use three of them that unsigned ones cannot. The last three stay with the automatic re-checks (before this check: the last six). When re-checks have already used those places, a signed notification waits for its own re-check, as before.
- **The setup checks show it.** They give the time of the last notification with a valid signature. They warn when the signatures of three notifications, at least ten minutes apart, could not be confirmed although UPayments accepted SUPCheckout's own signed status check for each of them. The Secret Key (HMAC) in use is then right, and the warning says that it alone needs no change for payments to work. It ends with the next valid notification, with a changed Secret Key (HMAC), or 7 days after the last failure. A signature in a format SUPCheckout does not know, and a store that has not seen a confirmed one yet, are shown as information; the time of the last valid one stays visible. While UPayments refuses SUPCheckout's own requests, the check only points to the Secret Key (HMAC) check. When the last known refusal is more than a day old and nothing newer is known, it gives the time of that refusal and says no more.
- **The setup checks now read the right settings before a switch.** On a store that has not been switched to SUPCheckout's own names, or was rolled back, they reported that no Secret Key (HMAC) was saved although a working one was. They now read the settings the payment method itself uses, and ignore a leftover copy under the other name. Results on switched and new stores do not change.
- **What is compared:** the time (60 seconds in both directions), the store's own configured address with the requested path, the unchanged content, and the order the notification is about. The host name a request claims is never trusted.
- **What is stored:** one small option, `supcheckout_webhook_signature_v1`, with three times, a count and a reason. It holds no payment, customer or key, and is not loaded on every page.
- **Together with missing or wrong keys:** a signed notification is kept, held and checked again like any other, and a refused request of SUPCheckout never counts as a failed signature. Of all settings changes, only another Secret Key (HMAC) in the settings the gateway reads ends the warning.
- **Not checked:** the customer's return, a notification larger than 64 KB, and any notification while no Secret Key (HMAC) applies. A notification sent as `multipart/form-data` never matches, because PHP does not keep its raw content. All of them are processed as before. The check follows the UPayments documentation and its published example; it has not been tried with a real UPayments notification yet.

### Payments whose notification came while the API key or the Secret Key was missing or wrong

- **Such a payment is no longer lost.** Without working keys SUPCheckout cannot ask UPayments about a notification, so it keeps the notification and leaves the order pending. Until now the next hourly check counted as done although nothing had been asked, the order then waited 6 hours, and WooCommerce could cancel it as unpaid. A check that the keys made impossible no longer counts, and it uses up no try of an earlier payment attempt or of a lookup.
- **Open orders are checked about a minute after working keys are saved.** This happens when the API key, the Secret Key (HMAC) or test mode really changed. Orders whose notification was never checked come first, also those that an earlier version had already set aside. One such check covers up to 10 orders. While orders with an unchecked notification are left, another check follows five minutes later, until none are; before, the rest could wait up to 6 hours. It stops when UPayments refuses the signature again, or when another plugin stops a hundred of the checked orders from being saved. An order that cannot be saved is asked about once by these checks, so its emails are not repeated by them. Only orders of the last 48 hours are checked.
- **Without both keys the hourly check asks nothing and changes no order.** When UPayments refuses the signature, the run stops after that one request.
- **WooCommerce no longer cancels such an order as unpaid.** The order stays pending until UPayments answers, for at most 48 hours after it was created, and one private note says why. This covers a missing key, a refused signature, an API key that UPayments refuses with HTTP 401, and a time when UPayments cannot be reached. An order that UPayments has answered about is treated as before.
- **A made-up notification gains nothing.** The first answer from UPayments ends the hold. An order can only be held while the same problem also stops new payments, so nobody can create orders to hold.
- **The takeover preflight says where to enter the Secret Key** when the official UPayments plugin is active and has no field for it.
- **After a wrong Secret Key, the preflight and the setup checks name that key, also when a customer opened the checkout a moment before.** That checkout uses the one availability request UPayments allows per minute, and only the refusal was remembered, not its reason, so the message was about the API key. No new request is sent.
- **Limits:** a queued notification of an *earlier* payment attempt is checked for up to about an hour, then a note asks for a manual check. WooCommerce can still cancel the order as before when UPayments answers with HTTP 403, with server errors for a long time, or, with test mode set wrongly, that it does not know the payment (HTTP 404 looks the same as a made-up notification). How UPayments answers a wrong API key has not been confirmed on a real account. If the server stops while UPayments is being asked with a wrong key, the order can be left without this protection.

### Automatic subscription renewals: how a charge ends, still switched off (A1-01)

- **Automatic renewal charges stay blocked.** Nothing a merchant or a customer sees changes while they are blocked: this entry describes what happens once they are switched on. No setting, filter or option can switch them on.
- **Only UPayments' authenticated status decides a renewal.** After a charge, SUPCheckout asks for the status of its track up to five times in 24 hours. The renewal order is paid only when the payment is captured and marked as final, and the track, order ID, reference, amount and currency are those of that one renewal and the payment ID belongs to no other order. A final decline closes the order. Everything else is held for a person. The same rule applies on every path: a UPayments notification or a returning customer cannot pay a waiting renewal order with less. An answer that is not final changes nothing, but its track ID is kept on the renewal order, so SUPCheckout can ask again even when the answer to the charge itself was lost. When UPayments could not even be asked about the notification, each later check, and closing by hand, asks with the track ID it brought, and keeps it only when it belongs to this renewal. A payment that another order already has is named in a private note on the renewal order. An answer about this charge with another amount or currency is told as one that does not match. It also works when the notification arrives first, later or twice, and after a crash in the middle: the private note may then be there twice, but it is never missing.
- **A charge never stays open for good.** A charge without a track, or whose check was lost, becomes a held renewal within about a day, so it cannot block a switch from the official plugin or a rollback for good. This goes on when subscriptions or automatic charges are switched off after the charge was sent, and the merchant can still work on it. A check that SUPCheckout's own request limit refused is made later and is not counted.
- **The next period starts where the paid one ends.** This holds for every plan, at month ends, at clock changes and in the time zone of the store. After a decline the same period is not charged again. A month without the billing day moves the date into the next month, and it stays there, as in the official plugin: a monthly subscription of 29, 30 or 31 January is due next on 1, 2 or 3 March (one day earlier for the last two in a leap year, and 29 February for the first), and from then on that day of the month.
- **A payment for a renewal order that was already closed is recorded,** and a private note tells the merchant. When a payment cannot be recorded completely on its renewal order, a private note on the subscription order gives its IDs and says what to do.
- **The merchant can settle a held renewal on the subscription order.** "Check the payment again" asks for the status once more. "Close without a payment" ends the renewal after the merchant has checked the UPayments dashboard and confirmed that; a private note records who did it, and the result says so when UPayments gave no clear answer or none at all, or when SUPCheckout could not ask at all. SUPCheckout looks at the renewal order once more right before it closes the renewal; a payment that arrived by then is recorded instead. When another process is working on the renewal order at that moment, nothing is changed and the merchant tries again. A final payment that UPayments confirms, but that another plugin stops from being saved, is not closed. Neither sends a charge or marks a renewal as paid. A charge that SUPCheckout has no track for, but that the dashboard shows as paid, cannot be recorded: the merchant refunds it there and closes the renewal.
- **Missing or wrong keys lose no renewal.** The renewal order stays on hold, and the renewal is held once its checks are used up. When working keys are saved, SUPCheckout also asks about the waiting renewal orders of the last 48 hours whose notification it could not check, after the ordinary orders and ten at a time, until none are left. For an older one, or one without a notification, the merchant uses "Check the payment again". That button now says when the API key or the Secret Key (HMAC) is the reason. A signature on the notification changes none of this: a renewal is paid only by the authenticated, final status.
- **A subscription whose rollback clean-up is not finished is not charged.** After a rollback, an order that could not be saved can have a value, such as a cancellation, only under its new name. The engine reads the old names there, so it now leaves such an order alone until the rollback is complete.
- **The store gets the "New order" email for a paid renewal,** once. The older WooCommerce reports leave renewal orders out until they are paid, as WooCommerce Analytics already does. Known limit: the "top seller" line of the WooCommerce status box on the WordPress dashboard still counts them, because WooCommerce offers no way to leave an order out there.
- **A charge request that UPayments refuses is held too.** UPayments does not document that a refused request (HTTP 422) took no payment, so SUPCheckout never assumes it.
- **The next billing date on the order and in My Account will be the date the renewal engine charges.** It follows the last period that was paid, declined or closed. No date is shown for a paused, cancelled or ended subscription, while a renewal is open or on hold, or after a missed period.

### Automatic subscription renewals: groundwork, still switched off (A1-01, A3-04, A5-01)

- **Automatic renewal charges stay blocked.** SUPCheckout sends no automatic renewal charge, and no setting, filter or option can change that. Collect renewals manually or by payment link. The next four points describe code that does not run on a store yet, except for one record named in the third.
- **Each charge would have its own renewal order, created first.** The order is on-hold. Creating it sends no WooCommerce email, reduces no stock and uses no coupon again. Until it is paid, and while SUPCheckout is active, the customer can see it in My Account but cannot pay, cancel or re-order it: not on the account page, not by a direct link and not through the Store API. It must have the same products, totals, currency and customer as the subscription order before anything is charged. It is not in the WooCommerce Analytics sales figures until it is paid, and a refund after that is reported like any other. If nothing was sent to UPayments, the order is removed again or the cycle is held.
- **One request per billing cycle, never repeated.** Each request carries its own order ID and reference. The UPayments track ID is saved before anything else happens. A subscription has at most one open cycle, and a new period never starts before the end of the last one that was charged, whatever happens to the billing date of the order. Periods that passed without a charge are never collected: when a whole period is over, the cycle is held. A timeout or an unclear answer holds the cycle for a person to check. The answer to the request never marks an order paid.
- **A cycle whose billing data differs is held.** After a switch from the official UPayments plugin, the old and the new copy of the billing dates and status must agree when the cycle is due. Otherwise the cycle is held. It is charged only if both copies still exist and are the same again before the next billing date; a rollback, a new switch or Finalize never releases it. A rollback removes one copy. If the two differ or one cannot be read when it reads the order, due or not, it first writes that on the subscription order (`_supcheckout_billing_copies_differed_v1`, with both values as far as they can be read), reads it back and only then removes the copy; from then on every cycle of that subscription is held. A change made after the rollback has read the order counts only when it leaves a later billing date in the copy that is removed. A new switch records only a later billing date that it overwrites, not an older date or another status. When that save fails, the order keeps both copies, is held and is listed in the result, and the clean-up stays open for it; this record never keeps the store from rolling back. The record is already written today. The merchant sees these orders in the rollback's list of conflicts, and nothing else changes.
- **The merchant is told once about a held cycle.** A private order note gives the reason and what to do. A cycle that certainly sent nothing goes on by itself in two cases only, when this happens before the next billing date: both copies are still there and agree again, or the missing name, email or phone number is added. A cycle that may have been charged is never released by itself.
- **One damaged subscription no longer stops the others.** A subscription order that cannot be read is skipped with one private note (or only a log entry when WooCommerce cannot open the order at all), and the hourly run goes on with the next one.
- **The billing table has seven new columns:** the UPayments order ID of the renewal, the track ID, the number of checks and the time of the next one, the end of the paid period, the reason of a hold and the time of its note. Existing rows are kept, an interrupted upgrade continues on the next run, and an older version can still use the table. The switch from the official plugin and its rollback copy the new columns, and both wait for a charge whose result is still to come.
- **The hourly search for subscriptions reads less.** It reads up to 50 subscription orders by ID, instead of paging through every paid order.

### A rollback that meets an order it cannot save

- **The rollback names the orders.** When another plugin's code keeps an order from being saved, the result now says which orders (the first 10 IDs and the total), the error type when it is known, and the next step: in WP-CLI, the REST answer, the switch operation in the admin and the WooCommerce log. The error's own message is not shown, because it can hold personal data. The switch, the copy before it and Finalize say the same. The rollback itself gets exactly as far as before, the store keeps working, and a second run completes once the cause is gone.
- **One order no longer holds up the others.** The clean-up after the switch back, and Finalize, go on past an order they cannot save, keep that order's copies and name all such orders together at the end.
- **No value is lost with an error that WooCommerce hides.** WooCommerce catches some errors while saving an order and carries on, so the save only looks successful. The clean-up now removes the copy of a value only after it has read the value back under its old name, and moves it first when it is not there. Before, such a value could be lost while the rollback reported success.
- **The result says first that the store is switched back.** When the switch back is done and only the clean-up is open, WP-CLI, the REST answer and the admin start with "The store is back on the UPayments gateway settings" and the number of orders that still need cleaning up. Status and error codes are unchanged.
- **The check reads the database.** With High-Performance Order Storage, WooCommerce can answer from the copy of an order it keeps for the running request. After each save the takeover now drops that copy, also from a persistent object cache, so an order whose save was lost is named on both order storages.
- **Payments keep arriving while a rollback is unfinished.** An order that still carries SUPCheckout's gateway name after the switch back counts as this gateway's order until the clean-up ends. Its captured payment is recorded at once by the UPayments notification, the hourly re-check and the lost-notification lookup.

### The renewal card of a subscription bought with a new card (A1-08)

- **The card is stored only when it is certain.** UPayments saves a new card but does not say which one it was. SUPCheckout now notes which cards the customer has before the payment request, and looks again about 2 minutes, 30 minutes and 6 hours after the verified capture. Exactly one new card, with every check passed, becomes the renewal card (the UPayments card token, never a card number). A look that gets no usable answer is tried again after five minutes, up to six times, before it counts. A subscription the customer paused meanwhile gets its card too and stays paused.
- **Otherwise the subscription is paused and shown as "Card needed".** That covers no new card, several new cards, a failed read before the payment, an earlier card that is no longer listed, a card UPayments says it did not save, and a changed API key or customer token. It also covers any other payment request with the same person's UPayments customer token in the 24 hours before the payment or since, on this or another order, whoever that order belongs to and even with a saved card. A request that UPayments certainly refused does not count; one without a clear answer does. The merchant gets one private note, also when the subscription is set back to active and paused again: the payment was received, collect the next renewal manually or send a payment link. The customer is told to buy the subscription again with a saved card, which records that card. No next billing date is shown, Resume is refused, and the customer can still cancel.
- **Automatic renewal charges stay blocked.** Nothing here charges a customer.
- **Checkout makes at most one extra read,** only for a subscription bought with a new card by a customer UPayments already knows, with the short time limit of the saved-card list. A failed read never stops the checkout.
- **Subscriptions captured before this version stay as they are.** No card is ever inferred for them.
- **What it cannot see.** Payment requests sent before this version have no stored time, a payment page older than 24 hours is not counted, and SUPCheckout does not know about cards added outside this store. None of this has been tried against UPayments yet.
- **A one-time retry no longer leaves the plan of an earlier attempt on the paid order (L4).** Every payment attempt keeps its own plan until one is captured, and the captured attempt decides. An earlier subscription attempt that is paid late still gets its plan. An attempt made before this version gets the plan the order had for it, without a card. A saved card chosen for a different attempt never becomes the renewal card.
- **Pause, resume and unsubscribe take their turn with the card check.** They are decided on the latest saved state, so an unsubscribe is never overwritten. If the order stays busy, the customer is asked to try again.
- **What is stored.** Until the question is settled, the order keeps keyed digests of the customer's cards and of each attempt's plan and chosen card (`_supcheckout_card_baseline_v1`, `_supcheckout_attempt_plans_v1`). It keeps the time of each payment request with a customer token, under the user who paid, the captured attempt and the result (`_supcheckout_token_charge_v1_{user ID}`, `_supcheckout_captured_attempt_v1`, `_supcheckout_renewal_card_state_v1`). No card token or card number is in any of them or in the logs, and the Erase Personal Data tool removes the digests and the shopper's payment times older than a week, also on orders of other people. It reports the newer times as kept. The digests also go when the order is cancelled or refunded before or during the check.

### Arabic

- **Every text has an Arabic translation**, including the store admin, the setup and switch screens, the privacy tools and the error messages; 179 texts still showed in English. One subscription cart message said the opposite of the English and is corrected, and the words for "switch" and "WordPress" are now the same everywhere. The translation is machine-drafted; the owner's review is pending.
- `Special Feature` stays in English: WooCommerce stores that label on the order item.

### Payments whose notification and return never arrived

- **SUPCheckout looks for the payment itself.** If neither the UPayments notification nor the customer's return reaches the store, the hourly sweep asks UPayments which track the payment session of the accepted Charge has, from 45 minutes after the Charge. That track then goes through the same authenticated status check as every callback. The lookup answer itself never marks an order paid or failed. A verified capture can complete an order that WooCommerce cancelled in the meantime, as a late UPayments notification already does.
- **The lookups are bounded and keep up.** Ten orders a run and two requests per order (the lookup and the status check), two tries that find no payment, six runs without an answer, and nothing after 48 hours. What is left over continues in follow-up runs five minutes apart, up to 120 lookups an hour within the existing rate limit. An abandoned payment page takes two lookups. New orders come first, so many abandoned payments never stop the lookups.
- **The merchant always gets one note.** An order without a payment gets the existing "no callback received" note in the first sweep at least 45 minutes after its Charge, and its status stays as it is. When UPayments' answer is about another payment, or its details cannot be used (for example a capture without a payment ID), the note asks for a review instead.
- **An opened but unpaid payment page is not a decline.** UPayments reports it as `NOT CAPTURED` with status `PENDING`. SUPCheckout now keeps such an order unpaid and checks it again, for callbacks and re-checks too. It no longer marks it failed. A real decline works as before, and so does the same answer once UPayments flags it as final.
- **A track ID from the Charge response is only a hint.** If it is unknown or belongs to another payment, the next try asks for the session.
- **What is stored.** The order keeps the payment session ID, or the track ID UPayments already gave, for at most 48 hours in `_supcheckout_charge_lookup_v1`, with the times of the next lookup and cleanup in `_supcheckout_charge_lookup_due_v1` and `_supcheckout_charge_lookup_upkeep_v1`. They are never logged, and the Erase Personal Data tool removes them. While the plugin is deactivated or the order is in the trash, they stay until the next sweep that reaches the order.
- **Not covered:** orders charged before this version, a Charge that timed out, and saved-card or white-label responses that name neither a session nor a track. See the limits in `docs/project/PROVIDER-PAYMENT-LIFECYCLE.md`.
- **A Charge accepted while the order was being paid is remembered.** Its own capture is now recorded as a second payment in an order note, instead of being refused as unknown. The paid order's current attempt, amount and status do not change.
- **A Charge that could not be recorded leaves a note.** When the order stays locked after UPayments accepted a Charge, a private note names the payment request and asks the merchant to check the UPayments dashboard before taking another payment.
- **A re-check refused by the local rate limit keeps its attempt.** It is scheduled again without using one of the four attempts, once in a row.

### Long UPayments payment links

- **Payment links up to 2048 characters are accepted.** SUPCheckout refused any link over 250 characters, but the UPayments white-label examples for KNET, Apple Pay, Google Pay, Samsung Pay and saved cards are longer, so those checkouts would fail after UPayments had accepted the payment request. The 250-character limit still applies to the URLs SUPCheckout sends. The hosted payment page uses short links and was not affected.
- **An accepted payment request without a usable payment link is recorded on the order.** The checkout still fails, but a later UPayments callback can match the order (unless five older attempts already fill its list), and a private order note names the payment request and asks the merchant to check the UPayments dashboard. It never replaces an earlier attempt that the customer may still pay. Only the authenticated payment status can mark the order paid.

### WordPress.org readiness: directory compliance (B2, B4, S2-S11, R2)

- **The transitional `UPayments.php` shim and its basename migration are removed (S2).** No public release ever carried the shim. A pre-release install still active as `supcheckout/UPayments.php` ends deactivated when it takes this package, with its data unchanged; one activation of `supcheckout/supcheckout.php` recovers it. `Identity::LEGACY_MAIN_FILE` stays as history and the official plugin's own `UPayments.php` is still detected.
- **The package leaves out the admin bundle that nothing loads yet (S6).** `assets/admin/` and its two Arabic script-translation JSON files are excluded by `.distignore`; the release verifier rejects `assets/admin/` and any script-translation JSON whose script is not shipped.
- **Directory-ready readme and headers (B2, B4, S3, S4, S9).** `readme.txt` gains the External services section (UPayments, what is sent and when, and the terms link; UPayments publishes its privacy terms in the same Terms of Service), a Privacy section, Credits and Source code and build notes, and the contributor `simplixinnovations`. The main file declares `Requires Plugins: woocommerce`, a shorter description and the MIT License URI; `LICENSE` now carries the upstream UPayments MIT notice.
- **Request input is sanitized, or only compared (S5).** The migration admin, checkout payload and public order status read `$_SERVER` and `$_POST` through `wp_unslash()` and a sanitizer, or compare them to a fixed value; no shipped file ignores the input-sanitization sniffs any more, and the WordPress.org submission harness keeps it that way. Migration user IDs that sanitizing would change (tags, `%xx` octets) are rejected, never normalized into another user ID.
- **Fixed-shape SQL is prepared inline (S10).** Order locks, the status rate gate, the stale-claim store and the takeover copy and translation stores call `$wpdb->prepare()` in the query call itself; the only remaining unprepared-SQL ignores are the dynamic `IN (...)` lists, each built from placeholders only with every value bound.
- **The takeover REST errors and the official-plugin refusal are translatable (S11),** including a plural for the rate-limit wait.
- **Personal data export and erase.** WordPress's Export Personal Data and Erase Personal Data tools now include the UPayments customer and card tokens SUPCheckout stores, from the user profile and the customer's UPayments orders, exported masked to their last four characters, with when each customer token was saved. The tools work while SUPCheckout is paused next to the official plugin too. The eraser keeps a token an active or paused subscription needs to renew, and keeps the provider payment references of an order, each with a message saying why; it leaves WooCommerce's own order data to WooCommerce. Paged 10 orders at a time. The customer token the UPayments plugin itself saved in the user profile (`customer_unique_token`) is exported too, masked, and never erased: the eraser reports it as kept, for the administrator or that plugin to remove. It is labelled as the UPayments plugin's data only when the store shows other evidence of that plugin (the check Preflight and Finalize use), and neutrally otherwise, because the key is not namespaced.
- **Staging copies drop every stored UPayments customer token.** The staging sanitizer removes the official plugin's `customer_unique_token` user meta only when Preflight finds other evidence of the official plugin (the same gate Preflight uses to report it). It now also removes SUPCheckout's `_supcheckout_customer_token` and `_supcheckout_card_token` order meta, SUPCheckout's saved customer-token records under both prefixes (`_upay_customer_token_v2_b*`, `_supcheckout_customer_token_v2_b*`) and the token identity secret under both names.
- **The release currentness gate reads four-part builds and authenticates to GitHub (R2).** A four-part build of a certified line (such as WooCommerce `11.4.1.1`) is now stale instead of unreadable, `-a.N` tags count as prereleases, and the GitHub release list is read with the workflow's read-only token, which is never forwarded on a redirect.
- **The readme says what is sent and deleted, precisely.** External services lists the setup checks and the self-test an administrator runs (REST or WP-CLI): each sends one signed payment-method check with the saved credentials, even before the payment method is enabled. The FAQ says exactly what SUPCheckout never deletes: the UPayments plugin's own settings, tables or pages.
- **The release workflow also certifies the built ZIP as a fresh install.** The new `packaged-fresh-install` job, which the Release Gate requires, activates the package on a clean store with no seed. It then runs the fresh-install and personal data certifications.
- **`lucide-react` 1.88.0** in the (unshipped) admin bundle; its third-party notice and the Arabic script translations follow the rebuilt chunk.
- **Arabic** for every new or changed string.

### WordPress.org readiness: our own names on fresh installs (B3, I-6)

- **A new store starts on SUPCheckout's own names (B3).** On the first boot that finds no takeover-state record (activation included), `src/Takeover/FreshInstall.php` classifies the site once:
  - **fresh**, no legacy footprint: the site is recorded `finalized` with `fresh_install: true` and no cutover;
  - **legacy**, any footprint: the `idle` state the store always read as, with every legacy identity kept. A footprint is the official plugin's files or data, SUPCheckout's own legacy names, the `custom_type` term, a saved `upayments` card or an `upayments` order;
  - **unknown**, a check that cannot answer: nothing is recorded and the legacy names stay. A short, non-autoloaded retry marker (`supcheckout_fresh_install_retry_at`, never a decision) runs the scan again after 15 minutes.

  The scan is read-only and never changes existing data. Network activation classifies each site on its own first boot.
- **What a fresh store persists.**
  - Gateway, payment method and Blocks / Store API ID `supcheckout`.
  - Settings in `woocommerce_supcheckout_settings`.
  - Callback URLs on the `supcheckout` WC-API route.
  - The `supcheckout_*` options, cron hooks and billing table, and the `_supcheckout_*` order, product and user meta.
  - Product type `supcheckout_subscription` and note meta `_supcheckout_subscription_note`.
  - Subscription action POST field `supcheckout_subscription_action`.

  Before this change every store used `upayments`, `woocommerce_upayments_settings`, `custom_type` and `upay_action`. Code keyed on `payment_method === 'upayments'` or on `woocommerce_upayments_settings` sees the new names on a new store; `Keys::gateway_ids()` and `Keys::is_our_gateway()` match both.
- **Stores with legacy data are unchanged.**
  - The `wc_upayments` callback route is still served on every store, permanently.
  - Stores with legacy data keep `custom_type` and `_custom_field_id`, before and after a switch, because a product's type term is never rewritten and `_custom_field_id` is generic.
  - The subscription forms post `upay_action` until cutover and `supcheckout_subscription_action` after it; both are accepted.
- **A fresh store recognises only `supcheckout_subscription` (final review F9).** A `custom_type` product another plugin adds later keeps its own class and is not treated as a SUPCheckout subscription.
- **The update-checker names are matched exactly (final review F4).** The classification treats only the official `-V<version>` update-checker names as a footprint, as Preflight and Finalize do. The bare `upayments` slug, in options, network options or cron, does not keep a store on the legacy names.
- **Rollback, abort, Finalize and the switch have nothing to do on a fresh store.**
  - Rollback, abort and Finalize report `nothing_to_do` and write nothing.
  - The switch says the store started on SUPCheckout.
  - The self-test reports that the store has used SUPCheckout from the start.
- **A callback with a malformed track ID writes nothing (I-6).** A callback whose track ID fails `StatusVerifier::TRACK_ID_PATTERN` (a dot segment, for example) is refused before it writes the status-check limiter meta or the sweep cursor. A valid track ID is handled as before.

### WordPress.org readiness: the takeover never changes another plugin's activation or deletes its data (B1, S1, R1, R3)

- **SUPCheckout never deactivates or activates the official UPayments plugin.** WordPress.org does not allow a plugin to change another plugin's activation status. When a switch reaches its cutover, or a rollback or finalize starts, with UPayments active, the step stops with `official_active` (REST: 409 with `hint`, for example "Deactivate the plugin named "UPayments" (by UPayments Company) on the Plugins screen, not "SUPCheckout for UPayments". Then run the switch again (wp supcheckout takeover run).", and `plugins_url`, the Plugins screen searched for "UPayments Plugin", which lists the official plugin and never SUPCheckout itself; a user without `activate_plugins` is asked to have an administrator deactivate it; WP-CLI: exit 2 with the same instruction and the `wp plugin deactivate` command). After the administrator deactivates it, running the step again continues from where it stopped. A store already cut over whose UPayments is active again stops with `official_still_active` (exit 7) the same way.
- **A rollback or abort never activates UPayments.** When it leaves an installed UPayments inactive, it reports `official_inactive` with the Plugins screen link and says that SUPCheckout keeps taking payments under the UPayments gateway settings, that activating UPayments is optional, and that activating it pauses SUPCheckout. Exit code 9 is retired.
- **The `deactivate_official` / `reactivate_official` REST flags and the `--deactivate-official` / `--reactivate-official` WP-CLI flags are retired.** An older client or script may still send them: they are accepted and ignored, never an error and never recorded. The `activate_plugins` capability is now needed only for a real finalize.
- **Finalize never deletes the official plugin's data (S1).** Its options (the update-checker state included), transients, cron events, tables, customer-token user meta and "Checkout (Block)" page are kept. Finalize lists them by name in `reported.official_data` (WP-CLI: a `reported (never removed)` line) so the merchant can remove them with that plugin's own tools or leave them: SUPCheckout never deletes another plugin's data; its step is now `official_reported`, and the `official_cron`, `official_options` and `official_transients` removal counters are gone. Finalize still removes SUPCheckout's own legacy copies where they verify equal, including the `Keys`-mapped legacy names the official plugin also uses (such as `upay_process_subscriptions` cron events, verified-equal `_upay_*` order meta and the legacy billing table); S1 does not cover those. Preflight says the same.
- **On multisite, Preflight and Finalize also read the official update checker's network options (R3).** The official update-checker names in `sitemeta` (exact name or the versioned prefix, matched exactly) are reported in `network_options`; nothing there is written or deleted.
- **The bare `upayments` update-checker slug is no longer treated as official (R1).** `external_updates-upayments` and `puc_cron_check_updates-upayments` without the `-V<version>` suffix belong to whoever registered that slug, so they are never reported or touched as official data.
- **A switch whose cache purge a crash skipped finishes it.** A worker killed between the `verified → cut_over` transition and its cache purge left the purge undone for good. The next `wp supcheckout takeover run` or REST switch now plans `finish_purge` on such a store and runs the purge once.
- **The activation guard no longer touches activation.** It never filters the active-plugin options, never removes another plugin's activation hooks and never refuses an activation, on a single site or network-wide. When UPayments is activated, SUPCheckout only pauses itself and stops its own sweep. The paused notice explains the stranded-payment risk on a switched store, links to the Plugins screen and, when UPayments is network-activated, also shows on the Network Admin screens.

- Certified WordPress 6.9.12, 7.0.9, 7.1.5 and 7.2 and WooCommerce 10.8.2, 11.2.3, 11.3.2 and 11.4.1 (`Tested up to: 7.2`, `WC tested up to: 11.4`); `Tested up to` is declared in `readme.txt` only, as WordPress.org Plugin Check requires; the release currentness gate also fails closed on a newer stable WordPress or WooCommerce line; dependency and audit maintenance.
- Certified WordPress 6.9.11, 7.0.8 and 7.1.4.
- Takeover: Preflight and Finalize report the official plugin's 3.1.2 and later update-checker option and cron event (exact names; a sibling update-checker slug is never touched; Finalize keeps them, see S1 above); the official 3.2 customer-token user meta (`customer_unique_token`) is reported by user count when other evidence of the official plugin exists, and kept, never copied, changed or removed (only the personal data export reads it, masked).

### Payments: results UPayments has not marked as final

UPayments documents that a result is final only when Get Payment Status sends `isTerminalStatus` true, that `FAILED`, `CANCELED`, `ERROR` and `NOT CAPTURED` can otherwise still become `CAPTURED` until the payment link expires, and that a webhook is never resent.

- **A decline that is not final is checked again.** The order still fails at once and the customer sees the same message, but it now gets the four re-checks and, once the payment link has settled (45 minutes after the decline), a check by the hourly sweep. Before, a payment that was captured after a decline was missed when its webhook was lost.
- **A cancellation that is not final leaves the order failed, not cancelled.** The customer still returns to checkout with the cancellation notice and can pay the order again. WooCommerce treats it as a failed order, so its failed-order emails can now be sent for it. A final cancellation still cancels the order.
- **A final result is never replaced by an older answer** that is not final, and such an answer starts no new checks.
- **Earlier payment attempts.** An earlier attempt's decline that is not final stays in the bounded capture-only checks, and starting a new attempt no longer drops the checks of the previous one, also when its status could not be read yet.
- **Orders paid with another gateway.** When an order is paid with another gateway while its UPayments payment is still being checked, those checks continue. A late capture adds an order note and changes neither the order's status nor its payment.
- **Refunds of payments that were never recorded.** A final `REFUND` or `Partially Refunded` result on an unpaid order ends the checks and adds one order note; the order status is not changed.
- **Order notes.** "Manual review is required" is added only once SUPCheckout has stopped checking the order, and never for an ordinary decline. The note for an order that is still checked says that this ends when the order is no longer pending or failed. A final result that SUPCheckout does not apply, such as `Partially Captured`, is named in its note.
- **The hourly sweep works on WooCommerce's legacy order storage.** WooCommerce ignores the `meta_query` argument there, so the sweep read the oldest orders whatever their state. It also checks pending orders first, then failed orders whose callback could not be verified, then declines, so a busy hour of declines cannot delay the others.
- **Order queries after the switch to the SUPCheckout names** no longer join the order meta table once per name, which on legacy order storage could take seconds per order.
- **The rate gate keeps lookups for customers.** Re-checks and sweeps may use at most 18 of the 30 status lookups a minute, so real callbacks always keep 12.
- **Legacy order storage: two more filters work.** The My Account subscription filter lists only matching orders (it listed all of the customer's orders), and the token migration's cross-customer check no longer refuses every store with more than one customer. It still refuses when it cannot be exact.
- `CAPTURED` is applied whatever the flag says, as before.

### UPayments request signing (HMAC)

- **Every UPayments request is signed.** UPayments requires an HMAC-SHA256 signature on every API request ([HMAC Authentication](https://developers.upayments.com/reference/hmac-authentication)); production rejects unsigned requests from 2026-12-31 (Kuwait time). Charge, payment-button status, payment status, customer cards, customer token and auto-deduct now send `X-Timestamp` and `X-Signature` next to the Bearer API key, signed by one signer over the path after `/api/v1/` and the exact body sent (an empty body for GET).
- **New write-only setting: Secret Key (HMAC)** (`hmac_signature_key`), from the UPayments dashboard → Payment Gateway Details → Merchant API Detail. It gets the API key's treatment: never rendered, never returned by REST, kept on a blank save, never logged or reported. Test mode with a documented public sandbox API key and no saved secret uses the documented public sandbox secret.
- **No secret, no request.** Without a secret SUPCheckout sends nothing: in live mode the method is not offered at checkout (Classic and Blocks), a request that still reaches the transport fails with the generic error and an order note with a fixed reason code, status verification takes no rate slot, the admin sees a notice, and Preflight and the setup checks block. There is no unsigned fallback. A saved secret is trimmed; blank after trimming counts as missing.
- **A rejected signature is never retried and never decides a payment.** A `401` whose whole error value is `INVALID_SIGNATURE` or `Invalid signature` (the text the sandbox returns; trimmed, case-insensitive) shows an admin notice to check the Secret Key and the server clock until the gateway settings are next saved (settings screen, REST API or WP-CLI); the setup checks fail the Secret Key (HMAC) check when their own probe is refused for its signature, and they and the self-test warn when the server clock is more than 30 seconds off UPayments.
- **The status path cannot be changed by a callback.** A track ID with characters outside the provider's track ID characters (letters, digits, `-`, `_`) is refused before any status request, so a dot segment can never make the sent path differ from the signed one.

### Hardening batch 6: PHPStan with the real WordPress and WooCommerce stubs (A6-06)

- **PHPStan now analyses all of `src/` against the official stubs, at level 5, with no baseline.** Before, it covered about 78% of `src/` against 15 hand-written stub files, so the most payment-sensitive files (`Gateway.php`, `CustomerTokenIdentity.php`, `Scheduler.php`, `CycleClaim.php`, `SavedCardSelection.php`, `MultiMerchantContract.php` and others) were never checked, and method calls on orders went unchecked. Development only: `php-stubs/wordpress-stubs` 6.9.4 and `php-stubs/woocommerce-stubs` 10.8.1 are exact `require-dev` pins matching the WordPress 6.9 and WooCommerce 10.8 floors, and the shipped package is unchanged. `treatPhpDocTypesAsCertain: false` keeps the defensive checks on untrusted data. The 15 hand-written stubs are retired. They duplicated the official symbols or stood in for real `src/` classes. In their place are one file of symbols the official stubs lack (WP-CLI, four cache-plugin purge functions, the wpdb output constants, two runtime-defined plugin constants) and one `stubFiles` file that corrects eight upstream PHPDoc contracts, each with its WordPress or WooCommerce source. A small PHPStan extension tells the unused-method rule about 17 private seams that the permanent harnesses call through reflection. The static-analysis harness fails if a `src/` file is missing from the analysed paths, if a seam stops being private or stops being called by a test, if a `@phpstan-ignore` lacks an identifier and a reason, or if there are more than 15 ignores.
- **Clearing the 89 errors changed no runtime behaviour.**
  - Three private `Gateway` delegates had no caller anywhere, so they were removed: `compare_nonnegative_decimal_strings`, `is_valid_subscription_interval` and `truncate_provider_text`. `CheckoutPayload` keeps the real methods.
  - Some conditions the analyser proves always true or always false were removed. In each case PHP's own type rules or an earlier check already decide the result: `method_exists($order, 'is_paid')` on a `WC_Order`, a repeated `is_checkout()`, `is_array()` on an `array` parameter, the string branch of a `?DateTime` parameter, five in-loop `!== null` checks on the pagination totals that were assigned earlier in the same iteration, and a duplicate-metadata check that Section P already returns on.
  - Two order IDs are cast to string before `esc_attr()`, which casts internally anyway.
  - Eight ignores remain, each on one line with its reason. They cover superglobals that other plugins can overwrite, an Action Scheduler or WP-CLI method another copy may lack, a screen object another plugin can set, a PHPStan throw-point limitation, and two fail-closed post-loop guards. Together with the existing one, that makes nine.
- **`composer analyse` runs with `--memory-limit=2G`**, because the official stubs are large. Quality Gates still runs it through `composer quality`.

### Hardening batch 5: the "left on purpose" items that are safe to fix

- **"Show paid orders as Completed" is off on a fresh install (A1-11).** The setting defaulted to yes, so on a genuinely fresh install every verified payment was forced to Completed, skipping Processing and sending the "order complete" email at payment time on stores that ship goods. The field default is now **no**, the WooCommerce standard: paid physical orders go to Processing. **Fresh-install behaviour changes; no stored value changes meaning.** A store that has saved the setting keeps its saved value, including a store taken over from the official plugin, because the takeover copies the settings verbatim. A stored settings option that lacks the key keeps **yes**, exactly as the official 3.1.1 plugin read it (`get_option()` with a "yes" field default), and the settings screen now shows that same yes, so pressing Save does not silently flip it; a whole-array settings write (that Save, or code that saves the gateway settings array) stores the `yes` explicitly. The new default applies only when no gateway settings option exists at all.
- **The Classic and Blocks checkout UI reads correctly right to left (A4-05 rest).** On an Arabic (RTL) checkout the save-card switch sat before its label, its knob slid the wrong way, Blocks saved-card labels were left-aligned and the logo gaps sat on the outer edge. `customer.css`, `new-design.css`, the new-design template and the Blocks script now use logical properties (`float: inline-end`, `inset-inline-start/end`, `margin-inline-*`, `padding-inline`, `border-inline-end-color`, `textAlign: 'start'`). The switch knob moves along the inline axis instead of a fixed `translateX`. The switch keeps `float: right` before `float: inline-end` as the fallback for engines without `inline-end` (Chromium before 118). The "next" chevron already mirrored natively: it is U+203A, which Unicode marks bidi-mirrored, so an RTL checkout draws it pointing left, and no CSS transform is applied to it. The subscription filter select's arrow, whose `background-position` has no logical form, is mirrored by a `[dir="rtl"]` rule. The checkout template harness fails if a physical left/right property returns to any front-end stylesheet, template or checkout script, including an asymmetric four-value `margin`/`padding`/`inset`, `translateX(`, a physical corner radius or a JS `borderLeft`/`borderRight`, and requires the chevron to stay U+203A with no transform; the allowlisted cases are that background position and the switch's physical float fallback. Left-to-right rendering is meant to look the same, but it is not byte-for-byte the old CSS: it relies on logical properties (the switch keeps its physical float fallback for older engines), and the knob's travel is now set with `inset-inline-start` instead of a transform.
- **The product subscription opt-out holds on WPML translations (A4-08).** Classic checkout and the payment orchestrator read `_upay_disable_subscription` on the cart or order line's product ID only. WCML puts the translated product's ID there, and with WPML's "Don't translate" custom-field preference the translation lacks the meta, so an Arabic shopper could start a subscription on a product the merchant opted out. Both now use one reader, `Utils::productDisablesSubscription()`, which also reads the opt-out on the WPML original product (`wpml_original_element_id`). It only ever adds a restriction: a translation is restricted when it or its original opted out, and without WPML only the product's own meta counts, exactly as before. No new packaged file (no `wpml-config.xml`), and the protected meta name is unchanged. The display-only `_custom_field_id` text is translatable copy and is left to WPML.
- **A lost reconcile event no longer freezes the order's retry budget (U2 N-1).** When WP-Cron lost a per-order reconcile event (no traffic, a failed run), the hourly sweep took over for an event overdue by more than an hour, but left the event scheduled. `schedule_reconciliation()` then kept answering "already scheduled", so the order's bounded checks (60/120/240/480 s) never resumed and only the 6-hour sweep re-check looked at it. The sweep now unschedules that order's overdue events (only those overdue by more than an hour; a pending event, including a twin under the other hook name inside the takeover window, is never touched) before it reconciles, so the normal bounded scheduling resumes from the stored attempt count. The removal is logged only when WP-Cron confirms it; a refused unschedule (false or a `WP_Error`) stops there, and the sweep still re-checks the order as before. The attempt budget (at most 4) and every rate gate are unchanged, an order at the end of its budget gets the existing one-time exhausted note instead of a fifth check, and paid-state behaviour is unchanged. The unschedule is a second call site of the same `simplixpay_upayments_reconcile_order` event with the same `[order_id]` arguments, recorded in `tests/fixtures/public-surface.json`.

### Hardening batch 4: the last fixable residuals

- **One minor-unit refusal note per order (A1-03 residual).** When the order total has more decimals than its currency allows, or the currency is unsupported, SUPCheckout refuses the Charge and adds a private merchant note. Each customer retry added the same note again. The note is now added at most once per order for the same currency and decimals, through the order-meta flag `_supcheckout_minor_unit_noted_v1` (HPOS order CRUD). A different decimals count is a new fact and is noted once more. The shopper still gets the same failure notice on every attempt, and no provider call is made. The flag is never copied by the takeover.
- **The paused-renewal note lock is released only by its holder.** The per-parent note lock (`supcheckout_renewal_note_lock_<id>`) was released with an unconditional `delete_option()`. A pass that outlived the lock's TTL, and so had its lock stolen, then deleted the stealer's lock. The release is now a compare-and-delete of the holder's own `<acquired_at>:<token>` record, through the option CAS family (`OrderLock::delete_if_current()`, now public, beside `insert_if_absent()` and `replace_if_current()`). A stolen lock is never deleted by the original holder. The note itself is unchanged.
- **A transient gateway miss no longer skips the "no callback" note forever (N-2).** The hourly sweep's missing-callback check set `_supcheckout_no_callback_noted_v1` before deciding, so a run where the UPayments gateway was not loaded flagged the order without a note, and it was never selected again. The flag is now set only on a permanent outcome: the note was written, or the order permanently does not qualify (another gateway, a verified capture, a cursor, not pending). A run without the gateway leaves the order unflagged, so a later run inside the existing 30-minute to 48-hour window notes it exactly once. No provider call is made and no payment state changes.
- **The public-surface harness attributes `action_scheduler_init` by callback (N-3).** It counted entries by hook name and discounted one for ReconciliationSweep. The takeover-state boots, which are checked and never recorded, now name each callback, so the copy runner's `watchdog` and `handle_action` are matched exactly and `ReconciliationSweep::ensure_scheduled_in_background` is required exactly once in every boot. The recorded snapshot (`tests/fixtures/public-surface.json`) is unchanged. Test-only.
- **Every front-end asset is versioned by its content (M-5 rest).** Batch 2 moved only `subscription-checkout.js` to `CheckoutAssets::asset_version()`. The Classic checkout CSS (`customer.css`, used by both the new and the old design, and `new-design.css`), `new-upay.js` and the Blocks script `upayments-block.js` still used the plugin version alone (`0.1.0`), so a browser or CDN could serve an older copy with a newer page. All of them now use the plugin version plus the first 12 hex digits of the file's SHA-256, at every enqueue site: `Gateway::enqueue_scripts()`, `CheckoutAssets::enqueue_for_template()` and `PaymentMethodType::get_payment_method_script_handles()`. A unit test fails if any front-end enqueue call is versioned by the plugin version alone. The wp-admin gateway-settings assets keep the plugin version.
- **Live payment links are https (A2-02, revised by the UPayments Q12 evidence).** The Charge redirect link (`data.link`, with the `data.transactionData.redirect_url` fallback) was accepted with `http` in every mode, so a live customer could be sent to an unencrypted payment page. In live mode, which is anything but an explicit sandbox setting (an unknown mode counts as live), an https link is accepted as before; an `http` link whose host is `upayments.com` or one of its subdomains is upgraded to https, because UPayments documents `http://sandboxapi.upayments.com/get-pay-by-*` white-label wallet links and that host 301-redirects to https; any other non-https link fails closed with the existing generic checkout failure, and no payment attempt is recorded. The upgrade requires a plain DNS host name and keeps the 250-character cap. Sandbox mode keeps accepting http links unchanged. There is still no host allowlist for https links, because UPayments does not document its live hosted-page hosts.
- **"UPayments payment ID" label (owner staging observation O4).** The thank-you page and order-totals row, and the admin order panel, labelled the provider payment ID "UPayment ID". It now reads "UPayments payment ID" (`OrderPresentation::add_order_item_totals()` and the gateway's admin order panel); "Payment Status" is unchanged. `languages/supcheckout.pot` was regenerated with the documented `wp i18n make-pot` command, the Arabic catalogue merged and translated («معرّف دفع يوبيمنتس»), and the `.mo` rebuilt; the admin JSON files are unchanged. `RELEASE-ENGINEERING.md` now says that WP-CLI 2.12.0 also purges by default in `make-json`, so `--no-purge` is always required.
- **Saved-card, selected-card and subscription checkout read historical order meta the way WooCommerce returns it (H12-META).** `CustomerTokenIdentity::get_historical_meta_cardinality()` read the single row of an H12 key as `$all_meta[0]->get_value()`. Real WooCommerce keeps the row's position in the order's whole meta list and its `WC_Meta_Data` has no `get_value()`, so on a real store a present key read as duplicate/invalid, or threw an `Error` when it was the order's first meta row. Token-dependent checkout (save card, selected card, subscription) therefore failed closed at the persistence readback before the Charge, and Phase 9I migration could not run. The helper now takes the single entry with `reset()` and reads `WC_Meta_Data->value`; duplicate, non-scalar and unrecognised rows still fail closed, and every caller's blocking branch is unchanged. The test doubles now model real WooCommerce, and `tests/integration/HistoricalMetaCardinalityRuntimeTest.php` runs in every Compatibility cell. These flows need UPayments white-label, so their owner staging check waits until UPayments enables it.
- **Action Scheduler readiness probes the real class (AS-1).** `ActionSchedulerBridge::is_ready()` probed `\Action_Scheduler`; the bundled class is `\ActionScheduler`. The `did_action('action_scheduler_init')` fallback is kept. The Subscription scheduling tests now own their `$wpdb` and option store, so `tests/unit/Subscription` passes on its own.

### Payments and takeover: batch 3 follow-ups to the batch 2 final review (hardening batch 3, R1-1, R1-2)

- **A later, unrelated "could not schedule" failure is reported again (R1-1).** `_supcheckout_reconcile_schedule_failed_v1`, the flag the primary and the capture-only check share so an order gets one "could not schedule the automatic UPayments payment check" note, was never cleared. After an order was paid, or its reconciliation otherwise cleared, a later refused schedule (a late second-attempt track) added no note. Clearing the reconciliation now deletes the flag, so each failure episode is noted once and a new one is noted again.
- **Reactivating the official plugin by hand stops the hourly sweep (R1-2).** The reactivation guard lets an administrator activate the official UPayments plugin before any switch or after a rollback. SUPCheckout is then paused and runs no sweep, so its pending sweep action failed every hour until Action Scheduler gave up after five failures, and the 12-hour throttle marker could delay a resumed sweep. The guard now handles `activated_plugin`: for an activation it let through, it removes SUPCheckout's own sweep action and the `supcheckout_sweep_ensured_at` marker, the step Rollback and Abort already take. A refused activation changes nothing, a failure is isolated and never blocks the activation, and no payment hook or data is touched. The guard registers one more hook (6 instead of 5), recorded in `tests/fixtures/public-surface.json` and the coexistence harness.

### Payments: batch 2 final review fixes (hardening batch 2, I-1, I-2, M-1 to M-5)

- **No "no callback received" note on an order that got a callback.** The hourly sweep resets the cursor of an earlier payment attempt when the customer has started a new one, and queues that attempt's track on the capture-only check. The same run then saw an order with no cursor and noted "SUPCheckout has not received a UPayments callback for this order", next to a callback SUPCheckout did receive. The order-level `_supcheckout_no_callback_noted_v1` flag now also means "a callback arrived": it is set when a callback first stores a cursor and whenever a cursor is reset, so such an order is never given that note.
- **An unreadable stored total under the order lock is retried.** The stored-total read on the rebind under the order lock (R-1) mapped a failed read to `binding_changed_under_lock`, which is final. On the capture-only path a captured track then left the queue with no note. Both paths now keep `binding_persisted_total_unreadable`: the primary path schedules its bounded re-check (at most 4 attempts), and a capture-only track stays in its bounded per-track window and gets the usual note if the window runs out. Paid state is unchanged: the order is still marked paid only after a full bind.
- **Stores that filter the order total get an accurate note.** When a `woocommerce_order_get_total` filter makes the total WooCommerce reports differ from the stored one, and the UPayments amount equals one of the two, the bind now fails with its own reason, `binding_total_filtered`, instead of `binding_amount`. The order still stays unpaid. Its note says that a plugin changes the order total WooCommerce reports, so SUPCheckout could not confirm the payment amount, and asks the merchant to review the order against the UPayments dashboard (it used to say the amount does not match the order total, which the merchant could not see). Like an amount mismatch, it is not re-checked and a trusted cursor leaves the hourly sweep: the answer cannot change while the plugin is active, and the next payment attempt brings the order back. An amount that matches neither total is still `binding_amount`.
- **A rollback or abort that reactivates the official plugin stops the hourly sweep.** SUPCheckout is paused while the official plugin is active and runs no sweep, so the pending action failed every hour, and its 12-hour throttle marker could delay the sweep after SUPCheckout resumed. The reactivation now removes the sweep action and the `supcheckout_sweep_ensured_at` marker, through the same step deactivation uses. A failure there is reported and never fails the rollback.
- **One "could not schedule" note per order.** The primary and the capture-only check each added the identical "could not schedule the automatic UPayments payment check" note under their own flag. They now share `_supcheckout_reconcile_schedule_failed_v1`, so an order gets that note once. `_supcheckout_secondary_schedule_failed_v1` is no longer written.
- **The subscription checkout script is versioned by its content.** `subscription-checkout.js` used the plugin version alone (`0.1.0`), so a browser or CDN copy of an older script could be served with a newer page and treat a logged-in shopper as logged out. Its version is now the plugin version plus the first 12 hex digits of the file's SHA-256 (`CheckoutAssets::asset_version()`), on both enqueue paths, so it changes whenever the file changes.
- **Contract document.** `docs/project/PROVIDER-PAYMENT-LIFECYCLE.md` now states that every bind checks the stored total (R-1), that an unreadable stored total is the retryable `binding_persisted_total_unreadable`, and that order-total filters fail closed with `binding_total_filtered`.

### Hardening: direct-access guard on every src/ file (hardening A2-03)

- **The 13 class-only files that lacked it now open with `defined('ABSPATH') || exit;`**, placed after `namespace` and `use` like the other 104 `src/` files. They are `Admin/GatewaySettings`, `Gateway/OrderPresentation`, `Payment/{CheckoutPayload, SavedCardPresentation, SavedCardSelection}`, `Provider/{EndpointResolver, MultiMerchantContract, PaymentMethodAvailability}` and `Subscription/{AutoDeductResultVerifier, Composition, CycleEconomics, Presentation, RenewalCardAuthority}`. These files only declare classes, so a direct request already did nothing harmful; the guard is defence in depth and WordPress.org Plugin Check hygiene. Behaviour is unchanged.
- **A permanent check protects it.** The security threat-model harness now fails if any `src/**/*.php` file lacks the guard ahead of its first declaration.
- **Two harnesses now define `ABSPATH` before loading guarded files** (`architecture-checkout-orchestration`, `architecture-provider-endpoints`), so the guard can never make them exit silently with status 0.

### Translations: SUPCheckout ships an Arabic translation and WordPress loads it (hardening A4-01)

- **Arabic storefronts showed SUPCheckout strings in English.** No translation shipped, and SUPCheckout is not hosted on WordPress.org, so no language pack exists. "Pay securely with", the method labels, the checkout notices, the thank-you lines and the order-totals rows stayed English on an Arabic checkout. The package now ships `languages/supcheckout.pot` (generated with `wp i18n make-pot`), an Arabic `supcheckout-ar.po`/`.mo` and Arabic JSON for the admin app and its command-palette chunk. The header names the directory (`Domain Path: /languages`).
- **The bundled file is only a fallback.** SUPCheckout adds one `lang_dir_for_domain` filter (WordPress 6.6+). When WordPress finds no language pack for `supcheckout` in `WP_LANG_DIR`, and the bundled `supcheckout-{locale}.mo` exists, the filter points WordPress at `languages/`. WordPress's own just-in-time loader then loads it, and `load_script_textdomain()` finds the admin JSON there. A language pack, or a custom path set by another plugin, keeps precedence. No `load_plugin_textdomain()` call is made, because strict Plugin Check reports it. Only `supcheckout` and a well-formed locale name are handled.
- **Machine-drafted copy.** The Arabic covers the customer-facing strings (checkout, notices, thank-you and order rows, My Account subscriptions) and the admin app. Merchant-only settings, order notes and takeover messages stay English for now. Brand names (UPayments, SUPCheckout, KNET, Apple Pay, Google Pay, Samsung Pay) stay untranslated. A native-speaker review on staging is on the owner's manual test list.
- **Package.** The release package grows from 227 to 233 files: the five `languages/` files and `src/Bootstrap/Translations.php`. The release verifier allows the `languages/` directory, for translation files only (`.pot`, `.po`, `.mo`, `.json`, `.l10n.php`). The build stays byte-for-byte deterministic. The regeneration commands are in `docs/project/RELEASE-ENGINEERING.md`, and a unit test fails when the files drift from each other or from the source.
- **Early-loading guard.** A Compatibility step boots WordPress under the Arabic locale and fails on any `_load_textdomain_just_in_time` notice for `supcheckout`, which means a SUPCheckout string was translated before `after_setup_theme`. A canary run proves that it catches one. The real-HTTP request-context script checks the Classic checkout and the front page the same way. Arabic storefront runtime remains External / manual in `docs/COMPATIBILITY.md` (WPML/WCML/RTL).

### Payment safety: every bind confirms the stored total, and a corrupt order lock no longer blocks an order (hardening R-1, OL-1)

- **Every status bind now also requires the stored order total.** WooCommerce rounds a loaded order total to the current request's price decimals. So an order charged at `12.34` in a 2-decimal context and then edited to `12.344` in a 3-decimal admin context loaded as `12.34` again in a 2-decimal webhook and bound. This happened through exact `get_total()` equality, with or without the Charge amount snapshot, and it predates the snapshot. Now, whenever a bind would succeed on amount, the provider amount must also equal the stored order total exactly: the HPOS `total_amount`, or the `_order_total` post meta on post storage, read without the request's decimals. A stored total that cannot be read fails closed with its own reason, `binding_persisted_total_unreadable`. That reason is retryable: a passing database error keeps the order's bounded reconciliation schedule instead of ending it the way an amount mismatch (`binding_amount`) does. Since the batch 2 final review this also holds for the second read under the order lock (see above). Every real WooCommerce order has a stored total, so unedited orders, including those charged before the snapshot existed, bind as before. This widens the stored-total check in the A1-07 entry below, which applied only when the request had fewer decimals than the Charge.
- **Caveat: order-total filters.** On a store where a `woocommerce_order_get_total` filter changes the order total, the Charge sends the filtered amount but the stored total is unfiltered. Such orders no longer bind and fail closed: the order stays unpaid until the merchant checks it against the UPayments dashboard. Since the batch 2 final review they fail with `binding_total_filtered` and a note that names the filter (see above).
- **Cost.** The check is one primary-key read of the order row (HPOS) or one post-meta read (posts storage) per bind attempt. A status check binds twice, once after the provider response and once under the order lock, so it makes two reads. Binds only run on callbacks, browser returns and reconciliation, never on checkout renders. The snapshot path no longer makes a read of its own.
- **A corrupt or never-expiring order lock is recovered.** The per-order lifecycle lock (`simplixpay_upay_order_lock_v1_<id>`, 45-second lease) used to refuse forever when its record could not be parsed, or when its expiry was far in the future. That blocked the order's callbacks, reconciliation and capture, and its takeover copy. The lock now also recovers those records. A record is recovered only when it is provably not held: no code writes, honours or releases an unparseable record, and no `acquire()` writes an expiry more than one hour beyond the 45-second lease, even on a node whose clock runs an hour ahead. Recovery uses the same exact-value compare-and-swap as an expired lease, so two workers cannot both recover it and a live lease is never taken. Every recovery, including an ordinary expired lease, is logged to the `supcheckout-order-lock` WooCommerce log with a reason code and the order ID, never the record itself. Paid state is unchanged: a recovered lock only lets the existing, fully checked lifecycle run.

### Charge path: exact amount binding, the hosted-page language and provider text (hardening A1-07, A4-02, A1-10)

- **Accented product and customer names reach UPayments intact.** The text cleaner for provider `products[].name` and `products[].description` and `customer.name` deleted accented Latin letters and characters next to a no-break space ("Café Crème Zoë" became "Caf Crme Zo"), and any invalid byte emptied the whole value. It now keeps every well-formed UTF-8 character and drops only invalid bytes, such as a character cut off mid-sequence. These fields are descriptive only; the amount is unchanged. Arabic text was not affected.

- **Arabic orders open the UPayments page in Arabic.** Every Charge asked for the English hosted card/KNET page, whatever the order's language. The Charge `language` is now `ar` for an Arabic order and `en` otherwise. The order's WPML/WCML language (`wpml_language` order meta) decides first, then the WPML current language (`wpml_current_language`), then the site locale. Arabic means `ar` or Moroccan Arabic `ary`, with or without a region. Other codes that start with "ar", such as Aragonese, get English. The static device fingerprint (`device.browserDetails.language`) is unchanged. This needs real WPML/WCML runtime evidence before any multilingual support claim (`docs/COMPATIBILITY.md`).

- **A 3-decimal order verified in a 2-decimal request now binds.** WooCommerce re-rounds an order total to the current request's price decimals every time the order loads. A webhook or cron request has no shopper currency, so on a store whose default currency has 2 decimals, a KWD, BHD or OMR order charged at `12.345` was read as `12.35` and never matched the provider's `12.345`. The order then stayed Pending after the customer paid. A successful Charge now records the exact amount it sent (`_supcheckout_charge_amount_v1`), and the status check binds the provider amount to that. Nothing is rounded, and the snapshot is used only for an unedited order. When the request's total equals the snapshot, binding is exact, as before. When the request has fewer decimals, the snapshot must also equal the stored order total exactly. That total is read without the request's decimals, from the HPOS orders table or the `_order_total` post meta. Any edit after the Charge, including one that rounds to the same 2-decimal total (`12.341` edited to `12.344`), fails binding, and so does a stored total that cannot be read. Orders charged before this change keep the exact order-total comparison. The key is first-party only, so the takeover does not copy or remove it.

### Checkout: the subscription script's localized state has a prefixed name; dead helpers are marked deprecated (hardening A6-09, A6-07, A6-06)

- **Prefixed global.** The Classic subscription script's state (whether the shopper is logged in, and the interval labels) was localized as the generic global `wcUser`. Another plugin printing its own `wcUser` could replace it, forcing a logged-in shopper's plan back to one-time or blanking the interval labels. It is now `supCheckoutSubscription`, printed by both the checkout page and the embedded template paths. For one release the script still reads `wcUser` when `supCheckoutSubscription` is absent, so a page cached before the update keeps working. No code in the repository reads `wcUser` other than this script.
- **Deprecated helpers (docblocks only).** Public helpers with no runtime caller now carry `@deprecated` with their replacement: `get_multimerchant_credentials()` and `get_default_credentials()` (they read options SUPCheckout never writes and do no routing; their misleading routing comments are corrected), `get_logged_in_user_phone_number()`, `get_payment_staus()`, `getCustomerUniqueToken()`, `render_subscription_summary()` and `CustomerTokenIdentity::verify_card_membership()` (use `SavedCardSelection::resolve_submission()`). Nothing is removed; removal is recorded for Sub-project 5.
- **Docblock corrections.** `render_subscription_summary()` returns nothing and `restrictMixedCartProducts()` returns the filter value. `TakeoverState::get()` documents `updated_at`, `rolled_back_at` and `finalize_forced`.

### Security: the UPayments API key is write-only on the settings screen and over REST (hardening A2-01)

- **Settings screen.** The stored API key, a live bearer credential, was sent back to the browser in the settings page source (`<input type="password" value="…">`), where browser extensions, saved pages, HAR exports, screen-shared page source and admin-side scripts could read it. The field is now always rendered empty. With a key saved, a statement under it, tied to the field for screen readers, says: "A key is saved. For security it is never shown. Leave this field empty to keep it, or enter a new key to replace it." The field's help moves to its tooltip, and the field opts out of password-manager autofill and spell checking.
- **Saving.** A blank API key field keeps the stored key. "Please enter UPayments API Key" now appears only when no key is stored. Entering a new key replaces it, as before. The supported actions on a stored key are therefore "replace the key" or "disable the gateway"; there is no control to clear a stored key yet.
- **WooCommerce REST API.** The `wc/v3/payment_gateways/<id>` read no longer returns the key's value, and a REST write that sends it back blank keeps the stored key.
- The option `woocommerce_upayments_settings`, the field key `api_key` and the stored value are unchanged. No SUPCheckout code echoes, prints, localizes or JSON-sends the key; the threat-model harness checks this.

### Admin: saving the settings with Subscriptions on and the old design no longer risks a fatal (hardening A6-02)

- With the old design selected, the settings screen disables the Save Card checkbox, so a save with Subscriptions on never posts it. SUPCheckout forces Save Card on in that case and reported it with the storefront notice API, which needs a WooCommerce session that wp-admin does not have: the save could end in a critical error with nothing stored, and the message was never shown in any case.
- The change is now reported as a WooCommerce settings message next to "Your settings have been saved": "Save Card must be enabled when Subscriptions are enabled, so it was turned on." Save Card is still forced on, as before. The settings screen script is unchanged.

### Checkout: a UPayments outage no longer puts an error banner on every checkout render (hardening A6-01)

- The payment-method availability getter used to queue a WooCommerce error notice ("Payment methods could not be loaded. Please try again.") whenever availability failed with no last-known-good copy. It runs on render paths (the payment box, every Classic order-review refresh and the Blocks payment data), so every shopper saw an error banner during an outage, whichever gateway they chose, and a Classic place-order queued the message more than once. The getter now queues no notice and keeps its legacy failure shape (`result: failure` with the checkout URL).
- Place order still reports the failure exactly once, before any Charge. The new design's payment box still shows its own inline "could not be loaded" message. Notices queued by other plugins are untouched.

### Takeover: the official plugin cannot be reactivated on a switched store (hardening A5-01, non-money part)

- **Activation guard.** While SUPCheckout runs on a site that has switched (`cut_over` or `finalized`), activating the official UPayments plugin on that site is refused. Before, the reactivation paused SUPCheckout and every payment started after the switch lost its browser return and webhook until SUPCheckout ran again.
  - WordPress includes a plugin and runs its activation hooks before it records it as active. For a refused activation, SUPCheckout removes the official plugin's `activate_{plugin}` callbacks and the `activated_plugin` callbacks defined in its own directory, so its activation code (which can create or overwrite the checkout page) does not run. Other plugins' callbacks are kept, including when the official main file sits at the plugins root (only callbacks defined in that one file are removed). The official main file's top-level code still runs on a refused activation, because WordPress includes the file first; hooks it registers there have no effect, since the request does not activate it.
  - The `active_plugins` and `active_sitewide_plugins` option filters remain the backstop, so the Plugins screen, bulk activation, WP-CLI and other option-API writes are covered. They remove only the official `*/UPayments.php` entry that the write adds and keep every other entry.
  - Administrators see one error notice (a WP-CLI warning under WP-CLI). A cut-over site is pointed to Rollback; a finalized site is told the switch is final.
  - **Multisite:** a network activation of the official plugin is refused in every takeover state while SUPCheckout is loaded. It would pause SUPCheckout on every site, and Preflight already treats a network-activated official plugin as unsupported. Activate it per site instead.
  - **Scope:** the guard acts only in a request where SUPCheckout is loaded. An activation from a request where it is not (for example the network admin of a network where SUPCheckout is not active on the main site), or a write that bypasses the options API such as a database restore, is not refused; the paused notice below then explains what happened.
- A site activation is never refused before the switch or after a rollback: Rollback's and Abort's own reactivation (`--reactivate-official`) happens in `preflight_ok`, and `rolled_back` stays open. The supported way back to UPayments is Rollback.
- **State-aware paused notice.** When the official plugin is active on a switched store anyway (for example through a database restore), the paused notice is now an error that says the store has switched, that payments started after the switch cannot complete while SUPCheckout is paused, and that UPayments lacks the settings changed after the switch. A cut-over store is told to deactivate UPayments and roll back to return to it; a finalized store is told the switch is final. The notice before a switch is unchanged.
- The automatic-renewal money path stays closed by the A1-01 gate. The `can_verify_success()` docblock now records the divergence hold as a precondition for opening it.

### Checkout: the merchant's title, description and price format reach every checkout (hardening A4-03, A4-05, A4-06, A4-07)

- **Block checkout title and description.** The Block checkout labelled the method "UPayments" in every language and never showed the description. It now uses the gateway title and description from the settings, including their WPML/WCML translations (`woocommerce_gateway_title` / `woocommerce_gateway_description`). Both are sent as plain text and shown as text, never as HTML. "UPayments" stays the label when no title is set. The Blocks script now depends on `wp-html-entities`.
- **New (default) design shows the description.** WooCommerce leaves the description to the gateway's payment box, and the new design never printed it. It now does, with the same `wp_kses_post` escaping as the old design.
- **Customer-facing default description.** On a store that has never saved the setting, shoppers saw the merchant-facing method description. The default is now "Choose your payment method and complete your payment on the secure UPayments page." A saved description, empty or not, is unchanged. Because the new-design and Block checkouts now show the saved description, merchants should review it.
- **Right-to-left checkouts.** The description is wrapped in `dir="auto"` in Classic (both designs) and Blocks, so an English sentence keeps its punctuation in place on an Arabic checkout (owner observation O3). The space before the "Pay securely with" logo is now logical (`padding-inline-start`). The other RTL items in A4-05 (inline offsets, chevron and save-card switch) are left for the checkout revamp.
- **Prices in the store's format.** The new-design payment buttons printed the total as a raw `1.500 KWD`, so a store with "," as the decimal separator showed "1,500" in the cart and "1.500" on the button. They now print it with `wc_price()`: the store's separators, currency symbol and position, inside `<bdi>`, keeping the attributes `wc_price()` puts on the currency symbol (such as `translate="no"`). On an English-locale store the buttons used to print the currency code; they now print the same symbol as the rest of the store. On pay-for-order the order's own currency is used. The hosted-payment button's accessible name reads the same formatted total. This is display only: the amount sent to UPayments is unchanged.

### Performance: checkout renders call UPayments less often and wait less (hardening A3-01, A3-02)

- **Saved cards.** The saved-card list on the checkout page used to be fetched from UPayments on every Classic order-review refresh and every Blocks checkout load, with up to 15 seconds of waiting each time. It is now kept for two minutes in the shopper's WooCommerce session, so a checkout session with several refreshes makes one listing call. Only display-safe fields are kept: the opaque selection handle the page already carries, the last four digits and the brand. Provider card tokens, card numbers and the customer token are never cached. An entry is bound to the user, the API key and mode, the token identity and the customer token. It is dropped when a save-card Charge is sent, and WooCommerce clears it at logout. A failed listing is not cached. The card itself is saved later, on the UPayments payment page, so a checkout render in the next two minutes can still show the old list. A newly saved card may therefore take up to two minutes to appear at checkout. Paying with a saved card still checks it against a fresh, uncached listing, so a card removed meanwhile fails closed.
- **Payment-method availability.** The availability cache stays at 65 seconds, because UPayments allows one availability request a minute, but shopper renders (the checkout page, order-review refreshes and the Blocks payment data) now show the last successful result for up to ten minutes without asking UPayments. Only the place-order check and the Charge path keep the 65-second view. They never use the ten-minute copy while the rate gate allows a request.
- **Shorter waits.** Inside a render, the saved-card listing call waits at most 5 seconds. Every other provider call keeps the 15-second timeout, including availability (on renders too), Charge, token creation, status lookups, the place-order availability check and the saved-card verification at payment. Availability keeps 15 seconds because a render that gave up early would record a failure that the place-order check and Charge then read for a minute.

### Plugin lifecycle: deactivation stops SUPCheckout's own schedules (hardening A3-08)

- **Deactivating SUPCheckout now stops its background work.** The hourly reconciliation sweep (Action Scheduler, `supcheckout_reconciliation_sweep`) used to keep running, and failing with no callback, every hour after deactivation. Deactivation now cancels it and deletes the `supcheckout_sweep_ensured_at` throttle marker, so the first admin, WP-Cron or WP-CLI request after a reactivation schedules the sweep at once. This covers deactivation only; a rollback or abort that reactivates the official plugin, which pauses SUPCheckout without deactivating it, is covered by the batch 2 final review entry above. It also removes the new-name subscription tick `supcheckout_process_subscriptions` (scheduled after the switch), which comes back on the first request after a reactivation while subscriptions are enabled.
- **Stale onboarding actions are removed only when nothing is in progress.** Leftover onboarding driver, watchdog and copy-runner actions are cancelled only when no takeover operation is running and the takeover is not copying. If anything is in progress, or the takeover state cannot be read, they stay so a quick reactivation resumes the operation.
- **Kept on purpose:** the protected `upay_process_subscriptions` tick, which the official UPayments plugin also uses, stays at its exact next run. Per-order payment checks stay too: each runs once, and a quick reactivation still runs it.
- Deactivation stays non-destructive: no setting, order meta, token or other data is deleted, a failing step never blocks the deactivation, and uninstall is unchanged. The hook is registered from `Plugin` and `PausedBoot` (also while the official plugin is active), not from the main file. A network deactivation on multisite cleans up the current site only.

### Onboarding: two report-only multilingual checks (hardening A4-04, A4-10)

- **Gateway translations left under the previous ID.** WooCommerce Multilingual keeps the gateway title, description and instructions in WPML String Translation under the gateway ID (`upayments_gateway_*`). After the switch to the `supcheckout` ID those translations no longer apply, so shoppers in those languages see the untranslated text (the likely cause of the English description on Arabic checkout). The `multilingual` setup and self-test check now warns (`wpml_gateway_strings_legacy_only`) and lists each `supcheckout_gateway_*` string and language that has a translation only under the previous name. Translate them in WPML > String Translation, domain `admin_texts_woocommerce_gateways`. SUPCheckout does not copy translations. The check makes one bounded, read-only query and is skipped unless WPML String Translation is active, so tables left by a removed WPML are never read.
- **Fixed-amount multi-merchant charges under multi-currency (warning only).** A fixed KNET or card multi-merchant charge is sent in each order's currency, without conversion. When WooCommerce Multilingual multi-currency is on with another currency, the `currency` setup check now warns (`multimerchant_fixed_charge_multicurrency`) and names the fixed charges (never their amounts). Checkout behaviour is unchanged.
- Both are warnings only: they never fail a report and never write. The lead warning's message stays the check's `message`; `codes` and `messages` list every warning's code and full message, so no message is cut by the report's 500-character string limit.

### Payments: the hourly safety-net sweep reaches every order (hardening A1-06, A3-03, A3-06, A1-09, A6-04)

- **The sweep rotates.** It used to re-check the same 10 oldest stuck orders every hour, so once 10 orders were stuck at a non-final UPayments result, a newer order whose automatic check was lost was not swept for up to 48 hours. Each swept order now records when it was swept (`_supcheckout_sweep_checked_at_v1`). Orders never swept come first; a swept order waits 6 hours before it is checked again, so a late capture on a stuck order is still seen. An order whose automatic check is still scheduled is left to that check (and counted as swept); a check overdue by more than an hour is treated as lost, and the sweep checks the order itself. Each run still makes at most 10 provider lookups through the same rate-gated, authenticated check, and still covers the last 48 hours.
- **Retried failed orders are swept.** WooCommerce keeps a failed order failed when the customer pays again, so the sweep never looked at it. It now includes a failed order only when it has an unverified payment cursor, or a trusted cursor whose UPayments result is not final. A declined order, whose result is final, is not swept. When that trusted cursor belongs to an earlier payment attempt, the order takes the existing earlier-attempt path: the track is queued once on the bounded capture-only check and the cursor is reset, with no lookup in the sweep itself.
- **An order whose transaction cannot bind is no longer re-checked every run.** When UPayments reports this order's trusted track with an amount or currency that does not match the order (already noted once), the order is taken out of the sweep (`_supcheckout_sweep_parked_v1`) until its next payment attempt: the next UPayments Charge on the order, or a callback for a newer attempt, puts it back. It stays unpaid, as before.
- **A charged order that never got a callback now gets one note.** A pending order with a UPayments Charge but no callback has nothing to look up. After 30 minutes, and up to 48 hours, the sweep adds one private note: "SUPCheckout has not received a UPayments callback for this order. This is usual for an abandoned payment; if the customer reports paying, check the UPayments merchant dashboard before fulfilling the order." It makes no provider call and never repeats the note. An order that did get a callback whose amount or currency did not match keeps only that mismatch note, and a candidate rejected on a closer look is flagged so it is not picked again.
- **One failing order no longer stops the run or breaks a callback.** If an order throws while it is swept (for example a third-party order-save hook), the sweep logs `sweep_order_exception` and goes on to the next order. A callback that throws now ends as `lifecycle_exception` with a log entry (`callback_exception`), so the customer gets the neutral page and the webhook a normal answer instead of a critical-error page. Payment state is changed only by the paths that already did.
- **Cheaper scheduling.** Making sure the hourly sweep is scheduled no longer queries Action Scheduler on every admin request: it is skipped on AJAX and Heartbeat requests and runs at most once every 12 hours (non-autoloaded `supcheckout_sweep_ensured_at`). It now also runs from WP-Cron and WP-CLI requests once Action Scheduler is ready (`action_scheduler_init`), so a store updated without an admin visit gets its sweep. On stores that use `ALTERNATE_WP_CRON`, cron requests are not flagged as cron, so only an admin visit ensures the sweep there. Before Action Scheduler is initialised, nothing is queried and the next request tries again. Storefront requests make no extra query.
- **Queue evictions give one note per order.** A track evicted from the bounded secondary queue is now logged (`secondary_evicted_*`), and the order gets one note, ever: "SUPCheckout dropped some queued UPayments payment checks for this order; review the UPayments merchant dashboard." Tracks whose retry window runs out keep their per-track notes.
- Paid-state rules are unchanged: only an authenticated, fully bound CAPTURED result marks an order paid. The protected `upay_process_subscriptions` hook is untouched.

### Payments: unbound and late payments are no longer silent (hardening A1-04, A1-05, A6-03)

- **An amount or currency mismatch now leaves a merchant note.** When UPayments authenticates this order's own transaction but its amount or currency does not match the order, the order still stays unpaid, exactly as before. It now gets one private order note naming the track and whether the amount or the currency did not match, plus a log entry (`current_attempt_unbound_binding_amount` or `_binding_currency`). The note never carries amounts, keys or customer data. This covers both the first callback and a later check of an already trusted track, including the hourly safety-net sweep. The note is claimed once per track on a fresh read of the order under the order lock, so a replay, a repeated check, a webhook racing the browser return, or the other-attempt path does not normally add a second note for the same track. If another worker holds the lock, the claim falls back to an unlocked fresh read. The per-order list of noted tracks keeps the 10 most recent.
- **A second track that is still pending is rechecked.** A track checked on the capture-only path (another attempt on the order, or a retry inside the same hosted session) whose UPayments result is still NULL or pending used to be checked once and dropped. A later KNET capture of that track was then never applied. It now joins the bounded secondary retry:
  - each queued track gets its own 4 runs, 60/120/240/480 s apart;
  - one retry cycle stops after 8 runs in all;
  - at most 3 tracks are queued, and a track the provider still reports as pending is evicted before one whose state is unknown.

  A capture reported within a track's window follows the usual capture-only rules: it completes a still-unpaid order once, or is recorded for a manual refund when the order is already paid. Failed and cancelled results are still dropped at once.
- **Each track whose retry window runs out is noted once** (evictions: see the sweep entry above). A track whose state stayed unknown (lookup, lock or apply failures) keeps the "could not verify a callback … check the UPayments merchant dashboard for a captured payment" note. A track UPayments still reports as not completed gets a calmer note on an unpaid order ("SUPCheckout stopped checking it automatically"). On an already-paid order it gets only a log entry (`secondary_pending_exhausted`).
- **Retry and notice parity.** An unexpected error while recording a non-captured result now schedules the normal bounded payment check (within its 4 attempts) instead of nothing. If even the attempt counter cannot be saved, the check is withdrawn rather than left to repeat without limit. When WP-Cron refuses the capture-only retry, the merchant now gets the same one-time "could not schedule the automatic UPayments payment check" note as the primary path.
- Paid-state rules are unchanged: only an authenticated, fully bound CAPTURED result marks an order paid.

### Subscriptions: automatic renewal charges are blocked (hardening fix A1-01)

- **SUPCheckout no longer sends an automatic renewal charge** (UPayments auto-deduct) while it cannot verify that the charge succeeded (owner decision 2026-10-22). Before, a due renewal charged the customer's saved card and was then held with no renewal order and no note.
- A due subscription parent now stops before the saved-card lookup and before any billing-cycle claim. No due-parent action is queued for it.
- Each subscription parent gets one order note: "Automatic renewal charges are paused: SUPCheckout cannot yet confirm an automatic UPayments charge. Collect this renewal manually or send the customer a payment link."
- Store managers see an admin notice on WooCommerce and Plugins screens while "Enable Subscriptions" is on. The order box and My Account show "Automatic Renewal: Paused" instead of a next billing date, and the setting description says that automatic renewal charges are paused.
- Collect renewals manually or by payment link. Stored subscription data, the billing-attempt history and the `upay_process_subscriptions` hook are unchanged.

### Hardening: the onboarding driver no longer waits forever (A5-05, A5-06, A5-07)

- **A locked order no longer stalls the copy for ever (A5-05).** A damaged order lock record (truncated, edited by an options cleaner, or with an impossible expiry) is now recovered by the order lock itself (OL-1), so the copy takes the lock and copies that order at once. What is left is a lock that stays genuinely held: a payment that keeps renewing its lease, for example in a slow provider call, or a lease written by a server whose clock runs ahead. The copy used to retry such an order every 60 seconds with no limit. It now counts as a busy retry, at most 17 in a row, and then ends `failed` / `order_locked`. The report names the order (`locked_order`), and the hint asks the merchant to let that payment finish (checking the order in WooCommerce and the UPayments dashboard) and then start the switch again. The takeover only takes an order lock the way every payment request does, and never takes a lock that is still held. A copy cursor that moves now resets the busy-retry count, so transient locks spread over a long copy cannot add up to a failure. Note for owners: `order_locked` ends the onboarding operation only. The store stays `copying`, and the copy runner's own Action Scheduler chain (`supcheckout_takeover_copy_batch`) keeps retrying the order every 60 seconds and continues once the payment releases its lock.
- The preflight block is worded for its cause: a kept gateway-settings copy gets the "reconcile, then delete `woocommerce_supcheckout_settings`" hint, while a foreign copied option or an unreadable journal gets a hint pointing to the finding's own list. An unreadable journal now blocks even when every target is absent, as on a re-switch after a full rollback, because Cutover could not journal its writes.
- A lost deactivation record is now a warning in the finished operation's report (switch and rollback or abort) and in the Cutover tail's report, which stays `ok`. A switch of a store that is already cut over, finished because Action Scheduler is gone, ends `done` with the warning `self_test_skipped` instead of `failed`.
- **Stalled runner (A5-06).** The `runner.hint` of a stalled operation now says that opening any wp-admin page continues the work, because each admin page view starts the Action Scheduler runner. It still recommends WP-Cron or a system cron. If Action Scheduler becomes unavailable while an operation runs (WooCommerce deactivated, for example), the watchdog that runs on status polls and starts now finishes the operation `failed` / `scheduler_unavailable` once it is more than 60 seconds past due. Before, it stayed `running`, and every new start was refused with 409 until Action Scheduler came back.
- **Official-plugin deactivation record (A5-07).** When the takeover deactivates the official plugin, its record for a later consented reactivation now survives a concurrent state write: the compare-and-swap is retried up to 5 times on a fresh read. If it still cannot be stored, `retire_official` reports `recorded: false` and the CLI prints `warning: official_deactivation_not_recorded`. The driver and the Cutover tail add the step `official_deactivation_unrecorded`. Before, the loss was silent, and a rollback later reported `not_deactivated_by_takeover`.

### Hardening: a settings copy kept by a rollback blocks the next switch at preflight (A5-04, A5-03 disclosure)

- When a rollback keeps both gateway settings options (`settings_diverged`: the settings changed under both names after the switch), the kept `woocommerce_supcheckout_settings` used to stop the next switch at its very last step, after the whole copy and after the official plugin was deactivated, on every retry. Preflight now runs the settings copier's own plan read-only and reports the new **blocking** finding `settings_target_foreign` before anything changes. It names each kept option (names only, never values) and says how to clear it. It also catches a copied option such as `supcheckout_token_identity_secret_v2` that differs from the takeover's last write, and an unreadable takeover journal (fail closed). The check is skipped once the store is cut over.
- The rollback result now carries `report.settings_diverged` with the kept option and the resolution hint. `wp supcheckout takeover rollback` prints it as a `next:` line, and the onboarding driver returns it as the operation hint, as it does for a switch blocked by this finding.
- New preflight fact `orders_to_copy` (`{count, updates_orders: true}`): the switch saves each UPayments order it changes once, and a rollback or Finalize saves it again. WooCommerce reports every save as an order update, so `order.updated` webhooks, analytics imports and other order-update automations run for these orders. The copy itself is unchanged: copy, never move, legacy names kept until Finalize, `payment_method` never rewritten.

### Hardening: large stores can switch, roll back and dry-run finalize from the browser (A5-02)

- The takeover walks over every order now flush the in-request object cache after each batch of at most 50: the Cutover final verify, the Rollback back-sync and copy removal (its rescans included), the Finalize dry run and removal, and every copy loop (the onboarding driver's tick, the Action Scheduler batch action and `wp supcheckout takeover run`). Before, each walked order stayed in memory for the whole request, so on a store of roughly 5,000 to 6,000 orders or more a switch, rollback or finalize dry run started from the REST API or Action Scheduler (256M) ran out of memory. Shell access was needed to finish.
- The flush is `wp_cache_flush_runtime()`, used whenever the object cache supports it, Redis and Memcached drop-ins included. It never calls `wp_cache_flush()`, so the persistent cache is left alone. Copies, verifications, failure codes, locks and compare-and-swaps are unchanged.
- The migration matrix keeps its 10,000-order WP-CLI end-to-end switch and adds the web-memory walks. After the WP-CLI switch, the same lane runs the finalize dry run and a budgeted rollback, each in one request at `memory_limit=256M`. A new parallel 10,000-order lane copies through WP-CLI, then runs the switch itself in one request at 256M. Each walk's peak-memory growth must stay within 64 MB, and the new lane is part of the matrix gate.

### Performance: the takeover state is decoded once per request (hardening A3-07)

- `TakeoverState::get()` used to JSON-decode the stored takeover state on every call, about 6 to 10 times per request once a takeover had started. It now memoises the decoded record for the request, keyed on the exact stored string: an unchanged record is decoded once and a changed one is decoded again. Every write, `flush_cache()` and `refresh()` drop the memo. Return shapes and the compare-and-swap semantics are unchanged: transitions and patches read the raw record fresh and swap against it, never against the memo. The state option stays non-autoloaded.

### Checkout: an amount with more decimals than its currency allows fails before the Charge (hardening A1-03)

- Each supported currency now has its ISO 4217 minor units: 3 for KWD, BHD and OMR, 2 for SAR, USD, EUR, QAR and AED. An order total whose fraction, trailing zeros ignored, is longer than that, for example `18.045` AED from a store set to 3 AED decimals, used to reach UPayments. Card networks settle AED in 2 decimals, so the provider either refused it or rounded it, and a rounded payment then failed the exact amount check and left a paid order Pending.
- Such a checkout now fails before any UPayments call. The customer sees the usual "Payment request could not be completed" notice and the order gets one private note naming the currency and its allowed decimals. The amount is never rounded. `18.040` AED and `1.505` KWD still Charge, encoded exactly as before. A currency without known minor units also fails closed. Classic checkout, Blocks (Store API) and the multi-merchant amount follow the same rule.
- New report-only setup check `currency_decimals`: it warns, never fails, when the store's price decimals or a WooCommerce Multilingual currency's decimals exceed that currency's minor units, with `{currency, decimals, allowed}`. It changes no setting.

### Checkout: a long exact unit price no longer fails the payment (hardening A1-02)

- UPayments caps `products[].price` at 7 characters. A checkout whose exact unit price is longer, for example `10499.99` AED, `1234.567` KWD, or a percentage coupon with quantity such as `1.640625`, used to fail with "Payment request could not be completed". It now sends the Charge without `products[]`, the same way it already handles any other line that cannot be described exactly.
- `order.amount` stays exactly the WooCommerce order total. Unit prices within the cap, such as `10499.90` (sent as `10499.9`), keep `products[]`. The final injection check stays as a backstop. Multi-merchant behaviour is unchanged.

### Onboarding backend: services and the admin REST API (Sub-project 0c)

- **Admin-only REST API `supcheckout/v1`** for the smart switch and the new-merchant checks: status, preflight, switch, rollback, abort, finalize (with a dry run), stale-claims release, self-test and setup checks. While the official UPayments plugin is active, only the 8 takeover routes are registered. There are no screens yet; the wizard comes in Sub-project 2.
- Every route needs `manage_woocommerce`. Every write also needs the `wp_rest` nonce in `X-WP-Nonce`, so an Application Password alone cannot start a switch, rollback or finalize; automation uses WP-CLI. Consent to deactivate or reactivate the official plugin, and a real finalize, also need `activate_plugins`, so a Shop Manager cannot do them. Unknown parameters are refused, consent flags are booleans that default to `false`, `confirm` is required (finalize: the word `FINALIZE`), and writes are rate limited per site. Responses are bounded (32 KB, lists of 20) and carry no API key, token, card data or customer personal data; engine results appear only inside the bounded operation report and hold names, codes, counts and numeric order/user IDs.
- **Background execution through Action Scheduler.** One single-flight operation at a time, advanced in bounded ticks with retry and attempt limits; the rollback's 120 s settle wait is a scheduled resume. It needs WP-Cron, a system cron or admin page loads; otherwise the status route reports `runner.stalled`.
- **Cache purge** after a switch, rollback, abort or finalize: LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache, Breeze and SiteGround Speed Optimizer through their public APIs, plus the object cache. The Cloudflare plugin is reported for a manual purge. A failing purge never fails the step.
- **Self-test** after the switch: one read-only availability request to UPayments in test and live mode, callback reachability, cache exclusion, gateway registration and currency checks. **Setup checks** for new merchants.
- `wp supcheckout takeover` is unchanged: same commands, flags, exit codes and output, plus the cache-purge line.

### Takeover engine: switch a store to the `supcheckout` identities (Sub-project 0b Tasks 1 and 3–12)

- New WP-CLI command `wp supcheckout takeover`. It moves a store from the official UPayments plugin (2.x or 3.x), or from SUPCheckout's own pre-0b names, to the `supcheckout` identities:
  - `preflight [--format=json]`: read-only report. Any blocking finding stops the switch, for example an unverified API key;
  - `run [--yes] [--deactivate-official]`: copy, verify and cut over. It is rerunnable after a crash at any step. An active official plugin refuses the cutover unless `--deactivate-official` is passed;
  - `status [--format=json]`: state, progress, journal summary, warnings and stale billing claims;
  - `release-stale-claims [--yes]`: releases billing claims stuck in `claimed` for over 600 seconds. It sends no provider request;
  - `rollback [--yes] [--deactivate-official] [--reactivate-official]` and `abort [--yes] [--reactivate-official]`: return to the UPayments identities;
  - `finalize [--yes] [--force-after-review] [--dry-run] [--format=json]`: removes the legacy names. It is **irreversible**.
- Copy, never move. Orders are copied in batches of at most 50, each order in one save, with field-by-field verification and a resumable cursor. Every write to a value the takeover did not create goes into a journal of SHA-256 fingerprints, never values, secrets or PII.
- Cutover runs quiesced: the subscription scheduler is paused and in-flight billing claims are drained. It copies the gateway settings and the SUPCheckout options, translates `woocommerce_gateway_order` and `woocommerce_default_gateway`, reschedules the cron hooks and registers the gateway as `supcheckout` for new orders. WCML, FunnelKit and other third-party options are reported, never written.
- Historical orders keep `payment_method=upayments`. Only orders created after cutover carry `supcheckout`, and rollback returns exactly those to `upayments`. The takeover never marks, unmarks or re-verifies a payment.
- Rollback is available for 30 days after cutover. Merchant edits made after cutover are kept and reported as conflicts. Finalize is refused before those 30 days unless `--force-after-review` is passed. It removes a legacy name only where the `supcheckout` copy verifies equal.
- **Callback routes:** `wc_upayments` is served permanently, Finalize included, for payments started before the switch. The new `supcheckout` route is served by the same verified handlers in the same priority order. New Charges use it only after cutover.
- **Paused boot:** while the official plugin is active, SUPCheckout stays paused and registers only the takeover command and Preflight's probe answer on the `supcheckout` route. It registers no gateway, Blocks method, payment callback or cron hook.
- A real-WordPress migration matrix (`.github/workflows/takeover-migration-matrix.yml`) exercises official `V2.0.5`, `upayments-V2.2.1`, `3.0.0` and `3.1.1` with HPOS and legacy storage, a pre-0b SUPCheckout lane and a 10,000-order lane. It sends no provider traffic.

### Takeover engine: every persisted identity goes through `Keys` (Sub-project 0b Task 2)

- A store that never switches sees exactly today's names. Until the takeover starts copying, every read, write, delete, query, lock and gateway comparison uses the legacy name (`upayments`, `UPayments_*`, `_upay_*`, `woocommerce_upayments_settings`, `wc_upayments`), and a request-controlled `supcheckout` value (posted payment method, Store API namespace, order `payment_method`) is rejected exactly as before.
- Window model for runtime writes and deletes: legacy name only while idle, preflight-OK or rolled back; both names while copying, verified or cut over; only the new name after Finalize. A value written or a marker deleted after the takeover copied an order therefore cannot be shadowed or brought back by that copy at cutover. Reads stay on the legacy name until cutover, then read the new name first. The billing-attempts table is not dual-written (its claims are compare-and-swap SQL): cutover re-syncs it under a quiesce.
- H12 saved-card provenance is checked under both the legacy (`_upay_customer_token_v2_b…`) and the new (`_supcheckout_customer_token_v2_b…`) prefix in every takeover state, and the token-identity secret under both option names. This is deliberate: a stale new-name row (for example after a rollback) or a legacy row removed by Finalize always pushes the decision toward fail-closed. The secret is never minted while either prefix holds a row, and the migration census reports such a row.
- MySQL advisory locks (`GET_LOCK()`, the payment-methods and customer-token families) keep one name, the legacy one, in every takeover state, Finalize included: the names are never stored, and a request that read the state before Finalize and one that read it after must still exclude each other. MySQL before 5.7.5 holds one named lock per connection. The Phase 9I migration executor now takes the same names as the runtime.
- Each request reads the takeover state option once more (it is cached per request); the identity maps are memoized.
- **Constants:** SUPCheckout no longer defines `UP_PLUGIN_URL`, `UP_PLUGIN_PATH` or `UPAYMENTS_PLUGIN_FILE`. The official UPayments plugin defines the same three names, and two runtimes in one request collided. Use `SUPCHECKOUT_PLUGIN_URL`, `SUPCHECKOUT_PLUGIN_PATH` and `SUPCHECKOUT_PLUGIN_FILE`. **Theme overrides** of `templates/new-design-form.php` or `templates/old-design-form.php` that print `UP_PLUGIN_URL` must switch to `SUPCHECKOUT_PLUGIN_URL`.

### Clean core: unused pseudo-crypto helpers removed; Blocks file guarded (Sub-project 0a Task 7)

- The gateway class `Simplixi\SUPCheckout\Gateway\Gateway` no longer has the public methods `encrypt()`, `decrypt()` and `getApiKey()`. They were base64 and bcrypt wrappers that SUPCheckout never called, and their names suggested a protection they did not give. Third-party code that calls them on the `upayments` gateway object must stop doing so.
- The public compatibility wrapper `getAPIUrlForRetreiveCards()` is unchanged.
- `src/Blocks/PaymentMethodType.php` now exits when loaded directly outside WordPress (`defined('ABSPATH') || exit;`).

### Clean core: `includes/` moves into `src/` (Sub-project 0a Task 6)

- The former `includes/` classes now live in `src/` under `Simplixi\SUPCheckout\`. The autoloader loads them. They are:
  - `Token\CustomerTokenIdentity`;
  - `Subscription\Manager`;
  - `Subscription\Checkout\Fields`;
  - `Subscription\Helpers\Utils`;
  - `Subscription\Cron\CycleClaim`;
  - `Subscription\Cron\Scheduler`;
  - `Blocks\PaymentMethodType`.
- The `UPayments\Token\…` and `UPayments\Subscription\…` classes and the global class `WCGatewayUPaymentsBlocks` no longer exist. There are no aliases, because those names belong to the official UPayments plugin's namespace or the global namespace. Customizations that reference them by name must use the new class names.
- Unchanged:
  - the cron hook `upay_process_subscriptions`;
  - the H12 token identity option `upayments_token_identity_secret_v2` and provenance keys;
  - order and product metadata;
  - the Blocks payment method name `upayments`;
  - the `plugin_url` value passed to the Blocks client.

### Clean core: no global functions or closures left in the main file (Sub-project 0a Task 4)

- Every hook the main file registered is now registered from `Simplixi\SUPCheckout\Plugin::boot()` through named classes, with the same hook names, priorities, argument counts and registration phase:
  - `Bootstrap\Requirements` (the WooCommerce check on `plugins_loaded` and its admin notice);
  - `Bootstrap\WooCommerceDeclarations` (Cart & Checkout blocks and HPOS compatibility);
  - `Blocks\PaymentMethodRegistration` (the Blocks payment method `upayments`);
  - `Subscription\ProductTypeHooks` (subscription product data);
  - `Subscription\SchedulerBootstrap` (the subscription scheduler on `woocommerce_init`);
  - `Account\SubscriptionActions` (the My Account pause, resume and unsubscribe requests, with the same POST, ownership, order and nonce checks).
- The global functions `woocommerceUpaymentsInit()`, `upaymentsMissingWcNotice()`, `addCustomProductType()`, `mapCustomProductClass()`, `customProductTypes()`, `addCustomDataTab()`, `addCustomDataPanel()`, `saveCustomFieldData()`, `displayCustomFieldOnFrontend()`, `displayCustomDataInCart()` and `saveCustomDataToOrderItems()` no longer exist. There are no aliases, because the official UPayments plugin declares functions with the same names. Customizations that call them, or remove their hooks by name (for example `remove_action('woocommerce_process_product_meta', 'saveCustomFieldData')`), must use the `Simplixi\SUPCheckout\Subscription\ProductTypeHooks` static methods of the same names instead. This supersedes the earlier subscription-composition entry below, which kept the named global wrappers callable.
- Unchanged: the gateway ID `upayments`, settings, order metadata, the `wc_upayments` callback route, the cron and Action Scheduler hooks, and the Blocks identity `upayments`.

### Clean core: the gateway class is namespaced (Sub-project 0a Task 3)

- The payment gateway class is now `Simplixi\SUPCheckout\Gateway\Gateway`. The global class `WC_Upayments` and the global callbacks `addUpaymentsGatewayClass()` and `enableUpaymentsGateway()` no longer exist. There is no alias, because the official UPayments plugin declares a `WC_Upayments` of its own.
- Customizations must change if they use `instanceof WC_Upayments` or `class_exists('WC_Upayments')`, extend `WC_Upayments`, or call `remove_filter(..., 'addUpaymentsGatewayClass')` or `remove_filter(..., 'enableUpaymentsGateway')`.
- Unchanged:
  - the gateway ID `upayments`;
  - the `woocommerce_upayments_settings` settings;
  - order metadata;
  - the `wc_upayments` callback route;
  - `WC()->payment_gateways()->payment_gateways()['upayments']`;
  - the public `getAPIUrlForRetreiveCards()` method.
- Gateway settings links: WooCommerce matches the `section` query argument against the gateway ID or `sanitize_title( get_class( $gateway ) )`. This was checked in `WC_Settings_Payment_Gateways` in WooCommerce trunk source. `section=upayments` therefore keeps working. A saved legacy link using `section=wc_upayments`, the old class-name form, no longer opens the gateway settings.

### Clean core: the main file is renamed (Sub-project 0a Tasks 2 and 2b)

- The main file is now `supcheckout.php`, so the plugin basename is `supcheckout/supcheckout.php` (owner decision 2026-10-16, pre-release). The plugin header is unchanged.
- Installs activated before this change keep working: on their next page load a header-less transitional bootstrap, `supcheckout/UPayments.php`, moves the active entry to `supcheckout.php`. On a network it moves the network-activated entry. No reactivation, no data changes. This holds for updates by zip upload ("Replace current with uploaded"), WP-CLI and the one-click or bulk updates.
- One exception: the classic single-plugin "Update now" flow used without JavaScript (`update.php?action=upgrade-plugin`) ends with the plugin deactivated. Merchant data is unchanged, and activating SUPCheckout once recovers it.
- The transitional bootstrap is never listed as a second plugin. It is removed in Sub-project 5, after the owner confirms every pre-rename install has loaded it.

### Non-white-label Charge fix (release-blocking, not owner accepted)

- Non-white-label Charges now send `paymentGateway.src = "knet"`, as official UPayments 3.1.1 does. A production merchant account rejected the previous request (no `paymentGateway`) with HTTP 422, so every checkout on a non-white-label account would have failed. The defect dates back to the Simplix baseline; the H12 assertion that pinned it is corrected.
- The owner-run production auth probe (2026-10-13) accepted Bearer-only authentication for payment status, button status and the corrected Charge on that account: `PRODUCTION_AUTH_CONTRACT_FOR_CHARGE_AND_TRACK_ID_STATUS=RESOLVED_ACCOUNT_SCOPED_BEARER_ONLY`.
- Candidate package: 62 files, SHA-256 `961aa4727d030d317ec892e8d3ee47e10b209bbabfc53a8fbba8ee6ece8f3133`.

### Payment lifecycle hardening (post Release Candidate 1, not owner accepted)

- A capture on an earlier Charge attempt of the same order is no longer dropped. Checkout keeps a bounded history (5) of superseded provider order identities. An authenticated, bound CAPTURED result for one of them completes a still-unpaid order. If the order is already paid, or was switched to another gateway, SUPCheckout records the payment once with an order note for manual refund. Non-captured results for those attempts never change the order.
- A paid order answers callbacks for its own paid track locally. Any other track on a paid order is checked on the capture-only path, so a second real payment is recorded whichever attempt paid first, and the paid order's cursors are never touched.
- Late or alternate-track lookups that are deferred or fail transiently are queued (at most 3 per order) and retried by a bounded reconciliation (4 attempts). On exhaustion, one note names the unverified tracks. An authenticated transaction for another attempt whose amount or currency no longer matches the order is never applied, and is noted once.
- A later CAPTURED track inside the same attempt now overrides an earlier bound non-captured track instead of being refused.
- A verified CAPTURED that WooCommerce fails to record is now retried through bounded reconciliation and announced once in an order note.
- Callback-triggered status lookups are capped at 3 per order per minute and may use at most 24 of the 30 global status slots. Six stay reserved for reconciliation, so one visitor replaying callbacks can no longer starve payment confirmation for the whole store.
- Authenticated results now reach the historical public status poll (`UPayments_WHS`: completed, failed, cancelled); it previously always answered `wait`.
- The package changes: 62 files, SHA-256 `bbb40cb2bc6bec557195689ea9335bff514082ad3353dd2e40f2057501681730` at the candidate head. A fresh owner acceptance is required before it can replace Release Candidate 1.

### Final enterprise repository audit and presentation closeout

- Rebuilt the public repository landing page around product capabilities, compatibility, security, development and support instead of migration-era notices and internal-program narrative.
- Simplified WordPress.org, support, contribution, maintainer and provenance copy while retaining clear external-service, privacy, trademark and merchant-safety boundaries.
- Removed eight unreferenced repository-only legacy screenshots; runtime wallet/payment assets remain because checkout resolves them directly or dynamically.
- Reconciled living project-control documents and permanent quality contracts so current truth is owned by the designated authority documents rather than duplicated into the public README.
- No production payment runtime, provider contract, persisted identity, package basename, development version, public tag, GitHub Release or WordPress.org publication is changed by this audit.

### Repository-control hardening

- Upgraded release artifact upload/download actions to current Node-24 generations, added stable `Compatibility Gate` and `Release Gate` aggregate contexts for branch-protection use, and reconciled the owner ruleset handoff. No plugin runtime/provider/persisted identity changed.


### Final pre-clone repository closure

- PR #75 exact head `9474955e2d5438ccc9c0334b52dc0f72be557a86` removed proven dead/debug runtime residue, consolidated the provider logo, corrected living first-party QA/control naming, removed the unreferenced legacy order-details template, and preserved dynamically referenced wallet assets.
- Protected UPayments/provider/persisted identities, frozen lifecycle/migration keys, both historical package roots, first-stable `UPayments.php` bootstrap and development version `0.1.0` were not migrated.
- PR #75 passed Quality #957, Compatibility #485 (**16/16**), Release Artifact #433, Provider Sandbox #385, strict WordPress.org #288 and CodeQL, then squash-merged as GitHub-verified `1354b8e6f801a847a5fa9b5b657e77647384bdbc`.
- Fresh merged-main Quality #958, Compatibility #486 (**16/16**), Release Artifact #434, Provider Sandbox #386, strict WordPress.org #289 and CodeQL/main-security #780 all succeeded.
- Deterministic `supcheckout-0.1.0.zip`: SHA-256 `e85ef026cf43f2254625c2fd1c97e328dc37581dfea4f058c59c0434b11a360d`, 56 files.
- No public tag, GitHub Release, WordPress.org publication or version promotion is introduced by this closeout.


### Canonical repository-coordinate closure

- Post-rename coordinate PR #68 exact head `0e6ef6334282a83a428da7ee793daa98360c2bcc` passed the full Quality/H12, 16-cell Compatibility, deterministic Release Artifact/migration, Provider Sandbox, packaged WordPress.org and CodeQL stack.
- PR #68 squash-merged as `05fec942cc8fbeb58cfd0bd41f0ef5fdb86f966f`; fresh post-merge Quality #901, Compatibility #429 (**16/16**), Release Artifact #378, Provider Sandbox #339, WordPress.org #236 and CodeQL/main-security #723 all succeeded.
- All living repository URLs/release identity now use `SimplixInnovations/supcheckout`; historical evidence and protected UPayments persisted/provider identities remain intact.
- At PR #68 closeout, before documentation-only PR #69 opened, remote branch topology was `main` only with no open PRs/issues; public tags and GitHub Releases remain absent.

### Final SUPCheckout identity and repository transition

- Final provider-specific identity migration PR #67 certified exact head `0059f365883fa4edd6a2d623c7b370d38d3f565c` and squash-merged as `7547e59a2d5ef6d49b059851c6899a2d9987b16a`.
- Fresh merged-main Quality #896, Compatibility #424 (**16/16**), Release Artifact #373, Provider Sandbox #334, WordPress.org #231 and CodeQL/main-security #717 all succeeded.
- Canonical first-party repository identity is now `SimplixInnovations/supcheckout`; plugin slug/text domain/package root remain `supcheckout`, while protected UPayments payment and persisted compatibility identities remain unchanged.
- No public tag, GitHub Release or WordPress.org publication is introduced by this transition.


### Final SUCheckout first-party naming and documentation closeout

- PR #61 completed the remaining retired pre-rebrand first-party constants/certification-control prefix migration while preserving protected UPayments compatibility identities; current runtime-bearing certified `main` is `efe937c67343242b7ccf3396a67b3cf2ce35ebac`.
- Fresh post-merge Quality #781, Compatibility #309 (**16/16**), Release Artifact #258, Provider Sandbox #221, WordPress.org Submission Check #116 and CodeQL/main-security #595 all succeeded.
- Living README/status/compatibility/release/owner docs now distinguish historical identity milestones from the latest runtime-bearing baseline and provide one ordered docs merge → branch cleanup → repository rename → coordinate reconciliation → local acceptance → release-decision path.
- WordPress.org `readme.txt` is expanded to document provider independence, external-service/data boundaries, exact certified platform scope, unsupported features, privacy/support boundaries and safe installation expectations without broadening runtime claims.
- No protected persisted/provider identifier, public tag, GitHub Release or WordPress.org publication is introduced by this documentation closeout.


### SUCheckout identity migration — DONE / VERIFIED / PRE-RELEASE

- PR #58 final certified head `5bf84dccb880733da45c1f922d43554af69a33dc` passed Quality #763/H12, Compatibility #291 (**16/16**), Release Artifact #242, Provider Sandbox #206, WordPress.org Submission Check #100 and CodeQL.
- PR #58 squash-merged as `6aabc4fcb0606567a11637ea07fe081fed4c7f85`; post-merge `main` passed Quality #764, Compatibility #292 (**16/16**), Release Artifact #243, Provider Sandbox #207, WordPress.org Submission Check #101 and CodeQL/main-security #579.
- Official packaged Plugin Check closed with **0 blocking errors**; non-blocking warnings remain classified rather than blanket-suppressed.
- Direct gateway/status/subscription cURL transport was replaced with the WordPress HTTP API under a permanent **27/27** production transport regression.
- A whole-PR review found and fixed a fail-closed provenance DB ambiguity; the permanent regression closes at **3/3**.
- Repository residue contract closes at **17/17**, while protected provider/persisted compatibility identifiers and historical evidence remain intentionally preserved.

- Retires the pre-release SimplixPay first-party identity in favor of **SUCheckout for UPayments** and canonical technical slug `sucheckout-upayments`.
- Preserves evidence-backed UPayments provider and historical WooCommerce compatibility identifiers while first-party package, namespace, metadata, i18n, frontend and release surfaces migrate under regression gates.
- No public tag, GitHub Release, WordPress.org publication or repository rename is authorized by this migration work.


### Enterprise Release Candidate Closeout — DONE / VERIFIED

- PR #54 final reviewed head `5a24944617f7ee482c381e5e899f687b77d81d09` passed Quality #552/H12, Compatibility #80 (**16/16**), Release Artifact #34 including packaged legacy/HPOS plus current/floor upgrade cells, Provider Sandbox #12, locked dependency audit and CodeQL.
- The reserved final whole-plugin Codex review found one valid P2: stale-current-gate Governance guards omitted Q4 and Q15-Q19. The defect was independently reproduced and fixed on the final head, and Q19 now permanently asserts the complete Q1-Q19 guard set.
- PR #54 squash-merged exactly as `2ddb1790fead37c6055256847dc7c827e165af4a`.
- Canonical `main` then passed Quality #553, Compatibility #81 (**16/16**), Release Artifact #35, Provider Sandbox #13 and CodeQL/main-security #358 with no non-success checks.
- Task 8 establishes an enterprise-qualified release-candidate engineering state. It does not publish 1.0, create a public GitHub Release or publish to WordPress.org.
- Release-claim hardening narrows the merchant-facing WooCommerce gateway description to the certified boundary: wallet/payment-method availability depends on the merchant's UPayments account/provider configuration, and subscription auto-deduction requires separately validated provider setup.

### Enterprise Compatibility Certification — core runtime foundation — DONE / VERIFIED

- Added a permanent real WordPress/WooCommerce/MySQL runtime matrix covering 16 WordPress/WooCommerce/PHP × legacy/HPOS cells.
- Real RED head `23cc9edfa3a905730fbb3924318f09a06803e750` reproduced an activation fatal when `woocommerce_upayments_settings` was object-valued; minimal fix `e912819ad30c3be980c18fe104a1961f306a572a` added only the required `is_array()` guard.
- Strengthened activation certification to compare the complete serialized protected settings option byte-for-byte and prove the activation callback executed.
- Verified Classic gateway registration, standard Blocks registration/availability and real WooCommerce order CRUD under both legacy and HPOS authoritative storage.
- PR #47 final head `d46abc86f329a2b0ae24e79c18c371db2083a43a` passed Quality Gates #490, Compatibility Certification #18, CodeQL and all 16 runtime cells.
- Squash-merged as `5e4f33d24bcaed1032691c564b570e60c95a9483`; post-merge Quality Gates #491, Compatibility Certification #19, all 16 cells and CodeQL passed; branch auto-deleted.

### Enterprise Compatibility Certification — support metadata and HPOS declaration

- RED-A added real-runtime support-header assertions while leaving production metadata unchanged; Compatibility Certification #20 failed exactly because the prior WordPress minimum remained 5.6.
- GREEN-A derives public metadata only from the verified matrix: WordPress 6.9 minimum / 7.1 tested, WooCommerce 10.8 minimum / 11.1 tested, PHP 7.4 minimum. Exact candidate `b247965c2ff7e98c00b394b2672b5ef2ba14fba6` passed Quality Gates #495 and Compatibility Certification #23 across all 16 cells.
- RED-B then inspected WooCommerce's real feature registry and failed exactly because `custom_order_tables` was not declared compatible.
- GREEN-B adds only the guarded HPOS `custom_order_tables` declaration beside the already-existing `cart_checkout_blocks` declaration. The exact `UPayments.php` ratchet advances to 89,102 bytes for this declaration.
- Broader provider, feature, multilingual, browser/accessibility/performance and release certification remains pending.

### Architecture A3 — Gateway Settings/Admin Presentation — DONE / VERIFIED

- Extracted the complete characterized settings schema, validation, one-row allocation renderer and admin assets to `src/Admin/GatewaySettings.php` behind all legacy public gateway wrappers.
- Strengthened the permanent Gateway Settings gate with a frozen complete 21-field schema fixture and exact asset-registration tuples; final result **90 PASS / 0 FAIL**.
- Exact final PR #23 head `85028cfb4431cc29820eaca4e254bf6c87daa378` passed Quality Gates #158 and clean independent review.
- Squash-merged PR #23 as signed commit `6291196b35a952ea974549d1aa6d6ae9bbcc64dc`, tree `a7f66ee6cf8c9d5324a0ae77b8c61e69e87bdff7`; post-merge run #159 passed and the implementation branch was deleted.

### Architecture A4 — Subscription Presentation Boundary — DONE / VERIFIED

- Added `Simplix\Pay\UPayments\Subscription\Composition` and `Presentation` for the characterized product/admin/My Account hook and rendering surface while retaining all named global and public gateway compatibility wrappers.
- Kept the customer mutation handler, scheduler, cycle-claim journal, billing table, Charge/auto-deduct dispatch and protected metadata outside the presentation module.
- Added the mandatory Architecture Subscription Presentation regression gate, strengthened it to **75 PASS / 0 FAIL**, and reduced the exact `UPayments.php` ratchet to **205,702 bytes**.
- Exact final PR #24 head `2a2c6a4c67775b6614297d2c0150f3ca61220498` passed Quality Gates #164 and clean independent review.
- Squash-merged PR #24 as signed commit `d24b83356cc766f82c3ad9e529d3ec3f4194e887`, tree `f74899b93f493be872e0ce993e30079d0223dc7b`; post-merge run #165 passed and the implementation branch was deleted.

### Architecture A5 — Checkout Payload/Orchestration Core — DONE / VERIFIED

- Added pure `Simplix\Pay\UPayments\Payment\CheckoutPayload` and bounded `CheckoutOrchestrator` services behind the public legacy `process_payment()` compatibility entry point.
- Preserved protected request-body and provider-transport override seams via gateway-scoped closures, along with strict decimal/payload, H12 saved-card, single Charge dispatch, redirect and metadata behavior.
- Added the mandatory Architecture Checkout Orchestration gate and reduced the exact `UPayments.php` ratchet to **88,839 bytes**.
- Exact final PR #25 head `997e18d8eb6264a84c6a9a35158213d3d655e6b3` passed Quality Gates #173 and clean independent review.
- Squash-merged PR #25 as signed commit `3223a882867634a2ba7588d7afbd2b2e4b4c21e4`, tree `392b73425fa3219b6414a0984136b92c8ef77576`; post-merge run #174 passed and the implementation branch was deleted.

### Full Automated Quality Platform — Q1 Foundation

- Added a canonical development-only Composer manifest and committed lockfile with plugin execution disabled and no production package dependencies.
- Added PHPUnit pure-service tests, baseline-free PHPStan scope, risk-focused PHPCS/WPCS checks, locked dependency auditing and declared PHP-floor syntax CI for distributed PHP; development-only tests remain on the PHP 8.2 regression runtime.
- Made the protected H12 check an always-running aggregator that explicitly rejects failed or skipped Composer-quality and syntax prerequisites.
- Added the permanent Quality Platform Foundation regression gate while retaining every historical and architecture harness.
- Exact final PR #26 head `936e4630c83f7a92cbc4c77f061626e2b0c0c800` passed Quality Gates #177 and clean independent review.
- Squash-merged PR #26 as commit `9b3ead774a5a9bc2ac0f3b3ad754b2d99053f362`, tree `473543cd08515eedd764a4b1ef7b6581590d13a1`; post-merge run #178 passed and the implementation branch was deleted.

### Full Automated Quality Platform — Q2 Checkout Payload Analysis — DONE / VERIFIED

- Expanded PHPUnit boundary characterization and baseline-free PHPStan level 5 scope into `CheckoutPayload` without changing observable payment behavior or tool versions.
- Final exact-head evidence: PHPUnit **21 tests / 126 assertions**, Q1 **74/0**, Q2 **64/0**, PHPStan/PHPCS/audit clean and every historical/architecture/H12 regression green.
- Exact final PR #28 head `c2c30f90688747a523301cb776ed920ef39063f3` passed Quality Gates #182 and clean independent re-review.
- Squash-merged PR #28 as `356680b9fe8a2724e778d40386ca182247715249`, tree `3550fdbb0810af26808851e24e39a6130725e8db`; post-merge run #183 passed and the implementation branch was deleted.

### Full Automated Quality Platform — Q3 Payment Concurrency Analysis — DONE / VERIFIED

- Expanded baseline-free PHPStan/PHPCS and deterministic PHPUnit characterization into `StatusRateGate` and `OrderLock`.
- Froze exact 30-per-minute credential/mode-scoped option slots plus exact-record compare-and-swap order-lock takeover/release without changing executable runtime behavior.
- Exact final PR #29 head `e08be468b5453524996c525860c12d5619081132` passed Quality Gates #188 and clean independent exact-head review; Q1 was **74/0**, Q2 **64/0**, Q3 **69/0** and PHPUnit **31 tests / 220 assertions**.
- Squash-merged PR #29 as `30e99a6a456b72709c87e442b8437301ba64e99b`, tree `703a56c03e95862b8b4807d9a1ea28e2e3e201dd`; post-merge run #189 passed and the implementation branch was deleted.

### Full Automated Quality Platform — Q4 Authenticated Status Analysis — DONE / VERIFIED

- Expanded baseline-free PHPStan/PHPCS and deterministic PHPUnit characterization into `StatusVerifier`.
- Froze exact UPayments status destination validation before rate/Bearer use, hardened no-redirect/TLS HTTP handling and exact authenticated order/transaction binding.
- Exact final PR #30 head `8543bdfce1a4e216200791dc5637b646f49bcb59` passed Quality Gates #194 and clean independent exact-head review; Q4 was **68/0** and PHPUnit **39 tests / 327 assertions**.
- Squash-merged PR #30 as `4b3db92b0ded0c598bad0ab677babab9e6102811`, tree `ad5ae98d5e935bb48d1441f94e130f5d3adb3ca9`; post-merge run #195 passed and the implementation branch was deleted.

### Full Automated Quality Platform — Q5 Payment-Method Availability Analysis — DONE / VERIFIED

- Expanded baseline-free PHPStan/PHPCS and deterministic PHPUnit characterization into `PaymentMethodAvailability`.
- Froze exact credential/mode/site cache and advisory-lock identities, the durable 65-second gate, strict schema-3 caches, provider failure sentinel and bounded payment-button normalization.
- Exact final PR #31 head `d4132b0caccaa6edc6d7421afcfd8e9694563224` passed Quality Gates #197 and clean independent exact-head review; Q5 was **83/0** and PHPUnit **47 tests / 444 assertions**.
- Squash-merged PR #31 as `984053aee6bb50e62e457a639f44307e461f5e38`, tree `dee657b03f8d44670b0ae2501a40dabf718d4bb2`; post-merge run #198 passed and the implementation branch was deleted.

### Full Automated Quality Platform — Q6 Gateway Settings Analysis — DONE / VERIFIED

- Expands baseline-free PHPStan/PHPCS and deterministic PHPUnit characterization into `GatewaySettings`.
- Freezes the exact 21-field schema, subscription/save-card dependency, API/allocation validation, five-field non-secret sanitation, escaped single-allocation renderer and exact admin asset scopes.
- Adds development-only WordPress/WooCommerce admin fixtures and a permanent Q6 regression harness without changing payment truth, provider transport, scheduler state or protected compatibility identities.
- Exact final PR #32 head `85de7a009205e6bb810fad8ab8a0634ca91d1fa8` passed Quality Gates #201 and clean independent exact-head review; Q6 was **83/0** and PHPUnit **55 tests / 498 assertions**.
- Squash-merged PR #32 as `651e604659d1891e0f7d05b8e684edb4aa31c2b1`, tree `07f944a3adbbdbf6953ea96512555cb6b16286fe`; post-merge run #202 passed and the implementation branch was deleted.

### Full Automated Quality Platform — Q7 Public Order Status Analysis

- Expands baseline-free PHPStan/PHPCS and deterministic PHPUnit characterization into `PublicOrderStatus`.
- Freezes GET-only parsing, UPayments-order enforcement, exact owner/order-key authority, generic unavailable errors and the minimal allowlisted public response.
- Adds development-only WordPress/WooCommerce order/authentication/JSON fixtures and a permanent Q7 regression harness without changing payment truth, provider transport, callbacks, order mutation or protected compatibility identities.
- Exact final PR #33 head `48de59414c952d6f90ce90c4f462dde67fcbdabc` passed Quality Gates #212 and clean independent exact-head review; Q7 was **69/0** and PHPUnit **63 tests / 588 assertions**.
- Squash-merged PR #33 as `e00a80147d4f6267d137e1bdfa0b2d1211e00f6a`, tree `6ef43632a4868a1114b5468a38ad45138e41c393`; post-merge run #213 passed and the implementation branch was deleted.

### Full Automated Quality Platform — Q8 Release Identity Analysis

- Expands baseline-free PHPStan/PHPCS and deterministic PHPUnit characterization into `Release\Identity`.
- Freezes the public product/version/repository boundary, disabled update channel, historical installed identities and distinct future migration targets.
- Adds a permanent Q8 regression harness without activating the updater, renaming persisted identities or changing payment/bootstrap behavior.
- Exact final PR #34 head `458bf35b0cc60d78dc8f32d28605d1f60cbc501c` passed Quality Gates #218 and clean independent exact-head review; Q8 was **46/0** and PHPUnit **69 tests / 604 assertions**.
- Squash-merged PR #34 as `b59eb2d50b86a38d8ea130de63c38a672db86d32`, tree `109415fa6a4bc04bba60bb23275bc192dd232559`; post-merge run #219 passed and the implementation branch was deleted.

### Full Automated Quality Platform — Q9 Migration Settings Analysis

- Expands baseline-free PHPStan/PHPCS and deterministic PHPUnit characterization into `MigrationSettings`.
- Freezes the sole historical Woo gateway-option source, fail-closed credential/mode parsing, exact in-memory credential preservation and secret-free reporting redaction.
- Adds a permanent Q9 regression harness without adding credential input/storage or changing Phase 9I execution and payment behavior.
- Exact final PR #35 head `01ca31ec3bf55f60dbec5f8293c73ab5bfbdc9a5` passed Quality Gates #223 and clean independent exact-head review; Q9 was **62/0** and PHPUnit **76 tests / 663 assertions**.
- Squash-merged PR #35 as `f63591188e232505f8307cb71fdbe4c32d2dc4c7`, tree `96936981b8d3088a65c1d0917b7e5773952bc346`; post-merge run #224 passed and the implementation branch was deleted.

### Full Automated Quality Platform — Q10 Migration Bootstrap Analysis

- Expands baseline-free PHPStan/PHPCS and deterministic PHPUnit characterization into `MigrationBootstrap`.
- Freezes frontend inertness, exact admin/CLI contexts, bounded migration dependencies and canonical menu/command registrations.
- Adds a permanent Q10 regression harness without executing migration, adding operational contexts or changing payment behavior.
- Exact final PR #36 head `41b0d6d03af91b1e811562d609cf809345a221df` passed Quality Gates #226 and clean independent exact-head review; Q10 was **67/0** and PHPUnit **82 tests / 686 assertions**.
- Squash-merged PR #36 as `02a1ad24d262c3cb6d14653bf48aa31c3796ae4e`, tree `eae2fe0d0f0f54bef793ed6e58c9837bd01403ab`; post-merge run #227 passed and the implementation branch was deleted.

### Full Automated Quality Platform — Q19 Subscription Product Eligibility Consistency — DONE / VERIFIED

- Q18 is **DONE / VERIFIED** through PR #44, squash merge `fe572d2bed5a7250ea98e5b5935c19f1cc6b3246`, post-merge Quality Gates #442 and main CodeQL #238.
- Q19 removes arbitrary product-ID restriction semantics and enforces only exact `_upay_disable_subscription = yes` across Classic/Store API before provider transport.
- Q19 also preserves exact unslashed Classic subscription plan/interval tokens before strict parsing and rejects valid opted-out subscription plans before any cold-cache payment-availability/provider transport.
- Final PR #45 head `1717f0c25da7140a7799c7db3a7f016abecec7e9`, tree `8230778e3313e4d201de48b1a5cf170c42f7178d`, passed Quality Gates #463, PHPUnit **174/1063**, Q19 **22/0**, H12 PHP **1927/0**, H12 Blocks **144/0** and exact-head CodeQL with no new alerts.
- Squash merge `29ba16a1eabc00e25c3652ae838be9b9539b3a10` passed post-merge Quality Gates #464 and all post-merge CodeQL lanes; the implementation branch was deleted.
- Q19 closes the numbered Quality Platform. No Q20 is justified by current evidence; further work is owned by named certification, product-readiness and release-engineering programs.

### Full Automated Quality Platform — Q18 Blocks Availability Enforcement — DONE / VERIFIED

- Q17 is **DONE / VERIFIED** through PR #43, squash merge `570dbf3501b359b16767d070d18c25a67a0c24fe`, post-merge Quality Gates #415 and main security #195.
- Q18 enforces the canonical Woo gateway enabled state at the Blocks server activation boundary while preserving the declared fresh-install default `enabled=yes` for a missing key and failing closed for malformed storage or malformed explicit values.
- Q18 adds permanent Blocks availability regression coverage, baseline-free analyzer ownership and WooCommerce logger usage without claiming broad Blocks/platform certification.
- Q19 subsequently closed the evidence-backed subscription product-eligibility gate through PR #45. The numbered sequence is now closed at Q19; further work moves to named certification, product-readiness and release-engineering programs unless new enterprise-critical evidence independently demonstrates a distinct bounded defect.

### Full Automated Quality Platform — Q17 Payment Runtime Analysis — DONE / VERIFIED

- Expands baseline-free PHPStan level 5/PHP 7.2 and risk-focused PHPCS ownership into `CheckoutOrchestrator.php` and `PaymentLifecycle.php`.
- Adds process-isolated deterministic PHPUnit characterization for checkout/reconciliation order-ID boundaries, callback merge behavior and provider-bound payment-runtime inputs.
- Hardens canonical Woo order IDs, terminal-newline currency/IBAN boundaries and same-second Charge-attempt identity while preserving the provider-facing 32-lowercase-hex order-ID shape.
- Preserves authenticated status binding, lock/rebind TOCTOU protection, attempt-scoped cursor rotation, Woo `payment_complete()` semantics, no-resurrection rules and bounded reconciliation; legacy CAPTURED/payment metadata is now staged only after Woo paid-state + transaction-ID postconditions succeed.
- Q17 closed the bounded payment-runtime tranche through PR #43 and verified merge `570dbf3501b359b16767d070d18c25a67a0c24fe`; Q18 subsequently closed through PR #44 and verified merge `fe572d2bed5a7250ea98e5b5935c19f1cc6b3246`.

### Full Automated Quality Platform — Q16 Migration Core Analysis — DONE / VERIFIED

- Expanded baseline-free PHPStan level 5/PHP 7.2 and risk-focused PHPCS ownership into `MigrationPreflight`, `MigrationBatch` and `MigrationExecutor`.
- Added deterministic migration-core PHPUnit characterization while preserving every original Phase 9I preflight/executor/operations regression.
- Hardened full-string numeric/generation/digest/reason parsing, preserved bounded scans/checkpoints and kept SQL preparation explicit without broadening migration eligibility.
- Final reviewed PR #42 head `3cff2fcc64053d79be7427696c86039f1b52bbfd`, tree `b9cc6eafb3c7f8df36b9c5db8b2e45bb330688d2`, passed Quality Gates #315 with PHPUnit **160 tests / 987 assertions**, Q16 **120/0**, H12 PHP **1927/0**, H12 Blocks **144/0** and CodeQL #83; exact-head independent review was clean.
- Squash-merged as `06a9ebd732c7cc3f062d4bb361aaef4054a1dfa3`; post-merge Quality Gates #316 and main security run #84 passed and the implementation branch was deleted.

### Full Automated Quality Platform — Q15 Subscription Presentation Analysis — DONE / VERIFIED

- Expanded baseline-free PHPStan level 5/PHP 7.2 and risk-focused PHPCS ownership into the Architecture A4 subscription-presentation boundary.
- Added deterministic product/admin/cart/My Account characterization and malformed-input/output hardening without running scheduler, billing, provider or payment behavior.
- Exact final PR #41 head `01a06d45fcc0bc3d08da8d58f6be177b232bb1d4`, tree `ea5b0b3880a99999577d51a9ed5f6a8c77a52cf0`, passed Quality Gates #253 with PHPUnit **144 tests / 899 assertions** and Q15 **107/0**.
- Squash-merged as `a4bbb05021dbded73072c0ba108a18245b60ad88`; post-merge Quality Gates #254 passed and the implementation branch was deleted.

### Full Automated Quality Platform — Q14 Migration Admin Analysis — DONE / VERIFIED

- Expands baseline-free PHPStan level 5/PHP 7.2 and risk-focused PHPCS ownership into the existing privileged Phase 9I migration-admin adapter.
- Adds PHPUnit characterization for exact submenu registration, capability-before-request authorization, POST nonce verification, credential-free bounded form input, explicit execute confirmation, resume/offset exclusion and escaped/redacted output.
- Adds development-only WordPress admin fixtures/stubs and a permanent Q14 harness without executing migration/provider behavior or changing valid request behavior.
- Rejects terminal-newline offset/limit values with an absolute regex end anchor, replaces lossy control-token normalization with a byte-preserving request-method allowlist plus a raw-unslashed action allowlist, and removes only analyzer-proven unreachable missing-reason fallbacks.
- Exact final PR #40 head `b2d8630a5903af8f26a7f770a2a80547c871f7c6` passed Quality Gates #247 and clean independent exact-head review; Q14 was **109/0** and PHPUnit **129 tests / 825 assertions**.
- Squash-merged PR #40 as `22857f6304d4b4f19ec1cb6303a80d120173bcd1`, tree `53107c93c8756985461a8d75e2009c91b89ee851`; post-merge run #248 passed and the implementation branch was deleted.

### Full Automated Quality Platform — Q13 Migration CLI Analysis — DONE / VERIFIED

- Expands baseline-free PHPStan level 5/PHP 7.2 and risk-focused PHPCS ownership into the existing Phase 9I WP-CLI adapter.
- Adds PHPUnit characterization for strict requests, explicit execute confirmation, resume/offset exclusion, bounded integers, redacted JSON and exact CLI errors.
- Extends development-only WP-CLI fixtures/stubs and adds a permanent Q13 harness without executing migration/provider behavior or changing observable runtime behavior.
- Removes one PHPStan-proven unreachable missing-reason fallback; every `MigrationBatch::resumeOffset()` result already carries the exact reason returned to the CLI.
- Makes the permanent Q11/Q12 playbook checks closure-aware so later verified milestones cannot erase their immutable merge/tree evidence.
- Rejects terminal-newline offset/limit values with an absolute regex end anchor so canonical integer parsing is exact.
- Exact final PR #39 head `302dcdf9c1bbd3a1d259790e8f9f9c2d694b74d7` passed Quality Gates #236 and clean independent exact-head review; Q13 was **77/0** and PHPUnit **105 tests / 766 assertions**.
- Squash-merged PR #39 as `a744417e1ec2f40b4f59706df84589d8b18638cb`, tree `be7c52143d2085550790b742d164ecbec413377f`; post-merge run #237 passed and the implementation branch was deleted.

### Full Automated Quality Platform — Q12 Subscription Product Type Analysis — DONE / VERIFIED

- Expands baseline-free PHPStan level 5/PHP 7.2 and risk-focused PHPCS ownership into the guarded global `WCProductCustomType` compatibility shim.
- Adds isolated-process PHPUnit characterization for absent base, available base and predeclared-child load states, plus the exact `WC_Product_Simple` parent and historical `custom_type` result.
- Adds a development-only analyzer base-class stub and permanent Q12 regression harness without changing production source behavior or entering hook, scheduler, cycle-claim, billing, dispatch, mutation or provider-transport ownership.
- Exact final PR #38 head `4396b83ef67a90d6d12d1d761e6c071e601c235c` passed Quality Gates #231 and clean independent exact-head review; Q12 was **63/0** and PHPUnit **90 tests / 714 assertions**.
- Squash-merged PR #38 as `6dc53bdaf60f12774d7516294d7004974be3874f`, tree `b8a9f956e304fa9dba7658809207ddae14b1f4e1`; post-merge run #232 passed and the implementation branch was deleted.

### Full Automated Quality Platform — Q11 Subscription Composition Analysis — DONE / VERIFIED

- Expands baseline-free PHPStan/PHPCS and deterministic PHPUnit characterization into `Subscription\Composition`.
- Freezes the exact ordered presentation/gateway hook topology and legacy checkout/storage module initialization.
- Adds a permanent Q11 regression harness while preserving exact Scheduler/CycleClaim blobs and excluding billing, dispatch, mutation and provider-transport ownership.
- Exact final PR #37 head `2a03537723ec937e58337dfa3432500c2ce85728` passed Quality Gates #229 and clean independent exact-head review; Q11 was **84/0** and PHPUnit **87 tests / 708 assertions**.
- Squash-merged PR #37 as `e544a65130d4b009efea179038dd03275cd46897`, tree `f27880f5f2a93f1dfd6428619e5bffa75e0bd4aa`; post-merge run #230 passed and the implementation branch was deleted.

### Architecture A2 — Payment-Method Availability Client/Cache — DONE / VERIFIED

- Extracted the characterized availability client/cache to `src/Provider/PaymentMethodAvailability.php` behind public `getUpayPaymentMethods()` while preserving cache identity, site/mode locking, the 65-second durable gate, strict provider normalization and fail-closed presentation.
- Added the mandatory Payment-Method Availability harness; the final exact-head and post-merge result was **102 PASS / 0 FAIL** alongside the complete historical and architecture stack.
- Exact final PR #22 head `bdb627520aa28e71b69a91f8ef71d04d257a3ad8` passed Quality Gates run #155 and clean independent review.
- Squash-merged PR #22 as signed commit `f85894271e8f991e77a8e6a2b306f4d191483bbd`, tree `1addbcc02e0d30f57a948cafd8111fb94e60c4da`; post-merge run #156 passed and the implementation branch was deleted.

### Architecture A1 — Provider Endpoint/Mode Resolution — DONE / VERIFIED

- Extracted deterministic live/test endpoint resolution to `src/Provider/EndpointResolver.php` while preserving all four public gateway compatibility wrappers and the inherited URL bytes.
- Added the mandatory Provider Endpoints harness; the final exact-head and post-merge result was **49 PASS / 0 FAIL** alongside the complete historical and architecture stack.
- Kept the official provider production-host difference out of this structure-only tranche as a separately researched future runtime migration.
- Exact final PR #21 head `baed693964556120dc7ad07dbc740d3acc1af20f` passed Quality Gates run #152 and clean independent review.
- Squash-merged PR #21 as signed commit `d43d175a1443709d42efabfbe78519a5a84f4dc9`, tree `ddb2ac7cd8b2d4f454867e10bc361fee94dbcf4b`; post-merge run #153 passed and the implementation branch was deleted.

### Security Threat-Model Closure — DONE / VERIFIED

- Closed the public historical order-status IDOR by requiring an UPayments order plus exact logged-in ownership or exact WooCommerce order key; numeric order ID alone is no longer authority and returned state is allowlisted.
- Replaced nonce-bearing subscription pause/resume/unsubscribe GET mutations with exact-owner-bound POST forms/actions, action-specific nonce verification, subscription object preflight and valid transition checks.
- Removed Google Fonts and cdnjs Font Awesome checkout dependencies and replaced classic plus Checkout Blocks chevrons with local presentation.
- Tightened plain provider/order metadata to text escaping, stored settings to attribute escaping, and removed `$_REQUEST` from checkout display markers.
- Added local WooCommerce nonce/post-ID/`edit_post` preconditions before plugin product-meta writes.
- Added permanent `tests/harness/security-threat-model-harness.php` to required Quality Gates; final characterization is **81 PASS / 0 FAIL**.
- Preserved existing provider host/TLS/redirect/Bearer, payment-truth, H12 identity, Phase 9I authorization, subscription no-blind-retry and immutable GitHub Actions-pin controls.
- Fixed one valid automated P2 review finding before merge by covering the Checkout Blocks Font Awesome seam explicitly in the permanent security harness.
- Exact final PR #17 head `fba12225899c3e01d6b23a6bba2f757a3b5f6a4a` passed full merge-ref Quality Gates run #88.
- Squash-merged PR #17 as `01f3fc59eed8641b3e5372558f61a7a0f0cdfac9`, tree `e0027005f059fad03d8c08273b7aac6553c45f53`, with VERIFIED GitHub signature; implementation branch was deleted.
- Post-merge `main` Quality Gates run #89 passed the complete workflow again.
- Explicit non-claims remain: webhook HMAC/signature is provider-document unresolved, automatic refunds are unsupported pending durable idempotency/reconciliation, subscription auto-deduction is not broadly recurring-billing certified, and this is not broad penetration-test/PCI/platform/feature/performance/production certification.

### Historical program transition — Enterprise Compatibility Certification

**Enterprise Compatibility Certification** became the active gate at that milestone. Architecture A1-A5, Quality Platform Q1-Q19 and the PR #47 core runtime foundation are DONE / VERIFIED. That test-first declaration tranche published only matrix-proven WordPress/WooCommerce/PHP metadata and HPOS/Blocks feature declarations. Provider sandbox, feature-specific, multilingual, browser/accessibility/performance, operations and release certification remain open; completed gates do not establish broad feature, performance, PCI/compliance or production certification.

### Provider Contract & Payment Lifecycle — DONE / VERIFIED

- Researched and froze the ordinary-checkout UPayments/WooCommerce lifecycle contract against current official provider and WooCommerce documentation before implementation.
- Added isolated `Simplix\Pay\UPayments\Payment` lifecycle components rather than broadly refactoring the inherited gateway bootstrap.
- Preserved the historical `wc_upayments` route while moving ordinary browser/webhook financial truth to an earlier-priority controller.
- Made callback/browser payload fields non-authoritative; financial transitions require Bearer-authenticated Get Payment Status plus strict order binding.
- Added exact HTTPS UPayments status-host/path validation, redirect prohibition, TLS verification and finite timeout before Bearer credentials can be sent.
- Added a credential/mode-scoped atomic status-query gate at the stricter documented **30 requests/minute** ceiling while provider documentation remains contradictory.
- Added exact binding for `track_id`, `merchant_requested_order_id`, Woo order reference, currency and amount.
- Replaced display-precision monetary comparison with canonical exact decimal equality: trailing-zero equivalents are accepted, but additional fractional value can never round into equality.
- Classified exact provider results into CAPTURED / PENDING / FAILED / CANCELLED / INDETERMINATE; provider `NULL`, Processing-style and unknown future values remain unpaid and fail closed.
- Replaced direct paid-state `update_status()` semantics with WooCommerce `payment_complete($verified_payment_id)` and verified standard transaction-ID/paid-state postconditions before setting `_upay_verified_capture`.
- Prevented duplicate/replayed verified captures from repeating provider calls or payment-complete lifecycle hooks.
- Prevented terminal callback results from downgrading paid orders and prevented refunded orders from being resurrected.
- Added separate unverified and trusted reconciliation cursors; the former exists only for safe retry routing and is promoted only after authenticated rebinding.
- Scoped cursor/reconciliation state to the current `UPayments_order_id`, preventing a later Charge attempt on the same Woo order from inheriting stale attempt state.
- Added bounded deduplicated reconciliation at **60 / 120 / 240 / 480 seconds**, maximum four scheduled attempts, with no Charge retry.
- Added per-order database locking with exact compare-and-swap stale takeover/release semantics to prevent callback/browser/cron lifecycle races.
- Kept callback request parsing conflict-safe across GET/POST, excluded cookies, and removed `$_REQUEST` from the new lifecycle surface.
- Kept automatic WooCommerce refunds intentionally unsupported because UPayments documents asynchronous completion, no refund webhook and no idempotency keys; safe automation requires a later durable refund-intent/idempotency/reconciliation design.
- Froze current multi-merchant support as one additional merchant allocation only; arbitrary marketplace multi-split routing remains uncertified.
- Kept provider webhook HMAC verification explicitly unresolved instead of fabricating a verifier from incomplete public documentation.
- Added permanent Provider Payment Lifecycle and Provider Exact Amount Binding harnesses to required Quality Gates.
- Closed four valid automated review findings before merge: wp_salt/rate-gate seam, first-query transient reconciliation, stale-lock race and amount-rounding mismatch.
- Exact final PR #15 reviewed head `d2b08ebe1e65ad4ea8f4e06b41423e7bd9904fc3` passed Governance, tracked PHP syntax, Phase 0 **35/0**, Phase 9I preflight **123/0**, executor **59/0**, operations **81/0**, Provider Lifecycle **141/0**, Provider Exact Amount **4/0**, H12 PHP **1927/0**, Blocks syntax and H12 Blocks **144/0**.
- Squash-merged PR #15 as `9569e39973a9e94926087738eae06c3846361943`, tree `40ec562674361624c2764263ba55cfba84594955`, with VERIFIED GitHub signature and implementation-branch deletion.
- Post-merge `main` Quality Gates run #71 passed the complete workflow again.

### Phase 9I — historical token-identity migration — DONE / VERIFIED

- Added deterministic read-only migration preflight with exact `CLEAN`, `MIGRATABLE`, `BLOCKED` and `INDETERMINATE` classifications.
- Covered all 13 historical blocker families with explicit fail-closed behavior, including cross-user conflicts, malformed/mismatched scope or secret evidence, incomplete history, unloadable orders and force-refresh uncertainty.
- Kept preflight at zero provider calls and zero identity writes.
- Added a locked migration executor that acts only on fresh `MIGRATABLE` evidence and never fabricates `canonical` / `create_201` provenance.
- Limited migrated historical identity to `legacy_compat` / `legacy_verified_capture` with exact readback and final CLEAN verification.
- Preserved historical order metadata instead of rewriting payment/subscription evidence during migration.
- Added bounded admin and WP-CLI operations with dry-run, explicit execute confirmation, strict user-list/window bounds and no separate credential input surface.
- Added a separate redacted `_simplixpay_upayments_migration_result_v1` operations-result ledger for every processed user, including CLEAN, BLOCKED, INDETERMINATE, dry-run and exception outcomes.
- Added durable resume using credential/mode/list-scoped HMAC batch fingerprints without persisting the API key.
- Added fail-closed checkpoint semantics: failed result persistence stops the page and leaves the same user as the retry point; valid identity mutation is not rolled back and executor idempotency makes re-evaluation safe.
- Kept the migration operational surface isolated from provider transport, checkout, Store API, frontend and cron paths.
- Verified preflight PR #11 merge `8cca32819dd165e35efa0fcc5a48bdd551757d8c` with tree `c0af8a2ab1fbd2494f961ee9f924c00aaf519ab0`.
- Verified executor PR #12 merge `708253bd9d0daf217735fbb087b360e8b848136c` with tree `e222a18c9808229fdde79efb42268d8c3fbd33ae`.
- Verified operations PR #13 merge `db1c4ea4dab45bc1ffaf4529e0ccb940153cd999` with tree `5bec24ad26c66a504cd0dd609f4311f9e70add76` and VERIFIED GitHub signature.
- Phase 9I completion certifies the migration system/safety contract, not automatic migration of every merchant installation.

### Phase 0 — release identity and updater ownership — DONE / VERIFIED

- Established the active public plugin identity as **SimplixPay for UPayments** by **Simplix Innovations**.
- Established independent development version **0.1.0**.
- Added canonical release identity under `Simplix\Pay\UPayments\Release\Identity`.
- Removed inherited `upaymentskwt/woocommerce` update authority and bundled Plugin Update Checker.
- Disabled external self-updates pending a tested distribution/basename contract.
- Preserved transitional `UPayments.php`, `upayments` text domain and compatibility-sensitive payment identities.
- Changed uninstall behavior to retain merchant/payment data by default.
- Added permanent Phase 0 release-identity characterization: **35 PASS / 0 FAIL** with H12 PHP **1927/0** and Blocks **144/0**.

### Repository foundation — DONE / VERIFIED

- Established standalone canonical repository `SimplixInnovations/simplixpay-upayments` with preserved historical audit provenance.
- Established formal product identity **SimplixPay for UPayments** and canonical slug `simplixpay-upayments` while protecting persisted historical UPayments identities.
- Added permanent repository instructions, project-control documents, CODEOWNERS, issue/PR governance, security/support policies, MIT license and provenance notice.
- Added required GitHub Actions quality gates and protected-branch/security controls.

## Historical engineering record

The large pre-product H12 engineering changelog is preserved byte-for-byte at:

[`docs/history/H12-ENGINEERING-CHANGELOG.md`](docs/history/H12-ENGINEERING-CHANGELOG.md)

It documents engineering corrections made before the standalone SimplixPay product history was established and must not be interpreted as SimplixPay product releases.
