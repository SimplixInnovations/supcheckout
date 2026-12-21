#!/usr/bin/env python3
"""Deterministic tests for release upstream currentness logic."""
from __future__ import annotations

import importlib.util
import json
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
TOOL = ROOT / "scripts" / "check-release-upstream-currentness.py"

FAILS = []

# The certified pins (re-certified 2026-12-21): the WordPress floor (6.9) plus the three
# newest WordPress minor lines, and the WooCommerce floor (10.8) plus the three newest
# WooCommerce minor lines, each at its latest patch. WordPress names a line's first
# release without a patch digit ("7.2").
CERTIFIED_WP = "6.9.12,7.0.9,7.1.5,7.2"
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


def load_tool():
    spec = importlib.util.spec_from_file_location("currentness_tool", TOOL)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def check_github_auth() -> None:
    """R2: the GitHub API call is authenticated with a read-only token when one is set
    (unauthenticated calls share a 60/hour per-IP limit and flaked with 403); WordPress.org
    never receives it, and nothing prints it."""
    import urllib.request

    tool = load_tool()
    token = "ghs_" + "x" * 36

    def auth(req):
        return req.unredirected_hdrs.get("Authorization")

    gh = tool.build_request(tool.WC_RELEASES_API, {"GITHUB_TOKEN": token})
    check(auth(gh) == "Bearer " + token, "GitHub API request carries the token when GITHUB_TOKEN is set")
    check(gh.get_header("Accept") == "application/vnd.github+json", "GitHub API request asks for the GitHub JSON media type")
    check("Authorization" not in gh.headers, "the token is an unredirected header, never a redirectable one (F7)")
    check(auth(tool.build_request(tool.WC_RELEASES_API, {})) is None, "no token → unauthenticated GitHub request")
    check(auth(tool.build_request(tool.WC_RELEASES_API, {"GITHUB_TOKEN": "  "})) is None, "blank token → unauthenticated GitHub request")
    wp = tool.build_request(tool.WP_API, {"GITHUB_TOKEN": token})
    check(auth(wp) is None and "Authorization" not in wp.headers, "the token never goes to api.wordpress.org")
    check(
        auth(tool.build_request("https://api.github.com.example.org/x", {"GITHUB_TOKEN": token})) is None,
        "the token goes to api.github.com only (exact host)",
    )
    # F7: a redirect, to the same or another host, never carries the token onward.
    for target in ("https://objects.example.org/releases.json", "https://api.github.com/repositories/1/releases"):
        followed = urllib.request.HTTPRedirectHandler().redirect_request(gh, None, 302, "Found", {}, target)
        check(
            followed is not None and followed.get_header("Authorization") is None and auth(followed) is None,
            f"a redirect to {target} drops the token",
        )
    check("Authorization" not in tool.request_headers(tool.WC_RELEASES_API, {"GITHUB_TOKEN": token}), "the redirectable header set never holds the token")
    check(token not in TOOL.read_text(encoding="utf-8"), "the tool source holds no token")
    workflow = (ROOT / ".github" / "workflows" / "release-upstream-currentness.yml").read_text(encoding="utf-8")
    check("GITHUB_TOKEN: ${{ github.token }}" in workflow, "the currentness workflow passes its token to the tool")
    check("permissions:\n  contents: read" in workflow, "the workflow token stays read-only")


