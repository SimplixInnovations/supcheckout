# SUPCheckout for UPayments — Owner Handoff

**Purpose:** authoritative fresh-clone, local-acceptance and release-decision procedure
**Canonical GitHub repository:** `SimplixInnovations/supcheckout`
**Development version:** `0.1.0`
**Public publication:** **NOT AUTHORIZED**

This is a living operational procedure. Historical tranche detail belongs in the referenced plans/ADRs and Git history; current program coordinates are stated once below to avoid contradictory handoff prose.

## 1. Acceptance authority and current program coordinate

Owner technical acceptance is **ACCEPTED for Release Candidate 1** (`OWNER_TECHNICAL_ACCEPTANCE=RELEASE_CANDIDATE_1`, recorded 2026-10-07):

- source SHA: `8f2b8af5ec1ed8bc8bc5b69417455b1c680c0243` (PR #128 squash-merged main);
- package: `supcheckout-0.1.0.zip`;
- files: 62;
- SHA-256: `8ef8869421807d0370089c03a3766964274da44213cec3a2a9729119f30bc156`.

Historical Approach 3 (superseded by Release Candidate 1, `OWNER_TECHNICAL_ACCEPTANCE=APPROACH_3`): source `146d65a1c182630c1acc651cacafe30cff5f6b79`, 62 files / SHA-256 `0f9c4b6004b31c80b837bd1adca8cf0226abc67fc2c87d6bc3da937b1552d1dd`.

Historical Approach 2 (superseded): source `0c883d609906676966002eb022a82a9656eeacc5`, 51 files / SHA-256 `58eba75019416f39a09211c87e7ccbcbb635834fb20bc890e9efbd5fec859655`.

Approach 3 advanced through T3 at `a7a8bbfc3a1dc551127b7ead897c964e95c7cec9`. The completed post-T3 R0/R1/E1-E3 integration milestone was squash-merged through PR #108 to `main` at `d69377d3e26831270a00151025d24cc64be9d36b`; T2 `047cc86060efb97761d7a0cc4a3806f971ab6fe1` remains the last separately tracked runtime-bearing tranche before that milestone.

Current successor program: `external-certification-release-readiness`. R2 is **DONE / VERIFIED** (PR #110 head `5a4f83efa7bda0b5d6169811308800270c888d6c`, merged main `1c95bc9434784c705e98245f3f9d65f95f4de7ef`). R3 is **DONE / VERIFIED** (PR #112 head `de0162b4a1cca77c62f07290224b055902120c2a`, merged main `e1ad33819b5f4ec1e01c3feb6afd15e604f89b11`). R4 is **DONE / VERIFIED** (PR #114 head `1f48d0669af2a8e9fd9559a35568b6ce33ce4a6a`, merged main `10a33b4d10e7ec4e45ba5d7a01139ce0777bf382`). R5 is **DONE / VERIFIED** (PR #116 head `6fc225fc736da107de533ba8e19a12dc5c37227d`, merged main `50170ea7f0d17b792e133a70beee48da7e2b6326`; package 62 files SHA-256 `0f9c4b6004b31c80b837bd1adca8cf0226abc67fc2c87d6bc3da937b1552d1dd`). R6 is **DONE / VERIFIED** (PR #119 head `4eccf884f95fe510a478c243ecb32d039f9468a9`, merged main `3bd37c6a925ec724c7fbf8d8c0346fd7e21931cf`). The current executable gate is the revamp's hardening program (below); your Sub-project 0c staging review is done and recorded ([evidence](evidence/SUBPROJECT-0C-OWNER-STAGING-REVIEW-2026-10-22.md)); the release gate, external certification & release readiness, stays open. Publication remains NOT AUTHORIZED. For the narrower first public core one-time-payment scope, the provider-dependent contract is `PRODUCTION_AUTH_CONTRACT_FOR_CHARGE_AND_TRACK_ID_STATUS=RESOLVED_ACCOUNT_SCOPED_BEARER_ONLY` (2026-10-13, account-scoped, packages containing PR #138); saved-card/token and recurring contracts remain deferred feature gates.

Latest repository-executable E3 runtime checkpoint is `540b733c29656758f2392817649fc3d4a4db585d`; its deterministic 55-file candidate package SHA-256 is `01dbf672f9e18898a642a216b16fbf79dcc08511a617af9a8553d7341d87478c`.

At that E3 checkpoint, Quality/H12, the 20-cell Compatibility matrix and gate, Provider Sandbox, WordPress.org Submission Check, Release Artifact, the full repository-owned Ecosystem Certification matrix, delayed/combined/repeated Classic JS characterization and analytics-return characterization all passed. The historical default CodeQL JavaScript/TypeScript job did not reach a terminal verdict; do not rewrite that as success.

Release gate (open): **external certification & release readiness**. Release Candidate 1 owner acceptance recorded: `OWNER_TECHNICAL_ACCEPTANCE=RELEASE_CANDIDATE_1` at `8f2b8af5ec1ed8bc8bc5b69417455b1c680c0243` (package `8ef8869421807d0370089c03a3766964274da44213cec3a2a9729119f30bc156`), superseding Approach 3 (`146d65a1c182630c1acc651cacafe30cff5f6b79`). Publication remains NOT AUTHORIZED.

Current provider disposition after exhaustive first-party research:

- `PRODUCTION_AUTH_CONTRACT_FOR_CHARGE_AND_TRACK_ID_STATUS=RESOLVED_ACCOUNT_SCOPED_BEARER_ONLY` — resolved 2026-10-13 by the owner-run account probe in [`PRODUCTION-AUTH-ACCOUNT-PROBE.md`](PRODUCTION-AUTH-ACCOUNT-PROBE.md) ([evidence](evidence/PRODUCTION-AUTH-ACCOUNT-PROBE-2026-10-13.md)), scoped to the release merchant account and packages containing PR #138. Release Candidate 1, and every package before PR #138, sends a non-white-label Charge that this production account rejects (HTTP 422, `paymentGateway.src` missing), so it must not be released.
- saved-card/token persistence: FUTURE FEATURE GATE.
- auto-deduct capture/cycle identity: FUTURE RECURRING GATE.
- webhook signature mechanics: FUTURE DEFENSE-IN-DEPTH (built as defense in depth since 2026-12-23; no signed UPayments notification has been observed).
- sandbox credential-family migration: FUTURE TEST-INFRASTRUCTURE GATE.
- automatic recurring `VERIFIED_SUCCESS`: FAIL-CLOSED / UNREACHABLE.
- publication: NOT AUTHORIZED.

See `docs/project/evidence/UPAYMENTS-PUBLIC-CONTRACT-RESEARCH-2026-09-27.md` and `docs/project/UPAYMENTS-PROVIDER-CONTACT-DRAFT.md`.


Release Candidate 1 is the current owner-accepted technical baseline; Approach 3 is historical. Publication remains NOT AUTHORIZED. Unresolved provider contracts remain uncertified.

Active engineering program (reconciled 2026-12-21): the SUPCheckout revamp (`docs/superpowers/specs/2026-10-16-supcheckout-revamp-design.md`). Sub-project 0a clean core is **DONE / VERIFIED** and staging-rehearsed ([evidence](evidence/SUBPROJECT-0A-CLEAN-CORE-2026-10-17.md)). Sub-project 0b takeover engine Tasks 1–12 are merged (PRs #173–#184 except #178) and the Takeover Migration Matrix is green on `main` at `86c65ba73bd8cc7adba18dea47b46b7dcd8ac41b`. The 0b takeover staging rehearsal PASSED on 2026-10-18 ([evidence](evidence/TAKEOVER-REHEARSAL-2026-10-18.md)). Sub-project 0c, the onboarding backend (services + admin-only `supcheckout/v1` REST API, no UI; the wizard moves to Sub-project 2), is engineering-complete and merged through PR #194 ([evidence](evidence/SUBPROJECT-0C-ONBOARDING-BACKEND-2026-10-19.md)). Sub-project 0c owner staging review — **DONE / OWNER-VERIFIED** (2026-10-22): you ran it on the My Organic World staging copy; all seven setup checks passed (the optional sandbox test payment is deferred to the setup screen), WCML per-currency checkout visibility passed, and a sandbox AED card order completed as Processing with Payment Status CAPTURED. The automatic LiteSpeed purge is covered by the real-plugin CI cell; confirming it on the live store's real takeover is on your manual test list ([evidence](evidence/SUBPROJECT-0C-OWNER-STAGING-REVIEW-2026-10-22.md)). Sub-project 1 design-token system and admin component library — **DONE / VERIFIED** (PRs #195–#197, #199, #200, #202–#209 and #211; package 224 files, not owner accepted; [evidence](evidence/SUBPROJECT-1-DESIGN-SYSTEM-2026-10-21.md), including your manual test list: NVDA/VoiceOver, real Windows High Contrast, Safari, Firefox and mobile, and a real Arabic copy review). Owner decision 2026-10-20: functionality, security and performance are verified before the revamp's information architecture and branding.

Hardening program (repository-executable fix loop) — **DONE / VERIFIED** (2026-10-23). [Evidence](evidence/HARDENING-PROGRAM-2026-10-23.md).
- **Audit:** six audits, then a fix loop shipped as #215, batch 1 #221, batch 2 #222, batch 3 #223, batch 4 #226 (`hardening/batch-4`, merged `eed5bbd`) and batches 5 and 6 (`hardening/batch-5`, #228, merged `9837386` from exact head `2769200` with 97/97 checks green).
- **Batch 4:** the last fixable residuals: A1-03 note dedupe, note-lock token release, N-2, N-3, M-5 rest, O4 copy, A2-02 revised (https-only live links, with an `*.upayments.com` http to https upgrade), H12-META, AS-1 and the Subscription test-isolation fix. H12-META was a real WooCommerce meta-read defect: the historical order-meta read assumed index 0 and called a `WC_Meta_Data::get_value()` that WooCommerce lacks, so on real stores save-card, selected-card and subscription checkout failed closed at the persistence readback and Phase 9I could not run; batch 4 fixes it. A6-06 (PHPStan stubs) stayed tooling backlog until batch 6.
- **Batches 5 and 6:** batch 5 fixes the safe "left on purpose" items (owner instruction 2026-10-25): A1-11 (paid orders go to Processing on a fresh install; a stored setting keeps its value), A4-05 rest (RTL-safe Classic and Blocks checkout UI with logical properties), A4-08 (the product subscription opt-out follows the WPML original) and U2 N-1 (the sweep unschedules a lost reconcile event, so the bounded checks resume); A6-08 is closed by design. Batch 6 fixes A6-06: PHPStan analyses all of `src/` at level 5 against the official WordPress 6.9 and WooCommerce 10.8 stubs, with no baseline (89 errors to 0, runtime-neutral). The remaining recorded items are closed by design or wait on provider answers (subscriptions stay gated by A1-01).
- **Your decision 2026-10-22 ("Block auto-charges"):** no automatic renewal charge is sent until its success can be verified.
- **Package:** 233 files, SHA-256 `f16aeecbc19642324573bc6e174414d6776c16ac07a0955d0fd2d7b2e27d7ba9` at the batches 5 and 6 head (not owner accepted; historical since the 2026-12 maintenance). The batch 4 package `2a8e1aba7e056151a5995c9147eccfd2700efe866ac7b8c36ed87f2b17def6db` and the owner-verified batch 3 package `f86744833a196a6eef7bcff5f79bd179face94dd0ad42b7f90bb5c6d091502d8` are historical.

Owner staging verification of the hardened package — **DONE / OWNER-VERIFIED** (2026-10-24). [Evidence](evidence/OWNER-STAGING-VERIFICATION-HARDENED-2026-10-24.md). Verified package: 233 files, SHA-256 `f86744833a196a6eef7bcff5f79bd179face94dd0ad42b7f90bb5c6d091502d8` (batch 3, now historical; not owner accepted).

Maintenance 2026-12 (`maintenance/2026-12`, not owner accepted): the dependency and audit updates, and WordPress 6.9.12, 7.0.9, 7.1.5 and 7.2 and WooCommerce 11.4 certified (`WC tested up to: 11.4`; `Tested up to` declared in `readme.txt` only, as WordPress.org Plugin Check now requires). Its package was 233 files; it merged as `b02b585` (#238).

UPayments request signing (squash-merged through PR #248 to `main` at `2405364` on 2026-12-21; match-head `e809255`, main's tree equals the head's tree `c34b646`; post-merge CI on `main` `2405364` green across all 12 workflows; not owner accepted): every UPayments API request is signed with HMAC-SHA256 using the merchant Secret Key (HMAC), a new write-only gateway setting; UPayments production rejects unsigned requests from 2026-12-31 (Kuwait time). With no Secret Key, SUPCheckout sends no request and fails closed. Its package at the merge was 236 files, SHA-256 `5c77291b8aec51588e5133e393edcb7d561a24cae4d423a3894a50a73cdce115`. The final package is the crash-fix package of #265: 169 files, SHA-256 `e43376bdbb07671e94f460d27ad13a4ee954bb247be8447549349ad4f1d8e812`. The current development package is the follow-up package for final answers: 169 files, SHA-256 `73d5ebb4599736380fd49fc18c80b40fe599c719a4252a480ba7d3d4a037a29d` (`RELEASE-ENGINEERING.md`). A fresh owner technical acceptance must name the current `main` package.

WordPress.org readiness tranche (squash-merged through PR #250 to `main` at `1c41845` on 2026-12-22; match-head `b8a76a3`, main's tree equals the head's tree `c1a0404`; all 98 checks green on that head; post-merge CI on `main` `1c41845` green across all 12 workflows (one release cell rerun after a failed WooCommerce download); not owner accepted; publication remains NOT AUTHORIZED): Task 1, takeover directory compliance: SUPCheckout never programmatically activates the official UPayments plugin (the ReactivationGuard and the REST/CLI deactivate/reactivate consents are removed; those flags are accepted and ignored), Finalize is report-only for the official plugin's own data, multisite sitemeta is read, the update-checker names belong to the official plugin only when they carry a version suffix (R1), and the official 3.2.6 matrix seed was added. Task 2, own names on fresh installs (B3): a store with no legacy footprint records takeover state finalized + fresh_install, so `Keys` gives `supcheckout` names (gateway/payment method/Blocks `supcheckout`, `woocommerce_supcheckout_settings`, the supcheckout route/options/cron/table, `_supcheckout_*` meta, product type `supcheckout_subscription`); any legacy signal leaves it idle; unknown records a 15-minute retry marker and no decision; `wc_upayments` is served forever; historical order `payment_method` is never rewritten; `custom_type` and `_custom_field_id` stay on legacy-data stores; I-6: the callback refuses track IDs outside `StatusVerifier::TRACK_ID_PATTERN`. Task 3, directory compliance: readme External services; LICENSE MIT plus the upstream MIT notice, and Credits; the `UPayments.php` shim and `BasenameMigration` removed; headers `Requires Plugins: woocommerce` and `Contributors: simplixinnovations`; request input sanitized and SQL prepared; the unwired admin bundle left out of the package (S6); the currentness check reads four-part versions and `-a.N` tags, with GitHub auth; a WordPress privacy exporter/eraser for UPayments tokens; the staging sanitizer removes customer tokens and the identity secrets; lucide-react 1.88.0 with the 16 visual baselines regenerated; a new Release Artifact job, `packaged-fresh-install`. Local gates at `146dc6a`: PHPUnit 1717 tests, 0 failures; `composer quality` rc 0; 60/60 harnesses; npm quality 44 suites / 489 tests; `npm run audit:full` PASS. Integration, Compatibility, takeover matrix, Admin UI browser/visual, Plugin Check and CodeQL are CI-only; all 98 checks were green on the PR's head `b8a76a3`. Package at the #250 merge (history): 149 files (down from 236, because `assets/admin` is excluded and the shim is gone), SHA-256 `0d4e2b32a06c3a50cde7c5feac5b3b17891311a2bd28b27d2380738cfd77d416`, from two byte-identical builds; not owner accepted. Next after that tranche, in order: (1) non-terminal provider result handling (characterize first; done in PR #252); (2) webhook signature verification once a stable documented contract exists (since built as defense in depth, below); (3) A1-01 verified renewals (opening the gate is an owner decision); (4) A1-08 token capture only when exactly one new card appears; (5) Q3/Q4/Q7 documented as fail-closed limits; (6) the WordPress.org submission package and checklist (slug `supcheckout`, under the simplixinnovations account; the owner uploads). The owner gate for revamp IA/branding (Sub-project 2+) stays last. Dependabot #246 and #247 were held under the release-age policy of that time (14 days; 3 days since the owner decision of 2026-12-23) and are superseded by `maintenance/audit-2026-12-22`, which keeps the WordPress stubs at the plugin floor; #249 (lucide) was superseded by this branch.

Long UPayments payment links (squash-merged through PR #251 to `main` at `5bb8683`; post-merge CI on `main` `5bb8683` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): payment links returned by UPayments are accepted up to 2048 characters (was 250; the documented white-label links are longer); an accepted Charge without a usable link is recorded on the order without replacing an earlier attempt, with a private order note. The evidence is UPayments documentation examples, our code and unit tests; it has not been observed on a real account. Hosted-page stores were not affected. Package at the #251 merge (history): 149 files, SHA-256 `6db6fa7095bc5eaa0ad5f24d913279781756172e0fb75297812f16459e3a8e49`, from two byte-identical builds; not owner accepted. UPayments results that are not final (squash-merged through PR #252 to `main` at `b36a8cb`; post-merge CI on `main` `b36a8cb` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): a decline or cancellation that UPayments has not marked as final is checked again, and a final result is never replaced by an older answer that is not final (`CHANGELOG.md`, "Payments: results UPayments has not marked as final"). The CI test environment also retries the WordPress and WooCommerce downloads (up to 3 tries; versions are still asserted). Local gates at `d438655`: PHPUnit 1737 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; npm quality passes. Package at the #252 merge (history): 150 files, SHA-256 `44309ab6570efea9658858296f961c5b2ccb29c3466985246277db357f9f6e2b`, from two byte-identical builds; not owner accepted. Payments whose notification and return never arrived (squash-merged through PR #253 to `main` at `0b1b790`; post-merge CI on `main` `0b1b790` green across all 12 workflows (one ecosystem cell rerun after WordPress.org answered a download with HTTP 502); not owner accepted; publication remains NOT AUTHORIZED): when neither the UPayments notification nor the customer's return arrives, SUPCheckout asks UPayments which track the payment session has and checks it with the authenticated status check; the lookup's answer never decides a payment (`CHANGELOG.md`, "Payments whose notification and return never arrived"). Evidence limit: a session lookup that finds a paid payment has never been observed; UPayments only documents it. Local gates at `f8e225a`: PHPUnit 1848 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; independent review and two scoped re-reviews approved. Package at the #253 merge (history): 151 files, SHA-256 `726ff62a774a15ec2c35a1d160cd94c1d8a9b244ebe6005fe2f1f189c47e1617`, from two byte-identical builds; not owner accepted. The renewal card of a subscription bought with a new card, and the complete Arabic translation (squash-merged through PR #254 to `main` at `e744a08`; match-head `ddb0d15`, main's tree equals the head's tree `e60b9bf`; post-merge CI on `main` `e744a08` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): the UPayments card token is stored as the renewal card only when exactly one new card appears, otherwise the subscription is paused and shown as "Card needed", and all 373 texts have Arabic, machine-drafted, with the owner's review pending (`CHANGELOG.md`, "The renewal card of a subscription bought with a new card (A1-08)" and "Arabic"). Owner decisions (2026-12-22): that exactly-one-new-card rule; the automatic-renewal gate stays closed and automatic recurring `VERIFIED_SUCCESS` remains FAIL-CLOSED. Evidence limit: nothing here has been observed with UPayments (when a new card appears in the list, whether card tokens stay the same). Local gates at `2e36ae3`: PHPUnit 1990 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; independent review and two scoped re-reviews approved. Package at the #254 merge (history): 154 files, SHA-256 `c62eab4904eb1b92c54773e9ff02df20112a0d8128ff7adbcd5dfc7af72122cb`, from two byte-identical builds; release verification passed; not owner accepted; it was the package the owner was testing on staging before the live switch, until the #256 package replaced it. Rollback safety (squash-merged through PR #256 to `main` at `95d6930` on 2026-12-22; match-head `fae76dc`, main's tree equals the head's tree `753fd4d`; all 98 checks green on that head; post-merge CI on `main` `95d6930` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): a rollback names an order it cannot save, records payments on it, and never drops an unproven value (`CHANGELOG.md`, "A rollback that meets an order it cannot save"). It was the intended version for the owner's live switch until the package with the kept-notification fix (PR #261) replaced it. Local gates at `a429eea`: PHPUnit 2020 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5. Independent review approved at `a429eea` after one fix round (624 comparison runs against main, 115 kills each with a completed rerun, the order storage proven for every run). Accepted limit: a retry count, last attempt date or last failure reason that the official plugin deletes while that order's clean-up is open can come back; it never leads to a second charge. Package at the #256 merge (history): 156 files, SHA-256 `47a8a9fe824d6ca49cff47398c2c1f34d8997a683a208b5294094c1e104d2fd1`, from two byte-identical builds; release verification passed; not owner accepted; it was sent to the owner for the staging test before the live switch and replaced the `e744a08` package there; the #261 package replaced it. Groundwork for verified subscription renewals (A1-01, first half; squash-merged through PR #255 to `main` at `d96e7f4` on 2026-12-22; match-head `7f28021`, main's tree equals the head's tree `e13bd85`; 98/98 checks green on that head; post-merge CI on `main` `d96e7f4` green except the Admin UI dependency audit, which failed on development-only advisories published after the PR was tested and which #257 fixed; not owner accepted; publication remains NOT AUTHORIZED): renewal orders, one request per billing cycle and held cycles are built behind the closed gate (`CHANGELOG.md`, "Automatic subscription renewals: groundwork, still switched off"). Automatic renewals stay blocked (`can_verify_success()` is a literal `false`; automatic recurring `VERIFIED_SUCCESS` remains FAIL-CLOSED; opening it is an owner decision with the conditions in its docblock), and no request, renewal order or claim write happens today. With the merge, the clean-up saves the record of a billing difference and reads it back before it removes a copy; without that proof the order keeps both copies, is named and stays held. The two protections the rollback review found without a test now have one each. Local gates at `7b0b83b`: PHPUnit 2218 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; four renewals runtime tests and the rollback test on both order storages (SQLite). Independent review, with four scoped re-reviews, approved before the merge; the review of the merge approved. Package at the #255 merge (history): 162 files, SHA-256 `2ee2994bb22b588f194342be566e08b013973f8dad623698e8c4e875ed4760bc`, from two byte-identical builds; release verification passed; not owner accepted. Dependency change (squash-merged through PR #257 to `main` at `0385332` on 2026-12-22 (UTC); tree equal to the head `3df74f9`; 98/98 checks): the release-age rule is 3 days instead of 14 (owner decision 2026-12-23); setup-php 2.41.0, PHPUnit 13.5.4, PHPStan 2.4.0; the WordPress stubs stay 6.9.4; it supersedes #246 and #247 (both closed). Package bytes unchanged (same 162 files and SHA-256). Post-merge CI on `main` `0385332`: 11 of 12 workflows green; Admin UI failed only on one more development-only domutils advisory (GHSA-67qx-9g9r-35qr, published the same evening), which #261 allow-listed. Kept notifications (squash-merged through PR #261 to `main` at `a0cb85e` on 2026-12-23; match-head `8d60aa0`, main's tree equals the head's tree `85dea1c`; 99 of 99 checks green on that head, including the live switch path on MySQL with the real official 3.1.1; post-merge CI on `main` `a0cb85e` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): while no Secret Key (HMAC) or a wrong key was saved, UPayments could not be asked about a payment; the notification was kept, but the hourly check counted the order as checked for six hours and WooCommerce could cancel a paid order. Now such a check does not count, one refused signature ends the run, one check follows a real key or mode change after about a minute, and WooCommerce does not cancel an order whose kept notification could not be checked, for up to 48 hours, with one private note (`CHANGELOG.md`, "Payments whose notification came while the API key or the Secret Key was missing or wrong"). Paid state still comes only from the authenticated status answer. A new takeover matrix job covers the switch from the official 3.1.1 without a Secret Key. Limits: a 403, a sandbox 404 in the wrong mode, a long 5xx outage, a crash at one point with a wrong key. Local gates at `c466158`: PHPUnit 2295 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; real WooCommerce on both order storages (SQLite). Independent review: changes requested once, fixed, and the scoped re-review approved. Package at the #261 merge (history): 164 files, SHA-256 `22d0e912daf8f2d6efa817cf2eebe4c14767fed7e564031eb0c21680e0824f5f`, from two byte-identical builds, rebuilt twice from `main` with the same result; release verification passed; not owner accepted; it was sent to the owner for the staging test and the live switch and is no longer used (owner decision 2026-12-23). Notification signature check (squash-merged through PR #262 to `main` at `a7082de` on 2026-12-23; match-head `0bf9249`, main's tree equals the head's tree `848f3a3`; 99 of 99 checks green on that head; post-merge CI on `main` `a7082de` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): SUPCheckout checks the UPayments signature of a payment notification as extra protection. It never decides a payment, never rejects a notification and never answers 401; every payment is still confirmed by the authenticated status check. A signed notification can use three status checks a minute that unsigned ones cannot. The setup checks show the last valid signature and warn after three failures; they now read the settings the gateway uses before a switch, and a refused Secret Key is no longer reported as a wrong API key (`CHANGELOG.md`, "The signature of UPayments notifications"). Limit: no signed UPayments notification has ever been observed; the format follows the UPayments documentation. Local gates at `3e33501`: PHPUnit 2422 tests (7 skipped); `composer quality` rc 0; harnesses 60/60 by the CI rule; release_control 5/5; runtime tests on both order storages (SQLite). Security review approved after one fix round; the review of the combination with #261 approved. Package at the #262 merge (history): 166 files, SHA-256 `f5c226a0c42ecdd8d1a8135b1125477ece0fe0507a686cfe765d87acb91150fd`, from two byte-identical builds; release verification passed; not owner accepted. Second half of verified subscription renewals (A1-01; squash-merged through PR #263 to `main` at `b9b6f66` on 2026-12-23; match-head `0fa71bb`, main's tree equals the head's tree `b66b5cd`; 99 of 99 checks green on that head; post-merge CI on `main` `b9b6f66` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): built behind the closed gate. `can_verify_success()` stays a literal `false`; automatic recurring `VERIFIED_SUCCESS` remains FAIL-CLOSED; opening it is an owner decision with the conditions in its docblock, and no renewal request, renewal order or claim write happens today. After a charge the authenticated status is asked up to five times in 24 hours; only a captured, final and correctly bound answer pays the renewal order; everything unclear is held; the merchant can check again or close without a payment, and missing or wrong keys lose no renewal (`CHANGELOG.md`, "Automatic subscription renewals: how a charge ends, still switched off"). Limit: no renewal has ever been observed with UPayments. Also live for ordinary orders: after a key correction, follow-up runs go every five minutes until every waiting order was asked about once (before: ten orders, the rest up to six hours later). Local gates at `e91c08b`: PHPUnit 2811 tests (7 skipped); `composer quality` rc 0; harnesses 60/60 by the CI rule; release_control 5/5; runtime tests on both order storages (SQLite). Independent review approved after four fix rounds and a scoped check. The first CI run failed in one test (the runner has no mail server); the tests were fixed (`336bffd`), and the R4 job now runs one of its two passes on HPOS (`0fa71bb`). Package at the #263 merge (history): 169 files, SHA-256 `f7d29a76a3229842ec9d04baa8e2306b8df965623a63096525fee344d1f5eb7a`, from two byte-identical builds; release verification passed; not owner accepted. Dependency batch (squash-merged through PR #264 to `main` at `6ba23de1` on 2026-12-23; match-head `9e1b4674`, main's tree equals the head's tree `7ff973a8`; 99 of 99 checks green on that head; post-merge CI on `main` `6ba23de1` green across all 12 workflows; not owner accepted): supersedes Dependabot #258, #259 and #260: Base UI 1.10.0, lucide-react 1.94.0, `@wordpress/scripts` 38.0.1 with Stylelint 18, Playwright 1.66.1 and a React 19.3.1 test lane; the WordPress stubs stay 6.9.4, and Dependabot now ignores 6.9.5 and later. No plugin code changed. The new Chromium draws the high-contrast "Highlight" colour differently, so two visual baselines (focus and palette, forced colours) were renewed. Package at the #264 merge (history): 169 files, SHA-256 `82ac5828fa8c8c7909ad1524582f5c91af216b89757d8a86ec1d4946835c05a5`, from two byte-identical builds; release verification passed; not owner accepted. Crash fix (squash-merged through PR #265 to `main` at `c2fb06bb` on 2026-12-24; match-head `a931d7b5`, main's tree equals the head's tree `4fc0c17`; 99 of 99 checks green on that head; post-merge CI on `main` `c2fb06bb` green across all 12 workflows (one Compatibility cell rerun after a WP-CLI download answered HTTP 403); not owner accepted; publication remains NOT AUTHORIZED): when the server stops while a payment is saved, the payment is no longer lost, because what a payment needs is saved before anything it replaces is deleted: the kept track, the order ID and plan when a customer starts another payment, and queued checks that never ran (hourly check). An older bug is fixed too, no stop needed: when UPayments could not be reached at the notification of one payment and another payment of the order was then recorded, the first was never checked; a second real payment is now noted once, for a refund by the merchant. The order is now read from the database, not the object cache, once the order lock is held, and again after every capture. After waiting for UPayments (up to 15 seconds), SUPCheckout now reads the order again from the database before it changes it (`OrderLock::acquire()` drops the cached order). Before, a refund made in that time could be undone, a recorded payment replaced, or a customer who paid again sent to a new page for a paid order; `main` at `6ba23de1` and earlier had this fault. Runtime proof on real WooCommerce with a stop at every write on both order storages (SQLite), with a new step in the 20 Compatibility cells. Limits: `CHANGELOG.md`, "A second payment for the same order" and "A server that stops while a payment is being saved", and `PROVIDER-PAYMENT-LIFECYCLE.md`; no second real payment has been observed with UPayments. A payment SUPCheckout has asked UPayments about is always recorded, noted, or kept with a check scheduled, also when the customer starts another payment, changes the payment method or the total changes during the request. Limit: when the four extra checks are used up without a final answer on a cancelled order, a later capture is known only from a notification. Independent review found this fault and this gap before the merge and approved after its fix rounds. Local gates at `301d6a9d`: PHPUnit 3085 tests (7 skipped); `composer quality` rc 0; harnesses 60/60 by the CI rule; release_control 5/5. Package at the #265 merge (history): 169 files, SHA-256 `e43376bdbb07671e94f460d27ad13a4ee954bb247be8447549349ad4f1d8e812`, from two byte-identical builds from `main`; release verification passed; not owner accepted. It is the final package for the owner's staging test and live switch: it was sent on 2026-12-24 and changes only for a real bug found on staging; the staging result is awaited. Follow-up for final answers (branch `fix/final-answer-notes`; its PR is the task ledger; not in the final package; planned to be merged after the live switch; not owner accepted; publication remains NOT AUTHORIZED): a final answer that money has moved but not as a capture (Partially Captured, voided, refunded) always leaves one private note, also when the order changed while UPayments was asked; a result that is not settled yet (null, Processing, pending or unknown) on an earlier payment page is checked again within the usual limits even when UPayments flags it as final, because it can still be captured. Limit: a final flag with an unsettled result is from UPayments' documentation; it has not been observed. Local gates at `7819ac13`: PHPUnit 3123 tests (7 skipped); `composer quality` rc 0; harnesses 60/60 by the CI rule; release_control 5/5. The exact-head CI and the result of the last review are in the PR. Current development package: 169 files, SHA-256 `73d5ebb4599736380fd49fc18c80b40fe599c719a4252a480ba7d3d4a037a29d`, from two byte-identical builds; release verification passed; not owner accepted. Next, in order: the owner's staging test; the live switch; this follow-up merged; the WordPress.org package and checklist; branding and information architecture from the owner. Owner side (owner decision 2026-12-23): the final package for the staging test and the live switch; the `a0cb85e` package is no longer used. The live switch aims for 28 December and is due by 30 December 2026, before UPayments refuses unsigned requests on 2026-12-31 (Kuwait time).

Current executable gate: **Revamp information architecture and branding from the owner (Sub-project 2+) — NEXT (owner input)**. Share the information architecture and branding when ready. Still owner-side and not blocking:
- do a native Arabic review of the bundled translations;
- check the LiteSpeed/Cloudflare purge at the live cutover;
- send the UPayments support questions (reduced and reworded 2026-10-28);
- once UPayments enables white-label on your account, check save-card, selected-card and subscription checkout on staging with the current package (H12-META, fixed in batch 4).

Sub-project 2 admin screens begin only after the owner shares the information architecture and branding. Details: `PROJECT-STATUS.md` "Revamp program".

## 2. Golden identity

Human-facing product: **SUPCheckout for UPayments**

Technical contracts:

- slug/text domain: `supcheckout`;
- namespace: `Simplixi\SUPCheckout`;
- package root: `supcheckout/`;
- main file: `supcheckout/supcheckout.php` (the transitional `supcheckout/UPayments.php` shim is removed, WordPress.org readiness S2: a pre-rename install that takes the package ends deactivated with data unchanged, and one activation recovers it);
- gateway/payment/Blocks ID: `upayments` on an existing store (`supcheckout` after it runs the takeover's cutover); `supcheckout` from the start on a fresh install (a store with no legacy footprint, WordPress.org readiness B3);
- callback: `wc_upayments` (served permanently on every store; the takeover and fresh installs add the `supcheckout` route).

Do not mechanically rename persisted/provider IDs, `_upay_*` metadata, `UPayments_order_id`, token/provenance state, subscription/billing-attempt state, historical payment-method values, frozen Phase 9I IDs, `getAPIUrlForRetreiveCards()` or `whitelabled`.

## 3. Fresh local bootstrap

Start from a new destination. Do not copy an older `.git`, `vendor/`, `dist/`, caches or worktree metadata.

```bash
git clone https://github.com/SimplixInnovations/supcheckout.git supcheckout
cd supcheckout
git fetch --prune --tags origin
git remote -v
git branch --show-current
git branch -r
git status --short
git rev-parse HEAD
git rev-parse origin/main
git worktree list
git stash list
```

At a final acceptance/release boundary:

- `origin` must be the canonical repository;
- branch must be `main`;
- `HEAD == origin/main`;
- working tree must be clean;
- no unintended worktree/stash/feature branch may remain.

Between bounded engineering tranches, the expected clean state is `main` only, with no feature worktree, stash, feature branch or open PR. A future tranche may create a bounded branch/PR and must return to this clean state after merge.

## 4. Toolchain preflight

Verify:

```bash
git --version
bash --version
php -v
composer --version
node --version
npm --version
wp --info
python3 --version
```

On Windows, use Git for Windows Bash for the acceptance checkout when the worktree is a Windows Git worktree. Do not globally reconfigure Python merely for this project.

## 5. Independent local acceptance

Use a disposable detached worktree from the exact final `origin/main`:

```bash
SOURCE_REPO="$(git rev-parse --show-toplevel)"
ACCEPTANCE_DIR="${SOURCE_REPO}/../supcheckout-owner-acceptance"
test ! -e "$ACCEPTANCE_DIR"
git worktree add --detach "$ACCEPTANCE_DIR" origin/main
cd "$ACCEPTANCE_DIR"
git status --short
git rev-parse HEAD
git rev-parse origin/main
```

Required: clean status and identical SHAs.

Install and run the locked quality stack:

```bash
composer install --no-interaction --prefer-dist
composer validate --strict
composer audit --locked
composer quality
```

Any unexplained failure, warning, first-party deprecation or notice blocks acceptance.

Run the high-value standalone contracts required by `AGENTS.md`, including identity/namespace/frontend/residue, WordPress.org runtime/submission, HTTP transport, provenance DB-failure, H12 PHP and H12 Blocks harnesses.

## 6. Deterministic artifact acceptance

```bash
rm -rf dist
bash scripts/build-release.sh dist
bash scripts/verify-release.sh dist/supcheckout-0.1.0.zip
sha256sum dist/supcheckout-0.1.0.zip
cat dist/supcheckout-0.1.0.zip.sha256
```

Required:

- build and verifier succeed;
- checksum matches the sidecar;
- Linux/Windows/canonical artifacts for one exact Git tree are byte-identical;
- package has one `supcheckout/` root;
- package contains `supcheckout/supcheckout.php` and `readme.txt`, and no file named `UPayments.php` (S2) and no `assets/admin/` (S6);
- development/tests/CI/docs/tooling/secrets/local artifacts are absent.

Install only into disposable/staging WordPress first.

## 7. Merchant-facing acceptance

### Identity/settings

Verify one plugin entry, correct display name, retained physical bootstrap, settings save/reload, masked credentials, enabled/disabled behavior and no secret leakage.

### Classic checkout

Verify gateway ID `upayments`, enabled payment methods, fail-closed unavailable methods, successful sandbox initialization, decline/cancel unpaid semantics, authenticated callback truth and correct order/transaction binding.

### Cart/Checkout Blocks

Verify registration, reactive availability, selection, no duplicate registration, no console errors and fail-closed unavailable state.

### Storage

Where safe, test both legacy order storage and HPOS through normal WooCommerce CRUD.

### Saved cards/tokens

Use only test identities. Verify ownership/provenance/scope, opaque browser handles, explicit selected-card authority and no cross-user leakage.

### Subscription boundary

Do not execute live non-idempotent renewal merely to obtain a green acceptance result. Verify pre-dispatch eligibility and the current R3/R4 evidence honestly. No first-card fallback is an acceptable final state.

### Economics

WooCommerce finalized amount/currency is authoritative. Exercise zero-total, coupons, fees, shipping, tax/VAT and supported product composition. `products[]` is descriptive only.

### UI/assets/accessibility smoke

Verify icons/assets, keyboard operability, label/live-region integrity, no obvious focus/contrast regression and no unrelated global asset pollution. Full accessibility certification remains separate evidence.

## 8. GitHub/repository verification

Before final acceptance or release decision verify live:

- default branch `main`;
- intended branch topology only;
- no unintended open PRs/issues;
- no public tags/releases before authorization;
- squash-only merge / linear history;
- review-thread resolution;
- deletion/non-fast-forward protection;
- no bypass actors;
- required checks `Governance`, `H12 Regression Harness`, `Compatibility Gate`, `Release Gate`, `Admin UI Gate`;
- exact-head CodeQL/security, Provider Sandbox, WordPress.org Submission Check and deterministic artifact evidence.

A successful check from an ancestor SHA is never substituted for final exact-head evidence.

## 9. Remaining Approach 3 program

Release gate (open): **external certification & release readiness**. Release Candidate 1 owner acceptance recorded: `OWNER_TECHNICAL_ACCEPTANCE=RELEASE_CANDIDATE_1` at `8f2b8af5ec1ed8bc8bc5b69417455b1c680c0243` (package `8ef8869421807d0370089c03a3766964274da44213cec3a2a9729119f30bc156`), superseding Approach 3 (`146d65a1c182630c1acc651cacafe30cff5f6b79`). Publication remains NOT AUTHORIZED.

Then:

1. R3 subscription safety redesign — DONE / VERIFIED;
2. R4 due-work scalability/observability — DONE / VERIFIED;
3. R5 callback lifecycle consolidation — DONE / VERIFIED under Option B / ADR-003;
4. R6 immutable exact-head release qualification and fresh owner re-acceptance.

Paid/licensed themes/plugins, CDN/server modes, broad browser/device evidence, production merchant payment completion, wallets, multilingual/RTL, representative load, penetration/PCI/legal and live subscription mutation remain external/manual until actually proven.

## 10. Release decision

A release is permitted only after:

- all approved Approach 3 tranches are closed or explicitly excluded with owner approval;
- exact final head satisfies every required repository/security/release gate;
- manual/external gaps are explicitly classified;
- fresh-clone owner acceptance is completed;
- new accepted source/package coordinates are recorded;
- the owner explicitly authorizes version/tag/GitHub Release/WordPress.org publication.

Until then:

**DO NOT TAG. DO NOT CREATE A GITHUB RELEASE. DO NOT PUBLISH TO WORDPRESS.ORG.**

See `START-HERE.md`, `PROJECT-STATUS.md`, `NEW-CHAT-HANDOFF.md`, `RELEASE-ENGINEERING.md` and `docs/COMPATIBILITY.md` for the current evidence boundary.
