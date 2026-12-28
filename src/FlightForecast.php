<?php

declare(strict_types=1);

namespace VaAcars;

final class FlightForecast
{
    private const OPS_DEVIATION_MIN = 5;
    public const FLIGHT_WATCH_DELAY_MIN = 15;
    private const WIDGET_ON_TIME_MAX_MIN = 15;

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

    private static function vamsysOffBlocksAt(array $leg): ?int
    {
        return $leg['vamsys_off_blocks_at'] ?? (($leg['off_source'] ?? 'vAMSYS') === 'vAMSYS' ? ($leg['off_blocks_at'] ?? null) : null);
    }

    /** Use ATC movement as a fallback when Pegasus has no conflicting preflight phase. */
    public static function offBlocksAt(array $flight): ?int
    {
        $leg = $flight['vamsys'] ?? [];
        $pegasus = self::vamsysOffBlocksAt($leg);
        if ($pegasus !== null || FlightPhase::beforeOffBlocks($leg['phase'] ?? null)) {
            return $pegasus;
        }
        $network = $flight['vatsim']['sample']['off_blocks_at'] ?? $flight['ivao']['sample']['off_blocks_at'] ?? null;
        $saved = $leg['off_blocks_at'] ?? null;
        return $network === null || $saved === null ? ($network ?? $saved) : min($network, $saved);
    }

    public static function actualDeparture(array $flight): ?array
    {
        $atd = $flight['vamsys']['atd'] ?? null;
        if ($atd !== null) {
            return ['label' => 'ATD', 'value' => $atd];
        }
        $off = self::offBlocksAt($flight);
        return $off === null ? null : ['label' => 'AOBT', 'value' => gmdate('Hi\Z', $off)];
    }

    public static function leftStand(array $flight, bool $hasActualDeparture): bool
    {
        $phase = $flight['vamsys']['phase'] ?? null;
        $sample = $flight['vatsim']['sample'] ?? $flight['ivao']['sample'] ?? [];
        return $hasActualDeparture || FlightPhase::taxiOut($phase) || (!FlightPhase::beforeOffBlocks($phase)
            && (!empty($sample['off_blocks']) || !empty($flight['sayintentions']['sample']['off_blocks'])
                || FlightPhase::taxiOut($sample['phase'] ?? null)));
    }

    public static function source(array $flight, ?string $label, bool $forForecast = false): string
    {
        $leg = $flight['vamsys'] ?? [];
        $live = $flight['vatsim'] ?? $flight['ivao'] ?? [];
        $network = isset($flight['vatsim']) ? 'VATSIM' : 'IVAO';
        if ($label === 'AOBT') {
            if (self::vamsysOffBlocksAt($leg) !== null) {
                return 'vAMSYS';
            }
            if ($forForecast && isset($leg['off_source'])) {
                return $leg['off_source'];
            }
            // The displayed observation prefers a matching live fix.
            return isset($live['sample']['off_blocks_at']) && $live['sample']['off_blocks_at'] === self::offBlocksAt($flight)
                ? $network : ($leg['off_source'] ?? 'vAMSYS');
        }
        return match ($label) {
            'CTOT', 'TSAT', 'TOBT' => 'vIFF',
            'EOBT' => isset($live['eobt']) ? $network : 'vAMSYS',
            'ATOT' => $leg['takeoff_source'] ?? $network,
            default => 'vAMSYS',
        };
    }

    private static function later(?string $base, ?string $constraint): bool
    {
        return $constraint !== null && ($base === null || FlightPhase::scheduleDifference($base, $constraint) > 0);
    }

    /** @return array{label: string, value: string}|null */
    public static function departure(array $flight): ?array
    {
        $leg = $flight['vamsys'] ?? [];
        $network = $flight['vatsim'] ?? $flight['ivao'] ?? [];
        $sample = $network['sample'] ?? [];
        $actual = self::actualDeparture($flight);
        $moving = self::leftStand($flight, $actual !== null);
        $taxiing = $moving && empty($leg['airborne']) && empty($sample['airborne']) && !isset($sample['takeoff_at']);
        if ($taxiing && isset($flight['vatsim']['ctot'])) {
            return ['label' => 'CTOT', 'value' => $network['ctot']];
        }
        // A flight first seen airborne has no observed gate time. Do not revive the filed delay.
        if ($moving || !empty($leg['airborne']) || !empty($sample['airborne'])) {
            return $actual;
        }
        $tobt = $flight['vatsim']['tobt'] ?? null;
        $tsat = $flight['vatsim']['tsat'] ?? null;
        $eobt = $network['eobt'] ?? $leg['eobt'] ?? null;
        $off = $tobt ?? $eobt ?? $leg['std'] ?? null;
        // Start-up approval can constrain readiness, but cannot make the aircraft ready earlier.
        if (self::later($off, $tsat)) {
            return ['label' => 'TSAT', 'value' => $tsat];
        }
        return $off === null ? null : ['label' => $tobt !== null ? 'TOBT' : ($eobt !== null ? 'EOBT' : 'STD'), 'value' => $off];
    }

