<?php

declare(strict_types=1);

namespace VaAcars;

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

function runOps(?Http $http = null): never
{
    $config = opsConfig();
    $config->validate();
    if (!$config->enabled('OPS_ENABLED')) {
        page(503, 'The OPS center is disabled.');
    }
    if (!$config->opsReady()) {
        page(503, 'OPS configuration is incomplete. Set ' . implode(', ', $config->opsMissingSettings()) . ' in .env.');
    }
    if (!extension_loaded('curl') || !extension_loaded('sqlite3') || !extension_loaded('sodium')) {
        page(503, 'OPS requires the PHP cURL, SQLite3 and Sodium extensions.');
    }
    if (!WebSecurity::isHttps()) {
        page(403, 'OPS requires HTTPS.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $requestPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $path = basename($requestPath);
    $action = $path === 'settings' ? 'settings' : field($_GET, 'action');
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        page(405, 'This request method is not supported.');
    }

    $http ??= new CurlHttp();
    $callbackPath = parse_url($config->opsRedirectUri(), PHP_URL_PATH) ?: '/';
    $state = field($_GET, 'state');
    $vamsysConsentCallback = $method === 'GET' && $requestPath === $callbackPath
        && str_starts_with($state, VAMSYS_CONSENT_STATE_PREFIX);
    if ($vamsysConsentCallback || strcasecmp($requestPath, Config::VAMSYS_CONNECTION_PATH) === 0) {
        connectVamsys($config, $http, $method, $vamsysConsentCallback);
    }

    $directory = $config->dataDirectory();
    if ($method === 'GET' && $action === 'login') {
        $retry = WebSecurity::retryAfter($directory, 'login', $_SERVER['REMOTE_ADDR'] ?? '');
        if ($retry) {
            header("Retry-After: $retry");
            page(429, 'Too many sign-in requests. Try again in a minute.');
        }
    }
    $operations = static function () use ($http, $config): Vamsys {
        static $operations;
        return $operations ??= new Vamsys($http, opsCache(), $config->get('VAMSYS_CLIENT_ID'),
            $config->get('VAMSYS_CLIENT_SECRET'), $config->operationsScope());
    };
    $access = new OpsAccess($http, $config, $operations);
    [$actor, $csrf] = authorizeOpsRequest($config, $access, $method, $action);
    $cache = opsCache();
    $settings = new Settings($directory);
    if ($method === 'GET' && $action === 'navigation-updates') {
        respond(opsNavigationStatus($config, $settings->pirepsEnabled(), $actor['id']));
    }
    if ($method === 'POST' && field($_POST, 'action') === 'snooze-release') {
        if (!$actor['admin']) {
            page(403, 'Only OPS admins can dismiss update notices.');
        }
        (new ReleaseUpdates($cache))->snooze(opsVersion(), $actor['id'], field($_POST, 'release'));
        redirect(match (field($_POST, 'return_to')) {
            'Settings' => './settings',
            'ACARS' => './acars',
            'PIREPs' => './pireps',
            default => './flights',
        });
    }
    if ($path === 'pireps') {
        if (!$settings->pirepsEnabled()) {
            page(404, 'PIREPs are disabled in OPS.');
        }
        $restricted = $settings->pirepsAdminsOnly() && !$actor['admin'];
        if ($method === 'POST') {
            if ($restricted) {
                page(403, 'Only OPS admins can manage PIREPs.');
            }
            handlePirepReview($operations(), $cache, $actor, $config->pirepReviewEnabled());
        }
        showPireps($operations(), $access->redirectUri, $actor, $csrf, $settings->preferences($actor['id']),
            !$restricted && $config->pirepReviewEnabled(),
            new FlightObservations($cache));
    }
    $log = new OpsLog($directory);
    $routes = $config->routes();
    $stations = array_values(array_unique($routes));
    $enabledNetworks = $config->flightNetworks();
    $showTelex = $enabledNetworks['vatsim'] || $enabledNetworks['ivao'];
    $hoppie = $showTelex ? Hoppie::configured($config, $http, $stations, $cache) : [];
    $activeFlights = new ActiveFlights($cache, $config->liveDataMaxAgeSeconds(), new DeliveryState($directory));
    $snapshotForOps = static fn (): ?array => $activeFlights->snapshot(enabledNetworks: $enabledNetworks, includeBookings: true);
    if ($method === 'GET' && in_array($action, ['flight-info', 'flight-weather'], true)) {
        handleFlightInfoRequest($action, $snapshotForOps(), $log, $routes, $hoppie, $config, $http, $cache,
            $enabledNetworks['vatsim'], $showTelex);
    }
    if ($method === 'GET' && $action === 'active-flights') {
        $size = $settings->preferences($actor['id'])['page_size'];
        respond(['activeFlights' => activeFlightsPanel($snapshotForOps(), $routes, $hoppie, $config, $showTelex, $size, $log)]);
    }
    if ($action === 'settings') {
        fleetSettings($method, $settings, $operations(), $csrf, $access->redirectUri, $actor,
            opsDataOutdated($snapshotForOps(), $hoppie), $config, $http);
    }

    $preferences = $settings->preferences($actor['id']);
    $filters = messageFilters($stations);
    $acarsView = $path === 'acars' || field($_GET, 'view') === 'acars' || field($_GET, 'reply') !== '';
    if ($method === 'GET' && $action === 'message-updates') {
        $snapshot = $snapshotForOps();
        $data = ['dataOutdated' => opsDataOutdated($snapshot, $hoppie), 'checkedUtc' => gmdate('H:i'),
            'flightUpdate' => $snapshot['updated'] ?? 0,
            'pendingPireps' => $settings->pirepsEnabled() && Vamsys::hasPendingPireps($cache, $config->get('VAMSYS_CLIENT_ID'))];
        $flightsView = field($_GET, 'active_flights') === '1';
        if ($flightsView) {
            $data['activeFlights'] = activeFlightsPanel($snapshot, $routes, $hoppie, $config, $showTelex, $preferences['page_size'], $log);
        }
        if (!$showTelex) {
            respond($data);
        }
        $unread = $log->unread($actor['id']);
        $latestMessage = $log->latestMessageId();
        $data['telexWarning'] = TelexLimits::warning($cache);
        $data += ['unread' => $unread['count'], 'latest' => $unread['latest'], 'latestMessage' => $latestMessage, 'notifications' => [
            'systemAlerts' => (bool) $preferences['system_alerts'],
            'quietStart' => $preferences['quiet_start'],
            'quietEnd' => $preferences['quiet_end'],
        ]];
        $messagePage = opsPageNumber('message_page');
        if (!$flightsView && (field($_GET, 'refresh') === '1' || $data['flightUpdate'] !== (int) field($_GET, 'flight_update')
            || ($messagePage === 1 && $latestMessage !== (int) field($_GET, 'after')))) {
            $data['listing'] = messagePage($log, $filters, $actor, $routes, $preferences['page_size'], $messagePage, $snapshot, $hoppie);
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
    if ($method === 'POST') {
        handleMessageAction($log, $actor);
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
        $through = $before = null;
        if (isset($_GET['history_through'], $_GET['history_before_time'], $_GET['history_before_id'])) {
            $positive = ['options' => ['min_range' => 1]];
            $ceiling = filter_var(field($_GET, 'history_through'), FILTER_VALIDATE_INT, $positive);
            $stamp = filter_var(field($_GET, 'history_before_time'), FILTER_VALIDATE_INT, $positive);
            $id = filter_var(field($_GET, 'history_before_id'), FILTER_VALIDATE_INT, $positive);
            if ($ceiling === false || $stamp === false || $id === false || $id > $ceiling) {
                page(422, 'Invalid conversation history position.');
            }
            $through = $ceiling;
            $before = ['stamp' => $stamp, 'id' => $id];
        }
        respond(composerHistory($log, $historyAircraft, $stations, $conversationUrl . '&action=composer-history&ops_flight=' . $historyFlight,
            $preferences['page_size'], $through, $only, $historyFlight, $before));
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
        $config, opsDataOutdated($flights, $hoppie), true, $acarsView, TelexLimits::warning($cache));
}

function handleFlightInfoRequest(
    string $action, ?array $snapshot, OpsLog $log, array $routes, array $hoppie,
    Config $config, Http $http, Cache $cache, bool $vatsimEnabled, bool $showTelex,
): never {
    $key = ActiveFlights::lookupKey(field($_GET, 'aircraft'));
    $messageNetwork = null;
    if (isset($_GET['flight_message'])) {
        $message = $showTelex ? $log->flightMessage((int) field($_GET, 'flight_message')) : null;
        $messageNetwork = $message['network'] ?? null;
        $client = $hoppie[$messageNetwork] ?? null;
        $online = $client === null ? [] : [$client->network() => $client->recentOnline()];
        $key = $message ? (messageFlight($message, $snapshot, $online)['key'] ?? null) : null;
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
        $weather = new Vatsim($http, $cache, enabled: $vatsimEnabled);
        try {
            respond(['report' => $weather->briefingMetar($icao)]);
        } catch (ApiFailure) {
            respond(['report' => null]);
        }
    }
    $ambiguous = isset($snapshot['flights'][$callsign], $snapshot['flights'][$callsign . ':ivao']);
    $recipient = RecipientResolver::address($key, $flight);
    $station = Config::stationForCallsign($recipient, $routes);
    $only = ActiveFlights::hoppieRoute($flight) ?? ($flight === [] ? $messageNetwork : null);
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
    respond(['flightInfo' => renderFlightInfo($callsign, $flight, $sources, $station, $presence['status'] ?? null,
        $snapshot['updated'] ?? time(), $blockedReason === null && $station !== null && $hoppie !== [] && (!$ambiguous || $only !== null)
            && ($liveRoutes !== [] || canOpenFlightTelex($config, $flight, $sources, null)), $key, $linkRoute,
        $showTelex ? $disabledReason : null, $presence['observed_at'] ?? null)]);
}

function handleMessageAction(OpsLog $log, array $actor): void
{
    $formAction = field($_POST, 'action');
    if ($formAction === 'delay') {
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
    if (in_array($formAction, ['read', 'unread'], true)) {
        $id = (int) field($_POST, 'message_id');
        if ($formAction === 'unread') {
            $log->markUnread($actor['id'], $id);
        } else {
            $log->markRead($actor['id'], $id);
        }
        respond(['unread' => $log->unread($actor['id'])['count']]);
    }
    if ($formAction === 'delete_message') {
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
}
