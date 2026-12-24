# Provider Contract & Payment Lifecycle

> **Historical closed-gate record.** This file preserves the verified provider/payment-lifecycle milestone and its then-current program wording. Current SUCheckout program/repository state is owned by `PROJECT-STATUS.md`; the payment invariants remain permanent unless separately superseded by reviewed evidence.

**Status:** DONE / VERIFIED

**Repository:** `SimplixInnovations/simplixpay-upayments`

**Discovery base:** `8e5a93ceb4f133663fdf433cc1a10b8b36c13d97`

**Implementation PR:** #15

**Final reviewed head:** `d2b08ebe1e65ad4ea8f4e06b41423e7bd9904fc3`

**Verified squash merge:** `9569e39973a9e94926087738eae06c3846361943`

**Merge tree:** `40ec562674361624c2764263ba55cfba84594955`

**Verified parent:** `8e5a93ceb4f133663fdf433cc1a10b8b36c13d97`

**Discovery / verification date:** 2026-08-25

## Closure decision

Provider Contract & Payment Lifecycle is **DONE / VERIFIED** for the ordinary WooCommerce checkout lifecycle scope defined below.

The gate is closed because the provider/WooCommerce contract was researched against current official documentation, frozen before runtime implementation, implemented behind an isolated `Simplix\Pay\UPayments\Payment` strangler, independently challenged by automated review, fully regression-tested on the exact PR merge-ref, squash-merged, post-merge verified on `main`, and cleaned up.

This closure certifies the reviewed local lifecycle contract. It does **not** certify automatic refunds, arbitrary multi-merchant marketplace splitting, provider webhook HMAC verification that UPayments has not fully documented, subscription auto-deduction redesign, broad security closure, or broad WooCommerce/WordPress/PHP/WPML/performance compatibility.

The program gate immediately after this closure was **Security Threat-Model Closure**; that bounded gate, Architecture discovery/A1-A5 and Quality Platform Q1-Q19 are now **DONE / VERIFIED**. The current program gate is **Enterprise Compatibility Certification**.

## Scope

This gate covers the ordinary checkout payment lifecycle:

- existing Charge request/response behavior already characterized by H12;
- browser return and server-to-server notification handling;
- authenticated Get Payment Status reconciliation;
- deterministic provider-result classification;
- WooCommerce paid/failed/cancelled transitions;
- replay/idempotency and bounded reconciliation;
- status-query rate limiting;
- current refund and multi-merchant capability boundaries.

Historical token migration remains governed by the closed H12/Phase 9I contracts. Subscription auto-deduction retains its separately characterized scheduler/attempt-journal path and was not silently rewritten by this tranche.

## Evidence registry

Official UPayments documentation reviewed on 2026-08-25:

- Make Charge: `https://developers.upayments.com/reference/addcharge`
- Webhook: `https://developers.upayments.com/reference/webhook`
- Get Payment Status: `https://developers.upayments.com/reference/checkpaymentstatus`
- Possible Gateway Responses: `https://developers.upayments.com/reference/possible-gateway-responses`
- Refund: `https://developers.upayments.com/reference/refund`
- Multi-Merchant API: `https://developers.upayments.com/reference/multi-merchant-api`
- FAQ: `https://developers.upayments.com/reference/faqs`
- Test Environment: `https://developers.upayments.com/reference/test-environment-details`

Official/current WooCommerce documentation reviewed on 2026-08-25:

- Payment Gateway API: `https://developer.woocommerce.com/docs/features/payments/payment-gateway-api`
- Order statuses: `https://woocommerce.com/document/managing-orders/order-statuses/`
- current `WC_Order::payment_complete()` implementation/reference.

Live source base characterized:

- `UPayments.php` blob `0f9ee544afcd846e01ff0bee4072175b93e49c60`;
- historical callback route `wc_upayments`;
- inherited Bearer-authenticated `get-payment-status/{track_id}` behavior;
- existing Phase 0, Phase 9I, H12 PHP and H12 Blocks regression suites.

## Frozen provider/lifecycle contract

### Request signing (HMAC)

