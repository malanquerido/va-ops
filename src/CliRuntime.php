<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;
use RuntimeException;
use Throwable;

function runCli(callable $command): never
{
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }

    umask(0077);
    ini_set('display_errors', '0');
    ini_set('log_errors', '0');
    try {
        require_once __DIR__ . '/Runtime.php';
        loadRuntime('cli');
        exit($command());
    } catch (RuntimeException | \InvalidArgumentException $error) {
        logLine($error->getMessage());
    } catch (Throwable $error) {
        logLine(sprintf('Command failed (%s at %s:%d).', $error::class, basename($error->getFile()), $error->getLine()));
    }
    exit(1);
}

function requireExtension(string $extension): void
{
    if (!extension_loaded($extension)) {
        throw new RuntimeException("Enable the PHP {$extension} extension.");
    }
}

function configuredVamsys(Config $config, Http $http, Cache $cache): ?Vamsys
{
    $id = $config->get('VAMSYS_CLIENT_ID');
    $secret = $config->get('VAMSYS_CLIENT_SECRET');
    return $id === '' || $secret === '' || !$config->operationsReadScope()
        ? null : new Vamsys($http, $cache, $id, $secret, $config->operationsScope());
}

function issueReporter(array &$issues): Closure
{
    return static function (string $message) use (&$issues): void {
        if (!isset($issues[$message])) {
            logLine($message);
            $issues[$message] = true;
        }
    };
}

function logLine(string $message): void
{
    fwrite(STDERR, gmdate('c') . ' ' . $message . PHP_EOL);
}
