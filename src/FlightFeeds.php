<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;

/** Normalized feed data for one worker run. Tracks include matching evidence that stays out of the published rows. */
final class FlightFeeds
{
    public array $rows = [];
    public array $bookings = [];
    public array $tracks = [];
    public array $sources = [];
    public array $prior = [];
    public ?int $vatsimUpdatedAt = null;
    private ?int $vatsimObservedAt = null;

    public function __construct(
        array $previous, private array $prefixes, private Closure $report, private int $now,
        private int $taxiOut, private int $taxiIn,
    ) {
        foreach ($previous as $key => $flight) {
            foreach ($flight as $source => $details) {
                $this->prior[$source][$details['callsign'] ?? ActiveFlights::callsign($key)] = $details;
            }
        }
    }

    /** A feed failure marks only that source unavailable. Keep rows already read. */
    private function read(string $source, Closure|array|ApiFailure $load, Closure $accept): void
    {
        $this->sources[$source] = true;
        if ($source !== 'vamsys') {
            $this->tracks[$source] = [];
        }
        try {
            if ($load instanceof ApiFailure) {
                throw $load;
            }
            foreach ($load instanceof Closure ? $load() : $load as $flight) {
                $value = match ($source) {
                    'vamsys' => $flight['booking']['callsign'] ?? null,
                    'sayintentions' => $flight['flight_icao'] ?? null,
                    default => $flight['callsign'] ?? null,
                };
                $call = is_string($value) ? strtoupper($value) : '';
                if (!preg_match(Hoppie::STATION_PATTERN, $call)) {
                    continue;
                }
                foreach ($this->prefixes as $prefix) {
                    if (str_starts_with($call, $prefix)) {
                        $accept($flight, $call);
                        break;
                    }
                }
            }
        } catch (ApiFailure $error) {
            $this->sources[$source] = false;
            if ($source === 'vamsys' || $source === 'sayintentions') {
                ($this->report)($error->getMessage(), $error);
            } else {
                ($this->report)($error->getMessage(), $error, $source === 'ivao' ? 'IVAO feed' : null);
            }
        }
    }

    public function readVamsys(array|ApiFailure|null $flightMap, Vamsys $vamsys): void
    {
        $lookup = $vamsys->pilotName(...);
        $this->read('vamsys', $flightMap ?? $vamsys->flights(...), function ($flight, $callsign) use (&$lookup) {
            $username = strtoupper((string) ($flight['pilot']['username'] ?? ''));
            try {
                $name = $lookup ? ($lookup($username) ?: $username) : $username;
            } catch (ApiFailure $error) {
                $lookup = null;
                $name = $username;
                ($this->report)($error->getMessage(), $error);
            }
            $this->addBooking($flight, $callsign, $username, $name);
        });
    }

