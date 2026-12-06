<?php
/**
 * Measure how much each plan's remote holds. Command line only; started in the
 * background by the History tab. Writes footprint.json in the plugin's RAM folder.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/../include/Footprint.php';

$tmp = UcbConfig::tmpDir();
if (!is_dir($tmp)) {
    mkdir($tmp, 0777, true);
}
$pidFile = "$tmp/footprint.pid";
file_put_contents($pidFile, (string)getmypid());
try {
    UcbFootprint::measure(UcbConfig::plans(UcbConfig::pricing()), UcbConfig::settings());
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    file_put_contents($pidFile, '0');
    exit(1);
}
file_put_contents($pidFile, '0');
