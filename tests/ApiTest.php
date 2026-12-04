<?php
// Web actions, driven without a web server. Run: php tests/ApiTest.php

require_once __DIR__ . '/harness.php';
require_once plugin_dir() . '/include/Api.php';

$dirs = isolate();

$r = UcbApi::handle(['action' => 'nope']);
check('unknown action is refused', $r['ok'] === false);

// --- before any scan -------------------------------------------------------
$r = UcbApi::handle(['action' => 'state']);
check('state works with no scan', $r['ok'] === true && $r['scan'] === null && $r['estimate'] === null);
check('state lists the default plans', array_keys((array)$r['plans']) === ['archive', 'rolling']);
check('state lists classes with minimums', $r['classes']['ARCHIVE']['min_days'] === 365);
check('array reported stopped without var.ini', $r['array_started'] === false);
check('not scanning', $r['scanning']['running'] === false && $r['scanning']['error'] === '');
check('state encodes to JSON', json_encode($r) !== false);

$r = UcbApi::handle(['action' => 'scan_start']);
check('scan refused while the array is stopped', $r['ok'] === false && str_contains($r['error'], 'array'));

// --- with a scan -----------------------------------------------------------
file_put_contents($dirs['tmp'] . '/scan-latest.json', json_encode([
    'scanned_at' => '2026-01-01T00:00:00Z',
    'root' => '/mnt/user',
    'rolling_days' => 35,
    'shares' => [share('photos', 100, 15000, 0.0), share('ha-backups', 110, 780, 0.3, 0, 40, 280)],
]));
$r = UcbApi::handle(['action' => 'state']);
check('state includes the estimate', count($r['estimate']['rows']) === 2);
near('estimate total', $r['estimate']['totals']['monthly'], 0.12 + 0.40);

// --- saving shares ---------------------------------------------------------
$r = UcbApi::handle(['action' => 'save_shares', 'shares' => json_encode([
    'photos' => ['plan' => '', 'excludes' => '*.tmp'],
    'ha-backups' => ['plan' => 'rolling', 'excludes' => ''],
])]);
check('save_shares succeeds', $r['ok'] === true);
near('saved choices change the total', $r['estimate']['totals']['monthly'], 0.40);
check('excludes come back', ((array)$r['excludes'])['photos'] === '*.tmp');
check('shares.json was written', is_file($dirs['config'] . '/shares.json'));

$r = UcbApi::handle(['action' => 'save_shares', 'shares' => json_encode(['photos' => ['plan' => 'archive', 'excludes' => '']])]);
$stored = UcbConfig::assignments();
check('a partial save keeps other shares', $r['ok'] === true && $stored['ha-backups']['plan'] === 'rolling' && $stored['photos']['plan'] === 'archive');
UcbApi::handle(['action' => 'save_shares', 'shares' => json_encode(['photos' => ['plan' => '', 'excludes' => '*.tmp']])]);

$r = UcbApi::handle(['action' => 'save_shares', 'shares' => json_encode(['photos' => ['plan' => 'ghost']])]);
check('unknown plan gives a readable error', $r['ok'] === false && str_contains($r['error'], 'does not exist'));
$r = UcbApi::handle(['action' => 'save_shares', 'shares' => 'not json']);
check('malformed payload is refused', $r['ok'] === false);
$r = UcbApi::handle(['action' => 'save_shares']);
check('missing payload is refused', $r['ok'] === false);

// --- saving plans ----------------------------------------------------------
$plans = (array)UcbApi::handle(['action' => 'state'])['plans'];
$plans['monthly-pack'] = ['name' => 'Monthly pack', 'remote' => '', 'class' => 'NEARLINE', 'mode' => 'packed',
    'schedule' => 'monthly', 'cron' => '', 'immutable' => false, 'max_age_days' => 0, 'retention_days' => 35];
$r = UcbApi::handle(['action' => 'save_plans', 'plans' => json_encode($plans)]);
check('save_plans succeeds', $r['ok'] === true && isset(((array)$r['plans'])['monthly-pack']));
$rows = array_column($r['estimate']['rows'], null, 'name');
near('new plan is costed for every share', $rows['photos']['plan_costs']['monthly-pack']['monthly'], 100 * 2 * 0.01);

$plans['monthly-pack']['retention_days'] = 10;
$r = UcbApi::handle(['action' => 'save_plans', 'plans' => json_encode($plans)]);
check('invalid plan gives a readable error', $r['ok'] === false && str_contains($r['error'], 'early-deletion'));
$now = (array)UcbApi::handle(['action' => 'state'])['plans'];
check('invalid save left the plans alone', $now['monthly-pack']['retention_days'] === 35);

// Deleting a plan that a share uses: the share shows as not backed up.
unset($plans['rolling'], $plans['monthly-pack']);
$r = UcbApi::handle(['action' => 'save_plans', 'plans' => json_encode($plans)]);
$rows = array_column($r['estimate']['rows'], null, 'name');
check('share on a deleted plan is flagged', $rows['ha-backups']['plan'] === '' && count($rows['ha-backups']['warnings']) >= 1);

// --- scan status -----------------------------------------------------------
file_put_contents($dirs['tmp'] . '/scan.progress', "2/5 photos\n");
file_put_contents($dirs['tmp'] . '/scan.pid', (string)getmypid());
$s = UcbApi::scanStatus();
check('live pid + unfinished progress = running', $s['running'] === true && $s['progress'] === '2/5 photos');
$r = UcbApi::handle(['action' => 'scan_start']);
check('second scan refused while one runs', $r['ok'] === false && str_contains($r['error'], 'already'));

file_put_contents($dirs['tmp'] . '/scan.pid', '999999999');
file_put_contents($dirs['tmp'] . '/scan.log', "2026-01-01T00:00:00Z ERROR: the array is not started; nothing to scan\n");
$s = UcbApi::scanStatus();
check('dead pid + unfinished progress = error from the log', $s['running'] === false && str_contains($s['error'], 'array is not started'));

file_put_contents($dirs['tmp'] . '/scan.progress', "done 5/5\n");
$s = UcbApi::scanStatus();
check('done = not running, no error', $s['running'] === false && $s['error'] === '');

// --- array state -----------------------------------------------------------
file_put_contents($dirs['var'], "mdState=\"STARTED\"\nfsState=\"Started\"\n");
check('array started is detected', UcbApi::arrayStarted() === true);
file_put_contents($dirs['var'], "mdState=\"STARTED\"\nfsState=\"Starting\"\n");
check('array still mounting is not started', UcbApi::arrayStarted() === false);

finish();
