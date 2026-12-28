<?php

declare(strict_types=1);

namespace VaAcars;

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
    if (!in_array($label, ['ETD', 'ETA', 'OBT', 'TSAT', 'ATD', 'AOBT', 'CTOT'], true) || !empty($leg['landed']) || !empty($leg['no_live_telex'])) {
        return null;
    }
    $minutes = FlightForecast::delay($leg, $timing, bookingFallback: true);
    return $minutes >= FlightForecast::FLIGHT_WATCH_DELAY_MIN ? $minutes : null;
}

function activeFlightRows(array $snapshot, string $column, string $order): array
{
    $rows = [];
    foreach ($snapshot['flights'] as $flightKey => $flight) {
        $callsign = ActiveFlights::callsign($flightKey);
        $model = Flight::fresh($flight, $snapshot['sources']);
        [$pilot, $profile] = activeFlightPilot($flight, $snapshot['sources'], $callsign);
        $leg = $model->booking;
        $times = new FlightTimes($model);
        $timing = $times->primary;
        $rows[] = [
            'flightKey' => $flightKey, 'flight' => $flight, 'callsign' => $callsign, 'pilot' => $pilot, 'profile' => $profile,
            'origin' => $model->departure, 'destination' => $model->arrival, 'designator' => $model->designator(),
            'actual' => $leg['phase'] ?? null, 'estimated' => $model->estimatedPhase,
            'phaseSource' => isset($model->atc['sample']['phase']) ? (isset($model->row['vatsim']) ? 'VATSIM' : 'IVAO') : 'SayIntentions',
            'timing' => $timing, 'times' => array_filter([$times->departure, $times->arrival]), 'airborne' => $times->airborne,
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
    $heading = match ($field) {
        'origin' => 'Orig.',
        'destination' => 'Dest.',
        default => $label,
    };
    echo '<th scope="col"', $field === $column ? ' aria-sort="' . ($order === 'asc' ? 'ascending' : 'descending') . '"' : '',
        '><div class="message-heading-tools">', escape($heading);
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
            'airborne' => $row['airborne'],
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
        echo '<p class="muted">Flights at least ', FlightForecast::FLIGHT_WATCH_DELAY_MIN, ' minutes behind schedule (arrival or departure) or with a tight onward connection.</p>';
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
            'times' => $times] = $row;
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
        echo '<td data-label="Time">', $times ? '<span>' : '—';
        foreach ($times as $index => $time) {
            $delay = FlightForecast::opsDeviation($flight['vamsys'] ?? [], $time);
            echo $index === array_key_first($times) ? '' : '<br>',
                '<span class="message-token" title="', escape($time['description']), '"><small class="muted">',
                escape($time['label']), '</small> ', escape($time['value']),
                $delay ? sprintf(' <small class="%s">(%+d)</small>', $delay > 0 ? 'watch-delay' : 'watch-early', $delay) : '', '</span>';
        }
        echo $times ? '</span>' : '';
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
        $networks = flightNetworks($networkRow, $snapshot['sources'], $presence, $showTelex && $blockedReason === null);
        $secondary = array_intersect_key($networks, ['hoppie' => true, 'sayintentions' => true]);
        foreach (array_filter([array_diff_key($networks, $secondary), $secondary]) as $group) {
            echo '<div class="flight-network-group">';
            foreach ($group as $network) {
                renderFlightNetwork(...$network);
            }
            echo '</div>';
        }
        $flightId = FlightRegistry::briefingId($snapshot['networkRows'][$flightKey] ?? $flight, $snapshot['sources']);
        echo '</div></td><td class="flight-action" data-label="Actions"><div class="flight-actions">',
            '<button type="button" aria-haspopup="dialog" data-flight-info="', escape($flightKey), '"',
            $flightId === null ? '' : ' data-flight-id="' . $flightId . '"', '>FLT INFO</button>';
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
