<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;

final class ActiveFlights
{
    private const CACHE_KEY = 'ops-active-flights';

    public function __construct(
        private Cache $cache,
        private int $liveDataMaxAgeSeconds = 300,
        private ?DeliveryState $delivery = null
    )
    {
    }

    public function snapshot(?int $now = null, array $enabledNetworks = []): ?array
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
                    $tobt = $this->delivery->viffTimings($session)['tobt'];
                    if ($tobt !== null) {
                        $flight['vatsim']['tobt'] = $tobt . 'Z';
                    }
                }
            }
            unset($flight);
        }
        return $snapshot;
    }

    /** @return array{label: string, value: string, estimated: bool, description: string}|null */
    public static function timing(array $flight, array $sources): ?array
    {
        $flight = array_intersect_key($flight, array_filter($sources));
        $vamsys = $flight['vamsys'] ?? [];
        $vatsim = $flight['vatsim'] ?? [];
        $network = $flight['vatsim'] ?? $flight['ivao'] ?? [];
        $sample = $network['sample'] ?? [];
        $landingAt = $sample['landing_at'] ?? $flight['sayintentions']['sample']['landing_at'] ?? null;
        if (!empty($vamsys['landed']) || $landingAt !== null) {
            $ata = $vamsys['ata'] ?? null;
            $observed = $ata === null && $landingAt !== null;
            return ['label' => 'ATA', 'value' => $ata ?? ($landingAt === null ? '—' : gmdate('Hi', $landingAt) . 'Z'),
                'estimated' => $observed, 'description' => $observed
                    ? 'First observed on the ground at the destination.' : 'Actual time of arrival (ATA).'];
        }
        if (!empty($vamsys['airborne']) || !empty($sample['airborne']) || !empty($flight['sayintentions']['sample']['airborne'])) {
            $eta = $vamsys['eta'] ?? null;
            $estimated = $vamsys['estimated_eta'] ?? $sample['eta'] ?? null;
            return ['label' => 'ETA', 'value' => $eta ?? ($estimated === null ? ($network['filed_eta'] ?? '—') : gmdate('Hi', $estimated) . 'Z'),
                'estimated' => false, 'description' => 'Estimated time of arrival (ETA).'];
        }
        $tobt = $vatsim['tobt'] ?? null;
        $obt = $tobt ?? $network['eobt'] ?? $vamsys['eobt'] ?? null;
        return $obt === null ? null : ['label' => 'OBT', 'value' => $obt, 'estimated' => false, 'description' => $tobt !== null
            ? 'Target off-block time (TOBT) from vIFF.' : 'Estimated off-block time (EOBT) from the flight plan.'];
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
    ): void {
        $now ??= time();
        $previousSnapshot = $this->cache->cached(self::CACHE_KEY);
        $previousFlights = $previousSnapshot['flights'] ?? [];
        $sources = ['vamsys' => true];
        $rows = [];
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
                $airborne = in_array($phaseKey, ['airborne', 'climbing', 'cruising', 'descending', 'arriving', 'approach', 'landing'], true)
                    || (!empty($progress['atd']) && !in_array($phaseKey, ['preflight', 'pushing', 'pushing back', 'taxiing', 'taxiing to runway'], true));
                $rows[$callsign]['vamsys'] = [
                    'departure' => icaoCode($flight['departureAirport']['icao'] ?? null),
                    'arrival' => icaoCode($flight['arrivalAirport']['icao'] ?? null),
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
                    'eta' => FlightPhase::utcTime($progress['eta'] ?? null),
                    'ata' => $ata,
                    'estimated_eta' => FlightPhase::estimatedArrival($progress['distanceRemaining'] ?? null, $progress['groundSpeed'] ?? null, $now),
                    'landed' => $landed,
                    'airborne' => $airborne,
                    'route_progress' => FlightPhase::vamsysRouteProgress($progress, $airborne, $landed),
                    'flight_id' => $flight['flightId'] ?? $flight['flight_id'] ?? null,
                    'session' => (string) ($flight['bookingId'] ?? ''),
                    'network' => strtoupper((string) ($flight['booking']['network'] ?? '')),
                ];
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
            try {
                foreach ($load() as $pilot) {
                    $callsign = $this->companyCallsign($prefixes, $pilot['callsign'] ?? null);
                    if ($callsign === null) {
                        continue;
                    }
                    $key = $source === 'ivao' ? $callsign . ':ivao' : $callsign;
                    $previousSample = $previousFlights[$key][$source]['sample']
                        ?? $previousFlights[$callsign][$source]['sample'] ?? [];
                    try {
                        $sample = FlightPhase::vatsim($pilot, $previousSample, $airports, $now);
                    } catch (ApiFailure $error) {
                        $report($error->getMessage(), $error);
                        $airports = null;
                        $sample = FlightPhase::vatsim($pilot, $previousSample, null, $now);
                    }
                    $rows[$key][$source] = [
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
                        'sample' => $sample,
                    ];
                    if ($source === 'vatsim') {
                        $rows[$key][$source]['viff_session'] = Viff::flightSession($pilot);
                    }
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
            try {
                foreach ($sayFlights() as $flight) {
                    $callsign = $this->companyCallsign($prefixes, $flight['flight_icao'] ?? null);
                    if ($callsign !== null) {
                        $rows[$callsign]['sayintentions'] = [
                            'departure' => icaoCode($flight['origin'] ?? null),
                            'arrival' => icaoCode($flight['final_destination'] ?? null),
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
                            'sample' => FlightPhase::sayIntentions($flight, $previousFlights[$callsign]['sayintentions']['sample'] ?? [], $now),
                            'session' => (string) ($flight['flight_id'] ?? ''),
                        ];
                    }
                }
            } catch (ApiFailure $error) {
                $sources['sayintentions'] = false;
                $report($error->getMessage(), $error);
            }
        }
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
                    $key = self::callsign($callsign) . ($source === 'ivao' ? ':ivao' : '');
                    $rows[$key][$source] = $flight[$source];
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
            } elseif ($routeMatches && ($booking['network'] ?? '') === 'IVAO') {
                if (isset($rows[$callsign]['vatsim']) || isset($rows[$callsign]['sayintentions'])) {
                    $rows[$key]['vamsys'] = $booking;
                    unset($rows[$callsign]['vamsys']);
                } else {
                    $rows[$callsign]['ivao'] = $ivaoFlight;
                    unset($rows[$key]);
                }
            }
        }
        foreach ($rows as $callsign => &$flight) {
            foreach ($flight as $source => &$details) {
                if (isset($details['since'])) {
                    continue;
                }
                $prior = $previousFlights[$callsign][$source]
                    ?? $previousFlights[self::callsign($callsign) . ':ivao'][$source]
                    ?? $previousFlights[self::callsign($callsign)][$source] ?? [];
                $session = $details['session'] ?? '';
                $logon = $source === 'vatsim' && $session !== '' ? strtotime($session) : false;
                $sameSession = $session !== '' && ($prior['session'] ?? null) === $session;
                $details['since'] = $logon ?: ($sameSession ? ($prior['since'] ?? $now) : $now);
            }
            unset($details);
        }
        unset($flight);
        ksort($rows, SORT_NATURAL);
        $this->cache->store(self::CACHE_KEY, [
            'updated' => $checked === [] ? $now : max($checked),
            'sources' => $sources,
            'checked' => $checked,
            'flights' => $rows,
        ], 2 * $this->liveDataMaxAgeSeconds);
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
        return str_ends_with($key, ':IVAO') ? substr($key, 0, -4) . 'ivao' : $key;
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
