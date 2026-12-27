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
            foreach ($snapshot['flights'] as &$row) {
                RecipientResolver::apply($row, $aliases[$row['vamsys']['network'] ?? ''] ?? []);
            }
            unset($row);
        }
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
                    && !isset($booking['sayintentions']['arrival'])) {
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
        return $snapshot;
    }

    public static function forFlightList(?array $snapshot): ?array
    {
        if ($snapshot === null) {
            return null;
        }
        $snapshot['hidden_planless_callsigns'] = [];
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
    ): array {
        $now ??= time();
        $previousSnapshot = $this->cache->cached(self::CACHE_KEY);
        $matchState = $this->cache->cached(self::MATCH_CACHE_KEY) ?? [];
        $previousMatches = $matchState['matches'] ?? [];
        $scheduledChecks = $matchState['scheduled_checks'] ?? [];
        $history = $matchState['history'] ?? [];
        foreach ($history as &$entries) {
            $entries = array_filter($entries, static fn (array $match): bool =>
                ($match['last_seen'] ?? 0) >= $now - FlightMatching::RECONNECT_SECONDS);
        }
        unset($entries);
        $previousFlights = $previousSnapshot['flights'] ?? [];
        $priorBySource = [];
        foreach ($previousFlights as $key => $flight) {
            foreach ($flight as $source => $details) {
                $priorBySource[$source][$details['callsign'] ?? self::callsign($key)] = $details;
            }
        }
        $sources = ['vamsys' => true];
        $rows = [];
        $bookings = [];
        $tracks = [];
        $lookupAvailable = true;
        try {
            if ($flightMap instanceof ApiFailure) {
                throw $flightMap;
            }
            foreach ($flightMap ?? $vamsys->flights() as $flight) {
                $callsign = $this->companyCallsign($prefixes, $flight['booking']['callsign'] ?? null);
                if ($callsign === null) {
                    continue;
                }
                $username = strtoupper((string) ($flight['pilot']['username'] ?? ''));
                $name = $username;
                if ($lookupAvailable) {
                    try {
                        $name = $vamsys->pilotName($username) ?: $username;
                    } catch (ApiFailure $error) {
                        $lookupAvailable = false;
                        $report($error->getMessage(), $error);
                    }
                }
                $progress = $flight['progress'] ?? [];
                $phase = FlightPhase::vamsys($flight);
                $phaseKey = strtolower($phase ?? '');
                $taxiIn = FlightPhase::taxiIn($phase);
                $ata = $taxiIn ? null : FlightPhase::utcTime($progress['ata'] ?? null);
                $landed = $taxiIn || $ata !== null || in_array($phaseKey, ['arrived', 'on blocks', 'completed'], true);
                $airborne = in_array($phaseKey, ['airborne', 'departing', 'takeoff', 'taking off', 'take off', 'climb', 'climbing',
                    'cruise', 'cruising', 'descending', 'arriving', 'approach', 'landing'], true)
                    || (!empty($progress['atd']) && $phaseKey !== 'preflight' && !FlightPhase::taxiOut($phase));
                $departure = icaoCode($flight['departureAirport']['icao'] ?? null);
                $arrival = icaoCode($flight['arrivalAirport']['icao'] ?? null);
                $prior = $priorBySource['vamsys'][$callsign] ?? [];
                $session = (string) ($flight['bookingId'] ?? '');
                $flightId = $flight['flightId'] ?? $flight['flight_id'] ?? null;
                $sameLeg = $session !== '' && ($prior['session'] ?? null) === $session
                    && ($prior['departure'] ?? null) === $departure && ($prior['flight_id'] ?? null) === $flightId;
                $events = $sameLeg ? array_intersect_key($prior, array_flip([
                    'assigned_ctot', 'off_source', 'off_blocks_at', 'takeoff_at', 'takeoff_source', 'landing_at', 'landing_source',
                ])) : [];
                if (($prior['session'] ?? null) !== $session || ($prior['flight_id'] ?? null) !== $flightId
                    || ($prior['departure'] ?? null) !== $departure
                    || ($prior['arrival'] ?? null) !== $arrival
                    || !empty($prior['landed']) || ($session === '' && $flightId === null
                        && ($prior['atd'] ?? null) !== FlightPhase::utcTime($progress['atd'] ?? null))) {
                    $prior = [];
                }
                $cruise = $airborne && !$landed ? FlightForecast::cruiseCount($phase, $prior, $now) : 0;
                $estimate = $airborne && !$landed && !FlightForecast::initialClimb($phase, $cruise)
                    ? AircraftSpeeds::landing($flight['aircraft']['code'] ?? null, $progress['distanceRemaining'] ?? null, $progress['groundSpeed'] ?? null, $now)
                    : null;
                $rowKey = isset($rows[$callsign]['vamsys']) ? $callsign . ':booking-' . $session : $callsign;
                $rows[$rowKey]['vamsys'] = [
                    'stamp' => $now, 'cruise_count' => $cruise,
                    'sta_at' => FlightPhase::timestamp($progress['sta'] ?? null),
                    'callsign' => $callsign,
                    'departure' => $departure,
                    'arrival' => $arrival,
                    'name' => $name,
                    'username' => $username,
                    'registration' => strtoupper((string) ($flight['aircraft']['registration'] ?? '')),
                    'aircraft' => $flight['aircraft']['code'] ?? null,
                    'std' => FlightPhase::utcTime($progress['std'] ?? null),
                    'atd' => FlightPhase::utcTime($progress['atd'] ?? null),
                    'off_blocks_at' => $events['off_blocks_at'] ?? $prior['off_blocks_at']
                        ?? (FlightPhase::taxiOut($phase) && empty($progress['atd']) ? $now : null),
                    'sta' => FlightPhase::utcTime($progress['sta'] ?? null),
                    'distance' => $progress['distanceRemaining'] ?? null,
                    'groundspeed' => $progress['groundSpeed'] ?? null,
                    'altitude' => $progress['altitude'] ?? null,
                    'phase' => $phase,
                    'eobt' => FlightPhase::utcTime($progress['eobt'] ?? $flight['booking']['eobt'] ?? null),
                    'eta_at' => FlightPhase::timestamp($progress['eta'] ?? null),
                    'scheduled_off_blocks_at' => FlightPhase::timestamp($progress['eobt'] ?? $flight['booking']['eobt'] ?? $progress['std'] ?? null),
                    'eta' => FlightPhase::utcTime($progress['eta'] ?? null),
                    'ata' => $ata,
                    'eldt_at' => $estimate, 'taxi_in' => $taxiInMinutes, 'taxi_out' => $taxiOutMinutes,
                    'landed' => $landed,
                    'airborne' => $airborne,
                    'route_progress' => FlightPhase::vamsysRouteProgress($progress, $airborne, $landed),
                    'flight_id' => $flightId, 'session' => $session,
                    'network' => strtoupper((string) ($flight['booking']['network'] ?? '')),
                ];
                $rows[$rowKey]['vamsys'] += $events;
                $id = $rows[$rowKey]['vamsys']['session'];
                if ($id !== '') {
                    $bookings[$id] = $rows[$rowKey]['vamsys'] + [
                        'parked' => is_numeric($progress['groundSpeed'] ?? null) && (float) $progress['groundSpeed'] === 0.0
                            && in_array($phaseKey, ['preflight', 'parked', 'on ground'], true),
                        'position' => [$progress['latitude'] ?? null, $progress['longitude'] ?? null],
                    ];
                }
            }
        } catch (ApiFailure $error) {
            $sources['vamsys'] = false;
            $report($error->getMessage(), $error);
        }
        $networks = [];
        if ($vatsim->enabled()) {
            $networks['vatsim'] = fn (): array => $vatsim->data()['pilots'];
        }
        if ($ivao !== null) {
            $networks['ivao'] = $ivao->flights(...);
        }
        foreach ($networks as $source => $load) {
            $sources[$source] = true;
            $tracks[$source] = [];
            try {
                foreach ($load() as $pilot) {
                    $callsign = $this->companyCallsign($prefixes, $pilot['callsign'] ?? null);
                    if ($callsign === null) {
                        continue;
                    }
                    $key = $source === 'ivao' ? $callsign . ':ivao' : $callsign;
                    $previousSample = $priorBySource[$source][$callsign]['sample'] ?? [];
                    try {
                        $sample = FlightPhase::vatsim($pilot, $previousSample, $airports, $now);
                    } catch (ApiFailure $error) {
                        $report($error->getMessage(), $error);
                        $airports = null;
                        $sample = FlightPhase::vatsim($pilot, $previousSample, null, $now);
                    }
                    $rows[$key][$source] = [
                        'callsign' => $callsign,
                        'has_flight_plan' => $pilot['has_flight_plan'] ?? false,
                        'departure' => icaoCode($pilot['departure'] ?? null),
                        'arrival' => icaoCode($pilot['arrival'] ?? null),
                        'cid' => (int) ($pilot['cid'] ?? 0),
                        'name' => $pilot['name'] ?? '',
                        'aircraft' => $pilot['aircraft'] ?? null,
                        'alternate' => icaoCode($pilot['alternate'] ?? null),
                        'flight_rules' => $pilot['flight_rules'] ?? null,
                        'route' => $pilot['route'] ?? null,
                        'remarks' => $pilot['remarks'] ?? null,
                        'altitude' => $pilot['altitude'] ?? null,
                        'groundspeed' => $pilot['groundspeed'] ?? null,
                        'heading' => $pilot['heading'] ?? null,
                        'squawk' => $pilot['squawk'] ?? null,
                        'assigned_squawk' => $pilot['assigned_squawk'] ?? null,
                        'session' => is_string($pilot['logon_time'] ?? null) ? $pilot['logon_time'] : '',
                        'eobt' => FlightPhase::utcTime($pilot['eobt'] ?? null),
                        'filed_eta' => FlightPhase::filedArrival($pilot['eobt'] ?? null, $pilot['enroute_time'] ?? null),
                        'sample' => $sample, 'taxi_in' => $taxiInMinutes, 'taxi_out' => $taxiOutMinutes,
                    ];
                    if ($source === 'vatsim') {
                        $rows[$key][$source]['viff_session'] = Viff::flightSession($pilot);
                        $destination = $rows[$key][$source]['arrival'];
                        if ($ukcp !== null && $destination !== null && !empty($sample['airborne'])
                            && empty($sample['ground_at_destination']) && ($sample['distance'] ?? INF) <= 150) {
                            try {
                                $rows[$key][$source]['ukcp'] = $ukcp->lookup($destination, $callsign);
                            } catch (ApiFailure $error) {
                                $report($error->getMessage(), $error);
                                $ukcp = null;
                            }
                        }
                    }
                    // A planless VATSIM position has no airport reference. Require the parked Pegasus fix too.
                    $ground = $source === 'ivao' ? ($pilot['on_ground'] ?? null) === true
                        : !empty($sample['ground_at_origin']) || !empty($sample['ground_at_destination'])
                            || empty($rows[$key][$source]['has_flight_plan']);
                    $pilotId = $source === 'ivao' ? ($pilot['pilot_id'] ?? null) : ($pilot['cid'] ?? null);
                    $tracks[$source][$key] = $rows[$key][$source] + [
                        'pilot_id' => (is_int($pilotId) || is_string($pilotId)) && ctype_digit((string) $pilotId)
                            && (int) $pilotId > 0 ? (string) $pilotId : null,
                        'at_origin' => !empty($sample['ground_at_origin']),
                        'departure_ground' => $source === 'vatsim' ? !empty($sample['ground_at_origin'])
                            : $ground && (empty($sample['ground_at_destination']) || !empty($sample['ground_at_origin'])),
                        'on_ground' => $ground && is_numeric($pilot['groundspeed'] ?? null)
                            && $pilot['groundspeed'] >= 0 && $pilot['groundspeed'] < 45,
                        'parked' => $ground && is_numeric($pilot['groundspeed'] ?? null) && (float) $pilot['groundspeed'] === 0.0,
                        'position' => [$pilot['latitude'] ?? null, $pilot['longitude'] ?? null],
                        'stamp' => FlightPhase::timestamp($pilot['last_updated'] ?? null),
                    ];
                }
            } catch (ApiFailure $error) {
                $sources[$source] = false;
                $report($error->getMessage(), $error, $source === 'ivao' ? 'IVAO feed' : null);
            }
        }
        try {
            $vatsimCallsigns = array_keys(array_filter($rows, static fn (array $flight): bool => isset($flight['vatsim'])));
            foreach ($vatsim->audioFrequencies($vatsimCallsigns) as $callsign => $frequencies) {
                $rows[$callsign]['vatsim']['frequencies'] = $frequencies;
            }
        } catch (ApiFailure $error) {
            $report($error->getMessage(), $error);
        }
        if ($sayFlights !== null) {
            $sources['sayintentions'] = true;
            $tracks['sayintentions'] = [];
            try {
                foreach ($sayFlights() as $flight) {
                    $callsign = $this->companyCallsign($prefixes, $flight['flight_icao'] ?? null);
                    if ($callsign !== null) {
                        $duplicate = isset($rows[$callsign]['sayintentions']);
                        [$departure, $arrival] = SayIntentions::trackerAirports($flight);
                        $rows[$callsign]['sayintentions'] = [
                            'callsign' => $callsign,
                            'departure' => $departure,
                            'arrival' => $arrival,
                            'name' => $flight['displayname'] ?? '',
                            'aircraft' => $flight['aircraft_icao'] ?? null,
                            'registration' => $flight['tail_number'] ?? null,
                            'route' => $flight['flight_plan_route'] ?? null,
                            'flight_rules' => $flight['flight_rules'] ?? null,
                            'altitude' => $flight['altitude'] ?? null,
                            'taxi_in' => $taxiInMinutes,
                            'airspeed' => $flight['airspeed'] ?? null,
                            'heading' => $flight['heading'] ?? null,
                            'assigned_squawk' => $flight['assigned_transponder'] ?? null,
                            'recipient' => $sayTelexEnabled && !isset($rows[$callsign]['sayintentions'])
                                ? SayIntentions::trackerRecipient($flight) : null,
                            'sample' => FlightPhase::sayIntentions($flight, $priorBySource['sayintentions'][$callsign]['sample'] ?? [], $now),
                            'session' => (string) ($flight['flight_id'] ?? ''),
                        ];
                        $speed = $flight['airspeed'] ?? null;
                        $height = $flight['altitude_agl'] ?? null;
                        if ($duplicate) {
                            unset($tracks['sayintentions'][$callsign]);
                        } else {
                            $tracks['sayintentions'][$callsign] = $rows[$callsign]['sayintentions'] + [
                                'on_ground' => is_numeric($height) && $height >= 0 && $height <= 50
                                    && is_numeric($speed) && $speed >= 0 && $speed < 45,
                                'ground_unknown' => (!is_numeric($height) || !is_numeric($speed))
                                    && (!is_numeric($height) || ($height >= 0 && $height <= 50))
                                    && (!is_numeric($speed) || ($speed >= 0 && $speed < 45)),
                                'parked' => is_numeric($speed) && (float) $speed === 0.0
                                    && is_numeric($height) && $height >= 0 && $height <= 50,
                                'position' => [$flight['lat'] ?? null, $flight['lon'] ?? null],
                                // The active-flights feed is fetched afresh, with no position timestamp.
                                'stamp' => $now,
                            ];
                        }
                    }
                }
            } catch (ApiFailure $error) {
                $sources['sayintentions'] = false;
                $report($error->getMessage(), $error);
            }
        }
        $crews = $sources['vamsys'] ? FlightMatching::crews($bookings, $matchState['crews'] ?? [], $now)
            : ($matchState['crews'] ?? []);
        foreach ($rows as $key => $row) {
            if (!empty($row['vamsys']['session']) && !isset($bookings[$row['vamsys']['session']])) {
                unset($rows[$key]['vamsys']);
            }
        }
        foreach ($bookings as $id => &$booking) {
            $booking['scheduled_checks'] = $scheduledChecks[$id] ?? [];
        }
        unset($booking);
        $previousLegs = FlightMatching::previousLegs($history, $bookings, $tracks, []);
        $matches = FlightMatching::correlate($bookings, $tracks, $previousMatches, $now, $previousLegs, $sources);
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
        if (!$sources['vamsys']) {
            foreach ($previousMatches as $source => $pending) {
                if (isset($sources[$source])) {
                    $matches[$source] = FlightMatching::retainUnverified($pending, $now);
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
        $checked = [];
        foreach ($sources as $source => $available) {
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
            foreach ($previousFlights as $callsign => $flight) {
                if (isset($flight[$source])) {
                    $key = ($flight[$source]['callsign'] ?? self::callsign($callsign)) . ($source === 'ivao' ? ':ivao' : '');
                    $rows[$key][$source] = $flight[$source];
                    // Drop time-sensitive advice when retaining an older track.
                    unset($rows[$key][$source]['ukcp'], $rows[$key][$source]['connections']);
                }
            }
        }
        $rows = self::project($rows, $bookings, $matches, $si);
        $pendingLinks = [];
        // Keep presentation-only links out of the worker's flight snapshot.
        foreach ($bookings as $id => $booking) {
            $callsign = $booking['callsign'];
            if (is_numeric($booking['position'][0]) && is_numeric($booking['position'][1])) {
                foreach (array_keys($booking['scheduled_checks']) as $source) {
                    $networkKey = $source === 'ivao' ? $callsign . ':ivao' : $callsign;
                    if (isset($tracks[$source][$networkKey]) && empty($matches[$source][$id]['ready'])) {
                        $scheduledChecks[$id][$source] = '';
                    }
                }
                continue;
            }
            foreach ($booking['scheduled_checks'] as $source => $session) {
                $networkKey = $source === 'ivao' ? $callsign . ':ivao' : $callsign;
                $track = $tracks[$source][$networkKey] ?? null;
                if (($track['session'] ?? null) === $session && FlightMatching::canPreviewScheduled($booking, $track, $now, $source)) {
                    $pendingLinks[$callsign][$source] = $callsign . ':' . $source;
                }
            }
        }
        foreach ($rows as $callsign => &$flight) {
            foreach ($flight as $source => &$details) {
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
        }
        unset($flight);
        foreach ($rows as &$row) {
            $this->applyViff($row, $now);
            // Keep event times with the matched booking if the network disconnects before on-block.
            if (empty($row['vamsys']['session'])) {
                continue;
            }
            foreach (['vatsim' => 'VATSIM', 'ivao' => 'IVAO', 'sayintentions' => 'SI'] as $source => $name) {
                if (!isset($row[$source]['sample']) || !empty($row[$source]['provisional'])) {
                    continue;
                }
                foreach (['off_blocks_at' => 'off_source', 'takeoff_at' => 'takeoff_source', 'landing_at' => 'landing_source'] as $field => $origin) {
                    $stamp = $row[$source]['sample'][$field] ?? null;
                    if ($stamp !== null && $stamp < ($row['vamsys'][$field] ?? PHP_INT_MAX)) {
                        $row['vamsys'][$field] = $stamp;
                        $row['vamsys'][$origin] = $name;
                    }
                }
            }
        }
        unset($row);
        $bookingBoard = $includeBookings ? new BookingBoard($this->cache, $vamsys) : null;
        $bookingRows = $bookingBoard?->publish(
            $rows, $prefixes, $report, $now, FlightMatching::confirmedLandings($history, $tracks, $now)) ?? [];
        foreach ($bookingRows as &$scheduled) {
            $scheduled['vamsys']['taxi_out'] = $taxiOutMinutes;
            $scheduled['vamsys']['taxi_in'] = $taxiInMinutes;
        }
        unset($scheduled);
        $links = $sources['vamsys'] ? FlightMatching::scheduledLinks(
            $bookingRows, $tracks, $bookings, $previousLegs, $now) : [];
        foreach (($previousSnapshot['bookings'] ?? []) + $previousFlights as $prior) {
            $leg = $prior['vamsys'] ?? [];
            $id = $leg['session'] ?? '';
            if ($bookingBoard !== null && $id !== '' && !isset($bookings[$id]) && !empty($leg['landed'])) {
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
            'sources' => $sources,
            'checked' => $checked,
            'flights' => $rows,
            'bookings' => $bookingRows,
            'booking_links' => $links + $pendingLinks + $arrivedLinks,
            'arrived_sessions' => $arrivedSessions,
            'previous_legs' => $previousLegs,
        ], 2 * $this->liveDataMaxAgeSeconds);
        return $matches;
    }

    private static function project(array $rows, array $bookings, array $matches, array $si): array
    {
        $result = $feeds = [];
        foreach ($rows as $key => $row) {
            foreach ($row as $source => $data) {
                if ($source !== 'vamsys') {
                    $feeds[$source][$key] = $data;
                } elseif (empty($data['session']) || !isset($bookings[$data['session']])) {
                    $result[$key]['vamsys'] = $data;
                }
            }
        }
        foreach ($bookings as $id => $b) {
            $call = $b['callsign'];
            $row = [];
            unset($b['position'], $b['parked'], $b['scheduled_checks']);
            foreach (['vatsim', 'ivao'] as $source) {
                $m = $matches[$source][$id] ?? null;
                if (!$m) {
                    continue;
                }
                if (!$m['ready'] && empty($m['provisional'])) {
                    $b['no_live_telex'] = true;
                    if (!empty($m['confirmed'])) {
                        $b['network'] = strtoupper($source);
                        if (($m['destination'] ?? $b['arrival']) !== $b['arrival']) {
                            $b['original_arrival'] = $b['arrival'];
                            $b['arrival'] = $m['destination'];
                            $b['diversion_pending'] = true;
                            foreach (['sta', 'sta_at', 'eta', 'eta_at', 'eldt_at', 'distance', 'route_progress'] as $field) {
                                $b[$field] = null;
                            }
                        }
                    }
                    continue;
                }
                $key = $m['key'];
                $call = self::callsign($key);
                $row[$source] = $feeds[$source][$key];
                unset($feeds[$source][$key]);
                $b['network'] = strtoupper($source);
                if (!$m['ready']) {
                    $row[$source]['provisional'] = true;
                    $b['no_live_telex'] = true;
                }
                if (!empty($m['next_leg']) && $source === 'vatsim') {
                    $row[$source]['viff_session'] = FlightMatching::legSession($row[$source]['viff_session'], (string) $id);
                }
                $dest = $m['candidate'] ?? $m['destination'];
                $b['diversion_pending'] = $m['pending'];
                if ($dest !== $b['arrival']) {
                    $b['original_arrival'] = $b['arrival'];
                    $b['arrival'] = $dest;
                    $sample = $row[$source]['sample'];
                    $b['distance'] = $sample['distance'] ?? null;
                    $b['route_progress'] = $sample['route_progress'] ?? null;
                    foreach (['sta', 'sta_at', 'eta', 'eta_at', 'eldt_at'] as $field) {
                        $b[$field] = null;
                    }
                }
                $row[$source]['arrival'] = $dest;
                if ($m['pending']) {
                    unset($row[$source]['ukcp']);
                }
                if (isset($m['former'])) {
                    $b['former_callsign'] = $m['former'];
                }
            }
            if (!empty($si[$id]['ready'])) {
                $key = $si[$id]['key'];
                $row['sayintentions'] = $feeds['sayintentions'][$key];
                unset($feeds['sayintentions'][$key]);
            }
            $key = isset($result[$call]) ? $call . ':booking-' . $id : $call;
            if (isset($feeds['vatsim'][$call]) || isset($feeds['ivao'][$call . ':ivao'])) {
                if (!isset($row['ivao']) && !isset($row['vatsim'])) {
                    $b['no_live_telex'] = true;
                }
            }
            $result[$key] = ['vamsys' => $b] + $row;
        }
        $linked = [];
        foreach ($si as $m) {
            if ($m['ready'] && isset($m['standalone'])) {
                [$source, $key] = $m['standalone'];
                $linked[$source][$key] = $feeds['sayintentions'][$m['key']];
                unset($feeds['sayintentions'][$m['key']]);
            }
        }
        foreach (['vatsim', 'ivao', 'sayintentions'] as $source) {
            foreach ($feeds[$source] ?? [] as $key => $data) {
                $call = self::callsign($key);
                $target = isset($result[$call]) ? $call . ':' . $source : $call;
                $result[$target] = [$source => $data];
                if (isset($linked[$source][$key])) {
                    $result[$target]['sayintentions'] = $linked[$source][$key];
                }
            }
        }
        return $result;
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

    private function companyCallsign(array $prefixes, mixed $callsign): ?string
    {
        if (!is_string($callsign) || !preg_match(Hoppie::STATION_PATTERN, strtoupper($callsign))) {
            return null;
        }
        $callsign = strtoupper($callsign);
        foreach ($prefixes as $prefix) {
            if (str_starts_with($callsign, $prefix)) {
                return $callsign;
            }
        }
        return null;
    }
}
