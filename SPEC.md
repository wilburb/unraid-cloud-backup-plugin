# Cloud Backup: cost-aware cloud archive backup plugin for Unraid

> Plugin id: `unraid-cloud-backup-plugin` (same as the GitHub repository). Display name in the
> WebGUI: **Cloud Backup**. The `.plg` name, flash folder, and emhttp folder all use the plugin id.
>
> Nothing in this repository is specific to one server. Shares, tiers, remotes, bucket names, and
> schedules are all chosen in the web interface (or Terraform variables) and stored on the flash drive.
>
> This document is the build brief for Claude Code. Read it fully before writing code.
> Work in phases (see "Build plan"), commit after each step, and stop at the end of each
> phase so the maintainer can install and test on a real Unraid server.

---

## 1. Why this exists

Unraid users who want an off-site copy of their data usually wire up the rclone plugin and a
User Scripts cron job by hand, or run a restic front end such as Backrest. None of the existing
options understand **cloud storage classes and their billing rules**, which is where cheap
archive storage either works brilliantly or quietly costs money:

- GCS Archive is about **$0.0012/GB-month** (about $5/month for 4 TB), but every object is billed for
  **at least 365 days**, even if it is deleted or overwritten after a week.
- Every uploaded object costs a per-operation fee (**$0.05 per 1,000** for Archive), so millions of
  tiny files cost more than a few large ones.
- Restores cost retrieval (**$0.05/GB** for Archive) plus internet egress (**about $0.12/GB**).
- Data that changes often (appdata tarballs, Home Assistant backups) belongs in a class with a
  short minimum (Nearline, 30 days) plus a lifecycle rule, not in Archive.
- `rclone sync` deletes remote files, and overwriting a changed file deletes the old object. In
  Archive, both trigger early-deletion charges.

Cloud Backup makes those rules part of the tool:

1. **Estimate** what each share would cost **before** anything is uploaded.
2. **Recommend** a storage tier per share based on size, file count, and how often it changes (churn).
3. **Run** scheduled, encrypted, add-only uploads with guardrails that make expensive mistakes hard.
4. **Report** what was uploaded, what it costs per month, and what a full restore would cost.

v1 targets **Google Cloud Storage** only. The design must keep the provider layer thin so that
Backblaze B2 and S3 Glacier Deep Archive can be added later as tiers with their own pricing tables.

---

## 2. Background facts the code must respect

### 2.1 Unraid platform facts

**Verify each of these against real plugin source before relying on it.** See section 11 for
reference repos.

- The Unraid root filesystem lives in RAM. Anything under `/usr/local/emhttp/plugins/<name>/` is
  rebuilt at every boot when the `.plg` is reinstalled from `/boot/config/plugins/<name>.plg`.
- Persistent state belongs on the flash drive under `/boot/config/plugins/unraid-cloud-backup-plugin/`. The flash
  drive is **FAT32**: no Unix permissions and limited write endurance. Keep writes there small and
  rare (config saves, one history line per run). **Never** write logs or scan output there on every run.
- A `.plg` is an XML file with a `<!DOCTYPE PLUGIN [ <!ENTITY ...> ]>` header and a
  `<PLUGIN name= author= version= pluginURL= min= support= icon= launch=>` root.
  It contains `<CHANGES>`, `<FILE Name=... Run=...>` blocks (with `<URL>`+`<SHA256>` for
  downloads or `<INLINE>` for inline content), and a `Method="remove"` block for uninstall.
- Plugin payloads are usually shipped as a Slackware-style `.txz` (a tar.xz whose paths are
  relative to `/`, owned by root) and installed with `upgradepkg --install-new`.
- WebGUI pages are `.page` files: a header block (`Menu=`, `Title=`, `Icon=`, optionally
  `Type="xmenu"` and `Tabs="true"` for a tabbed parent), then `---`, then PHP/HTML. Child tabs use
  `Menu="<ParentPageName>:<n>"`.
- Settings forms conventionally POST to `/update.php` with a hidden `#file` input naming
  the `.cfg` to write (dynamix convention). Check how current plugins do it.
- Cron: plugins drop a `*.cron` file in `/boot/config/plugins/<name>/` and call `update_cron`,
  which merges them into root's crontab.
- Notifications: `/usr/local/emhttp/webGui/scripts/notify -e "Cloud Backup" -s "<subject>" -d "<desc>" -i "normal|warning|alert"`.
- Array state: `/var/local/emhttp/var.ini` has `mdState="STARTED"` and `fsState="Started"` when the array is up and mounted.
  Arrays that are **encrypted** do not auto-start, so jobs **must** check this and skip
  (with a notification) when the array is stopped.
- Event hooks: plugins can ship scripts under `/usr/local/emhttp/plugins/<name>/event/<event_name>`
  (for example `stopping_svcs`, `unmounting_disks`) that run on array events. Use one to stop any
  running job cleanly before the array stops. Verify the event names.
