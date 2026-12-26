<?php

declare(strict_types=1);

namespace VaAcars;

function messageFilterQuery(): array
{
    $filters = [];
    foreach (['date_from', 'date_to', 'station', 'callsign', 'type', 'order', 'message_page'] as $name) {
        $value = field($_GET, $name);
        if (in_array($name, ['date_from', 'date_to'], true) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            $value .= $name === 'date_from' ? 'T00:00' : 'T23:59';
        }
        if ($value !== '' && strlen($value) <= 24) {
            $filters[$name] = $value;
        }
    }
    if (field($_GET, 'message_sort') === 'callsign') {
        $filters['message_sort'] = 'callsign';
    }
    $message = trim(field($_GET, 'message'));
    if (preg_match('/^.{3,120}$/usD', $message)) {
        $filters['message'] = $message;
    }
    return $filters;
}

function messageFilters(array $stations): array
{
    $input = messageFilterQuery();
    $filters = ['order' => $input['order'] ?? 'desc', 'sort' => $input['message_sort'] ?? 'time'];
    $station = $input['station'] ?? '';
    $callsign = strtoupper(trim($input['callsign'] ?? ''));
    $type = $input['type'] ?? '';
    if (in_array($station, $stations, true)) {
        $filters['station'] = $station;
    }
    if (preg_match(Hoppie::STATION_PATTERN, $callsign)) {
        $filters['callsign'] = $callsign;
    }
    if (preg_match('/^[a-z]{1,24}$/D', $type)) {
        $filters['type'] = $type;
    }
    if (isset($input['message'])) {
        $filters['message'] = $input['message'];
    }
    foreach (['from', 'to'] as $bound) {
        $timestamp = messageTimeBound($input['date_' . $bound] ?? '', $bound === 'to');
        if ($timestamp !== null) {
            $filters[$bound] = $timestamp;
        }
    }
    return $filters;
}

function messageTimeBound(string $value, bool $isEnd): ?int
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $value)) {
        return null;
    }
    $format = 'Y-m-d\TH:i';
    $date = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('UTC'));
    if ($date === false || $date->format($format) !== $value) {
        return null;
    }
    return $date->getTimestamp() + ($isEnd ? 60 : 0);
}

function opsPageNumber(string $name): int
{
    return (int) (filter_var(field($_GET, $name), FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, 50)],
    ]) ?: 1);
}

function messagePage(OpsLog $log, array $filters, array $actor, array $routes, int $size, int $page, ?array $flights = null,
    array $hoppieNetworks = [Hoppie::VATSIM]): array
{
    $total = $log->countMessages($filters, $actor['id']);
    $lastPage = max(1, (int) ceil($total / $size));
    $page = min($page, $lastPage);
    $rows = $log->latest($filters, $actor['id'], $size, ($page - 1) * $size);
    ob_start();
    renderMessageRows($rows, $routes, $actor['admin'], $flights, $hoppieNetworks, $actor['id']);
    $messages = ob_get_clean();

    $query = messageFilterQuery();
    unset($query['message_page']);
    ob_start();
    if ($total > 0) {
        $url = './acars?' . http_build_query($query) . '#messages-dashboard';
        echo '<form method="get" action="./acars#messages-dashboard" class="message-pages" aria-label="Message pages">';
        foreach ($query as $name => $value) {
            echo '<input type="hidden" name="', escape($name), '" value="', escape($value), '">';
        }
        renderPageSelect($page, $lastPage, 'message_page', $url, 'Message page', showSinglePageSelect: true);
        if ($lastPage > 1) {
            echo '<noscript><button type="submit">Go</button></noscript>';
        }
        echo '</form>';
    }
    return ['rows' => $messages, 'pagination' => ob_get_clean()];
}

function renderPageSelect(
    int $page,
    int $lastPage,
    string $parameter,
    string $url,
    string $label,
    bool $showSinglePageSelect = false,
): void {
    if ($lastPage === 1 && !$showSinglePageSelect) {
        echo '<span>Page 1 of 1</span>';
        return;
    }
    echo '<label class="message-page-select">Page <select name="', escape($parameter), '" data-page-url="', escape($url),
        '" data-current-page="', $page, '" aria-label="', escape($label . ' (' . $page . ' of ' . $lastPage . ')'), '"',
        $lastPage === 1 ? ' disabled' : '', '>';
    for ($number = 1; $number <= $lastPage; $number++) {
        echo '<option value="', $number, '"', $number === $page ? ' selected' : '', '>', $number, '</option>';
    }
    echo '</select> of ', $lastPage, '</label>';
}

function conversationTarget(OpsLog $log, array $routes, ?array $flights, int $messageId, string $aircraft, array $online = []): ?array
{
    $target = $messageId > 0 ? $log->replyTarget($messageId) : null;
    if ($messageId === 0 && !empty($flights['flights'][$aircraft]['vamsys']['no_live_telex'])) {
        return null;
    }
    $callsign = ActiveFlights::callsign($aircraft);
    if ($target === null && ($messageId > 0 || (!isset($flights['flights'][$aircraft]) && !($callsign === $aircraft && isset($online[$callsign]))))) {
        return null;
    }
    $aircraft = $target['aircraft'] ?? RecipientResolver::address($aircraft, $flights['flights'][$aircraft] ?? []);
    $station = Config::stationForCallsign($aircraft, $routes);
    return $station === null ? null : ['station' => $station, 'aircraft' => $aircraft] + array_intersect_key($target ?? [], ['network' => true]);
}

function renderOpsPage(
    OpsLog $log,
    string $csrf,
    string $home,
    array $actor,
    ?array $flights,
    array $routes,
    array $filters,
    array $preferences,
    string $composer,
    array $hoppie,
    Config $config,
    bool $dataOutdated,
    bool $showTelex,
    bool $acarsView,
): never {
    beginPage();
    navigation($home, $csrf, $actor, $dataOutdated, $acarsView ? 'ACARS' : 'Flights', field($_GET, 'sent') === '1' ? 'TELEX sent.' : '');
    $unread = $showTelex ? $log->unread($actor['id']) : ['count' => 0, 'latest' => 0];
    if (!$acarsView) {
        echo '<div id="active-flights" data-active-flights data-refresh-seconds="', (int) $preferences['refresh_seconds'], '"',
            $showTelex ? ' data-acars-alerts data-alerts="' . (int) $preferences['alerts'] . '" data-latest="' . $unread['latest']
                . '" data-unread="' . $unread['count'] . '"' : '', '>',
            activeFlightsPanel($flights, $routes, $hoppie, $config, $showTelex, $preferences['page_size'], $log), '</div>';
    } elseif ($showTelex) {
        renderAcarsTable($log, $csrf, $actor, $flights, $routes, $filters, $preferences, $hoppie, $unread);
    } else {
        echo '<section><h2>ACARS</h2><p>ACARS is unavailable while VATSIM and IVAO are disabled.</p></section>';
    }
    echo '<div id="composer-host">', $composer, '</div>';
    endPage('ops-disabled.js', 'ops-feedback.js', 'ops-telex.js', 'ops.js');
}

function renderAcarsTable(
    OpsLog $log,
    string $csrf,
    array $actor,
    ?array $flights,
    array $routes,
    array $filters,
    array $preferences,
    array $hoppie,
    array $unread,
): void {
    $stations = array_values(array_unique($routes));
    echo '<section id="messages-dashboard" data-csrf="', escape($csrf), '" data-alerts="',
        (int) $preferences['alerts'], '" data-latest="', $unread['latest'], '" data-unread="', $unread['count'],
        '" data-latest-message="', $log->latestMessageId(),
        '" data-refresh-seconds="', $preferences['refresh_seconds'],
        '" data-flight-update="', (int) ($flights['updated'] ?? 0), '"><h2 tabindex="-1">ACARS</h2>',
        '<p class="muted" data-acars-updated>Updated ', gmdate('H:i'), ' UTC</p>',
        '<div class="message-summary" role="status">',
        '<a data-message-notice href="./acars?type=unread#messages-dashboard" hidden></a>',
        '</div><div class="mobile-message-actions">',
        '<button type="button" class="message-filter-toggle" data-message-filter-toggle',
        ' aria-expanded="false" aria-controls="message-filter-row" hidden>Show filters</button>',
        '<a class="button" data-unread-toggle href="./acars?type=unread#messages-dashboard" hidden>Show unread</a></div>';
    $listing = messagePage($log, $filters, $actor, $routes, $preferences['page_size'], opsPageNumber('message_page'), $flights, array_keys($hoppie));
    $order = ($filters['order'] ?? '') === 'asc' ? 'asc' : 'desc';
    $sort = ($filters['sort'] ?? '') === 'callsign' ? 'callsign' : 'time';
    echo '<form method="get" data-message-filters action="./acars">',
        '<input type="hidden" name="order" value="', $order, '">',
        '<input type="hidden" name="message_sort" value="', $sort, '">',
        '<div class="table-wrap"><table class="responsive-table messages" role="table"><thead>';
    renderMessageFilters($stations, $log->types());
    echo '<tr class="mobile-sort-label" aria-hidden="true"><td colspan="5">Sort by</td></tr>';
    renderMessageHeadings(true, $order, $sort);
    echo '</thead><tbody id="message-rows" data-messages>', $listing['rows'], '</tbody></table></div></form>',
        '<div data-pagination>', $listing['pagination'], '</div></section>';
}

