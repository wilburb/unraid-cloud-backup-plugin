# Unraid plugin conventions (verified against source)

Checked 2026-12-04 by reading these repositories: `unraid/webgui` (master), `Waseh/rclone-unraid`,
`Commifreak/unraid-appdata.backup`, `unraid/unassigned.devices` (UD), `Squidly271/community.applications`
(CA), `unraid/unraid-tailscale`, `dkaser/unraid-plugin-release-action`, and the release notes in
`unraid/docs`. File paths below are relative to each repo. emhttpd is closed source, so anything it
does internally is marked UNVERIFIED.

rclone and Google Cloud Storage facts are in [rclone-gcs-notes.md](rclone-gcs-notes.md).

## Corrections to the original spec

| Spec said | Source says | What we do |
|---|---|---|
| rclone is built in from Unraid 7.3 | Built in from **7.2.0** (1.70.1). Its config only persists across reboots from **7.3.0**. | Detect with `command -v rclone`; always pass `--config` explicitly (see "rclone on Unraid"). |
| `.plg` checks an MD5 | `<SHA256>` is supported and checked before `<MD5>` | Use SHA256. |
| Package is `<name>-<ver>.txz` | Slackware names are `name-version-arch-build` | `unraid-cloud-backup-plugin-<ver>-noarch-1.txz`. No hyphens in the version. |
| Global settings in `coldstore.cfg` | `parse_plugin_cfg()` requires `/boot/config/plugins/<name>/<name>.cfg`, with defaults in `<plugdir>/default.cfg` | `unraid-cloud-backup-plugin.cfg` + shipped `default.cfg`. |
| Pages named `ColdStore*.page` | Page names are global across all plugins. An older plugin (`EldonMcGuinness/UnraidCloudBackup`) already owns `CloudBackup` | Pages are `UCB.page`, `UCB.Estimate.page`, and so on. |
| Array is up when `mdState="STARTED"` | True, but plugins that need mounted shares also test `fsState="Started"` | Require both. |
| Background jobs via `nohup`/`setsid` | All of `&`, `nohup`, `setsid`, and `at now` are used in real plugins | `setsid` + redirect; UI polls status files in `/tmp`. |
| Egress is $0.12/GB for the first TB | $0.12/GiB up to 10 TiB | See rclone-gcs-notes.md. |

## `.plg` file

Parsed by `webgui/emhttp/plugins/dynamix.plugin.manager/scripts/plugin`.

- Root attributes: `name` and `version` are mandatory; `author`, `pluginURL`, `min`, `max` (compared
  with `version_compare` against the Unraid version), `launch`, `icon`, `support`.
- One string must be shared by: the `.plg` file basename, the `name` attribute,
  `/usr/local/emhttp/plugins/<name>/`, and `/boot/config/plugins/<name>/`. `update_cron`,
  `parse_plugin_cfg`, and icon lookup all key off it. Hyphens and long names are fine.
- `<FILE Name=...>`: installs by default; `Method="remove"` runs only on uninstall. Content comes from
  `<URL>`, `<INLINE>`, or `<LOCAL>`. `<SHA256>` is checked first, then `<MD5>`; a file that already
  exists with a matching hash is not downloaded again. `Mode="0755"` sets permissions.
- `Run="cmd"` executes `cmd <Name>`. With an `<INLINE>` and no `Name`, the content is written to a temp
  script and run. A non-zero exit aborts the install.
- Entities from the DOCTYPE are expanded in `<INLINE>` but **not** inside `<![CDATA[ ]]>`. Outside
  CDATA, `&` must be written `&amp;`.
- Install the package with `upgradepkg --install-new <txz>` (rclone, tailscale). Clean old packages
  with `rm -f $(ls /boot/config/plugins/<name>/<name>*.txz 2>/dev/null | grep -v '<version>')`.
- Remove block: `removepkg <package base name>`, `rm -rf` the emhttp dir, `/usr/local/sbin/update_cron`.
- `launch=` is a WebGUI path without a leading slash; the last segment is a `.page` basename
  (`Settings/rclone`, `Settings/AB.Main`).
