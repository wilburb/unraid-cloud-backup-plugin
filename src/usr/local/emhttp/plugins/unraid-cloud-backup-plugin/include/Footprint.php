<?php
/**
 * How much is stored in the cloud, measured with `rclone size` (a listing: it
 * reads no file contents and changes nothing). The result is kept in RAM.
 */
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Estimate.php';
require_once __DIR__ . '/Rclone.php';

final class UcbFootprint
{
    /** Listing a large bucket costs a little, so measure at most once an hour. */
    public const MIN_GAP = 3600;

    private static function file(): string
    {
        return UcbConfig::tmpDir() . '/footprint.json';
    }

    /**
     * The remotes that plans upload to, with the plans that use each.
     *
     * @return array<string, array{class:string, plans:string[]}>
     */
    public static function targets(array $plans): array
    {
        $out = [];
        foreach ($plans as $plan) {
            if ($plan['remote'] === '') {
                continue;
            }
            $out[$plan['remote']] ??= ['class' => $plan['class'], 'plans' => []];
            $out[$plan['remote']]['plans'][] = $plan['name'];
        }
        ksort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    public static function running(): bool
    {
        $pid = (int)@file_get_contents(UcbConfig::tmpDir() . '/footprint.pid');
        return $pid > 0 && is_dir("/proc/$pid");
    }

    /**
     * The last measurement with its monthly cost, for the interface.
     *
     * @return array{running:bool, measured_at:?string, wait:int, remotes:array, monthly:float}
     */
    public static function read(array $plans, array $pricing): array
    {
        $saved = UcbConfig::readJson(self::file());
        $saved = is_array($saved) ? $saved : [];
        $rows = [];
        $monthly = 0.0;
        foreach (self::targets($plans) as $remote => $target) {
            $m = $saved['remotes'][$remote] ?? null;
            $row = ['remote' => $remote, 'plans' => $target['plans'], 'class' => $target['class'],
                'measured' => is_array($m), 'bytes' => 0.0, 'count' => 0, 'monthly' => 0.0, 'error' => ''];
            if (is_array($m)) {
                $row['bytes'] = (float)($m['bytes'] ?? 0);
                $row['count'] = (int)($m['count'] ?? 0);
                $row['error'] = (string)($m['error'] ?? '');
                if (isset($pricing[$target['class']])) {
                    $row['monthly'] = UcbEstimate::classCosts($row['bytes'], 0, $pricing[$target['class']])['monthly'];
                }
                $monthly += $row['monthly'];
            }
            $rows[] = $row;
        }
        $at = isset($saved['measured_epoch']) ? (int)$saved['measured_epoch'] : 0;
        return [
            'running' => self::running(),
            'measured_at' => $at > 0 ? gmdate('Y-m-d\TH:i:s\Z', $at) : null,
            'wait' => $at > 0 ? max(0, $at + self::MIN_GAP - time()) : 0,
            'remotes' => $rows,
            'monthly' => $monthly,
        ];
    }

    /**
     * Measure every remote that a plan uses and save the result. Slow on a
     * large bucket; called from scripts/footprint.php, not from a web request.
     */
    public static function measure(array $plans, array $settings): array
    {
        $bin = UcbRclone::bin();
        $config = UcbRclone::configPath($settings);
        $remotes = [];
        foreach (array_keys(self::targets($plans)) as $remote) {
            if ($bin === '' || $config === '') {
                $remotes[$remote] = ['bytes' => 0, 'count' => 0, 'error' => 'rclone or its config file was not found.'];
                continue;
            }
            $out = [];
            $rc = 0;
            $errFile = UcbConfig::tmpDir() . '/footprint.err';
            exec(escapeshellarg($bin) . ' --config ' . escapeshellarg($config) . ' size --json --fast-list '
                . escapeshellarg($remote . ':') . ' 2>' . escapeshellarg($errFile), $out, $rc);
            $json = json_decode(implode("\n", $out), true);
            if ($rc === 0 && is_array($json) && isset($json['bytes'], $json['count'])) {
                $remotes[$remote] = ['bytes' => (float)$json['bytes'], 'count' => (int)$json['count'], 'error' => ''];
            } else {
                $err = trim((string)@file_get_contents($errFile));
                $lines = $err === '' ? [] : explode("\n", $err);
                $remotes[$remote] = ['bytes' => 0, 'count' => 0,
                    'error' => substr($lines ? (string)end($lines) : "rclone stopped with exit code $rc.", 0, 300)];
            }
        }
        $result = ['measured_epoch' => time(), 'remotes' => $remotes];
        file_put_contents(self::file(), json_encode($result, JSON_UNESCAPED_SLASHES) . "\n");
        return $result;
    }
}