function opsDataOutdated(?array $snapshot, array $hoppie): bool
{
    if ($snapshot === null || in_array(false, $snapshot['sources'], true)) {
        return true;
    }
    foreach ($hoppie as $client) {
        if (!$client->presenceIsFresh()) {
            return true;
        }
    }
    return false;
}

function hoppieOnline(array $clients): array
{
    $online = [];
    foreach ($clients as $client) {
        $online += $client->recentOnline();
    }
    return $online;
}

/** @return array<string, ?string> A null reason means this route can send. */
function hoppieOptions(array $clients, string $station, string $callsign, ?string $only = null): array
{
    $options = [];
    $eligible = Hoppie::forRoute($clients, $only);
    foreach (Hoppie::LOGON_SETTINGS as $network => $setting) {
        $client = $clients[$network] ?? null;
        $options[$network] = match (true) {
            $client === null => "Set {$setting} in .env to enable this route.",
            !isset($eligible[$network]) => 'This conversation uses the other Hoppie route.',
            default => $client->pauseReason() ?? Hoppie::presenceMessage($client->cachedPresence($station, $callsign), $station, $callsign),
        };
    }
    return $options;
}

function hoppiePresence(array $clients, string $station, string $callsign, ?string $only = null): ?string
{
    $statuses = [];
    foreach (Hoppie::forRoute($clients, $only) as $client) {
        $statuses[] = $client->cachedPresence($station, $callsign);
    }
    return match (true) {
        in_array('online', $statuses, true) => 'online',
        $statuses === [] || in_array(null, $statuses, true) => null,
        in_array('offline', $statuses, true) => 'offline',
        default => 'station_offline',
    };
}

function composerLink(array $target, string $label): void
{
    $reply = isset($target['reply']);
    $query = http_build_query([...($reply ? messageFilterQuery() : flightListQuery()), ...$target]);
    echo '<a data-composer class="button" href="', $reply ? './acars?' : './flights?', escape($query), '">', escape($label), '</a>';
}

function opsSayRecipient(Config $config, array $flight): ?array
{
    $recipient = SayIntentions::OPS_TELEX_ENABLED ? ($flight['sayintentions']['recipient'] ?? null) : null;
    return $recipient !== null && $config->flightNetworks()['sayintentions']
        && $config->get('SAYINTENTIONS_DEVELOPER_KEY') !== '' && isset($config->sayIntentionsRecipients()[$recipient['account']])
        ? $recipient : null;
}

function flightTelexBlockedReason(array $flight): ?string
{
    if (empty($flight['vamsys']['no_live_telex'])) {
        return null;
    }
    return ($flight['vamsys']['phase'] ?? '') === 'Scheduled'
        ? 'TELEX is unavailable until this flight starts.'
        : "Waiting to confirm the new flight's live callsign.";
}

function canOpenFlightTelex(Config $config, array $flight, array $sources, ?string $presence): bool
{
    return $presence === 'online'
        || (!empty($sources['sayintentions']) && opsSayRecipient($config, $flight) !== null);
}

function flightNetworks(array $flight, array $sources, ?string $presence, bool $showHoppie = true,
    bool $combineAtcNetworks = true): array
{
    $atcSources = array_intersect_key(['vatsim' => 'VATSIM', 'ivao' => 'IVAO'], $sources);
    $bookedNetwork = strtolower($flight['vamsys']['network'] ?? '');
    $atcNetwork = match (true) {
        $combineAtcNetworks && count($atcSources) === 1 => array_key_first($atcSources),
        !empty($sources['vatsim']) && isset($flight['vatsim']) => 'vatsim',
        !empty($sources['ivao']) && isset($flight['ivao']) => 'ivao',
        in_array($bookedNetwork, ['vatsim', 'ivao'], true) => $bookedNetwork,
        isset($flight['vatsim']) => 'vatsim',
        isset($flight['ivao']) => 'ivao',
        default => null,
    };
    $dual = $combineAtcNetworks && count($atcSources) === 2;
    $noPlan = $atcNetwork !== null && !empty($sources[$atcNetwork])
        && ($flight[$atcNetwork]['has_flight_plan'] ?? null) === false;
    $planHint = $noPlan ? ' – No flight plan available' : '';
    $tooltip = [];
    if ($dual) {
        foreach ($atcSources as $source => $name) {
            $state = !$sources[$source] ? 'Unknown' : (isset($flight[$source]) ? 'Online' : 'Offline');
            $tooltip[] = $name . ': ' . $state . ($source === $atcNetwork ? $planHint : '');
        }
    }
    $networks = [];
    foreach (['vamsys' => 'vAMSYS', 'vatsim' => 'VATSIM', 'ivao' => 'IVAO', 'vatsim-ivao' => 'VATSIM/IVAO',
        'hoppie' => 'Hoppie', 'sayintentions' => 'SI'] as $key => $label) {
        if ($key === 'vatsim-ivao') {
            if ($dual && !isset($atcSources[$atcNetwork ?? ''])) {
                $networks[$key] = ['label' => $label, 'status' => $sources['vatsim'] && $sources['ivao'] ? 'Offline' : 'Unknown',
                    'tooltip' => implode(' · ', $tooltip)];
            }
            continue;
        }
        $otherAtcNetwork = in_array($key, ['vatsim', 'ivao'], true) && $key !== $atcNetwork;
        if ($combineAtcNetworks && $otherAtcNetwork) {
            continue;
        }
        if ($key === 'hoppie') {
            if (!$showHoppie) {
                continue;
            }
            $status = match ($presence) {
                'online' => 'Online',
                'offline' => 'Offline',
                default => 'Unknown',
            };
        } elseif (array_key_exists($key, $sources)) {
            if ($key === 'vamsys' && !empty($flight[$key]['booking_only'])) {
                $networks[$key] = ['label' => $label, 'status' => 'Unknown',
                    'tooltip' => ($flight[$key]['phase'] ?? '') === 'Arrived' ? 'Flight is pending completion via Pegasus.'
                        : 'Flight is waiting for flight tracking via Pegasus.'];
                continue;
            }
            $status = !$sources[$key] ? 'Unknown'
                : (isset($flight[$key]) && empty($flight[$key]['booking_only']) && !$otherAtcNetwork ? 'Online' : 'Offline');
        } else {
            continue;
        }
        $networks[$key] = ['label' => $label, 'status' => $status];
        if ($dual && isset($atcSources[$key])) {
            $networks[$key] = ['label' => 'VATSIM/IVAO', 'status' => $status, 'tooltip' => implode(' · ', $tooltip),
                'active' => $status === 'Online' ? $key : null];
        }
        if ($key === $atcNetwork && $status === 'Online' && $noPlan) {
            $networks[$key]['noPlan'] = true;
            $networks[$key]['tooltip'] ??= $label . ': Online' . $planHint;
        }
        if ($status === 'Online' && !empty($flight[$key]['provisional'])) {
            $reason = $key === 'sayintentions' && !isset($flight[$key]['arrival'])
                ? 'SI has not reported a destination. Showing the booked destination.'
                : 'Waiting for flight confirmation.';
            $networks[$key]['provisional'] = true;
            $networks[$key]['tooltip'] = ($networks[$key]['tooltip'] ?? $label . ': Online')
                . ' – Provisional match. ' . $reason;
        }
    }
    return $networks;
}

