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
        $active = array_fill_keys(array_column(array_column($flights, $source), 'callsign'), true);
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
                foreach ([$booking['callsign'] ?? '', $booking['former_callsign'] ?? ''] as $alias) {
                    if ($alias !== '' && !isset($active[$alias])) {
                        $landings[$alias]['booking'] = (string) $booking['session'];
                    }
                }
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

    /** Resolve once per worker run, using the same batch presence data as OPS. */
    public function recipients(array $matches, array $rows, Cache $cache, Settings $settings, int $now): array
    {
        $network = $this->hoppie->network();
        $source = $network === Hoppie::IVAO ? 'ivao' : 'vatsim';
        $owners = $legs = $display = [];
        foreach ($rows as $row) {
            $leg = $row['vamsys'] ?? [];
            $id = $leg['session'] ?? '';
            if ($id !== '') {
                $legs[$id] = $leg;
                if (($leg['network'] ?? '') === strtoupper($source)) {
                    $owners[$leg['callsign']][$id] = true;
                }
            }
            if (isset($row[$source])) {
                $owners[$row[$source]['callsign']][$id] = true;
            }
        }
        foreach ($matches as $id => $match) {
            if (!$match['ready']) {
                continue;
            }
            $live = ActiveFlights::callsign($match['key']);
            $old = $match['former'] ?? $match['booked'];
            if ($live === $old || !empty($legs[$id]['crew'])) {
                continue;
            }
            $station = Config::stationForCallsign($live, $this->routes);
            $previous = Config::stationForCallsign($old, $this->routes);
            if (!$station || !$previous) {
                $matches[$id]['ready'] = false;
                continue;
            }
            $liveStatus = $this->hoppie->cachedPresence($station, $live, 60);
            $oldStatus = $this->hoppie->cachedPresence($previous, $old, 60);
            $key = "callsign-conflict:$source:$id:$old:$live";
            if ($liveStatus === 'online') {
                $cache->expire($key);
                continue;
            }
            if ($liveStatus !== 'offline' || $oldStatus !== 'online') {
                $matches[$id]['ready'] = false;
                $cache->expire($key);
                continue;
            }
            if (empty(array_diff_key($owners[$old] ?? [], [$id => true]))) {
                $matches[$id]['recipient'] = $old;
                $display[$id] = ['live' => $live, 'hoppie_callsign' => $old];
                $cache->expire($key);
                continue;
            }
            $matches[$id]['ready'] = false;
            $display[$id] = ['live' => $live, 'callsign_conflict' => true, 'no_live_telex' => true];
            $state = $cache->cached($key);
            if (!$state || $now - $state['seen'] > 150) {
                $state = ['first' => $now];
            }
            $state['seen'] = $now;
            $cache->store($key, $state, 300);
            $policy = $settings->aircraftPolicy();
            $options = $policy['aircraft'][$legs[$id]['registration'] ?? ''] ?? [];
            if (empty($match['former']) || $now - $state['first'] < 120 || !$policy['active']
                || !$settings->telexEnabled('callsign_notice') || ($policy['enabled'] && empty($options['selected']))
                || !empty($legs[$id]['landed']) || $this->hoppie->awaitingContact($old) || $this->hoppie->awaitingContact($live)
                || !$cache->claim($key . ':notified', FlightMatching::RECONNECT_SECONDS)) {
                continue;
            }
            $text = frameTelex($previous, "POSSIBLE CALLSIGN\nMISMATCH DETECTED\n\nPLEASE VERIFY YOUR\nACARS CALLSIGN MATCHES\nYOUR ATC CALLSIGN\n\nIF CORRECT DISREGARD", 'SYSINFO');
            try {
                $sent = $this->hoppie->send($previous, $old, $text, automatic: true);
                $this->log->record($previous, $old, 'automatic_out', $text, $sent ? 'sent' : 'rejected',
                    network: $network, error: $this->hoppie->rejection());
            } catch (ApiFailure $error) {
                $this->log->record($previous, $old, 'automatic_out', $text, 'unknown', network: $network, error: $error->getMessage());
                ($this->report)($error->getMessage(), $error);
            }
        }
        $cache->store('ops-recipients:' . $source, $display, 100);
        return $matches;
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
