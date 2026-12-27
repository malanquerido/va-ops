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

    /** Return seconds until the next UTC minute, or zero when admitted. */
    public static function retryAfter(string $directory, string $endpoint, string $address, ?int $now = null): int
    {
        [$perAddress, $total] = match ($endpoint) {
            'login' => [10, 120],
            'api' => [120, 1200],
        };
        $now ??= time();
        $minute = intdiv($now, 60);
        // One bounded file per endpoint. Never trust client-supplied forwarding headers.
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
            if ($count >= $perAddress || $data['total'] >= $total) {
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
