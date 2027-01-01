<?php

declare(strict_types=1);

namespace VaAcars;

use RuntimeException;

final class SayIntentions
{
    public const OPS_TELEX_ENABLED = false;
    public const TELEX_MAX_LENGTH = 128;

    private const SAPI_URL = 'https://apipri.sayintentions.ai/sapi/';

    public static function flights(Http $http, string $key): array
    {
        $url = 'https://tracker.sayintentions.ai/api/public/active-flights';
        $data = jsonResponse($http->request('SayIntentions tracker', $url, headers: [
            'x-api-key: ' . $key,
            'Accept: application/json',
        ]), 'SayIntentions tracker');
        if (!array_is_list($data)) {
            throw new ApiFailure('SayIntentions tracker: invalid flight list.', service: 'SayIntentions tracker');
        }
        $observedAt = time();
        return array_map(static fn (array $flight): array => ['observed_at' => $observedAt] + $flight, array_filter($data, 'is_array'));
    }

    public function __construct(private Http $http, private string $developerKey, private string $pilotKey)
    {
    }

    public static function trackerRecipient(array $flight): ?array
    {
        $account = filter_var($flight['userId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $id = filter_var($flight['flight_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $account && $id ? ['account' => $account, 'flight_id' => $id] : null;
    }

    public static function trackerAirports(array $flight): array
    {
        return [
            icaoCode($flight['flight_plan_origin'] ?? null) ?? icaoCode($flight['origin'] ?? null),
            icaoCode($flight['flight_plan_destination'] ?? null) ?? icaoCode($flight['final_destination'] ?? null),
        ];
    }

    public function matchesSession(int $flightId): bool
    {
        // Request the session identifier without importing the pilot's radio history.
        $session = $this->request('getCommsHistory', ['since_id' => PHP_INT_MAX], 'SayIntentions session');
        return !isset($session['error']) && (string) ($session['flight_id'] ?? '') === (string) $flightId;
    }

    public function send(string $station, string $text): void
    {
        if (!preg_match(Hoppie::STATION_PATTERN, $station)
            || trim($text) === '' || strlen($text) > self::TELEX_MAX_LENGTH || preg_match('/[^\x20-\x7e\r\n]/', $text)) {
            throw new RuntimeException('SayIntentions requires a valid station and 1–' . self::TELEX_MAX_LENGTH . ' ASCII characters.');
        }
        $response = $this->request('sayAs', [
            'channel' => 'ACARS_IN',
            'message_type' => 'telex',
            'from' => $station,
            'message' => $text,
        ], 'SayIntentions SAPI');
        $status = is_string($response['status'] ?? null) ? strtolower($response['status']) : '';
        $success = $response['success'] ?? null;
        if (!empty($response['error']) || in_array($success, [false, 0, '0'], true)
            || str_contains($status, 'error') || in_array($status, ['failed', 'failure', 'rejected'], true)) {
            $reason = is_string($response['error'] ?? null)
                ? substr(str_replace([$this->pilotKey, $this->developerKey], '[redacted]', $response['error']), 0, 250)
                : 'Message rejected.';
            throw new ApiFailure('SayIntentions SAPI: ' . $reason, 422);
        }
        if (!in_array($status, ['ok', 'success', 'queued', 'accepted'], true) && !in_array($success, [true, 1, '1'], true)) {
            throw new ApiFailure('SayIntentions SAPI: unexpected acknowledgement.');
        }
    }

    private function request(string $endpoint, array $query, string $service): array
    {
        return jsonResponse($this->http->request($service, self::SAPI_URL . $endpoint,
            ['api_key' => $this->pilotKey, ...$query], headers: ['X-Developer-Key: ' . $this->developerKey]), $service);
    }
}
