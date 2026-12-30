<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Exception;

final class Arrivals
{
    private const WATCH_TTL = 21600;
    private const FINAL_NM = 4;
    private int $minAltitude;
    private int $maxDistance;
    private int $etaBuffer;
    private array $boardFlights = [];

    public function __construct(
        private ?Vamsys $vamsys,
        private Vatsim $vatsim,
        private Hoppie $hoppie,
        private Settings $settings,
        private DeliveryState $delivery,
        Config $config,
        private array $routes,
        private ?Ukcp $ukcp,
        private Closure $report,
        private ?OpsLog $ops = null,
        private ?Airports $airports = null,
        private ?Ivao $ivao = null,
        private ?Cache $cache = null,
    ) {
        $this->minAltitude = $config->arrivalMinAltitudeFt();
        $this->maxDistance = $config->arrivalMaxDistanceNm();
        $this->etaBuffer = $config->taxiInMinutes();
    }

    public function run(array $availableStations, ?array $flights = null, array $matches = [],
        array $previousLegs = [], array $boardFlights = []): array|ApiFailure|null
    {
        if ($availableStations === []) {
            return null;
        }
        $policy = $this->settings->aircraftPolicy();
        if (!$policy['active'] || !$this->settings->telexEnabled('arrival_info')) {
            return null;
        }
        try {
            $flights ??= $this->vamsys?->flights() ?? [];
        } catch (ApiFailure $error) {
            ($this->report)($error->getMessage(), $error);
            return $error;
        }

        $network = $this->hoppie->network();
        $monitor = $network === Hoppie::VATSIM && $this->ukcp !== null && $this->cache !== null
            && $this->settings->telexEnabled('stand_updates');
        $bookingNetwork = $network === Hoppie::IVAO ? 'IVAO' : 'VATSIM';
        foreach ($flights as $flight) {
            $booking = $flight['booking'] ?? [];
            $progress = $flight['progress'] ?? [];
            $aircraft = $flight['aircraft'] ?? [];
            $registration = strtoupper(telexField($aircraft['registration'] ?? null, ''));
            $options = $policy['aircraft'][$registration] ?? [];
            $altitude = $progress['altitude'] ?? $booking['altitude'] ?? null;
            $distance = $progress['distanceRemaining'] ?? null;
            if (strtoupper((string) ($booking['network'] ?? '')) !== $bookingNetwork || ($policy['enabled'] && empty($options['selected']))) {
                continue;
            }
            $inRange = is_numeric($altitude) && $altitude > $this->minAltitude
                && is_numeric($distance) && $distance >= 0 && $distance < $this->maxDistance;

            $callsign = $booking['callsign'] ?? '';
            $id = $flight['bookingId'] ?? null;
            $icao = icaoCode($flight['arrivalAirport']['icao'] ?? null);
            if (!is_string($callsign) || !preg_match(Hoppie::STATION_PATTERN, $callsign)
                || !validBookingId($id) || $icao === null) {
                if ($inRange) {
                    ($this->report)('vAMSYS flight map: eligible flight has invalid routing data.', null, 'vAMSYS flight map');
                }
                continue;
            }
            $id = (string) $id;
            $booked = $callsign;
            $match = $matches[$id] ?? null;
            $canSend = !empty($match['ready']) || !empty($match['hoppie_continuing']);
            if ($match === null ? isset($previousLegs[$callsign]) : (!$canSend || !empty($match['pending']))) {
                continue;
            }
            $live = $match === null ? $callsign : ActiveFlights::callsign($match['key']);
            $callsign = $match['recipient'] ?? $live;
            $station = Config::stationForCallsign($callsign, $this->routes);
            $track = $boardFlights[$live]['vatsim'] ?? [];
            $origin = icaoCode($flight['departureAirport']['icao'] ?? null);
            $watch = $monitor && ($track['arrival'] ?? null) === $icao && !empty($track['session'])
                && ($origin === null || $origin === ($track['departure'] ?? null))
                ? "ukcp-watch:{$id}:{$live}:{$icao}:" . $track['session'] : null;
            if ($watch !== null && (isset($track['sample']['landing_at']) || self::reportedLanded($flight))
                && $this->cache->has($watch)) {
                $this->cache->expire($watch);
            }
            if ($station === null || !in_array($station, $availableStations, true) || $this->hoppie->awaitingContact($callsign)) {
                continue;
            }
            $key = ($network === Hoppie::IVAO ? 'arrival:ivao:' : 'arrival:') . $id;
            $context = $this->cache?->cached('destination:' . $key);
            if ($context && $context['airport'] !== $icao) {
                $obsolete = $this->ops?->deferredAutomatic($key);
                if (($obsolete['status'] ?? '') === 'pending') {
                    $this->ops->setStatus($obsolete['id'], 'expired', 'The arrival airport changed.');
                }
            }
            if (($context['airport'] ?? null) !== $icao && ($inRange || $context)) {
                $this->cache?->store('destination:' . $key, ['airport' => $icao], 86400);
            }
            $status = $this->delivery->arrivalStatus($id, $icao);
            if ($status !== null) {
                if ($status === 'sent' && $watch !== null && isset($track['ukcp'])
                    && is_numeric($distance) && $distance > self::FINAL_NM && $distance <= $this->maxDistance
                    && empty($track['sample']['landing_at']) && ($track['sample']['distance'] ?? 0) > self::FINAL_NM
                    && ($track['groundspeed'] ?? 0) >= 65 && !self::reportedLanded($flight)) {
                    $this->updateStand($watch, $track['ukcp'], $station, $callsign, $icao, $booked,
                        $match['ready'] ?? ($match === null && !isset($previousLegs[$callsign])), !empty($options['single_line']));
                }
                continue;
            }

            $pending = $this->ops?->deferredAutomatic($key);
            if (in_array($pending['status'] ?? '', ['sent', 'expired'], true)) {
                $pending = null;
            }
            if ($pending !== null) {
                if ($pending['status'] !== 'pending') {
                    continue;
                }
                if ($this->hasLanded($flight, $live, $icao)) {
                    $this->ops->setStatus($pending['id'], 'expired', 'The aircraft landed before ARRINFO could be sent.');
                    continue;
                }
                if ($match === null && ($pending['station'] !== $station || $pending['aircraft'] !== $callsign)) {
                    continue;
                }
                if ($match !== null || isset($previousLegs[$callsign])) {
                    $reason = matchedTelexBlock($this->hoppie, $this->routes, $station, $callsign, $booked, $canSend, $this->report);
                    if ($reason !== null) {
                        $this->ops->setStatus($pending['id'], 'pending', $reason);
                        continue;
                    }
                    if ($pending['station'] !== $station || $pending['aircraft'] !== $callsign) {
                        $text = $this->message($station, $live, $icao, $flight, !empty($options['single_line']));
                        $this->ops->retargetPending($pending['id'], $station, $callsign, $text);
                        $pending = array_replace($pending, ['station' => $station, 'aircraft' => $callsign, 'body' => $text]);
                    }
                }
                if ($this->delivery->reserveArrival($id, $icao)) {
                    $status = retryAutomaticTelex($this->ops, $this->hoppie, $pending, $this->report,
                        refreshBody: fn (): string => $this->message($station, $live, $icao, $flight, !empty($options['single_line'])));
                    if ($status !== 'unknown') {
                        $this->delivery->finishArrival($id, $status === 'sent', $icao);
                        if ($status === 'sent' && $watch !== null) {
                            $this->rememberStand($watch, $icao, $live);
                        }
                    }
                }
                continue;
            }
            if (!$inRange || self::reportedLanded($flight)) {
                continue;
            }
            try {
                $unavailable = $match === null && !isset($previousLegs[$callsign]) ? $this->hoppie->unavailableReason($station, $callsign)
                    : matchedTelexBlock($this->hoppie, $this->routes, $station, $callsign, $booked, $canSend, $this->report);
            } catch (ApiFailure $error) {
                ($this->report)($error->getMessage(), $error);
                break;
            }
            if ($unavailable !== null) {
                $this->ops?->deferAutomatic($key, $station, $callsign, 'automatic_out',
                    $this->message($station, $live, $icao, $flight, !empty($options['single_line'])), $unavailable, $network);
                continue;
            }
            $text = $this->message($station, $live, $icao, $flight, !empty($options['single_line']));
            if (!$this->delivery->reserveArrival($id, $icao)) {
                continue;
            }
            try {
                $sent = $this->hoppie->send($station, $callsign, $text, automatic: true);
            } catch (ApiFailure $error) {
                $this->ops?->record($station, $callsign, 'automatic_out', $text, 'unknown', network: $network, error: $error->getMessage());
                ($this->report)("Arrival {$id}: acceptance unknown. " . $error->getMessage(), $error);
                break;
            }
            $this->delivery->finishArrival($id, $sent, $icao);
            if ($sent && $watch !== null) {
                $this->rememberStand($watch, $icao, $live);
            }
            if (!$sent && $this->hoppie->wasBlockedBeforeSend() && $this->ops !== null) {
                $this->ops->deferAutomatic($key, $station, $callsign, 'automatic_out', $text, $this->hoppie->rejection(), $network);
                continue;
            }
            $this->ops?->record($station, $callsign, 'automatic_out', $text, $sent ? 'sent' : 'rejected',
                network: $network, error: $this->hoppie->rejection());
            if (!$sent) {
                ($this->report)("Arrival {$id}: Hoppie rejected the TELEX. Will re-evaluate next run.", null, 'Hoppie telex ' . $station);
            }
        }
        return $flights;
    }

