# Roadmap

## Phases (see SPEC.md section 8)

- [x] Phase 0: repo, tooling, research (`docs/unraid-notes.md`)
- [x] Phase 1: scanner + estimator, CLI only
- [x] Phase 2: installable plugin with Estimate and Shares & Plans tabs (release 2026.12.04, tested on Unraid)
- [x] Phase 3: runner, schedule, guardrails (release 2026.12.06; copy and rolling plans, Stop, and
  notifications tested against real buckets; packed plans, schedules, and the array-stop hook are
  covered by the test suite only)
- [ ] Phase 4: history, cloud footprint, restore tab (browse the cloud copy, list a file's old
  versions, restore one as a copy), help, polish (built; History, Restore, and Help seen working on a
  real server and real buckets; an unattended scheduled run is still to be confirmed; README
  screenshots still to do)

## Not in v1

- Creating buckets, lifecycle rules, or IAM from the plugin (use the Terraform in `terraform/`).
- Restoring a whole share to a point in time (the restore tab works one file at a time).
- Providers other than Google Cloud Storage. Backblaze B2 and S3 Glacier Deep Archive come next;
  the pricing table is designed to take them.
- Snapshot backups. That is restic/Backrest territory; this plugin is an add-only archive, with
  old versions of overwritten files kept by the bucket when the Terraform option is on.
- Automatic tarballing of finished subfolders inside a share (the packed plan mode covers whole folders).
- Reading actual GCP billing data.
- Compressing packed archives (they are plain tar for now).
- Keeping the last scan across reboots (it lives in RAM, so the tables are empty until the next scan).
