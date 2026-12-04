#!/usr/bin/env bats

setup() {
  export CB_USER_ROOT="$BATS_TEST_TMPDIR/user"
  export CB_VAR_INI="$BATS_TEST_TMPDIR/var.ini"
  mkdir -p "$CB_USER_ROOT"
  # shellcheck source=/dev/null
  source "$BATS_TEST_DIRNAME/../src/usr/local/emhttp/plugins/unraid-cloud-backup-plugin/scripts/lib.sh"
}

@test "share path resolves under the user root" {
  run cb_share_path "photos"
  [ "$status" -eq 0 ]
  [ "$output" = "$CB_USER_ROOT/photos" ]
}

@test "share names with spaces are kept intact" {
  run cb_share_path "my photos"
  [ "$status" -eq 0 ]
  [ "$output" = "$CB_USER_ROOT/my photos" ]
}

@test "empty share name is refused" {
  run cb_share_path ""
  [ "$status" -ne 0 ]
  [ -z "$output" ]
}

@test "path traversal in a share name is refused" {
  run cb_share_path "../boot"
  [ "$status" -ne 0 ]
  run cb_share_path ".."
  [ "$status" -ne 0 ]
}

@test "array state is read from var.ini" {
  run cb_array_started
  [ "$status" -ne 0 ]
  printf 'mdState="STOPPED"\n' > "$CB_VAR_INI"
  run cb_array_started
  [ "$status" -ne 0 ]
  printf 'mdState="STARTED"\nfsState="Starting"\n' > "$CB_VAR_INI"
  run cb_array_started
  [ "$status" -ne 0 ]
  printf 'mdState="STARTED"\nfsState="Started"\n' > "$CB_VAR_INI"
  run cb_array_started
  [ "$status" -eq 0 ]
}
