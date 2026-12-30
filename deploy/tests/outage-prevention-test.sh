#!/usr/bin/env bash
# =============================================================================
#  Outage-prevention tests (2026-12-30 Cloudflare 522).
#
#  Guards the three fixes that stop the 522 class from recurring and shorten
#  detection from hours to minutes:
#
#    A) uptime-probe.sh — hermetic behaviour: up/down, confirm-once, the
#       up→down→recovered state machine, --no-alert, exit codes. A stubbed curl
#       makes this fully local and deterministic.
#    B) the external GitHub Actions probe is wired to the script + the ntfy
#       secret and runs on a schedule.
#    C) fresh-install.sh stages the edge on a STABLE path (/opt/fahimni/edge) and
#       pins FAHIMNI_CADDYFILE there, so a release prune can never invalidate the
#       mount source.
#    D) docker-gc.sh refuses to prune a release a container still mounts from
#       (functional test of container_uses_path with a stubbed docker).
#
#  Run: deploy/tests/outage-prevention-test.sh
# =============================================================================
set -Eeuo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
REPO_DIR="$(cd -- "$SCRIPT_DIR/../.." && pwd -P)"

PROBE="$REPO_DIR/deploy/scripts/uptime-probe.sh"
INSTALLER="$REPO_DIR/deploy/scripts/fresh-install.sh"
GC="$REPO_DIR/deploy/scripts/docker-gc.sh"
WORKFLOW="$REPO_DIR/.github/workflows/uptime-probe.yml"
EDGE_COMPOSE="$REPO_DIR/deploy/caddy/docker-compose.caddy.yml"
CADDY_ENV_EXAMPLE="$REPO_DIR/deploy/caddy/caddy.env.example"

work="$(mktemp -d "${TMPDIR:-/tmp}/fahimni-outage.XXXXXX")"
# shellcheck disable=SC2329  # invoked indirectly via the EXIT trap
cleanup() { rm -rf "$work" 2>/dev/null || true; }
trap cleanup EXIT

failures=0
pass() { printf '  ok    %s\n' "$*"; }
fail() { printf '  FAIL  %s\n' "$*" >&2; failures=$((failures + 1)); }

printf '\n== outage-prevention tests ==\n'

# ── static: the new files parse ──────────────────────────────────────────────
printf '\n-- T0 files parse\n'
for f in "$PROBE" "$INSTALLER" "$GC"; do
  if bash -n "$f"; then pass "bash -n $(basename "$f")"; else fail "bash -n $(basename "$f")"; fi
done

# ── A. uptime-probe behaviour (stubbed curl) ─────────────────────────────────
printf '\n-- A uptime-probe.sh behaviour\n'

bindir="$work/bin"; mkdir -p "$bindir"
cat > "$bindir/curl" <<'CURLSTUB'
#!/usr/bin/env bash
# Hermetic curl: probes answer from $STUB_CURL_SEQ ("URL CODE[,CODE...]",
# repeating the last code) via a per-URL counter; publishes are logged.
allargs="$*"
is_post=0; url=""; wcode=0; hdrfile=""
while [ $# -gt 0 ]; do
  case "$1" in
    -X) [ "${2:-}" = POST ] && is_post=1; shift 2 ;;
    -w) wcode=1; shift 2 ;;
    -o|-H|--max-time|--data-binary|-A) shift 2 ;;
    -D) hdrfile="${2:-}"; shift 2 ;;
    -L) shift ;;
    http*) url="$1"; shift ;;
    *) shift ;;
  esac
done
if [ "$is_post" = 1 ]; then
  printf 'POST %s\n%s\n' "$url" "$allargs" >> "${STUB_CURL_LOG:-/dev/null}"
  exit 0
fi
cnt_dir="${STUB_CURL_CNT:-/tmp}"
mkdir -p "$cnt_dir"
key="$(printf '%s' "$url" | tr -c 'a-zA-Z0-9' '_')"
cf="$cnt_dir/$key"
n=0; [ -f "$cf" ] && n="$(cat "$cf")"
n=$((n + 1)); printf '%s' "$n" > "$cf"
code=""
line="$(grep -F "$url " "${STUB_CURL_SEQ:-/dev/null}" 2>/dev/null | head -1 || true)"
if [ -n "$line" ]; then
  codes="${line#* }"
  tot="$(printf '%s' "$codes" | awk -F, '{print NF}')"
  pick="$n"; [ "$pick" -gt "$tot" ] && pick="$tot"
  code="$(printf '%s' "$codes" | cut -d, -f"$pick")"
