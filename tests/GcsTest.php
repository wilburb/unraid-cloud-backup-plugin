<?php
// The Google Cloud Storage client, against a fake network. Run: php tests/GcsTest.php

require_once __DIR__ . '/harness.php';
require_once plugin_dir() . '/include/Gcs.php';
require_once plugin_dir() . '/include/Rclone.php';

$dirs = isolate();

// --- sizes and names ---------------------------------------------------------
near('an empty file is the header only', UcbGcs::plainSize(32), 0);
near('a short file loses the header and one block tag', UcbGcs::plainSize(63), 15);
near('exactly one full block', UcbGcs::plainSize(32 + 65536 + 16), 65536);
near('one byte into the second block', UcbGcs::plainSize(32 + 65536 + 16 + 1 + 16), 65537);
near('nonsense sizes read as empty', UcbGcs::plainSize(5), 0);

check('the restored name keeps the extension', UcbGcs::restoredName('docs/a/notes.txt', '2026-12-04T18:39:40.556Z') === 'docs/a/notes (version 2026-12-04 1839).txt');
check('a name without an extension', UcbGcs::restoredName('Makefile', '2026-01-02T03:04:05Z') === 'Makefile (version 2026-01-02 0304)');
check('a dot file is not split at its first dot', UcbGcs::restoredName('d/.env', '2026-01-02T03:04:05Z') === 'd/.env (version 2026-01-02 0304)');
check('only the last extension moves', UcbGcs::restoredName('a.tar.gz', '2026-01-02T03:04:05Z') === 'a.tar (version 2026-01-02 0304).gz');

// --- signing -----------------------------------------------------------------
$pair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($pair, $pem);
$public = openssl_pkey_get_details($pair)['key'];
$key = ['client_email' => 'uploader@example.iam.gserviceaccount.com', 'private_key' => $pem, 'token_uri' => 'https://token.example/token'];

$jwt = UcbGcs::assertion($key, 1000);
[$h, $c, $sig] = explode('.', $jwt);
$unb64 = fn(string $s) => base64_decode(strtr($s, '-_', '+/'));
$claims = json_decode($unb64($c), true);
check('the request is signed with the key', openssl_verify("$h.$c", $unb64($sig), $public, OPENSSL_ALGO_SHA256) === 1);
check('the claims name the account, the token address, and a short life',
    $claims['iss'] === $key['client_email'] && $claims['aud'] === $key['token_uri'] && $claims['iat'] === 1000 && $claims['exp'] === 1600
    && str_contains($claims['scope'], 'devstorage'));
check('a broken key gives a readable error', rejects(fn() => UcbGcs::assertion(['private_key' => 'nope'] + $key, 1), 'could not be used'));

// --- fake network ------------------------------------------------------------
$calls = [];
$replies = [];
UcbGcs::$http = function (string $method, string $url, array $headers, ?string $body) use (&$calls, &$replies): array {
    $calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
    return array_shift($replies) ?? [500, '{}'];
};
$ok = fn(array $json) => [200, json_encode($json)];
$tokenReply = $ok(['access_token' => 'TOKEN-1', 'expires_in' => 3600]);

$replies = [$tokenReply,
    $ok(['items' => [
        ['name' => 'p/abc', 'generation' => '100', 'size' => '32', 'timeCreated' => '2026-12-04T00:00:00Z', 'timeDeleted' => '2026-12-06T00:00:00Z'],
        ['name' => 'p/abcdef', 'generation' => '150', 'size' => '99', 'timeCreated' => '2026-12-05T00:00:00Z'],
    ], 'nextPageToken' => 'NEXT']),
    $ok(['items' => [['name' => 'p/abc', 'generation' => '200', 'size' => '63', 'timeCreated' => '2026-12-06T00:00:00Z']]]),
];
$v = UcbGcs::versions($key, 'my bucket', 'p/abc');
check('versions are newest first, exact name only', array_column($v, 'generation') === ['200', '100']);
check('the live version is marked current', $v[0]['current'] === true && $v[1]['current'] === false && $v[1]['size'] === 32.0);
check('the token is requested first, with a signed assertion', $calls[0]['method'] === 'POST' && $calls[0]['url'] === $key['token_uri']
    && str_contains((string)$calls[0]['body'], 'assertion='));
check('the listing asks for versions of the encoded name', str_contains($calls[1]['url'], '/b/my%20bucket/o?versions=true')
    && str_contains($calls[1]['url'], 'prefix=p%2Fabc') && in_array('Authorization: Bearer TOKEN-1', $calls[1]['headers'], true));
check('the next page is fetched', str_contains($calls[2]['url'], 'pageToken=NEXT'));

$calls = [];
$replies = [$tokenReply, $ok(['done' => false, 'rewriteToken' => 'R1']), $ok(['done' => true])];
UcbGcs::copyVersion($key, 'b', 'p/abc', '100', 'p/new name');
check('the copy names source, version, and destination', $calls[1]['method'] === 'POST'
    && str_contains($calls[1]['url'], '/b/b/o/p%2Fabc/rewriteTo/b/b/o/p%2Fnew%20name?sourceGeneration=100'));
