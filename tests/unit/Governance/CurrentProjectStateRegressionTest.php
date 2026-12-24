<?php

namespace Simplixi\SUPCheckout\Tests\Governance;

use PHPUnit\Framework\TestCase;

final class CurrentProjectStateRegressionTest extends TestCase {
    private const T3_MERGED_MAIN_SHA = 'a7a8bbfc3a1dc551127b7ead897c964e95c7cec9';
    private const T2_RUNTIME_BEARING_MAIN_SHA = '047cc86060efb97761d7a0cc4a3806f971ab6fe1';
    private const POST_T3_MILESTONE_MAIN_SHA = 'd69377d3e26831270a00151025d24cc64be9d36b';
    private const POST_T3_E3_RUNTIME_CHECKPOINT_SHA = '540b733c29656758f2392817649fc3d4a4db585d';
    private const POST_T3_E3_PACKAGE_SHA256 = '01dbf672f9e18898a642a216b16fbf79dcc08511a617af9a8553d7341d87478c';
    private const RC1_ACCEPTANCE_TOKEN = 'RELEASE_CANDIDATE_1';
    private const RC1_SOURCE_SHA = '8f2b8af5ec1ed8bc8bc5b69417455b1c680c0243';
    private const RC1_PACKAGE_SHA256 = '8ef8869421807d0370089c03a3766964274da44213cec3a2a9729119f30bc156';
    /**
     * The current executable gate (reconciled 2026-10-24): the owner verified the hardened package
     * on staging, so the next executable step waits on the owner's revamp information architecture
     * and branding (Sub-project 2+), per the owner decision of 2026-10-20.
     */
    private const CURRENT_GATE = '**Revamp information architecture and branding from the owner (Sub-project 2+) — NEXT (owner input)**';
    /** What the current gate unlocks (owner decision 2026-10-20). */
    private const NEXT_AFTER_GATE = 'Sub-project 2 admin screens begin only after the owner shares the information architecture and branding';
    /** The owner staging verification of the hardened package, recorded as done in every living record. */
    private const STAGING_VERIFICATION_DONE = 'Owner staging verification of the hardened package — **DONE / OWNER-VERIFIED** (2026-10-24)';
    /** The superseded staging-verification gate (reconciled 2026-10-23, superseded 2026-10-24). */
    private const SUPERSEDED_STAGING_GATE = '**Owner staging verification of the hardened package — NEXT**';
    /** The superseded "next after" wording of the staging-verification gate. */
    private const SUPERSEDED_NEXT_AFTER_STAGING = 'Next after the owner staging verification:';
    /** The owner staging verification evidence record. */
    private const STAGING_VERIFICATION_EVIDENCE = 'docs/project/evidence/OWNER-STAGING-VERIFICATION-HARDENED-2026-10-24.md';
    /** The superseded hardening gate (reconciled 2026-10-21, superseded 2026-10-23). */
    private const SUPERSEDED_HARDENING_GATE = '**Hardening program: full functionality, security and performance audit and fix loop — NEXT**';
    /** The superseded "next after" wording of the hardening gate. */
    private const SUPERSEDED_NEXT_AFTER_HARDENING = 'Next after the hardening program: Sub-project 2 admin screens';
    /** The hardening program status in every living record. */
    private const HARDENING_DONE = 'Hardening program (repository-executable fix loop) — **DONE / VERIFIED**';
    /** The hardening program evidence record. */
    private const HARDENING_EVIDENCE = 'docs/project/evidence/HARDENING-PROGRAM-2026-10-23.md';
    /** Deterministic package at the batches 5 and 6 head with the WordPress 6.9.11 / 7.0.8 / 7.1.4 certification (built twice, byte-identical); the hardening program's record, historical since the 2026-12 maintenance. */
    private const HARDENING_PACKAGE_FILES = 233;
    private const HARDENING_PACKAGE_SHA256 = 'f16aeecbc19642324573bc6e174414d6776c16ac07a0955d0fd2d7b2e27d7ba9';
    /** PR #228 squash-merged batches 5 and 6 to main (97/97 checks at exact head 2769200). */
    private const BATCH_5_6_MERGED_MAIN = '9837386e627fbbc32785525695e9d4e04e886840';
    /** The current development package: the follow-up for final answers, on top of #265, built twice, byte-identical. */
    private const CURRENT_PACKAGE_FILES = 169;
    private const CURRENT_PACKAGE_SHA256 = '73d5ebb4599736380fd49fc18c80b40fe599c719a4252a480ba7d3d4a037a29d';
    /** The crash-fix package (#265): the final package for the staging test and the live switch. */
    private const CRASH_FIX_PACKAGE_FILES = 169;
    private const CRASH_FIX_PACKAGE_SHA256 = 'e43376bdbb07671e94f460d27ad13a4ee954bb247be8447549349ad4f1d8e812';
    /** PR #265 squash-merged the crash fix to main. */
    private const CRASH_FIX_MERGED_MAIN = 'c2fb06bbac9281941f77e36e9e82a87e114c4b47';
    private const CRASH_FIX_MERGED_MAIN_SHORT = 'c2fb06bb';
    /** The dependency-batch package (#264); history once the crash fix changed distributable bytes. */
    private const DEPENDENCY_BATCH_PACKAGE_FILES = 169;
    private const DEPENDENCY_BATCH_PACKAGE_SHA256 = '82ac5828fa8c8c7909ad1524582f5c91af216b89757d8a86ec1d4946835c05a5';
    /** PR #264 squash-merged the dependency batch to main. */
    private const DEPENDENCY_BATCH_MERGED_MAIN = '6ba23de135c11d31249c155bd3a3cdea34f73941';
    private const DEPENDENCY_BATCH_MERGED_MAIN_SHORT = '6ba23de1';
    /** The renewal-settlement package (#263); history once the dependency batch changed distributable bytes. */
    private const SETTLEMENT_PACKAGE_FILES = 169;
    private const SETTLEMENT_PACKAGE_SHA256 = 'f7d29a76a3229842ec9d04baa8e2306b8df965623a63096525fee344d1f5eb7a';
    /** PR #263 squash-merged the second half of verified renewals to main. */
    private const SETTLEMENT_MERGED_MAIN = 'b9b6f665114602593d988a963427c9e26f6f0860';
    private const SETTLEMENT_MERGED_MAIN_SHORT = 'b9b6f66';
    /** The notification-signature package (#262); history once the renewal settlement changed distributable bytes. */
    private const SIGNATURE_PACKAGE_FILES = 166;
    private const SIGNATURE_PACKAGE_SHA256 = 'f5c226a0c42ecdd8d1a8135b1125477ece0fe0507a686cfe765d87acb91150fd';
    /** PR #262 squash-merged the notification signature check to main. */
    private const SIGNATURE_MERGED_MAIN = 'a7082de99f84fdab2e07a0b3236c276bcdce0b6b';
    private const SIGNATURE_MERGED_MAIN_SHORT = 'a7082de';
    /** The kept-notification package (#261); history once the signature check changed distributable bytes. */
    private const KEPT_NOTIFICATION_PACKAGE_FILES = 164;
    private const KEPT_NOTIFICATION_PACKAGE_SHA256 = '22d0e912daf8f2d6efa817cf2eebe4c14767fed7e564031eb0c21680e0824f5f';
    /** PR #261 squash-merged the kept-notification fix to main. */
    private const KEPT_NOTIFICATION_MERGED_MAIN = 'a0cb85e466788cec45e2c9b15389ec7685c08928';
    private const KEPT_NOTIFICATION_MERGED_MAIN_SHORT = 'a0cb85e';
    /** The renewal-verification groundwork package (#255); history once the kept-notification fix changed distributable bytes. */
    private const GROUNDWORK_PACKAGE_FILES = 162;
    private const GROUNDWORK_PACKAGE_SHA256 = '2ee2994bb22b588f194342be566e08b013973f8dad623698e8c4e875ed4760bc';
    /** PR #255 squash-merged the renewal groundwork to main; PR #257 the dependency change. */
    private const GROUNDWORK_MERGED_MAIN = 'd96e7f4832c407bd13f6177ee609a870f77a75fc';
    private const GROUNDWORK_MERGED_MAIN_SHORT = 'd96e7f4';
    private const DEPENDENCY_CHANGE_MERGED_MAIN = '0385332c77f45198801e9dff7e0699b80240d144';
    /** The rollback-safety package (#256); history once the renewal groundwork changed distributable bytes. */
    private const ROLLBACK_PACKAGE_FILES = 156;
    private const ROLLBACK_PACKAGE_SHA256 = '47a8a9fe824d6ca49cff47398c2c1f34d8997a683a208b5294094c1e104d2fd1';
    /** PR #256 squash-merged the rollback-safety change to main. */
    private const ROLLBACK_MERGED_MAIN = '95d6930c551a321efa24f7a54f55dae0e1e7628f';
    private const ROLLBACK_MERGED_MAIN_SHORT = '95d6930';
    /** The renewal-card and Arabic package (#254); history once the rollback-safety change changed distributable bytes. */
    private const RENEWAL_CARD_PACKAGE_FILES = 154;
    private const RENEWAL_CARD_PACKAGE_SHA256 = 'c62eab4904eb1b92c54773e9ff02df20112a0d8128ff7adbcd5dfc7af72122cb';
    /** PR #254 squash-merged the renewal card and the complete Arabic to main. */
    private const RENEWAL_CARD_MERGED_MAIN = 'e744a088f24675b7c258940830c977b44e5e5cc7';
    private const RENEWAL_CARD_MERGED_MAIN_SHORT = 'e744a08';
    /** The lost-notification lookup package (#253); history once the renewal card and the complete Arabic changed distributable bytes. */
    private const LOOKUP_PACKAGE_FILES = 151;
    private const LOOKUP_PACKAGE_SHA256 = '726ff62a774a15ec2c35a1d160cd94c1d8a9b244ebe6005fe2f1f189c47e1617';
    /** PR #253 squash-merged the lost-notification lookup to main. */
    private const LOOKUP_MERGED_MAIN = '0b1b7900af5f26645a1913c131be215b6fd8ad92';
    private const LOOKUP_MERGED_MAIN_SHORT = '0b1b790';
    /** The pending-payment results package (#252); history once the lost-notification lookup changed distributable bytes. */
    private const NONTERMINAL_PACKAGE_FILES = 150;
    private const NONTERMINAL_PACKAGE_SHA256 = '44309ab6570efea9658858296f961c5b2ccb29c3466985246277db357f9f6e2b';
    /** PR #252 squash-merged the pending-payment results fix to main. */
    private const NONTERMINAL_MERGED_MAIN = 'b36a8cb638e8ba25c40483e7e84d42d8ec691e4c';
    private const NONTERMINAL_MERGED_MAIN_SHORT = 'b36a8cb';
    /** The long payment link package (#251); history once the pending-payment results fix changed distributable bytes. */
    private const PAYMENT_LINK_PACKAGE_FILES = 149;
    private const PAYMENT_LINK_PACKAGE_SHA256 = '6db6fa7095bc5eaa0ad5f24d913279781756172e0fb75297812f16459e3a8e49';
    /** PR #251 squash-merged the long payment link fix to main. */
    private const PAYMENT_LINK_MERGED_MAIN = '5bb86839aa1cc93fde0d76ab21750488ae1b6822';
    private const PAYMENT_LINK_MERGED_MAIN_SHORT = '5bb8683';
    /** The WordPress.org readiness package (#250); history once the long payment link fix changed distributable bytes. */
    private const READINESS_PACKAGE_FILES = 149;
    private const READINESS_PACKAGE_SHA256 = '0d4e2b32a06c3a50cde7c5feac5b3b17891311a2bd28b27d2380738cfd77d416';
    /** PR #250 squash-merged WordPress.org readiness to main. */
    private const READINESS_MERGED_MAIN = '1c41845149b27d65964faa2db8d0607d910995c5';
    /** The UPayments request signing (HMAC) package (#248, merged to main as 2405364); history once the WordPress.org readiness tranche changed distributable bytes. */
    private const HMAC_PACKAGE_FILES = 236;
    private const HMAC_PACKAGE_SHA256 = '5c77291b8aec51588e5133e393edcb7d561a24cae4d423a3894a50a73cdce115';
    private const HMAC_MERGED_MAIN = '2405364';
    /** The first request signing package, superseded inside the same PR by the observed invalid-signature fix. */
    private const SUPERSEDED_HMAC_FIRST_PACKAGE_SHA256 = '35c8f58f060437aae7cefdfb13c5bea58cbfeb63b92225403a6691d0c2c19ffe';
    /** The 2026-12 maintenance package (#238, merged b02b585: dependencies, audit, WordPress 6.9.12 / 7.0.9 / 7.1.5 / 7.2 and WooCommerce 11.4, `Tested up to` in readme.txt only, the takeover official-name fix), superseded by the UPayments request signing. */
    private const MAINTENANCE_PACKAGE_FILES = 233;
    private const SUPERSEDED_MAINTENANCE_2026_12_PACKAGE_SHA256 = '4696839b56ea13736ca368263a16ea196e2c8ea3e571a83d892efbcc46e9402f';
    /** PR #238 squash-merged the 2026-12 maintenance to main. */
    private const MAINTENANCE_2026_12_MERGED_MAIN = 'b02b585';
    /** The first WordPress 7.2 and takeover package, superseded inside the same PR by the takeover review follow-up. */
    private const SUPERSEDED_WP_7_2_PACKAGE_SHA256 = '9cd6ef4ac5675b2e823d25a2dd6c64226436e4c7b6a849db107645dada432aef';
    /** The WooCommerce 11.4 maintenance package (WordPress 7.1.5 the newest certified), superseded inside the same PR by the WordPress 7.2 and takeover changes. */
    private const SUPERSEDED_WC_11_4_PACKAGE_SHA256 = 'a53fe8dcdac5b8f36012f20c4fd7b283f58293f2d58f54abde20794ebc893f05';
    /** The first 2026-12 maintenance package (WooCommerce 11.3), superseded inside the same PR by the WooCommerce 11.4 change. */
    private const SUPERSEDED_MAINTENANCE_PACKAGE_SHA256 = '0d9efaf10d0feb1bf4762d5087fcf4cfdf2f4624907647c6a4d6c8c1dd518549';
    /** The last change of the current package that changes distributable bytes. */
    private const CURRENT_PACKAGE_LAST_BYTE_CHANGE = 'the follow-up for final answers (one private note when money moved without a capture, and an unsettled result on an earlier payment page is checked again)';
    /** The last change of the crash-fix package that changed distributable bytes. */
    private const CRASH_FIX_PACKAGE_LAST_BYTE_CHANGE = 'the crash fix (what a payment needs is saved before anything it replaces is deleted, and a second payment of an order is no longer overlooked)';
    /** The last change of the dependency-batch package that changed distributable bytes. */
    private const DEPENDENCY_BATCH_PACKAGE_LAST_BYTE_CHANGE = 'the dependency batch of 2026-12-23 (only reference lines of the language files)';
    /** The last change of the renewal-settlement package that changed distributable bytes. */
    private const SETTLEMENT_PACKAGE_LAST_BYTE_CHANGE = 'the second half of verified subscription renewals (the authenticated status check that settles a charge and the merchant tool, behind the closed automatic-renewal gate) and, for ordinary orders, the follow-up runs after a key correction';
    /** The last change of the notification-signature package that changed distributable bytes. */
    private const SIGNATURE_PACKAGE_LAST_BYTE_CHANGE = 'the signature check of UPayments notifications (extra protection that never decides a payment or rejects a notification, and the setup check that shows it)';
    /** The last change of the kept-notification package that changed distributable bytes. */
    private const KEPT_NOTIFICATION_PACKAGE_LAST_BYTE_CHANGE = 'the kept-notification fix (a check that the keys made impossible does not count, and WooCommerce does not cancel an order whose kept notification could not be checked, for up to 48 hours)';
    /** The last change of the renewal-verification groundwork package that changed distributable bytes. */
    private const GROUNDWORK_PACKAGE_LAST_BYTE_CHANGE = 'the groundwork for verified subscription renewals (renewal orders, one request per billing cycle and held cycles behind the closed automatic-renewal gate, and the billing-table columns they need)';
    /** The last change of the rollback-safety package that changed distributable bytes. */
    private const ROLLBACK_PACKAGE_LAST_BYTE_CHANGE = 'the rollback-safety change (a rollback names an order it cannot save, records payments on it, and never drops an unproven value)';
    /** The last change of the renewal-card and Arabic package that changed distributable bytes. */
    private const RENEWAL_CARD_PACKAGE_LAST_BYTE_CHANGE = 'the renewal card of a subscription bought with a new card (the UPayments card token is stored only when exactly one new card appears, otherwise the subscription is paused as "Card needed"; the automatic-renewal gate stays closed) and the complete Arabic translation';
    /** The last change of the lost-notification lookup package that changed distributable bytes. */
    private const LOOKUP_PACKAGE_LAST_BYTE_CHANGE = 'the lost-notification lookup (when neither the UPayments notification nor the customer\'s return arrives, the payment session of the accepted Charge is looked up and checked with the authenticated status check; the lookup answer never marks an order paid or failed)';
    /** The last change of the pending-payment results package that changed distributable bytes. */
    private const NONTERMINAL_PACKAGE_LAST_BYTE_CHANGE = 'the pending-payment results fix (results UPayments has not marked as final are checked again, and a final result is never replaced by an older answer that is not final)';
    /** The last change of the long payment link package that changed distributable bytes. */
    private const PAYMENT_LINK_PACKAGE_LAST_BYTE_CHANGE = 'the long payment link fix (payment links returned by UPayments accepted up to 2048 characters, was 250; an accepted Charge without a usable link recorded on the order without replacing an earlier attempt, with a private order note)';
    /** The last change of the readiness package that changed distributable bytes. */
    private const READINESS_PACKAGE_LAST_BYTE_CHANGE = 'the WordPress.org readiness tranche (takeover directory compliance, own names on fresh installs, directory compliance: the `UPayments.php` shim removed, the unwired admin bundle left out of the package, the privacy exporter/eraser, sanitized request input)';
    /** The last change of the HMAC package that changed distributable bytes. */
    private const HMAC_PACKAGE_LAST_BYTE_CHANGE = 'the UPayments request signing change (every UPayments API request signed with HMAC-SHA256; the new write-only Secret Key (HMAC) setting `hmac_signature_key`; no request without a secret), with its review follow-ups (the last: a `401` whose whole error value is `Invalid signature`, the text the sandbox returns, is recognised as a signature refusal like the documented `INVALID_SIGNATURE`)';
    /** The last commit of the 2026-12 maintenance that changed distributable bytes. */
    private const MAINTENANCE_PACKAGE_LAST_BYTE_CHANGE = 'the takeover official-name fix of the 2026-12 maintenance PR (the official 3.1.2 update-checker names and the official customer-token user meta), with its review follow-up (exact update-checker names, the customer-token report only with other official evidence)';
    /** The batches 5 and 6 package before the WordPress point-release certification moved the admin-schemes provenance. */
    private const PRE_WP_POINT_RELEASE_PACKAGE_SHA256 = '1b7a5aca04ee09a79fae816cf2d18e34177c55f63a851bb95f0a113d9e91812f';
    /** The batch 4 package (#226); historical once batches 5 and 6 changed distributable bytes. */
    private const BATCH_4_PACKAGE_SHA256 = '2a8e1aba7e056151a5995c9147eccfd2700efe866ac7b8c36ed87f2b17def6db';
    /** The batch 3 package (#223) the owner verified on staging; historical once batch 4 changed distributable bytes. */
    private const STAGING_VERIFIED_PACKAGE_SHA256 = 'f86744833a196a6eef7bcff5f79bd179face94dd0ad42b7f90bb5c6d091502d8';
    /** Sub-project 1 status in every living record. */
    private const SUBPROJECT_1_DONE = 'Sub-project 1 design-token system and admin component library — **DONE / VERIFIED**';
    /** The 0c owner staging review passed on the My Organic World staging copy (2026-10-22). */
    private const SUBPROJECT_0C_REVIEW_DONE = 'Sub-project 0c owner staging review — **DONE / OWNER-VERIFIED** (2026-10-22)';
    /** The superseded 0c review wording: the review is no longer pending. */
    private const SUPERSEDED_0C_REVIEW_PENDING = 'Sub-project 0c owner staging review — **pending owner action**';
    /** The 0c owner staging review evidence record. */
    private const SUBPROJECT_0C_REVIEW_EVIDENCE = 'docs/project/evidence/SUBPROJECT-0C-OWNER-STAGING-REVIEW-2026-10-22.md';
    /** The binding owner decision that put the hardening program first. */
    private const OWNER_DECISION_HARDENING = 'Owner decision 2026-10-20';
    /** Sub-project 1 is done; it can never be the next gate again. */
    private const PREMATURE_SUBPROJECT_1_GATE = 'Sub-project 1 design-token system and admin component library — NEXT';
    /** The superseded 0c exit gate (reconciled 2026-10-19, superseded 2026-10-21). */
    private const SUPERSEDED_0C_EXIT_GATE = '**Sub-project 0c exit gate: owner staging review of the onboarding backend — NEXT**';
    /** The superseded 0c gate wording: 0c shipped no UI. */
    private const SUPERSEDED_0C_GATE = 'Sub-project 0c onboarding UI — NEXT';
    /** The release gate stays open until Sub-project 5; it is no longer the current executable gate. */
    private const RELEASE_GATE = 'Release gate (open): **external certification & release readiness**';
    /** The same current gate as a machine identifier (architecture contract). */
    private const CURRENT_GATE_ID = 'revamp_ia_and_branding_from_owner';
    /** The superseded staging-verification gate as a machine identifier. */
    private const SUPERSEDED_STAGING_GATE_ID = 'owner_staging_verification_hardened_package';
    /** The superseded hardening gate as a machine identifier. */
    private const SUPERSEDED_HARDENING_GATE_ID = 'hardening_program_audit_fix_loop';
    /** The Sub-project 1 evidence record. */
    private const SUBPROJECT_1_EVIDENCE = 'docs/project/evidence/SUBPROJECT-1-DESIGN-SYSTEM-2026-10-21.md';
    /** Last SP1 runtime-bearing merge (PR #211, the whole-SP1 UI and accessibility hardening). */
    private const SUBPROJECT_1_LAST_MERGE = '453e103bd5dc2c81f35e65520ac29dfa9182fbc5';
    /** Deterministic package at the Sub-project 1 close (built twice, byte-identical). */
    private const SUBPROJECT_1_PACKAGE_SHA256 = '2e1f7c0349db7a6ab6709de35dc47099609a8a8c761f4a577b2006555fbe4af4';
    /** The superseded Task 8 package; no living record may still present it as current. */
    private const SUPERSEDED_TASK_8_PACKAGE_SHA256 = '67beb72db5e829af5557a258db11c022312312589c11f156b6ce7665e0ed65ac';
    private const SUPERSEDED_GATE ='Current executable gate: **external certification & release readiness**.';
    /**
     * WordPress releases certified by the Compatibility matrix and the currentness gate (2026-12-21):
     * the floor (6.9) plus the three newest lines (7.0, 7.1, 7.2), each at its latest patch. WordPress
     * names a line's first release without a patch digit (`7.2`), and WP-CLI installs exactly that.
     */
    private const CERTIFIED_WP_POINT_RELEASES = array('6.9.12', '7.0.9', '7.1.5', '7.2');
    /** The superseded WordPress point releases; no workflow cell or currentness pin may still run them. */
    private const SUPERSEDED_WP_POINT_RELEASES = array('6.9.11', '7.0.8', '7.1.4');
    /**
     * WooCommerce releases certified by the Compatibility matrix and the currentness gate (2026-12-21):
     * the floor (10.8) plus the three newest minor lines (11.2, 11.3, 11.4), each at its latest patch.
     */
    private const CERTIFIED_WC_RELEASES = array('10.8.2', '11.2.3', '11.3.2', '11.4.1');
    /** The superseded WooCommerce pins; no workflow cell, currentness pin or living matrix may still run them. */
    private const SUPERSEDED_WC_RELEASES = array('10.8.1', '11.1.2', '11.2.2', '11.3.1');
    /** The WordPress series `readme.txt` claims (`Tested up to`); Plugin Check allows it in the readme only. */
    private const WP_TESTED_UP_TO = '7.2';
    /** The WooCommerce series the plugin header claims (`WC tested up to`). */
    private const WC_TESTED_UP_TO = '11.4';

