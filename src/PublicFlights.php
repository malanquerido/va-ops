<?php

declare(strict_types=1);

namespace VaAcars;

final class PublicFlights
{
    public static function response(?array $snapshot, array $routes, bool $sayIntentionsEnabled, bool $ivaoEnabled = false,
        bool $vatsimEnabled = true): array
    {
        $sources = ['vamsys' => false];
        if ($vatsimEnabled) {
            $sources['vatsim'] = false;
        }
        if ($ivaoEnabled) {
            $sources['ivao'] = false;
        }
        if ($sayIntentionsEnabled) {
            $sources['sayintentions'] = false;
        }
        $sources = array_replace($sources, array_intersect_key($snapshot['sources'] ?? [], $sources));
        $fresh = array_filter($sources);
        $flights = [];
        foreach ($snapshot['flights'] ?? [] as $key => $flight) {
            $callsign = ActiveFlights::callsign($key);
            $flight = array_intersect_key($flight, $fresh);
            if ($flight === [] || Config::stationForCallsign((string) $callsign, $routes) === null) {
                continue;
            }
            $model = new Flight($flight);
            $vamsys = $model->booking;
            $network = $model->atc;
            $timing = $model->timing();
            $departureAt = FlightForecast::offBlocksAt($flight) ?? $network['sample']['takeoff_at'] ?? null;
            $atd = $vamsys['atd'] ?? (is_int($departureAt) ? gmdate('Hi\Z', $departureAt) : null);
            $arrived = in_array($timing['label'] ?? null, ['ATA', 'ALDT'], true);
            $hasArrival = $arrived || in_array($timing['label'] ?? null, ['ETA', 'ELDT'], true);
            $departed = $atd !== null || $hasArrival;
            $etd = $network['eobt'] ?? $vamsys['eobt'] ?? $vamsys['std'] ?? null;
            $arrival = $hasArrival ? ($timing['forecast']['value'] ?? $timing['value'])
                : ($timing['forecast']['value'] ?? $vamsys['eta'] ?? $network['filed_eta'] ?? null);
            $booking = $vamsys['session'] ?? '';
            $flights[] = [
                'sort_time' => FlightPhase::utcTime($timing['value'] ?? ($departed ? $arrival : $etd)),
                'callsign' => (string) $callsign,
                'departure' => $model->departure,
                'arrival' => $model->arrival,
                'aircraft' => $model->aircraft,
                'phase' => $model->phase,
                'departure_time' => self::time($departed ? 'ATD' : 'ETD', $departed ? $atd : $etd, $vamsys['std'] ?? null,
                    $atd !== null && !isset($vamsys['atd'])),
                'arrival_time' => self::time($arrived ? 'ATA' : 'ETA', $arrival, $vamsys['sta'] ?? null, $arrived && $timing['estimated']),
                'sources' => array_keys(array_intersect_key($fresh, $flight)),
                'tracking_links' => [
                    'vamsys' => empty($vamsys['booking_only']) && is_string($booking)
                        && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/D', $booking)
                        ? 'https://vamsys.io/phoenix/flight-center/map/' . $booking : null,
                    'vatsim' => isset($flight['vatsim']) ? 'https://vatsim-radar.com/?pilot=' . rawurlencode((string) $callsign) : null,
                    'ivao' => isset($flight['ivao']) ? Ivao::trackingUrl($callsign) : null,
                    'sayintentions' => isset($flight['sayintentions']) ? 'https://tracker.sayintentions.ai/' : null,
                ],
            ];
        }
        usort($flights, static fn (array $left, array $right): int =>
            FlightPhase::compareOrder($left['phase'], $left['sort_time'], $right['phase'], $right['sort_time'])
            ?: strnatcasecmp($left['callsign'], $right['callsign']));
        $flights = array_map(static function (array $flight): array {
            unset($flight['sort_time']);
            return $flight;
        }, $flights);

        $status = match (count($fresh)) {
            0 => 'unavailable',
            count($sources) => 'live',
            default => 'partial',
        };
        $updated = null;
        foreach (array_keys($fresh) as $source) {
            $checked = $snapshot['checked'][$source] ?? $snapshot['updated'];
            $updated = max($updated ?? 0, $checked);
        }
        return [
            'status' => $status,
            'updated_at' => $updated === null ? null : gmdate('Y-m-d\TH:i:s\Z', $updated),
            'sources' => $sources,
            'flights' => $flights,
        ];
    }

    private static function time(string $kind, ?string $utc, ?string $scheduled, bool $observed): ?array
    {
        if ($utc === null || $utc === '—') {
            return null;
        }
        $time = ['kind' => $kind, 'utc' => $utc];
        if ($observed) {
            $time['observed'] = true;
        }
        $delay = FlightPhase::scheduleDifference($scheduled, $utc);
        if ($delay !== null && $delay > 0) {
            $time['delay_minutes'] = $delay;
        }
        return $time;
    }
}
