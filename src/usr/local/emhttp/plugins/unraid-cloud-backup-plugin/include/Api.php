<?php
/**
 * Actions behind the web interface. Kept apart from Actions.php (the HTTP
 * entry point) so they can be tested from the command line.
 */
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Estimate.php';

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
        foreach ($assignments as $name => $entry) {
            $excludes[$name] = $entry['excludes'];
        }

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
            'settings' => UcbConfig::settings(),
            'array_started' => self::arrayStarted(),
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
        UcbConfig::savePlans($in, UcbConfig::pricing());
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
