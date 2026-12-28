<?php

declare(strict_types=1);

namespace VaAcars;

use RuntimeException;

/** Call while holding the worker lock. */
function checkPendingDeployment(string $root, callable $smoke, bool $useEnvironment = true): int
{
    $marker = $root . '/.maintenance';
    if (Config::load($root, $useEnvironment)->manualMaintenance() || !is_file($marker)) {
        return 0;
    }
    $before = deploymentFingerprint($root);
    if ($smoke() !== 0) {
        throw new RuntimeException('Deployment smoke test failed. Maintenance mode is still active.');
    }
    if (Config::load($root, $useEnvironment)->manualMaintenance()) {
        return 0;
    }
    if ($before !== deploymentFingerprint($root)) {
        throw new RuntimeException('Deployment files changed during the smoke test. Maintenance mode is still active.');
    }
    if (!@unlink($marker)) {
        throw new RuntimeException('Deployment smoke test passed, but .maintenance could not be removed.');
    }
    echo "Deployment smoke test passed. Maintenance mode cleared.\n";
    return 0;
}

function deploymentFingerprint(string $root): array
{
    clearstatcache();
    $marker = @stat($root . '/.maintenance');
    if ($marker === false) {
        throw new RuntimeException('Deployment maintenance marker changed during the smoke test.');
    }
    $files = [$root . '/.maintenance', $root . '/.env', $root . '/VERSION', $root . '/cli.php', $root . '/cron.php'];
    foreach (['migrations/*/*.php', 'src/*.php', 'httpdocs/*.php', 'httpdocs/*.js', 'httpdocs/*.css', 'httpdocs/widgets/*.js', 'tests/*.php'] as $pattern) {
        array_push($files, ...(glob($root . '/' . $pattern) ?: []));
    }
    $contents = [];
    foreach ($files as $file) {
        $contents[$file] = is_file($file) ? @hash_file('sha256', $file) : null;
        if ($contents[$file] === false) {
            throw new RuntimeException('Could not read all deployment files for the smoke test.');
        }
    }
    return ['marker' => [$marker['ino'], $marker['mtime'], $marker['ctime']], 'files' => $contents];
}

