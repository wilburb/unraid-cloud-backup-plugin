<?php
// Configuration: pricing, plans, assignments, settings. Run: php tests/ConfigTest.php

require_once __DIR__ . '/harness.php';
require_once plugin_dir() . '/include/Config.php';

$dirs = isolate();

// --- pricing ---------------------------------------------------------------
$pricing = UcbConfig::pricing();
near('archive storage rate', $pricing['ARCHIVE']['storage_gib_month'], 0.0012);
near('archive class A rate', $pricing['ARCHIVE']['class_a_per_1k'], 0.05);
near('nearline storage rate', $pricing['NEARLINE']['storage_gib_month'], 0.01);
near('egress rate', $pricing['COLDLINE']['egress_gib'], 0.12);
check('labels are read', $pricing['ARCHIVE']['label'] === 'GCS Archive');
check('all classes present', array_keys($pricing) === ['ARCHIVE', 'COLDLINE', 'NEARLINE', 'STANDARD', 'B2']);

file_put_contents($dirs['config'] . '/pricing.cfg', "[ARCHIVE]\nstorage_gib_month=\"0.002\"\n\n[S3DEEP]\nlabel=\"S3 Deep Archive\"\nstorage_gib_month=\"0.00099\"\nmin_days=\"180\"\n");
$custom = UcbConfig::pricing();
near('override applies', $custom['ARCHIVE']['storage_gib_month'], 0.002);
near('override keeps other keys', $custom['ARCHIVE']['retrieval_gib'], 0.05);
near('override leaves other classes', $custom['NEARLINE']['storage_gib_month'], 0.01);
check('users can add a class', $custom['S3DEEP']['label'] === 'S3 Deep Archive' && $custom['S3DEEP']['min_days'] === 180.0);

file_put_contents($dirs['config'] . '/pricing.cfg', "[ARCHIVE]\nstorage_gib_month=\"cheap\"\n");
$threw = false;
try {
    UcbConfig::pricing();
} catch (RuntimeException $e) {
    $threw = true;
}
check('non-numeric price is rejected', $threw);
unlink($dirs['config'] . '/pricing.cfg');

// --- plans -----------------------------------------------------------------
$plans = UcbConfig::plans($pricing);
check('defaults load when nothing is saved', array_keys($plans) === ['archive', 'rolling']);
check('default archive plan is immutable copy', $plans['archive']['mode'] === 'copy' && $plans['archive']['immutable'] === true);
check('default rolling plan is 8/35', $plans['rolling']['max_age_days'] === 8 && $plans['rolling']['retention_days'] === 35);
check('reading defaults writes nothing to flash', !file_exists($dirs['config'] . '/plans.json'));

$base = ['name' => 'Test', 'remote' => 'backup-archive:', 'class' => 'ARCHIVE', 'mode' => 'copy',
    'schedule' => 'weekly', 'cron' => '', 'immutable' => 'true', 'max_age_days' => '', 'retention_days' => ''];
$n = UcbConfig::normalizePlan($base, $pricing);
check('trailing colon is dropped from the remote', $n['remote'] === 'backup-archive');
check('form strings become typed values', $n['immutable'] === true && $n['max_age_days'] === 0);
check('copy plans drop retention', UcbConfig::normalizePlan(['retention_days' => 99] + $base, $pricing)['retention_days'] === 0);

$bad = fn(array $over, string $needle = '') => rejects(fn() => UcbConfig::normalizePlan($over + $base, $pricing), $needle);
check('empty name rejected', $bad(['name' => ' ']));
check('markup in name rejected', $bad(['name' => '<b>x</b>']));
check('bad remote rejected', $bad(['remote' => 'x; reboot']));
check('unknown class rejected', $bad(['class' => 'GLACIER'], 'storage class'));
check('unknown mode rejected', $bad(['mode' => 'sync'], 'mode'));
check('unknown schedule rejected', $bad(['schedule' => 'hourly']));
check('custom schedule needs cron', $bad(['schedule' => 'custom', 'cron' => '']));
check('cron cannot carry a command', $bad(['schedule' => 'custom', 'cron' => '0 3 * * * reboot']));
check('valid cron accepted', UcbConfig::normalizePlan(['schedule' => 'custom', 'cron' => '0 3 1 */2 *'] + $base, $pricing)['cron'] === '0 3 1 */2 *');
check('cron ignored unless custom', UcbConfig::normalizePlan(['cron' => '0 3 * * *'] + $base, $pricing)['cron'] === '');
check('negative days rejected', $bad(['mode' => 'packed', 'retention_days' => -1]));
check('fractional days rejected', $bad(['mode' => 'packed', 'retention_days' => '1.5']));

$rolling = ['mode' => 'rolling', 'class' => 'NEARLINE', 'max_age_days' => 8, 'retention_days' => 35];
check('rolling plan accepted', UcbConfig::normalizePlan($rolling + $base, $pricing)['immutable'] === false);
check('rolling needs a window', $bad(['max_age_days' => 0] + $rolling));
check('window must be shorter than retention', $bad(['max_age_days' => 35] + $rolling, 'shorter'));
check('retention below the class minimum is rejected', $bad(['retention_days' => 20, 'max_age_days' => 5] + $rolling, 'early-deletion'));
check('rolling in archive class with short retention is rejected', $bad(['class' => 'ARCHIVE'] + $rolling, '365'));
check('packed keep-all accepted in archive', UcbConfig::normalizePlan(['mode' => 'packed'] + $base, $pricing)['retention_days'] === 0);
check('packed short retention in archive rejected', $bad(['mode' => 'packed', 'retention_days' => 90], 'early-deletion'));

