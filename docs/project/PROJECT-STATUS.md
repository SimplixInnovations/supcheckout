# SUPCheckout for UPayments — Project Status

**Status document:** canonical living engineering state
**Last reconciled:** 2026-12-21
**Canonical repository:** `SimplixInnovations/supcheckout`
**Development version:** `0.1.0`
**Owner technical acceptance:** **ACCEPTED for Release Candidate 1** (`OWNER_TECHNICAL_ACCEPTANCE=RELEASE_CANDIDATE_1`, recorded 2026-10-07)
**Accepted Release Candidate 1 source:** **`8f2b8af5ec1ed8bc8bc5b69417455b1c680c0243`** (PR #128 squash-merged main)
**Accepted Release Candidate 1 package:** `supcheckout-0.1.0.zip` — 62 files / SHA-256 `8ef8869421807d0370089c03a3766964274da44213cec3a2a9729119f30bc156`
**Historical Approach 3 acceptance (superseded):** `OWNER_TECHNICAL_ACCEPTANCE=APPROACH_3` at `146d65a1c182630c1acc651cacafe30cff5f6b79` / 62 files / `0f9c4b6004b31c80b837bd1adca8cf0226abc67fc2c87d6bc3da937b1552d1dd`
**Historical Approach 2 baseline (superseded):** `0c883d609906676966002eb022a82a9656eeacc5`
**Historical Approach 2 package:** `supcheckout-0.1.0.zip` — 51 files / SHA-256 `58eba75019416f39a09211c87e7ccbcbb635834fb20bc890e9efbd5fec859655`

> Live GitHub source, exact-head checks and package evidence override this document if they differ. Historical milestone records stay historical; this file records current engineering truth.

## Executive status

| Area | Current state |
|---|---|
| Product | **SUPCheckout for UPayments** |
| Provider scope | **UPayments only** |
| Technical slug / text domain | `supcheckout` |
| PHP namespace | `Simplixi\SUPCheckout` |
| Main file | `supcheckout/supcheckout.php` — renamed from `UPayments.php` in Sub-project 0a (owner decision 2026-10-16, pre-release) |
| Approach 2 | **HISTORICAL / SUPERSEDED OWNER-ACCEPTED BASELINE** |
| Approach 3 | **HISTORICAL / SUPERSEDED OWNER-ACCEPTED BASELINE** |
| Release Candidate 1 | **CURRENT OWNER-ACCEPTED TECHNICAL BASELINE** |
| Quality Platform Q1-Q19 | **DONE / VERIFIED — permanently closed at Q19** |
| Final pre-clone runtime/QA closure | **DONE / VERIFIED — PR #75** |
| Approach 3 T1 | **DONE / VERIFIED** |
| Approach 3 T2 | **DONE / VERIFIED / runtime-bearing** |
| Approach 3 T3 | **DONE / VERIFIED / runtime-neutral** |
| Latest integrated post-T3 milestone main | `d69377d3e26831270a00151025d24cc64be9d36b` |
| Active program | **SUPCheckout revamp** — spec `docs/superpowers/specs/2026-10-16-supcheckout-revamp-design.md`; see "Revamp program" below. The release program `external-certification-release-readiness` stays open until Sub-project 5 |
| E2 repository-executable generic | **DONE / CERTIFIED** |
| E3 repository-executable runtime evidence | **DONE / VERIFIED** |
| Latest E3 runtime checkpoint | `540b733c29656758f2392817649fc3d4a4db585d` |
| R2 | **DONE / VERIFIED** — PR #110 head `5a4f83efa7bda0b5d6169811308800270c888d6c`, merged main `1c95bc9434784c705e98245f3f9d65f95f4de7ef`; package SHA-256 `126195841942e923e3ee07cf659a42fd58bce32057dd9cc3e8a15d180d4229c3` |
| R3 | **DONE / VERIFIED** — PR #112 certified head `de0162b4a1cca77c62f07290224b055902120c2a`, merged main `e1ad33819b5f4ec1e01c3feb6afd15e604f89b11`; candidate package SHA-256 `070279120064a6fe558dbeef3702a10b90330b8dc79fd9f21f028cd5fefba4da` (NOT owner accepted) |
| R4 | **DONE / VERIFIED** — PR #114 certified head `1f48d0669af2a8e9fd9559a35568b6ce33ce4a6a`, merged main `10a33b4d10e7ec4e45ba5d7a01139ce0777bf382`; package 62 files SHA-256 `2543c2a0bfdba53e8968bd1a09b263a3a2b7bd02a11eabd41c102aa5d6dc7b8b` (NOT owner accepted) |
| R5 | **DONE / VERIFIED** — PR #116 certified head `6fc225fc736da107de533ba8e19a12dc5c37227d`, merged main `50170ea7f0d17b792e133a70beee48da7e2b6326`; package 62 files SHA-256 `0f9c4b6004b31c80b837bd1adca8cf0226abc67fc2c87d6bc3da937b1552d1dd` (NOT owner accepted) |
| Current executable gate | **Revamp information architecture and branding from the owner (Sub-project 2+) — NEXT (owner input)** (the hardening program's fix loop is done; owner decision 2026-10-20). Sub-project 2 admin screens begin only after the owner shares the information architecture and branding |
| Release gate | **external certification & release readiness — open**; spec §9 places its owner acceptance and live acceptance in Sub-project 5 |
| Post-acceptance runtime on `main` | PR #133 payment lifecycle hardening (2026-10-10 review), merged main `35ea66d4cb9c8395b264cd24b4844eaa268aa470`; package 62 files SHA-256 `bbb40cb2bc6bec557195689ea9335bff514082ad3353dd2e40f2057501681730`; then PR #138 non-white-label Charge fix, package `961aa4727d030d317ec892e8d3ee47e10b209bbabfc53a8fbba8ee6ece8f3133`; **NOT owner accepted** |
| Owner step before live evidence | **Fresh technical acceptance of the current `main` package** (`LOCAL-FINAL-VERIFICATION.md`). Live evidence must be produced with the package that will be released, not Release Candidate 1. |
| Next release dependency | **Fresh owner acceptance of a package containing PR #138**, then live one-time acceptance. Production auth: `PRODUCTION_AUTH_CONTRACT_FOR_CHARGE_AND_TRACK_ID_STATUS=RESOLVED_ACCOUNT_SCOPED_BEARER_ONLY` (owner-run account probe, 2026-10-13, [evidence](evidence/PRODUCTION-AUTH-ACCOUNT-PROBE-2026-10-13.md), runbook [`PRODUCTION-AUTH-ACCOUNT-PROBE.md`](PRODUCTION-AUTH-ACCOUNT-PROBE.md)) |
| Sub-project 0a clean core | **DONE / VERIFIED, staging-rehearsed** (2026-10-17) |
| Sub-project 0b takeover engine | **Tasks 1–12 merged**; Takeover Migration Matrix green on `main` `86c65ba73bd8cc7adba18dea47b46b7dcd8ac41b` |
| Sub-project 0c onboarding backend | **Tasks 1–10 merged** (PR #194 `5dce3f1d1397d455baa4b4bfe64ef3f89184de6e`) — services + admin-only `supcheckout/v1` REST API, no UI (wizard in Sub-project 2); its 134-file package is historical, superseded by Sub-project 1; owner staging review **DONE / OWNER-VERIFIED** (2026-10-22) |
| Sub-project 1 design system | **DONE / VERIFIED** — PRs #195–#197, #199, #200, #202–#209 and #211; last merge `453e103bd5dc2c81f35e65520ac29dfa9182fbc5`; package 224 files, SHA-256 `2e1f7c0349db7a6ab6709de35dc47099609a8a8c761f4a577b2006555fbe4af4` (historical, superseded by the hardening package) |
| Owner staging verification | Owner staging verification of the hardened package — **DONE / OWNER-VERIFIED** (2026-10-24) — [evidence](evidence/OWNER-STAGING-VERIFICATION-HARDENED-2026-10-24.md); verified package 233 files, SHA-256 `f86744833a196a6eef7bcff5f79bd179face94dd0ad42b7f90bb5c6d091502d8` (batch 3, now historical; not owner accepted) |
| Hardening program | Hardening program (repository-executable fix loop) — **DONE / VERIFIED**: batch 1 #221 `e3884ca`, batch 2 #222 `3575721`, batch 3 #223 `f3e207d` (R1-1, R1-2), batch 4 #226 `eed5bbd` (`hardening/batch-4`: residuals, A2-02, H12-META, AS-1), batches 5 and 6 on `hardening/batch-5` (A1-11, A4-05 rest, A4-08, N-1, A6-06) merged through #228 (`9837386`); hardening package 233 files, SHA-256 `f16aeecbc19642324573bc6e174414d6776c16ac07a0955d0fd2d7b2e27d7ba9` (historical); [evidence](evidence/HARDENING-PROGRAM-2026-10-23.md) |
| Current development package | The signature check of UPayments notifications (branch `feat/webhook-signature`), on top of kept notifications while UPayments cannot be asked (#261), the groundwork for verified subscription renewals, still switched off (#255), a rollback that meets an order it cannot save (#256), the renewal card of a new-card subscription and the complete Arabic translation (#254), payments whose notification and return never arrived (#253), UPayments results that are not final (#252), long UPayments payment links (#251), WordPress.org readiness (#250), UPayments request signing (HMAC) and Maintenance 2026-12 (WordPress 6.9.12, 7.0.9, 7.1.5 and 7.2 and WooCommerce 11.4 certified): 166 files, SHA-256 `f5c226a0c42ecdd8d1a8135b1125477ece0fe0507a686cfe765d87acb91150fd` (NOT owner accepted) |
| Public tag / GitHub Release | **NOT CREATED / NOT AUTHORIZED** |
| WordPress.org publication | **NOT PERFORMED / NOT AUTHORIZED** |

No Q20 is justified. New work uses named bounded engineering tranches.

## Frozen regression authority

| Field | Value |
|---|---|
| Owner-accepted Release Candidate 1 source | `8f2b8af5ec1ed8bc8bc5b69417455b1c680c0243` |
| Accepted package | `supcheckout-0.1.0.zip` |
| Accepted package files | `62` |
| Accepted package SHA-256 | `8ef8869421807d0370089c03a3766964274da44213cec3a2a9729119f30bc156` |
| Historical Approach 3 (superseded) | `146d65a1c182630c1acc651cacafe30cff5f6b79` / 62 files / `0f9c4b6004b31c80b837bd1adca8cf0226abc67fc2c87d6bc3da937b1552d1dd` |
| Historical Approach 2 package (superseded) | 51 files / `58eba75019416f39a09211c87e7ccbcbb635834fb20bc890e9efbd5fec859655` |

Release Candidate 1 is the current owner-accepted technical baseline; it supersedes Approach 3. A fresh explicit owner acceptance event is required to replace it. Technical acceptance does not authorize publication, provider outreach or a live transaction. Publication remains **NOT AUTHORIZED**. Unresolved provider contracts remain uncertified.

## Approach 3 merged coordinate

T3 was squash-merged through PR #107 to `a7a8bbfc3a1dc551127b7ead897c964e95c7cec9`. Its exact certified PR head was `f7c7d596dc4a2c8464d1acdf13dfe51028a5f9e0`.

T3 is runtime-neutral and permanently characterizes `WC_Upayments::return_from_upayments()`, `WC_Upayments::web_hook_handler()`, and private `WC_Upayments::verify_payment_status()`.

Direct callers of `return_from_upayments()` may not carry the WC-API GET `page` marker used by `PaymentLifecycle::handle_callback()` for browser-mode inference. T3 therefore does **not** authorize naive T4 delegation.

The completed post-T3 R0/R1/E1-E3 milestone was squash-merged through PR #108 to `main` at `d69377d3e26831270a00151025d24cc64be9d36b`. T2 `047cc86060efb97761d7a0cc4a3806f971ab6fe1` remains the last separately tracked runtime-bearing Approach 3 tranche before that integrated milestone.

## Post-T3 hardening

Canonical plan: [`../superpowers/plans/2026-09-10-post-t3-ecosystem-hardening.md`](../superpowers/plans/2026-09-10-post-t3-ecosystem-hardening.md).

Completed integration milestone: PR #108 / R0/R1/E1-E3, squash-merged to `main` at `d69377d3e26831270a00151025d24cc64be9d36b`. The temporary branch was deleted after merge.

E3 repository-executable exact-head checkpoint:

`540b733c29656758f2392817649fc3d4a4db585d`

At that exact SHA:

- Quality Gates / H12 — **SUCCESS**;
- Compatibility Certification — **20/20 runtime cells + Compatibility Gate SUCCESS**;
- Ecosystem Certification — **five free parent themes with real child-theme overrides, four free cache/optimizer coexistence lanes, current-runtime legacy+HPOS lanes + Ecosystem Gate SUCCESS**;
- Provider Sandbox Certification — **SUCCESS**;
- WordPress.org Submission Check — **SUCCESS**;
- Release Artifact — **SUCCESS**;
- delayed/combined/repeated Classic JS lifecycle harness — **26 PASS / 0 FAIL**;
- analytics-return characterization — **27 PASS / 0 FAIL**;
- deterministic installable package — **55 files**, SHA-256 `01dbf672f9e18898a642a216b16fbf79dcc08511a617af9a8553d7341d87478c`.

The GitHub default CodeQL JavaScript/TypeScript job for this historical checkpoint did **not** reach a terminal verdict. That nonterminal hosted-security result is not a plugin failure, but it is also not a success claim. Every descendant merge/release boundary still requires CodeQL/security green.

### E3 evidence boundary

Repository automation now proves the bounded behavior it actually exercised:

- Storefront 4.6.2, Twenty Twenty-Five 1.5, Astra 4.13.11, Blocksy 2.1.56 and Kadence 1.5.2;
- real child-theme WooCommerce template override precedence;
- LiteSpeed Cache 7.9.1, W3 Total Cache 2.10.6, Breeze 2.5.13 and SiteGround Speed Optimizer 7.8.2 coexistence;
- delayed-first-interaction, duplicate/combined evaluation and repeated fragment replacement behavior;
- browser return/replay financial idempotency and stable redirect identity.

This does **not** certify unavailable paid/licensed themes/plugins, Cloudflare custom rules, Rocket Loader, host-specific full-page caches, browser/device visual behavior or third-party analytics deduplication.

The analytics characterization establishes that replayed verified browser callbacks do not mutate financial state but can repeat the same order-received navigation. SUPCheckout itself emits none of the tested GA/Meta/GTM purchase APIs; downstream trackers remain responsible for their own deduplication.

## R0 anti-staleness evidence

R0 permanently introduced current-state regression coverage. For the E3→R2 transition, RED `715b0b8671573a1a4d5ef1d7d998cf00da64e611` produced 230 tests / 1,578 assertions / exactly two intended stale-state failures. The matching living-state reconciliation must keep that test GREEN.

## Remaining post-T3 program

The overall program is **not finished**.

Current executable gate: **Revamp information architecture and branding from the owner (Sub-project 2+) — NEXT (owner input)** (see "Revamp program"). Release gate (open): **external certification & release readiness**. The first-release core provider contract is `PRODUCTION_AUTH_CONTRACT_FOR_CHARGE_AND_TRACK_ID_STATUS=RESOLVED_ACCOUNT_SCOPED_BEARER_ONLY` (2026-10-13), scoped to the release merchant account and packages containing PR #138. Publication remains NOT AUTHORIZED. Automatic recurring `VERIFIED_SUCCESS` stays FAIL-CLOSED.

R5 callback lifecycle consolidation is **DONE / VERIFIED** (Option B / ADR-003; PR #116 certified head `6fc225fc736da107de533ba8e19a12dc5c37227d`, merged main `50170ea7f0d17b792e133a70beee48da7e2b6326`; package 62 files SHA-256 `0f9c4b6004b31c80b837bd1adca8cf0226abc67fc2c87d6bc3da937b1552d1dd`).

R4 subscription scalability/observability is **DONE / VERIFIED** (PR #114 certified head `1f48d0669af2a8e9fd9559a35568b6ce33ce4a6a`, merged main `10a33b4d10e7ec4e45ba5d7a01139ce0777bf382`). At that historical checkpoint, auto-deduct capture, remote cycle identity, HMAC and token-storage questions were all unresolved. The **current** first-release disposition below supersedes that historical blocker set. Automatic paid-renewal finalization remains **FAIL-CLOSED / HELD**.

R3 subscription safety is **DONE / VERIFIED** (PR #112 certified head `de0162b4a1cca77c62f07290224b055902120c2a`, merged main `e1ad33819b5f4ec1e01c3feb6afd15e604f89b11`). At that historical checkpoint, recurring capture/cycle, HMAC and token-storage questions were unresolved. The current provider-contract disposition below is authoritative for first-release scope. Automatic paid-renewal finalization remains **FAIL-CLOSED / HELD**.

1. **R2 — DONE / VERIFIED:** Woo API URL abstraction via injected platform resolver; `home_url` vs `site_url`; subdirectory, permalink/index and trusted proxy/public-origin behavior; explicit no-cache callback/public-status semantics.
2. **R3 — subscription safety:** exact auto-deduct amount/currency/parent/cycle/provider binding; no first-card fallback; parent discovery beyond `completed`; customer cancel/pause/resume policy; token-retention contract; held-cycle reconciliation.
3. **R4 — scalability/operations:** due-work scheduling/Action Scheduler, bounded batches, durable cycle-journal authority, observability, load/concurrency/failure injection and queue health.
4. **R5 / T4 — callback consolidation:** DONE / VERIFIED under Option B / ADR-003. Legacy public compatibility methods retained; financial lifecycle is PaymentLifecycle only.
5. **R6 — final release qualification:** immutable exact-head gates, manual/external qualification, fresh owner re-acceptance and explicit version/publication decision.

## Revamp program (reconciled 2026-10-23)

Spec: [`../superpowers/specs/2026-10-16-supcheckout-revamp-design.md`](../superpowers/specs/2026-10-16-supcheckout-revamp-design.md). Delivery (spec §9) is Sub-projects 0–5; Sub-project 5 holds the final owner technical acceptance, live acceptance and release. The external certification & release readiness gate above stays open until then.

**Sub-project 0a clean core — DONE / VERIFIED.** PRs #165–#172 (last merge `0cef28dbcf35d3ec5e669f3c0b46f580069c4c31`): `supcheckout.php` main file with the header-less `UPayments.php` shim, namespaced `src/` layout, no global functions or closures in the main file. The owner staging rehearsal passed on 2026-10-17 (77-file package SHA-256 `d8dedbf94c7241e14e701e4a180d308359ab106c3c7651605a53fd1817404c05`; [evidence](evidence/SUBPROJECT-0A-CLEAN-CORE-2026-10-17.md), merged through PR #178 `900bd67b666edeb4e5c447765bbe67f599b2344f`).

**Sub-project 0b takeover engine — Tasks 1–12 merged.** Plan: [`../superpowers/plans/2026-10-16-subproject-0b-takeover-engine.md`](../superpowers/plans/2026-10-16-subproject-0b-takeover-engine.md).

| Task | PR | Merged main |
|---|---|---|
| 1 — `Keys` identity registry and coverage harness | #173 | `88d216f2473f66a70aeb28c93028d2f03391ed10` |
| 3 — persisted state machine and change journal | #174 | `c6c59a0c98ae0f6d05277fc197a844dfbd9fec5c` |
| 2 — every persisted identity through `Keys`, switch-window model | #175 | `4177e725a5d563b53d79b1b6f255de5060ccb3a6` |
| 4 — read-only preflight report | #176 | `7018b1d137f524bf55db87d903ab47e71d8e6578` |
| 5–6 — per-order copier and resumable copy runner | #177 | `3778226ebb3da4ef33a14db381525c576ae4ced3` |
| 8 — permanent `wc_upayments` callback route and the `supcheckout` route | #179 | `8c97f400d1e4e76686936a12bb715d9ade1fbe75` |
| 7 — quiesced cutover (settings, third-party, cron, gateway ID) | #180 | `fce67ec01f943d02a411071fed17bdb2a9d00442` |
| 9 — `wp supcheckout takeover` CLI and paused boot | #181 | `2b941852b5d9f0acc97a92c17344281358814be0` |
| 10 — journal-driven rollback and abort | #182 | `d1a4a2ffb7da75149f19a881a6e4fe602313ff14` |
| 11 — guarded, irreversible finalize | #183 | `e5dde2630d14d548ecdbd9ed354a997baa9967d2` |
| 12 — real-WordPress migration matrix | #184 | `86c65ba73bd8cc7adba18dea47b46b7dcd8ac41b` |

Takeover Migration Matrix (`.github/workflows/takeover-migration-matrix.yml`) — **SUCCESS on `main` at `86c65ba73bd8cc7adba18dea47b46b7dcd8ac41b`** (run 39084507907): official plugin refs `V2.0.5`, `upayments-V2.2.1`, `3.0.0` and `3.1.1`, each with HPOS (sync off, WCML option shapes seeded) and legacy storage; the pre-0b SUPCheckout in-place-update lane; the 10,000-order lane (3.1.1, legacy); and the matrix gate. It sends no provider traffic (fixture responses, UPayments hosts sinkholed). WCML is report-only: Preflight reports its gateway rules and the takeover leaves them byte-for-byte unchanged. The workflow is a permanent quality control (`AGENTS.md`).

The 0b takeover staging rehearsal PASSED on 2026-10-18 (`docs/project/evidence/TAKEOVER-REHEARSAL-2026-10-18.md`): preflight blocked correctly during a UPayments sandbox outage; then the switch, an in-flight payment from the official plugin, rollback with reactivation, a second switch and a forced Finalize all behaved as designed. Its two findings were fixed in #185.

**Sub-project 0c onboarding backend (services + REST) — Tasks 1–10.** Plan: [`../superpowers/plans/2026-10-18-subproject-0c-onboarding-backend.md`](../superpowers/plans/2026-10-18-subproject-0c-onboarding-backend.md). Owner decision 2026-10-18: 0c is the onboarding backend (services + REST) and ships no screens; the wizard UI moves to Sub-project 2, on top of this API and after Sub-project 1. Tasks 1–2 merged through #190 (`032d9a4efc1573b36d6c54031b283de5e3ed9645`, the UI-agnostic `Onboarding` service) and #191 (`41a2b1ce5383bc94bcc4e3ffb5fcf0e755fd8790`, the cache purge at `caches_flushed`).

- `Onboarding` service, used by WP-CLI, the driver and REST. `wp supcheckout takeover` keeps every exit code, flag and output line.
- Action Scheduler driver (`AsyncDriver` + `DriverStep`): one persisted, single-flight `Operation` advanced by bounded ticks. Long work gets 3 attempts, a busy store 17 retries 60 s apart, and a provider cooldown 3 retries 65 s apart; the 120 s settle barrier is a scheduled resume, never a sleeping worker. It needs WP-Cron, a system cron or admin page loads; otherwise the status route reports `runner.stalled`.
- Admin-only REST API `supcheckout/v1`: 12 routes on the full boot, 8 while paused (the official plugin active). Every route needs `manage_woocommerce`; every write also needs the explicit `wp_rest` nonce, so an Application Password alone is refused (403 `supcheckout_nonce_invalid`). Official-plugin consent and a real finalize also need `activate_plugins` (403 `supcheckout_capability_plugins` for a Shop Manager; security review finding fixed).
- Cache purge after the compare-and-swap: LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache, Breeze and SiteGround Optimizer, plus the object cache; the Cloudflare plugin is reported `manual`.
- Self-test: one read-only availability probe in test and live mode alike.

The on-the-wire notes and the independent security review (no Critical or High finding) are in [`evidence/SUBPROJECT-0C-ONBOARDING-BACKEND-2026-10-19.md`](evidence/SUBPROJECT-0C-ONBOARDING-BACKEND-2026-10-19.md). Its real-WordPress REST and driver certification (compatibility run 39177850394) is historical: it certified `535b1b4b80b308731bb7352def785130b86d6b72`, before the `activate_plugins` fix and the final review wave. Tasks 4–10 then merged through PR #194 (`5dce3f1d1397d455baa4b4bfe64ef3f89184de6e`) after every exact-head workflow succeeded at its head `b48badf1f1c81284546ac4c3be62ca211201676f`: Compatibility Certification run 39205662675 (all 20 cells and the Compatibility Gate, including the real `shop_manager` assertion), Ecosystem Certification 39205662699, the Takeover Migration Matrix 39205662713, Release Artifact 39205662707, the WordPress.org Submission Check 39205662685, Quality Gates 39205662712, Provider Sandbox 39205662715 and CodeQL 39205661870. The same workflows succeeded again on `main` at `5dce3f1`. The public boundary is `docs/COMPATIBILITY.md` "Onboarding API boundary (Sub-project 0c)". Its package (historical, superseded by the Sub-project 1 package below): 134 files, SHA-256 `914cca32cfc2ea4b60ba1fc32e61205d12e0d443e2ab55b08167436033600bba`.

Sub-project 0c owner staging review — **DONE / OWNER-VERIFIED** (2026-10-22): on the My Organic World staging copy, the `main` `1882254` package (224 files) passed all seven setup checks (the optional sandbox test payment is deferred to the setup screen), WCML per-currency checkout visibility passed (follow-up 3), and a sandbox AED card order completed as Processing with Payment Status CAPTURED. Follow-up 2, the automatic LiteSpeed purge on a REST switch or rollback, could not be repeated there (the takeover is finalized and LiteSpeed Cache is not active); it is covered by the real-plugin CI cell, and confirming it on the live store's real takeover is on the owner manual test list (external certification). Evidence: [`evidence/SUBPROJECT-0C-OWNER-STAGING-REVIEW-2026-10-22.md`](evidence/SUBPROJECT-0C-OWNER-STAGING-REVIEW-2026-10-22.md).

Sub-project 1 design-token system and admin component library — **DONE / VERIFIED**. Plan: [`../superpowers/plans/2026-10-19-subproject-1-design-system.md`](../superpowers/plans/2026-10-19-subproject-1-design-system.md). Evidence, the SP2 rules carried from SP1, the owner acknowledgements (all acknowledged 2026-10-22) and the owner manual test list: [`evidence/SUBPROJECT-1-DESIGN-SYSTEM-2026-10-21.md`](evidence/SUBPROJECT-1-DESIGN-SYSTEM-2026-10-21.md).

| Task | PR | Merged main |
|---|---|---|
| Plan | #195 | `c8e85f4d5a797923099e00e3e825380a037faab5` |
| 1 — pinned toolchain, committed-build contract, Admin UI Certification | #196 | `55899aef09cc9d3d41e1898cda59bb2317d20bdd` |
| 2 — `--sup-*` token system, WCAG 2.2 AA contrast in light and dark | #197 | `a01a7b0c158f1244d1ed4f0ef34e63299334c3d9` |
| 3 — `SupRoot`, scoped portal layer, RTL-aware foundations | #199 | `4495ad60579d60d6eb533037bda1699a3d44ae02` |
| Dev-tooling advisories; the audit blocks every severity from low up | #200 | `dc3ac3f87c51dacfae3d360387b3f76115bc404f` |
| 4 — `AdminAssets` loader, test gallery, real-WordPress browser lane | #202 | `a4d1850ee7b82f5b4ab169f6b30c03d28c7d4dda` |
| 5 — buttons and form controls, write-only `SecretInput` | #203 | `6686e8a7f77c41346eda36cf6dd2f3504903aa2f` |
| Plugin Check wp-env held to the 14-day dependency cooldown | #205 | `eb103cf60feded1ec911a4a18291690e72f30ccb` |
| 6 — status, notice, skeleton, stepper, toast, tooltip | #204 | `b08222c34e7943c65807caece0b88320e231e8de` |
| 7 — dialogs, money-safe confirmation, tabs, data table, app shell, command palette | #206 | `b53a268b15c7e8cb22e4d297986ef274d83f2cf1` |
| 8 — pinned visual-regression lane and the Sub-project 1 exit gate | #207 | `ef9a101ec0ce2d106e1a0418523ed01a6d77ac9a` |
| markdown-it 14.3.3 (owner-approved cooldown exception); both markdown-it allow-list entries removed | #208 | `e0ecd7ff52931957e552a43e0cbec64554b67205` |
| Release, PHP and supply-chain hardening from the whole-SP1 reviews | #209 | `09b6ad7d58e4f3ae1ce7e148ea2ecbf2291628d2` |
| UI and accessibility hardening from the whole-SP1 reviews | #211 | `453e103bd5dc2c81f35e65520ac29dfa9182fbc5` |

- Brand-ready, not branded: SP1 ships no brand values; they arrive only through `brand.tokens.json` in Sub-project 5. It covers light and dark (default: the system preference), the nine core admin colour schemes, Arabic RTL, reduced motion and forced colours.
- The four whole-SP1 reviews (security, code, accessibility, release) are recorded with every finding's resolution in the evidence file; their fixes landed in #208, #209 and #211.
- Every SP1 PR merged after all of its exact-head workflows succeeded. The exit gate (`admin-ui-certification.yml` `gate`: static lane, Windows build, the browser and accessibility suite on WP 6.9.10 / WC 10.8.1 and WP 7.1.3 / WC 11.1.2, and the exact visual-regression suite) succeeded at the Task 8 head `dde7a40726e5e081c8c843597a8ec8836022da2b` (run 39570193162).
- Deterministic package: 224 files (134 after 0c, plus the committed build, the shipped TypeScript source and `AdminAssets.php`), SHA-256 `2e1f7c0349db7a6ab6709de35dc47099609a8a8c761f4a577b2006555fbe4af4` (`RELEASE-ENGINEERING.md`). NOT owner accepted.
- Post-merge verification on `main`: at the Task 8 merge `ef9a101ec0ce2d106e1a0418523ed01a6d77ac9a` every workflow succeeded, including Admin UI Certification run 39575252375 (its gate covers static, Windows drift, both browser cells and visual), Compatibility Certification 39575252634 and Release Artifact 39575252360. At the final SP1 merge `453e103bd5dc2c81f35e65520ac29dfa9182fbc5` (#211, recorded 2026-10-21) the WordPress.org Submission Check 39660030118 and Supply Chain Evidence 39660030107 had succeeded and the rest (Admin UI Certification 39660030227, Quality Gates, Compatibility, Ecosystem, Release Artifact, CodeQL) were still queued; they are not claimed here. `Admin UI Gate` is a required status check in the `Main Rule` ruleset (owner approval 2026-10-21).
- `.github/workflows/admin-ui-certification.yml` is a permanent quality control (`AGENTS.md`). The public boundary is `docs/COMPATIBILITY.md` "Admin UI boundary (Sub-project 1)".

Owner decision 2026-10-20 (binding): the owner shares the full revamp, branding and information architecture only once functionality, security and performance are verified. The program after Sub-project 1 is therefore a hardening program: a full audit of functionality, security and performance, then a fix loop. Sub-project 2 screens, the wizard IA, the menu structure and the visual checkout redesign wait for the owner's information architecture and branding.

Hardening program (repository-executable fix loop) — **DONE / VERIFIED** (2026-10-23). The owner chose "full audit then fix loop". Evidence: [`evidence/HARDENING-PROGRAM-2026-10-23.md`](evidence/HARDENING-PROGRAM-2026-10-23.md).

- **Audit.** Six read-only audits ran: A1 payment, A2 security, A3 performance, A4 compatibility, A5 takeover/onboarding and A6 code quality. Before dedupe they found 50 findings (2 Critical, 3 High, 18 Medium, 27 Low). Adversarial verifiers confirmed, corrected or refuted each one.
- **Fixes.**
  - A1-02 in #215 (`376c482`).
  - Batch 1 in #221 (`e3884ca`).
  - Batch 2 in #222 (`3575721`), with 97/97 checks at exact head `1302568`.
  - Batch 3 in #223 (`f3e207d`), with 97/97 checks at exact head `8a8306c`: R1-1 and R1-2, the two final-review residuals, plus the close record.
  - Batch 4 in #226 (`eed5bbd`, branch `hardening/batch-4`): the last fixable residuals: A1-03 note dedupe, note-lock token release, N-2, N-3, M-5 rest, O4 copy, A2-02 revised (https-only live links, with an `*.upayments.com` http to https upgrade), H12-META, AS-1 and the Subscription test-isolation fix. H12-META was a real WooCommerce meta-read defect: the historical order-meta read assumed index 0 and called a `WC_Meta_Data::get_value()` that WooCommerce lacks, so on real stores save-card, selected-card and subscription checkout failed closed at the persistence readback and Phase 9I could not run. A6-06 (PHPStan stubs) stayed tooling backlog until batch 6. The owner staging check of save-card, selected-card and subscription checkout is deferred until UPayments enables white-label.
  - Batches 5 and 6 on `hardening/batch-5` in #228 (`9837386`), squash-merged from exact head `2769200` with 97/97 checks green; post-merge CI on `main` was green, with one R6 benchmark cell passing on rerun after a downloads.wordpress.org timeout: batch 5 fixes the safe "left on purpose" items (owner instruction 2026-10-25): A1-11 (paid orders go to Processing on a fresh install; a stored setting keeps its value), A4-05 rest (RTL-safe Classic and Blocks checkout UI with logical properties), A4-08 (the product subscription opt-out follows the WPML original) and U2 N-1 (the sweep unschedules a lost reconcile event, so the bounded checks resume); A6-08 is closed by design. Batch 6 fixes A6-06: PHPStan analyses all of `src/` at level 5 against the official WordPress 6.9 and WooCommerce 10.8 stubs, with no baseline (89 errors to 0, runtime-neutral). The remaining recorded items are closed by design or wait on provider answers (subscriptions stay gated by A1-01).
  - Two findings raised during the loop were fixed in batch 2: OL-1 (corrupt order-lock recovery) and R-1 (every bind confirms the persisted total).
- **Owner decision 2026-10-22, "Block auto-charges" (A1-01).** SUPCheckout sends no automatic renewal charge while `AutoDeductResultVerifier::can_verify_success()` is false. Merchants collect renewals manually (`RELEASE-SCOPE-DECISION.md`).
- **Parked:** none. A2-02 (https-only live redirect) is fixed in hardening batch 4 (`hardening/batch-4`), revised by the UPayments question 12 evidence: in live mode an https link passes, an http link on `upayments.com` or a subdomain is upgraded to https, and any other non-https link fails closed. Nothing is parked.
- **Recorded, not fixed:** the moot, owner-policy and unsafe-to-change findings and the LOW residuals, each with its reason, are in the evidence file.
- **Package:** 233 files, SHA-256 `f16aeecbc19642324573bc6e174414d6776c16ac07a0955d0fd2d7b2e27d7ba9` at the batches 5 and 6 head, from two byte-identical builds (`RELEASE-ENGINEERING.md`). NOT owner accepted; historical since the 2026-12 maintenance. The batch 4 package `2a8e1aba7e056151a5995c9147eccfd2700efe866ac7b8c36ed87f2b17def6db` and the batch 3 package `f86744833a196a6eef7bcff5f79bd179face94dd0ad42b7f90bb5c6d091502d8` are historical.
- **Threat model.** A dated entry-point census addendum is in `SECURITY-THREAT-MODEL.md`, and `docs/security/PENTEST-SCOPE.md` is updated (A2-04).

Owner staging verification of the hardened package — **DONE / OWNER-VERIFIED** (2026-10-24). [Evidence](evidence/OWNER-STAGING-VERIFICATION-HARDENED-2026-10-24.md). The owner installed the 233-file package (`main` @ `f3e207d`, installed-tree fingerprint `f236d64d7655254cb4b77c48a9d240020aa9f5184c51d6ba3432689722cb172d`) on the My Organic World staging copy; setup checks, English and Arabic checkout in KWD, AED and OMR, two sandbox payments (CAPTURED), the write-only API key, the paused-renewals note and the final-switch refusal of the official plugin all passed; the new `currency_decimals` check warned once and passed after the owner set AED, SAR and QAR to 2 decimals. The package is not owner accepted as a release.

Maintenance 2026-12 (`maintenance/2026-12`, on top of `main` `9837386`; not owner accepted). Its PR is the task ledger.

- **Dependencies (from Dependabot #227, #229, #230, #233, #236 and #237, then the aged parts of #241 to #245):** `actions/setup-python` v7.1.0 and `actions/setup-node` v7.2.0; PHPUnit 13.4.5; PHPStan 2.3.4, with the runtime-neutral Section M tightening it proves (two characterization tests pin the selected-card gates) and 7 inline ignores (was 9); `@base-ui/react` 1.9.0 and `lucide-react` 1.57.0 in the rebuilt admin bundle; `@wordpress/scripts` 37.3.0 with the `@wordpress/element` 10, `i18n` 7, `a11y` 5, `dom-ready` 5 and dependency-extraction 7 majors (Node floor only; the built asset dependencies are unchanged), Playwright 1.65.2, `@axe-core/playwright` 4.14.1, `@testing-library/jest-dom` 8.0.0 and the `@fontsource` Noto faces 5.3.1 (byte-identical font files); cross-spawn 7.1.2, minimatch 11.0.10 and semver 7.8.6 / 6.3.2; the `serialize-javascript` override first at 7.1.4, then removed once `copy-webpack-plugin` 14 required a fixed release on its own (the lock still holds 7.1.4), and the dead `sockjs` override removed. The PHPStan stubs stay at the WordPress 6.9 / WooCommerce 10.8 floor by design, with Dependabot ignores. The rebuilt command-palette chunk name moved the Arabic admin script translations, which now ship under the new md5 name. The later tooling updates leave the committed admin build unchanged. Every job that installs Playwright browsers runs on `ubuntu-24.04` (GitHub moved `ubuntu-latest` to 26.04, which Playwright does not support). `shivammathur/setup-php` 2.41.0 (released 2026-12-17) is held until it ages.
- **Audit allow-list:** every 2026-11-15 entry is resolved (body-parser, zod, fast-uri, serialize-javascript) or withdrawn upstream (deepmerge). The aged cross-spawn 7.1.2 and minimatch 11.0.10 fixes then removed four entries. Eight development-only glob, minimatch and css-what advisories are allow-listed to 2027-03-04 or 2027-03-21 (fixes only in majors the dependents do not accept); `npm audit --omit=dev` reports 0.
- **Certification:** WordPress 6.9.12, 7.0.9, 7.1.5 and 7.2 and WooCommerce 11.4 certified (`WC tested up to: 11.4`; `Tested up to` declared in `readme.txt` only, as WordPress.org Plugin Check now requires). Standing rule: the matrix verifies the WooCommerce floor plus the three newest WooCommerce minor lines, each at its latest patch. The same rule covers WordPress: its floor (6.9) plus the three newest WordPress minor lines. The Compatibility matrix keeps 20 cells: WordPress 7.2 / WooCommerce 11.4.1 on PHP 8.2, 8.3, 8.4 and 8.5; 7.1.5 / 11.4.1; 7.0.9 with WooCommerce 11.3.2, 11.2.3 and 10.8.2; and 6.9.12 / 10.8.2 on PHP 8.3 and 7.4. WooCommerce 11.0 and 11.1 are not rows. The "latest" pins of the other workflows run 7.2 / 11.4.1 and the "floor" pins 6.9.12 / 10.8.2; `readme.txt` declares `Tested up to: 7.2`. The admin-scheme colours are unchanged from 7.1.5 to 7.2 (provenance only). The release currentness gate also fails closed on a newer stable WordPress or WooCommerce line (`NEW_UPSTREAM_LINE`).
- **Takeover:** `Keys::official_only()` now also lists the official 3.1.2 and later update-checker names (`external_updates-woocommerce-upayments`, `puc_cron_check_updates-woocommerce-upayments`) as exact names, which Preflight reports and Finalize clears; the older `-upayments` prefixes match only the bare prefix or `-V<version>`, so a sibling slug such as `woocommerce-upayments-kfast` is never reported or deleted. It also lists the official 3.2 customer-token user meta `customer_unique_token` (personal data), which is never read, copied or deleted: with other evidence of the official plugin, Preflight reports it by user count (`official_only_user_meta`, network-wide on multisite) and Finalize keeps it and reports the count (inventory addendum 2026-12-21). Whether to erase it is the merchant's decision.
- **Package:** 233 files, from two byte-identical builds (`RELEASE-ENGINEERING.md`); merged `b02b585` (#238). NOT owner accepted.

UPayments request signing (squash-merged through PR #248 to `main` at `2405364` on 2026-12-21; match-head `e809255`, main's tree equals the head's tree `c34b646`; post-merge CI on `main` `2405364` green across all 12 workflows; not owner accepted): every UPayments API request is signed with HMAC-SHA256 using the merchant Secret Key (HMAC), a new write-only gateway setting; UPayments production rejects unsigned requests from 2026-12-31 (Kuwait time). With no Secret Key, SUPCheckout sends no request and fails closed.

- **Package at the #248 merge (history):** 236 files, SHA-256 `5c77291b8aec51588e5133e393edcb7d561a24cae4d423a3894a50a73cdce115`, from two byte-identical builds. NOT owner accepted. The current development package is the notification-signature package: 166 files, SHA-256 `f5c226a0c42ecdd8d1a8135b1125477ece0fe0507a686cfe765d87acb91150fd`, from two byte-identical builds (`RELEASE-ENGINEERING.md`). NOT owner accepted.

WordPress.org readiness tranche (squash-merged through PR #250 to `main` at `1c41845` on 2026-12-22; match-head `b8a76a3`, main's tree equals the head's tree `c1a0404`; all 98 checks green on that head; post-merge CI on `main` `1c41845` green across all 12 workflows (one release cell rerun after a failed WooCommerce download); not owner accepted; publication remains NOT AUTHORIZED): Task 1, takeover directory compliance: SUPCheckout never programmatically activates the official UPayments plugin (the ReactivationGuard and the REST/CLI deactivate/reactivate consents are removed; those flags are accepted and ignored), Finalize is report-only for the official plugin's own data, multisite sitemeta is read, the update-checker names belong to the official plugin only when they carry a version suffix (R1), and the official 3.2.6 matrix seed was added. Task 2, own names on fresh installs (B3): a store with no legacy footprint records takeover state finalized + fresh_install, so `Keys` gives `supcheckout` names (gateway/payment method/Blocks `supcheckout`, `woocommerce_supcheckout_settings`, the supcheckout route/options/cron/table, `_supcheckout_*` meta, product type `supcheckout_subscription`); any legacy signal leaves it idle; unknown records a 15-minute retry marker and no decision; `wc_upayments` is served forever; historical order `payment_method` is never rewritten; `custom_type` and `_custom_field_id` stay on legacy-data stores; I-6: the callback refuses track IDs outside `StatusVerifier::TRACK_ID_PATTERN`. Task 3, directory compliance: readme External services; LICENSE MIT plus the upstream MIT notice, and Credits; the `UPayments.php` shim and `BasenameMigration` removed; headers `Requires Plugins: woocommerce` and `Contributors: simplixinnovations`; request input sanitized and SQL prepared; the unwired admin bundle left out of the package (S6); the currentness check reads four-part versions and `-a.N` tags, with GitHub auth; a WordPress privacy exporter/eraser for UPayments tokens; the staging sanitizer removes customer tokens and the identity secrets; lucide-react 1.88.0 with the 16 visual baselines regenerated; a new Release Artifact job, `packaged-fresh-install`. Local gates at `146dc6a`: PHPUnit 1717 tests, 0 failures; `composer quality` rc 0; 60/60 harnesses; npm quality 44 suites / 489 tests; `npm run audit:full` PASS. Integration, Compatibility, takeover matrix, Admin UI browser/visual, Plugin Check and CodeQL are CI-only; all 98 checks were green on the PR's head `b8a76a3`. Package at the #250 merge (history): 149 files (down from 236, because `assets/admin` is excluded and the shim is gone), SHA-256 `0d4e2b32a06c3a50cde7c5feac5b3b17891311a2bd28b27d2380738cfd77d416`, from two byte-identical builds; not owner accepted. Next after that tranche, in order: (1) non-terminal provider result handling (characterize first; done in PR #252); (2) webhook signature verification once a stable documented contract exists (since built as defense in depth, below); (3) A1-01 verified renewals (opening the gate is an owner decision); (4) A1-08 token capture only when exactly one new card appears; (5) Q3/Q4/Q7 documented as fail-closed limits; (6) the WordPress.org submission package and checklist (slug `supcheckout`, under the simplixinnovations account; the owner uploads). The owner gate for revamp IA/branding (Sub-project 2+) stays last. Dependabot #246 and #247 were held under the release-age policy of that time (14 days; 3 days since the owner decision of 2026-12-23) and are superseded by `maintenance/audit-2026-12-22`, which keeps the WordPress stubs at the plugin floor; #249 (lucide) was superseded by this branch.

Long UPayments payment links (squash-merged through PR #251 to `main` at `5bb8683`; post-merge CI on `main` `5bb8683` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): payment links returned by UPayments are accepted up to 2048 characters (was 250; the documented white-label links are longer); an accepted Charge without a usable link is recorded on the order without replacing an earlier attempt, with a private order note. The evidence is UPayments documentation examples, our code and unit tests; it has not been observed on a real account. Hosted-page stores were not affected. Package at the #251 merge (history): 149 files, SHA-256 `6db6fa7095bc5eaa0ad5f24d913279781756172e0fb75297812f16459e3a8e49`, from two byte-identical builds; not owner accepted. UPayments results that are not final (squash-merged through PR #252 to `main` at `b36a8cb`; post-merge CI on `main` `b36a8cb` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): a decline or cancellation that UPayments has not marked as final is checked again, and a final result is never replaced by an older answer that is not final (`CHANGELOG.md`, "Payments: results UPayments has not marked as final"). The CI test environment also retries the WordPress and WooCommerce downloads (up to 3 tries; versions are still asserted). Local gates at `d438655`: PHPUnit 1737 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; npm quality passes. Package at the #252 merge (history): 150 files, SHA-256 `44309ab6570efea9658858296f961c5b2ccb29c3466985246277db357f9f6e2b`, from two byte-identical builds; not owner accepted. Payments whose notification and return never arrived (squash-merged through PR #253 to `main` at `0b1b790`; post-merge CI on `main` `0b1b790` green across all 12 workflows (one ecosystem cell rerun after WordPress.org answered a download with HTTP 502); not owner accepted; publication remains NOT AUTHORIZED): when neither the UPayments notification nor the customer's return arrives, SUPCheckout asks UPayments which track the payment session has and checks it with the authenticated status check; the lookup's answer never decides a payment (`CHANGELOG.md`, "Payments whose notification and return never arrived"). Evidence limit: a session lookup that finds a paid payment has never been observed; UPayments only documents it. Local gates at `f8e225a`: PHPUnit 1848 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; independent review and two scoped re-reviews approved. Package at the #253 merge (history): 151 files, SHA-256 `726ff62a774a15ec2c35a1d160cd94c1d8a9b244ebe6005fe2f1f189c47e1617`, from two byte-identical builds; not owner accepted. The renewal card of a subscription bought with a new card, and the complete Arabic translation (squash-merged through PR #254 to `main` at `e744a08`; match-head `ddb0d15`, main's tree equals the head's tree `e60b9bf`; post-merge CI on `main` `e744a08` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): the UPayments card token is stored as the renewal card only when exactly one new card appears, otherwise the subscription is paused and shown as "Card needed", and all 373 texts have Arabic, machine-drafted, with the owner's review pending (`CHANGELOG.md`, "The renewal card of a subscription bought with a new card (A1-08)" and "Arabic"). Owner decisions (2026-12-22): that exactly-one-new-card rule; the automatic-renewal gate stays closed and automatic recurring `VERIFIED_SUCCESS` remains FAIL-CLOSED. Evidence limit: nothing here has been observed with UPayments (when a new card appears in the list, whether card tokens stay the same). Local gates at `2e36ae3`: PHPUnit 1990 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; independent review and two scoped re-reviews approved. Package at the #254 merge (history): 154 files, SHA-256 `c62eab4904eb1b92c54773e9ff02df20112a0d8128ff7adbcd5dfc7af72122cb`, from two byte-identical builds; release verification passed; not owner accepted; it was the package the owner was testing on staging before the live switch, until the #256 package replaced it. Rollback safety (squash-merged through PR #256 to `main` at `95d6930` on 2026-12-22; match-head `fae76dc`, main's tree equals the head's tree `753fd4d`; all 98 checks green on that head; post-merge CI on `main` `95d6930` green across all 12 workflows; not owner accepted; publication remains NOT AUTHORIZED): a rollback names an order it cannot save, records payments on it, and never drops an unproven value (`CHANGELOG.md`, "A rollback that meets an order it cannot save"). It was the intended version for the owner's live switch until the package with the kept-notification fix (PR #261) replaced it. Local gates at `a429eea`: PHPUnit 2020 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5. Independent review approved at `a429eea` after one fix round (624 comparison runs against main, 115 kills each with a completed rerun, the order storage proven for every run). Accepted limit: a retry count, last attempt date or last failure reason that the official plugin deletes while that order's clean-up is open can come back; it never leads to a second charge. Package at the #256 merge (history): 156 files, SHA-256 `47a8a9fe824d6ca49cff47398c2c1f34d8997a683a208b5294094c1e104d2fd1`, from two byte-identical builds; release verification passed; not owner accepted; it was sent to the owner for the staging test before the live switch and replaced the `e744a08` package there; the #261 package replaced it. Groundwork for verified subscription renewals (A1-01, first half; squash-merged through PR #255 to `main` at `d96e7f4` on 2026-12-22; match-head `7f28021`, main's tree equals the head's tree `e13bd85`; 98/98 checks green on that head; post-merge CI on `main` `d96e7f4` green except the Admin UI dependency audit, which failed on development-only advisories published after the PR was tested and which #257 fixed; not owner accepted; publication remains NOT AUTHORIZED): renewal orders, one request per billing cycle and held cycles are built behind the closed gate (`CHANGELOG.md`, "Automatic subscription renewals: groundwork, still switched off"). Automatic renewals stay blocked (`can_verify_success()` is a literal `false`; automatic recurring `VERIFIED_SUCCESS` remains FAIL-CLOSED; opening it is an owner decision with the conditions in its docblock), and no request, renewal order or claim write happens today. With the merge, the clean-up saves the record of a billing difference and reads it back before it removes a copy; without that proof the order keeps both copies, is named and stays held. The two protections the rollback review found without a test now have one each. Local gates at `7b0b83b`: PHPUnit 2218 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; four renewals runtime tests and the rollback test on both order storages (SQLite). Independent review, with four scoped re-reviews, approved before the merge; the review of the merge approved. Package at the #255 merge (history): 162 files, SHA-256 `2ee2994bb22b588f194342be566e08b013973f8dad623698e8c4e875ed4760bc`, from two byte-identical builds; release verification passed; not owner accepted. Dependency change (squash-merged through PR #257 to `main` at `0385332` on 2026-12-22 (UTC); tree equal to the head `3df74f9`; 98/98 checks): the release-age rule is 3 days instead of 14 (owner decision 2026-12-23); setup-php 2.41.0, PHPUnit 13.5.4, PHPStan 2.4.0; the WordPress stubs stay 6.9.4; it supersedes #246 and #247 (both closed). Package bytes unchanged (same 162 files and SHA-256). Post-merge CI on `main` `0385332`: 11 of 12 workflows green; Admin UI failed only on one more development-only domutils advisory (GHSA-67qx-9g9r-35qr, published the same evening), which #261 allow-listed. Kept notifications (squash-merged through PR #261 to `main` at `a0cb85e` on 2026-12-23; match-head `8d60aa0`, main's tree equals the head's tree `85dea1c`; 99 of 99 checks green on that head, including the live switch path on MySQL with the real official 3.1.1; post-merge CI on `main` `a0cb85e` is pending verification; not owner accepted; publication remains NOT AUTHORIZED): while no Secret Key (HMAC) or a wrong key was saved, UPayments could not be asked about a payment; the notification was kept, but the hourly check counted the order as checked for six hours and WooCommerce could cancel a paid order. Now such a check does not count, one refused signature ends the run, one check follows a real key or mode change after about a minute, and WooCommerce does not cancel an order whose kept notification could not be checked, for up to 48 hours, with one private note (`CHANGELOG.md`, "Payments whose notification came while the API key or the Secret Key was missing or wrong"). Paid state still comes only from the authenticated status answer. A new takeover matrix job covers the switch from the official 3.1.1 without a Secret Key. Limits: a 403, a sandbox 404 in the wrong mode, a long 5xx outage, a crash at one point with a wrong key. Local gates at `c466158`: PHPUnit 2295 tests (7 skipped); `composer quality` rc 0; 61/61 harnesses; release_control 5/5; real WooCommerce on both order storages (SQLite). Independent review: changes requested once, fixed, and the scoped re-review approved. Package at the #261 merge (history): 164 files, SHA-256 `22d0e912daf8f2d6efa817cf2eebe4c14767fed7e564031eb0c21680e0824f5f`, from two byte-identical builds, rebuilt twice from `main` with the same result; release verification passed; not owner accepted; it is the package sent to the owner for the staging test and then the live switch, and it replaces the `95d6930` package. Notification signature check (branch `feat/webhook-signature`, on top of `main` `a0cb85e`; the PR is open and is the task ledger; not owner accepted; publication remains NOT AUTHORIZED): SUPCheckout checks the UPayments signature of a payment notification as extra protection. It never decides a payment, never rejects a notification and never answers 401; every payment is still confirmed by the authenticated status check. A signed notification can use three status checks a minute that unsigned ones cannot. The setup checks show the last valid signature and warn after three failures; they now read the settings the gateway uses before a switch, and a refused Secret Key is no longer reported as a wrong API key (`CHANGELOG.md`, "The signature of UPayments notifications"). Limit: no signed UPayments notification has ever been observed; the format follows the UPayments documentation. Local gates at `3e33501`: PHPUnit 2422 tests (7 skipped); `composer quality` rc 0; harnesses 60/60 by the CI rule; release_control 5/5; runtime tests on both order storages (SQLite). Security review approved before the combination; the review of the combination is running. Pending: that review and the PR's exact-head CI. Current development package: 166 files, SHA-256 `f5c226a0c42ecdd8d1a8135b1125477ece0fe0507a686cfe765d87acb91150fd`, from two byte-identical builds; release verification passed; not owner accepted. Next after this tranche, in order: the second half of verified renewals (built, last review, gate closed), then one batch for the Dependabot updates #258, #259 and #260, then the WordPress.org package and checklist. Owner side: the staging test, then the live switch before UPayments refuses unsigned requests on 2026-12-31 (Kuwait time).

Current executable gate: **Revamp information architecture and branding from the owner (Sub-project 2+) — NEXT (owner input)**. Per the owner decision of 2026-10-20, Sub-project 2 admin screens begin only after the owner shares the information architecture and branding, then Sub-projects 3–5.

Still owner-side and not blocking:
- a native Arabic review of the bundled translations;
- sending the UPayments support questions (reduced and reworded 2026-10-28);
- the live-cutover LiteSpeed/Cloudflare purge check;
- once UPayments enables white-label on the account, the staging check of save-card, selected-card and subscription checkout with the current package (H12-META, fixed in batch 4).

Staging email is blocked on purpose: the owner confirmed on 2026-10-27, "we blocked everything so no one gets emails by mistake", so the "failed to send" order notes on staging are expected.

FunnelKit one-click upsell is unsupported (a feature request, not a defect). Follow-up: provider `status: "error"` with a null result stays Pending through bounded reconciliation; closing it sooner needs provider-contract evidence. Publication remains **NOT AUTHORIZED**. Automatic recurring `VERIFIED_SUCCESS` remains **FAIL-CLOSED**.

## Current provider-contract disposition

- `PRODUCTION_AUTH_CONTRACT_FOR_CHARGE_AND_TRACK_ID_STATUS=RESOLVED_ACCOUNT_SCOPED_BEARER_ONLY` — resolved 2026-10-13 by the owner-run account probe (see [`PRODUCTION-AUTH-ACCOUNT-PROBE.md`](PRODUCTION-AUTH-ACCOUNT-PROBE.md), [evidence](evidence/PRODUCTION-AUTH-ACCOUNT-PROBE-2026-10-13.md)): status, button-status and Charge all accepted Bearer-only authentication. Account- and time-scoped; a written UPayments answer supersedes it. Release Candidate 1, and every package before PR #138, sends a non-white-label Charge that this production account rejects (HTTP 422, `paymentGateway.src` missing), so it must not be released.
- saved-card/token persistence: FUTURE FEATURE GATE.
- auto-deduct capture/cycle identity: FUTURE RECURRING GATE.
- webhook signature mechanics: FUTURE DEFENSE-IN-DEPTH (built as defense in depth since 2026-12-23; no signed UPayments notification has been observed).
- sandbox credential-family migration: FUTURE TEST-INFRASTRUCTURE GATE.
- No public-source inference authorizes a runtime HMAC/token/recurring change.
- Publication remains **NOT AUTHORIZED**.

## Permanent payment/security invariants

1. Routing input is never financial truth.
2. Charge initialization is not capture.
3. Captured/paid state requires authenticated provider status bound to the correct attempt/order/economics.
4. Finalized WooCommerce order amount/currency is authoritative; provider `products[]` is descriptive.
5. Shipping, tax, fees, coupons and order-bump economics must be finalized before Charge.
6. Post-dispatch economic mutation cannot silently alter payment authority.
7. Non-idempotent Charge/refund/auto-deduct mutations are never blindly retried.
8. Customer/card/provider identity ambiguity fails closed.
9. Protected persisted/provider identities require an approved migration contract.
10. Runtime corrections use RED → minimal GREEN → exact-head recertification.

## Protected compatibility identities

Protected contracts include `upayments`, `woocommerce_upayments_settings`, Blocks identity `upayments`, callback `wc_upayments`, historical `_upay_*` metadata, `UPayments_order_id`, H12 token/provenance/scope/generation state, subscription/billing-attempt identities, historical order payment-method values, frozen Phase 9I identities, `getAPIUrlForRetreiveCards()`, and normalized `whitelabled`.

They stay protected until migrated by the approved takeover (Sub-project 0b): copy, never move, through `Keys`; historical order `payment_method` never rewritten; `wc_upayments` served permanently. See `AGENTS.md` for the full contract.

## Repository/release governance

Required protected-branch checks are `Governance`, `H12 Regression Harness`, `Compatibility Gate`, `Release Gate` and `Admin UI Gate` (added 2026-10-21 with owner approval).

Exact-head qualification also accounts for CodeQL/security, Provider Sandbox, WordPress.org Submission Check, deterministic cross-platform release evidence, locked dependency audit where applicable, review-thread resolution and post-merge verification.

Tags, GitHub Releases and WordPress.org publication remain prohibited until explicit owner authorization.

## Evidence boundaries

Repository certification does not replace production merchant payment completion, real wallet/account/device completion, WPML/WCML/multilingual/multicurrency/RTL qualification, broad browser/theme/accessibility testing, representative production-store load, penetration/PCI/legal attestation, or live non-idempotent subscription auto-deduction evidence.

Automatic WooCommerce refunds and arbitrary marketplace multi-split remain unsupported.

See [`OWNER-HANDOFF.md`](OWNER-HANDOFF.md), [`NEW-CHAT-HANDOFF.md`](NEW-CHAT-HANDOFF.md), [`../COMPATIBILITY.md`](../COMPATIBILITY.md), and [`RELEASE-ENGINEERING.md`](RELEASE-ENGINEERING.md).
