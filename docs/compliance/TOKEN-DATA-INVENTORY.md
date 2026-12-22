# Token Data Inventory

| Field | Type | Location | Encryption | Access | Retention | Deletion | Backup |
|---|---|---|---|---|---|---|---|
| `_upay_credit_card_token` | provider card token; for a subscription bought with a new card, stored only when exactly one new card is certain | order meta | not encrypted by plugin | authenticated admin/order | until order/token lifecycle | not automatic; privacy eraser, unless an active or paused subscription needs it | included in DB backup |
| `_upay_customer_unique_token` | provider customer token | order meta | not encrypted by plugin | authenticated admin/order | until order/token lifecycle | not automatic | included in DB backup |
| `_supcheckout_charge_lookup_v1` | provider payment session ID or track ID (not a token) | order meta | not encrypted by plugin | authenticated admin/order | at most 48 hours, while the hourly sweep runs; longer while the plugin is deactivated or the order is in the trash, until the next sweep | automatic; privacy eraser (not for trashed orders) | included in DB backup |
| `_supcheckout_card_baseline_v1` | keyed digests (HMAC-SHA256) of the customer's saved cards before a new-card subscription payment, with the payment reference, customer user ID and token scope; no token, card number or brand | order meta | digests only | authenticated admin/order | until the renewal card is settled, at most about a day after the capture, or the order is found cancelled or refunded; on an order that is never paid, as long as the order | automatic when settled; privacy eraser | included in DB backup |
| `_supcheckout_attempt_plans_v1` | plan, interval and keyed digest of the chosen saved card of each payment attempt; no token | order meta | digest only | authenticated admin/order | until a payment of the order is captured; on an order that is never paid, as long as the order | automatic at capture; privacy eraser | included in DB backup |
| `_supcheckout_token_charge_v1_{user ID}` | time of each payment request that carried this user's customer token (one row per request); no token | order meta | not encrypted by plugin | authenticated admin/order | with the order; a request UPayments certainly refused is taken back at once | privacy eraser, on every order that holds this user's times; the last 7 days stay, because an open card check can still need them, and are reported as kept; otherwise with the order | included in DB backup |
| `_supcheckout_captured_attempt_v1`, `_supcheckout_renewal_card_state_v1` | payment reference and time of the capture; `recorded` or `needs_reauth` | order meta | not encrypted by plugin | authenticated admin/order | with the order | with the order | included in DB backup |
| `provider_order_id`, `track_id`, `payment_id` in `{prefix}upayments_billing_attempts` / `{prefix}supcheckout_billing_attempts` | UPayments order ID, track ID and payment ID of an automatic renewal charge (not tokens). No row has them while automatic renewal charges are switched off, except a payment ID from an older version | billing table | not encrypted by plugin | database access; the track ID is also in the private order note of a held cycle | with the billing table | not automatic: kept as payment references, also by the privacy eraser; a claim that never sent a request is deleted with its order ID | included in DB backup |
| `upayments_token_identity_secret_v2` | identity HMAC secret | non-autoload option | HMAC-verified, not token ciphertext | plugin crypto | persistent | manual/migration | included in option backup |

**Provider rule (docs):** tokens are never stored locally (subscription guide).
**SUPCheckout fact:** protected metadata retained for renewals.

```text
token persistence: PROVIDER CLARIFICATION REQUIRED
```

Do not delete/migrate without approved migration design.
