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
            $times = new FlightTimes($model);
            $booking = $vamsys['session'] ?? '';
            $flights[] = [
                'sort_time' => $times->primary['value'] ?? null,
                'callsign' => (string) $callsign,
                'departure' => $model->departure,
                'arrival' => $model->arrival,
                'aircraft' => $model->aircraft,
                'phase' => $model->phase,
                'departure_time' => self::time($times->departure, $vamsys,
                    !isset($vamsys['atd']) && FlightForecast::offBlocksAt($flight) !== null),
                'arrival_time' => self::time($times->arrival, $vamsys),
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

    private static function time(?array $clock, array $leg, bool $observed = false): ?array
    {
        if ($clock === null) {
            return null;
        }
        return array_filter([
            'kind' => $clock['label'], 'utc' => $clock['value'],
            'observed' => $observed ?: null, 'delay_minutes' => FlightForecast::widgetDelay($leg, $clock),
        ], static fn ($value) => $value !== null);
    }
}
