<?php
// Cost math. Run: php tests/EstimateTest.php
// The data set is the worked example in SPEC.md Appendix A.

require_once __DIR__ . '/harness.php';
require_once plugin_dir() . '/include/Config.php';
require_once plugin_dir() . '/include/Estimate.php';

isolate();
$pricing = UcbConfig::pricing();
$plans = UcbConfig::plans($pricing);
$G = UcbEstimate::GIB;

check('default plans are archive and rolling', array_keys($plans) === ['archive', 'rolling']);

// --- suggestions -----------------------------------------------------------
$videos = share('videos-home', 600, 300, 0.0);
$photos = share('photos', 100, 15000, 0.001, 4000);
$docs = share('documents', 8, 120, 0.01);
$ha = share('ha-backups', 110, 780, 0.30, 0, 40, 280);
$media = share('media', 2000, 900, 0.02);
$downloads = share('downloads', 50, 4000, 0.60);
$projects = share('projects', 10, 500, 0.10, 0, 2, 100);

check('stable share -> archive', UcbEstimate::suggest($videos)['kind'] === 'archive');
check('low churn -> archive', UcbEstimate::suggest($media)['kind'] === 'archive');
check('backup name -> rolling', UcbEstimate::suggest($ha)['kind'] === 'rolling');
check('transient name -> skip', UcbEstimate::suggest($downloads)['kind'] === 'skip');
check('name match ignores case', UcbEstimate::suggest(share('AppBackups', 1, 5, 0))['kind'] === 'rolling');
check('empty share -> skip', UcbEstimate::suggest(share('empty', 0, 0, 0))['kind'] === 'skip');
$s = UcbEstimate::suggest($projects);
check('high churn -> rolling', $s['kind'] === 'rolling');
check('high churn carries a warning', count($s['warnings']) === 1 && str_contains($s['warnings'][0], '10%'));
check('exactly 5% churn stays archive', UcbEstimate::suggest(share('x', 100, 10, 0.05))['kind'] === 'archive');
$s = UcbEstimate::suggest(share('scans', 50, 250000, 0.0, 200000));
check('many small files -> archive with hint', $s['kind'] === 'archive' && count($s['warnings']) === 1);
near('churn of empty share', UcbEstimate::churn(share('empty', 0, 0, 0)), 0.0);

check('archive kind -> first copy plan', UcbEstimate::suggestPlan($videos, $plans) === 'archive');
check('rolling kind -> first rolling plan', UcbEstimate::suggestPlan($ha, $plans) === 'rolling');
check('skip kind -> no plan', UcbEstimate::suggestPlan($downloads, $plans) === '');
check('no matching plan -> no plan', UcbEstimate::suggestPlan($ha, ['archive' => $plans['archive']]) === '');

// --- costs per plan --------------------------------------------------------
$c = UcbEstimate::planCosts($videos, $plans['archive'], $pricing);
near('videos monthly', $c['monthly'], 0.72);
near('videos upload ops', $c['upload_ops'], 0.015);
near('videos restore', $c['restore'], 102.0);

$c = UcbEstimate::planCosts($photos, $plans['archive'], $pricing);
near('photos monthly', $c['monthly'], 0.12);
near('photos upload ops', $c['upload_ops'], 0.75);
near('photos restore', $c['restore'], 17.0);

$c = UcbEstimate::planCosts($ha, $plans['rolling'], $pricing);
near('rolling uses the window footprint', $c['monthly'], 0.40);
near('rolling upload ops', $c['upload_ops'], 0.0028);
near('rolling restore', $c['restore'], 40 * 0.13);
near('rolling cloud bytes', $c['bytes'], 40 * $G, 1.0);

$noWindow = $ha;
unset($noWindow['rolling_window_bytes'], $noWindow['rolling_window_files']);
near('rolling falls back to full size', UcbEstimate::planCosts($noWindow, $plans['rolling'], $pricing)['monthly'], 1.10);

// A copy plan in another class is costed at that class.
$cold = ['class' => 'COLDLINE'] + $plans['archive'];
near('copy plan in coldline', UcbEstimate::planCosts($photos, $cold, $pricing)['monthly'], 0.40);

// --- packed plans ----------------------------------------------------------
$appdata = share('appdata', 50, 400000, 0.5);
$packed = ['name' => 'Monthly pack', 'remote' => '', 'class' => 'ARCHIVE', 'mode' => 'packed',
    'schedule' => 'monthly', 'cron' => '', 'immutable' => false, 'max_age_days' => 0, 'retention_days' => 0];

