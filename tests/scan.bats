#!/usr/bin/env bats

PLUG="$BATS_TEST_DIRNAME/../src/usr/local/emhttp/plugins/unraid-cloud-backup-plugin"

setup() {
  export CB_TMP_DIR="$BATS_TEST_TMPDIR/tmp"
  export CB_VAR_INI="$BATS_TEST_TMPDIR/var.ini" # absent: array check is skipped
  ROOT="$BATS_TEST_TMPDIR/user"
  bash "$BATS_TEST_DIRNAME/fixtures/make-tree.sh" "$ROOT"
  OUT="$BATS_TEST_TMPDIR/scan.json"
}

scan() {
  "$PLUG/scripts/scan.sh" --root "$ROOT" --output "$OUT" "$@"
}

q() {
  jq -r "$1" "$OUT"
}

@test "scans every share except the default exclusions" {
  scan
  [ "$(q '[.shares[].name] | join(",")')" = "empty,ha-backups,home videos,photos" ]
  [ "$(q '.root')" = "$ROOT" ]
  [ "$(q '.rolling_days')" = "35" ]
}

@test "counts bytes, files, small files, and recent changes" {
  scan
  [ "$(q '.shares[] | select(.name=="photos") | .bytes')" = "2111488" ]
  [ "$(q '.shares[] | select(.name=="photos") | .files')" = "7" ]
  [ "$(q '.shares[] | select(.name=="photos") | .small_files')" = "6" ]
  [ "$(q '.shares[] | select(.name=="photos") | .changed_30d_files')" = "1" ]
  [ "$(q '.shares[] | select(.name=="photos") | .changed_30d_bytes')" = "4096" ]
  [[ "$(q '.shares[] | select(.name=="photos") | .newest_mtime')" =~ ^20[0-9]{2}-[0-9]{2}-[0-9]{2}T[0-9:]{8}Z$ ]]
}

@test "rolling window counts files newer than --rolling-days" {
  scan
  [ "$(q '.shares[] | select(.name=="ha-backups") | .rolling_window_files')" = "2" ]
  [ "$(q '.shares[] | select(.name=="ha-backups") | .rolling_window_bytes')" = "2097152" ]
  scan --rolling-days 60
  [ "$(q '.shares[] | select(.name=="ha-backups") | .rolling_window_files')" = "3" ]
  scan --rolling-days 5
  [ "$(q '.shares[] | select(.name=="ha-backups") | .rolling_window_files')" = "1" ]
}

@test "share names with spaces work" {
  scan "home videos"
  [ "$(q '.shares | length')" = "1" ]
  [ "$(q '.shares[0].name')" = "home videos" ]
  [ "$(q '.shares[0].bytes')" = "3145728" ]
}

@test "an empty share reports zeros and a null newest_mtime" {
  scan empty
  [ "$(q '.shares[0].files')" = "0" ]
  [ "$(q '.shares[0].bytes')" = "0" ]
  [ "$(q '.shares[0].newest_mtime')" = "null" ]
}

@test "empty arguments are ignored and never mean the whole root" {
  scan "" photos ""
  [ "$(q '[.shares[].name] | join(",")')" = "photos" ]
  # Only empty arguments: same as no arguments, exclusions still apply.
  scan ""
  [ "$(q '[.shares[].name] | join(",")')" = "empty,ha-backups,home videos,photos" ]
}

@test "an excluded share can still be scanned by naming it" {
  scan appdata
  [ "$(q '.shares[0].name')" = "appdata" ]
  [ "$(q '.shares[0].files')" = "1" ]
}

@test "--exclude replaces the exclusion list" {
  scan --exclude "photos empty"
  [ "$(q '[.shares[].name] | join(",")')" = "appdata,ha-backups,home videos,system" ]
}

@test "missing shares and path tricks are skipped, not fatal" {
  run scan photos nosuchshare ../etc
  [ "$status" -eq 0 ]
  [ "$(q '[.shares[].name] | join(",")')" = "photos" ]
}

@test "share names with quotes produce valid JSON" {
  mkdir -p "$ROOT/we\"ird\\name"
  head -c 10 /dev/zero > "$ROOT/we\"ird\\name/f"
  scan
  [ "$(q '.shares[] | select(.files==1 and .bytes==10) | .name')" = 'we"ird\name' ]
}

@test "a missing root is an error" {
  run "$PLUG/scripts/scan.sh" --root "$BATS_TEST_TMPDIR/nope" --output "$OUT"
  [ "$status" -ne 0 ]
  [ ! -e "$OUT" ]
}

@test "refuses to scan when the array is stopped" {
  printf 'mdState="STOPPED"\nfsState="Stopped"\n' > "$CB_VAR_INI"
  run scan
  [ "$status" -ne 0 ]
  [[ "$output" == *"array is not started"* ]]
}

@test "writes progress and the default output file" {
  "$PLUG/scripts/scan.sh" --root "$ROOT"
  [ -s "$CB_TMP_DIR/scan-latest.json" ]
  [ "$(cat "$CB_TMP_DIR/scan.progress")" = "done 4/4" ]
}

@test "the scan does not change the scanned tree" {
  before="$(find "$ROOT" -printf '%p %s %T@\n' | sort | md5sum)"
  scan
  after="$(find "$ROOT" -printf '%p %s %T@\n' | sort | md5sum)"
  [ "$before" = "$after" ]
}

@test "cloud-backup-estimate prints the table" {
  export CB_CONFIG_DIR="$BATS_TEST_TMPDIR/config"
  run "$PLUG/scripts/cloud-backup-estimate" --root "$ROOT"
  echo "$output"
  [ "$status" -eq 0 ]
  [[ "$output" == *"home videos"* ]]
  [[ "$output" == *"TOTAL"* ]]
  # ha-backups is suggested as rolling, empty as skip
  [[ "$output" =~ ha-backups[^$'\n']*rolling ]]
  [[ "$output" =~ empty[^$'\n']*skip ]]

  run "$PLUG/scripts/cloud-backup-estimate" --no-scan
  [ "$status" -eq 0 ]
  [[ "$output" == *"photos"* ]]
}

@test "estimate.php --json and --plan" {
  scan
  export CB_CONFIG_DIR="$BATS_TEST_TMPDIR/config"
  run php "$PLUG/scripts/estimate.php" --json --plan photos=skip "$OUT"
  [ "$status" -eq 0 ]
  [ "$(jq -r '.rows[] | select(.name=="photos") | .plan' <<<"$output")" = "" ]
  [ "$(jq -r '.rows[] | select(.name=="photos") | .suggested_plan' <<<"$output")" = "archive" ]
}
