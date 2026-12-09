#!/usr/bin/env bats
# The whole backup flow against fake buckets: an rclone alias over a temp
# folder, with crypt remotes on top, so nothing here needs the cloud.

PLUG="$BATS_TEST_DIRNAME/../src/usr/local/emhttp/plugins/unraid-cloud-backup-plugin"

setup() {
  command -v rclone >/dev/null 2>&1 || skip "rclone is not installed"
  T="$BATS_TEST_TMPDIR"
  export CB_TMP_DIR="$T/tmp" CB_CONFIG_DIR="$T/config" CB_USER_ROOT="$T/user"
  export CB_VAR_INI="$T/var.ini" CB_NOTIFY="$T/notify"
  mkdir -p "$CB_TMP_DIR" "$CB_CONFIG_DIR" "$T/bucket" \
    "$CB_USER_ROOT/photos/2020" "$CB_USER_ROOT/backups" "$CB_USER_ROOT/app" "$CB_USER_ROOT/unassigned"

  CONF="$T/rclone.conf"
  rclone --config "$CONF" config create bucket alias remote="$T/bucket" --non-interactive >/dev/null
  for name in enc:archive encroll:rolling; do
    rclone --config "$CONF" config create "${name%%:*}" crypt remote="bucket:${name##*:}" \
      filename_encryption=standard directory_name_encryption=true \
      password="first-test-password" password2="second-test-password" --obscure --non-interactive >/dev/null
  done

  printf 'first photo\n' >"$CB_USER_ROOT/photos/a.jpg"
  printf 'second photo\n' >"$CB_USER_ROOT/photos/2020/b.jpg"
  printf 'scratch\n' >"$CB_USER_ROOT/photos/junk.tmp"
  # Desktop clutter, skipped in every share by the default settings.
  printf 'clutter\n' >"$CB_USER_ROOT/photos/.DS_Store"
  printf 'clutter\n' >"$CB_USER_ROOT/photos/2020/._b.jpg"
  printf 'clutter\n' >"$CB_USER_ROOT/photos/2020/desktop.ini"
  printf 'new backup\n' >"$CB_USER_ROOT/backups/new.tar"
  printf 'old backup\n' >"$CB_USER_ROOT/backups/old.tar"
  touch -d '60 days ago' "$CB_USER_ROOT/backups/old.tar"
  printf 'setting: 1\n' >"$CB_USER_ROOT/app/config.yml"
  printf 'not for upload\n' >"$CB_USER_ROOT/unassigned/file.txt"

  printf '#!/bin/bash\nprintf "%%s\\n" "$*" >>"%s"\n' "$T/notify.log" >"$CB_NOTIFY"
  chmod +x "$CB_NOTIFY"

  write_plans enc
  cat >"$CB_CONFIG_DIR/shares.json" <<JSON
{"shares": {
  "photos": {"plan": "archive", "excludes": "*.tmp"},
  "backups": {"plan": "rolling", "excludes": ""},
  "app": {"plan": "pack", "excludes": ""}
}}
JSON
  printf '{"rclone_config": "%s"}\n' "$CONF" >"$CB_CONFIG_DIR/settings.json"
}

# write_plans ARCHIVE_REMOTE
write_plans() {
  cat >"$CB_CONFIG_DIR/plans.json" <<JSON
{
  "archive": {"name": "Archive", "remote": "$1", "class": "ARCHIVE", "mode": "copy", "schedule": "weekly",
              "cron": "", "immutable": true, "max_age_days": 0, "retention_days": 0},
  "rolling": {"name": "Rolling", "remote": "encroll", "class": "NEARLINE", "mode": "rolling", "schedule": "daily",
              "cron": "", "immutable": false, "max_age_days": 8, "retention_days": 35},
  "pack":    {"name": "Packed", "remote": "enc", "class": "ARCHIVE", "mode": "packed", "schedule": "monthly",
              "cron": "", "immutable": false, "max_age_days": 0, "retention_days": 0}
}
JSON
}

backup() {
  run "$PLUG/scripts/run.sh" "$@"
  echo "$output"
}

# Decrypted file list of a remote path; empty when the path does not exist.
remote_files() {
  rclone --config "$CONF" lsf -R --files-only "$1" 2>/dev/null | sort | paste -sd, -
}

