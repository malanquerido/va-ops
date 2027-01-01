<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;

final class ActiveFlights
{
    private const CACHE_KEY = 'ops-active-flights';
    private const MATCH_CACHE_KEY = 'ops-flight-matching';
    private const SCHEDULED_GRACE_SECONDS = 2 * 3600;

    public function __construct(
        private Cache $cache,
        private int $liveDataMaxAgeSeconds = 300,
        private ?DeliveryState $delivery = null
    )
    {
    }

    public function snapshot(?int $now = null, array $enabledNetworks = [], bool $includeBookings = false): ?array
    {
        $snapshot = $this->cache->cached(self::CACHE_KEY);
        if ($snapshot === null) {
            return null;
        }
        $now ??= time();
        $checked = $snapshot['checked'] ?? [];
        if ($includeBookings) {
            $aliases = [];
            foreach (['vatsim', 'ivao'] as $source) {
                if (isset($snapshot['sources'][$source])) {
                    $aliases[strtoupper($source)] = $this->cache->cached('ops-recipients:' . $source) ?? [];
                }
            }
            foreach ($snapshot['flights'] as $key => &$row) {
                RecipientResolver::apply($row, $aliases[$row['vamsys']['network'] ?? ''] ?? []);
                if (!isset($row['vamsys'])) {
                    foreach (['vatsim', 'ivao'] as $source) {
                        if (isset($row[$source], $snapshot['previous_legs'][$source][self::callsign($key)])) {
                            $row[$source]['no_live_telex'] = true;
                        }
                    }
                }
            }
            unset($row);
        }
        $reportedSources = $snapshot['sources'];
        $snapshot['sources'] += array_fill_keys(array_keys(array_filter($enabledNetworks)), false);
        foreach ($snapshot['sources'] as $source => $available) {
            $checkedAt = $checked[$source] ?? ($available ? $snapshot['updated'] : 0);
            $enabled = $enabledNetworks[$source] ?? true;
            if ($enabled) {
                $snapshot['sources'][$source] = $checkedAt > $now - $this->liveDataMaxAgeSeconds;
            } else {
                unset($snapshot['sources'][$source]);
            }
            if (!$enabled || $checkedAt <= $now - 2 * $this->liveDataMaxAgeSeconds) {
                foreach ($snapshot['flights'] as $callsign => $flight) {
                    unset($flight[$source]);
                    if ($flight === []) {
                        unset($snapshot['flights'][$callsign]);
                    } else {
                        $snapshot['flights'][$callsign] = $flight;
                    }
                }
            }
        }
        if ($this->delivery !== null && !empty($snapshot['sources']['vatsim'])) {
            foreach ($snapshot['flights'] as &$flight) {
                $this->applyViff($flight, $now);
            }
            unset($flight);
        }
        if ($includeBookings && !empty($snapshot['sources']['vamsys'])) {
            foreach ($snapshot['booking_links'] ?? [] as $key => $links) {
                foreach ($links as $source => $networkKey) {
                    if (empty($snapshot['sources'][$source])) {
                        continue;
                    }
                    $callsign = self::callsign($networkKey);
                    if (!isset($snapshot['flights'][$networkKey][$source])) {
                        $networkKey = isset($snapshot['flights'][$callsign . ':' . $source][$source]) ? $callsign . ':' . $source : $callsign;
                    }
                    $track = $snapshot['flights'][$networkKey][$source] ?? null;
                    if ($track === null || isset($snapshot['flights'][$networkKey]['vamsys'])) {
                        continue;
                    }
                    if (isset($snapshot['bookings'][$key])) {
                        if ($snapshot['bookings'][$key]['vamsys']['phase'] === 'Scheduled') {
                            $track['provisional'] = true;
                        }
                        $snapshot['bookings'][$key][$source] = $track;
                    } elseif (isset($snapshot['flights'][$key]['vamsys'])) {
                        $snapshot['flights'][$key][$source] = ['provisional' => true] + $track;
                        $snapshot['flights'][$key]['vamsys']['no_live_telex'] = true;
                    } else {
                        continue;
                    }
                    unset($snapshot['flights'][$networkKey][$source]);
                }
            }
            foreach ($snapshot['bookings'] ?? [] as $key => $booking) {
                if ($booking['vamsys']['phase'] === 'Arrived') {
                    $callsign = $booking['vatsim']['callsign'] ?? $booking['ivao']['callsign'] ?? self::callsign($key);
                    if ($callsign !== self::callsign($key)) {
                        $snapshot['bookings'][$callsign . ':booking-' . $booking['vamsys']['session']] = $booking;
                        unset($snapshot['bookings'][$key]);
                    }
                    continue;
                }
                if ($booking['vamsys']['phase'] !== 'Scheduled') {
                    continue;
                }
                $online = $booking['vatsim'] ?? $booking['ivao'] ?? $booking['sayintentions'] ?? null;
                if (isset($booking['sayintentions']) && !isset($booking['vatsim']) && !isset($booking['ivao'])
                    && (!isset($online['arrival']) || !isset($online['sample']['phase']))) {
                    continue;
                }
                if ($online !== null) {
                    $snapshot['bookings'][$key]['vamsys']['phase'] = match ($online['sample']['phase'] ?? null) {
                        null, 'On ground' => 'Preflight',
                        default => $online['sample']['phase'],
                    };
                } elseif (($booking['vamsys']['scheduled_off_blocks_at'] ?? PHP_INT_MAX) < $now - self::SCHEDULED_GRACE_SECONDS) {
                    unset($snapshot['bookings'][$key]);
                }
            }
            $snapshot['flights'] = array_filter($snapshot['flights']) + ($snapshot['bookings'] ?? []);
        }
        if ($includeBookings) {
            // Decorate badges and tracker links. Keep both identities available for history and dispatch.
            foreach ($snapshot['previews'] ?? [] as $target => $owners) {
                foreach ($owners as $owner => $pending) {
                    if (empty($snapshot['sources'][$owner]) || !isset($snapshot['flights'][$target][$owner])) {
                        continue;
                    }
                    foreach ($pending as $source => $preview) {
                        $confirmed = is_array($preview);
                        if (!array_key_exists($source, $snapshot['sources']) || isset($snapshot['flights'][$target][$source])) {
                            continue;
                        }
                        $call = $confirmed ? $preview['callsign'] : $preview;
                        $child = self::sourceRowKey($snapshot['flights'], $call, $source);
                        $track = $snapshot['flights'][$child][$source] ?? null;
                        if (!$confirmed && ($track === null || empty($snapshot['sources'][$source]))) {
                            continue;
                        }
                        if ($track !== null && ($child === $target || count($snapshot['flights'][$child]) !== 1
                            || isset($snapshot['previews'][$child]) || ($confirmed && ($track['session'] ?? null) !== $preview['session']))) {
                            continue;
                        }
                        $snapshot['flights'][$target][$owner]['preview_sources'][$source] = [
                            'key' => $track === null ? null : $child, 'callsign' => $call, 'cid' => $track['cid'] ?? null,
                            'observed_at' => $track['observed_at'] ?? null,
                            'live' => $track !== null && !empty($reportedSources[$source]),
                            'confirmed' => $confirmed, 'waiting' => $confirmed && ($preview['waiting'] || $track === null),
                        ];
                    }
                }
            }
        }
        return $snapshot;
    }