    private static function taxiOut(array $flight): ?int
    {
        return $flight['vamsys']['taxi_out'] ?? $flight['vatsim']['taxi_out'] ?? $flight['ivao']['taxi_out'] ?? null;
    }

    /** Gate clocks use the slot minus taxi-out. A slot never advances readiness. */
    public static function gateDeparture(?string $ready, ?string $slot, ?int $out): ?string
    {
        $gate = $slot !== null && $out !== null ? self::shift($slot, -$out) : null;
        return self::later($ready, $gate) ? $gate : $ready;
    }

    public static function shift(string $clock, int $minutes): string
    {
        return gmdate('Hi', 3600 * (int) substr($clock, 0, 2) + 60 * ((int) substr($clock, 2, 2) + $minutes)) . 'Z';
    }

    public static function delay(array $leg, ?array $timing, bool $bookingFallback = false): ?int
    {
        $label = $timing['label'] ?? null;
        if ($label === 'STA') {
            return null;
        }
        $scheduled = $leg[in_array($label, ['ETA', 'ATA'], true) ? 'sta' : 'std']
            ?? ($bookingFallback && !empty($leg['booking_only']) ? ($leg['eobt'] ?? null) : null);
        if (in_array($label, ['CTOT', 'ATOT'], true)) {
            if ($scheduled === null || !isset($leg['taxi_out'])) {
                return null;
            }
            $scheduled = self::shift($scheduled, $leg['taxi_out']);
        }
        return FlightPhase::scheduleDifference($scheduled, $timing['value'] ?? null);
    }

    /** Keep missing schedules distinct from flights inside the OPS on-time window. */
    public static function opsDeviation(array $leg, ?array $clock): ?int
    {
        $minutes = self::delay($leg, $clock);
        return $minutes !== null && abs($minutes) < self::OPS_DEVIATION_MIN ? 0 : $minutes;
    }

    public static function widgetDelay(array $leg, array $clock): ?int
    {
        $minutes = self::delay($leg, $clock);
        return $minutes > self::WIDGET_ON_TIME_MAX_MIN ? $minutes : null;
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
        return self::later($target, $slot) ? $slot : $target;
    }

    public static function nearestUtcClock(?string $utc, int $now): ?int
    {
        if ($utc === null || !preg_match('/^([01]\d|2[0-3])([0-5]\d)Z$/D', $utc, $parts)) {
            return null;
        }
        $seconds = (int) $parts[1] * 3600 + (int) $parts[2] * 60;
        return $now + (($seconds - $now % 86400 + 129600) % 86400) - 43200;
    }

    public static function nextLegDeparture(Flight $flight, int $now): ?int
    {
        $forecast = self::arrival($flight->row);
        $inBlock = $forecast['at'] ?? self::nearestUtcClock($forecast['value'] ?? null, $now);
        return $inBlock === null || $inBlock < $now - 59 || $inBlock > $now + 86400
            ? null : intdiv($inBlock, 60) * 60 + 45 * 60;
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
                    'landing_calc' => (isset($leg['eldt_at']) && empty($leg['original_arrival']) ? 'Remaining route' : 'Direct distance') . ' / GS + approach profile'];
            }
        }
        if (isset($leg['eta']) && (($airborne && !$initial) || $sta === null)) {
            return ['value' => $leg['eta'], 'at' => $leg['eta_at'] ?? null, 'eldt' => self::shift($leg['eta'], -$taxi),
                'landing_calc' => "Reported gate ETA - $taxi min taxi-in", 'source' => 'vAMSYS'];
        }
        if ($sta !== null) {
            $leg['taxi_out'] = self::taxiOut($flight);
            $takeoff = $leg['takeoff_at'] ?? $sample['takeoff_at'] ?? null;
            if ($takeoff !== null) {
                $departure = ['label' => 'ATOT', 'value' => gmdate('Hi', $takeoff) . 'Z'];
            } elseif (!$airborne && isset($network['ctot']) && self::takeoff($flight) === $network['ctot']) {
                $departure = ['label' => 'CTOT', 'value' => $network['ctot']];
            } else {
                $departure = self::departure($flight);
            }
            $delay = self::delay($leg, $departure, bookingFallback: true);
            $label = $delay === null ? null : $departure['label'];
            $minutes = $delay ?? 0;
            $gate = match ($label) {
                null, 'STD' => 'STA',
                'CTOT', 'ATOT' => "STA + $label - (STD + " . $leg['taxi_out'] . ' min taxi-out)',
                default => "STA + $label - STD",
            };
            return ['value' => self::shift($sta, $minutes), 'eldt' => self::shift($sta, $minutes - $taxi),
                'gate_calc' => $gate, 'landing_calc' => "$gate - $taxi min taxi-in",
                'at' => isset($leg['sta_at']) ? $leg['sta_at'] + 60 * $minutes : null, 'source' => self::source($flight, $label, forForecast: true)];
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
