<?php
// Plain-assert tests for the cost math. Run: php tests/EstimateTest.php
// The data set is the worked example in SPEC.md Appendix A.

$plugin = __DIR__ . '/../src/usr/local/emhttp/plugins/unraid-cloud-backup-plugin';
require_once "$plugin/include/Config.php";
require_once "$plugin/include/Estimate.php";

$failures = 0;
$checks = 0;

function check(string $what, bool $ok): void
{
    global $failures, $checks;
    $checks++;
    if (!$ok) {
        $failures++;
        fwrite(STDERR, "FAIL: $what\n");
    }
}

function near(string $what, float $actual, float $expected, float $tol = 1e-6): void
{
    check(sprintf('%s: expected %.6f, got %.6f', $what, $expected, $actual), abs($actual - $expected) <= $tol);
}

function share(string $name, float $gib, int $files, float $churn, int $small = 0, ?float $rollGib = null, ?int $rollFiles = null): array
{
    $bytes = $gib * UcbEstimate::GIB;
    $s = [
        'name' => $name,
        'bytes' => $bytes,
        'files' => $files,
        'small_files' => $small,
        'changed_30d_bytes' => $bytes * $churn,
        'changed_30d_files' => 0,
    ];
    if ($rollGib !== null) {
        $s['rolling_window_bytes'] = $rollGib * UcbEstimate::GIB;
        $s['rolling_window_files'] = $rollFiles ?? 0;
    }
    return $s;
}

// --- pricing table -------------------------------------------------------
$pricing = UcbConfig::pricing("$plugin/default-pricing.cfg", '/nonexistent/pricing.cfg');
near('archive storage rate', $pricing['ARCHIVE']['storage_gib_month'], 0.0012);
near('archive class A rate', $pricing['ARCHIVE']['class_a_per_1k'], 0.05);
near('nearline storage rate', $pricing['NEARLINE']['storage_gib_month'], 0.01);
near('egress rate', $pricing['COLDLINE']['egress_gib'], 0.12);
check('labels are read', $pricing['ARCHIVE']['label'] === 'GCS Archive');
check('all classes present', array_keys($pricing) === ['ARCHIVE', 'COLDLINE', 'NEARLINE', 'STANDARD', 'B2']);

// user override replaces only the keys it names
$override = tempnam(sys_get_temp_dir(), 'ucb');
file_put_contents($override, "[ARCHIVE]\nstorage_gib_month=\"0.002\"\n");
$custom = UcbConfig::pricing("$plugin/default-pricing.cfg", $override);
near('override applies', $custom['ARCHIVE']['storage_gib_month'], 0.002);
near('override keeps other keys', $custom['ARCHIVE']['retrieval_gib'], 0.05);
near('override leaves other classes', $custom['NEARLINE']['storage_gib_month'], 0.01);

file_put_contents($override, "[ARCHIVE]\nstorage_gib_month=\"cheap\"\n");
$threw = false;
try {
    UcbConfig::pricing("$plugin/default-pricing.cfg", $override);
} catch (RuntimeException $e) {
    $threw = true;
}
check('non-numeric price is rejected', $threw);
unlink($override);

// --- tier suggestions ----------------------------------------------------
$videos = share('videos-home', 600, 300, 0.0);
$photos = share('photos', 100, 15000, 0.001, 4000);
$docs = share('documents', 8, 120, 0.01);
$ha = share('ha-backups', 110, 780, 0.30, 0, 40, 280);
$media = share('media', 2000, 900, 0.02);
$downloads = share('downloads', 50, 4000, 0.60);
$projects = share('projects', 10, 500, 0.10, 0, 2, 100);

check('stable share -> archive', UcbEstimate::suggestTier($videos)['tier'] === 'archive');
check('low churn -> archive', UcbEstimate::suggestTier($media)['tier'] === 'archive');
check('backup name -> rolling', UcbEstimate::suggestTier($ha)['tier'] === 'rolling');
check('transient name -> skip', UcbEstimate::suggestTier($downloads)['tier'] === 'skip');
check('wildcard transient name -> skip', UcbEstimate::suggestTier(share('Frigate-Media', 1, 5, 0))['tier'] === 'skip');
check('name match ignores case', UcbEstimate::suggestTier(share('AppBackups', 1, 5, 0))['tier'] === 'rolling');
check('empty share -> skip', UcbEstimate::suggestTier(share('empty', 0, 0, 0))['tier'] === 'skip');
$s = UcbEstimate::suggestTier($projects);
check('high churn -> rolling', $s['tier'] === 'rolling');
check('high churn carries a warning', count($s['warnings']) === 1 && str_contains($s['warnings'][0], '10%'));
check('exactly 5% churn stays archive', UcbEstimate::suggestTier(share('x', 100, 10, 0.05))['tier'] === 'archive');
$s = UcbEstimate::suggestTier(share('scans', 50, 250000, 0.0, 200000));
check('many small files -> archive with hint', $s['tier'] === 'archive' && count($s['warnings']) === 1);
near('churn of empty share', UcbEstimate::churn(share('empty', 0, 0, 0)), 0.0);

