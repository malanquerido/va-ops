<?php

declare(strict_types=1);

namespace VaAcars;

use Throwable;

umask(0077);
ini_set('display_errors', '0');
require_once dirname(__DIR__) . '/src/Runtime.php';
// Maintenance and sign-in errors need page rendering before the full OPS runtime.
loadRuntime('ops-bootstrap');
WebSecurity::transportHeaders();
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
try {
    $configPath = dirname(__DIR__) . '/src/Config.php';
    if (is_file($configPath)) {
        require_once $configPath;
    }
    if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) && field($_GET, 'action') === 'manifest') {
        opsManifest();
    }
    if (is_file(dirname(__DIR__) . '/.maintenance') || (class_exists(Config::class, false) && opsConfig()->manualMaintenance())) {
        page(503, 'Maintenance mode active or deployment in progress. Try refreshing in a minute.');
    }
    loadRuntime('ops');
    $schemaLock = Schema::lock(opsConfig()->databaseDirectory(), false);
    runOps();
} catch (Throwable $error) {
    $reference = bin2hex(random_bytes(6));
    error_log(sprintf('OPS error %s (%s at %s:%d).', $reference, $error::class, basename($error->getFile()), $error->getLine()));
    page(503, 'OPS is temporarily unavailable. Server log reference: ' . $reference . '.');
}
