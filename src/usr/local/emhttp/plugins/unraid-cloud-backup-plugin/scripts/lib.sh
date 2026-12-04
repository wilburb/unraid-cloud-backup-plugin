#!/bin/bash
# Shared helpers. Source this file; do not execute it.
# shellcheck shell=bash disable=SC2034

PLUGIN="unraid-cloud-backup-plugin"
# Everything is overridable so tests can point at a temp dir, and so the
# scripts work when run from a plain checkout (not only when installed).
CB_PLUGIN_DIR="${CB_PLUGIN_DIR:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
CB_CONFIG_DIR="${CB_CONFIG_DIR:-/boot/config/plugins/$PLUGIN}"
CB_TMP_DIR="${CB_TMP_DIR:-/tmp/$PLUGIN}"
CB_USER_ROOT="${CB_USER_ROOT:-/mnt/user}"
CB_VAR_INI="${CB_VAR_INI:-/var/local/emhttp/var.ini}"

CB_NOTIFY="${CB_NOTIFY:-/usr/local/emhttp/webGui/scripts/notify}"

# cb_notify LEVEL SUBJECT TEXT: Unraid notification. LEVEL is normal, warning, or alert.
cb_notify() {
  [[ -x "$CB_NOTIFY" ]] || return 0
  "$CB_NOTIFY" -e "Cloud Backup" -s "$2" -d "$3" -i "$1" -l "/Settings/UCB" >/dev/null 2>&1 || true
}

cb_log() {
  printf '%s %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$*" >&2
}

cb_die() {
  cb_log "ERROR: $*"
  exit 1
}

# True when the array is started and its filesystems are mounted
# (shares under /mnt/user are available).
cb_array_started() {
  [[ -r "$CB_VAR_INI" ]] || return 1
  grep -q '^mdState="STARTED"' "$CB_VAR_INI" && grep -q '^fsState="Started"' "$CB_VAR_INI"
}

# Resolve a share name to its path. Refuses empty names and anything that
# could escape the user-share root, so "" can never mean /mnt/user itself.
cb_share_path() {
  local name="${1:-}"
  if [[ -z "$name" || "$name" == "." || "$name" == ".." || "$name" == */* ]]; then
    return 1
  fi
  printf '%s/%s\n' "$CB_USER_ROOT" "$name"
}

# Escape a string for use inside JSON double quotes. Fails on control
# characters other than tab, which a share name should never contain.
cb_json_escape() {
  local s="${1-}"
  s="${s//\\/\\\\}"
  s="${s//\"/\\\"}"
  s="${s//$'\t'/\\t}"
  if [[ "$s" == *[[:cntrl:]]* ]]; then
    return 1
  fi
  printf '%s' "$s"
}

# Seconds since the epoch as an ISO 8601 UTC timestamp.
cb_iso_time() {
  date -u -d "@$1" +%Y-%m-%dT%H:%M:%SZ
}