    public static function forFlightList(?array $snapshot): ?array
    {
        if ($snapshot === null) {
            return null;
        }
        $snapshot['hidden_planless_callsigns'] = [];
        foreach ($snapshot['flights'] as $row) {
            foreach ($row as $data) {
                foreach ($data['preview_sources'] ?? [] as $preview) {
                    $child = $preview['key'] ?? null;
                    if ($child === null) {
                        continue;
                    }
                    unset($snapshot['flights'][$child]);
                    $snapshot['hidden_planless_callsigns'][self::callsign($child)] = true;
                }
            }
        }
        foreach ($snapshot['flights'] as $key => &$flight) {
            foreach (['vatsim', 'ivao'] as $source) {
                if (isset($flight[$source]) && empty($flight[$source]['has_flight_plan'])) {
                    $callsign = $flight[$source]['callsign'] ?? self::callsign($key);
                    $snapshot['hidden_planless_callsigns'][$callsign] = true;
                    unset($flight[$source]);
                }
            }
        }
        unset($flight);
        $snapshot['flights'] = array_filter($snapshot['flights']);
        return $snapshot;
    }

    private function applyViff(array &$row, int $now): void
    {
        $session = $row['vatsim']['viff_session'] ?? null;
        if ($session === null || $this->delivery === null) {
            return;
        }
        $times = $this->delivery->viffTimings($session, $now, $row);
        foreach (['tobt', 'tsat', 'ctot', 'assigned_ctot'] as $name) {
            unset($row['vatsim'][$name]);
            if (isset($times[$name]) && ($name !== 'tsat' || $times['is_cdm'] !== false)) {
                $row['vatsim'][$name] = $times[$name] . 'Z';
            }
        }
        if (isset($row['vamsys']) && empty($row['vatsim']['provisional'])) {
            if (isset($times['assigned_ctot'])) {
                $row['vamsys']['assigned_ctot'] = $times['assigned_ctot'] . 'Z';
            } elseif (!$times['airborne']) {
                unset($row['vamsys']['assigned_ctot']);
            }
        }
    }