fi
[ -n "$code" ] || code=000
# A code ending in "*" means Cloudflare answered with a bot challenge: emit the
# cf-mitigated header so the probe can classify it, and report the plain code.
challenge=0
case "$code" in *'*') challenge=1; code="${code%\*}" ;; esac
if [ -n "$hdrfile" ]; then
  { printf 'HTTP/2 %s\n' "$code"
    [ "$challenge" = 1 ] && printf 'cf-mitigated: challenge\n'; } > "$hdrfile"
fi
[ "$wcode" = 1 ] && printf '%s' "$code"
exit 0
CURLSTUB
chmod +x "$bindir/curl"

probe() { # probe <seqfile> <log> <cntdir> [args...]
  local seq="$1" log="$2" cnt="$3"; shift 3
  if [ "${PROBE_KEEP_LOG:-0}" != 1 ]; then rm -f "$log"; : > "$log"; fi
  env PATH="$bindir:$PATH" \
    STUB_CURL_SEQ="$seq" STUB_CURL_LOG="$log" STUB_CURL_CNT="$cnt" \
    bash "$PROBE" --ntfy-url 'https://ntfy.test/fahimni-test' "$@"
}
posts() { grep -c '^POST' "$1" 2>/dev/null || true; }

# A1: all up — no alert, exit 0.
seq="$work/seq_up"; printf 'https://a.test 200\nhttps://b.test 200\n' > "$seq"
if out="$(probe "$seq" "$work/l1" "$work/c1" --confirm-delay 0 https://a.test https://b.test)"; then
  pass "all-up exits 0"
else
  fail "all-up should exit 0 (got $?)"
fi
if [ "$(posts "$work/l1")" = 0 ]; then pass "all-up publishes nothing"; else fail "all-up published an alert"; fi

# A2: down, stateless — alerts exactly once, exit 1.
seq="$work/seq_down"; printf 'https://down.test 000\n' > "$seq"
if probe "$seq" "$work/l2" "$work/c2" --confirm-delay 0 https://down.test >/dev/null 2>&1; then
  fail "down should exit non-zero"
else
  pass "down exits non-zero"
fi
if [ "$(posts "$work/l2")" = 1 ]; then pass "down publishes one alert"; else fail "down published $(posts "$work/l2") alerts (want 1)"; fi
if grep -q 'Title: Fahimni DOWN' "$work/l2"; then pass "alert carries the DOWN title"; else fail "alert has no DOWN title"; fi
if grep -q 'Priority: urgent' "$work/l2"; then pass "alert is urgent"; else fail "alert is not urgent"; fi

# A3: recovers on the confirm re-check — no alert, exit 0.
seq="$work/seq_blip"; printf 'https://blip.test 000,200\nhttps://ok.test 200\n' > "$seq"
if probe "$seq" "$work/l3" "$work/c3" --confirm-delay 1 https://blip.test https://ok.test >"$work/o3" 2>&1; then
  pass "a recovered blip exits 0"
else
  fail "a recovered blip should exit 0"
fi
if [ "$(posts "$work/l3")" = 0 ]; then pass "a recovered blip publishes nothing"; else fail "a recovered blip published an alert"; fi

# A4: state machine — alert once, suppress repeats, notify recovery.
seq="$work/seq_state"; printf 'https://st.test 000,000,000,000,200\n' > "$seq"
st="$work/probe.state"; rm -f "$st"
PROBE_KEEP_LOG=1
probe "$seq" "$work/l4" "$work/c4" --confirm-delay 0 --state-file "$st" https://st.test >/dev/null 2>&1 || true
p1="$(posts "$work/l4")"
if [ "$p1" = 1 ]; then pass "first down alerts (1)"; else fail "first down announced $p1 alerts (want 1)"; fi
if [ -f "$st" ]; then pass "down state recorded"; else fail "down state not recorded"; fi
probe "$seq" "$work/l4" "$work/c4" --confirm-delay 0 --state-file "$st" https://st.test >/dev/null 2>&1 || true
p2="$(posts "$work/l4")"
if [ "$p2" = 1 ]; then pass "repeat down is suppressed (still 1)"; else fail "repeat down re-alerted ($p2)"; fi
if probe "$seq" "$work/l4" "$work/c4" --confirm-delay 0 --state-file "$st" https://st.test >/dev/null 2>&1; then
  if [ "$(posts "$work/l4")" = 2 ] && grep -q 'Title: Fahimni RECOVERED' "$work/l4"; then
    pass "recovery publishes a RECOVERED notice"
  else
    fail "recovery did not publish a RECOVERED notice"
  fi
  if [ ! -f "$st" ]; then pass "down state cleared after recovery"; else fail "down state not cleared"; fi
else
  fail "the recovered run should exit 0"
fi
PROBE_KEEP_LOG=0

