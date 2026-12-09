<?php
/**
 * The parts of a backup run that deal with JSON: which jobs to run, what the
 * rclone logs say happened, and the history record. scripts/run.sh does the
 * actual work and calls these through scripts/runner.php.
 */
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Estimate.php';

final class UcbRunner
{
    public const HISTORY_MAX = 200;

    /** Folder on the remote that holds packed archives, one subfolder per share. */
    public const PACKED_DIR = '_packed';

    /**
     * The jobs for a run: one per share that has a saved plan, smallest share first
     * so quick wins land early. Shares showing only a suggested plan are never included.
     *
     * @param string[]|null $planIds null = every plan that has a remote
     * @param string $globalExcludes patterns skipped in every share, added to each share's own
     * @return array<int, array{plan:string, mode:string, remote:string, immutable:bool, max_age_days:int, share:string, excludes:string}>
     * @throws InvalidArgumentException with a message fit to show the user
     */
    public static function jobs(array $plans, array $assignments, ?array $scan, ?array $planIds, ?string $onlyShare = null,
        string $globalExcludes = ''): array
    {
        if ($planIds === null) {
            $planIds = [];
            foreach ($plans as $id => $plan) {
                if ($plan['remote'] !== '') {
                    $planIds[] = (string)$id;
                }
            }
            if ($planIds === []) {
                throw new InvalidArgumentException('No plan has a remote yet. Choose one on the Remotes and Schedule tab.');
            }
        }
        foreach ($planIds as $id) {
            if (!isset($plans[$id])) {
                throw new InvalidArgumentException("There is no plan with the id \"$id\".");
            }
            if ($plans[$id]['remote'] === '') {
                throw new InvalidArgumentException("Plan \"{$plans[$id]['name']}\" has no remote. Choose one on the Remotes and Schedule tab.");
            }
        }

        $sizes = [];
        foreach ((is_array($scan) ? ($scan['shares'] ?? []) : []) as $share) {
            $sizes[(string)($share['name'] ?? '')] = (float)($share['bytes'] ?? 0);
        }

        $jobs = [];
        foreach ($assignments as $name => $entry) {
            $id = $entry['plan'];
            if ($id === '' || !in_array($id, $planIds, true)) {
                continue;
            }
            if ($onlyShare !== null && $name !== $onlyShare) {
                continue;
            }
            $plan = $plans[$id];
            $jobs[] = [
                'plan' => (string)$id,
                'mode' => $plan['mode'],
                'remote' => $plan['remote'],
                'immutable' => $plan['mode'] === 'copy' && $plan['immutable'],
                'max_age_days' => $plan['mode'] === 'rolling' ? $plan['max_age_days'] : 0,
                'share' => (string)$name,
                'excludes' => UcbConfig::mergeExcludes($globalExcludes, $entry['excludes']),
            ];
        }
        usort($jobs, function (array $a, array $b) use ($sizes): int {
            return [$sizes[$a['share']] ?? 0, $a['share']] <=> [$sizes[$b['share']] ?? 0, $b['share']];
        });
        return $jobs;
    }

