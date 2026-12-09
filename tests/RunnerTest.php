<?php
// Run planning, log parsing, history, schedule, and the rclone remote list.
// Run: php tests/RunnerTest.php

require_once __DIR__ . '/harness.php';
require_once plugin_dir() . '/include/Rclone.php';
require_once plugin_dir() . '/include/Runner.php';

$dirs = isolate();
$pricing = UcbConfig::pricing();

$plan = fn(array $over) => $over + ['name' => 'P', 'remote' => 'enc', 'class' => 'ARCHIVE', 'mode' => 'copy',
    'schedule' => 'weekly', 'cron' => '', 'immutable' => true, 'max_age_days' => 0, 'retention_days' => 0];
$plans = UcbConfig::normalizePlans([
    'archive' => $plan(['name' => 'Archive']),
    'rolling' => $plan(['name' => 'Rolling', 'remote' => 'encroll', 'class' => 'NEARLINE', 'mode' => 'rolling',
        'schedule' => 'daily', 'immutable' => false, 'max_age_days' => 8, 'retention_days' => 35]),
    'unset' => $plan(['name' => 'No remote', 'remote' => '', 'schedule' => 'custom', 'cron' => '30 4 * * 1']),
], $pricing);

// --- jobs --------------------------------------------------------------------
$assign = [
    'big' => ['plan' => 'archive', 'excludes' => ''],
    'small' => ['plan' => 'archive', 'excludes' => "*.tmp\ncache/**"],
    'backups' => ['plan' => 'rolling', 'excludes' => ''],
    'skipped' => ['plan' => '', 'excludes' => ''],
    'orphan' => ['plan' => 'unset', 'excludes' => ''],
];
$scan = ['shares' => [['name' => 'big', 'bytes' => 5000], ['name' => 'small', 'bytes' => 10], ['name' => 'backups', 'bytes' => 300]]];

$jobs = UcbRunner::jobs($plans, $assign, $scan, null);
check('all plans with a remote, smallest share first', array_column($jobs, 'share') === ['small', 'backups', 'big']);
check('copy job carries immutable', $jobs[0]['immutable'] === true && $jobs[0]['max_age_days'] === 0);
check('rolling job carries the upload window', $jobs[1]['max_age_days'] === 8 && $jobs[1]['immutable'] === false);
check('job carries remote and excludes', $jobs[0]['remote'] === 'enc' && $jobs[0]['excludes'] === "*.tmp\ncache/**");
$withGlobal = UcbRunner::jobs($plans, $assign, $scan, null, null, "._*\n*.tmp");
check('patterns for every share come first, without repeats', $withGlobal[0]['excludes'] === "._*\n*.tmp\ncache/**");
check('patterns for every share reach a share with none of its own', $withGlobal[1]['excludes'] === "._*\n*.tmp");
check('one plan only', array_column(UcbRunner::jobs($plans, $assign, $scan, ['rolling']), 'share') === ['backups']);
check('one share only', array_column(UcbRunner::jobs($plans, $assign, $scan, null, 'big'), 'share') === ['big']);
check('without a scan, shares run in name order', array_column(UcbRunner::jobs($plans, $assign, null, ['archive']), 'share') === ['big', 'small']);
check('a plan without a remote is refused', rejects(fn() => UcbRunner::jobs($plans, $assign, $scan, ['unset']), 'no remote'));
check('an unknown plan is refused', rejects(fn() => UcbRunner::jobs($plans, $assign, $scan, ['ghost']), 'no plan'));
$noRemotes = UcbConfig::normalizePlans(['a' => $plan(['remote' => ''])], $pricing);
check('no remotes at all is refused', rejects(fn() => UcbRunner::jobs($noRemotes, $assign, $scan, null), 'No plan has a remote'));
check('shares without a saved plan are never included', UcbRunner::jobs($plans, [], $scan, null) === []);