    public function publish(
        array|ApiFailure|null $flightMap,
        Vamsys $vamsys,
        Vatsim $vatsim,
        array $prefixes,
        Closure $report,
        int $taxiOutMinutes,
        int $taxiInMinutes,
        ?Closure $sayFlights = null,
        bool $sayTelexEnabled = false,
        ?Airports $airports = null,
        ?int $now = null,
        ?Ivao $ivao = null,
        bool $includeBookings = false,
        ?Ukcp $ukcp = null,
        ?Connections $connections = null,
        ?FlightRegistry $registry = null,
        ?FlightObservations $observations = null,
    ): array {
        $now ??= time();
        $previousSnapshot = $this->cache->cached(self::CACHE_KEY);
        $matchState = $this->cache->cached(self::MATCH_CACHE_KEY) ?? [];
        $feeds = new FlightFeeds($previousSnapshot['flights'] ?? [], $prefixes, $report, $now, $taxiOutMinutes, $taxiInMinutes);
        $feeds->readVamsys($flightMap, $vamsys);
        $feeds->readNetworks($vatsim, $ivao, $airports, $ukcp);
        if ($sayFlights !== null) {
            $feeds->readSayIntentions($sayFlights, $sayTelexEnabled);
        }

        // Match fresh observations before restoring any rows from unavailable feeds.
        $sources = $feeds->sources;
        $tracks = $feeds->tracks;
        [$matches, $si, $crews, $history, $previousLegs] = self::matchBookings($feeds, $matchState, $now);
        $bookings = $feeds->bookings;
        $observations?->record($sources, $tracks, $matches, $history, $bookings, $now);
        $checked = $this->restoreUnavailable($feeds, $previousSnapshot, $now);
        $previews = [];
        $rows = $this->project($feeds, $matches, $si, $previews, $airports, $now);
        $this->applyObservations($rows, $feeds->prior, $now);
        unset($feeds);

        $scheduledChecks = $matchState['scheduled_checks'] ?? [];
        $pendingLinks = self::pendingLinks($bookings, $tracks, $matches, $scheduledChecks, $now);
        $bookingBoard = $includeBookings ? new BookingBoard($this->cache, $vamsys) : null;
        $bookingRows = $bookingBoard?->publish(
            $rows, $prefixes, $report, $now, FlightMatching::confirmedLandings($history, $tracks, $now)) ?? [];
        foreach ($bookingRows as &$scheduled) {
            $scheduled['vamsys']['taxi_out'] = $taxiOutMinutes;
            $scheduled['vamsys']['taxi_in'] = $taxiInMinutes;
        }
        unset($scheduled);
        $links = $sources['vamsys'] ? FlightMatching::scheduledLinks(
            $bookingRows, $tracks, $bookings, $previousLegs, $now, $sources) : [];
        [$arrivedLinks, $arrivedSessions] = self::arrivedBookings(
            $bookingRows, $includeBookings, $previousSnapshot, $bookings, $tracks, $history);
        if ($sources['vamsys']) {
            $current = $bookings;
            foreach ($bookingRows as $key => $row) {
                $id = $row['vamsys']['session'];
                $current[$id] = true;
                foreach ($links[$key] ?? [] as $source => $networkKey) {
                    $scheduledChecks[$id][$source] = $tracks[$source][$networkKey]['session'];
                }
            }
            $scheduledChecks = array_intersect_key($scheduledChecks, $current);
        }
        $this->cache->store(self::MATCH_CACHE_KEY, ['crews' => $crews, 'si' => array_diff_key($si, $bookings),
            'matches' => $matches, 'history' => $history, 'scheduled_checks' => $scheduledChecks],
            FlightMatching::RECONNECT_SECONDS);
        if ($bookingBoard !== null && $sources['vamsys']) {
            $connections?->attach($rows, $bookingRows, $now, $bookingBoard->partial, $links);
        }
        // Scheduled bookings are independent until a confirmed match. Never persist preview links.
        $registry?->sync($bookingRows, $sources, $now);
        $registry?->sync($rows, $sources, $now);
        ksort($rows, SORT_NATURAL);
        $this->cache->store(self::CACHE_KEY, [
            'updated' => $checked === [] ? $now : max($checked),
            'sources' => $sources, 'checked' => $checked,
            'flights' => $rows, 'bookings' => $bookingRows, 'previews' => $previews,
            'bookings_checked' => $bookingBoard !== null && !$bookingBoard->partial && $sources['vamsys']
                ? $bookingBoard->checked : null,
            'booking_links' => $links + $pendingLinks + $arrivedLinks,
            'arrived_sessions' => $arrivedSessions,
            'previous_legs' => $previousLegs,
        ], 2 * $this->liveDataMaxAgeSeconds);
        return $matches;
    }