    private function rememberStand(string $key, string $icao, string $callsign): void
    {
        // The worker shares one UKCP snapshot with the ARRINFO formatter.
        $this->cache->store($key, ['stand' => $this->assignedStand($icao, $callsign)], self::WATCH_TTL);
    }

    private function updateStand(string $key, array $assignment, string $station, string $callsign,
        string $icao, string $booked, bool $ready, bool $singleLine): void
    {
        $previous = $this->cache->cached($key);
        if (!$ready || $previous === null) {
            return;
        }
        $old = $previous['stand'];
        $stand = $assignment['stand'];
        if ($stand === $old) {
            if (isset($previous['missing'])) {
                $this->cache->store($key, ['stand' => $old], self::WATCH_TTL);
            }
            return;
        }
        // Confirm a disappearance in a later poll. An API error never reaches this method.
        if ($stand === null && !isset($previous['missing'])) {
            $this->cache->store($key, $previous + ['missing' => time()], self::WATCH_TTL);
            return;
        }
        if (($stand === null && time() - $previous['missing'] < 30)
            || matchedTelexBlock($this->hoppie, $this->routes, $station, $callsign, $booked, $ready, $this->report) !== null) {
            return;
        }
        $lines = [$icao . ' UKCP' . (isset($assignment['source']) ? ' ' . $assignment['source'] : '')];
        if ($old !== null) {
            $lines[] = 'PREVIOUS ' . $old;
        }
        $lines[] = telexSentence($stand === null ? 'NO CURRENT ASSIGNMENT' : 'EXPECT ' . $stand);
        $lines[] = 'SUBJECT TO ATC.';
        $body = frameTelex($station, implode($singleLine ? Hoppie::SINGLE_LINE_SEPARATOR : "\n", $lines), 'STAND', $singleLine);

        // Reserve before sending. With an uncertain response, never repeat the same update blindly.
        $this->cache->store($key, ['stand' => $stand], self::WATCH_TTL);
        try {
            $sent = $this->hoppie->send($station, $callsign, $body, automatic: true);
        } catch (ApiFailure $error) {
            $this->ops?->record($station, $callsign, 'automatic_out', $body, 'unknown', network: Hoppie::VATSIM, error: $error->getMessage());
            ($this->report)($error->getMessage(), $error);
            return;
        }
        if (!$sent) {
            $this->cache->store($key, $previous, self::WATCH_TTL);
            if ($this->hoppie->wasBlockedBeforeSend()) {
                return;
            }
        }
        $this->ops?->record($station, $callsign, 'automatic_out', $body, $sent ? 'sent' : 'rejected',
            network: Hoppie::VATSIM, error: $this->hoppie->rejection());
    }

