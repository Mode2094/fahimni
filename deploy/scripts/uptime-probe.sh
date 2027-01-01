#!/usr/bin/env bash
# =============================================================================
#  fahimni-uptime-probe — probe public endpoints and alert when one is DOWN.
#
#  WHY: the 2026-12-30 outage (Cloudflare 522) went unnoticed for ~7.5 hours
#  because nothing watched the site from OUTSIDE the server. This probe is the
#  missing alarm. It is deliberately tiny and dependency-free (curl + bash) so
#  it can run in two places:
#
#    • OFF-HOST (GitHub Actions schedule) — survives a full host/network/edge
#      outage, which is exactly when an on-host watchdog stays silent.
#    • ON-HOST (cron, every minute) — detects the edge/522 class in ~1 minute.
#
#  A probe is UP when curl returns 2xx/3xx. It also counts a Cloudflare bot
#  challenge (403 + `cf-mitigated: challenge`) as UP: the edge answered, so the
#  site is NOT in the 522 state — paging on a WAF challenge would be a false
#  alarm (Cloudflare challenges datacenter IPs such as GitHub's runners). The
#  origin itself is proven by the on-host cron, which is never challenged.
#
#  On failure it re-checks once after --confirm-delay seconds (a single blip
#  never alerts), then publishes an urgent alert to ntfy.sh. With --state-file
#  it alerts only on the up→down transition and sends a RECOVERED notice on the
#  way back, so a 1-minute cron does not spam.
#
#  Exit: 0 = all up (or recovered on re-check); 1 = at least one still down.
#
#  Env (flags win):
#    FAHIMNI_ALERT_NTFY_URL   e.g. https://ntfy.sh/<secret-topic>
#    FAHIMNI_PROBE_URLS       comma-separated URLs (used when no URL args)
#    FAHIMNI_PROBE_TIMEOUT    per-request timeout in seconds
#    FAHIMNI_PROBE_UA         User-Agent (a browser UA avoids WAF challenges)
# =============================================================================
set -Eeuo pipefail

DEFAULT_URLS="https://fahimni.me/,https://api.fahimni.me/up,https://www.maryammath.com/"
DEFAULT_UA='Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36'

ntfy_url="${FAHIMNI_ALERT_NTFY_URL:-}"
state_file=""
confirm_delay=8
timeout="${FAHIMNI_PROBE_TIMEOUT:-15}"
# A browser UA by default: Cloudflare's bot management challenges curl's own UA
# from datacenter IPs (broken off-host probe), but lets an ordinary browser UA
# through to the origin (so a real 522 is seen, not a 403 challenge).
probe_ua="${FAHIMNI_PROBE_UA:-$DEFAULT_UA}"
force_alert=0
no_alert=0
urls=()

usage() {
  cat <<'EOF'
Usage: uptime-probe.sh [options] [URL ...]

  --ntfy-url URL        ntfy publish URL (else FAHIMNI_ALERT_NTFY_URL)
  --state-file PATH     remember down/recovered state (empty = stateless)
  --confirm-delay SEC   re-check delay before alerting (default 8; 0 = off)
  --timeout SEC         per-request timeout (default 15)
  --force-alert         publish even if a previous down is already recorded
  --no-alert            never publish (print only) — for tests/dry runs
  -h | --help

Env: FAHIMNI_ALERT_NTFY_URL, FAHIMNI_PROBE_URLS, FAHIMNI_PROBE_TIMEOUT, FAHIMNI_PROBE_UA
EOF
}

while [ $# -gt 0 ]; do
  case "$1" in
    --ntfy-url)      ntfy_url="${2:?}"; shift 2 ;;
    --state-file)    state_file="${2:-}"; shift 2 ;;
    --confirm-delay) confirm_delay="${2:?}"; shift 2 ;;
    --timeout)       timeout="${2:?}"; shift 2 ;;
    --force-alert)   force_alert=1; shift ;;
    --no-alert)      no_alert=1; shift ;;
    -h|--help)       usage; exit 0 ;;
    -*)              printf 'unknown argument: %s\n' "$1" >&2; usage >&2; exit 2 ;;
    *)               urls+=("$1"); shift ;;
  esac
done

case "$confirm_delay" in ''|*[!0-9]*) printf 'invalid --confirm-delay: %s\n' "$confirm_delay" >&2; exit 2 ;; esac
case "$timeout"       in ''|*[!0-9]*) printf 'invalid --timeout: %s\n' "$timeout" >&2; exit 2 ;; esac

if [ "${#urls[@]}" -eq 0 ]; then
  raw="${FAHIMNI_PROBE_URLS:-$DEFAULT_URLS}"
  urls=()
  IFS=',' read -r -a urls <<< "$raw" || true