# A5: --no-alert never publishes even when down.
probe "$work/seq_down" "$work/l5" "$work/c5" --no-alert --confirm-delay 0 https://down.test >/dev/null 2>&1 || true
if [ "$(posts "$work/l5")" = 0 ]; then pass "--no-alert publishes nothing"; else fail "--no-alert published"; fi

# A6: FAHIMNI_PROBE_URLS parsing (spaces + trailing comma).
if env PATH="$bindir:$PATH" STUB_CURL_SEQ="$work/seq_up" STUB_CURL_LOG="$work/l6" STUB_CURL_CNT="$work/c6" \
     FAHIMNI_PROBE_URLS="https://a.test , https://b.test ," \
     bash "$PROBE" --confirm-delay 0 >"$work/o6" 2>&1; then
  if grep -q 'https://a.test' "$work/o6" && grep -q 'https://b.test' "$work/o6"; then
    pass "FAHIMNI_PROBE_URLS is split and trimmed"
  else
    fail "FAHIMNI_PROBE_URLS was not parsed into both URLs"
  fi
else
  fail "FAHIMNI_PROBE_URLS run failed"
fi

# A7: usage errors exit 2.
if env PATH="$bindir:$PATH" FAHIMNI_PROBE_URLS=' , ' bash "$PROBE" --confirm-delay 0 >/dev/null 2>&1; then
  fail "no URLs should exit non-zero"
else
  rc=$?; if [ "$rc" = 2 ]; then pass "an empty URL list exits 2"; else fail "empty URL list exited $rc (want 2)"; fi
fi
if bash "$PROBE" --confirm-delay nope https://a.test >/dev/null 2>&1; then
  fail "a bad --confirm-delay should exit non-zero"
else
  rc=$?; if [ "$rc" = 2 ]; then pass "bad --confirm-delay exits 2"; else fail "bad delay exited $rc (want 2)"; fi
fi
if bash "$PROBE" --bogus https://a.test >/dev/null 2>&1; then fail "an unknown flag should exit non-zero"; else pass "unknown flag refused"; fi

# A8: an empty env value falls back to the built-in public hosts.
seq="$work/seq_defaults"
printf 'https://fahimni.me/ 200\nhttps://api.fahimni.me/up 200\nhttps://www.maryammath.com/ 200\n' > "$seq"
if env PATH="$bindir:$PATH" FAHIMNI_PROBE_URLS="" \
     STUB_CURL_SEQ="$seq" STUB_CURL_LOG="$work/l8" STUB_CURL_CNT="$work/c8" \
     bash "$PROBE" --no-alert --confirm-delay 0 >"$work/o8" 2>&1; then
  if grep -q 'fahimni.me' "$work/o8" && grep -q 'maryammath.com' "$work/o8"; then
    pass "an empty list falls back to the default hosts"
  else
    fail "the default hosts were not probed"
  fi
else
  fail "the default-host run failed"
fi

# A8b: a Cloudflare bot challenge is NOT an outage — no false alarm.
seq="$work/seq_chal"; printf 'https://chal.test 403*\n' > "$seq"
if probe "$seq" "$work/l8b" "$work/c8b" --confirm-delay 0 https://chal.test >"$work/o8b" 2>&1; then
  if grep -q 'UP' "$work/o8b" && [ "$(posts "$work/l8b")" = 0 ]; then
    pass "a Cloudflare challenge counts as up (no false alert)"
  else
    fail "a Cloudflare challenge was mishandled"
  fi
else
  fail "a challenged endpoint should still exit 0"
fi

# A8c: send a browser UA by default (datacenter-IP WAF challenges) + overridable.
# shellcheck disable=SC2016  # literal $probe_ua, we grep the source text
if grep -q 'FAHIMNI_PROBE_UA' "$PROBE" && grep -q -- '-A "\$probe_ua"' "$PROBE"; then
  pass "the probe sends a browser User-Agent (overridable via FAHIMNI_PROBE_UA)"
else
  fail "the probe does not set a User-Agent"
fi

# ── B. external probe workflow wiring ────────────────────────────────────────
printf '\n-- B external GitHub Actions probe\n'
if [ -f "$WORKFLOW" ]; then pass "workflow present"; else fail "workflow missing: $WORKFLOW"; fi
if grep -qE "^ +- cron: '\*/5 \* \* \* \*'" "$WORKFLOW"; then pass "runs on a */5 schedule"; else fail "no */5 schedule"; fi
if grep -q 'workflow_dispatch:' "$WORKFLOW"; then pass "can be run manually"; else fail "no workflow_dispatch"; fi
if grep -q 'deploy/scripts/uptime-probe.sh' "$WORKFLOW"; then pass "runs the repo probe script"; else fail "workflow does not call the probe script"; fi
if grep -q 'secrets.FAHIMNI_ALERT_NTFY_URL' "$WORKFLOW"; then pass "ntfy topic comes from a secret"; else fail "ntfy secret not wired"; fi
if grep -qE 'fahimni\.me|maryammath\.com' "$WORKFLOW"; then pass "probes the real public hosts"; else fail "no real hostnames probed"; fi

