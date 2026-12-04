<?php
/**
 * Command-line estimate table.
 * Usage: php estimate.php [--json] [--plan share=<plan id>|skip ...] [scan.json]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/../include/Config.php';
require_once __DIR__ . '/../include/Estimate.php';

$json = false;
$overrides = [];
$scanFile = (getenv('CB_TMP_DIR') ?: '/tmp/' . UcbConfig::PLUGIN) . '/scan-latest.json';

$args = array_slice($argv, 1);
for ($i = 0; $i < count($args); $i++) {
    $arg = $args[$i];
    if ($arg === '--json') {
        $json = true;
    } elseif ($arg === '--plan') {
        $pair = $args[++$i] ?? '';
        $pos = strrpos($pair, '=');
        if ($pos === false || $pos === 0) {
            fwrite(STDERR, "--tier needs share=tier\n");
            exit(2);
        }
        $plan = substr($pair, $pos + 1);
        $overrides[substr($pair, 0, $pos)] = ['plan' => $plan === 'skip' ? '' : $plan];
    } elseif ($arg === '-h' || $arg === '--help') {
        echo "Usage: php estimate.php [--json] [--plan share=<plan id>|skip ...] [scan.json]\n";
        exit(0);
    } else {
        $scanFile = $arg;
    }
}

$raw = @file_get_contents($scanFile);
$scan = $raw === false ? null : json_decode($raw, true);
if (!is_array($scan) || !isset($scan['shares'])) {
    fwrite(STDERR, "cannot read scan results from $scanFile\n");
    exit(1);
}

try {
    $pricing = UcbConfig::pricing();
    $plans = UcbConfig::plans($pricing);
    $assignments = UcbConfig::normalizeAssignments($overrides, $plans) + UcbConfig::assignments();
    $est = UcbEstimate::estimate($scan, $assignments, $plans, $pricing);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

if ($json) {
    echo json_encode($est, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

$money = static fn(float $v): string => '$' . number_format($v, 2);
$gib = static fn(float $bytes): string => number_format(UcbEstimate::gib($bytes), 1);

$nameWidth = 5;
foreach ($est['rows'] as $row) {
    $nameWidth = max($nameWidth, strlen($row['name']));
}
$whatIfClasses = array_values(array_filter($est['classes'], static fn($c) => $c !== 'STANDARD'));

$line = static function (array $cells) use ($nameWidth): string {
    $out = str_pad((string)array_shift($cells), $nameWidth);
    foreach ($cells as $cell) {
        $out .= '  ' . str_pad((string)$cell, 10, ' ', STR_PAD_LEFT);
    }
    return rtrim($out) . "\n";
};

printf("Scanned %s at %s\n\n", $scan['root'] ?? '?', $scan['scanned_at'] ?? '?');

$head = ['Share', 'GiB', 'Files', 'Small', 'Chg 30d', 'Plan', '$/month', 'Upload $', 'Restore $'];
foreach ($whatIfClasses as $class) {
    $head[] = 'if ' . ($class === 'B2' ? 'B2' : ucfirst(strtolower($class)));
}
echo $line($head);
echo str_repeat('-', $nameWidth + 12 * (count($head) - 1)), "\n";

foreach ($est['rows'] as $row) {
    $cells = [
        $row['name'],
        $gib($row['bytes']),
        number_format($row['files']),
        number_format($row['small_files']),
        sprintf('%.1f%%', $row['churn'] * 100),
        $row['plan'] === '' ? 'skip' : $row['plan'],
        $row['plan'] === '' ? '-' : $money($row['costs']['monthly']),
        $row['plan'] === '' ? '-' : $money($row['costs']['upload_ops']),
        $row['plan'] === '' ? '-' : $money($row['costs']['restore']),
    ];
    foreach ($whatIfClasses as $class) {
        $cells[] = $money($row['what_if'][$class]['monthly']);
    }
    echo $line($cells);
}

$t = $est['totals'];
echo str_repeat('-', $nameWidth + 12 * (count($head) - 1)), "\n";
$cells = ['TOTAL', $gib($t['bytes']), number_format($t['files']), '', '', '', $money($t['monthly']), $money($t['upload_ops']), $money($t['restore'])];
foreach ($whatIfClasses as $class) {
    $cells[] = $money($t['what_if'][$class]['monthly']);
}
echo $line($cells);

echo "\n\$/month is the cost under the plan shown in the Plan column. The \"if ...\" columns are for\n";
echo "comparison only: the monthly cost if the whole share were stored in that class instead.\n";
echo "Totals cover shares that are not skipped. A rolling plan is costed on the files\n";
printf("changed in the last %d days (what the bucket keeps).\n", $scan['rolling_days'] ?? 35);
echo "Hardlinked files are counted once per link, which is how rclone uploads them.\n";

$notes = [];
foreach ($est['rows'] as $row) {
    foreach ($row['warnings'] as $warning) {
        $notes[] = $row['name'] . ': ' . $warning;
    }
}
if ($notes) {
    echo "\nNotes:\n";
    foreach ($notes as $note) {
        echo '  - ', $note, "\n";
    }
}
