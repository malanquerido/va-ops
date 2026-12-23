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
    public function run(array $availableStations, array $flightMap, ?int $now = null, array $departureNotices = []): void
    {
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
            $session = Viff::flightSession($pilot);
            if (isset($departureNotices[$callsign]) || $station === null || !in_array($station, $availableStations, true) || $airport === null
                || !is_numeric($speed) || $speed < 0 || $session === null) {
                continue;
            }
            $booking = departureBooking($flightMap, $callsign, $airport);
            $registration = strtoupper(telexField($booking['aircraft']['registration'] ?? null, ''));
            $options = $policy['aircraft'][$registration] ?? [];
            if (($policy['enabled'] && empty($options['selected'])) || !empty($booking['progress']['atd'])) {
                continue;
            }
            $previous = $this->delivery->viffTimings($session);
            if ($previous['airborne']) {
                continue;
            }
            if ($speed >= self::TAKEOFF_SPEED) {
                $this->delivery->saveViffTimings($session, array_replace($previous, ['airborne' => 1]), $now);
                continue;
            }
            if ($speed > self::MAX_TAXI_SPEED) {
                continue;
            }
            try {
                if (!$this->airports->onGround($airport, $pilot['latitude'] ?? null, $pilot['longitude'] ?? null, $pilot['altitude'] ?? null)) {
                    continue;
                }
                $key = 'viff:' . $session;
                $pending = $this->ops?->deferredAutomatic($key);
                if (($pending['status'] ?? null) === 'pending') {
                    if ($pending['station'] === $station) {
                        retryAutomaticTelex($this->ops, $this->hoppie, $pending, $this->report);
                    }
                    continue;
                }
                if ($this->hoppie->unavailableReason($station, $callsign) !== null) {
                    continue;
                }
                $observed = $this->viff->departure($callsign, $airport, $pilot);
            } catch (ApiFailure $error) {
                ($this->report)($error->getMessage(), $error);
                break;
            }
            $current = array_replace($previous, $observed);
            if ($previous === $current) {
                continue;
            }
            $changed = array_filter($current, static fn (mixed $value, string $key): bool =>
                $value !== null && $value !== $previous[$key], ARRAY_FILTER_USE_BOTH);
            if ($current['airborne'] || array_intersect_key($changed, ['tsat' => true, 'ctot' => true, 'sid' => true]) === []) {
                $this->delivery->saveViffTimings($session, $current, $now);
                continue;
            }
            $lines = ['VIFF DEP UPDATE'];
            $onRejection = $current;
            foreach (['tobt' => 'TOBT', 'tsat' => 'TSAT', 'ctot' => 'CTOT', 'runway' => 'RWY', 'sid' => 'SID'] as $type => $label) {
                if ($type === 'tsat' && $current['is_cdm'] === false) {
                    $lines[] = 'ACDM NO MEASURE';
                } elseif (isset($changed[$type]) || ($current[$type] !== null
                    && ($type === 'tobt' || ($type === 'runway' && isset($changed['sid']))))) {
                    $suffix = in_array($type, ['runway', 'sid'], true) ? '' : 'Z';
                    $lines[] = str_pad($label, 4) . "  {$current[$type]}{$suffix}";
                    $onRejection[$type] = $previous[$type];
                }
            }
            // Persist first so an uncertain delivery or a worker restart cannot repeat the same notice.
            $this->delivery->saveViffTimings($session, $current, $now);
            array_push($lines, 'FOLLOW ATC INSTRUCTIONS', 'ADVS EOBT CHANGE VIA', 'https://vats.im/vdgs');
            $singleLine = !empty($options['single_line']);
            $body = implode($singleLine ? Hoppie::SINGLE_LINE_SEPARATOR : "\n", $lines);
            $text = frameTelex($station, $body, 'SLOTINFO', $singleLine);
            try {
                $sent = $this->hoppie->send($station, $callsign, $text, automatic: true);
            } catch (ApiFailure $error) {
                $this->ops?->record($station, $callsign, 'automatic_out', $text, 'unknown', error: $error->getMessage());
                ($this->report)('vIFF departure update: ' . $error->getMessage(), $error);
                break;
            }
            if (!$sent) {
                if ($this->hoppie->wasBlockedBeforeSend() && $this->ops !== null) {
                    $this->ops->deferAutomatic($key, $station, $callsign, 'automatic_out', $text, $this->hoppie->rejection());
                    continue;
                }
                $this->delivery->saveViffTimings($session, $onRejection, $now);
                ($this->report)('vIFF departure update: Hoppie rejected the TELEX.', null, 'Hoppie telex ' . $station);
            }
            $this->ops?->record($station, $callsign, 'automatic_out', $text, $sent ? 'sent' : 'rejected',
                error: $this->hoppie->rejection());
        }
    }
}
