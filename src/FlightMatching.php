<?php

declare(strict_types=1);

namespace VaAcars;

final class FlightMatching
{
    public const RECONNECT_SECONDS = 86400;

    private const MAX_TRACK_AGE = 180;
    private const RELINK_METRES = 10 * 1852;
    private const STAND_METRES = 11.2;
    private const SI_STAND_METRES = 25;
    private const PUSHBACK_METRES = 100;
    private const TAXI_METRES = 250;
    // A band must be wider than the ATC stand radius so adjacent bands cover every candidate.
    private const BANDS_PER_DEGREE = 9000;

    public static function crews(array &$bookings, array $previous, int $now): array
    {
        $groups = $pairs = [];
        ksort($bookings, SORT_NATURAL);
        foreach ($bookings as $id => $b) {
            $reg = self::registration($b);
            if ($reg !== '' && self::route($b) !== null) {
                $groups[self::route($b) . ':' . $reg][] = $id;
            }
        }
        foreach ($groups as $ids) {
            if (count($ids) !== 2) {
                continue;
            }
            [$id, $other] = $ids;
            $a = $bookings[$id];
            $b = $bookings[$other];
            if (!empty($a['username']) && $a['username'] === ($b['username'] ?? null)) {
                continue;
            }
            $old = $previous[$id] ?? [];
            $same = ($old['other'] ?? null) === $other && ($old['route'] ?? '') === self::route($a)
                && ($old['reg'] ?? '') === self::registration($a);
            $confirmed = $same && $old['confirmed'];
            if (!$confirmed && (!self::atStand($a) || !self::atStand($b)
                || !FlightPhase::withinMetres($a['position'], $b['position'], self::STAND_METRES))) {
                continue;
            }
            $confirmed = $confirmed || ($same && $now > $old['stamp'] && $now - $old['stamp'] <= self::MAX_TRACK_AGE);
            $pairs[$id] = ['other' => $other, 'stamp' => $now, 'confirmed' => $confirmed,
                'reg' => self::registration($a), 'route' => self::route($a)];
            if ($confirmed) {
                $bookings[$id]['crew'] = array_intersect_key($b, array_flip(['username', 'name', 'callsign', 'session']));
                if (!in_array($a['network'], ['VATSIM', 'IVAO'], true)) {
                    $bookings[$id]['network'] = $b['network'];
                }
                unset($bookings[$other]);
            }
        }
        return $pairs;
    }

    private static function registration(array $row): string
    {
        return strtoupper(str_replace('-', '', (string) ($row['registration'] ?? '')));
    }

