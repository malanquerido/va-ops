<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;

final class NextLeg
{
    public const BOOKING_URL = 'https://vamsys.io/api/v3/pilot/bookings';
    private int $remaining = 4;
    private PilotOAuth $oauth;
    private NextLegStore $store;

    public function __construct(
        private Config $config,
        private Http $http,
        private Vamsys $operations,
        private Settings $settings,
        private Closure $report,
    ) {
        $this->oauth = PilotOAuth::configured($http, $config);
        $this->store = new NextLegStore($config);
    }

    public function acceptsStation(string $station, string $callsign): bool
    {
        return Config::stationForCallsign($callsign, $this->config->routes()) === $station;
    }

    public static function enabled(Config $config, Settings $settings): bool
    {
        return $settings->telexEnabled('NEXT') && $config->nextLegCommandBlocker() === null;
    }

    public function reply(string $station, string $network, string $destination, Flight $flight, int $now): ?string
    {
        $leg = $flight->booking;
        $network = $network === Hoppie::IVAO ? 'ivao' : 'vatsim';
        $source = (string) ($leg['session'] ?? '');
        $landing = $leg['landing_at'] ?? $flight->atc['sample']['landing_at'] ?? $flight->si['sample']['landing_at'] ?? null;
        if (!validBookingId($source) || empty($leg['airborne']) || !empty($leg['landed']) || $landing !== null
            || !empty($leg['completed']) || strtolower($leg['phase'] ?? '') === 'completed'
            || !empty($leg['booking_only']) || !empty($leg['crew']) || !empty($leg['no_live_telex'])
            || ($leg['network'] ?? null) !== strtoupper($network)
            || !$this->settings->telexEnabled('NEXT')) {
            return null;
        }
        if ($this->remaining-- <= 0) {
            return self::notice($station, $destination, 'PLS TRY AGAIN SHORTLY');
        }
        $failure = self::notice($station, $destination, 'PLS BOOK MANUALLY');
        try {
            $booking = $this->operations->booking($source);
            $pilot = (string) ($booking['pilot_id'] ?? '');
            $airline = (string) ($booking['airline_id'] ?? '');
            $aircraftId = (string) ($booking['aircraft_id'] ?? '');
            $fleet = (string) ($booking['fleet_id'] ?? '');
            if ((string) ($booking['id'] ?? '') !== $source || !validBookingId($pilot)
                || !validBookingId($airline) || !empty($booking['deleted_at']) || !empty($booking['pirep_id'])) {
                return null;
            }
            $previous = $this->store->attempt($source, $now);
            $registration = (string) ($leg['registration'] ?? '');
            if ($previous !== null) {
                return $this->previousReply($station, $destination, $registration, $source, $pilot, $airline, $previous, $now);
            }
            $connection = $this->store->connection($pilot, $airline, $now);
            $token = $connection === null ? null : $this->pilotToken($connection, $now);
            if ($token === null) {
                return $this->connectionNotice($station, $destination);
            }
            $origin = icaoCode($leg['arrival'] ?? null);
            if ($origin === null || !empty($leg['diversion_pending'])) {
                return $this->preflightFailure($failure, 'The arrival airport is missing or a diversion is still pending.');
            }
            $departure = FlightForecast::nextLegDeparture($flight, $now);
            if ($departure === null) {
                return $this->preflightFailure($failure, 'The estimated in-block time is missing or outside the booking window.');
            }
            if (!validBookingId($aircraftId) || (string) (int) $aircraftId !== $aircraftId || $registration === '') {
                return $this->preflightFailure($failure, 'The current leg has no usable aircraft ID or registration.');
            }
            if (!validBookingId($fleet)) {
                return $this->preflightFailure($failure, 'The current vAMSYS booking has no usable fleet ID.');
            }
            $aircraft = $this->operations->bookingAircraft($fleet, $aircraftId);
            if (!empty($aircraft['hide_in_phoenix'])) {
                return $this->preflightFailure($failure, 'The aircraft is hidden in Phoenix.');
            }
            if ((string) ($aircraft['id'] ?? '') !== $aircraftId || (string) ($aircraft['airline_id'] ?? '') !== $airline
                || strtoupper((string) ($aircraft['registration'] ?? '')) !== $registration || (string) ($aircraft['fleet_id'] ?? '') !== $fleet) {
                return $this->preflightFailure($failure, 'The vAMSYS aircraft does not match the current leg or its fleet.');
            }

            $originId = $this->operations->airportId($origin);
            $destinationId = $origin === $destination ? null : $this->operations->airportId($destination);
            $routes = $originId === null || $destinationId === null ? []
                : $this->operations->nextRoutes($originId, $destinationId, $fleet, $departure);
            $route = self::selectRoute($routes, $departure);
            if ($route === null) {
                return self::notice($station, $destination,
                    "NO COMPANY ROUTE AVAIL.\n\nPLS REQ OTHER DEST OR\nCREATE NEW COMPANY RTE");
            }
            if ($route === false) {
                return $this->preflightFailure($failure, 'Multiple company routes are equally close to the estimated departure time.');
            }

            $request = ['route_id' => $route, 'aircraft_id' => (int) $aircraftId,
                'departure_time' => gmdate(DATE_ATOM, $departure), 'network' => strtolower($network)];
            if (!$this->settings->telexEnabled('NEXT')
                || !$this->store->claim($source, $destination, $request, $now, $connection['connection'])) {
                return null;
            }
            return $this->create($station, $destination, $registration, $source, $pilot, $airline, $request, $connection, $token, $now);
        } catch (ApiFailure $error) {
            ($this->report)($error->getMessage(), $error);
            return $error->status === 404 && !isset($booking) ? null : $failure;
        }
    }

