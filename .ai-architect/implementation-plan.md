# Approach 3 coding handoff

## Authority

Repository: `SimplixInnovations/supcheckout`
Frozen owner-accepted Approach 2 baseline: `0c883d609906676966002eb022a82a9656eeacc5`
Accepted package: 51 files / SHA-256 `58eba75019416f39a09211c87e7ccbcbb635834fb20bc890e9efbd5fec859655`
Latest merged Approach 3 main: `a7a8bbfc3a1dc551127b7ead897c964e95c7cec9`
Latest runtime-bearing merged main: `047cc86060efb97761d7a0cc4a3806f971ab6fe1`

Historical tranche design/evidence remains in the T1-T3 plans, ADRs and Git history. This file is the current implementation handoff and intentionally avoids duplicating their full narratives.

## Architecture decision

Approach 3 uses incremental strangler modernization around proven A1-A5 seams and the existing `PaymentLifecycle` callback strangler.

Permanent rules:

- SUPCheckout remains UPayments-only.
- Do not add a service locator/heavy DI container/generic provider framework.
- No new parallel Return/Webhook controller architecture beside `PaymentLifecycle`.
- No new provider HTTP egress site without architecture review.
- Protected persisted/provider identities require a separately approved migration.
- `UPayments.php` remains a compatibility adapter; do not grow it with new responsibilities.

## Closed tranches

### T1 — architecture guardrails and active callback characterization

**DONE / VERIFIED**, merged main `beb89ac0c4d8c0e9b7c8b2de1e13c237bbd37b15`.

Permanent evidence pins active callback topology, priority/termination semantics, verification/locking responsibility and the accepted provider-egress inventory.

### T2 — legacy callback fallback consolidation

**DONE / VERIFIED / runtime-bearing**, merged main `047cc86060efb97761d7a0cc4a3806f971ab6fe1`.

Only the legacy `check_ipn_response()` fallback was delegated to `PaymentLifecycle::handle_callback()`; direct return/webhook/private verifier behavior remained untouched.

### T3 — legacy direct callback/private-verifier characterization

**DONE / VERIFIED / runtime-neutral**, certified PR #107 head `f7c7d596dc4a2c8464d1acdf13dfe51028a5f9e0`, merged main `a7a8bbfc3a1dc551127b7ead897c964e95c7cec9`.

T3 proved direct `return_from_upayments()` callers may lack the GET `page` marker used by the active lifecycle to infer browser mode. T3 therefore does **not** authorize naive direct T4 delegation.

## Current program — SUPCheckout revamp

Spec: `docs/superpowers/specs/2026-10-16-supcheckout-revamp-design.md` (Sub-projects 0–5).

