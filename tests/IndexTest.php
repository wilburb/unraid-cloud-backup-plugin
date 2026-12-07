<?php
// The file list behind search on the Restore tab. Run: php tests/IndexTest.php

require_once __DIR__ . '/harness.php';
require_once plugin_dir() . '/include/Api.php';

$dirs = isolate();
$pricing = UcbConfig::pricing();

// --- what listing costs -------------------------------------------------------
$c = UcbEstimate::listCosts(1000000, $pricing['ARCHIVE']);
check('a million names take a thousand list requests', $c['requests'] === 1000);
near('and cost one thousand operations', $c['fee'], $pricing['ARCHIVE']['class_a_per_1k']);
check('part of a page is a whole request', UcbEstimate::listCosts(1001, $pricing['ARCHIVE'])['requests'] === 2);
$c = UcbEstimate::listCosts(0, $pricing['ARCHIVE']);
check('an empty remote still takes one request', $c['requests'] === 1);
near('one request', $c['fee'], $pricing['ARCHIVE']['class_a_per_1k'] / 1000);

// --- plans: archive uploads to "enc", rolling to nothing -----------------------
$plans = (array)UcbApi::handle(['action' => 'state'])['plans'];
$plans['archive']['remote'] = 'enc';
putenv('CB_UPDATE_CRON=' . $dirs['tmp'] . '/no-update-cron');
UcbApi::handle(['action' => 'save_plans', 'plans' => json_encode($plans)]);

$ix = fn() => ((array)UcbApi::handle(['action' => 'state'])['index']['remotes'])['enc'];
$s = UcbApi::handle(['action' => 'state']);
check('state reports the index for remotes that plans use', $s['index']['running'] === false && array_keys((array)$s['index']['remotes']) === ['enc']);
check('with nothing known there is no estimate, only a rate', $ix()['objects'] === null && $ix()['source'] === '' && $ix()['listed_at'] === null);
near('the rate per million files', $ix()['per_million'], $pricing['ARCHIVE']['class_a_per_1k']);

// A scan: only shares with a saved plan on this remote are counted.
file_put_contents($dirs['tmp'] . '/scan-latest.json', json_encode(['scanned_at' => '2026-01-01T00:00:00Z', 'root' => '/mnt/user', 'rolling_days' => 35,
    'shares' => [share('photos', 100, 15000, 0.0), share('docs', 1, 2500, 0.0), share('other', 1, 999999, 0.0)]]));
UcbApi::handle(['action' => 'save_shares', 'shares' => json_encode(['photos' => ['plan' => 'archive', 'excludes' => ''], 'docs' => ['plan' => 'archive', 'excludes' => '']])]);
check('the scan gives a file count', $ix()['source'] === 'scan' && $ix()['objects'] == 17500 && $ix()['requests'] === 18);
near('and a cost', $ix()['fee'], 18 / 1000 * $pricing['ARCHIVE']['class_a_per_1k']);

file_put_contents($dirs['tmp'] . '/footprint.json', json_encode(['measured_epoch' => time(), 'remotes' => ['enc' => ['bytes' => 5, 'count' => 4200, 'error' => '']]]));
check('a measurement is preferred to the scan', $ix()['source'] === 'measured' && $ix()['objects'] == 4200 && $ix()['requests'] === 5);

// --- starting a listing ---------------------------------------------------------
$r = UcbApi::handle(['action' => 'index_start', 'remote' => 'enc']);
check('listing is refused until the cost is agreed', $r['ok'] === false && str_contains($r['error'], 'Confirm'));
$r = UcbApi::handle(['action' => 'index_start', 'remote' => 'other', 'agreed' => '1']);
check('only a remote that a plan uses can be listed', $r['ok'] === false && str_contains($r['error'], 'plans uploads to'));
file_put_contents($dirs['tmp'] . '/index.pid', (string)getmypid());
file_put_contents($dirs['tmp'] . '/index.job', 'enc');
$r = UcbApi::handle(['action' => 'index_start', 'remote' => 'enc', 'agreed' => '1']);
check('a second listing is refused while one runs', $r['ok'] === false && str_contains($r['error'], 'already'));
$s = UcbApi::handle(['action' => 'state']);
check('state says which remote is being listed', $s['index']['running'] === true && $s['index']['listing'] === 'enc');
file_put_contents($dirs['tmp'] . '/index.pid', '0');

