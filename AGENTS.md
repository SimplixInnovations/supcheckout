# SUPCheckout for UPayments — Repository Agent Instructions

These instructions apply repository-wide. Nested instructions may tighten them but must never weaken payment, security, compatibility or release invariants.

## Read first

Before substantive work, read in this order:

1. `docs/project/START-HERE.md` — mandatory session bootstrap, program sequence and current operational gate
2. `docs/project/PROJECT-STATUS.md` — current verified engineering state
3. `docs/project/OWNER-HANDOFF.md` — fresh-clone/local/release sequence
4. `docs/project/NAMING-IDENTITY-STANDARD.md` — canonical identity and protected IDs
5. `docs/COMPATIBILITY.md` — public compatibility/evidence boundary
6. `docs/project/NEW-CHAT-HANDOFF.md` — compact continuation context
7. `docs/project/RELEASE-ENGINEERING.md` — deterministic package/migration contract
8. `docs/project/ENTERPRISE-CERTIFICATION.md` — retained certification evidence
9. relevant historical phase/quality records when touching their contracts
10. `docs/project/BASELINE-H12.md` when token/saved-card/subscription identity is relevant

### Session-bootstrap rule

Never begin substantive work from chat memory, an old handoff message or a copied SHA alone.

Every new chat, machine, clone, worktree or developer/AI-agent session must first follow `docs/project/START-HERE.md` and verify live GitHub/source/check state. If live evidence and a living document differ, reconcile current truth before implementation or release claims.

For every substantive active task, the open GitHub PR is the canonical task-level ledger. It must make the work reconstructable by recording base SHA, current exact head, scope/non-scope, current verification gate, blockers/failures, next action and merge-readiness evidence. `START-HERE.md` remains the program-level ledger; do not turn it into an append-only diary.

## Canonical identity

- Product: **SUPCheckout for UPayments**
- Short name: **SUPCheckout**
- Maintainer: **Simplix Innovations**
- Provider: **UPayments**
- Repository: `SimplixInnovations/supcheckout`
- Slug / text domain: `supcheckout`
- PHP namespace: `Simplixi\SUPCheckout`
- New first-party global prefix: `supcheckout_`
- Constants: `SUPCHECKOUT_*`
- Package root: `supcheckout/`
- Main file: `supcheckout/supcheckout.php`
- Development version: `0.1.0`

The word **for** is relationship copy only. Never encode it into repository URLs, WordPress.org slug, package names, namespaces, CSS/JS roots, REST namespaces or release artifacts. Do not invent alternate product names, slugs, prefixes or namespaces.

## Provider boundary

SUPCheckout is permanently **UPayments-only**.

- Do not add unrelated payment-provider adapters here.
- Do not turn this repository into cross-provider routing/orchestration.
- Future provider integrations are independent products/repositories.
- Shared engineering practices may be reused; payment runtime ownership stays isolated unless separately designed and approved.

## Freshness rule

Live evidence beats recorded status. Before implementation, review or release:

- verify live `main`;
- inspect branches, open PRs/issues, tags/releases;
- inspect exact source/diff;
- inspect exact-head CI/check state;
- distinguish runtime-bearing baselines from later docs/presentation descendants;
- reconcile living status docs when project truth changes;
- use current provider/platform documentation where behavior depends on it.

Historical records may intentionally contain former product names, repository coordinates and old SHAs. They are evidence, not current branding guidance.

## Current engineering state

Repository Foundation, Phase 0, Phase 9I, Provider Payment Lifecycle, Security Threat Model, Architecture A1-A5, Quality Platform Q1-Q19, Enterprise Tasks 1-8, Approach 2 and the bounded pre-acceptance hardening sequence are **DONE / VERIFIED**. Quality Platform is permanently closed at Q19. **Never invent Q20.**

The owner-accepted technical baseline is **Release Candidate 1** (`OWNER_TECHNICAL_ACCEPTANCE=RELEASE_CANDIDATE_1`, recorded 2026-10-07):