    /**
     * Canonical living records that a fresh chat/agent may use to establish the
     * current Approach 3 coordinate.
     *
     * @return array<int, string>
     */
    private static function living_state_files(): array {
        return array(
            'AGENTS.md',
            'docs/project/START-HERE.md',
            'docs/project/PROJECT-STATUS.md',
            'docs/project/OWNER-HANDOFF.md',
            'docs/project/NEW-CHAT-HANDOFF.md',
            'docs/superpowers/plans/2026-09-10-approach-3-t03-legacy-direct-characterization.md',
            '.ai-architect/implementation-plan.md',
            '.ai-architect/architecture-contract.yaml',
        );
    }

    public function test_living_control_plane_records_the_t3_merged_main_coordinate(): void {
        foreach (self::living_state_files() as $path) {
            $content = self::read_repository_file($path);
            self::assertStringContainsString(
                self::T3_MERGED_MAIN_SHA,
                $content,
                $path . ' must record the current merged T3 main coordinate'
            );
        }
    }

    public function test_start_here_records_external_readiness_as_the_current_successor(): void {
        $content = self::read_repository_file('docs/project/START-HERE.md');

        self::assertStringContainsString('docs/superpowers/plans/2026-09-26-external-certification-release-readiness.md', $content);
        self::assertStringContainsString('Program phase | **SUPCheckout revamp — Revamp information architecture and branding from the owner (Sub-project 2+)**', $content);
        self::assertStringNotContainsString('Program phase | **SUPCheckout revamp — Owner staging verification', $content);
        self::assertStringNotContainsString('Program phase | **SUPCheckout revamp — Hardening program', $content);
        self::assertStringNotContainsString('Program phase | **SUPCheckout revamp — Sub-project 0c exit gate', $content);
        self::assertStringNotContainsString('Program phase | **SUPCheckout revamp — Sub-project 1', $content);
        self::assertStringNotContainsString('Program phase | **SUPCheckout revamp — Sub-project 0b takeover**', $content);
        self::assertStringNotContainsString('Program phase | **SUPCheckout revamp — Sub-project 0c onboarding UI**', $content);
        self::assertStringNotContainsString('finish the rehearsal', $content);
        self::assertStringContainsString('release program external certification & release readiness stays open', $content);
        self::assertStringNotContainsString('Program phase | **external certification & release readiness** |', $content);
        self::assertStringContainsString('R6 | **DONE / VERIFIED**', $content);
        self::assertStringNotContainsString('Plan: `docs/superpowers/plans/2026-09-10-post-t3-ecosystem-hardening.md`', $content);
        self::assertStringNotContainsString('Program phase | **Approach 3 post-T3 ecosystem hardening**', $content);
    }

    public function test_living_control_plane_records_post_t3_milestone_merge_and_no_deleted_branch_as_active(): void {
        $paths = array(
            'AGENTS.md',
            'docs/project/START-HERE.md',
            'docs/project/PROJECT-STATUS.md',
            'docs/project/OWNER-HANDOFF.md',
            'docs/project/NEW-CHAT-HANDOFF.md',
            '.ai-architect/implementation-plan.md',
            '.ai-architect/architecture-contract.yaml',
        );

        foreach ($paths as $path) {
            $content = self::read_repository_file($path);
            self::assertStringContainsString(self::POST_T3_MILESTONE_MAIN_SHA, $content, $path);
            self::assertStringNotContainsString('active draft PR #108', strtolower($content), $path);
            self::assertStringNotContainsString('Active integration: draft PR #108', $content, $path);
        }

        foreach (array(
            'AGENTS.md',
            'docs/project/START-HERE.md',
            'docs/project/PROJECT-STATUS.md',
            'docs/project/OWNER-HANDOFF.md',
            'docs/project/NEW-CHAT-HANDOFF.md',
            '.ai-architect/implementation-plan.md',
        ) as $path) {
            $content = self::read_repository_file($path);
            self::assertStringNotContainsString('audit/post-t3-ecosystem-hardening', $content, $path);
        }
    }

    public function test_agent_instructions_do_not_send_new_sessions_back_to_pre_t3_work(): void {
        $content = self::read_repository_file('AGENTS.md');

        self::assertStringContainsString('post-t3-ecosystem-hardening', $content);
        self::assertStringNotContainsString(
            'The next substantive action is direct characterization of the legacy return/webhook/private verification surfaces before any further consolidation.',
            $content
        );
    }

    public function test_t3_plan_is_closed_as_verified_runtime_neutral_work(): void {
        $content = self::read_repository_file(
            'docs/superpowers/plans/2026-09-10-approach-3-t03-legacy-direct-characterization.md'
        );

        self::assertStringContainsString('**Status:** DONE / VERIFIED — RUNTIME-NEUTRAL', $content);
        self::assertStringNotContainsString('**Status:** IN PROGRESS', $content);
    }

    public function test_post_t3_plan_distinguishes_merged_t3_from_runtime_bearing_t2(): void {
        $content = self::read_repository_file(
            'docs/superpowers/plans/2026-09-10-post-t3-ecosystem-hardening.md'
        );

        self::assertStringContainsString(self::T3_MERGED_MAIN_SHA, $content);
        self::assertStringContainsString(self::T2_RUNTIME_BEARING_MAIN_SHA, $content);
        self::assertStringNotContainsString(
            'Record T3 merge `a7a8bbfc3a1dc551127b7ead897c964e95c7cec9` as current runtime-bearing main.',
            $content
        );
    }

