<?php

declare(strict_types=1);

namespace VaAcars;

final class FlightMatching
{
    public const RECONNECT_SECONDS = 86400;

    private const MAX_TRACK_AGE = 180;
    private const PLANLESS_RADIUS_DEGREES = 3 * 1852 / 111195;
    private const MIN_CONFIRMATION_INTERVAL = 30;
    private const PARKED_RADIUS_DEGREES = 10 / 111195;

    /**
     * Match only parked tracks initially. Once confirmed, keep the match for the same
     * booking, and allow a returning network pilot to resume without parking again.
     */
    public static function correlate(array $bookings, array $tracks, array $previous, int $now, array $previousLegs = []): array
    {
        $matches = [];
        foreach ($tracks as $source => $current) {
            $byRoute = [];
            foreach ($current as $key => $track) {
                if ($track['parked'] && self::fresh($track, $now) && ($route = self::route($track)) !== null) {
                    $byRoute[$route][$key] = $track;
                }
            }
            $candidates = [];
            $claims = [];
            foreach ($bookings as $id => $booking) {
                if ($source !== 'sayintentions' && $booking['network'] !== strtoupper($source)) {
                    continue;
                }
                $old = $previous[$source][$id] ?? null;
                if (($old['confirmed'] ?? false) && ($old['last_seen'] ?? 0) >= $now - self::RECONNECT_SECONDS) {
                    $track = $current[$old['key']] ?? null;
                    if ($track !== null && self::resumes($source, $booking, $track, $old, $now)) {
                        $matches[$source][$id] = array_replace($old, [
                            'ready' => true, 'session' => $track['session'], 'last_seen' => min($now, $track['stamp']),
                            'pilot_id' => $track['pilot_id'] ?? $old['pilot_id'] ?? null,
                        ]);
                        $claims[$old['key']][] = $id;
                        continue;
                    }
                    // Reserve the prior recipient while waiting for the same pilot and booking to reconnect.
                    $matches[$source][$id] = array_replace($old, ['ready' => false]);
                } elseif ($old['confirmed'] ?? false) {
                    $old = null;
                }
                if (($old['session'] ?? '') !== '' && !($old['confirmed'] ?? false)
                    && ($old['first'] ?? 0) >= $now - self::MAX_TRACK_AGE) {
                    $track = $current[$old['key']] ?? null;
                    if ($track === null || $track['session'] === $old['session']) {
                        $matches[$source][$id] = array_replace($old, ['ready' => false, 'interrupted' => true]);
                    }
                }
                if (!$booking['parked']) {
                    continue;
                }
                $route = self::route($booking);
                foreach ($byRoute[$route ?? ''] ?? [] as $key => $track) {
                    if ((!isset($previousLegs[$source][ActiveFlights::callsign($key)]) || !empty($track['at_origin']))
                        && self::near($booking['position'], $track['position'])) {
                        $candidates[$id][] = $key;
                        $claims[$key][] = $id;
                    }
                }
            }
            foreach ($candidates as $id => $keys) {
                $key = $keys[0];
                $booked = $bookings[$id]['callsign'];
                if (count($keys) !== 1 || count($claims[$key]) !== 1) {
                    if (!($matches[$source][$id]['confirmed'] ?? false)) {
                        $matches[$source][$id] = ['key' => $booked, 'booked' => $booked, 'session' => '',
                            'confirmed' => false, 'ready' => false, 'candidates' => $keys];
                    }
                    continue;
                }
                if ($source === 'sayintentions' && $booked === ActiveFlights::callsign($key) && !isset($bookings[$id]['scheduled_checks'][$source])) {
                    continue;
                }
                $track = $current[$key];
                $old = $previous[$source][$id] ?? [];
                if (($matches[$source][$id]['confirmed'] ?? false) && $matches[$source][$id]['key'] === $key) {
                    // A conflicting track on the previously matched callsign cannot replace it by proximity alone.
                    continue;
                }
                $same = !($old['confirmed'] ?? false) && !($old['interrupted'] ?? false) && ($old['key'] ?? null) === $key
                    && ($old['session'] ?? null) === $track['session'];
                $first = $same ? $old['first'] : $now;
                $firstStamp = $same ? $old['first_stamp'] : $track['stamp'];
                $scheduledSession = $bookings[$id]['scheduled_checks'][$source] ?? null;
                $confirmed = ($booked === ActiveFlights::callsign($key) && $scheduledSession === $track['session'])
                    || ($same && $now - $first >= self::MIN_CONFIRMATION_INTERVAL && $track['stamp'] > $firstStamp);
                $matches[$source][$id] = ['key' => $key, 'booked' => $booked, 'session' => $track['session'], 'first' => $first,
                    'first_stamp' => $firstStamp, 'confirmed' => $confirmed, 'ready' => $confirmed,
                    'last_seen' => $confirmed ? min($now, $track['stamp']) : null, 'pilot_id' => $track['pilot_id'] ?? null,
                    'departure' => $bookings[$id]['departure'],
                    'next_leg' => isset($previousLegs[$source][ActiveFlights::callsign($key)])];
            }
            foreach ($matches[$source] ?? [] as $id => $match) {
                if ($match['ready'] && count($claims[$match['key']] ?? []) > 1) {
                    $matches[$source][$id]['ready'] = false;
                }
            }
        }
        return $matches;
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
                if (self::canPreviewScheduled($booking, $track, $now)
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
                    || (!empty($track['aircraft']) && !empty($previous['aircraft']) && $track['aircraft'] !== $previous['aircraft'])) {
                    continue;
                }
                $links[$key][$source] = $networkKey;
            }
        }
        return [$links, $sessions];
    }

    /** Display only. Allow for different polling times once the aircraft has left the stand. */
    public static function canPreviewAirborneSi(array $booking, array $track, int $now): bool
    {
        $route = self::route($booking);
        return !empty($booking['airborne']) && empty($booking['landed']) && !empty($track['sample']['airborne'])
            && empty($track['sample']['landing_at']) && self::fresh($track, $now)
            && $booking['callsign'] === $track['callsign'] && $route !== null && $route === self::route($track)
            && (empty($booking['registration']) || empty($track['registration'])
                || (is_string($track['registration']) && strcasecmp(str_replace('-', '', $booking['registration']),
                    str_replace('-', '', $track['registration'])) === 0))
            && self::near($booking['position'], $track['position'], 10 * 1852 / 111195);
    }

    public static function canPreviewScheduled(array $booking, ?array $track, int $now): bool
    {
        return $track !== null && $track['on_ground'] && self::fresh($track, $now)
            && $booking['departure'] !== null && $track['departure'] === $booking['departure']
            && $booking['arrival'] !== null && $track['arrival'] === $booking['arrival'];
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

    private static function resumes(string $source, array $booking, array $track, array $old, int $now): bool
    {
        if (!self::fresh($track, $now) || $booking['departure'] === null
            || $booking['departure'] !== ($old['departure'] ?? null)) {
            return false;
        }
        $oldPilot = $old['pilot_id'] ?? null;
        $livePilot = $track['pilot_id'] ?? null;
        $samePilot = $oldPilot !== null && $oldPilot === $livePilot;
        if ($oldPilot !== null && $livePilot !== null && !$samePilot) {
            return false;
        }
        if ($track['session'] !== $old['session'] && ($source === 'sayintentions' || !$samePilot)) {
            return false;
        }
        return $track['departure'] !== null ? $track['departure'] === $booking['departure']
            : $samePilot && self::near($booking['position'], $track['position'], self::PLANLESS_RADIUS_DEGREES);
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
                    $landings[$id] = $track['sample']['landing_at'];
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
                $result[$callsign] = ['flight' => $flight, 'ready' => $match['ready'] && !isset($result[$callsign]),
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

    private static function near(array $left, array $right, float $radius = self::PARKED_RADIUS_DEGREES): bool
    {
        [$lat, $lon] = $left;
        [$otherLat, $otherLon] = $right;
        foreach ([$lat, $otherLat] as $value) {
            if (!is_numeric($value) || !is_finite((float) $value) || abs((float) $value) >= 90) {
                return false;
            }
        }
        foreach ([$lon, $otherLon] as $value) {
            if (!is_numeric($value) || !is_finite((float) $value) || abs((float) $value) > 180) {
                return false;
            }
        }
        $dLat = $lat - $otherLat;
        $dLon = abs($lon - $otherLon);
        $dLon = min($dLon, 360 - $dLon) * cos(deg2rad(((float) $lat + (float) $otherLat) / 2));
        return $dLat ** 2 + $dLon ** 2 <= $radius ** 2;
    }
}
