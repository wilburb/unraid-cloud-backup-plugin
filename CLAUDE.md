# Working rules

Plugin id: `unraid-cloud-backup-plugin` (repo name, `.plg` name, flash folder, emhttp folder).
Display name: "Cloud Backup". Page files are `UCB.page` and `UCB.<Tab>.page` (page names are global
across plugins and `CloudBackup` is taken by an older plugin).

- Read `SPEC.md`, `docs/unraid-notes.md`, and `docs/rclone-gcs-notes.md` before starting a phase. Stop at the end of each phase
  so the maintainer can test on a real server.
- Treat Unraid conventions as **unverified until confirmed in reference plugin source**. When the
  spec and real plugin source disagree, follow the source, update the spec, and record the
  correction in `docs/unraid-notes.md`.
- **Nothing server-specific in the repo.** No real share names, bucket names, host names, or
  personal data in code, docs, tests, or fixtures. Everything a user must choose is configured in
  the web interface (or Terraform variables). Private notes go in `local/` (git-ignored).
- Bash: `set -euo pipefail`, quote everything, pass shellcheck, target the bash that ships with
  Unraid (see notes), no Python (not on stock Unraid). PHP is available (webGUI).
- Never add code paths that delete remote objects or local files. `tests/guardrails.bats` must pass.
- Never print or log secrets from `rclone config dump`; redact `password`, `password2`,
  `service_account_credentials`, and `token`.
- Keep flash writes minimal: config saves and one history line per run. Logs and scan output go
  to `/tmp/unraid-cloud-backup-plugin/` (RAM).
- All money math lives in `include/Estimate.php` with tests; the UI only displays it.
- Small commits with clear messages. Update `CHANGES` in the `.plg` for each release.
- Files must use LF line endings (`.gitattributes` enforces this). Scripts need the git exec bit
  (`git update-index --chmod=+x <file>`); `build/mkpkg.sh` also sets modes when packaging.

## Checks

`bash tests/lint.sh` runs shellcheck, `php -l` (including `.page` bodies), and `xmllint` on the
`.plg`. `bats tests` runs the shell tests. CI runs both. The Windows dev machine has none of these
tools installed, so CI is the source of truth unless they are run in WSL or Docker.
