<?php

declare(strict_types=1);

namespace VaAcars;

const VAMSYS_CONNECTION_COOKIE = 'vaops_vamsys';
const VAMSYS_CONSENT_STATE_PREFIX = 'vamsys-';

// New consent requires NEXT; existing browser connections can still be disconnected.
function pilotAccessMode(Config $config, ?Settings $settings = null): ?string
{
    if (!$config->vamsysConnectionReady() || !is_file($config->dataDirectory() . '/settings.sqlite3')) {
        return null;
    }
    if (NextLeg::enabled($config, $settings ?? new Settings($config->dataDirectory()))) {
        return 'verify';
    }
    return isset($_COOKIE[VAMSYS_CONNECTION_COOKIE]) ? 'manage' : null;
}

function startVamsysConnectionSession(Config $config): void
{
    startOpsBrowserSession(VAMSYS_CONNECTION_COOKIE, $config->sessionDirectory() . '/vamsys', 365 * 86400);
}

function rememberVamsysConnection(string $connection): void
{
    if (!session_regenerate_id(true)) {
        throw new \RuntimeException('Could not renew the vAMSYS connection session ID.');
    }
    $_SESSION = ['connection' => $connection, 'csrf' => bin2hex(random_bytes(32))];
    session_write_close();
}

function beginVamsysConsent(Config $config, PilotOAuth $oauth, ?array $actor = null, bool $returnToSettings = true): never
{
    $retry = WebSecurity::retryAfter($config->dataDirectory(), 'login', $_SERVER['REMOTE_ADDR'] ?? '');
    if ($retry) {
        header("Retry-After: $retry");
        page(429, 'Too many sign-in requests. Try again in a minute.');
    }
    $state = VAMSYS_CONSENT_STATE_PREFIX . bin2hex(random_bytes(32));
    $verifier = bin2hex(random_bytes(32));
    unset($_SESSION['connection']);
    $_SESSION['oauth'] = ['state' => $state, 'verifier' => $verifier, 'expires' => time() + 600,
        'pilot' => $actor['id'] ?? null, 'airline' => $actor['airline'] ?? null, 'from_settings' => $actor !== null && $returnToSettings];
    redirect($oauth->authorize($state, $verifier, Config::nextPilotScope()));
}

function connectVamsys(Config $config, Http $http, string $method, bool $callback = false): never
{
    if (!$config->vamsysConnectionReady()) {
        page(404, 'Next flight booking is disabled.');
    }
    $url = $config->vamsysConnectionUrl();
    $settings = new Settings($config->dataDirectory());
    $enabled = NextLeg::enabled($config, $settings);
    if (!$enabled && !isset($_COOKIE[VAMSYS_CONNECTION_COOKIE])) {
        page(404, 'Next flight booking is disabled.');
    }
    startVamsysConnectionSession($config);

    $connections = new VamsysPilotConnections($config);
    $connection = field($_SESSION, 'connection');
    $identity = $connection === '' ? null : $connections->connectionById($connection);
    $connected = $identity !== null;
    $csrf = $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    $oauth = PilotOAuth::configured($http, $config);
    if ($method === 'POST') {
        if (!hash_equals($csrf, field($_POST, 'csrf'))) {
            page(403, 'Invalid request. Reload the page and try again.');
        }
        $action = field($_POST, 'action');
        if ($action === 'disconnect' && $identity !== null) {
            $connections->stopBookings($identity['pilot'], $identity['airline']);
            unset($_SESSION['connection'], $_SESSION['oauth']);
            redirect($url);
        }
        if ($action === 'reconnect' && $identity !== null && $enabled) {
            beginVamsysConsent($config, $oauth, ['id' => $identity['pilot'], 'airline' => $identity['airline']], returnToSettings: false);
        }
        if ($action !== 'allow' || !$enabled || $connected) {
            page(409, 'Next flight booking is disabled.');
        }
        beginVamsysConsent($config, $oauth);
    }
    if ($callback || isset($_GET['code']) || isset($_GET['error']) || isset($_GET['state'])) {
        $pending = $_SESSION['oauth'] ?? [];
        unset($_SESSION['oauth']);
        $code = field($_GET, 'code');
        $fromSettings = !empty($pending['from_settings']);
        if (!$enabled || $connected || ($pending['expires'] ?? 0) <= time() || $code === '' || strlen($code) > 4096
            || !hash_equals($pending['state'] ?? '', field($_GET, 'state')) || isset($_GET['error'])) {
            rejectVamsysConsent($fromSettings, $url, $csrf, $connected, $enabled, 'The vAMSYS request was declined or has expired.');
        }
        try {
            $tokens = $oauth->exchange($code, $pending['verifier'], time(), Config::nextPilotScope());
            $profile = $oauth->profile($tokens['token']);
        } catch (ApiFailure) {
            rejectVamsysConsent($fromSettings, $url, $csrf, false, $enabled, 'Could not connect to vAMSYS. Try again.');
        }
        $pilot = $profile['pilot_id'] ?? $profile['id'] ?? null;
        $airline = $profile['airline_id'] ?? null;
        if (!validBookingId($pilot) || !validBookingId($airline) || !empty($profile['banned']) || empty($tokens['refresh_token'])
            || !Config::hasNextPilotScopes($tokens['scope']) || !$settings->telexEnabled('NEXT')
            || (isset($pending['pilot'], $pending['airline'])
                && ((string) $pilot !== $pending['pilot'] || (string) $airline !== $pending['airline']))) {
            rejectVamsysConsent($fromSettings, $url, $csrf, false, $enabled, 'This vAMSYS account could not be connected.');
        }
        rememberVamsysConnection($connections->connect((string) $pilot, (string) $airline, $tokens));
        redirect($fromSettings ? '/settings?notice=booking-access-enabled' : $url);
    }
    session_write_close();
    $flight = null;
    $previewUnavailable = false;
    $networkIds = null;
    $reconnect = false;
    if ($identity !== null && $enabled) {
        $cache = opsCache();
        $operations = new Vamsys($http, $cache, $config->get('VAMSYS_CLIENT_ID'),
            $config->get('VAMSYS_CLIENT_SECRET'), $config->operationsScope());
        $next = new NextLeg($config, $http, $operations, $settings, static function (): void {});
        try {
            $networkIds = $next->networkIds($identity, time());
            $reconnect = $networkIds === null;
            $flight = (new NextLegPreview($http, $cache, $operations, new NextLegStore($config), $next))->flight($identity, time());
        } catch (ApiFailure) {
            $previewUnavailable = true;
        }
        $connected = $connections->connected($connection);
    }
    renderVamsysConnection($url, $csrf, $connected, $enabled, flight: $flight, previewUnavailable: $previewUnavailable,
        networkIds: $networkIds, reconnect: $reconnect);
}