- **rclone:** Unraid 7.2.0+ ships rclone built in, and from 7.3.0 its config persists at
  `/boot/config/rclone/root/rclone.conf`. Older systems use the community "rclone" plugin by Waseh,
  whose `rclone` is a wrapper using `/boot/config/plugins/rclone/.rclone.conf`. Detect the binary with
  `command -v rclone`, detect the config once with `rclone config file`, store that path as a
  setting, and pass `--config` on every call. Do not hard-code a path.
- `/mnt/user/<share>` is the merged view of cache and array. Scan and upload from there only,
  never from `/mnt/diskN` (that double-counts files).
- Plugin version strings follow Unraid convention: `YYYY.MM.DD` (append `a`, `b`… for same-day releases).

### 2.2 GCS facts and default pricing

US-central1, December 2026. Store these as an editable pricing table in config, not as constants
scattered through the code.

| Class    | Storage $/GiB-mo | Min duration | Class A $/1k ops | Retrieval $/GB |
|----------|------------------|--------------|------------------|----------------|
| STANDARD | 0.020            | none         | 0.005            | 0              |
| NEARLINE | 0.010            | 30 days      | 0.010            | 0.01           |
| COLDLINE | 0.004            | 90 days      | 0.020            | 0.02           |
| ARCHIVE  | 0.0012           | 365 days     | 0.050            | 0.05           |

- Ingress (upload bandwidth) is free. Egress to the internet is $0.12/GiB up to 10 TiB per month, then $0.11.
- Archive data can be read immediately (no thaw delay like AWS Glacier).
- Bucket **soft delete** (default 7 days) bills deleted objects. Turn it off on these buckets.
- Reference comparison tier for the estimator: **Backblaze B2** at $6.95/TB-month, no minimum duration,
  free egress up to 3× stored, free Class A ops.

---

## 3. Architecture overview

```
┌──────────────────────── Unraid WebGUI (Settings → Cloud Backup) ────────────────────────┐
│  Tabs:  Estimate │ Shares & Tiers │ Schedule & Remotes │ History │ Help/Restore       │
└──────────────┬──────────────────────────────────────────────────────────┬────────────┘
               │ PHP reads/writes cfg, launches scripts, reads JSON         │
               ▼                                                            ▼
  /boot/config/plugins/unraid-cloud-backup-plugin/                         /usr/local/emhttp/plugins/unraid-cloud-backup-plugin/
    unraid-cloud-backup-plugin.cfg         (global settings)                 scripts/
    shares.json           (per-share plan + excludes)             lib.sh        shared helpers
    plans.json            (backup plans)         
    pricing.cfg           (pricing overrides)                 scan.sh       → JSON per share
    unraid-cloud-backup-plugin.cron        (generated)                         run.sh        → executes jobs
    history.jsonl         (one line per run, capped)          estimate.php  → cost math
                                                              event/stopping_svcs
  /tmp/unraid-cloud-backup-plugin/  (RAM)                                    include/*.php, *.page, images/
    scan-latest.json, run-<ts>.log, run.lock
               │
               ▼
     rclone ──► crypt remote ──► GCS bucket (ARCHIVE default class)
            └─► crypt remote ──► GCS bucket (NEARLINE default class + lifecycle delete)
```

### Key design decision: one bucket per tier

Do **not** rely on per-command `--gcs-storage-class` flags. Create one bucket per tier with that
tier's **default storage class** (Terraform in `/terraform`). Each bucket gets its own rclone
crypt remote. A share's tier then just selects a remote. Benefits:
- The storage class can't be wrong because of a missing flag.
- Lifecycle rules (for example Nearline delete after 35 days) apply per bucket.
- Pricing and minimum-duration logic map cleanly: tier → bucket → remote.

### Backup plans (supersede the fixed tiers)

Decided 2026-12-04. Where the rest of this document says "tier", read "plan". The two tiers below
survive as the two default plans; users can edit them and add their own.

A **plan** is defined in the web interface and stored in `plans.json` on the flash drive:

| Field | Meaning |
|---|---|
| `name` | Label shown in the interface |
| `remote` | rclone remote to upload to (chosen on the Schedule & Remotes tab) |
| `class` | Storage class of that remote's bucket; selects the pricing row (`ARCHIVE`, `COLDLINE`, `NEARLINE`, `STANDARD`, `B2`, or a user-added class) |
| `mode` | `copy`: add-only upload of every file. `rolling`: upload files newer than `max_age_days`; the bucket deletes at `retention_days`. `packed`: tar the folder into one archive file per run and upload that |
| `schedule` | `daily`, `weekly`, `monthly`, or `custom` with a cron expression. Each plan has its own schedule |
| `immutable` | `copy` mode only: refuse to overwrite a file that already exists remotely |
| `max_age_days`, `retention_days` | `rolling`: max-age must be less than retention. `packed`: retention is how long each archive is kept (0 = keep all) |

Each share (later: a folder inside a share) is **assigned** a plan or left unprotected. Assignments
and per-share exclude patterns are stored in `shares.json`. A share with no saved assignment shows
the suggested plan.

Rules:

