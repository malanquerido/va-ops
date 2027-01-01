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
    $_SESSION['oauth'] = ['state' => $state, 'verifier' => $verifier, 'expires' => time() + PilotOAuth::AUTHORIZATION_TTL_SECONDS,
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
        if ($action === 'logout') {
            endOpsBrowserSession(VAMSYS_CONNECTION_COOKIE, $enabled ? $url : $config->opsRedirectUri());
        }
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
    $actor = null;
    if ($identity !== null) {
        $cache = opsCache();
        $operations = new Vamsys($http, $cache, $config->get('VAMSYS_CLIENT_ID'),
            $config->get('VAMSYS_CLIENT_SECRET'), $config->operationsScope());
        $actor = pilotNavigationActor($config, $operations, $cache, $identity);
        if ($enabled) {
            $next = new NextLeg($config, $http, $operations, $settings, static function (): void {});
            try {
                $networkIds = $next->networkIds($identity, time());
                $reconnect = $networkIds === null;
                $previewUnavailable = $reconnect;
                if (!$reconnect) {
                    $flight = (new NextLegPreview($http, $cache, $operations, $next, $config))->flight($identity, time());
                }
            } catch (ApiFailure) {
                $previewUnavailable = true;
            }
            $connected = $connections->connected($connection);
        }
    }
    renderVamsysConnection($url, $csrf, $connected, $enabled, flight: $flight, previewUnavailable: $previewUnavailable,
        networkIds: $networkIds, reconnect: $reconnect, actor: $actor);
}

/** Display only; opening OPS still requires its own authenticated, authorized session. */
function pilotNavigationActor(Config $config, Vamsys $operations, Cache $cache, array $identity): array
{
    $key = 'vamsys-pilot-navigation:' . $config->get('VAMSYS_CLIENT_ID') . ':' . $identity['pilot'] . ':' . $identity['airline'];
    $record = $cache->cached($key);
    if ($record === null) {
        try {
            $record = $operations->pilot($identity['pilot']) ?? [];
            $record = array_intersect_key($record, array_fill_keys(
                ['id', 'pilot_id', 'name', 'username', 'deleted_at', 'permanent_remove', 'airline_ban', 'platform_ban'], true));
            $cache->store($key, $record, OpsAccess::ACTOR_CACHE_SECONDS);
        } catch (ApiFailure) {
            $record = [];
        }
    }
    return ($record === [] ? null : OpsAccess::pilotActor($config, $identity['pilot'], $record, $identity['airline']))
        ?? ['name' => '', 'admin' => false, 'dispatcher' => false];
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
    ?array $flight = null, bool $previewUnavailable = false, ?array $networkIds = null, bool $reconnect = false, ?array $actor = null,
): never {
    if ($error !== '') {
        http_response_code(403);
    } elseif (!$connected && !$enabled) {
        http_response_code(404);
    }
    beginPage('/', pilotOAuth: true, withNavigation: $connected,
        simbriefFrame: $connected && $enabled && !empty($flight['has_ofp']) && NextLeg::canEmbedOfp($flight['pdf_url'] ?? null));
    if ($connected) {
        echo '<nav aria-label="Main navigation"><div class="session-controls">';
        renderWelcome($actor ?? ['name' => '', 'admin' => false]);
        if (!empty($actor['dispatcher'])) {
            echo '<a class="button nav-button" href="/">', escape(opsConfig()->opsName()), '</a>';
        }
        renderSignOut($url, $csrf);
        echo '</div></nav></header>';
    }
    $refresh = $connected && $enabled && $error === '';
    echo '<section class="access-portal pilot-connection" aria-labelledby="page-title"',
        $refresh ? ' data-pilot-refresh data-refresh-seconds="' . Settings::DEFAULT_REFRESH_SECONDS . '"' : '', '>';
    renderHeading('Booking, Briefing & Pilot Identity', id: 'page-title');
    $example = '<code class="telex-text">NEXT EDDF</code>';
    $missingIds = $networkIds === null ? [] : array_keys(array_filter($networkIds, static fn (?string $id): bool => $id === null));
    if ($error !== '') {
        echo '<p class="access-notice" role="alert">', escape($error), '</p>';
    }
    echo '<div class="access-options', $connected ? '' : ' access-options-single', '">';
    if ($connected) {
        echo '<div class="access-option">';
        renderNextLegFlight($flight, $connected, $enabled, $previewUnavailable, !$reconnect && count($missingIds) < 2);
        echo '</div>';
    }
    echo '<div class="access-option"><h3>vAMSYS access</h3>';
    if ($connected) {
        echo '<p>Connection established.</p>';
        if (!$enabled) {
            echo '<p>Next flight booking is disabled.</p>';
        } elseif ($reconnect) {
            echo '<p>Reconnect to vAMSYS to allow OPS to read your network IDs for NEXT.</p>';
        } elseif ($previewUnavailable) {
            echo '<p role="status">Could not load your vAMSYS details. Try again shortly.</p>';
        }
        if ($missingIds !== []) {
            $missing = implode(' or ', array_map(strtoupper(...), $missingIds));
            echo '<p>Your vAMSYS profile has no ', escape($missing), ' ID. ', count($missingIds) === 2
                ? 'Set one to use NEXT.' : 'Set it to use NEXT on ' . escape($missing) . '.', '</p>';
        }
    } elseif ($enabled) {
        echo '<p>Verify your vAMSYS identity and allow OPS to create onward bookings on your behalf. This does not grant dispatch access.</p>';
    } elseif ($error === '') {
        echo '<p>Next flight booking is disabled.</p>';
    }
    if ($connected || $enabled) {
        echo '<form class="button-row" method="post" action="', escape($url), '">',
            '<input type="hidden" name="csrf" value="', escape($csrf), '">';
        if ($connected) {
            if ($missingIds !== []) {
                echo '<a class="button nav-button" target="_blank" rel="noopener noreferrer" href="', escape(NextLeg::NETWORK_SETTINGS_URL), '">Set network ID</a>';
            }
            if ($reconnect && $enabled) {
                echo '<button type="submit" name="action" value="reconnect">Reconnect</button>';
            }
            echo '<button type="submit" class="delete-button" name="action" value="disconnect">Disconnect</button>';
        } else {
            echo '<button type="submit" name="action" value="allow">Authenticate</button>';
        }
        echo '</form>';
    }
    if (!$connected && $enabled) {
        echo '<p>Once connected, send ', $example, ' by TELEX while airborne to book your next leg to EDDF.</p>';
    }
    echo '</div></div></section>';
    endPage(...($connected ? ['ops-feedback.js', 'ops.js'] : []));
}