function renderFlightNetwork(string $label, string $status, ?string $tooltip = null, ?string $active = null, bool $noPlan = false, bool $provisional = false): void
{
    $question = $noPlan || $provisional;
    $icon = match ($question ? 'Unconfirmed' : $status) {
        'Online' => '<path d="m4.7 8 2.2 2.2 4.4-4.4"/>',
        'Offline' => '<path d="m5.6 5.6 4.8 4.8m0-4.8-4.8 4.8"/>',
        default => '<path d="M6.3 6.3a1.7 1.7 0 1 1 2.6 1.4c-.6.4-.9.7-.9 1.4m0 1.9v.1"/>',
    };
    echo '<span class="flight-network" data-state="', strtolower($status), '" title="', escape($tooltip ?? ($label . ': ' . $status)), '">';
    if ($label === 'VATSIM/IVAO') {
        echo '<span class="flight-network-pair"><span', $active === 'vatsim' ? ' class="is-active"' : '', '>VATSIM</span>/',
            '<span', $active === 'ivao' ? ' class="is-active"' : '', '>IVAO</span></span>';
    } else {
        echo escape($label);
    }
    echo '<svg', $noPlan ? ' class="missing-plan"' : ($provisional ? ' class="provisional-match"' : ''), ' viewBox="0 0 16 16" role="img" aria-label="',
        escape($question ? ($tooltip ?? $status) : $status),
        '" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round" stroke-linejoin="round">',
        '<circle cx="8" cy="8" r="7"/>', $icon, '</svg></span>';
}

/** @return array{string, ?string} Pilot label and optional profile URL */
function activeFlightPilot(array $flight, array $sources, string $callsign): array
{
    $live = array_intersect_key($flight, array_filter($sources));
    if (isset($live['vamsys'])) {
        $username = $live['vamsys']['username'] ?? '';
        $label = ($live['vamsys']['name'] ?? '') ?: ($username ?: '—');
        $url = preg_match('/^(?![0-9]+$)[A-Z0-9_-]{1,32}$/iD', $username)
            ? 'https://vamsys.io/orwell/pilots/pilots/' . rawurlencode($username) : null;
        return [$label, $url];
    }
    if (isset($live['vatsim'])) {
        $cid = (int) ($live['vatsim']['cid'] ?? 0);
        $name = trim($live['vatsim']['name'] ?? '');
        $pilot = $cid > 0 ? (string) $cid : $callsign;
        $label = $name !== '' && !preg_match('/^\d+$/D', $name) ? $name : $pilot;
        return [$label, 'https://vatsim-radar.com/?pilot=' . rawurlencode($pilot)];
    }
    if (isset($live['ivao'])) {
        return [($live['sayintentions']['name'] ?? '') ?: $callsign, Ivao::trackingUrl($callsign)];
    }
    return [($live['sayintentions']['name'] ?? '') ?: '—', null];
}

function activeFlightSortColumns(): array
{
    return ['callsign' => 'Callsign', 'pilot' => 'Pilot', 'origin' => 'Origin', 'destination' => 'Destination',
        'status' => 'Status'];
}

function activeFlightSort(): array
{
    $column = field($_GET, 'flight_sort');
    if (!isset(activeFlightSortColumns()[$column])) {
        return ['status', 'asc'];
    }
    return [$column, field($_GET, 'flight_order') === 'desc' ? 'desc' : 'asc'];
}

function flightListQuery(): array
{
    [$sort, $order] = activeFlightSort();
    $page = opsPageNumber('flight_page');
    return array_filter([
        'flight_sort' => $sort === 'status' && $order === 'asc' ? null : $sort,
        'flight_order' => $order === 'asc' ? null : $order,
        'flight_view' => in_array(field($_GET, 'flight_view'), ['scheduled', 'airborne', 'tight', 'watch'], true) ? $_GET['flight_view'] : null,
        'flight_page' => $page > 1 ? $page : null,
    ], static fn (mixed $value): bool => $value !== null);
}

function flightWatchDelay(array $leg, ?array $timing): ?int
{
    $label = $timing['label'] ?? '';
    if (!in_array($label, ['ETA', 'OBT', 'TSAT', 'ATD'], true) || !empty($leg['landed']) || !empty($leg['no_live_telex'])) {
        return null;
    }
    $scheduled = $leg[$label === 'ETA' ? 'sta' : 'std'] ?? (!empty($leg['booking_only']) ? ($leg['eobt'] ?? null) : null);
    $minutes = FlightPhase::scheduleDifference($scheduled, $timing['value'] ?? null);
    return $minutes > 15 ? $minutes : null;
}

function activeFlightRows(array $snapshot, string $column, string $order): array
{
    $rows = [];
    foreach ($snapshot['flights'] as $flightKey => $flight) {
        $callsign = ActiveFlights::callsign($flightKey);
        $model = Flight::fresh($flight, $snapshot['sources']);
        [$pilot, $profile] = activeFlightPilot($flight, $snapshot['sources'], $callsign);
        $leg = $model->booking;
        $timing = $model->timing();
        $rows[] = [
            'flightKey' => $flightKey, 'flight' => $flight, 'callsign' => $callsign, 'pilot' => $pilot, 'profile' => $profile,
            'origin' => $model->departure, 'destination' => $model->arrival, 'designator' => $model->designator(),
            'actual' => $leg['phase'] ?? null, 'estimated' => $model->estimatedPhase,
            'phaseSource' => isset($model->atc['sample']['phase']) ? (isset($model->row['vatsim']) ? 'VATSIM' : 'IVAO') : 'SayIntentions',
            'timing' => $timing,
            'delay' => flightWatchDelay($leg, $timing),
            'firstConnection' => ($timing['label'] ?? '') === 'ETA' ? ($leg['connections']['options'][0] ?? null) : null,
        ];
    }
    usort($rows, static function (array $left, array $right) use ($column, $order): int {
        if ($column === 'status') {
            $result = FlightPhase::compareOrder($left['actual'] ?? $left['estimated'], $left['timing']['value'] ?? null,
                $right['actual'] ?? $right['estimated'], $right['timing']['value'] ?? null, $order === 'desc');
        } else {
            $a = $left[$column];
            $b = $right[$column];
            $aMissing = $a === null || $a === '' || $a === '—';
            $bMissing = $b === null || $b === '' || $b === '—';
            $result = ($aMissing || $bMissing) ? $aMissing <=> $bMissing
                : ($order === 'desc' ? strnatcasecmp($b, $a) : strnatcasecmp($a, $b));
        }
        return $result ?: strnatcasecmp($left['callsign'], $right['callsign']) ?: strcmp($left['flightKey'], $right['flightKey']);
    });
    return $rows;
}

function mobileSortLabel(string $field): string
{
    return match ($field) {
        'callsign' => 'C/S', 'pilot' => 'PIC', 'origin' => 'DEP',
        'destination' => 'ARR', 'time' => 'UTC', 'status' => 'STS',
    };
}

function renderSortArrows(): void
{
    echo '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5"',
        ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">',
        '<path class="sort-arrow-up" d="M5 12V4m-2 2 2-2 2 2"/>',
        '<path class="sort-arrow-down" d="M11 4v8m-2-2 2 2 2-2"/></svg>';
}

function renderActiveFlightSortLink(string $field, string $label, string $column, string $order, array $query, bool $mobile = false): void
{
    $selected = $field === $column;
    $next = $selected && $order === 'asc' ? 'desc' : 'asc';
    $direction = $next === 'asc' ? 'ascending' : 'descending';
    $url = './flights?' . http_build_query([...$query, 'flight_sort' => $field, 'flight_order' => $next]) . '#active-flights';
    echo '<a class="message-header-icon flight-sort-icon" href="', escape($url), '" data-flight-sort-link="', escape($field),
        '" data-sort-direction="', $selected ? $order : '', '" aria-label="Sort flights by ', escape($label), ', ', $direction,
        '" title="Sort by ', escape($label), ', ', $direction, '">';
    if ($mobile) {
        echo mobileSortLabel($field);
    }
    renderSortArrows();
    echo '</a>';
}

