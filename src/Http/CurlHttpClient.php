<?php

declare(strict_types=1);

namespace GoSuccess\EndOfLife\Http;

use CurlHandle;
use GoSuccess\EndOfLife\ClientOptions;
use GoSuccess\EndOfLife\Exception\TransportException;

/**
 * Default {@see HttpClient} built on PHP's cURL extension.
 *
 * Has no Composer dependencies; only requires `ext-curl`. One instance reuses a
 * single cURL handle, so connections stay alive across requests. On PHP 8.5+ it
 * additionally shares DNS, connection and TLS session caches across requests of
 * the same worker process through a persistent share handle.
 */
final class CurlHttpClient implements HttpClient
{
    /**
     * Seconds a request without a total time limit may stall (below 1 byte/s)
     * before it is aborted.
     */
    private const int STALL_SECONDS = 60;

    /**
     * Upper bound for a timeout in milliseconds (about 24 days), so converting
     * a huge float can never overflow the integer range.
     */
    private const float MAX_MILLISECONDS = 2_147_483_647.0;

    private ?CurlHandle $handle = null;

    /**
     * Persistent share handle (PHP 8.5+ only, hence untyped).
     */
    private ?object $share = null;

    /**
     * @param float $timeout               Default maximum duration of a whole request in
     *                                     seconds; a request may override it, as the client
     *                                     does with {@see ClientOptions::$timeout}.
     * @param float $connectTimeout        Default maximum duration of the connection phase in
     *                                     seconds; a request may override it, as the client
     *                                     does with {@see ClientOptions::$connectTimeout}.
     * @param bool  $persistentConnections Share DNS, connection and TLS session caches
     *                                     across requests of the worker process (PHP 8.5+).
     */
    public function __construct(
        private readonly float $timeout = 30.0,
        private readonly float $connectTimeout = 10.0,
        private readonly bool $persistentConnections = true,
    ) {}

    public function send(Request $request): Response
    {
        $handle = $this->handle ??= curl_init();
        curl_reset($handle);

        /** @var array<string, string> $headers */
        $headers = [];
        $reasonPhrase = '';
        $body = '';

        $options = [
            \CURLOPT_URL => $request->uri,
            \CURLOPT_CUSTOMREQUEST => $request->method->value,
            // Responses are used as received; the client follows a redirect itself.
            \CURLOPT_FOLLOWLOCATION => false,
            \CURLOPT_ENCODING => '',
            \CURLOPT_HTTPHEADER => $this->formatHeaders($request->headers),
            \CURLOPT_CONNECTTIMEOUT_MS => $this->milliseconds($request->connectTimeout ?? $this->connectTimeout),
            \CURLOPT_HEADERFUNCTION => static function (CurlHandle $_handle, string $line) use (&$headers, &$reasonPhrase): int {
                $trimmed = trim($line);

                if (str_starts_with($trimmed, 'HTTP/')) {
                    // A new response starts (e.g. after "100 Continue"): drop earlier headers.
                    $headers = [];
                    $reasonPhrase = explode(' ', $trimmed, 3)[2] ?? '';
                } elseif (str_contains($trimmed, ':')) {
                    [$name, $value] = explode(':', $trimmed, 2);
                    $name = strtolower(trim($name));
                    $value = trim($value);
                    $headers[$name] = isset($headers[$name]) ? "{$headers[$name]}, {$value}" : $value;
                }

                return \strlen($line);
            },
            \CURLOPT_WRITEFUNCTION => static function (CurlHandle $_handle, string $chunk) use (&$body): int {
                $body .= $chunk;

                return \strlen($chunk);
            },
        ];

        // Never file://, ftp:// or the like, whatever the URI says. PHP has the
        // string option only when built against libcurl 7.85 or newer.
        if (\defined('CURLOPT_PROTOCOLS_STR')) {
            $options[\CURLOPT_PROTOCOLS_STR] = 'http,https';
        } else {
            $options[\CURLOPT_PROTOCOLS] = \CURLPROTO_HTTP | \CURLPROTO_HTTPS;
        }

        $timeout = $request->timeout ?? $this->timeout;
        $options[\CURLOPT_TIMEOUT_MS] = $this->milliseconds($timeout);

        if ($options[\CURLOPT_TIMEOUT_MS] === 0) {
            // No total limit, but never hang on a dead connection.
            $options[\CURLOPT_LOW_SPEED_LIMIT] = 1;
            $options[\CURLOPT_LOW_SPEED_TIME] = self::STALL_SECONDS;
        }

        $this->applyShare($options);

        curl_setopt_array($handle, $options);

        if (curl_exec($handle) === false) {
            throw new TransportException(
                "cURL error while requesting {$this->redact($request->uri)}: " . curl_error($handle),
                curl_errno($handle),
            );
        }

        $status = curl_getinfo($handle, \CURLINFO_RESPONSE_CODE);

        return new Response(
            statusCode: \is_int($status) ? $status : 0,
            body: $body,
            headers: $headers,
            reasonPhrase: $reasonPhrase,
        );
    }

    /**
     * @param array<int, mixed> $options
     */
    private function applyShare(array &$options): void
    {
        if (!$this->persistentConnections || !\function_exists('curl_share_init_persistent')) {
            return;
        }

        if ($this->share === null) {
            $share = curl_share_init_persistent([
                \CURL_LOCK_DATA_DNS,
                \CURL_LOCK_DATA_CONNECT,
                \CURL_LOCK_DATA_SSL_SESSION,
            ]);

            if (!\is_object($share)) {
                return;
            }

            $this->share = $share;
        }

        $options[\CURLOPT_SHARE] = $this->share;
    }

    /**
     * Convert seconds to whole milliseconds for cURL.
     *
     * A non-positive value means "no limit" (cURL's 0). A small positive value
     * is rounded up to at least 1ms so it never collapses to "no limit".
     */
    private function milliseconds(float $seconds): int
    {
        if (is_nan($seconds) || $seconds <= 0.0) {
            return 0;
        }

        return max(1, (int) min(round($seconds * 1000), self::MAX_MILLISECONDS));
    }

    /**
     * @param array<string, string> $headers
     *
     * @return list<string>
     */
    private function formatHeaders(array $headers): array
    {
        $formatted = [];

        foreach ($headers as $name => $value) {
            $formatted[] = "{$name}: {$value}";
        }

        return $formatted;
    }

    /**
     * Drop the query string and the credentials (`user:pass@`) from error messages.
     */
    private function redact(string $uri): string
    {
        return (string) preg_replace('~^([^/?#]+//)[^/?#]*@~', '$1', explode('?', $uri, 2)[0]);
    }
}
