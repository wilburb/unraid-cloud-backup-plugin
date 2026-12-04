#!/bin/bash
# Shared helpers. Source this file; do not execute it.
# shellcheck shell=bash disable=SC2034

PLUGIN="unraid-cloud-backup-plugin"
# Overridable so tests can point everything at a temp dir.
CB_PLUGIN_DIR="${CB_PLUGIN_DIR:-/usr/local/emhttp/plugins/$PLUGIN}"
CB_CONFIG_DIR="${CB_CONFIG_DIR:-/boot/config/plugins/$PLUGIN}"
CB_TMP_DIR="${CB_TMP_DIR:-/tmp/$PLUGIN}"
CB_USER_ROOT="${CB_USER_ROOT:-/mnt/user}"
CB_VAR_INI="${CB_VAR_INI:-/var/local/emhttp/var.ini}"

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
