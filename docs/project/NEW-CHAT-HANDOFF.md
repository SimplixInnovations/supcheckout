# SUPCheckout for UPayments — Continuation Handoff

**Mandatory first step:** read [`START-HERE.md`](START-HERE.md), then verify live GitHub/source/check state. Chat memory is not authority.

Use this with [`AGENTS.md`](../../AGENTS.md), [`PROJECT-STATUS.md`](PROJECT-STATUS.md), [`OWNER-HANDOFF.md`](OWNER-HANDOFF.md), [`NAMING-IDENTITY-STANDARD.md`](NAMING-IDENTITY-STANDARD.md), [`../COMPATIBILITY.md`](../COMPATIBILITY.md), and [`RELEASE-ENGINEERING.md`](RELEASE-ENGINEERING.md).

## Identity and immutable boundaries

- Product: **SUPCheckout for UPayments**
- Provider: **UPayments**
- Repository: `SimplixInnovations/supcheckout`
- Technical slug / text domain: `supcheckout`
- PHP namespace: `Simplixi\SUPCheckout`
- Package root/main file: `supcheckout/supcheckout.php` (renamed from `UPayments.php` in Sub-project 0a)
- Development version: `0.1.0`

Protected compatibility identities include `upayments`, `woocommerce_upayments_settings`, `wc_upayments`, `_upay_*`, `UPayments_order_id`, H12 token/provenance identities, subscription/billing-attempt identities, historical payment-method values, frozen Phase 9I identities, `getAPIUrlForRetreiveCards()`, and `whitelabled`.

SUPCheckout remains UPayments-only. Do not introduce generic provider routing.

## Frozen owner-accepted regression baseline

Owner technical acceptance: `OWNER_TECHNICAL_ACCEPTANCE=RELEASE_CANDIDATE_1` (recorded 2026-10-07).

