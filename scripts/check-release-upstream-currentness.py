#!/usr/bin/env python3
"""Release upstream currentness — query authoritative release metadata.

Compares certified WordPress/WooCommerce pins against the highest stable
patch in each supported minor, and fails closed when upstream has a stable
minor line newer than the highest certified line (printed as
`NEW_UPSTREAM_LINE wp 7.3` / `NEW_UPSTREAM_LINE wc 11.5`). Fail closed when
upstream truth cannot be established (network/malformed, or a stable upstream
version the tool cannot parse, such as `11.4.1-hotfix` or a five-part version).
A fourth version number (`11.4.1.1`, an emergency build) is a newer patch and is
reported STALE; `-a.N` tags are pre-releases. The GitHub API call is
authenticated with a read-only GITHUB_TOKEN when the environment provides one.

Usage:
  python3 scripts/check-release-upstream-currentness.py \
    --wp-certified 6.9.12,7.0.9,7.1.5,7.2 \
    --wc-certified 10.8.2,11.2.3,11.3.2,11.4.1 \
    [--offline-wp-file fixtures.json] [--offline-wc-file fixtures.json]

Exit 0 CURRENT / 2 STALE_UPSTREAM_CERTIFICATION (a newer patch of a certified
line, or a newer stable line) / 3 UNKNOWN_UPSTREAM / 64 usage
"""
from __future__ import annotations

import json
import os
import re
import sys
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

WP_API = "https://api.wordpress.org/core/version-check/1.7/"
WC_RELEASES_API = (
    "https://api.github.com/repos/woocommerce/woocommerce/releases?per_page=100"
)
GITHUB_API_HOST = "api.github.com"
# Prerelease markers that must never be treated as stable; `-a.N` is WooCommerce's
# pre-release ("alpha") tag form.
PRERELEASE = re.compile(r"(alpha|beta|rc|dev|nightly|-a\.\d+)", re.IGNORECASE)
# A WooCommerce core version starts with <major>.<minor>; the WooCommerce repository also
# publishes releases of other packages (for example `purple-1.1.0`), which are not core.
CORE_VERSION_LIKE = re.compile(r"^\d+\.\d+")


def parse_version(v: str) -> tuple[int, ...]:
    """major.minor[.patch[.build]] as a 4-tuple; a missing number is 0, so 7.2 == 7.2.0.0
    and 11.4.1.1 sorts above 11.4.1."""
    m = re.match(r"^(\d+)\.(\d+)(?:\.(\d+))?(?:\.(\d+))?$", v.strip())
    if not m:
        raise ValueError(f"malformed version: {v!r}")
    return tuple(int(x or 0) for x in m.groups())


def is_github_api(url: str) -> bool:
    return urllib.parse.urlsplit(url).hostname == GITHUB_API_HOST


def request_headers(url: str, env=None) -> dict[str, str]:
    """The non-secret headers for one upstream call; they may follow a redirect."""
    headers = {"User-Agent": "supcheckout-r6-currentness"}
    if is_github_api(url):
        headers["Accept"] = "application/vnd.github+json"
        headers["X-GitHub-Api-Version"] = "2022-11-28"
    return headers


def build_request(url: str, env=None) -> urllib.request.Request:
    """One upstream request. Only api.github.com gets the read-only token, and only as an
    unredirected header: urllib copies ordinary headers onto a redirected request, even to
    another host, but never an unredirected one."""
    env = os.environ if env is None else env
    req = urllib.request.Request(url, headers=request_headers(url, env))
    if is_github_api(url):
        token = str(env.get("GITHUB_TOKEN") or "").strip()
        if token:
            req.add_unredirected_header("Authorization", "Bearer " + token)
    return req


def fetch_json(url: str, timeout: int = 20):
    req = build_request(url)
    with urllib.request.urlopen(req, timeout=timeout) as resp:
        return json.loads(resp.read().decode("utf-8"))


def wp_versions_from_payload(payload) -> list[str]:
    """Extract offer versions from wordpress.org version-check payload."""
    out: list[str] = []
    if isinstance(payload, dict):
        offers = payload.get("offers") or payload.get("data") or []
        if isinstance(offers, list):
            for o in offers:
                if isinstance(o, dict) and o.get("version"):
                    out.append(str(o["version"]))
        if payload.get("version"):
            out.append(str(payload["version"]))
    if isinstance(payload, list):
        for item in payload:
            if isinstance(item, dict) and item.get("version"):
                out.append(str(item["version"]))
            elif isinstance(item, str):
                out.append(item)
    return out


def wc_versions_from_payload(payload) -> list[str]:
    """Extract stable release tag names from GitHub releases payload.

    Honor GitHub prerelease/draft metadata as authoritative even when the
    tag name lacks beta/rc/dev markers.
    """
    out: list[str] = []
    if isinstance(payload, list):
        for r in payload:
            if not isinstance(r, dict):
                continue
            if r.get("prerelease") is True or r.get("draft") is True:
                continue
            tag = str(r.get("tag_name") or r.get("name") or "")
            tag = tag.lstrip("vV")
            if tag:
                out.append(tag)
    return out


def unparsable_stable(versions: list[str], core_only: bool) -> list[str]:
    """Stable (not prerelease-marked) versions that parse_version() rejects.

    With core_only, only versions that look like a core version (`<major>.<minor>...`)
    count; anything else in the payload is another package's release.
    """
    out = []
    for v in versions:
        if PRERELEASE.search(v):
            continue
        if core_only and not CORE_VERSION_LIKE.match(v.strip()):
            continue
        try:
            parse_version(v)
        except ValueError:
            out.append(v)
    return out


