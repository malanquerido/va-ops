<?php

declare(strict_types=1);

namespace VaAcars;

/** Destination changes do not establish or break a flight identity. */
final class FlightDestination
{
    /** Keep one candidate and require two distinct reports from the same feed. */
    public static function observe(array $old, array $track, ?string $fallback): array
    {
        $destination = $old['destination'] ?? $fallback;
        $reported = $track['arrival'] ?? null;
        if (!$reported || $reported === 'ZZZZ') {
            return ['destination' => $destination, 'pending' => $destination !== $fallback];
        }
        if ($reported === $destination || (($old['candidate'] ?? null) === $reported
            && $track['stamp'] > $old['candidate_stamp'] && empty($old['interrupted']))) {
            return ['destination' => $reported, 'pending' => false];
        }
        return ['destination' => $destination, 'candidate' => $reported,
            'candidate_stamp' => $track['stamp'], 'pending' => true];
    }

    /** Silence during an outage cannot establish that the ATC pilot disconnected. */
    public static function select(array $leg, array $atc, ?string $filed, array $si): array
    {
        $confirmed = !empty($atc['confirmed']);
        $live = !empty($atc['ready']) && $filed && $filed !== 'ZZZZ';
        $hold = $confirmed && empty($atc['ready']) && !isset($atc['absent']);
        if ($live) {
            return [$atc['candidate'] ?? $atc['destination'], $atc['pending']];
        }
        if (!$hold && (!empty($leg['airborne']) || !empty($leg['landed'])) && !empty($si['ready']) && isset($si['destination'])) {
            return [$si['destination'], false];
        }
        $dest = $confirmed ? ($atc['destination'] ?? $leg['arrival']) : $leg['arrival'];
        return [$dest, $dest !== $leg['arrival'] && !$hold];
    }

    public static function apply(array &$leg, array &$row, array $atc, array $si, ?Airports $airports, int $now): void
    {
        $source = isset($row['ivao']) ? 'ivao' : 'vatsim';
        $filed = $row[$source]['arrival'] ?? null;
        [$dest, $pending] = self::select($leg, $atc, $filed, $si);
        $leg['diversion_pending'] = $pending;
        if (isset($row[$source])) {
            $row[$source]['arrival'] = $dest;
            if ($pending || $dest !== $filed) {
                unset($row[$source]['ukcp']);
            }
        }
        if (!$dest || $dest === $leg['arrival']) {
            return;
        }
        $leg['original_arrival'] = $leg['arrival'];
        $leg['arrival'] = $dest;
        foreach (['sta', 'sta_at', 'eta', 'eta_at', 'eldt_at', 'distance', 'route_progress'] as $field) {
            $leg[$field] = null;
        }
        if ($filed === $dest) {
            $leg['distance'] = $row[$source]['sample']['distance'] ?? null;
            $leg['route_progress'] = $row[$source]['sample']['route_progress'] ?? null;
            return;
        }
        // Pegasus still reports distance to its original airport. Use the current fix instead.
        try {
            [$lat, $lon] = $leg['position'];
            $position = $airports?->relativePosition($dest, $lat, $lon, $leg['altitude']);
        } catch (ApiFailure) {
            return;
        }
        if ($position !== null) {
            $leg['distance'] = $position['distance'];
            if (!FlightForecast::initialClimb($leg['phase'], $leg['cruise_count'])) {
                $leg['eldt_at'] = AircraftSpeeds::landing($leg['aircraft'], $leg['distance'], $leg['groundspeed'], $now);
            }
        }
    }
}