    /**
     * Read one rclone JSON log and count what was uploaded (or would be, in a dry run).
     *
     * @return array{files:int, bytes:float, errors:int, conflicts:int, last_error:string}
     */
    public static function summarizeLog(string $file, bool $dryRun): array
    {
        $stats = null;
        $conflictFiles = [];
        $copied = 0;
        $copiedBytes = 0.0;
        $planned = 0;
        $plannedBytes = 0.0;
        $plannedSized = true;

        $fh = $file === '' ? false : @fopen($file, 'r');
        if ($fh !== false) {
            while (($line = fgets($fh)) !== false) {
                // Most lines are per-file noise; only decode the ones that matter.
                $isStats = str_contains($line, '"stats"');
                $isConflict = str_contains($line, 'immutable file modified');
                $isCopied = str_contains($line, '"Copied (');
                $isPlanned = str_contains($line, 'Skipped copy as --dry-run');
                if (!$isStats && !$isConflict && !$isCopied && !$isPlanned) {
                    continue;
                }
                $row = json_decode($line, true);
                if (!is_array($row)) {
                    continue;
                }
                if (is_array($row['stats'] ?? null)) {
                    $stats = $row['stats'];
                }
                $msg = (string)($row['msg'] ?? '');
                if ($isConflict && isset($row['object']) && str_contains($msg, 'immutable file modified')) {
                    // rclone also repeats the message in its closing error line, which names no file.
                    $conflictFiles[(string)$row['object']] = true;
                } elseif ($isCopied && str_starts_with($msg, 'Copied (')) {
                    $copied++;
                    $copiedBytes += is_numeric($row['size'] ?? null) ? (float)$row['size'] : 0;
                } elseif ($isPlanned && str_starts_with($msg, 'Skipped copy')) {
                    $planned++;
                    if (is_numeric($row['size'] ?? null)) {
                        $plannedBytes += (float)$row['size'];
                    } else {
                        $plannedSized = false;
                    }
                }
            }
            fclose($fh);
        }

        $conflicts = count($conflictFiles);
        $statBytes = (float)($stats['bytes'] ?? 0);
        $statFiles = (int)($stats['transfers'] ?? 0);
        if ($dryRun) {
            $files = $planned > 0 ? $planned : $statFiles;
            $bytes = $planned > 0 && $plannedSized ? $plannedBytes : $statBytes;
        } else {
            $files = $copied > 0 ? $copied : $statFiles;
            $bytes = $stats !== null ? $statBytes : $copiedBytes;
        }
        $errors = max(0, (int)($stats['errors'] ?? 0) - $conflicts);
        return [
            'files' => $files,
            'bytes' => $bytes,
            'errors' => $errors,
            'conflicts' => $conflicts,
            'last_error' => $errors > 0 ? substr((string)($stats['lastError'] ?? ''), 0, 300) : '',
        ];
    }

    /**
     * Build the record of a finished run.
     *
     * @param array $results rows from run.sh: plan, share, mode, rc, log, bytes, note
     * @param string $status 'done' (work it out from the results), 'interrupted', or 'failed'
     */
    public static function record(array $results, array $plans, array $pricing, string $status, bool $dryRun,
        int $start, int $end, string $message = ''): array
    {
        $shares = [];
        $total = ['files' => 0, 'bytes' => 0.0, 'errors' => 0, 'conflicts' => 0, 'added_monthly' => 0.0, 'upload_ops' => 0.0];
        $failed = 0;
        foreach ($results as $r) {
            $rc = (int)$r['rc'];
            if ($r['mode'] === 'packed') {
                $log = $r['log'] !== '' ? self::summarizeLog($r['log'], false) : ['bytes' => 0, 'last_error' => ''];
                $ok = $rc === 0;
                $s = [
                    'files' => $ok ? 1 : 0,
                    'bytes' => $ok ? max((float)$r['bytes'], (float)$log['bytes']) : 0.0,
                    'errors' => $ok ? 0 : 1,
                    'conflicts' => 0,
                    'last_error' => $ok ? '' : ($log['last_error'] ?: 'The archive could not be created or uploaded.'),
                ];
            } else {
                $s = self::summarizeLog($r['log'], $dryRun);
                // rclone exits 6 when immutable conflicts were the only problem.
                $ok = $rc === 0 || ($rc === 6 && $s['errors'] === 0 && $s['conflicts'] > 0);
                if (!$ok && $s['errors'] === 0) {
                    $s['errors'] = 1;
                    $s['last_error'] = $s['last_error'] ?: "rclone stopped with exit code $rc.";
                }
            }
            if (($r['note'] ?? '') !== '') {
                $s['note'] = $r['note'];
            }
            if (!$ok) {
                $failed++;
            }
            $rate = $pricing[$plans[$r['plan']]['class'] ?? ''] ?? null;
            $costs = $rate ? UcbEstimate::uploadCosts($s['bytes'], $s['files'], $rate) : ['monthly' => 0.0, 'upload_ops' => 0.0];
            $shares[] = ['share' => $r['share'], 'plan' => $r['plan'], 'mode' => $r['mode'], 'ok' => $ok] + $s
                + ['added_monthly' => $costs['monthly'], 'upload_ops' => $costs['upload_ops'], 'log' => basename((string)$r['log'])];
            $total['files'] += $s['files'];
            $total['bytes'] += $s['bytes'];
            $total['errors'] += $s['errors'];
            $total['conflicts'] += $s['conflicts'];
            $total['added_monthly'] += $costs['monthly'];
            $total['upload_ops'] += $costs['upload_ops'];
        }

        if ($status === 'done') {
            if ($results !== [] && $failed === count($results)) {
                $status = 'failed';
            } elseif ($failed > 0 || $total['errors'] > 0 || $total['conflicts'] > 0) {
                $status = 'warning';
            } else {
                $status = 'ok';
            }
        }

        return [
            'start' => gmdate('Y-m-d\TH:i:s\Z', $start),
            'end' => gmdate('Y-m-d\TH:i:s\Z', $end),
            'status' => $status,
            'dry_run' => $dryRun,
            'message' => $message,
            'shares' => $shares,
        ] + $total;
    }