function renderActiveFlightSortHeading(string $field, string $label, string $column, string $order, array $query): void
{
    echo '<th scope="col"', $field === $column ? ' aria-sort="' . ($order === 'asc' ? 'ascending' : 'descending') . '"' : '',
        '><div class="message-heading-tools">', escape($label);
    renderActiveFlightSortLink($field, $label, $column, $order, $query);
    echo '</div></th>';
}

function renderMobileFlightSort(string $column, string $order, array $query): void
{
    echo '<div class="flight-sort-mobile" role="group" aria-label="Sort active flights"><strong class="mobile-sort-label">Sort by</strong>';
    foreach (activeFlightSortColumns() as $field => $label) {
        renderActiveFlightSortLink($field, $label, $column, $order, $query, mobile: true);
    }
    echo '</div>';
}

function activeFlightsPanel(
    ?array $snapshot,
    array $routes,
    array $hoppie,
    Config $config,
    bool $showTelex,
    int $pageSize = Settings::DEFAULT_PAGE_SIZE,
    ?OpsLog $log = null,
): string
{
    // Use the same track as FLT INFO for badges only. Keep the list and dispatch filters intact.
    $networkRows = $snapshot['flights'] ?? [];
    $snapshot = ActiveFlights::forFlightList($snapshot);
    $flights = $snapshot['flights'] ?? [];
    $listedCallsigns = array_fill_keys(array_map(ActiveFlights::callsign(...), array_keys($flights)), true);
    foreach ($flights as $row) {
        if (isset($row['vamsys']['hoppie_callsign'])) {
            $listedCallsigns[$row['vamsys']['hoppie_callsign']] = true;
        }
    }
    foreach (hoppieOnline($hoppie) as $callsign => $station) {
        if (!isset($listedCallsigns[$callsign], $snapshot['hidden_planless_callsigns'][$callsign])
            && !isset($listedCallsigns[$callsign]) && !isset($snapshot['hidden_planless_callsigns'][$callsign])
            && Config::stationForCallsign((string) $callsign, $routes) === $station) {
            $flights[$callsign] ??= [];
        }
    }
    if ($snapshot !== null || $flights !== []) {
        $snapshot ??= ['sources' => [], 'updated' => time()];
        $snapshot['flights'] = $flights;
        $snapshot['networkRows'] = $networkRows;
    }
    ob_start();
    renderActiveFlights($snapshot, $routes, $hoppie, $config, $showTelex, $pageSize, $log);
    return ob_get_clean();
}

function renderActiveFlights(
    ?array $snapshot,
    array $routes,
    array $hoppie,
    Config $config,
    bool $showTelex,
    int $pageSize = Settings::DEFAULT_PAGE_SIZE,
    ?OpsLog $log = null,
): void {
    echo '<section><h2 tabindex="-1">Company flights</h2>';
    if ($snapshot === null) {
        echo '<p>No recent flight data. Check that the worker is running.</p></section>';
        return;
    }
    $sources = array_intersect_key(['vamsys' => 'vAMSYS', 'vatsim' => 'VATSIM', 'ivao' => 'IVAO', 'hoppie' => 'Hoppie', 'sayintentions' => 'SI'],
        $snapshot['sources'] + ['hoppie' => true]);
    echo '<p class="muted">Updated ', escape(gmdate('H:i', $snapshot['updated'])), ' UTC</p>';
    foreach ($sources as $key => $label) {
        if (!($snapshot['sources'][$key] ?? true)) {
            echo '<p role="status">', escape($label), ' data is unavailable.</p>';
        }
    }
    [$column, $order] = activeFlightSort();
    $query = flightListQuery();
    unset($query['flight_page']);
    $view = $query['flight_view'] ?? 'all';
    $labels = ['all' => 'All flights', 'watch' => 'Flight Watch', 'scheduled' => 'Scheduled', 'airborne' => 'Airborne', 'tight' => 'Tight CONX'];
    $counts = array_fill_keys(array_keys($labels), 0);
    $rows = [];
    foreach (activeFlightRows($snapshot, $column, $order) as $row) {
        $matches = [
            'all' => true,
            'scheduled' => !empty($snapshot['sources']['vamsys']) && $row['actual'] === 'Scheduled',
            'airborne' => in_array($row['timing']['label'] ?? '', ['ETA', 'ELDT'], true),
            'tight' => !empty($row['firstConnection']['tight']),
            'watch' => $row['delay'] !== null || !empty($row['flight']['vamsys']['callsign_conflict']) || !empty($row['firstConnection']['tight']),
        ];
        foreach (array_keys(array_filter($matches)) as $key) {
            $counts[$key]++;
        }
        if ($matches[$view]) {
            $rows[] = $row;
        }
    }
    $icons = [
        'all' => 'M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z',
        'watch' => 'M2 12h5l3-9 4 18 3-9h5',
        'scheduled' => 'M4 5h16v16H4z M8 3v4m8-4v4M4 10h16M8 15h2m4 0h2',
        'airborne' => 'M3 20h18M3 12l4 1 4-2-5-6 3-1 7 5 4-1q4 1 0 3L5 17z',
        'tight' => 'M3 7h17l-4-4m4 4-4 4M21 17H4l4 4m-4-4 4-4',
        'delays' => 'M5 19 19 5M6 5h13v13',
    ];
    if ($showTelex && $log !== null) {
        $labels['delays'] = 'Open delays';
        $counts['delays'] = $log->countMessages(['type' => 'delays']);
    }
    echo '<nav class="flight-views" aria-label="Flight overview">';
    foreach ($labels as $key => $label) {
        $params = http_build_query([...$query, 'flight_view' => $key === 'all' ? null : $key]);
        $url = $key === 'delays' ? './acars?type=delays#messages-dashboard'
            : './flights' . ($params === '' ? '' : '?' . $params) . '#active-flights';
        $alert = $counts[$key] > 0 && in_array($key, ['watch', 'tight', 'delays'], true);
        echo '<a href="', escape($url), '"', $key === 'delays' ? '' : ' data-flight-view="' . $key . '"',
            $alert ? ' class="needs-attention"' : '', $key === $view ? ' aria-current="page"' : '', '>',
            '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"',
            ' stroke-linejoin="round" aria-hidden="true"><path d="', $icons[$key], '"/></svg>',
            $label, ' <strong>', $counts[$key], '</strong></a>';
    }
    echo '</nav>';
    if ($view === 'watch') {
        echo '<p class="muted">Flights over 15 minutes behind schedule (arrival or departure) or with a tight onward connection.</p>';
    }
    if (!$rows) {
        echo $view === 'all' ? '<p>No active company flights in the available sources.</p>' : '<p>No flights match this view.</p>';
        echo '</section>';
        return;
    }
    $lastPage = (int) ceil(count($rows) / $pageSize);
    $page = min(opsPageNumber('flight_page'), $lastPage);
    $rows = array_slice($rows, ($page - 1) * $pageSize, $pageSize);
    renderMobileFlightSort($column, $order, $query);
    echo '<div class="table-wrap"><table class="responsive-table" role="table"><thead><tr>';
    foreach (activeFlightSortColumns() as $field => $label) {
        if ($field === 'status') {
            echo '<th scope="col">A/C</th><th scope="col">Time</th>';
        }
        renderActiveFlightSortHeading($field, $label, $column, $order, $query);
    }
    echo '<th scope="col">Networks</th><th scope="col" class="actions-heading">Actions</th></tr></thead><tbody>';
    foreach ($rows as $row) {
        ['flightKey' => $flightKey, 'flight' => $flight, 'callsign' => $callsign, 'origin' => $dep, 'destination' => $arr,
            'pilot' => $pilot, 'profile' => $profile, 'actual' => $actual, 'estimated' => $estimated, 'phaseSource' => $phaseSource,
            'timing' => $timing] = $row;
        $ambiguous = isset($snapshot['flights'][$callsign], $snapshot['flights'][$callsign . ':ivao']);
        $aircraft = $row['designator'] ?? '—';
        $recipient = RecipientResolver::address($flightKey, $flight);
        $station = Config::stationForCallsign($recipient, $routes);
        $only = ActiveFlights::hoppieRoute($flight);
        $blockedReason = flightTelexBlockedReason($flight);
        $presence = $station === null || $blockedReason !== null || ($ambiguous && $only === null)
            ? null : hoppiePresence($hoppie, $station, $recipient, $only);
        $bookedCallsign = $flight['vamsys']['callsign'] ?? $callsign;
        echo '<tr><th scope="row">';
        if ($bookedCallsign !== $callsign) {
            echo '<span title="', escape($callsign . ' is the live callsign. ' . $bookedCallsign . ' is the callsign booked in vAMSYS.'),
                '">', escape($callsign), ' <small class="muted flight-booked-callsign">(', escape($bookedCallsign), ')</small></span>';
        } else {
            echo escape($callsign);
        }
        if (isset($flight['vamsys']['crew'])) {
            echo ' <span title="Shared cockpit" aria-label="Shared cockpit">👥</span>';
        }
        echo '</th><td data-label="Pilot">';
        if (isset($flight['vamsys']['crew'])) {
            echo crewLinks($flight['vamsys']);
        } elseif ($profile !== null) {
            echo '<a target="_blank" rel="noopener noreferrer" href="', escape($profile), '">', escape($pilot), '</a>';
        } else {
            echo escape($pilot);
        }
        echo '</td><td data-label="Origin">', escape($dep ?? '—'), '</td><td data-label="Dest."><span>', flightDestination($flight['vamsys'] ?? [], $arr ?? '—'), '</span>',
            '</td><td data-label="A/C">', escape($aircraft), '</td>';
        echo '<td data-label="Time">', $timing === null || $timing['value'] === '—' ? '—'
            : '<span class="message-token" title="' . escape($timing['description']) . '"><small class="muted">'
                . escape($timing['label']) . '</small> ' . escape($timing['value'])
                . ($row['delay'] === null ? '' : ' <small class="watch-delay">(+' . $row['delay'] . ')</small>') . '</span>';
        if (isset($timing['forecast']) && !in_array($timing['label'], ['ETA', 'ELDT'], true)) {
            echo '<br><span class="message-token" title="Estimated time of arrival (ETA). Based on ', escape($timing['forecast']['basis']),
                '"><small class="muted">ETA</small> ', escape($timing['forecast']['value']), '</span>';
        }
        echo '</td>';
        echo '<td data-label="Status">';
        if ($actual === null && $estimated !== null) {
            echo '<small class="muted" title="Estimated from ', $phaseSource, ' telemetry">EST</small> ';
        }
        echo escape($actual ?? $estimated ?? '—');
        if (!empty($flight['vamsys']['callsign_conflict'])) {
            echo ' <small class="watch-delay">Check C/S</small>';
        }
        if (!empty($row['firstConnection']['tight'])) {
            echo ' <small class="tight-conx">CONX ', (int) $row['firstConnection']['minutes'], ' min</small>';
        }
        echo '</td>';
        echo '<td data-label="Networks"><div class="flight-networks">';
        $networkRow = isset($flight['vamsys']) ? ($snapshot['networkRows'][$flightKey] ?? $flight) : $flight;
        foreach (flightNetworks($networkRow, $snapshot['sources'], $presence, $showTelex && $blockedReason === null) as $network) {
            renderFlightNetwork(...$network);
        }
        echo '</div></td><td class="flight-action" data-label="Actions"><div class="flight-actions">',
            '<button type="button" aria-haspopup="dialog" data-flight-info="', escape($flightKey), '">FLT INFO</button>';
        if (!$showTelex) {
            echo '</div></td></tr>';
            continue;
        }
        $options = $station === null || $blockedReason !== null ? [] : hoppieOptions($hoppie, $station, $recipient, $only);
        if ($blockedReason === null && $hoppie !== [] && (!$ambiguous || $only !== null) && $station !== null
            && (in_array(null, $options, true) || canOpenFlightTelex($config, $flight, $snapshot['sources'], null))) {
            composerLink(['aircraft' => $flightKey], 'TELEX');
        } else {
            $reason = $blockedReason ?? match (true) {
                $hoppie === [] => Hoppie::MISSING_LOGON,
                $ambiguous && $only === null => 'This callsign matches multiple flights.',
                $station === null => 'No company ground station is configured for this callsign.',
                default => $options[$only ?? array_key_first($hoppie)]
                    ?? Hoppie::presenceMessage($presence, $station, $callsign) ?? 'TELEX is unavailable.',
            };
            echo '<button type="button" disabled title="', escape($reason), '" data-disabled-reason="', escape($reason), '">TELEX</button>';
        }
        echo '</div></td></tr>';
    }
    echo '</tbody></table></div><form method="get" action="./flights#active-flights" class="message-pages" aria-label="Flight pages">';
    foreach ($query as $name => $value) {
        echo '<input type="hidden" name="', escape($name), '" value="', escape($value), '">';
    }
    renderPageSelect($page, $lastPage, 'flight_page', './flights?' . http_build_query($query) . '#active-flights',
        'Flight page', showSinglePageSelect: true);
    if ($lastPage > 1) {
        echo '<noscript><button type="submit">Go</button></noscript>';
    }
    echo '</form></section>';
}

