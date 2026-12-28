<?php

declare(strict_types=1);

namespace VaAcars;

use RuntimeException;

require_once __DIR__ . '/src/CliRuntime.php';

runCli(static function (): int {
    $argv = $_SERVER['argv'] ?? [];
    $command = $argv[1] ?? 'help';
    if (in_array($command, ['help', '--help'], true)) {
        echo <<<'HELP'
Usage: php cli.php [check|smoke]
       php cli.php send STATION RECIPIENT "MESSAGE" [VATSIM|IVAO]
       php cli.php say-send STATION "MESSAGE"
       php cli.php migrate:status|migrate:check|migrate
       php cli.php backup|backup:list
       php cli.php restore BACKUP_ID DATABASE --confirm
       php cli.php arrivals-pending
       php cli.php arrival-resolve BOOKING_ID sent|retry

Schedule the worker with php cron.php and no arguments.

HELP;
        return 0;
    }
    $maintenance = ['migrate:status' => 0, 'migrate:check' => 0, 'migrate' => 0,
        'backup' => 0, 'backup:list' => 0, 'restore' => 3];
    $arguments = $maintenance + ['check' => 0, 'smoke' => 0, 'send' => 3, 'say-send' => 2, 'arrivals-pending' => 0, 'arrival-resolve' => 2];
    $argumentCount = count($argv) - 2;
    if (!isset($arguments[$command]) || ($argumentCount !== $arguments[$command] && !($command === 'send' && $argumentCount === 4))) {
        throw new RuntimeException('Invalid command or arguments. See php cli.php help.');
    }

    $config = Config::load(__DIR__);
    if (!isset($maintenance[$command]) && !in_array($command, ['arrivals-pending', 'arrival-resolve'], true)) {
        $config->validate();
    }
    if (isset($maintenance[$command]) || in_array($command, ['check', 'smoke'], true)) {
        requireExtension('sqlite3');
        return databaseCommand($config, $command, $argv);
    }
    if (in_array($command, ['arrivals-pending', 'arrival-resolve'], true)) {
        requireExtension('sqlite3');
        return manageArrivals($command, $argv, $config->databaseDirectory());
    }

    requireExtension('curl');
    $http = new CurlHttp();
    if ($command === 'say-send') {
        $developerKey = $config->get('SAYINTENTIONS_DEVELOPER_KEY');
        $pilotKey = $config->get('SAYINTENTIONS_API_KEY');
        if ($developerKey === '' || $pilotKey === '') {
            throw new RuntimeException('SayIntentions disabled. Set both SAPI keys to enable it.');
        }
        $station = strtoupper($argv[2]);
        $body = OpsLog::validateTelex($argv[3], OpsLog::manualTelexBodyLimit(true, $station));
        (new SayIntentions($http, $developerKey, $pilotKey))->send($station, frameTelex($station, $body));
        echo "SayIntentions returned a response without a reported error.\n";
        return 0;
    }

    if ($command === 'send') {
        $stations = array_values(array_unique($config->routes()));
        requireExtension('sqlite3');
        $directory = $config->databaseDirectory();
        ensureStateDirectory($directory);
        $schemaLock = Schema::lock($directory, false);
        $clients = Hoppie::configured($config, $http, $stations, new Cache($directory));
        $hoppie = match (strtoupper($argv[5] ?? '')) {
            '' => reset($clients) ?: null,
            'VATSIM' => $clients[Hoppie::VATSIM] ?? null,
            'IVAO' => $clients[Hoppie::IVAO] ?? null,
            default => throw new RuntimeException('Choose VATSIM or IVAO for the Hoppie route.'),
        };
        if ($hoppie === null) {
            throw new RuntimeException('Configure the Hoppie logon and callsign prefixes for the selected route.');
        }
        $ops = $config->opsReady() ? new OpsLog($directory) : null;
        sendManual($hoppie, $ops, strtoupper($argv[2]), strtoupper($argv[3]), $argv[4]);
        return 0;
    }

    throw new RuntimeException('Unknown command.');
});

