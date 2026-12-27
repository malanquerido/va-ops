<?php

declare(strict_types=1);

namespace VaAcars;

require_once __DIR__ . '/../src/WebSecurity.php';

function exerciseWebLimits(string $directory): void
{
    foreach (['login' => [10, 120], 'api' => [120, 1200]] as $endpoint => [$perClient, $total]) {
        $retry = static fn (int $id, int $now = 61) => WebSecurity::retryAfter($directory, $endpoint, "client-$id", $now);
        for ($i = 0; $i < $total; ++$i) {
            if ($i === $perClient) {
                expect($retry(0) === 59, 'Limit one client without consuming the shared budget.');
            }
            if ($endpoint === 'login' && $i >= 90) {
                expect($retry($i === 90 ? 8 : $i - 1) === 59, 'Reject repeat attempts during the reserve.');
                expect($retry($i) === 0, 'Leave sign-in capacity for new clients.');
            } else {
                expect($retry(intdiv($i, $perClient)) === 0, 'Admit clients up to the shared limit.');
            }
        }
        expect($retry(999, 119) === 1 && $retry(0, 120) === 0, 'Enforce the total and reset at the minute boundary.');
    }
    $api = static fn (string $ip, int $at = 181) => WebSecurity::retryAfter($directory, 'api', $ip, $at);
    for ($i = 1; $i <= 120; ++$i) {
        expect($api("2001:db8::$i") === 0 && $api('192.0.2.1') === 0, 'Admit up to 120 requests per API client.');
    }
    expect($api('2001:0db8:0:0:ffff::1') === 59 && $api('2001:db8:0:1::1') === 0
        && $api('::ffff:c000:201') === 59 && $api('192.0.2.2') === 0
        && $api('2001:db8::1', 240) === 0, 'Group API IPv6 /64s and mapped IPv4 addresses until the minute resets.');
    $login = static fn (string $ip) => WebSecurity::retryAfter($directory, 'login', $ip, 181);
    for ($i = 1; $i <= 10; ++$i) {
        expect($login("2001:db8::$i") === 0 && $login('192.0.2.1') === 0, 'Allow normal sign-in attempts.');
    }
    expect($login('2001:db8::11') === 59 && $login('2001:db8:0:1::1') === 0
        && $login('::ffff:192.0.2.1') === 59, 'Share sign-in limits across IPv6 aliases and mapped IPv4 addresses.');
}

