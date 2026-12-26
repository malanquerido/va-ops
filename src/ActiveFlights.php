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
                $session = $flight['vatsim']['viff_session'] ?? null;
                if ($session !== null) {
                    $times = $this->delivery->viffTimings($session);
                    if (!$times['airborne']) {
                        foreach (['tobt', 'tsat', 'ctot'] as $name) {
                            if (isset($times[$name]) && ($name !== 'tsat' || $times['is_cdm'] !== false)) {
                                $flight['vatsim'][$name] = $times[$name] . 'Z';
                            }
                        }
                    }
                }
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
                        $networkKey = $callsign;
                    }
                    $track = $snapshot['flights'][$networkKey][$source] ?? null;
                    if ($track === null || isset($snapshot['flights'][$networkKey]['vamsys'])) {
                        continue;
                    }
                    if (isset($snapshot['bookings'][$key])) {
                        $snapshot['bookings'][$key][$source] = $track;
                    } elseif (isset($snapshot['flights'][$key]['vamsys'])) {
                        $snapshot['flights'][$key][$source] = $track;
                        if (!empty($snapshot['si_previews'][$key]) && $source === 'sayintentions') {
                            unset($snapshot['flights'][$key][$source]['recipient']);
                        } else {
                            $snapshot['flights'][$key]['vamsys']['no_live_telex'] = true;
                        }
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

    /** @return array{label: string, value: string, estimated: bool, description: string, basis?: ?string, forecast?: array}|null */
    public static function timing(array $flight, array $sources): ?array
    {
        $flight = array_intersect_key($flight, array_filter($sources));
        $vamsys = $flight['vamsys'] ?? [];
        $network = $flight['vatsim'] ?? $flight['ivao'] ?? [];
        $sample = $network['sample'] ?? [];
        $landingAt = $sample['landing_at'] ?? $flight['sayintentions']['sample']['landing_at'] ?? null;
        if (!empty($vamsys['landed']) || $landingAt !== null) {
            $ata = $vamsys['ata'] ?? null;
            $observed = $ata === null && $landingAt !== null;
            return ['label' => $observed ? 'ALDT' : 'ATA', 'value' => $ata ?? ($landingAt === null ? '—' : gmdate('Hi', $landingAt) . 'Z'),
                'estimated' => $observed, 'description' => $observed
                    ? 'Actual landing time (ALDT), approximated from the first ground observation.' : 'Actual time of arrival (ATA).'];
        }
        $forecast = FlightForecast::arrival($flight);
        if (!empty($vamsys['airborne']) || !empty($sample['airborne']) || !empty($flight['sayintentions']['sample']['airborne'])) {
            $label = $vamsys === [] && isset($forecast['eldt']) ? 'ELDT' : 'ETA';
            return ['label' => $label, 'value' => $label === 'ELDT' ? $forecast['eldt'] : ($forecast['value'] ?? '—'),
                'estimated' => false, 'forecast' => $forecast,
                'basis' => $forecast['basis'] ?? null,
                'description' => ($label === 'ELDT' ? 'Estimated landing time (ELDT).' : 'Estimated time of arrival (ETA).')
                    . ($forecast ? ' Based on ' . $forecast['basis'] . '.' : '')];
        }
        $departure = FlightForecast::departure($flight);
        $basis = $departure['label'] ?? null;
        if ($departure === null && !isset($vamsys['sta'])) {
            return null;
        }
        $timing = [
            'label' => match ($basis) {
                'TSAT', 'ATD' => $basis,
                null => 'STD',
                default => 'OBT',
            },
            'value' => $departure['value'] ?? $vamsys['std'] ?? '—', 'estimated' => false,
            'description' => match ($basis) {
                'TOBT' => 'Target off-block time (TOBT) from vIFF.',
                'TSAT' => 'Target start-up approval time (TSAT) from vIFF.',
                'ATD' => 'Actual departure time (ATD) from vAMSYS.',
                'EOBT' => 'Estimated off-block time (EOBT) from the flight plan.',
                default => 'Scheduled departure time (STD).',
            },
        ];
        if ($forecast !== null && isset($vamsys['sta'])) {
            $timing['forecast'] = $forecast;
        }
        return $timing;
    }

    public function publish(
        array|ApiFailure|null $flightMap,
        Vamsys $vamsys,
        Vatsim $vatsim,
        array $prefixes,
        Closure $report,
        ?Closure $sayFlights = null,
        bool $sayTelexEnabled = false,
        ?Airports $airports = null,
        ?int $now = null,
        ?Ivao $ivao = null,
        bool $includeBookings = false,
        ?Ukcp $ukcp = null,
        ?Connections $connections = null,
        int $etaBufferMinutes = 8,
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
        $bookingRows = [];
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
                $ata = FlightPhase::utcTime($progress['ata'] ?? null);
                $landed = $ata !== null || in_array($phaseKey, ['landed', 'taxiing to gate', 'arrived', 'on blocks'], true);
                $airborne = in_array($phaseKey, ['airborne', 'departing', 'takeoff', 'taking off', 'take off', 'climb', 'climbing',
                    'cruise', 'cruising', 'descending', 'arriving', 'approach', 'landing'], true)
                    || (!empty($progress['atd']) && !in_array($phaseKey, ['preflight', 'pushing', 'pushing back', 'taxiing', 'taxiing to runway'], true));
                $departure = icaoCode($flight['departureAirport']['icao'] ?? null);
                $arrival = icaoCode($flight['arrivalAirport']['icao'] ?? null);
                $prior = $priorBySource['vamsys'][$callsign] ?? [];
                $session = (string) ($flight['bookingId'] ?? '');
                $flightId = $flight['flightId'] ?? $flight['flight_id'] ?? null;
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
                $rows[$callsign]['vamsys'] = [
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
                    'eldt_at' => $estimate, 'taxi_in' => $etaBufferMinutes,
                    'landed' => $landed,
                    'airborne' => $airborne,
                    'route_progress' => FlightPhase::vamsysRouteProgress($progress, $airborne, $landed),
                    'flight_id' => $flightId, 'session' => $session,
                    'network' => strtoupper((string) ($flight['booking']['network'] ?? '')),
                ];
                $id = $rows[$callsign]['vamsys']['session'];
                if ($id !== '') {
                    $bookingRows[$callsign][] = $id;
                    $bookings[$id] = $rows[$callsign]['vamsys'] + [
                        'parked' => is_numeric($progress['groundSpeed'] ?? null) && (float) $progress['groundSpeed'] === 0.0
                            && in_array($phaseKey, ['preflight', 'parked', 'on ground', 'pushing', 'pushing back',
                                'taxiing', 'taxiing to runway', 'landed', 'taxiing to gate', 'arrived', 'on blocks'], true),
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
                        'sample' => $sample, 'taxi_in' => $etaBufferMinutes,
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
                    $ground = $source === 'ivao' ? ($pilot['on_ground'] ?? null) === true
                        : !empty($sample['ground_at_origin']) || !empty($sample['ground_at_destination']);
                    $pilotId = $source === 'ivao' ? ($pilot['pilot_id'] ?? null) : ($pilot['cid'] ?? null);
                    $tracks[$source][$key] = $rows[$key][$source] + [
                        'pilot_id' => (is_int($pilotId) || is_string($pilotId)) && ctype_digit((string) $pilotId)
                            && (int) $pilotId > 0 ? (string) $pilotId : null,
                        'at_origin' => !empty($sample['ground_at_origin']),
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
        foreach ($bookingRows as $ids) {
            if (count($ids) > 1) {
                foreach ($ids as $id) {
                    unset($bookings[$id]);
                }
            }
        }
        foreach ($bookings as $id => &$booking) {
            $booking['scheduled_checks'] = $scheduledChecks[$id] ?? [];
        }
        unset($booking);
        $previousLegs = FlightMatching::previousLegs($history, $bookings, $tracks, []);
        $matches = FlightMatching::correlate($bookings, $tracks, $previousMatches, $now, $previousLegs);
        $matches = self::combineMatches($rows, $bookings, $matches);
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
                    $history[$source][$id] = $match;
                }
            }
        }
        $previousLegs = FlightMatching::previousLegs($history, $bookings, $tracks, $matches, holdUnconfirmed: true);
        foreach ($previousLegs as $source => $callsigns) {
            foreach ($callsigns as $callsign => $_) {
                if (($rows[$callsign]['vamsys']['network'] ?? '') === strtoupper($source)) {
                    $details = $rows[$callsign]['vamsys'];
                    $rows[$callsign . ':booking-' . $details['session']]['vamsys'] = $details + ['no_live_telex' => true];
                    unset($rows[$callsign]['vamsys']);
                }
            }
        }
        $rows = array_filter($rows);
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
        // Keep separate entries when a callsign identifies different flights across feeds.
        foreach (array_keys($rows) as $key) {
            if (!isset($rows[$key]['ivao'])) {
                continue;
            }
            $callsign = self::callsign($key);
            $booking = $rows[$callsign]['vamsys'] ?? [];
            $ivaoFlight = $rows[$key]['ivao'];
            $routeMatches = $ivaoFlight['departure'] !== null && $ivaoFlight['arrival'] !== null
                && $ivaoFlight['departure'] === ($booking['departure'] ?? null)
                && $ivaoFlight['arrival'] === ($booking['arrival'] ?? null);
            if (!isset($rows[$callsign])) {
                $rows[$callsign] = $rows[$key];
                unset($rows[$key]);
            } elseif ($routeMatches && ($booking['network'] ?? '') === 'IVAO'
                && !isset($scheduledChecks[$booking['session']]['ivao'])) {
                if (isset($rows[$callsign]['vatsim']) || isset($rows[$callsign]['sayintentions'])) {
                    $rows[$key]['vamsys'] = $booking;
                    unset($rows[$callsign]['vamsys']);
                } else {
                    $rows[$callsign]['ivao'] = $ivaoFlight;
                    unset($rows[$key]);
                }
            }
        }
        $pendingLinks = [];
        $siPreviews = [];
        // Keep presentation-only links out of the worker's flight snapshot.
        foreach ($bookings as $id => $booking) {
            $callsign = $booking['callsign'];
            if (is_numeric($booking['position'][0]) && is_numeric($booking['position'][1])) {
                foreach (array_keys($booking['scheduled_checks']) as $source) {
                    $networkKey = $source === 'ivao' ? $callsign . ':ivao' : $callsign;
                    if (isset($tracks[$source][$networkKey]) && empty($matches[$source][$id]['ready'])) {
                        if ($source === 'sayintentions' && !isset($matches[$source][$id])
                            && FlightMatching::canPreviewAirborneSi($booking, $tracks[$source][$networkKey], $now)) {
                            $pendingLinks[$callsign][$source] = $callsign . ':' . $source;
                            $siPreviews[$callsign] = true;
                        }
                        $scheduledChecks[$id][$source] = '';
                    }
                }
                continue;
            }
            foreach ($booking['scheduled_checks'] as $source => $session) {
                $networkKey = $source === 'ivao' ? $callsign . ':ivao' : $callsign;
                $track = $tracks[$source][$networkKey] ?? null;
                if (($track['session'] ?? null) === $session && FlightMatching::canPreviewScheduled($booking, $track, $now)) {
                    $pendingLinks[$callsign][$source] = $callsign . ':' . $source;
                }
            }
        }
        // Same-callsign rows normally share a key. A scheduled link needs position confirmation before keeping that merge.
        foreach ($rows as $key => $flight) {
            $id = $flight['vamsys']['session'] ?? '';
            foreach ($scheduledChecks[$id] ?? [] as $source => $_) {
                if (!isset($flight[$source]) || !empty($matches[$source][$id]['ready'])) {
                    continue;
                }
                $networkKey = self::callsign($key) . ':' . $source;
                if ($networkKey !== $key) {
                    $rows[$networkKey][$source] = $flight[$source];
                    unset($rows[$key][$source]);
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
        $bookingBoard = $includeBookings ? new BookingBoard($this->cache, $vamsys) : null;
        $bookingRows = $bookingBoard?->publish(
            $rows, $prefixes, $report, $now, FlightMatching::confirmedLandings($history, $tracks, $now)) ?? [];
        $links = $sources['vamsys'] ? FlightMatching::scheduledLinks(
            $bookingRows, $tracks, $bookings, $previousLegs, $now) : [];
        [$arrivedLinks, $arrivedSessions] = FlightMatching::arrivedLinks(
            $bookingRows, $tracks, $previousFlights, $previousSnapshot['arrived_sessions'] ?? [], $history);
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
        $this->cache->store(self::MATCH_CACHE_KEY, ['matches' => $matches, 'history' => $history, 'scheduled_checks' => $scheduledChecks],
            FlightMatching::RECONNECT_SECONDS);
        if ($bookingBoard !== null && $sources['vamsys']) {
            $connections?->attach($rows, $bookingRows, $now, $bookingBoard->partial, $links);
        }
        ksort($rows, SORT_NATURAL);
        $this->cache->store(self::CACHE_KEY, [
            'updated' => $checked === [] ? $now : max($checked),
            'sources' => $sources,
            'checked' => $checked,
            'flights' => $rows,
            'bookings' => $bookingRows,
            'booking_links' => $links + $pendingLinks + $arrivedLinks,
            'si_previews' => $siPreviews,
            'arrived_sessions' => $arrivedSessions,
            'previous_legs' => $previousLegs,
        ], 2 * $this->liveDataMaxAgeSeconds);
        return $matches;
    }

    private static function combineMatches(array &$rows, array $bookings, array $matches): array
    {
        $leaders = [];
        foreach (['vatsim', 'ivao'] as $source) {
            foreach ($matches[$source] ?? [] as $id => $match) {
                $booked = $bookings[$id]['callsign'];
                $live = $match['key'];
                if ($source === 'vatsim' && $match['ready'] && !empty($match['next_leg'])) {
                    $rows[$live]['vatsim']['viff_session'] = FlightMatching::legSession($rows[$live]['vatsim']['viff_session'], (string) $id);
                }
                if ($live === $booked && $match['ready']) {
                    $leaders[$id] = $live;
                    continue;
                }
                $liveBooking = $rows[self::callsign($live)]['vamsys']['session'] ?? null;
                if (!$match['ready'] || isset($rows[$live]['vamsys'])
                    || ($booked !== self::callsign($live) && (isset($rows[$booked][$source]) || $liveBooking !== null))) {
                    $matches[$source][$id]['ready'] = false;
                    continue;
                }
                $rows[$live]['vamsys'] = $rows[$booked]['vamsys'];
                unset($rows[$booked]['vamsys']);
                if (isset($rows[$booked]['sayintentions']) && !isset($rows[$live]['sayintentions'])) {
                    $rows[$live]['sayintentions'] = $rows[$booked]['sayintentions'];
                    unset($rows[$booked]['sayintentions']);
                }
                $leaders[$id] = $live;
            }
        }
        foreach ($matches['sayintentions'] ?? [] as $id => $match) {
            $leader = $leaders[$id] ?? $bookings[$id]['callsign'];
            $key = $match['key'];
            if ($match['ready'] && !isset($rows[$leader]['sayintentions'])) {
                $rows[$leader]['sayintentions'] = $rows[$key]['sayintentions'];
                unset($rows[$key]['sayintentions']);
            }
        }
        $rows = array_filter($rows);
        return $matches;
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