    private static function matchBookings(FlightFeeds $feeds, array $matchState, int $now): array
    {
        $sources = $feeds->sources;
        $tracks = $feeds->tracks;
        $bookings = &$feeds->bookings;
        $previousMatches = $matchState['matches'] ?? [];
        $scheduledChecks = $matchState['scheduled_checks'] ?? [];
        $history = $matchState['history'] ?? [];
        foreach ($history as &$entries) {
            $entries = array_filter($entries, static fn (array $match): bool =>
                ($match['last_seen'] ?? 0) >= $now - FlightMatching::RECONNECT_SECONDS);
        }
        unset($entries);
        $crews = $sources['vamsys'] ? FlightMatching::crews($bookings, $matchState['crews'] ?? [], $now)
            : ($matchState['crews'] ?? []);
        foreach ($bookings as $id => &$booking) {
            $booking['scheduled_checks'] = $scheduledChecks[$id] ?? [];
        }
        unset($booking);
        $previousLegs = FlightMatching::previousLegs($history, $bookings, $tracks, []);
        $matches = FlightMatching::correlate($bookings, $tracks, $previousMatches, $now, $previousLegs, $sources,
            $matchState['si'] ?? [], $feeds->vatsimUpdatedAt);
        $si = FlightMatching::trackers($bookings, $tracks, $matches,
            ($previousMatches['sayintentions'] ?? []) + ($matchState['si'] ?? []), $now);
        // A namesake on a different stand is not a fallback TELEX recipient.
        $counts = array_count_values(array_column($bookings, 'callsign'));
        foreach ($bookings as $id => $leg) {
            $source = strtolower($leg['network']);
            $call = $leg['callsign'];
            $key = $call . ($source === 'ivao' ? ':ivao' : '');
            if (in_array($source, ['vatsim', 'ivao'], true)
                && !isset($matches['ivao'][$id]) && !isset($matches['vatsim'][$id])
                && (isset($tracks[$source][$key]) || $counts[$call] > 1)) {
                $bookings[$id]['no_live_telex'] = true;
            }
        }
        foreach (array_intersect_key($si, $bookings) as $id => $match) {
            $matches['sayintentions'][$id] = $match;
        }
        foreach ($previousMatches as $source => $pending) {
            if (isset($sources[$source])) {
                $missing = $sources['vamsys'] ? array_diff_key($pending, $bookings) : $pending;
                $retained = FlightMatching::retainUnverified($missing, $now);
                if ($retained) {
                    $matches[$source] = ($matches[$source] ?? []) + $retained;
                }
            }
        }
        foreach ($matches as $source => $entries) {
            foreach ($entries as $id => $match) {
                if ($match['ready']) {
                    $history[$source][$id] = array_intersect_key($match,
                        array_flip(['key', 'session', 'last_seen', 'departure', 'pilot_id']));
                }
            }
        }
        $previousLegs = FlightMatching::previousLegs($history, $bookings, $tracks, $matches, holdUnconfirmed: true);
        return [$matches, $si, $crews, $history, $previousLegs];
    }

