<?php

declare(strict_types=1);

namespace VaAcars;

use RuntimeException;

require_once __DIR__ . '/../src/Config.php';
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    expect(!class_exists(Hoppie::class, false) && !fixtureConfig()->manualMaintenance(),
        'Read the web bootstrap configuration before loading the Hoppie module.');
}

require_once __DIR__ . '/../src/Runtime.php';
require_once __DIR__ . '/../src/CliRuntime.php';
loadRuntime('ops-bootstrap');
expect(!class_exists(Hoppie::class, false) || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__,
    'Maintenance and manifest responses do not need providers.');
expect(opsAsset('ops.css?theme=dark&v=old#example') === 'ops.css?theme=dark&v='
    . filemtime(__DIR__ . '/../httpdocs/ops.css') . '#example', 'Resolve assets from the public document root.');
loadRuntime('ops');
expect(flightInfoSchedule(['std' => '1200Z'], ['label' => 'AOBT', 'value' => '1220Z'])['label'] === '20 min late',
    'The OPS entry point loads the dependencies for the flight briefing.');
loadRuntime('cli');
loadRuntime('public-flights');
require_once __DIR__ . '/migrations.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/next-leg.php';

final class FakeHttp implements Http
{
    public array $calls = [];

    public function __construct(private array $responses)
    {
    }

    public function request(
        string $service,
        string $url,
        array $query = [],
        ?array $form = null,
        array $headers = [],
        ?array $json = null,
    ): string {
        $this->calls[] = compact('service', 'url', 'query', 'form', 'headers') + ($json === null ? [] : ['json' => $json]);
        if (empty($this->responses[$service])) {
            throw new RuntimeException("Unexpected call to {$service}");
        }
        $response = array_shift($this->responses[$service]);
        if ($response instanceof ApiFailure) {
            throw $response;
        }
        return is_array($response) ? json_encode($response, JSON_THROW_ON_ERROR) : $response;
    }
}

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function exampleEnv(): string
{
    $contents = file_get_contents(dirname(__DIR__) . '/.env.example');
    if ($contents === false) {
        throw new RuntimeException('Could not read the example configuration.');
    }
    return $contents;
}

function fixtureConfig(): Config
{
    static $config;
    if ($config === null) {
        $root = sys_get_temp_dir() . '/va-acars-config-' . bin2hex(random_bytes(6));
        mkdir($root, 0700);
        file_put_contents($root . '/.env', exampleEnv());
        try {
            $config = Config::load($root, useEnvironment: false);
        } finally {
            unlink($root . '/.env');
            rmdir($root);
        }
    }
    return $config;
}

function exercise(string $directory): void
{
    $root = dirname(__DIR__);
    $example = parse_ini_file($root . '/.env.example', false, INI_SCANNER_RAW);
    preg_match_all('/^\| `([A-Z][A-Z0-9_]*)` \|/m', file_get_contents($root . '/docs/configuration.md'), $rows);
    expect(is_array($example) && array_keys($example) === $rows[1],
        'The configuration guide must document every environment setting in template order.');

    $lock = openWorkerLock($directory);
    expect(is_resource($lock) && openWorkerLock($directory) === null, 'Overlapping workers must be skipped.');
    $previousSettings = openDatabase($directory, 'settings.sqlite3', migrating: true);
    $previousSettings->exec('CREATE TABLE message_view_preferences (
        actor TEXT PRIMARY KEY, page_size INTEGER NOT NULL CHECK (page_size IN (20, 50)), refresh_seconds INTEGER NOT NULL
    )');
    $previousSettings->exec("INSERT INTO message_view_preferences VALUES ('previous-dispatcher', 50, 180)");
    $previousSettings->close();
    $legacyLog = openDatabase($directory, 'acars.sqlite3', migrating: true);
    $legacyLog->exec('CREATE TABLE automatic_messages (
        delivery_key TEXT PRIMARY KEY, message_id INTEGER NOT NULL REFERENCES messages(id) ON DELETE CASCADE
    )');
    $legacyLog->close();
    (new MigrationRunner($directory))->migrate();
    $settings = new Settings($directory);
    expect($settings->preferences('previous-dispatcher')['page_size'] === 50
        && $settings->preferences('previous-dispatcher')['refresh_seconds'] === 180,
        'Preserve stored page size and refresh interval when expanding selectable sizes.');
    foreach ([10, 20, 30, 40, 50] as $size) {
        $settings->savePreferences('page-size-fixture', '', '', $size);
        expect($settings->preferences('page-size-fixture')['page_size'] === $size, 'Save each supported page size.');
    }
    expect($settings->telexText('dep_remark') === 'CHECK TRACKING.'
        && $settings->telexText('arr_remark') === 'THANKS FOR FLYING.',
        'Use the punctuated departure and arrival defaults when no custom remarks have been saved.');
    $delivery = new DeliveryState($directory);
    $workerState = new WorkerState($directory);
    $cache = new Cache($directory);
    fclose($lock);
    exerciseConfigurationValidation($directory, $cache);
    ob_start();
    renderPersonalSettings('./settings', 'fixture', $settings->preferences('sample'));
    $personal = ob_get_clean();
    expect(str_contains($personal, 'Personal settings') && !str_contains($personal, 'telex-templates'),
        'Personal settings do not include admin forms.');
    ob_start();
    renderAdminSettings('./settings', 'fixture', $settings, new Vamsys(new FakeHttp([]), $cache, '', '', ''),
        ['active' => false], ['STANDINFO' => 'VATSIM disabled']);
    $admin = ob_get_clean();
    expect(str_contains($admin, 'telex-templates') && str_contains($admin, 'VATSIM disabled')
        && str_contains($admin, 'name="csrf" value="fixture"') && str_contains($admin, 'Enable automatic TELEX'),
        'Admin settings render templates, network restrictions and protected controls without loading a disabled fleet.');
    $adminText = strip_tags($admin);
    $last = strpos($adminText, 'Pilot requests');
    foreach (Settings::TELEX_REPLIES as $command => $label) {
        $position = strpos($adminText, $label, $last);
        expect($position !== false, "Show $command in pilot request order, including disabled commands.");
        $last = $position + strlen($label);
    }
    expect(str_contains($admin, '<code class="telex-text">NEXT <var>ICAO</var></code> Book next flight')
        && str_contains($admin, '<code class="telex-text">METAR <var>ICAO</var></code> Airport weather')
        && str_contains($admin, '<code class="telex-text">DLY <var>m REASON</var></code> Send delay report')
        && str_contains($admin, '<code class="telex-text">LOGON</code> / <code class="telex-text">START</code> ACARS sign-in'),
        'Use TELEX boxes and italic arguments for editable and disabled pilot requests.');
    expect(!str_contains($admin, 'id="telex-START"') && !str_contains($adminText, 'Always available'),
        'Show a single sign-in control and omit the extra METAR note.');
    exerciseBriefingWeather($cache);
    exerciseRouting($directory);
    file_put_contents($directory . '/.env', exampleEnv());
    exerciseCronHealth($directory, $workerState);
    exerciseDeploymentMaintenance($directory);
    exercisePublicEvents($directory, $cache);

    $issues = [];
    $report = static function (string $message) use (&$issues): void {
        $issues[] = $message;
    };
    $http = new FakeHttp([
        'Hoppie poll' => [
            new ApiFailure('Simulated poll failure', 503),
            'ok {AB123 cpdlc {IGNORED {DATA}}} {42 AB123 telex {test}} {AB123 telex {TEST}} '
                . '{AB124 telex {VATSIM}} {AB125 telex {START}} {AB125 telex {LOGIN}} '
                . '{AB126 telex {ONLINE}} {AB127 telex {LOGIN}}',
            'ok {AB125 telex {LOGON}}',
            'ok {AB125 telex {LOGON}}',
        ],
        'Hoppie ping' => ['ok { EXC AB125 }', 'ok { EXC AB127 }', 'ok { EXC AB123 }', 'ok { EXC AB124 }'],
        'Hoppie telex' => ['ok', 'ok', 'ok', 'ok', 'ok'],
        'VATSIM feed' => ['<html>bad gateway</html>'],
    ]);
    $hoppie = new Hoppie($http, 'test-logon', ['EXV', 'EXC']);
    $requests = new Requests($hoppie, new Vatsim($http, $cache), ['AB'], $report, $settings, $cache);
    expect(!$requests->poll('EXV') && $requests->poll('EXC') && $requests->poll('EXV'),
        'Continue polling after one station fails.');
    expect(count($issues) === 2, 'The failed poll and invalid feed should both be reported.');
    $replies = array_values(array_filter($http->calls, static fn (array $call): bool => $call['service'] === 'Hoppie telex'));
    expect(array_column(array_column($replies, 'form'), 'to') === ['AB125', 'AB127', 'AB123', 'AB124']
        && $replies[0]['form']['from'] === 'EXC' && $replies[0]['form']['packet'] === "SYSINFO FROM EXC\n\nLOGON OK. SEND *HELP*\nFOR AVAIL COMMANDS.\n\nEND"
        && $replies[1]['form']['packet'] === $replies[0]['form']['packet'],
        'Acknowledge START and LOGIN before other commands and skip duplicate aliases in this worker run.');
    expect(str_starts_with($replies[2]['form']['packet'], "SYSINFO FROM EXC\n\nACARS TEST OK.")
        && str_starts_with($replies[3]['form']['packet'], "FLTINFO FROM EXC\n\nFLIGHT  DEP  ARR  NAME\nSOME DATA UNAVAILABLE."),
        'Use SYSINFO for TEST, send a flight-info feed outage reply, and skip ONLINE.');
    $nextRun = new Requests($hoppie, new Vatsim($http, $cache), ['AB'], $report, $settings, $cache);
    expect($nextRun->poll('EXC') && end($http->calls)['service'] === 'Hoppie poll',
        'Do not repeat login acknowledgements across workers inside the cooldown.');

    $presenceHttp = new FakeHttp([
        'Hoppie ping' => ['ok {EXC ABONLINE AB12345678901234}', 'ok {EXC ABONLINE ABNEW AB12345678901234}'],
        'Hoppie poll' => ['ok {ABONLINE telex {LOGON}} {ABNEW telex {LOGIN}} {AB12345678901234 telex {START}}'],
        'Hoppie telex' => ['ok', 'ok', 'ok'],
    ]);
    $presenceHoppie = new Hoppie($presenceHttp, 'logon-presence-fixture', ['EXC'], $cache);
    $presenceRoutes = array_fill_keys(['ABONLINE', 'ABNEW', 'AB12345678901234'], 'EXC');
    $presenceHoppie->refreshPresence('EXC', $presenceRoutes);
    $presenceRequests = new Requests($presenceHoppie, new Vatsim($presenceHttp, $cache), ['AB'], $report, $settings, $cache);
    $presenceBatch = $presenceRequests->receive('EXC');
    // The worker refreshes presence after polling. A newly online callsign still gets LOGON OK.
    $presenceHoppie->refreshPresence('EXC', $presenceRoutes);
    $presenceRequests->respond(['EXC' => $presenceBatch ?? []]);
    $presencePackets = array_column(array_column(array_filter($presenceHttp->calls,
        static fn (array $call): bool => $call['service'] === 'Hoppie telex'), 'form'), 'packet');
    expect($presencePackets === [
        "SYSINFO FROM EXC\n\nLINK ACTIVE. SEND *HELP*\nFOR AVAIL COMMANDS.\n\nEND",
        "SYSINFO FROM EXC\n\nLOGON OK. SEND *HELP*\nFOR AVAIL COMMANDS.\n\nEND",
        "SYSINFO FROM EXC\n\nLINK ACTIVE. SEND *HELP*\nFOR AVAIL COMMANDS.\n\nEND",
    ], 'Use cached Hoppie presence at receipt time for all LOGON aliases, including long callsigns.');

    $http = new FakeHttp(['Hoppie ping' => ['ok']]);
    (new Hoppie($http, 'test-logon', ['EXV']))->ping('EXV');
    expect(count($http->calls) === 1 && $http->calls[0]['form']['type'] === 'ping'
        && $http->calls[0]['form']['packet'] === '', 'The smoke ping must not poll or send a TELEX.');

    $http = new FakeHttp(['Hoppie ping' => ['ok {EXV123}', 'ok {EXV WRONG123}', 'error {unavailable}']]);
    $hoppie = new Hoppie($http, 'test-logon', ['EXV']);
    foreach ([1, 2, 3] as $attempt) {
        expect(!$hoppie->send('EXV', 'EXV123', 'TEST'), 'Block TELEX if either exact callsign or the successful response is missing.');
    }
    expect(array_column($http->calls, 'service') === array_fill(0, 3, 'Hoppie ping')
        && $http->calls[0]['form']['packet'] === 'EXV EXV123', 'Check the routed station and recipient in the same HTTPS ping.');

    $http = new FakeHttp(['OurAirports catalogue' => ["icao_code,latitude_deg,longitude_deg,elevation_ft\nEDDH,53.6304,9.9882,53\nEGLL,51.47,-0.4619,83\n"]]);
    $airports = new Airports($http, $cache);
    expect($airports->onGround('EDDH', 53.6304, 9.9882, 53) && !$airports->onGround('EDDH', 53.6304, 9.9882, 900)
        && !$airports->onGround('EDDH', 51.47, -0.4619, 53) && !$airports->onGround('EDDH', null, 9.9882, 53),
        'Only verified positions near the departure airport and its field elevation are accepted.');
    expect((new Airports($http, $cache))->onGround('EGLL', 51.47, -0.4619, 83) && count($http->calls) === 1,
        'Share the airport catalogue through the cache.');
    exerciseAirportRefresh($cache);
    exerciseFlightPhases($cache);
    expect(flightInfoSchedule(['sta' => '2355Z'], ['label' => 'ETA', 'value' => '0009Z'])['label'] === '14 min late'
        && flightInfoSchedule(['sta' => '2355Z'], ['label' => 'ATA', 'value' => '0012Z'])['label'] === '17 min late'
        && flightInfoSchedule(['std' => '0910Z'], ['label' => 'AOBT', 'value' => '0853Z'])['label'] === '17 min early'
        && flightInfoSchedule([], ['label' => 'ETA', 'value' => '1030Z']) === null
        && flightInfoSquawk('7700') === '7700' && flightInfoSquawk('8800') === null,
        'Use the schedule to classify punctuality across midnight, and validate squawk codes.');
    $snapshot = [
        'sources' => ['vatsim' => true, 'vamsys' => true],
        'flights' => ['EXV123' => [
            'vatsim' => ['since' => 100, 'name' => 'VATSIM Pilot', 'departure' => 'EDDH', 'arrival' => 'EGLL',
                'aircraft' => 'A320/L', 'sample' => ['phase' => 'Cruising']],
            'vamsys' => ['since' => 105, 'name' => 'Example Pilot', 'departure' => 'EDDF', 'arrival' => 'EGLL',
                'aircraft' => 'A321', 'phase' => 'Climbing'],
        ]],
    ];
    $snapshot['flights']['EXV123']['vatsim']['ops_id'] = 1;
    $snapshot['flights']['EXV123']['vamsys']['ops_id'] = 1;
    $message = ['aircraft' => 'EXV123', 'stamp' => 110];
    expect(messageFlight(['operational_flight_id' => 1] + $message, $snapshot)['tooltip']
        === "PIC: Example Pilot\nDEP: EDDH\nARR: EGLL\nA/C: A321\nSTS: Climbing"
        && messageFlight($message, $snapshot) === null,
        'Use the saved flight identity and require a network for a callsign lookup.');
    $snapshot['sources']['ivao'] = true;
    $snapshot['flights']['EXV123:ivao']['ivao'] = ['callsign' => 'EXV123', 'ops_id' => 2, 'departure' => 'EDDM'];
    expect(FlightRegistry::resolve($snapshot, 'EXV123', null) === null
        && FlightRegistry::resolve($snapshot, 'EXV123', Hoppie::IVAO) === 2
        && FlightRegistry::resolve($snapshot, 'EXV123', Hoppie::VATSIM) === 1
        && messageFlight(['operational_flight_id' => 2] + $message, $snapshot)['key'] === 'EXV123:ivao',
        'Only associate a unique recipient on the correct network and preserve the network suffix.');
    expect(messageFlight(['network' => Hoppie::VATSIM] + $message, $snapshot)['key'] === 'EXV123'
        && messageFlight(['network' => Hoppie::IVAO] + $message, $snapshot)['key'] === 'EXV123:ivao',
        'Unassigned ACARS messages can open the current flight on their own network.');
    $stale = array_replace($snapshot, ['sources' => array_replace($snapshot['sources'], ['ivao' => false])]);
    expect(messageFlight(['network' => Hoppie::IVAO] + $message, $stale) === null
        && messageFlight(['network' => Hoppie::IVAO, 'aircraft' => 'EXV999'], $snapshot, [Hoppie::IVAO => ['EXV999' => 'EXVOPS']])['key'] === 'EXV999',
        'Never choose a flight on the other network, and allow a fresh Hoppie-only callsign.');
    $snapshot['flights']['EXV456'] = $snapshot['flights']['EXV123'];
    expect(FlightRegistry::activeKey($snapshot, 1) === null, 'Never choose between duplicate flight identities.');
    unset($snapshot['flights']['EXV123']);
    expect(FlightRegistry::activeKey($snapshot, 1) === 'EXV456'
        && messageFlight(['operational_flight_id' => 1] + $message, $snapshot)['key'] === 'EXV456',
        'Follow a changed flight key from the list and the ACARS archive.');
    $snapshot['flights']['EXV456']['vatsim']['provisional'] = true;
    expect(FlightRegistry::activeKey($snapshot, 1) === 'EXV456'
        && messageFlight(['operational_flight_id' => 1] + $message, $snapshot) === null,
        'Keep a scheduled briefing accessible without linking messages to provisional matches.');
    exerciseOperationalFlights($directory);
    exerciseHoppiePresenceCache($cache);
    exerciseHoppieSubnetworkThrottle($cache);
    exerciseMissingHoppieRoute($cache, new OpsLog($directory));
    exercisePilotCommands($settings, $cache, $directory, $report);
    exercisePendingAutomatic($directory, $settings, $cache, $report);
    exerciseIvaoAtis($directory, $settings, $cache, $report);
    exerciseWeatherTelexFormatting($workerState);
    $telexBody = "LINE ONE\n\nLINE TWO";
    expect(compactTelexPreview(frameTelex('EXVOPS', $telexBody, 'ARRINFO')) === "ARRINFO FROM EXVOPS\n{$telexBody}\nEND"
        && compactTelexPreview(frameTelex('EXVOPS', 'LINE ONE / LINE TWO', 'DEPINFO', true)) === null
        && compactTelexPreview(frameTelex('LONGSTATION', $telexBody)) === "COMPANY MSG FROM\nLONGSTATION\n{$telexBody}\nEND"
        && compactTelexPreview("TELEX FROM EXVOPS\n\n{$telexBody}\n\nEND") === "TELEX FROM EXVOPS\n{$telexBody}\nEND"
        && compactTelexPreview("UNFRAMED\n\nEND") === null,
        'Compact only the blank lines around a recognized TELEX body and preserve all message text.');

    $http = new FakeHttp(['VATSIM feed' => [['pilots' => [], 'atis' => []]]]);
    $vatsim = new Vatsim($http, $cache);
    expect($vatsim->data()['pilots'] === [], 'An empty feed is valid.');
    expect((new Vatsim($http, $cache))->data()['pilots'] === [], 'A subsequent instance should use the snapshot cache.');
    expect(count($http->calls) === 1, 'Fetch the feed only once.');

    $flight = static fn (int $id): array => [
        'bookingId' => $id,
        'booking' => ['network' => 'VATSIM', 'callsign' => 'EXV123'],
        'aircraft' => ['registration' => 'N123AB', 'code' => 'B738'],
        'progress' => ['altitude' => 13000, 'distanceRemaining' => 100, 'groundSpeed' => 300],
        'arrivalAirport' => ['icao' => 'EGLL'],
    ];
    $http = new FakeHttp([
        'vAMSYS OAuth' => [
            ['access_token' => 'test-token', 'expires_in' => 3600],
            ['access_token' => 'refreshed-token', 'expires_in' => 3600],
        ],
        'vAMSYS flight map' => [
            ['data' => [$flight(1), $flight(2), $flight(3), $flight(4)]],
            new ApiFailure('Expired credential', 401),
            ['data' => [$flight(1), $flight(2), $flight(3), $flight(4)]],
        ],
        'VATSIM METAR' => [new ApiFailure('Weather outage', 503)],
        'Hoppie ping' => ['ok {EXV EXV123}'],
        'Hoppie telex' => ['ok', 'error {rejected}', new ApiFailure('Timed out'), 'ok', 'ok'],
    ]);
    $hoppie = new Hoppie($http, 'test-logon', ['EXV']);
    $vamsys = new Vamsys($http, $cache, 'test-id', 'test-secret', '');
    $arrivals = new Arrivals(
        $vamsys, new Vatsim($http, $cache), $hoppie, $settings, $delivery, Config::load($directory, useEnvironment: false), ['EXV' => 'EXV'], null, $report
    );
    resetWeatherFixture($cache, 'EGLL');
    $arrivals->run([]);
    expect($http->calls === [], 'Skip arrival work when all Hoppie station polls failed.');
    $arrivals->run(['EXV']);
    expect($delivery->arrivalStatus('1') === 'sent', 'Persist accepted delivery.');
    expect($delivery->arrivalStatus('2') === null, 'Release reservation on explicit rejection.');
    expect($delivery->arrivalStatus('3') === 'pending', 'Retain reservation on ambiguous delivery.');
    expect($delivery->arrivalStatus('4') === null, 'Stop sending after an ambiguous failure.');
    $firstSend = array_values(array_filter($http->calls, static fn (array $call): bool => $call['service'] === 'Hoppie telex'))[0];
    expect(!str_contains($firstSend['form']['packet'], 'WX ') && !str_contains($firstSend['form']['packet'], 'STA ')
        && !str_contains($firstSend['form']['packet'], '----Z'), 'Omit unavailable weather and time fields from ARRINFO.');
    $arrivals->run(['EXV']);
    expect($delivery->arrivalStatus('2') === 'sent' && $delivery->arrivalStatus('4') === 'sent', 'Retry only eligible bookings.');
    expect(count($delivery->pendingArrivals()) === 1, 'An already sent or unresolved booking is never resent automatically.');
    expect(atisRunways('DEPARTURE RWY 27R. LANDING RUNWAYS 09L/09R', 'arr') === '09L, 09R', 'Prefer arrival runways.');
    foreach ([
        "LDG RWY 15\nTRL 70" => 'FL070',
        'Transition Level is FL 080' => 'FL080',
        'TL: 65. TRANS LVL FL065.' => 'FL065',
        'TA 5000 FT. QNH 1022.' => null,
        'TRL 5000 FT' => null,
        'TRL 70/80' => null,
        'TRL FL070. TRANSITION LEVEL FL080.' => null,
    ] as $atis => $level) {
        expect(atisTransitionLevel($atis) === $level, "Read an unambiguous transition level from {$atis}.");
    }
    foreach ([
        "EXPECT ILS APCH\nLDG 15 TKOF 23\nTRL 70" => '15',
        "ILS APCH RWY 25R OR ILS APCH RWY 25L\nRWY 25R 25L\nDO NOT MISTAKE TWY M FOR RWY 25C" => '25R, 25L',
        "RWY 09R 09L\nDEPENDENT PARALLEL APPROACHES IN PROGRESS" => '09R, 09L',
        "RUNWAY 13 RIGHT, 31 LEFT. OUT OF OPERATION.\nEXPECT ILS APPROACH RUNWAY 13 LEFT." => '13L',
        'EXPECT ILS APCH TO RWY 18L, RWY 18C.' => '18L, 18C',
        "EXP ILS Z APCH 17L EXP ILS Z APCH 18\nWIND 210 DEG 20KT" => '17L, 18',
        "RWY 16 FOR ARR. RWY 27 FOR DEP." => '16',
        "EXP ILS\nRWY 06. RWY 06 AND 13 IN USE." => '06',
        'DEP RWY 25C 18 IN USE. WIND RWY 25C 330/10KT.' => 'BY ATC',
        'RWY 25C CLOSED. RUNWAY 25R OUT OF OPERATION.' => 'BY ATC',
        'RUNWAY IN USE. THREE ONE.' => '31',
    ] as $atis => $runways) {
        expect(atisRunways($atis, 'arr') === $runways, "Arrival runways must be {$runways} for {$atis}.");
    }
    foreach ([
        "EXPECT ILS APCH\nLDG 15 TKOF 23\nTRL 70" => '23',
        'ARR RWY 09L AND DEP RWYS 09C, 09R.' => '09C, 09R',
        'LDG AND DEP RWY 31.' => '31',
        'RWY 05L AND RWY 05R FOR ARR AND DEP.' => '05L, 05R',
        'RWY 16 FOR ARR. RWY 27 FOR DEP.' => '27',
        "DEP ATIS\nRWY 25C 18" => '25C, 18',
        'RWY IN USE 34 RIGHT AND 34 LEFT.' => '34R, 34L',
        "EXPECT ILS APPROACH\nRWY 07L" => 'BY ATC',
        "EXPECT ILS APPROACH RWY 07L\nRWY 07L" => 'BY ATC',
        'ARRIVAL RUNWAY 07L. DEPARTURE RWY 07R CLOSED.' => 'BY ATC',
    ] as $atis => $runways) {
        expect(atisRunways($atis, 'dep') === $runways, "Departure runways must be {$runways} for {$atis}.");
    }
    $cache->expire('vatsim');
    $atisSource = new Vatsim(new FakeHttp(['VATSIM feed' => [[
        'pilots' => [], 'atis' => [
            ['callsign' => 'EDDF_D_ATIS', 'text_atis' => ['RWY 25C 18']],
            ['callsign' => 'EDDF_ATIS', 'text_atis' => ['RWY 25C']],
            ['callsign' => 'EDDF_A_ATIS', 'text_atis' => ['EXPECT ILS APCH RWY 25R', 'RWY 25R 25L']],
            ['callsign' => 'EDDH_D_ATIS', 'text_atis' => ['RWY 23']],
            ['callsign' => 'EDDV_ATIS', 'text_atis' => ['RWY 09R 09L']],
        ],
    ]]]), $cache);
    expect($atisSource->atis('EDDF', 'arr') === "EXPECT ILS APCH RWY 25R\nRWY 25R 25L",
        'Prefer arrival ATIS over combined ATIS and preserve line boundaries.');
    expect($atisSource->atis('EDDF', 'dep') === 'RWY 25C 18', 'Prefer departure ATIS over combined ATIS.');
    expect($atisSource->atis('EDDH', 'arr') === null, 'Departure-only ATIS is never used for arrivals.');
    expect($atisSource->atis('EDDV', 'dep') === 'RWY 09R 09L' && $atisSource->atis('EDDV', 'arr') === 'RWY 09R 09L',
        'A combined ATIS is available for both directions when there is no dedicated ATIS.');

    $http = new FakeHttp(['SayIntentions SAPI' => [['status' => 'OK'], ['status' => 'UNKNOWN ERROR']]]);
    $say = new SayIntentions($http, 'developer-test', 'pilot-test');
    $say->send('EXV', 'DISPATCH TEST');
    expect($http->calls[0]['query']['message_type'] === 'telex', 'Use SAPI TELEX type.');
    try {
        $say->send('EXV', 'DISPATCH TEST');
        throw new RuntimeException('Detect SAPI errors returned with HTTP success.');
    } catch (ApiFailure) {
        // Expected.
    }

    exerciseOps($directory, $cache, $report);
    exerciseRetention($directory, $delivery, $workerState);
    exerciseFleet($directory, $settings, $delivery, $cache, $report);
    exerciseUkcp($cache);
    exerciseActiveFlights($cache, $delivery, $report, new OpsLog($directory), $settings);
    exerciseFlightObservations($cache);
    exercisePirepQueue($cache);
    exerciseDepartureInfo($directory, $cache, $report);
    exercisePegasusReminder($directory, $cache, $report);
    exerciseViffUpdates($directory, $cache, $report);
    exerciseMigrations($directory);
    exerciseRuntimeStorage($directory . '/storage');
    exerciseCpdlcLogonNotice($settings, $cache, new OpsLog($directory), $report);
    exerciseFlightMatching();
    exerciseFlightModel();
    exerciseActiveFlightSorting();
    exerciseDepartureExpiry(new OpsLog($directory));
    exerciseMessageSorting(new OpsLog($directory));
    exerciseReleaseUpdates($cache);
    exercisePlanlessTracker($cache);
    exerciseScheduledMatching($cache);
    exerciseBookingBoard($cache);
    exerciseStandUpdates($directory, $settings, $cache);
    exerciseAircraftSpeeds();
    exerciseGateTimes();
    exerciseForecast($cache);
    exerciseTimetable($cache);
    exerciseConnections($directory, $settings, $cache);
    exerciseTurnaround($directory, $settings, $cache);
    exerciseFlightIdentity($directory, $settings, $cache, $delivery);
}

function exerciseConfigurationValidation(string $directory, Cache $cache): void
{
    $env = $directory . '/.env';
    $example = exampleEnv();
    try {
        fixtureConfig()->validate();
        $withoutCredentials = preg_replace('/^(?:VAMSYS_CLIENT_ID|VAMSYS_PILOT_CLIENT_ID|HOPPIE_LOGON_VATSIM|OPS_TERMS_URL)=.*\R/m', '', $example);
        file_put_contents($env, $withoutCredentials . "\nSAYINTENTIONS_ENABLED=1\n");
        $config = Config::load($directory, useEnvironment: false);
        $config->validate();
        $http = new FakeHttp([]);
        expect(configuredVamsys($config, $http, $cache) === null
            && $config->hoppieNetworks() === [] && !$config->flightNetworks()['sayintentions']
            && !$config->opsReady() && !isset($config->opsLegalLinks()['Terms']),
            'Allow omitted or empty credentials and links without enabling their features.');

        foreach ([0, 30] as $minutes) {
            file_put_contents($env, $example . "\nTAXI_OUT_MIN=$minutes\nTAXI_IN_MIN=$minutes\n");
            $config = Config::load($directory, useEnvironment: false);
            $config->validate();
            expect($config->taxiOutMinutes() === $minutes && $config->taxiInMinutes() === $minutes,
                'Allow both taxi time limits.');
        }
        file_put_contents($env, $example . "\nCALLSIGN_PREFIXES=\"EXV,EXVA,EXB,EXLONG\"\n"
            . "CALLSIGN_STATION_ROUTES=\"EXV=ABC,EXVA=ABC123,EXLONG=LNGOPS\"\n");
        $config = Config::load($directory, useEnvironment: false);
        $config->validate();
        expect($config->routes() === ['EXLONG' => 'LNGOPS', 'EXVA' => 'ABC123', 'EXV' => 'ABC', 'EXB' => 'EXBOPS']
            && Config::stationForCallsign('EXVA123456', $config->routes()) === 'ABC123',
            'Allow 3- and 6-character station overrides and a 6-character default without limiting aircraft callsigns.');
        foreach ([
            ['EXV', 'EXV=AB'],
            ['EXV', 'EXV=ABCDEFG'],
            ['EXVA', ''],
            ['EXLONG', ''],
            ['EXV', 'EXV=A!B'],
        ] as [$prefix, $override]) {
            file_put_contents($env, $example . "\nCALLSIGN_PREFIXES=\"{$prefix}\"\nCALLSIGN_STATION_ROUTES=\"{$override}\"\n");
            try {
                Config::load($directory, useEnvironment: false)->validate();
                throw new \LogicException('An invalid ground station must fail configuration validation.');
            } catch (RuntimeException $error) {
                expect(str_contains($error->getMessage(), 'CALLSIGN_STATION_ROUTES'), 'Identify the invalid ground station setting.');
            }
        }

        $invalidTaxiMinutes = ['', '-1', '31', '1.5', 'invalid'];
        foreach ([
            'MAINTENANCE' => '2', 'OPS_ENABLED' => '2', 'OPS_PUBLIC_EVENTS' => '2', 'OPS_PUBLIC_FLIGHTS' => '2',
            'VATSIM_ENABLED' => '2', 'IVAO_ENABLED' => '2', 'SAYINTENTIONS_ENABLED' => '2',
            'CALLSIGN_PREFIXES' => '123', 'LIVE_DATA_MAX_AGE_SECONDS' => '149', 'CONX_MIN_TRANSFER_MIN' => '181',
            'ARRIVAL_MIN_ALTITUDE_FT' => '60001', 'ARRIVAL_MAX_DISTANCE_NM' => '0',
            'TAXI_OUT_MIN' => $invalidTaxiMinutes, 'TAXI_IN_MIN' => $invalidTaxiMinutes,
            'VAMSYS_SCOPE' => '"é"', 'VAMSYS_PILOT_SCOPE' => '"é"',
            'OPS_NAME' => null,
        ] as $key => $invalid) {
            $withoutKey = preg_replace('/^' . $key . '=.*\R/m', '', $example);
            foreach ([null, '"  "', ...(array) $invalid] as $value) {
                file_put_contents($env, $withoutKey . ($value === null ? '' : "{$key}={$value}\n"));
                try {
                    Config::load($directory, useEnvironment: false)->validate();
                    throw new \LogicException("A missing or invalid {$key} must fail validation.");
                } catch (RuntimeException $error) {
                    expect(str_contains($error->getMessage(), $key), "Identify the invalid {$key} setting.");
                }
            }
        }

        file_put_contents($env, $example . "\nCONX_MIN_TRANSFER_MIN=38\nVATSIM_ENABLED=0\n"
            . "VAMSYS_SCOPE=\"ops:read ops:flights:write\"\nVAMSYS_PILOT_SCOPE=\"identity:basic pilot:read flights:read flights:write identity:networks\"\n");
        $config = Config::load($directory, useEnvironment: false);
        $config->validate();
        expect($config->minimumTransferMinutes() === 38 && !$config->flightNetworks()['vatsim']
            && $config->operationsScope() === 'ops:read ops:flights:write' && Config::hasNextPilotScopes($config->pilotScope()),
            'Use the configured values for transfer time, switches and OAuth scopes.');
    } finally {
        unlink($env);
    }
}

function exerciseFlightMatching(): void
{
    $now = time();
    $errors = [];
    $report = static function (string $message) use (&$errors): void {
        $errors[] = $message;
    };
    foreach (['vatsim' => 'EXV14C', 'ivao' => 'EXV14C:ivao'] as $source => $key) {
        $booking = ['callsign' => 'EXV14C3', 'network' => strtoupper($source), 'parked' => true,
            'departure' => 'EDLW', 'arrival' => 'EDDF', 'aircraft' => 'A319', 'position' => [51.52, 7.61]];
        $track = ['session' => 'connection-1', 'pilot_id' => '1234567', 'stamp' => $now,
            'at_origin' => true, 'position' => [51.5201, 7.61]] + $booking;
        $first = FlightMatching::correlate([1401 => $booking], [$source => [$key => $track]], [], $now);
        expect(!$first[$source][1401]['ready'], 'A parked observation is only provisional.');
        $track['stamp'] = $now + 60;
        $confirmed = FlightMatching::correlate([1401 => $booking], [$source => [$key => $track]], $first, $now + 60);
        expect($confirmed[$source][1401]['ready'], 'Confirm a unique parked alias one latitude step away on a second update.');

        $airborne = array_replace($booking, ['airborne' => true, 'parked' => false, 'position' => [45.1, -30.0]]);
        $returnAt = $now + 18000;
        $planless = array_replace($track, ['session' => 'connection-2', 'stamp' => $returnAt,
            'departure' => null, 'arrival' => null, 'aircraft' => null, 'parked' => false, 'position' => [45.11, -30.01]]);
        $returned = FlightMatching::correlate([1401 => $airborne], [$source => [$key => $planless]], $confirmed, $returnAt);
        expect(!$returned[$source][1401]['ready'] && $returned[$source][1401]['provisional'] && $returned[$source][1401]['session'] === 'connection-2',
            'Reconnect a known pilot in the same booking without a flight plan after several hours.');
        foreach ([
            ['pilot_id' => '7654321'],
            ['departure' => 'EDDM'],
        ] as $conflict) {
            $result = FlightMatching::correlate([1401 => $airborne],
                [$source => [$key => array_replace($planless, $conflict)]], $confirmed, $returnAt);
            $match = $result[$source][1401];
            expect(!$match['ready'] && !$match['provisional'] && $match['session'] === $track['session'],
                'A different pilot or origin cannot replace the confirmed match, even provisionally.');
        }
        $divert = FlightMatching::correlate([1401 => $airborne],
            [$source => [$key => array_replace($planless, ['departure' => 'EDLW', 'arrival' => 'EDDK'])]],
            $confirmed, $returnAt);
        expect($divert[$source][1401]['ready'], 'Accept a diversion with the original origin.');
        $expired = $now + 60 + FlightMatching::RECONNECT_SECONDS + 1;
        expect(FlightMatching::correlate([1401 => $airborne],
            [$source => [$key => array_replace($planless, ['stamp' => $expired])]], $confirmed, $expired) === []
            && FlightMatching::retainUnverified($confirmed[$source], $expired) === [],
            'A reconnect after 24 hours cannot reuse the old association, even during a vAMSYS outage.');
        expect(FlightMatching::correlate([1401 => $airborne],
            [$source => [$key => $planless]], [], $returnAt) === [], 'A planless first match is refused.');

        $next = [1402 => array_replace($booking, ['departure' => 'EDDF', 'arrival' => 'EGLL'])];
        $track['stamp'] = $returnAt;
        $blocked = FlightMatching::previousLegs($confirmed, $next, [$source => [$key => $track]], []);
        expect(isset($blocked[$source]['EXV14C'])
            && FlightMatching::correlate($next, [$source => [$key => $track]], $confirmed, $returnAt, $blocked) === [],
            'The same open connection with the previous flight plan cannot take over a new booking.');
        $track = array_replace($track, ['departure' => 'EDDF', 'arrival' => 'EGLL']);
        $nextFirst = FlightMatching::correlate($next, [$source => [$key => $track]], $confirmed, $returnAt, $blocked);
        $track['stamp'] += 60;
        $nextMatch = FlightMatching::correlate($next, [$source => [$key => $track]], $nextFirst, $returnAt + 60, $blocked);
        expect(!$nextFirst[$source][1402]['ready'] && $nextMatch[$source][1402]['ready']
            && $nextMatch[$source][1402]['next_leg']
            && FlightMatching::previousLegs($confirmed, $next, [$source => [$key => $track]], $nextMatch) === [],
            'An updated plan and a fresh two-sample match release the reused callsign.');
        $dispatch = FlightMatching::dispatchBookings([['bookingId' => 1402, 'booking' => ['callsign' => 'EXV14C3']]],
            $nextMatch[$source]);
        expect($dispatch['EXV14C']['new_booking'] === '1402'
            && FlightMatching::legSession('connection-1', $dispatch['EXV14C']['new_booking']) === 'connection-1:booking:1402',
            'Automatic departure delivery state is isolated by leg even if the network connection does not change.');
    }
    foreach (['EXV EXV14C', 'EXV EXV14C3', 'EXV EXV14C EXV14C3', 'EXV'] as $online) {
        $http = new FakeHttp(['Hoppie ping' => ['ok {' . $online . '}']]);
        $client = new Hoppie($http, 'matching-test-logon', ['EXV']);
        $reason = matchedTelexBlock($client, ['EXV' => 'EXV'], 'EXV', 'EXV14C', 'EXV14C3', true, $report);
        expect(!$errors && ($reason === null) === in_array('EXV14C', explode(' ', $online), true),
            'Prefer the live callsign even when both callsigns are reachable.');
    }
}

function exerciseFlightIdentity(string $directory, Settings $settings, Cache $cache, DeliveryState $delivery): void
{
    $now = time();
    $b = ['callsign' => 'EXV21', 'network' => 'VATSIM', 'departure' => 'EDDH', 'arrival' => 'EDDF',
        'aircraft' => 'A320', 'registration' => 'D-TEST', 'parked' => true, 'position' => [53, 10], 'session' => '21'];
    $t = ['session' => 'session', 'pilot_id' => '11', 'stamp' => $now] + $b;
    $air = ['airborne' => true, 'parked' => false] + $b;
    $run = static fn (array $leg, array $update, array $old = [], int $after = 0, string $key = 'EXV21') =>
        FlightMatching::correlate([21 => $leg], ['vatsim' => [$key => ['stamp' => $now + $after] + $update + $t]], $old, $now + $after);
    $first = $run($b, []);
    expect($first['vatsim'][21]['ready'], 'An exact parked fix is immediately usable.');
    expect($run($b, ['position' => [53.0001, 10]])['vatsim'][21]['ready']
        && $run($b, ['position' => [53 + 11.2 / 111195, 10]])['vatsim'][21]['ready'],
        'Accept a fourth-decimal step and include the exact stand boundary.');
    // Different callsigns force the latitude index lookup. These fixes straddle two old band edges.
    $edge = ['position' => [53.0000999, 10]] + $b;
    $alias = ['position' => [53.0002001, 10]];
    $candidate = $run($edge, $alias, [], 0, 'EXV22');
    expect(!$candidate['vatsim'][21]['ready'] && $run($edge, $alias, $candidate, 60, 'EXV22')['vatsim'][21]['ready'],
        'Find a nearby alias across latitude bands and still require a second observation.');
    foreach ([['position' => [53.000101, 10]], ['position' => [53.0001, 10.0001]],
        ['departure' => 'EDDM'], ['arrival' => 'EDDM']] as $conflict) {
        expect(!$run($b, $conflict), 'Refuse ground conflicts and lateral separation over 11.2 metres.');
    }
    expect(!$run($air, ['parked' => false]), 'First airborne contact requires airborne evidence on both feeds.');
    foreach (['vatsim' => 'EXV21', 'ivao' => 'EXV21:ivao'] as $source => $key) {
        $leg = ['network' => strtoupper($source), 'altitude' => 34000] + $air;
        $fix = ['position' => [53 + 18520 / 111195, 10], 'altitude' => 35000,
            'sample' => ['airborne' => true], 'parked' => false] + $t;
        $observeAir = static fn (int $offset, array $old = [], array $changes = []) =>
            FlightMatching::correlate([21 => $leg], [$source => [$key => $changes + ['stamp' => $now + $offset] + $fix]],
                $old, $now + $offset);
        $one = $observeAir(0);
        $two = $observeAir(60, $one);
        expect(!$one[$source][21]['ready'] && !$two[$source][21]['ready']
            && !$observeAir(120, $one)[$source][21]['ready']
            && !$observeAir(119, $two)[$source][21]['ready']
            && !$observeAir(120, $two, ['stamp' => $now + 60])[$source][21]['ready']
            && $observeAir(120, $two)[$source][21]['ready'],
            "$source: require three distinct airborne fixes over two minutes at the inclusive limits.");
        expect($observeAir(120, $two, ['altitude' => 26000, 'arrival' => 'EDDM'])[$source][21]['ready']
            && $observeAir(120, $two, ['arrival' => 'ZZZZ'])[$source][21]['ready'],
            "$source: altitude and destination do not identify a flight.");
        foreach (['position' => [53.17, 10], 'aircraft' => 'B738', 'departure' => 'EDDM', 'sample' => ['airborne' => true, 'landing_at' => $now]] as $field => $value) {
            expect(!$observeAir(120, $two, [$field => $value]), "$source: reject airborne conflict in $field.");
        }
        expect(!$observeAir(120, $two, ['pilot_id' => '22'])[$source][21]['ready']
            && !$observeAir(120, $two, ['session' => 'other'])[$source][21]['ready'],
            "$source: restart the airborne check if the pilot or session changes.");
        $dual = ['vatsim' => ['EXV21' => $fix], 'ivao' => ['EXV21:ivao' => $fix]];
        $unselected = [21 => ['network' => ''] + $leg];
        expect(array_keys(FlightMatching::correlate([21 => $leg], $dual, [], $now)) === [$source]
            && !FlightMatching::correlate($unselected, $dual, [], $now)
            && !FlightMatching::correlate($unselected, [$source => [$key => $fix]], [], $now, [], ['ivao' => false, 'vatsim' => true])
            && isset(FlightMatching::correlate($unselected, [$source => [$key => $fix]], [], $now)[$source][21]),
            'An explicit network wins. Without one, require all enabled feeds and exactly one candidate.');
    }
    $scheduled = ['phase' => 'Scheduled'] + $b;
    $ground = ['on_ground' => true] + $t;
    $feeds = ['vatsim' => ['EXV21' => $ground], 'ivao' => ['EXV21:ivao' => $ground], 'sayintentions' => ['EXV21' => $ground]];
    expect(FlightMatching::scheduledLinks([21 => ['vamsys' => $scheduled]], $feeds, [], [], $now)
        === [21 => ['vatsim' => 'EXV21']], 'The booking selects VATSIM but SI cannot choose between both networks.');
    $bothNetworks = FlightMatching::correlate([21 => $b], ['ivao' => ['EXV21:ivao' => $t], 'vatsim' => ['EXV21' => $t]], [], $now);
    expect(array_keys($bothNetworks) === ['vatsim'], 'Only the booked network can establish the first link.');
    $ambiguous = FlightMatching::correlate([21 => $b], ['vatsim' => ['EXV21' => $t, 'EXV22' => $t]], [], $now);
    expect(!$ambiguous['vatsim'][21]['ready'], 'Never choose a candidate by nearest distance.');
    $taxi = ['parked' => false, 'on_ground' => true, 'groundspeed' => 6];
    $rolling = $taxi + $b;
    $afterAmbiguity = $run($rolling, $taxi, $ambiguous, 60);
    expect(!$afterAmbiguity['vatsim'][21]['ready'] && $run($rolling, $taxi, $afterAmbiguity, 120)['vatsim'][21]['ready'],
        'An ambiguous parked observation cannot count as the first taxi fix.');
    foreach (['vatsim' => 'EXV21', 'ivao' => 'EXV21:ivao'] as $source => $key) {
        $observe = static function (int $offset, array $old = [], array $leg = [], array $track = []) use ($source, $key, $b, $t, $now, $taxi) {
            $booking = $leg + ['network' => strtoupper($source), 'phase' => 'Taxiing to runway', 'parked' => false] + $b;
            $fix = $track + ['stamp' => $now + $offset, 'position' => [53.000089, 10]] + $taxi + $t;
            return FlightMatching::correlate([21 => $booking], [$source => [$key => $fix]], $old, $now + $offset);
        };
        foreach (['Pushing Back' => 100, 'Taxiing to runway' => 250] as $phase => $limit) {
            $fix = static fn (int $m): array => ['position' => [53 + $m / 111195, 10]];
            expect(isset($observe(0, [], ['phase' => $phase], $fix($limit))[$source][21])
                && !$observe(0, [], ['phase' => $phase], $fix($limit + 1)), "$source: $phase radius.");
        }
        $pending = $observe(0, [], ['phase' => 'Pushing Back']);
        $stop = ['parked' => true, 'groundspeed' => 0, 'sample' => ['off_blocks' => true]];
        expect(!$pending[$source][21]['ready'] && !$observe(59, $pending)[$source][21]['ready']
            && !$observe(60, $pending, [], ['stamp' => $now])[$source][21]['ready']
            && $observe(60, $pending)[$source][21]['ready']
            && $observe(60, $pending, ['groundspeed' => 0], $stop)[$source][21]['ready'],
            "$source: confirm two distinct close ground fixes after a minute, moving or stopped.");
        $returned = ['parked' => true, 'phase' => 'Preflight', 'off_blocks_at' => $now - 120];
        $held = $observe(0, [], $returned, $stop);
        expect(!$held[$source][21]['ready'] && $observe(60, $held, $returned, $stop)[$source][21]['ready'],
            "$source: returning to the stand cannot bypass the second fix.");
        foreach ([['position' => [53.00226, 10]], ['arrival' => 'ZZZZ'], ['arrival' => 'EDDM'], ['departure' => 'EDDM'],
            ['aircraft' => 'B738'], ['aircraft' => null], ['on_ground' => false], ['sample' => ['airborne' => true]], ['sample' => ['landing_at' => $now]]] as $bad) {
            $broken = $observe(60, $pending, [], $bad);
            expect(!$broken && !$observe(120, $broken)[$source][21]['ready'], "$source: a conflict resets the taxi check.");
        }
        expect(!$observe(60, $pending, ['airborne' => true]) && !$observe(60, $pending, ['landed' => true])
            && !$observe(60, $pending, ['callsign' => 'EXV22'])
            && !$observe(60, $pending, [], ['session' => 'new'])[$source][21]['ready']
            && !$observe(60, $pending, [], ['pilot_id' => '22'])[$source][21]['ready']
            && !$observe(60, $pending, ['arrival' => 'EDDM'], ['arrival' => 'EDDM'])[$source][21]['ready'],
            "$source: require the same pre-departure flight, pilot and session.");
    }
    $competing = FlightMatching::correlate([21 => $rolling, 22 => $rolling], ['vatsim' => ['EXV21' => $taxi + $t]], [], $now);
    expect(array_column($competing['vatsim'], 'ready') === [false, false]
        && !$run($rolling, $taxi, $competing, 60)['vatsim'][21]['ready'], 'Competing bookings restart the taxi check.');
    $type = $run($b, ['aircraft' => 'B738']);
    expect(!$type['vatsim'][21]['ready'] && $run($b, ['aircraft' => 'B738'], $type, 60)['vatsim'][21]['ready']
        && !$run($b, ['aircraft' => 'B738'], [], 0, 'EXV22'), 'Require two fixes for one discrepancy and reject two discrepancies.');
    $missing = $run($b, ['departure' => null, 'arrival' => null, 'aircraft' => null]);
    expect($missing['vatsim'][21]['provisional'] && !$missing['vatsim'][21]['ready']
        && !$run($air, ['parked' => false, 'position' => [52, 9]], $missing, 60)
        && !$run($rolling, $taxi, $missing, 60)['vatsim'][21]['ready']
        && !$run($air, ['pilot_id' => '22'], $missing, 60), 'A planless preview supplies no evidence after filing.');
    $mixed = $run($b, ['position' => [53.00135, 10], 'aircraft' => 'A20N'] + $taxi);
    expect(!$mixed['vatsim'][21]['ready']
        && $run($b, ['position' => [53.00135, 10], 'aircraft' => 'A20N'] + $taxi, $mixed, 60)['vatsim'][21]['ready'],
        'Taxi on one side permits 150 m and compatible variants after two observations.');
    $away = $first;
    foreach ([60, 120, 180] as $at) {
        $away = $run($air, ['position' => [54, 10], 'sample' => ['airborne' => true]], $away, $at);
        expect($away['vatsim'][21]['ready'] && !empty($away['vatsim'][21]['drift']['warning']) === ($at === 180),
            'A drift warning never revokes confirmation.');
    }
    expect(empty($run($air, ['sample' => ['airborne' => true]], $away, 240)['vatsim'][21]['drift']['warning']),
        'Clear drift after a fresh nearby observation.');
    $rename = $run($air, ['session' => 'new'], $first, 60, 'EXV22');
    expect($rename['vatsim'][21]['former'] === 'EXV21' && $rename['vatsim'][21]['ready'], 'Follow a known CID across a callsign change.');
    $change = $run($air, ['arrival' => 'EDDM'], $first, 60);
    $repeat = $run($air, ['arrival' => 'EDDM'], $change, 60);
    $confirmed = $run($air, ['arrival' => 'EDDM'], $repeat, 120);
    $pending = $run($air, ['arrival' => 'ZZZZ'], $confirmed, 180);
    $back = $run($air, [], $pending, 240);
    $restored = $run($air, [], $back, 300);
    expect($change['vatsim'][21]['pending'] && $repeat['vatsim'][21]['pending']
        && !$confirmed['vatsim'][21]['pending'] && $pending['vatsim'][21]['destination'] === 'EDDM'
        && $pending['vatsim'][21]['pending'] && $back['vatsim'][21]['pending']
        && $restored['vatsim'][21]['destination'] === 'EDDF' && !$restored['vatsim'][21]['pending'],
        'Confirm a diversion and a return only on distinct updates. Preserve the last confirmed destination through ZZZZ.');
    $siReport = ['arrival' => 'EDDM', 'stamp' => $now];
    $siOnce = FlightDestination::observe([], $siReport, null);
    $siAgain = FlightDestination::observe($siOnce, $siReport, null);
    $siReport['stamp'] += 60;
    $siConfirmed = FlightDestination::observe($siAgain, $siReport, null) + ['ready' => true];
    $atc = ['ready' => true, 'confirmed' => true, 'destination' => 'EDDF', 'pending' => false];
    $outage = ['confirmed' => true, 'destination' => 'EDDK', 'ready' => false];
    expect(!isset($siAgain['destination']) && $siConfirmed['destination'] === 'EDDM'
        && FlightDestination::select($air, [], null, $siConfirmed) === ['EDDM', false]
        && FlightDestination::select($air, $atc, 'EDDF', $siConfirmed) === ['EDDF', false]
        && FlightDestination::select($air, $atc, 'ZZZZ', $siConfirmed) === ['EDDM', false]
        && FlightDestination::select($air, $outage, null, $siConfirmed) === ['EDDK', false]
        && FlightDestination::select($air, $outage + ['absent' => $now], null, $siConfirmed) === ['EDDM', false],
        'ATC outranks SI, except for ZZZZ or verified absence. Outages preserve the confirmed destination.');
    $switch = static fn ($prior, $delta, $ok) => FlightMatching::correlate([21 => $air],
        ['vatsim' => [], 'ivao' => ['EXV21:ivao' => ['stamp' => $now + $delta] + $t]],
        $prior, $now + $delta, [], ['vatsim' => $ok, 'ivao' => true]);
    $hold = $switch($first, 60, true);
    expect(empty($switch($hold, 179, true)['ivao']) && empty($switch($switch($hold, 120, false), 180, true)['ivao'])
        && $switch($hold, 180, true)['ivao'][21]['ready'], 'Require 120 seconds of observed absence. An outage resets the clock.');
    $crew = [21 => $b, 22 => ['session' => '22', 'callsign' => 'EXV22', 'altitude' => 999, 'position' => [53.0001, 10]] + $b];
    $stoppedCrew = $crew;
    $stoppedCrew[21]['off_blocks_at'] = $now - 60;
    expect(!FlightMatching::crews($stoppedCrew, [], $now), 'Do not form a new shared cockpit at a taxi stop.');
    $initial = FlightMatching::crews($crew, [], $now);
    expect(count($crew) === 2, 'One observation cannot confirm a crew.');
    FlightMatching::crews($crew, $initial, $now + 60);
    expect(count($crew) === 1 && $crew[21]['crew']['session'] === '22', 'Combine two parked crew bookings irrespective of altitude.');
    $shared = ['crew' => $crew[21]['crew']] + $air;
    expect($run($shared, ['pilot_id' => '22'], $first, 60)['vatsim'][21]['ready']
        && !$run($shared, ['pilot_id' => '22', 'position' => [54, 10]], $first, 60)['vatsim'][21]['ready']
        && !$run($air, ['pilot_id' => '22'], $first, 60)['vatsim'][21]['ready'], 'Only a nearby confirmed crew can hand over.');
    foreach (['A21N' => 'A321', 'A20N' => 'A320', 'A19N' => 'A319', 'B38M' => 'B738', 'B39M' => 'B739'] as $type => $variant) {
        $leg = ['aircraft' => $type] + $air;
        $pair = static fn (int $delta, array $old = [], array $changes = []) => FlightMatching::trackers([21 => $leg],
            ['sayintentions' => ['EXV21' => $changes + ['stamp' => $now + $delta, 'aircraft' => $variant, 'parked' => false,
                'sample' => ['airborne' => true]] + $t]],
            [], $old, $now + $delta);
        $seen = $pair(0);
        $second = $pair(60, $seen);
        expect(!$seen[21]['ready'] && !$second[21]['ready'] && $pair(120, $second)[21]['ready']
            && !$pair(60, $seen, ['position' => [54, 10]]) && $pair(120, $second, ['registration' => 'D-OTHER'])[21]['ready']
            && !$pair(60, $seen, ['aircraft' => 'A333']),
            "$type and $variant can join on SI in flight with three compatible observations.");
        $diverting = $pair(60, $seen, ['arrival' => 'EDDM']);
        $diverted = $pair(120, $diverting, ['arrival' => 'EDDM']);
        expect(!$diverting[21]['ready'] && $diverting[21]['candidate'] === 'EDDM'
            && $diverted[21]['ready'] && $diverted[21]['destination'] === 'EDDM',
            'A new airborne destination needs two SI reports and does not reset flight confirmation.');
        expect(FlightMatching::canPreviewScheduled(['aircraft' => $variant] + $b,
            ['aircraft' => $type, 'on_ground' => true, 'registration' => 'D-OTHER'] + $t, $now, 'sayintentions')
            && (new Flight(['vamsys' => $leg, 'sayintentions' => ['aircraft' => $variant]]))->designator() === $type,
            'Allow the reverse pair on SI previews and preserve the booked type.');
    }
    $tracker = static fn ($old, $delta, $fields = []) => FlightMatching::trackers([21 => $air],
        ['sayintentions' => ['EXV21' => ['stamp' => $now + $delta, 'parked' => false] + $fields + ['sample' => ['airborne' => true]] + $t]], [], $old, $now + $delta);
    $start = $tracker([], 0);
    $joined = $tracker($tracker($start, 60), 120);
    expect(!$start[21]['ready'] && !$tracker($start, 59)[21]['ready'] && $joined[21]['ready']
        && !$tracker($joined, 120, ['session' => 'new'])[21]['ready']
        && $tracker($joined, 120, ['registration' => 'D-OTHER'])[21]['ready']
        && !$tracker($start, 60, ['position' => [54, 10]]), 'Require three compatible SI observations in flight.');
    $atc = ['vatsim' => ['EXV21' => $t], 'sayintentions' => ['EXV21' => $t]];
    expect(array_column(FlightMatching::trackers([], $atc, [], [], $now), 'ready') === [true]
        && !FlightMatching::trackers([], ['ivao' => ['EXV21:ivao' => $t]] + $atc, [], [], $now),
        'SI may join standalone ATC but cannot choose between two networks.');
    $viaAtc = static function (int $offset, array $prior) use ($t, $air, $now): array {
        $live = ['stamp' => $now + $offset, 'sample' => ['airborne' => true], 'parked' => false] + $t;
        return FlightMatching::trackers([21 => $air], [
            'vatsim' => ['EXV21' => ['position' => [53.09, 10]] + $live],
            'sayintentions' => ['EXV21' => ['position' => [53.20, 10], 'arrival' => 'EDDM'] + $live]],
            ['vatsim' => [21 => ['ready' => true, 'key' => 'EXV21', 'session' => 'session']]], $prior, $now + $offset);
    };
    expect($viaAtc(120, $viaAtc(60, $viaAtc(0, [])))[21]['ready'],
        'A consistent nearby ATC reference can confirm SI beyond 10 NM from Pegasus.');
    $partial = ['arrival' => null, 'sample' => ['airborne' => true], 'registration' => null];
    $seen = $tracker([], 0, $partial);
    expect(empty($seen[21]['ready']) && !$tracker($seen, 59, $partial)[21]['ready']
        && !$tracker($seen, 120, $partial)[21]['ready'], 'Two fixes cannot confirm an airborne planless tracker.');
    foreach (['departure' => 'EDDM', 'aircraft' => 'A333', 'position' => [53.17, 10],
        'session' => '', 'sample' => ['airborne' => false]] as $field => $value) {
        expect(!$tracker($seen, 60, [$field => $value] + $partial), "Reject conflicting or insufficient SI evidence: $field.");
    }
    $confirmed = $tracker($tracker($seen, 60, $partial), 120, $partial);
    expect($confirmed[21]['ready'], 'Three fixes can confirm an airborne planless tracker.');
    expect(!$tracker($confirmed, 120, ['session' => 'different'] + $partial)[21]['ready']
        && $tracker($confirmed, 120, ['registration' => 'D-OTHER'] + $partial)[21]['ready']
        && !$tracker($confirmed, 120, ['departure' => 'EDDM'] + $partial),
        'A changed SI session requires fresh evidence and contradictions overrule an existing link.');
    foreach ([null, 'EDDF'] as $arrival) {
        $inFlight = ['arrival' => $arrival, 'sample' => ['airborne' => true]];
        $nearby = $tracker([], 0, ['position' => [53.16, 10]] + $inFlight);
        $second = $tracker($nearby, 60, ['position' => [53.16, 10]] + $inFlight);
        expect(!$second[21]['ready'] && $tracker($second, 120, ['position' => [53.16, 10]] + $inFlight)[21]['ready']
            && !$tracker($nearby, 60, ['position' => [53.17, 10]] + $inFlight), 'Require all three airborne fixes within 10 NM.');
        foreach (['Pushing Back' => 100, 'Pushback' => 100, 'Taxiing to runway' => 250] as $phase => $limit) {
            $taxi = static fn (int $offset, array $old, int $metres) => FlightMatching::trackers(
                [21 => ['phase' => $phase, 'parked' => false, 'airborne' => false] + $b],
                ['sayintentions' => ['EXV21' => ['arrival' => $arrival, 'parked' => false, 'on_ground' => true, 'position' => [53 + $metres / 111195, 10],
                    'stamp' => $now + $offset, 'sample' => ['airborne' => false]] + $t]], [], $old, $now + $offset);
            $firstTaxi = $taxi(0, [], $limit - 1);
            expect(!$firstTaxi[21]['ready'] && !$taxi(59, $firstTaxi, $limit - 1)[21]['ready']
                && $taxi(60, $firstTaxi, $limit - 1)[21]['ready'] && !$taxi(60, $firstTaxi, $limit + 1)
                && !$taxi(0, [], $limit + 1), "$phase requires two SI observations within $limit metres.");
        }
    }
    foreach (['vatsim', 'ivao'] as $source) {
        $rolling = ['parked' => false, 'on_ground' => true, 'sample' => ['airborne' => false, 'phase' => 'Taxiing to runway']];
        $observe = static fn (int $offset, array $old) => FlightMatching::trackers([], [
            $source => ['EXV21' => ['stamp' => $now + $offset] + $rolling + $t],
            'sayintentions' => ['EXV21' => ['stamp' => $now + $offset, 'position' => [53.002, 10]] + $rolling + $t],
        ], [], $old, $now + $offset);
        $seen = $observe(0, []);
        expect(array_column($seen, 'ready') === [false] && array_column($observe(60, $seen), 'ready') === [true],
            "SI can join a standalone $source flight after two taxi observations.");
    }
    $stopped = static fn (int $delta, array $old, bool $moved, string $session) => FlightMatching::trackers(
        [21 => ['sample' => ['off_blocks' => $moved]] + $b],
        ['sayintentions' => ['EXV21' => ['stamp' => $now + $delta, 'session' => $session,
            'sample' => ['off_blocks' => $moved]] + $t]], [], $old, $now + $delta);
    $hold = $stopped(0, [], true, 'a');
    $stand = $stopped(0, [], false, 'a');
    $restart = $stopped(60, $stand, false, 'b');
    expect(!$hold[21]['ready'] && $stopped(60, $hold, true, 'a')[21]['ready'] && $stand[21]['ready']
        && !$restart[21]['ready'] && $stopped(120, $restart, false, 'b')[21]['ready'],
        'Only the initial parked session can match immediately.');
    $planless = ['sayintentions' => ['EXV21' => ['arrival' => null, 'registration' => 'D-OTHER'] + $t]];
    expect(array_column(FlightMatching::trackers([], $planless + $atc, [], [], $now), 'ready') === [true]
        && !FlightMatching::trackers([21 => $b, 22 => $b], $planless, [], [], $now)
        && !FlightMatching::trackers([], $planless + ['ivao' => ['EXV21:ivao' => $t]] + $atc, [], [], $now),
        'A planless SI session can join standalone ATC but cannot choose between bookings or networks.');
    $parkedSi = static fn (float $metres) => FlightMatching::trackers([21 => $b], ['sayintentions' => ['EXV21' =>
        ['arrival' => null, 'position' => [53 + $metres / 111195, 10]] + $t]], [], [], $now);
    expect($parkedSi(25)[21]['ready'] && !$parkedSi(25.01),
        'Only SI can match at 25 metres. Keep more distant parked trackers separate.');
    expect($delivery->reserveArrival('9021', 'EDDF'), 'Reserve the original arrival.');
    $delivery->finishArrival('9021', true, 'EDDF');
    expect(!$delivery->reserveArrival('9021', 'EDDF') && $delivery->reserveArrival('9021', 'EDDM')
        && !$delivery->reserveArrival('9021', 'EDDF'), 'Only a changed destination can rearm a successful arrival.');
    $delivery->finishArrival('9021', false, 'EDDM');
    expect($delivery->arrivalStatus('9021', 'EDDF') === 'sent' && $delivery->reserveArrival('9021', 'EDDM'),
        'A rejected send preserves the last successful destination.');
    $delivery->finishArrival('9021', true, 'EDDM');
    expect($delivery->reserveArrival('9021', 'EDDF'), 'A return to the original destination can be announced again.');
    $delivery->finishArrival('9021', true, 'EDDF');

    $http = new FakeHttp(['Hoppie ping' => ['ok {EXV EXV21}', 'ok {EXV EXV21 EXV22}'], 'Hoppie telex' => ['ok']]);
    $client = new Hoppie($http, 'alias-fixture', ['EXV'], $cache);
    $worker = new OpsWorker(new OpsLog($directory), $client, new Vatsim($http, $cache), ['EXV' => 'EXV'],
        static fn (string $message) => throw new RuntimeException($message));
    $client->refreshPresence('EXV', ['EXV21' => 'EXV', 'EXV22' => 'EXV']);
    $rows = ['EXV22' => ['vamsys' => $b, 'vatsim' => ['callsign' => 'EXV22']]];
    $settings->setAutomaticAcars(true);
    $settings->setFleetFilter(false);
    expect($worker->recipients($rename['vatsim'], $rows, $cache, $settings, $now)[0][21]['recipient'] === 'EXV21',
        'Use the unoccupied old alias if only it is online.');
    $rows['EXV21'] = ['vatsim' => ['callsign' => 'EXV21']];
    foreach ([0, 60, 120, 180] as $delta) {
        expect(!$worker->recipients($rename['vatsim'], $rows, $cache, $settings, $now + $delta)[0][21]['ready'],
            'A conflicting old alias blocks normal automatic messages.');
        expect(count($http->calls) === ($delta < 120 ? 1 : 2), 'Send one neutral notice after two minutes.');
    }
    $notice = json_encode($http->calls[1]);
    expect(str_contains($notice, 'SYSINFO') && str_contains($notice, 'MISMATCH') && str_contains($notice, 'END'),
        'Use the shared SYSINFO framing.');
    $client->refreshPresence('EXV', ['EXV21' => 'EXV', 'EXV22' => 'EXV']);
    [$both] = $worker->recipients($rename['vatsim'], $rows, $cache, $settings, $now + 240);
    expect($both[21]['ready'] && !isset($both[21]['recipient']), 'Both reachable means ATC wins.');
}

function resetWeatherFixture(Cache $cache, string ...$stations): void
{
    foreach ($stations as $station) {
        $cache->expire('wx:metar:' . $station);
        $cache->expire('wx:metar:' . $station . ':retry');
    }
}

function exerciseBriefingWeather(Cache $cache): void
{
    $key = 'wx:metar:LOWW';
    $raw = 'LOWW 151420Z 28005KT CAVOK 11/05 Q1018';
    $new = 'LOWW 151450Z 28010KT CAVOK 12/05 Q1018';
    $http = new FakeHttp(['VATSIM METAR' => [$raw, $new, new ApiFailure('Outage', 503), 'LOWW 151520Z NIL']]);
    $worker = new Vatsim($http, $cache);
    $web = new Vatsim($http, $cache);
    expect($worker->metar('LOWW') === $raw && $web->briefingMetar('LOWW')['text'] === $raw
        && count($http->calls) === 1, 'Reuse a report across TELEX and FLT INFO.');
    $cache->expire($key . ':retry');
    $cache->store($key, ['text' => $raw, 'received' => time() - 290], 1800);
    expect($web->briefingMetar('LOWW')['text'] === $raw, 'Reuse a METAR for five minutes.');
    $cache->store($key, ['text' => $raw, 'received' => time() - 300], 1800);
    expect($web->briefingMetar('LOWW')['text'] === $new && $worker->metar('LOWW') === $new
        && count($http->calls) === 2, 'The next request at five minutes refreshes the report once.');
    $cache->store($key, ['text' => $new, 'received' => time() - 1500], 300);
    $cache->expire($key . ':retry');
    $cached = $web->briefingMetar('LOWW');
    expect($cached['fallback'] && $cached['text'] === $new && $worker->metar('LOWW') === $new
        && $cache->cached($key)['received'] === $cached['received'] && count($http->calls) === 3,
        'A failed refresh starts a cooldown without extending the report lifetime.');
    $cache->store($key, ['text' => $new, 'received' => time() - 1800], 300);
    $cache->expire($key . ':retry');
    foreach ([$web, $worker] as $client) {
        try {
            $client->metar('LOWW');
            throw new RuntimeException('An expired fallback must be unavailable.');
        } catch (ApiFailure) {
            expect(count($http->calls) === 4, 'Reject NIL at 30 minutes and throttle subsequent requests.');
        }
    }
    $http = new FakeHttp(['VATSIM METAR' => [new ApiFailure('Offline', 503), $raw]]);
    resetWeatherFixture($cache, 'LOWW');
    for ($attempt = 0; $attempt < 2; ++$attempt) {
        try {
            (new Vatsim($http, $cache))->briefingMetar('LOWW');
            throw new RuntimeException('A failed first attempt has no fallback.');
        } catch (ApiFailure) {
            expect(count($http->calls) === 1, 'The first failed request also reserves five minutes.');
        }
    }
    $cache->expire($key . ':retry');
    expect((new Vatsim($http, $cache))->metar('LOWW') === $raw, 'Retry on demand once the cooldown expires.');
    $info = renderFlightInfo('EXV11', ['vamsys' => ['departure' => '', 'arrival' => 'ZZZZ']], ['vamsys' => true], null, null, time(), false);
    expect(substr_count($info, '>WX UNAVAIL</p>') === 2 && !str_contains($info, 'data-metar='),
        'Empty and ZZZZ stations never trigger a request.');
}


function exerciseFlightModel(): void
{
    $leg = ['callsign' => 'EXV10', 'session' => '101', 'network' => 'VATSIM', 'aircraft' => 'A320',
        'departure' => 'EGLL', 'arrival' => 'EDDF', 'phase' => 'Descending', 'airborne' => true, 'taxi_in' => 8, 'eta' => '1600Z'];
    $stale = ['callsign' => 'EXV11', 'departure' => 'LFPG', 'arrival' => 'EDDM', 'aircraft' => 'B738',
        'has_flight_plan' => true, 'sample' => ['phase' => 'Climbing']];
    $row = ['vamsys' => $leg, 'vatsim' => $stale];
    $board = ['flights' => ['EXV11' => $row], 'sources' => ['vamsys' => true, 'vatsim' => false], 'updated' => time()];
    $list = activeFlightRows($board, 'status', 'asc')[0];
    $public = PublicFlights::response($board, ['EXV' => 'EXV'], false)['flights'][0];
    $row['vamsys']['connections'] = ['options' => []];
    $info = renderFlightInfo('EXV11', $row, $board['sources'], null, null, time(), false);
    expect(str_contains($info, 'data-metar="EGLL"') && str_contains($info, 'data-metar="EDDF"')
        && strpos($info, 'WX origin') < strpos($info, 'WX destination')
        && strpos($info, 'WX destination') < strpos($info, '<h3>Flight plan</h3>'),
        'Render weather placeholders for the current route in origin-first order.');
    expect($list['origin'] === 'EGLL' && $list['destination'] === 'EDDF' && $list['designator'] === 'A320'
        && $public['arrival'] === $list['destination'] && $public['phase'] === $list['actual']
        && str_contains($info, 'EDDF') && !str_contains($info, 'EDDM'), 'All views ignore stale ATC data.');
    $row['vatsim']['remarks'] = 'TEST';
    $info = renderFlightInfo('EXV11', $row, ['vamsys' => true, 'vatsim' => true], null, null, time(), false);
    expect(strpos($info, '<h3>Remarks</h3>') !== false
        && strpos($info, '<h3>Remarks</h3>') < strpos($info, '<h3>Connecting flights</h3>'),
        'Show connections below the flight plan remarks.');
    $leg['original_arrival'] = 'EDDM';
    $leg['distance'] = 85;
    $leg['crew'] = ['session' => '102', 'callsign' => 'EXV12'];
    $row = ['vamsys' => $leg, 'vatsim' => ['arrival' => 'ZZZZ', 'departure' => 'EGLL'] + $stale];
    $model = new Flight($row);
    $map = [['bookingId' => 102], ['bookingId' => 101, 'booking' => ['network' => 'IVAO'],
        'arrivalAirport' => ['icao' => 'EDDM'], 'progress' => ['sta' => '1600Z', 'eta' => '1610Z']]];
    $original = $map;
    $actual = Flight::operationalMap($map, [$row]);
    $briefing = $model->briefing($map);
    expect(count($actual) === 1 && $briefing['booking'] === ($actual[1] + ['aircraft' => ['code' => 'A320', 'registration' => null]]) && $briefing['arrival'] === 'EDDF'
        && $actual[1]['arrivalAirport']['icao'] === 'EDDF' && $actual[1]['booking']['network'] === 'VATSIM'
        && $actual[1]['progress'] === ['distanceRemaining' => 85]
        && Flight::operationalMap($map, []) === $original,
        'Shared crew, revised network and diversion are identical in pilot and worker data. Keep inputs intact.');

    $board['sources']['vatsim'] = true;
    $board['flights']['EXV11'] = $row;
    $board['sources']['ivao'] = true;
    $board['flights']['EXV10:ivao'] = ['ivao' => ['callsign' => 'EXV10']];
    $decisions = [101 => ['live' => 'EXV11', 'hoppie_callsign' => 'EXV10']];
    $requests = RecipientResolver::requestBoard($board, 'vatsim', $decisions);
    expect(RecipientResolver::inbound($requests, Hoppie::VATSIM, 'EXV10')['live'] === 'EXV11'
        && RecipientResolver::inbound($requests, Hoppie::IVAO, 'EXV10')['live'] === 'EXV10'
        && RecipientResolver::address('EXV11', $board['flights']['EXV11']) === 'EXV11',
        'Resolve the alias only on the correct network and leave the shared snapshot unchanged.');
    $staleBoard = $requests;
    $staleBoard['sources']['vatsim'] = false;
    expect(RecipientResolver::inbound($staleBoard, Hoppie::VATSIM, 'EXV10') === false
        && RecipientResolver::inbound($requests, Hoppie::VATSIM, 'EXV11') === false
        && RecipientResolver::inbound($requests, Hoppie::VATSIM, 'EXV99') === null,
        'Only unknown callsigns may fall back to a standalone plan. Block stale and unselected aliases.');
    $requests['flights']['EXV10:vatsim'] = ['vatsim' => ['callsign' => 'EXV10']];
    expect(RecipientResolver::inbound($requests, Hoppie::VATSIM, 'EXV10') === false
        && str_contains(Connections::reply('EXV', 'EXV10', Hoppie::VATSIM, $requests), 'CHECK ACTIVE FLIGHT'),
        'A duplicate address must not resolve by iteration order.');
    $leg['session'] = '103';
    $other = ['vamsys' => $leg, 'vatsim' => ['callsign' => 'EXV13']];
    RecipientResolver::apply($other, $decisions);
    expect(!isset($other['vamsys']['hoppie_callsign']), 'Do not apply a previous leg’s alias to a new booking.');
}

function exerciseActiveFlightSorting(): void
{
    $routes = ['EXV' => 'EXVOPS'];
    $snapshot = ['sources' => ['vamsys' => true], 'updated' => time(), 'flights' => [
        'EXV2' => ['vamsys' => ['phase' => 'Arrived', 'landed' => true, 'ata' => '1200Z', 'name' => 'Zed Pilot',
            'departure' => 'EDDF', 'arrival' => 'EGLL']],
        'EXV10' => ['vamsys' => ['phase' => 'Preflight', 'eobt' => '1500Z', 'name' => 'Ben Pilot',
            'departure' => 'EDDH', 'arrival' => 'EDDF']],
        'EXV7' => ['vamsys' => ['phase' => 'Scheduled', 'eobt' => '1600Z', 'name' => 'Ada Pilot',
            'departure' => 'EDDM', 'arrival' => 'EDDH']],
        'EXV20' => ['vamsys' => ['phase' => 'Preflight', 'eobt' => '0900Z', 'name' => 'Carl Pilot',
            'departure' => 'EDDK', 'arrival' => 'EDDM']],
        'EXV4' => ['vamsys' => ['phase' => 'Cruising', 'cruise_count' => 3, 'airborne' => true, 'taxi_in' => 8, 'eta' => '0715Z', 'name' => 'Eve Pilot',
            'departure' => 'EDLW', 'arrival' => 'EDDK']],
        'EXV1' => ['vamsys' => []],
    ]];
    $timeline = ['EXV7', 'EXV20', 'EXV10', 'EXV4', 'EXV2', 'EXV1'];
    expect(array_column(activeFlightRows($snapshot, 'status', 'asc'), 'callsign') === $timeline
        && array_column(PublicFlights::response($snapshot, $routes, false)['flights'], 'callsign') === $timeline,
        'OPS and the widget share phase ordering, using ascending Time for equal phases and placing unknowns last.');
    foreach ([
        ['status', 'desc', ['EXV2', 'EXV4', 'EXV20', 'EXV10', 'EXV7', 'EXV1']],
        ['callsign', 'asc', ['EXV1', 'EXV2', 'EXV4', 'EXV7', 'EXV10', 'EXV20']],
        ['pilot', 'asc', ['EXV7', 'EXV10', 'EXV20', 'EXV4', 'EXV2', 'EXV1']],
        ['origin', 'asc', ['EXV2', 'EXV10', 'EXV20', 'EXV7', 'EXV4', 'EXV1']],
        ['destination', 'asc', ['EXV10', 'EXV7', 'EXV4', 'EXV20', 'EXV2', 'EXV1']],
    ] as [$column, $direction, $expected]) {
        expect(array_column(activeFlightRows($snapshot, $column, $direction), 'callsign') === $expected,
            "Sort OPS flights by {$column} {$direction}.");
    }
    $previous = $_GET;
    try {
        $_GET = ['flight_sort' => 'time', 'flight_order' => 'desc'];
        expect(activeFlightSort() === ['status', 'asc'] && flightListQuery() === [],
            'Legacy time links return to default status ordering.');
        $_GET = ['flight_sort' => 'pilot', 'flight_order' => 'desc', 'flight_page' => '2', 'message_page' => '3'];
        $html = activeFlightsPanel($snapshot, $routes, [], fixtureConfig(), false, 2);
        expect(str_contains($html, '>Company flights</h2>') && str_contains($html, 'aria-sort="descending"')
            && str_contains($html, 'class="mobile-sort"') && str_contains($html, 'flight_sort=pilot&amp;flight_order=asc')
            && !str_contains($html, 'data-sort-link="time"') && str_contains($html, 'data-sort-link="destination"')
            && str_contains($html, '>ARR<svg') && !str_contains($html, '>UTC<svg') && str_contains($html, '<th scope="col">Time</th>')
            && !str_contains($html, 'message_page='),
            'Render the selected sort in Company flights independently of ACARS query parameters.');
        expect(str_contains($html, 'name="flight_page"') && str_contains($html, 'value="2" selected')
            && str_contains($html, 'data-flight-info="EXV20"') && str_contains($html, 'data-flight-info="EXV10"')
            && !str_contains($html, 'data-flight-info="EXV4"'),
            'Paginate the fully sorted flight list using the requested size and keep the selected page.');
        expect(str_contains($html, 'flight_sort=pilot&amp;flight_order=desc&amp;flight_page=1#active-flights" data-page-step="previous"')
            && str_contains($html, 'flight_sort=pilot&amp;flight_order=desc&amp;flight_page=3#active-flights" data-page-step="next"'),
            'Both flight page arrows keep the current sort and the flight section anchor.');
        $html = activeFlightsPanel($snapshot, $routes, [], fixtureConfig(), false, 20);
        expect(str_contains($html, 'name="flight_page"')
            && !str_contains($html, 'class="button page-arrow"')
            && str_contains($html, 'aria-label="Flight page (1 of 1)" disabled><option value="1" selected>Page 1 of 1</option>'),
            'Keep the flight page selector visible and disabled when all results fit on one page.');
    } finally {
        $_GET = $previous;
    }
}

function exerciseDepartureExpiry(OpsLog $log): void
{
    $std = time() - 1800;
    $key = OpsLog::DEPARTURE_KEY_PREFIX . 'expiry-std';
    $fallbackKey = OpsLog::DEPARTURE_KEY_PREFIX . 'expiry-no-std';
    $log->deferAutomatic($key, 'EXV', 'EXV8710', 'automatic_out', 'DEPINFO', 'Callsign offline.', departureStd: $std);
    $log->deferAutomatic($fallbackKey, 'EXV', 'EXV8711', 'automatic_out', 'DEPINFO', 'Callsign offline.');
    $deadline = $std + OpsLog::DEPARTURE_WAIT_SECONDS;
    $log->expireAutomatic($deadline - 1);
    expect($log->deferredAutomatic($key)['status'] === 'pending',
        'Stay pending until exactly two hours past STD even without a new position report.');
    $log->expireAutomatic($deadline);
    $expired = $log->deferredAutomatic($key);
    expect($expired['status'] === 'expired' && str_contains($expired['error'], 'two hours after the scheduled departure'),
        'Expire at the STD deadline and record a readable reason.');
    ob_start();
    renderMessageRows([$expired]);
    $html = ob_get_clean();
    expect(str_contains($html, 'title="OPS stopped retrying DEPINFO two hours after the scheduled departure')
        && str_contains($html, '>Expired</span>') && $expired['changed_at'] === $deadline
        && str_contains($html, 'title="Last change (UTC)" datetime="' . gmdate('c', $expired['changed_at']) . '"'),
        'Show the expiry reason and timestamp.');
    $filter = ['callsign' => 'EXV8710', 'from' => $deadline, 'to' => $deadline + 1];
    expect($log->countMessages($filter) === 1 && $log->latest($filter)[0]['id'] === $expired['id'],
        'Date filters and the displayed expiry use the same time.');
    $fallback = $log->deferredAutomatic($fallbackKey);
    expect($fallback['status'] === 'pending', 'An unknown STD uses the later queue-based deadline.');
    $log->expireAutomatic($fallback['stamp'] + OpsLog::DEPARTURE_WAIT_SECONDS);
    $fallback = $log->deferredAutomatic($fallbackKey);
    expect($fallback['status'] === 'expired' && str_contains($fallback['error'], 'no scheduled departure time'),
        'Expire abandoned DEPINFO without an STD and explain the fallback.');
}

function exerciseMessageSorting(OpsLog $log): void
{
    $first = $log->record('EXV', 'EXVSORTA', 'manual_out', 'FIRST', 'sent');
    $third = $log->record('EXV', 'EXVSORTC', 'manual_in', 'THIRD', 'received');
    $middle = $log->record('EXV', 'EXVSORTB', 'manual_out', 'MIDDLE', 'sent');
    $recent = $log->record('EXV', 'EXVSORTB', 'manual_in', 'RECENT', 'received');
    $filters = ['callsign' => 'EXVSORT', 'sort' => 'callsign', 'order' => 'asc'];
    expect(array_column($log->latest($filters, 'actor', 2), 'id') === [$first, $recent]
        && array_column($log->latest($filters, 'actor', 2, 2), 'id') === [$middle, $third],
        'Sort both incoming and outgoing messages by their callsign across pages, newest first within a callsign.');
    $filters['order'] = 'desc';
    expect(array_column($log->latest($filters, 'actor', 2), 'id') === [$third, $recent],
        'Reverse the callsign sort without changing the order within each callsign.');
}

function exerciseReleaseUpdates(Cache $cache): void
{
    $http = new FakeHttp(['GitHub releases' => [['tag_name' => 'v1.0.0-1', 'draft' => false, 'prerelease' => false]]]);
    $updates = new ReleaseUpdates($cache);
    $updates->refresh($http);
    expect($updates->available('v1.0.0', 'admin-a') === 'v1.0.0-1'
        && $updates->available('v1.0.1', 'admin-b') === null, 'Compare hotfix and dot release versions in the correct order.');
    $updates->snooze('v1.0.0', 'admin-a', 'v1.0.0-1');
    expect($updates->available('v1.0.0', 'admin-a') === null
        && $updates->available('v1.0.0', 'admin-b') === 'v1.0.0-1', 'Only the current admin snoozes the current release.');
    $cache->store('ops-latest-release', ['tag' => 'v1.0.1'], 3600);
    expect($updates->available('v1.0.0', 'admin-a') === 'v1.0.1', 'A new release ignores a previous release snooze.');
    expect($updates->available('v1.0.2a', 'admin-a') === null, 'Do not offer an older stable release on an alpha build.');
    $cache->store('ops-latest-release', ['tag' => 'v1.0.2'], 3600);
    expect($updates->available('v1.0.2a', 'admin-a') === 'v1.0.2', 'Offer the stable release after its alpha build.');
}

function exerciseBookingBoard(Cache $cache): void
{
    $now = time();
    $booking = ['id' => 8701, 'callsign' => 'EXV8701', 'departure_id' => 6101, 'arrival_id' => 6102,
        'fleet_id' => 6103, 'pilot_id' => 6104, 'departure_time' => gmdate('c', $now - 14400), 'network' => 'VATSIM'];
    $responses = [
        'vAMSYS OAuth' => [['access_token' => 'booking-board-token', 'expires_in' => 600]],
        'vAMSYS current bookings' => [
            ['data' => [$booking], 'meta' => ['next_cursor' => 'next']],
            ['data' => [['id' => 8702, 'callsign' => 'OTHER123']]],
            ['data' => []],
        ],
        'vAMSYS booking references' => array_map(static fn (array $ref): array => ['data' => $ref],
            [['icao' => 'EDLW'], ['icao' => 'EDDF'], ['code' => 'A319']]),
        'vAMSYS Operations pilot' => [['data' => ['id' => 6104, 'name' => 'Example Pilot', 'username' => 'EXV1234']]],
    ];
    $http = new FakeHttp($responses);
    $report = static fn (string $message) => throw new RuntimeException($message);
    $vamsys = new Vamsys($http, $cache, 'booking-board-fixture', 'fixture-secret', '');
    $board = new ActiveFlights($cache);
    $vatsim = new Vatsim($http, $cache, enabled: false);
    $key = 'EXV8701:booking-8701';
    $board->publish([], $vamsys, $vatsim, ['EXV'], $report, 10, 8, now: $now, includeBookings: true);
    $snapshot = $board->snapshot(now: $now, includeBookings: true);
    $scheduled = $snapshot['flights'][$key]['vamsys'];
    $config = fixtureConfig();
    $routes = ['EXV' => 'EXVOPS'];
    $hoppie = new Hoppie(new FakeHttp(['Hoppie ping' => ['ok {EXVOPS EXV8701}', 'ok {EXVOPS}', 'ok {EXVOPS EXV8701}']]),
        'booking-board-fixture', ['EXVOPS'], $cache);
    $clients = [Hoppie::VATSIM => $hoppie];
    $hoppie->refreshPresence('EXVOPS', ['EXV8701' => 'EXVOPS']);
    $panel = activeFlightsPanel($snapshot, $routes, $clients, $config, true);
    expect(str_contains($panel, '>Scheduled</td>')
        && str_contains($panel, 'title="Flight is waiting for flight tracking via Pegasus. – Callsign: EXV8701"')
        && str_contains($panel, 'disabled title="TELEX is unavailable until this flight starts."')
        && !str_contains($panel, 'data-composer'), 'A Scheduled booking always shows a disabled TELEX button.');
    $briefing = renderFlightInfo('EXV8701', $snapshot['flights'][$key], $snapshot['sources'], 'EXVOPS', null, $now, false);
    expect(str_contains($briefing, '<progress class="flight-route-progress" max="100" value="0"')
        && str_contains($briefing, '</progress><small class="flight-route-caption">Flight is scheduled.</small>')
        && str_contains($briefing, '<h3>Flight data</h3><p class="muted">Flight is scheduled. No live data available.</p></div>'
            . '<div class="flight-info-communications"><div class="flight-info-card"><h3>Networks</h3>'),
        'Keep Flight data and Networks in their usual layout for booked flights and show an empty progress bar.');
    expect($scheduled['phase'] === 'Scheduled' && $scheduled['departure'] === 'EDLW'
        && $scheduled['arrival'] === 'EDDF' && $scheduled['aircraft'] === 'A319' && $scheduled['name'] === 'Example Pilot'
        && $scheduled['no_live_telex'] && $board->snapshot(now: $now)['flights'] === [],
        'Scheduled bookings are resolved and have no TELEX target. The live-only snapshot omits them.');
    $public = PublicFlights::response($snapshot, $routes, false)['flights'];
    expect(count($public) === 1 && $public[0]['phase'] === 'Scheduled' && $public[0]['callsign'] === 'EXV8701'
        && $public[0]['departure'] === 'EDLW' && $public[0]['tracking_links']['vamsys'] === null
        && !array_intersect(['name', 'username', 'session'], array_keys($public[0])),
        'The public widget includes Scheduled flights while keeping pilot and booking details private.');
    $expired = $board->snapshot(now: $now + 1, includeBookings: true);
    expect($expired['flights'] === [] && PublicFlights::response($expired, $routes, false)['flights'] === [],
        'A booking remains Scheduled through the deadline and disappears from OPS and the widget after four hours.');

    $live = ['bookingId' => 8701, 'booking' => ['callsign' => 'EXV8701', 'network' => 'VATSIM'],
        'departureAirport' => ['icao' => 'EDLW'], 'arrivalAirport' => ['icao' => 'EDDF'],
        'progress' => ['currentPhase' => 'Cruising']];
    $board->publish([$live], $vamsys, $vatsim, ['EXV'], $report, 10, 8, now: $now + 10, includeBookings: true);
    $flights = $board->snapshot(now: $now + 10, includeBookings: true)['flights'];
    expect(isset($flights['EXV8701']) && !isset($flights[$key]), 'The live row replaces the Scheduled booking row.');
    $board->publish([], $vamsys, $vatsim, ['EXV'], $report, 10, 8, now: $now + 20, includeBookings: true);
    expect($board->snapshot(now: $now + 20, includeBookings: true)['flights'] === [],
        'A flight that disappears before landing does not become Scheduled again.');
    $live['progress'] = ['currentPhase' => 'On blocks', 'ata' => '11:14'];
    $board->publish([$live], $vamsys, $vatsim, ['EXV'], $report, 10, 8, now: $now + 30, includeBookings: true);
    $board->publish([], $vamsys, $vatsim, ['EXV'], $report, 10, 8, now: $now + 40, includeBookings: true);
    $snapshot = $board->snapshot(now: $now + 40, includeBookings: true);
    $arrived = $snapshot['flights'][$key]['vamsys'];
    $hoppie->refreshPresence('EXVOPS', ['EXV8701' => 'EXVOPS']);
    $panel = activeFlightsPanel($snapshot, $routes, $clients, $config, true);
    expect(str_contains($panel, '>Arrived</td>') && !str_contains($panel, 'Awaiting completion')
        && str_contains($panel, 'disabled title="EXV8701 is not online on Hoppie."')
        && !str_contains($panel, 'data-composer'), 'An unreachable Arrived booking shows a disabled TELEX button.');
    $hoppie->refreshPresence('EXVOPS', ['EXV8701' => 'EXVOPS']);
    $panel = activeFlightsPanel($snapshot, $routes, $clients, $config, true);
    expect(str_contains($panel, 'data-composer') && str_contains($panel, rawurlencode($key)),
        'An Arrived booking with its own Hoppie callsign online can open manual TELEX.');
    expect($arrived['phase'] === 'Arrived' && $arrived['ata'] === '1114Z',
        'A confirmed landing stays visible as Arrived while the booking is current.');
    $public = PublicFlights::response($snapshot, $routes, false)['flights'];
    expect(count($public) === 1 && $public[0]['phase'] === 'Arrived' && $public[0]['arrival_time']['kind'] === 'ATA'
        && $public[0]['arrival_time']['utc'] === '1114Z' && $public[0]['tracking_links']['vamsys'] === null,
        'The public widget shows Arrived bookings and their actual arrival time.');
    $board->publish([], $vamsys, $vatsim, ['EXV'], $report, 10, 8, now: $now + 121, includeBookings: true);
    expect($board->snapshot(now: $now + 121, includeBookings: true)['flights'] === []
        && !isset($cache->cached('ops-booking-progress')[8701]),
        'A completed or cancelled booking and its cached progress are removed when the bookings feed refreshes.');

    $overnight = strtotime('2026-01-02T03:30:00Z');
    $clockBooking = array_replace($booking, ['id' => 8703, 'departure_time' => '23:30']);
    $bookingCacheKey = 'vamsys-current-bookings:booking-board-fixture';
    $cache->store($bookingCacheKey, ['checked' => $overnight, 'bookings' => [$clockBooking]], 300);
    $board->publish([], $vamsys, $vatsim, ['EXV'], $report, 10, 8, now: $overnight, includeBookings: true);
    expect(count($board->snapshot(now: $overnight, includeBookings: true)['flights']) === 1
        && $board->snapshot(now: $overnight + 1, includeBookings: true)['flights'] === [],
        'A clock-only off-block time expires across UTC midnight.');
    $nextDay = $overnight + 86400;
    $cache->store($bookingCacheKey, ['checked' => $nextDay, 'bookings' => [$clockBooking]], 300);
    $board->publish([], $vamsys, $vatsim, ['EXV'], $report, 10, 8, now: $nextDay, includeBookings: true);
    expect($board->snapshot(now: $nextDay, includeBookings: true)['flights'] === [],
        'Refreshing a clock-only booking on the next day does not make it scheduled again.');

    $referenceKey = 'vamsys-booking-reference:airport:6101';
    expect($cache->has($referenceKey), 'Booking references are cached for reuse.');
    $cache->pruneExpired(time() + 86401);
    expect(!$cache->has($referenceKey), 'The normal cache cleanup removes expired booking references.');
}

function exercisePlanlessTracker(Cache $cache): void
{
    $now = time();
    $vamsys = new Vamsys(new FakeHttp([]), $cache, 'tracker-fixture', 'fixture-secret', '');
    $report = static fn (string $error) => throw new RuntimeException($error);
    $leg = ['bookingId' => 583, 'booking' => ['callsign' => 'EXV583'], 'aircraft' => ['code' => 'A320'],
        'departureAirport' => ['icao' => 'EFHK'], 'arrivalAirport' => ['icao' => 'EDDF'],
        'progress' => ['currentPhase' => 'Preflight', 'groundSpeed' => 0, 'latitude' => 60.317, 'longitude' => 24.961]];
    $tracker = ['flight_icao' => 'EXV583', 'flight_id' => 500, 'origin' => 'EFHK', 'aircraft_icao' => 'A320',
        'lat' => 60.317, 'lon' => 24.961, 'altitude' => 180, 'altitude_agl' => 0, 'airspeed' => 0];
    $publish = static function (int $offset, array $flight, array $si) use ($cache, $now, $vamsys, $report): array {
        $board = new ActiveFlights($cache);
        $board->publish([$flight], $vamsys, new Vatsim(new FakeHttp([]), $cache, enabled: false),
            ['EXV'], $report, 10, 8, static fn (): array => [$si], now: $now + $offset);
        return $board->snapshot(now: $now + $offset, includeBookings: true)['flights'];
    };
    $rows = $publish(0, $leg, $tracker);
    expect(count($rows) === 1 && isset($rows['EXV583']['sayintentions'])
        && (new Flight($rows['EXV583']))->arrival === 'EDDF' && $rows['EXV583']['sayintentions']['arrival'] === null,
        'A unique parked A320 at EFHK joins SI without inventing a tracker destination.');
    $leg['progress'] = ['currentPhase' => 'Cruising', 'groundSpeed' => 410];
    $moving = ['airspeed' => 400, 'altitude' => 35000, 'altitude_agl' => 34000, 'lat' => null, 'lon' => null] + $tracker;
    expect(count($publish(60, $leg, $moving)) === 1
        && count($publish(120, $leg, ['flight_plan_destination' => 'EDDF'] + $moving)) === 1
        && count($publish(180, $leg, $moving)) === 1,
        'Keep the same live pair through missing coordinates and a destination appearing and disappearing.');
    $divert = ['final_destination' => 'EDDM'] + $moving;
    $before = $publish(240, $leg, $divert);
    $after = $publish(290, $leg, $divert);
    expect(count($before) === 1 && $before['EXV583']['vamsys']['arrival'] === 'EDDF'
        && $after['EXV583']['vamsys']['original_arrival'] === 'EDDF'
        && Flight::operationalMap([$leg], $after)[0]['arrivalAirport']['icao'] === 'EDDM'
        && (new Flight($after['EXV583']))->arrival === 'EDDM',
        'Project a confirmed SI diversion consistently into FLT INFO and automatic messages.');

    $leg['progress'] = ['currentPhase' => 'Preflight', 'groundSpeed' => 0, 'latitude' => 60.317, 'longitude' => 24.961];
    $wind = ['flight_id' => 501, 'airspeed' => 18, 'lat' => 60.3172] + $tracker;
    expect(count($windRows = $publish(300, $leg, $wind)) === 2
        && count(ActiveFlights::forFlightList(['flights' => $windRows])['flights']) === 1 && count($publish(359, $leg, $wind)) === 2
        && count($publish(360, $leg, ['airspeed' => 24, 'lat' => 60.31721] + $wind)) === 1,
        'Confirm a stationary SI session in wind after a minute of stable fixes inside the SI stand radius.');
    $push = ['flight_id' => 502, 'airspeed' => 8] + $tracker;
    expect(count($publish(420, $leg, $push)) === 2
        && count($publish(480, $leg, ['lat' => 60.3171] + $push)) === 2
        && count($publish(540, $leg, ['lat' => 60.3171, 'airspeed' => 0] + $push)) === 1,
        'Start a fresh taxi check when SI moves ahead of a parked booking.');
}

function exerciseScheduledMatching(Cache $cache): void
{
    $now = time();
    $report = static fn (string $message) => throw new RuntimeException($message);
    $position = ['latitude' => 53.6304, 'longitude' => 9.9882, 'altitude' => 53];
    $routes = ['EXV' => 'EXVOPS'];
    $itinerary = ['departure' => 'EDDH', 'arrival' => 'EDDF'];
    $destination = ['latitude' => 50.0379, 'longitude' => 8.5622, 'altitude' => 364];
    $catalogue = $cache->cached('airport-catalogue');
    if ($catalogue !== null) {
        $catalogue['locations']['EDDF'] = array_values($destination);
        $cache->store('airport-catalogue', $catalogue);
    }
    foreach (['vatsim' => 8801, 'ivao' => 8802, 'sayintentions' => 8803] as $source => $id) {
        $callsign = 'EXV' . $id;
        $network = strtoupper($source);
        $booking = ['id' => $id, 'callsign' => $callsign, 'network' => $network,
            'departure_id' => 8810, 'arrival_id' => 8811, 'fleet_id' => 8812,
            'departure_time' => gmdate('c', $now - 14400 + 15)];
        $clientId = 'scheduled-matching-' . $source;
        $cache->store('vamsys-current-bookings:' . $clientId, ['checked' => $now + 90, 'bookings' => [$booking]], 300);
        foreach (['airport:8810' => ['icao' => 'EDDH'], 'airport:8811' => ['icao' => 'EDDF'], 'fleet:8812' => ['code' => 'A319']] as $ref => $value) {
            $cache->store('vamsys-booking-reference:' . $ref, $value, 300);
        }
        $vamsys = new Vamsys(new FakeHttp([]), $cache, $clientId, 'fixture-secret', '');
        $airports = new Airports(new FakeHttp(['OurAirports catalogue' => [
            "icao_code,latitude_deg,longitude_deg,elevation_ft\nEDDH,53.6304,9.9882,53\nEDDF,50.0379,8.5622,364\n",
        ]]), $cache);
        $board = new ActiveFlights($cache);
        $key = $callsign . ':booking-' . $id;
        $publish = static function (array $map, int $stamp, array $route, bool $ground = true,
            ?array $location = null, int $connection = 0, bool $missingHeight = false) use ($cache, $now, $callsign, $source, $id, $position, $vamsys, $airports, $board, $report): array {
            $location ??= $position;
            $track = array_replace($location, ['altitude' => $ground ? $location['altitude'] : 11000]);
            $http = new FakeHttp([
                'VATSIM feed' => [['pilots' => $connection < 0 ? [] : [$track + ['cid' => $id, 'callsign' => $callsign, 'groundspeed' => $ground ? 0 : 210,
                    'logon_time' => gmdate('c', $now + $connection), 'last_updated' => gmdate('c', $stamp),
                    'flight_plan' => $route === [] ? null : $route + ['aircraft_short' => 'A319']]], 'atis' => []]],
                'VATSIM audio clients' => ['[]'],
                'IVAO feed' => [['clients' => ['pilots' => $connection < 0 ? [] : [['id' => $id + $connection, 'userId' => $id, 'callsign' => $callsign,
                    'flightPlan' => $route === [] ? null : [
                        'departureId' => $route['departure'], 'arrivalId' => $route['arrival'], 'aircraftId' => 'A319'],
                    'lastTrack' => $track + ['groundSpeed' => $ground ? 0 : 210, 'onGround' => $ground,
                        'timestamp' => gmdate('c', $stamp)]]]]]],
            ]);
            $si = $source === 'sayintentions' ? static fn (): array => $connection < 0 ? [] : [['flight_id' => $id + $connection, 'flight_icao' => $callsign,
                'flight_plan_origin' => $route['departure'], 'flight_plan_destination' => $route['arrival'],
                'aircraft_icao' => 'A319', 'airspeed' => $ground ? 0 : 210, 'altitude_agl' => $missingHeight ? null : ($ground ? 0 : 10000),
                'observed_at' => $stamp,
                'lat' => $track['latitude'], 'lon' => $track['longitude'], 'altitude' => $track['altitude']]] : null;
            return $board->publish($map, $vamsys, new Vatsim($http, $cache, enabled: $source === 'vatsim', useStoredSnapshot: false),
                ['EXV'], $report, 10, 8, $si, airports: $airports, now: $stamp,
                ivao: $source === 'ivao' ? new Ivao($http) : null, includeBookings: true);
        };

        if ($source !== 'sayintentions') {
            $publish([], $now - 5, []);
            $full = $board->snapshot(now: $now - 5, includeBookings: true);
            $listed = ActiveFlights::forFlightList($full);
            $public = PublicFlights::response($listed, $routes, true, true)['flights'];
            expect(isset($board->snapshot(now: $now - 5)['flights'][$callsign][$source])
                && array_keys($listed['flights']) === [$key]
                && count($public) === 1 && $public[0]['sources'] === ['vamsys'],
                "$source: hide a planless login in the public and OPS lists, keep the vAMSYS booking, and retain the raw worker track.");
            $hoppie = new Hoppie(new FakeHttp(['Hoppie ping' => ['ok {EXVOPS ' . $callsign . '}']]),
                'planless-fixture-' . $source, ['EXVOPS'], $cache);
            $hoppie->refreshPresence('EXVOPS', [$callsign => 'EXVOPS']);
            $hoppieRoute = $source === 'ivao' ? Hoppie::IVAO : Hoppie::VATSIM;
            $panel = activeFlightsPanel($full, $routes, [$hoppieRoute => $hoppie], fixtureConfig(), true);
            expect(substr_count($panel, '<tr') === 2 && str_contains($panel, '>Scheduled</td>'),
                "$source: a Hoppie login does not relist a planless flight next to its scheduled booking.");
        }
        if ($source === 'sayintentions') {
            $partial = ['departure' => 'EDDH', 'arrival' => null];
            expect($publish([], $now - 3, $partial) === [], 'An incomplete SI preview never produces a dispatch match.');
            $preview = $board->snapshot(now: $now - 3, includeBookings: true);
            expect(array_keys($preview['flights']) === [$key] && isset($preview['flights'][$key][$source])
                && $preview['flights'][$key]['vamsys']['arrival'] === 'EDDF'
                && $preview['flights'][$key]['vamsys']['phase'] === 'Scheduled'
                && $preview['flights'][$key]['vamsys']['no_live_telex']
                && !isset($board->snapshot(now: $now - 3)['flights'][$callsign]['vamsys']),
                'Show one scheduled row with the booked destination while SI has none.');
            $panel = activeFlightsPanel($preview, $routes, [], fixtureConfig(), true);
            $info = renderFlightInfo($key, $preview['flights'][$key], $preview['sources'], null, null, $now, false);
            foreach ([$panel, $info] as $html) {
                expect(str_contains($html, 'class="provisional-match"')
                    && str_contains($html, 'Provisional match. SayIntentions has not reported a destination.'),
                    'Explain provisional SI links in the list and flight info.');
            }
            $leg = $preview['flights'][$key]['vamsys'];
            $track = $partial + ['stamp' => $now, 'session' => 'sample', 'aircraft' => 'A319', 'on_ground' => false, 'ground_unknown' => true];
            expect(FlightMatching::canPreviewScheduled($leg, $track, $now, $source)
                && FlightMatching::canPreviewScheduled($leg, ['arrival' => 'EDDF'] + $track, $now, $source)
                && !FlightMatching::canPreviewScheduled($leg, ['arrival' => 'EGLL'] + $track, $now, $source)
                && !FlightMatching::canPreviewScheduled($leg, ['aircraft' => 'A320'] + $track, $now, $source)
                && !FlightMatching::canPreviewScheduled($leg, ['sample' => ['airborne' => true]] + $track, $now, $source)
                && !FlightMatching::canPreviewScheduled($leg, ['on_ground' => true] + $track, $now, 'vatsim')
                && !FlightMatching::canPreviewScheduled($leg, ['on_ground' => true] + $track, $now, 'ivao'),
                'Missing ground data is allowed only for compatible scheduled SI previews.');
        }
        $publish([], $now, ['departure' => 'EDDH', 'arrival' => 'EGLL']);
        expect(count(ActiveFlights::forFlightList($board->snapshot(now: $now, includeBookings: true))['flights']) === 2,
            "$source: a filed flight with a different destination stays separate.");
        if ($source === 'sayintentions') {
            $stamp = $now + 2;
            expect($publish([], $stamp, $itinerary, missingHeight: true) === [],
                'Matching route without height does not produce an operational association.');
            $preview = $board->snapshot(now: $stamp, includeBookings: true);
            $row = $preview['flights'][$key];
            expect(array_keys($preview['flights']) === [$key] && $row[$source]['provisional']
                && $row['vamsys']['phase'] === 'Scheduled' && !isset($row[$source]['sample']['phase'])
                && $row['vamsys']['no_live_telex'], 'Keep the scheduled label when a matching SI track has no ground phase.');
            $tooltip = 'SayIntentions: Online at ' . gmdate('H:i:s', $stamp) . ' UTC – Provisional match. Waiting for Pegasus position';
            expect(str_contains(activeFlightsPanel($preview, $routes, [], fixtureConfig(), true), $tooltip)
                && str_contains(renderFlightInfo($key, $row, $preview['sources'], null, null, $stamp, false), $tooltip),
                'Show the source timestamp and reason for a provisional scheduled match in both views.');
            $publish([], $now + 3, $itinerary, false, connection: 1, missingHeight: true);
            expect(count($board->snapshot(now: $now + 3, includeBookings: true)['flights']) === 2,
                'High airspeed prevents a scheduled preview even without a height report.');
        }
        // The airborne namesake and subsequent parked pilot have different sessions.
        $publish([], $now + 5, $itinerary, false, connection: 1);
        expect(count($board->snapshot(now: $now + 5, includeBookings: true)['flights']) === 2, "$source: an airborne track stays separate.");
        expect($publish([], $now + 10, $itinerary) === [], "$source: a scheduled preview does not produce a dispatch match.");
        $snap = $board->snapshot(now: $now + 10, includeBookings: true);
        $public = PublicFlights::response($snap, $routes, true, true)['flights'];
        expect(count($snap['flights']) === 1 && isset($snap['flights'][$key][$source])
            && $snap['flights'][$key]['vamsys']['no_live_telex']
            && !isset($board->snapshot(now: $now + 10)['flights'][$callsign]['vamsys'])
            && count($public) === 1 && $public[0]['phase'] === 'Preflight'
            && in_array($source, $public[0]['sources'], true), "$source: show the online booking as Preflight in OPS and the widget only.");
        $snap = $board->snapshot(now: $now + 16, includeBookings: true);
        expect(isset($snap['flights'][$key][$source]) && $snap['flights'][$key]['vamsys']['phase'] === 'Preflight',
            "$source: a matched online flight stays visible once the scheduled departure deadline has passed.");

        $live = ['bookingId' => $id, 'booking' => ['callsign' => $callsign, 'network' => $network],
            'departureAirport' => ['icao' => 'EDDH'], 'arrivalAirport' => ['icao' => 'EDDF'], 'aircraft' => ['code' => 'A319'],
            'progress' => ['currentPhase' => 'Preflight', 'groundSpeed' => 0]];
        expect($publish([$live], $now + 20, $itinerary, missingHeight: $source === 'sayintentions') === [],
            "$source: Pegasus tracking without a position cannot confirm.");
        $snap = $board->snapshot(now: $now + 20, includeBookings: true);
        expect(count($snap['flights']) === 1 && isset($snap['flights'][$callsign][$source])
            && $snap['flights'][$callsign]['vamsys']['no_live_telex'], "$source: keep a provisional display while awaiting coordinates.");

        $live['progress'] += array_replace($position, ['latitude' => 53.631]);
        expect($publish([$live], $now + 30, $itinerary) === [], "$source: conflicting coordinates cannot confirm.");
        $snap = $board->snapshot(now: $now + 30, includeBookings: true);
        expect(count($snap['flights']) === 2 && !isset($snap['flights'][$callsign][$source])
            && isset($snap['flights'][ActiveFlights::lookupKey($callsign . ':' . $source)][$source]),
            "$source: show separate flights when Pegasus positions disagree.");

        unset($live['progress']['latitude'], $live['progress']['longitude']);
        $publish([$live], $now + 40, $itinerary);
        expect(count($board->snapshot(now: $now + 40, includeBookings: true)['flights']) === 2,
            "$source: losing Pegasus coordinates does not restore a rejected preview.");

        $live['progress'] = array_replace($live['progress'], $position);
        if ($source === 'sayintentions') {
            $climb = $live;
            $climb['progress'] = ['currentPhase' => 'Climbing', 'groundSpeed' => 210, 'altitude' => 11000] + $position;
            $matches = $publish([$climb], $now + 42, $itinerary, false, connection: 1);
            $preview = $board->snapshot(now: $now + 42, includeBookings: true);
            expect(count($preview['flights']) === 2 && empty($matches[$source][$id]['ready']),
                'One SI observation in climb is insufficient.');
            $publish([$climb], $now + 43, $itinerary, false, $destination, 1);
            expect(count($board->snapshot(now: $now + 43, includeBookings: true)['flights']) === 2,
                'Keep distant tracks separate even when the callsign, route and type agree.');
            $climb['aircraft']['code'] = 'A320';
            $publish([$climb], $now + 44, $itinerary, false, connection: 1);
            expect(count($board->snapshot(now: $now + 44, includeBookings: true)['flights']) === 2,
                'Do not combine conflicting aircraft types.');
        }
        $matches = $publish([$live], $now + 50, $itinerary);
        expect($matches[$source][$id]['ready'], "$source: a fresh exact parked match needs only one observation.");
        $matches = $publish([$live], $now + 85, $itinerary);
        $snap = $board->snapshot(now: $now + 85, includeBookings: true);
        expect(!empty($matches[$source][$id]['ready']) && count($snap['flights']) === 1
            && empty(reset($snap['flights'])['vamsys']['no_live_telex'])
            && empty(reset($snap['flights'])[$source]['provisional']), "$source: confirm a fresh match when Pegasus positions agree.");

        $cache->expire('ops-flight-matching');
        $cache->expire('ops-booking-progress');
        $publish([], $now + 90, $itinerary);
        $matches = $publish([$live], $now + 100, $itinerary);
        expect(!empty($matches[$source][$id]['ready']), "$source: matching Pegasus coordinates confirm the original scheduled preview.");

        $live['progress']['currentPhase'] = 'Descending';
        $publish([$live], $now + 110, $itinerary, false, $destination);
        $live['progress'] = ['currentPhase' => 'On blocks', 'groundSpeed' => 0] + $destination;
        if ($source === 'sayintentions') {
            $live['progress']['ata'] = gmdate('Hi', $now + 120);
        }
        $publish([$live], $now + 120, $itinerary, true, $destination);
        if ($source === 'ivao') {
            $previous = $cache->cached('ops-active-flights');
            unset($previous['flights'][$callsign]['vamsys'], $previous['flights'][$callsign . ':ivao']['vamsys']);
            $cache->store('ops-active-flights', $previous, 300);
        }
        $publish([], $now + 130, $itinerary, true, $destination);
        $snap = ActiveFlights::forFlightList($board->snapshot(now: $now + 130, includeBookings: true));
        $public = PublicFlights::response($snap, $routes, true, true)['flights'];
        expect(count($snap['flights']) === 1 && isset($snap['flights'][$key][$source])
            && $snap['flights'][$key]['vamsys']['phase'] === 'Arrived'
            && !isset($board->snapshot(now: $now + 130)['flights'][$callsign]['vamsys'])
            && count($public) === 1 && $public[0]['phase'] === 'Arrived'
            && $public[0]['arrival_time']['utc'] === gmdate('Hi\Z', $now + 120 + ($source === 'sayintentions' ? 0 : 480))
            && $public[0]['arrival_time']['kind'] === ($source === 'sayintentions' ? 'ATA' : 'ETA'),
            "$source: keep the original session and distinguish landing from gate arrival on the Arrived booking in both views.");
        expect(flightNetworks($snap['flights'][$key], $snap['sources'], null)['vamsys'] === [
            'label' => 'vAMSYS', 'status' => 'Unknown', 'tooltip' => 'Flight is pending completion via Pegasus. – Callsign: ' . $callsign,
        ], "$source: explain why live Pegasus tracking is no longer shown.");
        $hoppieRoute = $source === 'ivao' ? Hoppie::IVAO : Hoppie::VATSIM;
        $ping = $hoppieRoute === Hoppie::IVAO ? 'Hoppie IVAO ping' : 'Hoppie ping';
        $hoppie = new Hoppie(new FakeHttp([$ping => ['ok {EXVOPS ' . $callsign . '}']]),
            'arrived-fixture-' . $source, ['EXVOPS'], $cache, network: $hoppieRoute);
        $hoppie->refreshPresence('EXVOPS', [$callsign => 'EXVOPS']);
        $panel = activeFlightsPanel($snap, $routes, [$hoppieRoute => $hoppie], fixtureConfig(), true);
        expect(substr_count($panel, '<tr') === 2, "$source: Hoppie presence does not duplicate the merged Arrived row.");

        $publish([], $now + 140, $itinerary, true, $destination);
        expect(isset($board->snapshot(now: $now + 140, includeBookings: true)['flights'][$key][$source]),
            "$source: keep the link across subsequent worker runs without Pegasus tracking.");
        $cache->store('vamsys-current-bookings:' . $clientId, ['checked' => $now + 141, 'bookings' => []], 300);
        foreach ([142, 144] as $after) {
            $publish([], $now + $after, $itinerary, true, $destination);
            $remaining = $board->snapshot(now: $now + $after, includeBookings: true)['flights'];
            expect(count($remaining) === 1 && ($remaining[$key]['vamsys']['phase'] ?? '') === 'Arrived',
                "$source: retain the completed leg through PIREP removal while the session and flight plan remain.");
        }
        $nextPlan = ['departure' => 'EDDF', 'arrival' => 'EDDM'];
        $publish([], $now + 145, $nextPlan, true, $destination);
        $remaining = $board->snapshot(now: $now + 145, includeBookings: true)['flights'];
        expect(count($remaining) === 1 && !isset($remaining[$key]) && isset($remaining[$callsign][$source]),
            "$source: a changed plan on the same connection releases the old leg.");
        $cache->store('vamsys-current-bookings:' . $clientId, ['checked' => $now + 146, 'bookings' => [$booking]], 300);
        $publish([$live], $now + 147, $itinerary, true, $destination);
        $publish([], $now + 150, $itinerary, true, $destination, connection: -1);
        $snap = $board->snapshot(now: $now + 150, includeBookings: true);
        expect(count($snap['flights']) === 1 && !isset($snap['flights'][$key][$source]),
            "$source: keep the booking alone when the network disconnects.");
        $publish([], $now + 160, $itinerary, true, $destination, connection: 60);
        expect(count($board->snapshot(now: $now + 160, includeBookings: true)['flights']) === 2,
            "$source: a different network session on the same callsign stays separate.");
        $cache->store('vamsys-current-bookings:' . $clientId, ['checked' => $now + 170, 'bookings' => []], 300);
        $publish([], $now + 170, $itinerary, true, $destination, connection: 60);
        $remaining = $board->snapshot(now: $now + 170, includeBookings: true)['flights'];
        expect(count($remaining) === 1 && isset($remaining[$callsign][$source]) && !isset($remaining[$callsign]['vamsys']),
            "$source: completing the booking leaves only the live network flight.");

        if ($source !== 'sayintentions') {
            $live['bookingId'] = $id + 10000;
            $live['progress'] = ['currentPhase' => 'Taxiing to runway', 'groundSpeed' => 7] + $position;
            $moving = ['groundspeed' => 7, 'groundSpeed' => 7] + $position;
            $first = $publish([$live], $now + 180, $itinerary, true, $moving, 70);
            $separate = $board->snapshot(now: $now + 180)['flights'];
            expect(!$first[$source][$live['bookingId']]['ready'] && count($separate) === 2
                && !empty($separate[$callsign]['vamsys']['no_live_telex']),
                "$source: the first taxi fix must not enable TELEX or merge the cards.");
            $list = ActiveFlights::forFlightList($board->snapshot(now: $now + 180, includeBookings: true));
            $badges = flightNetworks($list['flights'][$callsign], $list['sources'], null);
            expect(count($list['flights']) === 1 && !empty($badges[$source]['provisional'])
                && str_contains($badges[$source]['tooltip'], 'position update')
                && !isset($list['flights'][$callsign][$source]), "$source: preview only, without attaching telemetry.");
            $info = renderFlightInfo($callsign, $list['flights'][$callsign], $list['sources'], null, null, $now + 180, false);
            $tracker = $source === 'vatsim' ? 'https://vatsim-radar.com/?pilot=' . $id : Ivao::trackingUrl($callsign);
            expect(str_contains($info, 'data-state="online" href="' . $tracker . '"')
                && str_contains($info, 'class="provisional-match"')
                && str_contains($info, 'Provisional match. Waiting for another position update.'),
                "$source: keep the provisional tracker link and yellow question mark while awaiting a position update.");
            ob_start();
            renderFlightNetworks([$source => $badges[$source]], []);
            expect(str_contains(ob_get_clean(), 'Waiting for another position update. – Callsign: ' . $callsign . '. Tracking link unavailable.'),
                "$source: use a single period in the tooltip if the tracker link is unavailable.");
            $live['progress']['groundSpeed'] = 0;
            $second = $publish([$live], $now + 240, $itinerary, true, $position, 70);
            $joined = $board->snapshot(now: $now + 240)['flights'];
            expect($second[$source][$live['bookingId']]['ready'] && count($joined) === 1
                && isset($joined[$callsign]['vamsys'], $joined[$callsign][$source]),
                "$source: a second close fix at a stop confirms the taxiing flight.");
        }
    }
}

function exercisePendingAutomatic(string $directory, Settings $settings, Cache $cache, \Closure $report): void
{
    resetWeatherFixture($cache, 'EGLL');
    $log = new OpsLog($directory);
    $station = 'EXV';
    $callsign = 'EXVPEND';
    $offline = new FakeHttp(['Hoppie poll' => ["ok {{$callsign} telex {LOGON}}"], 'Hoppie ping' => ["ok {{$station}}"]]);
    $offlineClient = new Hoppie($offline, 'pending-fixture', [$station], $cache);
    $requests = new Requests($offlineClient, new Vatsim($offline, $cache), [$station], $report, $settings, $cache, $log);
    $receivedBefore = time();
    expect($requests->poll($station), 'Consume the automatic request while the aircraft is unreachable.');
    [$pending, $received] = $log->history($callsign, [$station]);
    expect($received['status'] === 'received' && $received['stamp'] >= $receivedBefore && $received['stamp'] <= time(),
        'Record the system receive time for incoming requests.');
    ob_start();
    renderMessageRows([$pending]);
    expect(str_contains(ob_get_clean(), 'datetime="' . gmdate('c', $pending['stamp']) . '"'), 'Show the draft timestamp.');
    expect($pending['status'] === 'pending' && str_contains($pending['error'], 'not online')
        && !OpsLog::canResend($pending, [$station]) && count($offline->calls) === 2,
        'Record an unreachable automatic reply as Pending without handing it to Hoppie or allowing RESEND.');

    $db = openDatabase($directory, 'acars.sqlite3');
    $db->exec('UPDATE messages SET stamp = ' . ($receivedBefore - 120) . ' WHERE id = ' . (int) $pending['id']);
    $db->close();
    $log->deferAutomatic(null, $station, $callsign, 'automatic_reply_out', 'OTHER REPLY', 'Aircraft was offline.');
    $earlierMessage = $log->record($station, $callsign, 'manual_in', 'EARLIER MESSAGE', 'received', stamp: $receivedBefore - 60);
    $online = new FakeHttp(['Hoppie poll' => ['ok'], 'Hoppie ping' => ["ok {{$station} {$callsign}}"], 'Hoppie telex' => ['ok', 'ok', 'ok']]);
    $onlineClient = new Hoppie($online, 'pending-fixture', [$station], $cache);
    expect(!$onlineClient->send($station, $callsign, 'DEPINFO', automatic: true) && $onlineClient->wasBlockedBeforeSend()
        && $online->calls === [], 'Keep the gate across worker runs until the pending logon acknowledgement is accepted.');
    $requests = new Requests($onlineClient, new Vatsim($online, $cache), [$station], $report, $settings, $cache, $log);
    expect($requests->poll($station) && $onlineClient->send($station, $callsign, 'DEPINFO', automatic: true),
        'Retry the logon acknowledgement and allow automatic flight messages in the same worker run.');
    $sent = $log->deferredAutomatic(OpsLog::LOGON_KEY_PREFIX . Hoppie::VATSIM . ':' . $callsign);
    $packets = array_column(array_column(array_filter($online->calls,
        static fn (array $call): bool => $call['service'] === 'Hoppie telex'), 'form'), 'packet');
    expect($sent['id'] === $pending['id'] && $sent['status'] === 'sent' && $sent['error'] === null
        && $sent['changed_at'] === null && $sent['stamp'] >= $receivedBefore && $sent['stamp'] <= time()
        && $packets === [$pending['body'], 'OTHER REPLY', 'DEPINFO'],
        'Use the actual send time and acknowledge logon before queued replies and DEPINFO.');
    $historyIds = array_column($log->history($callsign, [$station]), 'id');
    expect(array_search($sent['id'], $historyIds, true) < array_search($earlierMessage, $historyIds, true),
        'Order Recent messages by actual send and receive time, even when the draft was logged first.');

    $key = 'viff:pending-fixture';
    $log->deferAutomatic(null, $station, 'EXVPEND2', 'automatic_reply_out', 'PENDING REPLY', 'Aircraft is offline.');
    $log->deferAutomatic($key, $station, $callsign, 'automatic_out', 'TEST', 'Aircraft is offline.');
    $draft = $log->deferredAutomatic($key);
    $stamp = $draft['stamp'];
    $log->setStatus($draft['id'], 'pending', 'Aircraft is offline.');
    expect($log->deferredAutomatic($key)['changed_at'] === null, 'Identical retries do not move the time.');
    $log->refreshPendingBody($draft['id'], 'REVISED');
    $revision = $log->deferredAutomatic($key);
    expect($revision['changed_at'] >= $stamp && $log->flightMessage($draft['id'])['stamp'] === $stamp,
        'A changed body updates display time without resetting the retry deadline.');
    $log->expireAutomatic($stamp + 599);
    expect($log->deferredAutomatic($key)['status'] === 'pending', 'Retain the message until the full ten minutes have elapsed.');
    $log->expireAutomatic($stamp + 600);
    $expired = $log->deferredAutomatic($key);
    expect($expired['status'] === 'expired' && str_contains($expired['error'], 'after 10 minutes.')
        && str_contains($expired['error'], 'Aircraft is offline.') && OpsLog::canResend($expired, [$station]),
        'Expire at ten minutes, retain the latest delivery reason and allow a manual RESEND.');
    expect($log->history('EXVPEND2', [$station])[0]['status'] === 'expired',
        'Expire automatic command replies that reach the same retry deadline.');

    $arrivalHttp = new FakeHttp([
        'Hoppie ping' => ["ok {{$station} {$callsign}}"], 'Hoppie telex' => ['ok'],
        'VATSIM feed' => [['pilots' => [], 'atis' => [
            ['callsign' => 'EGLL_D_ATIS', 'text_atis' => ['DEP RWY 27L. TRL 80']],
            ['callsign' => 'EGLL_A_ATIS', 'text_atis' => ['EXPECT ILS APCH RWY 27R', 'TRL FL070']],
        ]]],
        'VATSIM METAR' => ['METAR EGLL 242150Z 26009KT CAVOK 09/06 Q1022'],
    ]);
    $arrivalHoppie = new Hoppie($arrivalHttp, 'pending-arrival-fixture', [$station]);
    $arrivals = new Arrivals(null, new Vatsim($arrivalHttp, $cache, useStoredSnapshot: false), $arrivalHoppie, $settings, new DeliveryState($directory),
        Config::load($directory, useEnvironment: false), [$station => $station], null, $report, $log);
    $flight = static fn (int $id, string $phase): array => [
        'bookingId' => $id,
        'booking' => ['network' => 'VATSIM', 'callsign' => $callsign],
        'progress' => ['altitude' => 3200, 'distanceRemaining' => 200, 'currentPhase' => $phase],
        'arrivalAirport' => ['icao' => 'EGLL'],
    ];
    $log->deferAutomatic('arrival:9301', $station, $callsign, 'automatic_out', "ARRINFO FROM EXV\n\nRWY   09L\n\nEND", 'Aircraft was offline.');
    $log->deferAutomatic('arrival:9302', $station, $callsign, 'automatic_out', 'PENDING ARRINFO', 'Aircraft was offline.');
    $arrivals->useBoardFlights([$callsign => ['vamsys' => [
        'session' => '9301', 'taxi_in' => 8, 'arrival' => 'EGLL', 'network' => 'VATSIM', 'airborne' => true, 'phase' => 'Arriving', 'eta' => '1425Z',
    ]]]);
    $arrivals->run([$station], [$flight(9301, 'Arriving'), $flight(9302, 'Taxiing to gate'), $flight(9303, 'Arriving')]);
    $arrinfo = $arrivalHttp->calls[3]['form']['packet'] ?? '';
    expect(count($arrivalHttp->calls) === 4 && str_contains($arrinfo, 'RWY   27R') && !str_contains($arrinfo, '09L')
        && str_contains($arrinfo, 'ETA   1417Z') && !str_contains($arrinfo, 'STA ') && str_contains($arrinfo, "Q1022\nTRL   FL070")
        && $log->deferredAutomatic('arrival:9301')['body'] === $arrinfo
        && $log->deferredAutomatic('arrival:9301')['status'] === 'sent'
        && $log->deferredAutomatic('arrival:9302')['status'] === 'expired'
        && $log->deferredAutomatic('arrival:9302')['error'] === 'The aircraft landed before ARRINFO could be sent.'
        && $log->deferredAutomatic('arrival:9303') === null,
        'Rebuild pending ARRINFO with the current board ETA and arrival ATIS at delivery, stop after landing and preserve the initial trigger thresholds.');
    $cache->expire('vatsim');
}

function exerciseIvaoAtis(string $directory, Settings $settings, Cache $cache, \Closure $report): void
{
    resetWeatherFixture($cache, 'EDDF', 'EDDH');
    $controller = static fn (string $callsign, string $text): array => ['callsign' => $callsign, 'atis' => ['lines' => [$text]]];
    $http = new FakeHttp([
        'IVAO feed' => [['clients' => ['pilots' => [], 'atcs' => [
            $controller('EDDF_D_ATIS', 'RWY 25C 18. TL 70'),
            $controller('EDDF_A_ATIS', 'RNP X APCH RWY 25L. TRANSITION LEVEL FL080'),
            $controller('EDDF_TWR', 'ARR RWY 25R DEP RWY 25C'),
            $controller('EDDH_D_ATIS', 'RWY 23. TRL 60'),
            $controller('EGLL_N_TWR', 'ARR RWY 27 DEP RWY 09. TL 70'),
            $controller('EGLL_S_TWR', 'ARR RWY 27 DEP RWY 27. TL 80'),
        ]]]],
        'VATSIM METAR' => [
            'METAR EDDF 242150Z 26009KT CAVOK 09/06 Q1022',
            'METAR EDDH 242150Z 26009KT CAVOK 09/06 Q1022',
        ],
    ]);
    $ivao = new Ivao($http);
    $vatsim = new Vatsim($http, $cache, useStoredSnapshot: false);
    $hoppie = new Hoppie($http, 'ivao-atis-fixture', ['EXV'], network: Hoppie::IVAO);
    $delivery = new DeliveryState($directory);
    $routes = ['EXV' => 'EXV'];
    $arrivals = new Arrivals(null, $vatsim, $hoppie, $settings, $delivery, Config::load($directory, useEnvironment: false),
        $routes, null, $report, ivao: $ivao);
    $departures = new Departures($vatsim, new Airports($http, $cache), $hoppie, $settings, $delivery, $routes, $report, ivao: $ivao);
    $arrival = $arrivals->message('EXV', 'EXV103', 'EDDF', [], singleLine: true);
    $departure = $departures->message('EXV', 'EXV103', 'EDDF', ['source' => 'IVAO'], []);
    $withoutArrivalAtis = $arrivals->message('EXV', 'EXV103', 'EDDH', []);
    $withTimes = $arrivals->message('EXV', 'EXV103', 'EDDF', ['progress' => ['sta' => '2026-01-01T13:00:00+01:00']]);
    expect(str_contains($withTimes, 'STA   1200Z') && str_contains($withTimes, 'ETA '),
        'Include a known schedule in UTC and its landing estimate.');
    expect(str_contains($arrival, 'RWY 25L') && str_contains($arrival, 'Q1022 / TRL FL080 /')
        && !str_contains($arrival, 'STA ') && !str_contains($arrival, 'ETA ')
        && str_contains($departure, 'RWY   25C, 18') && !str_contains($departure, 'TRL')
        && str_contains($withoutArrivalAtis, 'RWY   BY ATC') && !str_contains($withoutArrivalAtis, 'TRL'),
        'Use arrival ATIS for TRL, including single-line output, and ignore departure-only transition levels.');
    expect($ivao->runways('EGLL', 'arr') === '27' && $ivao->runways('EGLL', 'dep') === 'BY ATC'
        && $ivao->atisInfo('EGLL', 'arr')['transitionLevel'] === null
        && array_column($http->calls, 'service') === ['IVAO feed', 'VATSIM METAR', 'VATSIM METAR'],
        'Reuse a single IVAO feed and leave conflicting controller runway assignments to ATC.');
}

function exerciseCpdlcLogonNotice(Settings $settings, Cache $cache, OpsLog $log, \Closure $report): void
{
    $http = new FakeHttp([
        'Hoppie poll' => [
            'ok {EXV350 cpdlc {/data2/6//Y/REQUEST LOGON}} {EXV350 cpdlc {/data2/1//Y/TEST}} '
                . '{OTHER350 cpdlc {/data2/0//Y/REQUEST LOGON}} {OTHER350 telex {LOGON}} {OTHER350 telex {CONTACT DISPATCH}}',
            'ok {EXV350 cpdlc {/data2/42//Y/REQUEST LOGON}}',
            'ok {EXV350 cpdlc {/data2/42//Y/REQUEST LOGON}}',
            'ok {EXV351 cpdlc {/data2/0//Y/REQUEST LOGON}}',
        ],
        'Hoppie ping' => ['ok {EXVOPS EXV350}'],
        'Hoppie telex' => ['ok', 'ok'],
    ]);
    $poll = static fn (): bool => (new Requests(new Hoppie($http, 'cpdlc-fixture', ['EXVOPS'], $cache),
        new Vatsim($http, $cache), ['EXV'], $report, $settings, $cache, $log))->poll('EXVOPS');
    $settings->setTelexEnabled('LOGON', true);
    expect($poll(), 'Poll the first CPDLC packet.');
    expect($poll(), 'Poll the next CPDLC packet from another worker instance.');
    $cache->expire('cpdlc-logon-notice:' . Hoppie::VATSIM . ':EXVOPS:EXV350');
    expect($poll(), 'A multi-digit CPDLC message number can trigger a notice after the cooldown.');
    $settings->setTelexEnabled('LOGON', false);
    expect($poll(), 'Keep polling CPDLC while the LOGON command is disabled.');
    expect($log->history('OTHER350', ['EXVOPS']) === [], 'Ignore incoming TELEX and CPDLC from foreign callsigns.');

    $sent = array_values(array_filter($http->calls, static fn (array $call): bool => $call['service'] === 'Hoppie telex'));
    $notice = "SYSINFO FROM EXVOPS\n\nCPDLC LOGON TO COMPANY\nNOT POSSIBLE. INSTEAD\nSEND *START* VIA TELEX.\n\nEND";
    expect(count($sent) === 2, 'The repeated request inside the cooldown and other CPDLC do not trigger notices.');
    foreach ($sent as $message) {
        expect($message['form']['packet'] === $notice && $message['form']['from'] === 'EXVOPS'
            && $message['form']['to'] === 'EXV350', 'Send the exact TELEX to the company aircraft.');
    }
    $inbound = $log->latest(['callsign' => 'EXV350', 'type' => 'cpdlc']);
    $outbound = $log->latest(['callsign' => 'EXV350', 'type' => 'telex']);
    expect(count($inbound) === 4 && $inbound[0]['body'] === '/data2/42//Y/REQUEST LOGON'
        && count($outbound) === 2 && $outbound[0]['kind'] === 'automatic_reply_out' && $outbound[0]['status'] === 'sent'
        && $log->latestMessageId() > $log->unread('123')['latest'],
        'Preserve the original CPDLC packets and log the TELEX as an automatic reply.');
}

function exerciseAirportRefresh(Cache $cache): void
{
    $snapshot = $cache->cached('airport-catalogue');
    $cache->store('airport-catalogue', ['loaded_at' => time() - 400 * 86400, 'locations' => $snapshot['locations']]);
    $cache->expire('airport-catalogue-fresh');
    $http = new FakeHttp(['OurAirports catalogue' => [
        new ApiFailure('OurAirports unavailable.', 503, 'OurAirports catalogue'),
        "icao_code,latitude_deg,longitude_deg,elevation_ft\nEDDH,53.6304,9.9882,53\nEGLL,51.47,-0.4619,83\nEDDF,50.0379,8.5622,364\n",
    ]]);
    $issues = [];
    $report = static function (string $message) use (&$issues): void { $issues[] = $message; };
    expect((new Airports($http, $cache, $report))->onGround('EGLL', 51.47, -0.4619, 83)
        && count($issues) === 1, 'Use the last valid airport catalogue even after a long outage.');
    $cache->expire('airport-catalogue-retry');
    $airports = new Airports($http, $cache, $report);
    $airports->refreshIfKnown();
    expect($airports->onGround('EDDF', 50.0379, 8.5622, 364), 'Replace the stale catalogue upon the next successful refresh.');
}

function exerciseCronHealth(string $directory, WorkerState $workerState): void
{
    $start = strtotime('2026-02-20 04:00:00 UTC');
    $service = 'vAMSYS flight map';
    $lines = [];
    $write = static function (string $line) use (&$lines): void { $lines[] = $line; };
    $run = static function (?string $result, int $offset, bool $invalid = false) use ($directory, $service, $start, $write): int {
        $responses = $result === null ? [] : [$service => [
            $result === 'failure' ? new ApiFailure('HTTP 503.', 503) : '{"data":[]}',
        ]];
        $health = new CronHealth(new FakeHttp($responses), new WorkerState($directory));
        if ($result !== null) {
            try {
                $health->request($service, 'https://example.test/flight-map');
                if ($invalid) {
                    throw new ApiFailure('Malformed flight map.', service: $service);
                }
            } catch (ApiFailure $error) {
                $health->report($error->getMessage(), $error);
            }
        }
        return $health->notify($write, $start + $offset);
    };
    expect($run('failure', 0) === 1 && count($lines) === 1 && str_starts_with($lines[0], 'OUTAGE'),
        'Announce the first provider failure immediately.');
    expect($run('failure', 60) === 0 && $run(null, 120) === 0 && $run('success', 180, invalid: true) === 0
        && count($lines) === 1, 'Continuing, skipped and invalid HTTP-successful checks cannot clear a provider outage.');
    expect($run('success', 240) === 0 && $run('success', 300) === 0 && count($lines) === 2
        && str_starts_with($lines[1], 'RECOVERED'), 'Notify recovery exactly once following a successful check.');
    expect($run('failure', 360) === 1 && count($lines) === 3, 'A new outage after recovery is reported independently.');
    $workerState->pruneCronEvents($start + 359);
    $db = new \SQLite3($directory . '/worker.sqlite3', SQLITE3_OPEN_READONLY);
    expect($db->querySingle('SELECT COUNT(*) FROM cron_events') === 1 && $workerState->hasCronOutage($service),
        'Pruning closed history leaves the active outage available.');
    $db->close();
    expect($run('failure', 3959) === 0 && $run(null, 3960) === 0 && count($lines) === 3,
        'Remind only after one hour and only when a check still fails.');
    expect($run('failure', 3960) === 1 && count($lines) === 4
        && str_starts_with($lines[3], 'OUTAGE ONGOING'), 'A continuing outage triggers an error exit after one hour.');
    expect($run('failure', 4020) === 0 && $run('failure', 7559) === 0 && count($lines) === 4,
        'Persist the reminder time across worker runs.');
    expect($run('failure', 7560) === 1 && count($lines) === 5, 'Repeat the warning after another hour.');
    expect($run('success', 7620) === 0 && count($lines) === 6
        && str_starts_with($lines[5], 'RECOVERED') && str_contains($lines[5], gmdate('c', $start + 360)),
        'Recovery after reminders reports the original start time.');
}

function exerciseDeploymentMaintenance(string $directory): void
{
    $root = $directory . '/deploy';
    mkdir($root);
    $marker = $root . '/.maintenance';
    ob_start();
    try {
        file_put_contents($marker, 'Pending');
        file_put_contents($root . '/.env', "MAINTENANCE=1\n");
        // A nonzero smoke result would throw if maintenance or a missing marker failed to skip it.
        $unexpected = static fn (): int => 1;
        expect(checkPendingDeployment($root, $unexpected, useEnvironment: false) === 0 && is_file($marker),
            'Manual maintenance leaves the deployment marker in place and skips the smoke test.');
        file_put_contents($root . '/.env', "MAINTENANCE=0\n");
        foreach ([static fn (): int => 1, static function () use ($root): int {
            file_put_contents($root . '/cron.php', '<?php');
            return 0;
        }] as $smoke) {
            try {
                checkPendingDeployment($root, $smoke, useEnvironment: false);
                throw new \LogicException('The worker should reject the deployment.');
            } catch (RuntimeException $error) {
                expect(is_file($marker) && str_contains($error->getMessage(), 'Maintenance mode is still active'),
                    'Failed or stale smoke tests leave the site in maintenance.');
            }
        }
        expect(checkPendingDeployment($root, static fn (): int => 0, useEnvironment: false) === 0 && !is_file($marker),
            'A successful smoke test clears the deployment marker.');
        expect(checkPendingDeployment($root, $unexpected, useEnvironment: false) === 0, 'No marker means no deployment smoke test.');
    } finally {
        ob_end_clean();
        foreach ([$marker, $root . '/.env', $root . '/cron.php'] as $fixture) {
            if (is_file($fixture)) {
                unlink($fixture);
            }
        }
        rmdir($root);
    }
}

function exerciseFlightPhases(Cache $cache): void
{
    $airports = new Airports(new FakeHttp([]), $cache);
    $now = time();
    $base = ['cid' => 1300, 'aircraft' => 'A320', 'logon_time' => gmdate('c', $now - 600), 'departure' => 'EDDH', 'arrival' => 'EGLL'];
    $estimate = static function (int $offset, array $values, array $previous = []) use ($base, $now, $airports): array {
        $stamp = $now + $offset;
        return FlightPhase::vatsim($base + ['last_updated' => gmdate('c', $stamp)] + $values, $previous, $airports, $stamp);
    };
    $hamburg = ['latitude' => 53.6304, 'longitude' => 9.9882];
    $heathrow = ['latitude' => 51.47, 'longitude' => -0.4619];
    $parked = $estimate(0, $hamburg + ['altitude' => 53, 'groundspeed' => 0]);
    $push = $estimate(20, ['latitude' => 53.63045, 'altitude' => 53, 'groundspeed' => 3] + $hamburg, $parked);
    $rolling = ['latitude' => 53.63065, 'altitude' => 53, 'groundspeed' => 5] + $hamburg;
    $repeat = $estimate(20, $rolling, $push);
    $confirmed = $estimate(40, $rolling, $push);
    $hold = $estimate(50, ['groundspeed' => 0] + $rolling, $confirmed);
    expect(!isset($push['confirmed_off_blocks_at']) && $repeat === $push && $hold['confirmed_off_blocks_at'] === $now + 20
        && !isset($estimate(55, $rolling, ['identity' => ['new']] + $hold)['confirmed_off_blocks_at']),
        'Use the first movement after a distinct taxi fix confirms it, retain it at taxi stops, and reset it for a new flight.');
    $jumped = ['latitude' => 53.65] + $rolling;
    $jump = $estimate(40, $jumped, $push);
    expect(!isset($estimate(60, ['groundspeed' => 0] + $jumped, $jump)['confirmed_off_blocks_at'])
        && !isset($estimate(201, $rolling, $push)['confirmed_off_blocks_at']),
        'A reposition or a gap in telemetry cannot confirm an earlier movement.');
    $tracker = ['sample' => $hold];
    $preflight = ['vamsys' => ['session' => '501', 'departure' => 'EDDH', 'arrival' => 'EGLL', 'phase' => 'Preflight',
        'off_blocks_at' => $hold['confirmed_off_blocks_at'], 'off_blocks_confirmed' => true, 'off_source' => 'VATSIM'], 'vatsim' => $tracker];
    $map = ['bookingId' => 501, 'booking' => ['callsign' => 'EXV501'], 'departureAirport' => ['icao' => 'EDDH'],
        'arrivalAirport' => ['icao' => 'EGLL'], 'progress' => ['currentPhase' => 'Pushing Back',
            'atd' => gmdate(DATE_ATOM, $now + 100)]];
    $vamsys = new Vamsys(new FakeHttp([]), $cache, 'fixture-pushback', 'fixture-secret', 'ops:read');
    $report = static fn (string $message) => throw new RuntimeException($message);
    $feeds = new FlightFeeds(['EXV501' => $preflight], ['EXV'], $report, $now + 120, 10, 8);
    $feeds->readVamsys([$map], $vamsys);
    $pushback = $feeds->rows['EXV501'] + ['vatsim' => $tracker];
    $observed = FlightForecast::actualDeparture($pushback);
    expect(FlightForecast::actualDeparture($preflight) === null
        && $observed === ['label' => 'AOBT', 'value' => gmdate('Hi\Z', $now + 20)]
        && FlightForecast::source($pushback, $observed['label']) === 'VATSIM'
        && FlightForecast::offBlocksAt(['vamsys' => $pushback['vamsys']]) === $now + 20,
        'Release the earlier confirmed network time after Pegasus leaves preflight and retain it across a feed gap.');
    $legacy = ['vamsys' => array_diff_key($pushback['vamsys'], ['off_blocks_confirmed' => true]),
        'vatsim' => ['sample' => ['off_blocks_at' => $now + 20]]];
    expect(FlightForecast::offBlocksAt($legacy) === $now + 120 && FlightForecast::source($legacy, 'AOBT') === 'vAMSYS',
        'An earlier unconfirmed observation from an old snapshot cannot displace a Pegasus report.');
    $oldFix = $pushback;
    $oldFix['vamsys']['off_blocks_at'] = $oldFix['vatsim']['sample']['confirmed_off_blocks_at'] = $now - 61;
    expect(FlightForecast::offBlocksAt($oldFix) === $now + 120,
        'Ignore both live and cached network movement more than three minutes before Pegasus pushback.');
    $nearby = ['ivao' => ['sample' => ['confirmed_off_blocks_at' => $now - 60]]] + $oldFix;
    expect(FlightForecast::offBlocksObservation($nearby) === ['stamp' => $now - 60, 'source' => 'IVAO'],
        'Accept a confirmed IVAO observation within the same timing window.');
    $nearby['ivao']['provisional'] = true;
    expect(FlightForecast::offBlocksAt($nearby) === $now + 120,
        'A provisional network match cannot refine the Pegasus observation.');
    $nearby['vatsim']['sample']['confirmed_off_blocks_at'] = $now + 130;
    expect(FlightForecast::offBlocksAt($nearby) === $now + 120,
        'Keep the earlier Pegasus pushback when network movement was confirmed later.');
    $map['progress']['currentPhase'] = 'Taxiing to runway';
    $feeds = new FlightFeeds(['EXV501' => $pushback], ['EXV'], $report, $now + 180, 10, 8);
    $feeds->readVamsys([$map], $vamsys);
    $tracksWithTakeoff = ['vatsim' => ['sample' => ['takeoff_at' => $now + 200, 'airborne' => true] + $hold]];
    $timesWithAtd = new FlightTimes(new Flight($feeds->rows['EXV501'] + $tracksWithTakeoff), true);
    expect($feeds->rows['EXV501']['vamsys']['vamsys_off_blocks_at'] === $now + 120
        && $timesWithAtd->details['AOBT']['value'] === gmdate('Hi\Z', $now + 20)
        && str_contains($timesWithAtd->details['AOBT']['description'], 'Source: VATSIM')
        && $timesWithAtd->details['ATOT']['value'] === gmdate('Hi\Z', $now + 200),
        'Retain the first Pegasus phase and nearby network AOBT when vAMSYS also reports ATD.');
    $map['progress']['currentPhase'] = 'Climbing';
    $feeds = new FlightFeeds([], ['EXV'], $report, $now + 200, 10, 8);
    $feeds->readVamsys([$map], $vamsys);
    expect(FlightForecast::actualDeparture($feeds->rows['EXV501'] + $tracksWithTakeoff) === null,
        'A Pegasus flight first seen airborne has no observed gate departure.');
    $departing = $estimate(60, $hamburg + ['altitude' => 53, 'groundspeed' => 80], $parked);
    $justAirborne = $estimate(90, ['latitude' => 53.59, 'longitude' => 9.95, 'altitude' => 1800, 'groundspeed' => 185], $departing);
    $climbing = $estimate(120, ['latitude' => 53, 'longitude' => 9, 'altitude' => 15000, 'groundspeed' => 240], $departing);
    $cruise = $estimate(180, ['latitude' => 52, 'longitude' => 2, 'altitude' => 15000, 'groundspeed' => 290], $climbing);
    $inbound = $estimate(240, ['latitude' => 51.52, 'longitude' => -0.1, 'altitude' => 2200, 'groundspeed' => 145], $cruise);
    $landing = $estimate(300, $heathrow + ['altitude' => 180, 'groundspeed' => 110], $inbound);
    $taxi = $estimate(360, $heathrow + ['altitude' => 83, 'groundspeed' => 12], $landing);
    $stopped = $estimate(420, $heathrow + ['altitude' => 83, 'groundspeed' => 0], $taxi);
    $arrived = $estimate(480, $heathrow + ['altitude' => 83, 'groundspeed' => 0], $stopped);
    expect(array_column([$parked, $departing, $climbing, $cruise, $inbound, $landing, $taxi, $stopped, $arrived], 'phase')
        === ['Preflight', 'Departing', 'Climbing', 'Cruising', 'Arriving', 'Landing', 'Taxiing to gate', 'Taxiing to gate', 'Arrived'],
        'VATSIM estimates use airport position, speed, altitude trend and the current flight session.');
    expect($estimate(540, $heathrow + ['altitude' => 83, 'groundspeed' => 0])['phase'] === null,
        'A stationary pilot first seen at the destination is not assumed to have arrived.');
    expect($parked['route_progress'] === 0 && $cruise['route_progress'] > 0
        && $cruise['route_progress'] < $landing['route_progress'] && $landing['route_progress'] === 99
        && $arrived['route_progress'] === 100
        && $estimate(540, ['altitude' => 15000, 'groundspeed' => 290])['route_progress'] === null,
        'Estimate route progress from position and show completion only after a confirmed arrival.');
    $latePegasus = $legacy;
    $latePegasus['vatsim']['sample'] = $justAirborne;
    $lateTimes = new FlightTimes(new Flight($latePegasus), true);
    expect($justAirborne['takeoff_at'] === $now + 90 && $cruise['takeoff_at'] === null
        && !isset($justAirborne['confirmed_off_blocks_at']) && !isset($lateTimes->details['AOBT'])
        && !isset($estimate(540, ['altitude' => 15000, 'groundspeed' => 290])['confirmed_off_blocks_at'])
        && $lateTimes->details['ATOT']['value'] === gmdate('Hi\Z', $now + 90),
        'A first fix on the takeoff roll and a Pegasus taxi report after observed takeoff cannot create an AOBT.');
    $sources = ['vatsim' => true, 'vamsys' => true];
    $times = static fn (array $row) => new FlightTimes(Flight::fresh($row, $sources), true);
    expect($times(['vatsim' => ['sample' => $parked, 'eobt' => '2315Z']])->departure['value'] === '2315Z'
        && $times(['vatsim' => ['sample' => $parked]])->departure === null,
        'Use the filed off-block time before takeoff and leave missing schedules empty.');
    expect($climbing['eta'] === null && $cruise['eta'] === null && is_int($inbound['eta'])
        && $times(['vatsim' => ['sample' => $inbound, 'taxi_in' => 8]])->arrival['label'] === 'ETA'
        && FlightPhase::filedArrival('2315', '0145') === '0100Z',
        'Estimate the airborne arrival and handle midnight in the flight-plan fallback.');
    expect($landing['landing_at'] === null && $arrived['landing_at'] === $now + 360
        && $times(['vatsim' => ['sample' => $arrived]])->details['ALDT']['value'] === gmdate('Hi', $now + 360) . 'Z'
        && $times(['vatsim' => ['sample' => $arrived], 'vamsys' => ['landed' => true, 'ata' => '1240Z']])->arrival['label'] === 'ATA',
        'Keep the first observed arrival, prefer a reported ATA and avoid treating the approach as a touchdown.');
    expect(FlightPhase::vamsys(['progress' => ['currentPhase' => 'Preflight']]) === 'Preflight'
        && FlightPhase::vamsys(['progress' => ['currentPhase' => 'Pushing Back']]) === 'Pushing Back',
        'Keep the flight phase label supplied by vAMSYS.');
    $tracker = ['flight_id' => 22, 'origin' => 'EDDH', 'final_destination' => 'EGLL', 'lat' => 53, 'lon' => 10];
    $first = FlightPhase::sayIntentions($tracker + ['altitude_agl' => 0, 'altitude' => 53], [], $now);
    $second = FlightPhase::sayIntentions($tracker + ['altitude_agl' => 2200, 'altitude' => 2350], $first, $now + 60);
    $ground = $tracker + ['altitude_agl' => 0, 'altitude' => 53];
    $wind = FlightPhase::sayIntentions(['airspeed' => 15, 'lat' => 53.00002] + $ground, $first, $now + 30);
    expect(!$wind['off_blocks'] && $wind['stand_since'] === $now, 'Ignore wind and small SI position jitter.');
    $stale = FlightPhase::sayIntentions($ground, $first, $now + 181);
    $missing = FlightPhase::sayIntentions(['lon' => null] + $ground, $first, $now + 60);
    expect($stale['stand_since'] === $now + 181 && !isset($missing['stand_since']),
        'Never count stale or missing coordinates as evidence of a stable stand position.');
    $rolling = FlightPhase::sayIntentions(['airspeed' => 0, 'lat' => 53.00004] + $ground, $wind, $now + 60);
    expect($rolling['off_blocks'], 'Measure cumulative displacement even with zero indicated airspeed.');
    $hold = FlightPhase::sayIntentions(['airspeed' => 0] + $ground, $rolling, $now + 120);
    expect($hold['off_blocks'] && !FlightPhase::sayIntentions(['flight_id' => 23] + $ground, $hold, $now + 180)['off_blocks'],
        'Remember movement through a taxi stop only for the same SI flight.');
    $trackerLanded = FlightPhase::sayIntentions($tracker + ['altitude_agl' => 0, 'altitude' => 83, 'landing_rate' => -160], $second, $now + 120);
    expect($first['phase'] === 'On ground' && $second['phase'] === 'Climbing',
        'Use relative height and a trend for SayIntentions-only flights without guessing pushback.');
    expect($trackerLanded['landing_at'] === $now + 120, 'Use an observed SI landing when the tracker reports a landing rate.');
}

function exerciseEmptyIncomingTelex(string $directory): void
{
    $http = new FakeHttp(['Hoppie poll' => [
        "ok {EXVEMPTY telex {}} {EXVEMPTY telex { \t\r\n }}",
        'ok ' . str_repeat('{EXVEMPTY telex {}} ', 16) . '{EXVEMPTY telex {CONTACT DISPATCH}}',
    ]]);
    $cache = new Cache($directory);
    $log = new OpsLog($directory);
    $requests = new Requests(new Hoppie($http, 'fixture', ['EMPT']), new Vatsim($http, $cache), ['EXV'],
        static fn (string $message) => throw new RuntimeException($message), new Settings($directory), $cache, $log);
    expect($requests->poll('EMPT') && $log->history('EXVEMPTY', ['EMPT']) === [],
        'Ignore empty and whitespace-only TELEX without recording or replying.');
    $batch = $requests->receive('EMPT');
    expect(array_column($batch, 'text') === ['CONTACT DISPATCH']
        && count($log->history('EXVEMPTY', ['EMPT'])) === 1 && count($http->calls) === 2,
        'Empty TELEX do not consume incoming limits or hide a later real message.');
}

function exerciseHoppiePollRecovery(string $directory): void
{
    $file = $directory . '/poll-warning.log';
    $previous = ini_set('error_log', $file);
    try {
        $http = new FakeHttp([
            'Hoppie poll' => [
                'ok',
                "ok {bad PRIVATE}\n{12 exv9pa TELEX {TEST}} {invalid {EXV999 telex {LOGON}}}"
                    . '{EXV9PB telex {KEEP {NESTED} TEXT}} {EXV998 telex PRIVATE}',
                'ok {EXV922 telex {FIRST}} {EXV998 telex {PRIVATE {EXV999 telex {TEST}}',
                'ok {EXV923 telex {SECOND}} PRIVATE {EXV999 telex {TEST}}',
                'ok {bad PRIVATE} {also malformed}',
                'ok {EXV998 telex {PRIVATE {EXV999 telex {TEST}}',
                'error PRIVATE {EXV999 telex {TEST}}',
            ],
            'Hoppie ping' => ['ok {EXV EXV9PA}'],
            'Hoppie telex' => ['ok'],
        ]);
        $client = new Hoppie($http, 'fixture', ['EXV']);
        expect($client->poll('EXV') === [] && !is_file($file), 'An empty poll is a normal success.');
        $cache = new Cache($directory);
        $log = new OpsLog($directory);
        $settings = new Settings($directory);
        $settings->setTelexEnabled('TEST', true);
        $requests = new Requests($client, new Vatsim($http, $cache), ['EXV'],
            static fn (string $message) => throw new RuntimeException($message), $settings, $cache, $log);
        $batch = $requests->receive('EXV');
        expect(array_column($batch, 'from') === ['EXV9PA', 'EXV9PB']
            && array_column($batch, 'text') === ['TEST', 'KEEP {NESTED} TEXT'],
            'Recover only complete top-level packets, in order, with or without a message ID.');
        $requests->respond(['EXV' => $batch]);
        expect(count($http->calls) === 4 && end($http->calls)['form']['to'] === 'EXV9PA'
            && count($log->history('EXV9PB', ['EXV'])) === 1 && !$log->history('EXV999', ['EXV']),
            'Process recovered mail once without storing or replying to nested commands.');
        foreach (['FIRST', 'SECOND'] as $text) {
            expect(array_column($client->poll('EXV'), 'text') === [$text],
                'Keep the valid prefix but never guess a boundary after truncation or stray text.');
        }
        foreach (range(1, 3) as $attempt) {
            try {
                $client->poll('EXV');
                throw new RuntimeException('An unusable poll must still fail.');
            } catch (ApiFailure $error) {
                expect($error->service === 'Hoppie poll EXV' && !str_contains($error->getMessage(), 'PRIVATE'),
                    'Keep the existing station failure path without response data.');
            }
        }
        $warnings = file_get_contents($file);
        expect(substr_count($warnings, 'Hoppie poll at EXV:') === 3
            && str_contains($warnings, 'kept 2 messages, skipped 3 malformed frames')
            && substr_count($warnings, 'discarded ambiguous remainder') === 2
            && !preg_match('/PRIVATE|EXV9|NESTED|LOGON|TEST|fixture/', $warnings),
            'Log one content-free warning per partial poll.');
    } finally {
        ini_set('error_log', (string) $previous);
        if (is_file($file)) {
            unlink($file);
        }
    }
}

function exerciseHoppiePresenceCache(Cache $cache): void
{
    $http = new FakeHttp([
        'Hoppie ping' => ['ok {EXV EXV801}', 'ok {EXV EXV802}', 'ok {EXV}', 'ok {EXV EXV801}'],
        'Hoppie telex' => ['ok'],
    ]);
    $first = new Hoppie($http, 'presence-test', ['EXV'], $cache);
    $routes = ['EXV801' => 'EXV', 'EXV802' => 'EXV'];
    $first->refreshPresence('EXV', $routes);
    $second = new Hoppie($http, 'presence-test', ['EXV'], $cache);
    expect($http->calls[0]['form']['packet'] === 'EXV EXV801 EXV802'
        && $second->cachedPresence('EXV', 'EXV802') === 'offline' && $second->send('EXV', 'EXV801', 'TEST')
        && array_column($http->calls, 'service') === ['Hoppie ping', 'Hoppie telex'],
        'A single batch ping shares both online and offline results with the next request.');
    $second->refreshPresence('EXV', $routes);
    $third = new Hoppie($http, 'presence-test', ['EXV'], $cache);
    expect(count($http->calls) === 3 && $third->cachedPresence('EXV', 'EXV801') === 'offline'
        && $third->cachedPresence('EXV', 'EXV802') === 'online',
        'A worker run renews presence even if the previous results have not expired yet.');
    $key = 'hoppie-presence:' . hash('sha256', 'presence-test') . ':EXV:EXV802';
    $cache->expire($key);
    expect(!$third->send('EXV', 'EXV802', 'TEST') && count($http->calls) === 4
        && $third->rejection() === 'Could not send TELEX to EXV802. Callsign no longer online.',
        'Recheck an expired presence result, block the offline send and explain why.');
    expect($third->unavailableReason('EXV', 'EXV801', receivedFromRecipient: true) === null && count($http->calls) === 5,
        'An incoming pilot request can refresh a cached negative result.');

    $manyRoutes = array_fill_keys(array_map(static fn (int $number): string => 'EXV' . $number, range(1, 40)), 'EXV');
    $manyRoutes['EXC1'] = 'EXC';
    $http = new FakeHttp(['Hoppie ping' => ['ok {EXV EXC EXV40 EXC1}']]);
    $presence = (new Hoppie($http, 'presence-test', ['EXV', 'EXC']))->refreshPresence('EXV', $manyRoutes);
    expect(count($http->calls) === 1 && count(explode(' ', $http->calls[0]['form']['packet'])) === 43
        && $presence['EXV40'] === 'online' && $presence['EXC1'] === 'online' && $presence['EXV1'] === 'offline',
        'Use a single presence ping across routed stations even when there are more than 30 callsigns.');

    $health = new Hoppie($http, 'health-test', ['EXV', 'EXC'], $cache);
    $snapshot = ['sources' => ['vatsim' => true, 'vamsys' => true]];
    $health->recordPresenceRefresh('EXV', []);
    expect(opsDataOutdated($snapshot, [$health]), 'A missing refresh for one ground station triggers the data warning.');
    $health->recordPresenceRefresh('EXC', []);
    expect(!opsDataOutdated($snapshot, [$health]) && opsDataOutdated(null, [$health])
        && opsDataOutdated(['sources' => ['vatsim' => false]], [$health]),
        'Clear the warning only when the flight snapshot and all ground-station checks are fresh.');
    $cache->expire('hoppie-presence:' . hash('sha256', 'health-test') . ':EXC:');
    expect(opsDataOutdated($snapshot, [$health]), 'Let the ground-station freshness marker expire when the worker stops refreshing it.');
}

function exerciseHoppieSubnetworkThrottle(Cache $cache): void
{
    $http = new FakeHttp([
        'Hoppie ping' => ['ok {EXVOPS EXV801}'],
        'Hoppie IVAO ping' => ['ok {EXVOPS EXV801}'],
        'Hoppie IVAO telex' => [new ApiFailure('Rate limited', 429, retryAfter: '180')],
        'Hoppie telex' => ['ok'],
    ]);
    $vatsim = new Hoppie($http, 'fixture-vatsim', ['EXVOPS'], $cache, throttle: new HoppieThrottle($cache));
    $ivao = new Hoppie($http, 'fixture-ivao', ['EXVOPS'], $cache, network: Hoppie::IVAO, throttle: new HoppieThrottle($cache));
    $vatsim->refreshPresence('EXVOPS', ['EXV801' => 'EXVOPS']);
    expect($ivao->cachedPresence('EXVOPS', 'EXV801') === null, 'Reachability does not carry over to another Hoppie subnetwork.');
    $before = time();
    expect(!$ivao->send('EXVOPS', 'EXV801', 'TEST') && $ivao->wasBlockedBeforeSend(), 'HTTP 429 produces a known rejection.');
    $until = $cache->cached('hoppie:backoff')['until'] ?? 0;
    expect($until >= $before + 180, 'Honor Retry-After on HTTP 429.');
    expect(!$vatsim->send('EXVOPS', 'EXV801', 'TEST') && count($http->calls) === 3,
        'A separate transport on the same host honors the same Hoppie pause.');
    expect(array_column(array_column($http->calls, 'form'), 'logon') === ['fixture-vatsim', 'fixture-ivao', 'fixture-ivao'],
        'Each request uses the credentials for its selected subnetwork.');
    $cache->expire('hoppie:backoff');
    expect($vatsim->send('EXVOPS', 'EXV801', 'TEST'), 'Resume sending when the shared pause expires.');
}

function exerciseMissingHoppieRoute(Cache $cache, OpsLog $log): void
{
    foreach ([
        [Hoppie::VATSIM, Hoppie::IVAO, 'vatsim', 'Hoppie IVAO ping', 'EXV901'],
        [Hoppie::IVAO, Hoppie::VATSIM, 'ivao', 'Hoppie ping', 'EXV902'],
    ] as [$expected, $other, $source, $ping, $callsign]) {
        $station = 'EXVOPS';
        $http = new FakeHttp([$ping => ["ok {{$station} {$callsign}}"]]);
        $client = new Hoppie($http, 'other-logon-' . $source, [$station], $cache, network: $other);
        $clients = [$other => $client];
        $client->refreshPresence($station, [$callsign => $station]);
        expect($client->cachedPresence($station, $callsign) === 'online', 'The same callsign is reachable in the other subnetwork.');

        $route = ActiveFlights::hoppieRoute([$source => []]);
        $available = array_keys(Hoppie::forRoute($clients, $route));
        expect($route === $expected && $available === [] && hoppiePresence($clients, $station, $callsign, $route) === null
            && !in_array(null, hoppieOptions($clients, $station, $callsign, $route), true),
            'With the correct logon missing, neither cached presence nor the composer may fall back to the other subnetwork.');
        try {
            $log->prepareDispatch(['station' => $station, 'aircraft' => $callsign], 'TEST', 'fixture-actor', bin2hex(random_bytes(16)),
                [$other], hoppieNetworks: $available);
            throw new RuntimeException('An unavailable Hoppie route was accepted by the server.');
        } catch (\InvalidArgumentException $expectedError) {
            expect($log->history($callsign, [$station]) === [] && count($http->calls) === 1,
                'Reject a crafted request for the other subnetwork before logging or sending any TELEX.');
        }
    }
}

function exercisePilotCommands(Settings $settings, Cache $cache, string $directory, \Closure $report): void
{
    $delivery = new DeliveryState($directory);
    $cache->expire('vatsim');
    $settings->setTelexEnabled('LOGON', false);
    $settings->setTelexEnabled('arrival_info', false);
    $settings->setTelexEnabled('departure_info', false);
    $settings->saveTelexText('HELP', 'Ops guide');
    $settings->saveTelexText('LOGON', 'Grüße an Bord');
    $settings->saveTelexText('dep_remark', 'Check the company briefing');
    $now = gmdate('dHi') . 'Z';
    $http = new FakeHttp([
        'Hoppie poll' => ['ok {EXV401 telex {HELP}} {EXV401 telex {LOGON}} {EXV401 telex {LOGIN}} {EXV401 telex {START}} '
            . '{EXV401 telex {VATSIM}} {EXV401 telex {FRIENDS}} {EXV401 telex {ARRINFO}} {EXV401 telex {STANDINFO}} {EXV401 telex {STANDINFO}} '
            . '{EXV401 telex {DEPINFO}} {EXV401 telex {METAR EDDF}}', 'ok {EXV401 telex {HELP}} {EXV401 telex {START}}'],
        'Hoppie ping' => ['ok {EXV EXV401}'],
        'Hoppie telex' => array_fill(0, 15, 'ok'),
        'VATSIM feed' => [[
            'pilots' => [
                ['callsign' => 'EXV401', 'name' => 'Müller', 'flight_plan' => ['departure' => 'EDDH', 'arrival' => 'EGLL', 'aircraft' => 'A320']],
                ['callsign' => 'EXV401A', 'name' => '1234567', 'flight_plan' => ['departure' => 'EDDH', 'arrival' => 'EGLL']],
            ],
            'atis' => [],
        ]],
        'UKCP stand catalog' => [['EGLL' => [['id' => 508, 'identifier' => '512A']]]],
        'UKCP assignments' => [[['callsign' => 'EXV401', 'stand_id' => 508, 'assignment_source' => 'system_auto']]],
        'VATSIM METAR' => ["EGLL {$now} 22005KT CAVOK 10/04 Q1013", "EDDH {$now} 22005KT CAVOK 10/04 Q1013",
            "EDDF {$now} 22005KT CAVOK 10/04 Q1013"],
    ]);
    $vatsim = new Vatsim($http, $cache);
    $hoppie = new Hoppie($http, 'test-logon', ['EXV']);
    $routes = ['EXV' => 'EXV'];
    $arrivals = new Arrivals(null, $vatsim, $hoppie, $settings, $delivery, Config::load($directory, useEnvironment: false),
        $routes, new Ukcp($http, $cache), $report);
    $departures = new Departures($vatsim, new Airports($http, $cache), $hoppie, $settings, $delivery, $routes, $report);
    $map = static fn (): array => [['booking' => ['callsign' => 'EXV403'],
        'departureAirport' => ['icao' => 'EDDF'], 'arrivalAirport' => ['icao' => 'EDDM']]];
    $tracker = static fn (): array => [
        ['flight_icao' => 'EXV401', 'origin' => 'LEBL', 'final_destination' => 'LEMD'],
        ['flight_icao' => 'EXV402X', 'origin' => 'EKCH', 'final_destination' => 'EDDL'],
        ['flight_icao' => 'OTHER1', 'origin' => 'EGKK', 'final_destination' => 'LEMD'],
        ...array_map(static fn (int $number): array => ['flight_icao' => "EXV{$number}", 'origin' => 'EHAM',
            'final_destination' => 'EGLL'], range(410, 416)),
    ];
    $requests = new Requests($hoppie, $vatsim, ['EXV'], $report, $settings, $cache, null, $map, $tracker, $arrivals, $departures);
    $requests->poll('EXV');
    $packets = array_map(static fn (array $call): string => $call['form']['packet'],
        array_values(array_filter($http->calls, static fn (array $call): bool => $call['service'] === 'Hoppie telex')));
    $all = implode("\n", $packets);
    $help = implode("\n", array_filter($packets, static fn (string $packet): bool =>
        str_starts_with($packet, "SYSINFO FROM EXV\n\nACARS COMMANDS")));
    expect(str_contains($help, 'OPS GUIDE') && str_contains($help, 'METAR ICAO') && !str_contains($help, 'LOGON')
        && !str_contains($help, 'ONLINE') && !in_array("SYSINFO FROM EXV\n\nGRUESSE AN BORD\nSEND *HELP*\nFOR AVAIL COMMANDS.\n\nEND", $packets, true)
        && !in_array("SYSINFO FROM EXV\n\nLOGON OK. SEND *HELP*\nFOR AVAIL COMMANDS.\n\nEND", $packets, true),
        'HELP and request handling honor the enabled commands and their custom text.');
    expect(str_contains($all, "FLTINFO FROM EXV\n\nFLIGHT  DEP  ARR  NAME\nEXV401  EDDH EGLL MUELLE\nEXV401A EDDH EGLL\n")
        && str_contains($all, "PAGE 1/2\nFLIGHT  DEP  ARR  NETW\nEXV401  EDDH EGLL VATSIM\nEXV401A EDDH EGLL VATSIM\nEXV402X EKCH EDDL SI\nEXV403  EDDF EDDM VAMSYS")
        && str_contains($all, "PAGE 2/2\nFLIGHT  DEP  ARR  NETW")
        && !str_contains($all, '1234567') && !str_contains($all, 'OTHER1') && !str_contains($all, 'LEBL'),
        'Use names or source labels, preserve aligned routes and repeat the column headers on subsequent pages.');
    expect(substr_count($all, "STANDINFO FROM EXV\n\nEGLL EXPECT 512A.\nUKCP AUTO\nSUBJECT TO ATC") === 1
        && str_contains($all, 'GATE  512A') && array_count_values(array_column($http->calls, 'service'))['UKCP assignments'] === 1,
        'Share one UKCP lookup across ARRINFO without ATIS and duplicate STANDINFO requests.');
    expect($arrivals->assignedStand('EGLL', 'EXV401A') === null && $arrivals->assignedStand('EDDH', 'EXV401') === null,
        'Ignore assignments for another callsign or airport.');
    $cache->expire('telex-command:EXV401:STANDINFO:');
    $ivaoHttp = new FakeHttp([
        'Hoppie IVAO poll' => ['ok {EXV401 telex {STANDINFO}}'],
        'Hoppie IVAO ping' => ['ok {EXV EXV401}'],
        'Hoppie IVAO telex' => ['ok'],
    ]);
    $ivaoClient = new Hoppie($ivaoHttp, 'fixture-ivao', ['EXV'], network: Hoppie::IVAO);
    (new Requests($ivaoClient, $vatsim, ['EXV'], $report, $settings, $cache, arrivals: $arrivals))->poll('EXV');
    expect(in_array(frameTelex('EXV', 'VATSIM UK ONLY.', 'STANDINFO'), array_column(array_column($ivaoHttp->calls, 'form'), 'packet'), true),
        'Never forward VATSIM stands to the same callsign on IVAO.');
    $cache->expire('ukcp-stands');
    $cache->expire('ukcp-stands-daily-refresh');
    expect(str_contains($all, 'ARRINFO FROM EXV') && str_contains($all, 'DEPINFO FROM EXV')
        && str_contains($all, "RMK   CHECK THE COMPANY\nBRIEFING") && str_contains($all, "METAR FROM EXV\n\nMETAR EDDF"),
        'Explicit info requests and METAR work independently of scheduled notifications.');
    foreach ($packets as $packet) {
        expect(strlen($packet) <= 220 && max(array_map('strlen', explode("\n", $packet))) <= 24
            && str_ends_with($packet, "\n\nEND"),
            'Pilot command replies fit within the packet and line limits.');
    }
    try {
        $settings->setTelexEnabled('METAR', false);
        throw new RuntimeException('METAR must always be available.');
    } catch (\InvalidArgumentException $expected) {
        expect($settings->telexEnabled('METAR'), 'METAR remains available.');
    }
    foreach (['LOGON', 'arrival_info', 'departure_info'] as $name) {
        $settings->setTelexEnabled($name, true);
    }
    $settings->saveTelexText('HELP', 'DISPATCH OPERATIONS HELP');
    $cache->expire('telex-command:EXV401:HELP:');
    $firstCall = count($http->calls);
    $requests->respond(['EXV' => $requests->receive('EXV') ?? []], board: []);
    $helpPages = array_column(array_column(array_filter(array_slice($http->calls, $firstCall),
        static fn (array $call): bool => $call['service'] === 'Hoppie telex'), 'form'), 'packet');
    expect(array_shift($helpPages) === "SYSINFO FROM EXV\n\nLINK ACTIVE. SEND *HELP*\nFOR AVAIL COMMANDS.\n\nEND",
        'START uses the LOGON switch and reports previously confirmed Hoppie presence.');
    expect(count($helpPages) === 2
        && str_starts_with($helpPages[0], "SYSINFO FROM EXV\n\nACARS COMMANDS 1/2\n")
        && str_starts_with($helpPages[1], "SYSINFO FROM EXV\n\nACARS COMMANDS 2/2\n"),
        'Number the HELP pages directly in the title.');
    preg_match_all('/^([A-Z]+(?:\/[A-Z]+)?)(?: ICAO)? - /m', implode("\n", $helpPages), $listed);
    expect($listed[1] === ['ARRINFO', 'CONX', 'DEPINFO', 'FRIENDS', 'HELP', 'LOGON/START', 'METAR', 'STANDINFO', 'TEST', 'VATSIM']
        && !str_contains(implode('', $helpPages), '*')
        && max(array_map('strlen', $helpPages)) <= Hoppie::TELEX_MAX_LENGTH,
        'List enabled commands alphabetically, combine LOGON and START, and omit LOGIN.');
    foreach (['HELP', 'LOGON', 'dep_remark'] as $name) {
        $settings->saveTelexText($name, Settings::TELEX_TEXT[$name]['text']);
    }
    $settings->setTelexEnabled('HELP', false);
    $noHelpHttp = new FakeHttp([
        'Hoppie poll' => ['ok {EXV498 telex {LOGON}} {EXV499 telex {LOGON}}'],
        'Hoppie ping' => ['ok {EXV EXV498}', 'ok {EXV EXV499}'],
        'Hoppie telex' => ['ok', 'ok'],
    ]);
    $noHelp = new Hoppie($noHelpHttp, 'fixture-without-help', ['EXV']);
    $noHelp->refreshPresence('EXV', ['EXV498' => 'EXV']);
    (new Requests($noHelp, $vatsim, ['EXV'], $report, $settings, $cache))->poll('EXV');
    $noHelpPackets = array_column(array_column(array_filter($noHelpHttp->calls,
        static fn (array $call): bool => $call['service'] === 'Hoppie telex'), 'form'), 'packet');
    expect($noHelpPackets === ["SYSINFO FROM EXV\n\nLINK ACTIVE.\n\nEND", "SYSINFO FROM EXV\n\nLOGON OK.\n\nEND"],
        'Omit the HELP hint for both already-online and newly online callsigns when the command is disabled.');
    $settings->setTelexEnabled('HELP', true);
    $cache->expire('vatsim');
}

function exerciseWeatherTelexFormatting(WorkerState $workerState): void
{
    $header = ['FLT   EXV350', 'ACFT  A359', 'STA   1011Z', 'ETA   0717Z',
        'RWY   ADVS 122.800', 'GATE  Y/D', 'BELT  4'];
    $weather = 'EDDL 210620Z AUTO 23004KT 9000 SHRA FEW004 BKN010 08/07 Q1008';
    $remark = 'THANK YOU FOR FLYING WITH US';
    $message = telexWithWeather('EXV', 'ARRINFO', $header, $weather, $remark, false);
    expect(str_ends_with($message, "\nWX    EDDL 210620Z AUTO\n23004KT 9000 SHRA FEW004\nBKN010 08/07 Q1008"
        . "\nRMK   THANK YOU FOR\nFLYING WITH US\n\nEND") && strlen($message) <= 220
        && str_starts_with($message, "ARRINFO FROM EXV\n\n")
        && max(array_map('strlen', explode("\n", $message))) <= 24,
        'Wrap weather and remarks at 24 characters without indenting continuation lines.');
    $longWeather = $weather . ' TEMPO 3000 SHRA BKN006';
    $singleLine = telexWithWeather('EXV', 'ARRINFO', $header, $longWeather, str_repeat('THANK YOU ', 4) . 'PILOTS', true);
    expect(!str_contains($singleLine, "\n") && strlen($singleLine) <= 220
        && str_starts_with($singleLine, 'ARRINFO FROM EXV / FLT EXV350 / ACFT A359')
        && str_ends_with($singleLine, ' / WX ' . $longWeather . ' / END'),
        'Drop the entire remark when the packet would be too long and keep the METAR intact.');
    expect(!str_contains(telexWithWeather('EXV', 'ARRINFO', $header, $weather, '', false), 'RMK'), 'Omit an empty configured remark.');

    foreach ([false, true] as $singleLine) {
        $withoutWeather = telexWithWeather('EXV', 'ARRINFO', ['FLT   EXV350'], '', 'THANK YOU', $singleLine, 'FL070');
        $separator = $singleLine ? ' / ' : "\n";
        $transition = $singleLine ? 'TRL FL070' : 'TRL   FL070';
        $remarkLine = $singleLine ? 'RMK THANK YOU' : 'RMK   THANK YOU';
        expect(!str_contains($withoutWeather, 'WX ') && str_contains($withoutWeather, $transition . $separator . $remarkLine),
            'Leave out missing weather without losing the transition level or remark in either format.');
    }

    $http = new FakeHttp(['Hoppie ping' => ['ok {EXV EXV350}'], 'Hoppie telex' => ['ok']]);
    $health = new CronHealth($http, $workerState);
    $hoppie = new Hoppie($health, 'test-logon', ['EXV']);
    $oversize = telexWithWeather('EXV', 'ARRINFO', $header, $longWeather . str_repeat(' TEMPO 3000 SHRA BKN006', 5), $remark, true);
    expect(strlen($oversize) > 220 && !$hoppie->send('EXV', 'EXV350', $oversize)
        && str_contains($hoppie->rejection(), '220') && $http->calls === [],
        'Reject an oversized manual TELEX before contacting Hoppie.');
    expect($hoppie->send('EXV', 'EXV350', $oversize, automatic: true)
        && $http->calls[1]['form']['packet'] === $oversize && $hoppie->rejection() === null,
        'Submit the full automatic TELEX and honor the Hoppie acknowledgement.');
    $errors = [];
    $write = static function (string $message) use (&$errors): void { $errors[] = $message; };
    expect($health->notify($write, time()) === 1 && count($errors) === 1
        && str_contains($errors[0], 'EXV350 exceeds 220 characters'),
        'Emit a cron error for an oversized submission even when Hoppie accepts it.');
    expect($health->notify($write, time()) === 0 && count($errors) === 1,
        'Report the individual submission once and keep it out of provider outage tracking.');
}

function exerciseViffUpdates(string $directory, Cache $cache, \Closure $report): void
{
    $cache->expire('vatsim');
    $now = time();
    $base = ['departure' => 'EDDH', 'arrival' => 'EGLL', 'callsign' => 'EXV500', 'cid' => 1300];
    $cleared = $base + ['cdmData' => ['reqTobt' => '1000', 'tobt' => ''], 'ctot' => ''];
    $initial = $base + ['cdmData' => ['tobt' => '093500', 'ctot' => '1010', 'tsat' => '093800', 'depInfo' => '23/NOLGO2A']];
    $equivalent = $base + ['cdmData' => ['tobt' => '093515', 'tsat' => '093830', 'depInfo' => '23/nolgo2a'], 'ctot' => '101000'];
    $noTrigger = $base + ['cdmData' => ['tobt' => '093600', 'depInfo' => '24/NOLGO2A']];
    $changed = $base + ['cdmData' => ['tobt' => '093600', 'depInfo' => '24/NOLGO3A'], 'ctot' => '1020'];
    $restored = $base + ['ctot' => '1020', 'isCdm' => false, 'obt' => '1010', 'tobt' => '1010'];
    $uncertain = $base + ['isCdm' => true, 'cdmData' => ['tobt' => '0940', 'tsat' => '094400', 'depInfo' => '05/NOLGO3A'],
        'ctot' => '1020'];
    $http = new FakeHttp([
        'VATSIM feed' => [[
            'pilots' => [['cid' => 1300, 'callsign' => 'EXV500', 'groundspeed' => 12,
                'latitude' => 53.6304, 'longitude' => 9.9882, 'altitude' => 53,
                'logon_time' => gmdate('c', $now - 180), 'flight_plan' => ['departure' => 'EDDH', 'arrival' => 'EGLL']]],
            'atis' => [],
        ]],
        'vIFF flight lookup' => [
            'null', array_replace($initial, ['departure' => 'EDDF']), $cleared, $initial,
            $equivalent, $noTrigger, $changed, new ApiFailure('vIFF flight lookup: HTTP 404.', 404), $changed, $cleared,
            $restored, $restored, $uncertain, $uncertain, new ApiFailure('vIFF flight lookup: HTTP 401.', 401),
        ],
        'Hoppie telex' => ['ok', 'ok', 'error {rejected}', 'ok', new ApiFailure('Timed out')],
        'Hoppie ping' => ['ok {EXV}', 'ok {EXV EXV500}'],
    ]);
    $settings = new Settings($directory);
    $delivery = new DeliveryState($directory);
    $settings->setAutomaticAcars(true);
    $settings->setFleetFilter(false);
    $ops = new OpsLog($directory);
    $sources = ['vatsim' => true, 'vamsys' => true];
    $logon = gmdate('c', $now - 180);
    $rows = [
        'EXV500' => ['vamsys' => ['session' => 'slot-test-booking', 'network' => 'VATSIM', 'no_live_telex' => true] + $base],
        'EXV500:vatsim' => ['vatsim' => ['session' => $logon, 'viff_session' => Viff::flightSession(['logon_time' => $logon] + $base)] + $base],
    ];
    $ops->registry()->sync($rows, $sources, $now);
    $ops->useFlights(['flights' => $rows, 'sources' => $sources]);
    $vatsim = new Vatsim($http, $cache);
    $airports = new Airports($http, $cache);
    $hoppie = new Hoppie($http, 'test-logon', ['EXV']);
    $routes = ['EXV' => 'EXV'];
    $updates = new ViffUpdates(new Viff($http, $cache, ''), $vatsim, $airports, $hoppie, $settings, $delivery, $routes, $report, $ops);
    $settings->setAutomaticAcars(false);
    $updates->run(['EXV'], [], $now);
    expect($http->calls === [], 'Disabling Automatic TELEX skips vIFF.');
    $settings->setAutomaticAcars(true);
    $updates->run(['EXV'], [], $now);
    expect(array_column($http->calls, 'service') === ['VATSIM feed', 'Hoppie ping'], 'Skip vIFF until Hoppie lists the aircraft.');
    for ($poll = 0; $poll < 16; $poll++) {
        $updates->run(['EXV'], [], $now + 120 * $poll);
    }

    $lookups = array_values(array_filter($http->calls, static fn (array $call): bool => $call['service'] === 'vIFF flight lookup'));
    expect(count($lookups) === 15 && $lookups[0]['query'] === ['callsign' => 'EXV500']
        && $lookups[0]['headers'] === ['Accept: application/json'] && $lookups[0]['form'] === null,
        'Use the public read-only callsign lookup and pause after an authorization failure.');
    $sends = array_values(array_filter($http->calls, static fn (array $call): bool => $call['service'] === 'Hoppie telex'));
    $packets = array_column(array_column($sends, 'form'), 'packet');
    $footer = "\nADVS TOBT CHANGE VIA\nhttps://vats.im/vdgs";
    $expected = ["TOBT  0935Z\nTSAT  0938Z\nCTOT  1010Z\nRWY   23\nSID   NOLGO2A", "TOBT  0936Z\nCTOT  1020Z\nRWY   24\nSID   NOLGO3A",
        "ACDM NO MEASURE.\nCTOT  1020Z", "ACDM NO MEASURE.\nCTOT  1020Z", "TOBT  0940Z\nTSAT  0944Z\nRWY   05"];
    expect($packets === array_map(static fn (string $body): string =>
        "SLOTINFO FROM EXV\n\nVIFF DEP UPDATE\n" . $body . $footer . "\n\nEND", $expected),
        'Only TSAT, CTOT and SID trigger updates. Include published TOBT, report non-CDM separately and suppress retries after uncertainty.');
    foreach ($sends as $send) {
        expect(str_starts_with($send['form']['packet'], "SLOTINFO FROM EXV\n\nVIFF DEP UPDATE\n")
            && max(array_map('strlen', explode("\n", $send['form']['packet']))) <= 24,
            'The multiline vIFF TELEX uses at most 24 characters per line.');
    }
    $recorded = $ops->history('EXV500', ['EXV']);
    expect(array_unique(array_column($recorded, 'operational_flight_id')) === [$rows['EXV500:vatsim']['vatsim']['ops_id']],
        'Keep SLOTINFO on its exact VATSIM session while the vAMSYS match is pending.');
    expect(array_column($recorded, 'status') === ['unknown', 'sent', 'rejected', 'sent', 'sent'],
        'Log vIFF delivery results when Ops is enabled.');

    $offlineHttp = new FakeHttp(['VATSIM feed' => [['pilots' => [], 'atis' => []]]]);
    expect((new Vatsim($offlineHttp, $cache))->data()['pilots'][0]['callsign'] === 'EXV500',
        'Use the shared VATSIM snapshot inside its cache lifetime.');
    $cache->expire('vatsim');
    $offline = new Vatsim($offlineHttp, $cache);
    (new ViffUpdates(new Viff($offlineHttp, $cache, 'fixture-optional-key'), $offline, $airports,
        $hoppie, $settings, $delivery, $routes, $report, $ops))->run(['EXV'], [], $now);
    expect(array_column($offlineHttp->calls, 'service') === ['VATSIM feed'],
        'A callsign absent from the fresh VATSIM feed must not be queried on vIFF.');

    $takenOff = $base + ['atot' => '1015', 'cdmData' => ['depInfo' => '33/NOLGO4A']];
    $airborneHttp = new FakeHttp(['vIFF flight lookup' => [$takenOff]]);
    $airborneUpdates = new ViffUpdates(new Viff($airborneHttp, $cache, 'fixture-optional-key'), $vatsim, $airports,
        $hoppie, $settings, $delivery, $routes, $report, $ops);
    $airborneUpdates->run(['EXV'], [], $now + 1800);
    $airborneUpdates->run(['EXV'], [], $now + 1920);
    expect(array_column($airborneHttp->calls, 'service') === ['vIFF flight lookup'] && count($ops->history('EXV500', ['EXV'])) === 5,
        'Once vIFF has an actual take-off time, stop monitoring even if VATSIM reports taxi speed.');

    $session = Viff::flightSession($vatsim->data()['pilots'][0]);
    $key = 'viff:' . $session;
    $ops->deferAutomatic($key, 'EXV', 'EXV500', 'automatic_out', 'PENDING SLOTINFO', 'Callsign offline.');
    $airborneUpdates->run(['EXV'], [], $now + 2000);
    $expired = $ops->deferredAutomatic($key);
    expect($expired['status'] === 'expired' && str_contains($expired['error'], 'already departed')
        && count($airborneHttp->calls) === 1, 'Expire queued SLOTINFO once departure is known without attempting to send it.');
}

function exerciseRuntimeStorage(string $directory): void
{
    $lock = openWorkerLock($directory);
    $runner = new MigrationRunner($directory);
    $runner->migrate();
    $settings = new Settings($directory);
    $delivery = new DeliveryState($directory);
    $ops = new OpsLog($directory);
    $worker = new WorkerState($directory);
    $cache = new Cache($directory);

    $settings->setAutomaticAcars(false);
    $settings->saveNotificationPreference('42', 'alerts', false);
    $settings->saveNotificationPreference('42', 'system_alerts', true);
    $settings->savePreferences('42', '', '', 50, 180);
    $ops->record('EXV', 'EXV123', 'manual_in', 'Existing TELEX', 'received');
    expect($delivery->reserveArrival('42'), 'Reserve a delivery in the ACARS database.');
    $delivery->finishArrival('42', true);
    $worker->recordCronOutcome('VATSIM feed', true, time());
    $cache->store('example', ['value' => true]);
    unset($cache);
    unlink($directory . '/cache.sqlite3');
    $runner->migrate();
    $cache = new Cache($directory);

    expect($cache->cached('example') === null && $worker->hasCronOutage('VATSIM feed')
        && $settings->preferences('42')['page_size'] === 50 && !$settings->aircraftPolicy()['active']
        && $delivery->arrivalStatus('42') === 'sent' && $ops->latest()[0]['body'] === 'Existing TELEX',
        'Recreate the cache independently of settings, delivery markers, messages and worker health.');

    unset($settings, $delivery, $ops, $worker, $cache);
    foreach (['settings.sqlite3', 'acars.sqlite3', 'worker.sqlite3', 'cache.sqlite3'] as $name) {
        unlink($directory . '/' . $name);
    }
    fclose($lock);
    unlink($directory . '/worker.lock');
    unlink($directory . '/schema.lock');
    rmdir($directory);
}

function exerciseOperationalFlights(string $directory): void
{
    $log = new OpsLog($directory);
    $registry = $log->registry();
    $sources = ['vatsim' => true, 'vamsys' => true, 'sayintentions' => true];
    $now = time();
    $track = ['callsign' => 'EXV91', 'session' => 'logon', 'cid' => 42, 'departure' => 'EDDF', 'arrival' => 'EGLL'];
    $rows = ['EXV91' => ['vatsim' => $track]];
    $in = $log->record('EXV', 'EXV91', 'manual_in', 'FIRST LEG', 'received');
    $registry->sync($rows, $sources, $now);
    $log->useFlights(['sources' => $sources, 'flights' => $rows], Hoppie::VATSIM);
    $id = $log->flightMessage($in)['operational_flight_id'];
    expect($id > 0, 'Attach messages polled before feed refresh to the first confirmed leg.');
    $scheduled = ['EXV91:booking-1' => ['vamsys' => ['session' => 'b1', 'callsign' => 'EXV91', 'booking_only' => true]]];
    $registry->sync($scheduled, $sources, $now);
    $bookingId = $scheduled['EXV91:booking-1']['vamsys']['ops_id'];
    expect($bookingId !== $id, 'Scheduled bookings cannot absorb a live conversation by callsign alone.');
    $rows['EXV91']['vamsys'] = ['session' => 'b1', 'callsign' => 'EXV91', 'crew' => ['session' => 'b2', 'callsign' => 'EXV92']];
    $rows['EXV91']['sayintentions'] = ['session' => 'si91', 'callsign' => 'EXV91'];
    $registry->sync($rows, $sources, $now + 60);
    $id = $log->flightMessage($in)['operational_flight_id'];
    expect($id === $bookingId, 'Confirmation combines both independently recorded flight histories.');
    $db = openDatabase($directory, 'acars.sqlite3');
    expect($db->querySingle("SELECT count(*) FROM flight_sources WHERE flight = $id") === 5,
        'Attach both crew bookings and SI to the existing track.');
    $rows = ['EXV93' => ['vamsys' => ['session' => 'b2', 'callsign' => 'EXV92', 'original_arrival' => 'EGLL',
        'arrival' => 'EGKK', 'hoppie_callsign' => 'EXV94'], 'vatsim' => ['session' => 'next', 'callsign' => 'EXV93'] + $track]];
    $registry->sync($rows, $sources, $now + 120);
    $board = ['flights' => $rows, 'sources' => $sources];
    $log->useFlights($board);
    $out = $log->record('EXV', 'EXV94', 'automatic_out', 'DIVERSION', 'sent');
    expect(messageFlight($log->flightMessage($in), $board)['key'] === 'EXV93'
        && $db->querySingle("SELECT diverted_to FROM operational_flights WHERE id = $id") === 'EGKK'
        && $log->countHistory('EXV94', ['EXV'], $out, null, $id) === 2
        && count($log->history('EXV94', ['EXV'], flightId: $id)) === 2,
        'Reconnect, callsign change, alternate Hoppie address and diversion preserve history.');
    $historyUrl = '?action=composer-history&ops_flight=' . $id;
    $history = composerHistory($log, 'EXV94', ['EXV'], $historyUrl, 1, flightId: $id);
    $older = composerHistory($log, 'EXV94', ['EXV'], $historyUrl, 1, through: $out, flightId: $id,
        before: ['stamp' => $log->flightMessage($out)['stamp'], 'id' => $out]);
    expect(str_contains($older['rows'], 'FIRST LEG') && $older['more'] === null && str_contains($history['more'], 'ops_flight=' . $id),
        'Loading earlier messages keeps the flight reference after an address change.');
    $rows['EXV93']['vamsys']['session'] = 'b3';
    $registry->sync($rows, $sources, $now + 180);
    $board['flights'] = $rows;
    $log->useFlights($board);
    $next = $log->record('EXV', 'EXV94', 'manual_out', 'SECOND LEG', 'sent');
    $new = $log->flightMessage($next)['operational_flight_id'];
    expect($new && $new !== $id && $log->flightMessage($out)['operational_flight_id'] === $id
        && str_starts_with(messageFlight($log->flightMessage($out), $board)['tooltip'], 'Open current FLT INFO')
        && array_column($log->history('EXV94', ['EXV'], flightId: $new), 'id') === [$next],
        'Same ATC session with another booking starts a clean conversation.');
    $log->record('EXV', 'EXV94', 'automatic_in', 'STANDINFO', 'received');
    ob_start();
    renderMessageRows($log->latest(['callsign' => 'EXV94']), ['EXV' => 'EXV'], flights: $board);
    $messages = ob_get_clean();
    expect(str_contains($messages, 'data-message-origin="automatic">Automatic</span>')
        && str_contains($messages, 'data-message-origin="command">Command</span>')
        && str_contains($messages, 'data-message-origin="manual">Manual</span>')
        && str_contains($messages, 'aria-label="Open FLT INFO for EXV94"')
        && str_contains($messages, 'aria-label="Open current FLT INFO for EXV94"'),
        'Keep message origin badges when either kind of FLT INFO link is present.');
    expect(!FlightRegistry::draftMatches((string) $id, $new, $new)
        && !FlightRegistry::draftMatches((string) $id, $id, $new)
        && FlightRegistry::draftMatches((string) $new, $new, $new)
        && $log->belongsToAnotherFlight($log->flightMessage($out)),
        'Reject old drafts, retries and replies after a turnaround.');
    $board['flights']['EXV93']['vatsim']['provisional'] = true;
    expect(FlightRegistry::resolve($board, 'EXV94', Hoppie::VATSIM) === null, 'Never infer ownership from provisional matches.');
    $rows = ['EXV91' => ['ivao' => ['sample' => ['landing_at' => $now]] + $track]];
    $registry->sync($rows, ['ivao' => true], $now);
    $first = $rows['EXV91']['ivao']['ops_id'];
    $rows['EXV91']['ivao']['arrival'] = 'EDDM';
    $rows['EXV91']['ivao']['sample'] = [];
    $registry->sync($rows, ['ivao' => true], $now + 60);
    expect($first !== $id && $first !== $rows['EXV91']['ivao']['ops_id'],
        'Keep networks distinct and separate a new plan after landing without a new logon.');
    foreach ([$in, $out, $next] as $message) {
        $log->deleteMessage($message);
    }
}

function exercisePirepQueue(Cache $cache): void
{
    $http = new FakeHttp([
        'vAMSYS OAuth' => [['access_token' => 'pirep-queue-fixture', 'expires_in' => 600]],
        'vAMSYS PIREPs' => [
            ['data' => [['id' => 123, 'type' => 'claim']]],
            new ApiFailure('PIREPs unavailable', 503),
            ['data' => []],
        ],
    ]);
    $vamsys = new Vamsys($http, $cache, 'queue-fixture', 'test-secret', 'ops:read');
    $vamsys->refreshPirepQueue();
    expect(Vamsys::hasPendingPireps($cache, 'queue-fixture') && !Vamsys::hasPendingPireps($cache, 'other-airline'),
        'A pending claim enables the PIREP indicator for the configured airline.');
    $filters = Vamsys::PIREP_REVIEW_FILTER;
    ksort($filters);
    expect($http->calls[1]['query'] === ['page[size]' => Settings::DEFAULT_PAGE_SIZE, 'sort' => '-created_at,-id',
        'filter[need_reply]' => 'false', 'filter[status]' => 'failed'],
        'The worker warms the same newest-first pending list that dispatchers use.');
    $key = 'vamsys-pireps:' . hash('sha256', json_encode(['queue-fixture', 'ops:read', '', Settings::DEFAULT_PAGE_SIZE, '', $filters],
        JSON_THROW_ON_ERROR));
    $fresh = $vamsys->pireps(Settings::DEFAULT_PAGE_SIZE, '', $filters);
    expect(count($http->calls) === 2 && !isset($fresh['fallback']), 'Reuse the cached list for five minutes.');

    $fresh['received'] = time() - Vamsys::PIREP_LIST_REFRESH;
    $cache->store($key, $fresh, Vamsys::PIREP_LIST_MAX_AGE - Vamsys::PIREP_LIST_REFRESH);
    $cache->expire($key . ':retry');
    $fallback = $vamsys->pireps(Settings::DEFAULT_PAGE_SIZE, '', $filters);
    expect(isset($fallback['fallback']) && $fallback['data'] === $fresh['data'] && $fallback['received'] === $fresh['received'],
        'A provider outage preserves the last success and its original retrieval time.');
    $vamsys->refreshPirepQueue();
    expect(count($http->calls) === 3 && Vamsys::hasPendingPireps($cache, 'queue-fixture'),
        'Keep the pending indicator and wait before another provider attempt during an outage.');

    $fresh['received'] = time() - Vamsys::PIREP_LIST_MAX_AGE;
    $cache->store($key, $fresh, 1);
    try {
        $vamsys->pireps(Settings::DEFAULT_PAGE_SIZE, '', $filters);
        expect(false, 'An outage must not return PIREPs older than 30 minutes.');
    } catch (ApiFailure $error) {
        expect($error->status === 503, 'Retry later when the failed refresh has no usable cached results.');
    }
    $vamsys->invalidatePirepLists();
    $vamsys->refreshPirepQueue();
    expect(count($http->calls) === 4 && !Vamsys::hasPendingPireps($cache, 'queue-fixture'),
        'A review invalidates the existing list and retry lease immediately, and an empty queue clears the indicator.');

    $pending = ['id' => 123, 'status' => 'failed', 'need_reply' => false];
    $awaiting = ['need_reply' => true] + $pending;
    $http = new FakeHttp([
        'vAMSYS OAuth' => [['access_token' => 'pirep-refresh-fixture', 'expires_in' => 600]],
        'vAMSYS PIREPs' => [['data' => [$pending]], ['data' => [$pending]], ['data' => [$awaiting]]],
    ]);
    $vamsys = new Vamsys($http, $cache, 'pirep-refresh-fixture', 'test-secret', 'ops:read');
    $fresh = $vamsys->pireps(10, '', []);
    $vamsys->pireps(10, '', [], refresh: true);
    expect(count($http->calls) === 2, 'Clearing PIREP filters reuses a list younger than 30 seconds.');
    $cache->store('vamsys-pireps:' . $fresh['page_key'], ['received' => time() - 31] + $fresh, Vamsys::PIREP_LIST_MAX_AGE);
    $vamsys->pireps(10, '', []);
    expect(count($http->calls) === 2, 'Background PIREP refresh still waits five minutes.');
    $vamsys->pireps(10, '', [], refresh: true);
    expect(count($http->calls) === 3, 'Clearing filters can refresh a PIREP list older than 30 seconds.');

    $vamsys->invalidateChangedPirepLists($fresh['page_key'], $pending);
    $vamsys->pireps(10, '', []);
    expect(count($http->calls) === 3, 'Opening a PIREP with the same status does not invalidate its list.');
    $vamsys->invalidateChangedPirepLists($fresh['page_key'], $awaiting);
    $updated = $vamsys->pireps(10, '', []);
    expect($updated['page_key'] !== $fresh['page_key'] && $updated['data'] === [$awaiting],
        'Opening a PIREP that now needs a reply invalidates the cached list immediately.');
}

function exerciseFlightObservations(Cache $cache): void
{
    $now = time();
    $takeoff = $now - 3600;
    $observations = new FlightObservations($cache);
    $sources = ['vatsim' => true, 'vamsys' => true];
    $track = ['callsign' => 'EXV750', 'pilot_id' => '456', 'session' => 'original', 'departure' => 'EDDF',
        'arrival' => 'EGLL', 'stamp' => $now - 1200, 'sample' => ['takeoff_at' => $takeoff, 'phase' => 'Cruising', 'distance' => 130]];
    $match = ['key' => 'EXV750', 'session' => 'original', 'ready' => true];
    $history = ['vatsim' => [750 => $match]];
    $observations->record($sources, ['vatsim' => ['EXV750' => $track]], $history, $history, [750 => ['flight_id' => 24]], $now - 1200);
    $observations->record($sources, [], [], $history, [], $now - 900);
    expect($observations->duration('750', $now - 900) === null, 'A disconnect does not complete the flight.');

    $resumed = ['session' => 'new-login', 'stamp' => $now - 600, 'sample' => ['phase' => 'Cruising', 'distance' => 90]] + $track;
    $history = ['vatsim' => [750 => ['session' => 'new-login'] + $match]];
    $observations->record($sources, ['vatsim' => ['EXV750' => $resumed]], $history, $history, [750 => ['flight_id' => 24]], $now - 600);
    $summary = $cache->cached('ops-flight-observation:750:vatsim');
    expect(($summary['takeoff_at'] ?? null) === $takeoff && ($summary['distance'] ?? null) === 90,
        'A confirmed reconnect records the latest observation and carries forward the takeoff.');

    $landed = ['stamp' => $now, 'sample' => ['landing_at' => $now, 'phase' => 'Arrived']] + $resumed;
    $namesake = ['pilot_id' => '987'] + $landed;
    $observations->record($sources, ['vatsim' => ['EXV750' => $namesake]], [], $history, [], $now);
    expect($observations->duration('750', $now) === null, 'A different pilot on the old callsign cannot provide the landing.');
    $observations->record($sources, ['vatsim' => ['EXV750' => $landed]], [], $history, [], $now);
    $duration = ['seconds' => 3600, 'network' => 'VATSIM'];
    expect($observations->duration('750', $now) === $duration,
        'A landing from the previously confirmed session completes the estimate even after vAMSYS disappears.');

    $onGate = ['stamp' => $now + 1800] + $landed;
    $observations->record($sources, ['vatsim' => ['EXV750' => $onGate]], $history, $history, [750 => ['flight_id' => 24]], $now + 1800);
    expect($observations->duration('750', $now + 86399) === $duration && $observations->duration('750', $now + 86400) === null,
        'Completed flight timing expires 24 hours after landing even if the network connection stays active.');
    $cache->expire('ops-flight-observation:750:vatsim');
}

function exerciseActiveFlights(Cache $cache, DeliveryState $delivery, \Closure $report, OpsLog $log, Settings $settings): void
{
    $cache->expire('vatsim');
    $now = time();
    $logon = gmdate('c', $now - 60);
    $http = new FakeHttp(['VATSIM feed' => [
        ['pilots' => [
            ['callsign' => 'EXV123', 'cid' => 1234567, 'name' => 'Example VATSIM Pilot', 'logon_time' => $logon,
                'last_updated' => gmdate('c', $now), 'latitude' => 50.0379, 'longitude' => 8.5622, 'altitude' => 364, 'groundspeed' => 0,
                'transponder' => '2000', 'flight_plan' => ['aircraft_short' => 'A319', 'departure' => 'EDDF', 'arrival' => 'EGLL', 'deptime' => '2350',
                    'route' => 'DCT TEST', 'remarks' => 'RMK/TEST & TRAINING', 'assigned_transponder' => '5301']],
            ['callsign' => 'EXV124'],
            ['callsign' => 'OTHER123'],
        ], 'atis' => []],
        new ApiFailure('VATSIM outage', 503),
    ], 'VATSIM audio clients' => [[
        ['callsign' => 'EXV123', 'transceivers' => [['frequency' => 121900000], ['frequency' => 122800000], ['frequency' => 121900000]]],
        ['callsign' => 'OTHER123', 'transceivers' => [['frequency' => 118100000]]],
    ]], 'vAMSYS OAuth' => [['access_token' => 'test-token', 'expires_in' => 600]],
        'vAMSYS Operations pilots' => [['data' => [['username' => 'EXV100', 'name' => 'Example Pilot']]]],
        'SayIntentions tracker' => [[
            ['flight_icao' => 'EXV123', 'flight_plan_origin' => 'EDDF', 'flight_plan_destination' => 'EGLL',
                'lat' => 50.0379, 'lon' => 8.5622, 'airspeed' => 0, 'altitude_agl' => 0, 'aircraft_icao' => 'A319', 'userId' => 42, 'flight_id' => 2345],
            ['flight_icao' => 'EXV126', 'origin' => 'EGLL', 'final_destination' => 'EDDM'],
            ['flight_icao' => 'OTHER123'],
        ]],
    ]);
    $vamsys = new Vamsys($http, $cache, 'fixture', 'fixture-secret', '');
    $board = new ActiveFlights($cache, 150, $delivery);
    $flightMap = [
        ['flightId' => 321, 'bookingId' => 654, 'booking' => ['callsign' => 'EXV123', 'network' => 'VATSIM'],
            'aircraft' => ['code' => 'A319'], 'progress' => ['currentPhase' => 'Preflight', 'groundSpeed' => 0, 'latitude' => 50.0379, 'longitude' => 8.5622],
            'arrivalAirport' => ['icao' => 'EGLL'], 'departureAirport' => ['icao' => 'EDDF'], 'pilot' => ['username' => 'EXV100']],
        ['booking' => ['callsign' => 'EXV125'], 'departureAirport' => ['icao' => 'EDDF'], 'arrivalAirport' => ['icao' => 'EGLL'],
            'progress' => ['currentPhase' => 'Cruising', 'routeDistance' => 400, 'distanceRemaining' => 100]],
    ];
    $board->publish($flightMap, $vamsys, new Vatsim($http, $cache), ['EXV'], $report, 10, 8,
        static fn (): array => SayIntentions::flights($http, 'tracker-fixture'), sayTelexEnabled: true,
        airports: new Airports(new FakeHttp(['OurAirports catalogue' => [
            "icao_code,latitude_deg,longitude_deg,elevation_ft\nEDDF,50.0379,8.5622,364\nEGLL,51.47,-0.45,83\n",
        ]]), $cache), now: $now, registry: $log->registry(), observations: new FlightObservations($cache));
    $flights = $board->snapshot()['flights'];
    $ids = array_column($flights['EXV123'], 'ops_id');
    expect(count($ids) === 3 && count(array_unique($ids)) === 1,
        'All three confirmed sources share one persisted ID after publication and cache reload.');
    expect(($cache->cached('ops-flight-observation:654:vatsim')['session'] ?? null) === $logon,
        'Publishing a confirmed flight also records its latest network observation for PIREP review.');
    $liveSources = ['vatsim' => true, 'vamsys' => true, 'sayintentions' => true];
    expect((new FlightTimes(Flight::fresh($flights['EXV123'], $liveSources)))->departure['value'] === '2350Z',
        'Use the filed EOBT when vIFF has no known TOBT for this flight.');
    $session = Viff::flightSession(['callsign' => 'EXV123', 'cid' => 1234567, 'departure' => 'EDDF', 'arrival' => 'EGLL', 'logon_time' => $logon]);
    $different = Viff::flightSession(['callsign' => 'EXV123', 'cid' => 1234567, 'departure' => 'EDDF', 'arrival' => 'EDDM', 'logon_time' => $logon]);
    expect($session !== $different && FlightMatching::legSession($session, '654') !== FlightMatching::legSession($session, '655'),
        'A changed destination or next booking isolates the previous clearance.');
    $delivery->saveViffTimings($session, ['tobt' => '0005', 'ctot' => null, 'airborne' => 0], $now);
    $updated = $board->snapshot();
    expect((new FlightTimes(new Flight($updated['flights']['EXV123'])))->departure['value'] === '0005Z',
        'Show the current session’s TOBT ahead of filed EOBT without rebuilding the active flight snapshot.');
    $delivery->saveViffTimings($session, ['tobt' => '0005', 'tsat' => '0010', 'ctot' => null, 'airborne' => 0], $now);
    expect((new FlightTimes(new Flight($board->snapshot()['flights']['EXV123'])))->departure['value'] === '0010Z',
        'Read the TSAT from the same vIFF session as TOBT.');
    $slot = ['tobt' => null, 'ctot' => '0025', 'airborne' => 0];
    $delivery->saveViffTimings($session, $slot, $now);
    expect($board->snapshot()['flights']['EXV123']['vatsim']['assigned_ctot'] === '0025Z', 'Display an assigned slot.');
    $delivery->saveViffTimings($session, ['ctot' => null] + $slot, $now);
    expect(!isset($board->snapshot()['flights']['EXV123']['vatsim']['assigned_ctot']), 'Remove an explicitly cancelled slot.');
    $delivery->saveViffTimings($session, ['airborne' => 1] + $slot, $now);
    $afterTakeoff = $board->snapshot()['flights']['EXV123']['vatsim'];
    expect(!isset($afterTakeoff['ctot']) && $afterTakeoff['assigned_ctot'] === '0025Z'
        && !isset($delivery->viffTimings($different, $now)['assigned_ctot']),
        'Preserve the historical assignment only for this session and exclude it from forecasts.');
    $delivery->saveViffTimings('test-slot', ['tobt' => '0900', 'tsat' => '0905', 'ctot' => '0920', 'airborne' => 0], $now);
    $taxi = $delivery->viffTimings('test-slot', $now, ['vamsys' => ['phase' => 'Pushback']]);
    expect($taxi['tobt'] === null && $taxi['tsat'] === null && $taxi['ctot'] === '0920'
        && $delivery->viffTimings('test-slot', $now, ['vatsim' => ['sample' => ['airborne' => true]]])['ctot'] === null,
        'Keep only CTOT after pushback and no slots after takeoff.');
    $old = $delivery->viffBaseline('test-slot', $now + 600);
    $delivery->saveViffTimings('test-slot', $old, $now + 600, ['ctot' => '0920']);
    $forecast = $delivery->viffTimings('test-slot', $now + 900);
    expect($forecast['ctot'] === '0920' && $forecast['tobt'] === null && $forecast['tsat'] === null
        && $delivery->viffTimings('test-slot', $now + 1500)['ctot'] === null,
        'Only explicitly confirmed fields remain current, including unchanged CTOT.');
    $delivery->saveViffTimings('test-slot', array_replace($old, ['airborne' => 1]), $now + 1500);
    $delivery->touchViffSessions(['test-slot'], $now + 2900);
    $delivery->touchViffSessions(['test-slot'], $now + 4700);
    expect($delivery->viffBaseline('test-slot', $now + 4699)['airborne'] === 1
        && $delivery->viffBaseline('test-slot', $now + 4699)['ctot'] === null
        && $delivery->viffBaseline('test-slot', $now + 4700)['airborne'] === 0,
        'Keep only the departure guard during the flight and never revive it after a 30-minute gap.');
    expect(array_keys($flights) === ['EXV123', 'EXV124', 'EXV125', 'EXV126'], 'Merge only matching company callsigns.');
    expect(isset($flights['EXV123']['vamsys'], $flights['EXV123']['vatsim'], $flights['EXV123']['sayintentions']),
        'A flight can be active on all services.');
    expect($flights['EXV123']['vamsys']['name'] === 'Example Pilot' && $flights['EXV123']['vatsim']['cid'] === 1234567,
        'The flight includes its vAMSYS pilot name and VATSIM ID.');
    expect(activeFlightPilot($flights['EXV123'], $liveSources, 'EXV123')
        === ['Example Pilot', 'https://vamsys.io/orwell/pilots/pilots/EXV100']
        && activeFlightPilot($flights['EXV123'], ['vamsys' => false, 'vatsim' => true], 'EXV123')
        === ['Example VATSIM Pilot', 'https://vatsim-radar.com/?pilot=1234567']
        && activeFlightPilot(['vatsim' => ['cid' => 1234567, 'name' => '']], ['vatsim' => true], 'EXV123')
        === ['1234567', 'https://vatsim-radar.com/?pilot=1234567']
        && activeFlightPilot(['ivao' => []], ['ivao' => true], 'EXV124')
        === ['EXV124', 'https://webeye.ivao.aero/?callsign=EXV124']
        && activeFlightPilot(['sayintentions' => ['name' => 'Example Tracker Pilot']], ['sayintentions' => true], 'EXV123')
        === ['Example Tracker Pilot', null],
        'Use the vAMSYS profile first, then the live VATSIM or IVAO tracker, and display SayIntentions names without a profile URL.');
    expect($flights['EXV123']['vatsim']['frequencies'] === ['121.900', '122.800']
        && !isset($flights['EXV124']['vatsim']['frequencies']),
        'Associate each distinct tuned VATSIM frequency with its own flight.');
    expect($flights['EXV123']['vamsys']['flight_id'] === 321 && $flights['EXV123']['vamsys']['session'] === '654',
        'Track the Phoenix flight ID independently of the booking ID.');
    $connections = flightNetworks($flights['EXV123'], ['vatsim' => false, 'vamsys' => true], 'offline');
    expect(array_column($connections, 'status', 'label') === ['vAMSYS' => 'Online', 'VATSIM' => 'Unknown', 'Hoppie' => 'Offline'],
        'Distinguish stale data and confirmed offline status, and omit unconfigured integrations.');
    $atcSources = ['vatsim' => true, 'ivao' => true, 'vamsys' => true];
    $different = ['vamsys' => ['callsign' => 'EXV123', 'hoppie_callsign' => 'EXV123H'],
        'vatsim' => ['callsign' => 'EXV12A', 'observed_at' => $now],
        'sayintentions' => ['callsign' => 'EXV123S', 'provisional' => true]];
    $differentSources = $atcSources + ['sayintentions' => true];
    $differentBadges = flightNetworks($different, $differentSources, 'online', $now, 'EXV123H');
    expect(str_ends_with($differentBadges['vamsys']['tooltip'], 'Callsign: EXV123')
        && str_ends_with($differentBadges['vatsim']['tooltip'], 'Callsign: EXV12A')
        && str_ends_with($differentBadges['hoppie']['tooltip'], 'Callsign: EXV123H')
        && str_ends_with($differentBadges['sayintentions']['tooltip'], 'Callsign: EXV123S')
        && str_contains($differentBadges['sayintentions']['tooltip'], 'Provisional match.'),
        'Show the distinct source callsigns, retaining status, timestamps and match warnings.');
    $different['vamsys']['preview_sources']['vatsim'] = ['callsign' => 'EXV12A', 'confirmed' => true, 'waiting' => true];
    unset($different['vatsim']);
    $heldBadge = flightNetworks($different, $differentSources, null)['vatsim'];
    expect($heldBadge['status'] === 'Unknown' && str_ends_with($heldBadge['tooltip'], 'Callsign: EXV12A'),
        'Show a known held callsign without treating its position as live.');
    $warning = flightNetworks(['sayintentions' => ['position_warning' => true]], ['sayintentions' => true], null)['sayintentions'];
    expect(!empty($warning['provisional']) && str_contains($warning['tooltip'], 'remains confirmed'),
        'Explain that a position warning does not split a confirmed flight.');
    $preview = flightNetworks(['vatsim' => ['provisional' => true, 'has_flight_plan' => false]], $atcSources, null)['vatsim'];
    expect(!empty($preview['noPlan']) && str_contains($preview['tooltip'], 'waiting for flight plan'),
        'Distinguish a possible planless match from confirmed connectivity.');
    foreach (['vatsim' => 'VATSIM', 'ivao' => 'IVAO'] as $source => $name) {
        $track = ['callsign' => 'EXV521', 'has_flight_plan' => false, 'cid' => 123456, 'observed_at' => $now - 15];
        $row = ['vamsys' => ['callsign' => 'EXV521', 'network' => $name], $source => $track];
        $snapshot = ['updated' => $now, 'sources' => $atcSources, 'flights' => ['EXV521' => $row,
            'EXV522' => [$source => ['callsign' => 'EXV522'] + $track]]];
        $panel = activeFlightsPanel($snapshot, ['EXV' => 'EXV'], [], fixtureConfig(), false);
        $info = renderFlightInfo('EXV521', $row, $atcSources, null, null, $now, false);
        foreach ([$panel, $info] as $html) {
            expect(str_contains($html, "$name: Online at " . gmdate('H:i:s', $now - 15) . ' UTC – No flight plan available')
                && str_contains($html, '<svg class="missing-plan"')
                && !str_contains($html, '>No FPL<')
                && !str_contains($html, 'EXV522'), 'Show planless connectivity only for the existing flight.');
        }
        expect(str_contains($info, 'data-state="online" href="https://'), 'Keep the tracker link for a connected pilot.');
        $snapshot['sources'][$source] = false;
        $stale = activeFlightsPanel($snapshot, [], [], fixtureConfig(), false);
        expect(str_contains($stale, "$name: Unknown") && !str_contains($stale, 'missing-plan'), 'A stale feed cannot confirm a planless login.');
        $row[$source]['has_flight_plan'] = true;
        expect(!isset(flightNetworks($row, $atcSources, null)[$source]['noPlan']), 'Remove the badge when the flight plan appears.');
    }
    $ivaoBooking = ['vamsys' => ['network' => 'IVAO']];
    $ivaoLive = flightNetworks($ivaoBooking + ['ivao' => []], $atcSources, null);
    $ivaoOffline = flightNetworks($ivaoBooking, $atcSources, null);
    $ivaoUnavailable = flightNetworks($ivaoBooking, array_replace($atcSources, ['ivao' => false]), null);
    $ivaoDisabled = flightNetworks($ivaoBooking, ['vatsim' => true, 'vamsys' => true], null);
    expect($ivaoLive['ivao']['status'] === 'Online' && !isset($ivaoLive['vatsim'])
        && $ivaoOffline['ivao']['status'] === 'Offline' && $ivaoOffline['vatsim']['status'] === 'Offline'
        && $ivaoUnavailable['ivao']['status'] === 'Unknown' && $ivaoUnavailable['vatsim']['status'] === 'Offline'
        && !isset($ivaoDisabled['ivao']) && $ivaoDisabled['vatsim']['status'] === 'Offline',
        'Show only the live ATC network when connected and separate statuses for the configured networks otherwise.');
    expect(array_column(flightNetworks($ivaoBooking, $atcSources + ['sayintentions' => true], null), 'label')
        === ['vAMSYS', 'VATSIM', 'IVAO', 'Hoppie', 'SayIntentions'], 'Display network labels in the same order in both views.');
    expect(array_column(flightNetworks($ivaoBooking, ['vamsys' => true], null), 'status', 'label') === ['vAMSYS' => 'Online', 'Hoppie' => 'Unknown'],
        'Keep the Hoppie badge on the flight-only dashboard.');
    ob_start();
    renderFlightConnections('EXV124', $ivaoBooking + ['ivao' => []], $atcSources, 'offline', [], [], Hoppie::IVAO);
    $briefing = ob_get_clean();
    expect(str_contains($briefing, 'class="flight-connection button" data-state="online" href="https://webeye.ivao.aero/?callsign=EXV124"')
        && !str_contains($briefing, 'VATSIM'),
        'Only display and link to the online ATC network.');
    ob_start();
    renderFlightConnections('EXV124', [], ['vatsim' => false], null, [], []);
    expect(str_contains(ob_get_clean(), 'data-state="unknown" type="button" disabled title="VATSIM: Unknown"'),
        'Show an unknown network status without offering an unverified tracking link.');
    $bothLive = flightNetworks(['vatsim' => [], 'ivao' => []], $atcSources, null);
    expect($bothLive['vatsim']['status'] === 'Online' && !isset($bothLive['ivao']),
        'Keep the flight display’s VATSIM precedence if both tracks are present.');
    $radioBriefing = renderFlightInfo('EXV124', ['vatsim' => $flights['EXV123']['vatsim'],
        'sayintentions' => []], ['vatsim' => true, 'sayintentions' => true], null, null, $now, false);
    $silentBriefing = renderFlightInfo('EXV124', ['ivao' => [], 'vatsim' => ['frequencies' => ['121.900']], 'sayintentions' => []],
        ['ivao' => true, 'vatsim' => false, 'sayintentions' => false], null, null, $now, false);
    expect(str_contains($radioBriefing, '<h3>Radio</h3>')
        && str_contains($radioBriefing, 'https://listen.vatsim.net/live/EXV124')
        && str_contains($radioBriefing, 'VATSIM · 121.900 / 122.800 MHz')
        && str_contains($radioBriefing, 'https://api.sayintentions.ai/tracker/') && str_contains($radioBriefing, 'SI · Radio Scanner')
        && str_contains($silentBriefing, 'No live radio available for this flight.')
        && !str_contains($silentBriefing, 'listen.vatsim.net') && !str_contains($silentBriefing, 'SI · Radio Scanner'),
        'Offer radio actions only for fresh VATSIM frequencies or a live SayIntentions flight.');
    expect(str_contains($radioBriefing, '<dt>Current squawk</dt><dd>2000</dd>')
        && str_contains($radioBriefing, '<dt>Assigned squawk</dt><dd>5301</dd>')
        && str_contains($radioBriefing, '<h3>Route</h3><p>DCT TEST</p></div>')
        && str_contains($radioBriefing, '<h3>Remarks</h3><p>RMK/TEST &amp; TRAINING</p></div>')
        && !str_contains($silentBriefing, '<h3>Remarks</h3>'),
        'Display the reported and assigned squawks separately and escape filed remarks like the route.');
    expect($flights['EXV123']['sayintentions']['recipient'] === ['account' => 42, 'flight_id' => 2345]
        && $flights['EXV126']['sayintentions']['recipient'] === null, 'Tracker flights with hidden identity cannot be addressed.');
    expect(array_keys($flights['EXV124']) === ['vatsim'] && array_keys($flights['EXV125']) === ['vamsys'],
        'Display flights that are present on only one service.');
    expect($flights['EXV125']['vamsys']['route_progress'] === 75
        && FlightPhase::vamsysRouteProgress(['routeDistance' => 400, 'distanceRemaining' => 0], true, false) === 99
        && FlightPhase::vamsysRouteProgress([], false, true) === 100
        && FlightPhase::vamsysRouteProgress(['routeDistance' => 0, 'distanceRemaining' => 0], false, false) === null,
        'Use vAMSYS route and remaining distance for OPS progress and reserve 100 percent for a recorded arrival.');
    $routes = ['EXV' => 'EXVOPS'];
    $hoppie = new Hoppie(new FakeHttp(['Hoppie ping' => ['ok {EXVOPS EXV123}']]), 'fixture', ['EXVOPS'], $cache);
    $hoppie->refreshPresence('EXVOPS', ['EXV123' => 'EXVOPS']);
    $snapshot = ['updated' => $now, 'sources' => $liveSources + ['ivao' => true], 'flights' => [
        'EXV123' => array_intersect_key($flights['EXV123'], array_flip(['vamsys', 'sayintentions'])),
        'EXV124:ivao' => ['ivao' => []],
    ]];
    ob_start();
    renderActiveFlights($snapshot, $routes, [Hoppie::VATSIM => $hoppie], fixtureConfig(), true);
    $dashboard = ob_get_clean();
    $presence = hoppiePresence([Hoppie::VATSIM => $hoppie], 'EXVOPS', 'EXV123');
    expect($presence['status'] === 'online' && is_int($presence['observed_at'])
        && str_contains($dashboard, 'Hoppie: Online at ' . gmdate('H:i:s', $presence['observed_at']) . ' UTC'),
        'Use the cached Hoppie presence check timestamp on the Flights page.');
    expect(str_contains($dashboard, 'data-flight-info="EXV123"')
        && str_contains($dashboard, 'data-flight-info="EXV124:ivao"')
        && str_contains($dashboard, 'aircraft=EXV123">TELEX</a>'),
        'Flight actions keep the selected flight key after rendering its network statuses.');
    $publicIvao = PublicFlights::response($snapshot, $routes, true, ivaoEnabled: true)['flights'][1];
    expect($publicIvao['callsign'] === 'EXV124'
        && $publicIvao['tracking_links']['ivao'] === 'https://webeye.ivao.aero/?callsign=EXV124',
        'Use the actual callsign for the public IVAO link even when the internal key carries a network suffix.');
    $public = PublicFlights::response($updated, $routes, true);
    $published = array_column($public['flights'], null, 'callsign');
    expect($public['status'] === 'live' && count($published) === count($flights)
        && array_diff_key($flights, $published) === [] && $published['EXV123'] === [
            'callsign' => 'EXV123', 'departure' => 'EDDF', 'arrival' => 'EGLL', 'aircraft' => 'A319',
            'phase' => 'Preflight', 'departure_time' => ['kind' => 'ETD', 'utc' => '0005Z'], 'arrival_time' => null,
            'sources' => ['vamsys', 'vatsim', 'sayintentions'],
            'tracking_links' => [
                'vamsys' => 'https://vamsys.io/phoenix/flight-center/map/654',
                'vatsim' => 'https://vatsim-radar.com/?pilot=EXV123',
                    'ivao' => null,
                'sayintentions' => 'https://tracker.sayintentions.ai/',
            ],
        ], 'Publish one allowlisted row per callsign, including flights from each configured source.');
    $publicTimings = ['updated' => $now, 'sources' => ['vamsys' => true, 'vatsim' => true], 'flights' => [
        'EXV701' => ['vamsys' => ['taxi_in' => 8, 'taxi_out' => 10, 'std' => '2350Z', 'sta' => '0130Z', 'eta' => '0145Z'],
            'vatsim' => ['eobt' => '0005Z']],
        'EXV702' => ['vamsys' => ['std' => '2350Z', 'sta' => '0130Z', 'vamsys_off_blocks_at' => 300, 'ata' => '0125Z', 'landed' => true]],
        'EXV703' => ['vatsim' => ['taxi_in' => 8, 'sample' => ['airborne' => true], 'filed_eta' => '0140Z']],
    ]];
    $times = array_column(PublicFlights::response($publicTimings, $routes, false)['flights'], null, 'callsign');
    expect($times['EXV701']['departure_time'] === ['kind' => 'ETD', 'utc' => '0005Z']
        && $times['EXV701']['arrival_time'] === ['kind' => 'STA', 'utc' => '0130Z']
        && $times['EXV702']['departure_time'] === ['kind' => 'ATD', 'utc' => '0005Z', 'observed' => true]
        && $times['EXV702']['arrival_time'] === ['kind' => 'ATA', 'utc' => '0125Z']
        && $times['EXV703']['departure_time'] === null && $times['EXV703']['arrival_time'] === ['kind' => 'ETA', 'utc' => '0148Z'],
        'Publish available flight times, calculate delays across midnight and omit an unobserved takeoff.');
    expect(array_column(PublicFlights::response($updated, $routes, false)['flights'], 'callsign')
        === ['EXV123', 'EXV125', 'EXV124'], 'Stop publishing SayIntentions flights when its configuration is removed.');
    expect(PublicFlights::response(['sources' => $liveSources, 'updated' => $now], $routes, true)['status'] === 'live'
        && PublicFlights::response(null, $routes, true)['status'] === 'unavailable',
        'Distinguish a healthy empty feed from unavailable flight data.');
    $board->publish($flightMap, $vamsys, new Vatsim($http, $cache, useStoredSnapshot: false), ['EXV'], $report, 10, 8,
        now: $now + 45);
    $fresh = $board->snapshot($now + 149);
    expect($fresh['sources'] === ['vamsys' => true, 'vatsim' => true]
        && isset($fresh['flights']['EXV124']), 'A failed worker fetch preserves the previous result without renewing its age.');
    $stale = $board->snapshot($now + 150);
    expect(!$stale['sources']['vatsim'] && $stale['sources']['vamsys'] && isset($stale['flights']['EXV124']),
        'Stale presence is unknown while the last known flight details remain.');
    $public = PublicFlights::response($stale, $routes, false);
    $published = array_column($public['flights'], null, 'callsign');
    expect($public['status'] === 'partial' && array_keys($published) === ['EXV123', 'EXV125']
        && $published['EXV123']['departure'] === 'EDDF' && $published['EXV123']['sources'] === ['vamsys']
        && $published['EXV123']['tracking_links']['vatsim'] === null
        && $published['EXV125']['tracking_links']['vamsys'] === null,
        'Exclude stale sources and their fields from public flight data.');
    $expired = $board->snapshot($now + 300);
    expect(!isset($expired['flights']['EXV124']) && !isset($expired['flights']['EXV123']['vatsim'])
        && isset($expired['flights']['EXV123']['vamsys']), 'Forget details for an expired provider independently of other providers.');

    $liveVatsim = new FakeHttp([
        'VATSIM feed' => [['pilots' => [['callsign' => 'EXV124']], 'atis' => []]],
        'VATSIM audio clients' => [[]],
    ]);
    $board->publish(new ApiFailure('vAMSYS outage', 503), $vamsys, new Vatsim($liveVatsim, $cache, useStoredSnapshot: false),
        ['EXV'], $report, 10, 8, now: $now + 75);
    $mixed = $board->snapshot($now + 75);
    $mixedStale = $board->snapshot($now + 195);
    expect($mixed['checked'] === ['vamsys' => $now + 45, 'vatsim' => $now + 75]
        && isset($mixed['flights']['EXV125']['vamsys'], $mixed['flights']['EXV124']['vatsim'])
        && !$mixedStale['sources']['vamsys'] && isset($mixedStale['flights']['EXV125']['vamsys']),
        'A successful VATSIM refresh preserves the last vAMSYS flight data and its age during an outage.');

    $pilot = ['callsign' => 'EXV123', 'cid' => 1234567, 'logon_time' => $logon,
        'latitude' => 50.0379, 'longitude' => 8.5622, 'altitude' => 364, 'groundspeed' => 0,
        'flight_plan' => ['aircraft_short' => 'A319', 'departure' => 'EDDF', 'arrival' => 'EGLL']];
    $tracker = ['flight_icao' => 'EXV123', 'flight_plan_origin' => 'EDDF', 'flight_plan_destination' => 'EGLL',
        'lat' => 50.0379, 'lon' => 8.5622, 'airspeed' => 0, 'altitude_agl' => 0, 'aircraft_icao' => 'A319',
        'userId' => 42, 'flight_id' => 2345];
    $publish = static function (int $at, ?int $fix, bool $siOnline = true, ?bool $vamsysOnline = true,
        int|false|null $feedAt = null, array $pilotOverrides = [], array $progressOverrides = []) use (
        $board, $cache, $report, $log, $vamsys, $flightMap, $pilot, $tracker
    ): array {
        $pilots = $fix === null ? [] : [['last_updated' => gmdate('c', $fix)] + $pilotOverrides + $pilot];
        $feed = $feedAt === false ? new ApiFailure('VATSIM outage', 503) : [
            'general' => ['update_timestamp' => gmdate('c', $feedAt ?? $at)], 'pilots' => $pilots, 'atis' => [],
        ];
        $network = new FakeHttp(['VATSIM feed' => [$feed], 'VATSIM audio clients' => [[]]]);
        $flight = $flightMap[0];
        $flight['progress'] = $progressOverrides + $flight['progress'];
        $flightMap = match ($vamsysOnline) {
            true => [$flight],
            false => new ApiFailure('vAMSYS outage', 503),
            null => [],
        };
        return $board->publish($flightMap,
            $vamsys, new Vatsim($network, $cache, useStoredSnapshot: false), ['EXV'], $report, 10, 8,
            static fn (): array => $siOnline ? [$tracker] : [], now: $at, registry: $log->registry());
    };
    $publish($now + 90, $now + 90);
    expect(count($board->snapshot($now + 90)['flights']['EXV123']) === 3, 'Reconfirm the three sources before interrupting their updates.');
    foreach ([280 => $now + 90, 340 => $now + 340, 400 => null] as $at => $fix) {
        $publish($now + $at, $fix, siOnline: $at === 280, pilotOverrides: $at === 340 ? ['latitude' => null, 'longitude' => null] : []);
        $operational = $board->snapshot($now + $at);
        $display = ActiveFlights::forFlightList($board->snapshot($now + $at, includeBookings: true));
        $row = $display['flights']['EXV123'];
        $badges = flightNetworks($row, $display['sources'], null);
        expect(count($display['flights']) === 1
            && !empty($badges['vatsim']['provisional']) && str_contains($badges['vatsim']['tooltip'], 'remains confirmed')
            && ($at === 280 || (!empty($badges['sayintentions']['provisional']) && $badges['sayintentions']['status'] === 'Unknown')),
            'Keep a confirmed group through stale and missing positions and show the affected networks with a warning.');
        expect(!isset($row['vatsim']) && ($fix === null || (isset($operational['flights']['EXV123:vatsim']['vatsim'])
                && !isset($operational['flights']['EXV123:vatsim']['vatsim']['ops_id']))),
            'A held track does not create a duplicate history or become a source of flight data.');
        expect(!empty($row['vamsys']['no_live_telex']) && RecipientResolver::inbound($operational, Hoppie::VATSIM, 'EXV123') === false,
            'A display hold does not make an unverified recipient eligible for dispatch.');
        expect(count(PublicFlights::response($display, $routes, true)['flights']) === 1,
            'The widget also keeps the flight grouped.');
    }
    $publish($now + 460, $now + 460);
    $resumed = $board->snapshot($now + 460, includeBookings: true);
    $row = $resumed['flights']['EXV123'];
    expect(count($resumed['flights']) === 1 && count(array_unique(array_column($row, 'ops_id'))) === 1
        && ($row['vatsim']['ops_id'] ?? null) === $ids[0] && ($row['sayintentions']['ops_id'] ?? null) === $ids[0]
        && empty($row['vamsys']['preview_sources']), 'The next valid reports restore the confirmed sources under the original flight ID.');

    foreach ([475, 490] as $at) {
        $matches = $publish($now + $at, $now + $at, siOnline: false, vamsysOnline: null);
        $operational = $board->snapshot($now + $at);
        $display = ActiveFlights::forFlightList($board->snapshot($now + $at, includeBookings: true));
        $row = $display['flights']['EXV123'];
        $badges = flightNetworks($row, $display['sources'], null);
        expect($display['sources']['vamsys'] && count($display['flights']) === 1
            && $badges['vamsys']['status'] === 'Unknown' && !empty($badges['vamsys']['provisional'])
            && $badges['vatsim']['status'] === 'Online' && !isset($row['vamsys'])
            && $matches['vatsim'][654]['confirmed'] && !$matches['vatsim'][654]['ready']
            && ($row['vatsim']['ops_id'] ?? null) === $ids[0]
            && RecipientResolver::inbound($operational, Hoppie::VATSIM, 'EXV123') === false,
            'Keep the flight and its history through a healthy flight map omitting the booking, without using it for dispatch.');
    }
    $matches = $publish($now + 505, $now + 505);
    $resumed = ActiveFlights::forFlightList($board->snapshot($now + 505, includeBookings: true));
    $row = $resumed['flights']['EXV123'];
    expect(count($resumed['flights']) === 1 && $matches['vatsim'][654]['ready']
        && ($row['vamsys']['ops_id'] ?? null) === $ids[0] && ($row['vatsim']['ops_id'] ?? null) === $ids[0]
        && empty($row['vatsim']['preview_sources']), 'The same booking restores the match on its first fresh report.');

    foreach ([520 => false, 580 => 580, 700 => 580, 770 => 580, 830 => false, 890 => 890, 950 => 950, 1010 => 1010] as $at => $feedAt) {
        $publish($now + $at, null, feedAt: $feedAt === false ? false : $now + $feedAt);
        $view = ActiveFlights::forFlightList($board->snapshot($now + $at, includeBookings: true));
        $atc = flightNetworks($view['flights']['EXV123'], $view['sources'], null)['vatsim'];
        expect(count($view['flights']) === 1 && $atc['status'] === ($at === 1010 ? 'Offline' : 'Unknown')
            && !empty($atc['provisional']) === ($at !== 1010),
            'Outages and replayed VATSIM snapshots do not confirm a disconnect. Only two minutes of fresh absence turn the badge offline.');
    }
    $relogin = ['logon_time' => gmdate('c', $now + 1060)];
    $publish($now + 1070, $now + 1070, pilotOverrides: $relogin);
    $sameFlight = $board->snapshot($now + 1070, includeBookings: true)['flights'];
    expect(count($sameFlight) === 1 && ($sameFlight['EXV123']['vatsim']['ops_id'] ?? null) === $ids[0],
        'The same VATSIM pilot can reconnect to the original flight after a verified disconnect.');

    $publish($now + 1250, $now + 1250, vamsysOnline: false, pilotOverrides: $relogin);
    $outage = ActiveFlights::forFlightList($board->snapshot($now + 1250, includeBookings: true));
    $badges = flightNetworks($outage['flights']['EXV123:vatsim'], $outage['sources'], null);
    expect(count($outage['flights']) === 1 && !empty($badges['vamsys']['provisional']) && $badges['vamsys']['status'] === 'Unknown'
        && $badges['vatsim']['status'] === 'Online' && $badges['sayintentions']['status'] === 'Online'
        && empty($badges['sayintentions']['provisional']), 'A vAMSYS outage marks only vAMSYS while keeping the confirmed group together.');
    $newPilot = ['cid' => 7654321, 'logon_time' => gmdate('c', $now + 1270)];
    $publish($now + 1280, $now + 1280, siOnline: false, vamsysOnline: null, pilotOverrides: $newPilot);
    $conflict = ActiveFlights::forFlightList($board->snapshot($now + 1280, includeBookings: true))['flights']['EXV123'];
    expect(empty($conflict['vatsim']['preview_sources']['vamsys']), 'A different pilot cannot inherit the missing booking preview.');
    $publish($now + 1310, $now + 1310, pilotOverrides: $newPilot);
    $differentPilot = ActiveFlights::forFlightList($board->snapshot($now + 1310, includeBookings: true))['flights'];
    expect(count($differentPilot) === 2 && empty($differentPilot['EXV123']['vamsys']['preview_sources']),
        'A different ATC pilot using the same callsign remains a separate flight.');

    $presenceHttp = new FakeHttp(['Hoppie ping' => [
        'ok {EXVOPS EXV123}', 'ok {EXVOPS EXV123}', 'ok {EXVOPS EXV123}', 'ok {EXVOPS EXV123}',
        'ok {EXVOPS EXV123}', 'ok {EXVOPS EXV123}', 'ok {EXVOPS}', 'ok {EXVOPS EXV123}',
    ], 'Hoppie telex' => ['ok'], 'VATSIM METAR' => ['EGLL ' . gmdate('dHi') . 'Z 22005KT CAVOK 10/04 Q1013']]);
    $hoppie = new Hoppie($presenceHttp, 'continuity-fixture', ['EXVOPS'], $cache);
    $weather = new Vatsim($presenceHttp, $cache);
    $worker = new OpsWorker($log, $hoppie, $weather, $routes, $report);
    $review = static function (int $at, array $matches) use ($board, $cache, $hoppie, $worker, $settings): array {
        $boardData = $board->snapshot($at);
        $presence = $hoppie->refreshPresence('EXVOPS', ['EXV123' => 'EXVOPS']);
        [$matches, $decisions] = $worker->recipients($matches['vatsim'], $boardData['flights'], $cache, $settings, $at, $presence);
        return [$matches, RecipientResolver::requestBoard($boardData, 'vatsim', $decisions)];
    };
    $progress = ['currentPhase' => 'Descending', 'altitude' => 13000, 'distanceRemaining' => 35, 'groundSpeed' => 280];
    $airborne = $relogin + ['groundspeed' => 280, 'altitude' => 13000];
    $review($now + 1370, $publish($now + 1370, $now + 1370, pilotOverrides: $airborne, progressOverrides: $progress));
    foreach ([1430, 1490, 1550] as $at) {
        [$deliveryMatches, $inbound] = $review($now + $at, $publish($now + $at, null, progressOverrides: $progress));
        $view = $board->snapshot($now + $at, includeBookings: true);
        $target = RecipientResolver::inbound($inbound, Hoppie::VATSIM, 'EXV123');
        $presence = hoppiePresence([Hoppie::VATSIM => $hoppie], 'EXVOPS', 'EXV123', Hoppie::VATSIM);
        $badges = flightNetworks($view['flights']['EXV123'], $view['sources'], $presence['status'] ?? null, $presence['observed_at'] ?? null);
        expect(!$deliveryMatches[654]['ready'] && !empty($deliveryMatches[654]['hoppie_continuing'])
            && is_array($target) && $target['flight']->atc === [] && $target['flight']->booking['session'] === '654'
            && FlightRegistry::resolve($view, 'EXV123', Hoppie::VATSIM) === $ids[0]
            && conversationTarget($log, $routes, $view, 0, 'EXV123')['aircraft'] === 'EXV123'
            && $badges['hoppie']['status'] === 'Online' && $badges['vatsim']['status'] === ($at === 1550 ? 'Offline' : 'Unknown'),
            'Keep the flight-linked Hoppie route and history while ATC presence becomes unknown and then offline.');
    }
    $policy = $settings->aircraftPolicy();
    $wasArrivalEnabled = $settings->telexEnabled('arrival_info');
    try {
        $settings->setAutomaticAcars(true);
        $settings->setFleetFilter(false);
        $settings->setTelexEnabled('arrival_info', true);
        $inFlight = ['progress' => $progress] + $flightMap[0];
        $arrivals = new Arrivals(null, $weather, $hoppie, $settings, $delivery, fixtureConfig(), $routes, null, $report, $log);
        $arrivals->run(['EXVOPS'], [$inFlight], $deliveryMatches, boardFlights: $inbound['flights']);
        $sent = array_values(array_filter($presenceHttp->calls, static fn (array $call): bool => $call['service'] === 'Hoppie telex'));
        expect(count($sent) === 1 && $sent[0]['form']['to'] === 'EXV123' && str_contains($sent[0]['form']['packet'], 'ARRINFO'),
            'An eligible arrival can still receive automatic ARRINFO on the retained Hoppie address.');
    } finally {
        $settings->setAutomaticAcars($policy['active']);
        $settings->setFleetFilter($policy['enabled']);
        $settings->setTelexEnabled('arrival_info', $wasArrivalEnabled);
    }
    $occupant = ['cid' => 7654321, 'logon_time' => gmdate('c', $now + 1600)] + $airborne;
    $reused = $publish($now + 1610, $now + 1610, pilotOverrides: $occupant, progressOverrides: $progress);
    $clash = $board->snapshot($now + 1610, includeBookings: true);
    [$conflicting, $inbound] = $review($now + 1610, $reused);
    expect(count($clash['flights']) === 2 && empty($conflicting[654]['hoppie_continuing'])
        && RecipientResolver::inbound($inbound, Hoppie::VATSIM, 'EXV123') === false
        && conversationTarget($log, $routes, $clash, 0, 'EXV123') === null
        && conversationTarget($log, $routes, $clash, 0, 'EXV123:vatsim') === null,
        'A reused callsign invalidates the earlier decision immediately and disables flight TELEX on both rows.');
    $review($now + 1670, $publish($now + 1670, $now + 1670, pilotOverrides: $airborne, progressOverrides: $progress));
    foreach ([1730, 1790] as $at) {
        [$disconnected, $inbound] = $review($now + $at, $publish($now + $at, null, progressOverrides: $progress));
        expect(empty($disconnected[654]['hoppie_continuing']) && RecipientResolver::inbound($inbound, Hoppie::VATSIM, 'EXV123') === false,
            'A failed Hoppie presence check ends continuity until a live ATC match re-establishes the address.');
    }
}

function exercisePublicEvents(string $directory, Cache $cache): void
{
    $now = strtotime('2026-02-01T10:00:00Z');
    $http = new FakeHttp([
        'vAMSYS OAuth' => [['access_token' => 'events-token', 'expires_in' => 600]],
        'vAMSYS activities' => [
            ['data' => [['id' => 12, 'name' => 'Future flight', 'type' => 'Event',
                'start' => '2026-02-01T15:00:00+02:00', 'description' => 'Private fixture'],
                ['id' => 13, 'name' => 'Private rotation', 'type' => 'PersonalRoster']],
                'meta' => ['next_cursor' => 'page-two']],
            ['data' => [['id' => 7, 'name' => 'Morning tour', 'type' => 'Tour',
                'start' => '2026-02-01T09:00:00Z', 'end' => '2026-02-01T10:15:00Z'],
                ['id' => 8, 'name' => 'Another private rotation', 'type' => 'PersonalRoster'],
                ['id' => 9, 'name' => 'Personal Rosters workshop', 'type' => 'Roster',
                    'start' => '2026-02-01T09:00:00Z', 'end' => '2026-02-01T10:30:00Z']]],
            new ApiFailure('Simulated activities outage', 503, 'vAMSYS activities'),
            ['data' => []],
        ],
    ]);
    $vamsys = new Vamsys($http, $cache, 'events-fixture', 'events-secret', 'ops:read');
    $events = new PublicEvents($directory, 'events-fixture');
    expect($events->response(true, $now)['status'] === 'unavailable', 'Report events unavailable before the first refresh.');
    $events->refresh($vamsys, $now);
    $events->refresh($vamsys, $now + 899);
    expect(count($http->calls) === 3 && $http->calls[1]['query']['filter[visible]'] === 'true'
        && $http->calls[2]['query']['page[cursor]'] === 'page-two',
        'Fetch all visible activity pages once per refresh interval.');
    $response = $events->response(true, $now);
    expect(is_file($directory . '/events.json') && $response['status'] === 'live'
        && array_column($response['events'], 'title') === ['Morning tour', 'Personal Rosters workshop', 'Future flight']
        && $response['events'][2] === ['title' => 'Future flight', 'type' => 'Event',
            'start' => '2026-02-01T13:00:00Z', 'end' => null, 'url' => 'https://vamsys.io/phoenix/events/12'],
        'Keep airline activities regardless of title and exclude personal roster types across pages.');
    $snapshot = json_decode((string) file_get_contents($directory . '/events.json'), true, flags: JSON_THROW_ON_ERROR);
    expect(count($snapshot['events']) === 3, 'Do not persist personal rosters in the public snapshot.');
    $snapshot['events'][] = ['title' => 'Previously cached roster', 'type' => 'PersonalRoster',
        'start' => null, 'end' => null, 'url' => 'https://vamsys.io/phoenix/events/14'];
    file_put_contents($directory . '/events.json', json_encode($snapshot, JSON_THROW_ON_ERROR));
    expect($events->response(true, $now) === $response, 'Exclude personal rosters from old snapshots before a new refresh.');
    try {
        $events->refresh($vamsys, $now + 900);
        throw new RuntimeException('An activities outage must reach cron reporting.');
    } catch (ApiFailure) {
    }
    $events->refresh($vamsys, $now + 901);
    $stale = $events->response(true, $now + 3600);
    expect(count($http->calls) === 4 && $stale['status'] === 'stale'
        && array_column($stale['events'], 'title') === ['Future flight']
        && $events->response(false, $now)['events'] === []
        && (new PublicEvents($directory, 'different-client'))->response(true, $now)['events'] === [],
        'Keep the last successful events on failure, throttle retries and exclude ended events.');
    $events->refresh($vamsys, $now + 1800);
    expect($events->response(true, $now + 1800)['events'] === [] && count($http->calls) === 5,
        'Replace the snapshot when an empty activity list is fetched successfully.');
}

function exerciseAircraftSpeeds(): void
{
    // Representative passenger, cargo, feeder and heritage types, including fleet-export aliases.
    $types = [
        'A19N', 'A20N', 'A21N', 'A306', 'A319', 'A320', 'A321', 'A332', 'A333', 'A339', 'A343', 'A346',
        'A359', 'A35K', 'A388', 'BCS1', 'BCS3', 'B38M', 'B703', 'B722', 'B736', 'B737', 'B738', 'B739',
        'B742', 'B744', 'B748', 'B752', 'B753', 'B763', 'B77F', 'B77L', 'B77W', 'B789', 'C172', 'C208',
        'C408', 'CRJ7', 'CRJ9', 'DC3', 'DC6', 'DC10', 'E190', 'E195', 'E295', 'JU52', 'MD11', 'MD1F',
        'PA28', 'TBM8', 'TBM9', 'AT46', 'AT72', 'AT75', 'AT76', 'DH8D', 'SF34', 'B190', 'D228',
    ];
    foreach ($types as $type) {
        $at = AircraftSpeeds::landing($type, 80, 320, 0);
        expect($at !== null && $at > 900, "Calculate a landing estimate including deceleration for {$type}.");
    }
    foreach (['B77F' => 'B77L', 'MD1F' => 'MD11', 'PA28' => 'P28A'] as $alias => $icao) {
        expect(AircraftSpeeds::landing($alias, 80, 420, 0) === AircraftSpeeds::landing($icao, 80, 420, 0),
            "Use the same speeds for {$alias} and {$icao}.");
    }
    expect(AircraftSpeeds::landing('JU52', 30, 120, 0) > AircraftSpeeds::landing('DC3', 30, 120, 0)
        && AircraftSpeeds::landing('DC3', 30, 180, 0) > AircraftSpeeds::landing('DC6', 30, 180, 0),
        'Apply distinct approach speeds to classic aircraft.');
}

function exerciseGateTimes(): void
{
    $schedule = ['sta' => '1200Z'];
    foreach ([-5 => '5 min early', -4 => 'On time', 4 => 'On time', 5 => '5 min late',
        14 => '14 min late', 15 => '15 min late', 16 => '16 min late'] as $offset => $label) {
        $clock = ['label' => 'ETA', 'value' => FlightForecast::shift('1200Z', $offset)];
        expect(flightInfoSchedule($schedule, $clock)['label'] === $label
            && flightWatchDelay($schedule, $clock) === ($offset >= 15 ? $offset : null)
            && FlightForecast::widgetDelay($schedule, $clock) === ($offset > 15 ? $offset : null),
            "Check OPS, Flight Watch and widget boundaries at $offset minutes.");
    }
    $leg = ['phase' => 'Scheduled', 'std' => '2350Z', 'eobt' => '2350Z', 'sta' => '0130Z', 'taxi_out' => 10, 'taxi_in' => 8];
    $times = static fn (array $leg, array $live = []) => new FlightTimes(new Flight(['vamsys' => $leg, 'vatsim' => $live]), true, now: 0);
    $planned = $times($leg);
    expect($planned->departure['label'] === 'STD' && $planned->arrival['label'] === 'STA'
        && array_keys($planned->details) === ['STD', 'ETOT', 'ELDT', 'STA'],
        'Keep schedule clocks and suppress duplicate EOBT and EIBT.');
    $leg['phase'] = 'Preflight';
    $live = ['eobt' => '0005Z', 'tobt' => '2358Z', 'tsat' => '2355Z', 'ctot' => '0015Z'];
    $ready = $times($leg, $live);
    expect($ready->departure['value'] === '0005Z' && $ready->arrival['label'] === 'STA'
        && $ready->departure['description'] === "Estimated Time of Departure\nSource: vIFF\nCalc: CTOT - 10 min taxi-out"
        && array_keys($ready->details) === ['STD', 'TOBT', 'TSAT', 'CTOT', 'ELDT', 'STA', 'EIBT'],
        'Apply a later slot across midnight and show it only once.');
    $live['ctot'] = '0001Z';
    expect($times($leg, $live)->departure['value'] === '2358Z'
        && $times($leg, $live)->details['ETOT']['value'] === '0008Z', 'Early TSAT and CTOT cannot advance readiness.');
    expect($times($leg, $live)->progressText === 'Estimated departure in 1 minute.'
        && $times($leg, ['assigned_ctot' => '0001Z', 'tobt' => '2358Z'])->progressText === 'Estimated departure in 8 minutes.',
        'Prefer an active CTOT, otherwise count down to ETOT across midnight.');
    $live['tsat'] = '0010Z';
    expect($times($leg, $live)->departure['value'] === '0010Z', 'Later start-up approval constrains ETD.');
    $reposition = ['vamsys' => ['off_blocks_at' => 300, 'off_blocks_confirmed' => true, 'off_source' => 'VATSIM'] + $leg,
        'vatsim' => ['sample' => ['phase' => 'Taxiing to runway', 'off_blocks' => true, 'confirmed_off_blocks_at' => 300]]];
    $stillPreflight = new Flight($reposition);
    $plannedAfterMovement = new FlightTimes($stillPreflight);
    expect($stillPreflight->phase === 'Preflight' && $plannedAfterMovement->departure['label'] === 'ETD'
        && $plannedAfterMovement->arrival['label'] === 'STA' && FlightForecast::actualDeparture($reposition) === null,
        'Keep Preflight and planned gate times when only an ATC fix reports movement.');
    unset($reposition['vamsys']);
    expect(FlightForecast::actualDeparture($reposition) === ['label' => 'AOBT', 'value' => '0005Z'],
        'Keep the network off-block estimate for a flight without Pegasus tracking.');
    $stalePreflight = ['vamsys' => ['atd' => '0005Z'] + $leg];
    $rows = activeFlightRows(['sources' => ['vamsys' => true], 'flights' => ['EXV1' => $stalePreflight]], 'status', 'asc');
    expect($rows[0]['actual'] === 'Preflight' && $rows[0]['times'][0]['label'] === 'ETD',
        'A reported ATD alone does not establish off-block movement.');
    $leg['phase'] = 'Pushing Back';
    $leg['off_blocks_at'] = 300;
    $moving = $times($leg, $live);
    expect($moving->departure['label'] === 'ATD' && $moving->arrival['label'] === 'ETA' && !$moving->airborne
        && array_keys($moving->details) === ['STD', 'AOBT', 'CTOT', 'ELDT', 'STA', 'EIBT'],
        'Switch to actual gate departure and estimated gate arrival immediately at pushback.');
    $live['sample'] = ['airborne' => true, 'takeoff_at' => 1200];
    $air = $times($leg, $live);
    expect($air->progressText === 'Estimated landing in 102 minutes, 20 minutes late.',
        'Subtract taxi-in for landing, keeping the gate schedule difference.');
    $cruise = ['phase' => 'Cruising', 'airborne' => true, 'cruise_count' => 3, 'eldt_at' => 80 * 60] + $leg;
    expect($times($cruise)->progressText === 'Estimated landing in 80 minutes.'
        && $times(['eldt_at' => 77 * 60] + $cruise)->progressText === 'Estimated landing in 77 minutes, 5 minutes early.'
        && $times(['eldt_at' => 82 * 60] + $cruise)->progressText === 'Estimated landing in 82 minutes.'
        && $times(['eldt_at' => 900 * 60, 'sta' => null] + $cruise)->progressText === 'Estimated landing in 900 minutes.'
        && $times(['eldt_at' => -60] + $cruise)->progressText === null,
        'Handle small offsets, exact schedules, long flights without STA and elapsed estimates.');
    expect($air->airborne && $air->arrival['value'] === '0150Z'
        && array_keys($air->details) === ['STD', 'AOBT', 'CTOT', 'ATOT', 'ELDT', 'STA', 'EIBT'],
        'Keep the slot visible after take-off without using it for forecasts.');
    $leg['phase'] = 'Taxiing to gate';
    $leg['ata'] = '2359Z';
    $live['sample']['landing_at'] = 86340;
    $taxi = $times($leg, $live);
    expect($taxi->progressText === 'Flight has landed.' && !$taxi->airborne && $taxi->arrival['label'] === 'ETA' && $taxi->arrival['value'] === '0007Z'
        && $taxi->arrival['description'] === "Estimated Time of Arrival\nSource: VATSIM\nCalc: ALDT + 8 min taxi-in"
        && array_keys($taxi->details) === ['STD', 'AOBT', 'CTOT', 'ATOT', 'ALDT', 'STA', 'EIBT'],
        'Never turn a landing into an actual gate arrival. Add taxi-in across midnight.');
    $leg['phase'] = 'On blocks';
    $leg['ata'] = '0009Z';
    $arrived = $times($leg, $live);
    expect($arrived->arrival['label'] === 'ATA' && $arrived->arrival['value'] === '0009Z'
        && array_keys($arrived->details) === ['STD', 'AOBT', 'CTOT', 'ATOT', 'ALDT', 'STA', 'AIBT']
        && $arrived->details['CTOT']['description'] === "Calculated Take-Off Time\nSource: vIFF",
        'On blocks keep the schedule, slot and actuals in event order.');
    $network = new FlightTimes(new Flight(['ivao' => ['sample' => ['takeoff_at' => 60, 'airborne' => true]]]), true);
    expect($network->departure === null && isset($network->details['ATOT']), 'Never substitute take-off for gate departure.');
    $si = new FlightTimes(new Flight(['sayintentions' => ['taxi_in' => 8, 'sample' => ['landing_at' => 600]]]), true);
    expect($si->arrival['value'] === '0018Z' && str_contains($si->details['ALDT']['description'], 'Source: SI'),
        'Identify SI observations without using airspeed for the gate forecast.');
}

function exerciseForecast(Cache $cache): void
{
    $sources = ['vamsys' => true, 'vatsim' => true];
    $row = ['vamsys' => ['callsign' => 'EXV810', 'taxi_out' => 10, 'taxi_in' => 8, 'std' => '2350Z', 'sta' => '0150Z', 'phase' => 'Preflight'],
        'vatsim' => ['eobt' => '2355Z', 'tobt' => '0005Z', 'tsat' => '0012Z']];
    expect(AircraftSpeeds::landing('A320', 51, 0, 0) === null && AircraftSpeeds::landing('A320', 51, 50, 0) === null
        && AircraftSpeeds::landing('C172', 51, 51, 0) === 3600 && AircraftSpeeds::landing('ZZZZ', 50, 200, 0) === null,
        'Only extrapolate known aircraft above 50 kt.');
    expect(AircraftSpeeds::landing('H/B744/L', 5, 120, 0) === 150
        && AircraftSpeeds::landing('A320/M', 10, 200, 0) === 238
        && AircraftSpeeds::landing('A320', 100, 450, 0) < AircraftSpeeds::landing('AT76', 100, 450, 0),
        'Parse FPL type codes, use final groundspeed and respect the aircraft speed limits.');
    $info = renderFlightInfo('EXV810', ['ivao' => ['taxi_out' => 10, 'taxi_in' => 8, 'sample' => ['airborne' => true, 'takeoff_at' => 3600, 'eta' => 7200]]],
        ['ivao' => true], null, null, time(), false);
    expect(str_contains($info, 'Estimated Landing Time') && str_contains($info, '>ATOT</span>')
        && !str_contains($info, '>ETA</span>'), 'Identify network runway times and expand the labels.');
    expect(str_contains($info, 'IVAO') && !str_contains($info, 'Estimate source') && str_contains($info, 'EIBT')
        && !str_contains($info, 'Aircraft profile'), 'Identify the forecast feed in FLT INFO.');
    $taxi = ['vamsys' => ['std' => '1035Z', 'taxi_out' => 10, 'taxi_in' => 8, 'sta' => '1235Z', 'phase' => 'Taxiing to runway',
        'vamsys_off_blocks_at' => strtotime('10:36 UTC')],
        'vatsim' => ['eobt' => '1055Z', 'sample' => ['off_blocks' => true, 'confirmed_off_blocks_at' => strtotime('10:34 UTC')]]];
    $moving = FlightForecast::departure($taxi);
    expect($moving['label'] === 'AOBT' && $moving['value'] === '1034Z'
        && flightInfoSchedule($taxi['vamsys'], $moving)['label'] === 'On time'
        && flightWatchDelay($taxi['vamsys'], $moving) === null && FlightForecast::takeoff($taxi) === '1044Z'
        && FlightForecast::arrival($taxi)['value'] === '1234Z' && FlightForecast::arrival($taxi)['eldt'] === '1226Z',
        'Observed off-block time replaces the later filed EOBT during taxi.');
    $taxi['vatsim']['ctot'] = '1107Z';
    $slot = FlightForecast::departure($taxi);
    expect($slot['label'] === 'CTOT' && FlightForecast::takeoff($taxi) === '1107Z'
        && flightWatchDelay($taxi['vamsys'], $slot) === 22
        && flightInfoSchedule($taxi['vamsys'], $slot)['label'] === '22 min late'
        && FlightForecast::arrival($taxi)['value'] === '1257Z' && FlightForecast::arrival($taxi)['eldt'] === '1249Z',
        'Compare a taxi CTOT with 1045Z planned takeoff, even when filed EOBT plus taxi would be later.');
    $details = renderFlightInfo('EXV810', $taxi, $sources, null, null, time(), false);
    expect(str_contains($details, '22 min late') && str_contains($details, '>AOBT</span>')
        && str_contains($details, 'Calc: STA + CTOT - (STD + 10 min taxi-out)'), 'Explain observed gate time and runway delay in FLT INFO.');
    $widget = PublicFlights::response(['updated' => time(), 'sources' => $sources, 'flights' => ['EXV810' => $taxi]],
        ['EXV' => 'EXV'], false)['flights'][0];
    expect($widget['departure_time'] === ['kind' => 'ATD', 'utc' => '1034Z', 'observed' => true]
        && $widget['arrival_time']['delay_minutes'] === 22, 'Publish the observed gate departure and slot-adjusted arrival.');
    $custom = $taxi;
    $custom['vamsys']['taxi_out'] = 20;
    $custom['vamsys']['taxi_in'] = 0;
    $customSlot = FlightForecast::departure($custom);
    expect(FlightForecast::arrival($custom)['value'] === '1247Z' && FlightForecast::arrival($custom)['eldt'] === '1247Z'
        && flightWatchDelay($custom['vamsys'], $customSlot) === null
        && flightInfoSchedule($custom['vamsys'], $customSlot)['label'] === '12 min late',
        'Use configured taxi times for the forecast, FLT INFO and Flight Watch.');
    $taxi['vatsim']['ctot'] = '1040Z';
    expect(FlightForecast::takeoff($taxi) === '1040Z' && FlightForecast::arrival($taxi)['value'] === '1230Z',
        'Once moving, use CTOT even if less than 10 minutes remain.');
    unset($taxi['vatsim']['ctot']);
    expect(FlightForecast::arrival($taxi)['value'] === '1234Z', 'A withdrawn CTOT restores the original AOBT.');
    $taxi['vatsim']['sample'] += ['airborne' => true, 'takeoff_at' => strtotime('11:00 UTC')];
    $taxi['vamsys']['atd'] = '1036Z';
    expect(FlightForecast::arrival($taxi)['value'] === '1250Z', 'Observed takeoff supersedes the taxi estimate.');
    $unobserved = ['vamsys' => ['std' => '1035Z', 'taxi_out' => 10, 'taxi_in' => 8, 'sta' => '1235Z', 'airborne' => true, 'phase' => 'Climbing'],
        'ivao' => ['eobt' => '1055Z', 'sample' => ['airborne' => true, 'off_blocks' => true]]];
    expect(FlightForecast::arrival($unobserved)['value'] === '1235Z',
        'Never reapply a filed EOBT delay to a flight first seen airborne.');
    $ground = FlightForecast::departure($row);
    expect($ground['label'] === 'TSAT' && FlightForecast::arrival($row)['value'] === '0212Z'
        && flightWatchDelay($row['vamsys'], $ground) === 22, 'A later TSAT limits TOBT across midnight.');
    $row['vatsim']['ctot'] = '0040Z';
    expect(FlightForecast::takeoff($row) === '0040Z' && FlightForecast::arrival($row)['value'] === '0230Z'
        && FlightForecast::arrival($row)['eldt'] === '0222Z', 'Compare CTOT with planned wheels-up across midnight.');
    $row['vatsim']['ctot'] = '0010Z';
    expect(FlightForecast::takeoff($row) === '0022Z', 'An unreachable CTOT cannot advance readiness.');
    unset($row['vatsim']['ctot']);
    $row['vatsim']['tsat'] = '2358Z';
    expect(FlightForecast::arrival($row)['value'] === '0205Z', 'An early TSAT cannot advance TOBT.');
    unset($row['vatsim']['tobt']);
    expect(FlightForecast::arrival($row)['value'] === '0158Z', 'Use a later TSAT without a TOBT.');
    unset($row['vatsim']['tsat']);
    expect(FlightForecast::arrival($row)['value'] === '0155Z'
        && FlightForecast::arrival(Flight::fresh($row, ['vamsys' => true, 'vatsim' => false])->row)['value'] === '0150Z',
        'Fall back to EOBT and ignore unavailable sources.');
    $row['vamsys']['vamsys_off_blocks_at'] = 7 * 60;
    $row['vatsim']['tsat'] = '0030Z';
    $row['vamsys']['phase'] = 'Taxiing to runway';
    expect(FlightForecast::arrival($row)['value'] === '0207Z', 'An actual departure supersedes all targets.');
    $network = ['vatsim' => ['taxi_in' => 8, 'sample' => ['phase' => 'Climbing', 'airborne' => true, 'eta' => time()], 'filed_eta' => '0315Z']];
    expect(FlightForecast::arrival($network)['eldt'] === '0315Z', 'Do not extrapolate climb speed without a schedule.');
    $http = new FakeHttp([]);
    $vamsys = new Vamsys($http, $cache, 'eta-fixture', 'fixture-secret', '');
    $vatsim = new Vatsim($http, $cache, enabled: false);
    $publisher = new ActiveFlights($cache);
    $now = strtotime('2026-06-06 00:10 UTC');
    $publish = static function (string $phase, int $minute, int $booking = 8810, ?string $eta = '0250Z') use (
        $publisher, $vamsys, $vatsim, $now
    ): array {
        $at = $now + 60 * $minute;
        $publisher->publish([[
            'bookingId' => $booking, 'booking' => ['callsign' => 'EXV810', 'network' => 'VATSIM'],
            'departureAirport' => ['icao' => 'EGLL'], 'arrivalAirport' => ['icao' => 'EDDF'],
            'progress' => ['currentPhase' => $phase, 'std' => '2350Z', 'atd' => '0007Z', 'sta' => '2026-06-06T01:50:00Z',
                'eta' => $eta, 'distanceRemaining' => 300, 'groundSpeed' => 200],
        ]], $vamsys, $vatsim, ['EXV'], static fn (string $message) => throw new RuntimeException($message),
            10, 5, now: $at);
        return $publisher->snapshot(now: $at)['flights'];
    };
    $publish('Pushing Back', -3);
    $rows = $publish('Climbing', 0);
    $timing = (new FlightTimes(new Flight($rows['EXV810'])))->primary;
    expect($timing['value'] === '0207Z' && flightWatchDelay($rows['EXV810']['vamsys'], $timing) === 17
        && !isset($rows['EXV810']['vamsys']['eldt_at']), 'Ignore climb speed and a volatile feed ETA.');
    $onward = ['vamsys' => ['callsign' => 'EXV811', 'phase' => 'Scheduled', 'departure' => 'EDDF',
        'arrival' => 'EDDM', 'scheduled_off_blocks_at' => strtotime('2026-06-06 02:32 UTC')]];
    (new Connections(fixtureConfig()))->attach($rows, [$onward], $now, false);
    expect($rows['EXV810']['vamsys']['connections']['options'][0]['minutes'] === 25, 'Use the same dated ETA for connections.');
    foreach (['Cruising', 'Cruising', 'Climbing', 'Cruising', 'Cruising', 'Cruising', 'Climbing'] as $index => $phase) {
        $flight = $publish($phase, $index + 1)['EXV810'];
        expect(FlightForecast::arrival($flight)['value'] === ($index < 5 ? '0207Z' : '0250Z'),
            'Require three consecutive cruise samples and keep live estimates on step climbs.');
    }
    expect(FlightForecast::arrival($publish('Climbing', 8, 8811)['EXV810'])['value'] === '0150Z',
        'A new booking cannot inherit the previous cruise state or off-block observation.');
    $descent = $publish('Descending', 9, 8811, null)['EXV810'];
    expect(FlightForecast::arrival($descent)['value'] === '0150Z',
        'Do not invent a speed forecast for unknown types.');
    $publisher->publish([[
        'bookingId' => 999, 'booking' => ['callsign' => 'EXV810', 'network' => 'VATSIM'], 'aircraft' => ['code' => 'A320'],
        'departureAirport' => ['icao' => 'EGLL'], 'arrivalAirport' => ['icao' => 'EDDF'],
        'progress' => ['currentPhase' => 'Descending', 'eta' => '0444Z', 'distanceRemaining' => 10, 'groundSpeed' => 200],
    ]], $vamsys, $vatsim, ['EXV'], static fn (string $message) => throw new RuntimeException($message),
        10, 5, now: $now);
    $active = $publisher->snapshot(now: $now)['flights']['EXV810'];
    $active['vatsim'] = ['sample' => ['airborne' => true, 'eta' => $now + 600]];
    $prediction = FlightForecast::arrival($active);
    expect($prediction['eldt'] === '0013Z' && $prediction['value'] === '0018Z' && $prediction['source'] === 'vAMSYS',
        'Use the aircraft-specific landing time, adding taxi-in only to the gate time.');
    unset($active['vamsys']['eldt_at']);
    expect(FlightForecast::arrival($active)['source'] === 'VATSIM' && FlightForecast::arrival($active)['eldt'] === '0020Z',
        'Use network distance when vAMSYS lacks the speed estimate.');
    $active['vatsim']['arrival'] = 'EDDM';
    expect(FlightForecast::arrival($active)['value'] === '0444Z', 'Never borrow distance for a different destination.');
    expect(FlightForecast::arrival(['sayintentions' => ['sample' => ['airborne' => true], 'airspeed' => 300]]) === null,
        'Do not substitute SI airspeed for groundspeed.');
    expect(!$http->calls, 'Forecasting requires no provider calls.');
}

function exerciseTimetable(Cache $cache): void
{
    $now = strtotime('2026-06-05 23:30 UTC');
    $route = ['type' => 'scheduled', 'departure_id' => 9010, 'arrival_id' => 9011, 'hidden' => false,
        'departure_time' => '00:20:00', 'service_days' => ['saturday'], 'start_date' => '2026-06-06T00:00:00Z',
        'end_date' => '2026-06-06T23:59:59Z'];
    $http = new FakeHttp([
        'vAMSYS OAuth' => [['access_token' => 'timetable-test', 'expires_in' => 3600]],
        'vAMSYS timetable airports' => [['data' => [['id' => 9010, 'icao' => 'EDDF']]]],
        'vAMSYS timetable routes' => [
            ['data' => [
                ['callsign' => 'EXV101'] + $route,
                ['callsign' => 'EXV102', 'service_days' => ['friday']] + $route,
                ['callsign' => 'EXV103', 'end_date' => '2026-06-05T23:59:59Z'] + $route,
                ['callsign' => 'EXV104', 'hidden' => true] + $route,
                ['callsign' => 'EXV105', 'departure_time' => '02:51:00'] + $route,
                ['callsign' => 'EXV106'] + $route,
            ], 'meta' => ['next_cursor' => 'more']],
            ['data' => [['flight_number' => 'EXV107', 'service_days' => null, 'departure_time' => '02:50:00'] + $route]],
        ],
        'vAMSYS booking references' => [['data' => ['icao' => 'EDDM']]],
    ]);
    $api = new Vamsys($http, $cache, 'routes-test', 'test', '');
    $report = static fn (string $message) => throw new RuntimeException($message);
    $make = static fn () => new Timetable($api, $cache, 'routes-test', $report);
    $table = $make();
    $first = $table->onward('EDDF', $now + 1200);
    expect($first['partial'] && array_column($first['options'], 'callsign') === ['EXV101', 'EXV106']
        && $first === $table->onward('EDDF', $now + 1200) && count($http->calls) === 4,
        'Fetch one page per worker, share airport data, check operating dates, UTC weekday, visibility and three-hour window.');
    $rows = ['EXV100' => ['vamsys' => ['callsign' => 'EXV100', 'arrival' => 'EDDF', 'airborne' => true, 'taxi_in' => 8, 'eta' => '2350Z']]];
    $scheduled = [['vamsys' => ['departure' => 'EDDF', 'arrival' => 'EDDM', 'phase' => 'Scheduled',
        'callsign' => 'EXV106', 'scheduled_off_blocks_at' => $now + 3600]]];
    $service = new Connections(fixtureConfig(), timetable: $make());
    $service->attach($rows, $scheduled, $now, false);
    $result = $rows['EXV100']['vamsys']['connections'];
    expect(!$result['partial'] && array_column($result['options'], 'minutes') === [30, 40, 180]
        && !empty($result['options'][0]['timetable']) && empty($result['options'][1]['timetable'])
        && end($http->calls)['query']['page[cursor]'] === 'more',
        'Combine the next cached route page with bookings. Prefer a booked time over a timetable duplicate.');
    $html = renderFlightInfo('EXV100', $rows['EXV100'], ['vamsys' => true], null, null, $now, false);
    expect(str_contains($html, 'Timetable') && str_contains($html, 'EXV107'), 'Identify unbooked services in FLT INFO.');
    $rows['EXV100']['vamsys']['connections']['options'] = [];
    $html = renderFlightInfo('EXV100', $rows['EXV100'], ['vamsys' => true], null, null, $now, false);
    expect(str_contains($html, '<h3>Connecting flights</h3><p class="muted">No flights found within 3 hours.</p>')
        && !str_contains($html, 'Possible connections') && !str_contains($html, 'Tight below'), 'Compact empty connection block.');
    $offline = new FakeHttp(['vAMSYS timetable airports' => [new ApiFailure('fixture down')]]);
    $api = new Vamsys($offline, $cache, 'routes-test', 'test', '');
    $fallback = new Connections(fixtureConfig(),
        timetable: new Timetable($api, $cache, 'unavailable', static fn () => null));
    $fallback->attach($rows, $scheduled, $now, false);
    $result = $rows['EXV100']['vamsys']['connections'];
    expect($result['partial'] && array_column($result['options'], 'callsign') === ['EXV106'], 'Keep bookings during route outages.');
}

function exerciseConnections(string $directory, Settings $settings, Cache $cache): void
{
    $config = fixtureConfig();
    $service = new Connections($config);
    $now = time();
    $http = new FakeHttp([]);
    $cache->store('vamsys-current-bookings:conx-test', ['checked' => $now, 'bookings' => []]);
    $vamsys = new Vamsys($http, $cache, 'conx-test', 'fixture-secret', '');
    $publisher = new ActiveFlights($cache);
    $publisher->publish([
        ['booking' => ['callsign' => 'EXV701', 'network' => 'IVAO'], 'arrivalAirport' => ['icao' => 'EDDF'],
            'progress' => ['currentPhase' => 'Descending', 'eta' => gmdate('c', $now + 1800)]],
        ['booking' => ['callsign' => 'EXV702'], 'departureAirport' => ['icao' => 'EDDF'], 'arrivalAirport' => ['icao' => 'EGLL'],
            'progress' => ['currentPhase' => 'Preflight', 'eobt' => gmdate('c', $now + 5400)]],
    ], $vamsys, new Vatsim($http, $cache, enabled: false), ['EXV'], static fn (string $message) => throw new RuntimeException($message),
        10, 8, now: $now, includeBookings: true, connections: $service);
    expect(!$http->calls && str_contains(Connections::reply('EXV', 'EXV701', Hoppie::IVAO, $publisher->snapshot()), 'EXV702 EGLL'),
        'The worker publishes onward flights for IVAO without extra provider requests.');
    $now = strtotime('2026-06-05 23:30 UTC');
    $in = ['callsign' => 'EXV701', 'arrival' => 'EDDF', 'departure' => 'EGLL', 'network' => 'VATSIM',
        'phase' => 'Descending', 'airborne' => true, 'taxi_in' => 8, 'eta' => '2350Z'];
    $rows = ['EXV701' => ['vamsys' => $in], 'EXV702' => ['vamsys' => ['callsign' => 'EXV702', 'landed' => true] + $in]];
    $out = static fn (string $call, int $gap, array $extra = []): array => ['vamsys' => $extra + [
        'callsign' => $call, 'phase' => 'Scheduled', 'booking_only' => true, 'departure' => 'EDDF', 'arrival' => 'EDDM',
        'scheduled_off_blocks_at' => $now + (20 + $gap) * 60,
    ]];
    $service->attach($rows, [$out('EXV306', 45), $out('EXV305', 25), $out('EXV305', 26), $out('EXV701', 5),
        $out('EXV307', 1, ['departure' => 'EDDH']), $out('EXV308', 2, ['airborne' => true]), $out('EXV309', 181),
        $out('EXV310', 0), $out('EXV311', 180), $out('EXV312', 1445)], $now, true);
    $board = ['flights' => $rows, 'sources' => ['vamsys' => true], 'updated' => $now];
    $conx = $rows['EXV701']['vamsys']['connections'];
    expect(array_column($conx['options'], 'minutes') === [25, 45, 180] && !$conx['options'][1]['tight']
        && !isset($rows['EXV702']['vamsys']['connections']), 'Use the correct airport, date, boundaries and active leg.');
    $later = $rows;
    $service->attach($later, [$out('EXV305', 25) + ['vatsim' => ['eobt' => '0015Z', 'tobt' => '0030Z']]], $now, false);
    expect($later['EXV701']['vamsys']['connections']['options'][0]['minutes'] === 40,
        'Count transfer time from EIBT to the later TOBT after midnight.');
    $reply = Connections::reply('EXV', 'EXV701', Hoppie::VATSIM, $board);
    expect(str_starts_with($reply, "CONX FROM EXV\n\nEDDF EIBT 2350Z\nEXV305 ") && !str_contains($reply, 'MIN TRANSFER'),
        'List onward flights immediately after the arrival ETA.');
    expect(str_contains($reply, 'EXV305 EDDM 0015Z 25M!') && str_contains($reply, 'PARTIAL DATA')
        && !str_contains(Connections::reply('EXV', 'EXV701', Hoppie::IVAO, $board), 'EXV305')
        && !str_contains(Connections::reply('EXV', 'EXV701', Hoppie::VATSIM, ['sources' => []] + $board), 'EXV305')
        && !str_contains(Connections::reply('EXV', 'EXV701', Hoppie::VATSIM,
            ['previous_legs' => ['vatsim' => ['EXV701' => true]]] + $board), 'EXV305'), 'Respect network, availability and previous legs.');
    $long = $board;
    $long['flights']['EXV701']['vamsys']['connections']['options'] = array_fill(0, 5,
        ['callsign' => 'EXV1234567890123'] + $conx['options'][0]);
    $text = Connections::reply('EXV', 'EXV701', Hoppie::VATSIM, $long);
    expect(strlen($text) <= Hoppie::TELEX_MAX_LENGTH && max(array_map('strlen', explode("\n", $text))) <= 24
        && str_contains($text, 'PARTIAL DATA'), 'Keep whole rows and warnings in a single packet.');
    $log = new OpsLog($directory);
    $http = new FakeHttp(['Hoppie poll' => ['ok {EXV701 telex {CONX}}'], 'Hoppie ping' => ['ok {EXV EXV701}'], 'Hoppie telex' => ['ok']]);
    $report = static function (string $message): void { throw new RuntimeException($message); };
    $requests = new Requests(new Hoppie($http, 'test', ['EXV']), new Vatsim($http, $cache), ['EXV'], $report, $settings, $cache, $log);
    $requests->respond(['EXV' => $requests->receive('EXV')], $board);
    expect(end($http->calls)['form']['packet'] === $reply, 'Respond to CONX using only the supplied board.');
    $cache->expire('telex-command:EXV701:CONX:');
    $offline = new FakeHttp(['Hoppie poll' => ['ok {EXV701 telex {CONX}}'], 'Hoppie ping' => ['ok {EXV}']]);
    $requests = new Requests(new Hoppie($offline, 'test', ['EXV']), new Vatsim($offline, $cache), ['EXV'], $report, $settings, $cache, $log);
    $pending = $log->pendingAutomaticReplies('EXV', Hoppie::VATSIM);
    $requests->respond(['EXV' => $requests->receive('EXV')], $board);
    expect(count($offline->calls) === 2 && $log->pendingAutomaticReplies('EXV', Hoppie::VATSIM) === $pending,
        'Do not send or defer connection details for an offline callsign.');
    $before = $_GET;
    try {
        $_GET = ['flight_view' => 'tight'];
        $html = activeFlightsPanel($board, ['EXV' => 'EXV'], [], $config, true, 1, $log);
        expect(str_contains($html, 'CONX 25 min') && !str_contains($html, 'EXV702') && str_contains($html, 'type=delays')
            && str_contains($html, 'All flights <strong>2'), 'Filter before pagination and keep the company totals.');
        $_GET = ['flight_view' => 'watch'];
        $board['flights']['EXV701']['vamsys']['sta'] = '2325Z';
        $board['flights']['EXV703'] = ['vamsys' => ['callsign' => 'EXV703', 'std' => '2350Z', 'eobt' => '0006Z']];
        $board['flights']['EXV704'] = ['vamsys' => ['callsign' => 'EXV704', 'std' => '2350Z', 'eobt' => '0005Z']];
        $html = activeFlightsPanel($board, ['EXV' => 'EXV'], [], $config, false);
        expect(str_contains($html, 'Flight Watch <strong>3') && str_contains($html, '2350Z <small class="watch-delay">(+25)</small>')
            && str_contains($html, 'CONX 25 min') && str_contains($html, '0006Z <small class="watch-delay">(+16)</small>')
            && str_contains($html, 'EXV704') && !str_contains($html, 'EXV702'),
            'Count each watched flight once, include exactly 15 minutes across midnight and exclude landed flights.');
        $board['sources']['vamsys'] = false;
        expect(str_contains(activeFlightsPanel($board, ['EXV' => 'EXV'], [], $config, false), 'Flight Watch <strong>0'),
            'Do not flag stale schedule or transfer data.');
    } finally {
        $_GET = $before;
    }
}

function exerciseTurnaround(string $directory, Settings $settings, Cache $cache): void
{
    $log = new OpsLog($directory);
    $report = static function (string $message): void { throw new RuntimeException($message); };
    $http = new FakeHttp([
        'Hoppie poll' => ['ok {EXV709 telex {DLY 20 WX}}'],
        'Hoppie ping' => ['ok {EXV EXV709}'],
        'Hoppie telex' => ['ok'],
    ]);
    $client = new Hoppie($http, 'turnaround', ['EXV']);
    $vatsim = new Vatsim($http, $cache);
    $worker = new OpsWorker($log, $client, $vatsim, ['EXV' => 'EXV'], $report);
    $flight = ['EXV709' => ['vatsim' => ['session' => 'a', 'arrival' => 'EGLL',
        'sample' => ['ground_at_destination' => true, 'airborne' => true]]]];
    $log->deferAutomatic('arrival:99142', 'EXV', 'EXV709', 'automatic_out', 'OLD', 'Offline.');
    $log->deferAutomatic('ivao-fixture', 'EXV', 'EXV709', 'automatic_out', 'OTHER', 'Offline.', Hoppie::IVAO);
    $worker->syncContacts($flight, []);
    expect($client->awaitingContact('EXV709') && !$client->send('EXV', 'EXV709', 'OLD', automatic: true)
        && !$http->calls && $log->deferredAutomatic('arrival:99142')['status'] === 'expired'
        && $log->deferredAutomatic('ivao-fixture')['status'] === 'pending', 'End only the landed callsign and network queue.');
    $worker->syncContacts([], ['EXV' => [['type' => 'cpdlc', 'text' => 'REQUEST LOGON', 'from' => 'EXV709']]]);
    expect($client->awaitingContact('EXV709') && !$client->awaitingContact('EXV710'), 'A protocol notice cannot lift the hold.');
    expect($settings->telexEnabled('DLY'), 'Delay receipts are enabled by default.');
    $requests = new Requests($client, $vatsim, ['EXV'], $report, $settings, $cache, $log);
    $batches = ['EXV' => $requests->receive('EXV')];
    $worker->syncContacts($flight, $batches);
    $requests->respond($batches);
    expect(!$client->awaitingContact('EXV709') && str_contains(end($http->calls)['form']['packet'], 'DLY 20 MIN RECEIVED'),
        'A new TELEX allows replies after the reachability check.');
    $flight['EXV709']['vamsys'] = ['session' => '92174', 'network' => 'VATSIM', 'landed' => true];
    $worker->syncContacts($flight, []);
    expect(!$client->awaitingContact('EXV709'), 'A delayed vAMSYS landing for the same flight cannot rearm the hold.');
    $flight['EXV709']['vamsys']['session'] = '92175';
    $worker->syncContacts($flight, []);
    expect($client->awaitingContact('EXV709'), 'A new booking can land with the same callsign.');
    $worker->syncContacts([], ['EXV' => [['type' => 'pdc', 'text' => 'REQUEST', 'from' => 'EXV709']]]);
    expect(!$client->awaitingContact('EXV709'), 'A directly observed PDC is new contact.');
    $now = time();
    $worker->syncContacts(['EXV711' => $flight['EXV709']], [], $cache, $now - 86400);
    $log->pruneContacts($now);
    $worker->syncContacts(['EXV711' => $flight['EXV709']], [], $cache, $now);
    expect(!$client->awaitingContact('EXV711'), 'Continuous landing reports must not reopen an expired hold.');
    $flight['EXV709']['vamsys']['session'] = '92176';
    $worker->syncContacts(['EXV711' => $flight['EXV709']], [], $cache, $now);
    expect($client->awaitingContact('EXV711'), 'A different booking can still create a new hold after expiry.');
    $offline = new FakeHttp(['Hoppie poll' => ['ok {EXV710 telex {DLY 12 ATC}}'], 'Hoppie ping' => ['ok {EXV}']]);
    (new Requests(new Hoppie($offline, 'offline-test', ['EXV']), $vatsim, ['EXV'], $report, $settings, $cache, $log))->poll('EXV');
    expect(count($offline->calls) === 2 && !in_array('EXV710', array_column($log->pendingAutomaticReplies('EXV'), 'aircraft'), true),
        'An offline callsign receives no immediate or deferred delay acknowledgement.');
    $settings->setTelexEnabled('DLY', false);
    expect(!(new Settings($directory))->telexEnabled('DLY'), 'An explicit opt-out survives a settings reload.');

    $log->record('EXV', 'EXV709', 'manual_in', 'DLY 1234', 'received');
    $log->record('EXV', 'EXV709', 'manual_in', 'DLY 0', 'received');
    $filters = ['type' => 'delays', 'callsign' => 'EXV709'];
    $rows = $log->latest($filters, '42');
    expect(count($rows) === 1 && $rows[0]['delay_minutes'] === 20 && $rows[0]['unread']
        && $log->countMessages($filters) === 1, 'Only valid reports create tasks and they remain unread.');
    $id = $rows[0]['id'];
    $a = ['id' => '42', 'name' => 'Alpha', 'admin' => false];
    $b = ['id' => '43', 'name' => 'Bravo', 'admin' => false];
    expect($log->updateDelay($id, 0, 'claim', $a) && !$log->updateDelay($id, 0, 'claim', $b)
        && !$log->updateDelay($id, 1, 'resolve', $b) && !$log->updateDelay($id, 1, 'release', $b),
        'Prevent competing claims and protect ownership.');
    expect($log->updateDelay($id, 1, 'release', $a) && $log->updateDelay($id, 2, 'claim', $b)
        && $log->updateDelay($id, 3, 'resolve', $b) && $log->countMessages($filters) === 0
        && $log->replyTarget($id)['aircraft'] === 'EXV709', 'Handover and resolution retain the original reply address.');
}

function exerciseStandUpdates(string $directory, Settings $settings, Cache $cache): void
{
    $settings->setFleetFilter(false);
    $settings->setAutomaticAcars(true);
    $settings->setTelexEnabled('arrival_info', true);
    expect(!$settings->telexEnabled('stand_updates'), 'Stand updates require explicit opt-in.');
    $settings->setTelexEnabled('stand_updates', true);
    $cache->store('airport-catalogue', ['loaded_at' => time(), 'locations' => ['EGLL' => [51.47, -0.45, 80]]]);
    $cache->store('ukcp-stands', ['EGLL' => [['id' => 1, 'identifier' => '501'], ['id' => 2, 'identifier' => '502']]]);
    $cache->store('ukcp-stands-daily-refresh', []);
    $delivery = new DeliveryState($directory);
    $session = gmdate('c', time() - 600);
    $flight = ['bookingId' => 98847, 'booking' => ['network' => 'VATSIM', 'callsign' => 'EXV701'],
        'arrivalAirport' => ['icao' => 'EGLL'], 'progress' => ['altitude' => 18000, 'distanceRemaining' => 80]];
    $run = static function (array|ApiFailure|string $assignments, string|ApiFailure $response = 'ok',
        int $distance = 80, bool $landed = false) use ($directory, $settings, $cache, $delivery, $session, $flight): array {
        $pilot = ['callsign' => 'EXV701', 'logon_time' => $session, 'last_updated' => gmdate('c'), 'groundspeed' => 300,
            'latitude' => 51.47, 'longitude' => 1, 'altitude' => 18000, 'flight_plan' => ['departure' => 'EDDF', 'arrival' => 'EGLL']];
        $http = new FakeHttp([
            'UKCP assignments' => [$assignments],
            'VATSIM feed' => [['pilots' => [$pilot, ['callsign' => 'EXV702'] + $pilot], 'atis' => []]],
            'VATSIM audio clients' => [[]], 'VATSIM METAR' => ['EGLL ' . gmdate('dHi') . 'Z CAVOK'],
            'Hoppie ping' => ['ok {EXV EXV701}'], 'Hoppie telex' => [$response],
        ]);
        $errors = [];
        $report = static function (string $message) use (&$errors): void { $errors[] = $message; };
        $vatsim = new Vatsim($http, $cache, useStoredSnapshot: false);
        $ukcp = new Ukcp($http, $cache);
        $board = new ActiveFlights($cache);
        $board->publish([], new Vamsys($http, $cache, 'fixture', 'test', ''), $vatsim, ['EXV'], $report, 10, 8,
            airports: new Airports($http, $cache), ukcp: $ukcp);
        $snapshot = $board->snapshot();
        $flight['progress']['distanceRemaining'] = $distance;
        if ($landed) {
            $flight['progress']['ata'] = '1210Z';
        }
        $arrivals = new Arrivals(null, $vatsim, new Hoppie($http, 'fixture', ['EXV']), $settings, $delivery,
            Config::load($directory, useEnvironment: false), ['EXV' => 'EXV'], $ukcp, $report, new OpsLog($directory), cache: $cache);
        $arrivals->run(['EXV'], [$flight], boardFlights: $snapshot['flights']);
        $calls = array_column($http->calls, 'service');
        expect(count(array_keys($calls, 'UKCP assignments')) === 1, 'Share one request across both flights and ARRINFO.');
        $html = renderFlightInfo('EXV701', $snapshot['flights']['EXV701'], $snapshot['sources'], 'EXV', null, time(), false);
        return ['packet' => array_search('Hoppie telex', $calls, true) === false ? '' : end($http->calls)['form']['packet'],
            'html' => $html, 'errors' => $errors, 'ping' => in_array('Hoppie ping', $calls, true)];
    };
    $one = [['callsign' => 'EXV701', 'stand_id' => 1, 'assignment_source' => 'system_auto']];
    $two = [['callsign' => 'EXV701', 'stand_id' => 2, 'assignment_source' => 'user']];
    expect(str_contains($run([])['packet'], 'ARRINFO FROM EXV'), 'Start watching after successful ARRINFO.');
    $first = $run($one);
    expect(str_starts_with($first['packet'], "STANDINFO FROM EXV\n\n") && str_contains($first['packet'], 'EXPECT 501')
        && str_contains($first['html'], '501 (UKCP AUTO)'),
        'Report a late assignment in the cockpit and flight details.');
    expect(!$run($one)['ping'] && !$run($two, distance: 3)['ping'],
        'Skip reachability checks for unchanged stands and short final.');
    $change = $run($two);
    expect(str_contains($change['packet'], "PREVIOUS 501\nEXPECT 502") && str_contains($change['html'], '502 (UKCP USER)'),
        'Report changes with the previous stand and display the new source.');
    expect(!$run([])['ping'] && !$run($two)['ping'], 'Ignore a transient disappearance.');
    expect($run('{}')['errors'] !== [] && $run(new ApiFailure('Outage'))['errors'] !== [], 'Reject malformed and unavailable feeds.');
    expect(!$run([])['ping'], 'Only a valid response can start confirming a withdrawal.');
    $key = 'ukcp-watch:98847:EXV701:EGLL:' . $session;
    $cache->store($key, ['stand' => '502', 'missing' => time() - 60]);
    expect(str_contains($run([])['packet'], 'NO CURRENT ASSIGNMENT') && !$run([])['ping'], 'Notify once after confirmed withdrawal.');
    $settings->setTelexEnabled('stand_updates', false);
    expect(!$run($one)['ping'], 'Respect disabled stand updates.');
    $settings->setTelexEnabled('stand_updates', true);
    expect($run($one, new ApiFailure('Uncertain delivery'))['errors'] !== [] && !$run($one)['ping'],
        'Do not repeat a stand update after unknown acceptance.');
    expect($cache->has($key) && !$run($two, landed: true)['ping'] && !$cache->has($key) && !$run($two)['ping'],
        'Landing ends the stand watch even if later samples omit ATA.');
    $settings->setTelexEnabled('stand_updates', false);
    foreach (['ukcp-stands', 'ukcp-stands-daily-refresh', 'airport-catalogue', 'vatsim', 'ops-active-flights', 'ops-flight-matching'] as $name) {
        $cache->expire($name);
    }
}

function exerciseUkcp(Cache $cache): void
{
    $http = new FakeHttp([
        'UKCP stand catalog' => [['EGLL' => [['id' => 709, 'identifier' => '216']]]],
        'UKCP assignments' => [
            [['callsign' => 'DLH123', 'stand_id' => 709]],
            [['callsign' => 'DLH123', 'stand_id' => 709]],
        ],
    ]);
    $ukcp = new Ukcp($http, $cache);
    expect($ukcp->stand('ZZZZ', 'DLH123') === 'BY ATC' && count($http->calls) === 1,
        'Load the public catalog without requesting assignments for an unsupported airport.');
    expect($ukcp->stand('EGLL', 'DLH123') === '216', 'Resolve a stand using the online catalog.');
    expect((new Ukcp($http, $cache))->stand('EGLL', 'DLH123') === '216' && count($http->calls) === 3,
        'Reuse the cached online catalog in the next worker run.');

    $cache->expire('ukcp-stands-daily-refresh');
    $http = new FakeHttp([
        'UKCP stand catalog' => [['EGLL' => [['id' => 709, 'identifier' => '']]]],
        'UKCP assignments' => [
            [['callsign' => 'DLH123', 'stand_id' => 709]],
            [['callsign' => 'DLH123', 'stand_id' => 709]],
        ],
    ]);
    expect((new Ukcp($http, $cache))->stand('EGLL', 'DLH123') === '216',
        'Keep the last valid catalog after an invalid refresh.');
    expect((new Ukcp($http, $cache))->stand('EGLL', 'DLH123') === '216' && count($http->calls) === 3,
        'Wait before retrying an unsuccessful catalog refresh.');
}

function exerciseRouting(string $directory): void
{
    $env = $directory . '/.env';
    file_put_contents($env, "CALLSIGN_PREFIXES=\"MQT,MQC\"\n");
    $config = Config::load($directory, useEnvironment: false);
    expect($config->routes() === ['MQT' => 'MQTOPS', 'MQC' => 'MQCOPS'], 'Append OPS to each default station.');
    expect($config->dataDirectory() === $directory . '/data' && $config->sessionDirectory() === $directory . '/sessions',
        'Use the fixed private project directories.');

    file_put_contents($env, "CALLSIGN_PREFIXES=\"MQT,MQC\"\nCALLSIGN_STATION_ROUTES=\"MQT=MQT,MQC=MQT\"\n");
    expect(array_values(array_unique(Config::load($directory, useEnvironment: false)->routes())) === ['MQT'],
        'The worker polls a shared ground station only once.');

    file_put_contents($env, "CALLSIGN_PREFIXES=\"MQT,MQC,MQTZ\"\nCALLSIGN_STATION_ROUTES=\"MQT=MQT,MQTZ=MQTZ\"\n");
    expect(Config::load($directory, useEnvironment: false)->routes() === ['MQTZ' => 'MQTZ', 'MQT' => 'MQT', 'MQC' => 'MQCOPS'],
        'Apply per-prefix overrides and route the longest prefix first.');

    file_put_contents($env, "CALLSIGN_PREFIXES=\"MQT\"\nCALLSIGN_STATION_ROUTES=\"MQC=MQC\"\n");
    try {
        Config::load($directory, useEnvironment: false)->routes();
        throw new RuntimeException('An override for an unknown prefix must be rejected.');
    } catch (RuntimeException $error) {
        expect(str_starts_with($error->getMessage(), 'CALLSIGN_STATION_ROUTES'), 'Report a routing configuration error.');
    }
    unlink($env);
}

function exerciseFleet(string $directory, Settings $settings, DeliveryState $delivery, Cache $cache, \Closure $report): void
{
    expect(!$settings->aircraftPolicy()['enabled'], 'The aircraft filter is off on a fresh install.');
    expect(!$settings->setAircraftOption('D-EXVA', 'selected', true), 'Reject aircraft changes while the filter is off.');
    $http = new FakeHttp([
        'vAMSYS OAuth' => [['access_token' => 'fleet-token', 'expires_in' => 3600]],
        'vAMSYS fleet' => [
            ['data' => [['id' => 5, 'name' => 'Airbus A320', 'code' => 'A320']], 'meta' => ['next_cursor' => 'next']],
            ['data' => [['registration' => 'D-EXVA', 'name' => 'Example Aircraft']], 'meta' => ['next_cursor' => 'tail']],
            ['data' => [['registration' => 'D-EXVB', 'name' => 'Example Two']]],
            ['data' => [['id' => 7, 'name' => 'Boeing 737', 'code' => 'B738']], 'meta' => ['next_cursor' => null]],
            ['data' => [['registration' => 'D-EXVC', 'name' => 'Example Three']]],
        ],
    ]);
    $vamsys = new Vamsys($http, $cache, 'fleet-test-client', 'test-secret', 'ops:read');
    $settings->setFleetFilter(true);
    expect(array_keys($vamsys->aircraft()) === ['D-EXVA', 'D-EXVB', 'D-EXVC'], 'Join paginated fleet and aircraft data.');
    expect($vamsys->aircraft()['D-EXVA']['type'] === 'Airbus A320', 'Display the corresponding fleet type and cache the list.');
    expect($http->calls[4]['query']['page[cursor]'] === 'next'
        && $http->calls[3]['query']['page[cursor]'] === 'tail', 'Follow the documented cursors for both collections.');
    try {
        $vamsys->aircraft(refresh: true);
        throw new RuntimeException('Immediate refresh must be rate-limited.');
    } catch (ApiFailure $error) {
        expect($error->status === 429 && count($http->calls) === 6 && $vamsys->fleetStatus()['retry_in'] > 0,
            'Enforce a cooldown without requesting the fleet again.');
    }

    $fleetKey = 'vamsys-fleet-catalog:fleet-test-client';
    $previous = $vamsys->aircraft();
    $oldStamp = time() - 45 * 86400;
    $cache->store($fleetKey, ['loaded_at' => $oldStamp, 'aircraft' => $previous]);
    expect($vamsys->aircraft() === $previous && $vamsys->fleetStatus()['loaded_at'] === $oldStamp
        && count($http->calls) === 6, 'Keep serving an old fleet snapshot during a refresh cooldown.');
    $cache->expire($fleetKey . ':cooldown');
    $refreshHttp = new FakeHttp(['vAMSYS fleet' => [
        new ApiFailure('Fleet unavailable', 503),
        ['data' => [['id' => 5, 'name' => 'Airbus A320', 'code' => 'A320']]],
        ['data' => [['registration' => 'D-EXVD', 'name' => 'Refreshed Aircraft']]],
    ]]);
    $refreshVamsys = new Vamsys($refreshHttp, $cache, 'fleet-test-client', 'test-secret', 'ops:read');
    try {
        $refreshVamsys->aircraft(refresh: true);
        throw new RuntimeException('Manual refresh must report provider failures.');
    } catch (ApiFailure) {
        expect($refreshVamsys->aircraft() === $previous && $refreshVamsys->fleetStatus()['loaded_at'] === $oldStamp,
            'A failed refresh preserves the aircraft and timestamp.');
    }
    $cache->expire($fleetKey . ':cooldown');
    expect(array_keys($refreshVamsys->aircraft(refresh: true)) === ['D-EXVD']
        && $refreshVamsys->fleetStatus()['loaded_at'] > $oldStamp, 'Refresh replaces the snapshot and timestamp.');

    $flight = static fn (int $id, string $registration, string $callsign): array => [
        'bookingId' => $id,
        'booking' => ['network' => 'VATSIM', 'callsign' => $callsign],
        'aircraft' => ['registration' => $registration, 'code' => 'A320'],
        'progress' => ['altitude' => 12000, 'distanceRemaining' => 85, 'groundSpeed' => 250],
        'arrivalAirport' => ['icao' => 'EGLL'],
    ];
    $http = new FakeHttp([
        'vAMSYS flight map' => [
            ['data' => [$flight(11, 'D-EXVA', 'EXV123'), $flight(12, 'D-EXVB', 'EXV124')]],
            ['data' => [$flight(11, 'D-EXVA', 'EXV123'), $flight(12, 'D-EXVB', 'EXV124')]],
            ['data' => [$flight(12, 'D-EXVB', 'EXV124'), $flight(13, 'D-EXVC', 'OTHER999')]],
        ],
        'VATSIM METAR' => ['EGLL 121200Z 05005KT CAVOK 15/07 Q1011'],
        'Hoppie ping' => ['ok {EXV EXV123}', 'ok {EXV EXV124}'],
        'Hoppie telex' => ['ok', 'ok'],
    ]);
    $arrivals = new Arrivals(
        new Vamsys($http, $cache, 'fleet-test-client', 'test-secret', 'ops:read'),
        new Vatsim($http, $cache), new Hoppie($http, 'test-logon', ['EXV']), $settings, $delivery,
        Config::load($directory, useEnvironment: false), ['EXV' => 'EXV'], null, $report
    );
    $arrivals->run(['EXV']);
    expect($delivery->arrivalStatus('11') === null, 'An active filter with no selections sends no TELEX.');
    expect($settings->setAircraftOption('D-EXVA', 'selected', true), 'Persist the selected aircraft.');
    expect($settings->setAircraftOption('D-EXVA', 'single_line', true), 'Persist independent single-line formatting.');
    $arrivals->run(['EXV']);
    expect($delivery->arrivalStatus('11') === 'sent' && $delivery->arrivalStatus('12') === null, 'Send only to selected registrations.');
    $firstSend = array_values(array_filter($http->calls, static fn (array $call): bool => $call['service'] === 'Hoppie telex'))[0];
    expect(!str_contains($firstSend['form']['packet'], "\n"), 'Use single-line formatting on the configured aircraft.');
    $settings->setFleetFilter(false);
    $arrivals->run(['EXV']);
    expect($delivery->arrivalStatus('12') === 'sent' && $delivery->arrivalStatus('13') === null,
        'With the filter off, allow unselected aircraft with company callsigns without calling the fleet API.');
    expect($settings->aircraftPolicy()['aircraft']['D-EXVA']['selected'], 'Disabling the filter preserves selections.');
    $settings->setFleetFilter(true);
    expect($settings->setAircraftOption('D-EXVA', 'selected', false)
        && !$settings->aircraftPolicy()['aircraft']['D-EXVA']['selected']
        && $settings->aircraftPolicy()['aircraft']['D-EXVA']['single_line'], 'Deactivating one aircraft preserves its single-line setting.');
    $settings->setAutomaticAcars(false);
    expect($arrivals->run(['EXV']) === null && !$settings->aircraftPolicy()['active'],
        'The master switch pauses Arrival Info without calling any provider.');
}

function exerciseRetention(string $directory, DeliveryState $delivery, WorkerState $workerState): void
{
    $now = new \DateTimeImmutable('2026-07-12 12:00:00', new \DateTimeZone('UTC'));
    $cutoff = $now->modify('-365 days');
    $ops = new OpsLog($directory);
    $ops->record('EXV', 'EXV123', 'manual_in', 'old', 'received');
    $ops->record('EXV', 'EXV123', 'manual_in', 'at cutoff', 'received');
    $stamp = $now->getTimestamp();
    $ops->updateContacts(Hoppie::VATSIM, ['EXV93' => ['track' => 'same']], [], $stamp - 86400);
    $ops->updateContacts(Hoppie::VATSIM, ['EXV93' => ['track' => 'same', 'booking' => '93']], [], $stamp - 60);
    expect($ops->awaitingContact(Hoppie::VATSIM, 'EXV93', $stamp - 1)
        && !$ops->awaitingContact(Hoppie::VATSIM, 'EXV93', $stamp), 'Late booking confirmation cannot extend a landing hold.');
    $delivery->observeDeparture('expired', 'EXV94', 'EDDF', $stamp - 172801);
    $delivery->observeDeparture('recent', 'EXV95', 'EDDF', $stamp - 172799);
    $delivery->saveViffTimings('expired', ['tobt' => null, 'ctot' => null, 'airborne' => 1], $stamp - 1800);
    $events = new \SQLite3($directory . '/worker.sqlite3');
    $events->exec("INSERT INTO cron_events VALUES ('old-test', " . ($stamp - 30 * 86400 - 1)
        . ", 'failure'), ('new-test', " . ($stamp - 30 * 86400) . ", 'failure')");
    $dispatch = new \SQLite3($directory . '/acars.sqlite3');
    $dispatch->exec("INSERT INTO arrivals VALUES ('91', 'sent', '2026-07-10 11:59:59'),
        ('92', 'sent', '2026-07-10 12:00:00')");
    $history = new \SQLite3($directory . '/acars.sqlite3');
    $history->exec("UPDATE messages SET stamp = " . ($cutoff->getTimestamp() - 1) . " WHERE body = 'old'");
    $history->exec("UPDATE messages SET stamp = " . $cutoff->getTimestamp() . " WHERE body = 'at cutoff'");

    pruneHistory($workerState, $delivery, $ops, $now);
    expect(!$dispatch->querySingle("SELECT count(*) FROM arrival_contacts WHERE aircraft='EXV93'")
        && !$dispatch->querySingle("SELECT count(*) FROM viff_timings WHERE session='expired'")
        && !$dispatch->querySingle("SELECT count(*) FROM departure_info WHERE session='expired'")
        && $dispatch->querySingle("SELECT count(*) FROM departure_info WHERE session='recent'") === 1,
        'Hourly cleanup removes old landing, session and delivery state.');
    expect($events->querySingle("SELECT service FROM cron_events WHERE service LIKE '%-test'") === 'new-test',
        'Cron event history is limited to 30 days.');
    $events->close();
    expect($delivery->arrivalStatus('91') === null && $delivery->arrivalStatus('92') === 'sent',
        'Delete only arrival records strictly older than 48 hours.');
    $bodies = array_column($ops->latest(['callsign' => 'EXV123']), 'body');
    expect(!in_array('old', $bodies, true) && in_array('at cutoff', $bodies, true),
        'Prune historical messages even when Ops is disabled.');

    $later = $now->modify('+2 minutes');
    pruneHistory($workerState, $delivery, $ops, $later);
    expect($delivery->arrivalStatus('92') === 'sent', 'Skip repeated operational cleanup during the same UTC hour.');
    pruneHistory($workerState, $delivery, $ops, $now->modify('+1 hour'));
    expect($delivery->arrivalStatus('92') === null, 'Resume operational cleanup the next UTC hour.');

    $dispatch->close();
    $history->close();
}

function exerciseOps(string $directory, Cache $cache, \Closure $report): void
{
    $settings = new Settings($directory);
    $log = new OpsLog($directory);
    $template = "Bitte die äußere Tür bestätigen.\nDanke.";
    $templateId = $settings->saveTemplate(0, 'Confirm arrival', $template);
    expect(in_array(['id' => $templateId, 'title' => 'Confirm arrival', 'body' => "BITTE DIE AEUSSERE TUER BESTAETIGEN.\nDANKE."],
        $settings->templates(), true), 'Store normalized template text without turning soft wraps into newlines.');
    expect(OpsLog::validateTelex("Ärger, O\u{0308}l, Übung.\nFuß, ẞ.") === "AERGER, OEL, UEBUNG.\nFUSS, SS.",
        'Normalize German characters in manual TELEX before checking the packet limits.');
    $automatic = $log->record('EXV', 'EXV987', 'automatic_in', 'VATSIM', 'received');
    expect($log->replyTarget($automatic) === null, 'Automatic commands cannot open a reply target.');
    $manual = $log->record('EXV', 'EXV987', 'manual_in', 'PLEASE CONTACT ME', 'received');
    $target = conversationTarget($log, ['EXV' => 'EXV'], ['flights' => []], $manual, '');
    expect($target === ['station' => 'EXV', 'aircraft' => 'EXV987', 'network' => Hoppie::VATSIM],
        'A manual message can be answered on its original route without a listed flight.');
    $first = $log->prepareDispatch($target, 'Dispatch acknowledges', '123', str_repeat('a', 32));
    $retry = $log->prepareDispatch($target, 'DISPATCH ACKNOWLEDGES', '123', str_repeat('a', 32));
    // A successful delivery updates its timestamp. Submit the next message after that update,
    // so the expected history order also holds across a second boundary.
    $http = new FakeHttp([
        'Hoppie telex' => ['ok', new ApiFailure('Timed out')],
        'Hoppie ping' => ['ok {EXV EXV987}', 'ok {EXV EXV987}', 'ok {EXV}'],
    ]);
    $hoppie = new Hoppie($http, 'ops-presence-fixture', ['EXV'], $cache);
    $dispatch = new OpsDispatch($log, [Hoppie::VATSIM => $hoppie]);
    $dispatch->deliver($first);
    $second = $log->prepareDispatch($target, "PLEASE ADVISE CURRENT\nETA.", '123', str_repeat('b', 32));
    expect(!$retry['created'] && $retry['messages'] === $first['messages'], 'Retrying a submission keeps the original TELEX.');
    expect($first['messages'][0]['body'] === "COMPANY MSG FROM EXV\n\nDISPATCH ACKNOWLEDGES\n\nEND",
        'Persist the fixed heading and closing line in the outgoing TELEX.');
    $limit = OpsLog::manualTelexBodyLimit(false, $target['station']);
    $maxBody = str_repeat(str_repeat('A', 24) . "\n", intdiv($limit, 25)) . str_repeat('A', $limit % 25);
    expect($limit === 193 && strlen(frameTelex($target['station'], $maxBody)) === 220
        && OpsLog::manualTelexBodyLimit(false, 'EXVOPS') === 190,
        'The manual limit accounts for the complete frame and the actual station length.');
    try {
        $log->prepareDispatch($target, $maxBody . 'A', '123', str_repeat('9', 32));
        throw new RuntimeException('An overlong framed TELEX was accepted.');
    } catch (\InvalidArgumentException $expected) {
        expect(count($log->history('EXV987', ['EXV'])) === 4, 'An overlong message body is not recorded for dispatch.');
    }
    $dispatch->deliver($second);
    $worker = new OpsWorker($log, $hoppie, new Vatsim($http, $cache), ['EXV' => 'EXV'], $report);
    $worker->refreshOnline(['EXV'], []);
    expect(conversationTarget($log, ['EXV' => 'EXV'], null, 0, 'EXV987', $hoppie->recentOnline())
        === ['station' => 'EXV', 'aircraft' => 'EXV987'], 'An exact positive Hoppie presence match can open a chat.');
    $thread = $log->history('EXV987', ['EXV']);
    expect(array_column($thread, 'status') === ['unknown', 'sent', 'received', 'received'],
        'The conversation shows recent dispatch status and automatic messages.');
    expect($thread[0]['error'] === 'Timed out', 'Dispatch failures retain their details.');
    $log->markRead('123', $manual);
    $filters = ['callsign' => 'EXV987', 'station' => 'EXV', 'type' => 'telex', 'order' => 'asc'];
    $filtered = $log->latest($filters, '123');
    expect(array_column($filtered, 'unread') === [0, 0, 0, 0], 'Automatically handled requests are never unread.');
    $listing = messagePage($log, $filters, ['id' => '123', 'admin' => true], ['EXV' => 'EXV'], 2, 99);
    expect(str_contains($listing['pagination'], 'aria-label="Message page (2 of 2)"')
        && str_contains($listing['pagination'], 'message_page=1#messages-dashboard" data-page-step="previous"')
        && str_contains($listing['pagination'], 'aria-label="Next page" title="Next page" role="link" aria-disabled="true"')
        && str_contains($listing['pagination'], '<option value="2" selected>Page 2 of 2</option>'),
        'Use the filtered total and clamp a page above the available range to the last page.');
    expect(str_contains($listing['mobileSort'], 'class="mobile-sort"')
        && str_contains($listing['mobileSort'], '#messages-dashboard" data-sort-link="time" data-sort-direction="asc"')
        && str_contains($listing['mobileSort'], '>UTC<svg') && str_contains($listing['mobileSort'], '>C/S<svg')
        && str_contains($listing['headings'], '<th scope="col" aria-sort="ascending">'),
        'Use the shared sorting links and show the current order on desktop and mobile.');
    $listing = messagePage($log, $filters, ['id' => '123', 'admin' => true], ['EXV' => 'EXV'], 20, 1);
    expect(str_contains($listing['pagination'], 'name="message_page"')
        && !str_contains($listing['pagination'], 'class="button page-arrow"')
        && str_contains($listing['pagination'], 'aria-label="Message page (1 of 1)" disabled><option value="1" selected>Page 1 of 1</option>'),
        'Keep the ACARS page selector visible and disabled when all messages fit on one page.');
    $historyUrl = '?aircraft=EXV987&action=composer-history';
    $history = composerHistory($log, 'EXV987', ['EXV'], $historyUrl, 1, through: $thread[1]['id']);
    $older = composerHistory($log, 'EXV987', ['EXV'], $historyUrl, 1, through: $thread[1]['id'],
        before: ['stamp' => $thread[1]['changed_at'] ?? $thread[1]['stamp'], 'id' => $thread[1]['id']]);
    expect(str_contains($history['more'], 'history_through=' . $thread[1]['id'])
        && str_contains($older['rows'], 'data-message-id="' . $thread[2]['id'] . '"')
        && !str_contains($older['rows'], 'data-message-id="' . $thread[1]['id'] . '"'),
        'Continue beyond the last displayed message without reloading it or including newer messages.');
    expect($log->latest(['callsign' => 'EXV987'], '456')[2]['unread'] === 1, 'Unread state is independent for each user.');
    $unread = ['type' => 'unread', 'callsign' => 'EXV987'];
    expect($log->countMessages($unread, '123') === 0 && $log->countMessages($unread, '456') === 1
        && array_column($log->latest($unread, '456'), 'id') === [$manual]
        && $log->countMessages(['type' => 'unread'], '456') === $log->unread('456')['count'],
        'Unread totals and filtered messages use the same per-dispatcher read receipts and exclude automatic commands.');
    $log->markRead('456', $manual);
    $log->markUnread('123', $manual);
    expect($log->latest(['callsign' => 'EXV987'], '123')[2]['unread'] === 1
        && $log->latest(['callsign' => 'EXV987'], '456')[2]['unread'] === 0,
        'Mark unread removes only the current user’s read receipt.');
    $log->markRead('123', $manual);
    $log->markUnread('456', $manual);
    expect(conversationTarget($log, ['EXV9' => 'EXV9OPS', 'EXV' => 'EXV'], null, $manual, '')
        === ['station' => 'EXV9OPS', 'aircraft' => 'EXV987', 'network' => Hoppie::VATSIM], 'Replies use the current route for the longest prefix.');
    expect(conversationTarget($log, ['DLH' => 'DLHOPS'], null, $manual, '') === null,
        'Calls not matching a configured prefix cannot open an Ops reply.');
    $settings->saveNotificationPreference('123', 'system_alerts', true);
    $settings->savePreferences('123', '22:30', '06:00', 50, 180);
    $settings->saveNotificationPreference('123', 'alerts', false);
    expect($settings->preferences('123') === ['alerts' => 0, 'system_alerts' => 1, 'quiet_start' => '22:30', 'quiet_end' => '06:00',
        'page_size' => 50, 'refresh_seconds' => 180] && $settings->preferences('456')['system_alerts'] === 0
        && $settings->preferences('456')['page_size'] === 20 && $settings->preferences('456')['refresh_seconds'] === 60,
        'Notification, page size and refresh preferences are personal.');
    for ($index = 1; $index <= 53; $index++) {
        $log->record('EXV', 'EXVFLIGHT', 'manual_in', (string) $index, 'received');
    }
    $newest = $log->latest(['callsign' => 'EXVFL'], '123');
    $next = $log->latest(['callsign' => 'EXVFL'], '123', 20, 20);
    $oldest = $log->latest(['callsign' => 'EXVFL', 'order' => 'asc'], '123', 50);
    expect(count($newest) === 20 && $newest[0]['body'] === '53' && $next[0]['body'] === '33'
        && count($oldest) === 50 && $oldest[0]['body'] === '1', 'Filter all records before applying the page size and order.');
    $matched = $log->record('EXV', 'EXVSEARCH', 'manual_in', 'FUEL 40% ON STAND', 'received');
    $log->record('EXV', 'EXVSEARCH', 'manual_in', 'FUEL 400 ON STAND', 'received');
    $latestMatch = $log->record('EXV', 'EXVSEARCH', 'manual_in', 'CHECK FUEL 40%', 'received');
    $search = ['callsign' => 'EXVSEARCH', 'message' => 'fuel 40%'];
    expect(array_column($log->latest($search, '123', 1), 'id') === [$latestMatch]
        && array_column($log->latest($search, '123', 1, 1), 'id') === [$matched],
        'Search literal message text without regard to case before applying page limits and offsets.');
    $start = messageTimeBound('2026-02-20T14:37', false);
    $end = messageTimeBound('2026-02-20T14:37', true);
    expect($start === strtotime('2026-02-20 14:37:00 UTC') && $end === $start + 60
        && messageTimeBound('2026-02-30T14:37', false) === null, 'Time filters are in UTC and include the selected final minute.');
    $worker->refreshOnline(['EXV'], []);
    expect(!isset($hoppie->recentOnline()['EXV987']), 'Refresh presence without resending an unconfirmed delivery.');
    exerciseDualDispatch($log, $target);
    exerciseAutomaticResend($log);
    exerciseDirectDispatch($log);
    exerciseMessageDeletion($log);
    exerciseConversationPaging($log);

    $opsConfig = exampleEnv() . "\n" . <<<'INI'
TAXI_OUT_MIN=10
TAXI_IN_MIN=8
OPS_ENABLED=1
HOPPIE_LOGON_VATSIM="fixture"
CALLSIGN_PREFIXES="EXV"
VAMSYS_CLIENT_ID="operations-client"
VAMSYS_CLIENT_SECRET="fixture-secret"
OPS_REDIRECT_URI="https://ops.example.com/index.php"
OPS_ADMINS="789"
OPS_LOGO_URL="https://cdn.example.com/airline.png"
OPS_ICON_URL="https://icons.example.com/airline.png"
VAMSYS_PILOT_CLIENT_ID="pilot-client"
VAMSYS_PILOT_SCOPE="identity:basic pilot:read"
INI;
    file_put_contents($directory . '/.env', $opsConfig . "\nOPS_DISPATCHERS=\"\"\n");
    $adminOnly = Config::load($directory, useEnvironment: false);
    expect($adminOnly->opsReady() && $adminOnly->opsMissingSettings() === [],
        'An admin alone is sufficient to enable Ops.');
    file_put_contents($directory . '/.env', $opsConfig . "\nOPS_DISPATCHERS=\"mqt0003,789\"\n");
    $http = new FakeHttp([
        'vAMSYS Pilot OAuth' => [['access_token' => 'test-token', 'expires_in' => 3600]],
        'vAMSYS Pilot profile' => [
            ['data' => ['id' => 123]],
            ['data' => ['id' => 789]],
            ['data' => ['id' => 123, 'honorary_rank_id' => 17]],
            ['data' => ['id' => 123]],
            ['data' => ['id' => 123]],
            ['data' => ['id' => 123]],
        ],
        'vAMSYS OAuth' => [['access_token' => 'operations-test-token', 'expires_in' => 3600]],
        'vAMSYS Operations pilot' => [
            ['data' => ['id' => 123, 'username' => 'MQT0003', 'name' => '  Example Pilot  ']],
            ['data' => ['id' => 789, 'username' => 'MQT0017']],
            ['data' => ['id' => 123, 'username' => 'MQT0004', 'honorary_rank_id' => 17]],
            ['data' => ['id' => 123, 'username' => 'MQT0003', 'airline_ban' => true]],
            ['data' => ['id' => 123]],
            ['data' => ['id' => 456, 'username' => 'MQT0003']],
        ],
    ]);
    $config = Config::load($directory, useEnvironment: false);
    expect($config->opsBranding() === [
        'logo' => ['url' => 'https://cdn.example.com/airline.png', 'origin' => 'https://cdn.example.com'],
        'icon' => ['url' => 'https://icons.example.com/airline.png', 'origin' => 'https://icons.example.com'],
    ], 'Resolve separate HTTPS origins for the horizontal logo and favicon.');
    $access = new OpsAccess($http, $config,
        static fn (): Vamsys => new Vamsys($http, $cache, 'staff-test-client', 'test-secret', 'ops:read'));
    $url = $access->authorize('state-param', str_repeat('a', 64));
    parse_str(parse_url($url, PHP_URL_QUERY), $params);
    expect($params['state'] === 'state-param' && $params['code_challenge_method'] === 'S256'
        && $params['scope'] === 'identity:basic pilot:read', 'Use state, PKCE and the configured pilot scopes.');
    $session = $access->exchange('fixture-code', str_repeat('a', 64));
    $nearExpiry = $session['expires'] - 300;
    expect(OpsAccess::sessionExpiryAfterRequest($session, 'GET', 'message-updates', $nearExpiry) === $session['expires']
        && OpsAccess::sessionExpiryAfterRequest($session, 'GET', 'navigation-updates', $nearExpiry) === $session['expires']
        && OpsAccess::sessionExpiryAfterRequest($session, 'GET', 'flight-info', $nearExpiry) === $nearExpiry + 43200
        && OpsAccess::sessionExpiryAfterRequest($session, 'GET', 'flight-info', $nearExpiry - 43200) === $session['expires']
        && OpsAccess::sessionExpiryAfterRequest($session, 'POST', 'send', $session['expires']) === $session['expires'],
        'Active requests extend the session without shortening the initial deadline or renewing idle or expired sessions.');
    expect($session['expires'] - $session['token_expires'] === OpsAccess::SESSION_LIFETIME - 3600,
        'Use the provider access-token lifetime independently of the 24-hour Ops deadline.');
    expect($access->actor($session['token']) === ['id' => '123', 'name' => 'Example Pilot', 'admin' => false, 'username' => 'MQT0003'],
        'A verified staff username grants dispatch access without regard to case.');
    expect($access->actor($session['token']) === ['id' => '789', 'name' => 'MQT0017', 'admin' => true, 'username' => 'MQT0017'],
        'An admin can sign in with a verified numeric pilot ID.');
    expect($access->actor($session['token']) === null, 'An honorary rank cannot grant access to an unlisted pilot.');
    expect($access->actor($session['token']) === null, 'A listed pilot with an active ban is denied.');
    expect($access->actor($session['token']) === null, 'A missing username cannot grant access by name.');
    try {
        $access->actor($session['token']);
        throw new RuntimeException('An Operations record with a different pilot ID must not grant access.');
    } catch (ApiFailure) {
        // Expected.
    }
    exerciseOpsSessionRenewal($config, $cache);
}

function exerciseMessageDeletion(OpsLog $log): void
{
    $aircraft = 'EXVDELETE';
    $original = $log->record('EXV', $aircraft, 'automatic_out', 'ORIGINAL', 'sent');
    $submission = $log->prepareResend($original, ['EXV'], '123', str_repeat('4', 32));
    $resend = $submission['messages'][0]['id'];
    $received = $log->record('EXV', $aircraft, 'manual_in', 'RECEIVED', 'received');
    $log->markRead('123', $received);
    $before = $log->unread('456')['count'];
    expect($log->deleteMessage($received) && !$log->deleteMessage($received)
        && $log->unread('456')['count'] === $before - 1, 'Delete exactly one message and remove it from unread counts.');
    expect($log->deleteMessage($original) && array_column($log->history($aircraft, ['EXV']), 'id') === [$resend],
        'Deleting an automatic original preserves independently sent copies.');
    expect($log->deleteMessage($resend), 'Delete the resend and its associated delivery records.');
    $log->setStatus($resend, 'rejected', 'Late acknowledgement');
    expect($log->history($aircraft, ['EXV']) === [], 'A delayed delivery outcome cannot restore a deleted message.');
}

function exerciseConversationPaging(OpsLog $log): void
{
    $aircraft = 'EXVPAGE';
    for ($index = 1; $index <= 25; $index++) {
        $log->record('EXV', $aircraft, 'manual_in', (string) $index, 'received');
    }
    $log->record('OTHER', $aircraft, 'manual_in', 'different station', 'received');
    $first = $log->history($aircraft, ['EXV']);
    $last = end($first);
    $log->record('EXV', $aircraft, 'manual_in', 'new arrival', 'received');
    $log->deleteMessage($first[0]['id']);
    $second = $log->history($aircraft, ['EXV'], through: $first[0]['id'], before: ['stamp' => $last['stamp'], 'id' => $last['id']]);
    expect(count($first) === 20 && array_column($first, 'body') === array_map('strval', range(25, 6))
        && array_column($second, 'body') === array_map('strval', range(5, 1)),
        'Older batches stay in order and scoped to the station when messages arrive or are deleted.');
}

function exerciseDirectDispatch(OpsLog $log): void
{
    $http = new FakeHttp(['Hoppie ping' => ['ok {EXV EXV850}'],
        'Hoppie telex' => ['ok', 'error {rejected by Hoppie}', new ApiFailure('Timed out')]]);
    $dispatch = new OpsDispatch($log, [Hoppie::VATSIM => new Hoppie($http, 'test-logon', ['EXV'])]);
    $target = ['station' => 'EXV', 'aircraft' => 'EXV850'];
    $text = '123456789012345678901234';
    $token = str_repeat('1', 32);
    $send = $log->prepareDispatch($target, $text, '123', $token, dispatcherName: 'Alex Dispatch');
    $accepted = $dispatch->deliver($send);
    $retry = $dispatch->deliver($log->prepareDispatch($target, $text, '123', $token, dispatcherName: 'Updated Name'));
    expect($accepted['success'] && $retry['success'] && count($http->calls) === 2,
        'Send directly and return the original result for the same submission token.');
    expect($http->calls[1]['form']['packet'] === "COMPANY MSG FROM EXV\n\n{$text}\n\nEND",
        'The direct request sends the full framed 24-character message.');
    $original = $log->record('EXV', 'EXV850', 'automatic_out', 'EXACT AUTOMATIC PAYLOAD', 'sent');
    $rejected = $dispatch->deliver($log->prepareResend($original, ['EXV'], '456', str_repeat('2', 32),
        dispatcherName: 'Jamie Dispatch'));
    expect(!$rejected['success'] && $rejected['submission'] !== null && $rejected['message'] === 'Hoppie rejected the TELEX to EXV850.'
        && str_contains($log->history('EXV850', ['EXV'])[0]['error'], 'rejected by Hoppie')
        && $http->calls[2]['form']['packet'] === 'EXACT AUTOMATIC PAYLOAD',
        'Show a brief rejection, retain its details and resend the original payload.');
    $token = str_repeat('3', 32);
    $uncertain = $dispatch->deliver($log->prepareResend($original, ['EXV'], '123', $token));
    $retry = $dispatch->deliver($log->prepareResend($original, ['EXV'], '123', $token));
    expect(!$uncertain['success'] && $uncertain['submission'] === null && $uncertain === $retry && count($http->calls) === 4,
        'An uncertain delivery stays unconfirmed and repeating the request never sends it again.');
    $dispatchers = [null, 'Jamie Dispatch', null, 'Alex Dispatch'];
    expect(array_column($log->history('EXV850', ['EXV']), 'dispatcher_name') === $dispatchers
        && array_column($log->latest(['callsign' => 'EXV850']), 'dispatcher_name') === $dispatchers,
        'History and the dashboard retain the original sender names, including the staff member who resends a message.');
}

function exerciseAutomaticResend(OpsLog $log): void
{
    $body = "*** FORMATTED REPORT ***\n" . str_repeat('MULTILINE ', 5) . "\nEND REPORT";
    $id = $log->record('EXV', 'OTHER42', 'automatic_out', $body, 'sent');
    $submission = str_repeat('8', 32);
    $resend = $log->prepareResend($id, ['EXV'], '123', $submission);
    $retry = $log->prepareResend($id, ['EXV'], '123', $submission);
    expect(!$retry['created'] && $retry['messages'] === $resend['messages']
        && count($resend['messages']) === 1 && $resend['messages'][0]['body'] === $body
        && $resend['messages'][0]['kind'] === 'manual_out' && $resend['messages'][0]['actor'] === '123',
        'Prepare the unmodified automatic payload once and attribute the resend to staff.');
    try {
        $log->prepareResend($id, ['DIFFERENT'], '123', str_repeat('7', 32));
        throw new RuntimeException('An unavailable resend station was accepted.');
    } catch (\InvalidArgumentException $expected) {
        expect(count($log->history('OTHER42', ['EXV'])) === 2, 'A resend requires the original sending station to be configured.');
    }

    $http = new FakeHttp(['Hoppie telex' => ['ok'], 'Hoppie ping' => ['ok {EXV OTHER42}']]);
    $delivery = (new OpsDispatch($log, [Hoppie::VATSIM => new Hoppie($http, 'test-logon', ['EXV'])]))->deliver($resend);
    expect($delivery['success'] && $http->calls[1]['form']['packet'] === $body
        && $http->calls[1]['form']['to'] === 'OTHER42' && $http->calls[1]['form']['from'] === 'EXV',
        'Resend a prior automatic reply through its original station even if its recipient does not match company prefixes.');
}

function exerciseOpsSessionRenewal(Config $config, Cache $cache): void
{
    ensureStateDirectory($config->dataDirectory());
    $http = new FakeHttp(['vAMSYS Pilot OAuth' => [
        ['access_token' => 'access-one', 'refresh_token' => 'refresh-one', 'expires_in' => 3600],
        ['access_token' => 'access-two', 'refresh_token' => 'refresh-two', 'expires_in' => 3600],
        new ApiFailure('vAMSYS transient failure', 503),
        ['access_token' => 'access-three', 'expires_in' => 3600],
        new ApiFailure('OAuth invalid grant', 400),
        ['access_token' => 'no-refresh-token', 'expires_in' => 900],
    ]]);
    $access = new OpsAccess($http, $config,
        static fn (): Vamsys => new Vamsys($http, $cache, 'staff-test-client', 'test-secret', 'ops:read'));
    $session = $access->exchange('fixture-code', str_repeat('a', 64));
    $sessionId = 'fixture-ops-session';
    $stored = $access->sealSession($session, $sessionId);
    expect(!isset($stored['token']) && !isset($stored['refresh_token']) && isset($stored['encrypted_tokens'])
        && !str_contains(serialize($stored), 'access-one') && !str_contains(serialize($stored), 'refresh-one')
        && $access->unsealSession($stored, $sessionId) === $session
        && $access->unsealSession($session, $sessionId) === null
        && $access->unsealSession($stored, 'different-session') === null
        && (new VamsysTokenCipher($config, VamsysTokenCipher::PILOT_GRANT))->open($stored['encrypted_tokens']) === null,
        'Protect OPS tokens at rest and bind them to their OPS session and key purpose.');
    expect($access->maintainSession($session, $session['token_expires'] - 61) === $session && count($http->calls) === 1,
        'Use the current access token while it is fresh.');
    $first = $access->maintainSession($session, $session['token_expires'] - 30);
    $limit = $session['expires'] + 6 * 86400;
    $active = array_replace($first, ['expires' => $limit - 1]);
    expect($first['absolute_expiry'] === $limit
        && OpsAccess::sessionExpiryAfterRequest($active, 'POST', 'send', $limit - 60) === $limit
        && $access->maintainSession(array_replace($active, ['expires' => $limit + 60]), $limit) === null
        && $access->maintainSession(['expires' => $limit], $limit - 60) === null
        && count($http->calls) === 2, 'Require sign-in after seven days or when the original deadline is unknown.');
    expect($first['token'] === 'access-two' && $first['refresh_token'] === 'refresh-two' && $first['expires'] === $session['expires'],
        'Rotate the refresh token and retain the original session deadline.');
    $stored = $access->sealSession($first, $sessionId);
    expect(!str_contains(serialize($stored), 'refresh-two') && $access->unsealSession($stored, $sessionId) === $first,
        'Store renewed OPS credentials in the protected session format.');
    expect($http->calls[1]['form'] === ['client_id' => 'pilot-client', 'grant_type' => 'refresh_token', 'refresh_token' => 'refresh-one'],
        'Use the public pilot client ID and refresh grant.');
    expect($access->maintainSession($first, $first['token_expires'] - 30) === $first,
        'Keep a valid access token during a transient renewal failure.');
    $second = $access->maintainSession($first, $first['token_expires'] + 1);
    expect($second['token'] === 'access-three' && $second['refresh_token'] === 'refresh-two',
        'Keep the previous refresh token when vAMSYS does not return a replacement.');
    expect($access->maintainSession($second, $session['expires']) === null && count($http->calls) === 4,
        'Reject an inactive session after its deadline even if a refresh token is available.');
    expect($access->maintainSession($second, $second['token_expires']) === null,
        'An invalid refresh grant ends the Ops session.');
    $fallback = $access->exchange('fixture-code', str_repeat('b', 64));
    expect($access->maintainSession($fallback, $fallback['token_expires'] - 1) === $fallback
        && $access->maintainSession($fallback, $fallback['token_expires']) === null,
        'A session without a refresh token can use its existing access token until expiry.');
}

function exercisePegasusReminder(string $directory, Cache $cache, \Closure $report): void
{
    $settings = new Settings($directory);
    expect($settings->telexEnabled('pegasus_reminder'), 'Enable Pegasus reminders by default for vAMSYS.');
    $settings->setTelexEnabled('pegasus_reminder', false);
    expect(!(new Settings($directory))->telexEnabled('pegasus_reminder'), 'Respect saved opt-outs after reopening settings.');
    $settings->setTelexEnabled('pegasus_reminder', true);
    expect($settings->telexEnabled('pegasus_reminder'), 'Persist the Pegasus toggle.');
    $policy = ['active' => true, 'enabled' => false, 'aircraft' => []];
    ob_start();
    renderAutomaticTelexOptions('./settings', 'fixture', $settings, new Vamsys(new FakeHttp([]), $cache, '', '', ''), $policy);
    $html = ob_get_clean();
    $offset = 0;
    foreach (['Send callsign mismatch notice', 'Send Pegasus tracking reminder', 'Send DEPINFO (departure info)',
        'Send SLOTINFO (if vIFF updates)', 'Send ARRINFO (arrival info)', 'Send stand updates after ARRINFO',
        'Send automated TELEX only to selected vAMSYS aircraft'] as $label) {
        $offset = strpos($html, $label, $offset);
        expect($offset !== false, "Automatic settings order: $label.");
    }
    $now = time();
    $log = new OpsLog($directory);
    foreach (['vatsim' => Hoppie::VATSIM, 'ivao' => Hoppie::IVAO] as $source => $route) {
        $service = $route === Hoppie::IVAO ? 'Hoppie IVAO ' : 'Hoppie ';
        $http = new FakeHttp([$service . 'ping' => ['ok {EXV EXV583}'], $service . 'telex' => ['ok']]);
        $client = new Hoppie($http, 'fixture', ['EXV'], network: $route);
        $leg = ['callsign' => 'EXV583', 'departure' => 'EFHK', 'arrival' => 'EDDF', 'aircraft' => 'A320'];
        $booking = ['phase' => 'Scheduled', 'network' => strtoupper($source), 'booking_only' => true, 'session' => '583',
            'scheduled_off_blocks_at' => $now + 600] + $leg;
        $candidate = ['session' => $source . ':test-583', 'logon' => 'fixture', 'moving' => false, 'position' => [60, 25]];
        $run = static function (int $offset, array $board = [], array $track = [], array $options = [], int $age = 0)
            use ($now, $cache, $client, $log, $report, $source, $leg, $booking, $candidate, $policy): bool {
            $at = $now + $offset;
            $track += $leg + ['session' => 'fixture', 'has_flight_plan' => true,
                'sample' => ['stamp' => $at, 'ground_at_origin' => true]];
            $board += ['bookings_checked' => $at, 'bookings' => [583 => ['vamsys' => $booking]],
                'booking_links' => [583 => [$source => 'EXV583']], 'flights' => ['EXV583' => [$source => $track]]];
            return (new PegasusReminder($cache, $client, $log, $report, $board, $at - $age))
                ->holdDeparture('EXV', 'EXV583', $candidate, $options + $policy, $at);
        };
        expect(!$run(0), 'No reminder without Hoppie presence.');
        $client->refreshPresence('EXV', ['EXV583' => 'EXV']);
        expect(!$run(0, ['booking_links' => []]) && !$run(0, ['bookings_checked' => null])
            && !$run(0, ['bookings_checked' => $now - 120]) && !$run(0, age: 120)
            && !$run(0, track: ['session_moved' => true]) && !$run(0, track: ['aircraft' => 'A319'])
            && !$run(0, options: ['enabled' => true]) && !$run(0, options: ['active' => false]),
            "$source: reject ambiguous, stale, moving, conflicting or opted-out departures.");
        expect($run(-180) && !$run(-120, ['bookings' => []]), 'Starting Pegasus during the grace period releases DEPINFO.');
        expect($run(0) && $run(60) && $run(119) && count($http->calls) === 1,
            'Hold DEPINFO for two minutes without sending early.');
        expect($run(120) && $run(179, ['bookings' => []]) && !$run(180) && !$run(300)
            && count($http->calls) === 2 && $http->calls[1]['form']['packet'] ===
                "SYSINFO FROM EXV\n\nPEGASUS TRACKING\nNOT DETECTED. PLEASE\nSTART TRACKING BEFORE\nPUSHBACK OR TAXI.\n\nEND",
            "$source: one reminder per connection and at least a minute before DEPINFO even if tracking starts.");
    }
}

function exerciseDepartureInfo(string $directory, Cache $cache, \Closure $report): void
{
    resetWeatherFixture($cache, 'EGLL', 'EDDH');
    $cache->expire('vatsim');
    $now = time();
    $http = new FakeHttp([
        'VATSIM feed' => [[
            'pilots' => [
                ['cid' => 1357, 'callsign' => 'EXV401', 'groundspeed' => 0, 'logon_time' => gmdate('c', $now),
                    'last_updated' => gmdate('c', $now),
                    'latitude' => 53.6304, 'longitude' => 9.9882, 'altitude' => 53,
                    'flight_plan' => ['departure' => 'EDDH', 'arrival' => 'EDDF', 'aircraft_short' => 'A320', 'deptime' => '0915']],
                ['cid' => 1358, 'callsign' => 'EXV402', 'groundspeed' => 130, 'logon_time' => gmdate('c', $now),
                    'last_updated' => gmdate('c', $now),
                    'flight_plan' => ['departure' => 'EDDH', 'aircraft_short' => 'B738']],
                ['cid' => 1359, 'callsign' => 'EXV405', 'groundspeed' => 0, 'logon_time' => gmdate('c', $now),
                    'last_updated' => gmdate('c', $now),
                    'latitude' => 51.47, 'longitude' => -0.4619, 'altitude' => 53,
                    'flight_plan' => ['departure' => 'EDDH', 'arrival' => 'EDDF']],
            ],
            'atis' => [['callsign' => 'EDDH_ATIS', 'text_atis' => ['LDG 15 TKOF 23']]],
        ]],
        'VATSIM METAR' => ['METAR EDDH 121200Z 09003KT CAVOK 10/04 Q1013', 'METAR EGLL 121200Z 27005KT CAVOK 12/06 Q1010'],
        'Hoppie ping' => ['ok {EXV EXV401}', 'ok {EXV}', 'ok {EXV}', 'ok {EXV EXV404}', 'ok {EXV}', 'ok {EXV EXV403}'],
        'Hoppie telex' => ['ok', 'ok', 'ok'],
    ]);
    $settings = new Settings($directory);
    $delivery = new DeliveryState($directory);
    $settings->setAutomaticAcars(true);
    $settings->setFleetFilter(false);
    $ops = new OpsLog($directory);
    $vatsim = new Vatsim($http, $cache);
    $airports = new Airports($http, $cache);
    $routes = ['EXV' => 'EXV'];
    $viffClearance = ['callsign' => 'EXV401', 'cid' => 1357, 'departure' => 'EDDH', 'arrival' => 'EDDF',
        'isCdm' => false, 'cdmData' => ['depInfo' => '33/NOLGO2A']];
    $viffHttp = new FakeHttp([
        'vIFF flight lookup' => [$viffClearance, $viffClearance, $viffClearance + ['ctot' => '1020']],
        'Hoppie ping' => ['ok {EXV EXV401}'],
        'Hoppie telex' => ['ok'],
    ]);
    $viffClient = new Viff($viffHttp, $cache, '');
    $departures = new Departures($vatsim, $airports, new Hoppie($http, 'test-logon', ['EXV']), $settings, $delivery,
        $routes, $report, $ops, $viffClient);
    $viff = new ViffUpdates($viffClient, $vatsim, $airports, new Hoppie($viffHttp, 'test-logon', ['EXV']),
        $settings, $delivery, $routes, $report, $ops);
    $booking = [
        ['booking' => ['callsign' => 'EXV401'], 'departureAirport' => ['icao' => 'EDDH'], 'aircraft' => ['code' => 'B738'],
            'progress' => ['std' => gmdate('c', $now - 600), 'eobt' => '0905']],
        ['booking' => ['callsign' => 'EXV403'], 'departureAirport' => ['icao' => 'EGLL'], 'arrivalAirport' => ['icao' => 'EDDM'],
            'progress' => ['eobt' => '1015']],
    ];
    $trackerFor = static fn (string $destination) => static fn (): array => [
        ['flight_id' => 51, 'flight_icao' => 'EXV401', 'origin' => 'EGLL', 'airspeed' => 0, 'altitude_agl' => 0,
            'aircraft_icao' => 'B744'],
        ['flight_id' => 52, 'flight_icao' => 'EXV403', 'origin' => 'EGLL', 'airspeed' => 0, 'altitude_agl' => 0,
            'lat' => 51.47, 'lon' => -0.4619, 'altitude' => 83, 'aircraft_icao' => 'A321'],
        ['flight_id' => 53, 'flight_icao' => 'EXV404', 'origin' => 'EDDH', 'airspeed' => 0, 'altitude_agl' => 0,
            'lat' => 53.6304, 'lon' => 9.9882, 'altitude' => 53, 'aircraft_icao' => 'A359',
            'flight_plan_origin' => 'EDDH', 'flight_plan_destination' => $destination],
    ];
    $notified = $departures->run(['EXV'], $booking, $trackerFor(''), $now);
    expect(count(array_filter($http->calls, static fn (array $call): bool => $call['service'] === 'Hoppie telex')) === 1,
        'Send immediately with a complete plan and Hoppie presence, but wait for an origin-only flight.');
    $viff->run(['EXV'], $booking, $now, $notified);
    expect($notified === ['EXV401' => true] && array_column($viffHttp->calls, 'service') === ['vIFF flight lookup'],
        'Look up the vIFF clearance for DEPINFO and skip a separate SLOTINFO in the same worker run.');
    $tracker = $trackerFor('EDDK');
    $notified = $departures->run(['EXV'], $booking, $tracker, $now + 120);
    $viff->run(['EXV'], $booking, $now + 120, $notified);
    expect(array_column($viffHttp->calls, 'service') === ['vIFF flight lookup', 'Hoppie ping', 'vIFF flight lookup'],
        'Skip SLOTINFO when DEPINFO already communicated the SID and there are no slot times.');
    $viff->run(['EXV'], $booking, $now + 180);
    expect(array_column(array_slice($viffHttp->calls, -2), 'service') === ['vIFF flight lookup', 'Hoppie telex']
        && str_contains($viffHttp->calls[4]['form']['packet'], "ACDM NO MEASURE.\nCTOT  1020Z")
        && !str_contains($viffHttp->calls[4]['form']['packet'], 'SID'),
        'Report a new CTOT separately even when A-CDM is inactive, without repeating the SID.');
    $departures->run(['EXV'], $booking, $tracker, $now + 239);
    $departures->run(['EXV'], $booking, $tracker, $now + 241);
    $sends = array_values(array_filter($http->calls, static fn (array $call): bool => $call['service'] === 'Hoppie telex'));
    expect(array_column(array_column($sends, 'form'), 'to') === ['EXV401', 'EXV404', 'EXV403'],
        'Send once per session on the ground, with VATSIM priority and Hoppie presence for tracker-only flights.');
    expect($delivery->observeDeparture('vatsim:EXV402:1358:' . $now, 'EXV402', 'EDDH', $now + 242)['status'] === 'closed',
        'A flight already seen moving cannot receive Departure Info when it next stops.');
    $vatsimText = $sends[0]['form']['packet'];
    $stdLabel = gmdate('Hi\Z', $now - 600);
    expect(str_contains($vatsimText, "FLT   EXV401\nACFT  A320\nDEST  EDDF\nSTD   {$stdLabel}\nEOBT  0915Z\nRWY   33\nSID   NOLGO2A")
        && str_contains($vatsimText, "RMK   CHECK TRACKING."),
        'Use VATSIM aircraft and EOBT, vAMSYS STD, the vIFF runway and SID, and the default reminder.');
    $trackerText = $sends[1]['form']['packet'];
    expect(str_contains($trackerText, "ACFT  A359\nDEST  EDDK\nRWY   BY ATC"),
        'Send for a SayIntentions-only flight when the destination arrives, without using VATSIM runway advice.');
    $trackerWithBooking = $sends[2]['form']['packet'];
    expect(str_contains($trackerWithBooking, "ACFT  A321\nDEST  EDDM\nEOBT  1015Z\nRWY   BY ATC")
        && !str_contains($trackerWithBooking, 'STD'), 'Use the matching vAMSYS booking to fill in missing tracker flight-plan data.');
    $listed = $ops->latest(['callsign' => 'EXV404'], '123')[0];
    expect($listed['body'] === $trackerText && $listed['kind'] === 'automatic_out' && !$listed['unread'],
        'Log an automatic DEPINFO in Messages without counting it as unread.');
    expect(str_starts_with($vatsimText, "DEPINFO FROM EXV\n\n") && strlen($vatsimText) <= 220
        && max(array_map('strlen', explode("\n", $vatsimText))) <= 24,
        'Departure Info fits the TELEX packet and line limits.');

    $feed = static fn (int $stamp): array => ['atis' => [], 'pilots' => array_map(static fn (int $id): array => [
        'cid' => $id, 'callsign' => 'EXV' . $id, 'groundspeed' => 0, 'logon_time' => gmdate('c', $now),
        'last_updated' => gmdate('c', $stamp), 'latitude' => 53.6304, 'longitude' => 9.9882, 'altitude' => 53,
        'flight_plan' => ['departure' => 'EDDH', 'arrival' => 'EDDF', 'aircraft_short' => 'A320'],
    ], [920, 921])];
    $lateHttp = new FakeHttp([
        'VATSIM feed' => [$feed($now), $feed($now), $feed($now + 1800), $feed($now + 1860)],
        'VATSIM METAR' => array_fill(0, 3, 'METAR EDDH 121200Z 09003KT CAVOK 10/04 Q1013'),
        'Hoppie poll' => ['ok {EXV920 telex {LOGON}} {EXV921 telex {START}}'],
        'Hoppie ping' => ['ok {EXV}', 'ok {EXV}', 'ok {EXV EXV920}', 'ok {EXV EXV921}'],
        'Hoppie telex' => ['ok', 'ok'],
    ]);
    $lateHoppie = new Hoppie($lateHttp, 'late-logon-fixture', ['EXV']);
    $runWithFreshFeed = static function (int $stamp, array $flightMap = [], ?\Closure $sendWithLogon = null) use ($lateHttp, $lateHoppie, $cache,
        $airports, $settings, $delivery, $routes, $report, $ops): array {
        return (new Departures(new Vatsim($lateHttp, $cache, useStoredSnapshot: false), $airports, $lateHoppie,
            $settings, $delivery, $routes, $report, $ops))->run(['EXV'], $flightMap, now: $stamp, sendWithLogon: $sendWithLogon);
    };
    $atGateKey = 'departure:vatsim:EXV920:920:' . $now;
    $pushbackKey = 'departure:vatsim:EXV921:921:' . $now;
    expect($runWithFreshFeed($now) === [] && $ops->deferredAutomatic($atGateKey)['waits_at_gate'] === 1,
        'Queue DEPINFO while Hoppie is offline and track it as waiting at the gate.');
    $db = openDatabase($directory, 'acars.sqlite3');
    $db->exec('UPDATE messages SET stamp = ' . ($now - 1800) . " WHERE aircraft IN ('EXV920', 'EXV921') AND status = 'pending'");
    $db->close();
    $ops->expireAutomatic($now);
    expect($ops->deferredAutomatic($atGateKey)['status'] === 'pending' && $runWithFreshFeed($now + 1800) === [],
        'Keep DEPINFO beyond ten minutes and refrain from sending when the aircraft position report is stale.');
    $pushback = [['booking' => ['callsign' => 'EXV921'], 'departureAirport' => ['icao' => 'EDDH'],
        'progress' => ['currentPhase' => 'Pushing Back']]];
    $logonReply = $settings->telexText('LOGON');
    $logonEnabled = $settings->telexEnabled('LOGON');
    $settings->setTelexEnabled('LOGON', true);
    $settings->saveTelexText('LOGON', Settings::TELEX_TEXT['LOGON']['text']);
    $requests = new Requests($lateHoppie, new Vatsim($lateHttp, $cache), ['EXV'], $report, $settings, $cache, $ops);
    $logonNotices = $requests->respond(['EXV' => $requests->receive('EXV') ?? []],
        sendDepartures: static fn (\Closure $combine): array => $runWithFreshFeed($now + 1800, $pushback, $combine));
    $settings->setTelexEnabled('LOGON', $logonEnabled);
    $settings->saveTelexText('LOGON', $logonReply);
    $gateDeparture = $ops->deferredAutomatic($atGateKey);
    expect($logonNotices === ['EXV920' => true] && $gateDeparture['status'] === 'sent'
        && $ops->deferredAutomatic($pushbackKey)['status'] === 'expired',
        'Send DEPINFO at the gate after a late logon and expire it on confirmed pushback even at zero ground speed.');
    $latePackets = array_column(array_column(array_filter($lateHttp->calls,
        static fn (array $call): bool => $call['service'] === 'Hoppie telex'), 'form'), 'packet');
    expect(str_starts_with($gateDeparture['body'], "DEPINFO FROM EXV\n\nLOGON OK.\n\nFLT   EXV920")
        && $latePackets === [$gateDeparture['body'], "SYSINFO FROM EXV\n\nLOGON OK. SEND *HELP*\nFOR AVAIL COMMANDS.\n\nEND"],
        'Use only the acknowledgement in DEPINFO and append the HELP hint to the standalone SYSINFO after pushback.');
    expect($runWithFreshFeed($now + 1860) === [] && $ops->deferredAutomatic($pushbackKey)['status'] === 'expired',
        'A stop after pushback does not reopen DEPINFO.');

    $settings->setDepartureInfo(false);
    $departures->run(['EXV'], $booking, static fn () => throw new RuntimeException('Disabled DepInfo accessed tracker.'), $now + 242);
}

function exerciseDualDispatch(OpsLog $log, array $target): void
{
    $recipient = ['account' => 42, 'flight_id' => 2345];
    $options = [Hoppie::VATSIM => null, Hoppie::IVAO => 'Offline'];
    $both = array_fill_keys(array_keys(Hoppie::LABELS), null);
    $direct = array_diff_key($target, ['network' => true]);
    $dual = composerRoutes($options, $direct, $recipient, false);
    expect($dual === [Hoppie::VATSIM, 'sayintentions']
        && composerRoutes($options, $direct, null, false) === [Hoppie::VATSIM]
        && composerRoutes([], $direct, $recipient, false) === ['sayintentions']
        && composerRoutes($both, $direct, null, false) === []
        && composerRoutes($options, $direct, null, true) === []
        && composerRoutes($both, ['network' => Hoppie::IVAO] + $direct, $recipient, true) === [Hoppie::IVAO]
        && composerRoutes($options, ['network' => Hoppie::IVAO] + $direct, $recipient, false) === [],
        'Automatic routes never mix Hoppie sessions or change the network of a reply.');
    $submission = $log->prepareDispatch($direct, 'CONTACT DISPATCH', '123', str_repeat('d', 32), $dual, $recipient);
    $http = new FakeHttp([
        'Hoppie telex' => ['ok'], 'Hoppie ping' => ['ok {EXV EXV987}'], 'SayIntentions SAPI' => [['status' => 'OK']],
        'SayIntentions session' => [['flight_id' => 2345], ['flight_id' => 2346]],
    ]);
    $dispatch = new OpsDispatch($log, [Hoppie::VATSIM => new Hoppie($http, 'test-logon', ['EXV'])],
        new SayIntentions($http, 'developer-key', 'pilot-key'));
    $accepted = $dispatch->deliver($submission);
    $retry = $log->prepareDispatch($target, 'CONTACT DISPATCH', '123', str_repeat('d', 32), ['hoppie', 'sayintentions'], $recipient);
    expect($accepted['success'] && $dispatch->deliver($retry)['success'] && count($http->calls) === 4,
        'A direct submission sends exactly once on each requested network.');
    $dispatch->deliver($log->prepareDispatch($target, 'CONTACT DISPATCH', '123', str_repeat('e', 32), ['sayintentions'], $recipient));
    $history = $log->history($target['aircraft'], ['EXV']);
    expect(array_column(array_slice($history, 0, 3), 'status') === ['rejected', 'sent', 'sent'],
        'A changed SayIntentions session is rejected before sending.');
    $calls = array_column($http->calls, 'service');
    expect(count(array_filter($calls, static fn (string $service): bool => $service === 'SayIntentions SAPI')) === 1,
        'Only the verified active session receives a SayIntentions message.');
}

function runRegressionTests(): void
{
    $directory = sys_get_temp_dir() . '/va-acars-test-' . bin2hex(random_bytes(6));
    try {
        exercise($directory);
        exerciseNextLeg($directory);
        exerciseWebLimits($directory);
        exerciseTelexLimits($directory);
        exerciseCommandCooldowns($directory);
        exerciseHoppiePollRecovery($directory);
        exerciseEmptyIncomingTelex($directory);
        echo "Offline regression checks passed.\n";
    } finally {
        if (is_dir($directory . '/next-leg')) {
            foreach (glob($directory . '/next-leg/data/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory . '/next-leg/data');
            unlink($directory . '/next-leg/.env');
            rmdir($directory . '/next-leg');
        }
        foreach (glob($directory . '/backups/*') ?: [] as $backup) {
            foreach (glob($backup . '/*') as $file) {
                unlink($file);
            }
            rmdir($backup);
        }
        if (is_dir($directory . '/backups')) {
            rmdir($directory . '/backups');
        }
        if (is_dir($directory . '/data')) {
            if (is_file($directory . '/data/vamsys.key')) {
                unlink($directory . '/data/vamsys.key');
            }
            rmdir($directory . '/data');
        }
        foreach (['api.limit', 'login.limit', 'schema.lock', 'migration.pending', 'worker.lock', 'settings.sqlite3', 'acars.sqlite3', 'worker.sqlite3', 'cache.sqlite3', 'events.json', '.env'] as $name) {
            if (is_file($directory . '/' . $name)) {
                unlink($directory . '/' . $name);
            }
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    runRegressionTests();
}