    /** One line for the notification and the interface. */
    public static function summary(array $record): string
    {
        $gib = UcbEstimate::gib($record['bytes']);
        $size = $gib >= 0.1 ? sprintf('%.1f GiB', $gib) : sprintf('%.1f MiB', $gib * 1024);
        $n = count($record['shares']);
        $parts = [];
        if ($record['message'] !== '') {
            $parts[] = $record['message'];
        }
        if ($n > 0) {
            $verb = $record['dry_run'] ? 'would upload' : 'uploaded';
            $parts[] = sprintf('%d %s: %s %d %s (%s), adding $%.2f a month and $%.2f in upload fees.',
                $n, $n === 1 ? 'share' : 'shares', $verb, $record['files'], $record['files'] === 1 ? 'file' : 'files',
                $size, $record['added_monthly'], $record['upload_ops']);
        }
        if ($record['conflicts'] > 0) {
            $parts[] = sprintf('%d changed %s not uploaded (never overwrite).', $record['conflicts'], $record['conflicts'] === 1 ? 'file' : 'files');
        }
        if ($record['errors'] > 0) {
            $parts[] = sprintf('%d %s.', $record['errors'], $record['errors'] === 1 ? 'error' : 'errors');
        }
        if ($record['status'] === 'interrupted') {
            $parts[] = 'The run was stopped before it finished.';
        }
        return implode(' ', $parts) ?: 'Nothing to do.';
    }

    public static function notifyLevel(array $record): string
    {
        return match ($record['status']) {
            'ok' => 'normal',
            'warning' => 'warning',
            default => 'alert',
        };
    }

