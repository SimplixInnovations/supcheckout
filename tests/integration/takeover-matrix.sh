#!/usr/bin/env bash
# Process-level steps of the Sub-project 0b Task 12 migration matrix
# (.github/workflows/takeover-migration-matrix.yml). Assertions live in
# tests/integration/TakeoverMatrixTest.php; this script only does what a PHP process
# cannot do to itself: download and install the official plugin, run the store's web
# server, SIGKILL the copy runner, and deliver webhooks over HTTP.
#
# Usage: takeover-matrix.sh <step> <wordpress-path> [args...]
#   install-official <commit> <tree-sha256> <version>
#                       download upaymentskwt/woocommerce at the pinned commit, verify the
#                       archive's top directory names that commit and the extracted tree's
#                       SHA-256 manifest digest, install it as wp-content/plugins/upayments.
#                       Nothing from the archive is executed here: it is only copied, and
#                       WordPress later loads it as a plugin inside this disposable runtime.
#   sinkhole            resolve every UPayments host to 0.0.0.0 / :: (IPv4 and IPv6) and prove
#                       a raw HTTPS request to each fails, so
#                       the official plugin's raw cURL can never reach the provider
#   start-server        serve the store on http://127.0.0.1:8080 (PHP built-in server)
#   phase <name>        run one TakeoverMatrixTest.php phase
#   interrupted-run     kill `run` mid copy batch (SIGKILL), check, then resume it until it
#                       stops before the cutover because the official plugin is active
#                       (exit 2: SUPCheckout never deactivates it, WordPress.org B1)
#   official <action>   the administrator's own `wp plugin activate|deactivate upayments`,
#                       as a user would on the Plugins screen
#   run                 `wp supcheckout takeover run --yes`, which must exit 0
#   webhook             two legacy-route deliveries and one on the new route
#
# Requires GITHUB_WORKSPACE, SUPCHECKOUT_MATRIX_DIR, RUNNER_TEMP; WP_CLI_BIN optional.
set -euo pipefail