// --- per-share costs -----------------------------------------------------
$c = UcbEstimate::shareCosts($videos, 'archive', $pricing);
near('videos monthly', $c['monthly'], 0.72);
near('videos upload ops', $c['upload_ops'], 0.015);
near('videos restore', $c['restore'], 102.0);

$c = UcbEstimate::shareCosts($photos, 'archive', $pricing);
near('photos monthly', $c['monthly'], 0.12);
near('photos upload ops', $c['upload_ops'], 0.75);
near('photos restore', $c['restore'], 17.0);

$c = UcbEstimate::shareCosts($ha, 'rolling', $pricing);
near('rolling uses the window footprint', $c['monthly'], 0.40);
near('rolling upload ops', $c['upload_ops'], 0.0028);
near('rolling restore', $c['restore'], 40 * 0.13);
near('rolling cloud bytes', $c['bytes'], 40 * UcbEstimate::GIB, 1.0);

$noWindow = $ha;
unset($noWindow['rolling_window_bytes'], $noWindow['rolling_window_files']);
near('rolling falls back to full size', UcbEstimate::shareCosts($noWindow, 'rolling', $pricing)['monthly'], 1.10);

$c = UcbEstimate::shareCosts($media, 'skip', $pricing);
near('skip costs nothing', $c['monthly'] + $c['upload_ops'] + $c['restore'] + $c['bytes'], 0.0);

$threw = false;
try {
    UcbEstimate::shareCosts($media, 'glacier', $pricing);
} catch (InvalidArgumentException $e) {
    $threw = true;
}
check('unknown tier is rejected', $threw);

near('B2 what-if for 1000 GiB', UcbEstimate::classCosts(1000 * UcbEstimate::GIB, 0, $pricing['B2'])['monthly'], 7.4625);

// --- full table ----------------------------------------------------------
$scan = ['shares' => [$videos, $photos, $docs, $ha, $media, $downloads]];
$est = UcbEstimate::estimate($scan, ['media' => 'skip'], $pricing);
$byName = array_column($est['rows'], null, 'name');

check('six rows', count($est['rows']) === 6);
check('override wins over suggestion', $byName['media']['tier'] === 'skip' && $byName['media']['suggested'] === 'archive');
check('suggestion used when not overridden', $byName['ha-backups']['tier'] === 'rolling');
near('what-if is shown even for skipped shares', $byName['media']['what_if']['ARCHIVE']['monthly'], 2.40);
near('what-if coldline', $byName['photos']['what_if']['COLDLINE']['monthly'], 0.40);

// archive: videos 0.72 + photos 0.12 + documents 0.0096; rolling: ha 0.40
near('total monthly', $est['totals']['monthly'], 0.72 + 0.12 + 0.0096 + 0.40);
near('total upload ops', $est['totals']['upload_ops'], 0.015 + 0.75 + 0.006 + 0.0028);
near('total source size excludes skipped', $est['totals']['bytes'], (600 + 100 + 8 + 110) * UcbEstimate::GIB, 1.0);
near('total cloud size uses rolling window', $est['totals']['cloud_bytes'], (600 + 100 + 8 + 40) * UcbEstimate::GIB, 1.0);
near('total what-if archive excludes skipped', $est['totals']['what_if']['ARCHIVE']['monthly'], 818 * 0.0012);

$threw = false;
try {
    UcbEstimate::estimate($scan, ['photos' => 'bogus'], $pricing);
} catch (InvalidArgumentException $e) {
    $threw = true;
}
check('bad tier in the map is rejected', $threw);

$empty = UcbEstimate::estimate(['shares' => []], [], $pricing);
near('empty scan totals zero', $empty['totals']['monthly'], 0.0);

echo "$checks checks, $failures failures\n";
exit($failures ? 1 : 0);
