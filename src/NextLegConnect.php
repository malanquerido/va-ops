<?php

declare(strict_types=1);

namespace VaAcars;

function startNextLegSession(Config $config): void
{
    session_name('VAOPSNEXT');
    if (session_id() !== '') {
        session_id('');
    }
    $directory = $config->sessionDirectory() . '/next';
    ensureStateDirectory($directory);
    if (!session_start([
        'save_handler' => 'files',
        'save_path' => $directory,
        'use_strict_mode' => 1,
        'use_only_cookies' => 1,
        'cookie_secure' => 1,
        'cookie_httponly' => 1,
        'cookie_samesite' => 'Lax',
        'cookie_path' => '/',
        'cookie_lifetime' => 365 * 86400,
        'gc_maxlifetime' => 365 * 86400,
        'gc_probability' => 1,
        'gc_divisor' => 100,
    ])) {
        throw new \RuntimeException('Could not start the NEXT connection session.');
    }
}

function rememberNextLegConnection(string $connection): void
{
    if (!session_regenerate_id(true)) {
        throw new \RuntimeException('Could not renew the NEXT session ID.');
    }
    $_SESSION = ['connection' => $connection, 'csrf' => bin2hex(random_bytes(32))];
    session_write_close();
}

function beginNextLegConsent(Config $config, PilotOAuth $oauth, ?array $actor = null): never
{
    $retry = WebSecurity::retryAfter($config->databaseDirectory(), 'login', $_SERVER['REMOTE_ADDR'] ?? '');
    if ($retry) {
        header("Retry-After: $retry");
        page(429, 'Too many sign-in requests. Try again in a minute.');
    }
    $state = 'next-' . bin2hex(random_bytes(32));
    $verifier = bin2hex(random_bytes(32));
    unset($_SESSION['connection']);
    $_SESSION['oauth'] = ['state' => $state, 'verifier' => $verifier, 'expires' => time() + 600,
        'pilot' => $actor['id'] ?? null, 'airline' => $actor['airline'] ?? null];
    redirect($oauth->authorize($state, $verifier, Config::nextPilotScope()));
}

function connectNextLeg(Config $config, Http $http, string $method, bool $callback = false): never
{
    if (!$config->nextLegReady()) {
        page(404, 'Next flight booking is disabled.');
    }
    $url = $config->nextLegUrl();
    $settings = new Settings($config->databaseDirectory());
    $enabled = NextLeg::enabled($config, $settings);
    if (!$enabled && !isset($_COOKIE['VAOPSNEXT'])) {
        page(404, 'Next flight booking is disabled.');
    }
    startNextLegSession($config);

    $store = new NextLegStore($config);
    $connection = field($_SESSION, 'connection');
    $identity = $connection === '' ? null : $store->browserConnection($connection);
    $connected = $identity !== null;
    $csrf = $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    $oauth = PilotOAuth::configured($http, $config);
    if ($method === 'POST') {
        if (!hash_equals($csrf, field($_POST, 'csrf'))) {
            page(403, 'Invalid request. Reload the page and try again.');
        }
        $action = field($_POST, 'action');
        if ($action === 'disconnect' && $identity !== null) {
            $store->stopBookings($identity['pilot'], $identity['airline']);
            unset($_SESSION['connection'], $_SESSION['oauth']);
            redirect($url);
        }
        if ($action !== 'allow' || !$enabled || $connected) {
            page(409, 'Next flight booking is disabled.');
        }
        beginNextLegConsent($config, $oauth);
    }
    if ($callback || isset($_GET['code']) || isset($_GET['error']) || isset($_GET['state'])) {
        $pending = $_SESSION['oauth'] ?? [];
        unset($_SESSION['oauth']);
        $code = field($_GET, 'code');
        $fromSettings = isset($pending['pilot'], $pending['airline']);
        if (!$enabled || $connected || ($pending['expires'] ?? 0) <= time() || $code === '' || strlen($code) > 4096
            || !hash_equals($pending['state'] ?? '', field($_GET, 'state')) || isset($_GET['error'])) {
            rejectNextLegConsent($fromSettings, $url, $csrf, $connected, $enabled, 'The vAMSYS request was declined or has expired.');
        }
        try {
            $tokens = $oauth->exchange($code, $pending['verifier'], time(), Config::nextPilotScope());
            $profile = $oauth->profile($tokens['token']);
        } catch (ApiFailure) {
            rejectNextLegConsent($fromSettings, $url, $csrf, false, $enabled, 'Could not connect to vAMSYS. Try again.');
        }
        $pilot = $profile['pilot_id'] ?? $profile['id'] ?? null;
        $airline = $profile['airline_id'] ?? null;
        if (!validBookingId($pilot) || !validBookingId($airline) || !empty($profile['banned']) || empty($tokens['refresh_token'])
            || !Config::hasNextPilotScopes($tokens['scope']) || !$settings->telexEnabled('NEXT')
            || ($fromSettings && ((string) $pilot !== $pending['pilot'] || (string) $airline !== $pending['airline']))) {
            rejectNextLegConsent($fromSettings, $url, $csrf, false, $enabled, 'This vAMSYS account could not be connected.');
        }
        rememberNextLegConnection($store->connect((string) $pilot, (string) $airline, $tokens));
        redirect($fromSettings ? '/settings?notice=next-connected' : $url);
    }
    session_write_close();
    $flight = null;
    $previewUnavailable = false;
    if ($identity !== null && $enabled) {
        $cache = opsCache();
        $operations = new Vamsys($http, $cache, $config->get('VAMSYS_CLIENT_ID'),
            $config->get('VAMSYS_CLIENT_SECRET'), $config->operationsScope());
        $next = new NextLeg($config, $http, $operations, $settings, static function (): void {});
        try {
            $flight = (new NextLegPreview($http, $cache, $operations, $store, $next))->flight($identity, time());
        } catch (ApiFailure) {
            $previewUnavailable = true;
        }
        $connected = $store->connected($connection);
    }
    renderNextLegConnect($url, $csrf, $connected, $enabled, flight: $flight, previewUnavailable: $previewUnavailable);
}

