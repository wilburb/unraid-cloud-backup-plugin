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