last() {
  jq -r "$1" "$CB_TMP_DIR/run-latest.json"
}

@test "dry run uploads nothing and reports what would upload" {
  backup --dry-run --plan archive
  [ "$status" -eq 0 ]
  [ "$(remote_files enc:)" = "" ]
  [ "$(last '.dry_run')" = "true" ]
  [ "$(last '.status')" = "ok" ]
  [ "$(last '.files')" = "2" ]
  [ "$(last '.bytes')" = "25" ]
  [ ! -e "$CB_CONFIG_DIR/history.jsonl" ]
  [ ! -e "$T/notify.log" ]
}

@test "a run uploads the files, honours excludes, and a second run uploads nothing" {
  backup --plan archive
  [ "$status" -eq 0 ]
  [ "$(remote_files enc:photos)" = "2020/b.jpg,a.jpg" ]
  [ "$(last '.status')" = "ok" ]
  [ "$(last '.files')" = "2" ]
  [ "$(wc -l <"$CB_CONFIG_DIR/history.jsonl")" -eq 1 ]
  grep -q -- '-i normal' "$T/notify.log"
  # What is in the bucket is encrypted: no readable names.
  [ -z "$(find "$T/bucket" -name "*.jpg")" ]

  backup --plan archive
  [ "$status" -eq 0 ]
  [ "$(last '.files')" = "0" ]
  [ "$(last '.status')" = "ok" ]
  [ "$(wc -l <"$CB_CONFIG_DIR/history.jsonl")" -eq 2 ]
}

@test "a changed file is reported and the cloud copy is not overwritten" {
  backup --plan archive
  printf 'first photo, edited later\n' >"$CB_USER_ROOT/photos/a.jpg"
  backup --plan archive
  [ "$status" -eq 0 ]
  [ "$(last '.status')" = "warning" ]
  [ "$(last '.conflicts')" = "1" ]
  [ "$(last '.errors')" = "0" ]
  [ "$(rclone --config "$CONF" cat enc:photos/a.jpg)" = "first photo" ]
  grep -q -- '-i warning' "$T/notify.log"
}

@test "removing a local file never removes the cloud copy" {
  backup --plan archive
  command rm "$CB_USER_ROOT/photos/2020/b.jpg"
  backup --plan archive
  [ "$status" -eq 0 ]
  [ "$(remote_files enc:photos)" = "2020/b.jpg,a.jpg" ]
}

@test "a rolling plan uploads only recent files" {
  backup --plan rolling
  [ "$status" -eq 0 ]
  [ "$(remote_files encroll:backups)" = "new.tar" ]
}

@test "a packed plan uploads one archive that holds the folder" {
  backup --dry-run --plan pack
  [ "$status" -eq 0 ]
  [ "$(last '.files')" = "1" ]
  [ "$(last '.bytes')" = "11" ]
  [ "$(remote_files enc:)" = "" ]

  backup --plan pack
  [ "$status" -eq 0 ]
  [ "$(last '.status')" = "ok" ]
  archive="$(rclone --config "$CONF" lsf enc:_packed/app/)"
  [[ "$archive" =~ ^app-[0-9]{8}T[0-9]{6}Z\.tar$ ]]
  rclone --config "$CONF" cat "enc:_packed/app/$archive" | tar -tf - | grep -qx 'app/config.yml'
}

@test "running every plan uploads only shares with a saved plan" {
  backup
  [ "$status" -eq 0 ]
  [ "$(last '.shares | length')" = "3" ]
  [ "$(remote_files enc:photos)" = "2020/b.jpg,a.jpg" ]
  [ "$(remote_files encroll:backups)" = "new.tar" ]
  [ "$(remote_files enc:unassigned)" = "" ]
  [ "$(remote_files encroll:unassigned)" = "" ]
}

@test "--share limits the run to one share" {
  backup --share backups
  [ "$status" -eq 0 ]
  [ "$(last '.shares | length')" = "1" ]
  [ "$(remote_files enc:)" = "" ]
}

@test "a second run is refused while one holds the lock" {
  flock "$CB_TMP_DIR/run.lock" sleep 5 3>&- &
  sleep 0.5
  backup --plan archive
  [ "$status" -ne 0 ]
  [[ "$output" == *"another backup run"* ]]
  [ "$(remote_files enc:)" = "" ]
}

