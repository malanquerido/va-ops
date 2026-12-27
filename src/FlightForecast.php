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

    /** First observed pushback or taxi, even if the aircraft has since stopped. */
    public static function offBlocksAt(array $flight): ?int
    {
        $network = $flight['vatsim']['sample']['off_blocks_at'] ?? $flight['ivao']['sample']['off_blocks_at'] ?? null;
        $leg = $flight['vamsys']['off_blocks_at'] ?? null;
        return $network === null || $leg === null ? ($network ?? $leg) : min($network, $leg);
    }

    /** @return array{label: string, value: string}|null */
    public static function departure(array $flight): ?array
    {
        $leg = $flight['vamsys'] ?? [];
        $network = $flight['vatsim'] ?? $flight['ivao'] ?? [];
        $sample = $network['sample'] ?? [];
        $observed = self::offBlocksAt($flight);
        $moving = $observed !== null || isset($leg['atd']) || !empty($sample['off_blocks'])
            || FlightPhase::taxiOut($leg['phase'] ?? null) || FlightPhase::taxiOut($sample['phase'] ?? null);
        $taxiing = $moving && empty($leg['airborne']) && empty($sample['airborne']) && !isset($sample['takeoff_at']);
        if ($taxiing && isset($flight['vatsim']['ctot'])) {
            return ['label' => 'CTOT', 'value' => $network['ctot']];
        }
        if (isset($leg['atd']) && $observed === null) {
            return ['label' => 'ATD', 'value' => $leg['atd']];
        }
        if ($observed !== null) {
            return ['label' => 'AOBT', 'value' => gmdate('Hi', $observed) . 'Z'];
        }
        // A flight first seen airborne has no observed gate time. Do not revive the filed delay.
        if ($moving || !empty($leg['airborne']) || !empty($sample['airborne'])) {
            return null;
        }
        $tobt = $flight['vatsim']['tobt'] ?? null;
        $tsat = $flight['vatsim']['tsat'] ?? null;
        $eobt = $network['eobt'] ?? $leg['eobt'] ?? null;
        $off = $tobt ?? $eobt ?? $leg['std'] ?? null;
        // Start-up approval can constrain readiness, but cannot make the aircraft ready earlier.
        if ($tsat !== null && ($off === null || FlightPhase::scheduleDifference($off, $tsat) > 0)) {
            return ['label' => 'TSAT', 'value' => $tsat];
        }
        return $off === null ? null : ['label' => $tobt !== null ? 'TOBT' : ($eobt !== null ? 'EOBT' : 'STD'), 'value' => $off];
    }

    private static function taxiOut(array $flight): ?int
    {
        return $flight['vamsys']['taxi_out'] ?? $flight['vatsim']['taxi_out'] ?? $flight['ivao']['taxi_out'] ?? null;
    }

    public static function shift(string $clock, int $minutes): string
    {
        return gmdate('Hi', 3600 * (int) substr($clock, 0, 2) + 60 * ((int) substr($clock, 2, 2) + $minutes)) . 'Z';
    }

    public static function departureDelay(?string $std, ?array $departure, ?int $taxiOut): ?int
    {
        $runway = in_array($departure['label'] ?? '', ['CTOT', 'ATOT'], true);
        if ($runway && ($std === null || $taxiOut === null)) {
            return null;
        }
        $planned = $runway ? self::shift($std, $taxiOut) : $std;
        return FlightPhase::scheduleDifference($planned, $departure['value'] ?? null);
    }

    public static function takeoff(array $flight): ?string
    {
        $departure = self::departure($flight);
        if (($departure['label'] ?? '') === 'CTOT') {
            return $departure['value'];
        }
        $off = $departure['value'] ?? $flight['vamsys']['std'] ?? null;
        $taxiOut = self::taxiOut($flight);
        $target = $off === null || $taxiOut === null ? null : self::shift($off, $taxiOut);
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
        if (!empty($leg['landed']) || isset($leg['landing_at']) || isset($sample['landing_at']) || isset($flight['sayintentions']['sample']['landing_at'])) {
            return null;
        }
        $airborne = !empty($leg['airborne']) || !empty($sample['airborne']);
        $phase = strtolower($leg['phase'] ?? '');
        $initial = $phase === '' || $phase === 'airborne' || !empty($leg['booking_only'])
            ? self::initialClimb($sample['phase'] ?? null, max($sample['cruise_count'] ?? 0, $leg['cruise_count'] ?? 0))
            : self::initialClimb($phase, $leg['cruise_count'] ?? 0);
        $taxi = $leg['taxi_in'] ?? $network['taxi_in'] ?? null;
        if ($taxi === null) {
            // Older cached rows lack taxi times. Wait for the worker to refresh them.
            return null;
        }
        $sta = $leg['sta'] ?? null;
        if ($airborne && !$initial) {
            $landing = $leg['eldt_at'] ?? $sample['eta'] ?? null;
            if ($landing !== null) {
                $at = $landing + 60 * $taxi;
                return ['value' => gmdate('Hi', $at) . 'Z', 'at' => $at, 'eldt' => gmdate('Hi', $landing) . 'Z',
                    'source' => isset($leg['eldt_at']) ? 'vAMSYS' : $source,
                    'gate_calc' => "ELDT + $taxi min taxi-in",
                    'landing_calc' => (isset($leg['eldt_at']) ? 'Remaining route' : 'Direct distance') . ' / GS + approach profile'];
            }
        }
        if (isset($leg['eta']) && (($airborne && !$initial) || $sta === null)) {
            return ['value' => $leg['eta'], 'at' => $leg['eta_at'] ?? null, 'eldt' => self::shift($leg['eta'], -$taxi),
                'landing_calc' => "Reported gate ETA - $taxi min taxi-in", 'source' => 'vAMSYS'];
        }
        if ($sta !== null) {
            $departure = self::departure($flight);
            $std = $leg['std'] ?? (!empty($leg['booking_only']) ? ($leg['eobt'] ?? null) : null);
            $takeoff = $leg['takeoff_at'] ?? $sample['takeoff_at'] ?? null;
            if ($takeoff !== null) {
                $departure = ['label' => 'ATOT', 'value' => gmdate('Hi', $takeoff) . 'Z'];
            } elseif (!$airborne && isset($network['ctot']) && self::takeoff($flight) === $network['ctot']) {
                $departure = ['label' => 'CTOT', 'value' => $network['ctot']];
            }
            $delay = self::departureDelay($std, $departure, self::taxiOut($flight));
            $label = $delay === null ? null : $departure['label'];
            $origin = match ($label) {
                null, 'ATD', 'STD' => 'vAMSYS',
                'ATOT' => $leg['takeoff_source'] ?? $source,
                'AOBT' => $leg['off_source'] ?? (($sample['off_blocks_at'] ?? null) === self::offBlocksAt($flight) ? $source : 'vAMSYS'),
                'EOBT' => isset($network['eobt']) ? $source : 'vAMSYS',
                'CTOT', 'TSAT', 'TOBT' => 'vIFF',
                default => $source,
            };
            $minutes = $delay ?? 0;
            $gate = match ($label) {
                null, 'STD' => 'STA',
                'CTOT', 'ATOT' => "STA + $label - (STD + " . self::taxiOut($flight) . ' min taxi-out)',
                default => "STA + $label - STD",
            };
            return ['value' => self::shift($sta, $minutes), 'eldt' => self::shift($sta, $minutes - $taxi),
                'gate_calc' => $gate, 'landing_calc' => "$gate - $taxi min taxi-in",
                'at' => isset($leg['sta_at']) ? $leg['sta_at'] + 60 * $minutes : null, 'source' => $origin];
        }
        if (isset($network['filed_eta']) && empty($leg['original_arrival'])) {
            // The feed supplies EOBT and airborne duration, so include taxi-out before take-off.
            $start = isset($sample['takeoff_at']) ? gmdate('Hi', $sample['takeoff_at']) . 'Z' : self::takeoff($flight);
            $minutes = FlightPhase::scheduleDifference($network['eobt'] ?? null, $start) ?? 0;
            $landing = self::shift($network['filed_eta'], $minutes);
            return ['value' => self::shift($landing, $taxi), 'at' => null, 'eldt' => $landing,
                'gate_calc' => "ELDT + $taxi min taxi-in", 'landing_calc' => 'Filed duration from take-off',
                'source' => $source];
        }
        return null;
    }
}