    public static function correlate(array $bookings, array $tracks, array $previous, int $now,
        array $previousLegs = [], array $sources = []): array
    {
        // Index only fresh tracks. Collect both directions of every claim before committing a pair.
        $matches = $index = $options = $claims = [];
        foreach (['vatsim', 'ivao'] as $source) {
            foreach ($tracks[$source] ?? [] as $key => $track) {
                if (!self::fresh($track, $now)) {
                    continue;
                }
                $index[$source]['call'][ActiveFlights::callsign($key)] = $key;
                if (isset($track['pilot_id'])) {
                    $index[$source]['pilot'][$track['pilot_id']][] = $key;
                }
                if ($track['parked'] && !empty($track['departure']) && is_numeric($track['position'][0] ?? null)) {
                    $band = (int) floor($track['position'][0] * self::BANDS_PER_DEGREE);
                    $index[$source]['origin'][$track['departure']][$band][] = $key;
                }
            }
        }
        foreach ($bookings as $id => $b) {
            $source = strtolower($b['network']);
            foreach (['vatsim', 'ivao'] as $prior) {
                if (!empty(self::prior($previous[$prior][$id] ?? [], $b, $now)['confirmed'])) {
                    $source = $prior;
                }
            }
            if (!in_array($source, ['vatsim', 'ivao'], true)) {
                continue;
            }
            $old = self::prior($previous[$source][$id] ?? [], $b, $now);
            $known = !empty($old['confirmed']);
            $call = $b['callsign'];
            $keys = [];
            if ($known) {
                $keys = $index[$source]['pilot'][$old['pilot_id'] ?? ''] ?? [];
            } elseif ($b['parked'] && is_numeric($b['position'][0] ?? null)) {
                $band = (int) floor($b['position'][0] * self::BANDS_PER_DEGREE);
                $bands = $index[$source]['origin'][$b['departure']] ?? [];
                $keys = array_merge($bands[$band - 1] ?? [], $bands[$band] ?? [], $bands[$band + 1] ?? []);
            }
            foreach ([$call, $b['crew']['callsign'] ?? '', ActiveFlights::callsign($old['key'] ?? '')] as $alias) {
                if (isset($index[$source]['call'][$alias])) {
                    $keys[] = $index[$source]['call'][$alias];
                }
            }
            foreach (array_unique($keys) as $key) {
                $t = $tracks[$source][$key];
                $live = ActiveFlights::callsign($key);
                $sameCall = $live === $call || $live === ($b['crew']['callsign'] ?? null);
                $sameType = !empty($b['aircraft']) && $b['aircraft'] === $t['aircraft'];
                $sameSession = ($old['session'] ?? '') === $t['session'] && $old['key'] === $key;
                $pilot = isset($old['pilot_id']) && $old['pilot_id'] === ($t['pilot_id'] ?? null);
                $continuity = $pilot || ($sameSession && !isset($old['pilot_id']));
                $planless = empty($t['departure']) && empty($t['arrival']);
                $sameRoute = !empty($b['departure']) && $b['departure'] === $t['departure']
                    && !empty($b['arrival']) && ($b['arrival'] === $t['arrival'] || $t['arrival'] === 'ZZZZ');
                if ($known) {
                    $handover = isset($b['crew']) && $key === $old['key'] && $sameRoute && $sameType
                        && FlightPhase::withinMetres($b['position'], $t['position'], self::RELINK_METRES);
                    if ((!$continuity && !$handover) || (!empty($b['landed']) && !$sameSession)
                        || (!$planless && ($t['departure'] !== $b['departure'] || empty($t['arrival'])
                            || (!$sameRoute && empty($b['airborne']) && $t['arrival'] !== ($old['destination'] ?? null))))) {
                        continue;
                    }
                    $mode = $planless ? 'provisional' : 'resume';
                } elseif (!empty($b['airborne']) && empty($old['provisional'])) {
                    // A first airborne link has no prior pilot identity to support exceptions.
                    if (!$sameCall || !$sameType || isset($previousLegs[$source][$live])
                        || isset($index[$source === 'ivao' ? 'vatsim' : 'ivao']['call'][$live])
                        || !self::airbornePair($b, $t)) {
                        continue;
                    }
                    $mode = 'airborne';
                } else {
                    if (isset($previousLegs[$source][$live]) && empty($t['at_origin'])) {
                        continue;
                    }
                    $provisional = $sameSession && $continuity && !empty($old['provisional']) && $sameCall;
                    $stand = self::atStand($b) && self::atStand($t) && ($old['mode'] ?? '') !== 'taxi';
                    $limit = $stand ? self::STAND_METRES : self::movingLimit($b);
                    if (!$provisional && !FlightPhase::withinMetres($b['position'], $t['position'], $limit)) {
                        continue;
                    }
                    if (!$provisional && !$stand) {
                        if (!$sameCall || !$sameType || !self::departureGroundPair($b, $t)) {
                            continue;
                        }
                        $mode = 'taxi';
                    } elseif ($planless && $sameCall) {
                        $mode = 'provisional';
                    } elseif ($sameRoute && self::route($t) && self::route($b) && ($sameType || $sameCall)) {
                        $mode = $sameCall && $sameType ? 'exact' : 'check';
                    } else {
                        continue;
                    }
                }
                $options[$source][$id][$key] = $mode;
                $claims[$source][$key][] = $id;
            }
            if ($known) {
                $hold = array_replace($old, ['ready' => false, 'provisional' => false, 'interrupted' => true]);
                unset($hold['candidate'], $hold['switch']);
                $other = $source === 'ivao' ? 'vatsim' : 'ivao';
                $absent = !isset($options[$source][$id]) && ($sources[$source] ?? false)
                    && empty($index[$source]['pilot'][$old['pilot_id'] ?? ''])
                    && !isset($tracks[$source][$old['key']]) && empty($b['landed']);
                $hold['absent'] = $absent ? ($old['absent'] ?? $now) : null;
                $key = $index[$other]['call'][ActiveFlights::callsign($old['key'])] ?? null;
                $t = $tracks[$other][$key] ?? null;
                if ($absent && $t && self::route($b) !== null && self::route($b) === self::route($t)
                    && FlightPhase::withinMetres($b['position'], $t['position'], self::RELINK_METRES)) {
                    $hold['switch'] = [$t['session'], $t['stamp']];
                    if ($now - $hold['absent'] >= 120 && ($old['switch'][0] ?? null) === $t['session']
                        && $old['switch'][1] < $t['stamp']) {
                        $options[$other][$id][$key] = 'switch';
                        $claims[$other][$key][] = $id;
                    }
                }
                $matches[$source][$id] = $hold;
            }
        }
        foreach ($options as $source => $entries) {
            foreach ($entries as $id => $choices) {
                $b = $bookings[$id];
                $key = array_key_first($choices);
                $mode = $choices[$key];
                $old = self::prior($previous[$source][$id] ?? [], $b, $now);
                $base = ['booked' => $b['callsign'], 'departure' => $b['departure'], 'first' => $now];
                if (count($choices) !== 1 || count($claims[$source][$key]) !== 1) {
                    $matches[$source][$id] ??= $base + ['key' => $b['callsign'], 'session' => '',
                        'confirmed' => false, 'ready' => false, 'candidates' => array_keys($choices)];
                    continue;
                }
                $t = $tracks[$source][$key];
                $repeat = ($old['key'] ?? '') === $key && $old['session'] === $t['session']
                    && empty($old['interrupted']) && ($old['mode'] ?? '') === $mode
                    && ($old['pilot_id'] ?? null) === ($t['pilot_id'] ?? null)
                    && ($old['type'] ?? null) === $t['aircraft'];
                if (in_array($mode, ['taxi', 'airborne'], true) && ($old['destination'] ?? null) !== $b['arrival']) {
                    $repeat = false;
                    $old = [];
                }
                $air = $mode === 'airborne' ? self::airCheck($repeat ? $old : [], $t['stamp'], $now) : null;
                $ready = match ($mode) {
                    'airborne' => $air['ready'],
                    'provisional' => false,
                    'check' => $repeat && $now - $old['first'] >= 30 && $t['stamp'] > $old['first_stamp'],
                    'taxi' => $repeat && $now - $old['first'] >= 60 && $t['stamp'] - $old['first_stamp'] >= 60,
                    default => true,
                };
                if ($mode === 'switch') {
                    unset($matches[$source === 'ivao' ? 'vatsim' : 'ivao'][$id]);
                }
                $m = ['key' => $key, 'session' => $t['session'], 'mode' => $mode, 'type' => $t['aircraft'], 'air_check' => $air,
                    'first' => $repeat ? $old['first'] : $now, 'first_stamp' => $repeat ? $old['first_stamp'] : $t['stamp'],
                    'confirmed' => $ready || !empty($matches[$source][$id]['confirmed']), 'ready' => $ready,
                    'provisional' => $mode === 'provisional', 'pilot_id' => $t['pilot_id'] ?? null,
                    'last_seen' => $ready ? min($now, $t['stamp']) : ($old['last_seen'] ?? null),
                    'next_leg' => !empty($old['next_leg']) || isset($previousLegs[$source][ActiveFlights::callsign($key)])] + $base;
                $matches[$source][$id] = self::destination($m, $old, $b, $t);
            }
        }
        return $matches;
    }