    public function test_e3_runtime_package_evidence_is_exact_in_living_records(): void {
        $expected = array(
            'AGENTS.md' => 'Its deterministic package is 55 files / SHA-256 `' . self::POST_T3_E3_PACKAGE_SHA256 . '`.',
            'docs/project/START-HERE.md' => 'Its deterministic package is 55 files / SHA-256 `' . self::POST_T3_E3_PACKAGE_SHA256 . '`.',
            'docs/project/PROJECT-STATUS.md' => '- deterministic installable package — **55 files**, SHA-256 `' . self::POST_T3_E3_PACKAGE_SHA256 . '`.',
            'docs/project/OWNER-HANDOFF.md' => 'its deterministic 55-file candidate package SHA-256 is `' . self::POST_T3_E3_PACKAGE_SHA256 . '`.',
            'docs/project/NEW-CHAT-HANDOFF.md' => '- deterministic package — 55 files / SHA-256 `' . self::POST_T3_E3_PACKAGE_SHA256 . '`.',
        );

        foreach ($expected as $path => $package_evidence) {
            $content = self::read_repository_file($path);
            self::assertStringContainsString(self::POST_T3_E3_RUNTIME_CHECKPOINT_SHA, $content, $path);
            self::assertStringContainsString($package_evidence, $content, $path);
        }
    }

    public function test_current_post_t3_gate_cannot_regress_before_r5_decision(): void {
        $agents = self::read_repository_file('AGENTS.md');
        $start = self::read_repository_file('docs/project/START-HERE.md');
        $status = self::read_repository_file('docs/project/PROJECT-STATUS.md');
        $handoff = self::read_repository_file('docs/project/NEW-CHAT-HANDOFF.md');
        $implementation = self::read_repository_file('.ai-architect/implementation-plan.md');
        $contract = self::read_repository_file('.ai-architect/architecture-contract.yaml');

        self::assertStringContainsString('E3 repository-executable runtime evidence is **DONE / VERIFIED**', $agents);
        self::assertStringContainsString('R2 callback portability/cache safety is **DONE / VERIFIED**', $agents);
        self::assertStringContainsString('R3 subscription safety is **DONE / VERIFIED**', $agents);
        self::assertStringContainsString('R5 callback lifecycle consolidation is **DONE / VERIFIED**', $agents);
        self::assertStringContainsString('.github/workflows/ecosystem-certification.yml', $agents);
        self::assertStringContainsString('Current operational gate | ' . self::CURRENT_GATE, $start);
        self::assertStringContainsString('Release gate | **external certification & release readiness — open**', $start);
        self::assertStringNotContainsString('Current operational gate | **external certification & release readiness** |', $start);
        self::assertStringContainsString('E3 repository-executable | **DONE / VERIFIED**', $start);
        self::assertStringContainsString('R2 | **DONE / VERIFIED**', $start);
        self::assertStringContainsString('R3 | **DONE / VERIFIED**', $start);
        self::assertStringContainsString('R4 | **DONE / VERIFIED**', $start);
        self::assertStringContainsString('R5 | **DONE / VERIFIED**', $start);
        self::assertStringContainsString('Current executable gate: ' . self::CURRENT_GATE, $status);
        self::assertStringContainsString('Current executable gate: ' . self::CURRENT_GATE, $handoff);
        self::assertStringContainsString('| Current executable gate | ' . self::CURRENT_GATE, $status);
        self::assertStringContainsString(self::RELEASE_GATE, $status);
        self::assertStringContainsString(self::RELEASE_GATE, $handoff);
        self::assertStringNotContainsString(self::SUPERSEDED_GATE, $status);
        self::assertStringNotContainsString(self::SUPERSEDED_GATE, $handoff);
        foreach (array('docs/project/START-HERE.md' => $start, 'docs/project/PROJECT-STATUS.md' => $status) as $living => $text) {
            self::assertStringContainsString('Publication remains **NOT AUTHORIZED**', $text, $living);
            self::assertStringContainsString('Automatic recurring `VERIFIED_SUCCESS` remains **FAIL-CLOSED', $text, $living);
        }
        self::assertStringContainsString('E3 repository-executable exact-head checkpoint: `' . self::POST_T3_E3_RUNTIME_CHECKPOINT_SHA . '`', $implementation);
        self::assertStringContainsString('latest_e3_runtime_checkpoint: ' . self::POST_T3_E3_RUNTIME_CHECKPOINT_SHA, $contract);
        self::assertStringContainsString('e3_repository_status: done_verified', $contract);
        self::assertStringContainsString('r2_status: done_verified', $contract);
        self::assertStringContainsString('r3_status: done_verified', $contract);
        self::assertStringContainsString('r4_status: done_verified', $contract);
        self::assertStringContainsString('r5_status: done_verified', $contract);
        self::assertStringContainsString('r6_status: done_verified', $contract);
        self::assertStringContainsString('release_gate: external_certification_release_readiness', $contract);
        self::assertStringContainsString('current_gate: ' . self::CURRENT_GATE_ID, $contract);
        self::assertStringNotContainsString('current_gate: external_certification_release_readiness', $contract);
        self::assertStringNotContainsString('current_gate: ' . self::SUPERSEDED_HARDENING_GATE_ID, $contract);
        self::assertStringNotContainsString('current_gate: ' . self::SUPERSEDED_STAGING_GATE_ID, $contract);
        self::assertStringContainsString('approach3_status: owner_accepted', $contract);
        self::assertStringContainsString('owner_acceptance_token: OWNER_TECHNICAL_ACCEPTANCE=' . self::RC1_ACCEPTANCE_TOKEN, $contract);
        self::assertStringContainsString('historical_approach3_acceptance_token: OWNER_TECHNICAL_ACCEPTANCE=APPROACH_3', $contract);
        self::assertStringContainsString('historical_approach3_source: 146d65a1c182630c1acc651cacafe30cff5f6b79', $contract);
        self::assertStringContainsString('publication_authorized: false', $contract);
        self::assertSame(1, substr_count($contract, 'owner_accepted_rc1_source:'), 'exactly one owner_accepted_rc1_source');
        self::assertSame(1, substr_count($contract, 'owner_accepted_rc1_package_sha256:'), 'exactly one package sha key');
        self::assertStringNotContainsString('owner_accepted_approach3_source:', $contract);
        self::assertStringContainsString('external_readiness_integrated_main: 705862bd2138126b53ea428551b326a0fd8961bc', $contract);
        self::assertStringNotContainsString('current_repository_maintenance_main:', $contract);
        self::assertStringNotContainsString('latest_merged_approach_3_main: 1c95bc94', $contract);
        $scope = self::read_repository_file('docs/project/RELEASE-SCOPE-DECISION.md');
        self::assertStringContainsString('BLOCKED / EXCLUDED FROM FIRST PUBLIC PRODUCTION CLAIM', $scope);
        $gate = self::read_repository_file('docs/project/RELEASE-CANDIDATE-GATE.md');
        self::assertStringContainsString('Mandatory for core one-time payment RC', $gate);
        self::assertStringContainsString('Feature-scoped blockers', $gate);
        self::assertStringContainsString('- [x] all permanent CI green on certified repository head', $gate);
        self::assertStringContainsString('- [x] accepted runtime/package provenance understood', $gate);
        self::assertStringContainsString('- [x] public-claims audit complete', $gate);
        self::assertStringContainsString('- [x] release scope explicitly locked', $gate);
        self::assertStringContainsString('- [x] production auth contract resolved for provider API traffic', $gate);
        self::assertStringContainsString('RESOLVED_ACCOUNT_SCOPED_BEARER_ONLY', $gate);
        self::assertStringContainsString('- [ ] owner technical acceptance of a package that contains PR #138', $gate);
        self::assertStringContainsString('- [ ] live one-time payment acceptance complete', $gate);
        $status_hdr = self::read_repository_file('docs/project/PROJECT-STATUS.md');
        self::assertStringContainsString('Historical Approach 2 package', $status_hdr);
        self::assertStringContainsString('external-certification-release-readiness', $status_hdr);
        self::assertStringNotContainsString('Active program | `post-t3-ecosystem-hardening`', $status_hdr);
        $rel = self::read_repository_file('docs/project/RELEASE-ENGINEERING.md');
        self::assertStringContainsString('Current state (authoritative)', $rel);
        self::assertStringContainsString('Release Candidate 1: CURRENT OWNER-ACCEPTED TECHNICAL BASELINE', $rel);
        self::assertStringNotContainsString('Approach 3: CURRENT OWNER-ACCEPTED TECHNICAL BASELINE', $rel);
        $road = self::read_repository_file('docs/ENGINEERING-ROADMAP.md');
        self::assertStringContainsString('Current state (authoritative)', $road);
        $start = self::read_repository_file('docs/project/START-HERE.md');
        self::assertStringContainsString('external-certification-release-readiness', $start);
        self::assertStringContainsString('**Last reconciled:** 2026-12-21', $status_hdr);
        self::assertStringContainsString('Plan: `docs/superpowers/plans/2026-09-26-external-certification-release-readiness.md`', $handoff);
        self::assertStringContainsString('Next release dependency: **fresh owner acceptance of a package containing PR #138**', $handoff);
        // Owner decision 2026-10-08: the account probe is an accepted resolution path, so every
        // living handoff surface must name it instead of implying a provider answer is the only route.
        foreach (array('docs/project/PROJECT-STATUS.md', 'docs/project/OWNER-HANDOFF.md', 'docs/project/NEW-CHAT-HANDOFF.md') as $living) {
            $text = self::read_repository_file($living);
            self::assertStringContainsString('PRODUCTION-AUTH-ACCOUNT-PROBE.md', $text, $living);
            self::assertStringNotContainsString('**UPayments provider-contract clarification**', $text, $living);
        }
        self::assertStringNotContainsString('5. **R6:** immutable exact-head qualification, remaining manual/external evidence, fresh owner re-acceptance and explicit version/publication decision.', $handoff);
        self::assertStringNotContainsString('Immediate R6 boundary', self::read_repository_file('docs/project/NEW-CHAT-HANDOFF.md'));
        // FINAL-4: stale current-looking Approach-2/T1-T2 claims must be quarantined as historical.
        $road = self::read_repository_file('docs/ENGINEERING-ROADMAP.md');
        self::assertStringContainsString('Historical owner/admin/local stage', $road);
        self::assertStringContainsString('Historical only. This section does not describe current repository state.', $road);
        self::assertStringContainsString('At that historical checkpoint, the remaining program was', $road);
        self::assertStringNotContainsString('## Current owner/admin/local stage', $road);
        self::assertStringNotContainsString('The current remaining program is', $road);
        $rel = self::read_repository_file('docs/project/RELEASE-ENGINEERING.md');
        self::assertStringContainsString('Historical release evidence boundary', $rel);
        self::assertStringContainsString('At that checkpoint, the latest runtime-bearing certified baseline was', $rel);
        self::assertStringNotContainsString('## Release evidence boundary', $rel);
        self::assertStringNotContainsString('Current repository maintenance base', $road);
        self::assertStringNotContainsString('Current repository maintenance base', $rel);
        self::assertStringContainsString('External-readiness integrated baseline: 705862bd2138126b53ea428551b326a0fd8961bc', $road);
        self::assertStringContainsString('External-readiness integrated baseline: 705862bd2138126b53ea428551b326a0fd8961bc', $rel);
        self::assertStringContainsString('r5_decision: B', $contract);
        self::assertStringContainsString('r5_certified_head: 6fc225fc736da107de533ba8e19a12dc5c37227d', $contract);
        self::assertStringContainsString('r5_merged_main: 50170ea7f0d17b792e133a70beee48da7e2b6326', $contract);

        self::assertStringNotContainsString('current_gate: r2-callback-portability-cache-safety', $contract);
        self::assertStringNotContainsString('current_gate: r3-subscription-safety', $contract);
        self::assertStringNotContainsString('current_gate: r4-subscription-scalability-observability', $contract);
        self::assertStringNotContainsString('current_gate: r5-callback-lifecycle-consolidation', $contract);
        self::assertStringNotContainsString('current_gate: r6-final-qualification', $contract);
        self::assertStringNotContainsString('current_gate: r6_independent_review', $contract);
        self::assertStringNotContainsString('Current executable gate: **R2 callback portability / cache safety**.', $status);
        self::assertStringNotContainsString('Current executable gate: **E3 theme/cache/CDN/optimizer/analytics compatibility**.', $handoff);
        self::assertStringNotContainsString('Current executable gate: **R3 subscription safety**.', $status);
        self::assertStringNotContainsString('Current executable gate: **R4 subscription scalability/observability**.', $status);
        self::assertStringNotContainsString('Current executable gate: **R5/T4 architecture decision**.', $status);
        self::assertStringNotContainsString('Current executable gate: **R5/T4 architecture decision**.', $handoff);
        self::assertStringNotContainsString('Current executable gate: **R6 final qualification**.', $status);
        self::assertStringNotContainsString('Current executable gate: **R6 final qualification**.', $handoff);
        self::assertStringNotContainsString('Current executable gate: **R6 independent review**.', $status);
        self::assertStringNotContainsString('Current executable gate: **R6 independent review**.', $handoff);
        self::assertStringNotContainsString('current_gate: e3-theme-cache-analytics', $contract);

        // Approach 3 stays recorded as the superseded historical acceptance; reject stale Approach-2-as-current claims.
        self::assertStringContainsString('OWNER_TECHNICAL_ACCEPTANCE=APPROACH_3', $agents);
        self::assertStringContainsString('OWNER_TECHNICAL_ACCEPTANCE=APPROACH_3', $status);
        self::assertStringContainsString('OWNER_TECHNICAL_ACCEPTANCE=APPROACH_3', $handoff);
        self::assertStringNotContainsString('ACCEPTED only for the frozen Approach 2', $status);
        self::assertStringNotContainsString('A fresh owner acceptance is required at Approach 3 closeout.', $agents);
    }

