<?php
/**
 * A list of every file name on a remote, for searching by name. File names are
 * encrypted in the bucket, so the provider cannot search them: rclone lists the
 * whole remote once (a listing: it reads no file contents and changes nothing)
 * and the decrypted names are kept in RAM until the server restarts.
 */
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Estimate.php';
require_once __DIR__ . '/Rclone.php';
require_once __DIR__ . '/Footprint.php';

final class UcbIndex
{
    /** The most matches one search returns. */
    public const MAX_RESULTS = 200;

    private static function metaFile(): string
    {
        return UcbConfig::tmpDir() . '/index.json';
    }

    /** The list for one remote: a line per file, "size TAB changed (UTC) TAB path". */
    public static function listFile(string $remote): string
    {
        return UcbConfig::tmpDir() . '/index-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $remote) . '-' . substr(md5($remote), 0, 8) . '.tsv';
    }

    /** The remote being listed right now, or '' when no listing is running. */
    public static function listing(): string
    {
        $tmp = UcbConfig::tmpDir();
        $pid = (int)@file_get_contents("$tmp/index.pid");
        return $pid > 0 && is_dir("/proc/$pid") ? trim((string)@file_get_contents("$tmp/index.job")) : '';
    }

    /**
     * For each remote a plan uploads to: the list that is held, and what making
     * a new one would cost. The number of files comes from the best source there
     * is: the last list, the last "Measure now", or the last scan of the shares.
     *
     * @param array $footprint result of UcbFootprint::read()
     * @param array|null $estimate result of UcbEstimate::estimate(), when there is a scan
     * @return array{running:bool, listing:string, remotes:array<string, array>}
     */
    public static function read(array $plans, array $pricing, array $footprint, ?array $estimate): array
    {
        $saved = UcbConfig::readJson(self::metaFile());
        $saved = is_array($saved) ? $saved : [];
        $measured = [];
        foreach ($footprint['remotes'] ?? [] as $row) {
            if ($row['measured'] && $row['error'] === '') {
                $measured[$row['remote']] = (float)$row['count'];
            }
        }
        $scanned = [];
        foreach ($estimate['rows'] ?? [] as $row) {
            $remote = $row['assigned'] && $row['plan'] !== '' ? ($plans[$row['plan']]['remote'] ?? '') : '';
            if ($remote !== '') {
                $scanned[$remote] = ($scanned[$remote] ?? 0.0) + (float)$row['costs']['files'];
            }
        }

        $remotes = [];
        foreach (UcbFootprint::targets($plans) as $remote => $target) {
            $m = is_array($saved[$remote] ?? null) ? $saved[$remote] : null;
            $listed = $m !== null && ($m['error'] ?? '') === '' && is_file(self::listFile($remote));
            $rate = $pricing[$target['class']] ?? null;
            [$objects, $source] = match (true) {
                $listed => [(float)$m['count'], 'list'],
                isset($measured[$remote]) => [$measured[$remote], 'measured'],
                isset($scanned[$remote]) => [$scanned[$remote], 'scan'],
                default => [null, ''],
            };
            $cost = $rate && $objects !== null ? UcbEstimate::listCosts($objects, $rate) : ['requests' => 0, 'fee' => 0.0];
            $remotes[$remote] = [
                'listed_at' => $listed ? gmdate('Y-m-d\TH:i:s\Z', (int)$m['listed_epoch']) : null,
                'count' => $listed ? (int)$m['count'] : 0,
                'error' => $m !== null ? (string)(($m['error'] ?? '') ?: ($m['refresh_error'] ?? '')) : '',
                'objects' => $objects,
                'source' => $source,
                'requests' => $cost['requests'],
                'fee' => $cost['fee'],
                'per_million' => $rate ? UcbEstimate::listCosts(1000000, $rate)['fee'] : 0.0,
            ];
        }
        $listing = self::listing();
        return ['running' => $listing !== '', 'listing' => $listing, 'remotes' => $remotes];
    }

