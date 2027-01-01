<?php

declare(strict_types=1);

namespace VaAcars;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

require_once __DIR__ . '/src/CliRuntime.php';

runCli(static function (): int {
    if (count($_SERVER['argv'] ?? []) !== 1) {
        throw new RuntimeException('Run php cron.php without arguments. See php cli.php help for commands.');
    }
    $config = Config::load(__DIR__);
    if ($config->manualMaintenance()) {
        return 0;
    }
    $config->validate();
    $directory = $config->dataDirectory();
    $lock = openWorkerLock($directory);
    if ($lock === null) {
        return 0;
    }
    if (is_file(__DIR__ . '/.maintenance')) {
        try {
            return checkPendingDeployment(__DIR__, static function () use ($directory, $config): int {
                requireExtension('sqlite3');
                $runner = new MigrationRunner($directory);
                $runner->verifyFiles();
                $runner->migrate(automatic: true);
                return checkInstallation($config, smoke: true);
            });
        } finally {
            fclose($lock);
        }
    }

    try {
        $taxiOut = $config->taxiOutMinutes();
        $taxiIn = $config->taxiInMinutes();
        requireExtension('curl');
        requireExtension('sqlite3');
        (new MigrationRunner($directory))->migrate(automatic: true);
        $routes = $config->routes();
        $stations = array_values(array_unique($routes));
        $worker = new WorkerState($directory);
        $settings = new Settings($directory);
        $delivery = new DeliveryState($directory);
        $log = new OpsLog($directory);
        $now = time();
        $worker->pruneExpiredState($now);
        $log->pruneExpiredMessages($now);
        $http = new CronHealth(new CurlHttp(), $worker);
        $report = $http->report(...);
        $cache = new Cache($directory);
        $cache->pruneExpired();
        $networks = $config->flightNetworks();
        $hoppie = Hoppie::configured($config, $http, $stations, $cache);
        $vatsim = new Vatsim($http, $cache, $config->liveDataMaxAgeSeconds(), useStoredSnapshot: false, enabled: $networks['vatsim']);
        $ivao = $networks['ivao'] ? new Ivao($http, $cache, $config->liveDataMaxAgeSeconds()) : null;
        $airports = new Airports($http, $cache, $report);
        $ukcp = $networks['vatsim'] ? new Ukcp($http, $cache, $report) : null;
        $vamsys = configuredVamsys($config, $http, $cache);
        $ops = $config->opsReady() ? $log : null;
        $pirepsEnabled = $ops !== null && $settings->pirepsEnabled();
        $viff = $networks['vatsim'] ? new Viff($http, $cache, $config->get('VIFF_API_KEY')) : null;
        $flightMapSnapshot = $mapChecked = null;
        $vamsysFlights = $vamsys === null ? null : static function () use ($vamsys, &$flightMapSnapshot, &$mapChecked): array {
            if ($flightMapSnapshot === null) {
                try {
                    $mapChecked = time();
                    $flightMapSnapshot = $vamsys->flights();
                } catch (ApiFailure $error) {
                    $flightMapSnapshot = $error;
                }
            }
            if ($flightMapSnapshot instanceof ApiFailure) {
                throw $flightMapSnapshot;
            }
            return $flightMapSnapshot;
        };
        $trackerKey = $config->get('SAYINTENTIONS_API_KEY');
        $trackerSnapshot = null;
        $sayFlights = !$networks['sayintentions'] ? null : static function () use ($http, $trackerKey, &$trackerSnapshot): array {
            if ($trackerSnapshot === null) {
                try {
                    $trackerSnapshot = SayIntentions::flights($http, $trackerKey);
                } catch (ApiFailure $error) {
                    $trackerSnapshot = $error;
                }
            }
            if ($trackerSnapshot instanceof ApiFailure) {
                throw $trackerSnapshot;
            }
            return $trackerSnapshot;
        };

        if ($hoppie !== [] && reset($hoppie)->pauseReason() === null) {
            sleep(random_int(0, count($hoppie) === 1 ? 15 : 10));
        }
        clearstatcache();
        if (is_file(__DIR__ . '/.maintenance') || Config::load(__DIR__)->manualMaintenance()) {
            return 0;
        }
        $log->expireAutomatic(time());
        $limits = new TelexLimits($cache);
        $nextLeg = $vamsys !== null && NextLeg::enabled($config, $settings)
            ? new NextLeg($config, $http, $vamsys, $settings, $report) : null;
        $dispatchers = [];
        $lastPollStarted = null;
        foreach ($hoppie as $network => $client) {
            if ($lastPollStarted !== null && $client->pauseReason() === null) {
                $secondsRemaining = random_int(3, 5) - (hrtime(true) - $lastPollStarted) / 1_000_000_000;
                if ($secondsRemaining > 0) {
                    $seconds = (int) $secondsRemaining;
                    time_nanosleep($seconds, (int) (($secondsRemaining - $seconds) * 1_000_000_000));
                }
                clearstatcache();
                if (is_file(__DIR__ . '/.maintenance') || Config::load(__DIR__)->manualMaintenance()) {
                    return 0;
                }
            }
            $isVatsim = $network === Hoppie::VATSIM;
            $arrivals = new Arrivals($vamsys, $vatsim, $client, $settings, $delivery, $config, $routes,
                $isVatsim ? $ukcp : null, $report, $log, $airports, $ivao, $cache);
            $departures = new Departures($vatsim, $airports, $client, $settings, $delivery, $routes, $report, $log,
                $isVatsim ? $viff : null, $ivao);
            $nextForNetwork = $networks[$isVatsim ? 'vatsim' : 'ivao'] ? $nextLeg : null;
            $requests = new Requests($client, $vatsim, array_keys($routes), $report, $settings, $cache, $log,
                $vamsysFlights, $sayFlights, $arrivals, $departures, $ivao, $limits, $nextForNetwork);
            $batches = [];
            foreach ($stations as $station) {
                $lastPollStarted = hrtime(true);
                $messages = $requests->receive($station);
                if ($messages !== null) {
                    $batches[$station] = $messages;
                }
            }
            $dispatchers[$network] = [$batches, $arrivals, $departures, $requests];
        }
        try {
            $vatsim->data();
        } catch (ApiFailure $error) {
            $report($error->getMessage(), $error);
        }
        $flightMap = null;
        if ($vamsysFlights !== null) {
            try {
                $flightMap = $vamsysFlights();
            } catch (ApiFailure $error) {
                $report($error->getMessage(), $error);
                $flightMap = $error;
            }
        }
        if ($sayFlights !== null && $ops === null) {
            try {
                $sayFlights();
            } catch (ApiFailure $error) {
                $report($error->getMessage(), $error);
            }
        }
        if ($ivao !== null && $ops === null) {
            try {
                $ivao->flights();
            } catch (ApiFailure $error) {
                $report($error->getMessage(), $error, 'IVAO feed');
            }
        }
        $pegasus = $vamsys !== null && $dispatchers !== [] && $settings->telexEnabled('pegasus_reminder')
            && $settings->aircraftPolicy()['active'];
        $boardFlights = [];
        $boardSnapshot = null;
        $matches = [];
        if (($ops !== null || $dispatchers !== []) && $vamsys !== null) {
            $board = new ActiveFlights($cache, $config->liveDataMaxAgeSeconds(), $delivery);
            $matches = $board->publish($flightMap, $vamsys, $vatsim, array_keys($routes), $report,
                $taxiOut, $taxiIn, $sayFlights, SayIntentions::OPS_TELEX_ENABLED, $airports, ivao: $ivao, includeBookings: $ops !== null || $pegasus,
                ukcp: $ops !== null || $settings->telexEnabled('stand_updates') ? $ukcp : null,
                connections: $ops !== null ? new Connections($config, $delivery,
                    new Timetable($vamsys, $cache, $config->get('VAMSYS_CLIENT_ID'), $report)) : null,
                registry: $log->registry(),
                observations: $pirepsEnabled ? new FlightObservations($cache) : null);
            $boardSnapshot = $board->snapshot();
            $boardFlights = $boardSnapshot['flights'] ?? [];
            if (!empty($boardSnapshot['sources']['vatsim'])) {
                $sessions = array_column(array_column($boardFlights, 'vatsim'), 'viff_session');
                $delivery->touchViffSessions(array_filter($sessions), time());
            }
        }
        $departureFlightMap = Flight::operationalMap(is_array($flightMap) ? $flightMap : [], $boardFlights);
        $trackerAliases = FlightMatching::dispatchBookings($departureFlightMap, $matches['sayintentions'] ?? []);
        foreach ($dispatchers as $network => [$batches, $arrivals, $departures, $requests]) {
            $client = $hoppie[$network];
            $opsWorker = new OpsWorker($log, $client, $vatsim, $routes, $report);
            $tracks = $vamsys === null ? $opsWorker->standaloneTracks($cache, $airports, $ivao) : $boardFlights;
            $opsWorker->syncContacts($tracks, $batches, $cache);
            $availableStations = array_keys($batches);
            if ($availableStations === []) {
                continue;
            }
            $arrivals->useBoardFlights($tracks);
            $source = $network === Hoppie::IVAO ? 'ivao' : 'vatsim';
            $networkMatches = $matches[$source] ?? [];
            $presence = [];
            if ($ops !== null || $pegasus || $networkMatches !== []) {
                $presence = $opsWorker->refreshOnline($availableStations,
                    RecipientResolver::knownCallsigns($boardFlights, $networkMatches, $network));
            }
            [$networkMatches, $decisions] = $opsWorker->recipients($networkMatches, $boardFlights, $cache, $settings, time(), $presence);
            $matchedBookings = FlightMatching::dispatchBookings($departureFlightMap, $networkMatches);
            $requestBoard = RecipientResolver::requestBoard($boardSnapshot, $source, $decisions);
            if ($vamsys === null) {
                $log->registry()->sync($tracks, [$source => true], time());
                $log->useFlights(['flights' => $tracks, 'sources' => [$source => true]], $network);
            } else {
                $log->useFlights($requestBoard, $network);
            }
            $previousLegs = $requestBoard['previous_legs'][$source] ?? [];
            $reminder = $pegasus && $boardSnapshot !== null
                ? new PegasusReminder($cache, $client, $log, $report, $boardSnapshot, $mapChecked) : null;
            $sendDepartures = static fn (?\Closure $sendWithLogon = null): array => $departures->run(
                $availableStations, $departureFlightMap, $sayFlights,
                matchedBookings: $matchedBookings, trackerAliases: $trackerAliases, previousLegs: $previousLegs,
                reminder: $reminder, sendWithLogon: $sendWithLogon);
            $departureNotices = $requests->respond($batches, $requestBoard, $networkMatches, $sendDepartures);
            $nextForNetwork?->verifyLiveContacts($network, $requestBoard['flights'] ?? [], $networkMatches, $presence, time());
            if (is_array($flightMap)) {
                $arrivals->run($availableStations, $departureFlightMap, $networkMatches, $previousLegs, $boardFlights);
            }
            $departureNotices ??= $sendDepartures();
            if ($network === Hoppie::VATSIM && $viff !== null) {
                (new ViffUpdates($viff, $vatsim, $airports, $client, $settings, $delivery, $routes, $report, $log))
                    ->run($availableStations, $departureFlightMap, departureNotices: $departureNotices,
                        matchedBookings: $matchedBookings, previousLegs: $previousLegs,
                        boardRefreshed: !empty($boardSnapshot['sources']['vatsim']));
            }
        }
        foreach (array_filter(['OurAirports catalogue' => $airports, 'UKCP stand catalog' => $ukcp]) as $service => $catalogue) {
            try {
                $catalogue->refreshIfKnown($worker->hasCronOutage($service));
            } catch (ApiFailure $error) {
                $report($error->getMessage(), $error);
            }
        }
        if ($vamsys !== null && $settings->aircraftPolicy()['enabled'] && $vamsys->fleetStatus()['retry_in'] === 0) {
            try {
                $vamsys->aircraft(report: $report);
            } catch (ApiFailure $error) {
                $report($error->getMessage(), $error);
            }
        }
        if ($config->enabled('OPS_PUBLIC_EVENTS') && $vamsys !== null) {
            try {
                (new PublicEvents($directory, $config->get('VAMSYS_CLIENT_ID')))->refresh($vamsys);
            } catch (ApiFailure $error) {
                $report($error->getMessage(), $error, 'vAMSYS activities');
            }
        }
        pruneHistory($worker, $delivery, $log, new DateTimeImmutable('now', new DateTimeZone('UTC')));
        if ($pirepsEnabled && $vamsys !== null) {
            $pirepLists = [
                'vAMSYS PIREP list' => static fn (): array => $vamsys->pireps(Settings::DEFAULT_PAGE_SIZE, '', []),
                'vAMSYS PIREP queue' => $vamsys->refreshPirepQueue(...),
            ];
            foreach ($pirepLists as $service => $refresh) {
                try {
                    if (isset($refresh()['fallback'])) {
                        $report('Using the last successful PIREP results while waiting for a refresh.', service: $service);
                    } else {
                        $http->success($service);
                    }
                } catch (ApiFailure $error) {
                    $report($error->getMessage(), $error, $service);
                }
            }
            try {
                $vamsys->refreshPirepPilotDirectory();
            } catch (ApiFailure $error) {
                $report($error->getMessage(), $error, 'vAMSYS PIREP pilot directory');
            }
        }
        if ($ops !== null) {
            (new ReleaseUpdates($cache))->refresh(new CurlHttp());
        }
        $http->success('Cron worker');
    } catch (\Throwable $error) {
        if (!isset($http)) {
            throw $error;
        }
        $http->report(sprintf('Command failed (%s at %s:%d).', $error::class, basename($error->getFile()), $error->getLine()),
            null, 'Cron worker');
    } finally {
        try {
            if (isset($limits) && ($summary = $limits->summary()) !== null) {
                logLine($summary);
            }
            $exitCode = isset($http) ? $http->notify(logLine(...), time()) : 1;
        } finally {
            fclose($lock);
        }
    }
    return $exitCode;
});
