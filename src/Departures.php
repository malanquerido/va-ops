<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;

final class Departures
{
    private const MAX_TRACKER_HEIGHT = 50;

    public function __construct(
        private Vatsim $vatsim,
        private Airports $airports,
        private Hoppie $hoppie,
        private Settings $settings,
        private DeliveryState $delivery,
        private array $routes,
        private Closure $report,
        private ?OpsLog $ops = null,
        private ?Viff $viff = null,
        private ?Ivao $ivao = null,
    ) {
    }

    /** @return array<string, true> Callsigns that received or may have received DEPINFO this run. */
    public function run(
        array $availableStations,
        array $flightMap,
        ?Closure $sayFlights = null,
        ?int $now = null,
        array $matchedBookings = [],
        array $trackerAliases = [],
        array $previousLegs = [],
        ?PegasusReminder $reminder = null,
        ?Closure $sendWithLogon = null,
    ): array {
        $depInfo = $this->settings->departureInfoEnabled();
        if ($availableStations === [] || (!$depInfo && $reminder === null)) {
            return [];
        }
        $policy = $this->settings->aircraftPolicy();
        if (!$policy['active']) {
            return [];
        }
        $network = $this->hoppie->network();
        $usesIvao = $network === Hoppie::IVAO;
        try {
            $pilots = $usesIvao ? ($this->ivao?->flights() ?? []) : $this->vatsim->data()['pilots'];
        } catch (ApiFailure $error) {
            ($this->report)($error->getMessage(), $error);
            $pilots = [];
        }
        $now ??= time();
        $vatsimCallsigns = [];
        $candidates = [];
        foreach ($pilots as $pilot) {
            $callsign = $this->companyCallsign($pilot['callsign'] ?? null);
            if ($callsign === null) {
                continue;
            }
            $vatsimCallsigns[$callsign] = true;
            $stamp = FlightPhase::timestamp($pilot['last_updated'] ?? null);
            if ($stamp === null || $stamp < $now - 180 || $stamp > $now + 15) {
                continue;
            }
            if ($usesIvao) {
                $session = $pilot['logon_time'] ?? '';
                $speed = $pilot['groundspeed'] ?? null;
                if ($session !== '' && is_numeric($speed) && $speed >= 0 && is_bool($pilot['on_ground'] ?? null)) {
                    $candidates[$callsign] = [
                        'session' => 'ivao:' . $session . ':' . $callsign, 'logon' => $session,
                        'airport' => $pilot['departure'], 'arrival' => $pilot['arrival'], 'source' => 'IVAO',
                        'aircraft' => $pilot['aircraft'], 'eobt' => $pilot['eobt'],
                        'moving' => $speed > 0 || !$pilot['on_ground'],
                        'position' => [$pilot['latitude'], $pilot['longitude'], $pilot['altitude']],
                    ];
                }
                continue;
            }
            $logon = FlightPhase::timestamp($pilot['logon_time'] ?? null);
            $speed = $pilot['groundspeed'] ?? null;
            if ($logon !== null && is_numeric($speed) && $speed >= 0) {
                $candidates[$callsign] = [
                    'session' => 'vatsim:' . $callsign . ':' . (int) ($pilot['cid'] ?? 0) . ':' . $logon,
                    'airport' => icaoCode($pilot['departure']), 'arrival' => icaoCode($pilot['arrival']),
                    'source' => 'VAT', 'logon' => $pilot['logon_time'], 'aircraft' => $pilot['aircraft'] ?? '',
                    'eobt' => $pilot['eobt'] ?? null, 'moving' => $speed > 0,
                    'position' => [$pilot['latitude'] ?? null, $pilot['longitude'] ?? null, $pilot['altitude'] ?? null],
                    'vatsim_pilot' => $pilot,
                ];
            }
        }
        $trackerPlans = [];
        if (!$usesIvao && $sayFlights !== null) {
            $ivaoCallsigns = [];
            if ($this->ivao !== null) {
                try {
                    $ivaoCallsigns = array_fill_keys(array_column($this->ivao->flights(), 'callsign'), true);
                } catch (ApiFailure $error) {
                    ($this->report)($error->getMessage(), $error, 'IVAO feed');
                }
            }
            $seenTrackerCallsigns = [];
            try {
                foreach ($sayFlights() as $flight) {
                    $callsign = $this->companyCallsign($flight['flight_icao'] ?? null);
                    if ($callsign === null) {
                        continue;
                    }
                    if (isset($seenTrackerCallsigns[$callsign])) {
                        unset($trackerPlans[$callsign]);
                        if (!isset($vatsimCallsigns[$callsign])) {
                            unset($candidates[$callsign]);
                        }
                        continue;
                    }
                    $seenTrackerCallsigns[$callsign] = true;
                    [$airport, $arrival] = SayIntentions::trackerAirports($flight);
                    $trackerPlans[$callsign] = ['airport' => $airport, 'arrival' => $arrival];
                    if (isset($trackerAliases[$callsign])) {
                        unset($trackerPlans[$callsign]);
                        continue;
                    }
                    if (isset($vatsimCallsigns[$callsign]) || isset($ivaoCallsigns[$callsign])
                        || departureBooking($flightMap, $callsign, $airport, 'IVAO', $arrival) !== []) {
                        continue;
                    }
                    $id = filter_var($flight['flight_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    $speed = $flight['airspeed'] ?? null;
                    $height = $flight['altitude_agl'] ?? null;
                    if (!$id || !is_numeric($speed) || $speed < 0 || !is_numeric($height) || $height < 0) {
                        continue;
                    }
                    $candidates[$callsign] = [
                        'session' => 'sayintentions:' . $id, 'airport' => $airport, 'arrival' => $arrival, 'source' => 'SI',
                        'aircraft' => $flight['aircraft_icao'] ?? '', 'eobt' => null,
                        'moving' => $speed > 0 || $height > self::MAX_TRACKER_HEIGHT,
                        'position' => [$flight['lat'] ?? null, $flight['lon'] ?? null, $flight['altitude'] ?? null],
                    ];
                }
            } catch (ApiFailure $error) {
                ($this->report)($error->getMessage(), $error);
            }
        }

        $notified = [];
        foreach ($candidates as $callsign => $candidate) {
            $station = Config::stationForCallsign($callsign, $this->routes);
            $tracker = $trackerPlans[$callsign] ?? [];
            $airport = $candidate['airport'] ?? $tracker['airport'] ?? null;
            if (!in_array($station, $availableStations, true)) {
                continue;
            }
            $matched = $matchedBookings[$callsign] ?? null;
            if ($this->hoppie->awaitingContact($callsign) || ($matched === null && isset($previousLegs[$callsign]))) {
                continue;
            }
            $newBooking = $matched['new_booking'] ?? null;
            $booking = $matched['flight'] ?? departureBooking($flightMap, $callsign, $airport, $usesIvao ? 'IVAO' : 'VATSIM',
                $usesIvao ? ($candidate['arrival'] ?? null) : null);
            $airport ??= icaoCode($booking['departureAirport']['icao'] ?? null);
            $candidate['arrival'] ??= icaoCode($booking['arrivalAirport']['icao'] ?? null)
                ?? (($tracker['airport'] ?? null) === $airport ? ($tracker['arrival'] ?? null) : null);
            $registration = strtoupper(telexField($booking['aircraft']['registration'] ?? null, ''));
            $options = $policy['aircraft'][$registration] ?? [];
            $progress = $booking['progress'] ?? [];
            if ($airport === null) {
                continue;
            }
            $session = FlightMatching::legSession($candidate['session'], $newBooking);
            $key = OpsLog::DEPARTURE_KEY_PREFIX . $session;
            $phase = strtolower(FlightPhase::vamsys($booking) ?? '');
            $moving = $candidate['moving'] || str_starts_with($phase, 'push') || str_starts_with($phase, 'taxi') || !empty($progress['atd']);
            $delivery = $this->delivery->observeDeparture($session, $callsign, $airport, $now, $moving);
            if ($delivery['status'] === 'waiting' && $reminder !== null && isset($candidate['logon'])
                && $reminder->holdDeparture($station, $callsign, $candidate, $policy, $now)) {
                continue;
            }
            if (!$depInfo) {
                continue;
            }
            $pending = $this->ops?->deferredAutomatic($key);
            if (($pending['status'] ?? null) === 'pending') {
                if ($delivery['status'] === 'closed') {
                    $this->ops->setStatus($pending['id'], 'expired', 'The aircraft left its parking position before DEPINFO could be sent.');
                    continue;
                }
                if ($this->ops->expirePendingDeparture($pending, $now)) {
                    continue;
                }
            }
            if ($delivery['status'] !== 'waiting' || $candidate['arrival'] === null || ($policy['enabled'] && empty($options['selected']))) {
                continue;
            }
            $std = self::scheduledDeparture($progress['std'] ?? null, $delivery['first_seen']);
            if ($std !== null && $std <= $now - OpsLog::DEPARTURE_WAIT_SECONDS) {
                continue;
            }
            $singleLine = !empty($options['single_line']);
            $viffSession = isset($candidate['vatsim_pilot'])
                ? FlightMatching::legSession(Viff::flightSession($candidate['vatsim_pilot']), $newBooking) : null;
            $clearance = [];
            $liveCallsign = $callsign;
            $callsign = $matched['recipient'] ?? $callsign;
            $station = Config::stationForCallsign($callsign, $this->routes);
            if (!in_array($station, $availableStations, true) || $this->hoppie->awaitingContact($callsign)) {
                continue;
            }
            $buildForSend = function () use ($station, $liveCallsign, $airport, $candidate, $booking, $singleLine, $viffSession, &$clearance): string {
                $clearance = $viffSession === null ? [] : $this->viffClearance($liveCallsign, $airport, $candidate['vatsim_pilot']);
                return $this->message($station, $liveCallsign, $airport, $candidate, $booking, $singleLine, $clearance);
            };
            try {
                if (!$this->airports->onGround($airport, ...$candidate['position'])) {
                    continue;
                }
                if (($pending['status'] ?? null) === 'pending' && $pending['aircraft'] !== $callsign && !empty($matched['ready'])) {
                    $this->ops->retargetPending($pending['id'], $station, $callsign, $pending['body']);
                    $pending['station'] = $station;
                    $pending['aircraft'] = $callsign;
                }
                $unavailable = $matched === null ? null : matchedTelexBlock($this->hoppie, $this->routes, $station, $callsign,
                    $booking['booking']['callsign'], $matched['ready'], $this->report);
                if ($pending !== null) {
                    if ($pending['status'] === 'pending' && $unavailable !== null) {
                        $this->ops->setStatus($pending['id'], 'pending', $unavailable);
                        continue;
                    }
                    if ($pending['status'] === 'pending' && $pending['station'] === $station
                        && $this->delivery->reserveDeparture($session, $now, $newBooking !== null)) {
                        $status = $sendWithLogon?->__invoke($pending, $buildForSend, $singleLine)
                            ?? retryAutomaticTelex($this->ops, $this->hoppie, $pending, $this->report, refreshBody: $buildForSend);
                        if ($status !== 'unknown') {
                            $this->delivery->finishDeparture($session, $status === 'sent', $now);
                        }
                        if (in_array($status, ['sent', 'unknown'], true)) {
                            $this->rememberViffClearance($viffSession, $clearance, $now);
                            $notified[$liveCallsign] = true;
                        }
                    }
                    continue;
                }
                $unavailable = $matched === null ? $this->hoppie->unavailableReason($station, $callsign) : $unavailable;
            } catch (ApiFailure $error) {
                ($this->report)($error->getMessage(), $error);
                break;
            }
            if ($unavailable !== null) {
                $this->ops?->deferAutomatic($key, $station, $callsign, 'automatic_out',
                    $this->message($station, $callsign, $airport, $candidate, $booking, $singleLine), $unavailable, $network, $std);
                continue;
            }
            if (!$this->delivery->reserveDeparture($session, $now, $newBooking !== null)) {
                continue;
            }
            $text = $buildForSend();
            try {
                $sent = $this->hoppie->send($station, $callsign, $text, automatic: true);
            } catch (ApiFailure $error) {
                $this->rememberViffClearance($viffSession, $clearance, $now);
                $notified[$liveCallsign] = true;
                $this->ops?->record($station, $callsign, 'automatic_out', $text, 'unknown', network: $network, error: $error->getMessage());
                ($this->report)('Departure Info: ' . $error->getMessage(), $error);
                break;
            }
            $this->delivery->finishDeparture($session, $sent, $now);
            if (!$sent && $this->hoppie->wasBlockedBeforeSend() && $this->ops !== null) {
                $this->ops->deferAutomatic($key, $station, $callsign, 'automatic_out', $text, $this->hoppie->rejection(), $network, $std);
                continue;
            }
            $this->ops?->record($station, $callsign, 'automatic_out', $text, $sent ? 'sent' : 'rejected',
                network: $network, error: $this->hoppie->rejection());
            if ($sent) {
                $this->rememberViffClearance($viffSession, $clearance, $now);
                $notified[$liveCallsign] = true;
            } else {
                ($this->report)('Departure Info: Hoppie rejected the TELEX.', null, 'Hoppie telex ' . $station);
            }
        }
        return $notified;
    }

    private function companyCallsign(mixed $value): ?string
    {
        $callsign = is_string($value) ? strtoupper($value) : '';
        return Config::stationForCallsign($callsign, $this->routes) === null ? null : $callsign;
    }

    private function viffClearance(string $callsign, string $airport, array $pilot): array
    {
        try {
            $details = $this->viff?->departure($callsign, $airport, $pilot) ?? [];
        } catch (ApiFailure $error) {
            ($this->report)($error->getMessage(), $error);
            return [];
        }
        return isset($details['runway'], $details['sid']) ? ['runway' => $details['runway'], 'sid' => $details['sid']] : [];
    }

    private function rememberViffClearance(?string $session, array $clearance, int $now): void
    {
        if ($session !== null && $clearance !== []) {
            $this->delivery->saveViffTimings($session, array_replace($this->delivery->viffBaseline($session, $now), $clearance), $now, $clearance);
        }
    }

    private static function scheduledDeparture(mixed $value, int $firstSeen): ?int
    {
        $timestamp = FlightPhase::timestamp($value);
        if ($timestamp !== null) {
            return $timestamp;
        }
        $clock = FlightPhase::utcTime($value);
        if ($clock === null) {
            return null;
        }
        $minute = (int) substr($clock, 0, 2) * 60 + (int) substr($clock, 2, 2);
        // Anchor time-only schedules to the nearest UTC day at first sighting.
        $difference = $minute * 60 - $firstSeen % 86400;
        return $firstSeen + ($difference + 129600) % 86400 - 43200;
    }

    public function message(
        string $station,
        string $callsign,
        string $airport,
        array $candidate,
        array $booking,
        bool $singleLine = false,
        array $clearance = [],
    ): string {
        $runway = 'BY ATC';
        if (isset($clearance['runway'])) {
            $runway = $clearance['runway'];
        } else {
            try {
                if ($this->hoppie->network() === Hoppie::IVAO && $this->ivao !== null) {
                    $runway = $this->ivao->runways($airport, 'dep');
                } elseif ($this->hoppie->network() === Hoppie::VATSIM && ($candidate['source'] ?? null) !== 'SI') {
                    $atis = $this->vatsim->atis($airport, 'dep');
                    $runway = $atis === null ? 'ADVS 122.800' : atisRunways($atis, 'dep');
                }
            } catch (ApiFailure $error) {
                ($this->report)($error->getMessage(), $error);
            }
        }
        $weather = "{$airport} N/A";
        try {
            $weather = telexField($this->vatsim->metar($airport), $weather);
        } catch (ApiFailure $error) {
            ($this->report)($error->getMessage(), $error);
        }

        $progress = $booking['progress'] ?? [];
        $std = FlightPhase::utcTime($progress['std'] ?? null);
        $eobt = FlightPhase::utcTime($candidate['eobt'] ?? null)
            ?? FlightPhase::utcTime($progress['eobt'] ?? $booking['booking']['eobt'] ?? null);
        $type = strtoupper(telexField($candidate['aircraft'] ?? null, telexField($booking['aircraft']['code'] ?? null)));
        $aircraft = preg_match('~^([A-Z0-9]{2,6})(?:/|$)~D', $type, $match) ? $match[1] : 'N/A';
        $lines = ["FLT   {$callsign}", "ACFT  {$aircraft}"];
        if (($candidate['arrival'] ?? null) !== null) {
            $lines[] = 'DEST  ' . $candidate['arrival'];
        }
        if ($std !== null) {
            $lines[] = "STD   {$std}";
        }
        if ($eobt !== null) {
            $lines[] = "EOBT  {$eobt}";
        }
        $lines = [...$lines, ...telexLabelLines('RWY', strlen($runway) > 36 ? 'BY ATC' : $runway)];
        if (isset($clearance['sid'])) {
            $lines[] = 'SID   ' . $clearance['sid'];
        }
        return telexWithWeather($station, 'DEPINFO', $lines, $weather, $this->settings->telexText('dep_remark'), $singleLine);
    }
}

function departureBooking(array $flightMap, string $callsign, ?string $airport, ?string $network = null, ?string $arrival = null): array
{
    foreach ($flightMap as $flight) {
        $bookingNetwork = strtoupper((string) ($flight['booking']['network'] ?? ''));
        if (($network === null || $bookingNetwork === $network || ($network === 'VATSIM' && $bookingNetwork !== 'IVAO'))
            && ($arrival === null || icaoCode($flight['arrivalAirport']['icao'] ?? null) === $arrival)
            && strtoupper(telexField($flight['booking']['callsign'] ?? null, '')) === $callsign
            && ($airport === null || icaoCode($flight['departureAirport']['icao'] ?? null) === $airport)) {
            return $flight;
        }
    }
    return [];
}
