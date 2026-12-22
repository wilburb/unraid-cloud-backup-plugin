<?php
/**
 * Actions behind the web interface. Kept apart from Actions.php (the HTTP
 * entry point) so they can be tested from the command line.
 */
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Estimate.php';
require_once __DIR__ . '/Rclone.php';
require_once __DIR__ . '/Runner.php';
require_once __DIR__ . '/Footprint.php';
require_once __DIR__ . '/Gcs.php';
require_once __DIR__ . '/Index.php';
require_once __DIR__ . '/Orphans.php';

final class UcbApi
{
    /**
     * @param array $post decoded request fields
     * @return array response, always with 'ok'
     */
    public static function handle(array $post): array
    {
        try {
            switch ((string)($post['action'] ?? '')) {
                case 'state':
                    return self::state();
                case 'scan_start':
                    return self::scanStart($post);
                case 'save_shares':
                    return self::saveShares($post);
                case 'save_plans':
                    return self::savePlans($post);
                case 'save_settings':
                    return self::saveSettings($post);
                case 'run_start':
                    return self::runStart($post);
                case 'run_stop':
                    return self::runStop();
                case 'history':
                    return ['ok' => true, 'runs' => UcbRunner::history()];
                case 'problems':
                    return ['ok' => true] + UcbRunner::problems((string)($post['log'] ?? ''));
                case 'footprint_start':
                    return self::footprintStart();
                case 'remote_create':
                    return self::remoteCreate($post);
                case 'browse':
                    return self::browse($post);
                case 'versions':
                    return self::versions($post);
                case 'restore_version':
                    return self::restoreVersion($post);
                case 'download_start':
                    return self::downloadStart($post);
                case 'index_start':
                    return self::indexStart($post);
                case 'search':
                    return self::search($post);
                case 'orphans_start':
                    return self::orphansStart($post);
                case 'orphans':
                    return self::orphans($post);
            }
            return ['ok' => false, 'error' => 'Unknown action.'];
        } catch (InvalidArgumentException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'Internal error: ' . $e->getMessage()];
        }
    }

    /** Everything the pages need, in one response. */
    public static function state(): array
    {
        $pricing = UcbConfig::pricing();
        $plans = UcbConfig::plans($pricing);
        $assignments = UcbConfig::assignments();
        $scan = UcbConfig::readJson(UcbConfig::tmpDir() . '/scan-latest.json');
        $started = self::arrayStarted();
        // A share removed since the scan is no longer listed. With the array stopped
        // no share folder can be seen, so the list is left as it was.
        if ($started && is_array($scan) && is_array($scan['shares'] ?? null)) {
            $scan['shares'] = array_values(array_filter($scan['shares'],
                fn($share) => !UcbConfig::shareGone((string)($share['name'] ?? ''))));
        }
        $estimate = null;
        if (is_array($scan) && isset($scan['shares'])) {
            $estimate = UcbEstimate::estimate($scan, $assignments, $plans, $pricing);
        }

        $classes = [];
        foreach ($pricing as $id => $rate) {
            $classes[$id] = ['label' => $rate['label'], 'min_days' => (int)$rate['min_days']];
        }
        $excludes = [];
        $planShares = array_fill_keys(array_keys($plans), 0);
        foreach ($assignments as $name => $entry) {
            $excludes[$name] = $entry['excludes'];
            if (isset($planShares[$entry['plan']]) && !($started && UcbConfig::shareGone((string)$name))) {
                $planShares[$entry['plan']]++;
            }
        }
        $settings = UcbConfig::settings();
        $rclone = UcbRclone::info($settings);
        $footprint = UcbFootprint::read($plans, $pricing);
        $index = UcbIndex::read($plans, $pricing, $footprint, $estimate);
        $index['remotes'] = (object)$index['remotes'];
        $orphans = UcbOrphans::read($plans, $pricing);
        $orphans['remotes'] = (object)$orphans['remotes'];

        return [
            'ok' => true,
            'scan' => is_array($scan) ? [
                'scanned_at' => $scan['scanned_at'] ?? null,
                'root' => $scan['root'] ?? null,
                'rolling_days' => $scan['rolling_days'] ?? null,
            ] : null,
            'scanning' => self::scanStatus(),
            'estimate' => $estimate,
            'plans' => (object)$plans,
            'classes' => $classes,
            'excludes' => (object)$excludes,
            'settings' => $settings,
            'array_started' => $started,
            'rclone' => $rclone,
            'plan_notes' => (object)UcbRclone::planProblems($plans, $rclone),
            'plan_shares' => (object)$planShares,
            'plan_cron' => (object)array_map([UcbConfig::class, 'planCron'], $plans),
            'run' => UcbRunner::status(),
            'last_run' => UcbConfig::readJson(UcbConfig::tmpDir() . '/run-latest.json'),
            'footprint' => $footprint,
            'index' => $index,
            'orphans' => $orphans,
            'download' => self::downloadStatus(),
        ];
    }

    /** @return array{running:bool, progress:string, error:string} */
    public static function scanStatus(): array
    {
        $tmp = UcbConfig::tmpDir();
        $progress = trim((string)@file_get_contents("$tmp/scan.progress"));
        $pid = (int)@file_get_contents("$tmp/scan.pid");
        $running = $pid > 0 && is_dir("/proc/$pid") && !str_starts_with($progress, 'done');
        $error = '';
        if (!$running && $progress !== '' && !str_starts_with($progress, 'done')) {
            $log = trim((string)@file_get_contents("$tmp/scan.log"));
            $lines = $log === '' ? [] : explode("\n", $log);
            $error = $lines ? (string)end($lines) : 'The scan stopped unexpectedly.';
        }
        return ['running' => $running, 'progress' => $progress, 'error' => $error];
    }

    public static function arrayStarted(): bool
    {
        $ini = getenv('CB_VAR_INI') ?: '/var/local/emhttp/var.ini';
        $var = is_readable($ini) ? @parse_ini_file($ini) : false;
        return is_array($var) && ($var['mdState'] ?? '') === 'STARTED' && ($var['fsState'] ?? '') === 'Started';
    }

    private static function scanStart(array $post): array
    {
        if (self::scanStatus()['running']) {
            return ['ok' => false, 'error' => 'A scan is already running.'];
        }
        if (!self::arrayStarted()) {
            return ['ok' => false, 'error' => 'The array is not started, so there are no shares to scan.'];
        }
        $settings = UcbConfig::saveSettings(['scan_excludes' => $post['scan_excludes'] ?? UcbConfig::settings()['scan_excludes']]);

        // The rolling footprint is measured for the longest retention among rolling plans.
        $days = 35;
        foreach (UcbConfig::plans(UcbConfig::pricing()) as $plan) {
            if ($plan['mode'] === 'rolling') {
                $days = max($days, (int)$plan['retention_days']);
            }
        }

        $tmp = UcbConfig::tmpDir();
        if (!is_dir($tmp)) {
            mkdir($tmp, 0777, true);
        }
        file_put_contents("$tmp/scan.progress", "starting\n");
        $cmd = 'setsid ' . escapeshellarg(UcbConfig::pluginDir() . '/scripts/scan.sh')
            . ' --rolling-days ' . (int)$days
            . ' --exclude ' . escapeshellarg($settings['scan_excludes'])
            . ' >/dev/null 2>' . escapeshellarg("$tmp/scan.log") . ' &';
        exec($cmd);
        return ['ok' => true];
    }

    private static function saveShares(array $post): array
    {
        $in = self::jsonField($post, 'shares');
        $plans = UcbConfig::plans(UcbConfig::pricing());
        // Shares that are not in the current scan keep what was saved for them,
        // unless the share itself has been removed.
        $started = self::arrayStarted();
        $kept = [];
        foreach (UcbConfig::assignments() as $name => $entry) {
            if ($started && UcbConfig::shareGone((string)$name)) {
                continue;
            }
            if (!isset($plans[$entry['plan']])) {
                $entry['plan'] = '';
            }
            $kept[$name] = $entry;
        }
        UcbConfig::saveAssignments($in + $kept, $plans);
        return self::state();
    }

    private static function savePlans(array $post): array
    {
        $in = self::jsonField($post, 'plans');
        $plans = UcbConfig::savePlans($in, UcbConfig::pricing());
        UcbConfig::applyCron($plans, UcbConfig::settings());
        return self::state();
    }

    // ---- backup runs --------------------------------------------------------

    private static function saveSettings(array $post): array
    {
        $in = self::jsonField($post, 'settings');
        unset($in['scan_excludes']);
        $settings = UcbConfig::saveSettings($in);
        UcbConfig::applyCron(UcbConfig::plans(UcbConfig::pricing()), $settings);
        return self::state();
    }

    private static function runStart(array $post): array
    {
        if (UcbRunner::status()['running']) {
            return ['ok' => false, 'error' => 'A backup run is already in progress.'];
        }
        if (!self::arrayStarted()) {
            return ['ok' => false, 'error' => 'The array is not started.'];
        }
        $plans = UcbConfig::plans(UcbConfig::pricing());
        $plan = (string)($post['plan'] ?? '');
        if ($plan !== '' && !isset($plans[$plan])) {
            return ['ok' => false, 'error' => 'That plan does not exist.'];
        }
        $dry = filter_var($post['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN);
        // Fails here, with a readable message, if there is nothing to run.
        $jobs = UcbRunner::jobs($plans, UcbConfig::assignments(), null, $plan === '' ? null : [$plan]);
        if ($jobs === []) {
            return ['ok' => false, 'error' => 'No share is assigned to this plan yet. Choose plans on the Shares and Plans tab and save.'];
        }

        $tmp = UcbConfig::tmpDir();
        if (!is_dir($tmp)) {
            mkdir($tmp, 0777, true);
        }
        $cmd = 'setsid ' . escapeshellarg(UcbConfig::pluginDir() . '/scripts/run.sh')
            . ($plan !== '' ? ' --plan ' . escapeshellarg($plan) : '')
            . ($dry ? ' --dry-run' : '')
            . ' >/dev/null 2>' . escapeshellarg("$tmp/run.log") . ' &';
        exec($cmd);
        // Give the script a moment to take the lock so the next poll sees it running.
        usleep(300000);
        return self::state();
    }

    private static function runStop(): array
    {
        $status = UcbRunner::status();
        if (!$status['running']) {
            return ['ok' => false, 'error' => 'No backup run is in progress.'];
        }
        $pid = (int)$status['pid'];
        $cmdline = (string)@file_get_contents("/proc/$pid/cmdline");
        if (!str_contains($cmdline, 'run.sh')) {
            return ['ok' => false, 'error' => 'The running process is not a backup run.'];
        }
        exec('kill -TERM ' . $pid . ' 2>/dev/null');
        return ['ok' => true];
    }

    // ---- cloud footprint ----------------------------------------------------

    private static function footprintStart(): array
    {
        $plans = UcbConfig::plans(UcbConfig::pricing());
        $now = UcbFootprint::read($plans, UcbConfig::pricing());
        if ($now['running']) {
            return ['ok' => false, 'error' => 'A measurement is already running.'];
        }
        if ($now['remotes'] === []) {
            return ['ok' => false, 'error' => 'No plan has a remote yet, so there is nothing to measure.'];
        }
        if ($now['wait'] > 0) {
            return ['ok' => false, 'error' => sprintf('Measured less than an hour ago. Try again in %d minutes.', (int)ceil($now['wait'] / 60))];
        }
        if (UcbRclone::bin() === '') {
            return ['ok' => false, 'error' => 'rclone is not installed.'];
        }
        $tmp = UcbConfig::tmpDir();
        if (!is_dir($tmp)) {
            mkdir($tmp, 0777, true);
        }
        $cmd = 'setsid ' . escapeshellarg(getenv('CB_PHP') ?: 'php') . ' '
            . escapeshellarg(UcbConfig::pluginDir() . '/scripts/footprint.php')
            . ' >/dev/null 2>' . escapeshellarg("$tmp/footprint.log") . ' &';
        exec($cmd);
        usleep(300000);
        return self::state();
    }

    // ---- adding a remote ------------------------------------------------------

    /** Add an encrypted remote from the form. The reply never repeats the key or the passwords. */
    private static function remoteCreate(array $post): array
    {
        $settings = UcbConfig::settings();
        $info = UcbRclone::info($settings);
        if (!$info['installed']) {
            return ['ok' => false, 'error' => 'rclone is not installed.'];
        }
        $new = UcbRclone::checkNewRemote($post, $info['remotes']);
        $made = UcbRclone::createRemote($settings, $new);
        unset($new);
        return self::state() + ['created' => $made];
    }

    // ---- restore: browse, old versions, download ------------------------------

    /**
     * The remote named in a request. Only remotes that a plan uploads to can be browsed.
     *
     * @return array{0:string, 1:string} remote name and the storage class of its plans
     */
    private static function restoreRemote(array $post): array
    {
        $remote = (string)($post['remote'] ?? '');
        $targets = UcbFootprint::targets(UcbConfig::plans(UcbConfig::pricing()));
        if (!isset($targets[$remote])) {
            throw new InvalidArgumentException('Choose a remote that one of the plans uploads to.');
        }
        return [$remote, $targets[$remote]['class']];
    }

    private static function browse(array $post): array
    {
        [$remote] = self::restoreRemote($post);
        $path = UcbRclone::cleanPath($post['path'] ?? '');
        $settings = UcbConfig::settings();
        $list = UcbRclone::listFolder($settings, $remote, $path);
        $info = UcbRclone::info($settings)['remotes'][$remote] ?? null;
        return ['ok' => true, 'remote' => $remote, 'path' => $path, 'entries' => $list['entries'], 'truncated' => $list['truncated'],
            'versions' => is_array($info) && $info['encrypted'] && $info['base_type'] === 'google cloud storage'];
    }

    /**
     * The stored versions of one file, with what restoring each would cost.
     *
     * @return array{0:array, 1:array, 2:string} versions, the bucket target, the object's name in the bucket
     */
    private static function versionList(string $remote, string $class, string $path): array
    {
        if ($path === '') {
            throw new InvalidArgumentException('Choose a file.');
        }
        $settings = UcbConfig::settings();
        $target = UcbRclone::gcsTarget($settings, $remote);
        $name = ($target['prefix'] !== '' ? $target['prefix'] . '/' : '') . UcbRclone::encryptedPath($settings, $remote, $path);
        $rate = UcbConfig::pricing()[$class] ?? null;
        $versions = [];
        foreach (UcbGcs::versions($target['key'], $target['bucket'], $name) as $v) {
            $size = UcbGcs::plainSize($v['size']);
            $costs = $rate ? UcbEstimate::versionCopyCosts($size, $rate) : ['fee' => 0.0, 'monthly' => 0.0, 'min_days' => 0];
            $versions[] = ['generation' => $v['generation'], 'uploaded' => $v['uploaded'], 'current' => $v['current'], 'size' => $size,
                'restored_as' => UcbGcs::restoredName($path, $v['uploaded'])] + $costs;
        }
        return [$versions, $target, $name];
    }

    private static function versions(array $post): array
    {
        [$remote, $class] = self::restoreRemote($post);
        $path = UcbRclone::cleanPath($post['path'] ?? '');
        [$versions] = self::versionList($remote, $class, $path);
        return ['ok' => true, 'path' => $path, 'versions' => $versions];
    }

    /** Copy one old version to a new name beside the file. Nothing is replaced. */
    private static function restoreVersion(array $post): array
    {
        [$remote, $class] = self::restoreRemote($post);
        $path = UcbRclone::cleanPath($post['path'] ?? '');
        $generation = (string)($post['generation'] ?? '');
        [$versions, $target, $name] = self::versionList($remote, $class, $path);
        $chosen = null;
        foreach ($versions as $v) {
            if ($v['generation'] === $generation) {
                $chosen = $v;
            }
        }
        if ($chosen === null) {
            return ['ok' => false, 'error' => 'That version is no longer in the bucket.'];
        }
        $prefix = $target['prefix'] !== '' ? $target['prefix'] . '/' : '';
        $to = $prefix . UcbRclone::encryptedPath(UcbConfig::settings(), $remote, $chosen['restored_as']);
        UcbGcs::copyVersion($target['key'], $target['bucket'], $name, $generation, $to);
        return ['ok' => true, 'restored' => $chosen['restored_as']];
    }

    /** @return array{active:bool, running:bool, ok:bool, remote:string, path:string, dest:string, error:string} */
    public static function downloadStatus(): array
    {
        $tmp = UcbConfig::tmpDir();
        $job = UcbConfig::readJson("$tmp/download.json");
        $out = ['active' => false, 'running' => false, 'ok' => false, 'remote' => '', 'path' => '', 'dest' => '', 'error' => ''];
        if (!is_array($job)) {
            return $out;
        }
        $out = ['active' => true, 'remote' => (string)($job['remote'] ?? ''), 'path' => (string)($job['path'] ?? ''),
            'dest' => (string)($job['dest'] ?? '')] + $out;
        $rc = trim((string)@file_get_contents("$tmp/download.rc"));
        $pid = (int)@file_get_contents("$tmp/download.pid");
        if ($rc === 'running') {
            $out['running'] = $pid > 0 && is_dir("/proc/$pid");
            if (!$out['running']) {
                $out['error'] = 'The download stopped unexpectedly.';
            }
        } elseif ($rc === '0') {
            $out['ok'] = true;
        } else {
            $log = trim((string)@file_get_contents("$tmp/download.log"));
            $lines = $log === '' ? [] : explode("\n", $log);
            $out['error'] = substr($lines ? (string)end($lines) : "rclone stopped with exit code $rc.", 0, 400);
        }
        return $out;
    }

    /** Download a file or folder from the cloud into the restore folder. Existing local files are skipped. */
    private static function downloadStart(array $post): array
    {
        [$remote] = self::restoreRemote($post);
        $path = UcbRclone::cleanPath($post['path'] ?? '');
        $isDir = filter_var($post['dir'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($path === '') {
            return ['ok' => false, 'error' => 'Choose a file or folder.'];
        }
        if (self::downloadStatus()['running']) {
            return ['ok' => false, 'error' => 'A download is already running.'];
        }
        $settings = UcbConfig::settings();
        $root = $settings['restore_dir'];
        if ($root === '') {
            return ['ok' => false, 'error' => 'Set a restore folder first.'];
        }
        if (!is_dir($root)) {
            return ['ok' => false, 'error' => "The restore folder $root does not exist. Create it first."];
        }
        $bin = UcbRclone::bin();
        $config = UcbRclone::configPath($settings);
        if ($bin === '' || $config === '') {
            return ['ok' => false, 'error' => 'rclone or its config file was not found.'];
        }

        $tmp = UcbConfig::tmpDir();
        if (!is_dir($tmp)) {
            mkdir($tmp, 0777, true);
        }
        $dest = "$root/$remote/$path";
        // --ignore-existing: a file that is already in the restore folder is never replaced.
        $rclone = escapeshellarg($bin) . ' --config ' . escapeshellarg($config) . ' ' . ($isDir ? 'copy' : 'copyto') . ' '
            . escapeshellarg("$remote:$path") . ' ' . escapeshellarg($dest) . ' --ignore-existing'
            . ' --transfers ' . (int)$settings['transfers'] . ' --log-level INFO --log-file ' . escapeshellarg("$tmp/download.log")
            . ($settings['bwlimit'] !== '' ? ' --bwlimit ' . escapeshellarg($settings['bwlimit']) : '');
        file_put_contents("$tmp/download.log", '');
        file_put_contents("$tmp/download.rc", "running\n");
        file_put_contents("$tmp/download.pid", "0\n");
        file_put_contents("$tmp/download.json", json_encode(['remote' => $remote, 'path' => $path, 'dest' => $dest, 'started' => time()]));
        $script = 'echo $$ > ' . escapeshellarg("$tmp/download.pid") . '; ' . $rclone . '; echo $? > ' . escapeshellarg("$tmp/download.rc");
        exec('setsid sh -c ' . escapeshellarg($script) . ' >/dev/null 2>&1 &');
        usleep(300000);
        return self::state();
    }

    // ---- restore: search by name -----------------------------------------------

    /**
     * List every file name on a remote, in the background. Listing costs a
     * little, so the request must say the estimate was shown and agreed to.
     */
    private static function indexStart(array $post): array
    {
        [$remote] = self::restoreRemote($post);
        if ((string)($post['agreed'] ?? '') !== '1') {
            return ['ok' => false, 'error' => 'Listing the files costs money. Confirm the estimate first.'];
        }
        if (UcbIndex::listing() !== '') {
            return ['ok' => false, 'error' => 'A file list is already being made.'];
        }
        if (UcbRclone::bin() === '') {
            return ['ok' => false, 'error' => 'rclone is not installed.'];
        }
        $tmp = UcbConfig::tmpDir();
        if (!is_dir($tmp)) {
            mkdir($tmp, 0777, true);
        }
        $cmd = 'setsid ' . escapeshellarg(getenv('CB_PHP') ?: 'php') . ' '
            . escapeshellarg(UcbConfig::pluginDir() . '/scripts/index.php') . ' ' . escapeshellarg($remote)
            . ' >/dev/null 2>' . escapeshellarg("$tmp/index.log") . ' &';
        exec($cmd);
        usleep(300000);
        return self::state();
    }

    /** Search the held file list of a remote. Asks nothing of the cloud. */
    private static function search(array $post): array
    {
        [$remote] = self::restoreRemote($post);
        $found = UcbIndex::search($remote, $post['q'] ?? '');
        $info = UcbRclone::info(UcbConfig::settings())['remotes'][$remote] ?? null;
        return ['ok' => true, 'remote' => $remote, 'versions' => is_array($info) && $info['encrypted'] && $info['base_type'] === 'google cloud storage'] + $found;
    }

    // ---- in the cloud but no longer on the server ---------------------------------

    /**
     * Compare the held file list of a remote with the shares, in the background.
     * Reads the shares only; nothing is asked of the cloud.
     */
    private static function orphansStart(array $post): array
    {
        [$remote] = self::restoreRemote($post);
        if (!self::arrayStarted()) {
            return ['ok' => false, 'error' => 'The array is not started, so the shares cannot be read.'];
        }
        if (UcbOrphans::comparing() !== '') {
            return ['ok' => false, 'error' => 'A comparison is already running.'];
        }
        if (UcbIndex::listing() === $remote) {
            return ['ok' => false, 'error' => 'The file list for this remote is being made. Try again when it has finished.'];
        }
        if (UcbIndex::listedEpoch($remote) === 0) {
            return ['ok' => false, 'error' => 'There is no file list for this remote yet. List its files first.'];
        }
        $tmp = UcbConfig::tmpDir();
        $cmd = 'setsid ' . escapeshellarg(getenv('CB_PHP') ?: 'php') . ' '
            . escapeshellarg(UcbConfig::pluginDir() . '/scripts/orphans.php') . ' ' . escapeshellarg($remote)
            . ' >/dev/null 2>' . escapeshellarg("$tmp/orphans.log") . ' &';
        exec($cmd);
        usleep(300000);
        return self::state();
    }

    /** Files from the last comparison. Reads the held result only. */
    private static function orphans(array $post): array
    {
        [$remote] = self::restoreRemote($post);
        return ['ok' => true, 'remote' => $remote] + UcbOrphans::rows($remote, $post['q'] ?? '');
    }

    /** Structured fields arrive as a JSON string in one form field. */
    private static function jsonField(array $post, string $key): array
    {
        $value = $post[$key] ?? null;
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        if (!is_array($value)) {
            throw new InvalidArgumentException("Missing or malformed \"$key\".");
        }
        return $value;
    }
}