    private function restoreUnavailable(FlightFeeds $feeds, ?array $previousSnapshot, int $now): array
    {
        $checked = [];
        foreach ($feeds->sources as $source => $available) {
            if ($available) {
                $checked[$source] = $now;
                continue;
            }
            $checkedAt = $previousSnapshot['checked'][$source]
                ?? (($previousSnapshot['sources'][$source] ?? false) ? $previousSnapshot['updated'] : 0);
            if ($checkedAt <= $now - 2 * $this->liveDataMaxAgeSeconds) {
                continue;
            }
            $checked[$source] = $checkedAt;
            foreach ($feeds->prior[$source] ?? [] as $call => $details) {
                // Older tracks cannot provide time-sensitive advice.
                unset($details['ukcp'], $details['connections'], $details['hoppie_hold']);
                $feeds->rows[$call . ($source === 'ivao' ? ':ivao' : '')][$source] = $details;
            }
        }
        return $checked;
    }

    private static function pendingLinks(array $bookings, array $tracks, array $matches, array &$scheduledChecks, int $now): array
    {
        $pendingLinks = [];
        $callsignCounts = array_count_values(array_column($bookings, 'callsign'));
        foreach ($bookings as $id => $booking) {
            $callsign = $booking['callsign'];
            $positioned = is_numeric($booking['position'][0]) && is_numeric($booking['position'][1]);
            $continuing = $callsignCounts[$callsign] === 1 && empty($booking['airborne']) && empty($booking['landed']);
            foreach ($booking['scheduled_checks'] as $source => $session) {
                $networkKey = $source === 'ivao' ? $callsign . ':ivao' : $callsign;
                $track = $tracks[$source][$networkKey] ?? null;
                if ($positioned) {
                    if ($track !== null && empty($matches[$source][$id]['ready'])) {
                        $scheduledChecks[$id][$source] = '';
                    }
                } elseif (($track['session'] ?? null) === $session
                    && FlightMatching::canPreviewScheduled($booking, $track, $now, $source, continuing: $continuing)) {
                    $pendingLinks[$callsign][$source] = $callsign . ':' . $source;
                }
            }
        }
        return $pendingLinks;
    }

