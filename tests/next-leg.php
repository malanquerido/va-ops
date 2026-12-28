<?php

declare(strict_types=1);

namespace VaAcars;

function exerciseNextLeg(string $directory): void
{
    $root = $directory . '/next-leg';
    mkdir($root . '/db', 0700, true);
    file_put_contents($root . '/.env', exampleEnv() . "\n" . <<<'ENV'
OPS_ENABLED=1
OPS_REDIRECT_URI="https://next.ops.example.com/"
OPS_ADMINS="123"
CALLSIGN_PREFIXES="EXV"
HOPPIE_LOGON_VATSIM="fixture-next"
VAMSYS_CLIENT_ID="1"
VAMSYS_CLIENT_SECRET="fixture-secret"
VAMSYS_SCOPE="ops:read"
VAMSYS_PILOT_CLIENT_ID="2"
VAMSYS_PILOT_SCOPE="identity:basic pilot:read flights:read flights:write"
ENV
    );
    $config = Config::load($root, useEnvironment: false);
    (new MigrationRunner($config->databaseDirectory()))->migrate();
    $settings = new Settings($config->databaseDirectory());
    $cache = new Cache($config->databaseDirectory());
    $store = new NextLegStore($config);
    expect(!is_file($config->databaseDirectory() . '/vamsys.key'), 'An unused NEXT store does not create a key.');
    $now = strtotime('2026-04-04T23:40:00Z');
    expect(NextLeg::enabled($config, $settings), 'A fully configured NEXT command is enabled by default.');
    exerciseAdminSettingRequirements($root, $config);
    $settings->setTelexEnabled('NEXT', true);
    $flight = new Flight(['vamsys' => [
        'session' => '100', 'airborne' => true, 'phase' => 'Cruise', 'cruise_count' => 3, 'network' => 'VATSIM', 'arrival' => 'EDDH',
        'registration' => 'D-AEXV', 'eldt_at' => $now + 10 * 60, 'taxi_in' => 8,
    ]]);
    $booking = ['id' => 100, 'pilot_id' => 123, 'airline_id' => 10, 'aircraft_id' => 456, 'fleet_id' => 24];
    $request = ['route_id' => 200, 'aircraft_id' => 456, 'departure_time' => '2026-04-05T00:43:00+00:00', 'network' => 'vatsim'];
    $created = ['id' => 101, 'callsign' => 'EXV1234', 'pilot_id' => 123, 'airline_id' => 10] + $request;
    $route = ['id' => 200, 'departure_time' => '00:40:00', 'hidden' => false];
    $http = new FakeHttp([
        'vAMSYS OAuth' => [['access_token' => 'ops-token', 'expires_in' => 86400]],
        'vAMSYS NEXT source booking' => array_fill(0, 4, ['data' => $booking]),
        'vAMSYS Pilot OAuth' => [['access_token' => 'new-pilot-token', 'refresh_token' => 'rotated', 'expires_in' => 3600]],
        'vAMSYS NEXT aircraft' => [['data' => ['id' => 456, 'airline_id' => 10, 'fleet_id' => 24, 'registration' => 'D-AEXV']]],
        'vAMSYS timetable airports' => [['data' => [['id' => 14, 'icao' => 'EDDH']]], ['data' => [['id' => 15, 'icao' => 'EDDM']]]],
        'vAMSYS NEXT routes' => [['data' => [$route, ['id' => 201, 'departure_time' => '01:00:00']]]],
        'vAMSYS NEXT booking' => [new ApiFailure('Timeout')],
        'vAMSYS NEXT booking lookup' => [['data' => [$created]]],
        'vAMSYS NEXT OFP' => [new ApiFailure('Missing OFP', 404), ['data' => ['dispatch_id' => 'example']]],
        'Hoppie poll' => ['ok {EXV707 telex {NEXT EDDM}}', 'ok {EXV707 telex {NEXT EDDM}}'],
        'Hoppie ping' => ['ok {EXVOPS EXV707}', 'ok {EXVOPS EXV707}'],
        'Hoppie telex' => ['ok'],
    ]);
    $ops = new Vamsys($http, $cache, '1', 'fixture-secret', 'ops:read');
    $reply = new NextLeg($config, $http, $ops, $settings, static function (): void {});
    $hoppie = new Hoppie($http, 'fixture-next', ['EXVOPS'], $cache);
    $log = new OpsLog($config->databaseDirectory());
    $requests = new Requests($hoppie, new Vatsim($http, $cache), ['EXV'], static function (): void {}, $settings, $cache,
        $log, nextLeg: $reply);
    $first = $requests->receive('EXVOPS');
    expect($first[0]['command'] === 'NEXT' && $first[0]['airport'] === 'EDDM', 'Normalize the NEXT destination before cooldown.');
    $requests->respond(['EXVOPS' => $first]);
    expect(array_column($http->calls, 'service') === ['Hoppie poll'],
        'NEXT without a confirmed match stays silent and makes no vAMSYS request.');
    expect($requests->receive('EXVOPS') === [], 'Suppress immediate duplicate NEXT requests.');

    $row = $flight->row + ['vatsim' => ['session' => 'vatsim-fixture']];
    $requests->respond(['EXVOPS' => $first], [
        'flights' => ['EXV707' => $row],
        'sources' => ['vamsys' => true, 'vatsim' => true],
    ], ['100' => ['confirmed' => true, 'ready' => true, 'session' => 'vatsim-fixture']]);
    $notice = end($http->calls)['form']['packet'] ?? null;
    expect($notice === "COMPANY MSG FROM EXVOPS\n\nPLS VERIFY IDENTITY AT\nnext.ops.example.com/va\nmsys"
        . "\n\nAFT VERIFY PLS RESEND\nNEXT EDDM\n\nEND",
        'Wrap the connection URL every 23 characters and show the exact command to resend.');
    $messages = $log->latest(['callsign' => 'EXV707']);
    expect(count($messages) === 2 && $messages[0]['expires_at'] > $messages[0]['stamp']
        && $messages[1]['expires_at'] === $messages[1]['stamp'] + NextLegStore::BOOKING_TTL,
        'Keep both the incoming NEXT request and its reply in the expiring TELEX history.');
    $connection = $store->connect('123', '10', [
        'token' => 'old-pilot-token', 'refresh_token' => 'original', 'token_expires' => $now - 1,
    ], $now);
    expect($store->connected($connection, $now) && !$store->connected(str_repeat('0', 48), $now), 'Only the current connection can disconnect.');
    $pending = $reply->reply('EXVOPS', Hoppie::VATSIM, 'EDDM', $flight, $now);
    expect(is_string($pending) && str_contains($pending, 'PLS CHECK VAMSYS.'), 'Treat a timeout as an uncertain booking.');
    $confirmed = $reply->reply('EXVOPS', Hoppie::VATSIM, 'EDDM', $flight, $now + 120);
    expect(is_string($confirmed) && str_contains($confirmed, "NEXT EXV1234 TO EDDM.\nCREATE OFP IN VAMSYS.\n"
        . "ATCFP NEEDS SUBMISSION.\nEXPECT DEPINFO AFT LOGON"), 'Confirm the recovered booking and state that OFP and ATCFP are needed.');
    $withOfp = $reply->reply('EXVOPS', Hoppie::VATSIM, 'EDDM', $flight, $now + 240);
    expect(is_string($withOfp) && !str_contains($withOfp, 'CREATE OFP') && str_contains($withOfp, 'ATCFP NEEDS SUBMISSION.'),
        'Omit OFP creation when a plan is attached and retain the ATCFP reminder.');
    $calls = array_values(array_filter($http->calls, static fn (array $call): bool => $call['service'] === 'vAMSYS NEXT booking'));
    expect(count($calls) === 1 && $calls[0]['json'] === $request
        && in_array('Authorization: Bearer new-pilot-token', $calls[0]['headers'], true),
        'Refresh consent and submit only the requested fields, with the ETD across UTC midnight.');
    $aircraftCalls = array_values(array_filter($http->calls, static fn (array $call): bool => $call['service'] === 'vAMSYS NEXT aircraft'));
    expect(count($aircraftCalls) === 1 && $aircraftCalls[0]['url'] === 'https://vamsys.io/api/v3/operations/fleet/24/aircraft/456',
        'Read the booked aircraft through its fleet, using the documented Operations API GET endpoint.');
    $rotated = $store->connection('123', '10', $now);
    expect(is_array($rotated) && $rotated['refresh_token'] === 'rotated'
        && $rotated['refresh_expires_at'] === $now + NextLegStore::REFRESH_TTL,
        'Store the rotated refresh token with its new expiry.');
    $store->disconnect($connection);
    expect($store->connection('123', '10', $now) === null && $store->attempt('100', $now)['booked_callsign'] === 'EXV1234',
        'Disconnect removes consent without forgetting the prior booking.');
    $settings->setTelexEnabled('NEXT', false);
    expect($reply->reply('EXVOPS', Hoppie::VATSIM, 'EDDM', $flight, $now + 360) === null,
        'The booking service honors a disabled admin setting.');
    expect(NextLeg::selectRoute([$route, ['id' => 202] + $route], strtotime($request['departure_time'])) === false,
        'A tie between different company routes requires manual booking.');
    exerciseNextLegOutcomes($config, $settings, $cache, $store, $now);
    exerciseNextLegAfterLanding($config, $settings, $cache, $log);
    exercisePilotCommandFormats($config, $settings, $cache, $log);
    exerciseNextLegPreview($config, $settings, $cache, $store, $now);
    exerciseNextLegRetention($config, $store, $now);
    exerciseSharedPilotConsent($config, $settings, $cache, $store);
    exercisePilotKey($root, $config, $store);
    $full = 'EXPECT DEPINFO AFT LOGON';
    expect(telexSentence($full) === $full && telexSentence($full . '.') === $full
        && wrapTelexText(str_repeat('A', 24) . ".\nNEXT LINE.", 24) === str_repeat('A', 24) . "\nNEXT LINE.",
        'Never put a terminal period on a separate line.');
}

