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
                $tracks[$callsign][$source] = ['callsign' => $callsign, 'cid' => $pilot['cid'] ?? 0,
                    'departure' => $pilot['departure'] ?? null, 'session' => $pilot['logon_time'] ?? '', 'arrival' => $pilot['arrival'] ?? '',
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

    public function syncContacts(array $flights, array $batches, ?Cache $cache = null, ?int $now = null): void
    {
        $now ??= time();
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
                if (isset($sample['landing_at'])) {
                    $landings[$callsign]['landed_at'] = min($now, $sample['landing_at']);
                }
            }
        }
        // A feed can keep showing the same landing after the contact row has expired.
        // Remember only fingerprints of currently reported legs, never Hoppie status.
        $key = 'landing-observations:' . $network;
        $snapshot = $landings ? ($cache?->cached($key) ?? []) : [];
        $prior = $snapshot['legs'] ?? [];
        $seen = [];
        foreach ($landings as $call => $leg) {
            $track = isset($leg['track']) ? hash('sha256', $call . ':track:' . $leg['track']) : null;
            $booking = isset($leg['booking']) ? hash('sha256', $call . ':booking:' . $leg['booking']) : null;
            $priorBookingAt = $booking !== null ? ($prior[$booking] ?? null) : null;
            $priorTrack = $track !== null ? ($prior[$track] ?? null) : null;
            $first = $priorBookingAt ?? $priorTrack['at'] ?? $leg['landed_at'] ?? $now;
            if ($booking !== null) {
                if (isset($priorTrack['booking']) && $priorTrack['booking'] !== $booking) {
                    $first = $priorBookingAt ?? $now;
                }
                $seen[$booking] = $first;
            }
            if ($track !== null) {
                $seen[$track] = ['at' => $first, 'booking' => $booking ?? $priorTrack['booking'] ?? null];
            }
            if ($first <= $now - 86400) {
                unset($landings[$call]);
            } else {
                $landings[$call]['landed_at'] = $first;
            }
        }
        if ($seen && ($seen !== $prior || ($snapshot['refresh'] ?? 0) <= $now)) {
            $cache?->store($key, ['legs' => $seen, 'refresh' => $now + 900], 1800);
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
        $this->hoppie->useContacts($this->log, $this->log->updateContacts($network, $landings, array_keys($contacts), $now));
    }

    /** Resolve once per worker run, using the same batch presence data as OPS. */
    public function recipients(array $matches, array $rows, Cache $cache, Settings $settings, int $now, array $presence = []): array
    {
        $network = $this->hoppie->network();
        $source = $network === Hoppie::IVAO ? 'ivao' : 'vatsim';
        $recipientsKey = 'ops-recipients:' . $source;
        [$matches, $display, $conflicts] = RecipientResolver::resolve($matches, $rows, $this->hoppie, $this->routes,
            $cache->cached($recipientsKey) ?? [], $presence);
        foreach ($matches as $id => $match) {
            $live = ActiveFlights::callsign($match['key']);
            $old = $match['former'] ?? $match['booked'];
            if ($live === $old) {
                continue;
            }
            $key = "callsign-conflict:$source:$id:$old:$live";
            if (!isset($conflicts[$id])) {
                $cache->expire($key);
                continue;
            }
            $previous = $conflicts[$id]['station'];
            $leg = $conflicts[$id]['leg'];
            $state = $cache->cached($key);
            if (!$state || $now - $state['seen'] > 150) {
                $state = ['first' => $now];
            }
            $state['seen'] = $now;
            $cache->store($key, $state, 300);
            $policy = $settings->aircraftPolicy();
            $options = $policy['aircraft'][$leg['registration'] ?? ''] ?? [];
            if (empty($match['former']) || $now - $state['first'] < 120 || !$policy['active']
                || !$settings->telexEnabled('callsign_notice') || ($policy['enabled'] && empty($options['selected']))
                || !empty($leg['landed']) || $this->hoppie->awaitingContact($old) || $this->hoppie->awaitingContact($live)
                || !$cache->claim($key . ':notified', FlightMatching::RECONNECT_SECONDS)) {
                continue;
            }
            $text = frameTelex($previous, "POSSIBLE CALLSIGN\nMISMATCH DETECTED.\n\nPLEASE VERIFY YOUR\nACARS CALLSIGN MATCHES\nYOUR ATC CALLSIGN.\n\nIF CORRECT DISREGARD.", 'SYSINFO');
            try {
                $sent = $this->hoppie->send($previous, $old, $text, automatic: true);
                $this->log->record($previous, $old, 'automatic_out', $text, $sent ? 'sent' : 'rejected',
                    network: $network, error: $this->hoppie->rejection());
            } catch (ApiFailure $error) {
                $this->log->record($previous, $old, 'automatic_out', $text, 'unknown', network: $network, error: $error->getMessage());
                ($this->report)($error->getMessage(), $error);
            }
        }
        $cache->store($recipientsKey, $display, 100);
        return [$matches, $display];
    }

    public function refreshOnline(array $availableStations, array $activeCallsigns): array
    {
        if ($availableStations === []) {
            return [];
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
            return [];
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
        return $presence;
    }
}