    public function test_release_candidate_1_is_the_current_owner_acceptance_everywhere(): void {
        $living = array(
            'AGENTS.md',
            'docs/COMPATIBILITY.md',
            'docs/ENGINEERING-ROADMAP.md',
            'docs/project/START-HERE.md',
            'docs/project/PROJECT-STATUS.md',
            'docs/project/OWNER-HANDOFF.md',
            'docs/project/NEW-CHAT-HANDOFF.md',
            'docs/project/RELEASE-ENGINEERING.md',
        );
        foreach ($living as $path) {
            $content = self::read_repository_file($path);
            self::assertStringContainsString('OWNER_TECHNICAL_ACCEPTANCE=' . self::RC1_ACCEPTANCE_TOKEN, $content, $path);
            self::assertStringContainsString(self::RC1_SOURCE_SHA, $content, $path);
            self::assertStringContainsString(self::RC1_PACKAGE_SHA256, $content, $path);
        }

        // No living section may still present Approach 3 as the current acceptance anchor.
        $stale_current_claims = array(
            'Approach 3 is the current owner-accepted technical baseline',
            '| Approach 3 | **DONE / VERIFIED / OWNER ACCEPTED** |',
            '| Frozen accepted baseline | `146d65a1c182630c1acc651cacafe30cff5f6b79` (Approach 3) |',
            'Current executable gate: **external certification & release readiness**. Approach 3 owner acceptance recorded at',
            'the current distributable candidate postdates that accepted package and therefore requires fresh final acceptance',
        );
        foreach ($living as $path) {
            $content = self::read_repository_file($path);
            foreach ($stale_current_claims as $claim) {
                self::assertStringNotContainsString($claim, $content, $path);
            }
        }

        $contract = self::read_repository_file('.ai-architect/architecture-contract.yaml');
        self::assertStringContainsString('owner_accepted_rc1_source: ' . self::RC1_SOURCE_SHA, $contract);
        self::assertStringContainsString('owner_accepted_rc1_package_sha256: ' . self::RC1_PACKAGE_SHA256, $contract);
        self::assertStringContainsString('owner_accepted_rc1_package_files: 62', $contract);
        self::assertStringContainsString('historical_approach3_package_sha256: 0f9c4b6004b31c80b837bd1adca8cf0226abc67fc2c87d6bc3da937b1552d1dd', $contract);

        $status = self::read_repository_file('docs/project/PROJECT-STATUS.md');
        self::assertStringContainsString('| Release Candidate 1 | **CURRENT OWNER-ACCEPTED TECHNICAL BASELINE** |', $status);
        self::assertStringContainsString('| Approach 3 | **HISTORICAL / SUPERSEDED OWNER-ACCEPTED BASELINE** |', $status);
        self::assertStringNotContainsString('| Approach 3 | **CURRENT OWNER-ACCEPTED TECHNICAL BASELINE** |', $status);

        // Acceptance is technical only: it must not unlock publication or clear provider/live gates.
        $gate = self::read_repository_file('docs/project/RELEASE-CANDIDATE-GATE.md');
        self::assertStringContainsString('RELEASE CANDIDATE: BLOCKED', $gate);
        self::assertStringContainsString('- [x] production auth contract resolved for provider API traffic', $gate);
        self::assertStringContainsString('RESOLVED_ACCOUNT_SCOPED_BEARER_ONLY', $gate);
        self::assertStringContainsString('- [ ] owner technical acceptance of a package that contains PR #138', $gate);
        self::assertStringContainsString('- [ ] live one-time payment acceptance complete', $gate);
        self::assertStringContainsString('publication_authorized: false', $contract);
    }

    public function test_architecture_contract_records_external_readiness_as_current_program(): void {
        $content = self::read_repository_file('.ai-architect/architecture-contract.yaml');

        self::assertStringContainsString("  t03:\n", $content);
        self::assertStringContainsString('    status: done_verified', $content);
        self::assertStringContainsString('    merged_main_sha: ' . self::T3_MERGED_MAIN_SHA, $content);
        self::assertStringContainsString('  external_readiness:', $content);
        self::assertStringContainsString('    name: external-certification-release-readiness', $content);
        self::assertStringContainsString('    plan: docs/superpowers/plans/2026-09-26-external-certification-release-readiness.md', $content);
        self::assertStringContainsString('    release_gate: external_certification_release_readiness', $content);
        self::assertStringContainsString('    next_external_gate: provider_contract_clarification', $content);
        self::assertStringNotContainsString('  next_runtime_candidate:', $content);
        self::assertStringNotContainsString('post-t02-evidence-review', $content);
    }

    public function test_control_plane_records_name_the_same_current_gate(): void {
        $contract = self::read_repository_file('.ai-architect/architecture-contract.yaml');
        self::assertStringContainsString("  revamp:\n", $contract);
        self::assertStringContainsString('    subproject_0a_status: done_verified', $contract);
        self::assertStringContainsString('    subproject_0b_status: tasks_1_12_merged', $contract);
        self::assertStringContainsString('    subproject_0c_plan: docs/superpowers/plans/2026-10-18-subproject-0c-onboarding-backend.md', $contract);
        self::assertStringContainsString('    subproject_0c_status: onboarding_backend_tasks_1_10', $contract);
        self::assertStringContainsString('    current_gate: ' . self::CURRENT_GATE_ID, $contract);
        self::assertStringContainsString('    subproject_0c_owner_staging_review: done_owner_verified', $contract);
        self::assertStringContainsString('    subproject_1_plan: docs/superpowers/plans/2026-10-19-subproject-1-design-system.md', $contract);
        self::assertStringContainsString('    subproject_1_status: done_verified', $contract);
        self::assertStringContainsString('    subproject_1_last_merge: ' . self::SUBPROJECT_1_LAST_MERGE, $contract);
        self::assertStringContainsString('    subproject_1_evidence: ' . self::SUBPROJECT_1_EVIDENCE, $contract);
        self::assertStringContainsString('    owner_decision_2026_10_20: hardening_program_before_revamp_ia_and_branding', $contract);
        self::assertStringContainsString('    next: subproject_2_after_owner_ia_and_branding', $contract);
        self::assertStringNotContainsString('next: subproject_1_design_tokens', $contract);
        self::assertStringNotContainsString('current_gate: subproject_0c_exit_owner_staging_review', $contract);
        self::assertSame(1, substr_count($contract, 'current_gate:'), 'the architecture contract names exactly one current gate');

        $implementation = self::read_repository_file('.ai-architect/implementation-plan.md');
        self::assertStringContainsString('## Current program — SUPCheckout revamp', $implementation);
        self::assertStringContainsString(self::RELEASE_GATE, $implementation);
        self::assertStringNotContainsString('Current executable gate: **R6 final qualification**', $implementation);
        self::assertStringNotContainsString('## Current successor — post-T3 ecosystem hardening', $implementation);

        $records = array(
            'docs/project/START-HERE.md' => 'Current operational gate | ',
            'docs/project/PROJECT-STATUS.md' => 'Current executable gate: ',
            'docs/project/NEW-CHAT-HANDOFF.md' => 'Current executable gate: ',
            '.ai-architect/implementation-plan.md' => 'Current executable gate: ',
            'AGENTS.md' => 'Current executable gate: ',
        );
        foreach ($records as $path => $label) {
            $content = self::read_repository_file($path);
            self::assertStringContainsString($label . self::CURRENT_GATE, $content, $path);
            self::assertStringNotContainsString(self::SUPERSEDED_GATE, $content, $path);
            self::assertStringNotContainsString(self::SUPERSEDED_0C_GATE, $content, $path);
            self::assertStringNotContainsString(self::PREMATURE_SUBPROJECT_1_GATE, $content, $path);
            self::assertStringNotContainsString($label . self::SUPERSEDED_0C_EXIT_GATE, $content, $path);
            self::assertStringNotContainsString($label . self::SUPERSEDED_HARDENING_GATE, $content, $path);
            self::assertStringNotContainsString(self::SUPERSEDED_STAGING_GATE, $content, $path);
            self::assertStringNotContainsString('Current executable gate: **R6', $content, $path);
            self::assertStringNotContainsString('Current operational gate | **external certification & release readiness** |', $content, $path);
        }
    }

    public function test_the_hardening_program_follows_sub_project_1_in_every_living_record(): void {
        $records = array(
            'docs/project/START-HERE.md',
            'docs/project/PROJECT-STATUS.md',
            'docs/project/NEW-CHAT-HANDOFF.md',
            'docs/project/OWNER-HANDOFF.md',
            '.ai-architect/implementation-plan.md',
        );
        foreach ($records as $path) {
            $content = self::read_repository_file($path);
            self::assertStringContainsString(self::CURRENT_GATE, $content, $path);
            self::assertStringContainsString(self::SUBPROJECT_1_DONE, $content, $path);
            self::assertStringContainsString(self::SUBPROJECT_0C_REVIEW_DONE, $content, $path);
            self::assertStringNotContainsString(self::SUPERSEDED_0C_REVIEW_PENDING, $content, $path);
            self::assertStringContainsString(basename(self::SUBPROJECT_0C_REVIEW_EVIDENCE), $content, $path);
            self::assertStringContainsString(self::OWNER_DECISION_HARDENING, $content, $path);
            self::assertStringContainsString(self::NEXT_AFTER_GATE, $content, $path);
            self::assertStringNotContainsString('Next after the 0c exit gate:', $content, $path);
            self::assertStringNotContainsString(self::PREMATURE_SUBPROJECT_1_GATE, $content, $path);
            self::assertStringNotContainsString(self::SUPERSEDED_0C_EXIT_GATE, $content, $path);
            self::assertStringNotContainsString(self::SUPERSEDED_HARDENING_GATE, $content, $path);
            self::assertStringNotContainsString(self::SUPERSEDED_NEXT_AFTER_HARDENING, $content, $path);
            self::assertStringNotContainsString(self::SUPERSEDED_STAGING_GATE, $content, $path);
            self::assertStringNotContainsString(self::SUPERSEDED_NEXT_AFTER_STAGING, $content, $path);
            self::assertStringContainsString(self::STAGING_VERIFICATION_DONE, $content, $path);
            self::assertStringContainsString(basename(self::STAGING_VERIFICATION_EVIDENCE), $content, $path);
            self::assertStringContainsString(self::HARDENING_DONE, $content, $path);
            self::assertStringContainsString(basename(self::HARDENING_EVIDENCE), $content, $path);
        }
        self::assertStringContainsString('Current executable gate: ' . self::CURRENT_GATE, self::read_repository_file('docs/project/OWNER-HANDOFF.md'));

        // AGENTS.md takes the same gate sentence and Sub-project 1 status.
        $agents = self::read_repository_file('AGENTS.md');
        self::assertStringContainsString(self::SUBPROJECT_1_DONE, $agents);
        self::assertStringContainsString(self::SUBPROJECT_0C_REVIEW_DONE, $agents);
        self::assertStringNotContainsString(self::SUPERSEDED_0C_REVIEW_PENDING, $agents);
        self::assertStringContainsString(self::HARDENING_DONE, $agents);
        self::assertStringContainsString(self::HARDENING_EVIDENCE, $agents);
        self::assertStringContainsString(self::STAGING_VERIFICATION_DONE, $agents);
        self::assertStringContainsString(self::STAGING_VERIFICATION_EVIDENCE, $agents);
        self::assertStringNotContainsString(self::SUPERSEDED_STAGING_GATE, $agents);
        self::assertStringNotContainsString(self::SUPERSEDED_HARDENING_GATE, $agents);
        self::assertStringContainsString('Admin UI token, contrast, build-contract, accessibility and visual-regression suites', $agents);
        self::assertStringContainsString('.github/workflows/admin-ui-certification.yml', $agents);
    }

    public function test_sub_project_0c_owner_staging_review_is_recorded(): void {
        $evidence = self::read_repository_file(self::SUBPROJECT_0C_REVIEW_EVIDENCE);
        foreach (array(
            '2026-10-22',
            '224 files',
            'f4ce1a3a942295123ec023bb1227197af8f97685a77c0714ada214907f7deec9',
            '2e1f7c0349db7a6ab6709de35dc47099609a8a8c761f4a577b2006555fbe4af4',
            'test_payment_ui_driven',
            'Follow-up 3',
            'PASSED',
            'Follow-up 2',
            'CachePurgeRuntimeTest',
            'LiteSpeed Cache 7.9.1',
            'external certification',
            'CAPTURED',
        ) as $fact) {
            self::assertStringContainsString($fact, $evidence, '0c review evidence missing: ' . $fact);
        }

        // The owner acknowledgements are recorded and no pending-acknowledgement wording is left.
        foreach (array(
            'DESIGN.md',
            'docs/project/evidence/SUBPROJECT-1-DESIGN-SYSTEM-2026-10-21.md',
            'docs/project/evidence/SUBPROJECT-0C-ONBOARDING-BACKEND-2026-10-19.md',
            'docs/project/RELEASE-ENGINEERING.md',
            'docs/superpowers/plans/2026-10-18-subproject-0c-onboarding-backend.md',
        ) as $path) {
            $text = self::read_repository_file($path);
            self::assertStringNotContainsStringIgnoringCase('pending owner acknowledgement', $text, $path);
            self::assertStringNotContainsStringIgnoringCase('Pending owner acknowledgements', $text, $path);
        }
        self::assertStringContainsString(
            'acknowledged by the owner 2026-10-22',
            self::read_repository_file('docs/superpowers/plans/2026-10-18-subproject-0c-onboarding-backend.md')
        );

        // Owner manual test list: the live cutover purge and the store configuration advice.
        $sp1 = self::read_repository_file(self::SUBPROJECT_1_EVIDENCE);
        self::assertStringContainsString('Live cutover', $sp1);
        self::assertStringContainsString('LiteSpeed/Cloudflare purge', $sp1);
        self::assertStringContainsString('decimal separator', $sp1);
        self::assertStringNotContainsString('pending owner action', self::read_repository_file('docs/project/START-HERE.md'));
    }