function exercisePilotCommandFormats(Config $config, Settings $settings, Cache $cache, OpsLog $log): void
{
    $settings->setTelexEnabled('NEXT', true);
    $nextMessages = ['NEXT', 'NEXT ED1F', 'NEXT FLIGHT WILL BE DELAYED', 'NEXT EDDF PLEASE', 'NEXT'];
    $input = [
        ['EXV371', 'next icao'], ['EXV371', 'NEXT ICAO'], ['EXV371', 'NEXT EDDM'],
        ['EXV372', 'METAR ICAO'], ['EXV372', 'METAR EDDF'],
        ...array_map(static fn (string $text): array => ['EXV373', $text], $nextMessages),
        ['EXV374', 'METAR EDDF TEST'],
        ['EXV375', 'DLY 0'], ['EXV375', 'DLY 1000'], ['EXV375', 'DLY 999 ?Wetter'],
        ['EXV376', 'Awaiting ATC clearance.'],
    ];
    $pilots = array_unique(array_column($input, 0));
    $http = new FakeHttp([
        'Hoppie poll' => ['ok ' . implode(' ', array_map(
            static fn (array $message): string => '{' . $message[0] . ' telex {' . $message[1] . '}}', $input))],
        'Hoppie ping' => ['ok {EXVOPS ' . implode(' ', $pilots) . '}'],
        'Hoppie telex' => array_fill(0, 6, 'ok'),
        'VATSIM METAR' => ['EDDF ' . gmdate('dHi') . 'Z 22005KT CAVOK 10/04 Q1013'],
    ]);
    $report = static fn (string $message) => throw new \RuntimeException($message);
    $hoppie = new Hoppie($http, 'fixture-command-formats', ['EXVOPS'], $cache);
    $hoppie->refreshPresence('EXVOPS', array_fill_keys($pilots, 'EXVOPS'));
    $service = new NextLeg($config, $http, new Vamsys($http, $cache, '1', 'fixture-secret', 'ops:read'), $settings, $report);
    $requests = new Requests($hoppie, new Vatsim($http, $cache), ['EXV'], $report, $settings, $cache, $log, nextLeg: $service);
    $received = $requests->receive('EXVOPS');
    expect(count($received) === count($input) && $received[2]['enabled'] && $received[2]['airport'] === 'EDDM',
        'Keep malformed reports in ACARS and allow a corrected NEXT immediately after a format hint.');
    $requests->respond(['EXVOPS' => $received]);

    $sends = array_values(array_filter($http->calls, static fn (array $call): bool => $call['service'] === 'Hoppie telex'));
    $packets = array_column(array_column($sends, 'form'), 'packet');
    $placeholder = " ICAO\nPLS REPLACE ICAO WITH\nYOUR DESIRED ICAO CODE\nAND RESEND.\n\nEND";
    $invalid = "SYSINFO FROM EXVOPS\n\nYOUR LAST MESSAGE COULD\nNOT BE AUTO-PROCESSED.\nPLS RESEND OR WAIT FOR\nMANUAL RPLY BY DISPATCH.\n\nEND";
    expect($packets[0] === "SYSINFO FROM EXVOPS\n\nTO USE NEXT" . $placeholder
        && $packets[1] === "SYSINFO FROM EXVOPS\n\nTO USE METAR" . $placeholder
        && str_starts_with($packets[2], "METAR FROM EXVOPS\n\nMETAR EDDF")
        && array_slice($packets, 3, 2) === [$invalid, $invalid]
        && $packets[5] === "SYSINFO FROM EXVOPS\n\nDLY 999 MIN RECEIVED.\n\nEND"
        && count($packets) === 6,
        'Send the two exact SYSINFO notices, limit duplicates and still process valid corrections.');
    $manual = $log->latest(['callsign' => 'EXV373', 'order' => 'asc']);
    expect(array_column($manual, 'body') === $nextMessages
        && array_unique(array_column($manual, 'kind')) === ['manual_in']
        && array_unique(array_column($manual, 'expires_at')) === [null],
        'Keep all NEXT free text as manual messages without the command expiry, including repeats.');
    $delayReports = array_column($log->latest(['callsign' => 'EXV375', 'type' => 'delays']), 'delay_minutes');
    expect($delayReports === [999] && OpsLog::delayMinutes('DLY 1') === 1 && OpsLog::delayMinutes('DLY 999') === 999
        && OpsLog::delayMinutes('DLY 20 ' . str_repeat('?', 90)) === 20 && OpsLog::delayMinutes("DLY\t20") === null,
        'Accept the full minute range and arbitrary reason text while enforcing the command separator.');
    $longStation = frameTelex('EXVCOMPANYSTATIO', 'AND RESEND.', 'SYSINFO');
    expect(max(array_map('strlen', explode("\n", $longStation))) <= 24 && compactTelexPreview($longStation) !== null,
        'Keep SYSINFO within line length limits even with a long station identifier.');
    $settings->setTelexEnabled('NEXT', false);
}

