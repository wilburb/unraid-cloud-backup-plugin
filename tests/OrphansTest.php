<?php
// Files in the cloud that are no longer on the server (Cloud Only tab).
// Run: php tests/OrphansTest.php

require_once __DIR__ . '/harness.php';
require_once plugin_dir() . '/include/Api.php';

$dirs = isolate();
$pricing = UcbConfig::pricing();
$G = 1073741824;

// --- plans: archive uploads to "enc" -------------------------------------------
$plans = (array)UcbApi::handle(['action' => 'state'])['plans'];
$plans['archive']['remote'] = 'enc';
putenv('CB_UPDATE_CRON=' . $dirs['tmp'] . '/no-update-cron');
UcbApi::handle(['action' => 'save_plans', 'plans' => json_encode($plans)]);

// --- the shares on the server ----------------------------------------------------
$root = $dirs['tmp'] . '/user';
mkdir("$root/photos/2020", 0777, true);
mkdir("$root/docs", 0777, true);
file_put_contents("$root/photos/2020/kept.jpg", 'x');
file_put_contents("$root/docs/kept.txt", 'x');
mkdir("$root/docs/now-a-folder");
putenv("CB_USER_ROOT=$root");
$started = fn() => file_put_contents($dirs['var'], "mdState=\"STARTED\"\nfsState=\"Started\"\n");
$stopped = fn() => file_put_contents($dirs['var'], "mdState=\"STOPPED\"\nfsState=\"Stopped\"\n");
$started();

$or = fn() => ((array)UcbApi::handle(['action' => 'state'])['orphans']['remotes'])['enc'];
$s = UcbApi::handle(['action' => 'state']);
check('state reports the comparison for remotes that plans use', $s['orphans']['running'] === false && array_keys((array)$s['orphans']['remotes']) === ['enc']);
check('nothing compared yet', $or()['compared_at'] === null && $or()['count'] === 0 && $or()['shares'] === [] && $or()['error'] === '');

// --- starting a comparison ----------------------------------------------------------
$r = UcbApi::handle(['action' => 'orphans_start', 'remote' => 'other']);
check('only a remote that a plan uses can be compared', $r['ok'] === false && str_contains($r['error'], 'plans uploads to'));
$r = UcbApi::handle(['action' => 'orphans_start', 'remote' => 'enc']);
check('comparing needs a file list first', $r['ok'] === false && str_contains($r['error'], 'no file list'));
$r = UcbApi::handle(['action' => 'orphans', 'remote' => 'enc']);
check('there are no files to show before a comparison', $r['ok'] === false && str_contains($r['error'], 'not been compared'));
$e = UcbOrphans::build('enc', [UcbApi::class, 'arrayStarted']);
check('a comparison without a list reports why', str_contains($e['error'], 'no file list') && str_contains($or()['error'], 'no file list'));

// --- the list of what is in the cloud ------------------------------------------------
$lines = [
    "100\t2026-01-02 03:04:05\tphotos/2020/kept.jpg",
    "$G\t2025-06-01 00:00:00\tphotos/2020/removed.jpg",
    "50\t2025-06-01 00:00:00\tphotos/2019/whole folder removed.jpg",
    "7\t2025-06-01 00:00:00\tdocs/kept.txt",
    "9\t2025-06-01 00:00:00\tdocs/now-a-folder",
    "30\t2025-06-01 00:00:00\tdocs/Removed Report.txt",
    "500\t2025-06-01 00:00:00\tgone-share/a.bin",
    "500\t2025-06-01 00:00:00\tgone-share/sub/b.bin",
    "999\t2025-06-01 00:00:00\t_packed/app/app-20260101T000000Z.tar",
    "5\t2025-06-01 00:00:00\tdocs/../../outside.txt",
    "a broken line",
];
file_put_contents(UcbIndex::listFile('enc'), implode("\n", $lines) . "\n");
file_put_contents($dirs['tmp'] . '/index.json', json_encode(['enc' => ['listed_epoch' => 1767225600, 'count' => 10, 'error' => '']]));

file_put_contents($dirs['tmp'] . '/orphans.pid', (string)getmypid());
file_put_contents($dirs['tmp'] . '/orphans.job', 'enc');
$r = UcbApi::handle(['action' => 'orphans_start', 'remote' => 'enc']);
check('a second comparison is refused while one runs', $r['ok'] === false && str_contains($r['error'], 'already'));
$s = UcbApi::handle(['action' => 'state']);
check('state says which remote is being compared', $s['orphans']['running'] === true && $s['orphans']['comparing'] === 'enc');
file_put_contents($dirs['tmp'] . '/orphans.pid', '0');