- `icon=`: ends in `.png` → `plugins/<name>/images/<icon>`; starts with `icon-` → Unraid icon font;
  otherwise Font Awesome with `fa-` prefixed. Absent → `plugins/<name>/images/<name>.png`.
- Versions are `YYYY.MM.DD` with a letter suffix for same-day releases. They are compared with plain
  `strcmp`, so keep them zero-padded and never change format.

## Building and releasing the package

- `install/slack-desc` is **not** required; the UD and rclone packages contain only `./usr/...`.
- Files are owned root:root. Event scripts and anything executed must be mode 0755.
- Modern plugins build on `ubuntu-latest` with GNU tar:
  `tar --owner=0 --group=0 -cJf <name>-<ver>-noarch-1.txz *` (`dkaser/unraid-plugin-release-action`).
  Older ones run `makepkg -l y -c y` on an Unraid box and commit the `.txz`.
- Tailscale's release action renders the `.plg` from a template and commits it back to the repo;
  appdata.backup validates tags with `^[0-9]{4}\.[0-9]{2}\.[0-9]{2}([a-z][0-9]*)?$`.
- Ours: `.github/workflows/release.yml` builds on a version tag, patches `version` and `sha256` in
  `plugin/unraid-cloud-backup-plugin.plg`, commits that to `main`, and attaches the `.txz` to the release.

## `.page` files

Parsed by `dynamix/include/PageBuilder.php`: the file is split on `"\n---\n"`; the header is an INI
string; the page name is the file basename.

- Header keys: `Menu` (space-separated `Parent[:rank]`), `Title`, `Icon`, `Tag` (tab icon), `Type`
  (`menu` or `xmenu`), `Tabs` (`true`/`false`), `Markdown` (`"false"` disables Markdown processing),
  `Cond` (PHP expression). Others exist: `Nchan`, `Code`, `Focus`, `Eval`, `Lock`, `Load`.
- Settings sections: `Menu="Utilities"` (User Utilities; used by rclone, UD, appdata.backup),
  `NetworkServices`, `OtherSettings` (System Settings), `UserPreferences`.
- Tabs: parent has `Type="xmenu"` and `Tabs="true"` and usually no body; each child has
  `Menu="<ParentPageName>:<n>"` and a `Title`. A page without a `Title` gets no tab.

```
# AB.Main.page (appdata.backup)        # AB.Settings.page
Menu="Utilities"                       Menu="AB.Main:1"
Type="xmenu"                           Title="Settings"
Title="Backup/Restore Appdata"         Tag="icon-archive"
Icon="shield"                          ---
Tabs="true"                            <?php include('.../settings.php'); ?>
```

## Settings forms and config files

`webgui/emhttp/update.php`:

- `#file`: a relative value is prefixed with `/boot/config/plugins/`. Values are written as `key="value"`.
- `#section` writes into an INI `[section]`. `#cleanup` drops empty values.
- `#default` restores from `<plugdir>/default.cfg`.
- `#include`: PHP run before saving (must be inside the docroot; can set `$save=false`).
- `#command` + `#arg[n]`: run after saving; must resolve inside `/usr/local/emhttp`; args are shell-escaped.
- `parse_plugin_cfg($plugin, $sections=false)` (`dynamix/include/Wrappers.php`) merges
  `<plugdir>/default.cfg` with `/boot/config/plugins/<plugin>/<plugin>.cfg`.

CSRF:

- Every PHP POST is checked by the auto-prepended `dynamix/include/local_prepend.php`; plugin
  endpoints do not validate the token themselves.
- The layout adds a hidden `csrf_token` to every `<form>`, and a global `$.ajaxPrefilter` adds it to
  every same-origin jQuery POST, so `$.post('/plugins/<name>/include/Actions.php', {...})` just works.
- **GET requests are not checked.** State-changing actions must refuse anything but POST. nginx serves
  any `.php` under the plugin dir, so CLI-only scripts should exit unless `PHP_SAPI === 'cli'`.

## Cron

`/usr/local/sbin/update_cron` concatenates `/boot/config/plugins/<plg-basename>/*.cron` for every
installed plugin and replaces root's crontab. Write the `.cron` file, then run `update_cron`; also run
it in the remove block. Never write to `/etc/cron.d` directly. The helper
`parse_cron_cfg($plugin, $job, $text)` does both steps (and deletes the file when `$text` is empty).