function exerciseNextLegAfterLanding(Config $config, Settings $settings, Cache $cache, OpsLog $log): void
{
    $settings->setTelexEnabled('NEXT', true);
    $landing = intdiv(time(), 60) * 60;
    $http = new FakeHttp([
        'Hoppie poll' => ['ok {EXV240 telex {NEXT EDDM}}'],
        'Hoppie ping' => ['ok {EXVOPS EXV240}'],
    ]);
    $report = static fn (string $message) => throw new \RuntimeException($message);
    $ops = new Vamsys($http, $cache, '1', 'fixture-secret', 'ops:read');
    $hoppie = new Hoppie($http, 'fixture-next-taxi-in', ['EXVOPS'], $cache);
    $vatsim = new Vatsim($http, $cache);
    $service = new NextLeg($config, $http, $ops, $settings, $report);
    $worker = new OpsWorker($log, $hoppie, $vatsim, $config->routes(), $report);
    $requests = new Requests($hoppie, $vatsim, ['EXV'], $report, $settings, $cache, $log, nextLeg: $service);
    $airborne = ['callsign' => 'EXV240', 'session' => '240', 'phase' => 'Approach', 'airborne' => true,
        'network' => 'VATSIM', 'arrival' => 'EDDH', 'registration' => 'D-AEXV'];
    $leg = ['phase' => 'Taxiing to gate', 'landed' => true, 'landing_at' => $landing] + $airborne;
    $row = ['vamsys' => $leg, 'vatsim' => ['session' => 'taxi-in-session', 'arrival' => 'EDDH']];
    $board = ['flights' => ['EXV240' => $row], 'sources' => ['vamsys' => true, 'vatsim' => true]];
    $worker->syncContacts($board['flights'], [], $cache, $landing);
    expect($hoppie->awaitingContact('EXV240'), 'Landing requires renewed Hoppie contact.');
    $batches = ['EXVOPS' => $requests->receive('EXVOPS')];
    $worker->syncContacts($board['flights'], $batches, $cache, $landing);
    $requests->respond($batches, $board, ['240' => ['confirmed' => true, 'ready' => true, 'session' => 'taxi-in-session']]);
    $messages = $log->latest(['callsign' => 'EXV240']);
    expect(!$hoppie->awaitingContact('EXV240') && array_column($messages, 'status') === ['received'],
        'Log NEXT after touchdown even when the message resumes Hoppie contact and the match remains confirmed.');

    foreach ([
        ['vamsys' => ['phase' => 'On blocks', 'landed' => true] + $airborne],
        ['vamsys' => ['phase' => 'Completed', 'landed' => true] + $airborne],
        ['vamsys' => $airborne, 'vatsim' => ['sample' => ['landing_at' => $landing]]],
        ['vamsys' => $airborne, 'sayintentions' => ['sample' => ['landing_at' => $landing]]],
    ] as $flight) {
        expect($service->reply('EXVOPS', Hoppie::VATSIM, 'EDDM', new Flight($flight), $landing) === null,
            'NEXT stays silent after observed touchdown, even before Pegasus updates its phase.');
    }
    expect(array_column($http->calls, 'service') === ['Hoppie poll', 'Hoppie ping'],
        'NEXT after touchdown sends no reply and makes no vAMSYS request.');
    $settings->setTelexEnabled('NEXT', false);
}