$stopped();
$r = UcbApi::handle(['action' => 'orphans_start', 'remote' => 'enc']);
check('comparing is refused while the array is stopped', $r['ok'] === false && str_contains($r['error'], 'array'));
$e = UcbOrphans::build('enc', [UcbApi::class, 'arrayStarted']);
check('with the array stopped nothing is reported as removed', str_contains($e['error'], 'array') && $e['count'] === 0
    && !is_file(UcbOrphans::resultFile('enc')));
$started();

// --- comparing ------------------------------------------------------------------------
$e = UcbOrphans::build('enc', [UcbApi::class, 'arrayStarted']);
check('the comparison succeeds', $e['error'] === '');
check('packed archives, unsafe paths, and broken lines are not compared', $e['checked'] === 8);
check('files no longer on the server are counted', $e['count'] === 5 && $e['bytes'] == $G + 50 + 30 + 500 + 500);

$o = $or();
$byShare = array_column($o['shares'], null, 'name');
check('they are grouped by share', array_keys($byShare) === ['docs', 'gone-share', 'photos']);
check('a share that is gone altogether is marked', $byShare['gone-share']['gone'] === true && $byShare['gone-share']['count'] === 2
    && $byShare['photos']['gone'] === false && $byShare['photos']['count'] === 2 && $byShare['docs']['count'] === 1);
near('what they cost to keep, at the plan\'s storage class', $byShare['photos']['monthly'], ($G + 50) / $G * $pricing['ARCHIVE']['storage_gib_month']);
near('and in total', $o['monthly'], ($G + 1080) / $G * $pricing['ARCHIVE']['storage_gib_month']);
check('the result is dated and not stale', $o['compared_at'] !== null && $o['stale'] === false && $o['checked'] === 8);
check('state encodes to JSON', json_encode(UcbApi::handle(['action' => 'state'])) !== false);

// --- showing the files ------------------------------------------------------------------
$r = UcbApi::handle(['action' => 'orphans', 'remote' => 'enc']);
check('every file is listed without a filter', $r['ok'] === true && $r['total'] === 5 && array_column($r['matches'], 'path') === [
    'docs/Removed Report.txt', 'gone-share/a.bin', 'gone-share/sub/b.bin', 'photos/2019/whole folder removed.jpg', 'photos/2020/removed.jpg']);
check('a file still on the server is never listed', !in_array('photos/2020/kept.jpg', array_column($r['matches'], 'path'), true)
    && !in_array('docs/now-a-folder', array_column($r['matches'], 'path'), true));
$r = UcbApi::handle(['action' => 'orphans', 'remote' => 'enc', 'q' => 'REMOVED photos']);
check('the files can be filtered by name', array_column($r['matches'], 'path') === ['photos/2019/whole folder removed.jpg', 'photos/2020/removed.jpg']);
check('size and time come back for the page', $r['matches'][1]['size'] == $G && $r['matches'][1]['modified'] === '2025-06-01T00:00:00Z');
$r = UcbApi::handle(['action' => 'orphans', 'remote' => 'other']);
check('only a remote that a plan uses can be shown', $r['ok'] === false);

// --- the server is never changed -----------------------------------------------------------
check('the shares are untouched', is_file("$root/photos/2020/kept.jpg") && is_file("$root/docs/kept.txt") && is_dir("$root/docs/now-a-folder")
    && count(scandir($root)) === 4 && !file_exists(dirname($root) . '/outside.txt'));

// --- a refreshed list makes the result stale; a failed comparison replaces it ------------------
file_put_contents($dirs['tmp'] . '/index.json', json_encode(['enc' => ['listed_epoch' => 1767225600 + 60, 'count' => 10, 'error' => '']]));
check('a newer file list marks the result as stale', $or()['stale'] === true);
$n = 0;
$e = UcbOrphans::build('enc', function () use (&$n) { return ++$n === 1; });
check('an array that stops part-way throws the result away', str_contains($e['error'], 'stopped during') && $e['count'] === 0);
check('and the page is told', str_contains($or()['error'], 'stopped during') && $or()['compared_at'] === null && $or()['shares'] === []);

putenv('CB_USER_ROOT');
finish();