check('monthly, keep all: 13 copies within a year', UcbEstimate::packedCopies($packed) === 13);
check('monthly, 365-day retention: 13 copies', UcbEstimate::packedCopies(['retention_days' => 365] + $packed) === 13);
check('weekly, 35-day retention: 5 copies', UcbEstimate::packedCopies(['schedule' => 'weekly', 'retention_days' => 35] + $packed) === 5);
check('monthly, 35-day retention: 2 copies', UcbEstimate::packedCopies(['retention_days' => 35] + $packed) === 2);
check('daily, 30-day retention: 30 copies', UcbEstimate::packedCopies(['schedule' => 'daily', 'retention_days' => 30] + $packed) === 30);
check('custom schedule is treated as monthly', UcbEstimate::intervalDays(['schedule' => 'custom']) === 30);

$c = UcbEstimate::planCosts($appdata, $packed, $pricing);
near('packed monthly = size x copies x rate', $c['monthly'], 50 * 13 * 0.0012);
near('packed uploads one object per run', $c['upload_ops'], 1 / 1000 * 0.05);
near('packed restore fetches one copy', $c['restore'], 50 * 0.17);
check('packed reports copies', $c['copies'] === 13);

$nearPacked = ['class' => 'NEARLINE', 'retention_days' => 35] + $packed;
near('packed in nearline, 2 copies', UcbEstimate::planCosts($appdata, $nearPacked, $pricing)['monthly'], 50 * 2 * 0.01);

check('unknown mode is rejected', rejects(fn() => UcbEstimate::planCosts($media, ['mode' => 'glacier'] + $packed, $pricing)));
check('unknown class is rejected', rejects(fn() => UcbEstimate::planCosts($media, ['class' => 'NOPE'] + $packed, $pricing)));

near('B2 what-if for 1000 GiB', UcbEstimate::classCosts(1000 * $G, 0, $pricing['B2'])['monthly'], 7.4625);

// --- full table ------------------------------------------------------------
$scan = ['shares' => [$videos, $photos, $docs, $ha, $media, $downloads]];
$est = UcbEstimate::estimate($scan, ['media' => ['plan' => '']], $plans, $pricing);
$byName = array_column($est['rows'], null, 'name');

check('six rows', count($est['rows']) === 6);
check('saved choice wins over suggestion', $byName['media']['plan'] === '' && $byName['media']['suggested_plan'] === 'archive');
check('saved choice is flagged', $byName['media']['assigned'] === true && $byName['photos']['assigned'] === false);
check('suggestion used when nothing is saved', $byName['ha-backups']['plan'] === 'rolling');
check('skip suggestion gives no plan', $byName['downloads']['plan'] === '');
near('what-if is shown even for skipped shares', $byName['media']['what_if']['ARCHIVE']['monthly'], 2.40);
near('what-if coldline', $byName['photos']['what_if']['COLDLINE']['monthly'], 0.40);
near('every plan is costed for live totals', $byName['photos']['plan_costs']['rolling']['monthly'], 1.00);
near('skipped rows cost nothing', $byName['media']['costs']['monthly'], 0.0);

// archive: videos 0.72 + photos 0.12 + documents 0.0096; rolling: ha 0.40
near('total monthly', $est['totals']['monthly'], 0.72 + 0.12 + 0.0096 + 0.40);
near('total upload ops', $est['totals']['upload_ops'], 0.015 + 0.75 + 0.006 + 0.0028);
near('total source size excludes skipped', $est['totals']['bytes'], (600 + 100 + 8 + 110) * $G, 1.0);
near('total cloud size uses rolling window', $est['totals']['cloud_bytes'], (600 + 100 + 8 + 40) * $G, 1.0);
near('total what-if archive excludes skipped', $est['totals']['what_if']['ARCHIVE']['monthly'], 818 * 0.0012);

$est = UcbEstimate::estimate($scan, ['photos' => ['plan' => 'gone']], $plans, $pricing);
$byName = array_column($est['rows'], null, 'name');
check('a deleted plan means not backed up, with a warning',
    $byName['photos']['plan'] === '' && str_contains(implode(' ', $byName['photos']['warnings']), 'no longer exists'));

$copy = UcbEstimate::versionCopyCosts(10 * $G, $pricing['ARCHIVE']);
near('copying a stored version pays retrieval and one write', $copy['fee'],
    10 * $pricing['ARCHIVE']['retrieval_gib'] + $pricing['ARCHIVE']['class_a_per_1k'] / 1000);
near('the copy adds its storage to the monthly bill', $copy['monthly'], 10 * 0.0012);
check('the copy starts its own minimum storage period', $copy['min_days'] === 365);

$empty = UcbEstimate::estimate(['shares' => []], [], $plans, $pricing);
near('empty scan totals zero', $empty['totals']['monthly'], 0.0);

finish();