- A plan's `retention_days` may not be shorter than its class's minimum storage duration; that would
  bill early-deletion fees on every object.
- `packed` uploads a complete new copy each run. The estimator multiplies the size by the number of
  copies held: `retention_days / schedule interval`, or one year's worth when retention is 0.
- `packed` streams `tar` straight to the remote, so it needs no local scratch space. An interrupted
  upload starts again. It does not stop containers or VMs; the interface warns that files in use may
  be inconsistent and points to the Appdata Backup plugin, whose output folder suits a `rolling` plan.
- Nothing is ever deleted by the plugin. Retention is enforced by the bucket's lifecycle rule
  (Terraform), and the interface shows what rule each plan expects.

Build order: `copy` and `rolling` run in Phase 3; `packed` is costed from Phase 2 and runs in Phase 3
after the other two work.

### Default plans (formerly "tiers in v1")

| Tier       | Bucket default | Lifecycle            | rclone mode                     | Typical use |
|------------|----------------|----------------------|---------------------------------|-------------|
| `archive`  | ARCHIVE        | none                 | `copy` (add-only), optional `--immutable` | photos, home videos, documents, old project dumps |
| `rolling`  | NEARLINE       | Delete at age N days | `copy --max-age M` where M < N  | appdata backup tarballs, Home Assistant backups |
| `skip`     | —              | —                    | not uploaded                    | re-downloadable media, temp/inbox shares, camera footage |

`rolling` explained: only files newer than M days are uploaded, and the bucket deletes anything
older than N days, so the cloud always holds roughly the last N days of rotating backups and old
copies are never re-uploaded. Enforce **M < N** in validation (defaults M=8, N=35).

---

## 4. Features (v1 scope)

### 4.1 Scan and estimate (Estimate tab)

`scripts/scan.sh` walks each `/mnt/user/<share>` (top-level dirs only as "shares"). Default
exclusions: `appdata system domains isos`. Output is JSON written to
`/tmp/unraid-cloud-backup-plugin/scan-latest.json`:

```json
{
  "scanned_at": "2026-12-04T17:00:00Z",
  "root": "/mnt/user",
  "shares": [
    {
      "name": "photos",
      "bytes": 101146000000,
      "files": 14854,
      "small_files": 3925,              // < 1 MiB
      "changed_30d_bytes": 120000000,   // files with mtime in last 30 days
      "changed_30d_files": 41,
      "newest_mtime": "2026-12-01T10:22:00Z",
      "scan_seconds": 12.4
    }
  ]
}
```

Implementation notes:
- Use `find <dir> -type f -printf '%s %T@\n'` piped into `awk`. One pass per share.
- **Must ignore empty arguments.** The User Scripts plugin passes `""` when its argument box is
  empty, and this broke the prototype. Never let an empty share name resolve to `/mnt/user/`.
- Run in the background (`nohup`/`setsid`), write progress to `/tmp/unraid-cloud-backup-plugin/scan.progress`,
  and have the UI poll it. Scans of millions of files take minutes and wake disks. Show a warning
  before starting.
- Hardlinks are counted twice, which matches reality because rclone uploads each link separately.
  Mention this in the UI help.

`estimate.php` (or a pure function in `include/Estimate.php`) turns scan JSON, the tier map, and the
pricing table into a table:

| Share | Size | Files | Small files | Changed (30d) | Suggested tier | Chosen tier | $/mo | First-upload ops $ | Full-restore $ |

plus totals and side-by-side "what if" columns for Archive, Coldline, Nearline, and B2.

**Tier suggestion heuristic** (user can always override):
- `changed_30d_bytes / bytes > 5%` → suggest `rolling` (or `skip`), and show a churn warning that
  Archive would charge early deletion on every overwritten file.
- Share name matches a known-transient list (`taildrop`, `frigate*`, `downloads`, `tmp`, `cache`)
  → suggest `skip`.
- Name matches `*backup*` → suggest `rolling`.
- Otherwise → suggest `archive`.
- If `small_files > 100k` and churn is ~0, add a hint: "consider a one-time tarball of finished
  subfolders" (informational only in v1).

Cost formulas (GiB = 2^30 bytes):
- monthly = GiB × storage_rate(tier)
- first_upload_ops = files / 1000 × classA_rate(tier)
- full_restore = GiB × (retrieval_rate(tier) + egress_rate)
- For `rolling`, estimate the steady-state footprint as the bytes of files with mtime within
  lifecycle-N days (scan can compute `changed_Nd_bytes`; make N configurable).

### 4.2 Shares & Tiers tab

- A table of every share from the last scan with a tier dropdown (`archive` / `rolling` / `skip`), a
  per-share exclude-pattern field (rclone `--exclude` globs, one per line), and for `archive` an
  "immutable" checkbox (see 4.4).
- Saved to `shares.cfg` (simple `share|tier|immutable|excludes_b64` lines or INI sections, whichever
  matches Unraid convention best).
- Show the live monthly total as the user changes tiers.

### 4.3 Schedule & Remotes tab

