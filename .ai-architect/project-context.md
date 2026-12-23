# SUPCheckout architecture project context

## Product

SUPCheckout for UPayments is a WooCommerce payment integration maintained by Simplix Innovations. This repository is permanently UPayments-specific.

## Current coordinates

- Live `main` at architecture decision: `0b153c661314669924c81e89fd71bfd2c734310b`
- Frozen owner-accepted Approach 2 runtime baseline: `0c883d609906676966002eb022a82a9656eeacc5`
- Accepted package: `supcheckout-0.1.0.zip`
- Accepted package SHA-256: `58eba75019416f39a09211c87e7ccbcbb635834fb20bc890e9efbd5fec859655`
- Accepted package file count: `51`
- Approach 3: authorized
- Public release: not authorized

## Architectural baseline

Existing completed seams:

- A1 — `Provider\EndpointResolver`
- A2 — `Provider\PaymentMethodAvailability`
- A3 — `Admin\GatewaySettings`
- A4 — subscription presentation/composition
- A5 — checkout payload/orchestration

Current active callback strangler:

- `Release\Identity` loads/bootstraps `PaymentLifecycle`.
- `PaymentLifecycle` registers `woocommerce_api_wc_upayments` at priority `5`.
- `WC_Upayments::check_ipn_response()` remains a priority-10 compatibility callback.
- `PaymentLifecycle::handle_callback()` handles and exits the canonical callback request before the legacy priority-10 callback normally runs.

## Protected contracts

Do not change without an explicitly approved compatibility/migration contract:

- physical bootstrap `UPayments.php`;
- gateway/payment identity `upayments`;
- option `woocommerce_upayments_settings`;
- callback route `wc_upayments`;
- `_upay_*` metadata and `UPayments_order_id`;
- H12 token/provenance/scope/generation identities;
- subscription hook `upay_process_subscriptions`;
- billing-attempt identities/table;
- historical payment-method identity;
- provider schema/path terminology;
- compatibility accessor `getAPIUrlForRetreiveCards()`;
- `whitelabled` compatibility field;
- protected H12 `CustomerTokenIdentity.php`;
- protected subscription `Scheduler.php` and `CycleClaim.php`.

## Security model

- Browser/provider callback data is routing evidence, never financial truth.
- Canonical callback/reconciliation provider truth is established through `StatusVerifier::verify()`.
- `PaymentLifecycle` rebinds under `OrderLock` before mutation.
- H12 browser saved-card handles stay opaque.
- Merchant bearer/API secrets stay server-side.
- `upayments_token_identity_secret_v2` is HMAC-verified, not encrypted by the plugin.
- Charges and subscription mutations are never blindly retried.

## Modernization strategy

Use incremental strangler modernization around the existing A1-A5 seams and `PaymentLifecycle`. Do not add a second callback architecture. Preserve compatibility facades and progressively remove duplicated internals behind them only after executable characterization.

## Runtime/provider egress baseline

Accepted production egress implementations:

1. `WC_Upayments::execute_upayments_request()` — general gateway transport;
2. `StatusVerifier::verify()` — strict provider status verification;
3. protected subscription Scheduler renewal dispatch.

T1 may add a ratchet forbidding any additional provider HTTP egress beyond this accepted set.

## First tranche

`t01-architecture-guardrails-and-active-callback-characterization`

Control-plane/tests only. No production source or package-byte change.


## Current Approach 3 execution state

