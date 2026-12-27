<?php

declare(strict_types=1);

namespace VaAcars;

use Throwable;

function escape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function field(array $source, string $name): string
{
    return is_string($source[$name] ?? null) ? $source[$name] : '';
}

function page(int $status, string $message, ?string $link = null): never
{
    http_response_code($status);
    if (wantsJson()) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['message' => $message], JSON_THROW_ON_ERROR);
        exit;
    }
    beginPage();
    echo '<p>', escape($message), '</p>';
    if ($link !== null) {
        echo '<p><a class="button nav-button" href="', escape($link), '">Sign in with vAMSYS</a></p>';
    }
    endPage();
}

function opsConfig(): Config
{
    static $config;
    if (!class_exists(Config::class, false)) {
        throw new \RuntimeException('OPS configuration file is missing.');
    }
    return $config ??= Config::load(dirname(__DIR__));
}

function opsAppearance(): array
{
    static $appearance;
    if ($appearance === null) {
        try {
            $config = opsConfig();
            $appearance = ['name' => $config->opsName(), 'images' => $config->opsBranding(), 'links' => $config->opsLegalLinks()];
        } catch (\RuntimeException) {
            $appearance = ['name' => 'ACARS & OPS', 'images' => [], 'links' => []];
        }
    }
    return $appearance;
}

function opsVersion(): string
{
    static $version;
    return $version ??= trim((string) @file_get_contents(dirname(__DIR__) . '/VERSION'));
}

function opsCache(): Cache
{
    static $cache;
    return $cache ??= new Cache(opsConfig()->databaseDirectory());
}

function opsAsset(string $url): string
{
    $parts = explode('#', $url, 2);
    [$path, $query] = array_pad(explode('?', $parts[0], 2), 2, '');
    $parameters = array_filter(explode('&', $query), static fn (string $parameter): bool =>
        $parameter !== '' && rawurldecode(explode('=', $parameter, 2)[0]) !== 'v');
    $modified = $path === basename($path) && (str_ends_with($path, '.css') || str_ends_with($path, '.js'))
        ? @filemtime(__DIR__ . '/' . $path)
        : false;
    $version = $modified === false ? opsVersion() : (string) $modified;
    if ($version !== '') {
        $parameters[] = 'v=' . rawurlencode($version);
    }
    return $path . ($parameters === [] ? '' : '?' . implode('&', $parameters))
        . (isset($parts[1]) ? '#' . $parts[1] : '');
}