// --- log parsing -------------------------------------------------------------
$log = $dirs['tmp'] . '/a.log';
$line = fn(array $row) => json_encode($row) . "\n";
file_put_contents($log,
    $line(['level' => 'info', 'msg' => 'Copied (new)', 'object' => 'a.jpg', 'size' => 1000])
    . $line(['level' => 'info', 'msg' => 'Copied (new)', 'object' => 'b.jpg', 'size' => 500])
    . "not json\n"
    . $line(['level' => 'error', 'msg' => 'Source and destination exist but do not match: immutable file modified', 'object' => 'c.jpg'])
    . $line(['level' => 'notice', 'msg' => 'stats', 'stats' => ['bytes' => 100, 'transfers' => 1, 'errors' => 0]])
    . $line(['level' => 'notice', 'msg' => 'stats', 'stats' => ['bytes' => 1500, 'transfers' => 2, 'errors' => 1, 'lastError' => 'immutable file modified']]));
$s = UcbRunner::summarizeLog($log, false);
check('copied files are counted', $s['files'] === 2);
near('bytes come from the last stats line', $s['bytes'], 1500);
check('immutable conflicts are counted apart from errors', $s['conflicts'] === 1 && $s['errors'] === 0 && $s['last_error'] === '');

file_put_contents($log,
    $line(['level' => 'notice', 'msg' => 'Skipped copy as --dry-run is set (size 2Ki)', 'object' => 'a', 'size' => 2048])
    . $line(['level' => 'notice', 'msg' => 'Skipped copy as --dry-run is set (size 1Ki)', 'object' => 'b', 'size' => 1024])
    . $line(['level' => 'notice', 'msg' => 'stats', 'stats' => ['bytes' => 0, 'transfers' => 0, 'errors' => 0]]));
$s = UcbRunner::summarizeLog($log, true);
check('dry run counts planned files', $s['files'] === 2);
near('dry run sums planned bytes', $s['bytes'], 3072);

file_put_contents($log, $line(['level' => 'error', 'msg' => 'stats', 'stats' => ['bytes' => 10, 'transfers' => 0, 'errors' => 3, 'lastError' => 'permission denied']]));
$s = UcbRunner::summarizeLog($log, false);
check('real errors are reported with the last message', $s['errors'] === 3 && $s['last_error'] === 'permission denied');
$s = UcbRunner::summarizeLog($dirs['tmp'] . '/missing.log', false);
check('a missing log reads as nothing uploaded', $s['files'] === 0 && $s['errors'] === 0);

// --- run record --------------------------------------------------------------
$gib = 1073741824;
file_put_contents($log, $line(['msg' => 'stats', 'stats' => ['bytes' => 10 * $gib, 'transfers' => 2000, 'errors' => 0]]));
$conflictLog = $dirs['tmp'] . '/c.log';
file_put_contents($conflictLog,
    $line(['level' => 'error', 'msg' => 'Source and destination exist but do not match: immutable file modified', 'object' => 'x'])
    . $line(['level' => 'error', 'msg' => 'Failed to copy: immutable file modified'])
    . $line(['msg' => 'stats', 'stats' => ['bytes' => 0, 'transfers' => 0, 'errors' => 1]]));
$row = fn(array $over) => $over + ['plan' => 'archive', 'share' => 's', 'mode' => 'copy', 'rc' => 0, 'log' => $log, 'bytes' => 0, 'note' => ''];

$rec = UcbRunner::record([$row([])], $plans, $pricing, 'done', false, 1000, 1060);
check('clean run is ok', $rec['status'] === 'ok' && $rec['shares'][0]['ok'] === true);
near('added monthly cost uses the plan class rate', $rec['added_monthly'], 10 * 0.0012);
near('upload fee uses the plan class rate', $rec['upload_ops'], 2000 / 1000 * 0.05);
check('times are ISO UTC', $rec['start'] === '1970-01-01T00:16:40Z' && $rec['end'] === '1970-01-01T00:17:40Z');
check('ok notifies as normal', UcbRunner::notifyLevel($rec) === 'normal');
check('summary names the totals', str_contains(UcbRunner::summary($rec), 'uploaded 2000 files (10.0 GiB)'));

