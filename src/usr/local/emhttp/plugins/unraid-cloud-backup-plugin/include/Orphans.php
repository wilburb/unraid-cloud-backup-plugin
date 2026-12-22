<?php
/**
 * Files that are in the cloud but no longer on the server. The held list of a
 * remote's file names (include/Index.php) is compared with the shares: reading
 * only, nothing is asked of the cloud and nothing is changed anywhere. The
 * result is kept in RAM until the server restarts.
 */
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Estimate.php';
require_once __DIR__ . '/Footprint.php';
require_once __DIR__ . '/Index.php';
require_once __DIR__ . '/Runner.php';

final class UcbOrphans
{
    private static function metaFile(): string
    {
        return UcbConfig::tmpDir() . '/orphans.json';
    }

    /** The result for one remote, in the same form as the list it was made from. */
    public static function resultFile(string $remote): string
    {
        return UcbConfig::tmpDir() . '/orphans-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $remote) . '-' . substr(md5($remote), 0, 8) . '.tsv';
    }

    /** The remote being compared right now, or '' when no comparison is running. */
    public static function comparing(): string
    {
        $tmp = UcbConfig::tmpDir();
        $pid = (int)@file_get_contents("$tmp/orphans.pid");
        return $pid > 0 && is_dir("/proc/$pid") ? trim((string)@file_get_contents("$tmp/orphans.job")) : '';
    }

    /**
     * For each remote a plan uploads to: the last comparison, with what the
     * files found cost to keep.
     *
     * @return array{running:bool, comparing:string, remotes:array<string, array>}
     */
    public static function read(array $plans, array $pricing): array
    {
        $saved = UcbConfig::readJson(self::metaFile());
        $saved = is_array($saved) ? $saved : [];
        $remotes = [];
        foreach (UcbFootprint::targets($plans) as $remote => $target) {
            $m = is_array($saved[$remote] ?? null) ? $saved[$remote] : null;
            $done = $m !== null && ($m['error'] ?? '') === '' && is_file(self::resultFile($remote));
            $rate = $pricing[$target['class']] ?? null;
            $monthly = fn(float $bytes): float => $rate ? UcbEstimate::classCosts($bytes, 0, $rate)['monthly'] : 0.0;
            $shares = [];
            foreach ($done ? (array)($m['shares'] ?? []) : [] as $name => $s) {
                $bytes = (float)($s['bytes'] ?? 0);
                $shares[] = ['name' => (string)$name, 'count' => (int)($s['count'] ?? 0), 'bytes' => $bytes,
                    'monthly' => $monthly($bytes), 'gone' => !empty($s['gone'])];
            }
            $listEpoch = UcbIndex::listedEpoch($remote);
            $remotes[$remote] = [
                'compared_at' => $done ? gmdate('Y-m-d\TH:i:s\Z', (int)$m['compared_epoch']) : null,
                'checked' => $done ? (int)$m['checked'] : 0,
                'count' => $done ? (int)$m['count'] : 0,
                'bytes' => $done ? (float)$m['bytes'] : 0.0,
                'monthly' => $done ? $monthly((float)$m['bytes']) : 0.0,
                'shares' => $shares,
                // The file list was refreshed after the comparison was made.
                'stale' => $done && $listEpoch > (int)($m['list_epoch'] ?? 0),
                'error' => $m !== null ? (string)($m['error'] ?? '') : '',
            ];
        }
        $comparing = self::comparing();
        return ['running' => $comparing !== '', 'comparing' => $comparing, 'remotes' => $remotes];
    }

