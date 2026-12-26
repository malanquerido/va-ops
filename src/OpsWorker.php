<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;

final class OpsWorker
{
    public function __construct(
        private OpsLog $log,
        private Hoppie $hoppie,
        private Vatsim $vatsim,
        private array $routes,
        private Closure $report
    ) {
    }

    /** The standalone worker has no vAMSYS board. Keep only the company's last phase samples. */
    public function standaloneTracks(Cache $cache, Airports $airports, ?Ivao $ivao): array
    {
        $source = $this->hoppie->network() === Hoppie::IVAO ? 'ivao' : 'vatsim';
        $key = 'standalone-tracks:' . $source;
        $previous = $cache->cached($key) ?? [];
        $tracks = [];
        try {
            $pilots = $source === 'ivao' ? ($ivao?->flights() ?? []) : $this->vatsim->data()['pilots'];
            foreach ($pilots as $pilot) {
                $callsign = is_string($pilot['callsign'] ?? null) ? strtoupper($pilot['callsign']) : '';
                if (Config::stationForCallsign($callsign, $this->routes) === null) {
                    continue;
                }
                $sample = FlightPhase::vatsim($pilot, $previous[$callsign][$source]['sample'] ?? [], $airports, time());
                $tracks[$callsign][$source] = ['session' => $pilot['logon_time'] ?? '', 'arrival' => $pilot['arrival'] ?? '',
                    'sample' => $sample];
            }
            if ($tracks !== $previous) {
                $cache->store($key, $tracks, 1800);
            }
        } catch (ApiFailure $error) {
            ($this->report)($error->getMessage(), $error);
        }
        return $tracks;
    }

    public function syncContacts(array $flights, array $batches): void
    {
        $network = $this->hoppie->network();
        $source = $network === Hoppie::IVAO ? 'ivao' : 'vatsim';
        $landings = [];
        foreach ($flights as $key => $flight) {
            $live = $flight[$source] ?? [];
            $booking = $flight['vamsys'] ?? [];
            $callsign = $live['callsign'] ?? ActiveFlights::callsign($key);
            if (Config::stationForCallsign($callsign, $this->routes) === null) {
                continue;
            }
            $landed = !empty($booking['landed']) && ($booking['network'] ?? '') === strtoupper($source)
                && empty($booking['booking_only']) && !empty($booking['session']);
            $sample = $live['sample'] ?? [];
            $onGround = !empty($sample['landing_at']) || (!empty($sample['ground_at_destination']) && !empty($sample['airborne']));
            if (!$landed && !$onGround) {
                continue;
            }
            if ($landed) {
                $landings[$callsign]['booking'] = (string) $booking['session'];
            }
            if (!empty($live['session'])) {
                $landings[$callsign]['track'] = $live['session'] . ':' . ($live['arrival'] ?? '');
            }
        }
        $contacts = [];
        foreach ($batches as $messages) {
            foreach ($messages as $message) {
                // A PDC addressed to ATC is not visible in the company inbox.
                if (in_array($message['type'], ['telex', 'pdc'], true) && trim($message['text']) !== '') {
                    $contacts[$message['from']] = true;
                }
            }
        }
        $this->hoppie->useContacts($this->log, $this->log->updateContacts($network, $landings, array_keys($contacts)));
    }

    public function refreshOnline(array $availableStations, array $activeCallsigns): void
    {
        if ($availableStations === []) {
            return;
        }
        $candidates = $this->log->recentAircraft($this->hoppie->network());
        try {
            if ($this->hoppie->network() === Hoppie::VATSIM) {
                $candidates = array_merge($candidates, array_column($this->vatsim->data()['pilots'], 'callsign'));
            }
        } catch (ApiFailure $error) {
            ($this->report)($error->getMessage(), $error);
        }
        $routes = [];
        foreach (array_merge($candidates, $activeCallsigns) as $aircraft) {
            if (is_string($aircraft) && ($ground = Config::stationForCallsign($aircraft, $this->routes)) !== null
                && $aircraft !== $ground && in_array($ground, $availableStations, true)) {
                $routes[$aircraft] = $ground;
            }
        }
        try {
            $presence = $this->hoppie->refreshPresence(reset($availableStations), $routes);
        } catch (ApiFailure $error) {
            ($this->report)($error->getMessage(), $error);
            return;
        }
        $online = [];
        $unavailable = [];
        foreach ($presence as $aircraft => $status) {
            $station = $routes[$aircraft];
            if ($status === 'online') {
                $online[$station][] = $aircraft;
            } elseif ($status === 'station_offline') {
                $unavailable[$station] = true;
            }
        }
        foreach ($availableStations as $station) {
            if (!isset($unavailable[$station])) {
                $this->hoppie->recordPresenceRefresh($station, $online[$station] ?? []);
            }
        }
    }
}
