#!/bin/bash
# Upload the shares that have a backup plan. Add-only: this script never
# removes or changes anything in the cloud or in a share.
# shellcheck source-path=SCRIPTDIR
set -euo pipefail
export LC_ALL=C

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib.sh
source "$SCRIPT_DIR/lib.sh"

usage() {
  cat <<USAGE
Usage: run.sh [options]

Uploads every share that has a saved plan. Shares that only show a suggested
plan are not uploaded.

Options:
  --plan ID      Only run this plan (repeat for several). Default: every plan
                 that has a remote
  --share NAME   Only upload this share
  --dry-run      Upload nothing; report what would be uploaded
  --wait         If another run is active, wait for it instead of giving up
                 (used by the schedule)
  -h, --help     Show this help
USAGE
}

PLAN_ARGS=()
SHARE_ARGS=()
DRY=0
WAIT=0
while (($#)); do
  case "$1" in
    --plan) PLAN_ARGS+=(--plan "${2:?--plan needs a value}"); shift 2 ;;
    --share) SHARE_ARGS=(--share "${2:?--share needs a value}"); shift 2 ;;
    --dry-run) DRY=1; shift ;;
    --wait) WAIT=1; shift ;;
    --all) shift ;;
    -h | --help) usage; exit 0 ;;
    *) cb_die "unknown option: $1" ;;
  esac
done

PHP="${CB_PHP:-php}"
RCLONE="${CB_RCLONE:-rclone}"
PACKED_DIR="_packed"
MIN_FREE_KB=51200 # logs live in RAM; stop before filling it

mkdir -p "$CB_TMP_DIR"

# One run at a time.
exec 8>"$CB_TMP_DIR/run.lock"
if ((WAIT)); then
  flock -w 43200 8 || cb_die "gave up waiting for the other backup run"
else
  flock -n 8 || cb_die "another backup run is in progress"
fi

TS="$(date -u +%Y%m%dT%H%M%SZ)"
START="$(date +%s)"
STATE="$CB_TMP_DIR/run.state"
# Two runs can start within one second, so file names also carry the process id.
RUN_ID="$TS-$$"
RESULTS="$CB_TMP_DIR/run-$RUN_ID.results"
TOTAL=0
CHILD=""
STOP=0
FINISHED=0 # read by the EXIT trap

# Logs older than a week are dropped from RAM.
find "$CB_TMP_DIR" -maxdepth 1 -type f -name 'run-*' -mtime +7 -exec rm -f {} + 2>/dev/null || true
: >"$RESULTS"

# write_state STATE [INDEX SHARE PLAN LOG]: what the web interface shows.
write_state() {
  printf 'state=%s\npid=%s\ndry_run=%s\nstarted=%s\ntotal=%s\nindex=%s\nshare=%s\nplan=%s\nlog=%s\n' \
    "$1" "$$" "$DRY" "$START" "$TOTAL" "${2:-0}" "${3:-}" "${4:-}" "${5:-}" >"$STATE.tmp"
  mv -f "$STATE.tmp" "$STATE"
}

# finish STATUS [MESSAGE]: record the run, notify, and leave.
finish() {
  local status="$1" message="${2:-}" out level summary subject
  FINISHED=1
  out="$("$PHP" "$SCRIPT_DIR/runner.php" finish --start "$START" --status "$status" --dry "$DRY" \
    --results "$RESULTS" --message "$message")" || out=$'alert\nThe run could not be recorded.'
  level="${out%%$'\n'*}"
  summary="${out#*$'\n'}"
  write_state "done"
  cb_log "$level: $summary"
  if ((DRY == 0)); then
    case "$level" in
      normal) subject="Backup finished" ;;
      warning) subject="Backup finished with warnings" ;;
      *) subject="Backup did not finish" ;;
    esac
    cb_notify "$level" "$subject" "$summary"
  fi
  if [[ "$status" == "interrupted" ]]; then exit 130; fi
  if [[ "$level" == "alert" ]]; then exit 1; fi
  exit 0
}

# shellcheck disable=SC2329 # called from the signal trap
stop_child() {
  if [[ -n "$CHILD" ]]; then
    pkill -TERM -P "$CHILD" 2>/dev/null || true
    kill -TERM "$CHILD" 2>/dev/null || true
  fi
}

# shellcheck disable=SC2329 # called from the signal trap
on_signal() {
  STOP=1
  stop_child
}
trap on_signal TERM INT HUP
trap 'if ((FINISHED == 0)); then write_state "done"; fi' EXIT

# Run a command in the background and wait for it, so that a stop signal is
# handled at once instead of after the command ends.
run_child() {
  local rc=0
  "$@" &
  CHILD=$!
  while :; do
    rc=0
    wait "$CHILD" || rc=$?
    kill -0 "$CHILD" 2>/dev/null || break
  done
  CHILD=""
  return "$rc"
}

write_state running

# ---- pre-flight checks ------------------------------------------------------

if [[ -e "$CB_VAR_INI" ]] && ! cb_array_started; then
  finish failed "The array is not started."
fi
if ! command -v "$RCLONE" >/dev/null 2>&1; then
  finish failed "rclone is not installed."
fi
free_kb="$(df -Pk "$CB_TMP_DIR" | awk 'NR == 2 { print $4 }')"
if [[ "$free_kb" =~ ^[0-9]+$ ]] && ((free_kb < MIN_FREE_KB)); then
  finish failed "Less than 50 MiB is free in /tmp, where the logs are kept."
fi

