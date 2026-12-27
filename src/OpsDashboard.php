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

function renderSortArrows(): void
{
    echo '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5"',
        ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">',
        '<path class="sort-arrow-up" d="M5 12V4m-2 2 2-2 2 2"/>',
        '<path class="sort-arrow-down" d="M11 4v8m-2-2 2 2 2-2"/></svg>';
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
    $id = $message['operational_flight_id'] ?? null;
    if (!$id) {
        return null;
    }
    $key = FlightRegistry::activeKey($snapshot, $id, forMessage: true);
    if ($key === null) {
        return null;
    }
    $fresh = array_intersect_key($snapshot['flights'][$key], array_filter($snapshot['sources']));
    return ['key' => $key, 'tooltip' => messageFlightTooltip($fresh)];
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