    public function test_sub_project_1_package_and_evidence_are_recorded(): void {
        $evidence = self::read_repository_file(self::SUBPROJECT_1_EVIDENCE);
        self::assertStringContainsString('**224 files**', $evidence);
        self::assertStringContainsString(self::SUBPROJECT_1_PACKAGE_SHA256, $evidence);
        self::assertStringContainsString('byte-identical', $evidence);
        self::assertStringContainsString(self::SUBPROJECT_1_LAST_MERGE, $evidence);
        foreach (array('#195', '#196', '#197', '#199', '#200', '#202', '#203', '#204', '#205', '#206', '#207', '#208', '#209', '#211') as $pr) {
            self::assertStringContainsString($pr, $evidence, 'the SP1 evidence must list PR ' . $pr);
        }
        self::assertStringContainsString('## SP2 rules carried from SP1', $evidence);
        foreach (array(
            '<hr class="wp-header-end">',
            'AdminAssets::enqueue_for()',
            'beforeunload',
            'idempotency',
            'core/commands',
            'palette chunks',
            'actionKey',
            'StrictMode',
            'AbortSignal.timeout',
        ) as $rule) {
            self::assertStringContainsString($rule, $evidence, 'SP2 rule missing: ' . $rule);
        }
        foreach (array('NVDA', 'VoiceOver', 'Windows High Contrast', 'Safari', 'Firefox', 'Arabic copy') as $manual) {
            self::assertStringContainsString($manual, $evidence, 'owner manual test missing: ' . $manual);
        }
        self::assertStringContainsString('## Owner acknowledgements', $evidence);
        self::assertStringNotContainsString('Pending owner acknowledgements', $evidence);
        self::assertStringContainsString('acknowledged by the owner 2026-10-22', $evidence);
        self::assertStringContainsString('markdown-it 14.3.3', $evidence);
        self::assertStringContainsString('unicode-bidi: plaintext', $evidence);
        // The four whole-SP1 reviews and how each finding was resolved.
        self::assertStringContainsString('## Whole-SP1 independent reviews', $evidence);
        foreach (array('**Security**', '**Code**', '**Accessibility**', '**Release**', 'C1', 'I1', 'M6', 'N3', 'H1', 'L7') as $review) {
            self::assertStringContainsString($review, $evidence, 'review record missing: ' . $review);
        }
        // Tracker: markdown-it is done (#208); #210 is the first hardening item.
        self::assertStringContainsString('#210', $evidence);
        self::assertStringNotContainsString('waits for that date', $evidence);
        // SP2 rules: the nav-href rule is enforced in the component; two rules are new.
        self::assertStringContainsString('savedRevision', $evidence);
        self::assertStringContainsString('explicit `aria-live`', $evidence);
        self::assertStringNotContainsString('AppShell navigation `href` values must be relative', $evidence);
        foreach (array('Aquatic', 'Desert', 'F6', 'wp.a11y.speak', '400%', 'text-spacing', 'swipe') as $manual) {
            self::assertStringContainsString($manual, $evidence, 'owner manual test missing: ' . $manual);
        }
        foreach (array(
            'AGENTS.md',
            'docs/project/START-HERE.md',
            'docs/project/PROJECT-STATUS.md',
            'docs/project/NEW-CHAT-HANDOFF.md',
            'docs/project/RELEASE-ENGINEERING.md',
            '.ai-architect/architecture-contract.yaml',
            self::SUBPROJECT_1_EVIDENCE,
        ) as $record) {
            self::assertStringNotContainsString(self::SUPERSEDED_TASK_8_PACKAGE_SHA256, self::read_repository_file($record), $record . ' still carries the superseded Task 8 package');
        }
        self::assertStringContainsString(self::SUBPROJECT_1_PACKAGE_SHA256, self::read_repository_file('docs/project/NEW-CHAT-HANDOFF.md'));
        self::assertStringContainsString('subproject_1_package_sha256: ' . self::SUBPROJECT_1_PACKAGE_SHA256, self::read_repository_file('.ai-architect/architecture-contract.yaml'));
        // Admin UI Gate is a required status check in the Main Rule ruleset (owner approval 2026-10-21).
        foreach (array('docs/project/START-HERE.md', 'docs/project/PROJECT-STATUS.md', 'docs/project/NEW-CHAT-HANDOFF.md', 'docs/project/OWNER-HANDOFF.md') as $living) {
            self::assertStringContainsString('`Admin UI Gate`', self::read_repository_file($living), $living . ' must list Admin UI Gate as a required check');
        }

        self::assertStringContainsString(
            'Sub-project 1 design system: **224 files**, SHA-256 `' . self::SUBPROJECT_1_PACKAGE_SHA256 . '`',
            self::read_repository_file('docs/project/RELEASE-ENGINEERING.md')
        );
        foreach (array('docs/project/START-HERE.md', 'docs/project/PROJECT-STATUS.md') as $living) {
            $text = self::read_repository_file($living);
            self::assertStringContainsString(self::SUBPROJECT_1_PACKAGE_SHA256, $text, $living);
            self::assertStringContainsString(basename(self::SUBPROJECT_1_EVIDENCE), $text, $living);
        }

        // Post-merge verification on main at the last SP1 runtime merge.
        foreach (array('docs/project/START-HERE.md', 'docs/project/PROJECT-STATUS.md') as $living) {
            self::assertStringContainsString('39575252375', self::read_repository_file($living), $living);
        }

        // Release review additions: merge gate, build contract, dependency hygiene, revert recipe.
        self::assertStringContainsString(
            'Admin UI Gate green (static, Windows drift, both browser cells, visual)',
            self::read_repository_file('AGENTS.md')
        );
        $release = self::read_repository_file('docs/project/RELEASE-ENGINEERING.md');
        foreach (array(
            '## Admin UI build contract (Sub-project 1)',
            'git ls-files --eol',
            '### Dependency hygiene',
            'postcss-selector-parser',
            'js-yaml',
            'smol-toml',
            'katex',
            'react-dom-19',
            '90 days',
            'audit:lock-age',
            '### Reverting a Sub-project 1 change',
            'git revert',
            'update_visual_baselines',
            'npm_config_before',
        ) as $rule) {
            self::assertStringContainsString($rule, $release, 'RELEASE-ENGINEERING.md missing: ' . $rule);
        }
        // The override table names the live overrides only. The sockjs override died with webpack-dev-server 6 (no
        // sockjs in the tree), and the serialize-javascript override met its exit condition in the 2026-12
        // maintenance: copy-webpack-plugin 14 (inside @wordpress/scripts 37) requires ^7.0.3, a fixed release, and
        // the lock keeps 7.1.4. Both are gone from package.json and the table; the removal is recorded.
        self::assertStringNotContainsString('| `serialize-javascript`', $release);
        self::assertStringContainsString('Removed overrides: `serialize-javascript`', $release);
        self::assertStringNotContainsString('| `sockjs`', $release);
        $package_json = self::read_repository_file('package.json');
        self::assertStringNotContainsString('"serialize-javascript"', $package_json);
        self::assertStringNotContainsString('"sockjs"', $package_json);
        $contributing = self::read_repository_file('CONTRIBUTING.md');
        foreach (array('npm_config_script_shell', 'Git Bash', 'NODE_ENV', 'BROWSERSLIST', 'Never hand-merge') as $rule) {
            self::assertStringContainsString($rule, $contributing, 'CONTRIBUTING.md missing: ' . $rule);
        }

        $compatibility = self::read_repository_file('docs/COMPATIBILITY.md');
        self::assertStringContainsString('### Admin UI boundary (Sub-project 1)', $compatibility);
        self::assertStringContainsString('git working tree, not the packaged ZIP', $compatibility);
        foreach (array(':has()', 'Firefox 121', 'Safari 15.4') as $floor) {
            self::assertStringContainsString($floor, $compatibility, 'admin UI browser floor missing: ' . $floor);
        }
        self::assertStringNotContainsString('| GHSA-gfr2-rv44-r23c |', $release, 'markdown-it was adopted in #208');
        self::assertStringNotContainsString('| GHSA-vfj7-8cjw-p6xm |', $release, 'the braces allow-list entry was removed');        foreach (array(
            'Playwright 1.66.1',
            'WP 6.9.12 / WC 10.8.2',
            'WP 7.2 / WC 11.4.1',
            'React 18.3.1',
            'React 19',
            'NVDA',
            'VoiceOver',
            'Windows High Contrast',
            'foundations-arabic',
        ) as $boundary) {
            self::assertStringContainsString($boundary, $compatibility, 'admin UI boundary missing: ' . $boundary);
        }
    }

    public function test_the_current_wordpress_point_releases_are_certified_everywhere(): void {
        list($wp69, $wp70, $wp71, $wp72) = self::CERTIFIED_WP_POINT_RELEASES;
        $wp_certified = implode(',', self::CERTIFIED_WP_POINT_RELEASES);
        list($wc108, $wc112, $wc113, $wc114) = self::CERTIFIED_WC_RELEASES;
        $wc_certified = implode(',', self::CERTIFIED_WC_RELEASES);
        $pins = array(
            '.github/workflows/compatibility-certification.yml' => array(
                "wordpress: '$wp69'", "wordpress: '$wp70'", "wordpress: '$wp71'", "wordpress: '$wp72'",
                "woocommerce: '$wc108'", "woocommerce: '$wc112'", "woocommerce: '$wc113'", "woocommerce: '$wc114'",
            ),
            '.github/workflows/ecosystem-certification.yml' => array('"' . $wp72 . '"', '"' . $wc114 . '"'),
            '.github/workflows/release-artifact.yml' => array("wordpress: '$wp69'", "wordpress: '$wp72'", "woocommerce: '$wc114'", "woocommerce: '$wc108'", "install-wp-test-environment.sh $wp72 $wc114", "Packaged WP $wp72 / WC $wc114"),
            '.github/workflows/admin-ui-certification.yml' => array("wordpress: '$wp69'", "wordpress: '$wp72'", "woocommerce: '$wc108'", "woocommerce: '$wc114'", "SUP_UI_WP_VERSION: '$wp72'", "SUP_UI_WC_VERSION: '$wc114'", "WordPress $wp72 / WooCommerce $wc114"),
            '.github/workflows/takeover-migration-matrix.yml' => array("WP_VERSION: '$wp72'", "WC_VERSION: '$wc114'"),
            '.github/workflows/r6-final-evidence.yml' => array("install-wp-test-environment.sh $wp72 $wc114"),
            '.github/workflows/r6-large-store-benchmark.yml' => array("install-wp-test-environment.sh $wp72 $wc114"),
            '.github/workflows/release-upstream-currentness.yml' => array("--wp-certified $wp_certified", "--wc-certified $wc_certified"),
            'scripts/check-release-upstream-currentness.sh' => array("CERTIFIED_WP=\"$wp_certified\"", "CERTIFIED_WC=\"$wc_certified\""),
            'scripts/check-release-upstream-currentness.py' => array("--wp-certified $wp_certified", "--wc-certified $wc_certified"),
            'docs/COMPATIBILITY.md' => array(
                "WP $wp69 / WC $wc108", "WP $wp72 / WC $wc114", "recorded at WP $wp72",
                "| $wp72 | $wc114 | 8.5 |", "| $wp72 | $wc114 | 8.4 |", "| $wp72 | $wc114 | 8.3 |", "| $wp72 | $wc114 | 8.2 |",
                "| $wp70 | $wc113 | 8.3 |", "| $wp70 | $wc112 | 8.3 |", "| $wp70 | $wc108 | 8.3 |",
                "| $wp71 | $wc114 | 8.3 |", "| $wp69 | $wc108 | 8.3 |", "| $wp69 | $wc108 | 7.4 |",
                'the WordPress floor (6.9) plus the three newest WordPress minor lines, each at its latest patch',
                'WooCommerce `WC tested up to`: **' . self::WC_TESTED_UP_TO . '**',
                'the WooCommerce floor (10.8) plus the three newest WooCommerce minor lines, each at its latest patch',
                'WooCommerce 11.0 and 11.1 are not verified rows',
                'WooCommerce 11.4 requires WordPress 7.1+',
                // No cell runs the newest WordPress lines with the WooCommerce floor.
                'WordPress 7.1 and 7.2 with WooCommerce 10.8 are not verified rows either: WooCommerce 10.8.2 itself is tested only up to WordPress 7.0 upstream.',
            ),
            'README.md' => array(
                'WooCommerce 10.8 through ' . self::WC_TESTED_UP_TO, 'WooCommerce-10.8%E2%80%93' . self::WC_TESTED_UP_TO, '10.8.x, 11.2.x, 11.3.x and 11.4.x cells',
                'WordPress 6.9 through ' . self::WP_TESTED_UP_TO, 'WordPress-6.9%E2%80%93' . self::WP_TESTED_UP_TO, '6.9.x, 7.0.x, 7.1.x and 7.2 cells',
            ),
            'CONTRIBUTING.md' => array("WP $wp72 / WC $wc114"),
            'UX-CONTRACT.md' => array("WP $wp69 and $wp72"),
            'assets/admin/src/tokens/admin-schemes.tokens.json' => array("at WordPress $wp72", '"' . $wp69 . '": {'),
            'supcheckout.php' => array(' * WC tested up to: ' . self::WC_TESTED_UP_TO . "\n", ' * WC requires at least: 10.8' . "\n"),
            'readme.txt' => array("\nTested up to: " . self::WP_TESTED_UP_TO . "\n"),
            'tests/integration/ReleaseMetadataTest.php' => array("'" . self::WC_TESTED_UP_TO . "' === $" . "headers['tested_wc']"),
        );
        // RELEASE-ENGINEERING keeps historical records, so only the standing rules are pinned there.
        foreach (array(
            'the WooCommerce floor (10.8) plus the three newest WooCommerce minor lines, each at its latest patch',
            'the WordPress floor (6.9) plus the three newest WordPress minor lines, each at its latest patch',
        ) as $rule) {
            self::assertStringContainsString($rule, self::read_repository_file('docs/project/RELEASE-ENGINEERING.md'));
        }
        // WordPress 7.2 is the latest pin everywhere; 7.1.5 stays a Compatibility matrix row only.
        foreach (array(
            '.github/workflows/ecosystem-certification.yml',
            '.github/workflows/release-artifact.yml',
            '.github/workflows/admin-ui-certification.yml',
            '.github/workflows/takeover-migration-matrix.yml',
            '.github/workflows/r6-final-evidence.yml',
            '.github/workflows/r6-large-store-benchmark.yml',
            'CONTRIBUTING.md',
            'UX-CONTRACT.md',
            'assets/admin/src/tokens/admin-schemes.tokens.json',
        ) as $path) {
            self::assertStringNotContainsString($wp71, self::read_repository_file($path), $path . ' must run the latest WordPress ' . $wp72 . ', not ' . $wp71);
        }
        // Every superseded WooCommerce patch is gone from every pinned workflow, tool and living matrix.
        foreach (array(
            '.github/workflows/compatibility-certification.yml',
            '.github/workflows/ecosystem-certification.yml',
            '.github/workflows/release-artifact.yml',
            '.github/workflows/admin-ui-certification.yml',
            '.github/workflows/takeover-migration-matrix.yml',
            '.github/workflows/r6-final-evidence.yml',
            '.github/workflows/r6-large-store-benchmark.yml',
            '.github/workflows/release-upstream-currentness.yml',
            'scripts/check-release-upstream-currentness.sh',
            'scripts/check-release-upstream-currentness.py',
            'CONTRIBUTING.md',
            'UX-CONTRACT.md',
        ) as $path) {
            $content = self::read_repository_file($path);
            foreach (self::SUPERSEDED_WC_RELEASES as $stale) {
                self::assertStringNotContainsString($stale, $content, $path . ' still pins the superseded WooCommerce ' . $stale);
            }
        }
        $compatibility_matrix = self::read_repository_file('.github/workflows/compatibility-certification.yml');
        self::assertSame(5, substr_count($compatibility_matrix, "woocommerce: '$wc114'"), 'the four PHP rows and the WordPress 7.1 row run WooCommerce ' . $wc114);
        self::assertSame(1, substr_count($compatibility_matrix, "woocommerce: '$wc113'"), 'only the previous row runs WooCommerce ' . $wc113);
        self::assertSame(1, substr_count($compatibility_matrix, "woocommerce: '$wc112'"), 'only the floor-new-wc row runs WooCommerce ' . $wc112);
        self::assertSame(3, substr_count($compatibility_matrix, "woocommerce: '$wc108'"), 'three floor rows run WooCommerce ' . $wc108);
        self::assertSame(4, substr_count($compatibility_matrix, "wordpress: '$wp72'"), 'the four PHP rows run WordPress ' . $wp72);
        self::assertSame(1, substr_count($compatibility_matrix, "wordpress: '$wp71'"), 'one row runs WordPress ' . $wp71);
        self::assertSame(3, substr_count($compatibility_matrix, "wordpress: '$wp70'"), 'three rows run WordPress ' . $wp70);
        self::assertSame(2, substr_count($compatibility_matrix, "wordpress: '$wp69'"), 'two floor rows run WordPress ' . $wp69);
        foreach (array("woocommerce: '11.0.", "woocommerce: '11.1.") as $between) {
            self::assertStringNotContainsString($between, $compatibility_matrix, 'WooCommerce 11.0 and 11.1 sit between verified lines and are not matrix rows');
        }
        foreach ($pins as $path => $needles) {
            $content = self::read_repository_file($path);
            foreach ($needles as $needle) {
                self::assertStringContainsString($needle, $content, $path . ' must certify ' . $needle);
            }
            foreach (self::SUPERSEDED_WP_POINT_RELEASES as $stale) {
                self::assertStringNotContainsString($stale, $content, $path . ' still names superseded WordPress ' . $stale);
            }
        }

        // Two cells keep their check names (they may be required checks) while running other rows; the workflow says what they run.
        $compatibility_workflow = self::read_repository_file('.github/workflows/compatibility-certification.yml');
        self::assertStringContainsString("since\n          # WordPress 7.2 it runs WordPress 7.0, two lines back, with WooCommerce 11.3.\n          - cell: previous", $compatibility_workflow);
        self::assertStringContainsString("WooCommerce line (11.4), not an old WooCommerce.\n          - cell: cross-new-wp-old-wc", $compatibility_workflow);

        // The fail-closed currentness gate keeps every outcome; only the pins moved.
        $tool = self::read_repository_file('scripts/check-release-upstream-currentness.py');
        foreach (array('STALE_UPSTREAM_CERTIFICATION', 'UNKNOWN_UPSTREAM', 'PRERELEASE', 'NEW_UPSTREAM_LINE') as $outcome) {
            self::assertStringContainsString($outcome, $tool);
        }
        // Maintenance 2026-12 tightening: a newer stable upstream line also fails closed.
        self::assertStringContainsString(
            'when upstream ships a stable WordPress or WooCommerce minor line newer than the highest certified line (`NEW_UPSTREAM_LINE wp 7.3` / `NEW_UPSTREAM_LINE wc 11.5`)',
            self::read_repository_file('docs/project/RELEASE-ENGINEERING.md')
        );
        // A stable upstream version the tool cannot parse also fails closed (UNKNOWN, exit 3).
        // WordPress.org readiness R2: a four-part build of a certified line is parsed and is stale.
        self::assertStringContainsString('unparsable_stable', $tool);
        $release_engineering = self::read_repository_file('docs/project/RELEASE-ENGINEERING.md');
        self::assertStringContainsString(
            'a four-part build of a certified line (such as WooCommerce `11.4.1.1`, or a WordPress `7.2.0.1` security build) is newer than its three-part pin and is `STALE_UPSTREAM_CERTIFICATION`',
            $release_engineering
        );
        self::assertStringContainsString(
            'a stable upstream version the tool still cannot parse (such as a five-part version) ends `UNKNOWN_UPSTREAM` (exit 3)',
            $release_engineering
        );
    }