- Sub-project 0a clean core — **DONE / VERIFIED**, staging-rehearsed 2026-10-17.
- Sub-project 0b takeover engine — Tasks 1–12 **merged** (PRs #173–#177, #179–#184; plan `docs/superpowers/plans/2026-10-16-subproject-0b-takeover-engine.md`). The Takeover Migration Matrix is green on `main` at `86c65ba73bd8cc7adba18dea47b46b7dcd8ac41b`.
- Sub-project 0c onboarding backend (services + REST) — Tasks 1–10 (plan `docs/superpowers/plans/2026-10-18-subproject-0c-onboarding-backend.md`): the UI-agnostic `Onboarding` service, the Action Scheduler driver and the admin-only `supcheckout/v1` REST API. 0c ships no screens; the wizard UI moves to Sub-project 2 (owner decision 2026-10-18). Tasks 4–10 merged through PR #194 (`5dce3f1d1397d455baa4b4bfe64ef3f89184de6e`).
- Sub-project 0c owner staging review — **DONE / OWNER-VERIFIED** (2026-10-22) (all seven setup checks passed, with the optional sandbox test payment deferred to the setup screen, on the My Organic World staging copy, WCML per-currency checkout visibility passed, and a sandbox AED card order completed as Processing with Payment Status CAPTURED; the automatic LiteSpeed purge on a REST switch or rollback is covered by the real-plugin CI cell, and confirming it on the live store's real takeover is on the owner manual test list). Evidence: [`docs/project/evidence/SUBPROJECT-0C-OWNER-STAGING-REVIEW-2026-10-22.md`](../docs/project/evidence/SUBPROJECT-0C-OWNER-STAGING-REVIEW-2026-10-22.md).
- Sub-project 1 design-token system and admin component library — **DONE / VERIFIED** (plan `docs/superpowers/plans/2026-10-19-subproject-1-design-system.md`; PRs #195–#197, #199, #200, #202–#209 and #211; last merge `453e103bd5dc2c81f35e65520ac29dfa9182fbc5`). Brand-ready, not branded: the `--sup-*` token system and the accessible React component library, with a committed deterministic build and the permanent Admin UI Certification (`.github/workflows/admin-ui-certification.yml`). Package 224 files, SHA-256 `2e1f7c0349db7a6ab6709de35dc47099609a8a8c761f4a577b2006555fbe4af4` (not owner accepted). Evidence, the SP2 rules carried from SP1 and the owner manual test list: `docs/project/evidence/SUBPROJECT-1-DESIGN-SYSTEM-2026-10-21.md`.
- Owner decision 2026-10-20 (binding): the owner shares the full revamp, branding and information architecture only once functionality, security and performance are verified. The program after Sub-project 1 is therefore a hardening program: a full audit of functionality, security and performance, then a fix loop. Sub-project 2 screens, the wizard IA, the menu structure and the visual checkout redesign wait for the owner's information architecture and branding.
- Hardening program (repository-executable fix loop) — **DONE / VERIFIED** (2026-10-23).
  - **Audit:** six audits (A1 to A6).
  - **Fixes:** #215 `376c482`; batch 1 #221 `e3884ca`; batch 2 #222 `3575721`; batch 3 #223 `f3e207d` (R1-1, R1-2); batch 4 #226 `eed5bbd`.
  - **Batch 4** (#226, branch `hardening/batch-4`, merged `eed5bbd`): A1-03 note dedupe, note-lock token release, N-2, N-3, M-5 rest, O4 copy, A2-02 revised (https-only live links, with an `*.upayments.com` http to https upgrade), H12-META, AS-1 and the Subscription test-isolation fix. H12-META was a real WooCommerce meta-read defect: the historical order-meta read assumed index 0 and called a `WC_Meta_Data::get_value()` that WooCommerce lacks, so on real stores save-card, selected-card and subscription checkout failed closed at the persistence readback and Phase 9I could not run. A6-06 (PHPStan stubs) stayed tooling backlog until batch 6. The owner staging check of save-card, selected-card and subscription checkout is deferred until UPayments enables white-label.
  - **Batches 5 and 6** (branch `hardening/batch-5`, #228, merged `9837386`): A1-11, A4-05 rest, A4-08 and U2 N-1 (batch 5; A6-08 closed by design), and A6-06, PHPStan over all of `src/` at level 5 with the official WordPress 6.9 and WooCommerce 10.8 stubs and no baseline (batch 6).
  - **Package:** 233 files, SHA-256 `f16aeecbc19642324573bc6e174414d6776c16ac07a0955d0fd2d7b2e27d7ba9` at the batches 5 and 6 head (not owner accepted; historical since the 2026-12 maintenance). The batch 4 package `2a8e1aba7e056151a5995c9147eccfd2700efe866ac7b8c36ed87f2b17def6db` and the owner-verified batch 3 package `f86744833a196a6eef7bcff5f79bd179face94dd0ad42b7f90bb5c6d091502d8` are historical.
  - **Parked:** none. A2-02 is fixed in batch 4, revised by the UPayments question 12 evidence.
  - **Evidence:** [`docs/project/evidence/HARDENING-PROGRAM-2026-10-23.md`](../docs/project/evidence/HARDENING-PROGRAM-2026-10-23.md).
- Owner staging verification of the hardened package — **DONE / OWNER-VERIFIED** (2026-10-24): the owner installed the 233-file package (`main` @ `f3e207d`, installed-tree fingerprint `f236d64d7655254cb4b77c48a9d240020aa9f5184c51d6ba3432689722cb172d`) on the My Organic World staging copy; setup checks, English and Arabic checkout in KWD, AED and OMR, two sandbox payments (CAPTURED), the write-only API key, the paused-renewals note and the final-switch refusal of the official plugin all passed; the new `currency_decimals` check warned once and passed after the owner set AED, SAR and QAR to 2 decimals. The package is not owner accepted as a release. [Evidence](../docs/project/evidence/OWNER-STAGING-VERIFICATION-HARDENED-2026-10-24.md).
- Maintenance 2026-12 (`maintenance/2026-12`, not owner accepted): dependency and audit maintenance, and WordPress 6.9.12, 7.0.9, 7.1.5 and 7.2 and WooCommerce 11.4 certified (`WC tested up to: 11.4`; `Tested up to` declared in `readme.txt` only, as WordPress.org Plugin Check now requires); package 233 files, merged `b02b585` (#238).
- UPayments request signing (squash-merged through PR #248 to `main` at `2405364` on 2026-12-21; match-head `e809255`, main's tree equals the head's tree `c34b646`; post-merge CI on `main` `2405364` green across all 12 workflows; not owner accepted): every UPayments API request is signed with HMAC-SHA256 using the merchant Secret Key (HMAC), a new write-only gateway setting; UPayments production rejects unsigned requests from 2026-12-31 (Kuwait time). With no Secret Key, SUPCheckout sends no request and fails closed; package at that merge 236 files, SHA-256 `5c77291b8aec51588e5133e393edcb7d561a24cae4d423a3894a50a73cdce115`. WordPress.org readiness (squash-merged through PR #250 to `main` at `1c41845` on 2026-12-22; match-head `b8a76a3`, main's tree equals the head's tree `c1a0404`; all 98 checks green on that head; post-merge CI on `main` `1c41845` green across all 12 workflows (one release cell rerun after a failed WooCommerce download); not owner accepted): package at the #250 merge (history) 149 files, SHA-256 `0d4e2b32a06c3a50cde7c5feac5b3b17891311a2bd28b27d2380738cfd77d416`. Long UPayments payment links (squash-merged through PR #251 to `main` at `5bb8683`; post-merge CI on `main` `5bb8683` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): payment links returned by UPayments are accepted up to 2048 characters (was 250; the documented white-label links are longer); an accepted Charge without a usable link is recorded on the order without replacing an earlier attempt, with a private order note. The evidence is UPayments documentation examples, our code and unit tests; it has not been observed on a real account. Hosted-page stores were not affected. Package at the #251 merge (history): 149 files, SHA-256 `6db6fa7095bc5eaa0ad5f24d913279781756172e0fb75297812f16459e3a8e49`, from two byte-identical builds; not owner accepted. UPayments results that are not final (squash-merged through PR #252 to `main` at `b36a8cb`; post-merge CI on `main` `b36a8cb` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): a decline or cancellation that UPayments has not marked as final is checked again, and a final result is never replaced by an older answer that is not final (`CHANGELOG.md`, "Payments: results UPayments has not marked as final"). The CI test environment also retries the WordPress and WooCommerce downloads (up to 3 tries; versions are still asserted). Local gates at `d438655`: PHPUnit 1737 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; npm quality passes. Package at the #252 merge (history): 150 files, SHA-256 `44309ab6570efea9658858296f961c5b2ccb29c3466985246277db357f9f6e2b`, from two byte-identical builds; not owner accepted. Payments whose notification and return never arrived (squash-merged through PR #253 to `main` at `0b1b790`; post-merge CI on `main` `0b1b790` green across all 12 workflows (one ecosystem cell rerun after WordPress.org answered a download with HTTP 502); not owner accepted; publication remains NOT AUTHORIZED): when neither the UPayments notification nor the customer's return arrives, SUPCheckout asks UPayments which track the payment session has and checks it with the authenticated status check; the lookup's answer never decides a payment (`CHANGELOG.md`, "Payments whose notification and return never arrived"). Evidence limit: a session lookup that finds a paid payment has never been observed; UPayments only documents it. Local gates at `f8e225a`: PHPUnit 1848 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; independent review and two scoped re-reviews approved. Package at the #253 merge (history): 151 files, SHA-256 `726ff62a774a15ec2c35a1d160cd94c1d8a9b244ebe6005fe2f1f189c47e1617`, from two byte-identical builds; not owner accepted. The renewal card of a subscription bought with a new card, and the complete Arabic translation (squash-merged through PR #254 to `main` at `e744a08`; match-head `ddb0d15`, main's tree equals the head's tree `e60b9bf`; post-merge CI on `main` `e744a08` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): the UPayments card token is stored as the renewal card only when exactly one new card appears, otherwise the subscription is paused and shown as "Card needed", and all 373 texts have Arabic, machine-drafted, with the owner's review pending (`CHANGELOG.md`, "The renewal card of a subscription bought with a new card (A1-08)" and "Arabic"). Owner decisions (2026-12-22): that exactly-one-new-card rule; the automatic-renewal gate stays closed and automatic recurring `VERIFIED_SUCCESS` remains FAIL-CLOSED. Evidence limit: nothing here has been observed with UPayments (when a new card appears in the list, whether card tokens stay the same). Local gates at `2e36ae3`: PHPUnit 1990 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; independent review and two scoped re-reviews approved. Package at the #254 merge (history): 154 files, SHA-256 `c62eab4904eb1b92c54773e9ff02df20112a0d8128ff7adbcd5dfc7af72122cb`, from two byte-identical builds; release verification passed; not owner accepted; it was the package the owner was testing on staging before the live switch, until the #256 package replaced it. Rollback safety (squash-merged through PR #256 to `main` at `95d6930` on 2026-12-22; match-head `fae76dc`, main's tree equals the head's tree `753fd4d`; all 98 checks green on that head; post-merge CI on `main` `95d6930` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): a rollback names an order it cannot save, records payments on it, and never drops an unproven value (`CHANGELOG.md`, "A rollback that meets an order it cannot save"). It was the intended version for the owner's live switch until the kept-notification fix (PR #261) became a condition for it. Local gates at `a429eea`: PHPUnit 2020 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5. Independent review approved at `a429eea` after one fix round (624 comparison runs against main, 115 kills each with a completed rerun, the order storage proven for every run). Accepted limit: a retry count, last attempt date or last failure reason that the official plugin deletes while that order's clean-up is open can come back; it never leads to a second charge. Package at the #256 merge (history): 156 files, SHA-256 `47a8a9fe824d6ca49cff47398c2c1f34d8997a683a208b5294094c1e104d2fd1`, from two byte-identical builds; release verification passed; not owner accepted; it was sent to the owner for the staging test before the live switch and replaced the `e744a08` package there; the package rebuilt from `main` after PR #261 merges replaces it. Groundwork for verified subscription renewals (A1-01, first half; squash-merged through PR #255 to `main` at `d96e7f4` on 2026-12-22; match-head `7f28021`, main's tree equals the head's tree `e13bd85`; 98/98 checks green on that head; post-merge CI on `main` `d96e7f4` green except the Admin UI dependency audit, which failed on development-only advisories published after the PR was tested and which #257 fixed; not owner accepted; publication remains NOT AUTHORIZED): renewal orders, one request per billing cycle and held cycles are built behind the closed gate (`CHANGELOG.md`, "Automatic subscription renewals: groundwork, still switched off"). Automatic renewals stay blocked (`can_verify_success()` is a literal `false`; automatic recurring `VERIFIED_SUCCESS` remains FAIL-CLOSED; opening it is an owner decision with the conditions in its docblock), and no request, renewal order or claim write happens today. With the merge, the clean-up saves the record of a billing difference and reads it back before it removes a copy; without that proof the order keeps both copies, is named and stays held. The two protections the rollback review found without a test now have one each. Local gates at `7b0b83b`: PHPUnit 2218 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; four renewals runtime tests and the rollback test on both order storages (SQLite). Independent review, with four scoped re-reviews, approved before the merge; the review of the merge approved. Package at the #255 merge (history): 162 files, SHA-256 `2ee2994bb22b588f194342be566e08b013973f8dad623698e8c4e875ed4760bc`, from two byte-identical builds; release verification passed; not owner accepted. Dependency change (squash-merged through PR #257 to `main` at `0385332` on 2026-12-22 (UTC); tree equal to the head `3df74f9`; 98/98 checks): the release-age rule is 3 days instead of 14 (owner decision 2026-12-23); setup-php 2.41.0, PHPUnit 13.5.4, PHPStan 2.4.0; the WordPress stubs stay 6.9.4; it supersedes #246 and #247 (both closed). Package bytes unchanged (same 162 files and SHA-256). Post-merge CI on `main` `0385332`: 11 of 12 workflows green; Admin UI failed only on one more development-only domutils advisory (GHSA-67qx-9g9r-35qr, published the same evening), which #261 allow-lists. Kept notifications (PR #261, branch `test/live-switch-path`; the PR is open and is the task ledger; not owner accepted; publication remains NOT AUTHORIZED): while no Secret Key (HMAC) or a wrong key was saved, UPayments could not be asked about a payment; the notification was kept, but the hourly check counted the order as checked for six hours and WooCommerce could cancel a paid order. Now such a check does not count, one refused signature ends the run, one check follows a real key or mode change after about a minute, and WooCommerce does not cancel an order whose kept notification could not be checked, for up to 48 hours, with one private note (`CHANGELOG.md`, "Payments whose notification came while the API key or the Secret Key was missing or wrong"). Paid state still comes only from the authenticated status answer. A new takeover matrix job covers the switch from the official 3.1.1 without a Secret Key. Limits: a 403, a sandbox 404 in the wrong mode, a long 5xx outage, a crash at one point with a wrong key. It is a condition for the owner's live switch. Local gates at `c466158`: PHPUnit 2295 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; real WooCommerce on both order storages (SQLite). Independent review: changes requested once and fixed; the scoped re-review is running. Pending: that re-review and the PR's exact-head CI. Current development package: 164 files, SHA-256 `22d0e912daf8f2d6efa817cf2eebe4c14767fed7e564031eb0c21680e0824f5f`, from two byte-identical builds; release verification passed; not owner accepted. Next after this tranche, in order: the second half of verified renewals (built, in review, gate closed), then the UPayments notification signature check (built, reviewed), then one batch for the Dependabot updates #258, #259 and #260, then the WordPress.org package and checklist. Owner side: the package for staging and live is rebuilt from `main` after PR #261 merges and replaces the `95d6930` package; the staging test uses it, then the live switch before UPayments refuses unsigned requests on 2026-12-31 (Kuwait time).
- Current executable gate: **Revamp information architecture and branding from the owner (Sub-project 2+) — NEXT (owner input)**.
- Sub-project 2 admin screens begin only after the owner shares the information architecture and branding; then Sub-projects 3–5.

Release gate (open): **external certification & release readiness**. Public release authorization remains false.

## Successor — post-T3 ecosystem hardening (history)

Canonical plan:

`docs/superpowers/plans/2026-09-10-post-t3-ecosystem-hardening.md`

R0/R1/E1-E3 integration milestone: PR #108 — **MERGED** to `main` at `d69377d3e26831270a00151025d24cc64be9d36b`; temporary branch deleted.

Execution state:

- R0 — **DONE / VERIFIED**
- R1 — **DONE / VERIFIED**
- E1 — **DONE / VERIFIED**
- E2 repository-executable generic — **DONE / CERTIFIED**
- E3 repository-executable runtime evidence — **DONE / VERIFIED**

E3 repository-executable exact-head checkpoint: `540b733c29656758f2392817649fc3d4a4db585d`.

At that exact E3 head, Quality/H12, all 20 Compatibility cells + Compatibility Gate, Provider Sandbox, WordPress.org Submission Check, Release Artifact and the complete repository-owned Ecosystem Certification matrix succeeded. Delayed/combined/repeated Classic JS characterization is 26 PASS / 0 FAIL; analytics-return characterization is 27 PASS / 0 FAIL. Deterministic candidate package: 55 files / SHA-256 `01dbf672f9e18898a642a216b16fbf79dcc08511a617af9a8553d7341d87478c`.

GitHub default CodeQL JavaScript/TypeScript did not reach a terminal verdict for that historical SHA. Descendant merge/release qualification still requires CodeQL/security green.

The gate after that checkpoint was R6 final qualification, since **DONE / VERIFIED** (history).

## R2 implementation contract (closed)

R2 **DONE / VERIFIED**. Certified PR head `5a4f83efa7bda0b5d6169811308800270c888d6c`, merged main `1c95bc9434784c705e98245f3f9d65f95f4de7ef`, package SHA-256 `126195841942e923e3ee07cf659a42fd58bce32057dd9cc3e8a15d180d4229c3`.

Required behavior delivered:

1. WC_Upayments owns a platform resolver calling `WC()->api_request_url('wc_upayments')`; CheckoutOrchestrator receives it as an explicit dependency and never discovers `WC()`.
2. Valid callback generation when `home_url != site_url`, WordPress is in a subdirectory, and plain/index/permalink layouts differ.
3. Trusted HTTPS/public-origin behavior through WordPress/WooCommerce configuration; no raw forwarded-header trust.
4. Explicit no-cache response semantics for public callback/status surfaces without altering payment authority, redirect behavior or webhook termination.
5. Permanent `ecosystem-callback-cache` regression plus real portability/HTTP fixtures.

## R3 / R4 after R2

R3: exact auto-deduct response/economic/identity binding, no first-card fallback, valid parent discovery beyond `completed`, customer control policy, provider-confirmed token retention, held-cycle reconciliation and immutable cycle economics.

R4: due-work orchestration with Action Scheduler preference, bounded batches, durable cycle journal as idempotency authority, queue/held-cycle observability, representative load/concurrency/failure-injection evidence.

## R5/T4 gate

R5/T4 callback consolidation is **DONE / VERIFIED** under Option B / ADR-003 (`handle_compat_callback` explicit-mode seam; legacy public methods retained; financial lifecycle is PaymentLifecycle only; legacy private verifier retired; provider egress unchanged). Certified PR #116 head `6fc225fc736da107de533ba8e19a12dc5c37227d`, merged main `50170ea7f0d17b792e133a70beee48da7e2b6326`.

## Approach 3 closeout

Approach 3 closes only after all approved tranches pass exact-head gates, protected identities remain intact, remaining manual/external evidence is explicit, a fresh-clone owner technical re-acceptance is completed, and a new accepted source/package coordinate is recorded.

Public release authorization remains separate and false until explicitly granted.