    private static function reportedLanded(array $flight): bool
    {
        $phase = strtolower(FlightPhase::vamsys($flight) ?? '');
        return !empty($flight['progress']['ata']) || in_array($phase, ['landed', 'taxiing to gate', 'arrived', 'on blocks'], true);
    }

    private function hasLanded(array $flight, string $callsign, string $icao): bool
    {
        if (self::reportedLanded($flight)) {
            return true;
        }
        if ($this->airports === null) {
            return false;
        }
        try {
            $pilots = $this->hoppie->network() === Hoppie::IVAO ? ($this->ivao?->flights() ?? []) : $this->vatsim->data()['pilots'];
            foreach ($pilots as $pilot) {
                $speed = $pilot['groundspeed'] ?? null;
                if ($pilot['callsign'] === $callsign && $pilot['arrival'] === $icao && is_numeric($speed) && $speed >= 0 && $speed <= 40) {
                    return $this->airports->onGround($icao, $pilot['latitude'] ?? null, $pilot['longitude'] ?? null, $pilot['altitude'] ?? null);
                }
            }
        } catch (ApiFailure $error) {
            ($this->report)($error->getMessage(), $error);
        }
        return false;
    }

    public function assignedStand(string $icao, string $callsign): ?string
    {
        return $this->standDetails($icao, $callsign)['stand'] ?? null;
    }

