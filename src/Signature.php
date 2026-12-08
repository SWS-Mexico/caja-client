<?php

namespace Sws\Caja;

/**
 * Firma HMAC de Caja. Debe producir exactamente lo mismo que
 * App\Support\Signature en Caja (hay una prueba de contrato que lo revisa).
 *
 * Se firma "{timestamp}.{MÉTODO}.{ruta con query}.{body}" con HMAC-SHA256.
 * X-Caja-Signature puede traer varias firmas separadas por coma (una por
 * secreto activo durante un cambio de secreto); basta con que una coincida.
 */
final class Signature
{
    public const HEADER_SYSTEM = 'X-Caja-System';

    public const HEADER_TIMESTAMP = 'X-Caja-Timestamp';

    public const HEADER_SIGNATURE = 'X-Caja-Signature';

    public const VERSION = 'v1';

    public const TOLERANCE = 300;

    public static function sign(string $secret, int $timestamp, string $method, string $path, string $body): string
    {
        $payload = implode('.', [$timestamp, strtoupper($method), $path, $body]);

        return self::VERSION.'='.hash_hmac('sha256', $payload, $secret);
    }

    /**
     * @param  iterable<string>  $secrets  basta con que uno coincida
     */
    public static function verify(
        iterable $secrets,
        ?string $signature,
        ?string $timestamp,
        string $method,
        string $path,
        string $body,
        ?int $now = null,
        int $tolerance = self::TOLERANCE,
    ): bool {
        if ($signature === null || $timestamp === null || ! ctype_digit($timestamp)) {
            return false;
        }

        if (abs(($now ?? time()) - (int) $timestamp) > $tolerance) {
            return false;
        }

        $received = array_slice(array_map('trim', explode(',', $signature)), 0, 5);

        foreach ($secrets as $secret) {
            if ($secret === '' || $secret === null) {
                continue;
            }

            $expected = self::sign($secret, (int) $timestamp, $method, $path, $body);

            foreach ($received as $candidate) {
                if (hash_equals($expected, $candidate)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Ruta con query string de una URL. */
    public static function pathOf(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH) ?: '/';
        $query = parse_url($url, PHP_URL_QUERY);

        return $query ? "{$path}?{$query}" : $path;
    }
}