- source `8f2b8af5ec1ed8bc8bc5b69417455b1c680c0243` (PR #128 squash-merged main);
- deterministic 62-file package SHA-256 `8ef8869421807d0370089c03a3766964274da44213cec3a2a9729119f30bc156`.

Historical Approach 3 (superseded by Release Candidate 1, `OWNER_TECHNICAL_ACCEPTANCE=APPROACH_3`): `146d65a1c182630c1acc651cacafe30cff5f6b79` / 62-file package SHA-256 `0f9c4b6004b31c80b837bd1adca8cf0226abc67fc2c87d6bc3da937b1552d1dd`.

Historical Approach 2 (superseded): `0c883d609906676966002eb022a82a9656eeacc5` / 51-file package SHA-256 `58eba75019416f39a09211c87e7ccbcbb635834fb20bc890e9efbd5fec859655`.

Approach 3 architecture is **APPROVED / RECORDED**:

- T1 architecture guardrails/active-callback characterization — **DONE / VERIFIED**, merged main `beb89ac0c4d8c0e9b7c8b2de1e13c237bbd37b15`;
- T2 legacy callback fallback consolidation — **DONE / VERIFIED / runtime-bearing**, merged main `047cc86060efb97761d7a0cc4a3806f971ab6fe1`, 51-file candidate SHA-256 `368aaa5cb1a75e6df41ff17bb2e2126431b49da5e6b8dfe508c718433009fc04`;
- T3 direct legacy callback/private-verifier characterization — **DONE / VERIFIED / runtime-neutral**, PR #107 certified head `f7c7d596dc4a2c8464d1acdf13dfe51028a5f9e0`, merged main `a7a8bbfc3a1dc551127b7ead897c964e95c7cec9`.

T3 proved that a direct `return_from_upayments()` caller may lack the WC-API GET `page` marker used by `PaymentLifecycle::handle_callback()` to infer browser mode. Therefore T3 does **not** authorize naïve T4 delegation or deletion of compatibility methods.

The current successor program is **post-t3-ecosystem-hardening**, governed by `docs/superpowers/plans/2026-09-10-post-t3-ecosystem-hardening.md`. The completed R0/R1/E1-E3 integration milestone was squash-merged through PR #108 to `main` at `d69377d3e26831270a00151025d24cc64be9d36b`; no feature branch is intentionally retained after that merge.

The latest repository-executable E3 runtime checkpoint within the PR #108 milestone is `540b733c29656758f2392817649fc3d4a4db585d`. Quality/H12, all 20 Compatibility cells plus Compatibility Gate, Provider Sandbox, WordPress.org Submission Check, Release Artifact and the complete Ecosystem Certification matrix succeeded at that exact head. The E3 matrix covers five free parent themes with real child-theme template overrides, four legally runnable free cache/optimizer coexistence plugins, delayed/combined/repeated Classic script execution, and analytics-return replay characterization. The GitHub default CodeQL JavaScript/TypeScript job did not reach a terminal verdict at that historical checkpoint, so do not describe CodeQL as successful for that SHA. Its deterministic package is 55 files / SHA-256 `01dbf672f9e18898a642a216b16fbf79dcc08511a617af9a8553d7341d87478c`.

Release Candidate 1 is owner accepted at `8f2b8af5ec1ed8bc8bc5b69417455b1c680c0243` (superseding Approach 3 at `146d65a1c182630c1acc651cacafe30cff5f6b79`). Publication remains NOT AUTHORIZED.

Current post-T3 state: R0, R1 and E1 are **DONE / VERIFIED** and integrated through PR #108 to `main` at `d69377d3e26831270a00151025d24cc64be9d36b`; repository-executable generic E2 is **DONE / CERTIFIED**; E3 repository-executable runtime evidence is **DONE / VERIFIED** at the exact checkpoint above; R2 callback portability/cache safety is **DONE / VERIFIED** at certified PR #110 head `5a4f83efa7bda0b5d6169811308800270c888d6c` / merged main `1c95bc9434784c705e98245f3f9d65f95f4de7ef`; R3 subscription safety is **DONE / VERIFIED** at certified PR #112 head `de0162b4a1cca77c62f07290224b055902120c2a` / merged main `e1ad33819b5f4ec1e01c3feb6afd15e604f89b11`. Named paid/licensed/vendor-infrastructure qualification remains external/unverified until actually exercised. R4 subscription scalability/observability is **DONE / VERIFIED** at certified PR #114 head `1f48d0669af2a8e9fd9559a35568b6ce33ce4a6a` / merged main `10a33b4d10e7ec4e45ba5d7a01139ce0777bf382`. R5 callback lifecycle consolidation is **DONE / VERIFIED** (Option B / ADR-003) at certified PR #116 head `6fc225fc736da107de533ba8e19a12dc5c37227d` / merged main `50170ea7f0d17b792e133a70beee48da7e2b6326`; package 62 files SHA-256 `0f9c4b6004b31c80b837bd1adca8cf0226abc67fc2c87d6bc3da937b1552d1dd`. Sub-project 1 design-token system and admin component library — **DONE / VERIFIED** (last merge `453e103bd5dc2c81f35e65520ac29dfa9182fbc5`). Sub-project 0c owner staging review — **DONE / OWNER-VERIFIED** (2026-10-22); evidence in `docs/project/evidence/SUBPROJECT-0C-OWNER-STAGING-REVIEW-2026-10-22.md`. Owner decision 2026-10-20: the hardening program comes before any revamp information architecture or branding. Hardening program (repository-executable fix loop) — **DONE / VERIFIED** (2026-10-23): batch 1 #221, batch 2 #222, batch 3 #223, batch 4 #226 (`hardening/batch-4`: the last fixable residuals, https-only live links, AS-1 and H12-META, the real WooCommerce historical-meta read defect that blocked save-card, selected-card and subscription checkout and Phase 9I on real stores) and batches 5 and 6 on `hardening/batch-5` (#228, merged `9837386`: A1-11, A4-05 rest, A4-08, U2 N-1, and A6-06 PHPStan over all of `src/` with the official WordPress and WooCommerce stubs); package 233 files, not owner accepted; evidence in `docs/project/evidence/HARDENING-PROGRAM-2026-10-23.md`. Maintenance 2026-12 (`maintenance/2026-12`): dependency and audit maintenance (PHPUnit 13.4.5, PHPStan 2.3.4, `@wordpress/scripts` 37.3.0, Playwright 1.65.2 with every browser-install job on `ubuntu-24.04`, the rebuilt admin bundle; the expired 2026-11-15 allow-list resolved) and WordPress 6.9.12, 7.0.9, 7.1.5 and 7.2 and WooCommerce 11.4 certified (`WC tested up to: 11.4`; `Tested up to` in `readme.txt` only, as Plugin Check requires); package 233 files, not owner accepted, merged `b02b585` (#238). UPayments request signing (squash-merged through PR #248 to `main` at `2405364` on 2026-12-21; match-head `e809255`, main's tree equals the head's tree `c34b646`; post-merge CI on `main` `2405364` green across all 12 workflows; not owner accepted): every UPayments API request is signed with HMAC-SHA256 using the merchant Secret Key (HMAC), a new write-only gateway setting; UPayments production rejects unsigned requests from 2026-12-31 (Kuwait time). With no Secret Key, SUPCheckout sends no request and fails closed; package at that merge 236 files, SHA-256 `5c77291b8aec51588e5133e393edcb7d561a24cae4d423a3894a50a73cdce115`, not owner accepted. WordPress.org readiness tranche (squash-merged through PR #250 to `main` at `1c41845` on 2026-12-22; match-head `b8a76a3`, main's tree equals the head's tree `c1a0404`; all 98 checks green on that head; post-merge CI on `main` `1c41845` green across all 12 workflows (one release cell rerun after a failed WooCommerce download); not owner accepted; publication remains NOT AUTHORIZED): Task 1, takeover directory compliance: SUPCheckout never programmatically activates the official UPayments plugin (the ReactivationGuard and the REST/CLI deactivate/reactivate consents are removed; those flags are accepted and ignored), Finalize is report-only for the official plugin's own data, multisite sitemeta is read, the update-checker names belong to the official plugin only when they carry a version suffix (R1), and the official 3.2.6 matrix seed was added. Task 2, own names on fresh installs (B3): a store with no legacy footprint records takeover state finalized + fresh_install, so `Keys` gives `supcheckout` names (gateway/payment method/Blocks `supcheckout`, `woocommerce_supcheckout_settings`, the supcheckout route/options/cron/table, `_supcheckout_*` meta, product type `supcheckout_subscription`); any legacy signal leaves it idle; unknown records a 15-minute retry marker and no decision; `wc_upayments` is served forever; historical order `payment_method` is never rewritten; `custom_type` and `_custom_field_id` stay on legacy-data stores; I-6: the callback refuses track IDs outside `StatusVerifier::TRACK_ID_PATTERN`. Task 3, directory compliance: readme External services; LICENSE MIT plus the upstream MIT notice, and Credits; the `UPayments.php` shim and `BasenameMigration` removed; headers `Requires Plugins: woocommerce` and `Contributors: simplixinnovations`; request input sanitized and SQL prepared; the unwired admin bundle left out of the package (S6); the currentness check reads four-part versions and `-a.N` tags, with GitHub auth; a WordPress privacy exporter/eraser for UPayments tokens; the staging sanitizer removes customer tokens and the identity secrets; lucide-react 1.88.0 with the 16 visual baselines regenerated; a new Release Artifact job, `packaged-fresh-install`. Local gates at `146dc6a`: PHPUnit 1717 tests, 0 failures; `composer quality` rc 0; 60/60 harnesses; npm quality 44 suites / 489 tests; `npm run audit:full` PASS. Integration, Compatibility, takeover matrix, Admin UI browser/visual, Plugin Check and CodeQL are CI-only; all 98 checks were green on the PR's head `b8a76a3`. Package at the #250 merge (history): 149 files (down from 236, because `assets/admin` is excluded and the shim is gone), SHA-256 `0d4e2b32a06c3a50cde7c5feac5b3b17891311a2bd28b27d2380738cfd77d416`, from two byte-identical builds; not owner accepted. Next after that tranche, in order: (1) non-terminal provider result handling (characterize first; done in PR #252); (2) webhook signature verification once a stable documented contract exists (since built as defense in depth, below); (3) A1-01 verified renewals (opening the gate is an owner decision); (4) A1-08 token capture only when exactly one new card appears; (5) Q3/Q4/Q7 documented as fail-closed limits; (6) the WordPress.org submission package and checklist (slug `supcheckout`, under the simplixinnovations account; the owner uploads). The owner gate for revamp IA/branding (Sub-project 2+) stays last. Dependabot #246 and #247 were held under the release-age policy of that time (14 days; 3 days since the owner decision of 2026-12-23) and are superseded by `maintenance/audit-2026-12-22`, which keeps the WordPress stubs at the plugin floor; #249 (lucide) was superseded by this branch. Long UPayments payment links (squash-merged through PR #251 to `main` at `5bb8683`; post-merge CI on `main` `5bb8683` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): payment links returned by UPayments are accepted up to 2048 characters (was 250; the documented white-label links are longer); an accepted Charge without a usable link is recorded on the order without replacing an earlier attempt, with a private order note. The evidence is UPayments documentation examples, our code and unit tests; it has not been observed on a real account. Hosted-page stores were not affected. Package at the #251 merge (history): 149 files, SHA-256 `6db6fa7095bc5eaa0ad5f24d913279781756172e0fb75297812f16459e3a8e49`, from two byte-identical builds; not owner accepted. UPayments results that are not final (squash-merged through PR #252 to `main` at `b36a8cb`; post-merge CI on `main` `b36a8cb` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): a decline or cancellation that UPayments has not marked as final is checked again, and a final result is never replaced by an older answer that is not final (`CHANGELOG.md`, "Payments: results UPayments has not marked as final"). The CI test environment also retries the WordPress and WooCommerce downloads (up to 3 tries; versions are still asserted). Local gates at `d438655`: PHPUnit 1737 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; npm quality passes. Package at the #252 merge (history): 150 files, SHA-256 `44309ab6570efea9658858296f961c5b2ccb29c3466985246277db357f9f6e2b`, from two byte-identical builds; not owner accepted. Payments whose notification and return never arrived (squash-merged through PR #253 to `main` at `0b1b790`; post-merge CI on `main` `0b1b790` green across all 12 workflows (one ecosystem cell rerun after WordPress.org answered a download with HTTP 502); not owner accepted; publication remains NOT AUTHORIZED): when neither the UPayments notification nor the customer's return arrives, SUPCheckout asks UPayments which track the payment session has and checks it with the authenticated status check; the lookup's answer never decides a payment (`CHANGELOG.md`, "Payments whose notification and return never arrived"). Evidence limit: a session lookup that finds a paid payment has never been observed; UPayments only documents it. Local gates at `f8e225a`: PHPUnit 1848 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; independent review and two scoped re-reviews approved. Package at the #253 merge (history): 151 files, SHA-256 `726ff62a774a15ec2c35a1d160cd94c1d8a9b244ebe6005fe2f1f189c47e1617`, from two byte-identical builds; not owner accepted. The renewal card of a subscription bought with a new card, and the complete Arabic translation (squash-merged through PR #254 to `main` at `e744a08`; match-head `ddb0d15`, main's tree equals the head's tree `e60b9bf`; post-merge CI on `main` `e744a08` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): the UPayments card token is stored as the renewal card only when exactly one new card appears, otherwise the subscription is paused and shown as "Card needed", and all 373 texts have Arabic, machine-drafted, with the owner's review pending (`CHANGELOG.md`, "The renewal card of a subscription bought with a new card (A1-08)" and "Arabic"). Owner decisions (2026-12-22): that exactly-one-new-card rule; the automatic-renewal gate stays closed and automatic recurring `VERIFIED_SUCCESS` remains FAIL-CLOSED. Evidence limit: nothing here has been observed with UPayments (when a new card appears in the list, whether card tokens stay the same). Local gates at `2e36ae3`: PHPUnit 1990 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; independent review and two scoped re-reviews approved. Package at the #254 merge (history): 154 files, SHA-256 `c62eab4904eb1b92c54773e9ff02df20112a0d8128ff7adbcd5dfc7af72122cb`, from two byte-identical builds; release verification passed; not owner accepted; it was the package the owner was testing on staging before the live switch, until the #256 package replaced it. Rollback safety (squash-merged through PR #256 to `main` at `95d6930` on 2026-12-22; match-head `fae76dc`, main's tree equals the head's tree `753fd4d`; all 98 checks green on that head; post-merge CI on `main` `95d6930` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): a rollback names an order it cannot save, records payments on it, and never drops an unproven value (`CHANGELOG.md`, "A rollback that meets an order it cannot save"). It was the intended version for the owner's live switch until the package with the kept-notification fix (PR #261) replaced it. Local gates at `a429eea`: PHPUnit 2020 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5. Independent review approved at `a429eea` after one fix round (624 comparison runs against main, 115 kills each with a completed rerun, the order storage proven for every run). Accepted limit: a retry count, last attempt date or last failure reason that the official plugin deletes while that order's clean-up is open can come back; it never leads to a second charge. Package at the #256 merge (history): 156 files, SHA-256 `47a8a9fe824d6ca49cff47398c2c1f34d8997a683a208b5294094c1e104d2fd1`, from two byte-identical builds; release verification passed; not owner accepted; it was sent to the owner for the staging test before the live switch and replaced the `e744a08` package there; the #261 package replaced it. Groundwork for verified subscription renewals (A1-01, first half; squash-merged through PR #255 to `main` at `d96e7f4` on 2026-12-22; match-head `7f28021`, main's tree equals the head's tree `e13bd85`; 98/98 checks green on that head; post-merge CI on `main` `d96e7f4` green except the Admin UI dependency audit, which failed on development-only advisories published after the PR was tested and which #257 fixed; not owner accepted; publication remains NOT AUTHORIZED): renewal orders, one request per billing cycle and held cycles are built behind the closed gate (`CHANGELOG.md`, "Automatic subscription renewals: groundwork, still switched off"). Automatic renewals stay blocked (`can_verify_success()` is a literal `false`; automatic recurring `VERIFIED_SUCCESS` remains FAIL-CLOSED; opening it is an owner decision with the conditions in its docblock), and no request, renewal order or claim write happens today. With the merge, the clean-up saves the record of a billing difference and reads it back before it removes a copy; without that proof the order keeps both copies, is named and stays held. The two protections the rollback review found without a test now have one each. Local gates at `7b0b83b`: PHPUnit 2218 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; four renewals runtime tests and the rollback test on both order storages (SQLite). Independent review, with four scoped re-reviews, approved before the merge; the review of the merge approved. Package at the #255 merge (history): 162 files, SHA-256 `2ee2994bb22b588f194342be566e08b013973f8dad623698e8c4e875ed4760bc`, from two byte-identical builds; release verification passed; not owner accepted. Dependency change (squash-merged through PR #257 to `main` at `0385332` on 2026-12-22 (UTC); tree equal to the head `3df74f9`; 98/98 checks): the release-age rule is 3 days instead of 14 (owner decision 2026-12-23); setup-php 2.41.0, PHPUnit 13.5.4, PHPStan 2.4.0; the WordPress stubs stay 6.9.4; it supersedes #246 and #247 (both closed). Package bytes unchanged (same 162 files and SHA-256). Post-merge CI on `main` `0385332`: 11 of 12 workflows green; Admin UI failed only on one more development-only domutils advisory (GHSA-67qx-9g9r-35qr, published the same evening), which #261 allow-listed. Kept notifications (squash-merged through PR #261 to `main` at `a0cb85e` on 2026-12-23; match-head `8d60aa0`, main's tree equals the head's tree `85dea1c`; 99 of 99 checks green on that head, including the live switch path on MySQL with the real official 3.1.1; post-merge CI on `main` `a0cb85e` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): while no Secret Key (HMAC) or a wrong key was saved, UPayments could not be asked about a payment; the notification was kept, but the hourly check counted the order as checked for six hours and WooCommerce could cancel a paid order. Now such a check does not count, one refused signature ends the run, one check follows a real key or mode change after about a minute, and WooCommerce does not cancel an order whose kept notification could not be checked, for up to 48 hours, with one private note (`CHANGELOG.md`, "Payments whose notification came while the API key or the Secret Key was missing or wrong"). Paid state still comes only from the authenticated status answer. A new takeover matrix job covers the switch from the official 3.1.1 without a Secret Key. Limits: a 403, a sandbox 404 in the wrong mode, a long 5xx outage, a crash at one point with a wrong key. Local gates at `c466158`: PHPUnit 2295 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; real WooCommerce on both order storages (SQLite). Independent review: changes requested once, fixed, and the scoped re-review approved. Package at the #261 merge (history): 164 files, SHA-256 `22d0e912daf8f2d6efa817cf2eebe4c14767fed7e564031eb0c21680e0824f5f`, from two byte-identical builds, rebuilt twice from `main` with the same result; release verification passed; not owner accepted; it was sent to the owner for the staging test and the live switch and is no longer used (owner decision 2026-12-23). Notification signature check (squash-merged through PR #262 to `main` at `a7082de` on 2026-12-23; match-head `0bf9249`, main's tree equals the head's tree `848f3a3`; 99 of 99 checks green on that head; post-merge CI on `main` `a7082de` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): SUPCheckout checks the UPayments signature of a payment notification as extra protection. It never decides a payment, never rejects a notification and never answers 401; every payment is still confirmed by the authenticated status check. A signed notification can use three status checks a minute that unsigned ones cannot. The setup checks show the last valid signature and warn after three failures; they now read the settings the gateway uses before a switch, and a refused Secret Key is no longer reported as a wrong API key (`CHANGELOG.md`, "The signature of UPayments notifications"). Limit: no signed UPayments notification has ever been observed; the format follows the UPayments documentation. Local gates at `3e33501`: PHPUnit 2422 tests (7 skipped); `composer quality` rc 0; harnesses 60/60 by the CI rule; release_control 5/5; runtime tests on both order storages (SQLite). Security review approved after one fix round; the review of the combination with #261 approved. Package at the #262 merge (history): 166 files, SHA-256 `f5c226a0c42ecdd8d1a8135b1125477ece0fe0507a686cfe765d87acb91150fd`, from two byte-identical builds; release verification passed; not owner accepted. Second half of verified subscription renewals (A1-01; squash-merged through PR #263 to `main` at `b9b6f66` on 2026-12-23; match-head `0fa71bb`, main's tree equals the head's tree `b66b5cd`; 99 of 99 checks green on that head; post-merge CI on `main` `b9b6f66` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): built behind the closed gate. `can_verify_success()` stays a literal `false`; automatic recurring `VERIFIED_SUCCESS` remains FAIL-CLOSED; opening it is an owner decision with the conditions in its docblock, and no renewal request, renewal order or claim write happens today. After a charge the authenticated status is asked up to five times in 24 hours; only a captured, final and correctly bound answer pays the renewal order; everything unclear is held; the merchant can check again or close without a payment, and missing or wrong keys lose no renewal (`CHANGELOG.md`, "Automatic subscription renewals: how a charge ends, still switched off"). Limit: no renewal has ever been observed with UPayments. Also live for ordinary orders: after a key correction, follow-up runs go every five minutes until every waiting order was asked about once (before: ten orders, the rest up to six hours later). Local gates at `e91c08b`: PHPUnit 2811 tests (7 skipped); `composer quality` rc 0; harnesses 60/60 by the CI rule; release_control 5/5; runtime tests on both order storages (SQLite). Independent review approved after four fix rounds and a scoped check. The first CI run failed in one test (the runner has no mail server); the tests were fixed (`336bffd`), and the R4 job now runs one of its two passes on HPOS (`0fa71bb`). Package at the #263 merge (history): 169 files, SHA-256 `f7d29a76a3229842ec9d04baa8e2306b8df965623a63096525fee344d1f5eb7a`, from two byte-identical builds; release verification passed; not owner accepted. Dependency batch (squash-merged through PR #264 to `main` at `6ba23de1` on 2026-12-23; match-head `9e1b4674`, main's tree equals the head's tree `7ff973a8`; 99 of 99 checks green on that head; post-merge CI on `main` `6ba23de1` green across all 12 workflows; not owner accepted): supersedes Dependabot #258, #259 and #260: Base UI 1.10.0, lucide-react 1.94.0, `@wordpress/scripts` 38.0.1 with Stylelint 18, Playwright 1.66.1 and a React 19.3.1 test lane; the WordPress stubs stay 6.9.4, and Dependabot now ignores 6.9.5 and later. No plugin code changed. The new Chromium draws the high-contrast "Highlight" colour differently, so two visual baselines (focus and palette, forced colours) were renewed. Package at the #264 merge (history): 169 files, SHA-256 `82ac5828fa8c8c7909ad1524582f5c91af216b89757d8a86ec1d4946835c05a5`, from two byte-identical builds; release verification passed; not owner accepted. Crash fix (squash-merged through PR #265 to `main` at `c2fb06bb` on 2026-12-24; match-head `a931d7b5`, main's tree equals the head's tree `4fc0c17`; 99 of 99 checks green on that head; post-merge CI on `main` `c2fb06bb` green across all 12 workflows (one Compatibility cell rerun after a WP-CLI download answered HTTP 403); not owner accepted; publication remains NOT AUTHORIZED): when the server stops while a payment is saved, the payment is no longer lost, because what a payment needs is saved before anything it replaces is deleted: the kept track, the order ID and plan when a customer starts another payment, and queued checks that never ran (hourly check). An older bug is fixed too, no stop needed: when UPayments could not be reached at the notification of one payment and another payment of the order was then recorded, the first was never checked; a second real payment is now noted once, for a refund by the merchant. The order is now read from the database, not the object cache, once the order lock is held, and again after every capture. After waiting for UPayments (up to 15 seconds), SUPCheckout now reads the order again from the database before it changes it (`OrderLock::acquire()` drops the cached order). Before, a refund made in that time could be undone, a recorded payment replaced, or a customer who paid again sent to a new page for a paid order; `main` at `6ba23de1` and earlier had this fault. Runtime proof on real WooCommerce with a stop at every write on both order storages (SQLite), with a new step in the 20 Compatibility cells. Limits: `CHANGELOG.md`, "A second payment for the same order" and "A server that stops while a payment is being saved", and `PROVIDER-PAYMENT-LIFECYCLE.md`; no second real payment has been observed with UPayments. A payment SUPCheckout has asked UPayments about is always recorded, noted, or kept with a check scheduled, also when the customer starts another payment, changes the payment method or the total changes during the request. Limit: when the four extra checks are used up without a final answer on a cancelled order, a later capture is known only from a notification. Independent review found this fault and this gap before the merge and approved after its fix rounds. Local gates at `301d6a9d`: PHPUnit 3085 tests (7 skipped); `composer quality` rc 0; harnesses 60/60 by the CI rule; release_control 5/5. Package at the #265 merge (history): 169 files, SHA-256 `e43376bdbb07671e94f460d27ad13a4ee954bb247be8447549349ad4f1d8e812`, from two byte-identical builds from `main`; release verification passed; not owner accepted. It is the final package for the owner's staging test and live switch: it was sent on 2026-12-24 and changes only for a real bug found on staging; the staging result is awaited. Follow-up for final answers (branch `fix/final-answer-notes`; its PR is the task ledger; not in the final package; planned to be merged after the live switch; not owner accepted; publication remains NOT AUTHORIZED): a final answer that money has moved but not as a capture (Partially Captured, voided, refunded) always leaves one private note, also when the order changed while UPayments was asked; a result that is not settled yet (null, Processing, pending or unknown) on an earlier payment page is checked again within the usual limits even when UPayments flags it as final, because it can still be captured. Limit: a final flag with an unsettled result is from UPayments' documentation; it has not been observed. Local gates at `7819ac13`: PHPUnit 3123 tests (7 skipped); `composer quality` rc 0; harnesses 60/60 by the CI rule; release_control 5/5. The exact-head CI and the result of the last review are in the PR. Current development package: 169 files, SHA-256 `73d5ebb4599736380fd49fc18c80b40fe599c719a4252a480ba7d3d4a037a29d`, from two byte-identical builds; release verification passed; not owner accepted. Next, in order: the owner's staging test; the live switch; this follow-up merged; the WordPress.org package and checklist; branding and information architecture from the owner. Owner side (owner decision 2026-12-23): the final package for the staging test and the live switch; the `a0cb85e` package is no longer used. The live switch aims for 28 December and is due by 30 December 2026, before UPayments refuses unsigned requests on 2026-12-31 (Kuwait time). Owner staging verification of the hardened package — **DONE / OWNER-VERIFIED** (2026-10-24); evidence in `docs/project/evidence/OWNER-STAGING-VERIFICATION-HARDENED-2026-10-24.md`; the package is not owner accepted as a release. Current executable gate: **Revamp information architecture and branding from the owner (Sub-project 2+) — NEXT (owner input)**; Sub-project 2 admin screens follow the owner's information architecture and branding. Release gate (open): **external certification & release readiness**. Publication remains **NOT AUTHORIZED** (`publication_authorized: false`). Automatic recurring `VERIFIED_SUCCESS` remains FAIL-CLOSED.

No public GitHub Release or WordPress.org publication is authorized.

## Protected compatibility identities

Never mechanically/global-replace provider/payment/persisted identities. Protected until migrated by the approved takeover (Sub-project 0b, `src/Takeover/`, whose real-WordPress migration matrix is `.github/workflows/takeover-migration-matrix.yml`), with the legacy callback route `wc_upayments` permanent:

- gateway/payment method ID `upayments`;
- `woocommerce_upayments_settings`;
- Blocks / Store API identity `upayments`;
- callback route `wc_upayments`;
- `_upay_*` historical metadata;
- `UPayments_order_id` and related provider-order identities;
- `upayments_token_identity_secret_v2` and H12 provenance/scope/generation keys;
- `upay_process_subscriptions` and billing-attempt state;
- historical order payment-method identity;
- frozen Phase 9I migration identities;
- provider API field/path/schema terminology;
- public compatibility wrapper `getAPIUrlForRetreiveCards()`;
- normalized `whitelabled` compatibility shape.

The approved takeover is that migration contract: it copies (never moves) each identity to its `supcheckout` name through `Keys`, keeps every legacy name until Finalize, never rewrites historical order `payment_method`, and serves `wc_upayments` forever. Identities that `Keys` does not map stay protected unconditionally; the takeover never migrates them: provider API field, path and schema terminology; the public compatibility wrapper `getAPIUrlForRetreiveCards()`; the normalized `whitelabled` compatibility shape; and the frozen Phase 9I migration identities: the provenance values `legacy_compat` / `legacy_verified_capture`. The two Phase 9I ledger key names, `simplixpay_upayments_migration_v1` and `_simplixpay_upayments_migration_result_v1`, are mapped in `Keys` and are copied with their values unchanged. Changing an identity outside the takeover still requires an explicitly approved migration contract with old/new precedence, upgrade, rollback/failure semantics and regression evidence.

Fresh installs (WordPress.org readiness B3, `src/Takeover/FreshInstall.php`): the first boot of SUPCheckout on a site with no takeover-state record classifies the site once. A site with no legacy footprint records `finalized` with `fresh_install: true` and no cutover (nothing to roll back or finalize) and persists the `supcheckout` identities from the start: gateway/payment method and Blocks / Store API `supcheckout`, settings `woocommerce_supcheckout_settings`, callback route `supcheckout`, the `supcheckout_*` options, cron hooks and billing table, the `_supcheckout_*` meta and the `supcheckout_subscription` product type. The `wc_upayments` callback listener is still served there. Any legacy footprint (an official UPayments plugin directory, a legacy option, cron hook, table, meta family, `custom_type` term, Action Scheduler action, saved `upayments` token or `upayments` order) records the `idle` state the store always read as and keeps every protected identity above; a check that cannot answer records nothing and keeps the legacy names, with only a non-autoloaded 15-minute retry marker (`supcheckout_fresh_install_retry_at`), never a decision. The generic subscription-note product meta `_custom_field_id` is never mapped, copied or removed: legacy stores keep it, fresh stores write `_supcheckout_subscription_note`, and readers accept the other name only on subscription products.

## Main file

`supcheckout/supcheckout.php` is the main file since Sub-project 0a (owner decision 2026-10-16, pre-release). History: a header-less transitional `supcheckout/UPayments.php` shim (Task 2b) with `src/Bootstrap/BasenameMigration.php` moved pre-rename installs' active entry; the owner's staging, the only pre-rename install, moved in October 2026. The shim, the basename migration, their in-place update cells and their harness pins were removed in the WordPress.org readiness tranche (S2, owner ruling 2026-12-21); the package ships no file named `UPayments.php` and the release verifier refuses one. The pre-rename name stays recorded as `Identity::LEGACY_MAIN_FILE`, history only; the official UPayments plugin's own `UPayments.php` main file is unrelated and is still detected by `OfficialPluginConflict`.

## Permanent quality controls

Do not remove, skip, soften or blanket-ignore:

- `.github/workflows/quality-gates.yml`;
- `.github/workflows/compatibility-certification.yml`;
- `.github/workflows/ecosystem-certification.yml`;
- `.github/workflows/provider-sandbox-certification.yml`;
- `.github/workflows/release-artifact.yml`;
- `.github/workflows/wordpress-org-submission-check.yml`;
- `.github/workflows/takeover-migration-matrix.yml`;
- `.github/workflows/admin-ui-certification.yml`;
- CodeQL/security analysis;
- architecture harnesses;
- Quality Platform Q1-Q19 harnesses;
- security threat-model harness;
- Phase 0 / Phase 9I / Provider Lifecycle harnesses;
- H12 PHP and Blocks harnesses;
- SUPCheckout identity/namespace/frontend/residue/HTTP/provenance harnesses;
- real integration fixtures for activation, metadata, Blocks, HPOS, saved cards, subscriptions, multi-merchant, operations and upgrade compatibility;
- deterministic artifact builder/verifier/harness;
- official packaged Plugin Check;
- Admin UI token, contrast, build-contract, accessibility and visual-regression suites.

The H12 job must fail when required upstream quality/syntax prerequisites fail or skip. Compatibility headers and public claims require real runtime evidence; static/unit/H12 success alone cannot broaden support claims.

## Provider automation boundary

Automated provider traffic may use only explicitly documented public sandbox/test credentials or separately authorized repository test secrets. Never use production merchant credentials in CI. Routine provider certification stays bounded: do not add payment completion, polling loops, refunds, saved-card mutation or subscription auto-deduction merely to make CI look broader.

## Payment/security rules

- Evidence before claims.
- Characterize before changing behavior.
- Routing/request input is never financial truth.
- Charge initialization is not capture.
- Paid state requires authenticated provider status bound to the correct order/transaction/economics.
- Finalized WooCommerce order amount/currency is payment authority; provider `products[]` is descriptive.
- Fail closed on ambiguous payment/security identity.
- Never blindly retry non-idempotent Charge/refund/auto-deduct operations.
- Preserve H12 token/provenance contracts unless an approved migration supersedes them.
- Never expose merchant API secrets/bearer tokens, card data, customer/card tokens, provenance secrets, unnecessary PII or production database exports.
- Uninstall remains non-destructive by default.

## Public compatibility boundaries

Do not imply certification beyond `docs/COMPATIBILITY.md`.

External/manual unless separately proven: production merchant payment completion; real wallet/account/device completion; WPML/WCML/multilingual/multicurrency/RTL; broad browser/device/theme/accessibility; representative performance/load; penetration testing, PCI or legal/compliance attestation; live subscription auto-deduction; provider webhook signature verification against a real UPayments notification (the check exists as defense in depth; no signed notification has been observed).

Unsupported: automatic WooCommerce refunds; arbitrary marketplace multi-split beyond one additional merchant.

## Repository presentation rules

The root README is a public product landing page, not an internal certification ledger. Keep public copy concise and factual; put deep run/SHA evidence in project-control docs; centralize legal/provenance language in `NOTICE.md` / `UPSTREAM.md`; do not add unsupported badges/topics or stale screenshots.

## Change discipline

- Use the authorized dedicated branch for the current tranche; do not implement on `main`.
- Use TDD for production behavior/bug fixes: meaningful RED first, prove the RED, minimal GREEN, affected + permanent regressions, then exact-head recertification.
- Keep changes bounded; no drive-by payment refactors.
- Do not grow `supcheckout.php` with new responsibilities.
- Large compatibility-sensitive files are not refactored solely for aesthetics.
- Update living state docs when verified project truth changes.
- Preserve historical records instead of rewriting milestone facts.
- Do not create a new phase merely because documentation needs maintenance.
- R5 callback consolidation is complete under Option B / ADR-003; T3 characterization remains historical evidence and does not authorize further callback architecture churn.

## Merge and release discipline

External AI/bot output is evidence input, not authority. Before merging runtime/release-sensitive work require the exact head to satisfy at minimum:

- Quality/H12 green;
- Compatibility Gate green with all 20 runtime cells successful;
- Release Artifact including packaged + migration cells green;
- Admin UI Gate green (static, Windows drift, both browser cells, visual);
- bounded Provider Sandbox green when applicable;
- WordPress.org Submission Check green;
- CodeQL/security green;
- locked dependency audit where applicable;
- zero unresolved valid review threads;
- exact-head mergeability;
- squash-only merge;
- post-merge verification on `main`.

Documentation/presentation-only changes still require all workflows triggered by their paths. Do not fabricate runtime changes to force unrelated work.

If required verification fails:

`NOT APPROVED.`
`DO NOT MERGE.`