- source SHA: `8f2b8af5ec1ed8bc8bc5b69417455b1c680c0243` (PR #128 squash-merged main);
- package: `supcheckout-0.1.0.zip`;
- files: 62;
- SHA-256: `8ef8869421807d0370089c03a3766964274da44213cec3a2a9729119f30bc156`.

Historical Approach 3 (superseded by Release Candidate 1, `OWNER_TECHNICAL_ACCEPTANCE=APPROACH_3`): `146d65a1c182630c1acc651cacafe30cff5f6b79` / 62 files / `0f9c4b6004b31c80b837bd1adca8cf0226abc67fc2c87d6bc3da937b1552d1dd`.

Historical Approach 2 (superseded): `0c883d609906676966002eb022a82a9656eeacc5` / 51 files / `58eba75019416f39a09211c87e7ccbcbb635834fb20bc890e9efbd5fec859655`.

Do not move this anchor without an explicit fresh owner acceptance event. Publication remains NOT AUTHORIZED.

## Merged Approach 3 history

- T1 — **DONE / VERIFIED**.
- T2 — **DONE / VERIFIED / runtime-bearing**, merged main `047cc86060efb97761d7a0cc4a3806f971ab6fe1`.
- T3 — **DONE / VERIFIED / runtime-neutral**, certified PR #107 head `f7c7d596dc4a2c8464d1acdf13dfe51028a5f9e0`, merged main `a7a8bbfc3a1dc551127b7ead897c964e95c7cec9`.
- R2 — **DONE / VERIFIED**, merged main `1c95bc9434784c705e98245f3f9d65f95f4de7ef`.
- R3 — **DONE / VERIFIED**, merged main `e1ad33819b5f4ec1e01c3feb6afd15e604f89b11`.
- R4 — **DONE / VERIFIED**, merged main `10a33b4d10e7ec4e45ba5d7a01139ce0777bf382`.
- R5 — **DONE / VERIFIED / latest runtime-bearing**, Option B / ADR-003; certified PR #116 head `6fc225fc736da107de533ba8e19a12dc5c37227d`, merged main `50170ea7f0d17b792e133a70beee48da7e2b6326`; package 62 files SHA-256 `0f9c4b6004b31c80b837bd1adca8cf0226abc67fc2c87d6bc3da937b1552d1dd`.
- Quality Platform Q1-Q19 — **DONE / VERIFIED; permanently closed at Q19**. Do not invent Q20.
- Enterprise Tasks 1-8 — **DONE / VERIFIED**.

T3 proved that a direct `return_from_upayments()` caller may not carry the GET `page` marker used by `PaymentLifecycle::handle_callback()` to infer browser mode. R5 Option B solved this with an explicit-mode seam (`handle_compat_callback`) rather than superglobal spoofing.

## Current program

Active engineering program: **SUPCheckout revamp** (see "Active engineering program" below)
Release program (open): **`external-certification-release-readiness`**
Plan: `docs/superpowers/plans/2026-09-26-external-certification-release-readiness.md`
R0/R1/E1-E3 integration milestone: **PR #108 — MERGED to `main` at `d69377d3e26831270a00151025d24cc64be9d36b`; temporary branch deleted**
Publication: **NOT AUTHORIZED**

R0, R1 and E1 are **DONE / VERIFIED and integrated through PR #108**. Repository-executable generic E2 is **DONE / CERTIFIED**.

## Latest repository-executable E3 runtime checkpoint

`540b733c29656758f2392817649fc3d4a4db585d`

At that exact SHA:

- Quality Gates / H12 — **SUCCESS**;
- Compatibility Certification — **20/20 runtime cells + Compatibility Gate SUCCESS**;
- Ecosystem Certification — **SUCCESS** across five free themes with child-theme overrides, four free cache/optimizer coexistence lanes and current-runtime legacy+HPOS lanes;
- Provider Sandbox Certification — **SUCCESS**;
- WordPress.org Submission Check — **SUCCESS**;
- Release Artifact — **SUCCESS**;
- delayed/combined/repeated Classic JS lifecycle harness — **26 PASS / 0 FAIL**;
- analytics-return characterization — **27 PASS / 0 FAIL**;
- deterministic package — 55 files / SHA-256 `01dbf672f9e18898a642a216b16fbf79dcc08511a617af9a8553d7341d87478c`.

E3 repository-executable runtime evidence is **DONE / VERIFIED** at this checkpoint.

The historical GitHub default CodeQL JavaScript/TypeScript job for `540b733c29656758f2392817649fc3d4a4db585d` did not reach a terminal verdict. Do not claim CodeQL success for that SHA. Descendant merge/release qualification still requires CodeQL/security green.

E3 does not certify paid/licensed themes/plugins, Cloudflare/Rocket Loader/server cache configurations, broad browser/device visuals, or third-party analytics deduplication.

## Current execution order

Current executable gate: **Revamp information architecture and branding from the owner (Sub-project 2+) — NEXT (owner input)** (see "Active engineering program" below). Release gate (open): **external certification & release readiness**. Next release dependency: **fresh owner acceptance of a package containing PR #138**, then live one-time acceptance. Production auth is `PRODUCTION_AUTH_CONTRACT_FOR_CHARGE_AND_TRACK_ID_STATUS=RESOLVED_ACCOUNT_SCOPED_BEARER_ONLY` (owner-run account probe `PRODUCTION-AUTH-ACCOUNT-PROBE.md`, 2026-10-13, `evidence/PRODUCTION-AUTH-ACCOUNT-PROBE-2026-10-13.md`). Release Candidate 1, and every package before PR #138, sends a non-white-label Charge that this production account rejects (HTTP 422, `paymentGateway.src` missing), so it must not be released. Release Candidate 1 is owner accepted (`OWNER_TECHNICAL_ACCEPTANCE=RELEASE_CANDIDATE_1` at `8f2b8af5ec1ed8bc8bc5b69417455b1c680c0243` (package `8ef8869421807d0370089c03a3766964274da44213cec3a2a9729119f30bc156`)), superseding Approach 3 (`146d65a1c182630c1acc651cacafe30cff5f6b79`). Publication remains NOT AUTHORIZED.

`main` now carries post-acceptance runtime: PR #133 payment lifecycle hardening, merged at `35ea66d4cb9c8395b264cd24b4844eaa268aa470`, package 62 files SHA-256 `bbb40cb2bc6bec557195689ea9335bff514082ad3353dd2e40f2057501681730`; PR #138 (non-white-label Charge fix) then changes the package to `961aa4727d030d317ec892e8d3ee47e10b209bbabfc53a8fbba8ee6ece8f3133`. Neither is **owner accepted**. Before any live evidence, the owner runs `LOCAL-FINAL-VERIFICATION.md` on an exact `main` SHA and records a fresh technical acceptance (or keeps Release Candidate 1); the production-auth probe and live acceptance must then use that accepted package. See the owner action queue in `START-HERE.md`.

R5 is **DONE / VERIFIED** (PR #116 certified head `6fc225fc736da107de533ba8e19a12dc5c37227d`, squash-merged main `50170ea7f0d17b792e133a70beee48da7e2b6326`, package 62 files SHA-256 `0f9c4b6004b31c80b837bd1adca8cf0226abc67fc2c87d6bc3da937b1552d1dd`).

R2 is **DONE / VERIFIED** (PR #110 certified head `5a4f83efa7bda0b5d6169811308800270c888d6c`, squash-merged main `1c95bc9434784c705e98245f3f9d65f95f4de7ef`, package SHA-256 `126195841942e923e3ee07cf659a42fd58bce32057dd9cc3e8a15d180d4229c3`).

R3 is **DONE / VERIFIED** (PR #112 certified head `de0162b4a1cca77c62f07290224b055902120c2a`, squash-merged main `e1ad33819b5f4ec1e01c3feb6afd15e604f89b11`, candidate package SHA-256 `070279120064a6fe558dbeef3702a10b90330b8dc79fd9f21f028cd5fefba4da` — NOT owner accepted). Its then-open recurring/HMAC/token questions are retained as historical context; the current first-release blocker/deferred-feature split below is authoritative. Automatic paid-renewal finalization stays **FAIL-CLOSED / HELD**.

1. **R3:** DONE / VERIFIED — first-card elimination, economic/identity binding, immutable cycle snapshot, parent discovery, pause/resume/cancel, held-cycle reconciliation without blind replay.
3. **R4:** DONE / VERIFIED — bounded HistoricalEnrollment (BATCH_SIZE=50), Action Scheduler group `supcheckout`, args `{parent_order_id, cycle_due_gmt, retry_attempt}`, CycleClaim remains provider-mutation authority, retries 0..3 (+1h/+6h/+24h), HELD/dispatching/ambiguous never auto-next-charge.
4. **R5:** DONE / VERIFIED — Option B / ADR-003 explicit-mode seam; legacy public compatibility methods retained; financial lifecycle is PaymentLifecycle only; legacy private verifier retired; provider egress unchanged.
5. **R6:** DONE / VERIFIED — immutable exact-head qualification and fresh owner technical re-acceptance of Release Candidate 1 completed. Runtime merged after that acceptance (PR #133) needs its own fresh acceptance; remaining work is that acceptance, external/provider release evidence and a separate explicit version/publication decision.

## R5 architecture truth (recorded)

- legacy public compatibility methods: retained
- financial lifecycle: PaymentLifecycle only
- `return_from_upayments`: explicit browser compatibility adapter
- `web_hook_handler`: explicit webhook compatibility adapter
- `check_ipn_response`: normal canonical inference
- historical direct webhook source: `$_REQUEST` canonical callback keys (`wc_order_id`, `track_id`, `requested_order_id`)
- normal WC-API: GET/POST conflict-aware inference
- legacy private verifier: retired
- provider egress: unchanged (3 sites)

For the narrower first public core one-time-payment scope, the provider-dependent contract is `PRODUCTION_AUTH_CONTRACT_FOR_CHARGE_AND_TRACK_ID_STATUS=RESOLVED_ACCOUNT_SCOPED_BEARER_ONLY` (2026-10-13, account-scoped, packages containing PR #138). saved-card/token persistence: FUTURE FEATURE GATE. auto-deduct capture/cycle identity: FUTURE RECURRING GATE. Webhook signature mechanics remain future defense-in-depth and sandbox credential-family migration remains a future test-infrastructure gate. Do not promote deferred surfaces into first-release production claims.

## Release gate: production auth (resolved 2026-10-13)

R5 is closed at certified head `6fc225fc736da107de533ba8e19a12dc5c37227d` / merged main `50170ea7f0d17b792e133a70beee48da7e2b6326`. Owner acceptance recorded at that time: `OWNER_TECHNICAL_ACCEPTANCE=APPROACH_3` (since superseded by `OWNER_TECHNICAL_ACCEPTANCE=RELEASE_CANDIDATE_1`). Publication unauthorized.

The production-auth blocker can be cleared without waiting for a provider reply (owner decision, 2026-10-08): run the owner-only account probe in `PRODUCTION-AUTH-ACCOUNT-PROBE.md`. The full ordered owner action queue, the PHP 8.4 CI watch item and the contributor commit-email requirement are in `START-HERE.md` §13 "Owner action queue".

## Active engineering program: SUPCheckout revamp (reconciled 2026-12-21)

Spec: `docs/superpowers/specs/2026-10-16-supcheckout-revamp-design.md` (Sub-projects 0–5; Sub-project 5 holds final owner acceptance, live acceptance and release).

- Sub-project 0a clean core — **DONE / VERIFIED, staging-rehearsed** 2026-10-17 (`evidence/SUBPROJECT-0A-CLEAN-CORE-2026-10-17.md`).
- Sub-project 0b takeover engine — **Tasks 1–12 merged**: #173 `88d216f` Keys registry, #174 `c6c59a0` state machine/journal, #175 `4177e72` Keys routing/window model, #176 `7018b1d` preflight, #177 `3778226` copier/runner, #179 `8c97f40` callback routes, #180 `fce67ec` cutover, #181 `2b94185` CLI + paused boot, #182 `d1a4a2f` rollback/abort, #183 `e5dde26` finalize, #184 `86c65ba` migration matrix. Full SHAs in `PROJECT-STATUS.md`.
- Takeover Migration Matrix (official 2.0.5 / 2.2.1 / 3.0.0 / 3.1.1 × HPOS/legacy, pre-0b lane, 10,000 orders) — **green on `main` at `86c65ba73bd8cc7adba18dea47b46b7dcd8ac41b`**; permanent quality control.
- The 0b takeover staging rehearsal PASSED on 2026-10-18 (`docs/project/evidence/TAKEOVER-REHEARSAL-2026-10-18.md`): preflight blocked correctly during a UPayments sandbox outage; then the switch, an in-flight payment from the official plugin, rollback with reactivation, a second switch and a forced Finalize all behaved as designed. Its two findings were fixed in #185.
- Sub-project 0c onboarding backend (services + REST) — **Tasks 1–10** (plan `docs/superpowers/plans/2026-10-18-subproject-0c-onboarding-backend.md`; #190 `032d9a4` Onboarding service, #191 `41a2b1c` cache purge, then Tasks 3–10). No UI: the wizard moves to Sub-project 2 (owner decision 2026-10-18). Admin-only `supcheckout/v1` (12 routes full boot / 8 paused): `manage_woocommerce` everywhere, explicit `wp_rest` nonce on writes (an Application Password alone gets 403 `supcheckout_nonce_invalid`), boolean consent flags defaulting to false, unknown parameters refused. Long work runs through Action Scheduler and needs WP-Cron (otherwise `runner.stalled`). Boundary: `docs/COMPATIBILITY.md`; certification and security review: `evidence/SUBPROJECT-0C-ONBOARDING-BACKEND-2026-10-19.md`. Tasks 4–10 merged through PR #194 (`5dce3f1d1397d455baa4b4bfe64ef3f89184de6e`) after every exact-head workflow succeeded at `b48badf1f1c81284546ac4c3be62ca211201676f`.
- Sub-project 0c owner staging review — **DONE / OWNER-VERIFIED** (2026-10-22) (all seven setup checks passed, with the optional sandbox test payment deferred to the setup screen, on the My Organic World staging copy, WCML per-currency checkout visibility passed, and a sandbox AED card order completed as Processing with Payment Status CAPTURED; the automatic LiteSpeed purge on a REST switch or rollback is covered by the real-plugin CI cell, and confirming it on the live store's real takeover is on the owner manual test list). Evidence: `docs/project/evidence/SUBPROJECT-0C-OWNER-STAGING-REVIEW-2026-10-22.md`.
- Sub-project 1 design-token system and admin component library — **DONE / VERIFIED** (plan `docs/superpowers/plans/2026-10-19-subproject-1-design-system.md`; PRs #195–#197, #199, #200, #202–#209 and #211; last merge `453e103bd5dc2c81f35e65520ac29dfa9182fbc5`). Brand-ready, not branded: the `--sup-*` token system and the accessible React component library, with a committed deterministic build and the permanent Admin UI Certification (`.github/workflows/admin-ui-certification.yml`). Package 224 files, SHA-256 `2e1f7c0349db7a6ab6709de35dc47099609a8a8c761f4a577b2006555fbe4af4` (not owner accepted). Evidence, the SP2 rules carried from SP1 and the owner manual test list: `evidence/SUBPROJECT-1-DESIGN-SYSTEM-2026-10-21.md`.
- Owner decision 2026-10-20 (binding): the owner shares the full revamp, branding and information architecture only once functionality, security and performance are verified. The program after Sub-project 1 is therefore a hardening program: a full audit of functionality, security and performance, then a fix loop. Sub-project 2 screens, the wizard IA, the menu structure and the visual checkout redesign wait for the owner's information architecture and branding.
- Hardening program (repository-executable fix loop) — **DONE / VERIFIED** (2026-10-23).
  - **Audit:** six audits A1 to A6 (payment, security, performance, compatibility, takeover/onboarding, code quality) found 50 findings before dedupe: 2 Critical, 3 High, 18 Medium, 27 Low. Each was verified adversarially.
  - **Fixes:**
    - #215 `376c482` (A1-02);
    - batch 1 #221 `e3884ca`;
    - batch 2 #222 `3575721`, with 97/97 checks at exact head `1302568`;
    - batch 3 #223 `f3e207d` (R1-1, R1-2), with 97/97 checks at exact head `8a8306c`;
    - batch 4 #226 `eed5bbd` (`hardening/batch-4`): A1-03 note dedupe, note-lock token release, N-2, N-3, M-5 rest, O4 copy, A2-02 revised (https-only live links, with an `*.upayments.com` http to https upgrade), H12-META, AS-1 and the Subscription test-isolation fix;
    - batches 5 and 6 on `hardening/batch-5`, #228 `9837386` (97/97 checks at exact head `2769200`): batch 5 fixes the safe "left on purpose" items (owner instruction 2026-10-25): A1-11 (paid orders go to Processing on a fresh install; a stored setting keeps its value), A4-05 rest (RTL-safe Classic and Blocks checkout UI with logical properties), A4-08 (the product subscription opt-out follows the WPML original) and U2 N-1 (the sweep unschedules a lost reconcile event, so the bounded checks resume); A6-08 is closed by design. Batch 6 fixes A6-06: PHPStan analyses all of `src/` at level 5 against the official WordPress 6.9 and WooCommerce 10.8 stubs, with no baseline (89 errors to 0, runtime-neutral). The remaining recorded items are closed by design or wait on provider answers (subscriptions stay gated by A1-01).
    - OL-1 and R-1, raised during the loop, fixed in batch 2.
  - **Owner decision 2026-10-22 "Block auto-charges" (A1-01):** no auto-deduct is sent until success can be verified.
  - **Parked:** none. A2-02 (https-only live redirect) is fixed in hardening batch 4 (`hardening/batch-4`), revised by the UPayments question 12 evidence: in live mode an https link passes, an http link on `upayments.com` or a subdomain is upgraded to https, and any other non-https link fails closed. Nothing is parked.
  - **H12-META:** H12-META was a real WooCommerce meta-read defect: the historical order-meta read assumed index 0 and called a `WC_Meta_Data::get_value()` that WooCommerce lacks, so on real stores save-card, selected-card and subscription checkout failed closed at the persistence readback and Phase 9I could not run. Fixed in batch 4 as an H12 contract repair (not a widening), with real-WooCommerce doubles and an integration test in every Compatibility cell. The owner staging check of save-card, selected-card and subscription checkout is deferred until UPayments enables white-label.
  - **Tooling backlog:** none. A6-06 is fixed in hardening batch 6 (shipped with batch 5): PHPStan analyses all of `src/` at level 5 against the official WordPress 6.9 and WooCommerce 10.8 stubs, with no baseline. It went from 89 errors to 0 (numbers in the evidence file).
  - **Package:** 233 files, SHA-256 `f16aeecbc19642324573bc6e174414d6776c16ac07a0955d0fd2d7b2e27d7ba9` at the batches 5 and 6 head (not owner accepted; historical since the 2026-12 maintenance). The batch 4 package `2a8e1aba7e056151a5995c9147eccfd2700efe866ac7b8c36ed87f2b17def6db` and the owner-verified batch 3 package `f86744833a196a6eef7bcff5f79bd179face94dd0ad42b7f90bb5c6d091502d8` are historical.
  - **Evidence:** the units, the recorded-not-fixed items and the owner items: `evidence/HARDENING-PROGRAM-2026-10-23.md`.
  - **Threat model:** the dated entry-point census addendum is in `SECURITY-THREAT-MODEL.md`.
- Owner staging verification of the hardened package — **DONE / OWNER-VERIFIED** (2026-10-24): the owner installed the 233-file package (`main` @ `f3e207d`, installed-tree fingerprint `f236d64d7655254cb4b77c48a9d240020aa9f5184c51d6ba3432689722cb172d`) on the My Organic World staging copy; setup checks, English and Arabic checkout in KWD, AED and OMR, two sandbox payments (CAPTURED), the write-only API key, the paused-renewals note and the final-switch refusal of the official plugin all passed; the new `currency_decimals` check warned once and passed after the owner set AED, SAR and QAR to 2 decimals. The package is not owner accepted as a release. [Evidence](evidence/OWNER-STAGING-VERIFICATION-HARDENED-2026-10-24.md).
- Maintenance 2026-12 (`maintenance/2026-12`, its PR is the task ledger; not owner accepted): dependency and audit maintenance (`setup-python` v7.1.0, `setup-node` v7.2.0, PHPUnit 13.4.5, PHPStan 2.3.4, `@wordpress/scripts` 37.3.0, Playwright 1.65.2 with every browser-install job on `ubuntu-24.04`, the rebuilt admin bundle; the 2026-11-15 allow-list resolved, cross-spawn and minimatch 11 fixes adopted, eight development-only glob, minimatch and css-what advisories allow-listed to 2027-03-04 or 2027-03-21; `setup-php` 2.41.0 held until it ages), and WordPress 6.9.12, 7.0.9, 7.1.5 and 7.2 and WooCommerce 11.4 certified (`WC tested up to: 11.4`; `Tested up to` declared in `readme.txt` only, as WordPress.org Plugin Check now requires); 20 Compatibility cells on the WooCommerce floor plus the three newest minor lines (10.8.2, 11.2.3, 11.3.2, 11.4.1). Package 233 files; merged `b02b585` (#238).
- UPayments request signing (squash-merged through PR #248 to `main` at `2405364` on 2026-12-21; match-head `e809255`, main's tree equals the head's tree `c34b646`; post-merge CI on `main` `2405364` green across all 12 workflows; not owner accepted): every UPayments API request is signed with HMAC-SHA256 using the merchant Secret Key (HMAC), a new write-only gateway setting; UPayments production rejects unsigned requests from 2026-12-31 (Kuwait time). With no Secret Key, SUPCheckout sends no request and fails closed. Package 236 files, SHA-256 `5c77291b8aec51588e5133e393edcb7d561a24cae4d423a3894a50a73cdce115`.
- WordPress.org readiness tranche (squash-merged through PR #250 to `main` at `1c41845` on 2026-12-22; match-head `b8a76a3`, main's tree equals the head's tree `c1a0404`; all 98 checks green on that head; post-merge CI on `main` `1c41845` green across all 12 workflows (one release cell rerun after a failed WooCommerce download); not owner accepted; publication remains NOT AUTHORIZED): Task 1, takeover directory compliance: SUPCheckout never programmatically activates the official UPayments plugin (the ReactivationGuard and the REST/CLI deactivate/reactivate consents are removed; those flags are accepted and ignored), Finalize is report-only for the official plugin's own data, multisite sitemeta is read, the update-checker names belong to the official plugin only when they carry a version suffix (R1), and the official 3.2.6 matrix seed was added. Task 2, own names on fresh installs (B3): a store with no legacy footprint records takeover state finalized + fresh_install, so `Keys` gives `supcheckout` names (gateway/payment method/Blocks `supcheckout`, `woocommerce_supcheckout_settings`, the supcheckout route/options/cron/table, `_supcheckout_*` meta, product type `supcheckout_subscription`); any legacy signal leaves it idle; unknown records a 15-minute retry marker and no decision; `wc_upayments` is served forever; historical order `payment_method` is never rewritten; `custom_type` and `_custom_field_id` stay on legacy-data stores; I-6: the callback refuses track IDs outside `StatusVerifier::TRACK_ID_PATTERN`. Task 3, directory compliance: readme External services; LICENSE MIT plus the upstream MIT notice, and Credits; the `UPayments.php` shim and `BasenameMigration` removed; headers `Requires Plugins: woocommerce` and `Contributors: simplixinnovations`; request input sanitized and SQL prepared; the unwired admin bundle left out of the package (S6); the currentness check reads four-part versions and `-a.N` tags, with GitHub auth; a WordPress privacy exporter/eraser for UPayments tokens; the staging sanitizer removes customer tokens and the identity secrets; lucide-react 1.88.0 with the 16 visual baselines regenerated; a new Release Artifact job, `packaged-fresh-install`. Local gates at `146dc6a`: PHPUnit 1717 tests, 0 failures; `composer quality` rc 0; 60/60 harnesses; npm quality 44 suites / 489 tests; `npm run audit:full` PASS. Integration, Compatibility, takeover matrix, Admin UI browser/visual, Plugin Check and CodeQL are CI-only; all 98 checks were green on the PR's head `b8a76a3`. Package at the #250 merge (history): 149 files (down from 236, because `assets/admin` is excluded and the shim is gone), SHA-256 `0d4e2b32a06c3a50cde7c5feac5b3b17891311a2bd28b27d2380738cfd77d416`, from two byte-identical builds; not owner accepted. Next after that tranche, in order: (1) non-terminal provider result handling (characterize first; done in PR #252); (2) webhook signature verification once a stable documented contract exists; (3) A1-01 verified renewals (opening the gate is an owner decision); (4) A1-08 token capture only when exactly one new card appears; (5) Q3/Q4/Q7 documented as fail-closed limits; (6) the WordPress.org submission package and checklist (slug `supcheckout`, under the simplixinnovations account; the owner uploads). The owner gate for revamp IA/branding (Sub-project 2+) stays last. Dependabot #246 and #247 were held under the release-age policy of that time (14 days; 3 days since the owner decision of 2026-12-23) and are superseded by `maintenance/audit-2026-12-22`, which keeps the WordPress stubs at the plugin floor; #249 (lucide) was superseded by this branch.
- Long UPayments payment links (squash-merged through PR #251 to `main` at `5bb8683`; post-merge CI on `main` `5bb8683` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): payment links returned by UPayments are accepted up to 2048 characters (was 250; the documented white-label links are longer); an accepted Charge without a usable link is recorded on the order without replacing an earlier attempt, with a private order note. The evidence is UPayments documentation examples, our code and unit tests; it has not been observed on a real account. Hosted-page stores were not affected. Package at the #251 merge (history): 149 files, SHA-256 `6db6fa7095bc5eaa0ad5f24d913279781756172e0fb75297812f16459e3a8e49`, from two byte-identical builds; not owner accepted. UPayments results that are not final (squash-merged through PR #252 to `main` at `b36a8cb`; post-merge CI on `main` `b36a8cb` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): a decline or cancellation that UPayments has not marked as final is checked again, and a final result is never replaced by an older answer that is not final (`CHANGELOG.md`, "Payments: results UPayments has not marked as final"). The CI test environment also retries the WordPress and WooCommerce downloads (up to 3 tries; versions are still asserted). Local gates at `d438655`: PHPUnit 1737 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; npm quality passes. Package at the #252 merge (history): 150 files, SHA-256 `44309ab6570efea9658858296f961c5b2ccb29c3466985246277db357f9f6e2b`, from two byte-identical builds; not owner accepted. Payments whose notification and return never arrived (squash-merged through PR #253 to `main` at `0b1b790`; post-merge CI on `main` `0b1b790` green across all 12 workflows (one ecosystem cell rerun after WordPress.org answered a download with HTTP 502); not owner accepted; publication remains NOT AUTHORIZED): when neither the UPayments notification nor the customer's return arrives, SUPCheckout asks UPayments which track the payment session has and checks it with the authenticated status check; the lookup's answer never decides a payment (`CHANGELOG.md`, "Payments whose notification and return never arrived"). Evidence limit: a session lookup that finds a paid payment has never been observed; UPayments only documents it. Local gates at `f8e225a`: PHPUnit 1848 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; independent review and two scoped re-reviews approved. Package at the #253 merge (history): 151 files, SHA-256 `726ff62a774a15ec2c35a1d160cd94c1d8a9b244ebe6005fe2f1f189c47e1617`, from two byte-identical builds; not owner accepted. The renewal card of a subscription bought with a new card, and the complete Arabic translation (squash-merged through PR #254 to `main` at `e744a08`; match-head `ddb0d15`, main's tree equals the head's tree `e60b9bf`; post-merge CI on `main` `e744a08` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): the UPayments card token is stored as the renewal card only when exactly one new card appears, otherwise the subscription is paused and shown as "Card needed", and all 373 texts have Arabic, machine-drafted, with the owner's review pending (`CHANGELOG.md`, "The renewal card of a subscription bought with a new card (A1-08)" and "Arabic"). Owner decisions (2026-12-22): that exactly-one-new-card rule; the automatic-renewal gate stays closed and automatic recurring `VERIFIED_SUCCESS` remains FAIL-CLOSED. Evidence limit: nothing here has been observed with UPayments (when a new card appears in the list, whether card tokens stay the same). Local gates at `2e36ae3`: PHPUnit 1990 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; independent review and two scoped re-reviews approved. Package at the #254 merge (history): 154 files, SHA-256 `c62eab4904eb1b92c54773e9ff02df20112a0d8128ff7adbcd5dfc7af72122cb`, from two byte-identical builds; release verification passed; not owner accepted; it was the package the owner was testing on staging before the live switch, until the #256 package replaced it. Rollback safety (squash-merged through PR #256 to `main` at `95d6930` on 2026-12-22; match-head `fae76dc`, main's tree equals the head's tree `753fd4d`; all 98 checks green on that head; post-merge CI on `main` `95d6930` is pending verification; not owner accepted; publication remains NOT AUTHORIZED): a rollback names an order it cannot save, records payments on it, and never drops an unproven value (`CHANGELOG.md`, "A rollback that meets an order it cannot save"). It is the intended version for the owner's live switch, after a short staging check. Local gates at `a429eea`: PHPUnit 2020 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5. Independent review approved at `a429eea` after one fix round (624 comparison runs against main, 115 kills each with a completed rerun, the order storage proven for every run). Accepted limit: a retry count, last attempt date or last failure reason that the official plugin deletes while that order's clean-up is open can come back; it never leads to a second charge. Package at the #256 merge (history): 156 files, SHA-256 `47a8a9fe824d6ca49cff47398c2c1f34d8997a683a208b5294094c1e104d2fd1`, from two byte-identical builds; release verification passed; not owner accepted; it is the package sent to the owner for the staging test before the live switch, and it replaces the `e744a08` package there. Groundwork for verified subscription renewals (A1-01, first half; PR #255, branch `feat/renewal-verification`, on top of #256 with `main` brought in by merge commit `9b70ae4`; the PR is open and is the task ledger; not owner accepted; publication remains NOT AUTHORIZED): renewal orders, one request per billing cycle and held cycles are built behind the closed gate (`CHANGELOG.md`, "Automatic subscription renewals: groundwork, still switched off"). Automatic renewals stay blocked (`can_verify_success()` is a literal `false`; automatic recurring `VERIFIED_SUCCESS` remains FAIL-CLOSED; opening it is an owner decision with the conditions in its docblock), and no request, renewal order or claim write happens today. With the merge, the clean-up saves the record of a billing difference and reads it back before it removes a copy; without that proof the order keeps both copies, is named and stays held. The two protections the rollback review found without a test now have one each. Local gates at `7b0b83b`: PHPUnit 2218 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; four renewals runtime tests and the rollback test on both order storages (SQLite). Independent review, with four scoped re-reviews, approved before the merge; the review of the merge itself is running. Pending: the PR's exact-head CI, including the billing-table upgrade and two parallel workers on MySQL and the takeover matrix. Current development package: 162 files, SHA-256 `2ee2994bb22b588f194342be566e08b013973f8dad623698e8c4e875ed4760bc`, from two byte-identical builds; release verification passed; not owner accepted. Next after this tranche, in order: the second half of verified renewals (settlement and the merchant tool, gate closed), then verification of the UPayments webhook signature, then the WordPress.org package and checklist. Owner side: the staging test of `95d6930`, then the live switch before UPayments refuses unsigned requests on 2026-12-31 (Kuwait time).
- Current executable gate: **Revamp information architecture and branding from the owner (Sub-project 2+) — NEXT (owner input)**.
- Sub-project 2 admin screens begin only after the owner shares the information architecture and branding; then Sub-projects 3–5.

## Permanent invariants

- Browser/provider routing data is not payment truth.
- Charge creation is not capture.
- Paid state requires authenticated provider verification bound to correct order/attempt/economics.
- Finalized Woo order amount/currency is authoritative; `products[]` is descriptive.
- No blind retry of non-idempotent Charge/refund/auto-deduct mutations.
- Ambiguous identity fails closed.
- Runtime fixes use RED → minimal GREEN → exact-head full recertification.

## Main-rule/release controls

Required protected-branch checks are `Governance`, `H12 Regression Harness`, `Compatibility Gate`, `Release Gate` and `Admin UI Gate` (added 2026-10-21 with owner approval). Fresh live qualification also accounts for CodeQL/security, Provider Sandbox, WordPress.org Submission Check, deterministic release evidence, dependency audit and review-thread resolution.

## External/manual boundary

Do not claim repository automation proves production merchant payment completion, real wallet/device behavior, WPML/WCML/multilingual/multicurrency/RTL, broad browser/theme/accessibility, representative load, penetration/PCI/legal attestation, live non-idempotent subscription auto-deduction, or unexecuted paid/licensed/vendor infrastructure.

Live GitHub/source/check state always wins over this handoff.
