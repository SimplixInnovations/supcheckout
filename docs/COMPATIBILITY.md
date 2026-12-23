# SUPCheckout for UPayments — Compatibility & Certification Matrix

This document is the public compatibility source of truth. A capability is **Verified** only when exact reproducible evidence exists. Green CI is never interpreted beyond the boundary it actually exercises.

**Current posture:** pre-release; repository-owned runtime/payment hardening is advanced; publication is not authorized.

## Current runtime certification anchor

Latest repository-executable E3 runtime checkpoint in draft PR #108:

`540b733c29656758f2392817649fc3d4a4db585d`

Exact checkpoint evidence:

- Quality/H12 — **SUCCESS**;
- Compatibility Certification — full 20-cell runtime matrix + **Compatibility Gate SUCCESS**;
- Ecosystem Certification — **SUCCESS** across five free themes with real child-theme overrides, four free cache/optimizer coexistence plugins and current-runtime legacy+HPOS lanes;
- delayed/combined/repeated Classic script harness — **26 PASS / 0 FAIL**;
- analytics-return replay characterization — **27 PASS / 0 FAIL**;
- Release Gate — **SUCCESS**;
- Provider Sandbox — **SUCCESS**;
- WordPress.org packaged Plugin Check — **SUCCESS**;
- deterministic candidate package — **55 files**, SHA-256 `01dbf672f9e18898a642a216b16fbf79dcc08511a617af9a8553d7341d87478c`, byte-identical across canonical/Linux/Windows release evidence.

The GitHub default CodeQL JavaScript/TypeScript job did not reach a terminal verdict for this historical checkpoint. This matrix therefore does not claim CodeQL success for `540b733c29656758f2392817649fc3d4a4db585d`. Exact descendant merge/release qualification still requires CodeQL/security green.

Owner technical acceptance is **ACCEPTED for Release Candidate 1** (`OWNER_TECHNICAL_ACCEPTANCE=RELEASE_CANDIDATE_1`) at `8f2b8af5ec1ed8bc8bc5b69417455b1c680c0243` and package SHA-256 `8ef8869421807d0370089c03a3766964274da44213cec3a2a9729119f30bc156`. Historical Approach 3 (`OWNER_TECHNICAL_ACCEPTANCE=APPROACH_3`, `146d65a1c182630c1acc651cacafe30cff5f6b79` / `0f9c4b6004b31c80b837bd1adca8cf0226abc67fc2c87d6bc3da937b1552d1dd`) and Approach 2 are superseded. Publication remains unauthorized. Provider contracts remain uncertified.

## Platform matrix

Every certified row uses a real WordPress/WooCommerce installation and exercises both legacy order storage and HPOS authoritative storage.

| WordPress | WooCommerce | PHP | Legacy storage | HPOS |
|---|---|---:|---|---|
| 7.2 | 11.4.1 | 8.5 | **Verified** | **Verified** |
| 7.2 | 11.4.1 | 8.4 | **Verified** | **Verified** |
| 7.2 | 11.4.1 | 8.3 | **Verified** | **Verified** |
| 7.2 | 11.4.1 | 8.2 | **Verified** | **Verified** |
| 7.1.5 | 11.4.1 | 8.3 | **Verified** | **Verified** |
| 7.0.9 | 11.3.2 | 8.3 | **Verified** | **Verified** |
| 7.0.9 | 11.2.3 | 8.3 | **Verified** | **Verified** |
| 7.0.9 | 10.8.2 | 8.3 | **Verified** | **Verified** |
| 6.9.12 | 10.8.2 | 8.3 | **Verified** | **Verified** |
| 6.9.12 | 10.8.2 | 7.4 | **Verified** | **Verified** |