@test "a remote missing from the rclone config stops the run with an alert" {
  write_plans nowhere
  backup --plan archive
  [ "$status" -eq 1 ]
  [ "$(last '.status')" = "failed" ]
  [[ "$(last '.message')" == *"not in the rclone config"* ]]
  grep -q -- '-i alert' "$T/notify.log"
}

@test "nothing runs while the array is stopped" {
  printf 'mdState="STOPPED"\nfsState="Stopped"\n' >"$CB_VAR_INI"
  backup --plan archive
  [ "$status" -eq 1 ]
  [[ "$(last '.message')" == *"array is not started"* ]]
  [ "$(remote_files enc:)" = "" ]
}

@test "a missing share folder is an error for that share only" {
  printf '{"shares": {"photos": {"plan": "archive", "excludes": ""}, "gone": {"plan": "archive", "excludes": ""}}}\n' \
    >"$CB_CONFIG_DIR/shares.json"
  backup --plan archive
  [ "$status" -eq 0 ]
  [ "$(last '.status')" = "warning" ]
  [ "$(last '.shares[] | select(.share=="gone") | .ok')" = "false" ]
  [ "$(last '.shares[] | select(.share=="photos") | .ok')" = "true" ]
}

@test "a scheduled plan with no shares exits quietly" {
  printf '{"shares": {}}\n' >"$CB_CONFIG_DIR/shares.json"
  backup --wait --plan archive
  [ "$status" -eq 0 ]
  [ ! -e "$CB_CONFIG_DIR/history.jsonl" ]
  [ ! -e "$T/notify.log" ]
}

@test "the array-stop hook interrupts a run, which records itself" {
  head -c 3000000 /dev/urandom >"$CB_USER_ROOT/photos/big.bin"
  printf '{"rclone_config": "%s", "bwlimit": "100k"}\n' "$CONF" >"$CB_CONFIG_DIR/settings.json"
  "$PLUG/scripts/run.sh" --plan archive >/dev/null 2>&1 3>&- &
  runner=$!
  for _ in $(seq 1 50); do
    grep -qs '^index=1' "$CB_TMP_DIR/run.state" && break
    sleep 0.2
  done
  sleep 2
  run "$PLUG/event/stopping_svcs"
  [ "$status" -eq 0 ]
  rc=0
  wait "$runner" || rc=$?
  [ "$rc" -eq 130 ]
  [ "$(last '.status')" = "interrupted" ]
  grep -qx 'state=done' "$CB_TMP_DIR/run.state"
  grep -q -- '-i alert' "$T/notify.log"
}

@test "the cloud footprint counts what was uploaded and reports a remote it cannot read" {
  backup --plan archive
  run php "$PLUG/scripts/footprint.php"
  [ "$status" -eq 0 ]
  [ "$(jq -r '.remotes.enc.count' "$CB_TMP_DIR/footprint.json")" = "2" ]
  [ "$(jq -r '.remotes.enc.bytes' "$CB_TMP_DIR/footprint.json")" = "25" ]
  [ "$(jq -r '.remotes.enc.error' "$CB_TMP_DIR/footprint.json")" = "" ]
  # Nothing was uploaded to the rolling remote, so its folder does not exist yet.
  [ "$(jq -r '.remotes.encroll.error' "$CB_TMP_DIR/footprint.json")" != "" ]
  [ "$(cat "$CB_TMP_DIR/footprint.pid")" = "0" ]
}

@test "a finished run can be read back with the files that were left alone" {
  backup --plan archive
  printf 'first photo, edited later\n' >"$CB_USER_ROOT/photos/a.jpg"
  backup --plan archive
  log="$(jq -r '.shares[0].log' "$CB_TMP_DIR/run-latest.json")"
  [[ "$log" =~ ^run-[0-9TZ]+-[0-9]+\.1\.log$ ]]
  run php -r 'require $argv[1] . "/include/Runner.php"; foreach (UcbRunner::problems($argv[2])["lines"] as $l) { echo $l["object"], "|", $l["msg"], "\n"; }' \
    "$PLUG" "$log"
  echo "$output"
  [ "${#lines[@]}" -eq 1 ]
  [[ "$output" == "a.jpg|"*"immutable file modified" ]]
}

