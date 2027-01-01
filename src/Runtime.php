<?php

declare(strict_types=1);

namespace VaAcars;

use RuntimeException;

function loadRuntime(string $entry): void
{
    $core = ['Schema', 'Config', 'Http', 'Cache', 'Hoppie', 'Ivao', 'FlightPhase', 'FlightForecast', 'MatchRules', 'MatchState', 'FlightDestination', 'FlightMatching', 'FlightRegistry', 'Flight', 'FlightTimes', 'RecipientResolver', 'ActiveFlights'];
    $web = ['WebSecurity', 'OpsWeb', 'OpsPage'];
    $pilotAuth = ['PilotOAuth', 'VamsysTokenCipher', 'VamsysPilotConnections'];
    $next = ['NextLegStore', 'NextLeg'];
    $modules = match ($entry) {
        'ops-bootstrap' => $web,
        'ops' => [...$web, ...$core, ...$pilotAuth, ...$next, 'VamsysConnect', 'NextLegPreview', 'BookingBoard', 'TelexLimits', 'Vatsim', 'WorkerState', 'DeliveryState', 'Settings', 'Vamsys', 'SayIntentions', 'OpsLog',
            'OpsAccess', 'OpsAuthorization', 'OpsRequest', 'OpsDispatch', 'OpsSettingsRequest', 'OpsPirepsRequest', 'FlightObservations',
            'OpsDashboard', 'OpsNetworks', 'OpsFlightsView', 'OpsAcarsView', 'OpsComposerView', 'OpsSettingsView', 'OpsPirepsView',
            'FlightInfo', 'ReleaseUpdates'],
        'cli' => [...$core, ...$pilotAuth, ...$next, 'DatabaseBackups', 'MigrationRunner', 'AircraftSpeeds', 'WorkerState', 'DeliveryState', 'Settings', 'Vamsys', 'Vatsim', 'Ukcp', 'SayIntentions',
            'TelexLimits', 'Requests', 'Airports', 'Arrivals', 'PegasusReminder', 'Departures', 'Viff', 'ViffUpdates', 'OpsLog', 'AutomaticTelex',
            'FlightFeeds', 'FlightObservations', 'OpsWorker', 'PublicEvents', 'CronHealth', 'InstallCheck', 'ReleaseUpdates', 'BookingBoard', 'Timetable', 'Connections'],
        'public-flights' => [...$core, 'PublicFlights'],
        'public-events' => ['Hoppie', 'PublicEvents'],
        default => throw new RuntimeException('Unknown application entry point.'),
    };
    foreach ($modules as $module) {
        $path = __DIR__ . '/' . $module . '.php';
        if (!is_file($path)) {
            throw new RuntimeException("Application module {$module} is missing.");
        }
        require_once $path;
    }
}
