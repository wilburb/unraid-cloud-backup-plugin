# Cloud Backup for Unraid

A cost-aware cloud archive backup plugin for [Unraid](https://unraid.net). It wraps
[rclone](https://rclone.org) and understands cloud storage classes and their billing rules, so cheap
archive storage stays cheap.

> ## Use at your own risk
>
> This is a personal project, shared as it is. It comes with no warranty and no support.
>
> - **It can cost you real money.** The plugin uploads to a cloud account that bills you. A wrong
>   plan, a share that changes more than you expected, a large restore, or a bug can produce a much
>   larger bill than the estimate. Archive storage classes bill every object for a minimum period
>   (365 days for Google Cloud Storage Archive), so a mistake cannot be undone by deleting what was
>   uploaded.
> - **The estimates are estimates.** They come from a built-in price table and a scan of your
>   shares. The table can be out of date, and it leaves out some charges. Your provider's bill is
>   the only real figure.
> - **It is not proven as your only backup.** It has been tested on one server. Check that you can
>   restore before you rely on it, and keep the encryption passwords somewhere other than the server.
>   Without them the backup cannot be read by anyone.
> - **You are responsible** for your cloud account, its costs, its security, and your data.
>
> Before the first real upload: set a budget alert in your cloud account (the Terraform here can
> create one), do a dry run, start with one small share, and look at the bill after a few days.

Released under the [MIT licence](LICENSE), which also disclaims all warranty and liability.

## Why

Archive-class cloud storage costs about $1.20 per TB per month, but it comes with rules that
generic sync tools ignore:

- every object is billed for a minimum time (365 days for Google Cloud Storage Archive), even if it
  is deleted or overwritten the next day;
- every uploaded file has a per-operation fee, so millions of small files cost real money;
- restoring costs a retrieval fee plus network egress;
- data that changes often belongs in a different storage class with a lifecycle rule.

## What it does

Everything is configured in the Unraid web interface under *Settings → Cloud Backup*.

| Tab | What it is for |
|---|---|
| Estimate | Scans the shares and shows what each would cost per month, to upload, and to restore, before anything is uploaded. |
| Shares and Plans | Defines backup plans and assigns one to each share. Only shares with a saved plan are ever uploaded. |
| Remotes and Schedule | Chooses the rclone remote for each plan; dry run, run now, stop; optional schedules. |
| History | Past runs, the files that were left alone or failed, and how much is stored in the cloud. |
| Restore | Browses the cloud copy with real file names, filters a folder, searches the whole remote by name (after showing what the listing costs), lists older versions of a file, and downloads into a restore folder. |
| Help | Restore commands that work without the plugin, and what to keep safe. |

Uploads are encrypted (rclone crypt) and **add-only**: the plugin never syncs, moves, or deletes
anything in the cloud or in a share. Old objects are removed only by lifecycle rules that you set on
the bucket.

A plan combines a storage class, a schedule, a remote, and one of these ways of uploading:

| How it uploads | Behaviour | Good for |
|---|---|---|
| Copy, never overwrite | Uploads new files. A file that changed is reported, and the cloud copy is left alone. | photos, home videos, anything that should never change |
| Copy, overwrite allowed | Uploads new and changed files. With object versioning on the bucket, the replaced copy is kept. | working files, documents |
| Rolling | Uploads only recent files; a bucket lifecycle rule deletes old ones. | rotating backup files |
| Packed | Streams one tar archive of the share per run. | folders with very many small files |

Google Cloud Storage is the supported provider. Other rclone remotes can be chosen, but the price
table, the Terraform, and version history are written for Google Cloud Storage.

## Requirements

- Unraid 7.0 or later.
- rclone: built into Unraid 7.2 and later, or the community rclone plugin on older versions.
- A Google Cloud project with billing. [terraform/](terraform/) creates the two buckets, a service
  account, and optionally a budget alert and version history on the archive bucket.

## Install

In the Unraid web interface, open *Plugins → Install Plugin* and enter:

```
https://raw.githubusercontent.com/wilburb/unraid-cloud-backup-plugin/main/plugin/unraid-cloud-backup-plugin.plg
```

Then create the buckets with the Terraform, and set up the rclone remotes as described on the
*Remotes and Schedule* tab. Schedules are off until you turn them on.

## Repository layout

| Path | Contents |
|---|---|
| [SPEC.md](SPEC.md) | Design and build plan |
| [ROADMAP.md](ROADMAP.md) | What is done and what is not planned |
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
