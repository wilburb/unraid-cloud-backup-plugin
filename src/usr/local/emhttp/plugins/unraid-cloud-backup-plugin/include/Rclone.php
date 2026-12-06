<?php
/**
 * What the plugin needs to know about rclone: whether it is installed, which
 * config file to use, and which remotes exist. It never returns or stores
 * anything secret from the rclone config.
 */
require_once __DIR__ . '/Config.php';

final class UcbRclone
{
    /** Full path of the rclone program, or '' when it is not installed. */
    public static function bin(): string
    {
        $override = getenv('CB_RCLONE');
        if ($override) {
            return is_executable($override) ? $override : '';
        }
        $dirs = array_merge(explode(':', (string)getenv('PATH')), ['/usr/sbin', '/usr/bin', '/usr/local/sbin', '/usr/local/bin']);
        foreach ($dirs as $dir) {
            if ($dir !== '' && is_executable("$dir/rclone") && !is_dir("$dir/rclone")) {
                return "$dir/rclone";
            }
        }
        return '';
    }

    /**
     * The config file to pass to every rclone call: the saved setting, or the
     * one rclone itself reports. '' when it cannot be worked out.
     */
    public static function configPath(array $settings): string
    {
        if (($settings['rclone_config'] ?? '') !== '') {
            return $settings['rclone_config'];
        }
        $bin = self::bin();
        if ($bin === '') {
            return '';
        }
        $out = [];
        exec(escapeshellarg($bin) . ' config file 2>/dev/null', $out);
        foreach ($out as $line) {
            $line = trim($line);
            if (str_starts_with($line, '/')) {
                return $line;
            }
        }
        return '';
    }