    /**
     * Store the record: always in RAM for the interface; real runs also get one
     * line in the history file on the flash drive, which is capped.
     */
    public static function store(array $record): void
    {
        $tmp = UcbConfig::tmpDir();
        if (!is_dir($tmp)) {
            mkdir($tmp, 0777, true);
        }
        $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        file_put_contents("$tmp/run-latest.json", $json . "\n");
        if ($record['dry_run']) {
            return;
        }
        $file = UcbConfig::configDir() . '/history.jsonl';
        $lines = is_readable($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
        $lines = is_array($lines) ? $lines : [];
        $lines[] = $json;
        $lines = array_slice($lines, -self::HISTORY_MAX);
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        $part = $file . '.tmp';
        if (file_put_contents($part, implode("\n", $lines) . "\n") === false || !rename($part, $file)) {
            throw new RuntimeException("cannot write $file");
        }
    }

    /**
     * Past runs from the history file, newest first. Each share entry gains
     * 'log_here': whether its log is still in RAM.
     */
    public static function history(): array
    {
        $file = UcbConfig::configDir() . '/history.jsonl';
        $lines = is_readable($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
        $tmp = UcbConfig::tmpDir();
        $runs = [];
        foreach (array_reverse(is_array($lines) ? $lines : []) as $line) {
            $run = json_decode($line, true);
            if (!is_array($run) || !isset($run['start'], $run['status']) || !is_array($run['shares'] ?? null)) {
                continue;
            }
            foreach ($run['shares'] as &$share) {
                $log = (string)($share['log'] ?? '');
                $share['log_here'] = self::isLogName($log) && is_file("$tmp/$log");
            }
            unset($share);
            $runs[] = $run;
        }
        return $runs;
    }

    /** Log names are made by run.sh; nothing else may be read through the interface. */
    public static function isLogName(string $name): bool
    {
        return preg_match('/^run-\d{8}T\d{6}Z-\d+\.\d+\.log$/', $name) === 1;
    }

    /**
     * The warnings and errors in one share's log, for the interface: which files
     * were left alone or failed, and why.
     *
     * @return array{found:bool, lines:array<int, array{level:string, object:string, msg:string}>, more:bool}
     */
    public static function problems(string $logName, int $max = 200): array
    {
        $file = UcbConfig::tmpDir() . '/' . $logName;
        if (!self::isLogName($logName) || !is_file($file)) {
            return ['found' => false, 'lines' => [], 'more' => false];
        }
        $seen = [];
        $lines = [];
        $more = false;
        $fh = @fopen($file, 'r');
        while ($fh !== false && ($line = fgets($fh)) !== false) {
            if (!preg_match('/"level":\s*"(error|warning|critical)"/i', $line)) {
                continue;
            }
            $row = json_decode($line, true);
            if (!is_array($row)) {
                continue;
            }
            $entry = [
                'level' => strtolower((string)($row['level'] ?? '')),
                'object' => substr((string)($row['object'] ?? ''), 0, 500),
                'msg' => substr((string)($row['msg'] ?? ''), 0, 500),
            ];
            // rclone reports one changed file in more than one line, worded differently.
            $changed = str_contains($entry['msg'], 'immutable file modified');
            // Closing lines that name no file and only repeat what the lines above said.
            $closing = $entry['object'] === '' && ($changed || str_starts_with($entry['msg'], "Can't retry any of the errors")
                || preg_match('/^Attempt \d+\/\d+ failed/', $entry['msg']));
            if ($closing) {
                continue;
            }
            $key = $entry['object'] . "\0" . ($changed ? 'immutable file modified' : $entry['msg']);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            if (count($lines) >= $max) {
                $more = true;
                break;
            }
            $lines[] = $entry;
        }
        if ($fh !== false) {
            fclose($fh);
        }
        return ['found' => true, 'lines' => $lines, 'more' => $more];
    }

    /**
     * State of the current or last run, for the interface.
     *
     * @return array{running:bool, dry_run:bool, index:int, total:int, share:string, plan:string, started:int, bytes:float, total_bytes:float}
     */
    public static function status(): array
    {
        $tmp = UcbConfig::tmpDir();
        $state = [];
        foreach ((array)@file("$tmp/run.state", FILE_IGNORE_NEW_LINES) as $line) {
            $pos = strpos((string)$line, '=');
            if ($pos !== false) {
                $state[substr($line, 0, $pos)] = substr($line, $pos + 1);
            }
        }
        $pid = (int)($state['pid'] ?? 0);
        $running = $pid > 0 && is_dir("/proc/$pid") && ($state['state'] ?? '') === 'running';
        $out = [
            'running' => $running,
            'pid' => $running ? $pid : 0,
            'dry_run' => ($state['dry_run'] ?? '0') === '1',
            'index' => (int)($state['index'] ?? 0),
            'total' => (int)($state['total'] ?? 0),
            'share' => (string)($state['share'] ?? ''),
            'plan' => (string)($state['plan'] ?? ''),
            'started' => (int)($state['started'] ?? 0),
            'bytes' => 0.0,
            'total_bytes' => 0.0,
        ];
        if ($running && ($state['log'] ?? '') !== '') {
            $stats = self::lastStats($state['log']);
            $out['bytes'] = (float)($stats['bytes'] ?? 0);
            $out['total_bytes'] = (float)($stats['totalBytes'] ?? 0);
        }
        return $out;
    }

    /** The most recent progress report near the end of a log that is still being written. */
    private static function lastStats(string $file): array
    {
        $size = @filesize($file);
        $fh = @fopen($file, 'r');
        if ($fh === false || $size === false) {
            return [];
        }
        fseek($fh, max(0, $size - 65536));
        $tail = (string)stream_get_contents($fh);
        fclose($fh);
        foreach (array_reverse(explode("\n", $tail)) as $line) {
            if (str_contains($line, '"stats"')) {
                $row = json_decode($line, true);
                if (is_array($row) && is_array($row['stats'] ?? null)) {
                    return $row['stats'];
                }
            }
        }
        return [];
    }
}
