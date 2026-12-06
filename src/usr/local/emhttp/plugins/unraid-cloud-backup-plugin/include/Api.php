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
            if (isset($planShares[$entry['plan']])) {
                $planShares[$entry['plan']]++;
            }
        }
        $settings = UcbConfig::settings();
        $rclone = UcbRclone::info($settings);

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
            'array_started' => self::arrayStarted(),
            'rclone' => $rclone,
            'plan_notes' => (object)UcbRclone::planProblems($plans, $rclone),
            'plan_shares' => (object)$planShares,
            'plan_cron' => (object)array_map([UcbConfig::class, 'planCron'], $plans),
            'run' => UcbRunner::status(),
            'last_run' => UcbConfig::readJson(UcbConfig::tmpDir() . '/run-latest.json'),
            'footprint' => UcbFootprint::read($plans, $pricing),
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
        // Shares that are not in the current scan keep what was saved for them.
        $kept = [];
        foreach (UcbConfig::assignments() as $name => $entry) {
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
