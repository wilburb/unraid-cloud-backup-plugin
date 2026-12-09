<?php
/**
 * Reads and writes the plugin's configuration. Paths can be overridden with
 * environment variables for tests. Writes go to the flash drive, so they are
 * small, rare, and atomic.
 */
require_once __DIR__ . '/Estimate.php';

final class UcbConfig
{
    public const PLUGIN = 'unraid-cloud-backup-plugin';

    public const SCHEDULES = ['daily', 'weekly', 'monthly', 'custom'];

    public const DEFAULT_SCAN_EXCLUDES = 'appdata system domains isos';

    /** Preset schedules run at 02:00: every day, on Sundays, or on the 1st. */
    public const PRESET_CRON = ['daily' => '0 2 * * *', 'weekly' => '0 2 * * 0', 'monthly' => '0 2 1 * *'];

    /** Skipped in every share unless the user changes the list: desktop clutter from macOS and Windows. */
    public const DEFAULT_GLOBAL_EXCLUDES = "._*\n.DS_Store\nThumbs.db\ndesktop.ini";

    public const SETTING_DEFAULTS = [
        'scan_excludes' => self::DEFAULT_SCAN_EXCLUDES,
        'global_excludes' => self::DEFAULT_GLOBAL_EXCLUDES,
        'rclone_config' => '',
        'bwlimit' => '',
        'transfers' => 8,
        'checkers' => 16,
        'schedules_enabled' => false,
        'restore_dir' => '',
    ];

    private const RATE_KEYS = ['storage_gib_month', 'min_days', 'class_a_per_1k', 'retrieval_gib', 'egress_gib'];

    public static function pluginDir(): string
    {
        return getenv('CB_PLUGIN_DIR') ?: dirname(__DIR__);
    }

    public static function configDir(): string
    {
        return getenv('CB_CONFIG_DIR') ?: '/boot/config/plugins/' . self::PLUGIN;
    }

    public static function tmpDir(): string
    {
        return getenv('CB_TMP_DIR') ?: '/tmp/' . self::PLUGIN;
    }

    /** The folder that holds the shares, as in scripts/lib.sh. */
    public static function userRoot(): string
    {
        return rtrim(getenv('CB_USER_ROOT') ?: '/mnt/user', '/');
    }

    /**
     * True when the share's folder is gone. Only meaningful while the array is
     * started; with the array stopped every share looks gone.
     */
    public static function shareGone(string $name): bool
    {
        $root = self::userRoot();
        return is_dir($root) && !is_dir("$root/$name");
    }

    // --- pricing ---------------------------------------------------------

    /**
     * Pricing table: the shipped defaults with the user's pricing.cfg laid over them,
     * section by section. Rates are returned as floats.
     */
    public static function pricing(?string $defaultFile = null, ?string $userFile = null): array
    {
        $defaultFile ??= self::pluginDir() . '/default-pricing.cfg';
        $userFile ??= self::configDir() . '/pricing.cfg';

        $table = self::readIni($defaultFile);
        if ($table === []) {
            throw new RuntimeException("cannot read pricing table: $defaultFile");
        }
        foreach (self::readIni($userFile) as $class => $values) {
            if (is_array($values)) {
                $table[$class] = $values + ($table[$class] ?? []);
            }
        }

        foreach ($table as $class => $values) {
            foreach (self::RATE_KEYS as $key) {
                $raw = $values[$key] ?? 0;
                if (!is_numeric($raw) || (float)$raw < 0) {
                    throw new RuntimeException("pricing [$class] $key must be a number of zero or more");
                }
                $table[$class][$key] = (float)$raw;
            }
            $table[$class]['label'] = (string)($values['label'] ?? $class);
        }
        return $table;
    }

    // --- plans -----------------------------------------------------------