if [[ $# -lt 2 ]]; then
  echo "Usage: $0 <step> <wordpress-path> [args...]" >&2
  exit 64
fi

step="$1"
wp_root="$2"
shift 2
wp_cli="${WP_CLI_BIN:-/tmp/wp-cli.phar}"
: "${GITHUB_WORKSPACE:?GITHUB_WORKSPACE is required}"
test_file="$GITHUB_WORKSPACE/tests/integration/TakeoverMatrixTest.php"
base_url='http://127.0.0.1:8080'

wp() {
  "$wp_cli" "$@" --path="$wp_root"
}

phase() {
  SUPCHECKOUT_MATRIX_PHASE="$1" wp eval-file "$test_file"
}

case "$step" in
  install-official)
    commit="$1"
    expected_tree="$2"
    version="$3"
    [[ "$commit" =~ ^[0-9a-f]{40}$ ]] || { echo "Commit must be a full SHA: $commit" >&2; exit 65; }
    work="$(mktemp -d "${RUNNER_TEMP:?}/official-XXXXXX")"
    curl -fsSL --retry 5 --retry-delay 2 --retry-all-errors --connect-timeout 15 --max-time 180 \
      "https://codeload.github.com/upaymentskwt/woocommerce/tar.gz/${commit}" -o "$work/official.tar.gz"
    mkdir "$work/tree"
    tar -xzf "$work/official.tar.gz" -C "$work/tree" --no-same-owner --no-same-permissions
    top="$(find "$work/tree" -mindepth 1 -maxdepth 1)"
    [[ "$top" == "$work/tree/woocommerce-${commit}" ]] || { echo "Unexpected archive layout: $top" >&2; exit 66; }
    if find "$top" -type l | grep -q .; then
      echo 'The official archive contains symbolic links; refusing it' >&2
      exit 67
    fi
    actual_tree="$(cd "$top" && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum | sha256sum | cut -d' ' -f1)"
    echo "OFFICIAL: commit=$commit tree_sha256=$actual_tree files=$(find "$top" -type f | wc -l)"
    [[ "$actual_tree" == "$expected_tree" ]] || { echo "Tree digest mismatch: expected $expected_tree, got $actual_tree" >&2; exit 68; }
    header_version="$(grep -m1 -E '^[[:space:]]*\*?[[:space:]]*Version:' "$top/UPayments.php" | sed -E 's/.*Version:[[:space:]]*//; s/[[:space:]]*$//')"
    [[ "$header_version" == "$version" ]] || { echo "Header version $header_version != $version" >&2; exit 69; }
    rm -rf "$wp_root/wp-content/plugins/upayments"
    cp -R "$top" "$wp_root/wp-content/plugins/upayments"
    rm -rf "$work"
    ;;

  sinkhole)
    hosts=(upayments.com www.upayments.com api.upayments.com apiv2api.upayments.com sandboxapi.upayments.com uapi.upayments.com sandbox.upayments.com beta-apiv2api.upayments.com)
    for host in "${hosts[@]}"; do
      printf '0.0.0.0 %s\n:: %s\n' "$host" "$host" | sudo tee -a /etc/hosts >/dev/null
    done
    for host in "${hosts[@]}"; do
      addresses="$(getent ahosts "$host" | awk '{print $1}' | sort -u | tr '\n' ' ')"
      for address in $addresses; do
        [[ "$address" == '0.0.0.0' || "$address" == '::' ]] || { echo "Sinkhole failed: $host -> $addresses" >&2; exit 74; }
      done
      [[ -n "$addresses" ]] || { echo "Sinkhole failed: $host does not resolve" >&2; exit 74; }
      echo "SINKHOLE: $host -> $addresses"
    done
    # Proof, not just resolution: a raw HTTPS request to every UPayments host (live and
    # sandbox API included) must fail to connect.
    for host in "${hosts[@]}"; do
      if curl -sS --max-time 5 -o /dev/null "https://${host}/" 2>/dev/null; then
        echo "Sinkhole failed: a raw request to https://${host}/ succeeded" >&2
        exit 75
      fi
      echo "SINKHOLE: https://${host}/ is unreachable"
    done
    ;;

  start-server)
    log="${RUNNER_TEMP:?}/takeover-matrix-http.log"
    PHP_CLI_SERVER_WORKERS=4 nohup php -S 127.0.0.1:8080 -t "$wp_root" >"$log" 2>&1 &
    disown
    for _ in $(seq 1 30); do
      if curl -fsS -o /dev/null "$base_url/wp-login.php"; then
        echo "HTTP: store served at $base_url"
        exit 0
      fi
      sleep 1
    done
    cat "$log" >&2
    exit 70
    ;;

  phase)
    phase "$1"
    ;;

  interrupted-run)
    set +e
    SUPCHECKOUT_MATRIX_KILL_AFTER_COPIES=57 "$wp_cli" supcheckout takeover run --yes --path="$wp_root"
    code=$?
    set -e
    echo "MATRIX: killed run exited $code"
    [[ "$code" -eq 137 ]] || { echo "Expected the copy runner to be SIGKILLed (137), got $code" >&2; exit 71; }
    phase killed
    # The killed runner's lock only expires after CopyRunner::LOCK_TTL; `run` waits for it
    # (exit 4 means it is still busy: rerun later, as an operator would). The resumed run
    # copies and verifies, then stops before the cutover with exit 2 and the Plugins-screen
    # instruction: the official plugin is still active and SUPCheckout never deactivates it.
    for attempt in 1 2 3; do
      set +e
      out="$("$wp_cli" supcheckout takeover run --yes --path="$wp_root" 2>&1)"
      code=$?
      set -e
      printf '%s\n' "$out"
      echo "MATRIX: resumed run attempt $attempt exited $code"
      if [[ "$code" -eq 2 ]]; then
        grep -qF 'Deactivate the plugin named "UPayments" (by UPayments Company), not "SUPCheckout for UPayments", on the Plugins screen' <<<"$out" || { echo 'The blocked run did not say how to continue' >&2; exit 76; }
        "$wp_cli" plugin is-active upayments --path="$wp_root" || { echo 'The blocked run changed the official plugin activation' >&2; exit 77; }
        exit 0
      fi
      [[ "$code" -eq 4 ]] || exit "$code"
    done
    exit 72
    ;;

  official)
    action="${1:-}"
    [[ "$action" == 'activate' || "$action" == 'deactivate' ]] || { echo "Usage: $0 official <wordpress-path> activate|deactivate" >&2; exit 64; }
    wp plugin "$action" upayments
    if [[ "$action" == 'activate' ]]; then
      wp plugin is-active upayments || { echo 'The official plugin is not active' >&2; exit 78; }
    elif wp plugin is-active upayments; then
      echo 'The official plugin is still active' >&2
      exit 78
    fi
    echo "MATRIX: the administrator ran wp plugin $action upayments"
    ;;

  run)
    wp supcheckout takeover run --yes
    ;;

  webhook)
    order_id="$(wp eval 'echo (int) get_option("supcheckout_matrix_manifest")["roles"]["pending_open_link"];')"
    requested="$(wp eval '$o = wc_get_order((int) get_option("supcheckout_matrix_manifest")["roles"]["pending_open_link"]); echo $o->get_meta("UPayments_order_id");')"
    [[ "$order_id" =~ ^[0-9]+$ && -n "$requested" ]] || { echo 'Webhook target not found' >&2; exit 73; }
    for route in wc_upayments wc_upayments supcheckout; do
      status="$(curl -sS -o /dev/null -w '%{http_code}' -X POST \
        --data-urlencode "track_id=matrix-webhook-track" \
        --data-urlencode "requested_order_id=${requested}" \
        "$base_url/?wc-api=${route}&wc_order_id=${order_id}")"
      echo "WEBHOOK: route=$route order=$order_id http=$status"
    done
    ;;

  *)
    echo "Unknown step: $step" >&2
    exit 64
    ;;
esac