check('bad plan id rejected', rejects(fn() => UcbConfig::normalizePlans(['Bad Id' => $base], $pricing)));
$many = array_fill_keys(array_map(fn($i) => "p$i", range(1, 21)), $base);
check('too many plans rejected', rejects(fn() => UcbConfig::normalizePlans($many, $pricing)));

$two = ['photos-plan' => $base, 'roll' => $rolling + $base];
$saved = UcbConfig::savePlans($two, $pricing);
check('saved plans are returned', array_keys($saved) === ['photos-plan', 'roll']);
check('saved plans are read back', UcbConfig::plans($pricing) === $saved);
$old = time() - 1000;
touch($dirs['config'] . '/plans.json', $old);
clearstatcache();
UcbConfig::savePlans($two, $pricing);
clearstatcache();
check('saving identical plans does not rewrite the file', filemtime($dirs['config'] . '/plans.json') === $old);

file_put_contents($dirs['config'] . '/plans.json', '{"x": {"name": "broken"}}');
check('a corrupt plans file falls back to defaults', array_keys(UcbConfig::plans($pricing)) === ['archive', 'rolling']);
unlink($dirs['config'] . '/plans.json');
$plans = UcbConfig::plans($pricing);

// --- assignments -----------------------------------------------------------
check('no assignments by default', UcbConfig::assignments() === []);
$in = [
    'photos' => ['plan' => 'archive', 'excludes' => "*.tmp\r\n\n# note\n  Thumbs.db  \n"],
    'home videos' => ['plan' => '', 'excludes' => ''],
    '../etc' => ['plan' => 'archive'],
    '' => ['plan' => 'archive'],
];
$out = UcbConfig::saveAssignments($in, $plans);
check('path tricks and empty names are dropped', array_keys($out) === ['home videos', 'photos']);
check('excludes are cleaned', $out['photos']['excludes'] === "*.tmp\nThumbs.db");
check('skip is stored as an empty plan', $out['home videos']['plan'] === '');
check('assignments are read back', UcbConfig::assignments() === $out);
check('unknown plan rejected', rejects(fn() => UcbConfig::saveAssignments(['photos' => ['plan' => 'nope']], $plans), 'does not exist'));
check('a rejected save changes nothing', UcbConfig::assignments() === $out);

// --- settings --------------------------------------------------------------
check('default scan excludes', UcbConfig::settings()['scan_excludes'] === 'appdata system domains isos');
$s = UcbConfig::saveSettings(['scan_excludes' => "  system   isos ../x  system "]);
check('scan excludes are cleaned and de-duplicated', $s['scan_excludes'] === 'system isos');
check('settings are read back', UcbConfig::settings()['scan_excludes'] === 'system isos');
check('an empty exclude list is allowed', UcbConfig::saveSettings(['scan_excludes' => ''])['scan_excludes'] === '');

check('desktop clutter is skipped in every share by default', UcbConfig::settings()['global_excludes'] === "._*\n.DS_Store\nThumbs.db\ndesktop.ini");
$s = UcbConfig::saveSettings(['global_excludes' => "*.bak\r\n\n# note\n  .DS_Store  \n"]);
check('patterns for every share are cleaned', $s['global_excludes'] === "*.bak\n.DS_Store");
check('patterns for every share are read back', UcbConfig::settings()['global_excludes'] === "*.bak\n.DS_Store");
check('saving them keeps the other settings', $s['scan_excludes'] === '' && $s['transfers'] === 8);
check('the list for every share can be emptied', UcbConfig::saveSettings(['global_excludes' => ''])['global_excludes'] === ''
    && UcbConfig::settings()['global_excludes'] === '');
check('merged patterns: every share first, no repeats, no blank lines',
    UcbConfig::mergeExcludes("._*\n*.tmp", "*.tmp\ncache/**") === "._*\n*.tmp\ncache/**"
    && UcbConfig::mergeExcludes('', '') === '' && UcbConfig::mergeExcludes('', '*.tmp') === '*.tmp');

$base = UcbConfig::SETTING_DEFAULTS;
check('no restore folder by default', $base['restore_dir'] === '');
check('a restore folder inside a share is accepted, without its trailing slash',
    UcbConfig::normalizeRunSettings(['restore_dir' => ' /mnt/user/restore/ '], $base)['restore_dir'] === '/mnt/user/restore');
$badDir = fn(string $d) => rejects(fn() => UcbConfig::normalizeRunSettings(['restore_dir' => $d], $base), 'restore folder');
check('the restore folder must be inside a share or disk', $badDir('/mnt/user') && $badDir('/mnt') && $badDir('/boot/restore')
    && $badDir('restore') && $badDir('/mnt/user/../../etc') && $badDir("/mnt/user/re\nstore"));

finish();