function renderMessageFilters(array $stations, array $types): void
{
    $values = messageFilterQuery();
    echo '<tr id="message-filter-row" class="message-filter-row"><td><div class="message-filter-controls">';
    renderMessageFilter('date_from', 'From (UTC)', $values, 'type="datetime-local"');
    renderMessageFilter('date_to', 'To (UTC)', $values, 'type="datetime-local"');
    echo '</div></td><td><div class="message-filter-controls">';
    renderMessageFilter('station', 'Station', $values, options: ['' => 'All stations', ...array_combine($stations, $stations)]);
    renderMessageFilter('callsign', 'Callsign', $values, 'maxlength="16" spellcheck="false"');
    echo '</div></td><td><div class="message-filter-controls">';
    renderMessageFilter('type', 'Type', $values, options: ['' => 'All types', 'unread' => 'Unread messages', 'delays' => 'Open delays', ...array_combine($types, array_map('strtoupper', $types))]);
    echo '</div></td><td><div class="message-filter-controls">';
    renderMessageFilter('message', 'Search messages', $values, 'maxlength="120" placeholder="At least 3 characters" autocomplete="off"');
    echo '</div></td><td class="message-filter-actions"><a class="filter-icon" data-clear-filters href="./acars#messages-dashboard"',
        ' aria-label="Clear filters" title="Clear filters">',
        '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"',
        ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">',
        '<path d="M4 5v5h5M4.5 10a8 8 0 1 1 1 7"/></svg></a></td></tr>';
}

function renderMessageFilter(string $name, string $label, array $values, string $attributes = '', ?array $options = null): void
{
    $id = 'filter-' . $name;
    $value = $values[$name] ?? '';
    echo '<div><label for="', $id, '">', escape($label), '</label><div class="filter-input',
        str_starts_with($name, 'date_') ? ' temporal-field' : '', '">';
    if ($options === null) {
        echo '<input id="', $id, '" name="', $name, '" value="', escape($value), '" ', $attributes, '>';
    } else {
        echo '<select id="', $id, '" name="', $name, '">';
        renderOptions($options, $value);
        echo '</select>';
    }
    $clear = escape('Clear ' . $label);
    echo '<button type="button" class="filter-icon" data-clear-filter="', $name,
        '" aria-label="', $clear, '" title="', $clear, '"', $value === '' ? ' hidden' : '',
        '><span aria-hidden="true">×</span></button></div></div>';
}

function renderOptions(array $options, string $selected): void
{
    foreach ($options as $value => $label) {
        echo '<option value="', escape($value), '"', (string) $value === $selected ? ' selected' : '',
            '>', escape($label), '</option>';
    }
}

function renderMessageSortHeading(string $field, string $label, string $sort, string $order): void
{
    $selected = $sort === $field;
    $next = $selected ? ($order === 'asc' ? 'desc' : 'asc') : ($field === 'time' ? 'desc' : 'asc');
    $hint = 'Sort messages by ' . $label . ', ' . ($next === 'asc' ? 'ascending' : 'descending');
    echo '<th scope="col" data-message-sort-heading="', $field, '"',
        $selected ? ' aria-sort="' . ($order === 'asc' ? 'ascending' : 'descending') . '"' : '',
        '><div class="message-heading-tools"><span class="message-sort-full">',
        $field === 'callsign' ? 'Station ↔ ' : '', escape($label),
        '</span><button type="button" class="message-header-icon" data-message-sort="', $field,
        '" data-sort-label="', escape($label), '" data-sort-direction="', $selected ? $order : '',
        '" aria-label="', escape($hint), '" title="', escape($hint), '">';
    echo '<span class="message-sort-short">', mobileSortLabel($field), '</span>';
    renderSortArrows();
    echo '</button></div></th>';
}

