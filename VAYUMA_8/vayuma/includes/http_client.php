<?php
/**
 * VAYUMA — Shared outbound HTTP GET for weather providers.
 *
 * One transport for every Open-Meteo call (dashboard live card, geocoding,
 * weather intelligence APIs, climate guidance) so a single fix applies
 * everywhere:
 *   • curl when the extension is present, with an explicit CA bundle when
 *     PHP's defaults cannot be found (the classic XAMPP/Windows failure:
 *     "unable to get local issuer certificate", errno 60). Certificate
 *     verification stays ON — a located bundle is always preferred.
 *   • PHP streams fallback when curl is missing entirely (shared hosting
 *     builds without the extension previously returned a silent null).
 *   • Structured failures: callers log errno/error instead of rendering a
 *     bare "unavailable" with no diagnosable trace.
 *
 * Returns ['status' => int, 'body' => string, 'errno' => int, 'error' => string].
 * Never throws; never follows redirects; body is capped at $maxBytes.
 */

if (!function_exists('vayuma_http_ca_file')) {
    /** First readable CA bundle from the environment / OpenSSL defaults / OS paths. */
    function vayuma_http_ca_file(): ?string
    {
        static $found = null;
        static $resolved = false;
        if ($resolved) return $found;
        $resolved = true;
        $candidates = [];
        $env = getenv('SSL_CERT_FILE');
        if (is_string($env) && trim($env) !== '') $candidates[] = trim($env);
        if (function_exists('openssl_get_cert_locations')) {
            $locs = openssl_get_cert_locations();
            if (is_array($locs)) {
                if (!empty($locs['default_cert_file'])) $candidates[] = (string)$locs['default_cert_file'];
                if (!empty($locs['default_cert_dir'])) $candidates[] = rtrim((string)$locs['default_cert_dir'], '/\\') . '/ca-certificates.crt';
            }
        }
        foreach ([
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/pki/tls/certs/ca-bundle.crt',
            '/etc/pki/tls/cert.pem',
            '/usr/local/etc/openssl/cert.pem',
            '/etc/ssl/cert.pem',
        ] as $path) {
            $candidates[] = $path;
        }
        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                $found = $candidate;
                return $found;
            }
        }
        return null;
    }
}

if (!function_exists('vayuma_http_get')) {
    function vayuma_http_get(
        string $url,
        int $connectTimeout = 3,
        int $timeout = 8,
        int $maxBytes = 500000,
        array $headers = [],
        string $userAgent = 'VAYUMA-TRIX/1.0 (+farm weather)'
    ): array {
        $fail = static fn(int $status, int $errno, string $error): array => [
            'status' => $status, 'body' => '', 'errno' => $errno, 'error' => $error,
        ];
        $connectTimeout = max(1, $connectTimeout);
        $timeout = max(1, $timeout);
        $maxBytes = max(1024, $maxBytes);

        if (function_exists('curl_init')) {
            $ch = @curl_init($url);
            if ($ch === false) return $fail(0, -1, 'curl_init failed');
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => $connectTimeout,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_HTTPHEADER => $headers !== [] ? $headers : ['Accept: application/json'],
                CURLOPT_USERAGENT => $userAgent,
            ];
            $ca = vayuma_http_ca_file();
            if ($ca !== null) {
                $opts[CURLOPT_CAINFO] = $ca;
                $opts[CURLOPT_SSL_VERIFYPEER] = true;
                $opts[CURLOPT_SSL_VERIFYHOST] = 2;
            }
            curl_setopt_array($ch, $opts);
            $body = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errno = (int)curl_errno($ch);
            $error = (string)curl_error($ch);
            curl_close($ch);
            // A located-but-unusable bundle (errno 77 bad CA file, or 60
            // unable to get issuer cert against it) must not break a host
            // whose built-in defaults work: retry once on PHP's defaults.
            // Verification stays on — this never disables peer checks.
            if ($ca !== null && ($errno === 77 || $errno === 60)) {
                unset($opts[CURLOPT_CAINFO], $opts[CURLOPT_SSL_VERIFYPEER], $opts[CURLOPT_SSL_VERIFYHOST]);
                $ch = @curl_init($url);
                if ($ch !== false) {
                    curl_setopt_array($ch, $opts);
                    $body = curl_exec($ch);
                    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $errno = (int)curl_errno($ch);
                    $error = (string)curl_error($ch);
                    curl_close($ch);
                }
            }
            if ($errno !== 0 || !is_string($body)) {
                return $fail($status, $errno, $error !== '' ? $error : 'curl transport failed');
            }
            if (strlen($body) > $maxBytes) {
                return $fail($status, -2, 'response exceeds size cap');
            }
            return ['status' => $status, 'body' => $body, 'errno' => 0, 'error' => ''];
        }

        // Streams fallback (no curl extension): HTTPS with the same CA rules.
        $ca = vayuma_http_ca_file();
        $ssl = ['verify_peer' => true, 'verify_peer_name' => true];
        if ($ca !== null) $ssl['cafile'] = $ca;
        $headerLines = ['Accept: application/json'];
        foreach ($headers as $header) $headerLines[] = (string)$header;
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => implode("\r\n", $headerLines),
                'timeout' => $timeout,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
            'ssl' => $ssl,
        ]);
        $body = @file_get_contents($url, false, $context);
        $status = 0;
        foreach (($http_response_header ?? []) as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$line, $m)) $status = (int)$m[1];
        }
        if (!is_string($body)) {
            $err = error_get_last();
            return $fail($status, -3, is_array($err) && isset($err['message']) ? (string)$err['message'] : 'stream transport failed');
        }
        if (strlen($body) > $maxBytes) {
            return $fail($status, -2, 'response exceeds size cap');
        }
        return ['status' => $status, 'body' => $body, 'errno' => 0, 'error' => ''];
    }
}
