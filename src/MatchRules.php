<?php

declare(strict_types=1);

namespace VaAcars;

/** Only new live associations. Continuity and crew identity are checked separately. */
final class MatchRules
{
    public const STAND = 11.2;
    public const SI_STAND = 25;
    public const AIR = 10 * 1852;
    private const VARIANTS = ['A19N' => 'A319', 'A20N' => 'A320', 'A21N' => 'A321', 'B38M' => 'B738', 'B39M' => 'B739'];

    public static function networks(string $network, array $sources): array
    {
        $atc = ['vatsim', 'ivao'];
        $selected = strtolower($network);
        if (in_array($selected, $atc, true)) {
            return [$selected];
        }
        foreach ($atc as $source) {
            if (($sources[$source] ?? true) === false) {
                return [];
            }
        }
        return $atc;
    }

    public static function compatible(array $a, array $b): bool
    {
        $x = strtoupper(trim((string) ($a['aircraft'] ?? '')));
        $y = strtoupper(trim((string) ($b['aircraft'] ?? '')));
        return $x !== '' && $x !== 'ZZZZ' && (self::VARIANTS[$x] ?? $x) === (self::VARIANTS[$y] ?? $y);
    }

    public static function airborne(array $row): bool
    {
        return $row['airborne'] ?? $row['sample']['airborne'] ?? false;
    }

    public static function parked(array $row): bool
    {
        return !empty($row['parked']) && empty($row['sample']['off_blocks']) && empty($row['session_moved'])
            && !self::airborne($row) && empty($row['landed']) && !isset($row['sample']['landing_at'])
            && !isset($row['off_blocks_at']) && !isset($row['atd']);
    }

    /** Return the observation rule, or null when the two feeds disagree. */
    public static function candidate(array $a, array $b, bool $sameCall, bool $si = false): ?string
    {
        if (!empty($a['landed']) || isset($a['sample']['landing_at']) || isset($b['sample']['landing_at'])) {
            return null;
        }
        $wind = $si && isset($b['sample']['stand_since']) && empty($b['sample']['off_blocks']);
        $stand = self::parked($a) && (self::parked($b) || $wind);
        if (!$si && empty($b['departure']) && empty($b['arrival'])) {
            return $stand && $sameCall && FlightPhase::withinMetres($a['position'], $b['position'], self::STAND)
                ? 'provisional' : null;
        }
        if (empty($a['departure']) || $a['departure'] === 'ZZZZ' || $a['departure'] !== ($b['departure'] ?? null)
            || empty($a['aircraft']) || empty($b['aircraft']) || $a['aircraft'] === 'ZZZZ' || $b['aircraft'] === 'ZZZZ') {
            return null;
        }
        $type = self::compatible($a, $b);
        if (self::airborne($a) || self::airborne($b)) {
            return self::airborne($a) && self::airborne($b) && $sameCall && $type
                && empty($a['on_ground']) && empty($b['on_ground']) && empty($b['sample']['ground_at_destination'])
                && FlightPhase::withinMetres($a['position'], $b['position'], self::AIR) ? 'airborne' : null;
        }
        if (empty($a['arrival']) || $a['arrival'] === 'ZZZZ'
            || ((!$si || !empty($b['arrival'])) && $a['arrival'] !== ($b['arrival'] ?? null))) {
            return null;
        }
        if ($stand) {
            if ((!$sameCall && !$type) || !FlightPhase::withinMetres($a['position'], $b['position'], $si ? self::SI_STAND : self::STAND)) {
                return null;
            }
            return $sameCall && $type && (!$wind || self::parked($b)) ? 'exact' : 'check';
        }
        if (!$sameCall || !$type || !($a['parked'] || !empty($a['on_ground']) || FlightPhase::taxiOut($a['phase'] ?? null))
            || !($b['departure_ground'] ?? $b['on_ground'] ?? $b['parked'])) {
            return null;
        }
        $push = FlightPhase::pushback($a['phase'] ?? $a['sample']['phase'] ?? null);
        return FlightPhase::withinMetres($a['position'], $b['position'], $push ? 100 : 250) ? 'taxi' : null;
    }
}
