<?php
// Tiny assertion helpers shared by the *Test.php files.

$GLOBALS['ucb_failures'] = 0;
$GLOBALS['ucb_checks'] = 0;

function check(string $what, bool $ok): void
{
    $GLOBALS['ucb_checks']++;
    if (!$ok) {
        $GLOBALS['ucb_failures']++;
        fwrite(STDERR, "FAIL: $what\n");
    }
}

function near(string $what, float $actual, float $expected, float $tol = 1e-6): void
{
    check(sprintf('%s: expected %.6f, got %.6f', $what, $expected, $actual), abs($actual - $expected) <= $tol);
}

/** True when $fn throws an InvalidArgumentException whose message contains $needle. */
function rejects(callable $fn, string $needle = ''): bool
{
    try {
        $fn();
    } catch (InvalidArgumentException $e) {
        return $needle === '' || str_contains($e->getMessage(), $needle);
    }
    return false;
}

function finish(): never
{
    printf("%d checks, %d failures\n", $GLOBALS['ucb_checks'], $GLOBALS['ucb_failures']);
    exit($GLOBALS['ucb_failures'] ? 1 : 0);
}

function plugin_dir(): string
{
    return __DIR__ . '/../src/usr/local/emhttp/plugins/unraid-cloud-backup-plugin';
}

/** Fresh temp dirs for config and tmp, exported the way the plugin reads them. */
function isolate(): array
{
    $base = sys_get_temp_dir() . '/ucb-test-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir("$base/config", 0777, true);
    mkdir("$base/tmp", 0777, true);
    putenv("CB_CONFIG_DIR=$base/config");
    putenv("CB_TMP_DIR=$base/tmp");
    putenv("CB_VAR_INI=$base/var.ini");
    return ['config' => "$base/config", 'tmp' => "$base/tmp", 'var' => "$base/var.ini"];
}

function share(string $name, float $gib, int $files, float $churn, int $small = 0, ?float $rollGib = null, ?int $rollFiles = null): array
{
    $bytes = $gib * 1073741824;
    $s = [
        'name' => $name,
        'bytes' => $bytes,
        'files' => $files,
        'small_files' => $small,
        'changed_30d_bytes' => $bytes * $churn,
        'changed_30d_files' => 0,
    ];
    if ($rollGib !== null) {
        $s['rolling_window_bytes'] = $rollGib * 1073741824;
        $s['rolling_window_files'] = $rollFiles ?? 0;
    }
    return $s;
}
