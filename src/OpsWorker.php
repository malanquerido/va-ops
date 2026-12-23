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