    private static function prior(array $old, array $booking, int $now): array
    {
        $age = $now - ($old['last_seen'] ?? $old['air_check']['stamp'] ?? $old['first'] ?? 0);
        $ttl = !empty($old['confirmed']) ? self::RECONNECT_SECONDS : self::MAX_TRACK_AGE;
        return $age <= $ttl && ($old['departure'] ?? null) === $booking['departure'] ? $old : [];
    }

    private static function destination(array $m, array $old, array $b, array $t): array
    {
        $key = $m['key'];
        if (!empty($old['confirmed']) && $old['key'] !== $key) {
            $m['former'] = ActiveFlights::callsign($old['key']);
        } elseif (isset($old['former'])) {
            $m['former'] = $old['former'];
        }
        $m['destination'] = $old['destination'] ?? $b['arrival'];
        $dest = $t['arrival'];
        if ($dest && $dest !== 'ZZZZ' && $dest !== $m['destination']) {
            if (($old['candidate'] ?? null) === $dest && $t['stamp'] > $old['candidate_stamp'] && empty($old['interrupted'])) {
                $m['destination'] = $dest;
            } else {
                $m['candidate'] = $dest;
                $m['candidate_stamp'] = $t['stamp'];
            }
        }
        $m['pending'] = isset($m['candidate']) || ((empty($dest) || $dest === 'ZZZZ')
            && $m['destination'] !== $b['arrival']);
        return $m;
    }