function exerciseTelexLimits(string $directory): void
{
    $cache = new Cache($directory);
    $limits = new TelexLimits($cache);
    $cache->expire('telex-incoming');
    $batch = static fn (string $sender, int $size = 15) => array_fill(0, $size, ['from' => $sender, 'automatic' => true]);
    expect($limits->summary() === null, 'No limit event on a quiet run.');
    foreach ([0 => 15, 60 => 15, 120 => 10, 599 => 0, 600 => 15, 660 => 15, 720 => 10,
        1200 => 15, 1260 => 5, 3599 => 0, 3600 => 15] as $at => $expected) {
        expect(count($limits->incoming($batch('EXV1', 16), $at)) === $expected, "Rolling sender limits at $at.");
    }
    $cache->expire('telex-incoming');
    $crowd = array_merge(...array_map(static fn ($n) => $batch("EXV$n"), range(1, 14)));
    for ($window = 0; $window < 4; ++$window) {
        for ($minute = 0; $minute < 4; ++$minute) {
            $at = 600 * $window + 60 * $minute;
            // Each minute uses fresh callsigns to isolate the global limits.
            $poll = array_map(static fn ($m) => ['from' => $m['from'] . "A$at", 'automatic' => true], $crowd);
            $expected = $window === 3 && $minute === 3 ? 0 : 200;
            expect(count($limits->incoming($poll, $at)) === $expected, "Global minute and hour limits at $at.");
        }
        expect(!$limits->incoming($batch('EXVNEW'), $at + 60), 'Enforce the shared ten-minute or hourly budget.');
    }
    $manual = ['from' => 'EXVNEW', 'automatic' => false];
    expect($limits->incoming([$batch('EXVNEW')[0], $manual], 3599) === [$manual],
        'A full hourly command budget cannot block a later dispatcher message.');
    expect(str_contains(TelexLimits::warning($cache), '00:59 UTC'), 'Show the most recent drop across worker runs.');
    $next = new TelexLimits(new Cache($directory));
    expect(!$next->incoming($batch('EXVNEW'), 3599) && count($next->incoming($batch('EXVNEW'), 3600)) === 15,
        'Global limits survive a restart and release capacity as messages age out.');
    $cache->expire('telex-incoming');
    for ($i = 0; $i < 10; ++$i) {
        $sender = "EXV$i";
        expect($limits->reserve($sender, 15, 60) && !$limits->reserve($sender, 2, 60)
            && $limits->reserve($sender, 1, 60), 'Reserve complete replies only.');
    }
    expect(!$next->reserve('EXV99', 1, 119) && $next->reserve('EXV99', 1, 120), 'Reset outbound capacity each minute.');

    $cache->expire('telex-last-drop');
    expect(TelexLimits::warning($cache) === '', 'Hide the warning when the cache entry expires.');
    // Fill the command allowance and leave one reply for a mixed poll.
    $now = time();
    $limits->incoming($batch('EXV88'), $now);
    foreach ([$now, $now + 60] as $at) {
        $limits->reserve('EXV88', 15, $at);
    }
    $http = new FakeHttp([
        'Hoppie poll' => ['ok {EXV88 telex {CONX}} {EXV88 telex {DLY 20 WX}} {EXV88 telex {NEED OPS}} {EXV88 telex {DLY 40}}'],
        'Hoppie ping' => ['ok {EXV EXV88}'],
        'Hoppie telex' => ['ok'],
    ]);
    $log = new OpsLog($directory);
    $settings = new Settings($directory);
    $settings->setTelexEnabled('DLY', true);
    $settings->setTelexEnabled('CONX', true);
    $requests = new Requests(new Hoppie($http, 'fixture', ['EXV']), new Vatsim($http, $cache), ['EXV'],
        static fn (string $error) => throw new \RuntimeException($error), $settings, $cache, $log);
    $messages = $requests->receive('EXV');
    $requests->respond(['EXV' => $messages]);
    expect(array_column($messages, 'text') === ['DLY 20 WX', 'NEED OPS', 'DLY 40']
        && count($log->history('EXV88', ['EXV'])) === 4 && TelexLimits::warning($cache) !== ''
        && str_contains(end($http->calls)['form']['packet'], 'DLY 20 MIN RECEIVED'),
        'Preserve dispatcher traffic in order while limiting automatic replies.');
    $manual['from'] = 'EXV88';
    $command = $batch('EXV90')[0];
    $mixed = [...array_fill(0, 13, $manual), $command];
    expect($limits->incoming($mixed, $now) === [...array_fill(0, 12, $manual), $command],
        'DLY and free text share a bounded budget independent of commands.');

    foreach ([$now, $now + 60] as $at) {
        $limits->reserve('EXV89', 16, $at);
    }
    $settings->setTelexEnabled('LOGON', true);
    $http = new FakeHttp(['Hoppie poll' => ['ok {EXV89 telex {LOGON}}'], 'Hoppie ping' => ['ok {EXV EXV89}']]);
    $client = new Hoppie($http, 'fixture', ['EXV'], $cache);
    $requests = new Requests($client, new Vatsim($http, $cache), ['EXV'],
        static fn (string $error) => throw new \RuntimeException($error), $settings, $cache, $log);
    $requests->poll('EXV');
    expect(!$cache->has('hoppie-logon-reply:' . $client->network() . ':EXV89'),
        'A skipped logon receipt must not block other automatic traffic.');
}

