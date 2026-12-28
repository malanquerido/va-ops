<?php

declare(strict_types=1);

namespace VaAcars;

use Throwable;

function publicApiResponse(int $status, array $data, string $cacheControl = 'no-store'): void
{
    http_response_code($status);
    header('Cache-Control: ' . $cacheControl);
    if ($status === 503) {
        header('Retry-After: 30');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}

umask(0077);
ini_set('display_errors', '0');
require_once dirname(__DIR__) . '/src/WebSecurity.php';
WebSecurity::transportHeaders();
header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *');

try {
    $retry = WebSecurity::retryAfter(dirname(__DIR__) . '/db', 'api', $_SERVER['REMOTE_ADDR'] ?? '');
} catch (Throwable) {
    publicApiResponse(503, ['message' => 'Data temporarily unavailable.']);
    return;
}
if ($retry) {
    header("Retry-After: $retry");
    publicApiResponse(429, ['message' => 'Too many requests.']);
    return;
}

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    publicApiResponse(405, ['message' => 'Method not allowed.']);
    return;
}
$resource = count($_GET) === 1 ? ($_GET['resource'] ?? null) : null;
$setting = match ($resource) {
    'flights' => 'OPS_PUBLIC_FLIGHTS',
    'events' => 'OPS_PUBLIC_EVENTS',
    default => null,
};
if ($setting === null) {
    publicApiResponse(404, ['message' => 'Resource not found.']);
    return;
}

try {
    $root = dirname(__DIR__);
    require_once $root . '/src/Config.php';
    $config = Config::load($root);
    if (!$config->enabled($setting)) {
        publicApiResponse(404, ['message' => 'Resource not found.']);
        return;
    }
    $available = !is_file($config->databaseDirectory() . '/migration.pending') && !$config->manualMaintenance() && !is_file($root . '/.maintenance');
    $directory = $config->databaseDirectory();
    require_once $root . '/src/Runtime.php';
    loadRuntime('public-' . $resource);
    if ($available) {
        $config->validate();
    }
    if ($resource === 'flights') {
        $networks = $config->flightNetworks();
        $snapshot = null;
        if ($available && $config->opsReady() && is_file($directory . '/cache.sqlite3')) {
            $board = new ActiveFlights(new Cache($directory, readOnly: true), $config->liveDataMaxAgeSeconds());
            $snapshot = ActiveFlights::forFlightList($board->snapshot(enabledNetworks: $networks, includeBookings: true));
        }
        $response = PublicFlights::response($snapshot, $config->routes(), $networks['sayintentions'], $networks['ivao'], $networks['vatsim']);
        $cacheControl = 'public, max-age=15, s-maxage=30, must-revalidate';
    } else {
        $clientId = $config->get('VAMSYS_CLIENT_ID');
        $events = new PublicEvents($directory, $clientId);
        $response = $events->response($available && $clientId !== '' && $config->get('VAMSYS_CLIENT_SECRET') !== ''
            && $config->operationsReadScope());
        $cacheControl = 'public, max-age=60, must-revalidate';
    }
    if ($response['status'] === 'unavailable') {
        publicApiResponse(503, $response);
        return;
    }
    publicApiResponse(200, $response, $cacheControl);
} catch (Throwable $error) {
    error_log('OPS public API: ' . $error->getMessage());
    publicApiResponse(503, ['message' => 'Data temporarily unavailable.']);
}
