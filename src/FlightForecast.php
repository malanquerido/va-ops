<?php

declare(strict_types=1);

namespace VaAcars;

final class FlightForecast
{
    /** Keep a confirmed cruise through step climbs, but restart an interrupted initial count. */
    public static function cruiseCount(?string $phase, array $prior, int $stamp): int
    {
        $count = $prior['cruise_count'] ?? 0;
        if ($count === 3 || ($prior['stamp'] ?? null) === $stamp) {
            return $count;
        }
        return in_array(strtolower($phase ?? ''), ['cruising', 'cruise'], true) ? $count + 1 : 0;
    }

    public static function initialClimb(?string $phase, int $count): bool
    {
        return $count < 3 && in_array(strtolower($phase ?? ''), ['departing', 'takeoff', 'taking off', 'take off',
            'climb', 'climbing', 'cruise', 'cruising'], true);
    }

    /** @return array{label: string, value: string}|null */
    public static function departure(array $flight): ?array
    {
        $leg = $flight['vamsys'] ?? [];
        if (isset($leg['atd'])) {
            return ['label' => 'ATD', 'value' => $leg['atd']];
        }
        $network = $flight['vatsim'] ?? $flight['ivao'] ?? [];
        $tobt = $flight['vatsim']['tobt'] ?? null;
        $tsat = $flight['vatsim']['tsat'] ?? null;
        $off = $tobt ?? $network['eobt'] ?? $leg['eobt'] ?? null;
        // Start-up approval can constrain readiness, but cannot make the aircraft ready earlier.
        if ($tsat !== null && ($off === null || FlightPhase::scheduleDifference($off, $tsat) > 0)) {
            return ['label' => 'TSAT', 'value' => $tsat];
        }
        return $off === null ? null : ['label' => $tobt !== null ? 'TOBT' : 'EOBT', 'value' => $off];
    }

    private const TAXI_OUT = 15;

    private static function shift(string $clock, int $minutes): string
    {
        return gmdate('Hi', 3600 * (int) substr($clock, 0, 2) + 60 * ((int) substr($clock, 2, 2) + $minutes)) . 'Z';
    }

    public static function takeoff(array $flight): ?string
    {
        $off = self::departure($flight)['value'] ?? $flight['vamsys']['std'] ?? null;
        $target = $off === null ? null : self::shift($off, self::TAXI_OUT);
        $slot = $flight['vatsim']['ctot'] ?? null;
        return $slot !== null && ($target === null || FlightPhase::scheduleDifference($target, $slot) > 0) ? $slot : $target;
    }

    /** value and at always refer to the gate. ARRINFO uses eldt instead. */
    public static function arrival(array $flight): ?array
    {
        $leg = $flight['vamsys'] ?? [];
        $network = $flight['vatsim'] ?? $flight['ivao'] ?? [];
        if (isset($network['arrival'], $leg['arrival']) && $network['arrival'] !== $leg['arrival']) {
            $network = [];
            unset($flight['vatsim'], $flight['ivao']);
        }
        $source = isset($flight['vatsim']) ? 'VATSIM' : 'IVAO';
        $sample = $network['sample'] ?? [];
        if (!empty($leg['landed']) || isset($sample['landing_at']) || isset($flight['sayintentions']['sample']['landing_at'])) {
            return null;
        }
        $airborne = !empty($leg['airborne']) || !empty($sample['airborne']);
        $phase = strtolower($leg['phase'] ?? '');
        $initial = $phase === '' || $phase === 'airborne' || !empty($leg['booking_only'])
            ? self::initialClimb($sample['phase'] ?? null, max($sample['cruise_count'] ?? 0, $leg['cruise_count'] ?? 0))
            : self::initialClimb($phase, $leg['cruise_count'] ?? 0);
        $taxi = $leg['taxi_in'] ?? $network['taxi_in'] ?? 8;
        $sta = $leg['sta'] ?? null;
        if ($airborne && !$initial) {
            $landing = $leg['eldt_at'] ?? $sample['eta'] ?? null;
            if ($landing !== null) {
                $at = $landing + 60 * $taxi;
                return ['value' => gmdate('Hi', $at) . 'Z', 'at' => $at, 'eldt' => gmdate('Hi', $landing) . 'Z',
                    'source' => isset($leg['eldt_at']) ? 'vAMSYS' : $source,
                    'basis' => (isset($leg['eldt_at']) ? 'Remaining distance' : 'Direct distance') . ' and groundspeed'];
            }
        }
        if (isset($leg['eta']) && (($airborne && !$initial) || $sta === null)) {
            return ['value' => $leg['eta'], 'at' => $leg['eta_at'] ?? null, 'eldt' => self::shift($leg['eta'], -$taxi),
                'basis' => 'Reported ETA', 'source' => 'vAMSYS'];
        }
        if ($sta !== null) {
            $departure = self::departure($flight);
            $std = $leg['std'] ?? (!empty($leg['booking_only']) ? ($leg['eobt'] ?? null) : null);
            $delay = FlightPhase::scheduleDifference($std, $departure['value'] ?? null);
            $basis = $delay === null ? 'STA' : 'STA adjusted by ' . $departure['label'] . ' vs STD';
            $origin = isset($network['eobt']) || isset($network['tobt']) || isset($network['tsat']) ? $source : 'vAMSYS';
            if (isset($leg['atd']) || $delay === null) {
                $origin = 'vAMSYS';
            }
            if ($std !== null && isset($sample['takeoff_at'])) {
                $delay = FlightPhase::scheduleDifference(self::shift($std, self::TAXI_OUT), gmdate('Hi', $sample['takeoff_at']) . 'Z');
                $basis = 'STA adjusted by observed take-off vs planned take-off';
                $origin = $source;
            } elseif (!$airborne && $std !== null && isset($network['ctot']) && self::takeoff($flight) === $network['ctot']) {
                $delay = FlightPhase::scheduleDifference(self::shift($std, self::TAXI_OUT), $network['ctot']);
                $basis = 'STA adjusted by CTOT vs planned take-off';
                $origin = 'VATSIM';
            }
            $minutes = $delay ?? 0;
            return ['value' => self::shift($sta, $minutes), 'eldt' => self::shift($sta, $minutes - $taxi),
                'at' => isset($leg['sta_at']) ? $leg['sta_at'] + 60 * $minutes : null, 'basis' => $basis, 'source' => $origin];
        }
        if (isset($network['filed_eta'])) {
            // The feed supplies EOBT and airborne duration, so include taxi-out before take-off.
            $start = isset($sample['takeoff_at']) ? gmdate('Hi', $sample['takeoff_at']) . 'Z' : self::takeoff($flight);
            $minutes = FlightPhase::scheduleDifference($network['eobt'] ?? null, $start) ?? 0;
            $landing = self::shift($network['filed_eta'], $minutes);
            return ['value' => self::shift($landing, $taxi), 'at' => null, 'eldt' => $landing,
                'basis' => 'Filed flight plan', 'source' => $source];
        }
        return null;
    }
}