function renderMessageHeadings(bool $actions, ?string $order = null, string $sort = 'time'): void
{
    echo '<tr class="message-column-headings">';
    if ($order === null) {
        echo '<th>Time</th><th>Station ↔ Callsign</th>';
    } else {
        renderMessageSortHeading('time', 'Time', $sort, $order);
        renderMessageSortHeading('callsign', 'Callsign', $sort, $order);
    }
    echo '<th>Status</th>';
    if ($actions) {
        echo '<th data-message-heading><div class="message-heading-tools"><span class="message-heading-label">Message</span>',
            '<button type="button" class="message-header-icon" data-expand-all aria-controls="message-rows"',
            ' aria-expanded="false" aria-label="Expand all messages" title="Expand all messages" hidden>',
            '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5"',
            ' stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M3 8h10"/>',
            '<path class="expand-vertical" d="M8 3v10"/></svg></button></div></th><th scope="col" class="actions-heading">Actions</th>';
    } else {
        echo '<th>Message</th>';
    }
    echo '</tr>';
}

function renderMessages(array $messages): void
{
    echo '<div class="table-wrap"><table class="responsive-table messages" role="table"><thead>';
    renderMessageHeadings(false);
    echo '</thead><tbody>';
    renderMessageRows($messages);
    echo '</tbody></table></div>';
}

function composerHistory(
    OpsLog $log,
    string $aircraft,
    array $stations,
    string $url,
    int $size,
    int $page = 1,
    ?int $through = null,
    ?string $network = null,
): string {
    $through ??= $log->latestMessageId();
    $total = $log->countHistory($aircraft, $stations, $through, $network);
    $lastPage = max(1, (int) ceil($total / $size));
    $page = min($page, $lastPage);
    $rows = $log->history($aircraft, $stations, $size, ($page - 1) * $size, $through, $network);
    ob_start();
    renderMessages($rows);
    if ($total > 0) {
        echo '<nav class="message-pages" aria-label="Conversation pages">';
        renderPageSelect($page, $lastPage, 'history_page', $url . '&' . http_build_query(['history_through' => $through]),
            'Conversation page');
        echo '</nav>';
    }
    return ob_get_clean();
}

function compactTelexPreview(string $message): ?string
{
    if (preg_match(
        '~\A((?:(?:TELEX|ARRINFO|DEPINFO|FLTINFO|SYSINFO|SLOTINFO|METAR) FROM |COMPANY MSG FROM(?: |\r?\n))[A-Z0-9][A-Z0-9_-]{0,15})(\r?\n)\2(.*)\2\2END\z~s',
        $message,
        $parts
    )) {
        return implode($parts[2], [$parts[1], $parts[3], 'END']);
    }
    return null;
}

function messageFlight(array $message, ?array $snapshot): ?array
{
    $callsign = $message['aircraft'];
    $network = $message['network'] ?? null;
    $route = in_array($network, [Hoppie::VATSIM, Hoppie::IVAO], true) ? $network : null;
    $matches = [];
    foreach ($snapshot['flights'] ?? [] as $key => $candidate) {
        if (ActiveFlights::callsign($key) !== $callsign && ($candidate['vamsys']['hoppie_callsign'] ?? null) !== $callsign
            && !in_array($callsign, array_column($candidate, 'callsign'), true)) {
            continue;
        }
        $candidateRoute = ActiveFlights::hoppieRoute($candidate);
        if ($route !== null && $candidateRoute !== null && $candidateRoute !== $route) {
            continue;
        }
        foreach ($candidate as $source => $details) {
            if (empty($snapshot['sources'][$source]) || ($details['since'] ?? PHP_INT_MAX) > $message['stamp']) {
                unset($candidate[$source]);
            }
        }
        if ($candidate !== []) {
            $matches[$key] = $candidate;
        }
    }
    if (count($matches) !== 1) {
        return null;
    }
    return ['key' => (string) array_key_first($matches), 'tooltip' => messageFlightTooltip(reset($matches))];
}

function messageFlightTooltip(array $flight): ?string
{
    $vatsimName = trim($flight['vatsim']['name'] ?? '');
    $name = ($flight['vamsys']['name'] ?? '') ?: (preg_match('/^[0-9]+$/D', $vatsimName) ? '' : $vatsimName);
    $model = new Flight($flight);
    $departure = $model->departure;
    $arrival = $model->arrival;
    $aircraft = $model->designator();
    $estimated = $model->estimatedPhase;
    $status = $flight['vamsys']['phase'] ?? ($estimated === null ? null : 'EST ' . $estimated);
    if ($name === '' && $departure === null && $arrival === null && $aircraft === null && $status === null) {
        return null;
    }
    return 'PIC: ' . ($name ?: '—') . "\nDEP: " . ($departure ?? '—') . "\nARR: " . ($arrival ?? '—')
        . "\nA/C: " . ($aircraft ?? '—') . "\nSTS: " . ($status ?? '—');
}