def main() -> int:
    check_pins_in_sync()

    rc, out = run(WP_BASE, WC_BASE)
    check(rc == 0 and "CURRENT" in out, "exact match → PASS")

    wp_new = {"offers": [{"version": "6.9.12"}, {"version": "7.0.9"}, {"version": "7.1.6"}, {"version": "7.2"}]}
    rc, out = run(wp_new, WC_BASE)
    check(rc == 2 and "STALE_UPSTREAM_CERTIFICATION" in out and "7.1.6" in out, "new WP patch → STALE")

    wp_new_latest = {"offers": [{"version": "7.2.1"}] + WP_BASE["offers"]}
    rc, out = run(wp_new_latest, WC_BASE)
    check(
        rc == 2 and "certified=7.2 current=7.2.1" in out and "NEW_UPSTREAM_LINE" not in out,
        "first patch of the newest certified WP line → STALE, not a new line",
    )

    # The live version-check payload repeats the newest version and offers older lines too.
    wp_live_shape = {"offers": [{"version": "7.2"}, {"version": "7.2"}] + WP_BASE["offers"] + [{"version": "6.8.13"}]}
    rc, out = run(wp_live_shape, WC_BASE)
    check(rc == 0 and "WP 7.2: 7.2" in out, "live-shaped WP payload with the certified 7.2 → CURRENT")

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

    # A newer stable minor line than the highest certified one fails closed:
    # the standing rule must be re-applied before a release is called current.
    wp_new_line = {"offers": [{"version": "7.3"}, {"version": "7.3"}] + WP_BASE["offers"]}
    rc, out = run(wp_new_line, WC_BASE)
    check(
        rc == 2 and "STALE_UPSTREAM_CERTIFICATION" in out and "NEW_UPSTREAM_LINE wp 7.3" in out,
        "new stable WP minor line above the certified lines → STALE with NEW_UPSTREAM_LINE wp",
    )

    wp_new_line_patch = {"offers": [{"version": "7.3.1"}] + WP_BASE["offers"]}
    rc, out = run(wp_new_line_patch, WC_BASE)
    check(rc == 2 and "NEW_UPSTREAM_LINE wp 7.3" in out, "new WP line first seen at a patch → NEW_UPSTREAM_LINE wp")

    wp_new_major = {"offers": [{"version": "8.0"}] + WP_BASE["offers"]}
    rc, out = run(wp_new_major, WC_BASE)
    check(rc == 2 and "NEW_UPSTREAM_LINE wp 8.0" in out, "new WP major line → NEW_UPSTREAM_LINE wp")

    wc_new_line = WC_BASE + [{"tag_name": "11.5.0"}]
    rc, out = run(WP_BASE, wc_new_line)
    check(
        rc == 2 and "STALE_UPSTREAM_CERTIFICATION" in out and "NEW_UPSTREAM_LINE wc 11.5" in out,
        "new stable WC minor line above the certified lines → STALE with NEW_UPSTREAM_LINE wc",
    )

    wc_new_major = WC_BASE + [{"tag_name": "12.0.0"}]
    rc, out = run(WP_BASE, wc_new_major)
    check(rc == 2 and "NEW_UPSTREAM_LINE wc 12.0" in out, "new WC major line → NEW_UPSTREAM_LINE wc")

    both = WC_BASE + [{"tag_name": "11.5.0"}, {"tag_name": "11.4.2"}]
    rc, out = run(wp_new_line, both)
    check(
        rc == 2 and "NEW_UPSTREAM_LINE wp 7.3" in out and "NEW_UPSTREAM_LINE wc 11.5" in out and "11.4.2" in out,
        "new lines and a new patch are all reported together",
    )

    # Prereleases and drafts of a new line are not a stable line.
    wc_line_prerelease = WC_BASE + [
        {"tag_name": "11.5.0", "prerelease": True},
        {"tag_name": "11.5.1", "draft": True},
        {"tag_name": "11.5.0-rc.1"},
        {"tag_name": "nightly", "prerelease": True},
    ]
    rc, out = run(WP_BASE, wc_line_prerelease)
    check(rc == 0 and "CURRENT" in out and "NEW_UPSTREAM_LINE" not in out, "prerelease/draft of a new WC line → CURRENT")

    wp_line_prerelease = {"offers": [{"version": "7.3-RC1"}, {"version": "7.3-beta2"}] + WP_BASE["offers"]}
    rc, out = run(wp_line_prerelease, WC_BASE)
    check(rc == 0 and "CURRENT" in out and "NEW_UPSTREAM_LINE" not in out, "WP release candidate of a new line → CURRENT")

    # Older, uncertified lines below the highest certified line are not new lines.
    wp_old_lines = {"offers": WP_BASE["offers"] + [{"version": "6.8.13"}, {"version": "6.7.12"}]}
    rc, out = run(wp_old_lines, WC_BASE + [{"tag_name": "10.9.5"}, {"tag_name": "10.7.1"}])
    check(rc == 0 and "CURRENT" in out and "NEW_UPSTREAM_LINE" not in out, "older uncertified lines → CURRENT")

    # Unknown upstream still wins over a new line (exit 3, never 2 or 0).
    rc, out = run(wp_new_line, [{"tag_name": "11.5.0-beta.1"}])
    check(rc == 3 and "UNKNOWN_UPSTREAM" in out, "new WP line with no stable WC for a certified line → UNKNOWN")

    # R2 (WordPress.org readiness): a fourth version number is an emergency build of the
    # patch (WooCommerce has shipped 8.0.0.1-style point releases). It parses, sorts above
    # its patch and is reported as a newer patch: STALE with the exact version, not UNKNOWN.
    rc, out = run(WP_BASE, WC_BASE + [{"tag_name": "11.4.1.1"}])
    check(
        rc == 2 and "STALE_UPSTREAM_CERTIFICATION" in out and "certified=11.4.1 current=11.4.1.1" in out,
        "four-part stable WC build of a certified patch → STALE with the build, never CURRENT",
    )
    rc, out = run({"offers": WP_BASE["offers"] + [{"version": "7.2.0.1"}]}, WC_BASE)
    check(
        rc == 2 and "STALE_UPSTREAM_CERTIFICATION" in out and "certified=7.2 current=7.2.0.1" in out,
        "four-part WP build of a certified line → STALE, never CURRENT",
    )
    rc, out = run(WP_BASE, WC_BASE + [{"tag_name": "11.4.1.0"}])
    check(rc == 0 and "CURRENT" in out, "a zero fourth number equals its patch → CURRENT")
    rc, out = run(WP_BASE, WC_BASE + [{"tag_name": "11.5.0.1"}])
    check(rc == 2 and "NEW_UPSTREAM_LINE wc 11.5" in out, "four-part build of a new WC line → NEW_UPSTREAM_LINE wc")
    # Still fail closed on what does not parse even with four numbers.
    rc, out = run(WP_BASE, WC_BASE + [{"tag_name": "11.4.1.1.1"}])
    check(rc == 3 and "UNKNOWN_UPSTREAM" in out and "11.4.1.1.1" in out, "five-part stable WC version → UNKNOWN, never CURRENT")
    rc, out = run(WP_BASE, WC_BASE + [{"tag_name": "11.4.1-hotfix"}])
    check(rc == 3 and "UNKNOWN_UPSTREAM" in out and "11.4.1-hotfix" in out, "suffixed stable WC version → UNKNOWN")
    # R2: `-a.N` is a WooCommerce pre-release ("alpha") tag, never a stable version.
    rc, out = run(WP_BASE, WC_BASE + [{"tag_name": "11.5.0-a.1"}, {"tag_name": "11.4.2-a.3"}])
    check(rc == 0 and "CURRENT" in out and "NEW_UPSTREAM_LINE" not in out, "-a.N pre-release WC tags → ignored, CURRENT")
    rc, out = run({"offers": WP_BASE["offers"] + [{"version": "latest"}]}, WC_BASE)
    check(rc == 3 and "UNKNOWN_UPSTREAM" in out, "non-version WP offer → UNKNOWN (the WP payload carries core versions only)")
    # The WooCommerce repository also publishes releases of other packages whose tags are
    # not core versions (live example: purple-1.1.0); they are not WooCommerce versions.
    rc, out = run(WP_BASE, WC_BASE + [{"tag_name": "purple-1.1.0"}])
    check(rc == 0 and "CURRENT" in out, "a non-core package release in the WC repository → ignored, CURRENT")
    # Prerelease-marked unparsable versions stay ignored.
    rc, out = run(WP_BASE, WC_BASE + [{"tag_name": "11.5.0-rc.1.2"}])
    check(rc == 0 and "CURRENT" in out, "unparsable prerelease WC version → ignored, CURRENT")
    # A newer line or patch still wins over nothing: UNKNOWN is never weaker than STALE.
    rc, out = run(WP_BASE, WC_BASE + [{"tag_name": "11.4.2"}, {"tag_name": "11.4.2.1"}])
    check(rc == 2 and "certified=11.4.1 current=11.4.2.1" in out, "a four-part build above a new patch → STALE with the highest build")
    rc, out = run(WP_BASE, WC_BASE + [{"tag_name": "11.4.2"}, {"tag_name": "11.4.2-hotfix"}])
    check(rc == 3 and "UNKNOWN_UPSTREAM" in out, "unparsable stable version alongside a new patch → UNKNOWN (fail closed)")

    check_github_auth()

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