function exerciseNextLegOutcomes(Config $config, Settings $settings, Cache $cache, NextLegStore $store, int $now): void
{
    $settings->setTelexEnabled('NEXT', true);
    $settings->setDepartureInfo(false);
    $routes = [['id' => 210, 'departure_time' => '00:40:00']];
    $aircraft = ['id' => 456, 'airline_id' => 10, 'fleet_id' => 24, 'registration' => 'D-AEXV'];
    $created = ['id' => 225, 'callsign' => 'EXV0022', 'pilot_id' => 123, 'airline_id' => 10,
        'route_id' => 210, 'aircraft_id' => 456, 'departure_time' => '2026-04-05T00:43:00+00:00', 'network' => 'IVAO'];
    $cases = [
        ['Direct booking on IVAO', $routes, ['data' => $created], null, 'NEXT EXV0022 TO EDDM.', true],
        ['Missing company route', [], null, null, 'NO COMPANY ROUTE AVAIL.', false],
        ['Provider unavailable', new ApiFailure('Routes unavailable', 503), null, null, 'PLS BOOK MANUALLY.', false],
        ['Booking refused', $routes, new ApiFailure('Booking refused', 422, providerCode: 'unread_notams'),
            null, 'PLS BOOK MANUALLY.', true],
        ['Duplicate booking', $routes, new ApiFailure('Booking refused', 422, providerCode: 'duplicate_booking'),
            null, 'PLS CHECK VAMSYS.', true],
        ['Consent withdrawn', $routes, null, new ApiFailure('Consent withdrawn', 400, providerCode: 'invalid_grant'),
            'PLS VERIFY IDENTITY AT', false],
    ];
    foreach ($cases as $index => [$label, $routeData, $bookingResponse, $refreshResponse, $message, $expectPost]) {
        $bookingId = (string) (220 + $index);
        $connection = $store->connect('123', '10', [
            'token' => 'active-pilot-token', 'refresh_token' => 'refresh-fixture',
            'token_expires' => $now + ($refreshResponse === null ? 3600 : -1),
        ], $now);
        $http = new FakeHttp([
            'vAMSYS OAuth' => [['access_token' => 'ops-token', 'expires_in' => 86400]],
            'vAMSYS NEXT source booking' => [['data' => ['id' => $bookingId, 'pilot_id' => 123, 'airline_id' => 10,
                'aircraft_id' => 456, 'fleet_id' => 24]]],
            'vAMSYS NEXT aircraft' => [['data' => $aircraft]],
            'vAMSYS timetable airports' => [['data' => [['id' => 14, 'icao' => 'EDDH']]], ['data' => [['id' => 15, 'icao' => 'EDDM']]]],
            'vAMSYS NEXT routes' => [$routeData instanceof ApiFailure ? $routeData : ['data' => $routeData]],
            'vAMSYS NEXT booking' => [$bookingResponse],
            'vAMSYS Pilot OAuth' => [$refreshResponse],
            'vAMSYS NEXT OFP' => [new ApiFailure('Missing OFP', 404)],
        ]);
        $health = new CronHealth($http, new WorkerState($config->databaseDirectory()));
        $operations = new Vamsys($health, $cache, '1', 'fixture-secret', 'ops:read');
        $service = new NextLeg($config, $health, $operations, $settings, $health->report(...));
        $flight = new Flight(['vamsys' => [
            'session' => $bookingId, 'airborne' => true, 'phase' => 'Cruise', 'cruise_count' => 3,
            'network' => 'IVAO', 'arrival' => 'EDDH', 'registration' => 'D-AEXV', 'eldt_at' => $now + 10 * 60, 'taxi_in' => 8,
        ]]);
        expect($service->reply('EXVOPS', Hoppie::VATSIM, 'EDDM', $flight, $now) === null && $http->calls === [],
            "{$label}: never book an IVAO flight from the VATSIM Hoppie route.");
        $reply = $service->reply('EXVOPS', Hoppie::IVAO, 'EDDM', $flight, $now);
        $posts = array_filter($http->calls, static fn (array $call): bool => $call['service'] === 'vAMSYS NEXT booking');
        expect(is_string($reply) && str_contains($reply, $message) && count($posts) === (int) $expectPost,
            "{$label}: return the expected TELEX and only submit when appropriate.");
        if ($expectPost) {
            expect(reset($posts)['json']['network'] === 'ivao', "{$label}: use the incoming Hoppie network.");
        }
        if ($index === 0) {
            expect($store->attempt($bookingId, $now)['booked_callsign'] === 'EXV0022'
                && !str_contains($reply, 'EXPECT DEPINFO'), 'Persist an immediate success and respect disabled automatic DEPINFO.');
        } elseif ($label === 'Duplicate booking') {
            expect($store->attempt($bookingId, $now) !== null, 'Keep a duplicate booking claim for reconciliation through the worker.');
        } else {
            expect($store->attempt($bookingId, $now) === null, "{$label}: leave no pending attempt after a definitive result.");
        }
        if ($refreshResponse !== null) {
            expect(!$store->connected($connection, $now), 'Remove revoked consent and ask the pilot to reconnect.');
        }
        if ($label === 'Booking refused') {
            $diagnostics = [];
            $health->notify(static function (string $message) use (&$diagnostics): void {
                $diagnostics[] = $message;
            }, $now);
            expect(str_contains(implode("\n", $diagnostics), 'Provider code: unread_notams.'),
                'Include the vAMSYS rejection code in the cron diagnostics.');
        }
    }
    $settings->setDepartureInfo(true);
    $settings->setTelexEnabled('NEXT', false);
}