# ── C. installer stages the edge on a stable path ────────────────────────────
printf '\n-- C fresh-install stages the edge on a stable path\n'
# shellcheck disable=SC2016  # literal $, we grep the installer source
if grep -q 'EDGE_DIR="${FAHIMNI_EDGE_DIR:-/opt/fahimni/edge}"' "$INSTALLER"; then
  pass "installer defaults EDGE_DIR to /opt/fahimni/edge"
else
  fail "installer has no stable EDGE_DIR variable"
fi
# shellcheck disable=SC2016
if grep -q 'printf .FAHIMNI_CADDYFILE=%s/fahimni-standalone.caddy' "$INSTALLER"; then
  pass "caddy.env pins FAHIMNI_CADDYFILE to EDGE_DIR"
else
  fail "caddy.env does not pin FAHIMNI_CADDYFILE"
fi
if grep -q 'stage_edge' "$INSTALLER" && grep -q 'install -m 644 ' "$INSTALLER"; then
  pass "stage_edge copies the edge files into EDGE_DIR"
else
  fail "no stage_edge step"
fi
# shellcheck disable=SC2016
if grep -q 'cd "\$EDGE_DIR" && docker compose -p "\$EDGE_PROJECT"' "$INSTALLER"; then
  pass "setup_caddy runs from EDGE_DIR (not the release)"
else
  fail "setup_caddy does not run from EDGE_DIR"
fi
if grep -q -- '--edge-dir' "$INSTALLER"; then pass "--edge-dir flag exists"; else fail "no --edge-dir flag"; fi
if grep -q 'fahimni-standalone.caddy' "$CADDY_ENV_EXAMPLE" && grep -q 'FAHIMNI_CADDYFILE' "$CADDY_ENV_EXAMPLE"; then
  pass "caddy.env.example documents FAHIMNI_CADDYFILE"
else
  fail "caddy.env.example does not document FAHIMNI_CADDYFILE"
fi
if grep -q 'create_host_path: false' "$EDGE_COMPOSE"; then
  pass "edge refuses a missing Caddyfile (create_host_path: false)"
else
  fail "edge would silently create a directory for a missing Caddyfile"
fi

# ── D. docker-gc never prunes a mounted release (functional) ─────────────────
printf '\n-- D docker-gc keeps a release a container mounts\n'
guard_src="$(sed -n '/^container_uses_path() {/,/^}/p' "$GC")"
if [ -n "$guard_src" ]; then
  pass "container_uses_path is defined"
else
  fail "container_uses_path is missing from docker-gc.sh"
fi
# shellcheck disable=SC2016  # literal $d, we grep the source text
if grep -q 'container_uses_path "\$d"' "$GC"; then
  pass "the release removal loop consults the guard"
else
  fail "the release removal loop does not consult the guard"
fi
# Functional: stub docker so container c1 mounts a path inside releases/aaa.
mkdir -p "$work/dbin"
cat > "$work/dbin/docker" <<'DOCK'
#!/usr/bin/env bash
case "$1" in
  ps) printf 'c1\nc2\n' ; exit 0 ;;
  inspect) case "$4" in
             c1) printf '/opt/fahimni/production/releases/aaa/deploy/caddy/x.caddy\n' ;;
             c2) printf '/var/lib/docker/volumes/app/_data\n' ;;
           esac
           exit 0 ;;
esac
exit 1
DOCK
chmod +x "$work/dbin/docker"
if [ -n "$guard_src" ]; then
  set +e
  out="$(PATH="$work/dbin:$PATH" bash -c "
    source /dev/stdin <<'FN'
$guard_src
FN
    container_uses_path /opt/fahimni/production/releases/aaa && echo MOUNTED
    container_uses_path /opt/fahimni/production/releases/bbb && echo UNUSED-KEEPT || echo UNUSED-REMOVABLE
  " 2>&1)"
  rc=$?
  set -e
  if printf '%s' "$out" | grep -q 'MOUNTED'; then
    pass "a mounted release is detected (kept)"
  else
    fail "a mounted release was not detected: $out"
  fi
  if printf '%s' "$out" | grep -q 'UNUSED-REMOVABLE'; then
    pass "an unmounted release is removable"
  else
    fail "an unmounted release was wrongly kept: $out"
  fi
fi

printf '\n'
if [ "$failures" -eq 0 ]; then
  echo "✅ all outage-prevention tests passed"
else
  echo "❌ $failures outage-prevention test(s) failed" >&2
fi
exit "$(( failures > 0 ? 1 : 0 ))"
