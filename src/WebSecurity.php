<?php

declare(strict_types=1);

namespace VaAcars;

use RuntimeException;

final class WebSecurity
{
    public static function isHttps(): bool
    {
        return in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['1', 'on'], true);
    }

    public static function transportHeaders(): void
    {
        if (self::isHttps()) {
            header('Strict-Transport-Security: max-age=31536000');
        }
    }

    /**
     * Return seconds until the next UTC minute, or zero when admitted.
     * @param 'api'|'login' $endpoint
     */
    public static function retryAfter(string $directory, string $endpoint, string $address, ?int $now = null): int
    {
        [$perAddress, $total, $reserved] = match ($endpoint) {
            'login' => [10, 120, 30],
            'api' => [120, 1200, 0],
        };
        $now ??= time();
        $minute = intdiv($now, 60);
        // One bounded file per endpoint. Never trust client-supplied forwarding headers.
        if ($endpoint === 'login' && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            // Group temporary addresses on one /64. Treat mapped IPv4 like native IPv4.
            $packed = inet_pton($address);
            $address = str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")
                ? inet_ntop(substr($packed, 12)) : bin2hex(substr($packed, 0, 8));
        }
        $key = hash('sha256', $minute . ':' . $address);
        $file = fopen("$directory/$endpoint.limit", 'c+');
        if (!$file) {
            throw new RuntimeException('Request counters unavailable.');
        }
        try {
            if (!flock($file, LOCK_EX)) {
                throw new RuntimeException('Cannot lock request counters.');
            }
            $data = json_decode(stream_get_contents($file), true);
            if (($data['minute'] ?? null) !== $minute) {
                $data = ['minute' => $minute, 'total' => 0, 'clients' => []];
            }
            $count = $data['clients'][$key] ?? 0;
            // Once the reserve is reached, only first attempts can use it.
            $ceiling = $count === 0 ? $total : $total - $reserved;
            if ($count >= $perAddress || $data['total'] >= $ceiling) {
                return 60 - $now % 60;
            }
            $data['clients'][$key] = $count + 1;
            ++$data['total'];
            $json = json_encode($data, JSON_THROW_ON_ERROR);
            if (!rewind($file) || !ftruncate($file, 0) || fwrite($file, $json) !== strlen($json) || !fflush($file)) {
                throw new RuntimeException('Cannot save request counters.');
            }
            return 0;
        } finally {
            fclose($file);
        }
    }
}
