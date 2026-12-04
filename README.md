# Cloud Backup for Unraid

A cost-aware cloud archive backup plugin for [Unraid](https://unraid.net). It wraps
[rclone](https://rclone.org) and understands cloud storage classes and their billing rules, so cheap
archive storage stays cheap.

> **Status: early development.** Nothing is installable yet. See [ROADMAP.md](ROADMAP.md).

## Why

Archive-class cloud storage costs about $1.20 per TB per month, but it comes with rules that
generic sync tools ignore:

- every object is billed for a minimum time (365 days for Google Cloud Storage Archive), even if it
  is deleted or overwritten the next day;
- every uploaded file has a per-operation fee, so millions of small files cost real money;
- restoring costs a retrieval fee plus network egress;
- data that changes often belongs in a different storage class with a lifecycle rule.

## What it does

1. **Estimates** what each share would cost per month, to upload, and to restore, before anything
   is uploaded.
2. **Recommends** a tier per share from its size, file count, and how often it changes.
3. **Runs** scheduled, encrypted, add-only uploads. It never syncs, moves, or deletes, and by default
   refuses to overwrite a file that is already archived.
4. **Reports** what was uploaded, what it costs per month, and what a full restore would cost.

Everything is configured in the Unraid web interface under *Settings → Cloud Backup*: which shares to
back up, which tier each one uses, which rclone remote each tier goes to, and the schedule.

| Tier | Storage class | Behaviour | Good for |
|---|---|---|---|
| `archive` | GCS Archive | add-only, never overwrites | photos, home videos, documents |
| `rolling` | GCS Nearline + delete rule | uploads recent files; the bucket deletes old ones | rotating backup tarballs |
| `skip` | — | not uploaded | anything you can download again |

Version 1 supports Google Cloud Storage. The pricing table is editable and designed so other
providers can be added.

## Requirements

- Unraid 7.0 or later.
- rclone: built into Unraid 7.2 and later, or the community rclone plugin on older versions.
- A Google Cloud project. [terraform/](terraform/) creates the two buckets and a service account.

## Repository layout

| Path | Contents |
|---|---|
| [SPEC.md](SPEC.md) | Design and build plan |
| [docs/](docs/) | Verified notes on Unraid plugin conventions, rclone, and GCS pricing |
| [plugin/](plugin/) | The `.plg` installer |
| [src/](src/) | Files installed on the server (packaged into the `.txz`) |
| [build/](build/) | Packaging script |
| [terraform/](terraform/) | Buckets, service account, optional budget alert |
| [tests/](tests/) | bats and PHP tests, lint script |

## Development

```sh
bash tests/lint.sh        # shellcheck, php -l, xmllint
bats tests                # shell tests
build/mkpkg.sh 2026.12.04 # builds dist/unraid-cloud-backup-plugin-<version>-noarch-1.txz
```

To release, add a `###<version>` entry to `CHANGES` in the `.plg`, then push a tag named after the
version (`YYYY.MM.DD`, with a letter suffix for a second release on the same day).