    /**
     * Compare the held list of a remote with the shares and keep the files that
     * are no longer on the server. Slow on a large remote, and it wakes the
     * disks; called from scripts/orphans.php, not from a web request.
     *
     * @param callable():bool $serverReady true while the shares can be seen. If the
     *        array stops part-way every file looks removed, so the result is thrown away.
     * @return array{compared_epoch:int, list_epoch:int, checked:int, count:int, bytes:float, shares:array, error:string}
     */
    public static function build(string $remote, callable $serverReady): array
    {
        $root = UcbConfig::userRoot();
        $out = self::resultFile($remote);
        $entry = ['compared_epoch' => time(), 'list_epoch' => UcbIndex::listedEpoch($remote), 'checked' => 0,
            'count' => 0, 'bytes' => 0.0, 'shares' => [], 'error' => ''];
        $in = $entry['list_epoch'] > 0 ? @fopen(UcbIndex::listFile($remote), 'r') : false;
        if (!$in) {
            $entry['error'] = 'There is no file list for this remote yet. List its files first.';
        } elseif (!$serverReady() || !is_dir($root)) {
            $entry['error'] = 'The array is not started, so the shares cannot be read.';
        } else {
            $part = fopen("$out.part", 'w');
            $dirs = [];
            $packed = UcbRunner::PACKED_DIR . '/';
            while ($part && ($line = fgets($in)) !== false) {
                $parts = explode("\t", rtrim($line, "\r\n"), 3);
                $path = $parts[2] ?? '';
                // Packed archives have no file of the same name on the server.
                if ($path === '' || str_starts_with($path, $packed) || preg_match('#(^|/)\.\.?(/|$)#', $path)) {
                    continue;
                }
                $entry['checked']++;
                $slash = strrpos($path, '/');
                $dir = $slash === false ? '' : substr($path, 0, $slash);
                $dirs[$dir] ??= is_dir($dir === '' ? $root : "$root/$dir");
                $full = "$root/$path";
                if ($dirs[$dir] && (file_exists($full) || is_link($full))) {
                    continue;
                }
                $share = $slash === false ? '' : explode('/', $path, 2)[0];
                $size = max(0.0, (float)$parts[0]);
                $entry['shares'][$share] ??= ['count' => 0, 'bytes' => 0.0, 'gone' => $share !== '' && !is_dir("$root/$share")];
                $entry['shares'][$share]['count']++;
                $entry['shares'][$share]['bytes'] += $size;
                $entry['count']++;
                $entry['bytes'] += $size;
                fwrite($part, $line);
            }
            if ($part) {
                fclose($part);
            }
            if (!$part) {
                $entry['error'] = 'The result could not be written.';
            } elseif (!$serverReady() || !is_dir($root)) {
                $entry['error'] = 'The array stopped during the comparison, so its result was thrown away.';
            } else {
                rename("$out.part", $out);
                ksort($entry['shares'], SORT_NATURAL | SORT_FLAG_CASE);
            }
        }
        if ($in) {
            fclose($in);
        }
        if ($entry['error'] !== '') {
            $entry = ['compared_epoch' => $entry['compared_epoch'], 'list_epoch' => 0, 'checked' => 0, 'count' => 0,
                'bytes' => 0.0, 'shares' => [], 'error' => $entry['error']];
        }
        $saved = UcbConfig::readJson(self::metaFile());
        $saved = is_array($saved) ? $saved : [];
        $saved[$remote] = $entry;
        file_put_contents(self::metaFile(), json_encode($saved, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n");
        return $entry;
    }

    /**
     * Files from the last comparison, optionally only those whose path contains
     * every word of the query. Reads the held result only.
     *
     * @return array{matches: array<int, array{path:string, size:float, modified:string}>, total:int, searched:int}
     * @throws InvalidArgumentException
     */
    public static function rows(string $remote, mixed $query, int $max = UcbIndex::MAX_RESULTS): array
    {
        $words = trim((string)$query) === '' ? [] : UcbIndex::words($query);
        $found = UcbIndex::scan(self::resultFile($remote), $words, $max);
        if ($found === null) {
            throw new InvalidArgumentException('This remote has not been compared with the server yet.');
        }
        return $found;
    }
}
