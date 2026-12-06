# rclone and Google Cloud Storage facts (verified)

Checked 2026-12-04 against rclone docs and source (master, 1.77-dev), Google Cloud docs, the
Terraform Google provider docs, and Backblaze's pricing pages. Items marked UNVERIFIED were not
confirmed and need a real test.

## Creating the remotes

`rclone config create <name> <type> key=value ...` obscures password fields automatically. A plain
password of 22+ base64-looking characters can be mistaken for an already-obscured one, so pass
`--obscure` to force it.

```sh
rclone config create gcs-archive "google cloud storage" \
    service_account_file=/boot/config/plugins/unraid-cloud-backup-plugin/keys/sa.json \
    bucket_policy_only=true no_check_bucket=true --non-interactive

rclone config create backup-archive crypt \
    remote=gcs-archive:<archive-bucket-name> \
    filename_encryption=standard directory_name_encryption=true \
    password="$PASSWORD" password2="$SALT" \
    --obscure --non-interactive
```

- Passwords given on the command line are visible in `ps` while the command runs. The interactive
  `rclone config` avoids that.
- `bucket_policy_only=true` is needed for buckets with uniform bucket-level access.
- `no_check_bucket=true` stops rclone from trying to create the bucket and saves a list call.
- Obscured passwords in `rclone.conf` are reversible. Treat `rclone config dump` output as secret.

## `--immutable`

- When a file exists on both sides and differs, rclone logs at ERROR level
  `Source and destination exist but do not match: immutable file modified`, skips the file, and
  carries on. It counts in `stats.errors` and is not retried.
- Exit code is **6** when these are the only errors; other errors take precedence (1, 5, or 7).
- Through crypt there are no hashes, so "differs" means **size or modification time**. A file that
  was only touched (same content, new mtime) is reported as an immutable conflict. Without
  `--immutable` it would be re-uploaded in full, which in Archive is an early-deletion charge.
- Modification time is stored in GCS object metadata with nanosecond precision.

## JSON log (`--use-json-log`)

One JSON object per line with `time`, `level` (lowercase), `msg`, `source`, and for file events
`object` and `objectType`.

- Copied file (INFO): `msg` starts with `Copied (new)` or `Copied (replaced existing)`; `size` is the
  byte count (rclone 1.63+).
- Stats lines carry a `stats` object: `bytes`, `transfers`, `errors`, `checks`, `totalBytes`,
  `totalTransfers`, `elapsedTime`, `lastError`, and more. With `--stats 60s --stats-log-level NOTICE`
  a final stats line is always written, including on failure.
- Dry run (NOTICE): `Skipped copy as --dry-run is set (size …)` with `skipped` and `size` fields. The
  final stats line's `bytes` and `transfers` are the would-transfer totals. UNVERIFIED on a real run
  that `size` is numeric here.

## Exit codes

| Code | Meaning |
|---|---|
| 0 | Success |
| 1 | Uncategorised error |
| 2 | Usage error |
| 3 / 4 | Directory / file not found |
| 5 | Temporary error (retries might fix) |
| 6 | Less serious, not retried (includes immutable conflicts) |
| 7 | Fatal error |
| 8 | `--max-transfer` reached |
| 9 | No files transferred (only with `--error-on-no-transfer`) |
| 10 | `--max-duration` reached |
| 11 | `--max-errors` reached |

## Other flags and output formats

- `--max-age 8d` skips files whose modification time is older than that. Files only.
- `--bwlimit "08:00,20M 23:00,off"` is a valid timetable. Units are binary bytes per second.
- `--fast-list` is supported by GCS and reduces billable list calls.
- `--exclude-from`: one glob per line; blank lines and lines starting with `#` or `;` are ignored.
  Do not combine with `--include*` or `--filter*`.
- `rclone listremotes`: one name per line with a trailing colon.
- `rclone config file`: prints `Configuration file is stored at:` (or `Configuration file doesn't
  exist, but rclone will use this path:`) and the path on the next line; or the single line
  `Configuration is in memory only`.
- `rclone config dump`: `{"<remote>": {"type": "crypt", "remote": "gcs-archive:bucket", ...}}`, all
  values strings.
- `rclone size --json`: `{"count":N,"bytes":N,"sizeless":N}`.
- Crypt adds 32 bytes per file plus 16 bytes per 64 KiB (about 0.03%). Encrypted file names are
  limited to about 143 characters.

## GCS permissions

- A plain `copy` never sends a delete request. Overwriting an existing object, however, needs
  `storage.objects.delete`, and GCS bills it as an early deletion.