    private function applyObservations(array &$rows, array $priorBySource, int $now): void
    {
        foreach ($rows as $callsign => &$row) {
            foreach ($row as $source => &$details) {
                if (isset($details['since'])) {
                    continue;
                }
                $prior = $priorBySource[$source][$details['callsign'] ?? self::callsign($callsign)] ?? [];
                $session = $details['session'] ?? '';
                $logon = $source === 'vatsim' && $session !== '' ? strtotime($session) : false;
                $sameSession = $session !== '' && ($prior['session'] ?? null) === $session;
                $details['since'] = $logon ?: ($sameSession ? ($prior['since'] ?? $now) : $now);
            }
            unset($details);
            $this->applyViff($row, $now);
            // Keep event times with the matched booking if the network disconnects before on-block.
            if (empty($row['vamsys']['session'])) {
                continue;
            }
            foreach (['vatsim' => 'VATSIM', 'ivao' => 'IVAO', 'sayintentions' => 'SI'] as $source => $name) {
                if (!isset($row[$source]['sample']) || !empty($row[$source]['provisional'])) {
                    continue;
                }
                $sample = $row[$source]['sample'];
                foreach (['takeoff_at' => 'takeoff_source', 'landing_at' => 'landing_source'] as $field => $origin) {
                    $stamp = $sample[$field] ?? null;
                    if ($stamp !== null && $stamp < ($row['vamsys'][$field] ?? PHP_INT_MAX)) {
                        $row['vamsys'][$field] = $stamp;
                        $row['vamsys'][$origin] = $name;
                    }
                }
            }
            $offBlocks = FlightForecast::offBlocksObservation($row);
            $row['vamsys']['off_blocks_at'] = $offBlocks['stamp'] ?? null;
            $row['vamsys']['off_source'] = $offBlocks['source'] ?? null;
            $row['vamsys']['off_blocks_confirmed'] = $offBlocks !== null && $offBlocks['source'] !== 'vAMSYS';
        }
    }

    private static function arrivedBookings(array &$bookingRows, bool $includeBookings, ?array $previousSnapshot,
        array $bookings, array $tracks, array $history): array
    {
        $previousFlights = $previousSnapshot['flights'] ?? [];
        foreach (($previousSnapshot['bookings'] ?? []) + $previousFlights as $prior) {
            $leg = $prior['vamsys'] ?? [];
            $id = $leg['session'] ?? '';
            if ($includeBookings && $id !== '' && !isset($bookings[$id]) && !empty($leg['landed'])) {
                $key = $leg['callsign'] . ':booking-' . $id;
                $bookingRows[$key] ??= ['vamsys' => ['phase' => 'Arrived', 'booking_only' => true,
                    'completed' => true, 'connections' => null] + $leg];
            }
        }
        [$arrivedLinks, $arrivedSessions] = FlightMatching::arrivedLinks(
            $bookingRows, $tracks, $previousFlights, $previousSnapshot['arrived_sessions'] ?? [], $history);
        foreach ($bookingRows as $key => $row) {
            if (!empty($row['vamsys']['completed']) && empty($arrivedLinks[$key])) {
                unset($bookingRows[$key]);
            }
        }
        return [$arrivedLinks, $arrivedSessions];
    }