    /**
     * Reduce `rclone config dump` output to what the interface may show.
     * Passwords, tokens, and keys never leave this function.
     *
     * @return array<string, array{type:string, encrypted:bool, base:string, base_type:string}>
     */
    public static function reduceDump(array $dump): array
    {
        $out = [];
        foreach ($dump as $name => $remote) {
            if (!is_array($remote)) {
                continue;
            }
            $type = (string)($remote['type'] ?? '');
            $base = '';
            $baseType = $type;
            if ($type === 'crypt') {
                // "gcs-archive:bucket/path" wraps the remote named before the colon.
                $target = (string)($remote['remote'] ?? '');
                $pos = strpos($target, ':');
                $base = $pos === false ? '' : substr($target, 0, $pos);
                $baseType = is_array($dump[$base] ?? null) ? (string)($dump[$base]['type'] ?? '') : '';
            }
            $out[(string)$name] = ['type' => $type, 'encrypted' => $type === 'crypt', 'base' => $base, 'base_type' => $baseType];
        }
        ksort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    /**
     * Remotes in the rclone config. The reduced list is cached in RAM and
     * refreshed when the config file changes.
     *
     * @return array{installed:bool, config:string, remotes:array}
     */
    public static function info(array $settings): array
    {
        $bin = self::bin();
        if ($bin === '') {
            return ['installed' => false, 'config' => '', 'remotes' => []];
        }
        $config = self::configPath($settings);
        if ($config === '' || !is_readable($config)) {
            return ['installed' => true, 'config' => $config, 'remotes' => []];
        }
        $stamp = $config . '|' . filemtime($config) . '|' . filesize($config);
        $cacheFile = UcbConfig::tmpDir() . '/remotes.json';
        $cache = UcbConfig::readJson($cacheFile);
        if (is_array($cache) && ($cache['stamp'] ?? '') === $stamp && is_array($cache['remotes'] ?? null)) {
            return ['installed' => true, 'config' => $config, 'remotes' => $cache['remotes']];
        }
        $out = [];
        exec(escapeshellarg($bin) . ' --config ' . escapeshellarg($config) . ' config dump 2>/dev/null', $out);
        $dump = json_decode(implode("\n", $out), true);
        $remotes = self::reduceDump(is_array($dump) ? $dump : []);
        unset($dump, $out);
        if (is_dir(UcbConfig::tmpDir()) || @mkdir(UcbConfig::tmpDir(), 0777, true)) {
            @file_put_contents($cacheFile, json_encode(['stamp' => $stamp, 'remotes' => $remotes]));
        }
        return ['installed' => true, 'config' => $config, 'remotes' => $remotes];
    }

    // ---- browsing and old versions --------------------------------------------

    /**
     * A path inside a remote, as typed or clicked: no leading or trailing
     * slash, and no "." or ".." parts.
     *
     * @throws InvalidArgumentException
     */
    public static function cleanPath(mixed $path): string
    {
        $path = trim((string)$path, '/');
        if ($path === '') {
            return '';
        }
        if (strlen($path) > 4000 || preg_match('/[\x00-\x1f]/', $path) || preg_match('#(^|/)\.\.?(/|$)#', $path) || str_contains($path, '//')) {
            throw new InvalidArgumentException('That is not a usable path.');
        }
        return $path;
    }

    /**
     * Run rclone with the plugin's config; returns [exit code, stdout lines, last stderr line].
     *
     * @param string|null $stdin text to feed the command, so a secret need not be an argument
     * @param bool $mustExist false when the command may create the config file
     */
    private static function run(array $settings, string $args, ?string $stdin = null, bool $mustExist = true): array
    {
        $bin = self::bin();
        $config = self::configPath($settings);
        if ($bin === '' || $config === '' || ($mustExist && !is_readable($config))) {
            throw new InvalidArgumentException('rclone or its config file was not found.');
        }
        $pipes = [];
        $proc = proc_open(escapeshellarg($bin) . ' --config ' . escapeshellarg($config) . ' ' . $args,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw new InvalidArgumentException('rclone could not be started.');
        }
        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
        }
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        $err = trim((string)stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $rc = proc_close($proc);
        $errLines = $err === '' ? [] : explode("\n", $err);
        return [$rc, $out === '' ? [] : explode("\n", rtrim($out, "\n")), $errLines ? (string)end($errLines) : ''];
    }

    /**
     * One folder of a remote, folders first.
     *
     * @return array{entries: array<int, array{name:string, dir:bool, size:float, modified:string}>, truncated:bool}
     * @throws InvalidArgumentException
     */
    public static function listFolder(array $settings, string $remote, string $path, int $max = 2000): array
    {
        [$rc, $out, $err] = self::run($settings, 'lsjson --no-mimetype ' . escapeshellarg($remote . ':' . $path));
        if ($rc === 3) {
            // rclone's "directory not found": nothing has been uploaded here.
            return ['entries' => [], 'truncated' => false];
        }
        $json = json_decode(implode("\n", $out), true);
        if ($rc !== 0 || !is_array($json)) {
            throw new InvalidArgumentException('The folder could not be listed' . ($err !== '' ? ': ' . substr($err, 0, 300) : '.'));
        }
        $entries = [];
        foreach ($json as $item) {
            if (!is_array($item) || !isset($item['Name'])) {
                continue;
            }
            $entries[] = [
                'name' => (string)$item['Name'],
                'dir' => !empty($item['IsDir']),
                'size' => max(0.0, (float)($item['Size'] ?? 0)),
                'modified' => (string)($item['ModTime'] ?? ''),
            ];
        }
        usort($entries, fn(array $a, array $b): int => [$b['dir'], strtolower($a['name'])] <=> [$a['dir'], strtolower($b['name'])]);
        return ['entries' => array_slice($entries, 0, $max), 'truncated' => count($entries) > $max];
    }

    /**
     * The name a file has in the bucket behind an encrypted remote.
     *
     * @throws InvalidArgumentException
     */
    public static function encryptedPath(array $settings, string $remote, string $path): string
    {
        [$rc, $out, $err] = self::run($settings, 'cryptdecode --reverse ' . escapeshellarg($remote . ':') . ' ' . escapeshellarg($path));
        $line = $out ? (string)end($out) : '';
        // Printed as: plain name, " \t ", encrypted name. An encrypted name has no spaces.
        $pos = strrpos($line, "\t");
        $encrypted = $pos === false ? '' : trim(substr($line, $pos + 1));
        if ($rc !== 0 || $encrypted === '' || preg_match('/\s/', $encrypted)) {
            throw new InvalidArgumentException('The encrypted name of the file could not be worked out' . ($err !== '' ? ': ' . substr($err, 0, 300) : '.'));
        }
        return $encrypted;
    }

    /**
     * Where an encrypted remote keeps its files in Google Cloud Storage, and the
     * service account key to reach it. The key is a secret: callers pass it to
     * UcbGcs and nowhere else.
     *
     * @return array{bucket:string, prefix:string, key:array{client_email:string, private_key:string, token_uri:string}}
     * @throws InvalidArgumentException when the remote is not a crypt remote over a bucket with a service account
     */
    public static function gcsTarget(array $settings, string $remote): array
    {
        [$rc, $out] = self::run($settings, 'config dump');
        $dump = json_decode(implode("\n", $out), true);
        unset($out);
        $crypt = is_array($dump) ? ($dump[$remote] ?? null) : null;
        if ($rc !== 0 || !is_array($crypt) || ($crypt['type'] ?? '') !== 'crypt') {
            throw new InvalidArgumentException('Old versions can only be listed for an encrypted (crypt) remote.');
        }
        $target = (string)($crypt['remote'] ?? '');
        $pos = strpos($target, ':');
        $base = $pos === false ? null : ($dump[substr($target, 0, $pos)] ?? null);
        if (!is_array($base) || ($base['type'] ?? '') !== 'google cloud storage') {
            throw new InvalidArgumentException('Old versions can only be listed for a remote on Google Cloud Storage.');
        }
        $inside = trim(substr($target, $pos + 1), '/');
        $slash = strpos($inside, '/');
        $bucket = $slash === false ? $inside : substr($inside, 0, $slash);
        $prefix = $slash === false ? '' : substr($inside, $slash + 1);
        if ($bucket === '') {
            throw new InvalidArgumentException('The encrypted remote does not name a bucket.');
        }

        $raw = (string)($base['service_account_credentials'] ?? '');
        if ($raw === '' && ($base['service_account_file'] ?? '') !== '') {
            $raw = (string)@file_get_contents((string)$base['service_account_file']);
        }
        $key = json_decode($raw, true);
        unset($raw, $dump, $base, $crypt);
        if (!is_array($key) || !is_string($key['client_email'] ?? null) || !is_string($key['private_key'] ?? null)) {
            throw new InvalidArgumentException('Old versions need a remote that signs in with a service account key file.');
        }
        return ['bucket' => $bucket, 'prefix' => $prefix, 'key' => [
            'client_email' => $key['client_email'],
            'private_key' => $key['private_key'],
            'token_uri' => is_string($key['token_uri'] ?? null) ? $key['token_uri'] : 'https://oauth2.googleapis.com/token',
        ]];
    }

    // ---- creating remotes -----------------------------------------------------

    public const GCS_TYPE = 'google cloud storage';

    /** Where service account keys saved through the interface are kept (flash drive). */
    public static function keyDir(): string
    {
        return UcbConfig::configDir() . '/keys';
    }

    /**
     * Check what the "set up a remote" form sends. Returns the cleaned values.
     *
     * @param array $in name, bucket, base (existing Google Cloud Storage remote, or '' to add one from a key), key, password, password2
     * @param array $remotes the reduced remote list from info()
     * @throws InvalidArgumentException with a message fit to show the user; it never contains a secret
     */
    public static function checkNewRemote(array $in, array $remotes): array
    {
        $name = trim((string)($in['name'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,31}$/', $name)) {
            throw new InvalidArgumentException('The remote name may use letters, digits, "-" and "_", and must start with a letter or digit (32 characters at most).');
        }
        if (isset($remotes[$name])) {
            throw new InvalidArgumentException("A remote named \"$name\" already exists. Existing remotes are never changed; choose another name.");
        }
        $bucket = trim((string)($in['bucket'] ?? ''));
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{1,220}[a-z0-9]$/', $bucket)) {
            throw new InvalidArgumentException('That is not a bucket name. Use the name alone, without "gs://".');
        }
        $p1 = (string)($in['password'] ?? '');
        $p2 = (string)($in['password2'] ?? '');
        foreach ([$p1, $p2] as $p) {
            if (strlen($p) < 12 || strlen($p) > 200 || preg_match('/[\x00-\x1f\x7f]/', $p)) {
                throw new InvalidArgumentException('Each password must be 12 to 200 characters, without line breaks.');
            }
        }
        if ($p1 === $p2) {
            throw new InvalidArgumentException('The two passwords must be different.');
        }

        $base = trim((string)($in['base'] ?? ''));
        $key = null;
        if ($base !== '') {
            if (!isset($remotes[$base]) || $remotes[$base]['type'] !== self::GCS_TYPE) {
                throw new InvalidArgumentException('Choose an existing Google Cloud Storage remote, or add a service account key.');
            }
        } else {
            $base = "$name-gcs";
            if (isset($remotes[$base])) {
                throw new InvalidArgumentException("A remote named \"$base\" already exists. Choose it under \"Sign in with\", or use another name.");
            }
            $key = json_decode((string)($in['key'] ?? ''), true);
            if (!is_array($key) || ($key['type'] ?? '') !== 'service_account' || !is_string($key['client_email'] ?? null)
                || !is_string($key['private_key'] ?? null) || !str_contains($key['private_key'], 'PRIVATE KEY')) {
                throw new InvalidArgumentException('That is not a service account key file. It is the JSON file downloaded when the key was created.');
            }
        }
        return ['name' => $name, 'bucket' => $bucket, 'base' => $base, 'key' => $key, 'password' => $p1, 'password2' => $p2];
    }

    /** rclone's reversible encoding of a password, as stored in its config. The password goes in on stdin. */
    private static function obscure(array $settings, string $plain): string
    {
        [$rc, $out] = self::run($settings, 'obscure -', $plain, false);
        $value = $out ? trim((string)end($out)) : '';
        if ($rc !== 0 || $value === '' || preg_match('/\s/', $value)) {
            throw new InvalidArgumentException('rclone could not encode the password.');
        }
        return $value;
    }

    /**
     * Add an encrypted remote over a bucket, and the Google Cloud Storage remote under it when a key
     * is given. Only ever adds: an existing remote or key file is never changed.
     *
     * @param array $new values from checkNewRemote()
     * @return array{name:string, base:string, test:string} test is '' when a listing worked, else why it failed
     * @throws InvalidArgumentException
     */
    public static function createRemote(array $settings, array $new): array
    {
        if ($new['key'] !== null) {
            $dir = self::keyDir();
            $file = "$dir/{$new['base']}.json";
            if (file_exists($file)) {
                throw new InvalidArgumentException("A key file for \"{$new['base']}\" is already on the flash drive. Use another name.");
            }
            if ((!is_dir($dir) && !mkdir($dir, 0700, true)) || file_put_contents($file, json_encode($new['key'], JSON_UNESCAPED_SLASHES) . "\n") === false) {
                throw new InvalidArgumentException('The key file could not be saved on the flash drive.');
            }
            @chmod($file, 0600);
            [$rc, , $err] = self::run($settings, 'config create ' . escapeshellarg($new['base']) . ' ' . escapeshellarg(self::GCS_TYPE)
                . ' ' . escapeshellarg("service_account_file=$file") . ' bucket_policy_only=true no_check_bucket=true --non-interactive', null, false);
            if ($rc !== 0) {
                throw new InvalidArgumentException('rclone could not add the Google Cloud Storage remote' . ($err !== '' ? ': ' . substr($err, 0, 300) : '.'));
            }
        }

        // Encoded first, so the passwords themselves are never command arguments.
        $p1 = self::obscure($settings, $new['password']);
        $p2 = self::obscure($settings, $new['password2']);
        [$rc, , $err] = self::run($settings, 'config create ' . escapeshellarg($new['name']) . ' crypt '
            . escapeshellarg("remote={$new['base']}:{$new['bucket']}") . ' filename_encryption=standard directory_name_encryption=true '
            . escapeshellarg("password=$p1") . ' ' . escapeshellarg("password2=$p2") . ' --no-obscure --non-interactive', null, false);
        unset($p1, $p2);
        if ($rc !== 0) {
            throw new InvalidArgumentException('rclone could not add the encrypted remote.');
        }

        [$rc, , $err] = self::run($settings, 'lsf --max-depth 1 ' . escapeshellarg($new['name'] . ':'));
        // An empty bucket lists as nothing (exit 0). Exit 3 is "directory not found": no such bucket.
        $test = match (true) {
            $rc === 0 => '',
            $rc === 3 => 'The bucket was not found. Check its name.',
            default => $err !== '' ? substr($err, 0, 300) : "rclone stopped with exit code $rc.",
        };
        return ['name' => $new['name'], 'base' => $new['base'], 'test' => $test];
    }

    /**
     * What stops each plan from running, in words for the user.
     *
     * @return array<string, string[]> plan id => problems (blocking) and cautions
     */
    public static function planProblems(array $plans, array $info): array
    {
        $out = [];
        foreach ($plans as $id => $plan) {
            $notes = [];
            if ($plan['remote'] === '') {
                $notes[] = 'No remote chosen, so this plan does not run.';
            } elseif ($info['installed'] && !isset($info['remotes'][$plan['remote']])) {
                $notes[] = "Remote \"{$plan['remote']}\" is not in the rclone config.";
            } elseif ($info['installed'] && !$info['remotes'][$plan['remote']]['encrypted']) {
                $notes[] = "Remote \"{$plan['remote']}\" is not a crypt remote: files would be stored unencrypted.";
            }
            $out[(string)$id] = $notes;
        }
        return $out;
    }
}
