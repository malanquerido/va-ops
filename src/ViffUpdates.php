<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;

final class ViffUpdates
{
    private const MAX_TAXI_SPEED = 35;
    private const TAKEOFF_SPEED = 80;

    public function __construct(
        private Viff $viff,
        private Vatsim $vatsim,
        private Airports $airports,
        private Hoppie $hoppie,
        private Settings $settings,
        private DeliveryState $delivery,
        private array $routes,
        private Closure $report,
        private ?OpsLog $ops = null
    ) {
    }

    /** @param array<string, true> $departureNotices Callsigns notified by DEPINFO this run. */
    public function run(
        array $availableStations,
        array $flightMap,
        ?int $now = null,
        array $departureNotices = [],
        array $matchedBookings = [],
        array $previousLegs = [],
        bool $boardRefreshed = false,
    ): void {
        if ($availableStations === [] || !$this->settings->telexEnabled('viff') || !$this->viff->available()) {
            return;
        }
        $policy = $this->settings->aircraftPolicy();
        if (!$policy['active']) {
            return;
        }
        try {
            $pilots = $this->vatsim->data()['pilots'];
        } catch (ApiFailure $error) {
            ($this->report)($error->getMessage(), $error);
            return;
        }
        $now ??= time();
        foreach ($pilots as $pilot) {
            $callsign = is_string($pilot['callsign'] ?? null) ? strtoupper($pilot['callsign']) : '';
            $station = Config::stationForCallsign($callsign, $this->routes);
            $airport = icaoCode($pilot['departure'] ?? null);
            $speed = $pilot['groundspeed'] ?? null;
            $matched = $matchedBookings[$callsign] ?? null;
            if ($this->hoppie->awaitingContact($callsign) || ($matched === null && isset($previousLegs[$callsign]))) {
                continue;
            }
            $session = FlightMatching::legSession(Viff::flightSession($pilot), $matched['new_booking'] ?? null);
            if (isset($departureNotices[$callsign]) || $station === null || !in_array($station, $availableStations, true) || $airport === null
                || !is_numeric($speed) || $speed < 0 || $session === null) {
                continue;
            }
            $booking = $matched['flight'] ?? departureBooking($flightMap, $callsign, $airport);
            $registration = strtoupper(telexField($booking['aircraft']['registration'] ?? null, ''));
            $options = $policy['aircraft'][$registration] ?? [];
            if ($policy['enabled'] && empty($options['selected'])) {
                continue;
            }
            $key = 'viff:' . $session;
            $previous = $this->delivery->viffBaseline($session, $now);
            $phase = FlightPhase::vamsys($booking);
            $taxi = FlightPhase::taxiOut($phase);
            if ((!empty($booking['progress']['atd']) && !$taxi) || $previous['airborne'] || $speed >= self::TAKEOFF_SPEED) {
                if (!$previous['airborne']) {
                    $this->delivery->saveViffTimings($session, array_replace($previous, ['airborne' => 1]), $now);
                } elseif (!$boardRefreshed) {
                    $this->delivery->touchViffSessions([$session], $now);
                }
                $pending = $this->ops?->deferredAutomatic($key);
                if (($pending['status'] ?? null) === 'pending') {
                    $this->ops->setStatus($pending['id'], 'expired', 'The aircraft had already departed before SLOTINFO could be sent.');
                }
                continue;
            }
            if (!$boardRefreshed && ($previous['confirmed'] !== [] || isset($previous['sid']) || isset($previous['runway']))) {
                $this->delivery->touchViffSessions([$session], $now);
            }
            if ($speed > self::MAX_TAXI_SPEED) {
                continue;
            }
            $liveCallsign = $callsign;
            $callsign = $matched['recipient'] ?? $callsign;
            $station = Config::stationForCallsign($callsign, $this->routes);
            if (!in_array($station, $availableStations, true) || $this->hoppie->awaitingContact($callsign)) {
                continue;
            }
            try {
                if (!$this->airports->onGround($airport, $pilot['latitude'] ?? null, $pilot['longitude'] ?? null, $pilot['altitude'] ?? null)) {
                    continue;
                }
                $pending = $this->ops?->deferredAutomatic($key);
                if (($pending['status'] ?? null) === 'pending' && $pending['aircraft'] !== $callsign && !empty($matched['ready'])) {
                    $this->ops->retargetPending($pending['id'], $station, $callsign, $pending['body']);
                    $pending['station'] = $station;
                    $pending['aircraft'] = $callsign;
                }
                $unavailable = $matched === null ? null : matchedTelexBlock($this->hoppie, $this->routes, $station, $callsign,
                    $booking['booking']['callsign'], $matched['ready'], $this->report);
                if (($pending['status'] ?? null) === 'pending') {
                    if ($unavailable !== null) {
                        $this->ops->setStatus($pending['id'], 'pending', $unavailable);
                    } elseif ($pending['station'] === $station) {
                        retryAutomaticTelex($this->ops, $this->hoppie, $pending, $this->report,
                            flightId: $this->ops->viffFlightId($session, $callsign));
                    }
                    continue;
                }
                if ($matched === null && $this->hoppie->unavailableReason($station, $callsign) !== null) {
                    continue;
                }
                $observed = $this->viff->departure($liveCallsign, $airport, $pilot);
            } catch (ApiFailure $error) {
                ($this->report)($error->getMessage(), $error);
                break;
            }
            $current = array_replace($previous, $observed);
            if ($previous === $current) {
                if (isset($observed['tobt']) || isset($observed['tsat']) || isset($observed['ctot']) || isset($observed['runway']) || isset($observed['sid'])) {
                    $this->delivery->saveViffTimings($session, $current, $now, $observed);
                }
                continue;
            }
            $changed = array_filter($current, static fn (mixed $value, string $key): bool =>
                $value !== null && $value !== $previous[$key], ARRAY_FILTER_USE_BOTH);
            if ($current['airborne'] || array_intersect_key($changed, ['tsat' => true, 'ctot' => true, 'sid' => true]) === []) {
                $this->delivery->saveViffTimings($session, $current, $now, $observed);
                continue;
            }
            $lines = ['VIFF DEP UPDATE'];
            $onRejection = $current;
            foreach (['tobt' => 'TOBT', 'tsat' => 'TSAT', 'ctot' => 'CTOT', 'runway' => 'RWY', 'sid' => 'SID'] as $type => $label) {
                if ($type === 'tsat' && $current['is_cdm'] === false) {
                    $lines[] = 'ACDM NO MEASURE.';
                } elseif (isset($changed[$type]) || ($current[$type] !== null
                    && (($type === 'tobt' && isset($observed['tobt'])) || ($type === 'runway' && isset($changed['sid']))))) {
                    $suffix = in_array($type, ['runway', 'sid'], true) ? '' : 'Z';
                    $lines[] = str_pad($label, 4) . "  {$current[$type]}{$suffix}";
                    $onRejection[$type] = $previous[$type];
                }
            }
            // Persist first so an uncertain delivery or a worker restart cannot repeat the same notice.
            $this->delivery->saveViffTimings($session, $current, $now, $observed);
            array_push($lines, 'ADVS TOBT CHANGE VIA', 'https://vats.im/vdgs');
            $singleLine = !empty($options['single_line']);
            $body = implode($singleLine ? Hoppie::SINGLE_LINE_SEPARATOR : "\n", $lines);
            $text = frameTelex($station, $body, 'SLOTINFO', $singleLine);
            $flightId = $this->ops?->viffFlightId($session, $callsign);
            if ($unavailable !== null) {
                $this->ops?->deferAutomatic($key, $station, $callsign, 'automatic_out', $text, $unavailable, flightId: $flightId);
                continue;
            }
            try {
                $sent = $this->hoppie->send($station, $callsign, $text, automatic: true);
            } catch (ApiFailure $error) {
                $this->ops?->record($station, $callsign, 'automatic_out', $text, 'unknown', error: $error->getMessage(), flightId: $flightId);
                ($this->report)('vIFF departure update: ' . $error->getMessage(), $error);
                break;
            }
            if (!$sent) {
                if ($this->hoppie->wasBlockedBeforeSend() && $this->ops !== null) {
                    $this->ops->deferAutomatic($key, $station, $callsign, 'automatic_out', $text, $this->hoppie->rejection(), flightId: $flightId);
                    continue;
                }
                $this->delivery->saveViffTimings($session, $onRejection, $now, $observed);
                ($this->report)('vIFF departure update: Hoppie rejected the TELEX.', null, 'Hoppie telex ' . $station);
            }
            $this->ops?->record($station, $callsign, 'automatic_out', $text, $sent ? 'sent' : 'rejected',
                error: $this->hoppie->rejection(), flightId: $flightId);
        }
    }
}