    private function project(FlightFeeds $input, array &$matches, array $si, array &$previews,
        ?Airports $airports, int $now): array
    {
        $result = $feeds = [];
        $bookings = $input->bookings;
        foreach ($input->rows as $key => $row) {
            foreach ($row as $source => $data) {
                if ($source !== 'vamsys') {
                    $feeds[$source][$key] = $data;
                } elseif (empty($data['session']) || (!$input->sources['vamsys'] && !isset($bookings[$data['session']]))) {
                    // Live bookings are projected below, including merged shared cockpits.
                    $result[$key]['vamsys'] = $data;
                }
            }
        }
        foreach ($bookings as $id => $b) {
            $call = $b['callsign'];
            $row = [];
            $atc = [];
            foreach (['vatsim', 'ivao'] as $source) {
                $m = $matches[$source][$id] ?? null;
                if (!$m) {
                    continue;
                }
                $atc = $m;
                if (!$m['ready'] && empty($m['provisional'])) {
                    $b['no_live_telex'] = true;
                    if (!empty($m['confirmed'])) {
                        $b['network'] = strtoupper($source);
                        if (isset($m['missing_since']) && !empty($b['airborne']) && empty($b['landed']) && empty($b['crew'])) {
                            $b['hoppie_hold'] = $m['session'];
                        }
                    }
                    continue;
                }
                $key = $m['key'];
                $call = self::callsign($key);
                $row[$source] = $feeds[$source][$key];
                if (!empty($m['drift']['warning'])) {
                    $row[$source]['position_warning'] = true;
                }
                unset($feeds[$source][$key]);
                $b['network'] = strtoupper($source);
                if (!$m['ready']) {
                    $row[$source]['provisional'] = true;
                    $b['no_live_telex'] = true;
                }
                if (!empty($m['next_leg']) && $source === 'vatsim') {
                    $row[$source]['viff_session'] = FlightMatching::legSession($row[$source]['viff_session'], (string) $id);
                }
                if (isset($m['former'])) {
                    $b['former_callsign'] = $m['former'];
                }
            }
            if (!empty($si[$id]['ready'])) {
                $key = $si[$id]['key'];
                $row['sayintentions'] = $feeds['sayintentions'][$key];
                if (!empty($si[$id]['drift']['warning'])) {
                    $row['sayintentions']['position_warning'] = true;
                }
                unset($feeds['sayintentions'][$key]);
            }
            FlightDestination::apply($b, $row, $atc, $si[$id] ?? [], $airports, $now);
            if (!empty($atc['ready'])) {
                $matches[strtolower($b['network'])][$id]['pending'] = $b['diversion_pending'];
            }
            unset($b['position'], $b['parked'], $b['scheduled_checks']);
            $key = isset($result[$call]) ? $call . ':booking-' . $id : $call;
            if (!isset($row['ivao']) && !isset($row['vatsim'])
                && (isset($feeds['vatsim'][$call]) || isset($feeds['ivao'][$call . ':ivao']))) {
                $b['no_live_telex'] = true;
            }
            $result[$key] = ['vamsys' => $b] + $row;
            foreach ($matches as $source => $entries) {
                $m = $entries[$id] ?? null;
                if (!empty($m['waiting_for_position'])) {
                    $previews[$key]['vamsys'][$source] = self::confirmedPreview($m);
                } elseif (isset($m['key']) && !$m['ready'] && empty($m['confirmed']) && empty($m['interrupted'])
                    && ($source === 'sayintentions' || in_array($m['mode'] ?? '', ['taxi', 'check', 'airborne'], true))) {
                    $previews[$key]['vamsys'][$source] = self::callsign($m['key']);
                }
            }
        }
        $linked = $pending = [];
        foreach ($si as $m) {
            if (!$m['ready'] && isset($m['standalone']) && (empty($m['interrupted']) || !empty($m['waiting_for_position']))) {
                [$source, $key] = $m['standalone'];
                $pending[$source][$key] = empty($m['waiting_for_position']) ? self::callsign($m['key']) : self::confirmedPreview($m);
            }
            if ($m['ready'] && isset($m['standalone'])) {
                [$source, $key] = $m['standalone'];
                $linked[$source][$key] = $feeds['sayintentions'][$m['key']];
                if (!empty($m['drift']['warning'])) {
                    $linked[$source][$key]['position_warning'] = true;
                }
                unset($feeds['sayintentions'][$m['key']]);
            }
        }
        foreach (['vatsim', 'ivao', 'sayintentions'] as $source) {
            foreach ($feeds[$source] ?? [] as $key => $data) {
                $call = self::callsign($key);
                $target = isset($result[$call]) ? $call . ':' . $source : $call;
                $result[$target] = [$source => $data];
                if (isset($pending[$source][$key])) {
                    $previews[$target][$source]['sayintentions'] = $pending[$source][$key];
                }
                if (isset($linked[$source][$key])) {
                    $result[$target]['sayintentions'] = $linked[$source][$key];
                }
            }
        }
        $this->holdUnavailableBookings($input, $matches, $result, $previews, $now);
        // Keep a held track out of the history registry while its operational match is unavailable.
        foreach ($previews as $owners) {
            foreach ($owners as $pending) {
                foreach ($pending as $source => $preview) {
                    if (!is_array($preview)) {
                        continue;
                    }
                    $child = self::sourceRowKey($result, $preview['callsign'], $source);
                    if (($result[$child][$source]['session'] ?? null) === $preview['session']
                        && count($result[$child]) === 1 && !isset($previews[$child])) {
                        $result[$child][$source]['provisional'] = true;
                    }
                }
            }
        }
        return $result;
    }