    /**
     * List every file on a remote and keep the result. Slow on a large bucket;
     * called from scripts/index.php, not from a web request.
     *
     * @return array{listed_epoch:int, count:int, error:string}
     */
    public static function build(string $remote, array $settings): array
    {
        $bin = UcbRclone::bin();
        $config = UcbRclone::configPath($settings);
        $file = self::listFile($remote);
        $entry = ['listed_epoch' => time(), 'count' => 0, 'error' => ''];
        if ($bin === '' || $config === '') {
            $entry['error'] = 'rclone or its config file was not found.';
        } else {
            $errFile = UcbConfig::tmpDir() . '/index.err';
            $rc = 0;
            $none = [];
            // TZ=UTC: rclone prints the changed time in local time, with no zone.
            exec('TZ=UTC ' . escapeshellarg($bin) . ' --config ' . escapeshellarg($config)
                . ' lsf -R --files-only --fast-list --format stp --separator ' . escapeshellarg("\t") . ' '
                . escapeshellarg($remote . ':') . ' >' . escapeshellarg("$file.part") . ' 2>' . escapeshellarg($errFile), $none, $rc);
            if ($rc === 0 || $rc === 3) {
                // Exit 3 is rclone's "directory not found": nothing has been uploaded yet.
                $count = 0;
                $h = fopen("$file.part", 'r');
                while ($h && fgets($h) !== false) {
                    $count++;
                }
                if ($h) {
                    fclose($h);
                }
                rename("$file.part", $file);
                $entry['count'] = $count;
            } else {
                $err = trim((string)@file_get_contents($errFile));
                $lines = $err === '' ? [] : explode("\n", $err);
                $entry['error'] = substr($lines ? (string)end($lines) : "rclone stopped with exit code $rc.", 0, 300);
            }
        }
        $saved = UcbConfig::readJson(self::metaFile());
        $saved = is_array($saved) ? $saved : [];
        if ($entry['error'] !== '' && is_array($saved[$remote] ?? null) && ($saved[$remote]['error'] ?? '') === '' && is_file($file)) {
            // A failed refresh keeps the list that was there.
            $entry = ['refresh_error' => $entry['error']] + $saved[$remote];
        }
        $saved[$remote] = $entry;
        file_put_contents(self::metaFile(), json_encode($saved, JSON_UNESCAPED_SLASHES) . "\n");
        return $entry;
    }

    /**
     * The words of a search, lower-cased. Every word must appear in a file's path.
     *
     * @return string[]
     * @throws InvalidArgumentException
     */
    public static function words(mixed $query): array
    {
        $query = trim((string)$query);
        if (strlen($query) < 2 || strlen($query) > 200 || preg_match('/[\x00-\x1f]/', $query)) {
            throw new InvalidArgumentException('Type at least two characters of the name to search for.');
        }
        $lower = function_exists('mb_strtolower') ? mb_strtolower($query, 'UTF-8') : strtolower($query);
        return array_values(array_unique(preg_split('/\s+/', $lower)));
    }

    /**
     * Files on a remote whose path contains every word of the query, in any
     * letter case. Reads the held list only: nothing is asked of the cloud.
     *
     * @return array{matches: array<int, array{path:string, size:float, modified:string}>, total:int, searched:int}
     * @throws InvalidArgumentException
     */
    public static function search(string $remote, mixed $query, int $max = self::MAX_RESULTS): array
    {
        $words = self::words($query);
        $found = self::scan(self::listFile($remote), $words, $max);
        if ($found === null) {
            throw new InvalidArgumentException('There is no file list for this remote yet. List its files first.');
        }
        return $found;
    }

    /** When the held list of a remote was made, or 0 when there is none. */
    public static function listedEpoch(string $remote): int
    {
        $saved = UcbConfig::readJson(self::metaFile());
        $m = is_array($saved) && is_array($saved[$remote] ?? null) ? $saved[$remote] : null;
        return $m !== null && ($m['error'] ?? '') === '' && is_file(self::listFile($remote)) ? (int)($m['listed_epoch'] ?? 0) : 0;
    }

    /**
     * The lines of a list file ("size TAB changed TAB path") whose path contains
     * every word. No words: every line. Null when the file cannot be read.
     *
     * @param string[] $words lower case
     * @return array{matches: array<int, array{path:string, size:float, modified:string}>, total:int, searched:int}|null
     */
    public static function scan(string $file, array $words, int $max = self::MAX_RESULTS): ?array
    {
        $h = @fopen($file, 'r');
        if (!$h) {
            return null;
        }
        $ascii = !preg_match('/[\x80-\xff]/', implode('', $words));
        $matches = [];
        $total = 0;
        $searched = 0;
        while (($line = fgets($h)) !== false) {
            $parts = explode("\t", rtrim($line, "\r\n"), 3);
            if (count($parts) !== 3 || $parts[2] === '') {
                continue;
            }
            $searched++;
            $hay = $ascii || !function_exists('mb_strtolower') ? strtolower($parts[2]) : mb_strtolower($parts[2], 'UTF-8');
            foreach ($words as $word) {
                if (!str_contains($hay, $word)) {
                    continue 2;
                }
            }
            $total++;
            if (count($matches) < $max) {
                // "2026-12-04 18:39:40" (UTC) becomes "2026-12-04T18:39:40Z".
                $time = preg_match('/^(\d{4}-\d\d-\d\d) (\d\d:\d\d:\d\d)/', $parts[1], $t) ? "$t[1]T$t[2]Z" : '';
                $matches[] = ['path' => $parts[2], 'size' => max(0.0, (float)$parts[0]), 'modified' => $time];
            }
        }
        fclose($h);
        usort($matches, fn(array $a, array $b): int => strnatcasecmp($a['path'], $b['path']));
        return ['matches' => $matches, 'total' => $total, 'searched' => $searched];
    }
}