    private function addBooking(array $flight, string $callsign, string $username, string $name): void
    {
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
        $prior = $this->prior['vamsys'][$callsign] ?? [];
        $session = (string) ($flight['bookingId'] ?? '');
        $flightId = $flight['flightId'] ?? $flight['flight_id'] ?? null;
        $atd = FlightPhase::utcTime($progress['atd'] ?? null);
        $sameLeg = ($prior['session'] ?? null) === $session && ($prior['departure'] ?? null) === $departure
            && ($prior['flight_id'] ?? null) === $flightId;
        // A diversion resets cruise tracking but keeps observed events for the same booking.
        $events = $sameLeg && $session !== '' ? array_intersect_key($prior, array_flip([
            'assigned_ctot', 'off_source', 'off_blocks_at', 'off_blocks_confirmed', 'vamsys_off_blocks_at',
            'takeoff_at', 'takeoff_source', 'landing_at', 'landing_source',
        ])) : [];
        if (!$sameLeg || ($prior['original_arrival'] ?? $prior['arrival'] ?? null) !== $arrival
            || !empty($prior['landed']) || ($session === '' && $flightId === null
                && ($prior['atd'] ?? null) !== $atd)) {
            $prior = [];
        }
        $inFlight = $airborne && !$landed;
        $cruise = $inFlight ? FlightForecast::cruiseCount($phase, $prior, $this->now) : 0;
        $estimate = $inFlight && !FlightForecast::initialClimb($phase, $cruise)
            ? AircraftSpeeds::landing($flight['aircraft']['code'] ?? null, $progress['distanceRemaining'] ?? null, $progress['groundSpeed'] ?? null, $this->now)
            : null;
        $eobt = $progress['eobt'] ?? $flight['booking']['eobt'] ?? null;
        $rowKey = isset($this->rows[$callsign]['vamsys']) ? $callsign . ':booking-' . $session : $callsign;
        // Keep the first Pegasus pushback or taxi report separate from ATC movement.
        $vamsysOffBlocks = $events['vamsys_off_blocks_at']
            ?? (($events['off_source'] ?? 'vAMSYS') === 'vAMSYS' ? ($events['off_blocks_at'] ?? null) : null)
            ?? (FlightPhase::taxiOut($phase) ? $this->now : null);
        $row = [
            'stamp' => $this->now, 'observed_at' => $flight['observed_at'] ?? null, 'cruise_count' => $cruise,
            'sta_at' => FlightPhase::timestamp($progress['sta'] ?? null),
            ...compact('callsign', 'departure', 'arrival', 'name', 'username'),
            'registration' => strtoupper((string) ($flight['aircraft']['registration'] ?? '')),
            'aircraft' => $flight['aircraft']['code'] ?? null,
            'std' => FlightPhase::utcTime($progress['std'] ?? null),
            'atd' => $atd,
            'off_blocks_at' => $events['off_blocks_at'] ?? $prior['off_blocks_at'] ?? $vamsysOffBlocks,
            'vamsys_off_blocks_at' => $vamsysOffBlocks,
            'sta' => FlightPhase::utcTime($progress['sta'] ?? null),
            'distance' => $progress['distanceRemaining'] ?? null,
            'groundspeed' => $progress['groundSpeed'] ?? null,
            'altitude' => $progress['altitude'] ?? null,
            'phase' => $phase,
            'eobt' => FlightPhase::utcTime($eobt),
            'eta_at' => FlightPhase::timestamp($progress['eta'] ?? null),
            'scheduled_off_blocks_at' => FlightPhase::timestamp($eobt ?? $progress['std'] ?? null),
            'eta' => FlightPhase::utcTime($progress['eta'] ?? null),
            'ata' => $ata,
            'eldt_at' => $estimate, 'taxi_in' => $this->taxiIn, 'taxi_out' => $this->taxiOut,
            'landed' => $landed, 'airborne' => $airborne,
            'route_progress' => FlightPhase::vamsysRouteProgress($progress, $airborne, $landed),
            'flight_id' => $flightId, 'session' => $session,
            'network' => strtoupper((string) ($flight['booking']['network'] ?? '')),
        ] + $events;
        $this->rows[$rowKey]['vamsys'] = $row;
        if ($session !== '') {
            $this->bookings[$session] = $row + [
                'parked' => is_numeric($progress['groundSpeed'] ?? null) && (float) $progress['groundSpeed'] === 0.0
                    && in_array($phaseKey, ['preflight', 'parked', 'on ground'], true),
                'position' => [$progress['latitude'] ?? null, $progress['longitude'] ?? null],
            ];
        }
    }