- For add-only uploads, `roles/storage.objectCreator` + `roles/storage.objectViewer` should be
  enough: rclone lists, stats, and inserts new names. With those roles the credentials on the server
  cannot delete or overwrite archived data. This is from reading the API permissions and two rclone
  forum threads, **not an end-to-end test**. `terraform/` exposes it as `archive_create_only`
  (default off) until it is confirmed in Phase 3.
- The rolling bucket keeps `objectAdmin`: its files are expected to be overwritten.

## GCS pricing (us-central1)

| Class | Storage $/GiB-month | Minimum duration | Class A $/1k ops | Class B $/1k ops | Retrieval $/GiB |
|---|---|---|---|---|---|
| STANDARD | 0.020 | none | 0.005 | 0.0004 | 0 |
| NEARLINE | 0.010 | 30 days | 0.01 | 0.001 | 0.01 |
| COLDLINE | 0.004 | 90 days | 0.02 | 0.01 | 0.02 |
| ARCHIVE | 0.0012 | 365 days | 0.05 | 0.05 | 0.05 |

- GCS bills in GiB (2^30 bytes) even where the page says "GB".
- Internet egress: $0.12/GiB up to 10 TiB per month, $0.11 to 150 TiB, $0.08 above.
- Early deletion applies to delete, replace (overwrite), and move.
- Soft delete defaults to 7 days and soft-deleted objects are billed. `retention_duration_seconds = 0`
  disables it and must be set explicitly.
- A lifecycle Delete at age 35 days on a Nearline bucket is past the 30-day minimum, so it incurs no
  early-deletion fee. Lifecycle actions run at or after the age, never before.

## Backblaze B2 (comparison column)

$6.95 per TB-month, no minimum duration, free egress up to 3× average stored data ($0.01/GB beyond),
upload and download transactions free.

## Confirmed by the test suite (rclone current release, local and crypt remotes)

`tests/run.bats` runs the real runner against an `alias` remote over a temp folder with `crypt`
remotes on top.

- `rclone config create <name> crypt remote=... password=... password2=... --obscure --non-interactive`
  works as written above. It prints the new section, obscured passwords included, so send its output
  to `/dev/null` in scripts.
- An immutable conflict is logged twice at ERROR level: once for the file (with an `object` field) and
  once in the closing "failed to copy" line (no `object`). Count only lines that name an object.
- In a dry run, `Skipped copy as --dry-run is set` lines carry a numeric `size`.
- `rclone rcat` through crypt accepts a stream of unknown length; the runner uses it for packed plans.
- SIGTERM stops `rclone copy` promptly; the runner then records the run as interrupted.

Confirmed against real Google Cloud Storage on Unraid 7.4.1 (2026-12-04): `config create` with the
`"google cloud storage"` type and a service account file, a crypt remote over a bucket, `copy` with
dry run, and an immutable conflict reported without overwriting.

Also confirmed there (2026-12-06): a rolling plan (`--max-age`) uploading to the rolling bucket,
and stopping a run from the web interface part-way through an upload.

Old versions (Terraform `archive_old_version_days`), confirmed there on 2026-12-06 with rclone 1.76.0:

- A copy plan without `--immutable` overwrites a changed file, and with bucket versioning on the
  replaced copy stays as a noncurrent generation (`gcloud storage ls -a` shows both).
- rclone has **no** `--gcs-versions` flag; it cannot list or read noncurrent generations. Old
  versions are restored with `gcloud`, then read through the crypt remote as usual.
- Restore in place: `rclone cryptdecode --reverse REMOTE: share/path` gives the encrypted object
  name, `gcloud storage ls -a -l gs://BUCKET/ENCRYPTED` lists its generations with size and time,
  and `gcloud storage cp "gs://BUCKET/ENCRYPTED#GENERATION" "gs://BUCKET/ENCRYPTED"` makes that
  generation current again (the copy it replaces becomes noncurrent). The crypt remote then
  decrypts it normally.
- An empty file is a 32-byte object through crypt (the header only).
- The plugin's Restore tab does the same through the storage JSON API with the uploader's service
  account (`objects.list?versions=true`, then `rewriteTo` with `sourceGeneration` and
  `ifGenerationMatch=0` to a new encrypted name). Confirmed with the `objectAdmin` role; a crypt
  name encrypts each path part on its own, so the copy decrypts under its new name.

Still UNVERIFIED against real Google Cloud Storage: `rcat` of a multi-GiB stream, and the create-only IAM roles.
