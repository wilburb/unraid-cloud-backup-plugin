#!/bin/bash
# Measure each user share: size, file count, small files, and recent change.
# Writes JSON for the estimator. Read-only: it never modifies anything it scans.
# shellcheck source-path=SCRIPTDIR
set -euo pipefail
export LC_ALL=C

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib.sh
source "$SCRIPT_DIR/lib.sh"

usage() {
  cat <<USAGE
Usage: scan.sh [options] [share ...]

With no share names, scans every top-level folder under the root except the
excluded ones. Empty arguments are ignored.

Options:
  --root DIR          Folder that contains the shares (default: $CB_USER_ROOT)
  --exclude "A B C"   Share names to skip when scanning everything
                      (default: appdata system domains isos)
  --rolling-days N    Window for the rolling-tier footprint (default: 35)
  --output FILE       Where to write the JSON; "-" for stdout
                      (default: $CB_TMP_DIR/scan-latest.json)
  -h, --help          Show this help
USAGE
}

EXCLUDES="${CB_SCAN_EXCLUDES:-appdata system domains isos}"
ROLLING_DAYS=35
OUTPUT=""
shares=()

while (($#)); do
  case "$1" in
    --root) CB_USER_ROOT="${2:?--root needs a value}"; shift 2 ;;
    --exclude) EXCLUDES="${2-}"; shift 2 ;;
    --rolling-days) ROLLING_DAYS="${2:?--rolling-days needs a value}"; shift 2 ;;
    --output) OUTPUT="${2:?--output needs a value}"; shift 2 ;;
    -h | --help) usage; exit 0 ;;
    "") shift ;; # e.g. the User Scripts plugin passes "" for an empty argument box
    -*) cb_die "unknown option: $1" ;;
    *) shares+=("$1"); shift ;;
  esac
done

[[ "$ROLLING_DAYS" =~ ^[0-9]+$ ]] || cb_die "--rolling-days must be a whole number"
CB_USER_ROOT="${CB_USER_ROOT%/}"
[[ -n "$CB_USER_ROOT" && -d "$CB_USER_ROOT" ]] || cb_die "share root not found: $CB_USER_ROOT"
if [[ -e "$CB_VAR_INI" ]] && ! cb_array_started; then
  cb_die "the array is not started; nothing to scan"
fi

if ((${#shares[@]} == 0)); then
  read -ra excluded <<<"$EXCLUDES"
  shopt -s nullglob
  for dir in "$CB_USER_ROOT"/*/; do
    name="${dir%/}"
    name="${name##*/}"
    skip=0
    for x in "${excluded[@]}"; do
      if [[ "$name" == "$x" ]]; then skip=1; fi
    done
    if ((skip == 0)); then shares+=("$name"); fi
  done
  shopt -u nullglob
fi

mkdir -p "$CB_TMP_DIR"

# One scan at a time. The pid lets the web interface tell a running scan from a dead one.
exec 9>"$CB_TMP_DIR/scan.lock"
if command -v flock >/dev/null 2>&1; then
  flock -n 9 || cb_die "another scan is already running"
fi
printf '%s\n' "$$" >"$CB_TMP_DIR/scan.pid"
PROGRESS="$CB_TMP_DIR/scan.progress"
NOW="$(date +%s)"

# Prints one JSON object for a share, or returns 1 if it cannot be scanned.
scan_share() {
  local name="$1" path jname stats t0 t1 secs newest
  path="$(cb_share_path "$name")" || { cb_log "skipping invalid share name: '$name'"; return 1; }
  [[ -d "$path" ]] || { cb_log "skipping missing share: $name"; return 1; }
  jname="$(cb_json_escape "$name")" || { cb_log "skipping share with control characters in its name"; return 1; }

  t0="$EPOCHREALTIME"
  # One pass: "<size> <mtime>" per file. Unreadable folders are skipped, not fatal.
  stats="$({ find "$path" -type f -printf '%s %T@\n' 2>/dev/null || true; } | awk -v now="$NOW" -v rd="$ROLLING_DAYS" '
    BEGIN { c30 = now - 30 * 86400; cr = now - rd * 86400; b = 0; f = 0; s = 0; cb = 0; cf = 0; rb = 0; rf = 0; nm = 0 }
    {
      b += $1; f++
      if ($1 < 1048576) s++
      if ($2 >= c30) { cb += $1; cf++ }
      if ($2 >= cr) { rb += $1; rf++ }
      if ($2 > nm) nm = $2
    }
    END { printf "%.0f %.0f %.0f %.0f %.0f %.0f %.0f %d\n", b, f, s, cb, cf, rb, rf, int(nm) }')"
  t1="$EPOCHREALTIME"
  secs="$(awk -v a="$t0" -v b="$t1" 'BEGIN { printf "%.1f", b - a }')"

  local bytes files small c30b c30f rollb rollf nm
  read -r bytes files small c30b c30f rollb rollf nm <<<"$stats"
  if ((nm > 0)); then newest="\"$(cb_iso_time "$nm")\""; else newest="null"; fi

  printf '    {"name": "%s", "bytes": %s, "files": %s, "small_files": %s, ' "$jname" "$bytes" "$files" "$small"
  printf '"changed_30d_bytes": %s, "changed_30d_files": %s, ' "$c30b" "$c30f"
  printf '"rolling_window_bytes": %s, "rolling_window_files": %s, ' "$rollb" "$rollf"
  printf '"newest_mtime": %s, "scan_seconds": %s}' "$newest" "$secs"
}

entries=()
total=${#shares[@]}
i=0
for name in "${shares[@]}"; do
  i=$((i + 1))
  printf '%s/%s %s\n' "$i" "$total" "$name" >"$PROGRESS"
  if entry="$(scan_share "$name")"; then
    entries+=("$entry")
  fi
done

TMP_OUT="$CB_TMP_DIR/scan.$$.tmp"
{
  printf '{\n  "scanned_at": "%s",\n' "$(cb_iso_time "$NOW")"
  printf '  "root": "%s",\n' "$(cb_json_escape "$CB_USER_ROOT")"
  printf '  "rolling_days": %s,\n  "shares": [\n' "$ROLLING_DAYS"
  n=${#entries[@]}
  for ((k = 0; k < n; k++)); do
    if ((k < n - 1)); then printf '%s,\n' "${entries[k]}"; else printf '%s\n' "${entries[k]}"; fi
  done
  printf '  ]\n}\n'
} >"$TMP_OUT"

if [[ "$OUTPUT" == "-" ]]; then
  cat "$TMP_OUT"
  mv -f "$TMP_OUT" "$CB_TMP_DIR/scan-latest.json"
else
  mv -f "$TMP_OUT" "${OUTPUT:-$CB_TMP_DIR/scan-latest.json}"
fi
printf 'done %s/%s\n' "${#entries[@]}" "$total" >"$PROGRESS"