    public static function scheduledLinks(array $rows, array $tracks, array $live, array $previousLegs, int $now): array
    {
        $claims = array_count_values(array_column($live, 'callsign'));
        foreach ($rows as $row) {
            $callsign = $row['vamsys']['callsign'];
            $claims[$callsign] = ($claims[$callsign] ?? 0) + 1;
        }
        $links = [];
        foreach ($rows as $key => $row) {
            $booking = $row['vamsys'];
            $callsign = $booking['callsign'];
            if ($booking['phase'] !== 'Scheduled' || $claims[$callsign] !== 1
                || $booking['departure'] === null || $booking['arrival'] === null) {
                continue;
            }
            $atc = match ($booking['network']) {
                'VATSIM' => ['vatsim'],
                'IVAO' => ['ivao'],
                default => ['vatsim', 'ivao'],
            };
            $candidates = [];
            foreach ([...$atc, 'sayintentions'] as $source) {
                $networkKey = $source === 'ivao' ? $callsign . ':ivao' : $callsign;
                $track = $tracks[$source][$networkKey] ?? null;
                if (self::canPreviewScheduled($booking, $track, $now, $source)
                    && (!isset($previousLegs[$source][$callsign]) || !empty($track['at_origin']))) {
                    $candidates[$source] = $networkKey;
                }
            }
            if (isset($candidates['vatsim'], $candidates['ivao'])) {
                unset($candidates['vatsim'], $candidates['ivao']);
            }
            if ($candidates !== []) {
                $links[$key] = $candidates;
            }
        }
        return $links;
    }

    public static function arrivedLinks(array $rows, array $tracks, array $previousFlights, array $previousSessions, array $history): array
    {
        foreach ($previousFlights as $flight) {
            $booking = $flight['vamsys'] ?? [];
            $id = $booking['session'] ?? '';
            if ($id === '' || !empty($booking['booking_only'])) {
                continue;
            }
            $bookedNetwork = $booking['network'] ?? '';
            foreach (['vatsim', 'ivao', 'sayintentions'] as $source) {
                $network = $flight[$source] ?? [];
                if (!empty($network['session']) && !empty($network['callsign'])
                    && ($source === 'sayintentions' || !in_array($bookedNetwork, ['VATSIM', 'IVAO'], true) || $bookedNetwork === strtoupper($source))) {
                    $previousSessions[$id][$source] = array_intersect_key($network, [
                        'callsign' => true, 'session' => true, 'aircraft' => true,
                    ]);
                }
            }
        }

        $links = [];
        $sessions = [];
        foreach ($rows as $key => $row) {
            $booking = $row['vamsys'];
            $id = $booking['session'];
            if ($booking['phase'] !== 'Arrived') {
                continue;
            }
            $knownSessions = $previousSessions[$id] ?? [];
            foreach ($history as $source => $bookings) {
                if ($source !== 'sayintentions' && in_array($booking['network'] ?? '', ['VATSIM', 'IVAO'], true)
                    && strtoupper($source) !== $booking['network']) {
                    unset($knownSessions[$source]);
                    continue;
                }
                if (!isset($knownSessions[$source]) && isset($bookings[$id])) {
                    $match = $bookings[$id];
                    $knownSessions[$source] = ['callsign' => ActiveFlights::callsign($match['key']), 'session' => $match['session']];
                }
            }
            if ($knownSessions === []) {
                continue;
            }
            $sessions[$id] = $knownSessions;
            foreach ($knownSessions as $source => $previous) {
                $networkKey = $previous['callsign'] . ($source === 'ivao' ? ':ivao' : '');
                $track = $tracks[$source][$networkKey] ?? null;
                if ($track === null || $track['session'] !== $previous['session']
                    || ($track['departure'] !== null && $booking['departure'] !== null && $track['departure'] !== $booking['departure'])
                    || (!empty($track['arrival']) && $track['arrival'] !== $booking['arrival'])
                    || (!empty($track['aircraft']) && !empty($previous['aircraft']) && $track['aircraft'] !== $previous['aircraft'])) {
                    continue;
                }
                $links[$key][$source] = $networkKey;
            }
        }
        return [$links, $sessions];
    }