function exerciseNextLegPreview(Config $config, Settings $settings, Cache $cache, NextLegStore $store, int $now): void
{
    $id = $store->connect('123', '10', [
        'token' => 'preview-token', 'refresh_token' => 'preview-refresh', 'token_expires' => $now + 3600,
    ], $now);
    $identity = $store->browserConnection($id, $now);
    expect(is_array($identity) && $identity['pilot'] === '123' && $identity['airline'] === '10',
        'Resolve the preview account from the verified connection ID.');
    $booking = ['id' => 101, 'pilot_id' => 123, 'airline_id' => 10, 'callsign' => 'EXV1234',
        'departure_id' => 14, 'arrival_id' => 15, 'aircraft_id' => 456, 'fleet_id' => 24, 'network' => 'VATSIM',
        'departure_time' => gmdate(DATE_ATOM, $now + 1800)];
    $bookings = ['data' => [
        ['id' => 225, 'pilot_id' => 555, 'departure_time' => gmdate(DATE_ATOM, $now + 300)] + $booking,
        ['id' => 911, 'departure_time' => gmdate(DATE_ATOM, $now + 600)] + $booking,
        $booking,
    ]];
    $http = new FakeHttp([
        'vAMSYS NEXT pilot bookings' => [$bookings, [
            'data' => [['deleted_at' => gmdate(DATE_ATOM, $now)] + $booking],
        ]],
        'vAMSYS booking references' => [
            ['data' => ['icao' => 'EDDH']], ['data' => ['icao' => 'EDDM']], ['data' => ['code' => 'A320']],
        ],
        'vAMSYS NEXT aircraft' => [['data' => ['registration' => 'D-AEXV', 'fleet_id' => 24]]],
    ]);
    $operations = new Vamsys($http, $cache, '1', 'fixture-secret', 'ops:read');
    $next = new NextLeg($config, $http, $operations, $settings, static function (): void {});
    $preview = new NextLegPreview($http, $cache, $operations, $store, $next);
    assert($identity !== null);
    $flight = $preview->flight($identity, $now);
    expect(is_array($flight) && $flight['callsign'] === 'EXV1234' && $flight['origin'] === 'EDDH'
        && $flight['destination'] === 'EDDM' && $flight['registration'] === 'D-AEXV' && $flight['type'] === 'A320',
        'Preview only the pilot’s confirmed NEXT flight with its booking details.');
    $aircraftCall = array_values(array_filter($http->calls, static fn (array $call): bool => $call['service'] === 'vAMSYS NEXT aircraft'));
    expect(count($aircraftCall) === 1 && $aircraftCall[0]['url'] === 'https://vamsys.io/api/v3/operations/fleet/24/aircraft/456',
        'Use the same aircraft endpoint for the upcoming booking preview.');
    $bookingUrl = 'https://vamsys.io/phoenix/flight-center/booking/101';
    expect(is_array($flight) && $flight['booking_url'] === $bookingUrl, 'Open the displayed pilot booking in Phoenix.');
    expect($preview->flight($identity, $now) === null, 'Remove the flight card once Phoenix reports cancellation.');
    $store->disconnect($id);
}