    public function readNetworks(Vatsim $vatsim, ?Ivao $ivao, ?Airports $airports, ?Ukcp $ukcp): void
    {
        $networks = [
            'vatsim' => $vatsim->enabled() ? function () use ($vatsim): array {
                $data = $vatsim->data();
                $this->vatsimUpdatedAt = $data['updated_at'] ?? null;
                $this->vatsimObservedAt = $this->vatsimUpdatedAt ?? $data['received_at'] ?? null;
                if ($this->vatsimUpdatedAt !== null && ($this->now - $this->vatsimUpdatedAt > FlightMatching::MAX_TRACK_AGE
                    || $this->vatsimUpdatedAt > $this->now + 15)) {
                    throw new ApiFailure('VATSIM feed: snapshot timestamp is not current.', service: 'VATSIM feed');
                }
                return $data['pilots'];
            } : null,
            'ivao' => $ivao === null ? null : $ivao->flights(...),
        ];
        foreach (array_filter($networks) as $source => $load) {
            $this->read($source, $load, function ($pilot, $callsign) use ($source, &$airports, &$ukcp) {
                $key = $source === 'ivao' ? $callsign . ':ivao' : $callsign;
                $previousSample = $this->prior[$source][$callsign]['sample'] ?? [];
                try {
                    $sample = FlightPhase::vatsim($pilot, $previousSample, $airports, $this->now);
                } catch (ApiFailure $error) {
                    ($this->report)($error->getMessage(), $error);
                    $airports = null;
                    $sample = FlightPhase::vatsim($pilot, $previousSample, null, $this->now);
                }
                $row = $this->networkRow($pilot, $callsign, $sample);
                $stamp = FlightPhase::timestamp($pilot['last_updated'] ?? null);
                $row['observed_at'] = $stamp ?? ($source === 'vatsim' ? $this->vatsimObservedAt : ($pilot['observed_at'] ?? null));
                // A new flight plan can reset the phase sample within the same connection.
                $prior = $this->prior[$source][$callsign] ?? [];
                if (($row['groundspeed'] ?? 0) > 0 || ($pilot['on_ground'] ?? true) === false
                    || ($row['session'] === ($prior['session'] ?? null) && !empty($prior['session_moved']))) {
                    $row['session_moved'] = true;
                }
                if ($source === 'vatsim') {
                    $row['viff_session'] = Viff::flightSession($pilot);
                    $destination = $row['arrival'];
                    if ($ukcp !== null && $destination !== null && !empty($sample['airborne'])
                        && empty($sample['ground_at_destination']) && ($sample['distance'] ?? INF) <= 150) {
                        try {
                            $row['ukcp'] = $ukcp->lookup($destination, $callsign);
                        } catch (ApiFailure $error) {
                            ($this->report)($error->getMessage(), $error);
                            $ukcp = null;
                        }
                    }
                }
                $this->rows[$key][$source] = $row;
                // A planless VATSIM position has no airport reference. Require the parked Pegasus fix too.
                $ground = $source === 'ivao' ? ($pilot['on_ground'] ?? null) === true
                    : !empty($sample['ground_at_origin']) || !empty($sample['ground_at_destination'])
                        || empty($row['has_flight_plan']);
                $pilotId = $source === 'ivao' ? ($pilot['pilot_id'] ?? null) : ($pilot['cid'] ?? null);
                $speed = $pilot['groundspeed'] ?? null;
                $taxiSpeed = $ground && is_numeric($speed) && $speed >= 0 && $speed < 45;
                $position = [$pilot['latitude'] ?? null, $pilot['longitude'] ?? null];
                $this->tracks[$source][$key] = $row + [
                    'pilot_id' => (is_int($pilotId) || is_string($pilotId)) && ctype_digit((string) $pilotId)
                        && (int) $pilotId > 0 ? (string) $pilotId : null,
                    'at_origin' => !empty($sample['ground_at_origin']),
                    'departure_ground' => $source === 'vatsim' ? !empty($sample['ground_at_origin'])
                        : $ground && (empty($sample['ground_at_destination']) || !empty($sample['ground_at_origin'])),
                    'on_ground' => $taxiSpeed, 'parked' => $taxiSpeed && (float) $speed === 0.0,
                    'position' => $position,
                    'stamp' => FlightPhase::validPosition($position) ? $stamp : null,
                ];
            });
        }
        try {
            foreach ($vatsim->audioFrequencies(array_keys($this->tracks['vatsim'] ?? [])) as $callsign => $frequencies) {
                $this->rows[$callsign]['vatsim']['frequencies'] = $frequencies;
            }
        } catch (ApiFailure $error) {
            ($this->report)($error->getMessage(), $error);
        }
    }