    // SI may report the earlier variant of the same size. Never apply this to ATC or crew pairing.
    private static function compatibleTrackerType(array $leg, array $track): bool
    {
        $variants = ['A19N' => 'A319', 'A20N' => 'A320', 'A21N' => 'A321', 'B38M' => 'B738', 'B39M' => 'B739'];
        $a = strtoupper(trim((string) ($leg['aircraft'] ?? '')));
        $b = strtoupper(trim((string) ($track['aircraft'] ?? '')));
        return $a !== '' && ($variants[$a] ?? $a) === ($variants[$b] ?? $b);
    }

    private static function airbornePair(array $leg, array $track): bool
    {
        return empty($leg['landed']) && !empty($track['sample']['airborne']) && empty($track['on_ground'])
            && empty($track['sample']['ground_at_destination']) && !isset($track['sample']['landing_at'])
            && !in_array('ZZZZ', [$leg['departure'], $leg['arrival'], $leg['aircraft']], true)
            && self::route($leg) !== null && self::route($leg) === self::route($track)
            && is_numeric($leg['altitude'] ?? null) && is_numeric($track['altitude'] ?? null)
            && abs($leg['altitude'] - $track['altitude']) <= 1000
            && FlightPhase::withinMetres($leg['position'], $track['position'], self::RELINK_METRES);
    }

    /** Count distinct feed updates, even if the worker polls faster than the feed. */
    private static function airCheck(array $old, int $stamp, int $now): array
    {
        $check = $old['air_check'] ?? null;
        if (!$check || $stamp < $check['stamp'] || $stamp - $check['stamp'] > self::MAX_TRACK_AGE) {
            return ['first' => $now, 'stamp' => $stamp, 'hits' => 1, 'ready' => false];
        }
        if ($stamp > $check['stamp']) {
            $check['stamp'] = $stamp;
            $check['ready'] = ++$check['hits'] >= 3 && $now - $check['first'] >= 120;
        }
        return $check;
    }

    private static function departureGroundPair(array $leg, array $track): bool
    {
        return empty($leg['airborne']) && empty($leg['landed'])
            && ($leg['parked'] || !empty($leg['on_ground']) || FlightPhase::taxiOut($leg['phase'] ?? null))
            && ($track['departure_ground'] ?? $track['on_ground'] ?? $track['parked'])
            && empty($track['sample']['airborne']) && !isset($track['sample']['landing_at'])
            && $leg['arrival'] !== 'ZZZZ' && $leg['departure'] !== 'ZZZZ'
            && self::route($leg) !== null && self::route($leg) === self::route($track);
    }

    /** A taxi stop must not count as a fresh stand observation. */
    private static function atStand(array $row): bool
    {
        return $row['parked'] && empty($row['sample']['off_blocks']) && empty($row['sample']['airborne'])
            && empty($row['airborne']) && empty($row['landed']) && !isset($row['sample']['landing_at'])
            && !isset($row['off_blocks_at']) && !isset($row['atd']);
    }

    private static function movingLimit(array $leg): int
    {
        return FlightPhase::pushback($leg['phase'] ?? $leg['sample']['phase'] ?? null)
            ? self::PUSHBACK_METRES : self::TAXI_METRES;
    }

    private static function trackerNear(array $leg, array $track, bool $atStand): bool
    {
        $airborne = $leg['airborne'] ?? $leg['sample']['airborne'] ?? null;
        $siAirborne = $track['sample']['airborne'] ?? null;
        if (($airborne !== null && $siAirborne !== null && $airborne !== $siAirborne)
            || ($airborne && !empty($track['on_ground'])) || ($siAirborne && !empty($leg['on_ground']))
            || !empty($leg['sample']['landing_at'])) {
            return false;
        }
        $radius = match (true) {
            $atStand => self::SI_STAND_METRES,
            $airborne && $siAirborne => self::RELINK_METRES,
            default => self::movingLimit($leg),
        };
        return FlightPhase::withinMetres($leg['position'], $track['position'], $radius);
    }