function rejectNextLegConsent(bool $fromSettings, string $url, string $csrf, bool $connected, bool $enabled, string $message): never
{
    if ($fromSettings) {
        redirect('/settings?notice=next-consent-failed');
    }
    renderNextLegConnect($url, $csrf, $connected, $enabled, $message);
}

function renderNextLegConnect(
    string $url, string $csrf, bool $connected, bool $enabled, string $error = '',
    ?array $flight = null, bool $previewUnavailable = false,
): never {
    if ($error !== '') {
        http_response_code(403);
    } elseif (!$connected && !$enabled) {
        http_response_code(404);
    }
    beginPage('/', pilotOAuth: true);
    echo '<section><h2>vAMSYS connection</h2>';
    $example = '<code class="telex-text">NEXT EDDF</code>';
    if ($error !== '') {
        echo '<p role="alert">', escape($error), '</p>';
    }
    if ($connected) {
        echo '<p>Connection established.</p>';
        if (!$enabled) {
            echo '<p>Next flight booking is disabled.</p>';
        } elseif ($previewUnavailable) {
            echo '<p role="status">Could not load your next flight. Try again shortly.</p>';
        } elseif ($flight === null) {
            echo '<p>While airborne, send ', $example, ' by TELEX to book your next leg to EDDF.</p>';
        }
        if ($enabled) {
            echo '<p>During preflight, open the vAMSYS booking, generate a SimBrief OFP if needed, and file your network flight plan.</p>';
        }
        if ($flight !== null) {
            renderNextLegFlight($flight);
        }
    } elseif ($enabled) {
        echo '<p>Do you want this App to be able to create bookings for you?</p>',
            '<p>Once connected, send ', $example, ' by TELEX while airborne to book your next leg to EDDF.</p>';
    } elseif ($error === '') {
        echo '<p>Next flight booking is disabled.</p>';
    }
    if ($connected || $enabled) {
        echo '<form class="button-row next-connection-actions" method="post" action="', escape($url), '">',
            '<input type="hidden" name="csrf" value="', escape($csrf), '">';
        if ($connected) {
            $bookingUrl = $flight['booking_url'] ?? 'https://vamsys.io/phoenix/flight-center/book';
            echo '<a class="button nav-button" rel="noreferrer" href="', escape($bookingUrl), '">',
                $flight === null ? 'Open vAMSYS' : 'Open VAMSYS booking', '</a>',
                '<button type="submit" class="delete-button" name="action" value="disconnect">Disconnect</button>';
        } else {
            echo '<button type="submit" name="action" value="allow">Allow</button>';
        }
        echo '</form>';
    }
    echo '</section>';
    endPage();
}

function renderNextLegFlight(array $flight): void
{
    $fields = [
        'Callsign' => $flight['callsign'],
        'Route' => ($flight['origin'] ?? '—') . ' → ' . ($flight['destination'] ?? '—'),
        'Aircraft' => $flight['registration'],
        'Type' => $flight['type'],
        'ETD' => $flight['departure'],
        'Network' => strtoupper($flight['network']),
    ];
    echo '<div class="next-flight"><h3>Next flight</h3><dl class="next-flight-details">';
    foreach ($fields as $label => $value) {
        echo '<div><dt>', escape($label), '</dt><dd>', escape($value !== '' ? $value : '—'), '</dd></div>';
    }
    echo '</dl></div>';
}