    public function test_tested_up_to_is_declared_in_the_readme_only(): void {
        // WordPress.org Plugin Check (plugin_header_tested_up_to_not_allowed) rejects a
        // `Tested up to` line in the main plugin file: the readme is its only home.
        $plugin = self::read_repository_file('supcheckout.php');
        self::assertSame(0, preg_match('/^[ \t\/*#@]*Tested up to:/mi', $plugin), 'supcheckout.php must not declare Tested up to');
        $readme = self::read_repository_file('readme.txt');
        self::assertSame(1, preg_match_all('/^Tested up to: ' . preg_quote(self::WP_TESTED_UP_TO, '/') . '$/m', $readme), 'readme.txt declares Tested up to exactly once');
        self::assertStringContainsString(
            'WordPress `Tested up to` (declared in `readme.txt` only, as Plugin Check requires): **' . self::WP_TESTED_UP_TO . '**',
            self::read_repository_file('docs/COMPATIBILITY.md')
        );
        $integration = self::read_repository_file('tests/integration/ReleaseMetadataTest.php');
        self::assertStringContainsString("'' === $" . "headers['tested_wp']", $integration, 'the real-runtime metadata test asserts the header has no Tested up to');
        self::assertStringContainsString("'" . self::WP_TESTED_UP_TO . "' === $" . "readme['tested_wp']", $integration, 'the real-runtime metadata test reads Tested up to from readme.txt');
    }

    public function test_the_onboarding_api_boundary_and_its_package_are_recorded(): void {
        $compatibility = self::read_repository_file('docs/COMPATIBILITY.md');
        self::assertStringContainsString('### Onboarding API boundary (Sub-project 0c)', $compatibility);
        self::assertStringContainsString('`supcheckout/v1`', $compatibility);
        self::assertStringContainsString('runner.stalled', $compatibility);
        self::assertStringContainsString('supcheckout_nonce_invalid', $compatibility);

        foreach (array('docs/project/START-HERE.md', 'docs/project/PROJECT-STATUS.md') as $living) {
            $text = self::read_repository_file($living);
            self::assertStringContainsString('onboarding backend (services + REST)', $text, $living);
            self::assertStringContainsString('wizard UI moves to Sub-project 2', $text, $living);
        }

        // The 0c package is history once Sub-project 1 changed the distributable bytes.
        $release = self::read_repository_file('docs/project/RELEASE-ENGINEERING.md');
        self::assertStringContainsString('Historical Sub-project 0c package (superseded by Sub-project 1): **134 files**', $release);
        self::assertStringNotContainsString('**Revamp development package (NOT owner accepted):** Sub-project 0c onboarding backend', $release);
        foreach (array('docs/project/START-HERE.md', 'docs/project/PROJECT-STATUS.md') as $living) {
            $text = self::read_repository_file($living);
            self::assertStringNotContainsString('package 134 files (`RELEASE-ENGINEERING.md`)', $text, $living);
            self::assertStringNotContainsString('; package 134 files;', $text, $living);
            self::assertStringNotContainsString('Deterministic package: 134 files', $text, $living);
        }
    }

    public function test_the_0c_certification_is_not_claimed_for_the_pr_head(): void {
        // Run 39177850394 certified 535b1b4, before the activate_plugins fix and the final
        // review wave: it is historical, and the exact-head CI gates are pending on the PR head.
        $evidence = self::read_repository_file('docs/project/evidence/SUBPROJECT-0C-ONBOARDING-BACKEND-2026-10-19.md');
        self::assertStringContainsString('**pending on the PR head**', $evidence);
        self::assertStringContainsString('historical', $evidence);
        self::assertStringContainsString('**134 files**', $evidence);
        // PR #194 then merged (5dce3f1) after its exact-head CI went green at b48badf; the living
        // status records that, while the evidence file above stays a historical record.
        $status = self::read_repository_file('docs/project/PROJECT-STATUS.md');
        self::assertStringContainsString('5dce3f1d1397d455baa4b4bfe64ef3f89184de6e', $status);
        self::assertStringContainsString('b48badf1f1c81284546ac4c3be62ca211201676f', $status);
        self::assertStringContainsString('39205662675', $status);
        self::assertStringNotContainsString('are pending on the PR head', $status);
        self::assertStringNotContainsString('package 133 files', $status);
        self::assertStringNotContainsString('package 133 files', self::read_repository_file('docs/project/START-HERE.md'));
    }

    public function test_the_owner_staging_verification_of_the_hardened_package_is_recorded(): void {
        $evidence = self::read_repository_file(self::STAGING_VERIFICATION_EVIDENCE);
        foreach (array(
            '2026-10-24',
            'f3e207d',
            '#223',
            '233 files',
            self::STAGING_VERIFIED_PACKAGE_SHA256,
            'f236d64d7655254cb4b77c48a9d240020aa9f5184c51d6ba3432689722cb172d',
            'currency_decimals',
            'AED',
            'SAR',
            'QAR',
            'woocommerce_price_decimal_sep',
            'CAPTURED',
            'write-only',
            'automatic renewals are paused',
            'switch is final',
            'early-loading',
            'FunnelKit',
            'native Arabic review',
            'NOT AUTHORIZED',
            'not owner accepted',
        ) as $fact) {
            self::assertStringContainsString($fact, $evidence, 'staging verification evidence missing: ' . $fact);
        }
        // Order numbers, payment IDs, e-mail addresses and URLs never belong in the record.
        self::assertSame(0, preg_match('/[\w.+-]+@[\w-]+\.[\w.-]+/', $evidence), 'no e-mail address in the evidence');
        self::assertSame(0, preg_match('#https?://#', $evidence), 'no URL in the evidence');

        $contract = self::read_repository_file('.ai-architect/architecture-contract.yaml');
        self::assertStringContainsString('    owner_staging_verification_hardened: done_owner_verified', $contract);
        self::assertStringContainsString('    owner_staging_verification_hardened_evidence: ' . self::STAGING_VERIFICATION_EVIDENCE, $contract);
        self::assertStringContainsString('    current_gate_status: next_owner_input', $contract);
        self::assertStringContainsString('    superseded_gate_2026_10_24: ' . self::SUPERSEDED_STAGING_GATE_ID, $contract);
        self::assertStringContainsString('    hardening_package_owner_accepted: false', $contract);
        self::assertStringContainsString('publication_authorized: false', $contract);
    }

    public function test_the_hardening_program_close_is_recorded(): void {
        $evidence = self::read_repository_file(self::HARDENING_EVIDENCE);
        foreach (array(
            // Owner decision and the audit.
            self::OWNER_DECISION_HARDENING,
            'full audit then fix loop',
            '2 Critical, 3 High, 18 Medium, 27 Low',
            // Batches and their merges.
            '#215', '376c482', '#221', 'e3884ca', '#222', '3575721', '1302568', '97/97', 'hardening/batch-3', 'R1-1', 'R1-2',
            // Batch 4: the last fixable residuals.
            'hardening/batch-4', 'A1-03', 'N-2', 'N-3', 'M-5', 'O4',
            // Batches 5 and 6 (one PR): the safe "left on purpose" items and PHPStan with the real stubs.
            'hardening/batch-5', 'A4-05 rest', 'Fixed in batch 6', 'closed by design',
            // Findings raised during the fix loop.
            'OL-1', 'R-1', 'H12-META', 'AS-1',
            // Owner decisions.
            'Block auto-charges', 'RELEASE-SCOPE-DECISION.md', 'GitHub Free',
            // Parked.
            'A2-02', 'question 12',
            // Recorded, not fixed.
            'A1-08', 'A3-04', 'A1-11', 'A3-05', 'A3-09', 'A4-08', 'A4-09', 'A5-03', 'A6-06', 'A6-08', 'A3-07', 'divergence hold',
            // Owner manual and staging items.
            '2 decimals', 'admin_texts_woocommerce_gateways', 'email blocking', 'native Arabic review', 'LiteSpeed/Cloudflare purge', '14 UPayments support questions',
            // Package record.
            '**' . self::HARDENING_PACKAGE_FILES . ' files**', self::HARDENING_PACKAGE_SHA256, 'byte-identical',
        ) as $fact) {
            self::assertStringContainsString($fact, $evidence, 'hardening evidence missing: ' . $fact);
        }
        self::assertStringContainsString('NOT AUTHORIZED', $evidence);

        // The package record sits next to the historical ones; the SP1 record stays.
        $release = self::read_repository_file('docs/project/RELEASE-ENGINEERING.md');
        self::assertStringContainsString(
            'Historical hardening batches 5 and 6 package (#228, superseded by the 2026-12 maintenance): **' . self::HARDENING_PACKAGE_FILES . ' files**, SHA-256 `' . self::HARDENING_PACKAGE_SHA256 . '`',
            $release
        );
        self::assertStringNotContainsString('Hardening program (batches 5 and 6): **', $release);
        self::assertStringContainsString(
            'Historical hardening batch 4 package (#226, superseded by batches 5 and 6): **233 files**, SHA-256 `' . self::BATCH_4_PACKAGE_SHA256 . '`',
            $release
        );
        self::assertStringNotContainsString('Hardening program (batch 4): **', $release);
        // The point-release certification changed only admin-schemes.tokens.json provenance metadata.
        foreach (array($release, $evidence) as $record) {
            self::assertStringContainsString(self::PRE_WP_POINT_RELEASE_PACKAGE_SHA256, $record);
            self::assertStringContainsString('`1f95267` (WordPress 6.9.11 / 7.0.8 / 7.1.4 certification)', $record);
        }
        self::assertStringContainsString(
            'Historical hardening batch 3 package (#223, superseded by batch 4): **233 files**, SHA-256 `' . self::STAGING_VERIFIED_PACKAGE_SHA256 . '`',
            $release
        );
        self::assertStringNotContainsString('Hardening program (batch 3): **', $release);
        self::assertStringContainsString('Historical Sub-project 1 package (superseded by the hardening program)', $release);
        foreach (array('docs/project/START-HERE.md', 'docs/project/PROJECT-STATUS.md', 'docs/project/NEW-CHAT-HANDOFF.md', 'docs/project/OWNER-HANDOFF.md') as $living) {
            $content = self::read_repository_file($living);
            self::assertStringContainsString(self::HARDENING_PACKAGE_SHA256, $content, $living);
            // Batch 4 and its H12 historical-meta repair are recorded; batch 3 is merged, not a pending branch.
            self::assertStringContainsString('hardening/batch-4', $content, $living);
            self::assertStringContainsString('H12-META', $content, $living);
            // Batch 4 is merged (#226); batches 5 and 6 are recorded on their branch; A6-06 is no longer backlog.
            self::assertStringContainsString('#226', $content, $living);
            self::assertStringContainsString('hardening/batch-5', $content, $living);
            self::assertStringContainsString('A6-06', $content, $living);
            self::assertStringNotContainsString('(`hardening/batch-4`, PR open)', $content, $living);
            self::assertStringNotContainsString('batch 4 on `hardening/batch-4` (PR open)', $content, $living);
            self::assertStringNotContainsString('stays recorded as tooling backlog', $content, $living);
            self::assertStringNotContainsString('batch 3 on `hardening/batch-3`', $content, $living);
            self::assertStringNotContainsString('batch 3 (`hardening/batch-3`)', $content, $living);
        }

        $contract = self::read_repository_file('.ai-architect/architecture-contract.yaml');
        self::assertStringContainsString('    hardening_status: done_verified', $contract);
        self::assertStringContainsString('    hardening_evidence: ' . self::HARDENING_EVIDENCE, $contract);
        self::assertStringContainsString('    hardening_package_files: ' . self::HARDENING_PACKAGE_FILES, $contract);
        self::assertStringContainsString('    hardening_package_sha256: ' . self::HARDENING_PACKAGE_SHA256, $contract);
        self::assertStringContainsString('    hardening_batch_3_merged_main: f3e207d3686a16fe4ef3b41d5736a33ad7a1c8d8', $contract);
        self::assertStringContainsString('    hardening_batch_4_branch: hardening/batch-4', $contract);
        self::assertStringContainsString('    hardening_batch_4_merged_main: eed5bbde1c983b89dfd47b348ac8f3e89b6f08d6', $contract);
        self::assertStringContainsString('    hardening_batch_4_package_sha256: ' . self::BATCH_4_PACKAGE_SHA256, $contract);
        self::assertStringContainsString('    hardening_batch_5_6_branch: hardening/batch-5', $contract);
        self::assertStringContainsString('    hardening_tooling_backlog: none', $contract);
        self::assertStringContainsString('    hardening_parked: none', $contract);
        self::assertStringNotContainsString('a2_02_https_only_live_redirect_waits_on_provider_question_12', $contract);
    }

