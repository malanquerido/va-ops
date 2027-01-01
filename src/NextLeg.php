<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;

final class NextLeg
{
    public const BOOKING_URL = 'https://vamsys.io/api/v3/pilot/bookings';
    public const NETWORK_SETTINGS_URL = 'https://vamsys.io/user/social';
    public const VAMSYS_OFP_SOURCE = 'https://cdn.vamsys.xyz/sb_ofp/';
    public const SIMBRIEF_PDF_SOURCE = 'https://www.simbrief.com/ofp/flightplans/';
    private const NETWORK_CHECK_RETRY = 300;
    private int $remaining = 4;
    private int $remainingNetworkChecks = 4;
    private PilotOAuth $oauth;
    private NextLegStore $store;
    private VamsysPilotConnections $connections;
    private Cache $cache;

    public function __construct(
        private Config $config,
        private Http $http,
        private Vamsys $operations,
        private Settings $settings,
        private Closure $report,
    ) {
        $this->oauth = PilotOAuth::configured($http, $config);
        $this->store = new NextLegStore($config);
        $this->connections = new VamsysPilotConnections($config);
        $this->cache = new Cache($config->dataDirectory());
    }

    public function acceptsStation(string $station, string $callsign): bool
    {
        return Config::stationForCallsign($callsign, $this->config->routes()) === $station;
    }

    public static function enabled(Config $config, Settings $settings): bool
    {
        return $settings->telexEnabled('NEXT') && $config->nextLegCommandBlocker() === null;
    }

