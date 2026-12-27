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
            expect($retry(intdiv($i, $perClient)) === 0, 'Admit clients up to the shared limit.');
        }
        expect($retry(999, 119) === 1 && $retry(0, 120) === 0, 'Enforce the total and reset at the minute boundary.');
    }
}

function exerciseTelexLimits(string $directory): void
{
    $cache = new Cache($directory);
    $limits = new TelexLimits($cache);
    for ($i = 0; $i < 10; ++$i) {
        $sender = "EXV$i";
        $batch = array_fill(0, 21, ['from' => $sender, 'text' => 'DLY 20 WX']);
        expect(count($limits->incoming($batch, 60)) === 20 && !$limits->incoming($batch, 61), 'Cap stored messages by sender.');
        expect($limits->reserve($sender, 15, 60) && !$limits->reserve($sender, 2, 60)
            && $limits->reserve($sender, 1, 60), 'Reserve complete replies only.');
    }
    $next = new TelexLimits(new Cache($directory));
    $batch = [['from' => 'EXV99', 'text' => 'CONX']];
    expect(!$next->incoming($batch, 119) && !$next->reserve('EXV99', 1, 119)
        && $next->incoming($batch, 120) === $batch && $next->reserve('EXV99', 1, 120),
        'Global limits survive worker restarts and reset next minute.');

    // Leave one outbound slot and two inbound slots for a real poll, even across a minute boundary.
    $now = time();
    foreach ([$now, $now + 60] as $at) {
        $limits->incoming(array_fill(0, 18, ['from' => 'EXV88']), $at);
        $limits->reserve('EXV88', 15, $at);
    }
    $http = new FakeHttp([
        'Hoppie poll' => ['ok {EXV88 telex {DLY 20 WX}} {EXV88 telex {CONX}} {EXV88 telex {DLY 40}}'],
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
    expect(count($messages) === 2 && count($log->history('EXV88', ['EXV'])) === 3
        && str_contains(end($http->calls)['form']['packet'], 'DLY 20 MIN RECEIVED'),
        'DLY and CONX share storage and reply limits.');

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