function checkInstallation(Config $config, bool $smoke): int
{
    requireExtension('curl');
    requireExtension('sqlite3');
    $publicEvents = $config->enabled('OPS_PUBLIC_EVENTS');
    $networks = $config->flightNetworks();
    $liveDataMaxAgeSeconds = $config->liveDataMaxAgeSeconds();
    $http = new CurlHttp();
    $stations = array_values(array_unique($config->routes()));
    $directory = $config->databaseDirectory();
    $opsEnabled = $config->opsReady();
    if ($smoke) {
        require_once dirname(__DIR__) . '/tests/regression.php';
        runRegressionTests();
    }
    ensureStateDirectory($directory);
    $settings = new Settings($directory);
    new DeliveryState($directory);
    new WorkerState($directory);
    new OpsLog($directory);
    $cache = new Cache($directory);
    $hoppie = Hoppie::configured($config, $http, $stations, $cache);
    $vamsys = configuredVamsys($config, $http, $cache);
    $vatsim = new Vatsim($http, $cache, $liveDataMaxAgeSeconds, enabled: $networks['vatsim']);
    $ivao = $networks['ivao'] ? new Ivao($http) : null;
    echo 'Configuration loaded. Stations: ' . implode(', ', $stations) . PHP_EOL;
    echo 'Hoppie routes: ' . ($hoppie === [] ? 'disabled' : implode(', ', array_intersect_key(Hoppie::LABELS, $hoppie))) . PHP_EOL;
    $automatic = $settings->aircraftPolicy()['active'];
    echo 'vAMSYS Arrival Info: ' . ($vamsys !== null && $hoppie !== [] && $automatic && $settings->telexEnabled('arrival_info') ? 'enabled' : 'disabled') . PHP_EOL;
    $sayEnabled = $config->get('SAYINTENTIONS_DEVELOPER_KEY') !== '' && $config->get('SAYINTENTIONS_API_KEY') !== '';
    echo 'SayIntentions manual send: ' . ($sayEnabled ? 'enabled' : 'disabled') . PHP_EOL;
    foreach (['VATSIM' => 'vatsim', 'IVAO' => 'ivao', 'SayIntentions' => 'sayintentions'] as $label => $network) {
        echo $label . ' flight feed: ' . ($networks[$network] ? 'enabled' : 'disabled') . PHP_EOL;
    }
    $sayOpsSend = SayIntentions::OPS_TELEX_ENABLED && $opsEnabled && $networks['sayintentions'] && $sayEnabled
        && $config->sayIntentionsRecipients() !== [];
    echo 'SayIntentions OPS send: ' . ($sayOpsSend ? 'enabled' : 'disabled') . PHP_EOL;
    $viffMode = $config->get('VIFF_API_KEY') === '' ? 'public lookup' : 'authenticated lookup';
    echo 'vIFF departure updates: ' . ($networks['vatsim'] && isset($hoppie[Hoppie::VATSIM])
        && $automatic && $settings->telexEnabled('viff') ? $viffMode : 'disabled') . PHP_EOL;
    $issues = [];
    $report = issueReporter($issues);
    $nextBlocker = $config->nextLegCommandBlocker();
    $nextEnabled = $settings->telexEnabled('NEXT');
    if ($nextEnabled && $nextBlocker === null && !NextLeg::scopesVerified($config, $cache)) {
        $nextBlocker = 'Allow flights:read and flights:write on the Pilot OAuth client in Orwell, then check vAMSYS booking access in OPS Admin settings.';
    }
    echo 'vAMSYS NEXT: ' . ($nextBlocker === null && $nextEnabled ? 'enabled' : 'disabled')
        . ($nextEnabled && $nextBlocker !== null ? ' (' . $nextBlocker . ')' : '') . PHP_EOL;
    if ($publicEvents && $vamsys === null) {
        $report('Publishing events requires VAMSYS_CLIENT_ID, VAMSYS_CLIENT_SECRET and ops:read in VAMSYS_SCOPE.');
    }
    if (!$config->enabled('OPS_ENABLED')) {
        echo "OPS: disabled (OPS_ENABLED is not 1)\n";
    } elseif (!$opsEnabled) {
        $report('OPS configuration is incomplete. Set ' . implode(', ', $config->opsMissingSettings()) . '.');
    } else {
        echo "OPS: enabled\n";
    }
    if ($smoke) {
        smokeProviders($hoppie, $stations, $vatsim, $vamsys, $report, $ivao);
        if ($networks['sayintentions']) {
            try {
                SayIntentions::flights($http, $config->get('SAYINTENTIONS_API_KEY'));
                echo "SayIntentions tracker: OK\n";
            } catch (ApiFailure $error) {
                $report($error->getMessage());
            }
        }
    }
    return $issues === [] ? 0 : 1;
}

function smokeProviders(array $hoppie, array $stations, Vatsim $vatsim, ?Vamsys $vamsys, callable $report, ?Ivao $ivao = null): void
{
    $checks = [];
    foreach ($hoppie as $network => $client) {
        foreach ($stations as $station) {
            $checks[Hoppie::LABELS[$network] . ' ' . $station] = static fn () => $client->ping($station);
        }
    }
    if ($vatsim->enabled()) {
        $checks['VATSIM feed'] = static fn () => $vatsim->data(refresh: true);
    }
    if ($ivao !== null) {
        $checks['IVAO feed'] = $ivao->flights(...);
    }
    if ($vamsys !== null) {
        $checks['vAMSYS flight map'] = static fn () => $vamsys->flights();
    }
    foreach ($checks as $provider => $check) {
        try {
            $check();
            echo "{$provider}: OK\n";
        } catch (ApiFailure $error) {
            $report($error->getMessage());
        }
    }
}