function sendManual(Hoppie $hoppie, ?OpsLog $ops, string $station, string $aircraft, string $text): void
{
    $text = frameTelex($station, OpsLog::validateTelex($text, OpsLog::manualTelexBodyLimit(false, $station)));
    try {
        $sent = $hoppie->send($station, $aircraft, $text);
    } catch (ApiFailure $error) {
        $ops?->record($station, $aircraft, 'manual_out', $text, 'unknown', 'cli', network: $hoppie->network(), error: $error->getMessage());
        throw $error;
    }
    $ops?->record($station, $aircraft, 'manual_out', $text, $sent ? 'sent' : 'rejected', 'cli', network: $hoppie->network(), error: $hoppie->rejection());
    if (!$sent) {
        throw new ApiFailure($hoppie->rejection() ?? 'Hoppie rejected the TELEX.');
    }
    echo "Hoppie accepted the TELEX.\n";
}

function manageArrivals(string $command, array $args, string $directory): int
{
    $lock = openWorkerLock($directory);
    if ($lock === null) {
        logLine('Another worker holds the runtime lock.');
        return 1;
    }
    try {
        $state = new DeliveryState($directory);
        if ($command === 'arrivals-pending') {
            foreach ($state->pendingArrivals() as $row) {
                echo $row['booking_id'] . "\t" . $row['updated_at'] . " UTC\n";
            }
            return 0;
        }
        if (!validBookingId($args[2]) || !in_array($args[3], ['sent', 'retry'], true)
            || $state->arrivalStatus($args[2]) !== 'pending') {
            throw new RuntimeException('Specify a pending booking ID followed by sent or retry.');
        }
        $state->finishArrival($args[2], $args[3] === 'sent');
        return 0;
    } finally {
        fclose($lock);
    }
}

function databaseCommand(Config $config, string $command, array $argv): int
{
    $directory = $config->databaseDirectory();
    $runner = new MigrationRunner($directory);
    $backups = new DatabaseBackups($directory);
    if ($command === 'backup:list') {
        foreach ($backups->available(logLine(...)) as $id => $versions) {
            echo $id . ' ' . json_encode($versions) . PHP_EOL;
        }
        return 0;
    }
    if ($command === 'migrate:status' || $command === 'migrate:check') {
        foreach ($runner->versions() as $name => $version) {
            printf("%s installed %d, target %d\n", $name, $version, Schema::TARGETS[$name]);
        }
        if (is_file($directory . '/migration.pending')) {
            echo "Database maintenance is active. Run migrate after resolving the failure.\n";
        }
        if ($command === 'migrate:check') {
            $runner->check();
            echo "Migration rehearsal passed. No changes applied.\n";
        }
        return 0;
    }
    if ($command === 'restore' && (!$config->manualMaintenance() || $argv[4] !== '--confirm')) {
        throw new RuntimeException('Restore requires MAINTENANCE=1 and --confirm. Later data will be replaced.');
    }
    $lock = openWorkerLock($directory);
    if (!$lock) {
        throw new RuntimeException('Worker is busy. Retry later.');
    }
    try {
        if ($command === 'backup' || $command === 'restore') {
            $schemaLock = Schema::lock($directory, true);
            if ($command === 'backup') {
                echo ($backups->create(array_keys(Schema::TARGETS)) ?? 'No databases found.') . PHP_EOL;
            } else {
                $safety = $backups->restore($argv[2], $argv[3]);
                echo "Restored {$argv[3]}. Previous database backup: $safety\n";
            }
            return 0;
        }
        $backup = $runner->migrate();
        if ($backup !== null) {
            echo "Pre-migration backup: $backup\n";
        }
        if ($command === 'migrate') {
            echo "Database schemas are current.\n";
            return 0;
        }
        return checkInstallation($config, $command === 'smoke');
    } finally {
        fclose($lock);
    }
}