    private static function sourceRowKey(array $rows, string $callsign, string $source): string
    {
        return isset($rows[$callsign][$source]) ? $callsign : $callsign . ':' . $source;
    }

    private static function confirmedPreview(array $match, bool $waiting = true): array
    {
        return ['callsign' => self::callsign($match['key']), 'session' => $match['session'], 'waiting' => $waiting];
    }

    private function holdUnavailableBookings(FlightFeeds $input, array $matches, array $rows, array &$previews, int $now): void
    {
        $anchors = [];
        foreach (['vatsim', 'ivao', 'sayintentions'] as $source) {
            if (empty($input->sources[$source])) {
                continue;
            }
            foreach ($matches[$source] ?? [] as $id => $match) {
                if (empty($match['confirmed']) || !empty($match['ready']) || isset($input->bookings[$id])) {
                    continue;
                }
                $track = $input->tracks[$source][$match['key']] ?? null;
                if ($track === null || !FlightMatching::fresh($track, $now)) {
                    continue;
                }
                $booking = $rows[$match['booked']]['vamsys'] ?? [];
                if ($booking === []) {
                    if (($match['last_seen'] ?? 0) <= $now - 2 * $this->liveDataMaxAgeSeconds) {
                        continue;
                    }
                    $booking = $input->prior['vamsys'][$match['booked']] ?? ['airborne' => MatchRules::airborne($track)];
                }
                if (($booking['session'] ?? (string) $id) !== (string) $id
                    || !FlightMatching::sameTrackedLeg($match, $track, $booking)) {
                    continue;
                }
                $call = self::callsign($match['key']);
                $target = self::sourceRowKey($rows, $call, $source);
                if (!isset($rows[$target][$source]) || isset($rows[$target]['vamsys'])) {
                    continue;
                }
                if (!isset($anchors[$id])) {
                    $anchors[$id] = [$target, $source];
                    $previews[$target][$source]['vamsys'] = ['callsign' => $match['booked'], 'session' => (string) $id, 'waiting' => true];
                    continue;
                }
                [$anchor, $owner] = $anchors[$id];
                if ($anchor !== $target) {
                    $previews[$anchor][$owner][$source] = self::confirmedPreview($match, waiting: false);
                }
            }
        }
    }

    public static function callsign(string $flightKey): string
    {
        return explode(':', $flightKey, 2)[0];
    }

    public static function hoppieRoute(array $flight): ?string
    {
        return match (true) {
            isset($flight['ivao']) => Hoppie::IVAO,
            isset($flight['vatsim']) => Hoppie::VATSIM,
            ($flight['vamsys']['network'] ?? '') === 'IVAO' => Hoppie::IVAO,
            ($flight['vamsys']['network'] ?? '') === 'VATSIM' => Hoppie::VATSIM,
            default => null,
        };
    }

    public static function lookupKey(string $value): string
    {
        $key = strtoupper($value);
        if (preg_match('/^([A-Z0-9_-]+):BOOKING-([0-9]+)$/D', $key, $parts)) {
            return $parts[1] . ':booking-' . $parts[2];
        }
        if (preg_match('/^([A-Z0-9_-]+):(IVAO|VATSIM|SAYINTENTIONS)$/D', $key, $parts)) {
            return $parts[1] . ':' . strtolower($parts[2]);
        }
        return $key;
    }
}
