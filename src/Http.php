<?php

declare(strict_types=1);

namespace VaAcars;

use RuntimeException;

final class ApiFailure extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly ?string $service = null,
        public readonly ?string $retryAfter = null,
        public readonly ?string $providerCode = null,
    )
    {
        parent::__construct($message);
    }
}

interface Http
{
    public function request(
        string $service,
        string $url,
        array $query = [],
        ?array $form = null,
        array $headers = [],
        ?array $json = null,
    ): string;
}

final class CurlHttp implements Http
{
    public function request(
        string $service,
        string $url,
        array $query = [],
        ?array $form = null,
        array $headers = [],
        ?array $json = null,
    ): string {
        $url .= $query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '';
        $curl = curl_init($url);
        $retryAfter = null;
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'VA-ACARS/1.0',
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$retryAfter): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $retryAfter = null;
                } elseif (stripos($line, 'Retry-After:') === 0) {
                    $retryAfter = trim(substr($line, 12));
                }
                return strlen($line);
            },
        ];
        if ($form !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = http_build_query($form);
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        } elseif ($json !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($json, JSON_THROW_ON_ERROR);
            $headers[] = 'Content-Type: application/json';
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($curl, $options);
        $body = curl_exec($curl);
        if ($body === false) {
            throw new ApiFailure("{$service}: transport error (cURL " . curl_errno($curl) . ').');
        }
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($status < 200 || $status >= 300) {
            $error = str_starts_with($service, 'vAMSYS ') ? json_decode($body, true) : null;
            $code = $error['error'] ?? null;
            throw new ApiFailure("{$service}: HTTP {$status}.", $status, retryAfter: $retryAfter,
                providerCode: is_string($code) && preg_match('/^[a-z_]{1,60}$/D', $code) ? $code : null);
        }
        return $body;
    }
}

function jsonResponse(string $body, string $service): array
{
    $data = json_decode($body, true, flags: JSON_BIGINT_AS_STRING);
    if (!is_array($data)) {
        throw new ApiFailure("{$service}: invalid JSON response.", service: $service);
    }
    return $data;
}
