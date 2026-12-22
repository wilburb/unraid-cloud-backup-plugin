<?php
/**
 * Compare the held file list of one remote with the shares, for the Cloud Only
 * tab. Command line only; started in the background. Reads the shares, asks
 * nothing of the cloud, and writes its result in the plugin's RAM folder.
 *
 * Usage: orphans.php REMOTE
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/../include/Api.php';

$remote = (string)($argv[1] ?? '');
if (!isset(UcbFootprint::targets(UcbConfig::plans(UcbConfig::pricing()))[$remote])) {
    fwrite(STDERR, "Not a remote that a plan uploads to.\n");
    exit(2);
}

$tmp = UcbConfig::tmpDir();
if (!is_dir($tmp)) {
    mkdir($tmp, 0777, true);
}
$pidFile = "$tmp/orphans.pid";
file_put_contents("$tmp/orphans.job", $remote);
file_put_contents($pidFile, (string)getmypid());
$failed = false;
try {
    $failed = UcbOrphans::build($remote, [UcbApi::class, 'arrayStarted'])['error'] !== '';
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    $failed = true;
}
file_put_contents($pidFile, '0');
exit($failed ? 1 : 0);
