# SUPCheckout for UPayments — Release Engineering

## Current state (authoritative)

```text
Release Candidate 1: CURRENT OWNER-ACCEPTED TECHNICAL BASELINE (8f2b8af5ec1ed8bc8bc5b69417455b1c680c0243)
Approach 3: HISTORICAL / SUPERSEDED (146d65a1c182630c1acc651cacafe30cff5f6b79)
Approach 2: HISTORICAL / SUPERSEDED
Active program: external-certification-release-readiness
External-readiness integrated baseline: 705862bd2138126b53ea428551b326a0fd8961bc. Live `main` is dynamic — obtain it from GitHub/session bootstrap; it is not frozen into this document.
Accepted package: supcheckout-0.1.0.zip / 62 files / 8ef8869421807d0370089c03a3766964274da44213cec3a2a9729119f30bc156
Publication: NOT AUTHORIZED
```

Sections below labeled Historical are retained audit evidence and are not current state.


**Current status:** owner technical acceptance COMPLETED for Release Candidate 1 (`OWNER_TECHNICAL_ACCEPTANCE=RELEASE_CANDIDATE_1`, 2026-10-07) at `8f2b8af5ec1ed8bc8bc5b69417455b1c680c0243`; package 62 files / SHA-256 `8ef8869421807d0370089c03a3766964274da44213cec3a2a9729119f30bc156`; superseded Approach 3 acceptance (`OWNER_TECHNICAL_ACCEPTANCE=APPROACH_3`) at `146d65a1c182630c1acc651cacafe30cff5f6b79` / `0f9c4b6004b31c80b837bd1adca8cf0226abc67fc2c87d6bc3da937b1552d1dd` is historical; explicit release administration (tag/GitHub Release/WordPress.org publication) remains NOT AUTHORIZED; automatic recurring `VERIFIED_SUCCESS` remains FAIL-CLOSED pending provider contracts
**Canonical GitHub repository:** `SimplixInnovations/supcheckout`
**Canonical plugin/package slug:** `supcheckout`
**Development version:** `0.1.0`
**Accepted Release Candidate 1 baseline:** `8f2b8af5ec1ed8bc8bc5b69417455b1c680c0243`
**Accepted package:** `supcheckout-0.1.0.zip` — **62 files**, SHA-256 `8ef8869421807d0370089c03a3766964274da44213cec3a2a9729119f30bc156`
**Historical Approach 3 (superseded):** `146d65a1c182630c1acc651cacafe30cff5f6b79` / 62 files / `0f9c4b6004b31c80b837bd1adca8cf0226abc67fc2c87d6bc3da937b1552d1dd`
**Historical Approach 2 (superseded):** `0c883d609906676966002eb022a82a9656eeacc5` / 51 files / `58eba75019416f39a09211c87e7ccbcbb635834fb20bc890e9efbd5fec859655`
**Revamp development package (NOT owner accepted):** The follow-up for final answers: **169 files**, SHA-256 `73d5ebb4599736380fd49fc18c80b40fe599c719a4252a480ba7d3d4a037a29d` (on top of the crash-fix package of #265; branch `fix/final-answer-notes`). It is not the final package.

- **Build (final-answer follow-up):** `scripts/build-release.sh`, run twice at the `fix/final-answer-notes` head (on top of #265); the two archives are byte-identical, and `scripts/verify-release.sh` verified the archive.
- **Last change that changes distributable bytes:** the follow-up for final answers (one private note when money moved without a capture, and an unsettled result on an earlier payment page is checked again).
- **Against the crash-fix package:** 169 files against 169; the manifest differs only in `languages/` (`supcheckout.pot`, `supcheckout-ar.po`, `supcheckout-ar.mo`) and files under `src/`.

Historical crash-fix package (#265, the final package for the owner's staging test and live switch; merged to `main` as `c2fb06bb`): **169 files**, SHA-256 `e43376bdbb07671e94f460d27ad13a4ee954bb247be8447549349ad4f1d8e812` (on top of the dependency-batch package of #264; see `CHANGELOG.md`, "A second payment for the same order" and "A server that stops while a payment is being saved").

- **Build (crash fix):** `scripts/build-release.sh`, run twice from `main` at `c2fb06bb`; the two archives are byte-identical, and `scripts/verify-release.sh` verified the archive.
- **Last change of the crash-fix package that changed distributable bytes:** the crash fix (what a payment needs is saved before anything it replaces is deleted, and a second payment of an order is no longer overlooked).
- **Against the dependency-batch package:** 169 files against 169; the manifest differs only in files under `src/`.

Historical dependency-batch package (#264, superseded by the crash-fix package; merged to `main` as `6ba23de1`): **169 files**, SHA-256 `82ac5828fa8c8c7909ad1524582f5c91af216b89757d8a86ec1d4946835c05a5` (on top of the renewal-settlement package of #263; no plugin code changed).

- **Build (dependency batch):** `scripts/build-release.sh`, run twice at the `maintenance/deps-2026-12-23` head (on top of #263); the two archives are byte-identical, and `scripts/verify-release.sh` verified the archive.
- **Last change of the dependency-batch package that changed distributable bytes:** the dependency batch of 2026-12-23 (only reference lines of the language files).
- **Against the renewal-settlement package:** 169 files against 169; the manifest differs only in `languages/` (`supcheckout.pot`, `supcheckout-ar.po`).

Historical renewal-settlement package (#263, superseded by the dependency-batch package; merged to `main` as `b9b6f66`): **169 files**, SHA-256 `f7d29a76a3229842ec9d04baa8e2306b8df965623a63096525fee344d1f5eb7a` (on top of the notification-signature package of #262; automatic renewal charges stay blocked: see `CHANGELOG.md`, "Automatic subscription renewals: how a charge ends, still switched off").

- **Build (renewal settlement):** `scripts/build-release.sh`, run twice at the `feat/renewal-settlement` head (on top of #262); the two archives are byte-identical, and `scripts/verify-release.sh` verified the archive.
- **Last change of the renewal-settlement package that changed distributable bytes:** the second half of verified subscription renewals (the authenticated status check that settles a charge and the merchant tool, behind the closed automatic-renewal gate) and, for ordinary orders, the follow-up runs after a key correction.
- **Against the notification-signature package:** 169 files against 166 (`src/Subscription/RenewalReview.php`, `src/Subscription/RenewalReviewBox.php` and `src/Subscription/RenewalSettlement.php` added); the manifest otherwise differs only in `languages/` (`supcheckout.pot`, `supcheckout-ar.po`, `supcheckout-ar.mo`) and files under `src/`.

Historical notification-signature package (#262, superseded by the renewal-settlement package; merged to `main` as `a7082de`): **166 files**, SHA-256 `f5c226a0c42ecdd8d1a8135b1125477ece0fe0507a686cfe765d87acb91150fd` (on top of the kept-notification package of #261; see `CHANGELOG.md`, "The signature of UPayments notifications").

- **Build (notification signature):** `scripts/build-release.sh`, run twice at the `feat/webhook-signature` head (on top of #261); the two archives are byte-identical, and `scripts/verify-release.sh` verified the archive.
- **Last change of the notification-signature package that changed distributable bytes:** the signature check of UPayments notifications (extra protection that never decides a payment or rejects a notification, and the setup check that shows it).
- **Against the kept-notification package:** 166 files against 164 (`src/Provider/WebhookDiagnostics.php` and `src/Provider/WebhookSignature.php` added); the manifest otherwise differs only in `languages/` (`supcheckout.pot`, `supcheckout-ar.po`, `supcheckout-ar.mo`) and files under `src/`.

Historical kept-notification package (#261, superseded by the notification-signature package; merged to `main` as `a0cb85e`): **164 files**, SHA-256 `22d0e912daf8f2d6efa817cf2eebe4c14767fed7e564031eb0c21680e0824f5f` (on top of the renewal-verification groundwork package of #255; see `CHANGELOG.md`, "Payments whose notification came while the API key or the Secret Key was missing or wrong"). It is no longer used for the staging test or the live switch (owner decision 2026-12-23).

- **Build (kept notifications):** `scripts/build-release.sh`, run twice at the `test/live-switch-path` head (on top of #257); the two archives are byte-identical, and `scripts/verify-release.sh` verified the archive.
- **Last change of the kept-notification package that changed distributable bytes:** the kept-notification fix (a check that the keys made impossible does not count, and WooCommerce does not cancel an order whose kept notification could not be checked, for up to 48 hours).
- **Against the renewal-verification groundwork package:** 164 files against 162 (`src/Payment/CredentialRecheck.php` and `src/Payment/UnpaidOrderHold.php` added); the manifest otherwise differs only in `readme.txt`, `languages/` (`supcheckout.pot`, `supcheckout-ar.po`, `supcheckout-ar.mo`) and files under `src/`.

Historical renewal-verification groundwork package (#255, superseded by the kept-notification package; merged to `main` as `d96e7f4`): **162 files**, SHA-256 `2ee2994bb22b588f194342be566e08b013973f8dad623698e8c4e875ed4760bc` (on top of the rollback-safety package of #256; automatic renewal charges stay blocked: see `CHANGELOG.md`, "Automatic subscription renewals: groundwork, still switched off"). The dependency change of #257 left these bytes unchanged.

- **Build (renewal-verification groundwork):** `scripts/build-release.sh`, run twice at the `feat/renewal-verification` head (on top of #256); the two archives are byte-identical, and `scripts/verify-release.sh` verified the archive.
- **Last change of the renewal-verification groundwork package that changed distributable bytes:** the groundwork for verified subscription renewals (renewal orders, one request per billing cycle and held cycles behind the closed automatic-renewal gate, and the billing-table columns they need).
- **Against the rollback-safety package:** 162 files against 156 (`src/Subscription/AutoDeductPayload.php`, `src/Subscription/BillingDates.php`, `src/Subscription/BillingStateDivergence.php`, `src/Subscription/Cron/CycleHistory.php`, `src/Subscription/Cron/OpenCycles.php` and `src/Subscription/RenewalOrder.php` added); the manifest otherwise differs only in `languages/` (`supcheckout.pot`, `supcheckout-ar.po`, `supcheckout-ar.mo`) and files under `src/`.

Historical rollback-safety package (#256, superseded by the renewal-verification groundwork package; merged to `main` as `95d6930`): **156 files**, SHA-256 `47a8a9fe824d6ca49cff47398c2c1f34d8997a683a208b5294094c1e104d2fd1` (on top of the renewal-card and Arabic package of #254; see `CHANGELOG.md`, "A rollback that meets an order it cannot save").

- **Build (rollback safety):** `scripts/build-release.sh`, run twice at the `fix/rollback-safety` head (on top of #254); the two archives are byte-identical, and `scripts/verify-release.sh` verified the archive.
- **Last change of the rollback-safety package that changed distributable bytes:** the rollback-safety change (a rollback names an order it cannot save, records payments on it, and never drops an unproven value).
- **Against the renewal-card and Arabic package:** 156 files against 154 (`src/Takeover/BlockedObjects.php` and `src/Takeover/StoredObject.php` added); the manifest otherwise differs only in `languages/` (`supcheckout.pot`, `supcheckout-ar.po`, `supcheckout-ar.mo`) and files under `src/`.

Historical renewal-card and Arabic package (#254, superseded by the rollback-safety package; merged to `main` as `e744a08`): **154 files**, SHA-256 `c62eab4904eb1b92c54773e9ff02df20112a0d8128ff7adbcd5dfc7af72122cb` (on top of the lost-notification lookup package of #253; see `CHANGELOG.md`, "The renewal card of a subscription bought with a new card (A1-08)" and "Arabic").

- **Build (renewal card and Arabic):** `scripts/build-release.sh`, run twice at the `fix/renewal-card` head (on top of #253); the two archives are byte-identical, and `scripts/verify-release.sh` verified the archive.
- **Last change of the renewal-card and Arabic package that changed distributable bytes:** the renewal card of a subscription bought with a new card (the UPayments card token is stored only when exactly one new card appears, otherwise the subscription is paused as "Card needed"; the automatic-renewal gate stays closed) and the complete Arabic translation.
- **Against the lost-notification lookup package:** 154 files against 151 (`src/Payment/AttemptPlan.php`, `src/Subscription/RenewalCardBaseline.php` and `src/Subscription/RenewalCardCapture.php` added); the manifest otherwise differs only in `readme.txt`, `languages/` (`supcheckout.pot`, `supcheckout-ar.po`, `supcheckout-ar.mo` and the two Arabic script translations) and files under `src/`.

Historical lost-notification lookup package (#253, superseded by the renewal-card and Arabic package; merged to `main` as `0b1b790`): **151 files**, SHA-256 `726ff62a774a15ec2c35a1d160cd94c1d8a9b244ebe6005fe2f1f189c47e1617` (on top of the pending-payment results package of #252; SUPCheckout looks for such a payment itself: see `CHANGELOG.md`, "Payments whose notification and return never arrived").

- **Build (lost-notification lookup):** `scripts/build-release.sh`, run twice at the `fix/lost-callback-lookup` head (on top of #252); the two archives are byte-identical, and `scripts/verify-release.sh` verified the archive.
- **Last change of the lost-notification lookup package that changed distributable bytes:** the lost-notification lookup (when neither the UPayments notification nor the customer's return arrives, the payment session of the accepted Charge is looked up and checked with the authenticated status check; the lookup answer never marks an order paid or failed).
- **Against the pending-payment results package:** 151 files against 150 (`src/Payment/ChargeLookup.php` added); the manifest otherwise differs only in `readme.txt`, `languages/` (`supcheckout.pot`, `supcheckout-ar.po`, `supcheckout-ar.mo`) and files under `src/`.

Historical pending-payment results package (#252, superseded by the lost-notification lookup package; merged to `main` as `b36a8cb`): **150 files**, SHA-256 `44309ab6570efea9658858296f961c5b2ccb29c3466985246277db357f9f6e2b` (on top of the long payment link package of #251; declines and cancellations that UPayments has not marked as final are checked again: see `CHANGELOG.md`, "Payments: results UPayments has not marked as final").

- **Build (pending-payment results):** `scripts/build-release.sh`, run twice at the `fix/nonterminal-results` head (on top of #251); the two archives are byte-identical, and `scripts/verify-release.sh` verified the archive.
- **Last change of the pending-payment results package that changed distributable bytes:** the pending-payment results fix (results UPayments has not marked as final are checked again, and a final result is never replaced by an older answer that is not final).
- **Against the long payment link package:** 150 files against 149 (`src/Payment/OrderMetaQuery.php` added); the manifest otherwise differs only in `readme.txt`, `languages/` (`supcheckout.pot`, `supcheckout-ar.po`, `supcheckout-ar.mo`) and files under `src/`.

Historical long payment link package (#251, superseded by the pending-payment results package; merged to `main` as `5bb8683`): **149 files**, SHA-256 `6db6fa7095bc5eaa0ad5f24d913279781756172e0fb75297812f16459e3a8e49` (on top of the WordPress.org readiness package of #250; payment links up to 2048 characters are accepted, and an accepted Charge without a usable link is recorded on the order).

- **Build (long payment links):** `scripts/build-release.sh`, run twice at the `fix/payment-link-length` head (on top of `main` `1c41845`, the #250 merge); the two archives are byte-identical, and `scripts/verify-release.sh` verified the archive.
- **Last change of the long payment link package that changed distributable bytes:** the long payment link fix (payment links returned by UPayments accepted up to 2048 characters, was 250; an accepted Charge without a usable link recorded on the order without replacing an earlier attempt, with a private order note).
- **Against the WordPress.org readiness package:** the file count is unchanged; the manifest differs only in `src/Payment/CheckoutOrchestrator.php`, `src/Payment/CheckoutPayload.php` and `languages/` (`supcheckout.pot`, `supcheckout-ar.po`, `supcheckout-ar.mo`).

Historical WordPress.org readiness package (#250, superseded by the long payment link package; merged to `main` as `1c41845`): **149 files**, SHA-256 `0d4e2b32a06c3a50cde7c5feac5b3b17891311a2bd28b27d2380738cfd77d416` (on top of the UPayments request signing of #248; takeover directory compliance, own names on fresh installs, directory compliance; the `UPayments.php` shim removed and the unwired `assets/admin` bundle left out of the package).

- **Build (WordPress.org readiness):** `scripts/build-release.sh`, run twice at the `feat/wporg-readiness` head (on top of `main` `2405364`, the #248 merge); the two archives are byte-identical.
- **Last change of the readiness package that changed distributable bytes:** the WordPress.org readiness tranche (takeover directory compliance, own names on fresh installs, directory compliance: the `UPayments.php` shim removed, the unwired admin bundle left out of the package, the privacy exporter/eraser, sanitized request input).
- **Against the HMAC package:** 149 files against 236, because `assets/admin` is excluded and the shim is gone.

Historical UPayments request signing (HMAC) package (#248, superseded by the WordPress.org readiness package; merged to `main` as `2405364`): **236 files**, SHA-256 `5c77291b8aec51588e5133e393edcb7d561a24cae4d423a3894a50a73cdce115` (every UPayments API request signed with the merchant Secret Key (HMAC); on top of the 2026-12 maintenance: WordPress 6.9.12, 7.0.9, 7.1.5 and 7.2 and WooCommerce 11.4 certified; `Tested up to` in `readme.txt` only; the takeover official-name fix).

- **Build:** `scripts/build-release.sh`, run twice from Git Bash at the `feat/hmac-request-signing` head (on top of `main` `b02b585`, the #238 merge). The two archives are byte-identical, and `scripts/verify-release.sh` verified the archive.
- **Last change of the HMAC package that changed distributable bytes:** the UPayments request signing change (every UPayments API request signed with HMAC-SHA256; the new write-only Secret Key (HMAC) setting `hmac_signature_key`; no request without a secret), with its review follow-ups (the last: a `401` whose whole error value is `Invalid signature`, the text the sandbox returns, is recognised as a signature refusal like the documented `INVALID_SIGNATURE`). Against the first request signing package, superseded inside the same PR by that fix (236 files, SHA-256 `35c8f58f060437aae7cefdfb13c5bea58cbfeb63b92225403a6691d0c2c19ffe`), the manifest differs only in `src/Provider/RequestSigner.php`. Against the 2026-12 maintenance package (#238, 233 files, SHA-256 `4696839b56ea13736ca368263a16ea196e2c8ea3e571a83d892efbcc46e9402f`), the manifest adds `src/Provider/RequestSigner.php`, `src/Provider/SigningSecret.php` and `src/Provider/SigningDiagnostics.php` and differs otherwise only in `readme.txt` (the installation step names the Secret Key), `src/Admin/GatewaySettings.php`, `src/Gateway/Gateway.php`, `src/Payment/CheckoutOrchestrator.php`, `src/Payment/StatusVerifier.php`, `src/Plugin.php`, `src/Provider/PaymentMethodAvailability.php`, `src/Subscription/Cron/Scheduler.php`, `src/Takeover/` (`Environment`, `Keys`, `Preflight`, `Onboarding/Checks`, `Onboarding/SelfTest`, `Onboarding/SetupChecks`) and the new messages in `languages/supcheckout.pot` and `languages/supcheckout-ar.po`; the `.mo` and the script translations are unchanged.
- **Files added since the 2026-12 maintenance (3):** `src/Provider/RequestSigner.php`, `src/Provider/SigningSecret.php`, `src/Provider/SigningDiagnostics.php`.

Historical 2026-12 maintenance package (#238, superseded by the UPayments request signing): **233 files**, SHA-256 `4696839b56ea13736ca368263a16ea196e2c8ea3e571a83d892efbcc46e9402f` (dependency and audit maintenance; WordPress 6.9.12, 7.0.9, 7.1.5 and 7.2 and WooCommerce 11.4 certified; `Tested up to` in `readme.txt` only; the takeover official-name fix), from two byte-identical builds at the `maintenance/2026-12` head (on top of `main` `9837386`, the #228 merge); merged to `main` as `b02b585`.

- **Last change that changed distributable bytes:** the takeover official-name fix of the 2026-12 maintenance PR (the official 3.1.2 update-checker names and the official customer-token user meta), with its review follow-up (exact update-checker names, the customer-token report only with other official evidence). The follow-up changes `src/Takeover/` (`Keys`, `OfficialFootprint`, `Preflight`, `Finalize`, `FinalizeRemoval`, `Onboarding/Lines`) and the new Preflight message in `languages/supcheckout.pot` and `languages/supcheckout-ar.po`; against the first WordPress 7.2 package, superseded inside the same PR by that review follow-up (233 files, SHA-256 `9cd6ef4ac5675b2e823d25a2dd6c64226436e4c7b6a849db107645dada432aef`), the manifest differs only in those files. The fix itself changes `src/Takeover/` (`Keys`, `Environment`, `OfficialFootprint`, `Preflight`, `Finalize`, `FinalizeStore`, `WordPressCopyStore`, `Onboarding/Lines`) and adds the new Preflight message to `languages/supcheckout.pot` and `languages/supcheckout-ar.po`; the `.mo` and the script translations are unchanged. Just before it, the same PR's WordPress 7.2 certification set `Tested up to: 7.2` in `readme.txt` and moved the admin-schemes provenance to wordpress-develop 7.2.0 in `assets/admin/src/tokens/admin-schemes.tokens.json` (no colour changes; the only delta key is still 6.9.12). The serialize-javascript override removal after it leaves the lockfile and the committed admin build, and so the package, unchanged. Against the WooCommerce 11.4 package, superseded inside the same PR (233 files, SHA-256 `a53fe8dcdac5b8f36012f20c4fd7b283f58293f2d58f54abde20794ebc893f05`), the manifest differs only in those files. That package came from the WooCommerce 11.4 certification change (header `WC tested up to: 11.4`), which changed only `supcheckout.php`. Just before it, the same PR's Plugin Check fix removed `Tested up to` from the `supcheckout.php` header: WordPress.org Plugin Check now rejects it there (`plugin_header_tested_up_to_not_allowed`), and `readme.txt` carries it. The later dependency updates of the same PR leave the committed admin build, and so the package, unchanged. Against the first maintenance package, superseded inside the same PR (233 files, SHA-256 `0d9efaf10d0feb1bf4762d5087fcf4cfdf2f4624907647c6a4d6c8c1dd518549`), the manifest differs only in `supcheckout.php`. That first package came from the WordPress 6.9.12/7.0.9/7.1.5 and WooCommerce 11.2/11.3 certification change, which changed `supcheckout.php` (`WC tested up to: 11.3`) and the provenance metadata in `assets/admin/src/tokens/admin-schemes.tokens.json` (recorded WordPress version and the 6.9.12 delta key; no colour changes). Before it, the same maintenance PR changed bytes in three other changes: the admin dependency update (the rebuilt admin bundle: `@base-ui/react` 1.9.0, `lucide-react` 1.57.0 and the `@wordpress/scripts` 37.0.0 toolchain, with two renamed chunks), the regenerated Arabic admin script translations under the rebuilt chunk name, and the PHPStan 2.3.4 update (`CheckoutOrchestrator` Section M builds the four token verify keys unconditionally, runtime-neutral for every reachable state, and two unmatched inline ignores in `CustomerTokenIdentity` are removed). The file count is unchanged: the renamed chunks and the renamed Arabic JSON replace their predecessors. Composer development dependencies are not in the package.

Historical hardening batches 5 and 6 package (#228, superseded by the 2026-12 maintenance): **233 files**, SHA-256 `f16aeecbc19642324573bc6e174414d6776c16ac07a0955d0fd2d7b2e27d7ba9`, from two byte-identical builds at the `hardening/batch-5` head (batches 5 and 6 shared one branch and PR, on top of `main` `eed5bbd`); merged to `main` as `9837386`.

- **Last commit that changed distributable bytes:** `1f95267` (WordPress 6.9.11 / 7.0.8 / 7.1.4 certification). It changes only the provenance metadata in `assets/admin/src/tokens/admin-schemes.tokens.json` (recorded WordPress version and the 6.9.11 delta key; no colour changes), which superseded the batches 5 and 6 package `1b7a5aca04ee09a79fae816cf2d18e34177c55f63a851bb95f0a113d9e91812f`. Before it, the last byte change was `b6e438a` (batch 6, A6-06). Batches 5 and 6 add no file. Batch 5 changes bytes in `src/`, `assets/css/`, `assets/js/upayments-block.js` and `templates/new-design-form.php` (A1-11, A4-05 rest, A4-08, N-1). Batch 6 changes bytes in eight `src/` files with runtime-neutral static-analysis edits (A6-06). Composer development dependencies, including the PHPStan stubs, are not in the package.
- **Files added since Sub-project 1 (9):**
  - the five `languages/` translation files (A4-01);
  - `src/Bootstrap/Translations.php` (A4-01);
  - `src/Bootstrap/Deactivation.php` (A3-08);
  - `src/Payment/SavedCardDisplayCache.php` (A3-01);
  - `src/Takeover/ReactivationGuard.php` (A5-01).
- **Verifier:** it allows `languages/` for translation files only.
- **Evidence:** [`evidence/HARDENING-PROGRAM-2026-10-23.md`](evidence/HARDENING-PROGRAM-2026-10-23.md).

Historical hardening batch 4 package (#226, superseded by batches 5 and 6): **233 files**, SHA-256 `2a8e1aba7e056151a5995c9147eccfd2700efe866ac7b8c36ed87f2b17def6db`, from two byte-identical builds at the `hardening/batch-4` head; last distributable commit `46cf129` (AS-1); merged to `main` as `eed5bbd`.

Historical hardening batch 3 package (#223, superseded by batch 4): **233 files**, SHA-256 `f86744833a196a6eef7bcff5f79bd179face94dd0ad42b7f90bb5c6d091502d8`, from two byte-identical builds at the batch 3 code commit `bab56a8`. This is the package the owner verified on staging on 2026-10-24 (`main` @ `f3e207d`).

Historical hardening batch 2 package (#222, superseded by batch 3): **233 files**, SHA-256 `8b441501d52d3abcde176eebffda5e4261e9a1dcda0209290fcda878c26c0196`, from two byte-identical builds.

Historical Sub-project 1 package (superseded by the hardening program): Sub-project 1 design system: **224 files**, SHA-256 `2e1f7c0349db7a6ab6709de35dc47099609a8a8c761f4a577b2006555fbe4af4`, built with `scripts/build-release.sh` twice (byte-identical) and verified with `scripts/verify-release.sh` at the Sub-project 1 close. The last commit that changes distributable bytes is the #211 merge `453e103bd5dc2c81f35e65520ac29dfa9182fbc5` (the earlier 224-file builds of Task 8 and #209 are superseded). Sub-project 1 adds 90 files to the 134 of 0c: the 9 committed build files under `assets/admin/build/`, the 80 source files under `assets/admin/src/` and `src/Admin/AdminAssets.php`. See "Admin UI build contract (Sub-project 1)".
Historical Sub-project 0c package (superseded by Sub-project 1): **134 files** (114 before 0c), SHA-256 `914cca32cfc2ea4b60ba1fc32e61205d12e0d443e2ab55b08167436033600bba`, built with `scripts/build-release.sh` (twice, byte-identical) and verified with `scripts/verify-release.sh` at `8f7b2cf394e596a0bd937052df6ed5c683d33a56`, the PR #194 review fix and the last commit that changes distributable bytes (a switch always ends with its self-test; only a started operation keeps its rate slot). 0c adds 20 source files: `src/Rest/` (5), `src/Takeover/CachePurger.php`, `src/Takeover/BudgetedSystem.php` and 13 under `src/Takeover/Onboarding/`. The plan estimated 131; the extracted helpers `Checks.php`, `Lines.php` and `DriverHints.php` (final review: keeps `DriverStep.php` under the 800-line ceiling) make it 134. The earlier builds are superseded: 134 files `55ff2a95d984f5327c5a4f4a4deabbe9601cf5feb67541b8d853b00f06f24be1` (at `ab866d00f0bf5790ccd3ecd30583339c189f08f1`, before the PR #194 review fix) and 133 files `eb341df39a87a42eecc964c33f22c3f2e6843fc6a9e4adfb3246d13d1cd75d7c`. PR #194 merged as `5dce3f1d1397d455baa4b4bfe64ef3f89184de6e` after the Release Artifact job succeeded at its head `b48badf1f1c81284546ac4c3be62ca211201676f` (run 39205662707), and again on `main` (run 39209893592).

## Admin UI build contract (Sub-project 1)

The React admin app (`assets/admin/`) is built with npm, but the release builder never runs npm. `scripts/build-release.sh` and `scripts/verify-release.sh` are unchanged: they still package and verify Git HEAD blobs only, so a release never depends on the npm registry, the Node version or the operating system at release time.

- **Committed build.** The build output is committed under `assets/admin/build/` (`app.js`, `app.css`, `app-rtl.css`, `app.asset.json`, `app.chunks.json`, `chunks/*.js`, `THIRD-PARTY-NOTICES.txt`, `third-party-notices.json`). Each PR that changes the admin source rebuilds and commits the build in the same change; a later PR rebases and rebuilds, never hand-merges build files.
- **Drift gate.** `assets/admin/build` is generated, committed and drift-checked on Linux and Windows. `npm run check:drift` (`git diff --exit-code -- assets/admin` and an empty `git status --porcelain -- assets/admin`) runs after `npm run build` in the Admin UI Certification `static` lane, again after deleting the build and the Babel cache (byte-identical second build), and in the `build-windows` lane. A stale or hand-edited build cannot merge. LF line endings are enforced by `.gitattributes` and by the `build-windows` scan of `git ls-files --eol -- assets/admin/build`, which fails on any `crlf` or `mixed` working-tree file.
- **Toolchain pins.** Node 24.21.0 (`.nvmrc`) and npm 11.19.0 (`engines`, `packageManager`, `engine-strict=true`); `@wordpress/scripts` 38.0.1 (37 brought webpack-dev-server 6, 38 Stylelint 18); every dependency pinned exactly (`save-exact=true`) and at least 3 days old (`min-release-age=3`); newer pins arrive only through Dependabot. CI installs with `npm ci --ignore-scripts`. React, `react-dom`, the JSX runtime and `@wordpress/*` are runtime externals from WordPress; only MIT/ISC/BSD/0BSD/CC0 code (today `@base-ui/react`, `@base-ui/utils`, `@floating-ui/utils`, `lucide-react` and `use-sync-external-store`) is bundled, listed in `THIRD-PARTY-NOTICES.txt` and in the runtime SBOM.
- **Not packaged until wired (S6, WordPress.org readiness 2026-12).** No admin screen loads the bundle yet (`AdminAssets` has no caller until Sub-project 2), so `.distignore` excludes `/assets/admin/` and the bundle's two Arabic script-translation JSON files, and `scripts/verify-release.sh` refuses any `assets/admin/` path and any script-translation JSON whose script is not shipped. The source and the committed build stay in the repository, where Admin UI Certification builds, drift-checks and tests them as before; `readme.txt` "Source code and build" names the repository and the build command. When Sub-project 2 wires the screens, the exclusion is lifted and the source ships with the build again (WordPress.org guideline 4; shipping TypeScript source was acknowledged by the owner 2026-10-22). The build has no source maps and no `sourceMappingURL`; minification is not obfuscation, and translator functions and comments survive, so strings stay extractable.
- **Never shipped.** The toolchain and its configs (`package.json`, `package-lock.json`, `.nvmrc`, `.npmrc`, every build/lint/type/test config), `tools/`, `tests/` (the gallery, the visual baselines), `node_modules/` (including the `@fontsource` test fonts), and any `*.map`. The verifier rejects them, and a Release Artifact harness check asserts the package ships no web font.
- **Dependency audit.** `npm audit --omit=dev` must report nothing at any level (bundled tree). `npm run audit:full` blocks every advisory rated low or above in the full tree unless `tools/admin-ui/audit/audit-allowlist.json` lists it by GHSA id and package with an unexpired date, the advisory is still reported (a stale entry fails) and it does not reach the bundled tree. Allow-listed today, development-only, under the owner decision of 2026-10-24 as renewed by the 2026-12 maintenance: two glob, two minimatch, three css-what, one parse5 and six domutils advisories, expiring between 2027-03-04 and 2027-03-22 (see "Current entries"). The 2026-12 maintenance removed the three cross-spawn entries (cross-spawn 7.1.2) and the minimatch GHSA-3924-r96c-gp9w entry (minimatch 11.0.10) once their fixes passed the 14-day floor. The 2026-11-15 entries (body-parser, zod, fast-uri, serialize-javascript) were resolved by the 2026-12 maintenance, and the deepmerge entry was removed after GitHub withdrew the advisory on 2026-11-16. The two markdown-it entries were removed when #208 adopted markdown-it 14.3.3; the sprintf-js GHSA-hp3w-g68c-fv3c entry was removed in hardening batch 2 (#222) after GitHub withdrew the advisory on 2026-10-22 and the gate reported it stale; the braces GHSA-vfj7-8cjw-p6xm entry was removed by the admin UI tooling update that superseded #213 after the audit stopped reporting it and the gate reported it stale. `npm run audit:lock-age` (#209) enforces the release-age floor (3 days since 2026-12-23) on the lockfile itself. The allow-list is acknowledged by the owner 2026-10-22.

### Dependency hygiene

- **The 3-day cooldown** (owner decision 2026-12-23; 14 days before that). `.npmrc` `min-release-age=3` and Dependabot `cooldown.default-days: 3` keep every new version at least 3 days old. The limit: npm applies the cooldown only when it resolves versions, and Dependabot security updates ignore it. Since #209 the lock-age check (`npm run audit:lock-age`, in the Admin UI Certification `static` lane) closes that gap: every `name@version` a change adds to `package-lock.json` must be at least 3 days old unless `tools/admin-ui/audit/lock-age-exceptions.json` lists that exact pair with a reason and an expiry at most 90 days away (the list is empty today). Dependabot also waits 3 days for Composer packages and GitHub Actions; no gate checks those two, so check the publish dates by hand when `composer.lock` or a workflow pin is changed outside Dependabot. A security fix taken earlier is a recorded, owner-approved exception: #208 took markdown-it 14.3.3 on 2026-10-21, five days after its release, under the 14-day rule of that time and before the lock-age check existed.
- **Ignored majors.** Dependabot ignores React, `react-dom` and their types at major versions, because WordPress provides React 18.3.1 at runtime and the development copy must match it; React 19 is covered by `npm run test:unit:react19`. TypeScript minors and majors are ignored, because the `typescript-eslint` inside `@wordpress/scripts` supports TypeScript below 6.1.0 only; TypeScript moves with the `@wordpress/scripts` toolchain. `@types/node` 25 and later are ignored, because the types follow the pinned Node 24 runtime. The `@wordpress/element` 9 major (Dependabot #210) was to be held the same way until a deliberate React 19 decision. Later update: `@wordpress/scripts` 36.1.0 resolves `@wordpress/compose` and the `@wordpress/theme` copies that require `@wordpress/element` ^9.0.0, so the 9.0.0 major is in the development tree regardless of the root pin. The admin UI tooling update that superseded #213 therefore adopts `@wordpress/element` 9.0.0 in `package.json`. It is a development-only runtime external: `@wordpress/element` 9 declares `react` `^18 || ^19` peers, the committed `assets/admin/build` output is unchanged and the React 18.3.1 runtime pin is untouched. The owner should confirm that adoption.
- **Bundle-changing updates.** A Dependabot PR that changes a bundled package (`admin-ui-runtime` group) or the build toolchain changes `assets/admin/build`, so the drift gate fails until a maintainer rebuilds and commits the build on that branch. If it changes pixels, the visual baselines are regenerated and reviewed too (`CONTRIBUTING.md`).
- **PHP static-analysis tooling.** PHPStan 2.4.0 (`^2.4.0`) analyses all of `src/` at level 5 with no baseline and no `ignoreErrors`; 7 inline ignores remain (ceiling 15). The official stubs stay at the plugin floor on purpose, `php-stubs/wordpress-stubs` 6.9.4 and `php-stubs/woocommerce-stubs` 10.8.1, so PHPStan flags any symbol the floor lacks; the static-analysis and foundation harnesses assert that pin, and Dependabot ignores `wordpress-stubs` 6.9.5 and later (a later 6.9 patch could hide a symbol the floor lacks) and `woocommerce-stubs` 10.9 and later until the next WordPress/WooCommerce floor raise. PHPUnit is 13.5.4 (`^13.5.4`).
- **Overrides** (`package.json` `overrides`; all development-only unless stated):

| Override | Reason | Exit condition |
|---|---|---|
| `postcss-selector-parser` → 7.1.8 | GHSA-rj75-hqrm-r3gf (moderate, quadratic selector parsing) against the 6.x copies in the cssnano/stylelint stacks inside `@wordpress/scripts`; the committed build was proven byte-identical with the override (#200). Moved from 7.1.6 to 7.1.8 on 2026-12-22 for GHSA-67xj-gfww-g738 (moderate, fixed in 7.1.8) | Remove when every dependent resolves 7.1.8 or later on its own |
| `markdownlint-cli` → `js-yaml` 5.4.1, `smol-toml` 1.9.0 | GHSA-r3ph-w7gj-g6xm (`js-yaml` ≤ 5.4.0, moderate) and GHSA-r4xh-jqrq-34v2 (`smol-toml` ≤ 1.8.0, moderate) in the versions `markdownlint-cli` (inside `@wordpress/scripts`) resolves (#200) | Remove when `markdownlint-cli` ships with fixed versions |
| `micromark-extension-math` → `katex` 0.18.2 | GHSA-238p-pmpm-9mq7 (low) against the transitive `katex` 0.16.x (#200) | Remove when the math extension resolves 0.18.2 or later |
| `stylelint-use-logical` → `stylelint` ^18.2.0 | `@wordpress/scripts` 38 needs Stylelint 18; `stylelint-use-logical` 3.0.0, its Stylelint 18 release (developed against `^18.0.0`), declares the peer as `> 18`, which no Stylelint release satisfies. Without the override npm cannot resolve it, and 2.1.3 (peer `< 18`) leaves two Stylelint copies, so `lint:css` cannot find the shared config | Remove when `stylelint-use-logical` declares a peer range that includes the installed Stylelint; move the range with `@wordpress/scripts` |
| `react-dom-19` → `react`: `$react` | Satisfies the React 19 alias's `react` peer with the root pin, so `npm ci` has no peer conflict; the React 19 test lane maps `react` and `react-dom` to the aliases itself | Remove when the runtime and the development copy move to React 19 and the alias lane is retired |

  Removed overrides: `serialize-javascript` → 7.1.4 (GHSA-5c6j-r48x-rmvq), removed by the 2026-12 maintenance once its exit condition held. `copy-webpack-plugin` 14.0.0 inside `@wordpress/scripts` 37.3.0 requires `^7.0.3`, the fixed release, so npm resolves a fixed version on its own; the lockfile, the installed tree and the committed build are unchanged (still 7.1.4), `npm audit --omit=dev` reports 0 and `npm run audit:full` passes with no new allow-list entry. `sockjs`, removed with webpack-dev-server 6.

- **Audit allow-list rules** (`tools/admin-ui/audit/audit-allowlist.json`, enforced by `audit-policy.mjs`): each entry names a GHSA id, package, severity, reason and an expiry at most 90 days away; an entry the audit no longer reports fails (stale), and an entry whose advisory reaches the production tree or whose package is bundled is refused. `npm audit --omit=dev` stays unconditional.
- **Current entries** (owner decision 2026-10-24, renewed by the 2026-12 maintenance: allow-list these development-only advisories until a fixed release passes the 3-day release-age floor or the dependents accept the fixed major, then upgrade and remove the entries; `npm audit --omit=dev`, the bundled and shipped tree, reports 0 vulnerabilities, and no allow-listed package is in `third-party-notices.json`. The latest expiry is 2027-03-22, 90 days from the UTC day of the change that added the parse5 entry; the domutils entries, added 2026-12-22, expire 2027-03-20, the css-what entries keep 2027-03-21, the glob and minimatch entries keep 2027-03-04):

| Advisory | Package | Severity | Expires | Planned action |
|---|---|---|---|---|
| GHSA-3g3m-2fjr-6pw4 | glob 10.5.0 | moderate | 2027-03-04 | `test-exclude` requires `^10.4.1`; the fix is only in 13.0.7. Remove when it accepts a fixed glob |
| GHSA-qxr8-q827-836c | glob 13.0.7 | moderate | 2027-03-04 | The advisory behind the failed 2026-12-01 Dependabot glob security update. The only fix is the 14.0.6 major, outside jest's `^13.0.6`, and glob 14 changes pattern and ignore matching. Remove when jest accepts it |
| GHSA-g3hv-75wg-m249 | minimatch 10.2.6 / 9.0.9 | moderate | 2027-03-04 | Fix only in 11.0.1 or later, outside the dependents' `^9` and `^10` ranges. Remove when they accept it |
| GHSA-c859-jr93-m5j4 | minimatch 10.2.6 / 9.0.9 | moderate | 2027-03-04 | Fix only in 11.0.8 or later; same exit |
| GHSA-4x64-245j-54h4 | css-what 6.2.2 | moderate | 2027-03-21 | `svgo` 3.3.5 and its `css-select` 5.2.2 (inside `@wordpress/scripts`) require `^6.1.0`; the fix is only in the 8.1.0 major. Remove when they accept it |
| GHSA-2xp8-p559-r942 | css-what 6.2.2 | moderate | 2027-03-21 | Fix only in the 8.1.0 major; same exit |
| GHSA-9j36-46c5-8qff | css-what 6.2.2 | moderate | 2027-03-21 | Fix only in the 8.1.0 major; same exit |
| GHSA-wp8c-jm64-5g84 | parse5 7.3.0 | high | 2027-03-22 | `jsdom` 26.1.0 (inside `jest-environment-jsdom` 30.5.2, the latest) requires `^7.2.1`; the fix is only in the ES-module-only 8.1.1 major. It parses only this repository's own test markup. Remove when jest's jsdom accepts a fixed parse5 |
| GHSA-42h4-gpjh-8xhf | domutils 3.2.2 | high | 2027-03-20 | `css-select` 5.2.2 (inside `@wordpress/scripts`, for `svgo`) requires `^3.0.1`; the fix is only in the ES-module-only 4.1.0 major. It reads only this repository's own SVG files. Remove when `css-select` accepts a fixed domutils |
| GHSA-qx47-vpjg-465w | domutils 3.2.2 | moderate | 2027-03-20 | Fix only in the 4.1.0 major; same exit |
| GHSA-f3vc-4w2g-4762 | domutils 3.2.2 | moderate | 2027-03-20 | Fix only in the 4.1.0 major; same exit |
| GHSA-5pwf-qwq7-cwxj | domutils 3.2.2 | moderate | 2027-03-20 | Fix only in the 4.1.0 major; same exit |
| GHSA-pvqx-4ghw-x6gp | domutils 3.2.2 | moderate | 2027-03-20 | Fix only in the 4.1.0 major; same exit |
| GHSA-67qx-9g9r-35qr | domutils 3.2.2 | high | 2027-03-20 | Fix only in the 4.1.0 major; same exit |

  The gate fails a stale entry, so each upgrade must remove its rows in the same change. Removed entries: the two markdown-it entries (#208), the sprintf-js GHSA-hp3w-g68c-fv3c entry (#222, advisory withdrawn upstream), the braces GHSA-vfj7-8cjw-p6xm entry (the admin UI tooling update that superseded #213; the audit no longer reported it, so the gate failed it as stale), and, in the 2026-12 maintenance, the body-parser (now 2.4.0 through webpack-dev-server 6), zod (4.6.7), four fast-uri (3.1.9), serialize-javascript (override 7.1.4) and deepmerge (advisory withdrawn 2026-11-16) entries, then the three cross-spawn entries (cross-spawn 7.1.2) and the minimatch GHSA-3924-r96c-gp9w entry (minimatch 11.0.10) once those fixes had aged.

### Reverting a Sub-project 1 change

1. `git revert` the change on a branch.
2. Run `npm ci --ignore-scripts && npm run build`, then commit the rebuilt `assets/admin/build/`: a reverted source with the old build fails the drift gate.
3. If pixels change, dispatch `admin-ui-certification.yml` with `update_visual_baselines: true`, review and commit the baselines, and rerun until the gate is green.

Time-dependent gates can fail a pure revert, or a re-certification of an old SHA, with no code change: an allow-list entry that has expired, the live advisory database reporting a new advisory (or no longer reporting an allow-listed one), and the Plugin Check job's `npm_config_before` cooldown resolving a different wp-env. Fix the gate input (the allow-list, the lockfile) in the revert PR; never loosen the gate.

## Certification anchors

### Final SUPCheckout identity baseline

PR #67 certified head `0059f365883fa4edd6a2d623c7b370d38d3f565c` squash-merged as `7547e59a2d5ef6d49b059851c6899a2d9987b16a`.

Fresh post-merge evidence:

- Quality #896 — **SUCCESS**;
- Compatibility #424 — **16/16 SUCCESS**;
- Release Artifact #373 — **SUCCESS**;
- Provider Sandbox #334 — **SUCCESS**;
- WordPress.org Submission Check #231 — **SUCCESS**;
- CodeQL/main-security #717 — **SUCCESS**.

The GitHub repository was then renamed to `SimplixInnovations/supcheckout`; public tag/Release/WordPress.org publication remain unperformed.

### Post-rename coordinate closure

PR #68 exact head `0e6ef6334282a83a428da7ee793daa98360c2bcc` passed Quality #900, Compatibility #428 (**16/16**), Release Artifact #377, Provider Sandbox #338, WordPress.org #235 and CodeQL #722, then squash-merged as `05fec942cc8fbeb58cfd0bd41f0ef5fdb86f966f`.

Fresh post-merge evidence:

- Quality #901 — **SUCCESS**;
- Compatibility #429 — **16/16 SUCCESS**;
- Release Artifact #378 — **SUCCESS**;
- Provider Sandbox #339 — **SUCCESS**;
- WordPress.org Submission Check #236 — **SUCCESS**;
- CodeQL/main-security #723 — **SUCCESS**.

At PR #68 closeout, before documentation-only PR #69 opened, remote topology was `main` only. No public tags/releases exist.


### Runtime-bearing release candidate

Latest runtime-bearing merge:

`047cc86060efb97761d7a0cc4a3806f971ab6fe1`

Certified Approach 3 T2 PR #104 head:

`4cff2dc6e6d11a4b3232a6d3d70d6280a59741c4`

Fresh merged-main evidence:

- **41/41 check-runs SUCCESS**;
- T1 dependency/provider-egress guardrail — **11/0**;
- T1 active callback characterization — **41/0**;
- T2 direct legacy-fallback characterization — **25/0**;
- Compatibility Certification — full matrix + **Compatibility Gate SUCCESS**;
- **Release Gate SUCCESS**;
- WordPress.org packaged Plugin Check, Provider Sandbox and CodeQL/security — **SUCCESS**;
- deterministic T2 candidate ZIP — **51 files**, SHA-256 `368aaa5cb1a75e6df41ff17bb2e2126431b49da5e6b8dfe508c718433009fc04`;
- canonical/Linux/Windows package evidence — **byte-identical**.

(HISTORICAL) This paragraph described the T2-era candidate state before Approach 3 owner acceptance.

The package contract excludes repository-only `README.md`, `CHANGELOG.md` and `SECURITY.md`; it retains WordPress `readme.txt` and `LICENSE`.

### Final control-plane closeout

PR #59 merged as:

`9591c431e1eb56fe40ca60147afdf9f3f909a212`

Fresh push-triggered evidence on that exact `main` SHA:

- Quality #773 — **SUCCESS**;
- Compatibility #301 — **all 16 cells SUCCESS**;
- Release Artifact #252 — **SUCCESS**;
- Provider Sandbox #216 — **SUCCESS**;
- WordPress.org Submission Check #110 — **SUCCESS**;
- CodeQL/main-security #588 — **SUCCESS**.

This evidence certifies the engineering artifact and migration contract. It does not create a public tag, GitHub Release or WordPress.org publication.

## Canonical package contract

The first-stable release identity is:

- human product: **SUPCheckout for UPayments**;
- package root: `supcheckout/`;
- physical main file: `supcheckout.php`;
- plugin basename: `supcheckout/supcheckout.php`;
- text domain: `supcheckout`;
- namespace: `Simplixi\SUPCheckout`;
- current development artifact: `supcheckout-0.1.0.zip`.

The main file is `supcheckout.php` since Sub-project 0a (owner decision 2026-10-16, pre-release). It was `UPayments.php` before; real-install qualification had shown that renaming an already-active main file strands WordPress's persisted plugin basename. Until the WordPress.org readiness tranche (2026-12) a header-less transitional `supcheckout/UPayments.php` shim (Sub-project 0a Task 2b) and `src/Bootstrap/BasenameMigration.php` moved pre-rename installs' active entry to `supcheckout/supcheckout.php`, and the Release Artifact `in-place-main-file-update` cells exercised that move on real WordPress. The shim, the basename migration and those cells are removed (S2, owner ruling): the only pre-rename install, the owner's staging, moved in October 2026, and WordPress.org forbids a plugin from editing the active-plugins list. The package now ships no file named `UPayments.php`, and the release verifier refuses one. A store still active as `supcheckout/UPayments.php` that installs this package ends **deactivated** with its data unchanged; one activation of `supcheckout/supcheckout.php` recovers it. Updates are keyed to `supcheckout/supcheckout.php`. The verifier requires `supcheckout.php` with its plugin header and `Identity::MAIN_FILE = 'supcheckout.php'`, and refuses `UPayments.php` (at any depth) and `src/Bootstrap/BasenameMigration.php`.

## Bundled translations (hardening A4-01)

The package ships `languages/` (header `Domain Path: /languages`):

- `supcheckout.pot`;
- the Arabic `supcheckout-ar.po` and `supcheckout-ar.mo`;
- one `supcheckout-ar-<md5 of the script path>.json` per admin script with strings.

`Bootstrap\Translations` points WordPress at `languages/` through `lang_dir_for_domain` only when no language pack exists for the locale. The verifier accepts only flat `supcheckout*` files ending in `.pot`, `.po`, `.mo`, `.json` or `.l10n.php` there.

`tests/unit/Bootstrap/TranslationFilesConsistencyTest.php` fails when the files drift from each other or from the source. To regenerate them with WP-CLI 2.12.0 from the repository root (`$TMP` is any scratch directory outside the repository):

```bash
EXCLUDE=tests,vendor,docs,scripts,tools,node_modules,assets/admin/src,.cache,.github,languages
# 1. Template from the packaged PHP and the committed admin build.
wp i18n make-pot . languages/supcheckout.pot --slug=supcheckout --domain=supcheckout \
  --exclude="$EXCLUDE" --skip-audit \
  --headers='{"Report-Msgid-Bugs-To":"https://github.com/SimplixInnovations/supcheckout/issues"}'
# 2. Merge the template into the Arabic catalogue, then translate the new or changed entries.
wp i18n update-po languages/supcheckout.pot languages/supcheckout-ar.po
# 3. Admin script JSON. The shipped .po must keep its script strings, so never let make-json
#    touch it: make-json removes the JavaScript entries from the .po it reads, and the bundled
#    WP-CLI 2.12.0 make-json has no option to keep them (it rejects --no-purge). Run it on a
#    scratch copy; the JSON is written to languages/ and the shipped .po stays as it is.
mkdir -p "$TMP/json" && cp languages/supcheckout-ar.po "$TMP/json/supcheckout-ar.po"
wp i18n make-json "$TMP/json/supcheckout-ar.po" languages/
# 4. The .mo holds only the entries used from PHP: compile it from a copy merged with a PHP-only template.
wp i18n make-pot . "$TMP/supcheckout-php.pot" --slug=supcheckout --domain=supcheckout \
  --exclude="$EXCLUDE,assets/admin/build" --skip-audit
cp languages/supcheckout-ar.po "$TMP/supcheckout-ar.po"
wp i18n update-po "$TMP/supcheckout-php.pot" "$TMP/supcheckout-ar.po"
wp i18n make-mo "$TMP/supcheckout-ar.po" languages/supcheckout-ar.mo
```

A rebuild of the admin app changes the chunk file names, and so the JSON names. Rerun step 3 and delete the stale JSON files. The files are committed, so the release build stays byte-for-byte deterministic.

## Deterministic artifact contract

Build and verify:

```bash
bash scripts/build-release.sh dist
bash scripts/verify-release.sh dist/supcheckout-0.1.0.zip
sha256sum dist/supcheckout-0.1.0.zip
cat dist/supcheckout-0.1.0.zip.sha256
```

The builder/verifier requires:

- distribution path set and bytes from exact Git `HEAD` tree/blobs;
- no dependence on mutable worktree/staged-index state;
- sorted archive paths;
- cross-platform deterministic ZIP container bytes using stored entries rather than environment-dependent DEFLATE output;
- fixed timestamps, creator-system metadata and file modes enforced by the verifier;
- canonical, Linux and Windows CI builds whose ZIP sidecars and per-file manifests must be byte-identical;
- ZIP SHA-256 sidecar;
- sorted per-file SHA-256 manifest;
- explicit release-path allowlist;
- exactly one `supcheckout/` ZIP root;
- exact source-byte verification;
- rejection of a rehashed/self-consistent ZIP whose bytes diverge from Git HEAD;
- reproducible byte-identical output from the same source commit.

Development/control surfaces such as `.github/`, `tests/`, `docs/`, `scripts/`, Composer development metadata and analysis configs are excluded according to `.distignore` and the release allowlist.

## Platform certification rule

The Compatibility Certification matrix verifies the WooCommerce floor (10.8) plus the three newest WooCommerce minor lines, each at its latest patch, and the WordPress floor (6.9) plus the three newest WordPress minor lines, each at its latest patch. Rows that upstream declares invalid (a WooCommerce line that requires a newer WordPress) are excluded, and lines between the floor and the three newest are not verified rows. As of the 2026-12 maintenance that is WordPress 6.9.12 / 7.0.9 / 7.1.5 / 7.2 and WooCommerce 10.8.2 / 11.2.3 / 11.3.2 / 11.4.1 (`Tested up to: 7.2`, `WC tested up to: 11.4`). WordPress names a line's first release without a patch digit: `7.2` is the version WP-CLI downloads and `wp core version` reports (no `7.2.0` package exists), so every pin uses `7.2`. The other workflows' "latest" pins run WordPress 7.2 / WooCommerce 11.4.1 and their "floor" pins WordPress 6.9.12 / WooCommerce 10.8.2. `release-upstream-currentness.yml` fails closed (`STALE_UPSTREAM_CERTIFICATION`, exit 2) when a newer patch of any certified line appears, and also when upstream ships a stable WordPress or WooCommerce minor line newer than the highest certified line (`NEW_UPSTREAM_LINE wp 7.3` / `NEW_UPSTREAM_LINE wc 11.5`); prerelease, draft and release-candidate versions never count as a new line, and an unreadable upstream still ends `UNKNOWN_UPSTREAM` (exit 3); a four-part build of a certified line (such as WooCommerce `11.4.1.1`, or a WordPress `7.2.0.1` security build) is newer than its three-part pin and is `STALE_UPSTREAM_CERTIFICATION`; a stable upstream version the tool still cannot parse (such as a five-part version) ends `UNKNOWN_UPSTREAM` (exit 3), because it may be newer than the pins (in the WooCommerce releases only core-looking tags count: the repository also publishes other packages, such as `purple-1.1.0`, and `-a.N` alpha tags are prereleases). The workflow passes its read-only `GITHUB_TOKEN` to the tool, which sends it only to `api.github.com`, so the GitHub release list is read with the authenticated rate limit instead of the anonymous one. Either finding is cleared only by a re-certification change that applies this rule to the new patch or line. `Tested up to` is declared in `readme.txt` only: WordPress.org Plugin Check rejects it in the main plugin header.

## Packaged runtime certification

Release Artifact CI builds one exact candidate artifact, verifies it, transfers it through pinned upload/download actions, verifies it again, then installs that exact ZIP into real WordPress/WooCommerce.

Permanent packaged smoke includes:

- activation and Classic gateway registration;
- release support metadata and Woo feature declarations;
- Blocks registration/availability;
- real Woo order CRUD with legacy authoritative storage;
- real Woo order CRUD with HPOS authoritative storage.

The WordPress plugin is installed under slug `supcheckout` while the protected WooCommerce gateway/payment identity remains `upayments`.

## Pre-release legacy-root migration certification

Changing package root from either real pre-stable root (`simplixpay-upayments/` or `sucheckout-upayments/`) to `supcheckout/` changes the WordPress plugin basename. This is therefore not represented as an invisible same-basename auto-update.

Permanent migration cells follow the release-artifact latest and floor pins (as of the 2026-12 maintenance):

- WordPress 7.2 / WooCommerce 11.4.1 / PHP 8.3;
- WordPress 6.9.12 / WooCommerce 10.8.2 / PHP 8.3.

Each cell:

1. builds the prior certified pre-rebrand package from historical source `54b1fbcc280b92372bd93baf929d6a746cfd3959`;
2. installs/activates it as `simplixpay-upayments/UPayments.php`;
3. seeds protected merchant settings, order/payment/token/subscription metadata and cron state;
4. deactivates the legacy package;
5. installs/activates canonical `supcheckout/supcheckout.php`;
6. verifies settings/data/provider IDs/callback/cron continuity;
7. proves rollback to the legacy package remains non-destructive;
8. returns to canonical SUPCheckout;
9. removes the inactive legacy package;
10. re-verifies canonical runtime and retained data.

This is the certified path for internal/pre-release installations that used the old root.

## Protected compatibility contracts

Release rebranding must preserve, unless a future separately proven migration explicitly supersedes them:

- gateway/payment method ID `upayments`;
- settings option `woocommerce_upayments_settings`;
- callback route `wc_upayments`;
- Blocks / Store API identity `upayments`;
- historical `_upay_*` metadata;
- provider-order/token provenance identities;
- `upayments_token_identity_secret_v2` and related provenance/scope/generation state;
- cron hook `upay_process_subscriptions`;
- billing-attempt state/table;
- historical order payment-method values.

These are provider/data compatibility contracts, not first-party branding residue.

## WordPress.org submission gate

`.github/workflows/wordpress-org-submission-check.yml` is a permanent pre-submission gate. It:

- checks out the exact candidate head;
- runs the permanent submission harness;
- builds the deterministic canonical ZIP;
- verifies the ZIP before inspection;
- unpacks `supcheckout/`;
- runs the pinned official `WordPress/plugin-check-action` with slug `supcheckout` and `plugin_repo` checks;
- runs with `strict: true` and fails on any reported warning/error.

No blanket Plugin Check ignore list is allowed.

A green submission check is necessary engineering evidence but does not publish anything and does not guarantee WordPress.org manual-review approval.

## Version-promotion contract

The repository remains at development version `0.1.0` until the owner explicitly chooses the first public version.

If the version changes, use a dedicated PR and update all canonical version surfaces together, including at minimum:

- `src/Release/Identity.php`;
- plugin header in `supcheckout.php`;
- `readme.txt` stable tag/changelog;
- root `CHANGELOG.md`;
- README version badge/text;
- release documentation tied to the version.

The exact version-promotion head must pass the complete release-sensitive stack. Merged `main` must then be reverified before tagging.

## Public release contract

Only after explicit owner approval:

1. fetch exact certified `main`;
2. build deterministic ZIP from that commit;
3. verify ZIP with `scripts/verify-release.sh`;
4. verify ZIP SHA-256 against sidecar;
5. create `vX.Y.Z` on that exact commit;
6. create GitHub Release with verified ZIP/checksum/manifest;
7. submit/publish that exact package to WordPress.org under slug `supcheckout`;
8. verify the public directory metadata/package/version;
9. perform post-publication install/upgrade smoke from the real public channel.

Do not publish an artifact from:

- a synthetic PR merge ref;
- a mutable local worktree;
- an unreviewed commit;
- a different SHA than the tag;
- a candidate with mandatory checks still pending/failed/skipped.

## Repository-coordinate boundary

The canonical GitHub repository is `SimplixInnovations/supcheckout`, matching the canonical plugin slug.

Living repository URLs use that coordinate. Historical evidence and pre-stable migration fixtures retain older package/repository tokens only where semantically required to preserve true past state.

## Historical evidence

Historical Task 5 established deterministic Git-HEAD-bound packaging. Historical Task 7 established same-basename continuity and the negative proof that a physical bootstrap rename is unsafe. Historical Task 8 closed the pre-rebrand enterprise release-candidate program.

These records remain historical truth. They are not rewritten to claim that old `simplixpay-upayments` identities were already SUCheckout.

## Historical release evidence boundary — pre-Approach 3 acceptance

CI artifacts are verification artifacts, not public releases.

At that checkpoint, the latest runtime-bearing certified baseline was `82d1fdaee91ee6bde6c26dfcc7ceb974d0d59847` (PR #97). Fresh merged-main evidence is **41/41 check-runs SUCCESS**, including H12 **1936/0 PHP + 150/0 Blocks**, **20/20** compatibility plus Compatibility Gate, Release Artifact **69/0** plus Release Gate, Provider Sandbox, WordPress.org readiness **31/0** plus official packaged Plugin Check and CodeQL. At that checkpoint the canonical package was **51 files**, SHA-256 `58eba75019416f39a09211c87e7ccbcbb635834fb20bc890e9efbd5fec859655`.

The owner-accepted baseline at that time was Approach 2 (now HISTORICAL / SUPERSEDED). It was the frozen regression reference coordinate for Approach 3 work:

- Accepted baseline SHA: `0c883d609906676966002eb022a82a9656eeacc5`
- Accepted package: `supcheckout-0.1.0.zip` (51 files, SHA-256 `58eba75019416f39a09211c87e7ccbcbb635834fb20bc890e9efbd5fec859655`).

Owner technical acceptance does not authorize publication. Public tag, GitHub Release and WordPress.org submission require a separate explicit owner authorization.

Repository-only documentation/presentation commits are excluded from the installable package and therefore should not change canonical ZIP bytes. Any distributable-file change may change the hash. For one exact distributable tree, Linux CI and Windows owner builds must reproduce the same ZIP SHA-256; a differing sidecar is a release blocker.

Live repository topology, open PR/issue state and exact-head checks must be verified at the time of a release decision; historical `main`-only snapshots are not substitutes for current evidence.

Remaining owner/admin actions are controlled by `OWNER-HANDOFF.md`:

- verify the owner's local canonical remote;
- perform independent local acceptance;
- apply approved launch branding/visual acceptance;
- explicitly choose version/publication;
- tag/release/submit only after exact-main verification.