UPayments requires every API request to be signed ([HMAC Authentication](https://developers.upayments.com/reference/hmac-authentication)): production rejects unsigned requests from 2026-12-31 (Kuwait time) and rejects invalid signatures already. Every SUPCheckout egress (Charge, check-payment-button-status, retrieve-customer-cards, create-customer-unique-token, get-payment-status, auto-deduct) is signed by one signer, `Provider\RequestSigner`:

- headers `Authorization: Bearer <API key>`, `X-Timestamp` (Unix seconds) and `X-Signature` = Base64(raw HMAC-SHA256(timestamp + UPPER(method) + path + body, Secret Key));
- the path is everything after `/api/v1/` in the exact request URL; a URL without `/api/v1/` is never sent;
- the body is serialized once and the signed string is the exact string sent; GET signs an empty body;
- the Secret Key (HMAC) is the write-only gateway setting `hmac_signature_key` (never rendered, returned by REST, logged, exported or reported; surrounding whitespace is trimmed when it is saved and read, and a value that is blank after trimming counts as missing); test mode with a documented public sandbox API key and no saved secret uses the documented public sandbox secret;
- live mode with no secret → the method is not offered at checkout (Classic `is_available()`, the available-gateways filter and Blocks/Store API share `GatewaySettings::is_runtime_eligible()`), and the admin sees a notice;
- no secret resolves → no request is sent: Charge fails with a generic checkout error and an order note with the reason code `secret_missing` (or `unsignable_request` for a URL without `/api/v1/`), status verification returns `signing_secret_missing` (unauthenticated, no rate slot taken, not retried), auto-deduct is released before dispatch, and the log line carries the same reason code;
- the track ID in the status path must be ASCII letters and digits, optionally with `-` and `_` (UPayments documents 32 hex characters followed by `v2`); anything else, such as `.`, `..`, `/` or `%`, could change the path the HTTP client sends away from the signed path, so it is refused as `invalid_track_id` before any URL, request, rate slot or notice;
- `401` signature refusal (the whole value of a decoded error-code field, or the whole body, trimmed and compared case-insensitively, is the documented `INVALID_SIGNATURE` or the observed `Invalid signature`; a body that only mentions either inside a sentence, another field or an echoed request is not a signature refusal) → `signature_rejected`: never retried (Charge, create-token, auto-deduct), status follows the existing non-retryable 401 path, no order is marked paid or failed from it, the order note carries the reason code `signature_rejected`, and an admin notice asks to check the Secret Key and the server clock (signatures are valid for 60 seconds). Any write of the gateway settings option (settings screen, WooCommerce REST API, WP-CLI) clears that notice;
- sandbox evidence (2026-12-21, public sandbox credentials, signed Charge initialization): an invalid signature → HTTP `401` with the body exactly `{"error":"Invalid signature"}` (not the documented `INVALID_SIGNATURE`); a valid signature → `201`; an unsigned request → `201` before the 2026-12-31 enforcement date;
- a cached payment-method answer is scoped to the Secret Key (HMAC) through a keyed, non-reversible fingerprint, so a changed secret is checked with UPayments again before Preflight or the setup checks report it as working.

Signing changes authentication only. Payment authority is unchanged: an authenticated, bound Get Payment Status response remains the only financial truth.

### Charge

- POST `/api/v1/charge` with Bearer authentication and HMAC request signing.
- `notificationUrl` is mandatory.
- Charge success requires HTTP `201`, boolean `status === true`, structurally valid response data and a valid external redirect URL under the existing H12 contract.
- Successful Charge initialization is **not** proof that funds were captured.
- An indeterminate Charge is never blindly retried by lifecycle reconciliation because no provider idempotency contract for Charge is assumed.

### Callback/webhook authority

UPayments callback/browser fields are routing and diagnostic input only. They never authorize a financial state transition.

The new lifecycle controller:

- preserves the historical `wc_upayments` route;
- runs at priority 5 before the inherited priority-10 handler;
- leaves the inherited `get_order_status` display poll untouched;
- merges GET/POST callback values explicitly and rejects conflicting values;
- excludes cookies and never uses `$_REQUEST`;
- locally preflights Woo order ID and `UPayments_order_id` before provider lookup.

### Authoritative payment truth

Financial truth is established only through this chain:

1. Bearer-authenticated, HMAC-signed Get Payment Status response;
2. exact HTTPS UPayments status-host/path allowlist;
3. HTTP `201` and strict top-level success/schema validation;
4. strict transaction binding to the WooCommerce order;
5. deterministic provider-result classification;
6. concurrency-locked WooCommerce state transition.

Browser return parameters, webhook fields, provider result text and callback `payment_id` never authorize paid state by themselves.

### Exact transaction binding

Every authenticated status response used to mutate an order must bind all of:

- `track_id` exactly to the current reconciliation cursor;
- `merchant_requested_order_id` exactly to local `UPayments_order_id`;
- `reference` exactly to the WooCommerce order ID;
- `currency_type` exactly to the order currency after the existing UPayments currency mapping;
- `total_price` exactly to the local order total using canonical decimal-string equality;
- for `CAPTURED`, a non-empty provider `payment_id`.

Amount comparison does **not** round through WooCommerce display precision. Canonical decimal values may differ only by insignificant trailing fractional zeros. For example, `10.00` equals `10.0000`; `10.004` does not equal `10.00`.

Charge amount snapshot (A1-07). WooCommerce re-rounds an order total to the current request's `wc_get_price_decimals()` every time the order loads. A 3-decimal KWD order charged at `12.345` therefore reads as `12.35` in a webhook or cron request on a store whose default currency has 2 decimals. To keep binding exact, a successful Charge records `_supcheckout_charge_amount_v1` = `{requested_order_id, amount, currency}` under the order lock, where `amount` is the exact token sent as `order.amount`. When the snapshot belongs to the attempt being bound and has the order's currency, `total_price` must equal the snapshot amount exactly. The snapshot is used only while the order is unedited:

- if the snapshot equals `get_total()` exactly, it is used, which is the same exact comparison as without a snapshot;
- otherwise the request has fewer decimals than the Charge, and two further conditions must both hold. First, the snapshot rounded with `wc_format_decimal($amount, wc_get_price_decimals())`, the rounding WooCommerce applied to this request's total, must equal `get_total()`. Second, the snapshot must equal the persisted order total **exactly**. That total is read independently of the request's decimals: `total_amount` from the HPOS orders table when `OrderUtil::custom_orders_table_usage_is_enabled()`, otherwise the CPT `_order_total` post meta, then canonicalized.

The rounding check alone is not enough. An edit inside the same rounding bucket (charged `12.341`, edited to `12.344`, both `12.34` at 2 decimals) passes it, and only the persisted total shows the edit. The rounding is only a comparison. The amount bound is the snapshot itself, so a provider amount equal to the re-rounded total but not to the charged amount never binds. Orders without a usable snapshot (those charged before this change, a late callback for an earlier attempt, or a malformed value) are compared exactly with `get_total()`. The key exists only under its SUPCheckout name and is not in `Takeover\Keys`, so the takeover never copies, removes or finalizes it.

Stored-total check on every bind (R-1). The persisted order total is not only a snapshot condition. Every bind, with or without a snapshot, also requires `total_price` to equal the persisted total exactly, read as above (one read per bind). This catches an edit made at a higher precision than the binding request, which `get_total()` re-rounds back to the charged amount. The outcomes are:

- an amount that fails the comparison above, or differs from the persisted total, fails with `binding_amount` (unless a filter changes the order total, below). It is final: no re-check is scheduled, the merchant gets one note for the track, and an order on a trusted cursor leaves the hourly sweep;
- a persisted total that cannot be read (missing, not a plain decimal, or a passing database error) fails closed with `binding_persisted_total_unreadable`. It is **retryable**, not a mismatch: the order keeps its bounded reconciliation schedule (at most `MAX_RECONCILE_ATTEMPTS`), and gets no mismatch note. The same reason is kept when the read fails on the rebind under the order lock: the primary path schedules its bounded re-check, and a capture-only (secondary) track stays in its bounded per-track window and is noted if that window runs out.

Order-total filters fail closed. WooCommerce's `woocommerce_order_get_total` filter changes what `get_total()` reports but not the stored total. On a store where a plugin uses it, the two totals differ, so a bind cannot confirm the amount and the order is never marked paid. When the provider amount equals either the stored total or the filtered total, the reason is `binding_total_filtered` instead of `binding_amount`. It fails closed in the same final way, including leaving the hourly sweep: the answer cannot change while the plugin stays active. Its note says that a plugin changes the order total WooCommerce reports, so SUPCheckout could not confirm the payment amount, and that the merchant should review the order against the UPayments dashboard. An amount that matches neither total stays `binding_amount`.

### Provider-result classification

Only exact provider values receive state-changing meaning:

| Provider result | Local class | Woo behavior |
|---|---|---|
| `CAPTURED` | `CAPTURED` | canonical Woo payment completion |
| `PENDING` | `PENDING` | remain unpaid; reconcile |
| `AUTHORIZED` | `PENDING` | remain unpaid; reconcile |
| `APPROVED` | `PENDING` | remain unpaid; reconcile |
| `NOT CAPTURED` with transaction `status` `PENDING`, not final | `PENDING` | not paid yet: remain unpaid; reconcile |
| `NOT CAPTURED` (final, or any other `status`, or none) / `FAILED` / `ERROR` | `FAILED` | fail only an unverified/unpaid order; keep checking until the result is final |
| `CANCELED` | `CANCELLED` | final: cancel only an unverified/unpaid order. Not final: fail it and keep checking |
| `FAILURE` / `CANCELLED` (undocumented; the official plugin handles them) | `FAILED` / `CANCELLED` | as the two rows above |
| `NULL` provider result | `INDETERMINATE` | remain unpaid; reconcile |
| `Processing` / unknown future value | `INDETERMINATE` | remain unpaid; reconcile |
| `REFUND` / `Partially Refunded` for unverified initial payment | `INDETERMINATE` | never infer initial capture; when final, stop checking and note it once |
| `VOIDED` for unverified initial payment | `INDETERMINATE` | never infer initial capture; when final, note it once |

Unknown future values fail closed. Provider documentation indicating pending/processing/NULL-style outcomes are non-terminal is preserved rather than guessed into failure.

**The transaction-level `status` field is not the result.** The table above classifies the transaction's `result`. The separate `data.transaction.status` field is not used for classification, with one exception: `NOT CAPTURED` with `status: "PENDING"` (`error_message: "Not Processed"`) is UPayments' documented answer for a payment page that was opened but not paid, so it is pending and not a decline. `ProviderResult::is_not_processed()` decides this for every path (callback, re-check, sweep, lookup); it compares the status without case or surrounding space. `isTerminalStatus: true` always wins: with it the same answer is a final decline, as UPayments documents for an expired link and for white-label KNET. A missing or false flag leaves it pending. No `status` value can ever make a payment captured. The takeover rehearsal (2026-10-18, order #11590, `docs/project/evidence/TAKEOVER-REHEARSAL-2026-10-18.md`) observed this sandbox response for a KNET session that errored before authorization:
- `transaction.status: "error"`;
- `result: null`, `payment_date: null`, `tran_id: ""`;
- no `isTerminalStatus` field.

Under the table above it stays `INDETERMINATE`:
- **Provider documentation.** UPayments' "Possible Gateway Responses" reference says a NULL, Pending or Processing result must not be treated as a failure. Its CRON job can still update a KNET transaction to CAPTURED for up to about 13 minutes. The Get Payment Status reference documents only `status: "done"` and does not define `"error"`.
- **Reconciliation window.** Reconciliation retries at 60, 120, 240 and 480 seconds, about 15 minutes, which is past that window. The hourly sweep then keeps checking the order until 48 hours after it was created.
- **Late captures.** A later authenticated `CAPTURED` still completes the order.

The order is never failed on `transaction.status` alone.

### Result finality (`isTerminalStatus`)

UPayments' public documentation, read on 2026-12-22, now answers the question this section used to leave open: a result is final only when `isTerminalStatus` is true.

| Documented fact | Source |
|---|---|
| A result is final only when `data.transaction.isTerminalStatus` is true. Get Payment Status sends it as a JSON boolean; the webhook sends it as `0` or `1` | [Get Payment Status](https://developers.upayments.com/reference/checkpaymentstatus), [Webhook](https://developers.upayments.com/reference/webhook.md) |
| The flag is true for captured and refunded payments (full or partial), for `NOT CAPTURED` once the payment link has expired, and for every whitelabel KNET result | [Payment State Reference](https://developers.upayments.com/reference/payment-states.md) |
| `FAILED`, `CANCELED`, `ERROR` and `NOT CAPTURED` without the flag can still change to `CAPTURED` until the link expires | [Payment State Reference](https://developers.upayments.com/reference/payment-states.md), [Payment Lifecycle](https://developers.upayments.com/reference/payment-lifecycle.md) |
| A payment link expires after 30 minutes by default (SUPCheckout does not change it) and a whitelabel KNET link after 7; a KNET result can take up to about 13 minutes to settle | [Payment Lifecycle](https://developers.upayments.com/reference/payment-lifecycle.md) |
| A webhook is never retried, can arrive twice or out of order, and never carries `PENDING`. A late non-final event must not replace a final result, and a background job must look up the orders still waiting | [Webhook](https://developers.upayments.com/reference/webhook.md), [Payment Lifecycle](https://developers.upayments.com/reference/payment-lifecycle.md) |

The documentation does not say what a missing flag means, and the sandbox has been seen to omit it (above).

What SUPCheckout does with it:

- **Source.** Only `StatusVerifier` reads the flag, from the authenticated Get Payment Status response, and only JSON `true` counts. A missing flag, `1` or `"true"` is not final. The webhook body is never read for it.
- **A negative result that is not final** fails the order at once, and the customer sees the same page and message as before. It then stays in the bounded re-checks and the hourly sweep. A cancellation fails the WooCommerce order instead of cancelling it, because a failed order stays payable and stays in the sweep, and a cancelled one does neither (`payment_complete()` accepts both, and WooCommerce's `_order_stock_reduced` flag prevents a second stock reduction on both, so those are not the reason). An order that is already cancelled stays cancelled. A later re-check never moves an order that someone has moved on since.
- **Leaving the sweep.** The sweep parks such an order at its first answer that is still negative at least 45 minutes after the first one (the 30-minute link plus the KNET settling time, rounded up), and does not look it up before then: the four re-checks cover that time. The 45 minutes assume UPayments' default 30-minute link, which SUPCheckout does not change.
- **A final negative result** fails or cancels the order, ends the checks and takes the order out of the sweep, whatever its WooCommerce status. A capture that WooCommerce could not record stays in the sweep.
- **Another final result that SUPCheckout does not apply**, such as `Partially Captured`, leaves the order unpaid. After the four re-checks one note names the result and asks for a review, and the order leaves the sweep.
- **A track that is not the current attempt's any more** (another attempt, another gateway, or an order that is already paid) gets one of three kinds of answer:
  1. A final decline or cancellation: settled, without a note.
  2. A final `Partially Captured`, `VOIDED`, `REFUND` or `Partially Refunded` (`ProviderResult::has_moved_money()` is the one list): money has moved, but not as a capture. One note per track at the first answer, and no more checks. A stored result of this kind is noted when a new attempt replaces it; it takes no place in the queue. There is no note when the order already names the payment (by its payment ID) as one to refund, and without the flag its checks end too.
  3. Everything else, with or without the flag: `NULL`, `Processing`, `PENDING`, `AUTHORIZED`, `APPROVED` or an unknown result. UPayments flags every whitelabel KNET result as final and can still change it to `CAPTURED`, so the flag settles nothing here. The capture-only path checks the track again within its limits, and records or notes a capture. When the checks are used up, an unpaid order gets the note "not completed". A paid order gets only a log line, or that note after an unknown result, unless the checks of the current attempt have already ended with a note about it.
- **A final result is never replaced** by a later answer that is not final, and such an answer starts no new checks, except while the note about money that moved is still missing.
- **A final refund of an order that was never paid** ends the checks, leaves the order status unchanged and adds one note.
- **`CAPTURED` needs no flag.** UPayments documents a captured payment as final. If a response ever said `CAPTURED` with the flag false, refusing it would leave real money on an unpaid order, so it is applied like any other authenticated, bound capture.
- **An earlier attempt's track** (capture-only path) that is negative and not final is retried inside that path's existing caps. A final one is dropped without a note. When a new attempt's callback replaces a cursor, the earlier track, verified or not, moves to that path unless its stored result is of the first or second kind above.
- **An order now paid with another gateway.** The next scheduled re-check, or the check that was running at that moment, moves the UPayments track to the capture-only path. A late capture is noted for a manual refund; the order's status and payment never change. A gateway change after the four re-checks have run is not noticed, so only a webhook reveals a capture then.
- **Limits of the capture-only path.** Its four checks cover about 15 minutes, shorter than the 43 minutes in which a payment can still settle.

Stored evidence: `_supcheckout_provider_terminal_v1` (the track whose stored provider result is final, otherwise absent; a value that is not the current track does not count) and `_supcheckout_provider_negative_since_v1` (Unix time of the current attempt's first negative result that was not final). Both hold no personal data and are removed when a new attempt replaces the cursor.

### Canonical WooCommerce payment completion

Authenticated/bound `CAPTURED` uses:

`$order->payment_complete($verified_payment_id)`

The lifecycle no longer treats direct paid-state `update_status()` as the canonical success path.

This preserves WooCommerce's standard transaction ID, paid lifecycle and `woocommerce_payment_complete` behavior. The existing merchant “Show paid orders as Completed?” setting is applied through WooCommerce's payment-complete status filter for the exact order rather than bypassing Woo payment completion.

The `_upay_verified_capture` flag is written only after paid state and transaction-ID postconditions are verified. Duplicate/replayed callbacks after verified capture make zero additional provider calls and do not re-fire payment completion.

A pre-existing paid order is never downgraded by a later terminal provider response. A refunded order is never resurrected.

## Reconciliation contract

### Two cursor trust levels

The implementation distinguishes:

- an **unverified routing cursor**, stored only after local callback/order preflight so an initial transient provider lookup can be retried;
- a **trusted cursor**, promoted only after an authenticated status response is fully rebound to the fresh Woo order.

Both cursor states are paired with the current provider Charge identity (`UPayments_order_id`). If the same Woo order begins a later UPayments Charge attempt, stale cursor/reconciliation state from the prior attempt cannot pin or contaminate the new attempt.

### Bounded retries

For authenticated unresolved states or retryable status-query failures with a safe current-attempt cursor:

- one deduplicated single-event reconciliation is scheduled;
- delays are `60, 120, 240, 480` seconds;
- maximum four scheduled attempts;
- every attempt repeats authenticated status verification and full order binding;
- no lifecycle reconciliation path creates or retries a Charge;
- a capture, a final failure, cancellation or refund, refund state, verified capture, binding/cursor conflict or exhaustion stops scheduling;
- exhaustion leaves the order unpaid. While the hourly sweep still covers the order, the merchant note says that checking continues until 48 hours after the order was created, only while the order is still pending or failed (WooCommerce can cancel an unpaid order earlier). A decline, whatever the order's age, and an unrecorded capture already have their own notes; otherwise one sanitized note asks for a manual review.

The hourly sweep looks up at most 10 orders per run, each at most once every 6 hours, for 48 hours after the order was created: pending orders first, then failed orders whose callback was never verified, then declines whose payment link has settled. An order whose re-check is still scheduled is left to it and keeps its place. The conditions reach the order query on both WooCommerce order storages (`OrderMetaQuery`): as the `meta_query` argument with HPOS, and through `woocommerce_order_data_store_cpt_get_orders_query` on the legacy post storage, which ignores that argument.

### A server that stops while an order is saved

WooCommerce writes an order without a database transaction. The post storage writes the meta rows first (existing rows, then new ones in the order they were added) and the status after them; HPOS writes the status first and gives no fixed order for existing meta rows. A process can end between any two writes, so:

- The unverified cursor leaves the order only in a save after the one that stored the trusted cursor: with the final result, or with the save that counts the next re-check. Until then an order can carry both, and the trusted one is used.
- The provider order identity of the trusted cursor is added before its track, because a track without it is refused.
- A kept track without its provider order identity is taken as one of the current attempt. The answer must still name that attempt.
- On the capture-only path nothing on the order names the track, so a confirmed capture is put into the queue before it is recorded and taken out with it. A full queue is left as it is.
- The hourly sweep schedules the check of a queue that has none (at most 50 orders of the last 48 hours, whatever their status or payment method). It does so only while UPayments can be asked. The lost check counts as a run of the cycle, stored and read back before the new one is scheduled, so the cycle cap also ends checks that are always cut off, and an order that cannot be saved gets no new check. When a plugin refuses only the save with the paid status, WooCommerce has sent its emails although the payment is not recorded; the capture-only path then takes the track out of the queue on a fresh copy of the order, so the payment is not run again.
- A new Charge attempt (`CheckoutOrchestrator::record_new_attempt()`) is stored in two saves when the order has an earlier one: first the list of earlier provider order identities with the plan of each (`AttemptPlan`), then the new identity, its amount and its plan. The current identity is updated in place, never deleted and inserted, so the order always names an attempt and always knows the earlier ones. The payment page is returned only after the second save; a stop before it leaves a Charge that nobody can pay. A capture completes a plan that a stop left in part.

A stop before the notification is kept equals a notification that never arrived.

### A track that leaves the order without an answer

An order names one current track. A track that is replaced or cleared before UPayments gave a final answer can be a second real payment, so it moves to the capture-only queue first, saved before anything that replaces it. A capture found there is noted once as an additional payment (`record_unapplied_capture()`), or completes an order that is still unpaid.

- `queue_other_notification()` does this for the unverified cursor, wherever it is cleared, reset or replaced (`clear_reconciliation()`, `reset_attempt_cursor_state()`, `remember_unverified_cursor()`), and before an answer is applied. Callers name the track they have just settled; only that one, and the paid track, are dropped. After every capture the stored order is read again, because another process can have kept a notification while WooCommerce recorded the payment. An answer that does not bind clears the cursor only if the stored one still is the track that was asked about.
- A request to UPayments takes up to 15 seconds, and another process can change the order meanwhile. So `OrderLock::acquire()` drops the cached order (`StoredObject::forget_order()`, no query), also when the lock is busy, and the next `wc_get_order()` reads the database. An order object from before the lock stays old: load the order again. The places that go on after a request without asking for the lock drop it themselves: `stored_order()` and `route_recovered_track()`. An order that was deleted meanwhile is left alone: nothing is saved or scheduled.
- **A track that UPayments was asked about is never dropped silently.** `keep_asked_track()` runs at the end of every `process_order_status()`, whatever the result, except right after a recorded capture. The track is then in one of three states: settled (recorded, noted, or no payment by a final decline, a final cancellation or an answer about another payment; also on a refunded order); the cursor of the current attempt with its re-check scheduled; or in the capture-only queue with its check scheduled. The queue takes it when the order has another attempt or another gateway now, and the stale cursors leave the order in the same step. It also takes it when an order that was marked as paid by hand has no re-check any more, and when UPayments confirmed a capture but the re-checks are used up. A final answer that money has moved otherwise is noted instead. A track that is no cursor of the order any more was settled or queued by the process that removed it. The rule only reads the order when there is nothing to move or schedule, and an ordinary capture skips it.
- The rule keeps the limits of both paths. When the four re-checks of the current attempt are used up without a capture, the note about it is written and only the hourly sweep goes on. While the credentials are missing or refused (HTTP 401), nothing is scheduled: the order is held and checked after new credentials. A renewal order is left to `RenewalSettlement`.
- The capture-only queue follows the same rule: a check leaves the queue only when it is settled. An order that changed under the lock, a failed local check, an unknown attempt or an unexpected HTTP status keep the track, and it ends with its note after its runs.
- `reconcile_secondary()` writes back only tracks that are still in the stored queue. A track that another process settled during the request does not return, and its merchant note is not written.
- A Charge that was accepted while the order was paid, cancelled or refunded joins the prior attempts (`remember_extra_attempt()`). The current attempt and the status stay. The customer goes to the order page instead of the new payment page, or, when the order was cancelled, back to the checkout with an error and the cart. On an order that is not paid the plan of that Charge is kept with it (`AttemptPlan`). A later capture of that Charge is noted as an additional payment on a paid order, completes a cancelled one with that plan, and has no effect on a refunded one.
- `queue_current_attempt()` also moves the trusted track of the current attempt when a capture of an earlier attempt takes its place, unless UPayments has given it a final result that is not a capture.
- The queue keeps its bounds (three tracks, four runs per track, eight per cycle). A track that is evicted leaves the generic note. The track whose payment is being recorded is never evicted and does not count, so a full queue holds four tracks until `unqueue_track()` has taken it out. After a stop, or when WooCommerce cannot record the payment, it holds four until the end of the next check of the queue. That check, or a new track before it, trims the queue as usual, and the oldest track it drops can be that payment: only the generic note is left then. Each real payment that WooCommerce cannot record is added this way, so several of them can take the queue past four until the next trim. A payment of the current attempt that was already queued leaves with the next check, which finds it recorded.
- `unqueue_track()` reads the queue again and writes only that field, with `save_meta_data()`. That runs no `woocommerce_before_order_object_save`, so the track also leaves when a plugin refuses the paid status and every later save: the payment is not run, and its emails are not sent, a second time. A track that another process queues between this read and this write is lost: the order lock does not stop a notification from being queued. The same goes for any two processes that change the queue in the same instant.
- Left out on purpose: a refunded order, because no capture is recorded on it; a session lookup or an authenticated answer that does not bind, because it settles exactly that track; and `reconcile_order()` for a trusted track without its provider order identity, which current code never writes.

### Missing or refused credentials

`credentials_missing`, `signing_secret_missing`, `signing_unsignable` and `signature_rejected` (`CredentialRecheck::REASONS`) say nothing about the payment, so such a check is not a check:

- The sweep writes its time first, as always (a crash still rotates the order out), and puts the earlier value back after such an outcome, unless a later sweep has written its own. The run then ends: at most one refused request per run, and no lookup.
- With no API key or no resolvable Secret Key (HMAC), or without the loaded gateway, a run makes no re-check and no lookup and writes no sweep time.
- A queued track of an earlier attempt stays queued without using up a run; the cycle cap still ends it with its note. A lookup gives its run back.
- A real change of the API key, the Secret Key or the mode to a usable set, in the settings option the gateway reads now, schedules one sweep 60 seconds later (Action Scheduler argument `credentials`). It takes orders with an unverified cursor first, pending and failed, however recently they were swept, then on-hold automatic renewal orders with one (`created_via` is `supcheckout_renewal`).
- That sweep takes ten orders. While such orders are left, a run that asks only about them follows five minutes later (argument `credentials_rest`), and so on. `supcheckout_credentials_checked_since` (not autoloaded) holds the time the first run began and the orders asked about whose sweep time another plugin stops from being saved: an order swept after that time, created after it, or in that list is not left. An order is in the list before UPayments is asked, so these runs ask about each order once, whatever the answer and also when it cannot be saved. The hourly run and a new change of the credentials do not use the list. The next run is scheduled before the requests, so a run that is cut off is continued, and cancelled when nothing is left, when UPayments refuses the signature, when the list cannot be saved, or when it holds 100 orders. A new change of the credentials replaces the run that waits; an older run that is still at work then asks nothing more and cancels nothing. An order the local rate gate refused has a re-check of its own. Orders older than 48 hours are not taken.

`UnpaidOrderHold` answers WooCommerce's `woocommerce_cancel_unpaid_order` with false only for a pending UPayments order younger than 48 hours whose current attempt has an unverified cursor, no trusted cursor, and `_supcheckout_notice_unanswered_v1` equal to that attempt. That mark is set when a check ends with one of the reasons above, `network_error` or `unexpected_http_401`, and removed by any other outcome except a rate limit or an HTTP 408, 425, 429 or 5xx answer. Without usable credentials it is written in the same save that keeps the notification. A callback is not authenticated, so the reasons that set the mark are only those that stop new Charges too: an order gets its provider order identity only from an accepted Charge, so nobody can create orders to hold while they last. `_supcheckout_hold_noted_v1` keeps the merchant note to one per order.

`unexpected_http_401` is not in `CredentialRecheck::REASONS`: one track that UPayments always answers with it would end every sweep. Such a check counts as a sweep, and the run after a change of the credentials takes the order whatever its sweep time.

Not held: HTTP 403, a 404 (also the possible answer to a check in the wrong mode; it cannot be told apart from a made-up track) and a long run of 5xx answers. A process killed during the request with a wrong key leaves the notification without the mark.

A binding mismatch clears the unverified cursor and does not schedule blind retries.

A re-check that the local rate gate refused asked UPayments nothing, so it is scheduled again on the same attempt. This happens at most once in a row: a gate that stays full still ends after eight runs. In the capture-only queue such a refusal does not count as a run; the queue still ends at its cycle cap.

### Lost callbacks: finding the track of an accepted Charge

When neither the notification nor the browser return arrives, the order has no track to check. UPayments documents a lookup by session for this ([Get payment status by query](https://developers.upayments.com/reference/checkpaymentstatusbyquery)): `GET get-payment-status?session_id=…`. The lookup **only names a track**. `StatusVerifier::discover_track()` drops the result, amount and payment ID of its answer, and `verify()` with that track, bound as for every callback, is the only thing that can change the order.

1. An accepted Charge stores its session (from the `session_id` of an https `upayments.com` link) or its track (`trackId`, `transactionData.track_id`) with its provider order identity in `ChargeLookup`: at most three Charges per order.
2. After its other re-checks, the hourly sweep asks UPayments about up to 10 orders, one Charge per order. Only an order a request is sent for counts. A Charge is first due 45 minutes after it was accepted. The most recently due orders come first, and orders never asked about come before second tries, so old hopeless Charges never keep new orders waiting. The order status does not matter: WooCommerce may have cancelled the order already.
3. The answer must match the session, the provider order identity and the order reference. Anything else is not used, ends that lookup and leaves one note that asks for a review in the UPayments dashboard.
4. A pending or failed order whose current Charge it is takes the primary route: unverified cursor, then the authenticated check. Every other case takes the capture-only queue, so only a capture is ever applied.
5. A Charge that a callback or an authenticated check already resolved is removed without a request.
6. When lookups are left over, one follow-up action runs five minutes later and does only this part, and so on until none are left. A batch takes at most the 18 re-check slots of its minute in the rate gate and leaves the minutes in between free. A run starts no request after 200 seconds, so it stays under Action Scheduler's 300-second limit even when every request times out; the rest stays due.
7. A separate step without any request (`tidy_lookups()`, 50 orders a run, longest due first) removes what is older than 48 hours and writes the notes that are due. It does not wait for the lookups.

| Answer | Counts as | Next |
|---|---|---|
| `track_id` null, or HTTP 404 | a try | after 6 hours; two tries at most |
| HTTP 5xx, unusable lookup answer | a run | next hourly sweep; six runs at most |
| Network error, HTTP 401 or 429 | a run | next hourly sweep; the batch stops without a follow-up |
| Missing Secret Key, or a refused signature | nothing | next hourly sweep; the batch stops without a follow-up |
| Refused by the local rate gate | nothing | the follow-up; the batch stops |
| The `trackId` of the Charge response is unknown (404) or another payment's | a try | next run asks for the session, if the Charge named one |
| Older than 48 hours | the end | removed without a request |

A customer who returns to the store with a result that is still pending sees the neutral "We are confirming your payment" page, because paying again at once could charge them twice. The order keeps the WooCommerce status `pending` and the cart is not emptied, so they can still pay it later: from My account → Orders → Pay, from the order's payment link, or by placing the same checkout again.

No lookup ends silently, and none changes the status by itself:

- **No callback received.** An unpaid order whose lookup finds no payment gets this note once, in the first sweep at least 45 minutes after its newest Charge (30 minutes for an order without an identifier). A second try later adds nothing. `_supcheckout_no_callback_noted_v1` = `lookup` means the note is still owed, `noted` that it is written, so overlapping runs write it once.
- **The check of the found track is refused** (HTTP 400, 401 or 403), or its answer is a decline that an order in another status ignores: the same note, once.
- **The answer cannot be used** (a capture without a payment ID, a missing or invalid amount) or is about another payment: one note names the payment request and asks for a review.

Limits:

- An order charged before this version, or whose Charge timed out, has no identifier. It keeps the plain missing-callback note.
- At most 120 lookups an hour (12 runs of 10). An abandoned payment page takes two of them, so about 60 abandoned payments an hour are fully covered. Without the follow-ups, or above that rate, the newest orders are still looked up, and the others keep their note and are removed after 48 hours.
- The identifiers are removed by the sweep. While SUPCheckout or WooCommerce is deactivated, or while the order is in the trash (WooCommerce order queries leave trashed orders out), they stay on the order. They go in the first sweep after the plugin is active again or the order is restored, when the order is deleted, or at once with the Erase Personal Data tool, which reaches the customer's orders outside the trash.
- UPayments does not document which track a session returns after several tries. SUPCheckout checks the one it gets. A second lost payment in a session whose first track is already known is not found.
- The lookup by session was never used against UPayments before this version. The Provider Sandbox Certification workflow now sends one such request for an unpaid session. A paid session has not been exercised.

## Concurrency contract

A database-backed per-order lock prevents browser return, webhook and reconciliation workers from concurrently driving the same Woo lifecycle.

Stale-lock takeover uses compare-and-swap semantics against the exact stored lock value; it never blindly deletes a contested option. Release likewise conditionally deletes only the current owner's exact scalar lock record. The regression harness simulates a competing worker replacing a stale record and proves the newer owner's lock is not deleted.

## Status-query transport/rate contract

The verifier:

- accepts only HTTPS UPayments status endpoints under the exact allowed hosts/path;
- rejects query-bearing/foreign endpoints before sending credentials (the session lookup has its own exact allow-list: the same two hosts and path, and only `session_id`);
- disables redirects;
- keeps TLS verification enabled;
- uses a finite 15-second timeout;
- consumes rate-limit capacity only after URL validation.

UPayments documentation reviewed for this gate is contradictory:

- dedicated Get Payment Status page: **30 requests/minute**;
- FAQ: status/refund endpoints **800 requests/minute**.

The plugin deliberately uses the stricter **30 requests/minute** credential/mode-scoped atomic rate gate until UPayments resolves the contradiction. Unsigned callbacks can use at most 24 of the 30 slots, a notification with a valid UPayments signature at most 27, and re-checks and sweeps at most 18. So 3 always stay for re-checks and 12 for callbacks.

## Webhook signature/HMAC

The documentation reviewed on 2026-08-25 had no complete verification contract, so this milestone shipped no signature check. UPayments has published one since (read 2026-12-23), and `Provider\WebhookSignature` checks it as defense in depth. `SECURITY-THREAT-MODEL.md`, "Provider webhook signature/HMAC", owns the details. For the payment lifecycle:

- callback payload fields remain non-authoritative, signed or not, and every financial transition still requires authenticated status lookup and strict binding;
- a missing, wrong or expired signature changes neither the processing nor the HTTP answer;
- a valid signature only lets the status check use three more slots of the rate gate (above);
- while the API key or the Secret Key (HMAC) is missing or refused, a signed notification is kept, held and checked again exactly like an unsigned one ("Missing or refused credentials"), and no such refusal counts as a failed signature of the notification;
- only the POST notification routes are checked: not the browser return, the re-checks or the legacy adapters.

Not observed yet: a signed notification from UPayments on a real store.

## Refund boundary

Automatic WooCommerce gateway refunds remain intentionally **UNSUPPORTED** and are not advertised.

UPayments documents asynchronous full/multiple-partial refunds, status polling, no refund webhook and no current idempotency-key support. Adding `process_refund()` without a durable local refund-intent/idempotency/reconciliation journal would create duplicate-refund risk. Refund automation remains a later dedicated certification tranche.

## Multi-merchant boundary

UPayments can accept a multi-entry `extraMerchantData` allocation array. Current SimplixPay behavior remains exactly one additional merchant allocation whose amount equals the order amount.

Frozen current support claim:

> **Single additional merchant allocation only. Arbitrary multi-split marketplace routing is not certified.**

Expansion requires a separate routing/allocation/refund characterization.

## Implementation shape

The verified runtime uses an incremental strangler instead of a broad `UPayments.php` rewrite:

- `src/Payment/ProviderResult.php`
- `src/Payment/StatusRateGate.php`
- `src/Payment/OrderLock.php`
- `src/Payment/StatusVerifier.php`
- `src/Payment/PaymentLifecycle.php`

`src/Release/Identity.php` conditionally loads/registers the lifecycle only when the WordPress hook API exists, preserving the Phase 0 isolated identity harness.

Protected H12 token/subscription identifiers remain untouched.

## Review findings closed before merge

Automated review raised four valid findings, all corrected before final merge:

1. **P1 — rate-gate test/runtime seam:** removed the incorrect global-string `function_exists('wp_salt')` pre-check while retaining fail-closed salt handling.
2. **P1 — first-query transient failure:** added explicitly unverified, attempt-scoped retry cursor semantics so a first callback 5xx/network/rate-limit failure can reconcile safely.
3. **P1 — stale lock race:** replaced blind stale-lock deletion with exact database compare-and-swap takeover/release semantics.
4. **P2 — amount rounding mismatch:** replaced Woo display-precision rounding with exact canonical decimal comparison and added a focused permanent harness.

All four PR review threads were resolved only after the fixes were present and tested.

## Exact final regression evidence

Exact final reviewed PR #15 head:

`d2b08ebe1e65ad4ea8f4e06b41423e7bd9904fc3`

GitHub Quality Gates run #70 passed the actual PR merge ref and reported:

- Governance: **SUCCESS**
- tracked PHP syntax: **SUCCESS**
- Phase 0 release identity: **35 PASS / 0 FAIL**
- Phase 9I preflight: **123 PASS / 0 FAIL**
- Phase 9I executor: **59 PASS / 0 FAIL**
- Phase 9I operations: **81 PASS / 0 FAIL**
- Provider Payment Lifecycle: **141 PASS / 0 FAIL**
- Provider Exact Amount Binding: **4 PASS / 0 FAIL**
- H12 PHP: **1927 PASS / 0 FAIL**
- Blocks syntax: **SUCCESS**
- H12 Blocks: **144 PASS / 0 FAIL**

## Merge and post-merge verification

PR #15 was squash-merged as:

- merge commit: `9569e39973a9e94926087738eae06c3846361943`;
- tree: `40ec562674361624c2764263ba55cfba84594955`;
- sole parent: `8e5a93ceb4f133663fdf433cc1a10b8b36c13d97`;
- GitHub signature: **VERIFIED**.

Post-merge verification established:

- `main` exactly equals the merge commit above;
- implementation branch `provider-lifecycle/discovery` is deleted;
- push-triggered Quality Gates run #71 on merged `main` completed **SUCCESS** with Governance and the complete H12 Regression Harness job green, including both provider lifecycle harnesses.

## Closed acceptance gate

The acceptance conditions are satisfied:

- deterministic provider-result classification — **YES**;
- strict status schema + order/currency/reference/amount binding — **YES**;
- exact decimal amount equality without display rounding — **YES**;
- CAPTURED uses Woo `payment_complete()` + verified provider payment ID — **YES**;
- standard Woo transaction ID persisted — **YES**;
- duplicate/replayed capture idempotency — **YES**;
- pending/authorized/approved/NULL/unknown remain unpaid — **YES**;
- terminal failure/cancel only affects unverified/unpaid orders — **YES**;
- refunded/verified-paid orders cannot be resurrected — **YES**;
- first-query transient failure can reconcile without treating callback data as payment proof — **YES**;
- reconciliation bounded/deduplicated/no Charge retry — **YES**;
- same-Woo-order later Charge attempt isolated from stale cursor state — **YES**;
- callback routing excludes cookies/`$_REQUEST` and rejects conflicts — **YES**;
- status transport host/TLS/redirect/timeout/rate boundaries — **YES**;
- concurrency stale-lock race characterized and fixed — **YES**;
- automatic refunds remain unsupported — **YES**;
- single-entry multi-merchant restriction documented — **YES**;
- Phase 0, Phase 9I, H12 PHP, H12 Blocks and Governance regressions green — **YES**;
- merge/post-merge `main`/branch cleanup verified — **YES**.

## Non-claims

This closure does not mean the plugin is broadly production-certified. The bounded Security Threat-Model Closure is now independently **DONE / VERIFIED**; architecture quality, full integration/static/browser platforms, WordPress/WooCommerce/PHP/HPOS/Blocks/WPML certification, feature certification, performance/UX/operations and release engineering remain later gates.

The current permitted program gate is **Enterprise Compatibility Certification**.
