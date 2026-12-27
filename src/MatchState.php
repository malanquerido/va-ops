<?php

declare(strict_types=1);

namespace VaAcars;

final class MatchState
{
    /** A repeated feed timestamp cannot supply another observation. */
    public static function observe(array $previous, string $mode, int $stamp, int $now): array
    {
        $state = $previous['fixes'] ?? [];
        if (($state['mode'] ?? null) !== $mode || $stamp < $state['stamp']
            || $stamp - $state['stamp'] > FlightMatching::MAX_TRACK_AGE) {
            $state = ['first' => $now, 'first_stamp' => $stamp, 'stamp' => $stamp, 'hits' => 1, 'mode' => $mode];
        } elseif ($stamp > $state['stamp']) {
            $state['stamp'] = $stamp;
            $state['hits']++;
        } else {
            return $state;
        }
        $elapsed = $now - $state['first'];
        $state['ready'] = match ($mode) {
            'provisional' => false,
            'check', 'taxi' => $state['hits'] >= 2 && $elapsed >= 60 && $stamp - $state['first_stamp'] >= 60,
            'airborne' => $state['hits'] >= 3 && $elapsed >= 120 && $stamp - $state['first_stamp'] >= 120,
            default => true,
        };
        return $state;
    }

    /** Informational only. Missing fixes never clear or create a warning. */
    public static function drift(array $previous, array $leg, array $track, int $now): array
    {
        $state = $previous['drift'] ?? [];
        if (!MatchRules::airborne($leg) || !MatchRules::airborne($track)) {
            return [];
        }
        if (!is_numeric($leg['position'][0] ?? null) || !is_numeric($leg['position'][1] ?? null)
            || !is_numeric($track['position'][0] ?? null) || !is_numeric($track['position'][1] ?? null)
            || $track['stamp'] <= ($state['stamp'] ?? 0)) {
            return $state;
        }
        if (FlightPhase::withinMetres($leg['position'], $track['position'], MatchRules::AIR)) {
            return ['stamp' => $track['stamp']];
        }
        $state['first'] ??= $now;
        $state['stamp'] = $track['stamp'];
        $state['misses'] = min(3, ($state['misses'] ?? 0) + 1);
        $state['warning'] = $state['misses'] === 3 && $now - $state['first'] >= 120;
        return $state;
    }
}