// --- searching --------------------------------------------------------------------
$r = UcbApi::handle(['action' => 'search', 'remote' => 'enc', 'q' => 'budget']);
check('search needs a list first', $r['ok'] === false && str_contains($r['error'], 'no file list'));

$lines = [
    "12\t2026-12-04 18:39:40\tphotos/2020/Beach Day.JPG",
    "2048\t2026-01-02 03:04:05\tdocs/Budget 2024.xlsx",
    "100\t2025-06-01 00:00:00\tdocs/old/budget 2019.xlsx",
    "7\t2025-06-01 00:00:00\tdocs/Übersicht.txt",
    "a broken line",
    "5\t2025-06-01 00:00:00\tdocs/tab\tin name.txt",
];
for ($i = 0; $i < 250; $i++) {
    $lines[] = "1\t2025-01-01 00:00:00\tbulk/file$i.dat";
}
file_put_contents(UcbIndex::listFile('enc'), implode("\n", $lines) . "\n");
file_put_contents($dirs['tmp'] . '/index.json', json_encode(['enc' => ['listed_epoch' => 1767225600, 'count' => 255, 'error' => '']]));

check('the held list is reported with its age and count', $ix()['listed_at'] === '2026-01-01T00:00:00Z' && $ix()['count'] === 255
    && $ix()['source'] === 'list' && $ix()['objects'] == 255);

$r = UcbApi::handle(['action' => 'search', 'remote' => 'enc', 'q' => 'BUDGET']);
check('letter case does not matter', $r['ok'] === true && array_column($r['matches'], 'path') === ['docs/Budget 2024.xlsx', 'docs/old/budget 2019.xlsx']);
check('size and time come back for the page', $r['matches'][0]['size'] == 2048 && $r['matches'][0]['modified'] === '2026-01-02T03:04:05Z');
check('broken lines are not counted', $r['searched'] === 255 && $r['total'] === 2);
check('the fake remote offers no version history', $r['versions'] === false);
$r = UcbApi::handle(['action' => 'search', 'remote' => 'enc', 'q' => ' 2019  budget ']);
check('every word must match, in any order', array_column($r['matches'], 'path') === ['docs/old/budget 2019.xlsx']);
$r = UcbApi::handle(['action' => 'search', 'remote' => 'enc', 'q' => 'photos/2020']);
check('folder names match too', array_column($r['matches'], 'path') === ['photos/2020/Beach Day.JPG']);
$r = UcbApi::handle(['action' => 'search', 'remote' => 'enc', 'q' => 'tab']);
check('a name is everything after the second tab', array_column($r['matches'], 'path') === ["docs/tab\tin name.txt"]);
if (function_exists('mb_strtolower')) {
    $r = UcbApi::handle(['action' => 'search', 'remote' => 'enc', 'q' => 'übersicht']);
    check('accented letters match in any case', array_column($r['matches'], 'path') === ['docs/Übersicht.txt']);
}
$r = UcbApi::handle(['action' => 'search', 'remote' => 'enc', 'q' => 'bulk']);
check('long results are cut, with the full count', count($r['matches']) === UcbIndex::MAX_RESULTS && $r['total'] === 250
    && $r['matches'][0]['path'] === 'bulk/file0.dat' && $r['matches'][1]['path'] === 'bulk/file1.dat');
$r = UcbApi::handle(['action' => 'search', 'remote' => 'enc', 'q' => 'zzz']);
check('no match is an empty answer, not an error', $r['ok'] === true && $r['matches'] === [] && $r['total'] === 0);
$r = UcbApi::handle(['action' => 'search', 'remote' => 'enc', 'q' => 'b']);
check('one letter is too little', $r['ok'] === false && str_contains($r['error'], 'two characters'));
$r = UcbApi::handle(['action' => 'search', 'remote' => 'other', 'q' => 'budget']);
check('only a remote that a plan uses can be searched', $r['ok'] === false);
check('search replies encode to JSON', json_encode(UcbApi::handle(['action' => 'search', 'remote' => 'enc', 'q' => 'docs'])) !== false);

finish();