$rec = UcbRunner::record([$row([]), $row(['rc' => 6, 'log' => $conflictLog])], $plans, $pricing, 'done', false, 0, 1);
check('exit 6 with only conflicts is a warning, not a failure', $rec['status'] === 'warning' && $rec['shares'][1]['ok'] === true && $rec['conflicts'] === 1);
check('warning notifies as warning', UcbRunner::notifyLevel($rec) === 'warning');
check('summary mentions unchanged conflicts', str_contains(UcbRunner::summary($rec), '1 changed file not uploaded'));

$rec = UcbRunner::record([$row([]), $row(['rc' => 1, 'log' => ''])], $plans, $pricing, 'done', false, 0, 1);
check('one failed share of two is a warning', $rec['status'] === 'warning' && $rec['errors'] === 1);
$rec = UcbRunner::record([$row(['rc' => 3, 'log' => '', 'note' => 'The share folder was not found.'])], $plans, $pricing, 'done', false, 0, 1);
check('every share failing is a failure', $rec['status'] === 'failed' && $rec['shares'][0]['note'] !== '');
check('failure notifies as alert', UcbRunner::notifyLevel($rec) === 'alert');

$rec = UcbRunner::record([], $plans, $pricing, 'failed', false, 0, 1, 'The array is not started.');
check('pre-flight failure keeps its message', $rec['status'] === 'failed' && UcbRunner::summary($rec) === 'The array is not started.');
$rec = UcbRunner::record([$row([])], $plans, $pricing, 'interrupted', false, 0, 1);
check('interrupted stays interrupted', $rec['status'] === 'interrupted' && UcbRunner::notifyLevel($rec) === 'alert');

$rec = UcbRunner::record([$row(['mode' => 'packed', 'log' => '', 'bytes' => 4 * $gib])], $plans, $pricing, 'done', true, 0, 1);
check('packed dry run reports one archive of the folder size', $rec['files'] === 1 && abs($rec['bytes'] - 4 * $gib) < 1 && $rec['status'] === 'ok');
check('dry run summary says would upload', str_contains(UcbRunner::summary($rec), 'would upload 1 file'));
$rec = UcbRunner::record([$row(['mode' => 'packed', 'log' => '', 'rc' => 1])], $plans, $pricing, 'done', false, 0, 1);
check('failed packed job uploads nothing', $rec['files'] === 0 && $rec['status'] === 'failed');

// --- storing -----------------------------------------------------------------
$dry = UcbRunner::record([$row([])], $plans, $pricing, 'done', true, 0, 1);
UcbRunner::store($dry);
check('dry run is kept in RAM', UcbConfig::readJson($dirs['tmp'] . '/run-latest.json')['dry_run'] === true);
check('dry run writes nothing to flash', !file_exists($dirs['config'] . '/history.jsonl'));
$real = UcbRunner::record([$row([])], $plans, $pricing, 'done', false, 0, 1);
for ($i = 0; $i < UcbRunner::HISTORY_MAX + 5; $i++) {
    UcbRunner::store(['n' => $i] + $real);
}
$history = file($dirs['config'] . '/history.jsonl', FILE_IGNORE_NEW_LINES);
check('history is capped', count($history) === UcbRunner::HISTORY_MAX);
check('history keeps the newest lines', json_decode(end($history), true)['n'] === UcbRunner::HISTORY_MAX + 4);
check('history lines are valid JSON', json_decode($history[0], true)['status'] === 'ok');