function rejectVamsysConsent(bool $fromSettings, string $url, string $csrf, bool $connected, bool $enabled, string $message): never
{
    if ($fromSettings) {
        redirect('/settings?notice=booking-access-denied');
    }
    renderVamsysConnection($url, $csrf, $connected, $enabled, $message);
}

function renderVamsysConnection(
    string $url, string $csrf, bool $connected, bool $enabled, string $error = '',
    ?array $flight = null, bool $previewUnavailable = false, ?array $networkIds = null, bool $reconnect = false,
): never {
    if ($error !== '') {
        http_response_code(403);
    } elseif (!$connected && !$enabled) {
        http_response_code(404);
    }
    beginPage('/', pilotOAuth: true);
    echo '<section class="pilot-connection"><h2>Pilot identity &amp; booking access</h2>';
    $example = '<code class="telex-text">NEXT EDDF</code>';
    $missingIds = $networkIds === null ? [] : array_keys(array_filter($networkIds, static fn (?string $id): bool => $id === null));
    if ($error !== '') {
        echo '<p role="alert">', escape($error), '</p>';
    }
    if ($connected) {
        echo '<p>Connection established.</p>';
        if (!$enabled) {
            echo '<p>Next flight booking is disabled.</p>';
        } elseif ($reconnect) {
            echo '<p>Reconnect to vAMSYS to allow OPS to read your network IDs for NEXT.</p>';
        } elseif ($previewUnavailable) {
            echo '<p role="status">Could not load your vAMSYS details. Try again shortly.</p>';
        } elseif ($flight === null && count($missingIds) < 2) {
            echo '<p>While airborne, send ', $example, ' by TELEX to book your next leg to EDDF.</p>';
        }
        if ($missingIds !== []) {
            $missing = implode(' or ', array_map(strtoupper(...), $missingIds));
            echo '<p>Your vAMSYS profile has no ', escape($missing), ' ID. ', count($missingIds) === 2
                ? 'Set one to use NEXT.' : 'Set it to use NEXT on ' . escape($missing) . '.', '</p>';
        }
        if ($enabled) {
            echo '<p>During preflight, open the vAMSYS booking, generate a SimBrief OFP if needed, and file your network flight plan.</p>';
        }
        if ($flight !== null) {
            renderNextLegFlight($flight);
        }
    } elseif ($enabled) {
        echo '<p>Verify your vAMSYS identity and allow OPS to create onward bookings on your behalf. This does not grant dispatch access.</p>',
            '<p>Once connected, send ', $example, ' by TELEX while airborne to book your next leg to EDDF.</p>';
    } elseif ($error === '') {
        echo '<p>Next flight booking is disabled.</p>';
    }
    if ($connected || $enabled) {
        echo '<form class="button-row vamsys-connection-actions" method="post" action="', escape($url), '">',
            '<input type="hidden" name="csrf" value="', escape($csrf), '">';
        if ($connected) {
            $bookingUrl = $flight['booking_url'] ?? 'https://vamsys.io/phoenix/flight-center/book';
            echo '<a class="button nav-button" rel="noreferrer" href="', escape($bookingUrl), '">',
                $flight === null ? 'Open vAMSYS' : 'Open VAMSYS booking', '</a>';
            if ($missingIds !== []) {
                echo '<a class="button nav-button" rel="noreferrer" href="', escape(NextLeg::NETWORK_SETTINGS_URL), '">Set network ID</a>';
            }
            if ($reconnect && $enabled) {
                echo '<button type="submit" name="action" value="reconnect">Reconnect</button>';
            }
            echo '<button type="submit" class="delete-button" name="action" value="disconnect">Disconnect</button>';
        } else {
            echo '<button type="submit" name="action" value="allow">Allow</button>';
        }
        echo '</form>';
    }
    echo '<p class="access-back"><a href="/">Back to OPS home</a></p></section>';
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