# api QUERY: call a web action the way the interface does; the reply goes to $T/api.json.
api() {
  php -r 'require $argv[1] . "/include/Api.php"; parse_str($argv[2], $post); echo json_encode(UcbApi::handle($post)), "\n";' \
    "$PLUG" "$1" >"$T/api.json" 2>/dev/null
}

reply() {
  jq -r "$1" "$T/api.json"
}

wait_for_download() {
  for _ in $(seq 1 100); do
    [ "$(cat "$CB_TMP_DIR/download.rc" 2>/dev/null)" != "running" ] && return 0
    sleep 0.1
  done
  return 1
}

@test "the restore tab lists the cloud copy" {
  backup --plan archive
  api 'action=browse&remote=enc&path=photos'
  [ "$(reply '.ok')" = "true" ]
  [ "$(reply '[.entries[] | .name + (if .dir then "/" else "" end)] | join(",")')" = "2020/,a.jpg" ]
  [ "$(reply '.entries[1].size')" = "12" ]
  # The fake bucket is not Google Cloud Storage, so no version history is offered.
  [ "$(reply '.versions')" = "false" ]

  api 'action=browse&remote=enc&path=photos/never-uploaded'
  [ "$(reply '.ok')" = "true" ]
  [ "$(reply '.entries | length')" = "0" ]
  api 'action=browse&remote=bucket&path='
  [ "$(reply '.ok')" = "false" ]
  api 'action=browse&remote=enc&path=photos/../..'
  [ "$(reply '.ok')" = "false" ]
  api 'action=versions&remote=enc&path=photos/a.jpg'
  [ "$(reply '.ok')" = "false" ]
  [[ "$(reply '.error')" == *"Google Cloud Storage"* ]]
}

@test "search lists the whole remote once agreed, then finds files by name" {
  backup --plan archive
  api 'action=search&remote=enc&q=jpg'
  [ "$(reply '.ok')" = "false" ]
  api 'action=index_start&remote=enc'
  [ "$(reply '.ok')" = "false" ]
  [ ! -e "$CB_TMP_DIR/index.json" ]

  run php "$PLUG/scripts/index.php" enc
  echo "$output"
  [ "$status" -eq 0 ]
  [ "$(cat "$CB_TMP_DIR/index.pid")" = "0" ]
  api 'action=state'
  [ "$(reply '.index.remotes.enc.count')" = "2" ]
  [ "$(reply '.index.remotes.enc.listed_at')" != "null" ]
  [ "$(reply '.index.remotes.enc.source')" = "list" ]

  api 'action=search&remote=enc&q=JPG'
  [ "$(reply '[.matches[].path] | join(",")')" = "photos/2020/b.jpg,photos/a.jpg" ]
  [ "$(reply '.matches[1].size')" = "12" ]
  [[ "$(reply '.matches[1].modified')" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9:]{8}Z$ ]]
  api 'action=search&remote=enc&q=2020+b'
  [ "$(reply '.total')" = "1" ]
  # The excluded file was never uploaded, so it is not in the list.
  api 'action=search&remote=enc&q=junk'
  [ "$(reply '.total')" = "0" ]

  # A remote with nothing uploaded lists as empty; a remote no plan uses is refused.
  run php "$PLUG/scripts/index.php" encroll
  [ "$status" -eq 0 ]
  api 'action=state'
  [ "$(reply '.index.remotes.encroll.count')" = "0" ]
  run php "$PLUG/scripts/index.php" bucket
  [ "$status" -eq 2 ]
}

@test "the encrypted name of a file is the name it has in the bucket" {
  backup --plan archive
  run php -r 'require $argv[1] . "/include/Rclone.php"; echo UcbRclone::encryptedPath(UcbConfig::settings(), "enc", "photos/2020/b.jpg"), "\n";' "$PLUG"
  echo "$output"
  [ "$status" -eq 0 ]
  [ -f "$T/bucket/archive/${lines[-1]}" ]
}

