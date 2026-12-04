#!/usr/bin/env bats
# The plugin is add-only. Nothing shipped may call an rclone verb that deletes
# or moves remote data, or pass a --delete-* flag.

SRC="$BATS_TEST_DIRNAME/../src"

@test "no destructive rclone verbs in shipped code" {
  run grep -rnIiE 'rclone[^|;&]*[[:space:]](sync|bisync|move|moveto|delete|deletefile|purge|cleanup|dedupe|rmdir|rmdirs)([[:space:]]|"|$)' "$SRC"
  echo "$output"
  [ "$status" -eq 1 ]
}

@test "no --delete-* or --remove-source-files flags in shipped code" {
  run grep -rnIE -e '--delete-(before|during|after|excluded)|--remove-source-files|--backup-dir' "$SRC"
  echo "$output"
  [ "$status" -eq 1 ]
}

@test "shipped scripts never remove files outside the plugin's temp dir" {
  # rm is allowed only on paths under $CB_TMP_DIR.
  run bash -c "grep -rnIE '(^|[;&|[:space:]])rm[[:space:]]' '$SRC' | grep -v 'CB_TMP_DIR'"
  echo "$output"
  [ "$status" -eq 1 ]
}

@test "the runner only uses add-only rclone commands" {
  run bash -c "grep -oE '(args=\(|RCLONE_CONFIG\" )[a-z]+' '$SRC/usr/local/emhttp/plugins/unraid-cloud-backup-plugin/scripts/run.sh' | sed -E 's/.*[( ]//' | sort -u | paste -sd, -"
  echo "$output"
  [ "$output" = "copy,listremotes,rcat" ]
}