function exerciseCommandCooldowns(string $directory): void
{
    $cache = new Cache($directory);
    $limits = new TelexLimits($cache);
    $settings = new Settings($directory);
    foreach (['LOGON', 'START', 'DEPINFO', 'CONX', 'HELP', 'DLY'] as $name) {
        $settings->setTelexEnabled($name, true);
    }
    $log = new OpsLog($directory);
    $report = static fn (string $error) => throw new \RuntimeException($error);
    $commands = ['LOGON', 'DEPINFO', 'METAR EDDF', 'METAR EDDM', 'METAR EDDN', 'CONX', 'HELP'];
    $packet = static fn (string $text) => " {EXV81 telex {{$text}}}";
    $http = new FakeHttp(['Hoppie poll' => ['ok' . implode('', array_map($packet, $commands))]]);
    $requests = new Requests(new Hoppie($http, 'fixture', ['EXV']), new Vatsim($http, $cache),
        ['EXV'], $report, $settings, $cache, $log, limits: $limits);
    expect(array_column($requests->receive('EXV'), 'text') === $commands && $limits->summary() === null,
        'Allow multiple requests and distinct weather stations in one poll.');

    $duplicates = ['LOGIN', 'START', 'metar eddf', 'CONX', 'HELP'];
    $http = new FakeHttp(['Hoppie IVAO poll' => ['ok' . implode('', array_map($packet, $duplicates))]]);
    $requests = new Requests(new Hoppie($http, 'fixture', ['EXC'], network: Hoppie::IVAO),
        new Vatsim($http, $cache), ['EXV'], $report, $settings, $cache, $log, limits: $limits);
    expect($requests->poll('EXC') && count($http->calls) === 1 && !$log->history('EXV81', ['EXC']),
        'Suppress duplicates across networks and stations before storage, presence checks and weather lookups.');

    $http = new FakeHttp([
        'Hoppie poll' => ['ok {EXV82 telex {DLY 20 WX}} {EXV82 telex {dly   20 wx}} {EXV82 telex {DLY 20 ATC}}'
            . ' {EXV82 telex {DLY 25 ATC}} {EXV82 telex {HELLO}} {EXV82 telex {HELLO}}'],
        'Hoppie ping' => ['ok {EXV EXV82}'],
        'Hoppie telex' => ['ok', 'ok', 'ok'],
    ]);
    $requests = new Requests(new Hoppie($http, 'fixture', ['EXV']), new Vatsim($http, $cache),
        ['EXV'], $report, $settings, $cache, $log, limits: $limits);
    expect($requests->poll('EXV') && count($log->history('EXV82', ['EXV'])) === 8 && count($http->calls) === 5,
        'Allow changed delay reasons, changed minutes and repeated manual messages.');
    expect($limits->summary() === 'Hoppie limits: 0 incoming dropped, 6 repeated commands suppressed, 0 replies limited.',
        'Summarize all stations without callsigns or message bodies.');

    foreach ([...array_keys(Settings::TELEX_REPLIES), 'FUTURE'] as $command) {
        $name = $command === 'START' ? 'LOGON' : $command;
        $suffix = $name === 'DLY' ? hash('sha256', '') : '';
        $key = "telex-command:EXV83:$name:$suffix";
        $cache->expire($key);
        $ttl = in_array($name, ['LOGON', 'METAR', 'DLY', 'STAND', 'TEST'], true) ? 60 : 120;
        $start = time();
        expect($limits->claimCommand('EXV83', $command) && !$limits->claimCommand('EXV83', $command),
            "Apply a cooldown to $command.");
        $until = $cache->cached($key)['until'];
        expect($until >= $start + $ttl && $until <= time() + $ttl, "Check $command cooldown duration.");
        $cache->expire($key);
        expect($limits->claimCommand('EXV83', $command), 'Restore service after expiry.');
    }
}
