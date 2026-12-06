<?php
/**
 * The two things the plugin asks Google Cloud Storage directly, because rclone
 * cannot: list the stored versions of one object, and copy one version to a new
 * name. The copy is refused by Google if the new name already exists, so this
 * never replaces or removes anything.
 *
 * The service account key passes through here in memory only. It is never
 * logged, cached, or returned.
 */
final class UcbGcs
{
    public const API = 'https://storage.googleapis.com/storage/v1';
    private const SCOPE = 'https://www.googleapis.com/auth/devstorage.read_write';

    /**
     * Test hook. When set, it replaces the network:
     * fn(string $method, string $url, array $headers, ?string $body): array{0:int, 1:string}
     *
     * @var callable|null
     */
    public static $http = null;

    /** @return array{0:int, 1:string} HTTP status and body */
    private static function send(string $method, string $url, array $headers, ?string $body): array
    {
        if (self::$http !== null) {
            return (self::$http)($method, $url, $headers, $body);
        }
        if (!function_exists('curl_init')) {
            throw new InvalidArgumentException('PHP on this server has no curl extension, which version history needs.');
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 120,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $reply = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($reply === false) {
            throw new InvalidArgumentException('Google Cloud Storage could not be reached: ' . $error);
        }
        return [$status, (string)$reply];
    }

    private static function b64(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /** The signed request a service account exchanges for an access token. */
    public static function assertion(array $key, int $now): string
    {
        if (!function_exists('openssl_sign')) {
            throw new InvalidArgumentException('PHP on this server has no openssl extension, which version history needs.');
        }
        $head = self::b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = self::b64(json_encode([
            'iss' => $key['client_email'],
            'scope' => self::SCOPE,
            'aud' => $key['token_uri'],
            'iat' => $now,
            'exp' => $now + 600,
        ], JSON_UNESCAPED_SLASHES));
        $signature = '';
        if (!@openssl_sign("$head.$claims", $signature, $key['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new InvalidArgumentException('The service account key could not be used to sign a request.');
        }
        return "$head.$claims." . self::b64($signature);
    }

    /** @param array{client_email:string, private_key:string, token_uri:string} $key */
    public static function token(array $key): string
    {
        [$status, $body] = self::send('POST', $key['token_uri'], ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => self::assertion($key, time())]));
        $json = json_decode($body, true);
        if ($status !== 200 || !is_array($json) || !is_string($json['access_token'] ?? null)) {
            $why = is_array($json) ? (string)($json['error_description'] ?? $json['error'] ?? '') : '';
            throw new InvalidArgumentException('Google did not accept the service account key' . ($why !== '' ? ": $why" : " (HTTP $status)."));
        }
        return $json['access_token'];
    }

    /** A request to the storage API; returns the decoded reply or throws a readable error. */
    private static function call(string $token, string $method, string $url, ?string $body = null): array
    {
        $headers = ['Authorization: Bearer ' . $token];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        [$status, $reply] = self::send($method, $url, $headers, $body);
        $json = json_decode($reply, true);
        if ($status >= 200 && $status < 300 && is_array($json)) {
            return $json;
        }
        $why = is_array($json) ? (string)($json['error']['message'] ?? '') : '';
        throw new InvalidArgumentException(match ($status) {
            401, 403 => 'The service account is not allowed to do this on the bucket' . ($why !== '' ? ": $why" : '.'),
            404 => 'The file was not found in the bucket.',
            412 => 'A file with that name is already in the cloud.',
            default => "Google Cloud Storage answered with an error (HTTP $status)" . ($why !== '' ? ": $why" : '.'),
        });
    }

    /**
     * Every stored version of one object, newest first.
     *
     * @return array<int, array{generation:string, size:float, uploaded:string, current:bool}>
     */
    public static function versions(array $key, string $bucket, string $name): array
    {
        $token = self::token($key);
        $out = [];
        $page = '';
        for ($i = 0; $i < 20; $i++) {
            $url = self::API . '/b/' . rawurlencode($bucket) . '/o?versions=true&maxResults=1000&prefix=' . rawurlencode($name)
                . '&fields=' . rawurlencode('items(name,generation,size,timeCreated,timeDeleted),nextPageToken')
                . ($page !== '' ? '&pageToken=' . rawurlencode($page) : '');
            $json = self::call($token, 'GET', $url);
            foreach ((array)($json['items'] ?? []) as $item) {
                // The prefix also matches longer names; keep exact matches only.
                if (($item['name'] ?? '') !== $name) {
                    continue;
                }
                $out[] = [
                    'generation' => (string)$item['generation'],
                    'size' => (float)($item['size'] ?? 0),
                    'uploaded' => (string)($item['timeCreated'] ?? ''),
                    'current' => !isset($item['timeDeleted']),
                ];
            }
            $page = (string)($json['nextPageToken'] ?? '');
            if ($page === '') {
                break;
            }
        }
        usort($out, fn(array $a, array $b): int => strcmp($b['uploaded'], $a['uploaded']));
        return $out;
    }

    /**
     * Copy one version of an object to a new name in the same bucket. Google
     * refuses the copy if the new name exists (ifGenerationMatch=0).
     */
    public static function copyVersion(array $key, string $bucket, string $from, string $generation, string $to): void
    {
        if (!preg_match('/^\d{1,20}$/', $generation)) {
            throw new InvalidArgumentException('That is not a version number.');
        }
        $token = self::token($key);
        $base = self::API . '/b/' . rawurlencode($bucket) . '/o/' . rawurlencode($from)
            . '/rewriteTo/b/' . rawurlencode($bucket) . '/o/' . rawurlencode($to)
            . '?sourceGeneration=' . $generation . '&ifGenerationMatch=0';
        $resume = '';
        for ($i = 0; $i < 500; $i++) {
            $json = self::call($token, 'POST', $base . ($resume !== '' ? '&rewriteToken=' . rawurlencode($resume) : ''), '{}');
            if (!empty($json['done'])) {
                return;
            }
            $resume = (string)($json['rewriteToken'] ?? '');
            if ($resume === '') {
                break;
            }
        }
        throw new InvalidArgumentException('The copy did not finish. Try again.');
    }

    /**
     * Size of a file once decrypted, from its size in the bucket. rclone's
     * crypt adds a 32-byte header and 16 bytes per 64 KiB block.
     */
    public static function plainSize(int|float $stored): float
    {
        $data = (float)$stored - 32;
        if ($data <= 0) {
            return 0.0;
        }
        return max(0.0, $data - 16 * ceil($data / (65536 + 16)));
    }

    /** "notes.txt" restored from a version uploaded at $iso becomes "notes (version 2026-12-04 1839).txt". */
    public static function restoredName(string $path, string $iso): string
    {
        $time = strtotime($iso);
        $stamp = gmdate('Y-m-d Hi', $time === false ? time() : $time);
        $slash = strrpos($path, '/');
        $dir = $slash === false ? '' : substr($path, 0, $slash + 1);
        $name = $slash === false ? $path : substr($path, $slash + 1);
        $dot = strrpos($name, '.');
        if ($dot === false || $dot === 0) {
            return "$dir$name (version $stamp)";
        }
        return $dir . substr($name, 0, $dot) . " (version $stamp)" . substr($name, $dot);
    }
}
