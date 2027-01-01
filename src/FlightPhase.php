<?php

declare(strict_types=1);

namespace VaAcars;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

final class FlightPhase
{
    private const SCHEDULED_GRACE_SECONDS = 4 * 3600;
    private const TAXI_SPEED_LIMIT = 45;
    private const MOTION_THRESHOLD_METRES = 3;
    private const POSITION_TOLERANCE_METRES = 25;

    public static function compareOrder(
        ?string $leftPhase,
        ?string $leftTime,
        ?string $rightPhase,
        ?string $rightTime,
        bool $descending = false,
    ): int {
        $left = self::rank($leftPhase);
        $right = self::rank($rightPhase);
        if ($left !== $right) {
            if ($left === PHP_INT_MAX || $right === PHP_INT_MAX) {
                return $left <=> $right;
            }
            return $descending ? $right <=> $left : $left <=> $right;
        }
        return strcmp(self::utcTime($leftTime) ?? '9999Z', self::utcTime($rightTime) ?? '9999Z');
    }

    private static function rank(?string $phase): int
    {
        return match (strtolower(trim($phase ?? ''))) {
            'scheduled', 'booked' => 0,
            'preflight', 'pre-flight', 'preparing', 'parked', 'on ground' => 1,
            'pushback', 'push back', 'pushing', 'pushing back' => 2,
            'off blocks', 'taxi', 'taxiing', 'taxi out', 'taxiing out', 'taxiing to runway' => 3,
            'departing', 'takeoff', 'taking off', 'take off' => 4,
            'climb', 'climbing' => 5,
            'airborne', 'cruise', 'cruising', 'enroute', 'en route' => 6,
            'descend', 'descent', 'descending' => 7,
            'arriving', 'approach', 'approaching', 'holding' => 8,
            'landing', 'landed' => 9,
            'taxi in', 'taxiing in', 'taxiing to gate' => 10,
            'arrived', 'on blocks', 'completed' => 11,
            default => PHP_INT_MAX,
        };
    }

    public static function pushback(?string $phase): bool
    {
        return self::rank($phase) === 2;
    }

    public static function taxiOut(?string $phase): bool
    {
        return in_array(self::rank($phase), [2, 3], true);
    }

    public static function taxiIn(?string $phase): bool
    {
        return self::rank($phase) === 10 || strtolower(trim($phase ?? '')) === 'landed';
    }

    public static function offBlocks(?string $phase): bool
    {
        $rank = self::rank($phase);
        return $rank >= 2 && $rank !== PHP_INT_MAX;
    }

    public static function beforeOffBlocks(?string $phase): bool
    {
        return self::rank($phase) < 2;
    }

    /** Unlike the general airborne flag, Departing may still be the take-off roll. */
    public static function takeoffConfirmed(array $flight): bool
    {
        $rank = self::rank($flight['phase'] ?? null);
        return isset($flight['takeoff_at']) || isset($flight['landing_at']) || !empty($flight['landed'])
            || ($rank >= 5 && $rank !== PHP_INT_MAX);
    }

    public static function scheduledExpired(?int $departure, int $now): bool
    {
        return $departure !== null && $departure < $now - self::SCHEDULED_GRACE_SECONDS;
    }

    public static function utcTime(mixed $value): ?string
    {
        if (is_string($value) && preg_match('/^([01][0-9]|2[0-3]):?([0-5][0-9])Z?$/D', $value, $match)) {
            return $match[1] . $match[2] . 'Z';
        }
        $timestamp = self::timestamp($value);
        return $timestamp === null ? null : gmdate('Hi', $timestamp) . 'Z';
    }