    public function reply(string $station, string $network, string $destination, Flight $flight, int $now, array $match = []): ?string
    {
        $leg = $flight->booking;
        $network = $network === Hoppie::IVAO ? 'ivao' : 'vatsim';
        $source = (string) ($leg['session'] ?? '');
        $live = self::liveMatch($flight, $match);
        $held = !empty($match['confirmed']) && !empty($match['hoppie_continuing']) && !empty($leg['hoppie_continuing'])
            && isset($leg['hoppie_hold']) && $leg['hoppie_hold'] === ($match['session'] ?? null);
        if ((!$live && !$held) || !self::activeLeg($flight, $network) || empty($leg['airborne'])
            || !$this->settings->telexEnabled('NEXT')) {
            return null;
        }
        if (!validBookingId($match['pilot_id'] ?? null)) {
            return frameTelex($station, "NETWORK ID UNAVAILABLE.\nPLS RETRY SHORTLY.", 'SYSINFO');
        }
        if ($this->remaining-- <= 0) {
            return self::notice($station, $destination, 'PLS TRY AGAIN SHORTLY');
        }
        $failure = self::notice($station, $destination, 'PLS BOOK MANUALLY');
        try {
            $booking = $this->sourceBooking($source);
            if ($booking === null) {
                return null;
            }
            $pilot = (string) ($booking['pilot_id'] ?? '');
            $airline = (string) ($booking['airline_id'] ?? '');
            $aircraftId = (string) ($booking['aircraft_id'] ?? '');
            $fleet = (string) ($booking['fleet_id'] ?? '');
            $connection = $this->connections->connection($pilot, $airline, $now);
            $token = $connection === null ? null : $this->bookingToken($connection, $now);
            if ($connection === null || $token === null) {
                return $this->connectionNotice($station, $destination);
            }
            $key = self::verificationKey($flight, $network, (string) $match['pilot_id']);
            $verified = $this->cache->cached($key);
            if (($verified['authorization'] ?? $verified['connection'] ?? null) !== ($connection['authorization'] ?? $connection['connection'])) {
                $ids = $this->networkIds($connection, $now, $token);
                if ($ids === null) {
                    return $this->connectionNotice($station, $destination);
                }
                if ($ids[$network] === null) {
                    return frameTelex($station, "UNABLE TO VERIFY YOUR\nVATSIM/IVAO ID IN VAMSYS\nFOR NEXT BOOKING. PLEASE\nSET IN VAMSYS AND RETRY.", 'SYSINFO');
                }
                $networkName = strtoupper($network);
                if (!$live) {
                    return frameTelex($station, "UNABLE TO VERIFY YOUR\n{$networkName} ID FOR NEXT.\nLOG ON TO {$networkName}\nAND RESEND *NEXT {$destination}*.", 'SYSINFO');
                }
                if ($ids[$network] !== (string) $match['pilot_id']) {
                    return frameTelex($station, "{$networkName} ID DOES NOT MATCH\nYOUR VAMSYS PROFILE.\nCHECK ID AND RESEND\n*NEXT {$destination}*.", 'SYSINFO');
                }
                $this->rememberVerification($key, $connection);
                // Reading the identity may have refreshed the access token.
                $latest = $this->connections->connectionById($connection['connection'], $now);
                $token = $latest === null ? null : $this->bookingToken($latest, $now);
                if ($token === null) {
                    return $this->connectionNotice($station, $destination);
                }
            }
            $previous = $this->store->attempt($source, $now);
            $registration = (string) ($leg['registration'] ?? '');
            if ($previous !== null) {
                return $this->previousReply($station, $destination, $registration, $source, $pilot, $airline, $previous, $now);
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
            $current = $this->connections->connectionById($connection['connection'], $now);
            if (!$this->settings->telexEnabled('NEXT') || $current === null
                || ($current['authorization'] ?? $current['connection']) !== ($connection['authorization'] ?? $connection['connection'])
                || !$this->store->claim($source, $destination, $request, $now, $connection['connection'])) {
                return null;
            }
            return $this->create($station, $destination, $registration, $source, $pilot, $airline, $request, $connection, $token, $now);
        } catch (ApiFailure $error) {
            ($this->report)($error->getMessage(), $error);
            return $error->status === 404 && !isset($booking) ? null : $failure;
        }
    }

    public function bookingToken(array $connection, int $now, bool $force = false): ?string
    {
        if (isset($connection['scope']) && !Config::hasNextPilotScopes($connection['scope'])) {
            return null;
        }
        $token = $this->connections->pilotToken($this->oauth, $connection, $now, $force);
        if ($token !== null && ($force || $connection['token_expires'] <= $now + PilotOAuth::TOKEN_REFRESH_MARGIN_SECONDS || $token !== $connection['token'])) {
            $latest = $this->connections->connectionById($connection['connection'], $now);
            if ($latest === null || (isset($latest['scope']) && !Config::hasNextPilotScopes($latest['scope']))) {
                return null;
            }
        }
        return $token;
    }

    /** @return array{vatsim: ?string, ivao: ?string}|null Null means renewed consent is needed. */
    public function networkIds(array $connection, int $now, ?string $token = null): ?array
    {
        $token ??= $this->bookingToken($connection, $now);
        if ($token === null) {
            return null;
        }
        try {
            $user = $this->oauth->user($token);
        } catch (ApiFailure $error) {
            if ($error->status !== 401) {
                throw $error;
            }
            $token = $this->bookingToken(['token' => $token] + $connection, $now, force: true);
            if ($token === null) {
                return null;
            }
            $user = $this->oauth->user($token);
        }
        if ((string) ($user['pilot']['id'] ?? '') !== $connection['pilot']
            || (string) ($user['pilot']['airline_id'] ?? '') !== $connection['airline'] || !empty($user['pilot']['banned'])) {
            throw new ApiFailure('vAMSYS NEXT: consent identity does not match the booking pilot.', service: 'vAMSYS Pilot user');
        }
        $networks = $user['networks'] ?? null;
        if ($networks === null) {
            return array_key_exists('networks', $user) && Config::hasNextPilotScopes($connection['scope'] ?? '')
                ? ['vatsim' => null, 'ivao' => null] : null;
        }
        if (!is_array($networks)) {
            throw new ApiFailure('vAMSYS NEXT: invalid network identity response.', service: 'vAMSYS Pilot user');
        }
        return [
            'vatsim' => validBookingId($networks['vatsim_id'] ?? null) ? (string) $networks['vatsim_id'] : null,
            'ivao' => validBookingId($networks['ivao_id'] ?? null) ? (string) $networks['ivao_id'] : null,
        ];
    }

    /** Establish the association while both feeds are live, even before the pilot sends NEXT. */
    public function verifyLiveContacts(string $route, array $rows, array $matches, array $presence, int $now): void
    {
        $network = $route === Hoppie::IVAO ? 'ivao' : 'vatsim';
        foreach ($rows as $key => $row) {
            if ($this->remainingNetworkChecks <= 0) {
                break;
            }
            $source = (string) ($row['vamsys']['session'] ?? '');
            $match = $matches[$source] ?? [];
            $recipient = $match['recipient'] ?? ActiveFlights::callsign($key);
            if (($presence[$recipient] ?? null) !== 'online' || !validBookingId($match['pilot_id'] ?? null)) {
                continue;
            }
            $flight = new Flight($row);
            if (!self::activeLeg($flight, $network) || !self::liveMatch($flight, $match)) {
                continue;
            }
            $pilotId = (string) $match['pilot_id'];
            $verification = self::verificationKey($flight, $network, $pilotId);
            $verified = $this->cache->cached($verification);
            if ($verified !== null) {
                $current = $this->connections->connectionById($verified['connection'], $now);
                if ($current !== null && ($verified['authorization'] ?? $verified['connection']) === ($current['authorization'] ?? $current['connection'])) {
                    continue;
                }
                $this->cache->expire($verification);
                $this->cache->expire($verification . ':retry');
            }
            if (!$this->cache->claim($verification . ':retry', self::NETWORK_CHECK_RETRY)) {
                continue;
            }
            $this->remainingNetworkChecks--;
            try {
                $booking = $this->sourceBooking($source);
                $connection = $booking === null ? null : $this->connections->connection((string) $booking['pilot_id'], (string) $booking['airline_id'], $now);
                if ($connection !== null && ($this->networkIds($connection, $now)[$network] ?? null) === $pilotId) {
                    $this->rememberVerification($verification, $connection);
                }
            } catch (ApiFailure $error) {
                ($this->report)($error->getMessage(), $error);
            }
        }
    }

    private function sourceBooking(string $source): ?array
    {
        $booking = $this->operations->booking($source);
        return (string) ($booking['id'] ?? '') === $source && validBookingId($booking['pilot_id'] ?? null)
            && validBookingId($booking['airline_id'] ?? null) && empty($booking['deleted_at']) && empty($booking['pirep_id']) ? $booking : null;
    }

    private static function activeLeg(Flight $flight, string $network): bool
    {
        $leg = $flight->booking;
        return validBookingId($leg['session'] ?? null) && empty($leg['landed'])
            && !isset($leg['landing_at']) && !isset($flight->atc['sample']['landing_at']) && !isset($flight->si['sample']['landing_at'])
            && empty($leg['completed']) && strtolower($leg['phase'] ?? '') !== 'completed'
            && empty($leg['booking_only']) && empty($leg['crew']) && empty($leg['no_live_telex'])
            && ($leg['network'] ?? null) === strtoupper($network);
    }

    private static function liveMatch(Flight $flight, array $match): bool
    {
        return !empty($match['confirmed']) && !empty($match['ready']) && !empty($match['session'])
            && $match['session'] === ($flight->atc['session'] ?? null);
    }

    private static function verificationKey(Flight $flight, string $network, string $pilot): string
    {
        $leg = $flight->booking;
        return 'next-network:' . hash('sha256', implode(':', [$leg['session'], $leg['flight_id'] ?? '', $network, $pilot]));
    }

    private function rememberVerification(string $key, array $connection): void
    {
        $this->cache->store($key, ['connection' => $connection['connection'],
            'authorization' => $connection['authorization'] ?? $connection['connection']], NextLegStore::BOOKING_TTL);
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
                    $token = $this->bookingToken(['token' => $token] + $connection, $now, force: true);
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
                    $this->connections->disconnect($connection['connection'], $token, $now);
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
        $connection = $this->connections->connection($pilot, $airline, $now);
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
        $link = substr($this->config->opsOrigin(), strlen('https://'));
        return frameTelex($station, "PLS VERIFY IDENTITY AT\n" . implode("\n", str_split($link, 23))
            . "\n\nAFT VERIFY PLS RESEND\n*NEXT {$destination}*");
    }

    private static function notice(string $station, string $destination, string $message): string
    {
        return frameTelex($station, telexSentence("NEXT FLT TO {$destination}") . "\n" . telexSentence($message));
    }

    public function hasOfp(string $id, string $token): bool
    {
        return $this->ofp($id, $token) !== null;
    }

    public static function canEmbedOfp(?string $url): bool
    {
        if ($url === null) {
            return false;
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        return (str_starts_with($url, self::VAMSYS_OFP_SOURCE)
                && preg_match('~^/sb_ofp/[A-Za-z0-9_-]+$~D', $path) === 1)
            || (str_starts_with($url, self::SIMBRIEF_PDF_SOURCE)
                && preg_match('~^/ofp/flightplans/[A-Za-z0-9._-]+\.pdf$~D', $path) === 1);
    }

    /** @return array{pdf_url: ?string}|null */
    public function ofp(string $id, string $token): ?array
    {
        try {
            $service = 'vAMSYS NEXT OFP';
            $body = $this->http->request($service, self::BOOKING_URL . '/' . $id . '/simbrief',
                headers: ['Accept: application/json', 'Authorization: Bearer ' . $token]);
            $data = jsonResponse($body, $service)['data'] ?? null;
            if (!is_array($data) || $data === []) {
                return null;
            }
            $url = $data['pdf_url'] ?? null;
            return ['pdf_url' => is_string($url) && filter_var($url, FILTER_VALIDATE_URL)
                && parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_USER) === null ? $url : null];
        } catch (ApiFailure $error) {
            if ($error->status !== 404) {
                ($this->report)($error->getMessage(), $error);
            }
            return null;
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
        $nextStation = Config::stationForCallsign($callsign, $this->config->routes());
        if ($nextStation !== null && $policy['active'] && $this->settings->departureInfoEnabled()
            && (!$policy['enabled'] || !empty($policy['aircraft'][$registration]['selected']))) {
            $lines[] = "EXPECT DEPINFO AFT\n*LOGON* TO {$nextStation}";
        }
        return frameTelex($station, implode("\n", $lines));
    }
}