function exerciseNextLegRetention(Config $config, NextLegStore $store, int $now): void
{
    $directory = $config->databaseDirectory();
    $worker = new WorkerState($directory);
    $log = new OpsLog($directory);
    $consent = $store->connect('42', '21', [
        'token' => 'access-fixture', 'refresh_token' => 'refresh-fixture', 'token_expires' => $now + 3600,
    ], $now);
    $expiredConsent = $store->connect('44', '21', [
        'token' => 'old-access', 'refresh_token' => 'old-refresh', 'token_expires' => $now - 3600,
    ], $now - NextLegStore::REFRESH_TTL + NextLegStore::BOOKING_TTL);
    expect($store->claim('301', 'EDDM', ['route_id' => 210], $now, $consent), 'Keep a fresh NEXT attempt.');
    $store->booked('301', 'EXV301', '302');
    $expires = $now + NextLegStore::BOOKING_TTL;
    $log->record('EXVOPS', 'EXV301', 'automatic_reply_out', 'NEXT EXV302 TO EDDM.', 'sent',
        stamp: $now, expiresAt: $expires);
    $log->record('EXVOPS', 'EXV301', 'manual_in', 'ORDINARY TELEX', 'received', stamp: $now);

    $worker->pruneNextLeg($expires - 1);
    $log->pruneExpiredMessages($expires - 1);
    expect($store->attempt('301', $expires - 1) !== null && $store->connected($expiredConsent, $expires - 1)
        && count($log->latest(['callsign' => 'EXV301'])) === 2,
        'Preserve NEXT records and consent until their respective expiry.');
    expect($store->attempt('301', $expires) === null && $store->confirmedBookings(['302'], $expires) === []
        && !$store->connected($expiredConsent, $expires), 'Read paths reject expired bookings and consent at the cutoff.');
    $worker->pruneNextLeg($expires);
    $log->pruneExpiredMessages($expires);
    $state = openDatabase($directory, 'worker.sqlite3');
    expect($state->querySingle("SELECT count(*) FROM next_leg_bookings WHERE source_booking = '301'") === 0
        && $state->querySingle("SELECT count(*) FROM next_leg_connections WHERE pilot = '44'") === 0
        && $store->connected($consent, $expires)
        && array_column($log->latest(['callsign' => 'EXV301']), 'body') === ['ORDINARY TELEX'],
        'Physically delete expired NEXT state and TELEX while preserving valid consent and other messages.');
    $state->close();
}