def highest_stable_for_minor(versions: list[str], minor: tuple[int, int]) -> str | None:
    best = None
    best_key = None
    for v in versions:
        if PRERELEASE.search(v):
            continue
        try:
            key = parse_version(v)
        except ValueError:
            continue
        if key[0] != minor[0] or key[1] != minor[1]:
            continue
        if best_key is None or key > best_key:
            best_key = key
            best = v
    return best


def newer_stable_lines(versions: list[str], certified_lines: list[tuple[int, int]]) -> list[str]:
    """Stable upstream minor lines above the highest certified line, ascending.

    Prerelease-marked or unparsable versions never count as a stable line;
    lines below the highest certified line are not new lines.
    """
    highest = max(certified_lines)
    lines = set()
    for v in versions:
        if PRERELEASE.search(v):
            continue
        try:
            key = parse_version(v)
        except ValueError:
            continue
        if (key[0], key[1]) > highest:
            lines.add((key[0], key[1]))
    return [f"{major}.{minor}" for major, minor in sorted(lines)]


def compare(certified: dict[str, str], current: dict[str, str]) -> tuple[str, list[str]]:
    diffs = []
    for branch, cert_v in certified.items():
        cur_v = current.get(branch)
        if cur_v is None:
            return "UNKNOWN_UPSTREAM", [f"{branch}: no current stable upstream version"]
        if parse_version(cur_v) != parse_version(cert_v):
            diffs.append(f"{branch}: certified={cert_v} current={cur_v}")
    if diffs:
        return "STALE_UPSTREAM_CERTIFICATION", diffs
    return "CURRENT", []


def main(argv: list[str]) -> int:
    wp_cert = ""
    wc_cert = ""
    offline_wp = ""
    offline_wc = ""
    args = list(argv)
    while args:
        a = args.pop(0)
        if a == "--wp-certified":
            wp_cert = args.pop(0)
        elif a == "--wc-certified":
            wc_cert = args.pop(0)
        elif a == "--offline-wp-file":
            offline_wp = args.pop(0)
        elif a == "--offline-wc-file":
            offline_wc = args.pop(0)
        else:
            print(f"unknown arg {a}", file=sys.stderr)
            return 64

    if not wp_cert or not wc_cert:
        print("usage: --wp-certified a,b,c --wc-certified x,y,z", file=sys.stderr)
        return 64

    wp_branches = [tuple(parse_version(v)[:2]) for v in wp_cert.split(",")]
    wc_branches = [tuple(parse_version(v)[:2]) for v in wc_cert.split(",")]

    try:
        if offline_wp:
            wp_versions = wp_versions_from_payload(json.loads(Path(offline_wp).read_text()))
        else:
            wp_versions = wp_versions_from_payload(fetch_json(WP_API))
        if offline_wc:
            wc_versions = wc_versions_from_payload(json.loads(Path(offline_wc).read_text()))
        else:
            wc_versions = wc_versions_from_payload(fetch_json(WC_RELEASES_API))
    except (urllib.error.URLError, TimeoutError, json.JSONDecodeError, OSError) as e:
        print(f"UNKNOWN_UPSTREAM: retrieval failed: {e}")
        return 3

    if not wp_versions or not wc_versions:
        print("UNKNOWN_UPSTREAM: malformed or empty upstream payload")
        return 3

    # Fail closed: a stable version the tool cannot parse may be newer than the pins.
    # The WordPress payload carries core versions only; the WooCommerce releases also
    # carry other packages, so only core-looking tags count there.
    unparsable = [f"wp {v}" for v in unparsable_stable(wp_versions, core_only=False)]
    unparsable += [f"wc {v}" for v in unparsable_stable(wc_versions, core_only=True)]
    if unparsable:
        print("UNKNOWN_UPSTREAM: unparsable stable upstream version(s): " + ", ".join(unparsable))
        return 3

    wp_current = {}
    wc_current = {}
    for minor in wp_branches:
        h = highest_stable_for_minor(wp_versions, minor)
        if not h:
            print(f"UNKNOWN_UPSTREAM: no stable WP for {minor[0]}.{minor[1]}")
            return 3
        wp_current[f"{minor[0]}.{minor[1]}"] = h
    for minor in wc_branches:
        h = highest_stable_for_minor(wc_versions, minor)
        if not h:
            print(f"UNKNOWN_UPSTREAM: no stable WC for {minor[0]}.{minor[1]}")
            return 3
        wc_current[f"{minor[0]}.{minor[1]}"] = h

    wp_cert_map = {f"{parse_version(v)[0]}.{parse_version(v)[1]}": v for v in wp_cert.split(",")}
    wc_cert_map = {f"{parse_version(v)[0]}.{parse_version(v)[1]}": v for v in wc_cert.split(",")}

    status_wp, diffs_wp = compare(wp_cert_map, wp_current)
    status_wc, diffs_wc = compare(wc_cert_map, wc_current)
    diffs = diffs_wp + diffs_wc
    diffs += [f"NEW_UPSTREAM_LINE wp {line}" for line in newer_stable_lines(wp_versions, wp_branches)]
    diffs += [f"NEW_UPSTREAM_LINE wc {line}" for line in newer_stable_lines(wc_versions, wc_branches)]
    if "UNKNOWN_UPSTREAM" in (status_wp, status_wc):
        print("UNKNOWN_UPSTREAM")
        for d in diffs:
            print(d)
        return 3
    if diffs:
        print("STALE_UPSTREAM_CERTIFICATION")
        for d in diffs:
            print(d)
        return 2
    print("CURRENT")
    for k, v in sorted(wp_current.items()):
        print(f"WP {k}: {v}")
    for k, v in sorted(wc_current.items()):
        print(f"WC {k}: {v}")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
