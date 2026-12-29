<?php

declare(strict_types=1);

namespace VaAcars;

final class FlightMatching
{
    public const RECONNECT_SECONDS = 86400;

    public const MAX_TRACK_AGE = 180;
    private const ABSENCE_SECONDS = 120;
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
            if (!$confirmed && (!MatchRules::parked($a) || !MatchRules::parked($b)
                || !FlightPhase::withinMetres($a['position'], $b['position'], MatchRules::STAND))) {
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
        array $previousLegs = [], array $sources = [], array $standalone = [], ?int $vatsimUpdatedAt = null): array
    {
        // Index only fresh tracks. Collect both directions of every claim before committing a pair.
        $matches = $index = $options = $claims = $references = [];
        // SI can already belong to either side of a new ATC/booking association.
        foreach (($previous['sayintentions'] ?? []) + $standalone as $owner => $link) {
            $si = $tracks['sayintentions'][$link['key']] ?? null;
            if ($si && !empty($link['ready']) && $si['session'] === $link['session']
                && self::fresh($si, $now) && $si['departure'] === $link['departure']) {
                $references[$owner] = $si;
            }
        }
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
            $hits = [];
            foreach (MatchRules::networks($source, $sources) as $source) {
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
                    $via = null;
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
                            && FlightPhase::withinMetres($b['position'], $t['position'], MatchRules::AIR);
                        if ((!$continuity && !$handover) || (!empty($b['landed']) && !$sameSession)
                            || (!$planless && ($t['departure'] !== $b['departure'] || empty($t['arrival'])
                                || (!$sameRoute && empty($b['airborne']) && $t['arrival'] !== ($old['destination'] ?? null))))) {
                            continue;
                        }
                        $mode = $planless ? 'provisional' : 'resume';
                    } else {
                        if (isset($previousLegs[$source][$live]) && empty($t['at_origin'])) {
                            continue;
                        }
                        $mode = MatchRules::candidate($b, $t, $sameCall);
                        $owner = $source . ':' . $key . ':' . $t['session'];
                        $si = $references[$id] ?? $references[$owner] ?? null;
                        if ($si && $sameCall && MatchRules::airborne($si) && MatchRules::airborne($b)
                            && MatchRules::airborne($t) && ($mode === null || ($old['via'] ?? null) === $si['session'])) {
                            $side = isset($references[$id]) ? $t : $b;
                            if (MatchRules::candidate($side, $si, true, true) === 'airborne'
                                && MatchRules::compatible($b, $t) && $b['departure'] === $t['departure']
                                && empty($b['landed']) && !isset($t['sample']['landing_at'])) {
                                $mode = 'airborne';
                                $via = $si['session'];
                            }
                        }
                        if ($mode === null) {
                            continue;
                        }
                    }
                    $hits[$source] = true;
                    $options[$source][$id][$key] = [$mode, $via];
                    $claims[$source][$key][] = $id;
                }
                if ($known) {
                    $hold = array_replace($old, ['ready' => false, 'provisional' => false, 'interrupted' => true]);
                    unset($hold['candidate'], $hold['switch']);
                    $absent = !isset($options[$source][$id]) && ($sources[$source] ?? false)
                        && empty($index[$source]['pilot'][$old['pilot_id'] ?? ''])
                        && !isset($tracks[$source][$old['key']]);
                    // A replayed VATSIM snapshot cannot advance the absence interval.
                    $observedAt = $source === 'vatsim' ? ($vatsimUpdatedAt ?? $now) : $now;
                    $hold['missing_since'] = $absent ? ($old['missing_since'] ?? $observedAt) : null;
                    $verifiedAbsence = $absent && $observedAt - $hold['missing_since'] >= self::ABSENCE_SECONDS;
                    $hold['absent'] = $verifiedAbsence ? $hold['missing_since'] : null;
                    $hold['waiting_for_position'] = !$verifiedAbsence && !isset($options[$source][$id])
                        && self::waitingForPosition($old, $b, $tracks[$source][$old['key']] ?? null, $now);
                    $other = $source === 'ivao' ? 'vatsim' : 'ivao';
                    $key = $index[$other]['call'][ActiveFlights::callsign($old['key'])] ?? null;
                    $t = $tracks[$other][$key] ?? null;
                    if ($absent && empty($b['landed']) && $t && self::route($b) !== null && self::route($b) === self::route($t)
                        && FlightPhase::withinMetres($b['position'], $t['position'], MatchRules::AIR)) {
                        $hold['switch'] = [$t['session'], $t['stamp']];
                        if ($verifiedAbsence && ($old['switch'][0] ?? null) === $t['session']
                            && $old['switch'][1] < $t['stamp']) {
                            $options[$other][$id][$key] = ['switch', null];
                            $claims[$other][$key][] = $id;
                        }
                    }
                    $matches[$source][$id] = $hold;
                }
            }
            if (count($hits) > 1) {
                foreach ($hits as $source => $_) {
                    unset($options[$source][$id]);
                }
            }
        }
        foreach ($options as $source => $entries) {
            foreach ($entries as $id => $choices) {
                $b = $bookings[$id];
                $key = array_key_first($choices);
                [$mode, $via] = $choices[$key];
                $old = self::prior($previous[$source][$id] ?? [], $b, $now);
                $base = ['booked' => $b['callsign'], 'departure' => $b['departure'], 'first' => $now];
                if (count($choices) !== 1 || count($claims[$source][$key]) !== 1) {
                    $matches[$source][$id] ??= $base + ['key' => $b['callsign'], 'session' => '',
                        'confirmed' => false, 'ready' => false, 'candidates' => array_keys($choices)];
                    continue;
                }
                $t = $tracks[$source][$key];
                $repeat = ($old['via'] ?? null) === $via && ($old['key'] ?? '') === $key && $old['session'] === $t['session']
                    && empty($old['interrupted']) && ($old['mode'] ?? '') === $mode
                    && ($old['pilot_id'] ?? null) === ($t['pilot_id'] ?? null)
                    && ($old['type'] ?? null) === $t['aircraft'];
                if ($mode !== 'airborne' && empty($old['confirmed']) && ($old['destination'] ?? null) !== $b['arrival']) {
                    $repeat = false;
                    $old = [];
                }
                $fixes = MatchState::observe($repeat ? $old : [], $mode, $t['stamp'], $now);
                $ready = $fixes['ready'];
                if ($mode === 'switch') {
                    unset($matches[$source === 'ivao' ? 'vatsim' : 'ivao'][$id]);
                }
                $m = ['key' => $key, 'session' => $t['session'], 'mode' => $mode, 'via' => $via, 'type' => $t['aircraft'], 'fixes' => $fixes,
                    'drift' => $ready ? MatchState::drift($old, $b, $t, $now) : [],
                    'first' => $repeat ? $old['first'] : $now,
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
        $age = $now - ($old['last_seen'] ?? $old['fixes']['stamp'] ?? $old['first'] ?? 0);
        $ttl = !empty($old['confirmed']) ? self::RECONNECT_SECONDS : self::MAX_TRACK_AGE;
        return $age <= $ttl && ($old['departure'] ?? null) === $booking['departure'] ? $old : [];
    }

    public static function sameTrackedLeg(array $match, array $track, array $booking): bool
    {
        return $match['session'] === $track['session']
            && (!isset($match['pilot_id'], $track['pilot_id']) || $track['pilot_id'] === $match['pilot_id'])
            && ($track['departure'] ?? $match['departure']) === $match['departure']
            && (MatchRules::airborne($booking) || !empty($booking['landed']) || !isset($track['arrival'])
                || in_array($track['arrival'], ['ZZZZ', $booking['arrival'] ?? null, $match['destination'] ?? null], true));
    }

    private static function waitingForPosition(array $match, array $booking, ?array $track, int $now): bool
    {
        return $track === null || (!self::fresh($track, $now) && self::sameTrackedLeg($match, $track, $booking));
    }

    private static function destination(array $m, array $old, array $b, array $t): array
    {
        $key = $m['key'];
        if (!empty($old['confirmed']) && $old['key'] !== $key) {
            $m['former'] = ActiveFlights::callsign($old['key']);
        } elseif (isset($old['former'])) {
            $m['former'] = $old['former'];
        }
        return $m + FlightDestination::observe($old, $t, $b['arrival']);
    }

    public static function scheduledLinks(array $rows, array $tracks, array $live, array $previousLegs, int $now, array $sources = []): array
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
            $atc = MatchRules::networks($booking['network'], $sources);
            $candidates = [];
            foreach (['vatsim', 'ivao', 'sayintentions'] as $source) {
                $networkKey = $source === 'ivao' ? $callsign . ':ivao' : $callsign;
                $track = $tracks[$source][$networkKey] ?? null;
                if (self::canPreviewScheduled($booking, $track, $now, $source)
                    && (!isset($previousLegs[$source][$callsign]) || !empty($track['at_origin']))) {
                    $candidates[$source] = $networkKey;
                }
            }
            if (isset($candidates['vatsim'], $candidates['ivao'])) {
                unset($candidates['sayintentions']);
                if (count($atc) !== 1) {
                    continue;
                }
            }
            $candidates = array_intersect_key($candidates, array_flip([...$atc, 'sayintentions']));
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

    public static function trackers(array $bookings, array $tracks, array $matches, array $previous, int $now): array
    {
        $reserved = $claims = $options = $result = [];
        if (empty($tracks['sayintentions']) && $previous === []) {
            return [];
        }
        foreach (['ivao', 'vatsim'] as $source) {
            foreach ($matches[$source] ?? [] as $id => $m) {
                if ($m['ready']) {
                    $reserved[$source][$m['key']] = true;
                    $bookings[$id]['alias'] = ActiveFlights::callsign($m['key']);
                    $bookings[$id]['reference'] = $tracks[$source][$m['key']];
                    $bookings[$id]['reference_id'] = $source . ':' . $m['key'] . ':' . $m['session'];
                }
            }
            foreach ($tracks[$source] ?? [] as $key => $track) {
                if (!isset($reserved[$source][$key]) && self::fresh($track, $now)) {
                    $bookings[$source . ':' . $key . ':' . $track['session']] = $track + ['standalone' => [$source, $key]];
                }
            }
        }
        $owners = [];
        foreach ($previous as $owner => $link) {
            if (!empty($link['confirmed']) && isset($bookings[$owner])) {
                $owners[$link['key']] = [$owner, $link['session']];
                $booking = $bookings[$owner];
                if ($link['departure'] === $booking['departure'] && $now - $link['last_seen'] <= self::RECONNECT_SECONDS
                    && self::waitingForPosition($link, $booking, $tracks['sayintentions'][$link['key']] ?? null, $now)) {
                    $result[$owner] = array_replace($link, ['ready' => false, 'interrupted' => true, 'waiting_for_position' => true]);
                }
            }
        }
        $bands = [];
        foreach ($tracks['sayintentions'] ?? [] as $key => $track) {
            if (MatchRules::parked($track) && is_numeric($track['position'][0] ?? null)) {
                $bands[$track['departure']][(int) floor($track['position'][0] * 4000)][] = $key;
            }
        }
        foreach ($bookings as $id => $b) {
            $aliases = [$b['callsign'], $b['alias'] ?? '', $b['crew']['callsign'] ?? ''];
            $keys = $aliases;
            if (MatchRules::parked($b) && is_numeric($b['position'][0] ?? null)) {
                $band = (int) floor($b['position'][0] * 4000);
                $near = $bands[$b['departure']] ?? [];
                $keys = array_merge($keys, $near[$band - 1] ?? [], $near[$band] ?? [], $near[$band + 1] ?? []);
            }
            $old = $previous[$id] ?? $previous[$b['reference_id'] ?? ''] ?? [];
            if (isset($old['key'])) {
                $keys[] = $old['key'];
            }
            foreach (array_unique($keys) as $key) {
                $t = $tracks['sayintentions'][$key] ?? null;
                if (!$t || !self::fresh($t, $now) || !self::route($b) || $b['departure'] !== $t['departure']) {
                    continue;
                }
                if (isset($owners[$key]) && $owners[$key][0] !== $id && $owners[$key][1] === $t['session']) {
                    continue;
                }
                $same = ($old['key'] ?? null) === $key && $old['session'] === $t['session']
                    && $old['departure'] === $b['departure']
                    && $now - $old['last_seen'] <= ($old['confirmed'] ? self::RECONNECT_SECONDS : self::MAX_TRACK_AGE);
                $resume = $same && $old['confirmed'];
                $ref = $b['reference_id'] ?? null;
                $leg = $b;
                $via = null;
                if ($resume) {
                    if (!MatchRules::airborne($b) && empty($b['landed']) && !isset($b['sample']['landing_at'])
                        && isset($t['arrival']) && $t['arrival'] !== $b['arrival']) {
                        continue;
                    }
                    $mode = 'resume';
                    if ($ref !== null && ($old['via'] ?? null) === $ref) {
                        $leg = $b['reference'];
                        $via = $ref;
                    }
                } else {
                    $sameCall = in_array($key, $aliases, true);
                    $mode = MatchRules::candidate($b, $t, $sameCall, true);
                    if ($ref !== null && ($mode === null || ($old['via'] ?? null) === $ref)) {
                        $alternative = MatchRules::candidate($b['reference'], $t, $sameCall, true);
                        if ($alternative !== null) {
                            $mode = $alternative;
                            $leg = $b['reference'];
                            $via = $ref;
                        }
                    }
                    if ($mode === null) {
                        continue;
                    }
                    if ($mode === 'exact' && $old) {
                        $mode = 'check';
                    }
                }
                $repeat = $same && empty($old['interrupted']) && ($old['via'] ?? null) === $via;
                $fixes = MatchState::observe($repeat ? $old : [], $mode, $t['stamp'], $now);
                $ready = $fixes['ready'];
                $options[$id][$key] = ['key' => $key, 'booked' => $b['callsign'], 'session' => $t['session'],
                    'fixes' => $fixes, 'via' => $via, 'ready' => $ready, 'confirmed' => $ready,
                    'last_seen' => $now, 'departure' => $b['departure'], 'standalone' => $b['standalone'] ?? null,
                    'drift' => $resume ? MatchState::drift($old, $leg, $t, $now) : []]
                    + (MatchRules::airborne($b) ? FlightDestination::observe($same ? $old : [], $t, null)
                        : ['destination' => $resume ? ($old['destination'] ?? null) : null]);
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

    public static function canPreviewScheduled(array $booking, ?array $track, int $now, string $source,
        bool $continuing = false): bool
    {
        if (!$track || !self::fresh($track, $now) || !isset($booking['departure'], $booking['arrival'])
            || $track['departure'] !== $booking['departure']) {
            return false;
        }
        if ($source !== 'sayintentions') {
            return $track['on_ground'] && $track['arrival'] === $booking['arrival'];
        }

        // SI can come online before its flight plan and ground telemetry are complete.
        if (!MatchRules::compatible($booking, $track)
            || !empty($track['sample']['airborne']) || isset($track['sample']['landing_at'])) {
            return false;
        }
        if ($track['arrival'] !== null && $track['arrival'] !== $booking['arrival']) {
            return false;
        }
        return $track['on_ground'] || ((!empty($booking['booking_only']) || $continuing) && !empty($track['ground_unknown']));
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

    public static function fresh(array $track, int $now): bool
    {
        return $track['session'] !== '' && $track['stamp'] !== null
            && $track['stamp'] >= $now - self::MAX_TRACK_AGE && $track['stamp'] <= $now + 15;
    }
}
