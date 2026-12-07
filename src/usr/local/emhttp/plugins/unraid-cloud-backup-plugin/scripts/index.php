<?php
/**
 * List every file name on one remote, for search on the Restore tab. Command
 * line only; started in the background once the cost has been confirmed.
 * Writes the list and index.json in the plugin's RAM folder.
 *
 * Usage: index.php REMOTE
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/../include/Index.php';

$remote = (string)($argv[1] ?? '');
if (!isset(UcbFootprint::targets(UcbConfig::plans(UcbConfig::pricing()))[$remote])) {
    fwrite(STDERR, "Not a remote that a plan uploads to.\n");
    exit(2);
}

$tmp = UcbConfig::tmpDir();
if (!is_dir($tmp)) {
    mkdir($tmp, 0777, true);
}
$pidFile = "$tmp/index.pid";
file_put_contents("$tmp/index.job", $remote);
file_put_contents($pidFile, (string)getmypid());
$failed = false;
try {
    $failed = UcbIndex::build($remote, UcbConfig::settings())['error'] !== '';
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    $failed = true;
}
file_put_contents($pidFile, '0');
exit($failed ? 1 : 0);
