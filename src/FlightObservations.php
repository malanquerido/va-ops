<?php

declare(strict_types=1);

namespace VaAcars;

/** Keep the latest network observation and observed events for a confirmed booking. */
final class FlightObservations
{
    private const NETWORKS = ['vatsim', 'ivao'];
    private const RETENTION_SECONDS = 86400;

    public function __construct(private Cache $cache)
    {
    }

    public function record(array $sources, array $tracks, array $matches, array $history, array $bookings, int $now): void
    {
        foreach (self::NETWORKS as $source) {
            if (empty($sources[$source])) {
                continue;
            }
            $assigned = array_fill_keys(array_column(array_filter($matches[$source] ?? [],
                static fn (array $match): bool => !empty($match['ready'])), 'key'), true);
            foreach ($history[$source] ?? [] as $id => $match) {
                $track = $tracks[$source][$match['key']] ?? null;
                if ($track === null || $track['session'] !== $match['session'] || !FlightMatching::fresh($track, $now)) {
                    continue;
                }
                $current = $matches[$source][$id] ?? [];
                $sample = $track['sample'];
                $confirmed = !empty($sources['vamsys']) && !empty($current['ready']);
                if (!empty($current['drift']['warning'])
                    || (!$confirmed && (!isset($sample['landing_at']) || isset($assigned[$match['key']])))) {
                    continue;
                }
                $this->recordTrack((string) $id, $source, $track, $bookings[$id]['flight_id'] ?? null, $confirmed, $now);
            }
        }
    }

    private function recordTrack(string $id, string $source, array $track, mixed $flightId, bool $confirmed, int $now): void
    {
        $key = $this->key($id, $source);
        $previous = $this->recent($id, $source, $now) ?? [];
        $sample = $track['sample'];
        // A new network session can carry the takeoff forward after the existing matcher confirms the booking again.
        $sameFlight = $previous !== [] && $previous['departure'] === $track['departure']
            && $previous['pilot_id'] === $track['pilot_id']
            && ($previous['session'] === $track['session'] || $track['pilot_id'] !== null)
            && ($previous['flight_id'] === null || $flightId === null || $previous['flight_id'] === $flightId);
        if (!$confirmed && (!$sameFlight || $previous['session'] !== $track['session']
            || $previous['arrival'] !== $track['arrival']
            || (isset($sample['takeoff_at'], $previous['takeoff_at']) && $sample['takeoff_at'] !== $previous['takeoff_at']))) {
            return;
        }
        $stamp = min($track['stamp'], $now);
        if ($sameFlight && (isset($previous['landing_at']) || $stamp <= ($previous['stamp'] ?? 0))) {
            return;
        }
        $takeoff = ($sameFlight ? ($previous['takeoff_at'] ?? null) : null) ?? ($sample['takeoff_at'] ?? null);
        $landing = $sample['landing_at'] ?? null;
        $expires = min($landing ?? $stamp, $now) + self::RETENTION_SECONDS;
        $ttl = $expires - time();
        if ($ttl <= 0) {
            return;
        }
        $this->cache->store($key, [
            'flight_id' => $flightId ?? ($sameFlight ? ($previous['flight_id'] ?? null) : null),
            'session' => $track['session'], 'pilot_id' => $track['pilot_id'],
            'callsign' => $track['callsign'], 'departure' => $track['departure'], 'arrival' => $track['arrival'],
            'phase' => $sample['phase'] ?? null, 'distance' => $sample['distance'] ?? null,
            'stamp' => $stamp, 'takeoff_at' => $takeoff, 'landing_at' => $landing, 'expires_at' => $expires,
        ], $ttl);
    }

    /** @return array{seconds: int, network: string}|null */
    public function duration(string $booking, ?int $now = null): ?array
    {
        $now ??= time();
        $result = null;
        foreach (self::NETWORKS as $source) {
            $observation = $this->recent($booking, $source, $now);
            $takeoff = $observation['takeoff_at'] ?? null;
            $landing = $observation['landing_at'] ?? null;
            if (!is_int($takeoff) || !is_int($landing) || $landing <= $takeoff) {
                continue;
            }
            if ($result !== null) {
                return null;
            }
            $result = ['seconds' => $landing - $takeoff, 'network' => strtoupper($source)];
        }
        return $result;
    }

    private function recent(string $booking, string $source, int $now): ?array
    {
        $summary = $this->cache->cached($this->key($booking, $source));
        return ($summary['expires_at'] ?? 0) > $now ? $summary : null;
    }

    private function key(string $booking, string $source): string
    {
        return "ops-flight-observation:$booking:$source";
    }
}