function renderMessageRows(array $messages, ?array $routes = null, bool $canDelete = false, ?array $flights = null,
    array $hoppieNetworks = [Hoppie::VATSIM], string $actorId = ''): void
{
    if ($messages === []) {
        echo '<tr><td class="empty-messages" colspan="', $routes === null ? 4 : 5, '">No messages found.</td></tr>';
        return;
    }
    foreach ($messages as $row) {
        $incoming = str_ends_with($row['kind'], '_in');
        $match = messageFlight($row, $flights);
        $incomingTelex = $incoming && $row['type'] === 'telex';
        $dispatcher = ($row['kind'] === 'manual_out') ? ($row['dispatcher_name'] ?? null) : null;
        $unread = !empty($row['unread']);
        [$origin, $label] = match ($row['kind']) {
            'manual_in' => ['manual', 'Message'],
            'manual_out' => ['manual', 'Manual'],
            'automatic_in' => $incomingTelex ? ['command', 'Command'] : ['protocol', 'Protocol'],
            default => ['automatic', 'Automatic'],
        };
        if (isset($row['delay_minutes'])) {
            $label = 'Delay +' . (int) $row['delay_minutes'] . ' min';
        }
        $muted = in_array($origin, ['command', 'protocol', 'automatic'], true);
        $network = Hoppie::LABELS[$row['network']] ?? 'SayIntentions';
        [$status, $tone] = match ($row['status']) {
            'sent' => ['Accepted', 'success'],
            'received' => ['Received', 'success'],
            'rejected' => ['Rejected', 'error'],
            'expired' => ['Expired', 'error'],
            'unknown' => ['Delivery uncertain', 'error'],
            'error', 'failed' => ['Error', 'error'],
            'queued' => ['Queued', 'neutral'],
            'pending' => ['Pending', 'pending'],
            default => [$row['status'], 'neutral'],
        };
        $waiting = !empty($row['waits_at_gate'])
            ? 'Draft only. OPS updates it before sending.'
            : 'OPS will retry automatically for up to 10 minutes.';
        $detail = trim((string) ($row['error'] ?? ''));
        $error = match ($row['status']) {
            'pending' => trim($waiting . ' ' . $detail),
            'expired' => $detail !== '' ? $detail : 'OPS stopped retrying because the message was no longer valid for this flight.',
            'unknown' => $detail !== '' ? $detail : 'No acknowledgement was recorded.',
            default => $detail !== '' ? $detail : null,
        };
        echo '<tr data-message-id="', (int) $row['id'], '"', $unread ? ' data-unread-id="' . (int) $row['id'] . '"' : '',
            $row['status'] === 'pending' ? ' data-pending-delivery' : '',
            $muted ? ' class="message-muted"' : '',
            '><td data-label="Time">';
        $stamp = $row['changed_at'] ?? $row['stamp'];
        $hint = match ($row['status']) {
            'pending', 'expired' => isset($row['changed_at']) ? 'Last change (UTC)' : 'Recorded time (UTC)',
            'sent' => 'Sent (UTC)',
            default => 'Message time (UTC)',
        };
        echo '<time title="', $hint, '" datetime="', escape(gmdate('c', $stamp)), '"><span class="message-token">',
            escape(gmdate('Y-m-d', $stamp)), '</span> <span class="message-token">',
            escape(gmdate('Hi\Z', $stamp)), '</span></time>',
            '<span class="unread-label"', $unread ? '' : ' hidden', '>New</span></td>',
            '<td data-label="Station ↔ Callsign"><span class="message-token">', escape($row['station']),
            $incoming ? ' ←' : ' →', '</span> ';
        if ($match) {
            echo '<button type="button" class="message-token message-callsign" aria-haspopup="dialog" data-flight-info="',
                escape($match['key']), '" data-flight-message="', (int) $row['id'], '" title="',
                escape($match['tooltip'] ?? 'Open FLT INFO'), '" aria-label="Open FLT INFO for ', escape($row['aircraft']),
                '">', escape($row['aircraft']), '</button>';
        } else {
            echo '<span class="message-token message-callsign">', escape($row['aircraft']), '</span>';
        }
        echo $dispatcher === null ? '' : '<small class="muted message-dispatcher">Dispatcher: ' . escape($dispatcher) . '</small>',
            '</td><td data-label="Status">',
            '<div class="message-status-line"><span class="message-origin" data-message-origin="', $origin, '">',
            $label, '</span>',
            '<span class="message-delivery" data-state="', $tone, '"',
            $error === null ? '' : ' tabindex="0" title="' . escape($error) . '" aria-label="' . escape($status . '. ' . $error) . '"',
            '>', escape($status), '</span></div><span class="muted">',
            escape(strtoupper($row['type'])), ' · ', escape($network), '</span>',
            '</td><td class="telex', $incomingTelex ? ' telex-incoming' : '', '" data-label="Message">';
        if (isset($row['delay_minutes'])) {
            $state = $row['resolved'] ? 'Resolved by ' : ($row['owner'] === null ? 'Open' : 'Handling: ');
            echo '<small class="message-dispatcher"', $row['resolved'] ? '' : ' data-open-delay', '>',
                escape($state . ($row['owner_name'] ?? '')), '</small>';
        }
        if ($routes === null) {
            echo '<pre class="telex-text"><span>', escape($row['body']), '</span></pre>';
        } else {
            $preview = compactTelexPreview($row['body']);
            $contentId = 'telex-content-' . (int) $row['id'];
            echo '<div class="telex-text telex-message" data-telex-message><div id="', $contentId, '">';
            if ($preview !== null) {
                echo '<pre data-telex-original hidden>', escape($row['body']), '</pre>';
            }
            echo '<pre data-telex-preview><span>', escape($preview ?? $row['body']), '</span></pre></div>',
                '<button type="button" class="message-header-icon telex-toggle" data-telex-toggle aria-controls="',
                $contentId, '" aria-expanded="false" aria-label="Expand message" hidden>',
                '<svg viewBox="0 0 16 16" width="14" height="14" fill="none" stroke="currentColor"',
                ' stroke-width="1.75" stroke-linecap="round" aria-hidden="true">',
                '<path d="M3 8h10"/><path class="expand-vertical" d="M8 3v10"/></svg></button></div>';
        }
        echo '</td>';
        if ($routes !== null) {
            echo '<td data-label="Actions" class="message-actions">';
            $canReply = $row['kind'] === 'manual_in' && $row['type'] === 'telex'
                && Config::stationForCallsign($row['aircraft'], $routes) !== null;
            $canResend = OpsLog::canResend($row, $routes);
            $routeEnabled = in_array($row['network'], $hoppieNetworks, true);
            $reason = $hoppieNetworks === [] ? Hoppie::MISSING_LOGON : 'Set the Hoppie logon for this route in .env.';
            if ($canDelete || $canReply || $canResend) {
                echo '<div class="message-action-buttons">';
                if ($canDelete) {
                    echo '<button type="button" class="delete-button" data-delete-message="', (int) $row['id'],
                        '" title="Delete message" aria-label="Delete message" data-disabled-reason="OPS is deleting this message.">',
                        '<span class="trash-icon" aria-hidden="true"></span></button>';
                }
                if ($canReply) {
                    if ($routeEnabled) {
                        composerLink(['reply' => $row['id']], 'REPLY');
                    } else {
                        echo '<button type="button" disabled title="', escape($reason), '" data-disabled-reason="', escape($reason), '">REPLY</button>';
                    }
                }
                if ($canResend) {
                    echo '<button class="telex-send" type="button"', $routeEnabled ? '' : ' disabled title="' . escape($reason) . '"',
                        ' data-disabled-reason="', escape($routeEnabled ? 'OPS is waiting for the TELEX network to respond.' : $reason), '"';
                    if ($routeEnabled) {
                        echo ' data-resend-id="', (int) $row['id'], '" data-callsign="', escape($row['aircraft']),
                            '" data-submission="', bin2hex(random_bytes(16)), '"';
                    }
                    echo '>RESEND</button>';
                }
                echo '</div>';
            }
            if (isset($row['delay_minutes']) && !$row['resolved']) {
                $actions = $row['owner'] === null ? ['claim'] : ($row['owner'] === $actorId
                    ? ['resolve', 'release'] : ($canDelete ? ['release'] : []));
                if ($actions !== []) {
                    echo '<div class="message-action-buttons" data-delay-revision="', (int) $row['revision'], '">';
                    foreach ($actions as $action) {
                        echo '<button type="button" class="message-read-toggle" data-delay-action="', $action, '">',
                            ucfirst($action), '</button>';
                    }
                    echo '</div>';
                }
            }
            if ($row['kind'] === 'manual_in' && $row['status'] === 'received') {
                echo '<div class="message-read-action"><button type="button" class="message-read-toggle" data-read-toggle="',
                    (int) $row['id'], '">', $unread ? 'Mark read' : 'Mark unread', '</button></div>';
            }
            echo '</td>';
        }
        echo '</tr>';
    }
}