function renderNextLegFlight(?array $flight, bool $connected, bool $enabled, bool $previewUnavailable, bool $canRequestNext = false): void
{
    if (!$connected) {
        return;
    }
    $flight = $enabled ? $flight : null;
    $network = $flight['network'] ?? '';
    $hasOfp = !empty($flight['has_ofp']);
    $pdfUrl = $hasOfp ? ($flight['pdf_url'] ?? null) : null;
    $embedOfp = NextLeg::canEmbedOfp($pdfUrl);
    $fields = [
        'C/S' => $flight['callsign'] ?? '',
        'DEP/ARR' => (($flight['origin'] ?? '') ?: '—') . '/' . (($flight['destination'] ?? '') ?: '—'),
        'REG' => $flight['registration'] ?? '',
        'A/C' => $flight['type'] ?? '',
        'STD' => $flight['departure'] ?? '',
        ...(!empty($flight['arrival']) ? ['STA' => $flight['arrival']] : []),
        ...array_filter([
            'TOBT' => $flight['tobt'] ?? null, 'TSAT' => $flight['tsat'] ?? null, 'CTOT' => $flight['ctot'] ?? null,
            'RWY' => $flight['runway'] ?? null, 'SID' => $flight['sid'] ?? null,
            'ATIS' => $flight['atis'] ?? null, 'WX ATIS' => $flight['atis_weather'] ?? null,
            'WX METAR' => $flight['weather'] ?? null,
        ]),
        'NETW' => strtoupper($network),
    ];
    echo '<h3>Next flight</h3><dl class="next-flight-details">';
    foreach ($fields as $label => $value) {
        echo '<div><dt>', escape($label), '</dt><dd>', escape($value !== '' ? $value : '—'), '</dd></div>';
    }
    echo '</dl>';
    if ($flight === null) {
        echo '<p>', match (true) {
            !$enabled => 'Next flight booking is disabled.',
            $previewUnavailable => 'Booking details are temporarily unavailable.',
            default => 'Your next booking will appear here once created.',
        }, '</p>';
        if ($enabled && !$previewUnavailable && $canRequestNext) {
            echo '<p>While airborne, send <code class="telex-text">NEXT EDDF</code> by TELEX to book your next leg to EDDF.</p>';
        }
    }
    $bookingUrl = $flight['booking_url'] ?? 'https://vamsys.io/phoenix/flight-center/book';
    echo '<div class="button-row">',
        '<a class="button nav-button" target="_blank" rel="noopener noreferrer" href="', escape($bookingUrl), '">',
        $flight !== null ? 'Open booking' : ($enabled && !$previewUnavailable ? 'Create booking' : 'Open vAMSYS'), '</a>',
        '<a class="button nav-button" target="_blank" rel="noopener noreferrer" href="',
        escape($pdfUrl ?: 'https://dispatch.simbrief.com/home'), '"', $embedOfp ? ' data-ofp-preview' : '',
        '>', $pdfUrl ? 'SimBrief OFP' : 'SimBrief', '</a>';
    if ($network === 'vatsim') {
        echo '<a class="button nav-button" target="_blank" rel="noopener noreferrer" href="https://vats.im/vdgs">VDGS</a>';
    }
    echo '</div>';
    if ($embedOfp) {
        echo '<dialog class="ops-dialog ofp-dialog" data-ofp-dialog aria-labelledby="ofp-title">',
            '<header><h2 id="ofp-title" tabindex="-1" autofocus>SimBrief OFP</h2><div class="button-row">',
            '<a class="button" target="_blank" rel="noopener noreferrer" data-ofp-external href="', escape($pdfUrl), '">Open in new tab</a>',
            '<form method="dialog"><button class="dialog-close" aria-label="Close" title="Close">×</button></form></div></header>',
            '<iframe title="SimBrief OFP PDF" referrerpolicy="no-referrer"></iframe></dialog>';
    }
    if ($flight !== null) {
        echo '<p>', $hasOfp
            ? 'Open the vAMSYS booking to review your OFP and file your flight plan.'
            : 'Open the vAMSYS booking to generate your SimBrief OFP before filing your network flight plan.', '</p>';
    }
    if ($network === 'vatsim') {
        echo '<p>Use VDGS to update TOBT and report ready at supported airports.</p>';
    }
}