    private function networkRow(array $pilot, string $callsign, array $sample): array
    {
        return [
            'callsign' => $callsign,
            'has_flight_plan' => $pilot['has_flight_plan'] ?? false,
            'departure' => icaoCode($pilot['departure'] ?? null),
            'arrival' => icaoCode($pilot['arrival'] ?? null),
            'cid' => (int) ($pilot['cid'] ?? 0),
            'name' => $pilot['name'] ?? '',
            'aircraft' => $pilot['aircraft'] ?? null,
            'alternate' => icaoCode($pilot['alternate'] ?? null),
            'flight_rules' => $pilot['flight_rules'] ?? null,
            'route' => $pilot['route'] ?? null, 'remarks' => $pilot['remarks'] ?? null,
            'altitude' => $pilot['altitude'] ?? null, 'groundspeed' => $pilot['groundspeed'] ?? null,
            'heading' => $pilot['heading'] ?? null, 'squawk' => $pilot['squawk'] ?? null,
            'assigned_squawk' => $pilot['assigned_squawk'] ?? null,
            'session' => is_string($pilot['logon_time'] ?? null) ? $pilot['logon_time'] : '',
            'eobt' => FlightPhase::utcTime($pilot['eobt'] ?? null),
            'filed_eta' => FlightPhase::filedArrival($pilot['eobt'] ?? null, $pilot['enroute_time'] ?? null),
            'sample' => $sample, 'taxi_in' => $this->taxiIn, 'taxi_out' => $this->taxiOut,
        ];
    }

    public function readSayIntentions(Closure $sayFlights, bool $sayTelexEnabled): void
    {
        $this->read('sayintentions', $sayFlights, function ($flight, $callsign) use ($sayTelexEnabled) {
            $duplicate = isset($this->rows[$callsign]['sayintentions']);
            [$departure, $arrival] = SayIntentions::trackerAirports($flight);
            $row = [
                ...compact('callsign', 'departure', 'arrival'),
                'observed_at' => $flight['observed_at'] ?? null,
                'name' => $flight['displayname'] ?? '',
                'aircraft' => $flight['aircraft_icao'] ?? null,
                'registration' => $flight['tail_number'] ?? null,
                'route' => $flight['flight_plan_route'] ?? null,
                'flight_rules' => $flight['flight_rules'] ?? null,
                'altitude' => $flight['altitude'] ?? null,
                'taxi_in' => $this->taxiIn,
                'airspeed' => $flight['airspeed'] ?? null,
                'heading' => $flight['heading'] ?? null,
                'assigned_squawk' => $flight['assigned_transponder'] ?? null,
                'recipient' => $sayTelexEnabled && !$duplicate
                    ? SayIntentions::trackerRecipient($flight) : null,
                'sample' => FlightPhase::sayIntentions($flight, $this->prior['sayintentions'][$callsign]['sample'] ?? [], $this->now),
                'session' => (string) ($flight['flight_id'] ?? ''),
            ];
            $this->rows[$callsign]['sayintentions'] = $row;
            $speed = $row['airspeed'];
            $height = $flight['altitude_agl'] ?? null;
            if ($duplicate) {
                unset($this->tracks['sayintentions'][$callsign]);
                return;
            }
            $low = is_numeric($height) && $height >= 0 && $height <= 50;
            $slow = is_numeric($speed) && $speed >= 0 && $speed < 45;
            $since = $row['sample']['stand_since'] ?? null;
            $stationary = $since !== null && $this->now - $since >= 60;
            $this->tracks['sayintentions'][$callsign] = $row + [
                'on_ground' => $low && ($slow || $stationary),
                'ground_unknown' => (!is_numeric($height) || !is_numeric($speed))
                    && (!is_numeric($height) || $low) && (!is_numeric($speed) || $slow),
                'parked' => $low && ($stationary || ($slow && (float) $speed === 0.0)),
                'position' => [$flight['lat'] ?? null, $flight['lon'] ?? null],
                'stamp' => $this->now,
            ];
        });
    }
}
