<?php
/**
 * Helper for run.sh: everything that needs JSON. Command line only.
 *
 *   runner.php settings
 *       Four lines: rclone config path, bandwidth limit (or -), transfers, checkers.
 *   runner.php jobs --dir DIR [--plan ID]... [--share NAME]
 *       One job per line, tab separated:
 *       plan, mode, remote, immutable (0/1), max age in days, excludes file (or -), share.
 *       Without --plan, every plan that has a remote is included.
 *   runner.php finish --start EPOCH --status done|failed|interrupted --dry 0|1
 *                     --results FILE [--message TEXT]
 *       Records the run. Prints the notification level, then a one-line summary.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/../include/Rclone.php';
require_once __DIR__ . '/../include/Runner.php';

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

$command = $argv[1] ?? '';
$opts = ['plan' => []];
for ($i = 2; $i < count($argv); $i += 2) {
    $key = ltrim($argv[$i], '-');
    $value = $argv[$i + 1] ?? fail("{$argv[$i]} needs a value");
    if ($key === 'plan') {
        $opts['plan'][] = $value;
    } else {
        $opts[$key] = $value;
    }
}

try {
    $pricing = UcbConfig::pricing();
    $plans = UcbConfig::plans($pricing);

    if ($command === 'settings') {
        $settings = UcbConfig::settings();
        echo UcbRclone::configPath($settings), "\n";
        echo $settings['bwlimit'] === '' ? '-' : $settings['bwlimit'], "\n";
        echo $settings['transfers'], "\n", $settings['checkers'], "\n";
        exit(0);
    }

    if ($command === 'jobs') {
        $dir = $opts['dir'] ?? fail('jobs needs --dir');
        $scan = UcbConfig::readJson(UcbConfig::tmpDir() . '/scan-latest.json');
        $jobs = UcbRunner::jobs($plans, UcbConfig::assignments(), is_array($scan) ? $scan : null,
            $opts['plan'] === [] ? null : $opts['plan'], $opts['share'] ?? null, UcbConfig::settings()['global_excludes']);
        foreach ($jobs as $n => $job) {
            $excludes = '-';
            if ($job['excludes'] !== '') {
                $excludes = "$dir/excludes-$n.txt";
                if (file_put_contents($excludes, $job['excludes'] . "\n") === false) {
                    fail("cannot write $excludes");
                }
            }
            echo implode("\t", [$job['plan'], $job['mode'], $job['remote'], $job['immutable'] ? '1' : '0',
                $job['max_age_days'], $excludes, $job['share']]), "\n";
        }
        exit(0);
    }

    if ($command === 'finish') {
        $results = [];
        $file = $opts['results'] ?? '';
        foreach ($file !== '' && is_readable($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
            $f = explode("\t", $line);
            if (count($f) < 7) {
                continue;
            }
            $results[] = ['plan' => $f[0], 'share' => $f[1], 'mode' => $f[2], 'rc' => (int)$f[3],
                'log' => $f[4] === '-' ? '' : $f[4], 'bytes' => (float)$f[5], 'note' => $f[6] === '-' ? '' : $f[6]];
        }
        $record = UcbRunner::record($results, $plans, $pricing, $opts['status'] ?? 'done', ($opts['dry'] ?? '0') === '1',
            (int)($opts['start'] ?? time()), time(), $opts['message'] ?? '');
        UcbRunner::store($record);
        echo UcbRunner::notifyLevel($record), "\n", UcbRunner::summary($record), "\n";
        exit(0);
    }

    fail('usage: runner.php settings | jobs | finish');
} catch (InvalidArgumentException $e) {
    fail($e->getMessage());
} catch (Throwable $e) {
    fail('Internal error: ' . $e->getMessage());
}