    /** Valid plan id: short, lower case, safe in file names and HTML. */
    public static function validPlanId(string $id): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $id) === 1;
    }

    /**
     * Validate one plan and return it in canonical form.
     *
     * @throws InvalidArgumentException with a message fit to show the user
     */
    public static function normalizePlan(array $in, array $pricing): array
    {
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '' || strlen($name) > 60 || preg_match('/[\x00-\x1f<>]/', $name)) {
            throw new InvalidArgumentException('A plan needs a name of 1 to 60 plain characters.');
        }
        $label = "Plan \"$name\"";

        $remote = trim((string)($in['remote'] ?? ''));
        $remote = rtrim($remote, ':');
        if ($remote !== '' && !preg_match('/^[A-Za-z0-9_][A-Za-z0-9_ .+@-]{0,63}$/', $remote)) {
            throw new InvalidArgumentException("$label: the remote name contains characters rclone does not allow.");
        }

        $class = (string)($in['class'] ?? '');
        if (!isset($pricing[$class])) {
            throw new InvalidArgumentException("$label: unknown storage class \"$class\".");
        }

        $mode = (string)($in['mode'] ?? '');
        if (!in_array($mode, UcbEstimate::MODES, true)) {
            throw new InvalidArgumentException("$label: mode must be copy, rolling, or packed.");
        }

        $schedule = (string)($in['schedule'] ?? '');
        if (!in_array($schedule, self::SCHEDULES, true)) {
            throw new InvalidArgumentException("$label: schedule must be daily, weekly, monthly, or custom.");
        }
        $cron = trim((string)($in['cron'] ?? ''));
        if ($schedule === 'custom') {
            if (!preg_match('#^([0-9*/,-]+)( [0-9*/,-]+){4}$#', $cron)) {
                throw new InvalidArgumentException("$label: a custom schedule needs a five-field cron expression, for example \"0 3 1 * *\".");
            }
        } else {
            $cron = '';
        }

        $maxAge = self::intField($in, 'max_age_days', $label);
        $retention = self::intField($in, 'retention_days', $label);
        $immutable = filter_var($in['immutable'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $minDays = (int)$pricing[$class]['min_days'];

        if ($mode === 'copy') {
            $maxAge = 0;
            $retention = 0;
        } else {
            $immutable = false;
        }
        if ($mode === 'rolling') {
            if ($maxAge < 1 || $retention < 1) {
                throw new InvalidArgumentException("$label: a rolling plan needs both an upload window and a retention, in days.");
            }
            if ($maxAge >= $retention) {
                throw new InvalidArgumentException("$label: the upload window ($maxAge days) must be shorter than the retention ($retention days), or files would be uploaded again after the bucket deletes them.");
            }
        }
        if ($mode === 'packed') {
            $maxAge = 0;
        }
        if ($mode !== 'copy' && $retention > 0 && $retention < $minDays) {
            throw new InvalidArgumentException("$label: {$pricing[$class]['label']} bills every object for at least $minDays days, so a retention of $retention days would pay early-deletion fees. Use $minDays days or more, or a class with a shorter minimum.");
        }

        return [
            'name' => $name,
            'remote' => $remote,
            'class' => $class,
            'mode' => $mode,
            'schedule' => $schedule,
            'cron' => $cron,
            'immutable' => $immutable,
            'max_age_days' => $maxAge,
            'retention_days' => $retention,
        ];
    }

    /** @throws InvalidArgumentException */
    public static function normalizePlans(array $plans, array $pricing): array
    {
        $out = [];
        foreach ($plans as $id => $plan) {
            $id = (string)$id;
            if (!self::validPlanId($id)) {
                throw new InvalidArgumentException("Plan id \"$id\" must be lower-case letters, digits, hyphens, or underscores.");
            }
            if (!is_array($plan)) {
                throw new InvalidArgumentException("Plan \"$id\" is malformed.");
            }
            $out[$id] = self::normalizePlan($plan, $pricing);
        }
        if (count($out) > 20) {
            throw new InvalidArgumentException('At most 20 plans are supported.');
        }
        return $out;
    }

    /** The user's plans, or the shipped defaults when none have been saved. */
    public static function plans(array $pricing): array
    {
        $saved = self::readJson(self::configDir() . '/plans.json');
        if (is_array($saved)) {
            try {
                return self::normalizePlans($saved, $pricing);
            } catch (InvalidArgumentException $e) {
                // Fall through to defaults; the interface reports the problem on save.
            }
        }
        $defaults = self::readJson(self::pluginDir() . '/default-plans.json');
        return self::normalizePlans(is_array($defaults) ? $defaults : [], $pricing);
    }

    public static function savePlans(array $plans, array $pricing): array
    {
        $plans = self::normalizePlans($plans, $pricing);
        self::writeJson(self::configDir() . '/plans.json', $plans);
        return $plans;
    }

    // --- share assignments -------------------------------------------------

    /** Clean a share name coming from outside. Returns null when unusable. */
    public static function cleanShareName(mixed $name): ?string
    {
        $name = (string)$name;
        if ($name === '' || $name === '.' || $name === '..' || strlen($name) > 255
            || str_contains($name, '/') || preg_match('/[\x00-\x1f]/', $name)) {
            return null;
        }
        return $name;
    }

    /** One rclone exclude pattern per line; comments and control characters removed. */
    public static function cleanExcludes(mixed $text): string
    {
        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', (string)$text) as $line) {
            $line = trim(preg_replace('/[\x00-\x1f]/', '', $line));
            if ($line === '' || $line[0] === '#' || $line[0] === ';') {
                continue;
            }
            $lines[] = substr($line, 0, 300);
        }
        return implode("\n", array_slice($lines, 0, 100));
    }

    /** The patterns for one share: the list for every share, then the share's own, without repeats. */
    public static function mergeExcludes(string $global, string $share): string
    {
        $lines = [];
        foreach (explode("\n", $global . "\n" . $share) as $line) {
            if ($line !== '') {
                $lines[$line] = true;
            }
        }
        return implode("\n", array_keys($lines));
    }

    /**
     * @param array $in    share name => ['plan' => id or '', 'excludes' => text]
     * @param array $plans valid plans
     * @throws InvalidArgumentException
     */
    public static function normalizeAssignments(array $in, array $plans): array
    {
        $out = [];
        foreach ($in as $name => $entry) {
            $name = self::cleanShareName($name);
            if ($name === null || !is_array($entry)) {
                continue;
            }
            $plan = (string)($entry['plan'] ?? '');
            if ($plan !== '' && !isset($plans[$plan])) {
                throw new InvalidArgumentException("Share \"$name\" is assigned to a plan that does not exist: \"$plan\".");
            }
            $out[$name] = ['plan' => $plan, 'excludes' => self::cleanExcludes($entry['excludes'] ?? '')];
        }
        ksort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    /** Saved assignments, as stored. Entries may name plans that were since deleted. */
    public static function assignments(): array
    {
        $saved = self::readJson(self::configDir() . '/shares.json');
        $out = [];
        foreach ((is_array($saved) ? ($saved['shares'] ?? []) : []) as $name => $entry) {
            $name = self::cleanShareName($name);
            if ($name !== null && is_array($entry)) {
                $out[$name] = [
                    'plan' => (string)($entry['plan'] ?? ''),
                    'excludes' => self::cleanExcludes($entry['excludes'] ?? ''),
                ];
            }
        }
        return $out;
    }

    public static function saveAssignments(array $in, array $plans): array
    {
        $shares = self::normalizeAssignments($in, $plans);
        self::writeJson(self::configDir() . '/shares.json', ['shares' => $shares]);
        return $shares;
    }

    // --- settings ----------------------------------------------------------

    /** Space-separated share names; anything unusable is dropped. */
    public static function cleanScanExcludes(mixed $text): string
    {
        $names = [];
        foreach (preg_split('/\s+/', trim((string)$text)) as $name) {
            if (self::cleanShareName($name) !== null) {
                $names[$name] = true;
            }
        }
        return implode(' ', array_keys($names));
    }

    public static function settings(): array
    {
        $saved = self::readJson(self::configDir() . '/settings.json');
        $saved = is_array($saved) ? $saved : [];
        $out = self::SETTING_DEFAULTS;
        if (array_key_exists('scan_excludes', $saved)) {
            $out['scan_excludes'] = self::cleanScanExcludes($saved['scan_excludes']);
        }
        try {
            $out = self::normalizeRunSettings($saved, $out);
        } catch (InvalidArgumentException $e) {
            // A hand-edited file with a bad value: keep the defaults for the run settings.
        }
        return $out;
    }

    /**
     * Validate the settings that shape a backup run. Keys absent from $in keep
     * their value from $base.
     *
     * @throws InvalidArgumentException with a message fit to show the user
     */
    public static function normalizeRunSettings(array $in, array $base): array
    {
        $out = $base;
        if (array_key_exists('global_excludes', $in)) {
            $out['global_excludes'] = self::cleanExcludes($in['global_excludes']);
        }
        if (array_key_exists('rclone_config', $in)) {
            $path = trim((string)$in['rclone_config']);
            if ($path !== '' && (!str_starts_with($path, '/') || strlen($path) > 400 || preg_match('/[\x00-\x1f]/', $path))) {
                throw new InvalidArgumentException('The rclone config file must be a full path starting with "/", or empty to detect it.');
            }
            $out['rclone_config'] = $path;
        }
        if (array_key_exists('bwlimit', $in)) {
            $limit = trim((string)$in['bwlimit']);
            // A rate ("10M"), an up:down pair, "off", or a timetable ("08:00,20M 23:00,off").
            if (!preg_match('/^[0-9A-Za-z:,. -]{0,200}$/', $limit) || str_starts_with($limit, '-')) {
                throw new InvalidArgumentException('The bandwidth limit may only contain rates such as "10M" or a timetable such as "08:00,20M 23:00,off".');
            }
            $out['bwlimit'] = $limit;
        }
        foreach (['transfers' => 64, 'checkers' => 128] as $key => $max) {
            if (array_key_exists($key, $in)) {
                $raw = $in[$key];
                if (!is_numeric($raw) || (int)$raw != $raw || (int)$raw < 1 || (int)$raw > $max) {
                    throw new InvalidArgumentException("The number of $key must be between 1 and $max.");
                }
                $out[$key] = (int)$raw;
            }
        }
        if (array_key_exists('schedules_enabled', $in)) {
            $out['schedules_enabled'] = filter_var($in['schedules_enabled'], FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('restore_dir', $in)) {
            $dir = rtrim(trim((string)$in['restore_dir']), '/');
            // CB_MNT_ROOT stands in for /mnt in the tests.
            $mnt = preg_quote(rtrim(getenv('CB_MNT_ROOT') ?: '/mnt', '/'), '#');
            if ($dir !== '' && (!preg_match("#^$mnt/[^/]+/[^/]#", $dir) || strlen($dir) > 400
                || preg_match('/[\x00-\x1f]/', $dir) || preg_match('#(^|/)\.\.?(/|$)#', $dir))) {
                throw new InvalidArgumentException('The restore folder must be a folder inside a share or disk, such as /mnt/user/restore.');
            }
            $out['restore_dir'] = $dir;
        }
        return $out;
    }

    /** @throws InvalidArgumentException */
    public static function saveSettings(array $in): array
    {
        $settings = self::settings();
        if (array_key_exists('scan_excludes', $in)) {
            $settings['scan_excludes'] = self::cleanScanExcludes($in['scan_excludes']);
        }
        $settings = self::normalizeRunSettings($in, $settings);
        self::writeJson(self::configDir() . '/settings.json', $settings);
        return $settings;
    }

    // --- schedule ----------------------------------------------------------

    /** The cron expression a plan runs on. */
    public static function planCron(array $plan): string
    {
        return $plan['schedule'] === 'custom' ? $plan['cron'] : self::PRESET_CRON[$plan['schedule']];
    }

    /**
     * Contents of the plugin's cron file: one line per plan that has a remote.
     * Empty when schedules are switched off or nothing is ready to run.
     */
    public static function cronText(array $plans, array $settings): string
    {
        if (empty($settings['schedules_enabled'])) {
            return '';
        }
        $run = self::pluginDir() . '/scripts/run.sh';
        $lines = [];
        foreach ($plans as $id => $plan) {
            if ($plan['remote'] === '') {
                continue;
            }
            $lines[] = self::planCron($plan) . ' ' . escapeshellarg($run) . ' --wait --plan ' . escapeshellarg((string)$id) . ' >/dev/null 2>&1';
        }
        if ($lines === []) {
            return '';
        }
        return "# Generated by the Cloud Backup plugin. Edits are overwritten.\n" . implode("\n", $lines) . "\n";
    }

    /**
     * Bring the cron file on the flash drive in line with the plans and settings,
     * and tell Unraid to reload it. Touches nothing when the file is already right.
     */
    public static function applyCron(array $plans, array $settings): void
    {
        $file = self::configDir() . '/' . self::PLUGIN . '.cron';
        $text = self::cronText($plans, $settings);
        $current = is_readable($file) ? (string)file_get_contents($file) : '';
        if ($text === $current) {
            return;
        }
        // An empty file adds nothing to the crontab, and the plugin never deletes files.
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        if (file_put_contents($file, $text) === false) {
            throw new RuntimeException("cannot write $file");
        }
        $update = getenv('CB_UPDATE_CRON') ?: '/usr/local/sbin/update_cron';
        if (is_executable($update)) {
            exec(escapeshellarg($update) . ' >/dev/null 2>&1');
        }
    }

    // --- files -------------------------------------------------------------

    public static function readJson(string $file): mixed
    {
        if (!is_readable($file)) {
            return null;
        }
        $raw = file_get_contents($file);
        return $raw === false ? null : json_decode($raw, true);
    }

    /** Write via a temporary file so a crash cannot leave a half-written config. */
    public static function writeJson(string $file, array $data): void
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException("cannot create $dir");
        }
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new RuntimeException('cannot encode configuration');
        }
        $json .= "\n";
        if (is_readable($file) && file_get_contents($file) === $json) {
            return; // unchanged: spare the flash drive a write
        }
        $tmp = $file . '.tmp';
        if (file_put_contents($tmp, $json) === false || !rename($tmp, $file)) {
            throw new RuntimeException("cannot write $file");
        }
    }

    private static function intField(array $in, string $key, string $label): int
    {
        $raw = $in[$key] ?? 0;
        if ($raw === '' || $raw === null) {
            return 0;
        }
        if (!is_numeric($raw) || (int)$raw != $raw || (int)$raw < 0 || (int)$raw > 36500) {
            throw new InvalidArgumentException("$label: $key must be a whole number of days.");
        }
        return (int)$raw;
    }

    private static function readIni(string $file): array
    {
        if (!is_readable($file)) {
            return [];
        }
        $data = parse_ini_file($file, true, INI_SCANNER_RAW);
        return is_array($data) ? $data : [];
    }
}