## Notifications

```
/usr/local/emhttp/webGui/scripts/notify -e "event" -s "subject" -d "description" \
    -i "normal|warning|alert" [-m "message"] [-l "/Settings/UCB"] [-x]
```

`-l` adds a link, `-x` keeps a single ticket per event. In `-m`, a literal `\n` becomes a line break.

## Array state

`/var/local/emhttp/var.ini` has `mdState` (`STARTED`, `STOPPED`, `NEW_ARRAY`, `ERROR:*`, …) and
`fsState` (`Started`, `Stopped`, `Starting`, …). CA tests `mdState == "STARTED"`; appdata.backup tests
`fsState == 'Started'`. The complete list of values is UNVERIFIED.

## Event hooks

`/usr/local/sbin/emhttp_event` runs, for each plugin, `event/<event>` if it is an executable file, or
every executable inside it if it is a directory. **emhttp blocks until the script returns**, so hooks
must be quick or time-bounded.

- Stop sequence as documented in the script: `stopping`, `stopping_libvirt`, `stopping_docker`,
  `stopping_svcs`, `unmounting_disks`, `stopping_array`, `stopped`. The real firing order is
  UNVERIFIED (closed source).
- `stopping_svcs` is real and is what UD uses to unmount its devices. `unmounting_disks` fires after
  services stop and before unmount.
- Start sequence: `starting`, `array_started`, `disks_mounted`, `svcs_restarted`, `docker_started`,
  `libvirt_started`, `started`.

## Background jobs and progress

- appdata.backup: `exec('php .../backup.php > /dev/null &')`, with state in files under
  `/tmp/appdata.backup/` and a UI that polls an HTTP endpoint every second.
- Core webgui uses `setsid bash -c ... &` so the job leaves php-fpm's process group.
- nchan publishing exists but only core and CA use it. Plain polling is the simpler, proven route.

## Runtime versions

| Unraid | bash | PHP | rclone (built in) |
|---|---|---|---|
| 7.0.0 | 5.2 | 8.3 | none |
| 7.2.0 | 5.3 | 8.3 | 1.70.1 |
| 7.3.0 | 5.3 | 8.4 | 1.72.0 |
| 7.4.1 | — | 8.4 | 1.76.0 |

Code must run on PHP 8.3 and 8.4 and bash 5.2+. Python does not appear in any 7.x package list.

## rclone on Unraid

- Built in from 7.2.0. From 7.3.0, `/root/.config/rclone` is a symlink to `/boot/config/rclone/root`,
  so the built-in config is `/boot/config/rclone/root/rclone.conf` (`webgui/sbin/rclone_config_init`).
- The Waseh plugin installs `/usr/sbin/rclone` as a wrapper around `rcloneorig --config
  /boot/config/plugins/rclone/.rclone.conf`.
- With both present, which `rclone` wins depends on `PATH`, and they read different config files. The
  plugin therefore stores the config path as a setting (auto-detected once with `rclone config file`,
  editable) and passes `--config` on every call.
- Minimum rclone: 1.63 for the JSON log fields we parse; 1.70+ recommended.

## Prior art

`EldonMcGuinness/UnraidCloudBackup` (forum thread "Cloud Backup Plugin Beta", last pushed 2024): plugin
name `CloudBackup`, page `Settings/CloudBackup`. It schedules rclone copy/move/sync jobs to Google
Drive, Dropbox, and Box, and bundles its own rclone binary. It has no storage-class or cost awareness
and allows destructive modes. No id collision with this plugin, but we must not use `CloudBackup` as a
page or folder name.

## Confirmed on a real server (2026-12-04)

- Install from the release `.plg` URL, the Settings entry under User Utilities, tabbed pages, and
  jQuery POSTs to `include/Actions.php` all work as described above.
- Settings on the flash drive survive an Unraid OS update and reboot; the plugin is reinstalled from
  the flash drive at boot.
- The `notify` call works (normal and warning notifications seen after runs).
- Not yet confirmed: `update_cron` picking up the generated cron file, and the
  `stopping_svcs` hook firing while a run is active.