fi
# Trim whitespace and drop empties.
clean=()
if [ "${#urls[@]}" -gt 0 ]; then
  for u in "${urls[@]}"; do
    u="${u#"${u%%[![:space:]]*}"}"   # lstrip
    u="${u%"${u##*[![:space:]]}"}"   # rstrip
    [ -n "$u" ] && clean+=("$u")
  done
fi
if [ "${#clean[@]}" -gt 0 ]; then urls=("${clean[@]}"); else urls=(); fi
[ "${#urls[@]}" -gt 0 ] || { printf 'no probe URLs given\n' >&2; exit 2; }

PROBE_CODE=""
# probe_up <url> -> 0 when the endpoint answers. Sets PROBE_CODE to the observed
# status: the numeric code, 000 when unreachable, or e.g. 403* when Cloudflare
# answered a 403 with a bot challenge (also 0 = up).
probe_up() {
  local url="$1" hdr code rc=1
  hdr="$(mktemp "${TMPDIR:-/tmp}/fahimni-probe.XXXXXX" 2>/dev/null || true)"
  local args=(-sS -o /dev/null -w '%{http_code}' --max-time "$timeout" -L
    -A "$probe_ua"
    -H 'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'
    -H 'Accept-Language: en-US,en;q=0.9'
    -H 'Upgrade-Insecure-Requests: 1')
  [ -n "$hdr" ] && args+=(-D "$hdr")
  args+=("$url")
  code="$(curl "${args[@]}" 2>/dev/null)" || code=""
  [ -n "$code" ] || code=000
  PROBE_CODE="$code"
  case "$code" in
    2??|3??) rc=0 ;;
    *)
      if [ -n "$hdr" ] && [ "$code" = 403 ] \
         && grep -qi '^cf-mitigated:[[:space:]]*challenge' "$hdr" 2>/dev/null; then
        PROBE_CODE="${code}*"; rc=0   # bot challenge: edge is up, not a 522
      fi
      ;;
  esac
  [ -n "$hdr" ] && rm -f "$hdr" 2>/dev/null
  return "$rc"
}

is_down_state() { [ -n "$state_file" ] && [ -f "$state_file" ]; }
mark_down()     { if [ -n "$state_file" ]; then mkdir -p "$(dirname "$state_file")" 2>/dev/null || true; date -u +%s > "$state_file" 2>/dev/null || true; fi; }
clear_down()    { [ -n "$state_file" ] && rm -f "$state_file"; return 0; }

publish() { # publish <title> <priority> <body>
  local title="$1" priority="$2" body="$3"
  if [ "$no_alert" -eq 1 ] || [ -z "$ntfy_url" ]; then
    printf '[alert-not-sent] %s (priority=%s)\n%s\n' "$title" "$priority" "$body"
    return 0
  fi
  curl -sS --max-time "$timeout" -X POST "$ntfy_url" \
    -H "Title: $title" \
    -H "Priority: $priority" \
    -H 'Tags: rotating_light' \
    --data-binary "$body" >/dev/null \
    || printf 'WARN: could not publish the alert to ntfy\n' >&2
}

now() { date -u +%Y-%m-%dT%H:%M:%SZ; }

printf 'fahimni uptime probe — %s\n' "$(now)"

failed=()
for u in "${urls[@]}"; do
  if probe_up "$u"; then
    printf '  UP    %-4s %s\n' "$PROBE_CODE" "$u"
  else
    printf '  DOWN  %-4s %s\n' "$PROBE_CODE" "$u"
    failed+=("$u|$PROBE_CODE")
  fi
done

if [ "${#failed[@]}" -eq 0 ]; then
  if is_down_state; then
    clear_down
    publish 'Fahimni RECOVERED' default "All probed endpoints answer again. Checked: $(now)"
    printf 'recovery notice sent\n'
  fi
  printf 'result: all endpoints up\n'
  exit 0
fi

# Confirm before alerting so a single blip never pages anyone.
if [ "$confirm_delay" -gt 0 ]; then
  printf 're-checking %d endpoint(s) in %ss\n' "${#failed[@]}" "$confirm_delay"
  sleep "$confirm_delay"
fi
still=()
for f in "${failed[@]}"; do
  u="${f%%|*}"
  if ! probe_up "$u"; then still+=("$u|$PROBE_CODE"); fi
done

if [ "${#still[@]}" -eq 0 ]; then
  printf 'result: recovered on re-check — no alert\n'
  exit 0
fi

if [ "$force_alert" -eq 0 ] && is_down_state; then
  printf 'result: still down; already alerted (state file present) — repeat suppressed\n'
  exit 1
fi
mark_down

body="$(
  printf 'Endpoint(s) not answering (confirmed after a %ss re-check):\n' "$confirm_delay"
  for f in "${still[@]}"; do printf '  • %s  ->  HTTP %s\n' "${f%%|*}" "${f##*|}"; done
  printf '\nChecked: %s\n' "$(now)"
  printf 'Probe host: %s\n' "$(hostname 2>/dev/null || echo unknown)"
  printf 'If this probe runs off-host it also fires when the whole server is down.\n'
)"

publish 'Fahimni DOWN' urgent "$body"
printf 'result: DOWN (%d endpoint(s)) — alert published\n' "${#still[@]}"
exit 1