// --- reading history and logs --------------------------------------------------
$runLog = 'run-20260101T020000Z-1234.1.log';
file_put_contents($dirs['tmp'] . "/$runLog",
    $line(['level' => 'info', 'msg' => 'Copied (new)', 'object' => 'fine.jpg', 'size' => 5])
    . $line(['level' => 'error', 'msg' => 'Source and destination exist but do not match: immutable file modified', 'object' => 'edited.jpg'])
    . $line(['level' => 'error', 'msg' => 'Source and destination exist but do not match: immutable file modified', 'object' => 'edited.jpg'])
    . $line(['level' => 'error', 'msg' => 'Failed to copy: permission denied', 'object' => 'locked.jpg'])
    . $line(['level' => 'notice', 'msg' => 'stats', 'stats' => ['bytes' => 5, 'transfers' => 1, 'errors' => 2]]));
$rec = UcbRunner::record([$row(['rc' => 1, 'log' => $dirs['tmp'] . "/$runLog"]), $row(['share' => 't', 'log' => '/somewhere/else/run-20200101T000000Z-1.1.log'])],
    $plans, $pricing, 'done', false, 0, 1);
check('the record keeps only the log file name', $rec['shares'][0]['log'] === $runLog);
UcbRunner::store($rec);
file_put_contents($dirs['config'] . '/history.jsonl', "not json\n", FILE_APPEND);
$runs = UcbRunner::history();
check('history is read newest first and skips bad lines', count($runs) === UcbRunner::HISTORY_MAX && $runs[0]['shares'][0]['share'] === 's'
    && $runs[1]['n'] === UcbRunner::HISTORY_MAX + 4);
check('history says whether each log is still in RAM', $runs[0]['shares'][0]['log_here'] === true && $runs[0]['shares'][1]['log_here'] === false);

$p = UcbRunner::problems($runLog);
check('problems lists each failing file once', $p['found'] === true && array_column($p['lines'], 'object') === ['edited.jpg', 'locked.jpg'] && $p['more'] === false);
check('problems can be capped', UcbRunner::problems($runLog, 1)['more'] === true);
file_put_contents($dirs['tmp'] . '/secret.txt', json_encode(['level' => 'error', 'msg' => 'private']) . "\n");
check('only run logs can be read', UcbRunner::problems('secret.txt')['found'] === false
    && UcbRunner::problems('../tmp/' . $runLog)['found'] === false && UcbRunner::problems('run.state')['found'] === false);
check('a log that is gone is reported as not found', UcbRunner::problems('run-20260101T020000Z-1234.2.log')['found'] === false);

// --- run status --------------------------------------------------------------
check('no state file = not running', UcbRunner::status()['running'] === false);
$live = $dirs['tmp'] . '/live.log';
file_put_contents($live, $line(['msg' => 'x']) . $line(['msg' => 'stats', 'stats' => ['bytes' => 50, 'totalBytes' => 200]]) . $line(['msg' => 'y']));
file_put_contents($dirs['tmp'] . '/run.state', "state=running\npid=" . getmypid() . "\ndry_run=1\nstarted=5\ntotal=3\nindex=2\nshare=my = share\nplan=archive\nlog=$live\n");
$st = UcbRunner::status();
check('live run is reported', $st['running'] === true && $st['dry_run'] === true && $st['index'] === 2 && $st['total'] === 3);
check('share names with = survive', $st['share'] === 'my = share');
check('progress comes from the log tail', $st['bytes'] === 50.0 && $st['total_bytes'] === 200.0);
file_put_contents($dirs['tmp'] . '/run.state', "state=done\npid=" . getmypid() . "\n");
check('finished run is not running', UcbRunner::status()['running'] === false);
file_put_contents($dirs['tmp'] . '/run.state', "state=running\npid=999999999\n");
check('dead pid is not running', UcbRunner::status()['running'] === false);