- T1 architecture guardrails/active callback characterization: **DONE / VERIFIED**, merged main `beb89ac0c4d8c0e9b7c8b2de1e13c237bbd37b15`.
- T2 legacy callback routing consolidation: **DONE / VERIFIED / runtime-bearing**, merged main `047cc86060efb97761d7a0cc4a3806f971ab6fe1`.
- T3 direct legacy callback/private-verifier characterization: **DONE / VERIFIED / runtime-neutral**, merged main `a7a8bbfc3a1dc551127b7ead897c964e95c7cec9`.
- Post-T3 R0/R1/E1-E3 integration milestone: **DONE / VERIFIED / MERGED** through PR #108 to `main` at `d69377d3e26831270a00151025d24cc64be9d36b`.
- Repository-executable E3 checkpoint: `540b733c29656758f2392817649fc3d4a4db585d`; deterministic candidate package: **55 files**, SHA-256 `01dbf672f9e18898a642a216b16fbf79dcc08511a617af9a8553d7341d87478c`.
- The temporary PR #108 feature branch was deleted after merge. No feature branch is intentionally retained between bounded tranches.
- Frozen owner-accepted Approach 2 baseline remains `0c883d609906676966002eb022a82a9656eeacc5` with accepted package SHA-256 `58eba75019416f39a09211c87e7ccbcbb635834fb20bc890e9efbd5fec859655`.
- Historical next gate at the R5 checkpoint: **R6 final qualification** (R5 **DONE / VERIFIED**, Option B / ADR-003, certified PR #116 head `6fc225fc736da107de533ba8e19a12dc5c37227d`, merged main `50170ea7f0d17b792e133a70beee48da7e2b6326`). R6 is since DONE / VERIFIED.
- Current state (2026-12-21): the SUPCheckout revamp program is active.
  - The hardening program's repository-executable fix loop is **DONE / VERIFIED** (batches 1 to 3, #221 to #223; batch 4 #226 on `hardening/batch-4` closed the last fixable residuals, A2-02, AS-1 and H12-META, the real WooCommerce historical-meta read defect; batches 5 and 6 on `hardening/batch-5` (#228, merged `9837386`) fix A1-11, A4-05 rest, A4-08, U2 N-1 and A6-06, PHPStan over all of `src/` with the official stubs; [`docs/project/evidence/HARDENING-PROGRAM-2026-10-23.md`](../docs/project/evidence/HARDENING-PROGRAM-2026-10-23.md)).
  - Owner staging verification of the hardened package — **DONE / OWNER-VERIFIED** (2026-10-24); evidence in [`docs/project/evidence/OWNER-STAGING-VERIFICATION-HARDENED-2026-10-24.md`](../docs/project/evidence/OWNER-STAGING-VERIFICATION-HARDENED-2026-10-24.md).
  - Maintenance 2026-12 (`maintenance/2026-12`, not owner accepted): dependency and audit maintenance, and WordPress 6.9.12, 7.0.9, 7.1.5 and 7.2 and WooCommerce 11.4 certified (`Tested up to` in `readme.txt` only); package 233 files, merged `b02b585` (#238).
  - UPayments request signing (squash-merged through PR #248 to `main` at `2405364` on 2026-12-21; match-head `e809255`, main's tree equals the head's tree `c34b646`; post-merge CI on `main` `2405364` green across all 12 workflows; not owner accepted): every UPayments API request is signed with HMAC-SHA256 using the merchant Secret Key (HMAC), a new write-only gateway setting; UPayments production rejects unsigned requests from 2026-12-31 (Kuwait time). With no Secret Key, SUPCheckout sends no request and fails closed; package at that merge 236 files, SHA-256 `5c77291b8aec51588e5133e393edcb7d561a24cae4d423a3894a50a73cdce115`. WordPress.org readiness (squash-merged through PR #250 to `main` at `1c41845` on 2026-12-22; match-head `b8a76a3`, main's tree equals the head's tree `c1a0404`; all 98 checks green on that head; post-merge CI on `main` `1c41845` green across all 12 workflows (one release cell rerun after a failed WooCommerce download); not owner accepted): package at the #250 merge (history) 149 files, SHA-256 `0d4e2b32a06c3a50cde7c5feac5b3b17891311a2bd28b27d2380738cfd77d416`. Long UPayments payment links (squash-merged through PR #251 to `main` at `5bb8683`; post-merge CI on `main` `5bb8683` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): payment links returned by UPayments are accepted up to 2048 characters (was 250; the documented white-label links are longer); an accepted Charge without a usable link is recorded on the order without replacing an earlier attempt, with a private order note. The evidence is UPayments documentation examples, our code and unit tests; it has not been observed on a real account. Hosted-page stores were not affected. Package at the #251 merge (history): 149 files, SHA-256 `6db6fa7095bc5eaa0ad5f24d913279781756172e0fb75297812f16459e3a8e49`, from two byte-identical builds; not owner accepted. UPayments results that are not final (squash-merged through PR #252 to `main` at `b36a8cb`; post-merge CI on `main` `b36a8cb` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): a decline or cancellation that UPayments has not marked as final is checked again, and a final result is never replaced by an older answer that is not final (`CHANGELOG.md`, "Payments: results UPayments has not marked as final"). The CI test environment also retries the WordPress and WooCommerce downloads (up to 3 tries; versions are still asserted). Local gates at `d438655`: PHPUnit 1737 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; npm quality passes. Package at the #252 merge (history): 150 files, SHA-256 `44309ab6570efea9658858296f961c5b2ccb29c3466985246277db357f9f6e2b`, from two byte-identical builds; not owner accepted. Payments whose notification and return never arrived (squash-merged through PR #253 to `main` at `0b1b790`; post-merge CI on `main` `0b1b790` green across all 12 workflows (one ecosystem cell rerun after WordPress.org answered a download with HTTP 502); not owner accepted; publication remains NOT AUTHORIZED): when neither the UPayments notification nor the customer's return arrives, SUPCheckout asks UPayments which track the payment session has and checks it with the authenticated status check; the lookup's answer never decides a payment (`CHANGELOG.md`, "Payments whose notification and return never arrived"). Evidence limit: a session lookup that finds a paid payment has never been observed; UPayments only documents it. Local gates at `f8e225a`: PHPUnit 1848 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; independent review and two scoped re-reviews approved. Package at the #253 merge (history): 151 files, SHA-256 `726ff62a774a15ec2c35a1d160cd94c1d8a9b244ebe6005fe2f1f189c47e1617`, from two byte-identical builds; not owner accepted. The renewal card of a subscription bought with a new card, and the complete Arabic translation (squash-merged through PR #254 to `main` at `e744a08`; match-head `ddb0d15`, main's tree equals the head's tree `e60b9bf`; post-merge CI on `main` `e744a08` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): the UPayments card token is stored as the renewal card only when exactly one new card appears, otherwise the subscription is paused and shown as "Card needed", and all 373 texts have Arabic, machine-drafted, with the owner's review pending (`CHANGELOG.md`, "The renewal card of a subscription bought with a new card (A1-08)" and "Arabic"). Owner decisions (2026-12-22): that exactly-one-new-card rule; the automatic-renewal gate stays closed and automatic recurring `VERIFIED_SUCCESS` remains FAIL-CLOSED. Evidence limit: nothing here has been observed with UPayments (when a new card appears in the list, whether card tokens stay the same). Local gates at `2e36ae3`: PHPUnit 1990 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; independent review and two scoped re-reviews approved. Package at the #254 merge (history): 154 files, SHA-256 `c62eab4904eb1b92c54773e9ff02df20112a0d8128ff7adbcd5dfc7af72122cb`, from two byte-identical builds; release verification passed; not owner accepted; it was the package the owner was testing on staging before the live switch, until the #256 package replaced it. Rollback safety (squash-merged through PR #256 to `main` at `95d6930` on 2026-12-22; match-head `fae76dc`, main's tree equals the head's tree `753fd4d`; all 98 checks green on that head; post-merge CI on `main` `95d6930` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): a rollback names an order it cannot save, records payments on it, and never drops an unproven value (`CHANGELOG.md`, "A rollback that meets an order it cannot save"). It was the intended version for the owner's live switch until the package with the kept-notification fix (PR #261) replaced it. Local gates at `a429eea`: PHPUnit 2020 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5. Independent review approved at `a429eea` after one fix round (624 comparison runs against main, 115 kills each with a completed rerun, the order storage proven for every run). Accepted limit: a retry count, last attempt date or last failure reason that the official plugin deletes while that order's clean-up is open can come back; it never leads to a second charge. Package at the #256 merge (history): 156 files, SHA-256 `47a8a9fe824d6ca49cff47398c2c1f34d8997a683a208b5294094c1e104d2fd1`, from two byte-identical builds; release verification passed; not owner accepted; it was sent to the owner for the staging test before the live switch and replaced the `e744a08` package there; the #261 package replaced it. Groundwork for verified subscription renewals (A1-01, first half; squash-merged through PR #255 to `main` at `d96e7f4` on 2026-12-22; match-head `7f28021`, main's tree equals the head's tree `e13bd85`; 98/98 checks green on that head; post-merge CI on `main` `d96e7f4` green except the Admin UI dependency audit, which failed on development-only advisories published after the PR was tested and which #257 fixed; not owner accepted; publication remains NOT AUTHORIZED): renewal orders, one request per billing cycle and held cycles are built behind the closed gate (`CHANGELOG.md`, "Automatic subscription renewals: groundwork, still switched off"). Automatic renewals stay blocked (`can_verify_success()` is a literal `false`; automatic recurring `VERIFIED_SUCCESS` remains FAIL-CLOSED; opening it is an owner decision with the conditions in its docblock), and no request, renewal order or claim write happens today. With the merge, the clean-up saves the record of a billing difference and reads it back before it removes a copy; without that proof the order keeps both copies, is named and stays held. The two protections the rollback review found without a test now have one each. Local gates at `7b0b83b`: PHPUnit 2218 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; four renewals runtime tests and the rollback test on both order storages (SQLite). Independent review, with four scoped re-reviews, approved before the merge; the review of the merge approved. Package at the #255 merge (history): 162 files, SHA-256 `2ee2994bb22b588f194342be566e08b013973f8dad623698e8c4e875ed4760bc`, from two byte-identical builds; release verification passed; not owner accepted. Dependency change (squash-merged through PR #257 to `main` at `0385332` on 2026-12-22 (UTC); tree equal to the head `3df74f9`; 98/98 checks): the release-age rule is 3 days instead of 14 (owner decision 2026-12-23); setup-php 2.41.0, PHPUnit 13.5.4, PHPStan 2.4.0; the WordPress stubs stay 6.9.4; it supersedes #246 and #247 (both closed). Package bytes unchanged (same 162 files and SHA-256). Post-merge CI on `main` `0385332`: 11 of 12 workflows green; Admin UI failed only on one more development-only domutils advisory (GHSA-67qx-9g9r-35qr, published the same evening), which #261 allow-listed. Kept notifications (squash-merged through PR #261 to `main` at `a0cb85e` on 2026-12-23; match-head `8d60aa0`, main's tree equals the head's tree `85dea1c`; 99 of 99 checks green on that head, including the live switch path on MySQL with the real official 3.1.1; post-merge CI on `main` `a0cb85e` is pending verification; not owner accepted; publication remains NOT AUTHORIZED): while no Secret Key (HMAC) or a wrong key was saved, UPayments could not be asked about a payment; the notification was kept, but the hourly check counted the order as checked for six hours and WooCommerce could cancel a paid order. Now such a check does not count, one refused signature ends the run, one check follows a real key or mode change after about a minute, and WooCommerce does not cancel an order whose kept notification could not be checked, for up to 48 hours, with one private note (`CHANGELOG.md`, "Payments whose notification came while the API key or the Secret Key was missing or wrong"). Paid state still comes only from the authenticated status answer. A new takeover matrix job covers the switch from the official 3.1.1 without a Secret Key. Limits: a 403, a sandbox 404 in the wrong mode, a long 5xx outage, a crash at one point with a wrong key. Local gates at `c466158`: PHPUnit 2295 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; real WooCommerce on both order storages (SQLite). Independent review: changes requested once, fixed, and the scoped re-review approved. Package at the #261 merge (history): 164 files, SHA-256 `22d0e912daf8f2d6efa817cf2eebe4c14767fed7e564031eb0c21680e0824f5f`, from two byte-identical builds, rebuilt twice from `main` with the same result; release verification passed; not owner accepted; it is the package sent to the owner for the staging test and then the live switch, and it replaces the `95d6930` package. Notification signature check (branch `feat/webhook-signature`, on top of `main` `a0cb85e`; the PR is open and is the task ledger; not owner accepted; publication remains NOT AUTHORIZED): SUPCheckout checks the UPayments signature of a payment notification as extra protection. It never decides a payment, never rejects a notification and never answers 401; every payment is still confirmed by the authenticated status check. A signed notification can use three status checks a minute that unsigned ones cannot. The setup checks show the last valid signature and warn after three failures; they now read the settings the gateway uses before a switch, and a refused Secret Key is no longer reported as a wrong API key (`CHANGELOG.md`, "The signature of UPayments notifications"). Limit: no signed UPayments notification has ever been observed; the format follows the UPayments documentation. Local gates at `3e33501`: PHPUnit 2422 tests (7 skipped); `composer quality` rc 0; harnesses 60/60 by the CI rule; release_control 5/5; runtime tests on both order storages (SQLite). Security review approved before the combination; the review of the combination is running. Pending: that review and the PR's exact-head CI. Current development package: 166 files, SHA-256 `f5c226a0c42ecdd8d1a8135b1125477ece0fe0507a686cfe765d87acb91150fd`, from two byte-identical builds; release verification passed; not owner accepted. Next after this tranche, in order: the second half of verified renewals (built, last review, gate closed), then one batch for the Dependabot updates #258, #259 and #260, then the WordPress.org package and checklist. Owner side: the staging test, then the live switch before UPayments refuses unsigned requests on 2026-12-31 (Kuwait time).
  - The current executable gate is **Revamp information architecture and branding from the owner (Sub-project 2+) — NEXT (owner input)**.
  - The current gate is owned by `docs/project/START-HERE.md` and `implementation-plan.md`.
- R5 callback consolidation is complete: legacy public compatibility methods retained; financial lifecycle is PaymentLifecycle only; explicit browser/webhook adapters; legacy private verifier retired; provider egress unchanged.