    public function standDetails(string $icao, string $callsign): ?array
    {
        if ($this->hoppie->network() !== Hoppie::VATSIM || $this->ukcp === null) {
            return null;
        }
        try {
            return $this->ukcp->lookup($icao, $callsign);
        } catch (ApiFailure $error) {
            ($this->report)($error->getMessage(), $error);
            return null;
        }
    }

    public function useBoardFlights(array $flights): void
    {
        $this->boardFlights = $flights;
    }

    public function message(string $station, string $callsign, string $icao, array $flight, bool $singleLine = false): string
    {
        $booking = $flight['booking'] ?? [];
        $progress = $flight['progress'] ?? [];
        $aircraft = $flight['aircraft'] ?? [];
        $transitionLevel = null;
        $position = 'BY ATC';
        $runways = 'BY ATC';
        try {
            if ($this->hoppie->network() === Hoppie::VATSIM) {
                $atis = $this->vatsim->atis($icao, 'arr');
                $position = $atis === null ? 'Y/D' : 'BY ATC';
                $runways = $atis === null ? 'ADVS 122.800' : atisRunways($atis, 'arr');
                $transitionLevel = $atis === null ? null : atisTransitionLevel($atis);
            } elseif ($this->ivao !== null) {
                ['runways' => $runways, 'transitionLevel' => $transitionLevel] = $this->ivao->atisInfo($icao, 'arr');
            }
        } catch (ApiFailure $error) {
            ($this->report)($error->getMessage(), $error);
        }
        $position = $this->assignedStand($icao, $callsign) ?? $position;
        $metar = '';
        try {
            $metar = $this->vatsim->metar($icao);
        } catch (ApiFailure $error) {
            ($this->report)($error->getMessage(), $error);
        }
        $key = $this->hoppie->network() === Hoppie::IVAO && isset($this->boardFlights[$callsign . ':ivao'])
            ? $callsign . ':ivao' : $callsign;
        $row = $this->boardFlights[$key] ?? [];
        $leg = $row['vamsys'] ?? [];
        $source = $this->hoppie->network() === Hoppie::IVAO ? 'ivao' : 'vatsim';
        $track = $row[$source] ?? [];
        if (!isset($flight['bookingId']) && !empty($flight['network_session'])
            && ($track['session'] ?? null) === $flight['network_session'] && ($track['arrival'] ?? null) === $icao) {
            $eta = FlightForecast::arrival([$source => $track])['eldt'] ?? '----Z';
        } elseif (!empty($leg['session']) && $leg['session'] === (string) ($flight['bookingId'] ?? '')
            && ($leg['arrival'] ?? null) === $icao && ActiveFlights::hoppieRoute($row) === $this->hoppie->network()) {
            $eta = FlightForecast::arrival($row)['eldt'] ?? '----Z';
        } else {
            // A standalone request has no cruise history. Respect the initial climb guard.
            $phase = FlightPhase::vamsys($flight);
            $landing = AircraftSpeeds::landing($aircraft['code'] ?? null, $progress['distanceRemaining'] ?? null,
                $progress['groundSpeed'] ?? null, time());
            $eta = FlightForecast::arrival(['vamsys' => [
                'airborne' => true, 'phase' => $phase, 'eldt_at' => $landing, 'taxi_in' => $this->etaBuffer,
                'eta' => FlightPhase::utcTime($progress['eta'] ?? null),
                'std' => FlightPhase::utcTime($progress['std'] ?? null), 'sta' => FlightPhase::utcTime($progress['sta'] ?? null),
                'atd' => FlightPhase::utcTime($progress['atd'] ?? null), 'eobt' => FlightPhase::utcTime($progress['eobt'] ?? null),
            ]])['eldt'] ?? '----Z';
        }
        $sta = '----Z';
        $rawSta = $progress['sta'] ?? '';
        if (is_string($rawSta) && preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $rawSta)) {
            try {
                $utc = new DateTimeZone('UTC');
                $sta = (new DateTimeImmutable($rawSta, $utc))->setTimezone($utc)->format('Hi') . 'Z';
            } catch (Exception) {
                // An invalid schedule leaves the STA placeholder in place.
            }
        }
        $label = ($booking['type'] ?? '') === 'cargo' ? 'STAND ' : 'GATE  ';
        $acft = telexField($aircraft['code'] ?? null);
        $lines = [
            "FLT   {$callsign}", "ACFT  {$acft}", "STA   {$sta}",
            "ETA   {$eta}", ...telexLabelLines('RWY', strlen($runways) > 36 ? 'BY ATC' : $runways),
            ...telexLabelLines(trim($label), telexField($position, 'BY ATC')),
        ];
        if (is_numeric($booking['passengers'] ?? null) && $booking['passengers'] > 10) {
            $lines[] = 'BELT  ' . random_int(1, 9);
        }
        return telexWithWeather($station, 'ARRINFO', $lines, telexField($metar, "{$icao} N/A"),
            $this->settings->telexText('arr_remark'), $singleLine, $transitionLevel);
    }
}