// --- schedule ----------------------------------------------------------------
$settings = UcbConfig::settings();
check('schedules are off by default', $settings['schedules_enabled'] === false && UcbConfig::cronText($plans, $settings) === '');
$on = ['schedules_enabled' => true] + $settings;
$cron = UcbConfig::cronText($plans, $on);
check('weekly plan runs on Sundays at 02:00', (bool)preg_match('#^0 2 \* \* 0 \S*run\.sh\S* --wait --plan \'archive\' >/dev/null 2>&1$#m', $cron));
check('daily plan runs every day at 02:00', (bool)preg_match('#^0 2 \* \* \* .*--plan \'rolling\'#m', $cron));
check('a plan without a remote is not scheduled', !str_contains($cron, 'unset'));
check('no remotes = empty cron file', UcbConfig::cronText($noRemotes, $on) === '');
check('custom cron is used as given', UcbConfig::planCron($plans['unset']) === '30 4 * * 1');

$stub = $dirs['tmp'] . '/update_cron';
file_put_contents($stub, "#!/bin/sh\necho ran >> " . escapeshellarg($dirs['tmp'] . '/update_cron.log') . "\n");
chmod($stub, 0755);
putenv("CB_UPDATE_CRON=$stub");
$cronFile = $dirs['config'] . '/' . UcbConfig::PLUGIN . '.cron';
UcbConfig::applyCron($plans, $settings);
check('nothing is written while schedules are off', !file_exists($cronFile) && !file_exists($dirs['tmp'] . '/update_cron.log'));
UcbConfig::applyCron($plans, $on);
check('cron file is written and Unraid is told', file_get_contents($cronFile) === $cron && file_exists($dirs['tmp'] . '/update_cron.log'));
UcbConfig::applyCron($plans, $on);
check('an unchanged schedule does not reload cron', count(file($dirs['tmp'] . '/update_cron.log')) === 1);
UcbConfig::applyCron($plans, $settings);
check('switching schedules off empties the cron file', file_get_contents($cronFile) === '' && count(file($dirs['tmp'] . '/update_cron.log')) === 2);

// --- run settings ------------------------------------------------------------
$base = UcbConfig::SETTING_DEFAULTS;
check('defaults', $base['transfers'] === 8 && $base['checkers'] === 16 && $base['bwlimit'] === '');
$n = UcbConfig::normalizeRunSettings(['bwlimit' => ' 08:00,20M 23:00,off ', 'transfers' => '4', 'checkers' => 32,
    'schedules_enabled' => 'true', 'rclone_config' => '/boot/config/rclone/root/rclone.conf'], $base);
check('valid run settings are typed', $n['bwlimit'] === '08:00,20M 23:00,off' && $n['transfers'] === 4 && $n['checkers'] === 32
    && $n['schedules_enabled'] === true && $n['rclone_config'] === '/boot/config/rclone/root/rclone.conf');
$badSet = fn(array $in) => rejects(fn() => UcbConfig::normalizeRunSettings($in, $base));
check('bandwidth limit cannot carry shell text', $badSet(['bwlimit' => '10M; reboot']) && $badSet(['bwlimit' => '$(x)']) && $badSet(['bwlimit' => '--config']));
check('transfers must be in range', $badSet(['transfers' => 0]) && $badSet(['transfers' => 65]) && $badSet(['transfers' => 'many']));
check('checkers must be in range', $badSet(['checkers' => 129]));
check('config path must be absolute', $badSet(['rclone_config' => 'rclone.conf']));
$saved = UcbConfig::saveSettings(['transfers' => 2]);
check('saving one setting keeps the others', $saved['transfers'] === 2 && $saved['scan_excludes'] === 'appdata system domains isos');
check('settings are read back', UcbConfig::settings()['transfers'] === 2);
check('a rejected save changes nothing', rejects(fn() => UcbConfig::saveSettings(['transfers' => 999])) && UcbConfig::settings()['transfers'] === 2);