    public static function timestamp(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $value)) {
            return null;
        }
        try {
            return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->getTimestamp();
        } catch (Exception) {
            return null;
        }
    }

    public static function vamsysRouteProgress(array $progress, bool $airborne, bool $landed): ?int
    {
        if ($landed) {
            return 100;
        }
        $total = $progress['routeDistance'] ?? null;
        $remaining = $progress['distanceRemaining'] ?? null;
        if (!is_numeric($total) || !is_numeric($remaining) || $total <= 0 || $remaining < 0
            || !is_finite((float) $total) || !is_finite((float) $remaining)) {
            return null;
        }
        return $airborne ? (int) round(100 * min(.99, max(0, 1 - $remaining / $total))) : 0;
    }

    public static function filedArrival(mixed $eobt, mixed $duration): ?string
    {
        $time = self::utcTime($eobt);
        if ($time === null || !is_string($duration) || !preg_match('/^(\d{2})([0-5]\d)$/D', $duration, $match)
            || $duration === '0000') {
            return null;
        }
        $minutes = ((int) substr($time, 0, 2) + (int) $match[1]) * 60 + (int) substr($time, 2, 2) + (int) $match[2];
        return sprintf('%02d%02dZ', intdiv($minutes, 60) % 24, $minutes % 60);
    }

    public static function scheduleDifference(?string $scheduled, ?string $observed): ?int
    {
        if ($scheduled === null || $observed === null
            || !preg_match('/^(?:[01][0-9]|2[0-3])[0-5][0-9]Z$/D', $scheduled)
            || !preg_match('/^(?:[01][0-9]|2[0-3])[0-5][0-9]Z$/D', $observed)) {
            return null;
        }
        $minutes = static fn (string $time): int => (int) substr($time, 0, 2) * 60 + (int) substr($time, 2, 2);
        return ($minutes($observed) - $minutes($scheduled) + 2160) % 1440 - 720;
    }

    public static function vamsys(array $flight): ?string
    {
        foreach ([$flight['progress']['currentPhase'] ?? null, $flight['phase'] ?? null] as $value) {
            if (is_string($value)) {
                $phase = trim($value);
                if (preg_match('/^[a-z][a-z0-9 _\/-]{0,47}$/iD', $phase)
                    && !in_array(strtolower($phase), ['unknown', 'n/a', 'null', 'none'], true)) {
                    return $phase;
                }
            }
        }
        return null;
    }

    public static function vatsim(array $pilot, array $previous, ?Airports $airports, int $now): array
    {
        $session = $pilot['logon_time'] ?? null;
        $stamp = is_string($pilot['last_updated'] ?? null) ? strtotime($pilot['last_updated']) : false;
        $altitude = $pilot['altitude'] ?? null;
        $speed = $pilot['groundspeed'] ?? null;
        if (!is_string($session) || $session === '' || $stamp === false || $now - $stamp > 180 || $stamp > $now + 15
            || !is_numeric($altitude) || !is_numeric($speed) || $speed < 0) {
            return [];
        }
        $departure = icaoCode($pilot['departure'] ?? null);
        $arrival = icaoCode($pilot['arrival'] ?? null);
        $identity = [(int) ($pilot['cid'] ?? 0), $session, $departure, $arrival];
        if (($previous['identity'] ?? null) !== $identity || $stamp < ($previous['stamp'] ?? 0)) {
            $previous = [];
        }
        if ($stamp === ($previous['stamp'] ?? null)) {
            return $previous;
        }
        $rate = self::verticalRate((float) $altitude, $stamp, $previous);
        $position = [$pilot['latitude'] ?? null, $pilot['longitude'] ?? null, $altitude];
        $origin = $departure === null ? null : $airports?->relativePosition($departure, ...$position);
        $destination = $arrival === null ? null : $airports?->relativePosition($arrival, ...$position);
        $nearOrigin = ($origin['distance'] ?? INF) <= 8;
        $nearDestination = ($destination['distance'] ?? INF) <= 35;
        $groundAtOrigin = ($origin['distance'] ?? INF) <= 3 && abs($origin['height']) <= 150;
        $groundAtDestination = ($destination['distance'] ?? INF) <= 3 && abs($destination['height']) <= 150;
        $wasAirborne = $previous['airborne'] ?? false;
        $airborne = !$groundAtOrigin && !$groundAtDestination && $speed > 50;
        $phase = match (true) {
            $groundAtDestination && $wasAirborne && $speed <= 2
                && (($previous['stopped'] ?? false) || ($previous['phase'] ?? null) === 'Arrived') => 'Arrived',
            $groundAtDestination && $wasAirborne && $speed < 45 => 'Taxiing to gate',
            $groundAtDestination && $wasAirborne => 'Landing',
            $groundAtOrigin && !$wasAirborne && $speed <= 2 => 'Preflight',
            $groundAtOrigin && !$wasAirborne && $speed < self::TAXI_SPEED_LIMIT => 'Taxiing to runway',
            $groundAtOrigin && !$wasAirborne => 'Departing',
            !$airborne => null,
            $rate !== null && $rate >= 250 => $nearOrigin && $origin['height'] < 1800 ? 'Departing' : 'Climbing',
            $nearDestination && $destination['distance'] <= 4 && $destination['height'] < 800
                && ($rate !== null && $rate <= -250 || ($previous['phase'] ?? null) === 'Arriving') => 'Landing',
            $rate !== null && $rate <= -250 => $nearDestination ? 'Arriving' : 'Descending',
            $rate !== null && abs($rate) < 250 && $altitude >= 10000 => 'Cruising',
            default => 'Airborne',
        };
        $previouslyAtOrigin = $previous['ground_at_origin'] ?? false;
        $takeoffAt = $previous['takeoff_at'] ?? ($airborne && !$wasAirborne && $previouslyAtOrigin && $nearOrigin ? $stamp : null);
        $landingAt = $previous['landing_at'] ?? ($groundAtDestination && $wasAirborne && $speed < 45 ? $stamp : null);
        $progress = null;
        if ($origin !== null && $destination !== null && $departure !== $arrival) {
            $distance = $origin['distance'] + $destination['distance'];
            $progress = match (true) {
                $landingAt !== null => 100,
                $groundAtOrigin && !$wasAirborne => 0,
                ($airborne || $wasAirborne) && $distance > 0 => min(99, (int) round(100 * $origin['distance'] / $distance)),
                default => null,
            };
        }
        $cruise = $groundAtOrigin ? 0 : FlightForecast::cruiseCount($phase, $previous, $stamp);
        $offBlocks = [];
        if (isset($previous['confirmed_off_blocks_at'])) {
            $offBlocks['confirmed_off_blocks_at'] = $previous['confirmed_off_blocks_at'];
        } elseif ($groundAtOrigin && !$wasAirborne && $speed < self::TAXI_SPEED_LIMIT) {
            $offBlocks = self::observeOffBlocks($previous, array_slice($position, 0, 2), (float) $speed, $stamp);
        }
        return ['phase' => $phase, 'identity' => $identity, 'stamp' => $stamp, 'altitude' => (float) $altitude,
            'cruise_count' => $cruise,
            'off_blocks' => !empty($previous['off_blocks']) || $speed > 2,
            'airborne' => $wasAirborne || $airborne, 'stopped' => $groundAtDestination && $wasAirborne && $speed <= 2,
            'ground_at_origin' => $groundAtOrigin, 'ground_at_destination' => $groundAtDestination,
            'takeoff_at' => $takeoffAt, 'landing_at' => $landingAt,
            'distance' => $destination['distance'] ?? null,
            'route_progress' => $progress,
            'eta' => $airborne && !FlightForecast::initialClimb($phase, $cruise)
                ? AircraftSpeeds::landing($pilot['aircraft'] ?? null, $destination['distance'] ?? null, $speed, $stamp) : null] + $offBlocks;
    }

    private static function observeOffBlocks(array $previous, array $position, float $speed, int $stamp): array
    {
        if (!self::validPosition($position)) {
            return [];
        }
        $fix = ['taxi_position' => $position, 'taxi_speed' => $speed];
        $candidate = null;
        $seconds = $stamp - ($previous['stamp'] ?? $stamp);
        if (isset($previous['taxi_position']) && $seconds <= FlightMatching::MAX_TRACK_AGE) {
            $reachable = max($speed, $previous['taxi_speed']) * (1852 / 3600) * $seconds + self::POSITION_TOLERANCE_METRES;
            if (!self::withinMetres($previous['taxi_position'], $position, $reachable)) {
                return $fix;
            }
            $candidate = $previous['off_blocks_candidate'] ?? null;
            if ($candidate !== null && $stamp - $candidate <= FlightMatching::MAX_TRACK_AGE) {
                if (!self::withinMetres($previous['taxi_position'], $position, self::MOTION_THRESHOLD_METRES)) {
                    return ['confirmed_off_blocks_at' => $candidate];
                }
            } else {
                $candidate = null;
            }
        }
        if ($speed > 2) {
            $fix['off_blocks_candidate'] = $candidate ?? $stamp;
        }
        return $fix;
    }

    public static function validPosition(array $position): bool
    {
        [$lat, $lon] = $position;
        return is_numeric($lat) && abs((float) $lat) < 90 && is_numeric($lon) && abs((float) $lon) <= 180;
    }

    public static function withinMetres(array $left, array $right, float $metres): bool
    {
        if (!self::validPosition($left) || !self::validPosition($right)) {
            return false;
        }
        [$lat, $lon] = $left;
        [$otherLat, $otherLon] = $right;
        $dLat = $lat - $otherLat;
        $dLon = abs($lon - $otherLon);
        $dLon = min($dLon, 360 - $dLon) * cos(deg2rad(($lat + $otherLat) / 2));
        // Compare unrounded coordinates. Allow only floating point noise at the boundary.
        return $dLat ** 2 + $dLon ** 2 <= (($metres + 1e-8) / 111195) ** 2;
    }

    public static function sayIntentions(array $flight, array $previous, int $now): array
    {
        $id = $flight['flight_id'] ?? null;
        $altitude = $flight['altitude'] ?? null;
        $height = $flight['altitude_agl'] ?? null;
        if ((!is_int($id) && !is_string($id)) || !is_numeric($altitude) || !is_numeric($height) || $height < 0) {
            return [];
        }
        // SI reports airspeed, which can be nonzero at the gate. Keep one fixed reference
        // per connection so even a slow pushback accumulates beyond position jitter.
        $sameSession = ($previous['identity'][0] ?? null) === (string) $id;
        $moving = $height > 100 || ($sameSession && !empty($previous['off_blocks']));
        $stand = [];
        $position = [$flight['lat'] ?? null, $flight['lon'] ?? null];
        if (!$moving && $height <= 50 && self::validPosition($position)) {
            $age = $now - ($previous['stamp'] ?? 0);
            $anchor = $sameSession && $age >= 0 && $age <= 180 ? ($previous['stand_fix'] ?? null) : null;
            if ($anchor !== null && $age > 0 && !self::withinMetres($anchor, $position, 3)) {
                $moving = true;
            } else {
                $stand = ['stand_fix' => $anchor ?? $position, 'stand_since' => $anchor === null ? $now : $previous['stand_since']];
            }
        }
        $identity = [(string) $id, $flight['origin'] ?? null, $flight['final_destination'] ?? null];
        if (($previous['identity'] ?? null) !== $identity) {
            $previous = [];
        }
        $rate = self::verticalRate((float) $altitude, $now, $previous);
        $phase = match (true) {
            $height <= 100 => 'On ground',
            $rate !== null && $rate >= 250 => 'Climbing',
            $rate !== null && $rate <= -250 => 'Descending',
            $rate !== null && abs($rate) < 250 && $altitude >= 10000 => 'Cruising',
            default => 'Airborne',
        };
        $landingAt = $previous['landing_at'] ?? ($height <= 100 && is_numeric($flight['landing_rate'] ?? null)
            && (float) $flight['landing_rate'] !== 0.0 ? $now : null);
        return ['identity' => $identity, 'stamp' => $now, 'altitude' => (float) $altitude, 'phase' => $phase,
            'airborne' => $height > 100, 'off_blocks' => $moving, 'landing_at' => $landingAt] + $stand;
    }

    private static function verticalRate(float $altitude, int $stamp, array $previous): ?float
    {
        $elapsed = $stamp - ($previous['stamp'] ?? 0);
        return isset($previous['altitude']) && $elapsed >= 20 && $elapsed <= 180
            ? 60 * ($altitude - $previous['altitude']) / $elapsed : null;
    }
}