check('every copy request refuses to replace an existing object',
    str_contains($calls[1]['url'], 'ifGenerationMatch=0') && str_contains($calls[2]['url'], 'ifGenerationMatch=0'));
check('a long copy is continued', str_contains($calls[2]['url'], 'rewriteToken=R1'));

$replies = [$tokenReply, [412, json_encode(['error' => ['message' => 'Precondition Failed']])]];
check('an existing destination is reported, not replaced', rejects(fn() => UcbGcs::copyVersion($key, 'b', 'a', '1', 'c'), 'already in the cloud'));
$replies = [$tokenReply, [403, json_encode(['error' => ['message' => 'no storage.objects.list access']])]];
check('a permission error is passed on', rejects(fn() => UcbGcs::versions($key, 'b', 'a'), 'not allowed'));
$replies = [[400, json_encode(['error' => 'invalid_grant', 'error_description' => 'Invalid JWT'])]];
check('a rejected key is reported', rejects(fn() => UcbGcs::versions($key, 'b', 'a'), 'Invalid JWT'));
$calls = [];
check('a version number must be digits', rejects(fn() => UcbGcs::copyVersion($key, 'b', 'a', '1&x=y', 'c'), 'version number') && $calls === []);

$all = json_encode($calls) . json_encode($v);
check('the private key never appears in a request', !str_contains($all, 'PRIVATE KEY'));

// --- paths ---------------------------------------------------------------------
check('paths lose their outer slashes', UcbRclone::cleanPath('/photos/2020/') === 'photos/2020' && UcbRclone::cleanPath('') === '');
$badPath = fn(string $p) => rejects(fn() => UcbRclone::cleanPath($p), 'usable path');
check('paths cannot climb or hide control characters', $badPath('a/../b') && $badPath('..') && $badPath('a/./b') && $badPath("a\nb") && $badPath('a//b'));
check('names with dots and spaces are fine', UcbRclone::cleanPath('a/.hidden/my file..txt') === 'a/.hidden/my file..txt');

// --- the "add a remote" form -----------------------------------------------------
$remotes = [
    'gcs' => ['type' => 'google cloud storage', 'encrypted' => false, 'base' => '', 'base_type' => 'google cloud storage'],
    'enc' => ['type' => 'crypt', 'encrypted' => true, 'base' => 'gcs', 'base_type' => 'google cloud storage'],
];
$keyJson = json_encode(['type' => 'service_account', 'client_email' => 'u@example.iam.gserviceaccount.com', 'private_key' => $pem]);
$form = ['name' => ' backup-archive ', 'bucket' => 'my-archive-bucket', 'base' => '', 'key' => $keyJson,
    'password' => 'correct horse battery', 'password2' => 'staple staple staple'];
$new = UcbRclone::checkNewRemote($form, $remotes);
check('a new key makes a base remote named after the remote', $new['name'] === 'backup-archive' && $new['base'] === 'backup-archive-gcs'
    && $new['key']['client_email'] === 'u@example.iam.gserviceaccount.com');
$new = UcbRclone::checkNewRemote(['base' => 'gcs', 'key' => ''] + $form, $remotes);
check('an existing Google Cloud Storage remote needs no key', $new['base'] === 'gcs' && $new['key'] === null);

$badForm = fn(array $over, string $needle) => rejects(fn() => UcbRclone::checkNewRemote($over + $form, $remotes), $needle);
check('an existing remote is never replaced', $badForm(['name' => 'enc'], 'already exists') && $badForm(['name' => 'gcs'], 'already exists'));
check('remote names cannot carry shell or config text', $badForm(['name' => 'a b'], 'remote name') && $badForm(['name' => '-x'], 'remote name')
    && $badForm(['name' => "a]\n[b"], 'remote name') && $badForm(['name' => ''], 'remote name'));
check('bucket names are checked', $badForm(['bucket' => 'gs://my-bucket'], 'bucket name') && $badForm(['bucket' => 'My Bucket'], 'bucket name')
    && $badForm(['bucket' => 'a/b'], 'bucket name'));
check('passwords must be long, single-line, and different', $badForm(['password' => 'short'], '12 to 200')
    && $badForm(['password2' => "line one\nline two!!"], '12 to 200') && $badForm(['password2' => $form['password']], 'different'));
check('the base must be a Google Cloud Storage remote', $badForm(['base' => 'enc'], 'existing Google Cloud Storage') && $badForm(['base' => 'nope'], 'existing Google Cloud Storage'));
check('the key must be a service account key', $badForm(['key' => '{"type":"authorized_user"}'], 'service account key')
    && $badForm(['key' => 'not json'], 'service account key') && $badForm(['key' => ''], 'service account key'));
$errors = '';
foreach ([['password' => 'short-secret'], ['key' => 'SECRET-KEY-TEXT'], ['password2' => "SECRET\nTWO-LINES"]] as $over) {
    try {
        UcbRclone::checkNewRemote($over + $form, $remotes);
    } catch (InvalidArgumentException $e) {
        $errors .= $e->getMessage();
    }
}
check('error messages never repeat a secret', $errors !== '' && !str_contains($errors, 'SECRET') && !str_contains($errors, 'short-secret'));

finish();