function exerciseSharedPilotConsent(Config $config, Settings $settings, Cache $cache, NextLegStore $store): void
{
    $settings->setTelexEnabled('NEXT', true);
    $now = time();
    $http = new FakeHttp([
        'vAMSYS Pilot OAuth' => [['access_token' => 'renewed-access', 'refresh_token' => 'renewed-refresh', 'expires_in' => 3600]],
    ]);
    $operations = new Vamsys($http, $cache, '1', 'fixture-secret', 'ops:read');
    $access = new OpsAccess($http, $config, static fn (): Vamsys => $operations);
    $next = new NextLeg($config, $http, $operations, $settings, static function (): void {});
    $tokens = ['token' => 'old-access', 'refresh_token' => 'old-refresh', 'token_expires' => $now - 1,
        'scope' => Config::nextPilotScope()];
    $profile = ['pilot_id' => 321, 'airline_id' => 22];
    expect($access->rememberNextConsent(['scope' => 'identity:basic pilot:read flights:read'] + $tokens, $profile) === null,
        'A grant that omits booking scopes cannot create a durable NEXT connection.');
    $id = $access->rememberNextConsent($tokens, $profile);
    expect(is_string($id), 'Persist the verified dispatcher’s booking grant.');
    $session = ['pilot_connection' => $id, 'expires' => $now + 1800, 'absolute_expiry' => $now + 3600];
    $renewed = $access->maintainSession($session, $now);
    $connection = $store->connection('321', '22', $now);
    expect(is_array($renewed) && $renewed['token'] === 'renewed-access' && is_array($connection)
        && $connection['refresh_token'] === 'renewed-refresh' && $next->pilotToken($connection, $now) === 'renewed-access'
        && count($http->calls) === 1,
        'OPS and the worker share the rotated token without making a second refresh request.');
    assert(is_string($id));
    $store->stopBookings('321', '22');
    expect($access->maintainSession($session, $now) === null, 'A disconnected shared grant cannot continue the dispatcher session.');
    expect($store->connection('321', '22', $now) === null && $access->rememberNextConsent($tokens, $profile) === null,
        'Personal opt-out deletes the grant and survives a new OPS sign-in.');
    $store->connect('321', '22', $tokens);
    expect($access->rememberNextConsent($tokens, $profile) !== null, 'A new explicit grant clears the opt-out.');
    $settings->setTelexEnabled('NEXT', false);
    expect(!NextLeg::enabled($config, $settings) && $store->connection('321', '22', $now) !== null,
        'The Admin switch pauses bookings without deleting an existing pilot grant.');
}

