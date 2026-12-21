#!/usr/bin/env python3
"""Deterministic tests for release upstream currentness logic."""
from __future__ import annotations

import json
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
TOOL = ROOT / "scripts" / "check-release-upstream-currentness.py"

FAILS = []

# The certified pins (re-certified 2026-12-21): WordPress 6.9/7.0/7.1 and the WooCommerce
# floor (10.8) plus the three newest WooCommerce minor lines, each at its latest patch.
CERTIFIED_WP = "6.9.12,7.0.9,7.1.5"
CERTIFIED_WC = "10.8.2,11.2.3,11.3.2,11.4.1"


def check(cond: bool, label: str) -> None:
    print(("PASS: " if cond else "FAIL: ") + label)
    if not cond:
        FAILS.append(label)


def run(wp_payload, wc_payload, wp_cert=CERTIFIED_WP, wc_cert=CERTIFIED_WC):
    with tempfile.TemporaryDirectory() as td:
        wpp = Path(td) / "wp.json"
        wcp = Path(td) / "wc.json"
        wpp.write_text(json.dumps(wp_payload))
        wcp.write_text(json.dumps(wc_payload))
        proc = subprocess.run(
            [
                sys.executable,
                str(TOOL),
                "--wp-certified",
                wp_cert,
                "--wc-certified",
                wc_cert,
                "--offline-wp-file",
                str(wpp),
                "--offline-wc-file",
                str(wcp),
            ],
            capture_output=True,
            text=True,
        )
        return proc.returncode, proc.stdout + proc.stderr


WP_BASE = {"offers": [{"version": v} for v in CERTIFIED_WP.split(",")]}
WC_BASE = [{"tag_name": v} for v in CERTIFIED_WC.split(",")] + [
    {"tag_name": "11.1.3"},
    {"tag_name": "11.0.2"},
    {"tag_name": "11.5.0-beta.1"},
]


def check_pins_in_sync() -> None:
    workflow = (ROOT / ".github" / "workflows" / "release-upstream-currentness.yml").read_text(encoding="utf-8")
    check(f"--wp-certified {CERTIFIED_WP} \\" in workflow, "currentness workflow pins the certified WP releases")
    check(f"--wc-certified {CERTIFIED_WC} \\" in workflow, "currentness workflow pins the certified WC releases")
    shell = (ROOT / "scripts" / "check-release-upstream-currentness.sh").read_text(encoding="utf-8")
    check(f'CERTIFIED_WP="{CERTIFIED_WP}"' in shell, "shell pin check certifies the same WP releases")
    check(f'CERTIFIED_WC="{CERTIFIED_WC}"' in shell, "shell pin check certifies the same WC releases")
    tool = TOOL.read_text(encoding="utf-8")
    check(f"--wp-certified {CERTIFIED_WP} \\" in tool, "tool usage names the certified WP releases")
    check(f"--wc-certified {CERTIFIED_WC} \\" in tool, "tool usage names the certified WC releases")
    matrix = (ROOT / ".github" / "workflows" / "compatibility-certification.yml").read_text(encoding="utf-8")
    for version in CERTIFIED_WP.split(","):
        check(f"wordpress: '{version}'" in matrix, f"compatibility matrix runs certified WP {version}")
    for version in CERTIFIED_WC.split(","):
        check(f"woocommerce: '{version}'" in matrix, f"compatibility matrix runs certified WC {version}")
    # 11.0 and 11.1 sit between the verified lines: no matrix row may run them.
    for line in ("11.0.", "11.1."):
        check(f"woocommerce: '{line}" not in matrix, f"compatibility matrix has no WC {line}x row")


def main() -> int:
    check_pins_in_sync()

    rc, out = run(WP_BASE, WC_BASE)
    check(rc == 0 and "CURRENT" in out, "exact match → PASS")

    wp_new = {"offers": [{"version": "6.9.12"}, {"version": "7.0.9"}, {"version": "7.1.6"}]}
    rc, out = run(wp_new, WC_BASE)
    check(rc == 2 and "STALE_UPSTREAM_CERTIFICATION" in out and "7.1.6" in out, "new WP patch → STALE")

    wc_new = WC_BASE + [{"tag_name": "11.4.2"}]
    rc, out = run(WP_BASE, wc_new)
    check(rc == 2 and "STALE_UPSTREAM_CERTIFICATION" in out and "11.4.2" in out, "new WC patch → STALE")

    wc_new_middle = WC_BASE + [{"tag_name": "11.2.4"}]
    rc, out = run(WP_BASE, wc_new_middle)
    check(rc == 2 and "STALE_UPSTREAM_CERTIFICATION" in out and "11.2.4" in out, "new patch of an older certified WC line → STALE")

    wc_new_floor = WC_BASE + [{"tag_name": "10.8.3"}]
    rc, out = run(WP_BASE, wc_new_floor)
    check(rc == 2 and "STALE_UPSTREAM_CERTIFICATION" in out and "10.8.3" in out, "new WC floor patch → STALE")

    # GitHub prerelease=true with stable-looking tag MUST be ignored.
    wc_meta_prerelease = [{"tag_name": "11.4.2", "prerelease": True}] + WC_BASE
    rc, out = run(WP_BASE, wc_meta_prerelease)
    check(rc == 0 and "CURRENT" in out, "prerelease:true with stable-looking tag ignored → CURRENT")

    wc_meta_draft = [{"tag_name": "11.4.3", "draft": True}] + WC_BASE
    rc, out = run(WP_BASE, wc_meta_draft)
    check(rc == 0 and "CURRENT" in out, "draft:true with stable-looking tag ignored → CURRENT")

    wc_prerelease_only = [{"tag_name": "11.5.0-beta.1"}, {"tag_name": "11.5.0-rc.1"}]
    # Certified claims 11.5.0 stable but upstream only has prereleases → must not PASS.
    rc, out = run(WP_BASE, wc_prerelease_only, wc_cert="10.8.2,11.4.1,11.5.0")
    check(rc == 3 and "UNKNOWN_UPSTREAM" in out, "prerelease ignored / missing stable → UNKNOWN never PASS")

    rc, out = run("not-json", WC_BASE)
    check(rc == 3 and "UNKNOWN_UPSTREAM" in out, "malformed upstream → ERROR never PASS")

    # Simulate network unavailable by pointing at offline missing file via bad payload type
    rc, out = run({}, {})
    check(rc == 3 and "UNKNOWN_UPSTREAM" in out, "empty upstream → UNKNOWN never CURRENT")

    print()
    if FAILS:
        print(f"RESULT: FAIL ({len(FAILS)})")
        return 1
    print("RESULT: PASS")
    return 0


if __name__ == "__main__":
    sys.exit(main())