@test "a download goes to the restore folder and never replaces a file there" {
  backup --plan archive
  export CB_MNT_ROOT="$T/mnt"
  R="$T/mnt/user/restore"
  api 'action=download_start&remote=enc&path=photos/a.jpg&dir=0'
  [[ "$(reply '.error')" == *"restore folder first"* ]]
  printf '{"rclone_config": "%s", "restore_dir": "%s"}\n' "$CONF" "$R" >"$CB_CONFIG_DIR/settings.json"
  api 'action=download_start&remote=enc&path=photos/a.jpg&dir=0'
  [[ "$(reply '.error')" == *"does not exist"* ]]
  mkdir -p "$R"

  api 'action=download_start&remote=enc&path=photos/2020&dir=1'
  [ "$(reply '.ok')" = "true" ]
  wait_for_download
  [ "$(cat "$CB_TMP_DIR/download.rc")" = "0" ]
  [ "$(cat "$R/enc/photos/2020/b.jpg")" = "second photo" ]
  api 'action=state'
  [ "$(reply '.download.ok')" = "true" ]

  printf 'changed locally\n' >"$R/enc/photos/2020/b.jpg"
  api 'action=download_start&remote=enc&path=photos/2020/b.jpg&dir=0'
  wait_for_download
  [ "$(cat "$R/enc/photos/2020/b.jpg")" = "changed locally" ]

  api 'action=download_start&remote=enc&path=photos/a.jpg&dir=0'
  wait_for_download
  [ "$(cat "$R/enc/photos/a.jpg")" = "first photo" ]
  # The shares themselves are untouched.
  [ ! -e "$CB_USER_ROOT/enc" ]
}

@test "a remote added by the plugin reads files encrypted with the same passwords" {
  backup --plan archive
  # Same bucket folder and passwords as the "enc" remote that did the upload.
  run php -r 'require $argv[1] . "/include/Rclone.php";
    $made = UcbRclone::createRemote(UcbConfig::settings(), ["name" => "added", "base" => "bucket", "bucket" => "archive", "key" => null,
      "password" => "first-test-password", "password2" => "second-test-password"]);
    echo json_encode($made), "\n";' "$PLUG"
  echo "$output"
  [ "$status" -eq 0 ]
  [ "$(jq -r '.test' <<<"${lines[-1]}")" = "" ]
  [ "$(remote_files added:photos)" = "2020/b.jpg,a.jpg" ]
  [ "$(rclone --config "$CONF" cat added:photos/a.jpg)" = "first photo" ]
  # The config holds the encoded form, never the password itself.
  ! grep -q 'first-test-password' "$CONF"
}

@test "the add-a-remote form saves the key on flash, adds both remotes, and refuses to replace one" {
  key='{"type":"service_account","client_email":"u@example.iam.gserviceaccount.com","private_key":"-----BEGIN PRIVATE KEY-----\nAAAA\n-----END PRIVATE KEY-----\n"}'
  query="action=remote_create&name=new-archive&bucket=some-bucket&base=&password=one-long-password&password2=another-long-password"
  php -r 'require $argv[1] . "/include/Api.php"; parse_str($argv[2], $post); $post["key"] = $argv[3]; echo json_encode(UcbApi::handle($post)), "\n";' \
    "$PLUG" "$query" "$key" >"$T/api.json" 2>/dev/null
  [ "$(reply '.ok')" = "true" ]
  [ "$(reply '.created.name')" = "new-archive" ]
  # The key is fake and there is no network, so the test listing is reported as failed.
  [ "$(reply '.created.test')" != "" ]
  [ "$(reply '.rclone.remotes["new-archive"].encrypted')" = "true" ]
  [ "$(reply '.rclone.remotes["new-archive-gcs"].type')" = "google cloud storage" ]
  [ -f "$CB_CONFIG_DIR/keys/new-archive-gcs.json" ]
  ! grep -q 'long-password' "$T/api.json"
  ! grep -q 'PRIVATE KEY' "$T/api.json"
  ! grep -q 'long-password' "$CONF"

  api "$query&name=enc"
  [ "$(reply '.ok')" = "false" ]
  [[ "$(reply '.error')" == *"already exists"* ]]
}

@test "the array-stop hook does nothing when no run is active" {
  run "$PLUG/event/stopping_svcs"
  [ "$status" -eq 0 ]
}
