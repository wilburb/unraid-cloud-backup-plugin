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

// --- run settings and runs ---------------------------------------------------
putenv('CB_UPDATE_CRON=' . $dirs['tmp'] . '/no-update-cron');
$r = UcbApi::handle(['action' => 'state']);
check('state reports run, rclone, and plan details', $r['run']['running'] === false && isset($r['rclone']['installed'])
    && $r['last_run'] === null && ((array)$r['plan_shares'])['archive'] === 0 && ((array)$r['plan_cron'])['archive'] === '0 2 * * 0');
check('a plan without a remote carries a note', count(((array)$r['plan_notes'])['archive']) === 1);

$r = UcbApi::handle(['action' => 'save_settings', 'settings' => json_encode(['transfers' => 3, 'bwlimit' => '5M', 'scan_excludes' => 'x'])]);
check('save_settings succeeds', $r['ok'] === true && $r['settings']['transfers'] === 3 && $r['settings']['bwlimit'] === '5M');
check('save_settings leaves scan excludes alone', $r['settings']['scan_excludes'] !== 'x');
$r = UcbApi::handle(['action' => 'save_settings', 'settings' => json_encode(['transfers' => 0])]);
check('bad settings give a readable error', $r['ok'] === false && str_contains($r['error'], 'transfers'));

$r = UcbApi::handle(['action' => 'run_start', 'plan' => 'archive', 'dry_run' => '1']);
check('run refused while the array is stopped', $r['ok'] === false && str_contains($r['error'], 'array'));
file_put_contents($dirs['var'], "mdState=\"STARTED\"\nfsState=\"Started\"\n");
$r = UcbApi::handle(['action' => 'run_start', 'plan' => 'archive', 'dry_run' => '1']);
check('run refused for a plan without a remote', $r['ok'] === false && str_contains($r['error'], 'no remote'));
$r = UcbApi::handle(['action' => 'run_start', 'plan' => 'ghost']);
check('run refused for an unknown plan', $r['ok'] === false);
$r = UcbApi::handle(['action' => 'run_stop']);
check('stop refused when nothing runs', $r['ok'] === false);

$plans = (array)UcbApi::handle(['action' => 'state'])['plans'];
$plans['archive']['remote'] = 'enc';
UcbApi::handle(['action' => 'save_settings', 'settings' => json_encode(['schedules_enabled' => true])]);
$r = UcbApi::handle(['action' => 'save_plans', 'plans' => json_encode($plans)]);
$cron = (string)@file_get_contents($dirs['config'] . '/unraid-cloud-backup-plugin.cron');
check('saving a plan with a remote writes its schedule', $r['ok'] === true && str_contains($cron, "--plan 'archive'"));
$r = UcbApi::handle(['action' => 'run_start', 'plan' => 'archive']);
check('run refused when no share is assigned to the plan', $r['ok'] === false && str_contains($r['error'], 'No share'));

// --- history, log problems, cloud footprint ------------------------------------
$r = UcbApi::handle(['action' => 'history']);
check('history is empty before any run', $r['ok'] === true && $r['runs'] === []);
$r = UcbApi::handle(['action' => 'problems', 'log' => '../../etc/passwd']);
check('problems refuses anything but a run log', $r['ok'] === true && $r['found'] === false);
$r = UcbApi::handle(['action' => 'state']);
check('state reports the footprint', $r['footprint']['running'] === false && $r['footprint']['measured_at'] === null
    && $r['footprint']['remotes'][0]['remote'] === 'enc');
file_put_contents($dirs['tmp'] . '/footprint.json', json_encode(['measured_epoch' => time(), 'remotes' => ['enc' => ['bytes' => 0, 'count' => 0, 'error' => '']]]));
$r = UcbApi::handle(['action' => 'footprint_start']);
check('a second measurement within the hour is refused', $r['ok'] === false && str_contains($r['error'], 'less than an hour'));
$plans['archive']['remote'] = '';
UcbApi::handle(['action' => 'save_plans', 'plans' => json_encode($plans)]);
$r = UcbApi::handle(['action' => 'footprint_start']);
check('measuring is refused when no plan has a remote', $r['ok'] === false && str_contains($r['error'], 'nothing to measure'));

// --- a share that was removed after the scan ---------------------------------
$names = fn(array $r) => array_column($r['estimate']['rows'], 'name');
$r = UcbApi::handle(['action' => 'state']);
check('without a share folder to look in, the scan is shown as it is', count($names($r)) === 2);
$root = $dirs['tmp'] . '/user';
mkdir("$root/photos", 0777, true);
putenv("CB_USER_ROOT=$root");
$r = UcbApi::handle(['action' => 'state']);
check('a removed share is no longer listed', $names($r) === ['photos']);
check('a removed share is not counted for its plan', array_sum((array)$r['plan_shares']) === 0);
file_put_contents($dirs['var'], "mdState=\"STOPPED\"\nfsState=\"Stopped\"\n");
check('with the array stopped every share stays listed', count($names(UcbApi::handle(['action' => 'state']))) === 2);
UcbApi::handle(['action' => 'save_shares', 'shares' => json_encode(['photos' => ['plan' => '', 'excludes' => '']])]);
check('saving with the array stopped keeps the removed share', isset(UcbConfig::assignments()['ha-backups']));
file_put_contents($dirs['var'], "mdState=\"STARTED\"\nfsState=\"Started\"\n");
UcbApi::handle(['action' => 'save_shares', 'shares' => json_encode(['photos' => ['plan' => '', 'excludes' => '']])]);
check('saving the shares forgets the removed one', array_keys(UcbConfig::assignments()) === ['photos']);
putenv('CB_USER_ROOT');

finish();