mapfile -t cfg < <("$PHP" "$SCRIPT_DIR/runner.php" settings 2>/dev/null || true)
if ((${#cfg[@]} != 4)); then
  finish failed "The plugin settings could not be read."
fi
RCLONE_CONFIG="${cfg[0]}"
BWLIMIT="${cfg[1]}"
TRANSFERS="${cfg[2]}"
CHECKERS="${cfg[3]}"
if [[ -z "$RCLONE_CONFIG" || ! -r "$RCLONE_CONFIG" ]]; then
  finish failed "The rclone config file was not found. Set its path on the Remotes and Schedule tab."
fi

if ! jobs_out="$("$PHP" "$SCRIPT_DIR/runner.php" jobs --dir "$CB_TMP_DIR" "${PLAN_ARGS[@]}" "${SHARE_ARGS[@]}" 2>"$CB_TMP_DIR/run-$RUN_ID.err")"; then
  finish failed "$(head -n 1 "$CB_TMP_DIR/run-$RUN_ID.err")"
fi
jobs=()
if [[ -n "$jobs_out" ]]; then
  mapfile -t jobs <<<"$jobs_out"
fi
TOTAL=${#jobs[@]}
if ((TOTAL == 0)); then
  if ((WAIT)); then
    # A scheduled plan with no shares: nothing to report.
    # shellcheck disable=SC2034 # read by the EXIT trap
    FINISHED=1
    write_state "done"
    exit 0
  fi
  finish failed "No share is assigned to the chosen plan. Choose plans on the Shares and Plans tab and save."
fi

remotes="$("$RCLONE" --config "$RCLONE_CONFIG" listremotes 2>/dev/null || true)"
for job in "${jobs[@]}"; do
  IFS=$'\t' read -r _ _ remote _ <<<"$job"
  if ! grep -qxF -- "$remote:" <<<"$remotes"; then
    finish failed "Remote \"$remote\" is not in the rclone config."
  fi
done

# ---- jobs ---------------------------------------------------------------------

common_flags() {
  FLAGS=(--use-json-log --log-level INFO --log-file "$1" --stats 60s --stats-log-level NOTICE)
  if [[ "$BWLIMIT" != "-" ]]; then FLAGS+=(--bwlimit "$BWLIMIT"); fi
}

# Add-only upload of a share's files.
run_copy() {
  local src="$1" remote="$2" share="$3" immutable="$4" max_age="$5" excludes="$6" log="$7"
  common_flags "$log"
  local args=(copy "$src" "$remote:$share" --transfers "$TRANSFERS" --checkers "$CHECKERS" --fast-list "${FLAGS[@]}")
  if ((DRY)); then args+=(--dry-run); fi
  if [[ "$immutable" == "1" ]]; then args+=(--immutable); fi
  if ((max_age > 0)); then args+=(--max-age "${max_age}d"); fi
  if [[ "$excludes" != "-" ]]; then args+=(--exclude-from "$excludes"); fi
  run_child "$RCLONE" --config "$RCLONE_CONFIG" "${args[@]}"
}

# Stream one tar archive of the share to the remote. Nothing is written locally.
# shellcheck disable=SC2329 # called through run_child
pack_stream() {
  local share="$1" dest="$2" excludes="$3" log="$4" st
  set +e
  common_flags "$log"
  local tar_args=(-cf - -C "$CB_USER_ROOT")
  if [[ "$excludes" != "-" ]]; then tar_args+=(--exclude-from "$excludes"); fi
  tar "${tar_args[@]}" -- "$share" 2>"$log.tar" | "$RCLONE" --config "$RCLONE_CONFIG" rcat "$dest" "${FLAGS[@]}"
  st=("${PIPESTATUS[@]}")
  printf '%s %s\n' "${st[0]}" "${st[1]}" >"$log.rc"
}

n=0
for job in "${jobs[@]}"; do
  if ((STOP)); then break; fi
  IFS=$'\t' read -r plan mode remote immutable max_age excludes share <<<"$job"
  n=$((n + 1))
  log="$CB_TMP_DIR/run-$RUN_ID.$n.log"
  rc=0
  bytes=0
  note="-"
  write_state running "$n" "$share" "$plan" "$log"
  cb_log "[$n/$TOTAL] $share ($plan, $mode)"

  if ! src="$(cb_share_path "$share")" || [[ ! -d "$src" ]]; then
    rc=3
    note="The share folder was not found. If the share was removed, press Save shares on the Shares and Plans tab to stop backing it up."
    log="-"
  elif [[ "$mode" == "packed" ]]; then
    if ((DRY)); then
      bytes="$({ find "$src" -type f -printf '%s\n' 2>/dev/null || true; } | awk '{ b += $1 } END { printf "%.0f", b }')"
      log="-"
    else
      run_child pack_stream "$share" "$remote:$PACKED_DIR/$share/$share-$TS.tar" "$excludes" "$log" || true
      tar_rc=1
      rclone_rc=1
      if [[ -r "$log.rc" ]]; then read -r tar_rc rclone_rc <"$log.rc"; fi
      if ((rclone_rc != 0)); then
        rc="$rclone_rc"
      elif ((tar_rc >= 2)); then
        rc=1
        note="tar reported errors, so the uploaded archive may be incomplete."
      elif ((tar_rc == 1)); then
        note="Some files changed while they were being packed."
      fi
    fi
  else
    run_copy "$src" "$remote" "$share" "$immutable" "$max_age" "$excludes" "$log" || rc=$?
  fi

  if ((STOP)); then note="Stopped before this share finished."; fi
  printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$plan" "$share" "$mode" "$rc" "$log" "$bytes" "$note" >>"$RESULTS"
done

if ((STOP)); then
  finish interrupted
fi
finish "done"