The matrix verifies the WooCommerce floor (10.8) plus the three newest WooCommerce minor lines, each at its latest patch, and the WordPress floor (6.9) plus the three newest WordPress minor lines, each at its latest patch (6.9.12, 7.0.9, 7.1.5 and 7.2; WordPress names a line's first release without a patch digit). WooCommerce 11.1 and later require WordPress 7.0+, so WordPress 6.9 with any of them is intentionally excluded as upstream-invalid. WooCommerce 11.4 requires WordPress 7.1+, so WordPress 7.0 with WooCommerce 11.4 is excluded too. WooCommerce 11.4.1 is tested up to WordPress 7.2. WooCommerce 11.0 and 11.1 are not verified rows; they sit between the verified 10.8 and 11.2 lines. WordPress 7.1 and 7.2 with WooCommerce 10.8 are not verified rows either: WooCommerce 10.8.2 itself is tested only up to WordPress 7.0 upstream. PHP 7.4 is the supported compatibility floor, not a recommendation for new deployments.

Public metadata derived from this matrix:

- WordPress `Requires at least`: **6.9**;
- WordPress `Tested up to` (declared in `readme.txt` only, as Plugin Check requires): **7.2**;
- WooCommerce `WC requires at least`: **10.8**;
- WooCommerce `WC tested up to`: **11.4**;
- PHP minimum: **7.4**;
- `cart_checkout_blocks`: **declared compatible**;
- `custom_order_tables`: **declared compatible**.

## Identity compatibility

| Surface | Current contract |
|---|---|
| Product | **SUPCheckout for UPayments** |
| Short name | **SUPCheckout** |
| Repository / package slug | `supcheckout` |
| Text domain | `supcheckout` |
| PHP namespace | `Simplixi\SUPCheckout` |
| Physical main file | `supcheckout.php` (renamed from `UPayments.php` in Sub-project 0a) |
| Canonical package basename | `supcheckout/supcheckout.php` |
| Gateway/payment ID | `upayments` preserved on existing stores; `supcheckout` on fresh installs |
| Settings option | `woocommerce_upayments_settings` preserved on existing stores; `woocommerce_supcheckout_settings` on fresh installs |
| Blocks / Store API ID | `upayments` preserved on existing stores; `supcheckout` on fresh installs |
| Callback | `wc_upayments` served on every store; fresh installs build their callback URLs on `supcheckout` |
| Historical payment/meta/token/subscription identities | preserved on existing stores; fresh installs write the `supcheckout` names |

The main file is `supcheckout.php` since Sub-project 0a (owner decision 2026-10-16, pre-release). Until the WordPress.org readiness tranche (2026-12) a header-less transitional `supcheckout/UPayments.php` shim (Sub-project 0a Task 2b) and `src/Bootstrap/BasenameMigration.php` moved pre-rename installs' active entry to `supcheckout/supcheckout.php`, and the Release Artifact `in-place-main-file-update` cells exercised that move on real WordPress. The shim, the basename migration and those cells are removed (S2, owner ruling): the only pre-rename install, the owner's staging, moved in October 2026, and WordPress.org forbids a plugin from editing the active-plugins list. The package now ships no file named `UPayments.php`, and the release verifier refuses one. A store still active as `supcheckout/UPayments.php` that installs this package ends **deactivated** with its data unchanged; one activation of `supcheckout/supcheckout.php` recovers it. Updates are keyed to `supcheckout/supcheckout.php`.

SUPCheckout no longer declares the following global functions (Sub-project 0a Task 4):
- `woocommerceUpaymentsInit()` and `upaymentsMissingWcNotice()`;
- the nine product-data wrappers `addCustomProductType()`, `mapCustomProductClass()`, `customProductTypes()`, `addCustomDataTab()`, `addCustomDataPanel()`, `saveCustomFieldData()`, `displayCustomFieldOnFrontend()`, `displayCustomDataInCart()` and `saveCustomDataToOrderItems()`.

Third-party `remove_action()` / `remove_filter()` calls that name these functions no longer match. The hooks, priorities and argument counts are unchanged, and the product-data callbacks are static methods of the same names on `Simplixi\SUPCheckout\Subscription\ProductTypeHooks`.

The gateway object no longer has the unused public methods `encrypt()`, `decrypt()` and `getApiKey()` (Sub-project 0a Task 7). The public compatibility wrapper `getAPIUrlForRetreiveCards()` is unchanged.

SUPCheckout no longer defines the constants `UP_PLUGIN_URL`, `UP_PLUGIN_PATH` and `UPAYMENTS_PLUGIN_FILE` (Sub-project 0b Task 2); the official UPayments plugin defines the same names. Its own are `SUPCHECKOUT_PLUGIN_URL`, `SUPCHECKOUT_PLUGIN_PATH` and `SUPCHECKOUT_PLUGIN_FILE`. Theme overrides of `templates/new-design-form.php` or `templates/old-design-form.php` that print `UP_PLUGIN_URL` must switch to `SUPCHECKOUT_PLUGIN_URL`. The gateway, settings, Blocks and callback identities in the table above are unchanged on an existing store until it runs the takeover's cutover.

### Fresh installs (WordPress.org readiness B3)

A store with no legacy footprint starts in the SUPCheckout namespace. The first boot (`src/Takeover/FreshInstall.php`) classifies the site once and records it in the takeover state: `finalized` with `fresh_install: true` and no cutover, so the gateway, Blocks / Store API method, settings, callback route, options, cron hooks, billing table, meta and the subscription product type (`supcheckout_subscription`) use their `supcheckout` names from the start, and there is nothing to roll back or finalize. A fresh store recognises only `supcheckout_subscription` as a subscription product type: a `custom_type` product another plugin adds later is left to that plugin. The `wc_upayments` callback route is still served. Any legacy footprint (the official UPayments plugin's files or data, SUPCheckout's own legacy names, a `custom_type` subscription product, a saved `upayments` card or an `upayments` order) records the `idle` state and keeps every legacy identity; a classification check that cannot answer records nothing, keeps the legacy names and is retried after 15 minutes. Activation never changes existing data either way.

The clean-store cells of Ecosystem Certification, R6 Final Evidence and the R6 large-store benchmark activate SUPCheckout on a clean store and so run the fresh-install path, pinned with `SUPCHECKOUT_CERT_STORE=fresh`; Ecosystem Certification also runs `tests/integration/FreshInstallRuntimeTest.php` there. Every Compatibility cell seeds legacy gateway settings before activation and runs the same test for the legacy result; Release Artifact and the Takeover Migration Matrix seed legacy state before SUPCheckout activates.

### Takeover boundary (Sub-project 0b)

`wp supcheckout takeover` moves a store to the `supcheckout` identities. The Takeover Migration Matrix (`.github/workflows/takeover-migration-matrix.yml`, green on `main` at `86c65ba73bd8cc7adba18dea47b46b7dcd8ac41b`) proves this boundary on real WordPress:

- official UPayments plugin refs `V2.0.5`, `upayments-V2.2.1`, `3.0.0`, `3.1.1` and `3.2.6` (from `github.com/upaymentskwt/woocommerce`; `3.2.6` added for WordPress.org readiness and certified only once the matrix is green on it), each with HPOS (compatibility sync off) and with legacy storage: preflight, interrupted and resumed copy, cutover, legacy-route webhook, subscription claim, rollback, run again and forced finalize;
- an in-place update from the last pre-0b SUPCheckout package, including H12 saved-card provenance;
- 10,000 orders (3.1.1, legacy storage) with no batch over 50 orders.

SUPCheckout never deactivates or activates the official UPayments plugin (WordPress.org readiness B1). While it is active, a switch copies and verifies, then stops before the cutover (`official_active`: WP-CLI exit 2; REST: the operation ends `blocked` with a hint that names the official plugin exactly ("UPayments" by UPayments Company, not "SUPCheckout for UPayments") and the step to run again, worded for a user without `activate_plugins` as a request to an administrator, and `plugins_url`, the Plugins screen searched for "UPayments Plugin", a phrase every official release's description carries and SUPCheckout's header never does). After the administrator deactivates it, running the switch again continues from `verified`. A rollback or abort leaves it inactive and reports `official_inactive` with the Plugins screen link: SUPCheckout keeps taking payments under the UPayments gateway settings, and activating UPayments there is optional and pauses SUPCheckout. The former `--deactivate-official` / `--reactivate-official` flags and `deactivate_official` / `reactivate_official` REST parameters are accepted and ignored; exit code 9 is retired. The matrix does the administrator's deactivation and activation with `wp plugin deactivate|activate` as their own steps.

Finalize never deletes the official UPayments plugin's own data (WordPress.org readiness S1): its options, transients, cron events, tables, customer-token user meta and "Checkout (Block)" page stay. Preflight and Finalize list them by name (Finalize: `reported.official_data`) so the merchant can remove them with that plugin's own tools or leave them; SUPCheckout never deletes another plugin's data. On multisite both also read the official update checker's network options from `sitemeta`, report-only (R3). Finalize still removes SUPCheckout's own legacy copies where they verify equal, including the `Keys`-mapped legacy names the official plugin also uses (for example `upay_process_subscriptions` cron events); S1 does not cover those.

The matrix sends no provider traffic. Other official plugin versions are not exercised. WCML and FunnelKit gateway settings are **report-only**: the matrix seeds WCML's option shapes and asserts that Preflight reports them and that they stay byte-for-byte unchanged. Real WPML/WCML is never installed in CI and stays **External/manual**. Owner-run evidence on one store: the owner's takeover rehearsal passed on 2026-10-18 on the My Organic World staging copy, which runs real WPML/WCML (`docs/project/evidence/TAKEOVER-REHEARSAL-2026-10-18.md`), and the 2026-10-24 owner staging verification passed English and Arabic checkout in KWD, AED and OMR (`docs/project/evidence/OWNER-STAGING-VERIFICATION-HARDENED-2026-10-24.md`). That is owner-run evidence on one store, not CI certification, so WPML/WCML/multilingual/multicurrency stays External/manual in the capability matrix.

### Onboarding API boundary (Sub-project 0c)

Sub-project 0c adds an admin-only REST API, `supcheckout/v1`, that runs the takeover and the new-merchant checks in the background. It has no screens; the wizard comes in Sub-project 2. WP-CLI (`wp supcheckout takeover`) keeps every command.

- **Routes.** 12 on the full boot: `GET /onboarding/status`, `GET`/`POST /onboarding/preflight`, `POST /onboarding/switch`, `/rollback`, `/abort`, `/finalize` and `/stale-claims/release`, `GET`/`POST /onboarding/self-test` and `GET`/`POST /setup/checks`. While the official UPayments plugin is active (SUPCheckout paused), only the first 8 are registered; the self-test and setup checks need the full runtime.
- **Who may call them.** Every route needs `manage_woocommerce`: a logged-out caller gets 401 and a logged-in user without it gets 403. Every write also needs the `wp_rest` nonce in `X-WP-Nonce`, verified explicitly, so an Application Password alone is refused with 403 `supcheckout_nonce_invalid`. Automation uses WP-CLI. A real finalize (a dry run excepted) also needs `activate_plugins`: a WooCommerce Shop Manager gets 403 `supcheckout_capability_plugins`, with no operation started and no rate slot spent, and keeps every other route.
- **Input.** Writes take JSON-schema arguments only. An unknown parameter, such as a misspelled consent flag, is refused with 400 `supcheckout_unknown_parameter`. `confirm` must be `true` (finalize: the word `FINALIZE`, unless `dry_run` is `true`). The consent flag `force_after_review` is a boolean that defaults to `false`; the string `"false"` is `false`. The retired `deactivate_official` and `reactivate_official` flags are accepted from an older client and ignored.
- **One operation at a time.** Writes are rate limited per site (10 s per write route; 65 s for the shared provider-probe bucket of preflight, self-test and setup checks) with 429 `supcheckout_rate_limited` and `Retry-After`. A start whose plan passes while another operation runs gets 409 `supcheckout_operation_in_progress`. A start that the takeover state does not allow gets the plan's 409 `supcheckout_state`: for example, an abort while a switch is running.
- **Responses.** At most 32768 bytes of JSON, lists over 20 entries truncated with a marker. They hold no API key, token, card data or customer personal data; engine results appear only inside the bounded operation report and hold names, codes, counts and numeric order/user IDs. Our responses send `Cache-Control: no-store, private`. For a logged-in user, WordPress core's no-cache headers replace that value; they still contain `no-store` and `private`. A logged-out `?_envelope` request gets no `Cache-Control` header, and its body is only the generic 401.
- **Background execution.** Preflight, switch, rollback, abort, finalize, self-test and setup checks run through Action Scheduler (bundled with WooCommerce). Only `stale-claims/release` runs inline, at most 500 rows. Action Scheduler needs WP-Cron, a system cron or admin page loads. Without them the operation waits with nothing half-done, and after 60 s past due `GET /onboarding/status` reports `runner.stalled: true` with a hint. The rollback's 120 s settle wait is a scheduled resume, not a sleeping request. If the Action Scheduler admin "Run" row action runs an onboarding action directly, that action is marked failed; the next status poll queues it again.
- **Self-test.** It makes one read-only payment-method availability request to UPayments, in test and live mode alike. A provider rate-gate cooldown is a warning, and a provider outage is `provider_unavailable`. It never creates a Charge or changes a payment.
- **Cache purge.** After a switch, rollback, abort or finalize changes the store, SUPCheckout purges the cache layers it can call through their documented public APIs, plus the object cache. A failing purge never fails the step. Evidence per layer:
  - **runtime-verified** in Ecosystem Certification (E3 cells, pinned versions): LiteSpeed Cache 7.9.1, W3 Total Cache 2.10.6, Breeze 2.5.13 and SiteGround Speed Optimizer 7.8.2. The Breeze and SiteGround APIs were source-verified at Breeze 2.6.2 and SiteGround Speed Optimizer 7.8.4;
  - **unit-verified only**: WP Rocket and WP Super Cache;
  - **manual**: the Cloudflare plugin has no public purge API, so the purge and the setup checks report it `manual` and the owner purges it by hand.
- **WCML.** Per-currency gateway settings in WooCommerce Multilingual are **report-only**: the self-test's `multilingual` check reports them, and nothing changes them. Real WPML/WCML stays **External/manual**.
- **Currency decimals.** Checkout refuses, before any UPayments call, an order total with more decimals than its currency's ISO 4217 minor units allow (3 for KWD, BHD and OMR; 2 for the other supported currencies), and never rounds it. The setup checks' `currency_decimals` check warns when the store or a WCML currency is set to more decimals than that.
- **Multisite.** A network-activated official plugin blocks the switch (`official_network_active`). Nothing is ever activated or deactivated network-wide. Deactivating SUPCheckout cancels its own schedules (the hourly reconciliation sweep, the new-name subscription tick and stale onboarding actions) for the current site only; a network deactivation does not visit the other sites, which keep theirs.

The real-WordPress REST and driver certification runs in every Compatibility cell, and the purge step runs in the Ecosystem Certification E3 cells. Evidence: `docs/project/evidence/SUBPROJECT-0C-ONBOARDING-BACKEND-2026-10-19.md`.

### Admin UI boundary (Sub-project 1)

Sub-project 1 adds the design-token system and the React component library that the SUPCheckout admin screens will be built from (Sub-project 2). It adds no admin screen, menu or REST call. `AdminAssets` registers and enqueues the committed build only on the SUPCheckout screens registered with it; in Sub-project 1 only the test-only gallery registers any, so no shipped wp-admin page loads the build yet. The admin UI is brand-neutral until Sub-project 5. Evidence: `docs/project/evidence/SUBPROJECT-1-DESIGN-SYSTEM-2026-10-21.md`.

- **Verified** (Admin UI Certification, `.github/workflows/admin-ui-certification.yml`, on a test-only component gallery in real wp-admin):
  - Chromium, as pinned by Playwright 1.66.1, on WP 6.9.12 / WC 10.8.2 and WP 7.2 / WC 11.4.1: axe WCAG 2.2 A/AA with zero violations and no disabled rule, keyboard operation, focus visibility and focus never obscured, 24 px targets, scoping to SUPCheckout screens, WordPress admin CSS not bleeding into the controls, the RTL stylesheet swap and translations, including the lazy chunk;
  - the React 18.3.1 runtime that WordPress 6.9 and 7.2 bundle (`wp-element`); React, `react-dom` and the JSX runtime are never bundled;
  - LTR and Arabic RTL, in light and dark (four modes);
  - the nine core admin colour schemes (`fresh`, `light`, `modern`, `blue`, `coffee`, `ectoplasm`, `midnight`, `ocean`, `sunrise`). The `--wp-admin-theme-color` of each is recorded at WP 7.2 (unchanged from 7.1.5); WP 6.9.12 differs for seven schemes (`light`, `blue`, `coffee`, `ectoplasm`, `midnight`, `ocean`, `sunrise`) and those deltas are recorded and asserted;
  - exact visual regression (`threshold 0`, `maxDiffPixels 0`) of every gallery specimen in the four modes on WP 7.2 / WC 11.4.1, on a pinned `ubuntu-24.04` runner;
  - WCAG 2.2 AA contrast of every token pair in light and dark across the nine schemes, the committed-build drift gate on Linux and Windows, and the build contract (externals, no source maps, licenses, gzip budgets).
- **Unit-only:** React 19 (`npm run test:unit:react19`, Jest with React 19.3.0). No WordPress release in the matrix ships React 19 yet.
- **Browser floor:** only Chromium is certified. The command palette viewport uses the CSS `:has()` selector, so it needs at least Firefox 121 or Safari 15.4; older browsers are not supported for the admin app.
- **Emulated only:** `forced-colors: active` and `prefers-reduced-motion` are Playwright media emulation. Forced-colors emulation only toggles the media query; it does not apply a real Windows High Contrast theme.
- **Working tree, not the ZIP:** the browser and visual lanes run against the git working tree, not the packaged ZIP. Until Sub-project 2 wires the admin screens, the canonical ZIP ships nothing under `assets/admin/` (S6), and the Release Artifact harness asserts that; the drift gate proves the committed build equals a clean rebuild.
- **Limits of the gallery copy:** the gallery shows English copy in RTL. Real Arabic text rendering is baselined only through the `foundations-arabic` specimen (Noto Sans Arabic, a test-only font) and the Arabic fixture translations.
- **External / manual:**
  - Safari, Firefox and mobile devices (only Chromium is automated);
  - screen-reader passes with NVDA and VoiceOver over the dialog, the money confirmation, toasts (including whether a limited toast that becomes visible again is re-announced), tabs and the command palette;
  - real Windows High Contrast;
  - a real Arabic copy review by a native speaker.

Historical package-root movement remains certified for both pre-stable `simplixpay-upayments` and `sucheckout-upayments` roots moving to canonical `supcheckout`, including protected data continuity and rollback.

## Capability matrix

| Area | Status | Evidence boundary |
|---|---|---|
| Classic checkout registration/runtime | **Verified** | Real WooCommerce gateway registry, protected ID `upayments`. |
| Cart / Checkout Blocks registration & availability | **Verified** | Real Blocks registry plus enabled/disabled/default/malformed-settings behavior and reactive economics state. |
| HPOS | **Verified / declared compatible** | Real legacy + HPOS WooCommerce CRUD with protected payment metadata. |
| Provider Charge initialization | **Verified — bounded sandbox + one production account** | Public test Charge initialization; plus one production merchant account (non-white-label) accepting the plugin's Charge initialization on 2026-10-13. Not production completion. |
| Provider authentication | **Bearer API key + HMAC request signing — unit/harness verified; production acceptance not yet exercised** | Every UPayments request (Charge, payment-button status, payment status, customer cards, customer token, auto-deduct) carries the Bearer API key plus `X-Timestamp` and `X-Signature` = Base64(HMAC-SHA256(timestamp + METHOD + path after `/api/v1/` + exact body, Secret Key)), per [UPayments HMAC Authentication](https://developers.upayments.com/reference/hmac-authentication); GET signs an empty body, and the signed body is the exact body sent. The Secret Key (HMAC) is a write-only gateway setting. Test mode with a documented public sandbox API key and no saved secret signs with the documented public sandbox secret. With no secret otherwise, SUPCheckout sends nothing: in live mode the method is not offered at checkout, the admin sees a notice, and Preflight and the setup checks report it as blocking. A `401` signature refusal (the documented `INVALID_SIGNATURE`, or the `Invalid signature` the sandbox actually returns, as the whole error value) is never retried, never marks an order paid or failed, and shows an admin notice to check the Secret Key and the server clock (UPayments accepts a signature for 60 seconds; the setup checks warn above 30 seconds of clock skew). Sandbox evidence 2026-12-21 (public sandbox credentials, signed Charge initialization): an invalid signature → HTTP 401 `{"error":"Invalid signature"}`; a valid signature → 201. |
| Provider notification signature | **Unit/harness and real-WooCommerce verified; not observed with UPayments** | Defense in depth, never payment truth. A payment notification (POST, both callback routes) is checked against `X-Signature` = Base64(HMAC-SHA256(`X-Timestamp` + `POST` + notification URL + raw body, Secret Key)) within 60 seconds, per [UPayments Validating Incoming Webhook Signatures](https://developers.upayments.com/reference/validating-incoming-webhook-signatures). A missing, wrong or expired signature changes nothing in how the notification is processed or answered. A valid one may use status-check slots that unsigned callbacks cannot. The setup checks show the last valid one. They warn when signatures could not be confirmed although UPayments accepted SUPCheckout's own signed status check for the same notifications, and never ask for another Secret Key then; an unknown signature format is only information. The configured store address must be the one UPayments calls; bodies over 64 KB are not checked, and a `multipart/form-data` body never matches. |
| Payment-status financial truth | **Verified lifecycle contract** | Authenticated provider-status binding plus exact order/transaction/economic checks. |
| Saved-card/token identity | **Verified — bounded runtime** | Ownership/provenance/scope checks and fail-closed malformed/foreign identity behavior. |
| Subscription checkout eligibility/pre-dispatch | **Verified — bounded runtime** | Guest/mixed-order/plan/interval/token-preflight safeguards. R3 recurring mutation hardening remains open. |
| Renewal card of a subscription bought with a new card | **Unit/harness verified; not exercised with UPayments** | UPayments does not say which saved card a payment used. SUPCheckout compares the customer's cards before the Charge and after the verified capture and stores the UPayments card token only when exactly one card is new, every earlier card is still listed, and no other Charge with the same person's customer token was sent from this version in the 24 hours before the payment or since, on this or another order and whoever that order belongs to. Otherwise the subscription is paused as "Card needed": the merchant collects the next renewal manually or sends a payment link, or the customer buys it again with a saved card. Limits: Charges sent before this version have no stored time; a payment page paid more than 24 hours after its Charge and cards added outside this store are not seen; when UPayments lists a new card, whether it keeps card tokens unchanged, and what it returns when the same card is saved again, is not documented. A card saved again, or an earlier card that disappeared, counts as "Card needed". Subscriptions captured before this version are unchanged. |
| Multi-merchant | **Verified — one additional merchant only** | One additional allocation; arbitrary multi-split unsupported. |
| Activation/deactivation/reactivation | **Verified** | Protected settings/payment/token state preserved. |
| Uninstall | **Verified non-destructive** | Merchant/payment/token state retained by default. |
| Personal data export and erase (WordPress privacy tools) | **Verified — bounded** | `wp_privacy_personal_data_exporters` / `_erasers` entries `supcheckout`, paginated, on real WooCommerce storage in every Compatibility cell. Exports the UPayments customer and card tokens SUPCheckout stores (masked to their last four characters) from the user profile and the customer's UPayments orders. Erases them, except a token an active or paused subscription still needs to renew (kept, with a message; a "Card needed" subscription needs none) and the provider payment references of an order (kept, with a message: they are the order's payment record). The payment session kept for at most 48 hours to find a lost callback, and the card digests of an unsettled payment, are erased too. Orders in the trash are not reached, as with WooCommerce's own eraser. WooCommerce's own order data is left to WooCommerce's exporter and eraser. |
| Deterministic canonical ZIP | **Permanent exact-head gate** | HEAD-bound bytes, checksum/manifest, reproducibility and tamper rejection. |
| Historical package-root migration | **Permanent exact-head gate** | Both pre-stable roots → `supcheckout`, continuity + rollback. |
| Takeover from the official plugin / pre-0b SUPCheckout | **Verified — bounded** | Official `V2.0.5`, `upayments-V2.2.1`, `3.0.0`, `3.1.1` × HPOS/legacy, pre-0b lane and 10,000 orders on real WordPress, without provider traffic. WCML/FunnelKit settings are report-only; real WPML/WCML is external/manual. |
| Onboarding admin REST API (`supcheckout/v1`) | **Verified — bounded** | Admin-only routes with explicit `wp_rest` nonce on writes, and the Action Scheduler driver, on real WordPress in every Compatibility cell, without provider traffic. Cache purge runtime-verified for LiteSpeed Cache, W3 Total Cache, Breeze and SiteGround Speed Optimizer; WP Rocket and WP Super Cache unit-verified; Cloudflare manual. |
| Admin UI design system (Sub-project 1) | **Verified — bounded** | Chromium (Playwright 1.66.1) on WP 6.9.12 / WC 10.8.2 and WP 7.2 / WC 11.4.1, React 18.3.1 runtime, LTR + Arabic RTL, light + dark, nine core admin schemes, on a test-only gallery. React 19 unit-only. Safari, Firefox, mobile, screen readers, real Windows High Contrast and real Arabic copy are external/manual. See "Admin UI boundary (Sub-project 1)". |
| Official WordPress Plugin Check | **Permanent packaged-artifact gate** | Runs against unpacked deterministic package with `strict: true`. |
| Browser/callback payment updates | **Non-authoritative alone** | Cannot establish paid state without trusted provider verification. |
| Payment whose notification and return both got lost | **Unit/harness verified; paid session not exercised** | The hourly sweep looks the Charge's session up at UPayments and hands the track to the authenticated check. The sandbox workflow covers one unpaid session. Not covered: orders charged before this version, a Charge that timed out, and part of the payments when more than about 60 an hour are abandoned (an abandoned payment page takes two of at most 120 lookups an hour). |
| Free-theme WooCommerce runtime interoperability | **Verified — bounded** | Twenty Twenty-Five 1.5, Storefront 4.6.2, Astra 4.13.11, Blocksy 2.1.56 and Kadence 1.5.2, including real child-theme WooCommerce template override precedence, server-side checkout validation and finalized economics. |
| Free cache/optimizer coexistence | **Verified — bounded** | LiteSpeed Cache 7.9.1, W3 Total Cache 2.10.6, Breeze 2.5.13 and SiteGround Speed Optimizer 7.8.2 activated on the CI runtime. This proves coexistence contracts, not every vendor optimization mode or server cache. |
| Delayed/combined/repeated Classic JS lifecycle | **Verified — bounded** | First-interaction delay, duplicate/combined evaluation handler ownership and repeated Woo checkout fragment lifecycle are permanent harness contracts. |
| Analytics return/replay | **Verified — characterization** | Replayed verified browser callbacks do not mutate payment state and repeat the same order-received navigation; SUPCheckout emits no tested GA/Meta/GTM purchase API itself. Downstream tracker deduplication is not owned by SUPCheckout. |
| Reduced stock on a non-final cancellation | **Limitation below WooCommerce 11.0** | A UPayments cancellation that is not final marks the order failed. WooCommerce before 11.0 restores reduced stock on `cancelled` but not on `failed`, so an on-hold order whose stock was already reduced keeps it reduced until the order is cancelled. |
| Automatic WooCommerce refunds | **Unsupported** | Withheld pending a durable idempotency/reconciliation design. |
| Exact amounts in three-decimal currencies (KWD, BHD, OMR) | **Not documented by UPayments in full — fail closed** | UPayments documents up to three decimals for KWD and does not state the precision for BHD and OMR, or for live card and wallet captures. SUPCheckout sends the exact order total and marks an order paid only when the authenticated status names exactly that amount and currency. Any other amount leaves the order unpaid for the merchant to check. |
| Saved-card payment that is not final (3-D Secure step, pending) | **Not documented by UPayments — fail closed** | UPayments shows only a successful example for a payment with a saved card. SUPCheckout never takes that first answer as payment: the order is paid only after the authenticated status says captured, and an unclear answer is checked again. Who carries a chargeback for such a payment is between the merchant and UPayments. |
| Fixed multi-merchant commission on an order not in KWD | **Not documented by UPayments — merchant to confirm** | Every UPayments example of a fixed commission is a KWD order. SUPCheckout sends the configured number unchanged and cannot tell in which currency UPayments reads it. Use a percentage commission when the store sells in other currencies, or confirm with a first settlement. The customer's amount is not affected. |
| Arbitrary marketplace multi-split | **Unsupported** | Current boundary is one additional merchant only. |
| Live subscription auto-deduction | **External/manual — automatic renewal charges blocked** | SUPCheckout sends no automatic renewal charge while its success cannot be verified (owner decision 2026-10-22); renewals are collected manually or by payment link. The code behind that block creates an on-hold renewal order that the customer cannot pay, cancel or re-order before it is paid, then sends one request per cycle, with at most one open cycle per subscription. It settles a renewal only by the authenticated payment status, holds every unclear result for the merchant, moves a billing day that a month does not have into the next month for good as the official plugin does (31 January, then 3 March and the 3rd of each month), and is covered by tests with a stubbed provider only; it has never been observed with UPayments. Non-idempotent provider mutation is not executed merely for CI. |
| Wallet payment completion | **External/manual** | Requires eligible provider account/device evidence. |
| WPML / WCML / multicurrency | **External/manual** | Requires dedicated real-environment qualification. |
| RTL / Arabic | **External/manual** | Requires real admin/checkout/account/return UI validation. |
| Paid/proprietary theme modes | **External/manual** | Requires the legally licensed package and real browser/runtime qualification. |
| Cloudflare APO/custom rules/Rocket Loader/host page cache | **External/manual** | Server/CDN behavior is not inferred from local plugin activation; custom cache rules can override safe WooCommerce defaults. |
| Broad browser/device visual interoperability | **External/manual** | Repository automation does not prove visual rendering, focus or device-wallet behavior beyond bounded server-side theme/runtime checks. |
| Accessibility | **External/manual** | Repository markup regressions exist, but full keyboard/focus/screen-reader/contrast/error-state evidence is still external/manual. |
| Performance/load | **Store-specific evidence required** | Universal thresholds are not inferred from CI; R4 must add representative scheduler/load evidence. |
| Penetration test / PCI / legal compliance | **External organizational evidence** | Not produced by repository automation. |

## R2 portability/cache qualification

R2 is **Verified — bounded** at certified PR #110 head `5a4f83efa7bda0b5d6169811308800270c888d6c` / merged main `1c95bc9434784c705e98245f3f9d65f95f4de7ef`.

Proven in repository automation:

- public WooCommerce WC-API URL construction via the gateway (`Simplixi\SUPCheckout\Gateway\Gateway`) platform resolver (not hand-built `site_url()` callbacks);
- public-home vs WordPress-site divergence and subdirectory/index/permalink layouts;
- trusted HTTPS/public-origin behavior without raw forwarded-header trust;
- explicit no-cache response semantics for public callback/status surfaces;
- preserved redirect/webhook termination and payment-authority behavior.

R2 does not certify arbitrary CDN custom cache rules or host-specific full-page cache overrides.

## Permanent regression controls

The evidence stack is layered:

- Quality Platform Q1-Q19 historical regressions — **closed / retained**;
- H12 PHP and Blocks regressions;
- 20-cell real compatibility matrix;
- Ecosystem Certification free-theme/cache/runtime matrix;
- delayed/combined/repeated Classic JS harness;
- analytics-return replay characterization;
- deterministic release artifact builder/verifier;
- packaged legacy/HPOS smoke;
- historical package-root migration/rollback;
- real-WordPress takeover migration matrix;
- Admin UI Certification: token contrast, build contract and drift, accessibility on real WordPress and exact visual regression;
- official packaged WordPress Plugin Check;
- bounded provider-sandbox certification;
- CodeQL/security analysis at merge/release boundaries.

No one layer substitutes for the others or for explicit external/manual qualification.

## Evidence definitions

- **Verified** — exact reproducible environment and reviewed evidence exists.
- **Permanent exact-head gate** — must pass on the exact candidate and again after merge before a release claim is authorized.
- **Verified — bounded** — only the stated boundary is proven.
- **Verified — characterization** — exact current behavior is regression-locked without claiming ownership of downstream third-party behavior.
- **External/manual** — requires an external account, commercial package, browser/device, production-like store or organizational evidence not safely generated by repository automation.
- **Unsupported** — intentionally not implemented/advertised.

## Public-claim rule

Do not broaden platform, provider, feature, multilingual, browser, accessibility, performance, security or compliance claims beyond this matrix. Neighboring green versions, static analysis, unit tests or provider/vendor marketing material are not SUPCheckout certification.
