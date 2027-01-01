<?php

declare(strict_types=1);

namespace VaAcars;

function exerciseNextLeg(string $directory): void
{
    $root = $directory . '/next-leg';
    mkdir($root . '/data', 0700, true);
    file_put_contents($root . '/.env', exampleEnv() . "\n" . <<<'ENV'
OPS_ENABLED=1
OPS_REDIRECT_URI="https://next.ops.example.com/"
OPS_ADMINS="123"
CALLSIGN_PREFIXES="EXV,EXV1"
CALLSIGN_STATION_ROUTES="EXV1=EXVNEW"
HOPPIE_LOGON_VATSIM="fixture-next"
VAMSYS_CLIENT_ID="1"
VAMSYS_CLIENT_SECRET="fixture-secret"
VAMSYS_SCOPE="ops:read"
VAMSYS_PILOT_CLIENT_ID="2"
VAMSYS_PILOT_SCOPE="identity:basic pilot:read flights:read flights:write identity:networks"
ENV
    );
    $config = Config::load($root, useEnvironment: false);
    (new MigrationRunner($config->dataDirectory()))->migrate();
    $settings = new Settings($config->dataDirectory());
    $cache = new Cache($config->dataDirectory());
    $store = new NextLegStore($config);
    $connections = new VamsysPilotConnections($config);
    expect(!is_file($config->dataDirectory() . '/vamsys.key'), 'An unused vAMSYS connection store does not create a key.');
    $now = strtotime('2026-04-04T23:40:00Z');
    expect(NextLeg::enabled($config, $settings), 'A fully configured NEXT command is enabled by default.');
    exerciseAdminSettingRequirements($root, $config);
    $settings->setTelexEnabled('NEXT', true);
    $match = ['confirmed' => true, 'ready' => true, 'session' => 'vatsim-fixture', 'pilot_id' => '1234567'];
    $flight = new Flight(['vatsim' => ['session' => $match['session']], 'vamsys' => [
        'session' => '100', 'airborne' => true, 'phase' => 'Cruise', 'cruise_count' => 3, 'network' => 'VATSIM', 'arrival' => 'EDDH',
        'registration' => 'D-AEXV', 'eldt_at' => $now + 10 * 60, 'taxi_in' => 8,
    ]]);
    $booking = ['id' => 100, 'pilot_id' => 123, 'airline_id' => 10, 'aircraft_id' => 456, 'fleet_id' => 24];
    $request = ['route_id' => 200, 'aircraft_id' => 456, 'departure_time' => '2026-04-05T00:43:00+00:00', 'network' => 'vatsim'];
    $created = ['id' => 101, 'callsign' => 'EXV1234', 'pilot_id' => 123, 'airline_id' => 10] + $request;
    $route = ['id' => 200, 'departure_time' => '00:40:00', 'hidden' => false];
    $http = new FakeHttp([
        'vAMSYS OAuth' => [['access_token' => 'ops-token', 'expires_in' => 86400]],
        'vAMSYS NEXT source booking' => array_fill(0, 6, ['data' => $booking]),
        'vAMSYS Pilot OAuth' => [['access_token' => 'new-pilot-token', 'refresh_token' => 'rotated', 'expires_in' => 3600]],
        'vAMSYS Pilot user' => array_fill(0, 2, ['data' => ['pilot' => ['id' => 123, 'airline_id' => 10], 'networks' => ['vatsim_id' => 1234567]]]),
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
    $log = new OpsLog($config->dataDirectory());
    $requests = new Requests($hoppie, new Vatsim($http, $cache), ['EXV'], static function (): void {}, $settings, $cache,
        $log, nextLeg: $reply);
    $first = $requests->receive('EXVOPS');
    expect($first[0]['command'] === 'NEXT' && $first[0]['airport'] === 'EDDM', 'Normalize the NEXT destination before cooldown.');
    $requests->respond(['EXVOPS' => $first]);
    expect(array_column($http->calls, 'service') === ['Hoppie poll'],
        'NEXT without a confirmed match stays silent and makes no vAMSYS request.');
    expect($requests->receive('EXVOPS') === [], 'Suppress immediate duplicate NEXT requests.');

    $row = $flight->row;
    $requests->respond(['EXVOPS' => $first], [
        'flights' => ['EXV707' => $row],
        'sources' => ['vamsys' => true, 'vatsim' => true],
    ], ['100' => $match]);
    $notice = end($http->calls)['form']['packet'] ?? null;
    expect($notice === "COMPANY MSG FROM EXVOPS\n\nPLS VERIFY IDENTITY AT\nnext.ops.example.com"
        . "\n\nAFT VERIFY PLS RESEND\n*NEXT EDDM*\n\nEND",
        'Use the shorter OPS home address without /vamsys and show the exact command to resend.');
    $messages = $log->latest(['callsign' => 'EXV707']);
    expect(count($messages) === 2 && $messages[0]['expires_at'] > $messages[0]['stamp']
        && $messages[1]['expires_at'] === $messages[1]['stamp'] + NextLegStore::BOOKING_TTL,
        'Keep both the incoming NEXT request and its reply in the expiring TELEX history.');
    $connection = $connections->connect('123', '10', [
        'token' => 'old-pilot-token', 'refresh_token' => 'original', 'token_expires' => $now - 1,
    ], $now);
    expect($connections->connected($connection, $now) && !$connections->connected(str_repeat('0', 48), $now), 'Only the current connection can disconnect.');
    $taxi = ['vamsys' => ['airborne' => false, 'phase' => 'Taxiing to runway'] + $flight->booking] + $row;
    $reply->verifyLiveContacts(Hoppie::VATSIM, ['EXV707' => $taxi], ['100' => $match], ['EXV707' => 'online'], $now);
    $reply->verifyLiveContacts(Hoppie::VATSIM, ['EXV707' => $row], ['100' => $match], ['EXV707' => 'online'], $now + 60);
    $held = new Flight(['vamsys' => ['hoppie_continuing' => true, 'hoppie_hold' => $match['session']] + $flight->booking]);
    $heldMatch = ['ready' => false, 'hoppie_continuing' => true] + $match;
    $pending = $reply->reply('EXVOPS', Hoppie::VATSIM, 'EDDM', $held, $now, $heldMatch);
    expect(is_string($pending) && str_contains($pending, 'PLS CHECK VAMSYS.'), 'Treat a timeout as an uncertain booking.');
    $confirmed = $reply->reply('EXVOPS', Hoppie::VATSIM, 'EDDM', $held, $now + 120, $heldMatch);
    expect(is_string($confirmed) && str_contains($confirmed, "NEXT EXV1234 TO EDDM.\nCREATE OFP IN VAMSYS.\n"
        . "ATCFP NEEDS SUBMISSION.\nEXPECT DEPINFO AFT\n*LOGON* TO EXVNEW"), 'Confirm the recovered booking, OFP and ATCFP requirements, and the next callsign’s configured ground station.');
    $withOfp = $reply->reply('EXVOPS', Hoppie::VATSIM, 'EDDM', $flight, $now + 240, $match);
    expect(is_string($withOfp) && !str_contains($withOfp, 'CREATE OFP') && str_contains($withOfp, 'ATCFP NEEDS SUBMISSION.'),
        'Omit OFP creation when a plan is attached and retain the ATCFP reminder.');
    $calls = array_values(array_filter($http->calls, static fn (array $call): bool => $call['service'] === 'vAMSYS NEXT booking'));
    expect(count($calls) === 1 && $calls[0]['json'] === $request
        && in_array('Authorization: Bearer new-pilot-token', $calls[0]['headers'], true),
        'Refresh consent and submit only the requested fields, with the ETD across UTC midnight.');
    expect(count(array_filter($http->calls, static fn (array $call): bool => $call['service'] === 'vAMSYS Pilot user')) === 1,
        'Cross-check the VATSIM CID while online, then accept the first NEXT after logoff and reuse the result for this leg.');
    $aircraftCalls = array_values(array_filter($http->calls, static fn (array $call): bool => $call['service'] === 'vAMSYS NEXT aircraft'));
    expect(count($aircraftCalls) === 1 && $aircraftCalls[0]['url'] === 'https://vamsys.io/api/v3/operations/fleet/24/aircraft/456',
        'Read the booked aircraft through its fleet, using the documented Operations API GET endpoint.');
    $rotated = $connections->connection('123', '10', $now);
    expect(is_array($rotated) && $rotated['refresh_token'] === 'rotated'
        && $rotated['refresh_expires_at'] === $now + VamsysPilotConnections::REFRESH_TTL,
        'Store the rotated refresh token with its new expiry.');
    $nextRun = new NextLeg($config, $http, $ops, $settings, static function (): void {});
    expect($connections->connect('123', '10', ['token' => 'reauthorized', 'refresh_token' => 'reauthorized-refresh',
        'token_expires' => $now + 3600], $now) === $connection
        && str_contains($nextRun->reply('EXVOPS', Hoppie::VATSIM, 'EDDM', $held, $now + 300, $heldMatch) ?? '', 'LOG ON TO VATSIM'),
        'A new authorization keeps browser access but cannot reuse a previous network identity check.');
    $connections->disconnect($connection);
    expect($connections->connection('123', '10', $now) === null && $store->attempt('100', $now)['booked_callsign'] === 'EXV1234',
        'Disconnect removes consent without forgetting the prior booking.');
    $settings->setTelexEnabled('NEXT', false);
    expect($reply->reply('EXVOPS', Hoppie::VATSIM, 'EDDM', $flight, $now + 360, $match) === null,
        'The booking service honors a disabled admin setting.');
    expect(NextLeg::selectRoute([$route, ['id' => 202] + $route], strtotime($request['departure_time'])) === false,
        'A tie between different company routes requires manual booking.');
    exerciseNextLegOutcomes($config, $settings, $cache, $store, $connections, $now);
    exerciseNextLegAfterLanding($config, $settings, $cache, $log);
    exercisePilotCommandFormats($config, $settings, $cache, $log);
    exerciseNextLegPreview($config, $settings, $cache, $connections, $now);
    exerciseNextLegRetention($config, $store, $connections, $now);
    exerciseSharedPilotConsent($config, $settings, $cache, $connections);
    exercisePilotKey($root, $config, $connections);
    $full = 'EXPECT DEPINFO AFT LOGON';
    expect(telexSentence($full) === $full && telexSentence($full . '.') === $full
        && wrapTelexText(str_repeat('A', 24) . ".\nNEXT LINE.", 24) === str_repeat('A', 24) . "\nNEXT LINE.",
        'Never put a terminal period on a separate line.');
    $formatted = "FLT   EXV1234\n\nA LONGER MESSAGE MUST BE WRAPPED.";
    expect(frameTelex('EXVOPS', $formatted) === "COMPANY MSG FROM EXVOPS\n\nFLT   EXV1234\n\nA LONGER MESSAGE MUST BE\nWRAPPED.\n\nEND"
        && frameTelex('EXVOPS', 'WX ' . str_repeat('A', 25), singleLine: true)
            === 'COMPANY MSG FROM EXVOPS / WX ' . str_repeat('A', 25) . ' / END'
        && wrapTelexText("FLT   EXV1234\n\n.\nEND") === "FLT   EXV1234\n\n.\nEND",
        'Automatically wrap only long lines, retaining intentional column spacing, blank lines and single-line packets.');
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
    $placeholder = " ICAO*\nPLS REPLACE ICAO WITH\nYOUR DESIRED ICAO CODE\nAND RESEND.\n\nEND";
    $invalid = "SYSINFO FROM EXVOPS\n\nYOUR LAST MESSAGE COULD\nNOT BE AUTO-PROCESSED.\nPLS RESEND OR WAIT FOR\nMANUAL RPLY BY DISPATCH.\n\nEND";
    expect($packets[0] === "SYSINFO FROM EXVOPS\n\nTO USE *NEXT" . $placeholder
        && $packets[1] === "SYSINFO FROM EXVOPS\n\nTO USE *METAR" . $placeholder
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
    $match = ['confirmed' => true, 'ready' => true, 'session' => 'taxi-in-session', 'pilot_id' => '1234567'];
    $requests->respond($batches, $board, ['240' => $match]);
    $messages = $log->latest(['callsign' => 'EXV240']);
    expect(!$hoppie->awaitingContact('EXV240') && array_column($messages, 'status') === ['received'],
        'Log NEXT after touchdown even when the message resumes Hoppie contact and the match remains confirmed.');

    foreach ([
        ['vamsys' => ['phase' => 'On blocks', 'landed' => true] + $airborne],
        ['vamsys' => ['phase' => 'Completed', 'landed' => true] + $airborne],
        ['vamsys' => $airborne, 'vatsim' => ['sample' => ['landing_at' => $landing]]],
        ['vamsys' => $airborne, 'sayintentions' => ['sample' => ['landing_at' => $landing]]],
    ] as $flight) {
        $flight['vatsim']['session'] = $match['session'];
        expect($service->reply('EXVOPS', Hoppie::VATSIM, 'EDDM', new Flight($flight), $landing, $match) === null,
            'NEXT stays silent after observed touchdown, even before Pegasus updates its phase.');
    }
    expect(array_column($http->calls, 'service') === ['Hoppie poll', 'Hoppie ping'],
        'NEXT after touchdown sends no reply and makes no vAMSYS request.');
    $settings->setTelexEnabled('NEXT', false);
}

function exerciseNextLegOutcomes(Config $config, Settings $settings, Cache $cache, NextLegStore $store, VamsysPilotConnections $connections, int $now): void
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
        ['Missing IVAO ID', $routes, null, null, 'UNABLE TO VERIFY YOUR', false],
        ['Different IVAO ID', $routes, null, null, "CHECK ID AND RESEND\n*NEXT EDDM*.", false],
        ['Unverified after ATC logoff', $routes, null, null, "LOG ON TO IVAO\nAND RESEND *NEXT EDDM*.", false],
        ['Missing feed ID', $routes, null, null, 'NETWORK ID UNAVAILABLE.', false],
        ['Different vAMSYS pilot', $routes, null, null, 'PLS BOOK MANUALLY.', false],
    ];
    foreach ($cases as $index => [$label, $routeData, $bookingResponse, $refreshResponse, $message, $expectPost]) {
        $bookingId = (string) (220 + $index);
        $connection = $connections->connect('123', '10', [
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
            'vAMSYS Pilot user' => [['data' => ['pilot' => ['id' => $label === 'Different vAMSYS pilot' ? 234 : 123, 'airline_id' => 10],
                'networks' => ['vatsim_id' => 1234567, 'ivao_id' => match ($label) {
                    'Missing IVAO ID' => null, 'Different IVAO ID' => 555222, default => 340001,
                }]]]],
            'vAMSYS NEXT OFP' => [new ApiFailure('Missing OFP', 404)],
        ]);
        $health = new CronHealth($http, new WorkerState($config->dataDirectory()));
        $operations = new Vamsys($health, $cache, '1', 'fixture-secret', 'ops:read');
        $service = new NextLeg($config, $health, $operations, $settings, $health->report(...));
        $match = ['confirmed' => true, 'ready' => true, 'session' => 'ivao-fixture', 'pilot_id' => '340001'];
        $flight = new Flight(['ivao' => ['session' => $match['session']], 'vamsys' => [
            'session' => $bookingId, 'airborne' => true, 'phase' => 'Cruise', 'cruise_count' => 3,
            'network' => 'IVAO', 'arrival' => 'EDDH', 'registration' => 'D-AEXV', 'eldt_at' => $now + 10 * 60, 'taxi_in' => 8,
        ]]);
        expect($service->reply('EXVOPS', Hoppie::VATSIM, 'EDDM', $flight, $now, $match) === null && $http->calls === [],
            "{$label}: never book an IVAO flight from the VATSIM Hoppie route.");
        if ($label === 'Unverified after ATC logoff') {
            $flight = new Flight(['vamsys' => ['hoppie_continuing' => true, 'hoppie_hold' => $match['session']] + $flight->booking]);
            $match = ['ready' => false, 'hoppie_continuing' => true] + $match;
        }
        if ($label === 'Missing feed ID') {
            unset($match['pilot_id']);
        }
        $reply = $service->reply('EXVOPS', Hoppie::IVAO, 'EDDM', $flight, $now, $match);
        $posts = array_filter($http->calls, static fn (array $call): bool => $call['service'] === 'vAMSYS NEXT booking');
        expect(is_string($reply) && str_contains($reply, $message) && count($posts) === (int) $expectPost,
            "{$label}: return the expected TELEX and only submit when appropriate.");
        if ($expectPost) {
            expect(reset($posts)['json']['network'] === 'ivao', "{$label}: use the incoming Hoppie network.");
        }
        if ($label === 'Missing IVAO ID') {
            expect($reply === "SYSINFO FROM EXVOPS\n\nUNABLE TO VERIFY YOUR\nVATSIM/IVAO ID IN VAMSYS\nFOR NEXT BOOKING. PLEASE\nSET IN VAMSYS AND RETRY.\n\nEND",
                'Send the requested SYSINFO exactly when the selected network ID is missing, even if the other ID is set.');
        }
        if ($label === 'Missing feed ID') {
            expect($http->calls === [], 'Keep NEXT read-only when the resolved ATC contact has no network ID.');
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
            expect(!$connections->connected($connection, $now), 'Remove revoked consent and ask the pilot to reconnect.');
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

function exerciseNextLegPreview(Config $config, Settings $settings, Cache $cache, VamsysPilotConnections $connections, int $now): void
{
    $id = $connections->connect('123', '10', [
        'token' => 'preview-token', 'refresh_token' => 'preview-refresh', 'token_expires' => $now + 86400,
    ], $now);
    $identity = $connections->connectionById($id, $now);
    expect(is_array($identity) && $identity['pilot'] === '123' && $identity['airline'] === '10',
        'Resolve the preview account from the verified connection ID.');
    $booking = ['id' => 101, 'pilot_id' => 123, 'airline_id' => 10, 'callsign' => 'EXV1234',
        'departure_id' => 14, 'arrival_id' => 15, 'aircraft_id' => 456, 'fleet_id' => 24, 'network' => 'VATSIM',
        'departure_time' => gmdate(DATE_ATOM, $now + 1800), 'arrival_time' => gmdate(DATE_ATOM, $now + 5400)];
    $manual = ['id' => 911, 'callsign' => 'EXV911', 'departure_time' => gmdate(DATE_ATOM, $now + 3600), 'arrival_time' => null] + $booking;
    $bookings = ['data' => [
        ['id' => 225, 'pilot_id' => 555, 'departure_time' => gmdate(DATE_ATOM, $now + 300)] + $booking,
        ['id' => 226, 'airline_id' => 99, 'departure_time' => gmdate(DATE_ATOM, $now + 600)] + $booking,
        ['id' => 227, 'departure_time' => gmdate(DATE_ATOM, $now + 900), 'pirep_id' => 44] + $booking,
        $manual,
        $booking,
    ]];
    $http = new FakeHttp([
        'vAMSYS NEXT pilot bookings' => [$bookings, ['data' => [$manual]], ['data' => [$booking]], ['data' => [$booking]], [
            'data' => [['deleted_at' => gmdate(DATE_ATOM, $now)] + $booking],
        ]],
        'vAMSYS booking references' => [
            ['data' => ['icao' => 'EDDH']], ['data' => ['icao' => 'EDDM']], ['data' => ['code' => 'A320']],
        ],
        'vAMSYS NEXT aircraft' => [['data' => ['registration' => 'D-AEXV', 'fleet_id' => 24]]],
        'vAMSYS NEXT OFP' => [['data' => ['ofp_data' => ['fetch' => ['status' => 'Success']], 'pdf_url' => 'https://cdn.example.com/ofp.pdf']],
            new ApiFailure('Missing OFP', 404), ['data' => ['ofp_data' => [], 'pdf_url' => null]]],
    ]);
    $operations = new Vamsys($http, $cache, '1', 'fixture-secret', 'ops:read');
    $next = new NextLeg($config, $http, $operations, $settings, static function (): void {});
    $preview = new NextLegPreview($http, $cache, $operations, $next, $config);
    $cache->store('wx:metar:EDDH', ['text' => 'EDDH 042320Z 25008KT 9999 BKN025 10/09 Q1013', 'received' => time()], 1800);
    $cache->store('vatsim', ['received_at' => $now, 'atis' => [
        ['callsign' => 'EDDH_D_ATIS', 'text_atis' => ['INFORMATION BRAVO', 'DEPARTURES RWY 23', 'QNH 1012']],
    ]], 300);
    $cache->store('ops-active-flights', ['updated' => $now, 'sources' => ['vamsys' => true, 'vatsim' => true],
        'flights' => ['EXV1234' => ['vamsys' => ['session' => '101'], 'vatsim' => ['viff_session' => 'preview-fixture',
            'observed_at' => $now, 'departure' => 'EDDH', 'arrival' => 'EDDM']]]], 300);
    (new DeliveryState($config->dataDirectory()))->saveViffTimings('preview-fixture', [
        'tobt' => '0010', 'tsat' => '0015', 'ctot' => '0030', 'runway' => '33', 'sid' => 'LBE2C', 'airborne' => 0,
    ], $now);
    assert($identity !== null);
    $flight = $preview->flight($identity, $now);
    expect(is_array($flight) && $flight['callsign'] === 'EXV1234' && $flight['origin'] === 'EDDH'
        && $flight['destination'] === 'EDDM' && $flight['registration'] === 'D-AEXV' && $flight['type'] === 'A320',
        'Preview the next booking belonging to the authenticated pilot and airline.');
    $aircraftCall = array_values(array_filter($http->calls, static fn (array $call): bool => $call['service'] === 'vAMSYS NEXT aircraft'));
    expect(count($aircraftCall) === 1 && $aircraftCall[0]['url'] === 'https://vamsys.io/api/v3/operations/fleet/24/aircraft/456',
        'Use the same aircraft endpoint for the upcoming booking preview.');
    $bookingUrl = 'https://vamsys.io/phoenix/flight-center/booking/101';
    expect(is_array($flight) && $flight['booking_url'] === $bookingUrl, 'Open the displayed pilot booking in Phoenix.');
    expect($flight['has_ofp'] === true && $flight['pdf_url'] === 'https://cdn.example.com/ofp.pdf'
        && $flight['runway'] === '33' && $flight['sid'] === 'LBE2C' && $flight['tobt'] === '0010Z'
        && $flight['tsat'] === '0015Z' && $flight['ctot'] === '0030Z'
        && $flight['atis'] === 'INFO B' && $flight['atis_weather'] === 'Q1012' && $flight['weather'] === 'T10 D09 Q1013',
        'Reuse the selected booking’s confirmed vIFF data, ATIS and cached METAR, with the supplied OFP PDF URL.');
    $remaining = 0;
    $calls = count($http->calls);
    expect($operations->cachedBookingReference('airport', 14, remaining: $remaining) === ['icao' => 'EDDH']
        && $operations->cachedBookingReference('fleet', 24, remaining: $remaining) === ['code' => 'A320']
        && $operations->cachedBookingReference('airport', 999, remaining: $remaining) === []
        && $remaining === 0 && count($http->calls) === $calls,
        'Share cached pilot references with the worker even when its request budget is exhausted.');

    $render = static function (?array $nextFlight, bool $connected = true, bool $unavailable = false): string {
        ob_start();
        renderNextLegFlight($nextFlight, $connected, true, $unavailable);
        return ob_get_clean();
    };
    $vatsim = $render($flight);
    expect(str_contains($vatsim, '<dt>C/S</dt><dd>EXV1234</dd>')
        && str_contains($vatsim, '<dt>DEP/ARR</dt><dd>EDDH/EDDM</dd>')
        && str_contains($vatsim, 'target="_blank" rel="noopener noreferrer" href="' . $bookingUrl . '">Open booking</a>')
        && str_contains($vatsim, 'target="_blank" rel="noopener noreferrer" href="https://cdn.example.com/ofp.pdf">SimBrief OFP</a>')
        && !str_contains($vatsim, '<summary>METAR') && !str_contains($vatsim, '<dt>OFP</dt>')
        && str_contains($vatsim, '<dt>STD</dt><dd>' . gmdate('Hi', $now + 1800) . 'Z</dd>')
        && str_contains($vatsim, '<dt>STA</dt><dd>' . gmdate('Hi', $now + 5400) . 'Z</dd>')
        && !str_contains($vatsim, 'https://dispatch.simbrief.com/home')
        && !str_contains($vatsim, 'https://my.vatsim.net/pilots/flightplan')
        && str_contains($vatsim, 'target="_blank" rel="noopener noreferrer" href="https://vats.im/vdgs"') && !str_contains($vatsim, 'https://fpl.ivao.aero'),
        'Show compact UTC times and relevant tools without an unpopulated filing link.');
    $pdfUrl = NextLeg::VAMSYS_OFP_SOURCE . '1234567890-1234567';
    $embedded = $render(['pdf_url' => $pdfUrl] + $flight);
    expect(str_contains($embedded, 'href="' . $pdfUrl . '" data-ofp-preview>SimBrief OFP</a>')
        && str_contains($embedded, 'data-ofp-external href="' . $pdfUrl . '">Open in new tab</a>')
        && str_contains($embedded, '<iframe title="SimBrief OFP PDF" referrerpolicy="no-referrer">')
        && !str_contains($vatsim, 'data-ofp-preview')
        && NextLeg::canEmbedOfp(NextLeg::SIMBRIEF_PDF_SOURCE . 'EDDHEDDM_PDF_123456.pdf')
        && !NextLeg::canEmbedOfp(NextLeg::VAMSYS_OFP_SOURCE . '../outside')
        && !NextLeg::canEmbedOfp('https://cdn.vamsys.xyz.example.com/sb_ofp/test')
        && !NextLeg::canEmbedOfp(NextLeg::SIMBRIEF_PDF_SOURCE . '../outside.pdf')
        && !NextLeg::canEmbedOfp('https://www.simbrief.com.example.com/ofp/flightplans/test.pdf'),
        'Embed only known vAMSYS and SimBrief PDF paths, without preloading the frame; other hosts retain the external link.');
    $ivao = $render(['network' => 'ivao'] + $flight);
    expect(!str_contains($ivao, 'https://fpl.ivao.aero') && !str_contains($ivao, 'https://vats.im/vdgs')
        && !str_contains($ivao, 'https://my.vatsim.net/pilots/flightplan'), 'Omit VATSIM-only tools and filing links on IVAO.');
    $manualFlight = $preview->flight($identity, $now);
    expect(is_array($manualFlight) && $manualFlight['callsign'] === 'EXV911' && $manualFlight['has_ofp'] === false
        && $manualFlight['runway'] === '23 (ATIS)' && !isset($manualFlight['sid'], $manualFlight['tobt'])
        && !str_contains($render($manualFlight), '<dt>STA</dt>'), 'Do not carry assignment details across bookings; use airport ATIS instead.');
    $delayed = $preview->flight($identity, $now + 1800 + 14400);
    expect(is_array($delayed) && $delayed['callsign'] === 'EXV1234'
        && $delayed['has_ofp'] && $delayed['pdf_url'] === null && !isset($delayed['runway'], $delayed['tobt'])
        && str_contains($render($delayed), 'href="https://dispatch.simbrief.com/home">SimBrief</a>'), 'Keep delayed bookings, omitting stale traffic data and unavailable PDF links.');
    expect($preview->flight($identity, $now + 1800 + 14401) === null, 'Remove a scheduled booking after the shared grace period.');
    expect(str_contains($render(null), '<dt>C/S</dt><dd>—</dd>') && !str_contains($render(null), $bookingUrl)
        && str_contains($render(null), '>Create booking</a>') && $render($flight, false) === ''
        && !str_contains($render(null, true, true), '>Create booking</a>'),
        'Offer manual booking only for a connected pilot with no current booking, not when the preview is unavailable.');
    expect($preview->flight($identity, $now) === null, 'Remove the flight card once Phoenix reports cancellation.');

    $third = ['id' => 912, 'callsign' => 'EXV912', 'departure_time' => gmdate(DATE_ATOM, $now + 7200),
        'valid_to' => gmdate(DATE_ATOM, $now + 16 * 3600)] + $booking;
    $sequence = ['data' => [$third, $manual, $booking]];
    $lateGround = ['id' => 913, 'callsign' => 'EXV913', 'departure_time' => gmdate(DATE_ATOM, $now - 14400),
        'valid_to' => gmdate(DATE_ATOM, $now + 16 * 3600)] + $booking;
    $lateSequence = ['data' => [$third, $lateGround]];
    $sequenceHttp = new FakeHttp([
        'vAMSYS NEXT pilot bookings' => [...array_fill(0, 6, $sequence), ['data' => [$booking]], $lateSequence, $lateSequence],
        'vAMSYS NEXT OFP' => array_fill(0, 8, new ApiFailure('Missing OFP', 404)),
    ]);
    $sequenceNext = new NextLeg($config, $sequenceHttp, $operations, $settings, static function (): void {});
    $sequencePreview = new NextLegPreview($sequenceHttp, $cache, $operations, $sequenceNext, $config);
    $stamp = $now + 1900;
    $cache->store('vamsys-current-bookings:preview-progress-fixture', ['checked' => $stamp, 'bookings' => []], 300);
    $progressBoard = new BookingBoard($cache, new Vamsys(new FakeHttp([]), $cache, 'preview-progress-fixture', 'fixture-secret', 'ops:read'));
    $observe = static function (string $id, string $phase, int $stamp, array $events = []) use ($progressBoard): void {
        $progressBoard->publish([['vamsys' => $events + ['session' => $id, 'phase' => $phase, 'stamp' => $stamp]]],
            ['EXV'], static function (): void {}, $stamp, []);
    };
    foreach ([
        [0, null, '', [], 'EXV1234', 'Delayed first leg'],
        [0, '101', 'Preflight', [], 'EXV1234', 'Pegasus preflight'],
        [1, '101', 'Departing', ['airborne' => true], 'EXV1234', 'Ambiguous take-off roll'],
        [2, '101', 'Climbing', [], 'EXV911', 'Confirmed take-off selects second leg'],
        [3, '101', 'Preflight', [], 'EXV911', 'Phase regression does not restore airborne booking'],
        [4, '911', 'Departing', ['takeoff_at' => $stamp + 4], 'EXV912', 'Second take-off selects third leg'],
        [5, null, '', [], null, 'No onward booking'],
        [6, '913', 'Preflight', [], 'EXV913', 'Fresh ground tracking beyond grace period'],
        [307, null, '', [], 'EXV912', 'Stale ground tracking restores grace period'],
    ] as [$offset, $bookingId, $phase, $events, $expected, $description]) {
        if ($bookingId !== null) {
            $observe($bookingId, $phase, $stamp + $offset, $events);
        }
        $selected = $sequencePreview->flight($identity, $stamp + $offset);
        expect($expected === null ? $selected === null : ($selected['callsign'] ?? null) === $expected, $description);
    }
    foreach (['ops-booking-progress', 'ops-active-flights', 'vatsim', 'wx:metar:EDDH'] as $key) {
        $cache->expire($key);
    }
    $connections->disconnect($id);
}

function exerciseNextLegRetention(Config $config, NextLegStore $store, VamsysPilotConnections $connections, int $now): void
{
    $directory = $config->dataDirectory();
    $worker = new WorkerState($directory);
    $log = new OpsLog($directory);
    $consent = $connections->connect('42', '21', [
        'token' => 'access-fixture', 'refresh_token' => 'refresh-fixture', 'token_expires' => $now + 3600,
    ], $now);
    $expiredConsent = $connections->connect('44', '21', [
        'token' => 'old-access', 'refresh_token' => 'old-refresh', 'token_expires' => $now - 3600,
    ], $now - VamsysPilotConnections::REFRESH_TTL + NextLegStore::BOOKING_TTL);
    expect($store->claim('301', 'EDDM', ['route_id' => 210], $now, $consent), 'Keep a fresh NEXT attempt.');
    $store->booked('301', 'EXV301', '302');
    $expires = $now + NextLegStore::BOOKING_TTL;
    $log->record('EXVOPS', 'EXV301', 'automatic_reply_out', 'NEXT EXV302 TO EDDM.', 'sent',
        stamp: $now, expiresAt: $expires);
    $log->record('EXVOPS', 'EXV301', 'manual_in', 'ORDINARY TELEX', 'received', stamp: $now);

    $worker->pruneExpiredState($expires - 1);
    $log->pruneExpiredMessages($expires - 1);
    expect($store->attempt('301', $expires - 1) !== null && $connections->connected($expiredConsent, $expires - 1)
        && count($log->latest(['callsign' => 'EXV301'])) === 2,
        'Preserve NEXT records and consent until their respective expiry.');
    expect($store->attempt('301', $expires) === null
        && !$connections->connected($expiredConsent, $expires), 'Read paths reject expired bookings and consent at the cutoff.');
    $worker->pruneExpiredState($expires);
    $log->pruneExpiredMessages($expires);
    $state = openDatabase($directory, 'worker.sqlite3');
    expect($state->querySingle("SELECT count(*) FROM next_leg_bookings WHERE source_booking = '301'") === 0
        && $state->querySingle("SELECT count(*) FROM vamsys_pilot_connections WHERE pilot = '44'") === 0
        && $connections->connected($consent, $expires)
        && array_column($log->latest(['callsign' => 'EXV301']), 'body') === ['ORDINARY TELEX'],
        'Physically delete expired NEXT state and TELEX while preserving valid consent and other messages.');
    $state->close();
}

function exerciseSharedPilotConsent(Config $config, Settings $settings, Cache $cache, VamsysPilotConnections $connections): void
{
    $settings->setTelexEnabled('NEXT', true);
    $now = time();
    $http = new FakeHttp([
        'vAMSYS Pilot OAuth' => [
            ['access_token' => 'renewed-access', 'refresh_token' => 'renewed-refresh', 'expires_in' => 3600],
            ['access_token' => 'dispatch-only-access', 'refresh_token' => 'dispatch-only-refresh', 'expires_in' => 3600],
        ],
    ]);
    $operations = new Vamsys($http, $cache, '1', 'fixture-secret', 'ops:read');
    $access = new OpsAccess($http, $config, static fn (): Vamsys => $operations);
    $next = new NextLeg($config, $http, $operations, $settings, static function (): void {});
    $tokens = ['token' => 'old-access', 'refresh_token' => 'old-refresh', 'token_expires' => $now - 1,
        'scope' => Config::nextPilotScope()];
    $profile = ['pilot_id' => 321, 'airline_id' => 22];
    expect($access->rememberVamsysConsent(['scope' => 'identity:basic pilot:read flights:read'] + $tokens, $profile) === null,
        'A grant that omits booking scopes cannot create a durable NEXT connection.');
    expect($access->rememberVamsysConsent(['scope' => 'identity:basic pilot:read flights:read flights:write'] + $tokens, $profile) === null,
        'An earlier grant with booking scopes alone cannot enable NEXT.');
    $id = $access->rememberVamsysConsent($tokens, $profile);
    expect(is_string($id), 'Persist the verified dispatcher’s booking grant.');
    assert(is_string($id));
    $original = $connections->connectionById($id, $now);
    expect($access->rememberVamsysConsent(['token' => 'second-device-access', 'refresh_token' => 'second-device-refresh'] + $tokens, $profile) === $id
        && ($connections->connectionById($id, $now)['authorization'] ?? null) !== ($original['authorization'] ?? null),
        'A second login preserves browser access but invalidates the previous network verification.');
    $connections->disconnect($id, 'old-access', $now);
    $session = ['pilot_connection' => $id, 'expires' => $now + 7200, 'absolute_expiry' => $now + 10800];
    $renewed = $access->maintainSession($session, $now);
    $connection = $connections->connection('321', '22', $now);
    expect(is_array($renewed) && $renewed['token'] === 'renewed-access' && is_array($connection)
        && $connection['refresh_token'] === 'renewed-refresh' && $next->bookingToken($connection, $now) === 'renewed-access'
        && count($http->calls) === 1 && $http->calls[0]['form']['refresh_token'] === 'second-device-refresh',
        'The first browser and worker share the second login’s refreshed credentials without another refresh.');
    $stored = $access->sealSession($session, 'dispatch-session');
    // While cron is rotating credentials, do not delete the grant or copy a stale token.
    $lock = fopen($config->dataDirectory() . '/vamsys-refresh.lock', 'c');
    assert(is_resource($lock));
    expect(flock($lock, LOCK_EX | LOCK_NB), 'Hold the shared refresh lock.');
    try {
        $access->withdrawBookingAccess($stored, 'dispatch-session', '321', '22');
        throw new \RuntimeException('Expected an in-progress refresh to defer opt-out.');
    } catch (ApiFailure) {
        expect($connections->connected($id, $now), 'Leave the grant intact until the refresh completes.');
    } finally {
        fclose($lock);
    }
    $detached = $access->withdrawBookingAccess($stored, 'dispatch-session', '321', '22');
    $dispatch = $access->unsealSession($detached, 'dispatch-session');
    expect(isset($detached['encrypted_tokens']) && array_intersect_key($detached, ['pilot_connection' => true, 'token' => true, 'refresh_token' => true]) === []
        && is_array($dispatch) && $dispatch['token'] === 'renewed-access' && $dispatch['refresh_token'] === 'renewed-refresh'
        && $dispatch['expires'] === $session['expires'] && $dispatch['absolute_expiry'] === $session['absolute_expiry']
        && $access->maintainSession($dispatch, $now) === $dispatch,
        'Personal opt-out moves the latest credentials into the current encrypted OPS session without signing out.');
    assert(is_array($dispatch));
    $refreshed = $access->maintainSession($dispatch, $now + 3601);
    expect(is_array($refreshed) && $refreshed['token'] === 'dispatch-only-access'
        && $http->calls[1]['form']['refresh_token'] === 'renewed-refresh',
        'The dispatcher can refresh its credentials independently after booking access is withdrawn.');
    expect($access->maintainSession($session, $now) === null, 'An old shared reference cannot continue after the grant is removed.');
    expect($access->withdrawBookingAccess($detached, 'dispatch-session', '321', '22') === $detached,
        'A repeated opt-out leaves independent dispatcher credentials untouched.');
    expect($connections->connection('321', '22', $now) === null && $access->rememberVamsysConsent($tokens, $profile) === null,
        'Personal opt-out deletes the grant and survives a new OPS sign-in.');
    $new = $connections->connect('321', '22', $tokens);
    expect($new !== $id && $access->rememberVamsysConsent($tokens, $profile) === $new,
        'A new explicit grant clears the opt-out without restoring revoked browser access.');
    $settings->setTelexEnabled('NEXT', false);
    expect(!NextLeg::enabled($config, $settings) && $connections->connection('321', '22', $now) !== null,
        'The Admin switch pauses bookings without deleting an existing pilot grant.');
}

function exercisePilotKey(string $root, Config $config, VamsysPilotConnections $connections): void
{
    $file = $config->dataDirectory() . '/vamsys.key';
    $mode = fileperms($file);
    $stamp = hash_file('sha256', $file);
    expect($mode !== false && ($mode & 0777) === 0600 && filesize($file) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
        'Create a private installation key automatically.');
    $now = time();
    $tokens = ['token' => 'offline-client-access', 'refresh_token' => 'offline-client-refresh', 'token_expires' => $now + 3600];
    $id = $connections->connect('78', '9', $tokens, $now);
    expect((new VamsysPilotConnections($config))->connected($id, $now), 'Use the same key across requests and the worker.');

    $env = $root . '/.env';
    $original = (string) file_get_contents($env);
    try {
        file_put_contents($env, str_replace('VAMSYS_PILOT_CLIENT_ID="2"', 'VAMSYS_PILOT_CLIENT_ID="3"', $original));
        $other = new VamsysPilotConnections(Config::load($root, useEnvironment: false));
        expect(!$other->connected($id, $now) && !$connections->connected($id, $now)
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
        file_put_contents($env, $original . "\n" . 'OPS_REDIRECT_URI="https://long-airline.example.com:8443/index.php"' . "\n");
        $callback = Config::load($root, useEnvironment: false);
        expect($callback->opsOrigin() === 'https://long-airline.example.com:8443'
            && $callback->vamsysConnectionUrl() === 'https://long-airline.example.com:8443/vamsys',
            'Preserve the configured HTTPS host and port but omit the OAuth callback path from public links.');
        file_put_contents($env, $original . "\nVAMSYS_PILOT_SCOPE=\"identity:basic pilot:read\"\n");
        $basePilotScope = Config::load($root, useEnvironment: false);
        expect($basePilotScope->opsReady() && $basePilotScope->vamsysConnectionReady()
            && str_contains(dispatchSettingBlockers($basePilotScope)['NEXT'] ?? '', 'VAMSYS_PILOT_SCOPE'),
            'Allow OPS sign-in with base scopes and block new NEXT bookings without both booking scopes.');
        file_put_contents($env, $original . "\n" . 'VAMSYS_PILOT_SCOPE="identity:basic identity:networks"' . "\n");
        $noPilotProfile = Config::load($root, useEnvironment: false);
        expect(!$noPilotProfile->opsReady() && str_contains($noPilotProfile->nextLegCommandBlocker() ?? '', 'pilot:read'),
            'Require pilot:read for dispatcher identification and NEXT regardless of other identity scopes.');
        file_put_contents($env, $original . "\n" . 'VAMSYS_SCOPE="ops:flights:write"' . "\n");
        $writeOnlyOps = Config::load($root, useEnvironment: false);
        $reasons = dispatchSettingBlockers($writeOnlyOps);
        expect(!$writeOnlyOps->opsReady() && configuredVamsys($writeOnlyOps, new FakeHttp([]), new Cache($writeOnlyOps->dataDirectory())) === null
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