function renderComposer(
    OpsLog $log,
    Settings $settings,
    array $target,
    array $stations,
    string $csrf,
    string $url,
    array $flight,
    array $hoppieOptions,
    int $pageSize,
    ?array $sayRecipient = null,
    ?string $historyNetwork = null,
    ?string $disabledReason = null,
): void {
    $aircraft = $target['aircraft'];
    $available = array_keys($hoppieOptions, null, true);
    $hoppieReady = $available !== [];
    $selected = $available[0] ?? null;
    echo '<dialog class="ops-dialog composer" aria-labelledby="composer-title"',
        ' data-disabled-context="OPS is waiting for the TELEX network to respond." data-reply="', (int) field($_GET, 'reply'),
        '"><header><h2 id="composer-title">Send TELEX</h2>',
        '<button type="button" data-close-dialog>Close</button></header>';
    renderActionNotice();
    echo '<form method="post" action="', escape($url), '" data-send-telex data-hoppie-limit="',
        OpsLog::manualTelexBodyLimit(false, $target['station']), '" data-sayintentions-limit="',
        OpsLog::manualTelexBodyLimit(true, $target['station']), '">',
        '<input type="hidden" name="action" value="send"><input type="hidden" name="csrf" value="', escape($csrf),
        '"><input type="hidden" name="submission" value="', bin2hex(random_bytes(16)), '">',
        '<div class="composer-layout"><label class="composer-from">From station<input value="',
        escape($target['station']), '" disabled></label>',
        '<label class="composer-to">To callsign<input value="', escape($aircraft), '" disabled></label>',
        '<div class="form-pair template-insert"><label>Template<select data-template>',
        '<option value="">Choose a template</option>';
    foreach ($settings->templates() as $template) {
        echo '<option data-text="', escape($template['body']), '" value="', $template['id'], '">',
            escape($template['title']), '</option>';
    }
    echo '</select></label><button type="button" data-insert>Insert</button></div>',
        '<div class="composer-message"><label for="telex-message">Message</label><div class="telex-frame telex-text">',
        '<div class="telex-fixed">', escape(telexHeading($target['station'])), '</div>',
        '<textarea class="telex-editor" id="telex-message" name="message" data-framed="true" rows="1"',
        ' cols="24" spellcheck="false" maxlength="', OpsLog::manualTelexBodyLimit($sayRecipient !== null, $target['station']),
        '" required></textarea>',
        '<div class="telex-fixed">END</div></div></div>',
        '<fieldset class="composer-networks"><legend>Networks</legend>';
    foreach (Hoppie::LABELS as $network => $label) {
        $reason = $hoppieOptions[$network];
        echo '<label class="checkbox-label"><input type="checkbox" name="networks[]" value="', escape($network),
            '" aria-label="', escape($label), '"', $network === $selected ? ' checked' : '',
            $reason === null ? '' : ' disabled data-disabled-reason="' . escape($reason) . '"',
            '> ', escape($label), ' <span class="muted">', escape($reason ?? 'Online'), '</span></label>';
    }
    if (SayIntentions::OPS_TELEX_ENABLED && $sayRecipient !== null) {
        echo '<input type="hidden" name="say_flight" value="', (int) $sayRecipient['flight_id'], '">',
            '<label class="checkbox-label"><input type="checkbox" name="networks[]" value="sayintentions" checked>',
            ' SayIntentions <span class="muted">Active flight</span></label>';
    } else {
        [$label, $reason] = match (true) {
            !SayIntentions::OPS_TELEX_ENABLED => ['TELEX unavailable', 'Sending TELEX via SayIntentions is currently unavailable and may be added later.'],
            isset($flight['sayintentions']) => ['Online · no verified dispatch access', 'This flight has no verified dispatch access.'],
            default => ['No active flight in the latest tracker data', 'No active flight in the latest tracker data.'],
        };
        echo '<label class="checkbox-label"><input type="checkbox" disabled aria-label="SayIntentions" data-disabled-reason="', escape($reason),
            '"> SayIntentions <span class="muted">', escape($label), '</span></label>';
    }
    echo '</fieldset></div>',
        '<div class="button-row"><button class="telex-send" type="submit"', $hoppieReady || $sayRecipient !== null ? '' : ' disabled',
        ' data-disabled-reason="', $hoppieReady || $sayRecipient !== null
            ? 'OPS is waiting for the TELEX network to respond.' : escape($disabledReason ?? 'No TELEX network is available for this callsign.'),
        '">SEND</button><button type="reset">Reset</button></div>',
        '</form><h3>Recent messages</h3>';
    $historyUrl = $url . '&action=composer-history';
    echo '<div data-composer-history data-url="', escape($historyUrl), '">',
        composerHistory($log, $aircraft, $stations, $historyUrl, $pageSize, network: $historyNetwork), '</div>',
        '</dialog>';
}

function renderPersonalSettings(string $url, string $csrf, array $preferences): void
{
    echo '<section><h2>Personal settings</h2><form method="post" class="personal-settings" data-save="inline"',
        ' data-pending="Saving preferences…" data-success="Preferences saved." action="', escape($url),
        '"><input type="hidden" name="csrf" value="', escape($csrf),
        '"><input type="hidden" name="setting" value="personal">',
        '<div class="settings-fields">',
        '<label class="checkbox-label"><input type="checkbox" name="alerts" value="1"',
        $preferences['alerts'] ? ' checked' : '', '> Show unread message count in the browser tab</label>',
        '<label class="checkbox-label"><input type="checkbox" name="system_alerts" value="1"',
        $preferences['system_alerts'] ? ' checked' : '', '> Show system notifications for new messages</label>',
        '<p class="muted">System notifications require permission on this device and an open Flights or ACARS page.</p>',
        '<button type="button" data-notification-permission>Allow notifications on this device</button>',
        '<p class="action-status" data-notification-status role="status"></p></div><div class="settings-fields">',
        '<fieldset><legend>Quiet hours (local device time)</legend><div class="form-pair">',
        '<label>From<span class="temporal-field"><input type="time" name="quiet_start" value="', escape($preferences['quiet_start']), '"></span></label>',
        '<label>Until<span class="temporal-field"><input type="time" name="quiet_end" value="', escape($preferences['quiet_end']), '"></span></label>',
        '</div><p class="muted">Leave both times empty to disable quiet hours.</p></fieldset>',
        '<div class="form-pair"><label>Results per page<select name="page_size">';
    $sizes = [];
    foreach (Settings::PAGE_SIZES as $size) {
        $sizes[$size] = $size . ' results';
    }
    renderOptions($sizes, (string) $preferences['page_size']);
    echo '</select></label><label>App refresh rate<select name="refresh_seconds">';
    $rates = [];
    foreach (Settings::REFRESH_INTERVALS as $seconds) {
        $rates[$seconds] = $seconds . ' seconds';
    }
    renderOptions($rates, (string) $preferences['refresh_seconds']);
    echo '</select></label></div></div><div class="personal-save"><button>Save preferences</button>',
        '</div></form></section>';
}

function renderTemplateSettings(string $url, string $csrf, array $templates): void
{
    $byId = array_column($templates, null, 'id');
    $selected = $byId[(int) field($_GET, 'template')] ?? (isset($_GET['template']) ? null : ($templates[0] ?? null));
    $id = $selected['id'] ?? 0;
    echo '<section id="telex-templates"><h2>TELEX templates</h2>',
        '<p class="muted">Templates are shared with OPS staff.</p>',
        '<form method="post" class="template-editor" data-template-editor data-save="navigate" data-pending="Updating templates…" action="',
        escape($url), '"><input type="hidden" name="csrf" value="', escape($csrf),
        '"><input type="hidden" name="template_id" value="', $id, '">',
        '<label class="template-list">Templates<select data-template-list size="8"><option value="0"',
        $id === 0 ? ' selected' : '', '>-- Create new template --</option>';
    foreach ($templates as $template) {
        echo '<option value="', $template['id'], '" data-text="', escape($template['body']), '"',
            $id === $template['id'] ? ' selected' : '', '>', escape($template['title']), '</option>';
    }
    echo '</select></label><div class="template-fields settings-fields">',
        '<label>Title<input name="title" maxlength="80" required value="', escape($selected['title'] ?? ''), '"></label>',
        '<label>Text<textarea class="telex-text" name="body" cols="24" rows="4" maxlength="',
        OpsLog::manualTelexBodyLimit(false), '" required>',
        escape($selected['body'] ?? ''), '</textarea></label>',
        '<div class="button-row"><button name="setting" value="save_template">Save template</button>',
        '<button class="delete-button" name="setting" value="delete_template" data-delete-template formnovalidate',
        ' data-confirm="Permanently delete this TELEX template?" title="Delete template"', $id ? '' : ' hidden',
        '><span class="trash-icon" aria-hidden="true"></span>Delete template</button></div>',
        '</div></form></section>';
}

function renderTelexSetting(string $url, string $csrf, Settings $settings, string $name, string $label, ?string $text = null): void
{
    $controls = '<input type="hidden" name="csrf" value="' . escape($csrf) . '">';
    echo '<div class="telex-setting-row" id="telex-', escape($name), '">',
        '<form method="post" class="setting" data-save="inline" data-pending="Saving…" action="', escape($url), '">',
        $controls, '<input type="hidden" name="setting" value="telex_toggle">',
        '<input type="hidden" name="telex_name" value="', escape($name), '">',
        '<label class="filter-toggle"><input type="checkbox" name="enabled" value="1"',
        $settings->telexEnabled($name) ? ' checked' : '', '> ', escape($label), '</label>',
        '<noscript><button type="submit">Save</button></noscript></form>';
    if ($text !== null) {
        $caption = match ($text) {
            'HELP' => 'Intro text',
            'arr_remark', 'dep_remark' => 'Remark',
            default => 'Reply text',
        };
        echo '<form method="post" class="telex-text-setting" data-save="inline" data-pending="Saving…" action="', escape($url), '">',
            $controls, '<input type="hidden" name="setting" value="telex_text">',
            '<input type="hidden" name="telex_name" value="', escape($text), '">',
            '<label>', escape($caption), '<input class="telex-text" type="text" name="telex_text" data-telex-field maxlength="',
            Settings::TELEX_TEXT[$text]['limit'], '" spellcheck="false" value="', escape($settings->telexText($text)), '"></label>',
            '<button type="submit">Save</button></form>';
    }
    echo '</div>';
}

function endSettings(): never
{
    endPage('ops-disabled.js', 'ops-feedback.js', 'ops-telex.js', 'settings.js', 'ops.js');
}