function telexField(mixed $value, string $fallback = 'N/A'): string
{
    $clean = is_string($value) ? trim(preg_replace('/[^\x20-\x7e]+/', ' ', $value)) : '';
    return $clean === '' ? $fallback : $clean;
}

function telexLabelLines(string $label, string $text): array
{
    if ($text === '') {
        return [];
    }
    $lines = explode("\n", wrapTelexText($text, 18));
    foreach ($lines as $index => &$line) {
        $line = ($index === 0 ? str_pad($label, 6) : '      ') . $line;
    }
    return $lines;
}

function telexWithWeather(
    string $station, string $type, array $lines, string $weather, string $remark, bool $singleLine, ?string $transitionLevel = null,
): string {
    $separator = $singleLine ? Hoppie::SINGLE_LINE_SEPARATOR : "\n";
    $wrapField = static fn (string $field): string => $singleLine ? $field
        : implode("\n", array_map('trim', explode("\n", wrapTelexText($field, 24))));
    if ($singleLine) {
        $lines = array_map(static fn (string $line): string => preg_replace('/^([A-Z]+) {2,}/', '$1 ', trim($line)), $lines);
    }
    $weatherLabel = $singleLine ? 'WX ' : 'WX    ';
    $remarkLabel = $singleLine ? 'RMK ' : 'RMK   ';
    $body = implode($separator, [...$lines, $wrapField($weatherLabel . $weather)]);
    if ($transitionLevel !== null) {
        $label = $singleLine ? 'TRL ' : 'TRL   ';
        $body .= $separator . $label . $transitionLevel;
    }
    if ($remark !== '') {
        $withRemark = frameTelex($station, $body . $separator . $wrapField($remarkLabel . $remark), $type, $singleLine);
        if (strlen($withRemark) <= Hoppie::TELEX_MAX_LENGTH) {
            return $withRemark;
        }
    }
    return frameTelex($station, $body, $type, $singleLine);
}