- Pick an rclone remote for each tier from `rclone listremotes`. v1 does **not** create remotes; the
  user runs `rclone config` once. Help text shows the exact commands (see section 7).
- Validate on save: the remote exists and is a `crypt` remote whose underlying remote is `gcs`
  (parse `rclone config dump` JSON; never display secrets).
- Schedule (cron expression with presets: daily, weekly Sunday 2am, monthly), `--bwlimit`
  (supports rclone timetable syntax like `"08:00,20M 23:00,off"`), `--transfers` (default 8),
  `--checkers` (default 16).
- Rolling-tier settings: M (`--max-age` days, default 8) and N (bucket lifecycle days, default
  35, informational: it's set in Terraform; show a warning if M ≥ N).
- Buttons: **Dry run now**, **Run now**, **Stop running job**.
- Writes `unraid-cloud-backup-plugin.cron` and calls `update_cron`.

### 4.4 Job runner (`scripts/run.sh`)

For each non-skip share, in size order (smallest first so quick wins land early):

```bash
rclone copy "/mnt/user/$SHARE" "$REMOTE:$SHARE" \
  --transfers "$TRANSFERS" --checkers "$CHECKERS" --fast-list \
  --bwlimit "$BWLIMIT" \
  ${IMMUTABLE:+--immutable} \
  ${MAX_AGE:+--max-age "${MAX_AGE}d"} \
  --exclude-from "/tmp/unraid-cloud-backup-plugin/excludes-$SHARE.txt" \
  --use-json-log --log-level INFO --log-file "/tmp/unraid-cloud-backup-plugin/run-$TS.log" \
  --stats 60s --stats-log-level NOTICE
```

Hard rules (enforce them in code and in tests):
- **Never** call `rclone sync`, `move`, `delete`, `purge`, `cleanup`, `dedupe`, or anything with
  `--delete-*` against any remote. Add a test that greps the source for these.
- **Never** modify or delete local files.
- `--immutable` on archive shares (opt-in per share, default **on** for archive) makes rclone
  **fail** instead of overwriting a changed file. Overwrites in Archive are early-deletion
  charges. Surface these failures in the run summary as "N changed files not uploaded (immutable)".
  Through crypt, "changed" means size or modification time differs, so a file that was only touched
  also counts. rclone exits with code 6 when these are the only errors.
- Pre-flight checks, aborting with a notification if any fail:
  1. Array is `STARTED`.
  2. rclone is present and each configured remote resolves.
  3. No other run holds `/tmp/unraid-cloud-backup-plugin/run.lock` (`flock -n`).
  4. Free space in `/tmp` is above a threshold (logs live in RAM).
- On completion, append one JSON line to `/boot/config/plugins/unraid-cloud-backup-plugin/history.jsonl`
  (cap at 200 lines). Fields: start, end, status, per-share {files_uploaded, bytes_uploaded,
  errors, immutable_conflicts}, and the estimated added monthly cost of what was uploaded
  (bytes × tier rate). Parse these numbers from rclone's JSON log stats.
- Send an Unraid notification: `normal` on success with a one-line summary, `warning` on
  immutable conflicts or partial errors, `alert` on failure or skip.
- `event/stopping_svcs` (verify the event name): if a run is active, send SIGTERM to rclone, wait,
  record the run as `interrupted`.
- Dry run = same command with `--dry-run`. Report how many files and bytes would upload and the
  delta cost (ops fee + added monthly).

### 4.3 and 4.4 as built (Phase 3)

Where this differs from the text above, this is what the code does:

- The tab is `UCB.Run.page`, titled "Remotes and Schedule". Each **plan** gets a remote; the schedule
  itself is part of the plan (Shares and Plans tab). Presets run at 02:00 (daily, Sundays, the 1st).
- A remote that is not a crypt remote is allowed but flagged ("files would be stored unencrypted"),
  and the provider underneath is not restricted to Google Cloud Storage.
- Schedules are off until the user ticks "Run plans on their schedules". The cron file has one line
  per plan that has a remote: `run.sh --wait --plan <id>`. `--wait` queues behind a running job.
- Only shares with a **saved** plan are uploaded. A suggested plan is never acted on.
- `run.sh` leaves JSON to `scripts/runner.php` (job list, log parsing, history), so it needs no `jq`.
- One rclone log per share: `/tmp/unraid-cloud-backup-plugin/run-<timestamp>-<pid>.<n>.log`, kept a week.
- Packed plans stream `tar` into `rclone rcat <remote>:_packed/<share>/<share>-<timestamp>.tar`
  (uncompressed). A packed dry run reports the folder size without reading the remote.
- Run status is `ok`, `warning` (conflicts, or some shares failed), `failed` (pre-flight or every
  share failed), or `interrupted`. Dry runs write no history line and send no notification.
- Global settings (rclone config path, bandwidth limit, transfers, checkers, schedules on/off) live
  in `settings.json`, not a `.cfg` file.
- A share whose folder is gone (removed since the scan) is left out of the Estimate and Shares
  tables and of the per-plan share counts, while the array is started. With the array stopped the
  scan is shown as it is. Its entry stays in `shares.json` until the next "Save shares", which drops
  it; until then a run reports "share folder was not found" for it rather than skipping it silently.
- `settings.json` also holds `global_excludes`: patterns skipped in every share, edited on the Shares
  and Plans tab ("Skip in every share"). At run time they are put in front of each share's own
  patterns in that share's exclude file, so copy, rolling, and packed plans all honour them. The
  default list is `._*`, `.DS_Store`, `Thumbs.db`, `desktop.ini`; an emptied list stays empty.
  Matching is case-sensitive. The scan and the estimate do not apply any exclude patterns.

### 4.5 History tab

- Table from `history.jsonl`: date, status, files and bytes uploaded, added $/mo, duration, and a link
  to the log (if still in `/tmp`).
- "Cloud footprint" card: button to run `rclone size --json "$REMOTE:"` per tier (list operations,
  costs pennies; rate-limit to once per day) showing stored bytes, object count, and current
  $/month. Cache the result in `/tmp/unraid-cloud-backup-plugin/footprint.json`.

### 4.6 Help / Restore tab (v1 = documentation, no restore UI)

Static help with copy-paste commands:
- Restore one folder: `rclone copy "$REMOTE:photos/2019" /mnt/user/restore/photos-2019 -P`
- List what's there: `rclone lsf -R "$REMOTE:photos" | head`
- Cost of a restore = GiB × (retrieval + egress); show the per-share numbers from the estimator.
- **Big warning:** the crypt passwords in `rclone.conf` are the only way to decrypt. Store
  them (or the whole `rclone.conf`) in a password manager. Losing the flash drive without them
  means the backup is unreadable.

### 4.5 and 4.6 as built (Phase 4, first part)

- `UCB.History.page`: past runs from `history.jsonl`, newest first; a run opens to its shares. Each
  share record keeps the name of its log, and while that log is still in RAM "Show files" lists the
  files that were left alone or failed (`UcbRunner::problems`, which only reads `run-*.log` names).
- Cloud footprint: `scripts/footprint.php` runs `rclone size --json --fast-list` once per remote that
  a plan uses, in the background, and writes `footprint.json` in RAM. At most once an hour (the spec
  said once a day; an hour is enough to keep listing costs negligible). The size is what rclone
  reports through the crypt remote, and old object versions are not counted.
- `UCB.Help.page`: restore commands, the restore cost per share from the last scan, the old-version
  procedure with `gcloud`, and the warning about the crypt passwords.
- `UCB.Restore.page` (supersedes "no restore UI" in 4.6):
  - Browse: `rclone lsjson` one folder at a time, only for remotes that a plan uploads to.
  - Old versions: `include/Gcs.php` asks the Google Cloud Storage JSON API directly, because rclone
    cannot list noncurrent generations. It signs in with the service account key of the remote under
    the crypt remote (read from `rclone config dump` in memory; never logged, cached, or returned).
    Only for a crypt remote over a "google cloud storage" remote with a service account key.
  - Restore a version: a server-side copy (`rewriteTo`) of that generation to a new name beside the
    file, `name (version YYYY-MM-DD HHMM).ext`, with `ifGenerationMatch=0` so Google refuses to
    replace an existing object. The plugin stays add-only. Cost shown first (`versionCopyCosts`).
  - Download: `rclone copy`/`copyto --ignore-existing` into `<restore folder>/<remote>/<path>`. The
    restore folder is a setting, must be inside a share or disk, and must already exist.
  - Confirmed against real Google Cloud Storage on 2026-12-06: browsing, listing versions,
    restoring several versions as copies, and downloading them.
  - Filter: a box above the folder narrows the rows already shown. Browser only, no cloud request.
  - Search the whole remote (`include/Index.php`, `scripts/index.php`): names are encrypted in the
    bucket, so `rclone lsf -R --files-only --fast-list --format stp` lists the remote once, in the
    background, into `index-<remote>.tsv` in RAM (size, changed time in UTC, path). Listing starts
    only after a confirmation that shows the estimated fee (`UcbEstimate::listCosts`: one list
    request per 1,000 names). The file count comes from the last list, else the last footprint
    measurement, else the last scan; with none of these only the price per million files is shown.
    The server refuses to list without `agreed=1`. Searching reads the held list only: every word
    must appear in the path, any letter case, at most 200 matches returned. The list is not
    refreshed automatically. UNVERIFIED on a real server.
- "Add a remote" form on `UCB.Run.page` (supersedes "this version does not create remotes"):
  - Adds a crypt remote over one Google Cloud Storage bucket, and the remote under it when a
    service account key is uploaded (saved as `keys/<name>-gcs.json` on the flash drive).
  - Only adds: an existing remote name or key file is refused, never changed.
  - Passwords are encoded with `rclone obscure -` (stdin) and passed with `--no-obscure`, so the
    passwords themselves are never command arguments. Replies never repeat the key or passwords.
  - Buckets, lifecycle rules, and IAM stay outside the plugin; the form links to `terraform/`.
  - UNVERIFIED on a real server: the form itself (the test suite covers it with a fake bucket).
- `UCB.CloudOnly.page`, "Cloud Only" (`include/Orphans.php`, `scripts/orphans.php`): files that are in
  the cloud but no longer on the server. Read-only: it shows them and what they cost, and changes
  nothing in the cloud or on the server.
  - It works from the held file list of a remote (the one search uses, `index-<remote>.tsv`), so the
    list must be made first, with the same cost confirmation. A list asked for on this tab is
    compared as soon as it is ready.
  - Comparing runs in the background and looks up every listed path under the share root. It asks
    nothing of the cloud but wakes the disks, so it starts only after a confirmation. Paths under
    `_packed/` are skipped (a packed archive has no file of the same name), as are paths with `.` or
    `..` parts.
  - Refused while the array is stopped. The array state is checked again at the end, and if it has
    stopped the result is thrown away, because every file would look removed.
  - Result in RAM: `orphans-<remote>.tsv` (the lines of the list that were not found) and
    `orphans.json` (counts and bytes per share, and whether the share's folder is gone altogether).
    Monthly cost is storage at the plan's class (`UcbEstimate::classCosts`). The page shows at most
    200 files at a time, with a filter by name.
  - The upload date of a file is not known here (the list holds the file's changed time), so the
    page does not say when a file's minimum storage time ends.
  - Marking files for removal by a bucket lifecycle rule is a possible follow-up; it is NOT built.
    The plugin still has no code path that deletes or changes anything in the cloud.
  - UNVERIFIED on a real server.

---

## 5. Non-goals for v1 (put these in `ROADMAP.md`)

- Creating buckets, lifecycle rules, or IAM from the plugin (use the Terraform in `/terraform`).
- Restore UI / remote file browser.
- Providers other than GCS (B2 and S3 Deep Archive come next; the pricing-table design must allow them).
- Snapshot/versioned backups (that's restic/Backrest territory; Cloud Backup is an add-only archive).
- Automatic tarballing of finished subfolders inside a `copy` share (the `packed` plan mode covers whole folders).
- Reading actual GCP billing data.

---

## 6. Repository layout

```
unraid-cloud-backup-plugin/
├── SPEC.md                       ← this file
├── CLAUDE.md                     ← short working rules for Claude Code (see §10)
├── README.md                     ← user-facing install/usage
├── ROADMAP.md
├── plugin/
│   └── unraid-cloud-backup-plugin.plg             ← installer; version + SHA256 filled by CI
├── src/                          ← mirrors the target filesystem; packaged into the .txz
│   └── usr/local/emhttp/plugins/unraid-cloud-backup-plugin/
│       ├── UCB.page        ← parent (xmenu, tabs)
│       ├── UCB.Estimate.page
│       ├── UCB.Shares.page
│       ├── UCB.Schedule.page
│       ├── UCB.History.page
│       ├── UCB.CloudOnly.page
│       ├── UCB.Help.page
│       ├── include/
│       │   ├── Config.php        ← read/write cfg files, defaults
│       │   ├── Estimate.php      ← pure cost math (unit-tested)
│       │   ├── Actions.php       ← AJAX endpoint: start scan, dry run, run, stop, status
│       │   └── Rclone.php        ← listremotes, config dump validation (no secrets out)
│       ├── scripts/
│       │   ├── lib.sh
│       │   ├── scan.sh
│       │   └── run.sh
│       ├── event/
│       │   └── stopping_svcs
│       ├── default.cfg / default-pricing.cfg   ← merged under /boot/config/plugins/<id>/<id>.cfg by parse_plugin_cfg()
│       └── images/unraid-cloud-backup-plugin.png
├── build/
│   └── mkpkg.sh                  ← builds unraid-cloud-backup-plugin-<ver>-noarch-1.txz with root:root ownership
├── terraform/
│   ├── main.tf                   ← buckets, SA, IAM, optional budget
│   ├── variables.tf
│   └── outputs.tf
├── tests/
│   ├── fixtures/                 ← fake /mnt/user tree generator
│   ├── scan.bats
│   ├── run.bats                  ← uses a local rclone remote (type=local) as fake GCS
│   ├── guardrails.bats           ← greps for forbidden rclone verbs
│   └── EstimateTest.php
└── .github/workflows/
    ├── ci.yml                    ← shellcheck, bats, php -l, phpunit (or plain php asserts)
    └── release.yml               ← on tag: build txz, sha256, patch .plg, attach to release
```

Packaging: `tar --owner=0 --group=0 -C src -cJf unraid-cloud-backup-plugin-$VER-noarch-1.txz .`. Confirm this installs
cleanly with `upgradepkg --install-new` on Unraid; if not, mirror how reference plugins build.

The `.plg` downloads the `.txz` from the GitHub release URL, checks the SHA256, installs it, creates
`/boot/config/plugins/unraid-cloud-backup-plugin/` with default configs if missing, runs `update_cron`, and on
remove deletes the cron file, runs `update_cron`, and removes the package (leaving user config on
flash unless the user deletes it).

---

## 7. GCP setup (Terraform + one-time rclone config)

`/terraform/main.tf` should create:

```hcl
variable "project_id" {}
variable "region"      { default = "us-central1" }
variable "name_prefix" { default = "unraid-cloud-backup" }
variable "rolling_delete_age_days" { default = 35 }

resource "google_storage_bucket" "archive" {
  name                        = "${var.name_prefix}-archive-${random_id.suffix.hex}"
  project                     = var.project_id
  location                    = upper(var.region)
  storage_class               = "ARCHIVE"
  uniform_bucket_level_access = true
  public_access_prevention    = "enforced"
  soft_delete_policy { retention_duration_seconds = 0 }
  versioning { enabled = false }
}

resource "google_storage_bucket" "rolling" {
  name                        = "${var.name_prefix}-rolling-${random_id.suffix.hex}"
  project                     = var.project_id
  location                    = upper(var.region)
  storage_class               = "NEARLINE"
  uniform_bucket_level_access = true
  public_access_prevention    = "enforced"
  soft_delete_policy { retention_duration_seconds = 0 }
  lifecycle_rule {
    condition { age = var.rolling_delete_age_days }
    action    { type = "Delete" }
  }
}

resource "random_id" "suffix" { byte_length = 3 }

resource "google_service_account" "uploader" {
  account_id   = "cloud-backup-uploader"
  display_name = "Unraid Cloud Backup uploader"
  project      = var.project_id
}

# objectAdmin is needed because rclone may overwrite (rolling) and list.
# The real terraform/main.tf adds var.archive_create_only (see hardening note below)
# and var.archive_old_version_days (object versioning on the archive bucket, so a
# plan that overwrites keeps the replaced copies; restore through crypt UNVERIFIED).
resource "google_storage_bucket_iam_member" "archive_rw" {
  bucket = google_storage_bucket.archive.name
  role   = "roles/storage.objectAdmin"
  member = "serviceAccount:${google_service_account.uploader.email}"
}
resource "google_storage_bucket_iam_member" "rolling_rw" {
  bucket = google_storage_bucket.rolling.name
  role   = "roles/storage.objectAdmin"
  member = "serviceAccount:${google_service_account.uploader.email}"
}

# Optional: google_billing_budget with a $10/month alert (needs billing_account var).
```

Hardening idea to evaluate (document it, don't block v1 on it): for the archive bucket, grant only
`roles/storage.objectCreator` plus `objectViewer`, so the credentials on the flash drive
**cannot delete** archived data even if the server is compromised (ransomware protection). Test
whether rclone `copy --immutable` works with create-only permissions; if it does, make this the
default for the archive bucket.

One-time rclone setup the Help tab and README walk through:

```bash
# 1. Service account key → keep it on flash (FAT32: no perms; note the risk in docs)
mkdir -p /boot/config/plugins/unraid-cloud-backup-plugin/keys
#    copy sa.json there

# 2. Underlying GCS remotes
rclone config create gcs-archive "google cloud storage" \
  service_account_file=/boot/config/plugins/unraid-cloud-backup-plugin/keys/sa.json \
  bucket_policy_only=true no_check_bucket=true --non-interactive
rclone config create gcs-rolling "google cloud storage" \
  service_account_file=/boot/config/plugins/unraid-cloud-backup-plugin/keys/sa.json \
  bucket_policy_only=true no_check_bucket=true --non-interactive

# 3. Crypt remotes on top. SAVE BOTH PASSWORDS in a password manager.
#    --obscure forces rclone to obscure the values it is given.
rclone config create backup-archive crypt remote=gcs-archive:<archive-bucket-name> \
  filename_encryption=standard directory_name_encryption=true \
  password="$PASSWORD" password2="$SALT" --obscure --non-interactive
rclone config create backup-rolling crypt remote=gcs-rolling:<rolling-bucket-name> \
  filename_encryption=standard directory_name_encryption=true \
  password="$PASSWORD" password2="$SALT" --obscure --non-interactive
```

Passwords passed this way are briefly visible in `ps`; interactive `rclone config` avoids that.
Syntax is from the rclone docs (see `docs/rclone-gcs-notes.md`) and still needs one real run to confirm.

---

## 8. Build plan (phases, each ending in something testable on a real Unraid server)

### Phase 0: Repo, tooling, research (no Unraid needed)
- Scaffold the repo layout above, CI with shellcheck + bats + `php -l`.
- **Read the reference plugins in §11** and write `docs/unraid-notes.md` summarizing the real
  conventions (`.plg` structure, page headers, tab menus, form posting, cron, events, notify). Fix
  anything in this spec that turns out to be wrong, and note it in that file.
- Done when: CI passes on an empty skeleton, and the notes file exists.

### Phase 1: Scanner + estimator, CLI only
- `scan.sh` → JSON (with tests against a generated fixture tree, including empty-arg handling,
  share names with spaces, empty shares, and excluded shares).
- `Estimate.php` pure functions + tests (known inputs → known dollars).
- A CLI wrapper `cloud-backup-estimate` that prints the same table the prototype printed.
- Done when: it runs on a real server via SSH and the numbers match the prototype report
  (total size and file count agree with an independent `find`/`du` count; see Appendix A for a worked example).

### Phase 2: Installable plugin with Estimate + Shares tabs
- `.plg`, packaging, release workflow, parent page + Estimate tab (start scan, progress, table) +
  Shares & Tiers tab (dropdowns, live total, save).
- Done when: installable from a GitHub release URL via *Plugins → Install Plugin*, survives a
  reboot with settings intact, and uninstalls cleanly.

### Phase 3: Runner, schedule, guardrails
- Schedule & Remotes tab, `run.sh`, lock, pre-flight checks, dry run, notifications, history line,
  stop button, array-stop event hook, forbidden-verb guard test.
- `run.bats` uses rclone `local` remotes in a temp dir as fake buckets, and an rclone crypt
  remote over that, so the whole flow is tested without GCS.
- Done when: a dry run then a real run against a **small test share** and the real buckets
  succeed, `--immutable` conflicts are reported correctly (edit a file, rerun), and stopping the
  array mid-run is handled.

### Phase 4: History, footprint, help, polish
- History tab, cloud footprint card, Help/Restore tab, README with screenshots, ROADMAP.
- Done when: a real weekly schedule runs unattended for the chosen shares.

---

## 9. Development loop on a test server

- **Fast iteration:** `scp -r src/usr/local/emhttp/plugins/unraid-cloud-backup-plugin root@<server>:/usr/local/emhttp/plugins/`
  then refresh the browser. This lives in RAM and disappears on reboot, which is fine for UI work.
- **Real install test:** tag a pre-release in GitHub → CI builds → install from the `.plg` raw URL.
- Logs: `/tmp/unraid-cloud-backup-plugin/`, plus `/var/log/syslog` for plugin install output.
- Use a dedicated test share (for example `backup-test` with a few hundred MB) and test buckets
  before pointing at real data.
- Claude Code cannot reach the server directly unless SSH access is set up for it. Default
  assumption: the maintainer runs the commands and pastes output back.

---

## 10. Working rules for Claude Code (copy into `CLAUDE.md`)

- Read `SPEC.md` and `docs/unraid-notes.md` before starting a phase. Stop at the end of each phase.
- Treat Unraid conventions as **unverified until confirmed in reference plugin source**. When this
  spec and real plugin source disagree, follow the source and update the spec.
- Bash: `set -euo pipefail`, quote everything, pass shellcheck, no bashisms that fail on Unraid's
  bash version (check it), and no Python (not present on stock Unraid). PHP is available (webGUI).
- Never add code paths that delete remote objects or local files. `tests/guardrails.bats` must
  pass.
- Never print or log secrets from `rclone config dump`; redact `password`, `password2`,
  `service_account_credentials`, and `token`.
- Keep flash writes minimal: config saves and one history line per run.
- All money math lives in `Estimate.php` with tests; the UI only displays it.
- Small commits with clear messages. Update `CHANGES` in the `.plg` for each release.

---

## 11. Reference material to study (Phase 0)

- Unraid webGUI source (dynamix pages, `update.php`, notify, `update_cron`): `github.com/unraid/webgui`
- Waseh rclone plugin (`.plg` structure, rclone install/config location): `github.com/Waseh/rclone-unraid`
- Community Applications / Appdata Backup plugins (Squid / Commifreak): settings pages, cron,
  notifications, tabbed UIs.
- Unassigned Devices (dlandon): event hooks, AJAX patterns.
- Unraid forum thread "Cloud Backup Plugin Beta" (EldonMcGuinness): prior art; check what
  it does and how Cloud Backup differs (cost awareness, tiering, guardrails).
- rclone docs: `copy`, `--immutable`, `--max-age`, `--bwlimit` timetables, `--use-json-log`,
  `crypt`, `gcs` backend options, `size --json`, exit codes.
- GCS docs: storage classes, minimum storage duration & early deletion, soft delete, lifecycle,
  pricing.


---

## Appendix A: Worked example (illustrative data, used as test fixtures)

A made-up server, with `appdata/system/domains/isos` excluded. Dollar figures use the default
pricing table in section 2.2.

| Share | GiB | Files | Churn (30d) | Suggested tier | $/mo | First-upload ops $ |
|---|---|---|---|---|---|---|
| videos-home | 600.0 | 300 | 0% | archive | 0.72 | 0.02 |
| photos | 100.0 | 15,000 | 0.1% | archive | 0.12 | 0.75 |
| documents | 8.0 | 120 | 1% | archive | 0.01 | 0.01 |
| ha-backups | 110.0 | 780 | 30% | rolling | see 4.1 (steady-state footprint) | 0.01 |
| media | 2000.0 | 900 | 2% | archive (user overrides to skip: re-downloadable) | 2.40 | 0.05 |
| downloads | 50.0 | 4,000 | 60% | skip | — | — |

`tests/EstimateTest.php` should assert these numbers.