function beginPage(): void
{
    ['name' => $name, 'images' => $branding] = opsAppearance();
    $sources = array_unique(array_column(array_filter($branding), 'origin'));
    $imageSource = $sources === [] ? "'none'" : implode(' ', $sources);
    header("Content-Security-Policy: default-src 'none'; img-src {$imageSource}; style-src 'self'; script-src 'self'; worker-src 'self'; manifest-src 'self'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">',
        '<meta name="viewport" content="width=device-width, initial-scale=1">',
        '<title>', escape($name), '</title><link rel="stylesheet" href="', escape(opsAsset('ops.css')), '">',
        '<link rel="manifest" href="', escape(opsAsset('?action=manifest')), '">';
    if (isset($branding['icon'])) {
        $icon = escape(opsAsset($branding['icon']['url']));
        echo '<link rel="icon" href="', $icon, '"><link rel="apple-touch-icon" href="', $icon, '">';
    }
    echo '</head><body data-notification-worker="', escape(opsAsset('ops-notifications.js')), '"><main><header class="branding">';
    if (isset($branding['logo'])) {
        echo '<a href="./" aria-label="OPS home"><img src="', escape(opsAsset($branding['logo']['url'])),
            '" alt="" referrerpolicy="no-referrer"></a>';
    }
    echo '<h1>', escape($name), '</h1></header>';
}

function endPage(string ...$scripts): never
{
    ['name' => $name, 'links' => $links] = opsAppearance();
    echo '<footer class="ops-footer">', escape($name);
    if (($version = opsVersion()) !== '') {
        echo ' ', escape($version);
    }
    echo ' © by <a href="https://github.com/malanquerido">malanquerido</a>';
    foreach ($links as $label => $url) {
        echo ' · <a href="', escape($url), '">', escape($label), '</a>';
    }
    echo '</footer></main>';
    foreach ($scripts as $script) {
        echo '<script src="', escape(opsAsset($script)), '" defer></script>';
    }
    echo '</body></html>';
    exit;
}

function opsManifest(): never
{
    $name = opsAppearance()['name'];
    header('Content-Type: application/manifest+json; charset=UTF-8');
    echo json_encode([
        'name' => $name,
        'short_name' => $name,
        'start_url' => './',
        'scope' => './',
        'display' => 'standalone',
        'background_color' => '#10191e',
        'theme_color' => '#10191e',
    ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function redirect(string $url): never
{
    if (wantsJson()) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['location' => $url], JSON_THROW_ON_ERROR);
        exit;
    }
    header('Location: ' . $url, true, 303);
    exit;
}

function wantsJson(): bool
{
    return ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json';
}

function respond(array $data): never
{
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function denyStaff(): never
{
    unset($_SESSION['access'], $_SESSION['verified_actor']);
    page(403, 'This vAMSYS pilot account is not authorized to use OPS.');
}

function writeOpsSessionCookie(string $value, int $expires): void
{
    $options = session_get_cookie_params();
    unset($options['lifetime']);
    setcookie(session_name(), $value, ['expires' => $expires] + $options);
}

function dispatchResponse(array $result, bool $acarsView): never
{
    if (wantsJson()) {
        respond($result);
    }
    if (!$result['success']) {
        page(502, $result['message']);
    }
    $view = $acarsView ? messageFilterQuery() : flightListQuery();
    redirect(($acarsView ? './acars?' : './flights?') . http_build_query([...$view, 'sent' => 1]));
}

function runOps(): never
{
    $config = opsConfig();
    if ($config->get('OPS_ENABLED') !== '1') {
        page(503, 'The OPS center is disabled.');
    }
    if (!$config->opsReady() || !extension_loaded('curl') || !extension_loaded('sqlite3')) {
        page(503, 'OPS requires a configured vAMSYS login, an approved pilot list, and company callsign prefixes.');
    }
    if (!in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['1', 'on'], true)) {
        page(403, 'OPS requires HTTPS.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $path = basename((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
    $action = $path === 'settings' ? 'settings' : field($_GET, 'action');
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        page(405, 'This request method is not supported.');
    }

    $directory = $config->databaseDirectory();
    if ($method === 'GET' && $action === 'login') {
        require_once dirname(__DIR__) . '/src/WebSecurity.php';
        $retry = WebSecurity::retryAfter($directory, 'login', $_SERVER['REMOTE_ADDR'] ?? '');
        if ($retry) {
            header("Retry-After: $retry");
            page(429, 'Too many sign-in requests. Try again in a minute.');
        }
    }
    $http = new CurlHttp();
    $operations = static function () use ($http, $config): Vamsys {
        static $operations;
        return $operations ??= new Vamsys($http, opsCache(), $config->get('VAMSYS_CLIENT_ID'),
            $config->get('VAMSYS_CLIENT_SECRET'), $config->get('VAMSYS_SCOPE'));
    };
    $access = new OpsAccess($http, $config, $operations);
    session_name('VAOPS');
    if (!isset($_COOKIE[session_name()]) && ($method !== 'GET' || $action !== 'login')) {
        page(401, 'Sign in with vAMSYS to use OPS.', $access->redirectUri . '?action=login');
    }
    $sessionDirectory = $config->sessionDirectory();
    if (!is_dir($sessionDirectory) && !@mkdir($sessionDirectory, 0700) && !is_dir($sessionDirectory)) {
        throw new \RuntimeException('Could not create the OPS session directory.');
    }
    if (!session_start([
        'save_handler' => 'files',
        'save_path' => $sessionDirectory,
        'use_strict_mode' => 1,
        'use_only_cookies' => 1,
        'gc_maxlifetime' => OpsAccess::SESSION_LIFETIME,
        'gc_probability' => 1,
        'gc_divisor' => 100,
        'cookie_lifetime' => OpsAccess::SESSION_LIFETIME,
        'cookie_secure' => 1,
        'cookie_httponly' => 1,
        'cookie_samesite' => 'Lax',
    ])) {
        throw new \RuntimeException('Could not start the OPS session.');
    }

    if ($method === 'GET' && $action === 'login') {
        $state = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        $_SESSION['oauth'] = ['state' => $state, 'verifier' => $verifier, 'expires' => time() + 600];
        redirect($access->authorize($state, $verifier));
    }
    if ($method === 'GET' && (isset($_GET['code']) || isset($_GET['error']) || isset($_GET['state']))) {
        $oauth = $_SESSION['oauth'] ?? [];
        unset($_SESSION['oauth']);
        $code = field($_GET, 'code');
        if (($oauth['expires'] ?? 0) <= time() || $code === '' || strlen($code) > 4096
            || !hash_equals($oauth['state'], field($_GET, 'state')) || isset($_GET['error'])) {
            page(403, 'The vAMSYS sign-in request is invalid or has expired.', $access->redirectUri . '?action=login');
        }
        $session = $access->exchange($code, $oauth['verifier']);
        $actor = $access->actor($session['token']);
        if ($actor === null) {
            denyStaff();
        }
        if (!session_regenerate_id(true)) {
            throw new \RuntimeException('Could not renew the OPS session ID.');
        }
        $_SESSION = ['access' => $session, 'csrf' => bin2hex(random_bytes(32)),
            'verified_actor' => ['actor' => $actor, 'until' => time() + OpsAccess::ACTOR_CACHE_SECONDS]];
        redirect($access->redirectUri);
    }
    $session = $_SESSION['access'] ?? [];
    if (($session['expires'] ?? 0) <= time()) {
        unset($_SESSION['access'], $_SESSION['verified_actor']);
        page(401, 'Sign in with vAMSYS to use OPS.', $access->redirectUri . '?action=login');
    }
    $csrf = field($_SESSION, 'csrf');
    if ($method === 'POST' && ($csrf === '' || !hash_equals($csrf, field($_POST, 'csrf')))) {
        page(403, 'Invalid request. Reload the page and try again.');
    }
    if ($method === 'POST' && field($_POST, 'action') === 'logout') {
        $_SESSION = [];
        session_destroy();
        writeOpsSessionCookie('', 1);
        redirect($access->redirectUri);
    }

    try {
        $renewed = $access->maintainSession($session);
        if ($renewed === null) {
            unset($_SESSION['access'], $_SESSION['verified_actor']);
            page(401, 'Your vAMSYS session is no longer valid.', $access->redirectUri . '?action=login');
        }
        if ($renewed !== $session) {
            $_SESSION['access'] = $renewed;
            unset($_SESSION['verified_actor']);
        }
        // Settings and all mutations require a fresh authorization decision.
        $cachedActor = $method === 'GET' && $action !== 'settings' ? ($_SESSION['verified_actor'] ?? null) : null;
        $canReuseActor = ($cachedActor['until'] ?? 0) > time();
        $actor = $canReuseActor ? $cachedActor['actor'] : $access->actor($renewed['token']);
    } catch (ApiFailure $error) {
        if (in_array($error->status, [401, 403], true)) {
            unset($_SESSION['access'], $_SESSION['verified_actor']);
            page(401, 'Your vAMSYS session is no longer valid.', $access->redirectUri . '?action=login');
        }
        throw $error;
    }
    if ($actor === null) {
        denyStaff();
    }
    if (!$canReuseActor) {
        $_SESSION['verified_actor'] = ['actor' => $actor, 'until' => time() + OpsAccess::ACTOR_CACHE_SECONDS];
    }
    $expires = OpsAccess::sessionExpiryAfterRequest($renewed, $method, $action);
    if ($expires > $renewed['expires']) {
        $_SESSION['access']['expires'] = $expires;
        writeOpsSessionCookie(session_id(), $expires);
    }
    session_write_close();
    $cache = opsCache();
    if ($method === 'POST' && field($_POST, 'action') === 'snooze-release') {
        if (!$actor['admin']) {
            page(403, 'Only OPS admins can dismiss update notices.');
        }
        (new ReleaseUpdates($cache))->snooze(opsVersion(), $actor['id'], field($_POST, 'release'));
        redirect(match (field($_POST, 'return_to')) {
            'Settings' => './settings',
            'ACARS' => './acars',
            default => './flights',
        });
    }
    $log = new OpsLog($directory);
    $settings = new Settings($directory);
    $routes = $config->routes();
    $stations = array_values(array_unique($routes));
    $enabledNetworks = $config->flightNetworks();
    $showTelex = $enabledNetworks['vatsim'] || $enabledNetworks['ivao'];
    $hoppie = $showTelex ? Hoppie::configured($config, $http, $stations, $cache) : [];
    $activeFlights = new ActiveFlights($cache, $config->liveDataMaxAgeSeconds(), new DeliveryState($directory));
    $snapshotForOps = static fn (): ?array => $activeFlights->snapshot(enabledNetworks: $enabledNetworks, includeBookings: true);
    if ($method === 'GET' && in_array($action, ['flight-info', 'flight-weather'], true)) {
        $key = ActiveFlights::lookupKey(field($_GET, 'aircraft'));
        $snapshot = $snapshotForOps();
        if (isset($_GET['flight_message'])) {
            $message = $showTelex ? $log->flightMessage((int) field($_GET, 'flight_message')) : null;
            $key = $message ? (messageFlight($message, $snapshot)['key'] ?? null) : null;
            if ($key === null) {
                page(404, 'This message no longer matches an active flight.');
            }
        } elseif (isset($_GET['flight_id'])) {
            $key = FlightRegistry::activeKey($snapshot, (int) field($_GET, 'flight_id'));
            if ($key === null) {
                page(404, 'This flight is no longer listed.');
            }
        }
        $callsign = ActiveFlights::callsign($key);
        $flight = $snapshot['flights'][$key] ?? null;
        $station = Config::stationForCallsign($callsign, $routes);
        if ($flight === null && $key === $callsign && $station !== null && (hoppieOnline($hoppie)[$callsign] ?? null) === $station) {
            $flight = [];
        }
        if ($flight === null) {
            page(404, 'This flight is no longer listed.');
        }
        $sources = $snapshot['sources'] ?? [];
        if ($action === 'flight-weather') {
            $model = Flight::fresh($flight, $sources);
            $icao = field($_GET, 'station');
            if (!Vatsim::weatherStation($icao) || !in_array($icao, [$model->departure, $model->arrival], true)) {
                page(404, 'Weather is unavailable for this flight.');
            }
            $weather = new Vatsim($http, $cache, enabled: $enabledNetworks['vatsim']);
            try {
                respond(['report' => $weather->briefingMetar($icao)]);
            } catch (ApiFailure) {
                respond(['report' => null]);
            }
        }
        $ambiguous = isset($snapshot['flights'][$callsign], $snapshot['flights'][$callsign . ':ivao']);
        $recipient = RecipientResolver::address($key, $flight);
        $station = Config::stationForCallsign($recipient, $routes);
        $only = ActiveFlights::hoppieRoute($flight);
        $blockedReason = flightTelexBlockedReason($flight);
        $options = $station === null || $blockedReason !== null ? [] : hoppieOptions($hoppie, $station, $recipient, $only);
        $liveRoutes = array_keys($options, null, true);
        $presence = $station === null || $blockedReason !== null || ($ambiguous && $only === null)
            ? null : hoppiePresence($hoppie, $station, $recipient, $only);
        $linkRoute = $liveRoutes[0] ?? null;
        $disabledReason = $blockedReason ?? match (true) {
            $hoppie === [] => Hoppie::MISSING_LOGON,
            !empty($flight['vamsys']['booking_only']) => $options[$only ?? array_key_first($hoppie)]
                ?? 'This callsign is not reachable on Hoppie.',
            default => null,
        };
        respond(['flightInfo' => renderFlightInfo($callsign, $flight, $sources, $station, $presence,
            $snapshot['updated'] ?? time(), $blockedReason === null && $station !== null && $hoppie !== [] && (!$ambiguous || $only !== null)
                && ($liveRoutes !== [] || canOpenFlightTelex($config, $flight, $sources, null)), $key, $linkRoute,
            $showTelex ? $disabledReason : null, $showTelex && $blockedReason === null)]);
    }
    if ($method === 'GET' && $action === 'active-flights') {
        $size = $settings->preferences($actor['id'])['page_size'];
        respond(['activeFlights' => activeFlightsPanel($snapshotForOps(), $routes, $hoppie, $config, $showTelex, $size, $log)]);
    }
    if ($action === 'settings') {
        fleetSettings($method, $settings, $operations(), $csrf, $access->redirectUri, $actor,
            opsDataOutdated($snapshotForOps(), $hoppie), $enabledNetworks);
    }

    $preferences = $settings->preferences($actor['id']);
    $filters = messageFilters($stations);
    $acarsView = $path === 'acars' || field($_GET, 'view') === 'acars' || field($_GET, 'reply') !== '';
    if ($method === 'GET' && $action === 'message-updates') {
        $snapshot = $snapshotForOps();
        $data = ['dataOutdated' => opsDataOutdated($snapshot, $hoppie), 'checkedUtc' => gmdate('H:i'),
            'flightUpdate' => $snapshot['updated'] ?? 0];
        $flightsView = field($_GET, 'active_flights') === '1';
        if ($flightsView) {
            $data['activeFlights'] = activeFlightsPanel($snapshot, $routes, $hoppie, $config, $showTelex, $preferences['page_size'], $log);
        }
        if (!$showTelex) {
            respond($data);
        }
        $unread = $log->unread($actor['id']);
        $latestMessage = $log->latestMessageId();
        $data += ['unread' => $unread['count'], 'latest' => $unread['latest'], 'latestMessage' => $latestMessage, 'notifications' => [
            'systemAlerts' => (bool) $preferences['system_alerts'],
            'quietStart' => $preferences['quiet_start'],
            'quietEnd' => $preferences['quiet_end'],
        ]];
        $messagePage = opsPageNumber('message_page');
        if (!$flightsView && (field($_GET, 'refresh') === '1' || $data['flightUpdate'] !== (int) field($_GET, 'flight_update')
            || ($messagePage === 1 && $latestMessage !== (int) field($_GET, 'after')))) {
            $data['listing'] = messagePage($log, $filters, $actor, $routes, $preferences['page_size'], $messagePage, $snapshot, array_keys($hoppie));
        }
        respond($data);
    }
    if (!$showTelex) {
        if ($method === 'POST' || in_array($action, ['composer', 'composer-history'], true)) {
            page(404, 'TELEX is unavailable while VATSIM and IVAO are disabled.');
        }
        $flights = $snapshotForOps();
        renderOpsPage($log, $csrf, $access->redirectUri, $actor, $flights, $routes, $filters, $preferences, '', $hoppie,
            $config, opsDataOutdated($flights, $hoppie), false, $acarsView);
    }
    $formAction = field($_POST, 'action');
    if ($method === 'POST' && $formAction === 'delay') {
        $command = field($_POST, 'command');
        $id = field($_POST, 'message_id');
        $revision = field($_POST, 'revision');
        if (!in_array($command, ['claim', 'release', 'resolve'], true) || !ctype_digit($id) || !ctype_digit($revision)) {
            page(422, 'Invalid delay action.');
        }
        if (!$log->updateDelay((int) $id, (int) $revision, $command, $actor)) {
            page(409, 'This report changed or belongs to another dispatcher. Check the updated list.');
        }
        respond(['saved' => true]);
    }
    if ($method === 'POST' && in_array($formAction, ['read', 'unread'], true)) {
        $id = (int) field($_POST, 'message_id');
        if ($formAction === 'unread') {
            $log->markUnread($actor['id'], $id);
        } else {
            $log->markRead($actor['id'], $id);
        }
        respond(['unread' => $log->unread($actor['id'])['count']]);
    }
    if ($method === 'POST' && field($_POST, 'action') === 'delete_message') {
        if (!$actor['admin']) {
            page(403, 'Only OPS admins can delete messages.');
        }
        $id = filter_var(field($_POST, 'message_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            page(422, 'Select a message to delete.');
        }
        $log->deleteMessage($id);
        $unread = $log->unread($actor['id']);
        respond(['unread' => $unread['count'], 'latest' => $unread['latest']]);
    }
    $dispatcherName = $actor['name'] !== '' ? $actor['name'] : 'Pilot #' . $actor['id'];
    if ($method === 'POST' && field($_POST, 'action') === 'resend') {
        $log->useFlights($snapshotForOps());
        $id = (int) (filter_var(field($_POST, 'message_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0);
        try {
            $submission = $log->prepareResend($id, $stations, $actor['id'], field($_POST, 'submission'),
                dispatcherName: $dispatcherName, hoppieNetworks: array_keys($hoppie));
        } catch (\InvalidArgumentException $error) {
            page(422, $error->getMessage());
        }
        $dispatch = new OpsDispatch($log, $hoppie);
        dispatchResponse($dispatch->deliver($submission), true);
    }
    $messageId = (int) (filter_var(field($_GET, 'reply'), FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]) ?: 0);
    $aircraft = ActiveFlights::lookupKey(field($_GET, 'aircraft'));
    $flights = $snapshotForOps();
    $target = conversationTarget($log, $routes, $flights, $messageId, $aircraft, hoppieOnline($hoppie));
    $callsign = $target['aircraft'] ?? ActiveFlights::callsign($aircraft);
    $flight = $flights['flights'][$aircraft === '' ? $callsign : $aircraft] ?? [];
    $ambiguous = isset($flights['flights'][$callsign], $flights['flights'][$callsign . ':ivao']);
    $only = $target['network'] ?? ActiveFlights::hoppieRoute($flight);
    $log->useFlights($flights);
    $currentFlight = FlightRegistry::resolve($flights, $callsign, $only) ?? 0;
    $historyFlight = $messageId > 0 ? ($log->flightMessage($messageId)['operational_flight_id'] ?? 0) : $currentFlight;
    if ($action === 'composer-history' && field($_GET, 'ops_flight') !== (string) $historyFlight) {
        page(409, 'The flight changed. Reopen the TELEX dialog.');
    }
    $sayRecipient = $target !== null && !isset($target['network']) && !$ambiguous && ($flights['sources']['sayintentions'] ?? false)
        ? opsSayRecipient($config, $flight) : null;
    $view = $acarsView ? messageFilterQuery() : flightListQuery();
    $conversationUrl = ($acarsView ? './acars?' : './flights?') . http_build_query([...$view, ...($messageId > 0
        ? ['reply' => $messageId] : ['aircraft' => $aircraft])]);
    if ($method === 'GET' && $action === 'composer-history') {
        $historyAircraft = $target['aircraft'] ?? ($messageId === 0 && Config::stationForCallsign($aircraft, $routes) !== null ? $aircraft : null);
        if ($historyAircraft === null) {
            page(404, 'No conversation is available for this selection.');
        }
        $page = (int) (filter_var(field($_GET, 'history_page'), FILTER_VALIDATE_INT, ['options' => [
            'min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, $preferences['page_size']),
        ]]) ?: 1);
        $through = filter_var(field($_GET, 'history_through'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        respond(['history' => composerHistory($log, $historyAircraft, $stations, $conversationUrl . '&action=composer-history&ops_flight=' . $historyFlight,
            $preferences['page_size'], $page, $through === false ? null : $through, $only, $historyFlight)]);
    }
    $options = $target === null ? [] : hoppieOptions($hoppie, $target['station'], $target['aircraft'], $only);
    $networks = $target === null ? [] : composerRoutes($options, $target, $sayRecipient, $ambiguous && $only === null);
    $unavailable = match (true) {
        ($ambiguous && $only === null) || count(array_keys($options, null, true)) > 1 => 'Multiple flights. Select a flight or reply to a message.',
        $hoppie === [] => 'Hoppie is not configured.',
        default => 'No reachable TELEX route.',
    };
    if ($historyFlight !== $currentFlight) {
        $networks = [];
        $unavailable = 'This message does not belong to the current flight.';
    }
    if ($method === 'POST') {
        if ($target === null || field($_POST, 'action') !== 'send') {
            page(403, 'Reply to a manual message or open a conversation with a listed online pilot.');
        }
        if (!$networks) {
            page(409, $unavailable);
        }
        // The form only confirms the preview. Resolve recipients and routes again on the server.
        if (!FlightRegistry::draftMatches(field($_POST, 'ops_flight'), $historyFlight, $currentFlight)
            || field($_POST, 'delivery_routes') !== implode(',', $networks)
            || field($_POST, 'recipient') !== $target['aircraft']
            || (in_array('sayintentions', $networks, true) && (string) $sayRecipient['flight_id'] !== field($_POST, 'say_flight'))) {
            page(409, 'Delivery route changed. Reopen the TELEX dialog before sending.');
        }
        $allowedHoppie = array_keys(Hoppie::forRoute($hoppie, $only));
        try {
            $submission = $log->prepareDispatch($target, field($_POST, 'message'), $actor['id'], field($_POST, 'submission'), $networks,
                $sayRecipient, dispatcherName: $dispatcherName, hoppieNetworks: $allowedHoppie);
        } catch (\InvalidArgumentException $error) {
            page(422, $error->getMessage());
        }
        $say = in_array('sayintentions', $networks, true) ? new SayIntentions($http,
            $config->get('SAYINTENTIONS_DEVELOPER_KEY'), $config->sayIntentionsRecipients()[$sayRecipient['account']]) : null;
        $dispatch = new OpsDispatch($log, $hoppie, $say);
        $result = $dispatch->deliver($submission);
        if ($result['success'] && $messageId > 0) {
            $log->markRead($actor['id'], $messageId);
            $result['unread'] = $log->unread($actor['id'])['count'];
        }
        dispatchResponse($result, $acarsView);
    }
    if (($messageId > 0 || $aircraft !== '') && $target === null) {
        page(404, 'No conversation is available for this selection.');
    }
    $composer = '';
    if ($target !== null) {
        ob_start();
        renderComposer($log, $settings, $target, $stations, $csrf, $conversationUrl, $networks,
            $preferences['page_size'], $sayRecipient, $only, $unavailable, $historyFlight);
        $composer = ob_get_clean();
    }
    if ($action === 'composer') {
        respond(['composer' => $composer, 'unread' => $log->unread($actor['id'])['count']]);
    }
    renderOpsPage($log, $csrf, $access->redirectUri, $actor, $flights, $routes, $filters, $preferences, $composer, $hoppie,
        $config, opsDataOutdated($flights, $hoppie), true, $acarsView);
}

function renderActionNotice(string $message = ''): void
{
    echo '<div class="action-notice-region" role="log" aria-label="Notifications" data-action-notice',
        $message === '' ? '' : ' data-initial-success="' . escape($message) . '"', '></div>';
}

function navigation(string $home, string $csrf, array $actor, bool $dataOutdated, string $current, string $notice = ''): void
{
    $config = opsConfig();
    echo '<nav aria-label="Main navigation"><div class="nav-links">';
    $networks = $config->flightNetworks();
    $links = ['Flights' => './flights'];
    if ($networks['vatsim'] || $networks['ivao']) {
        $links['ACARS'] = './acars';
    }
    $links['Settings'] = './settings';
    foreach ($links as $label => $href) {
        echo '<a class="button nav-button" href="', escape($href), '"',
            $current === $label ? ' aria-current="page"' : '', '>', $label, '</a>';
    }
    echo '</div><div class="session-controls"><span class="welcome">Welcome',
        $actor['name'] === '' ? '' : ', ' . escape($actor['name']),
        $actor['admin'] ? ' <span class="muted">(Admin)</span>' : '',
        '</span><form method="post" action="', escape($home),
        '"><input type="hidden" name="csrf" value="', escape($csrf),
        '"><button class="button nav-button" name="action" value="logout">Sign out</button></form></div></nav>',
        '<div role="status"><p class="data-health-warning" data-data-health', $dataOutdated ? '' : ' hidden',
        '>Data shown may be outdated. If this message persists, please contact your system administrator to check if the cron is running.</p></div>';
    if ($actor['admin']) {
        $release = (new ReleaseUpdates(opsCache()))->available(opsVersion(), $actor['id']);
        if ($release !== null) {
            renderReleaseNotice($release, $home, $csrf, $current);
        }
    }
    renderActionNotice($notice);
}

function renderReleaseNotice(string $release, string $home, string $csrf, string $current): void
{
    echo '<aside class="release-notice" aria-label="Software update"><p>ACARS &amp; OPS ', escape($release),
        ' is available.</p><form method="post" action="', escape($home), '">',
        '<input type="hidden" name="csrf" value="', escape($csrf), '">',
        '<input type="hidden" name="release" value="', escape($release), '">',
        '<input type="hidden" name="return_to" value="', escape($current), '">',
        '<button name="action" value="snooze-release">Later</button>',
        '<a class="button" href="', escape(ReleaseUpdates::url($release)),
        '" target="_blank" rel="noopener noreferrer">Update manually</a>',
        '<button name="action" value="snooze-release" aria-label="Dismiss update notice for 24 hours"',
        ' title="Dismiss for 24 hours">×</button></form></aside>';
}

function fleetSettings(
    string $method,
    Settings $settings,
    Vamsys $vamsys,
    string $csrf,
    string $home,
    array $actor,
    bool $dataOutdated,
    array $flightNetworks,
): never {
    $url = './settings';
    $disabledPilotRequests = [];
    foreach (['VATSIM' => 'vatsim', 'IVAO' => 'ivao'] as $command => $network) {
        if (!$flightNetworks[$network]) {
            $disabledPilotRequests[$command] = "Set {$command}_ENABLED=1 in .env to enable this command.";
        }
    }
    if (isset($disabledPilotRequests['VATSIM'])) {
        $disabledPilotRequests['STAND'] = $disabledPilotRequests['VATSIM'];
    }
    $option = field($_POST, 'setting');
    $enabled = field($_POST, 'enabled') === '1';
    if ($method === 'POST' && $option === 'personal') {
        $refresh = field($_POST, 'refresh_seconds');
        try {
            $settings->savePreferences($actor['id'], field($_POST, 'alerts') === '1', field($_POST, 'system_alerts') === '1',
                field($_POST, 'quiet_start'), field($_POST, 'quiet_end'), (int) field($_POST, 'page_size'),
                $refresh === '' ? Settings::DEFAULT_REFRESH_SECONDS : (int) filter_var($refresh, FILTER_VALIDATE_INT));
        } catch (\InvalidArgumentException $error) {
            page(422, $error->getMessage());
        }
        completeSettingsSave($url . '?notice=preferences-saved');
    }
    if (!$actor['admin'] && $method === 'POST') {
        page(403, 'Only OPS admins can change dispatch settings.');
    }
    if ($method === 'POST' && in_array($option, ['save_template', 'delete_template'], true)) {
        $id = max(0, (int) field($_POST, 'template_id'));
        try {
            if ($option === 'delete_template') {
                $settings->deleteTemplate($id);
                $id = 0;
            } else {
                $id = $settings->saveTemplate($id, field($_POST, 'title'), field($_POST, 'body'));
            }
        } catch (\InvalidArgumentException $error) {
            page(422, $error->getMessage());
        }
        $notice = $option === 'delete_template' ? 'template-deleted' : 'template-saved';
        redirect($url . '?template=' . $id . '&notice=' . $notice . '#telex-templates');
    }
    $notice = match (field($_GET, 'notice')) {
        'preferences-saved' => 'Preferences saved.',
        'template-saved' => 'TELEX template saved.',
        'template-deleted' => 'TELEX template deleted.',
        default => '',
    };
    if (!$actor['admin']) {
        beginPage();
        navigation($home, $csrf, $actor, $dataOutdated, 'Settings', $notice);
        renderPersonalSettings($url, $csrf, $settings->preferences($actor['id']));
        endSettings();
    }
    if ($method === 'POST' && $option === 'automatic_acars') {
        $settings->setAutomaticAcars($enabled);
        completeSettingsSave($url, static fn () => renderAutomaticTelexOptions($url, $csrf, $settings, $vamsys, $settings->aircraftPolicy()));
    }
    if ($method === 'POST' && in_array($option, ['telex_toggle', 'telex_text'], true)) {
        try {
            $name = field($_POST, 'telex_name');
            if ($option === 'telex_toggle') {
                if (isset($disabledPilotRequests[$name])) {
                    page(409, $disabledPilotRequests[$name]);
                }
                $settings->setTelexEnabled($name, $enabled);
            } else {
                $settings->saveTelexText($name, field($_POST, 'telex_text'));
            }
        } catch (\InvalidArgumentException $error) {
            page(422, $error->getMessage());
        }
        completeSettingsSave($url);
    }
    if ($method === 'POST' && $option === 'fleet_filter') {
        if ($enabled) {
            try {
                $vamsys->aircraft();
            } catch (ApiFailure) {
                page(503, 'Could not enable the filter. The vAMSYS fleet is unavailable.');
            }
        }
        $settings->setFleetFilter($enabled);
        completeSettingsSave($url, static fn () => renderFleetOptions($url, $csrf, $vamsys, $settings->aircraftPolicy()));
    }

    $policy = $settings->aircraftPolicy();
    if ($method === 'POST' && $option === 'refresh_fleet') {
        if (!$policy['enabled']) {
            page(409, 'Enable the aircraft filter before refreshing the fleet.');
        }
        try {
            $vamsys->aircraft(refresh: true);
        } catch (ApiFailure $error) {
            $retry = $vamsys->fleetStatus()['retry_in'];
            if ($retry > 0) {
                header('Retry-After: ' . $retry);
            }
            page($error->status === 429 ? 429 : 503, 'Could not refresh the fleet. Try again when Refresh fleet is available.');
        }
        completeSettingsSave($url, static fn () => renderFleetOptions($url, $csrf, $vamsys, $policy));
    }

    if ($method === 'POST') {
        $fleet = $policy['enabled'] ? fleetForSettings($vamsys) : null;
        $registration = field($_POST, 'registration');
        if (!isset($fleet[$registration])
            || !in_array($option, ['selected', 'single_line'], true)
            || !$settings->setAircraftOption($registration, $option, $enabled)) {
            page(409, 'Could not save aircraft setting. Reload Settings and try again.');
        }
        completeSettingsSave($url);
    }

    beginPage();
    navigation($home, $csrf, $actor, $dataOutdated, 'Settings', $notice);
    renderPersonalSettings($url, $csrf, $settings->preferences($actor['id']));
    echo '<div class="admin-heading"><h2>Admin settings</h2></div>';
    renderTemplateSettings($url, $csrf, $settings->templates());
    echo '<section><h2>Pilot requests</h2><p>Choose which commands receive a reply. ARRINFO and DEPINFO remarks also apply to automatic messages.</p>',
        '<div class="telex-settings">';
    foreach (Settings::TELEX_REPLIES as $name => $description) {
        if (isset($disabledPilotRequests[$name])) {
            $reason = escape($disabledPilotRequests[$name]);
            echo '<label class="filter-toggle"><input type="checkbox" disabled title="', $reason,
                '" data-disabled-reason="', $reason, '"> ', escape($name . ' · ' . $description), '</label>';
            continue;
        }
        if ($name === 'METAR') {
            echo '<label class="filter-toggle"><input type="checkbox" checked disabled aria-label="METAR requests"',
                ' data-disabled-reason="METAR requests are always available and cannot be disabled.">',
                'METAR ICAO · Airport weather <span class="muted">Always available</span></label>';
            continue;
        }
        $text = match ($name) {
            'ARRINFO' => 'arr_remark',
            'DEPINFO' => 'dep_remark',
            default => isset(Settings::TELEX_TEXT[$name]) ? $name : null,
        };
        renderTelexSetting($url, $csrf, $settings, $name, $name . ' · ' . $description, $text);
    }
    echo '</div></section>';
    echo '<section><h2>Automatic TELEX</h2>';
    settingsCheckbox($url, $csrf, 'automatic_acars', $policy['active'], 'Enable automatic TELEX');
    echo '<div id="automatic-telex-options" class="fleet-options">';
    renderAutomaticTelexOptions($url, $csrf, $settings, $vamsys, $policy);
    echo '</div></section>';
    endSettings();
}

function completeSettingsSave(string $url, ?\Closure $render = null): never
{
    if (wantsJson()) {
        if ($render !== null) {
            ob_start();
            $render();
            respond(['html' => ob_get_clean()]);
        }
        http_response_code(204);
        exit;
    }
    redirect($url);
}

function fleetForSettings(Vamsys $vamsys): ?array
{
    try {
        return $vamsys->aircraft();
    } catch (ApiFailure) {
        return null;
    }
}

function renderAutomaticTelexOptions(string $url, string $csrf, Settings $settings, Vamsys $vamsys, array $policy): void
{
    if (!$policy['active']) {
        return;
    }
    echo '<p>These controls apply to messages initiated by OPS. Pilot requests have their own settings.</p>';
    foreach (Settings::AUTOMATIC_TELEX as $name => $label) {
        renderTelexSetting($url, $csrf, $settings, $name, 'Send ' . $label);
    }
    settingsCheckbox($url, $csrf, 'fleet_filter', $policy['enabled'], 'Send automated TELEX only to selected vAMSYS aircraft');
    echo '<div id="fleet-eligibility">';
    renderFleetOptions($url, $csrf, $vamsys, $policy);
    echo '</div>';
}

function renderFleetOptions(string $url, string $csrf, Vamsys $vamsys, array $policy): void
{
    if (!$policy['enabled']) {
        echo '<p>Automatic messages can go to any aircraft with a matching company callsign, subject to the message rules.</p>';
        return;
    }
    $fleet = fleetForSettings($vamsys);
    $fleetStatus = $vamsys->fleetStatus();
    $loadedAt = $fleetStatus['loaded_at'];
    $retry = $fleetStatus['retry_in'];
    echo '<div class="fleet-eligibility"><h3>Select eligible aircraft</h3>',
        '<p>Use “Activate” to make a registration eligible for automatic messages. With no aircraft selected, automatic messages are paused. Changes save as you make them.</p>',
        '<form method="post" class="fleet-tools" data-save="fragment" data-target="fleet-eligibility"',
        ' data-pending="Refreshing fleet…" data-success="Fleet refreshed." action="', escape($url),
        '"><input type="hidden" name="csrf" value="', escape($csrf),
        '"><input type="hidden" name="setting" value="refresh_fleet">',
        '<button type="submit" aria-label="Refresh fleet" data-cooldown="', $retry, '"',
        $retry > 0 ? ' disabled' : '', '>Refresh fleet</button>',
        '<p class="muted">',
        $loadedAt === null ? 'Fleet has not loaded yet.' : 'Fleet last loaded ' . escape(gmdate('Y-m-d H:i:s', $loadedAt)) . ' UTC',
        '</p></form>';
    if ($fleet === null) {
        echo '<p role="status">The vAMSYS fleet could not be loaded. Existing selections are still in effect.</p>';
    } elseif ($fleet === []) {
        echo '<p>No aircraft found in vAMSYS.</p>';
    } else {
        echo '<div class="table-wrap"><table class="responsive-table" role="table"><thead><tr><th>Registration</th><th>Aircraft</th>',
            '<th>Fleet type</th><th>Activate</th><th>Single-line</th></tr></thead><tbody>';
        foreach ($fleet as $registration => $aircraft) {
            $registration = (string) $registration;
            $preferences = $policy['aircraft'][$registration] ?? [];
            $type = $aircraft['type'];
            if ($aircraft['code'] !== '' && $aircraft['code'] !== $type) {
                $type .= ' (' . $aircraft['code'] . ')';
            }
            echo '<tr><th scope="row">', escape($registration), '</th><td data-label="Aircraft">', escape($aircraft['name']),
                '</td><td data-label="Fleet type">', escape($type), '</td><td data-label="Activate">';
            settingsCheckbox($url, $csrf, 'selected', $preferences['selected'] ?? false,
                "Activate automatic TELEX for {$registration}", $registration);
            echo '</td><td data-label="Single-line">';
            settingsCheckbox($url, $csrf, 'single_line', $preferences['single_line'] ?? false,
                "Use single-line TELEX for {$registration}", $registration);
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</div>';
}

function settingsCheckbox(
    string $url,
    string $csrf,
    string $option,
    bool $checked,
    string $label,
    string $registration = ''
): void {
    $master = $registration === '';
    $target = match ($option) {
        'automatic_acars' => 'automatic-telex-options',
        'fleet_filter' => 'fleet-eligibility',
        default => null,
    };
    echo '<form method="post" class="setting" data-save="', $target === null ? 'inline' : 'fragment', '"',
        $target === null ? '' : ' data-target="' . $target . '"', ' data-pending="', match ($option) {
            'fleet_filter' => 'Updating filter…',
            default => 'Saving…',
        },
        '" action="', escape($url), '"><input type="hidden" name="csrf" value="', escape($csrf),
        '"><input type="hidden" name="setting" value="', escape($option),
        '"><input type="hidden" name="registration" value="', escape($registration), '">';
    if ($master) {
        echo '<label class="filter-toggle">';
    }
    echo '<input type="checkbox" name="enabled" value="1" aria-label="', escape($label), '"',
        $target === null ? '' : ' aria-controls="' . $target . '"',
        $checked ? ' checked' : '', '>';
    if ($master) {
        echo escape($label), '</label>';
    }
    echo '<noscript><button type="submit">Save</button></noscript></form>';
}

umask(0077);
ini_set('display_errors', '0');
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
    require_once dirname(__DIR__) . '/src/Runtime.php';
    loadRuntime('ops');
    $schemaLock = Schema::lock(opsConfig()->databaseDirectory(), false);
    runOps();
} catch (Throwable $error) {
    $reference = bin2hex(random_bytes(6));
    error_log(sprintf('OPS error %s (%s at %s:%d).', $reference, $error::class, basename($error->getFile()), $error->getLine()));
    page(503, 'OPS is temporarily unavailable. Server log reference: ' . $reference . '.');
}
