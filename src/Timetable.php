<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;

/** One instance per worker run. Only load routes for airports with inbound flights. */
final class Timetable
{
    private int $remainingPages = 1;
    private int $remainingAirports = 2;
    private array $loaded = [];
    private array $destinations = [];

    public function __construct(private Vamsys $api, private Cache $cache, private string $client, private Closure $report)
    {
    }

    /** @return array{options: array, partial: bool} */
    public function onward(string $airport, int $eta): array
    {
        $table = $this->loaded[$airport] ??= $this->load($airport);
        $partial = !$table['complete'];
        $options = [];
        // Check the actual UTC departure day, including the day after a late arrival.
        $midnight = $eta - $eta % 86400;
        foreach ($table['routes'] as [$call, $id, $minute, $days, $from, $until]) {
            $at = $midnight + 60 * $minute;
            if ($at <= $eta) {
                $at += 86400;
            }
            if ($at > $eta + 10800 || $at < $from || $at > $until
                || ($days !== null && !in_array(strtolower(gmdate('l', $at)), $days, true))) {
                continue;
            }
            $options[] = ['at' => $at, 'callsign' => $call, 'id' => $id];
        }
        usort($options, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
        $resolved = [];
        foreach ($options as $out) {
            $to = $this->destination($out['id']);
            if ($to === null) {
                $partial = true;
                continue;
            }
            $resolved[] = ['at' => $out['at'], 'callsign' => $out['callsign'], 'to' => $to, 'timetable' => true];
        }
        return ['options' => $resolved, 'partial' => $partial];
    }

    private function load(string $airport): array
    {
        $key = 'conx-routes:' . $this->client . ':' . $airport;
        $table = $this->cache->cached($key) ?? ['routes' => [], 'complete' => false];
        if ($table['complete'] || !$this->remainingPages || $this->cache->has($key . ':retry')) {
            return $table;
        }
        $this->remainingPages--;
        try {
            $id = $table['id'] ?? $this->api->airportId($airport);
            if ($id === null) {
                $this->cache->store($key . ':retry', [], 3600);
                return $table;
            }
            $page = $this->api->scheduledRoutes($id, $table['cursor'] ?? null);
            $next = $page['meta']['next_cursor'] ?? null;
            if ($next !== null && isset($table['seen'][$next])) {
                throw new ApiFailure('vAMSYS timetable routes: repeated cursor.', service: 'vAMSYS timetable routes');
            }
            if ($next !== null) {
                $table['seen'][$next] = true;
            } else {
                unset($table['seen']);
            }
            $table['id'] = $id;
            foreach ($page['data'] as $row) {
                if (!is_array($row) || ($row['type'] ?? '') !== 'scheduled' || !empty($row['hidden'])
                    || (string) ($row['departure_id'] ?? '') !== $id || !validBookingId($row['arrival_id'] ?? null)) {
                    continue;
                }
                $call = ($row['callsign'] ?? '') ?: ($row['flight_number'] ?? '');
                $call = is_string($call) ? strtoupper(trim($call)) : '';
                $time = $row['departure_time'] ?? null;
                $days = $row['service_days'] ?? null;
                if (!preg_match(Hoppie::STATION_PATTERN, $call) || !is_string($time)
                    || !preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/D', $time, $m)
                    || ($days !== null && !is_array($days))) {
                    continue;
                }
                $from = isset($row['start_date']) ? self::boundary($row['start_date'], '00:00:00') : 0;
                $until = isset($row['end_date']) ? self::boundary($row['end_date'], '23:59:59') : PHP_INT_MAX;
                if ($from === null || $until === null) {
                    continue;
                }
                $table['routes'][] = [$call, (string) $row['arrival_id'], 60 * (int) $m[1] + (int) $m[2], $days, $from, $until];
            }
            $table['cursor'] = $next;
            $table['complete'] = $table['cursor'] === null;
            $this->cache->store($key, $table, 21600);
        } catch (ApiFailure $error) {
            $this->cache->store($key . ':retry', [], 900);
            ($this->report)($error->getMessage(), $error);
        }
        return $table;
    }

    private static function boundary(mixed $value, string $clock): ?int
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            $value .= 'T' . $clock . 'Z';
        }
        return FlightPhase::timestamp($value);
    }

    private function destination(string $id): ?string
    {
        if (array_key_exists($id, $this->destinations)) {
            return $this->destinations[$id];
        }
        $key = 'vamsys-booking-reference:airport:' . $id;
        $data = $this->cache->cached($key);
        if ($data === null && $this->remainingAirports > 0 && !$this->cache->has($key . ':retry')) {
            $this->remainingAirports--;
            try {
                $data = $this->api->bookingReference('airport', $id);
                $icao = icaoCode($data['icao'] ?? null);
                $this->cache->store($key, $icao === null ? [] : ['icao' => $icao], $icao === null ? 300 : 86400);
            } catch (ApiFailure $error) {
                $this->cache->store($key . ':retry', [], 300);
                $this->remainingAirports = 0;
                ($this->report)($error->getMessage(), $error);
            }
        }
        return $this->destinations[$id] = icaoCode($data['icao'] ?? null);
    }
}