    public static function trackers(array $bookings, array $tracks, array $matches, array $previous, int $now): array
    {
        $reserved = $claims = $options = $result = [];
        if (empty($tracks['sayintentions'])) {
            return [];
        }
        foreach (['ivao', 'vatsim'] as $source) {
            foreach ($matches[$source] ?? [] as $id => $m) {
                if ($m['ready']) {
                    $reserved[$source][$m['key']] = true;
                    $bookings[$id]['alias'] = ActiveFlights::callsign($m['key']);
                    $bookings[$id]['diversion'] = $m['destination'];
                }
            }
            foreach ($tracks[$source] ?? [] as $key => $track) {
                if (!isset($reserved[$source][$key]) && self::fresh($track, $now)) {
                    $bookings[$source . ':' . $key . ':' . $track['session']] = $track + ['standalone' => [$source, $key]];
                }
            }
        }
        foreach ($bookings as $id => $b) {
            foreach (array_unique([$b['callsign'], $b['alias'] ?? '', $b['crew']['callsign'] ?? '']) as $key) {
                $t = $tracks['sayintentions'][$key] ?? null;
                if (!$t || !self::fresh($t, $now) || !self::route($b)
                    || $b['departure'] !== $t['departure'] || !self::compatibleTrackerType($b, $t)
                    || (isset($t['arrival']) && !in_array($t['arrival'], [$b['arrival'], $b['diversion'] ?? null], true))) {
                    continue;
                }
                $old = $previous[$id] ?? [];
                $same = ($old['key'] ?? null) === $key && $old['session'] === $t['session']
                    && $old['departure'] === $b['departure']
                    && $now - $old['last_seen'] <= ($old['confirmed'] ? self::RECONNECT_SECONDS : self::MAX_TRACK_AGE);
                $resume = $same && $old['confirmed'] && $old['last_seen'] >= $now - self::RECONNECT_SECONDS;
                $legParked = self::atStand($b);
                $siParked = self::atStand($t);
                $checkingStand = $legParked && !$siParked && isset($t['sample']['stand_since']);
                if (!$resume && !$checkingStand && $legParked && !$siParked && empty($t['sample']['airborne'])
                    && (isset($t['arrival']) || empty($t['ground_unknown']))) {
                    continue;
                }
                if (!$resume && (!empty($b['landed']) || !empty($t['sample']['landing_at'])
                    || !self::trackerNear($b, $t, $legParked || $siParked))) {
                    continue;
                }
                $first = $same && empty($old['interrupted']) ? $old['first'] : $now;
                $air = null;
                $ready = $resume || ($legParked && $siParked && !$old)
                    || (!$checkingStand && $now - $first >= 60 && $same && $t['stamp'] > $old['first_stamp']);
                $airborne = $b['airborne'] ?? $b['sample']['airborne'] ?? false;
                if (!$resume && ($airborne || !empty($t['sample']['airborne']))) {
                    if (!$airborne || empty($t['sample']['airborne'])) {
                        continue;
                    }
                    $repeat = $same && empty($old['interrupted']) && ($old['route'] ?? null) === self::route($b);
                    $air = self::airCheck($repeat ? $old : [], $t['stamp'], $now);
                    $ready = $air['ready'];
                }
                $options[$id][$key] = ['key' => $key, 'booked' => $b['callsign'], 'session' => $t['session'],
                    'first' => $first, 'first_stamp' => $first === $now ? $t['stamp'] : $old['first_stamp'],
                    'ready' => $ready, 'confirmed' => $ready, 'last_seen' => $now, 'departure' => $b['departure'],
                    'air_check' => $air, 'route' => self::route($b), 'standalone' => $b['standalone'] ?? null];
                $claims[$key][] = $id;
            }
        }
        foreach ($options as $id => $choices) {
            $key = array_key_first($choices);
            if (count($choices) === 1 && count($claims[$key]) === 1) {
                $result[$id] = $choices[$key];
            }
        }
        return $result;
    }

    public static function canPreviewScheduled(array $booking, ?array $track, int $now, string $source): bool
    {
        if (!$track || !self::fresh($track, $now) || !isset($booking['departure'], $booking['arrival'])
            || $track['departure'] !== $booking['departure']) {
            return false;
        }
        if ($source !== 'sayintentions') {
            return $track['on_ground'] && $track['arrival'] === $booking['arrival'];
        }

        // SI can come online before its flight plan and ground telemetry are complete.
        if (!self::compatibleTrackerType($booking, $track)
            || !empty($track['sample']['airborne']) || isset($track['sample']['landing_at'])) {
            return false;
        }
        if ($track['arrival'] !== null) {
            return $track['on_ground'] && $track['arrival'] === $booking['arrival'];
        }
        return $track['on_ground'] || (!empty($booking['booking_only']) && !empty($track['ground_unknown']));
    }

