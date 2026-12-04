# Roadmap

## Phases (see SPEC.md section 8)

- [x] Phase 0: repo, tooling, research (`docs/unraid-notes.md`)
- [x] Phase 1: scanner + estimator, CLI only (awaiting a run on a real server)
- [ ] Phase 2: installable plugin with Estimate and Shares & Plans tabs (built; awaiting a test on a real server)
- [ ] Phase 3: runner, schedule, guardrails
- [ ] Phase 4: history, cloud footprint, help, polish

## Not in v1

- Creating buckets, lifecycle rules, or IAM from the plugin (use the Terraform in `terraform/`).
- Restore UI or remote file browser (v1 documents the rclone commands instead).
- Providers other than Google Cloud Storage. Backblaze B2 and S3 Glacier Deep Archive come next;
  the pricing table is designed to take them.
- Snapshot or versioned backups. That is restic/Backrest territory; this plugin is an add-only archive.
- Automatic tarballing of finished subfolders inside a share (the packed plan mode covers whole folders).
- Reading actual GCP billing data.