// --- remote list -------------------------------------------------------------
$dump = [
    'gcs' => ['type' => 'google cloud storage', 'service_account_credentials' => 'SECRET-KEY', 'token' => 'SECRET-TOKEN'],
    'enc' => ['type' => 'crypt', 'remote' => 'gcs:bucket/path', 'password' => 'SECRET-ONE', 'password2' => 'SECRET-TWO'],
    'loose' => ['type' => 'crypt', 'remote' => '/mnt/disk'],
    'broken' => 'text',
];
$remotes = UcbRclone::reduceDump($dump);
check('remotes are listed by name', array_keys($remotes) === ['enc', 'gcs', 'loose']);
check('crypt remote reports what it wraps', $remotes['enc'] === ['type' => 'crypt', 'encrypted' => true, 'base' => 'gcs', 'base_type' => 'google cloud storage']);
check('plain remote is marked unencrypted', $remotes['gcs']['encrypted'] === false);
check('no secret survives the reduction', !str_contains(json_encode($remotes), 'SECRET') && !str_contains(json_encode($remotes), 'bucket'));

$info = ['installed' => true, 'config' => '/x', 'remotes' => $remotes];
$testPlans = UcbConfig::normalizePlans([
    'good' => $plan(['remote' => 'enc']), 'plain' => $plan(['remote' => 'gcs']),
    'gone' => $plan(['remote' => 'nope']), 'none' => $plan(['remote' => '']),
], $pricing);
$notes = UcbRclone::planProblems($testPlans, $info);
check('a good plan has no notes', $notes['good'] === []);
check('an unencrypted remote is flagged', str_contains($notes['plain'][0], 'unencrypted'));
check('a missing remote is flagged', str_contains($notes['gone'][0], 'not in the rclone config'));
check('no remote is flagged', str_contains($notes['none'][0], 'No remote'));

putenv('CB_RCLONE=' . $dirs['tmp'] . '/no-such-rclone');
$info = UcbRclone::info(UcbConfig::settings());
check('missing rclone is reported, not fatal', $info['installed'] === false && $info['remotes'] === []);

// --- cloud footprint -----------------------------------------------------------
require_once plugin_dir() . '/include/Footprint.php';
$twoOnOne = UcbConfig::normalizePlans(['a' => $plan(['name' => 'A']), 'b' => $plan(['name' => 'B', 'immutable' => false]),
    'c' => $plan(['name' => 'C', 'remote' => ''])], $pricing);
check('plans that share a remote are measured once', UcbFootprint::targets($twoOnOne) === ['enc' => ['class' => 'ARCHIVE', 'plans' => ['A', 'B']]]);

$fp = UcbFootprint::read($plans, $pricing);
check('nothing measured yet', $fp['running'] === false && $fp['measured_at'] === null && $fp['wait'] === 0
    && array_column($fp['remotes'], 'measured') === [false, false]);

$stub = $dirs['tmp'] . '/rclone-stub';
file_put_contents($stub, "#!/bin/sh\ncase \"\$*\" in\n  *' enc:') echo '{\"count\":3,\"bytes\":2147483648,\"sizeless\":0}' ;;\n"
    . "  *) echo 'first line' >&2; echo 'bucket not found' >&2; exit 3 ;;\nesac\n");
chmod($stub, 0755);
putenv("CB_RCLONE=$stub");
UcbConfig::saveSettings(['rclone_config' => $dirs['tmp'] . '/rclone.conf']);
UcbFootprint::measure($plans, UcbConfig::settings());
$fp = UcbFootprint::read($plans, $pricing);
$byRemote = array_column($fp['remotes'], null, 'remote');
check('a measured remote reports objects and size', $byRemote['enc']['count'] === 3 && $byRemote['enc']['bytes'] === 2147483648.0 && $byRemote['enc']['error'] === '');
near('monthly cost uses the plan class rate', $byRemote['enc']['monthly'], 2 * 0.0012);
check('a remote that fails reports the last error line', $byRemote['encroll']['measured'] === true && $byRemote['encroll']['error'] === 'bucket not found');
near('the total leaves out failed remotes', $fp['monthly'], 2 * 0.0012);
check('a new measurement must wait', $fp['measured_at'] !== null && $fp['wait'] > 3500 && $fp['wait'] <= UcbFootprint::MIN_GAP);

finish();