    public function test_the_2026_12_maintenance_package_and_reconciled_living_records(): void {
        $living = array('docs/project/START-HERE.md', 'docs/project/PROJECT-STATUS.md', 'docs/project/NEW-CHAT-HANDOFF.md', 'docs/project/OWNER-HANDOFF.md');
        foreach ($living as $path) {
            $content = self::read_repository_file($path);
            // The current package is the maintenance build; batches 5 and 6 merged through #228.
            self::assertStringContainsString(self::CURRENT_PACKAGE_SHA256, $content, $path);
            self::assertStringContainsString(self::CRASH_FIX_PACKAGE_SHA256, $content, $path);
            self::assertStringContainsString('UPayments request signing', $content, $path);
            self::assertStringContainsString('Secret Key (HMAC)', $content, $path);
            self::assertStringContainsString('#238', $content, $path);
            self::assertStringContainsString(self::MAINTENANCE_2026_12_MERGED_MAIN, $content, $path);
            self::assertStringNotContainsString(self::SUPERSEDED_MAINTENANCE_2026_12_PACKAGE_SHA256, $content, $path . ' still presents the superseded 2026-12 maintenance package');
            self::assertStringNotContainsString(self::SUPERSEDED_HMAC_FIRST_PACKAGE_SHA256, $content, $path . ' still presents the superseded first request signing package');
            self::assertStringContainsString('#228', $content, $path);
            self::assertStringContainsString(substr(self::BATCH_5_6_MERGED_MAIN, 0, 7), $content, $path);
            self::assertStringContainsString('WordPress 6.9.12, 7.0.9, 7.1.5 and 7.2', $content, $path);
            self::assertStringNotContainsString('WordPress 6.9.12, 7.0.9 and 7.1.5', $content, $path);
            self::assertStringContainsString('WooCommerce 11.4', $content, $path);
            self::assertStringContainsString('readme.txt', $content, $path);
            self::assertStringNotContainsString(self::SUPERSEDED_MAINTENANCE_PACKAGE_SHA256, $content, $path . ' still presents the superseded maintenance package');
            self::assertStringNotContainsString(self::SUPERSEDED_WC_11_4_PACKAGE_SHA256, $content, $path . ' still presents the superseded WooCommerce 11.4 package');
            self::assertStringNotContainsString(self::SUPERSEDED_WP_7_2_PACKAGE_SHA256, $content, $path . ' still presents the superseded first WordPress 7.2 package');
            self::assertStringNotContainsString('WooCommerce 11.3 certified', $content, $path);
            self::assertStringNotContainsString('`WC tested up to: 11.3`', $content, $path);
            self::assertStringNotContainsString('Playwright 1.64.1', $content, $path);
            self::assertStringNotContainsString('`@wordpress/scripts` 37.0.0', $content, $path);
            self::assertStringNotContainsString('nine development-only', strtolower($content), $path);
            self::assertStringNotContainsString('nine dev-only', strtolower($content), $path);
            self::assertStringNotContainsString('one PR, open', $content, $path);
            // The owner confirmed on 2026-10-27 that staging email is blocked on purpose, so the action is gone.
            self::assertStringNotContainsString('confirm whether staging email', strtolower($content), $path);
            self::assertStringContainsString('Current executable gate: **Revamp information architecture and branding from the owner (Sub-project 2+) — NEXT (owner input)**', $content, $path);
        }
        self::assertStringContainsString('we blocked everything so no one gets emails by mistake', self::read_repository_file('docs/project/PROJECT-STATUS.md'));

        // The remaining owner-side items appear in every owner list.
        foreach (array('docs/project/START-HERE.md', 'docs/project/PROJECT-STATUS.md', 'docs/project/OWNER-HANDOFF.md') as $path) {
            $content = self::read_repository_file($path);
            foreach (array(
                'native Arabic review',
                'UPayments support questions',
                'UPayments support questions (reduced and reworded 2026-10-28)',
                'LiteSpeed/Cloudflare purge',
                'save-card, selected-card and subscription checkout',
            ) as $item) {
                self::assertStringContainsString($item, $content, $path . ' owner list missing: ' . $item);
            }
            self::assertStringNotContainsString('14 UPayments support questions', $content, $path);
        }

        // The release owner action queue names the current main package; #138's package stays history.
        $start = self::read_repository_file('docs/project/START-HERE.md');
        self::assertStringContainsString('### Release owner action queue (reconciled 2026-12-21)', $start);
        self::assertStringNotContainsString('### Release owner action queue (reconciled 2026-10-13)', $start);
        self::assertStringContainsString('961aa4727d030d317ec892e8d3ee47e10b209bbabfc53a8fbba8ee6ece8f3133', $start);
        self::assertStringNotContainsString('with PR #138 the candidate package is', $start);

        // Package record.
        $release = self::read_repository_file('docs/project/RELEASE-ENGINEERING.md');
        self::assertStringContainsString(
            '**Revamp development package (NOT owner accepted):** The follow-up for final answers: **' . self::CURRENT_PACKAGE_FILES . ' files**, SHA-256 `' . self::CURRENT_PACKAGE_SHA256 . '`',
            $release
        );
        self::assertStringContainsString(
            'Historical crash-fix package (#265, the final package for the owner\'s staging test and live switch; merged to `main` as `' . self::CRASH_FIX_MERGED_MAIN_SHORT . '`): **' . self::CRASH_FIX_PACKAGE_FILES . ' files**, SHA-256 `' . self::CRASH_FIX_PACKAGE_SHA256 . '`',
            $release
        );
        self::assertStringContainsString('**Last change of the crash-fix package that changed distributable bytes:** ' . self::CRASH_FIX_PACKAGE_LAST_BYTE_CHANGE, $release);
        self::assertStringContainsString(
            'Historical dependency-batch package (#264, superseded by the crash-fix package; merged to `main` as `' . self::DEPENDENCY_BATCH_MERGED_MAIN_SHORT . '`): **' . self::DEPENDENCY_BATCH_PACKAGE_FILES . ' files**, SHA-256 `' . self::DEPENDENCY_BATCH_PACKAGE_SHA256 . '`',
            $release
        );
        self::assertStringContainsString('**Last change of the dependency-batch package that changed distributable bytes:** ' . self::DEPENDENCY_BATCH_PACKAGE_LAST_BYTE_CHANGE, $release);
        self::assertStringContainsString(
            'Historical renewal-settlement package (#263, superseded by the dependency-batch package; merged to `main` as `' . self::SETTLEMENT_MERGED_MAIN_SHORT . '`): **' . self::SETTLEMENT_PACKAGE_FILES . ' files**, SHA-256 `' . self::SETTLEMENT_PACKAGE_SHA256 . '`',
            $release
        );
        self::assertStringContainsString('**Last change of the renewal-settlement package that changed distributable bytes:** ' . self::SETTLEMENT_PACKAGE_LAST_BYTE_CHANGE, $release);
        self::assertStringContainsString(
            'Historical notification-signature package (#262, superseded by the renewal-settlement package; merged to `main` as `' . self::SIGNATURE_MERGED_MAIN_SHORT . '`): **' . self::SIGNATURE_PACKAGE_FILES . ' files**, SHA-256 `' . self::SIGNATURE_PACKAGE_SHA256 . '`',
            $release
        );
        self::assertStringContainsString('**Last change of the notification-signature package that changed distributable bytes:** ' . self::SIGNATURE_PACKAGE_LAST_BYTE_CHANGE, $release);
        self::assertStringContainsString(
            'Historical kept-notification package (#261, superseded by the notification-signature package; merged to `main` as `' . self::KEPT_NOTIFICATION_MERGED_MAIN_SHORT . '`): **' . self::KEPT_NOTIFICATION_PACKAGE_FILES . ' files**, SHA-256 `' . self::KEPT_NOTIFICATION_PACKAGE_SHA256 . '`',
            $release
        );
        self::assertStringContainsString('**Last change of the kept-notification package that changed distributable bytes:** ' . self::KEPT_NOTIFICATION_PACKAGE_LAST_BYTE_CHANGE, $release);
        self::assertStringContainsString(
            'Historical renewal-verification groundwork package (#255, superseded by the kept-notification package; merged to `main` as `' . self::GROUNDWORK_MERGED_MAIN_SHORT . '`): **' . self::GROUNDWORK_PACKAGE_FILES . ' files**, SHA-256 `' . self::GROUNDWORK_PACKAGE_SHA256 . '`',
            $release
        );
        self::assertStringContainsString('**Last change of the renewal-verification groundwork package that changed distributable bytes:** ' . self::GROUNDWORK_PACKAGE_LAST_BYTE_CHANGE, $release);
        self::assertStringContainsString(
            'Historical rollback-safety package (#256, superseded by the renewal-verification groundwork package; merged to `main` as `' . self::ROLLBACK_MERGED_MAIN_SHORT . '`): **' . self::ROLLBACK_PACKAGE_FILES . ' files**, SHA-256 `' . self::ROLLBACK_PACKAGE_SHA256 . '`',
            $release
        );
        self::assertStringContainsString('**Last change of the rollback-safety package that changed distributable bytes:** ' . self::ROLLBACK_PACKAGE_LAST_BYTE_CHANGE, $release);
        self::assertStringContainsString(
            'Historical renewal-card and Arabic package (#254, superseded by the rollback-safety package; merged to `main` as `' . self::RENEWAL_CARD_MERGED_MAIN_SHORT . '`): **' . self::RENEWAL_CARD_PACKAGE_FILES . ' files**, SHA-256 `' . self::RENEWAL_CARD_PACKAGE_SHA256 . '`',
            $release
        );
        self::assertStringContainsString('**Last change of the renewal-card and Arabic package that changed distributable bytes:** ' . self::RENEWAL_CARD_PACKAGE_LAST_BYTE_CHANGE, $release);
        self::assertStringContainsString(
            'Historical lost-notification lookup package (#253, superseded by the renewal-card and Arabic package; merged to `main` as `' . self::LOOKUP_MERGED_MAIN_SHORT . '`): **' . self::LOOKUP_PACKAGE_FILES . ' files**, SHA-256 `' . self::LOOKUP_PACKAGE_SHA256 . '`',
            $release
        );
        self::assertStringContainsString('**Last change of the lost-notification lookup package that changed distributable bytes:** ' . self::LOOKUP_PACKAGE_LAST_BYTE_CHANGE, $release);
        self::assertStringContainsString(
            'Historical pending-payment results package (#252, superseded by the lost-notification lookup package; merged to `main` as `' . self::NONTERMINAL_MERGED_MAIN_SHORT . '`): **' . self::NONTERMINAL_PACKAGE_FILES . ' files**, SHA-256 `' . self::NONTERMINAL_PACKAGE_SHA256 . '`',
            $release
        );
        self::assertStringContainsString('**Last change of the pending-payment results package that changed distributable bytes:** ' . self::NONTERMINAL_PACKAGE_LAST_BYTE_CHANGE, $release);
        self::assertStringContainsString(
            'Historical long payment link package (#251, superseded by the pending-payment results package; merged to `main` as `' . self::PAYMENT_LINK_MERGED_MAIN_SHORT . '`): **' . self::PAYMENT_LINK_PACKAGE_FILES . ' files**, SHA-256 `' . self::PAYMENT_LINK_PACKAGE_SHA256 . '`',
            $release
        );
        self::assertStringContainsString('**Last change of the long payment link package that changed distributable bytes:** ' . self::PAYMENT_LINK_PACKAGE_LAST_BYTE_CHANGE, $release);
        self::assertStringContainsString(
            'Historical WordPress.org readiness package (#250, superseded by the long payment link package; merged to `main` as `' . substr(self::READINESS_MERGED_MAIN, 0, 7) . '`): **' . self::READINESS_PACKAGE_FILES . ' files**, SHA-256 `' . self::READINESS_PACKAGE_SHA256 . '`',
            $release
        );
        self::assertStringContainsString('**Last change of the readiness package that changed distributable bytes:** ' . self::READINESS_PACKAGE_LAST_BYTE_CHANGE, $release);
        self::assertStringContainsString(
            'Historical UPayments request signing (HMAC) package (#248, superseded by the WordPress.org readiness package; merged to `main` as `' . self::HMAC_MERGED_MAIN . '`): **' . self::HMAC_PACKAGE_FILES . ' files**, SHA-256 `' . self::HMAC_PACKAGE_SHA256 . '`',
            $release
        );
        self::assertStringContainsString('**Last change that changes distributable bytes:** ' . self::CURRENT_PACKAGE_LAST_BYTE_CHANGE, $release);
        self::assertStringContainsString('**Last change of the HMAC package that changed distributable bytes:** ' . self::HMAC_PACKAGE_LAST_BYTE_CHANGE, $release);
        self::assertStringContainsString('at the `feat/hmac-request-signing` head (on top of `main` `' . self::MAINTENANCE_2026_12_MERGED_MAIN . '`, the #238 merge)', $release);
        self::assertStringContainsString('- **Files added since the 2026-12 maintenance (3):** `src/Provider/RequestSigner.php`, `src/Provider/SigningSecret.php`, `src/Provider/SigningDiagnostics.php`.', $release);
        // The 2026-12 maintenance package is history in the record, never the current line.
        self::assertStringContainsString(
            'Historical 2026-12 maintenance package (#238, superseded by the UPayments request signing): **' . self::MAINTENANCE_PACKAGE_FILES . ' files**, SHA-256 `' . self::SUPERSEDED_MAINTENANCE_2026_12_PACKAGE_SHA256 . '`',
            $release
        );
        self::assertStringContainsString('merged to `main` as `' . self::MAINTENANCE_2026_12_MERGED_MAIN . '`.', $release);
        self::assertStringContainsString('**Last change that changed distributable bytes:** ' . self::MAINTENANCE_PACKAGE_LAST_BYTE_CHANGE, $release);
        self::assertSame(1, substr_count($release, '**Last change that changes distributable bytes:**'), 'one current last-byte-change line');
        self::assertStringContainsString('superseded inside the same PR by that fix (236 files, SHA-256 `' . self::SUPERSEDED_HMAC_FIRST_PACKAGE_SHA256 . '`), the manifest differs only in `src/Provider/RequestSigner.php`', $release);
        self::assertStringNotContainsString('**Revamp development package (NOT owner accepted):** Maintenance 2026-12:', $release);
        self::assertStringContainsString('WordPress 6.9.12, 7.0.9, 7.1.5 and 7.2 and WooCommerce 11.4 certified', $release);
        self::assertStringNotContainsString('WordPress 6.9.12, 7.0.9 and 7.1.5 and WooCommerce 11.4 certified', $release);
        // The superseded package is history in the record, never the current line.
        self::assertStringContainsString('superseded inside the same PR (233 files, SHA-256 `' . self::SUPERSEDED_WC_11_4_PACKAGE_SHA256 . '`)', $release);
        self::assertStringContainsString('superseded inside the same PR by that review follow-up (233 files, SHA-256 `' . self::SUPERSEDED_WP_7_2_PACKAGE_SHA256 . '`)', $release);
        // Branch commit SHAs are rewritten by the squash merge, so the record names changes, not branch SHAs.
        foreach (array('d40a9e9', '7678984', '7876f64', '31f0ca6') as $branch_sha) {
            self::assertStringNotContainsString($branch_sha, $release);
        }
        // Migration cells follow the release-artifact latest and floor pins.
        self::assertStringContainsString('WordPress 7.2 / WooCommerce 11.4.1 / PHP 8.3', $release);
        self::assertStringContainsString('WordPress 6.9.12 / WooCommerce 10.8.2 / PHP 8.3', $release);
        self::assertStringNotContainsString('WordPress 7.1 / WooCommerce 11.1.0 / PHP 8.3', $release);
        self::assertStringContainsString('2027-03-04', $release);
        self::assertStringNotContainsString('expiring 2026-11-15', $release);
        self::assertStringContainsString('`@wordpress/scripts` 38.0.1', $release);
        // The aged cross-spawn 7.1.2 and minimatch 11.0.10 fixes removed their entries, npm audit no longer reports GHSA-c6wh-w8c3-cv3g; css-what is allow-listed.
        $allowlist = json_decode(self::read_repository_file('tools/admin-ui/audit/audit-allowlist.json'), true);
        self::assertIsArray($allowlist);
        $allowlisted = array_column($allowlist, 'package', 'id');
        foreach (array('GHSA-ghv9-86vm-4v8m', 'GHSA-m6qr-m48x-3xhh', 'GHSA-w3gc-668g-rf8f', 'GHSA-3924-r96c-gp9w', 'GHSA-c6wh-w8c3-cv3g') as $resolved) {
            self::assertArrayNotHasKey($resolved, $allowlisted, $resolved . ' is resolved and must leave the allow-list');
            self::assertStringNotContainsString('| ' . $resolved . ' |', $release, $resolved . ' must leave the current-entries table');
        }
        foreach (array('GHSA-4x64-245j-54h4', 'GHSA-2xp8-p559-r942', 'GHSA-9j36-46c5-8qff') as $css_what) {
            self::assertSame('css-what', $allowlisted[$css_what] ?? null, $css_what . ' is allow-listed for css-what');
            self::assertStringContainsString('| ' . $css_what . ' |', $release, $css_what . ' is in the current-entries table');
        }
        foreach ($allowlist as $entry) {
            self::assertStringContainsString('| ' . $entry['id'] . ' |', $release, 'every allow-list entry has a current-entries row: ' . $entry['id']);
        }
        self::assertStringContainsString('PHPStan 2.4.0', $release);

        $contract = self::read_repository_file('.ai-architect/architecture-contract.yaml');
        self::assertStringContainsString('    current_package_files: ' . self::CURRENT_PACKAGE_FILES, $contract);
        self::assertStringContainsString('    current_package_sha256: ' . self::CURRENT_PACKAGE_SHA256, $contract);
        self::assertStringContainsString('    current_package_owner_accepted: false', $contract);
        self::assertStringContainsString('    crash_fix_merged_main: ' . self::CRASH_FIX_MERGED_MAIN, $contract);
        self::assertStringContainsString('    crash_fix_package_files: ' . self::CRASH_FIX_PACKAGE_FILES, $contract);
        self::assertStringContainsString('    crash_fix_package_sha256: ' . self::CRASH_FIX_PACKAGE_SHA256, $contract);
        self::assertStringContainsString('    final_package_sha256: ' . self::CRASH_FIX_PACKAGE_SHA256, $contract);
        self::assertStringContainsString('    dependency_batch_merged_main: ' . self::DEPENDENCY_BATCH_MERGED_MAIN, $contract);
        self::assertStringContainsString('    dependency_batch_package_files: ' . self::DEPENDENCY_BATCH_PACKAGE_FILES, $contract);
        self::assertStringContainsString('    dependency_batch_package_sha256: ' . self::DEPENDENCY_BATCH_PACKAGE_SHA256, $contract);
        self::assertStringContainsString('    renewal_settlement_merged_main: ' . self::SETTLEMENT_MERGED_MAIN, $contract);
        self::assertStringContainsString('    renewal_settlement_package_files: ' . self::SETTLEMENT_PACKAGE_FILES, $contract);
        self::assertStringContainsString('    renewal_settlement_package_sha256: ' . self::SETTLEMENT_PACKAGE_SHA256, $contract);
        self::assertStringContainsString('    webhook_signature_merged_main: ' . self::SIGNATURE_MERGED_MAIN, $contract);
        self::assertStringContainsString('    webhook_signature_package_files: ' . self::SIGNATURE_PACKAGE_FILES, $contract);
        self::assertStringContainsString('    webhook_signature_package_sha256: ' . self::SIGNATURE_PACKAGE_SHA256, $contract);
        self::assertStringContainsString('    kept_notification_merged_main: ' . self::KEPT_NOTIFICATION_MERGED_MAIN, $contract);
        self::assertStringContainsString('    kept_notification_package_files: ' . self::KEPT_NOTIFICATION_PACKAGE_FILES, $contract);
        self::assertStringContainsString('    kept_notification_package_sha256: ' . self::KEPT_NOTIFICATION_PACKAGE_SHA256, $contract);
        self::assertStringContainsString('    renewal_verification_merged_main: ' . self::GROUNDWORK_MERGED_MAIN, $contract);
        self::assertStringContainsString('    renewal_verification_package_files: ' . self::GROUNDWORK_PACKAGE_FILES, $contract);
        self::assertStringContainsString('    renewal_verification_package_sha256: ' . self::GROUNDWORK_PACKAGE_SHA256, $contract);
        self::assertStringContainsString('    dependency_change_merged_main: ' . self::DEPENDENCY_CHANGE_MERGED_MAIN, $contract);
        self::assertStringContainsString('    rollback_safety_merged_main: ' . self::ROLLBACK_MERGED_MAIN, $contract);
        self::assertStringContainsString('    rollback_safety_package_files: ' . self::ROLLBACK_PACKAGE_FILES, $contract);
        self::assertStringContainsString('    rollback_safety_package_sha256: ' . self::ROLLBACK_PACKAGE_SHA256, $contract);
        self::assertStringContainsString('    renewal_card_merged_main: ' . self::RENEWAL_CARD_MERGED_MAIN, $contract);
        self::assertStringContainsString('    renewal_card_package_files: ' . self::RENEWAL_CARD_PACKAGE_FILES, $contract);
        self::assertStringContainsString('    renewal_card_package_sha256: ' . self::RENEWAL_CARD_PACKAGE_SHA256, $contract);
        self::assertStringContainsString('    lost_callback_lookup_merged_main: ' . self::LOOKUP_MERGED_MAIN, $contract);
        self::assertStringContainsString('    lost_callback_lookup_package_files: ' . self::LOOKUP_PACKAGE_FILES, $contract);
        self::assertStringContainsString('    lost_callback_lookup_package_sha256: ' . self::LOOKUP_PACKAGE_SHA256, $contract);
        self::assertStringContainsString('    nonterminal_results_merged_main: ' . self::NONTERMINAL_MERGED_MAIN, $contract);
        self::assertStringContainsString('    nonterminal_results_package_files: ' . self::NONTERMINAL_PACKAGE_FILES, $contract);
        self::assertStringContainsString('    nonterminal_results_package_sha256: ' . self::NONTERMINAL_PACKAGE_SHA256, $contract);
        self::assertStringContainsString('    payment_link_length_merged_main: ' . self::PAYMENT_LINK_MERGED_MAIN, $contract);
        self::assertStringContainsString('    payment_link_length_package_files: ' . self::PAYMENT_LINK_PACKAGE_FILES, $contract);
        self::assertStringContainsString('    payment_link_length_package_sha256: ' . self::PAYMENT_LINK_PACKAGE_SHA256, $contract);
        self::assertStringContainsString('    wporg_readiness_merged_main: ' . self::READINESS_MERGED_MAIN, $contract);
        self::assertStringContainsString('    wporg_readiness_package_files: ' . self::READINESS_PACKAGE_FILES, $contract);
        self::assertStringContainsString('    wporg_readiness_package_sha256: ' . self::READINESS_PACKAGE_SHA256, $contract);
        self::assertStringContainsString('    hmac_package_files: ' . self::HMAC_PACKAGE_FILES, $contract);
        self::assertStringContainsString('    hmac_package_sha256: ' . self::HMAC_PACKAGE_SHA256, $contract);
        self::assertStringContainsString('    hmac_request_signing_merged_main: ' . self::HMAC_MERGED_MAIN, $contract);
        self::assertStringContainsString('    maintenance_2026_12_merged_main: ' . self::MAINTENANCE_2026_12_MERGED_MAIN, $contract);
        self::assertStringContainsString('    hmac_request_signing_branch: feat/hmac-request-signing', $contract);
        self::assertStringContainsString('    hmac_request_signing_secret_setting: hmac_signature_key', $contract);
        self::assertStringContainsString('    hmac_request_signing_fail_closed_without_secret: true', $contract);
        self::assertStringNotContainsString(self::SUPERSEDED_MAINTENANCE_2026_12_PACKAGE_SHA256, $contract);
        self::assertStringNotContainsString(self::SUPERSEDED_HMAC_FIRST_PACKAGE_SHA256, $contract);
        self::assertStringContainsString('    maintenance_2026_12_certified_wordpress: 6.9.12, 7.0.9, 7.1.5, 7.2', $contract);
        self::assertStringContainsString("    maintenance_2026_12_wp_tested_up_to: '7.2'", $contract);
        self::assertStringContainsString('    maintenance_2026_12_certified_woocommerce: 10.8.2, 11.2.3, 11.3.2, 11.4.1', $contract);
        self::assertStringContainsString("    maintenance_2026_12_wc_tested_up_to: '11.4'", $contract);
        self::assertStringContainsString('    maintenance_2026_12_tested_up_to_in_readme_only: true', $contract);
        foreach (array('AGENTS.md', '.ai-architect/implementation-plan.md', '.ai-architect/project-context.md') as $path) {
            self::assertStringNotContainsString(self::SUPERSEDED_MAINTENANCE_PACKAGE_SHA256, self::read_repository_file($path), $path);
            self::assertStringNotContainsString(self::SUPERSEDED_WC_11_4_PACKAGE_SHA256, self::read_repository_file($path), $path);
            self::assertStringNotContainsString(self::SUPERSEDED_WP_7_2_PACKAGE_SHA256, self::read_repository_file($path), $path);
            self::assertStringNotContainsString(self::SUPERSEDED_MAINTENANCE_2026_12_PACKAGE_SHA256, self::read_repository_file($path), $path);
            self::assertStringNotContainsString(self::SUPERSEDED_HMAC_FIRST_PACKAGE_SHA256, self::read_repository_file($path), $path);
            self::assertStringContainsString('UPayments request signing', self::read_repository_file($path), $path);
            self::assertStringContainsString('WooCommerce 11.4', self::read_repository_file($path), $path);
        }
        self::assertStringContainsString('    hardening_batch_5_6_merged_main: ' . self::BATCH_5_6_MERGED_MAIN, $contract);
        self::assertStringContainsString(self::CURRENT_PACKAGE_SHA256, self::read_repository_file('.ai-architect/implementation-plan.md'));
        $agents = self::read_repository_file('AGENTS.md');
        self::assertStringContainsString('Maintenance 2026-12', $agents);
        self::assertStringContainsString(self::CURRENT_PACKAGE_SHA256, $agents);
        $project_context = self::read_repository_file('.ai-architect/project-context.md');
        self::assertStringContainsString(self::CURRENT_PACKAGE_SHA256, $project_context);
        self::assertStringContainsString('Current state (2026-12-21)', $project_context);
        self::assertStringNotContainsString('Current state (2026-10-23)', $project_context);

        // WPML/WCML: bounded owner-run evidence on one store, not CI certification.
        $compatibility = self::read_repository_file('docs/COMPATIBILITY.md');
        self::assertStringNotContainsString('which is in progress and not yet evidence', $compatibility);
        self::assertStringContainsString('TAKEOVER-REHEARSAL-2026-10-18.md', $compatibility);
        self::assertStringContainsString('OWNER-STAGING-VERIFICATION-HARDENED-2026-10-24.md', $compatibility);
        self::assertStringContainsString('not CI certification', $compatibility);
    }