function exercisePilotKey(string $root, Config $config, NextLegStore $store): void
{
    $file = $config->databaseDirectory() . '/vamsys.key';
    $mode = fileperms($file);
    $stamp = hash_file('sha256', $file);
    expect($mode !== false && ($mode & 0777) === 0600 && filesize($file) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
        'Create a private installation key automatically.');
    $now = time();
    $tokens = ['token' => 'offline-client-access', 'refresh_token' => 'offline-client-refresh', 'token_expires' => $now + 3600];
    $id = $store->connect('78', '9', $tokens, $now);
    expect((new NextLegStore($config))->connected($id, $now), 'Use the same key across requests and the worker.');

    $env = $root . '/.env';
    $original = (string) file_get_contents($env);
    try {
        file_put_contents($env, str_replace('VAMSYS_PILOT_CLIENT_ID="2"', 'VAMSYS_PILOT_CLIENT_ID="3"', $original));
        $other = new NextLegStore(Config::load($root, useEnvironment: false));
        expect(!$other->connected($id, $now) && !$store->connected($id, $now)
            && hash_file('sha256', $file) === $stamp, 'Changing the OAuth client invalidates old consent without replacing the private key.');
        $new = $other->connect('78', '9', $tokens, $now);
        expect($other->connected($new, $now), 'The new client can establish fresh consent.');
        $other->disconnect($new);
    } finally {
        file_put_contents($env, $original);
    }
}

function exerciseAdminSettingRequirements(string $root, Config $config): void
{
    $ready = dispatchSettingBlockers($config);
    expect(array_intersect_key($ready, array_fill_keys(['NEXT', 'METAR', 'STANDINFO', 'viff'], true)) === []
        && isset($ready['IVAO']), 'Keep configured features available, including vIFF without an API key.');

    $env = $root . '/.env';
    $original = (string) file_get_contents($env);
    try {
        file_put_contents($env, $original . "\nVAMSYS_PILOT_SCOPE=\"identity:basic pilot:read\"\n");
        $basePilotScope = Config::load($root, useEnvironment: false);
        expect($basePilotScope->opsReady() && $basePilotScope->nextLegReady()
            && str_contains(dispatchSettingBlockers($basePilotScope)['NEXT'] ?? '', 'VAMSYS_PILOT_SCOPE'),
            'Allow OPS sign-in with base scopes and block new NEXT bookings without both booking scopes.');
        file_put_contents($env, $original . "\n" . 'VAMSYS_PILOT_SCOPE="identity:basic identity:networks"' . "\n");
        $noPilotProfile = Config::load($root, useEnvironment: false);
        expect(!$noPilotProfile->opsReady() && str_contains($noPilotProfile->nextLegCommandBlocker() ?? '', 'pilot:read'),
            'Require pilot:read for dispatcher identification and NEXT regardless of other identity scopes.');
        file_put_contents($env, $original . "\n" . 'VAMSYS_SCOPE="ops:flights:write"' . "\n");
        $writeOnlyOps = Config::load($root, useEnvironment: false);
        $reasons = dispatchSettingBlockers($writeOnlyOps);
        expect(!$writeOnlyOps->opsReady() && configuredVamsys($writeOnlyOps, new FakeHttp([]), new Cache($writeOnlyOps->databaseDirectory())) === null
            && str_contains($reasons['NEXT'] ?? '', 'ops:read') && isset($reasons['CONX'], $reasons['fleet_filter']),
            'A write-only operations scope cannot enable read-dependent controls.');
        file_put_contents($env, $original . "\nVATSIM_ENABLED=0\nIVAO_ENABLED=1\n");
        $reasons = dispatchSettingBlockers(Config::load($root, useEnvironment: false));
        expect(str_contains($reasons['NEXT'] ?? '', 'HOPPIE_LOGON_IVAO') && isset($reasons['STANDINFO'], $reasons['viff'])
            && !isset($reasons['IVAO']) && !isset($reasons['METAR']),
            'NEXT needs a matching live feed and Hoppie route while general replies can use either route.');
        file_put_contents($env, $original . "\n" . 'HOPPIE_LOGON_VATSIM=""' . "\n");
        $reasons = dispatchSettingBlockers(Config::load($root, useEnvironment: false));
        expect(isset($reasons['automatic_acars'], $reasons['METAR'], $reasons['NEXT']),
            'Disable TELEX controls when no Hoppie route is configured.');
    } finally {
        file_put_contents($env, $original);
    }
}