    public static function retainUnverified(array $matches, int $now): array
    {
        $retained = [];
        foreach ($matches as $id => $match) {
            $stamp = $match['last_seen'] ?? $match['first'] ?? 0;
            $ttl = !empty($match['confirmed']) ? self::RECONNECT_SECONDS : self::MAX_TRACK_AGE;
            if ($stamp >= $now - $ttl) {
                $retained[$id] = array_replace($match, ['ready' => false, 'interrupted' => true]);
            }
        }
        return $retained;
    }

    /**
     * Track callsigns already used for a previous booking. A fresh match for the
     * new booking can release the callsign even if the network connection stayed up.
     */
    public static function previousLegs(
        array $history,
        array $bookings,
        array $tracks,
        array $matches,
        bool $holdUnconfirmed = false,
    ): array
    {
        $blocked = [];
        $activeCalls = array_fill_keys(array_column($bookings, 'callsign'), true);
        foreach ($history as $source => $entries) {
            if ($source === 'sayintentions') {
                continue;
            }
            $assigned = array_fill_keys(array_column(array_filter($matches[$source] ?? [],
                static fn (array $match): bool => $match['ready']), 'key'), true);
            foreach ($entries as $id => $old) {
                $track = $tracks[$source][$old['key']] ?? null;
                if ($track === null || isset($assigned[$old['key']]) || (!$holdUnconfirmed && isset($bookings[$id]))) {
                    continue;
                }
                if (!isset($bookings[$id]) && !empty($track['departure']) && $track['departure'] !== ($old['departure'] ?? null)
                    && !empty($track['arrival']) && !isset($activeCalls[ActiveFlights::callsign($old['key'])])) {
                    continue;
                }
                $sameSession = $old['session'] === $track['session'];
                $samePilot = ($old['pilot_id'] ?? null) !== null && $old['pilot_id'] === $track['pilot_id'];
                if ($sameSession || $samePilot || ($holdUnconfirmed && isset($bookings[$id]))) {
                    $blocked[$source][ActiveFlights::callsign($old['key'])] = true;
                }
            }
        }
        return $blocked;
    }

    public static function confirmedLandings(array $history, array $tracks, int $now): array
    {
        $landings = [];
        foreach ($history as $source => $entries) {
            foreach ($entries as $id => $match) {
                $track = $tracks[$source][$match['key']] ?? null;
                if ($track !== null && $track['session'] === $match['session'] && self::fresh($track, $now)
                    && !empty($track['sample']['ground_at_destination']) && isset($track['sample']['landing_at'])) {
                    $landings[$id] = ['landing_at' => $track['sample']['landing_at'], 'landing_source' => strtoupper($source)];
                }
            }
        }
        return $landings;
    }

    /** @return array<string, array{flight: array, ready: bool, new_booking: ?string}> */
    public static function dispatchBookings(array $flightMap, array $matches): array
    {
        $byBooking = array_column($flightMap, null, 'bookingId');
        $result = [];
        foreach ($matches as $id => $match) {
            $flight = $byBooking[$id] ?? ['booking' => ['callsign' => $match['booked']]];
            foreach ($match['candidates'] ?? [$match['key']] as $key) {
                $callsign = ActiveFlights::callsign($key);
                $result[$callsign] = ['flight' => $flight, 'recipient' => $match['recipient'] ?? $callsign,
                    'ready' => $match['ready'] && !isset($result[$callsign]),
                    'new_booking' => !empty($match['next_leg']) ? (string) $id : null];
            }
        }
        return $result;
    }

    public static function legSession(?string $session, ?string $newBooking): ?string
    {
        return $session !== null && $newBooking !== null ? $session . ':booking:' . $newBooking : $session;
    }

    private static function route(array $track): ?string
    {
        $aircraft = is_string($track['aircraft']) ? strtoupper(trim($track['aircraft'])) : '';
        return $track['departure'] && $track['arrival'] && preg_match('/^[A-Z0-9]{2,4}$/D', $aircraft)
            ? $track['departure'] . ':' . $track['arrival'] . ':' . $aircraft : null;
    }

    private static function fresh(array $track, int $now): bool
    {
        return $track['session'] !== '' && $track['stamp'] !== null
            && $track['stamp'] >= $now - self::MAX_TRACK_AGE && $track['stamp'] <= $now + 15;
    }
}