    public function pilotToken(array $connection, int $now, bool $force = false): ?string
    {
        return $this->store->pilotToken($this->oauth, $connection, $now, $force);
    }

    private function create(
        string $station, string $destination, string $registration, string $source, string $pilot, string $airline,
        array $request, array $connection, string $token, int $now,
    ): string {
        try {
            try {
                $booking = $this->submit($token, $request);
            } catch (ApiFailure $error) {
                if ($error->status !== 401) {
                    throw $error;
                }
                try {
                    $token = $this->pilotToken(['token' => $token] + $connection, $now, force: true);
                } catch (ApiFailure $refreshError) {
                    $this->store->rejected($source);
                    throw $refreshError;
                }
                if ($token === null) {
                    $this->store->rejected($source);
                    return $this->connectionNotice($station, $destination);
                }
                $booking = $this->submit($token, $request);
            }
            $callsign = self::bookingCallsign($booking, $source, $pilot, $airline, $request);
            if ($callsign !== null) {
                $id = (string) $booking['id'];
                $this->store->booked($source, $callsign, $id);
                return $this->success($station, $destination, $callsign, $registration, $this->hasOfp($id, $token));
            }
        } catch (ApiFailure $error) {
            ($this->report)($error->getMessage(), $error);
            if ($error->providerCode !== 'duplicate_booking' && in_array($error->status, [400, 401, 403, 404, 422, 429], true)) {
                $this->store->rejected($source);
                if (in_array($error->status, [401, 403], true)) {
                    $this->store->disconnect($connection['connection']);
                    return $this->connectionNotice($station, $destination);
                }
                return self::notice($station, $destination, 'PLS BOOK MANUALLY');
            }
        }
        return self::notice($station, $destination, 'PLS CHECK VAMSYS');
    }

    private function submit(string $token, array $request): array
    {
        $service = 'vAMSYS NEXT booking';
        $body = $this->http->request($service, self::BOOKING_URL,
            headers: ['Accept: application/json', 'Authorization: Bearer ' . $token], json: $request);
        $data = jsonResponse($body, $service);
        return $data['data'] ?? $data;
    }

    private function previousReply(
        string $station, string $requestedDestination, string $registration, string $source, string $pilot, string $airline, array $previous, int $now,
    ): string {
        $callsign = $previous['booked_callsign'];
        $id = $previous['booking_id'];
        if ($callsign === null) {
            $request = json_decode($previous['request'], true, flags: JSON_THROW_ON_ERROR);
            try {
                $candidates = $this->operations->nextBookingCandidates($pilot, $request, $previous['requested_at']);
                $callsigns = [];
                foreach ($candidates as $candidate) {
                    $match = self::bookingCallsign($candidate, $source, $pilot, $airline, $request);
                    if ($match !== null) {
                        $callsigns[(string) $candidate['id']] = $match;
                    }
                }
                if (count($callsigns) === 1) {
                    $id = (string) array_key_first($callsigns);
                    $callsign = $callsigns[$id];
                    $this->store->booked($source, $callsign, $id);
                }
            } catch (ApiFailure $error) {
                ($this->report)($error->getMessage(), $error);
            }
        }
        if ($callsign === null) {
            return self::notice($station, $previous['destination'], 'PLS CHECK VAMSYS');
        }
        if ($requestedDestination !== $previous['destination']) {
            return self::notice($station, $requestedDestination, telexSentence('NEXT ALREADY BOOKED') . "\n"
                . "NEXT {$callsign} TO {$previous['destination']}");
        }
        $connection = $this->store->connection($pilot, $airline, $now);
        $token = $connection !== null && $connection['token_expires'] > $now ? $connection['token'] : null;
        return $this->success($station, $previous['destination'], $callsign, $registration,
            $token !== null && $this->hasOfp($id, $token));
    }