    public function test_the_threat_model_census_names_every_current_entry_point(): void {
        // A2-04: the census is what an external pentest is scoped from, so every
        // supcheckout/v1 route and every WC-API route in src/ must be named in the addendum.
        $threat_model = self::read_repository_file('docs/project/SECURITY-THREAT-MODEL.md');
        $marker = '## Addendum 2026-10-23: current entry-point census';
        self::assertStringContainsString($marker, $threat_model);
        $addendum = (string) substr($threat_model, (int) strpos($threat_model, $marker));
        // The historical census stays in place above the addendum.
        self::assertStringContainsString('## Entry-point census', $threat_model);
        self::assertStringContainsString('**Status:** DONE / VERIFIED', $threat_model);

        $routes = self::read_repository_file('src/Rest/Routes.php');
        self::assertSame(12, preg_match_all("/array\\('(GET|POST)', '(\\/[a-z\\/-]+)'/", $routes, $found, PREG_SET_ORDER));
        foreach ($found as $row) {
            self::assertStringContainsString('`' . $row[1] . ' /supcheckout/v1' . $row[2] . '`', $addendum, 'census missing route ' . $row[1] . ' ' . $row[2]);
        }
        foreach (array('woocommerce_api_wc_upayments', 'woocommerce_api_supcheckout', 'supcheckout_probe') as $wc_api) {
            self::assertStringContainsString($wc_api, $addendum, 'census missing ' . $wc_api);
        }
        foreach (array(
            'supcheckout_reconciliation_sweep',
            'supcheckout_onboarding_drive',
            'supcheckout_onboarding_watchdog',
            'supcheckout_takeover_copy_batch',
            'supcheckout_process_due_parent',
            'simplixpay_upayments_reconcile_order',
            'simplixpay_upayments_reconcile_secondary',
            'upay_process_subscriptions',
            'supcheckout_reconcile_order',
            'supcheckout_reconcile_secondary',
            'supcheckout_process_subscriptions',
            'wp supcheckout takeover',
            'ReactivationGuard',
            'StaleGatewayChoice',
            'No `wp_ajax_*`',
            'No `admin_post_*`',
        ) as $surface) {
            self::assertStringContainsString($surface, $addendum, 'census missing ' . $surface);
        }
        self::assertStringContainsString('106 PASS / 0 FAIL', $addendum);

        $pentest = self::read_repository_file('docs/security/PENTEST-SCOPE.md');
        self::assertStringContainsString('threat model 106/0', $pentest);
        self::assertStringNotContainsString('threat model 86/0', $pentest);
        foreach (array('supcheckout/v1', 'woocommerce_api_supcheckout', 'supcheckout_probe', 'SECURITY-THREAT-MODEL.md') as $scope) {
            self::assertStringContainsString($scope, $pentest, 'pentest scope missing ' . $scope);
        }
    }

    private static function read_repository_file(string $path): string {
        $root = dirname(__DIR__, 3);
        $full_path = $root . '/' . $path;
        self::assertFileExists($full_path, 'Required living control-plane file is missing: ' . $path);

        $content = file_get_contents($full_path);
        self::assertIsString($content, 'Required living control-plane file is unreadable: ' . $path);

        return $content;
    }
}