    private static function bookingCallsign(array $row, string $source, string $pilot, string $airline, array $request): ?string
    {
        $callsign = strtoupper((string) ($row['callsign'] ?? ''));
        if (!validBookingId($row['id'] ?? null) || (string) $row['id'] === $source
            || (string) ($row['pilot_id'] ?? '') !== $pilot || (string) ($row['airline_id'] ?? '') !== $airline
            || (int) ($row['route_id'] ?? 0) !== $request['route_id'] || (int) ($row['aircraft_id'] ?? 0) !== $request['aircraft_id']
            || strtolower((string) ($row['network'] ?? '')) !== $request['network']
            || FlightPhase::timestamp($row['departure_time'] ?? null) !== FlightPhase::timestamp($request['departure_time'])
            || !preg_match('/^[A-Z0-9]{1,7}$/D', $callsign)) {
            return null;
        }
        return $callsign;
    }

    /** Return false for a tie and null when no valid route operates at the requested time. */
    public static function selectRoute(array $routes, int $departure): int|false|null
    {
        $candidates = [];
        foreach ($routes as $route) {
            $from = FlightPhase::timestamp($route['start_date'] ?? null);
            $until = FlightPhase::timestamp($route['end_date'] ?? null);
            if (!validBookingId($route['id'] ?? null) || (string) (int) $route['id'] !== (string) $route['id'] || !empty($route['hidden'])
                || ($from !== null && $from > $departure) || ($until !== null && $until < $departure)) {
                continue;
            }
            $time = $route['departure_time'] ?? null;
            $clock = FlightPhase::utcTime(is_string($time) && preg_match('/^\d{2}:\d{2}:\d{2}$/D', $time)
                ? substr($time, 0, 5) : $time);
            $scheduled = FlightForecast::nearestUtcClock($clock, $departure);
            $candidates[(int) $route['id']] = $scheduled === null ? PHP_INT_MAX : abs($scheduled - $departure);
        }
        asort($candidates);
        $ids = array_keys($candidates);
        if ($ids === []) {
            return null;
        }
        return isset($ids[1]) && $candidates[$ids[0]] === $candidates[$ids[1]] ? false : $ids[0];
    }

    private function preflightFailure(string $reply, string $reason): string
    {
        ($this->report)($reason, null, 'vAMSYS NEXT preflight');
        return $reply;
    }

    private function connectionNotice(string $station, string $destination): string
    {
        $link = substr($this->config->nextLegUrl(), strlen('https://'));
        return frameTelex($station, "PLS VERIFY IDENTITY AT\n" . implode("\n", str_split($link, 23))
            . "\n\n" . telexSentence('AFT VERIFY PLS RESEND') . "\nNEXT {$destination}");
    }

    private static function notice(string $station, string $destination, string $message): string
    {
        return frameTelex($station, telexSentence("NEXT FLT TO {$destination}") . "\n" . telexSentence($message));
    }

    private function hasOfp(string $id, string $token): bool
    {
        try {
            $service = 'vAMSYS NEXT OFP';
            $body = $this->http->request($service, self::BOOKING_URL . '/' . $id . '/simbrief',
                headers: ['Accept: application/json', 'Authorization: Bearer ' . $token]);
            $data = jsonResponse($body, $service)['data'] ?? null;
            return is_array($data) && $data !== [];
        } catch (ApiFailure $error) {
            if ($error->status !== 404) {
                ($this->report)($error->getMessage(), $error);
            }
            return false;
        }
    }

    private function success(string $station, string $destination, string $callsign, string $registration, bool $hasOfp): string
    {
        $policy = $this->settings->aircraftPolicy();
        $lines = [telexSentence("NEXT {$callsign} TO {$destination}")];
        if (!$hasOfp) {
            $lines[] = telexSentence('CREATE OFP IN VAMSYS');
        }
        $lines[] = telexSentence('ATCFP NEEDS SUBMISSION');
        if ($policy['active'] && $this->settings->departureInfoEnabled()
            && (!$policy['enabled'] || !empty($policy['aircraft'][$registration]['selected']))) {
            $lines[] = telexSentence('EXPECT DEPINFO AFT LOGON');
        }
        return frameTelex($station, implode("\n", $lines));
    }
}
