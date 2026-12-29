<?php

declare(strict_types=1);

namespace VaAcars;

function showPireps(Vamsys $vamsys, string $home, array $actor, string $csrf, array $preferences, bool $reviewEnabled,
    FlightObservations $observations): never {
    $action = field($_GET, 'action');
    if ($action === 'pirep-pilot') {
        $pilotId = field($_GET, 'pilot_id');
        if (!validBookingId($pilotId)) {
            page(422, 'Invalid pilot ID.');
        }
        try {
            $pilot = $vamsys->pilotDisplay($pilotId, load: true);
        } catch (ApiFailure) {
            page(502, 'Pilot information is temporarily unavailable.');
        }
        ob_start();
        renderPirepPilot($pilot, $pilotId);
        respond(['pilot' => ob_get_clean()]);
    }
    if ($action === 'pirep-detail') {
        $id = field($_GET, 'id');
        if (!preg_match('/^[1-9][0-9]{0,19}$/D', $id)) {
            page(422, 'Invalid PIREP.');
        }
        try {
            $report = $vamsys->pirep($id);
        } catch (ApiFailure $error) {
            page($error->status === 404 ? 404 : 502, pirepProviderError($error));
        }
        $booking = $report['booking_id'] ?? null;
        $duration = validBookingId($booking) ? $observations->duration((string) $booking) : null;
        $pilotId = $report['pilot_id'] ?? null;
        $pilot = is_array($report['pilot'] ?? null) ? $report['pilot']
            : (validBookingId($pilotId) ? $vamsys->pilotDisplay((string) $pilotId) : null);
        ob_start();
        renderPirepDetail($report, $actor, $reviewEnabled, $duration, $pilot);
        respond(['detail' => ob_get_clean()]);
    }
    [$page, $cursor] = pirepPageRequest();
    [$query, $filters, $sort] = pirepListQuery();
    $searchingPilotName = isset($query['pilot']) && !isset($filters['pilot_id']);
    $pilotMatches = $searchingPilotName ? $vamsys->pirepPilotsByName($query['pilot']) : null;
    if ($pilotMatches !== null && count($pilotMatches) === 1) {
        $filters['pilot_id'] = (string) array_key_first($pilotMatches);
    }
    try {
        $listing = $searchingPilotName && !isset($filters['pilot_id']) ? null
            : $vamsys->pireps($preferences['page_size'], $cursor, $filters, $sort);
    } catch (ApiFailure $error) {
        $message = pirepProviderError($error);
        if ($action === 'pirep-list') {
            page(502, $message);
        }
        http_response_code(502);
        beginPage();
        navigation($home, $csrf, $actor, false, 'PIREPs', refreshSeconds: $preferences['refresh_seconds']);
        renderDashboardHeading('PIREPs', null);
        renderPirepFilters($query);
        echo '<p role="alert">', escape($message), '</p><a class="button" href="', escape(pirepListUrl($query)), '">Reload PIREPs</a>';
        endPage('ops-feedback.js', 'ops.js');
    }
    $checkedAt = time();
    $pilots = $pilotMatches ?? [];
    foreach ($listing['data'] ?? [] as $report) {
        $pilotId = $report['pilot_id'] ?? null;
        if (validBookingId($pilotId) && !array_key_exists($pilotId, $pilots)) {
            $pilots[$pilotId] = $vamsys->pilotDisplay((string) $pilotId);
        }
    }
    ob_start();
    if ($listing === null) {
        renderPirepPilotMatches($pilotMatches, $query);
    } else {
        renderPirepList($listing, $query, $actor, $reviewEnabled, $pilots);
        if ($listing['data'] !== [] || $cursor !== '') {
            renderPirepPagination($listing['meta'] ?? [], $query, $page, $cursor);
        }
    }
    $results = ob_get_clean();
    if ($action === 'pirep-list') {
        respond(['listing' => $results, 'checkedUtc' => gmdate('H:i', $checkedAt)]
            + opsNavigationStatus(opsConfig(), true, $actor['id']));
    }

    beginPage();
    navigation($home, $csrf, $actor, false, 'PIREPs', refreshSeconds: $preferences['refresh_seconds']);
    echo '<section id="pireps-dashboard" aria-label="Pilot reports" data-filter-panel>';
    renderDashboardHeading('PIREPs', $checkedAt);
    renderPirepFilters($query, true);
    echo '<div data-pirep-list>', $results, '</div></section>';
    renderPirepDialog($csrf, $reviewEnabled);
    endPage('ops-disabled.js', 'ops-feedback.js', 'ops.js');
}

function pirepListUrl(array $query): string
{
    return './pireps' . ($query === [] ? '' : '?' . http_build_query($query));
}

function renderPirepFilters(array $query, bool $mobileToggle = false): void
{
    $sort = array_intersect_key($query, ['sort' => true]);
    $pending = ($query['status'] ?? null) === 'pending';
    if ($mobileToggle) {
        echo '<div class="mobile-message-actions">',
            '<button type="button" class="message-filter-toggle" data-message-filter-toggle',
            ' aria-expanded="false" aria-controls="pirep-filters" hidden>Show filters</button>',
            '<a class="button" href="', escape(pirepListUrl($pending ? $sort : $sort + ['status' => 'pending'])),
            '">', $pending ? 'Reset filters' : 'Show pending', '</a></div>';
    }
    echo '<form id="pirep-filters" method="get" class="message-filter-row pirep-filters" action="./pireps" role="search" aria-label="Search PIREPs">';
    if (isset($query['sort'])) {
        echo '<input type="hidden" name="sort" value="', escape($query['sort']), '">';
    }
    foreach (['callsign' => 'Callsign', 'id' => 'PIREP ID'] as $name => $label) {
        echo '<label>', escape($label), '<input name="', $name, '" value="', escape($query[$name] ?? ''), '" size="11"',
            $name === 'callsign' ? ' maxlength="16" spellcheck="false"' : ' maxlength="20" inputmode="numeric" pattern="[1-9][0-9]{0,19}"',
            '></label>';
    }
    echo '<label>Pilot<input name="pilot" value="', escape($query['pilot'] ?? ''), '" size="11" maxlength="',
        PIREP_PILOT_QUERY_LIMIT, '" placeholder="Name or ID" spellcheck="false"></label><label>Status<select name="status">';
    renderOptions(PIREP_STATUSES, $query['status'] ?? '');
    echo '</select></label><label>Report type<select name="type">';
    renderOptions(['' => 'All types', 'claim' => 'Manual'], $query['type'] ?? '');
    echo '</select></label><div class="button-row"><button>Search</button><a class="button" href="',
        escape(pirepListUrl($sort)), '">Clear filters</a></div></form>';
}

/** @param array<int|string, array{name: string, username: string}>|null $matches */
function renderPirepPilotMatches(?array $matches, array $query): void
{
    if ($matches === null) {
        echo '<p>Pilot name search is available once the vAMSYS pilot directory has loaded. You can search by pilot ID now.</p>';
        return;
    }
    if ($matches === []) {
        echo '<p>No pilots match this name.</p>';
        return;
    }
    $visible = array_slice($matches, 0, 20, true);
    echo '<p>Choose a pilot to see their PIREPs.', count($matches) > count($visible) ? ' Enter more of the name to narrow the results.' : '', '</p><ul>';
    foreach ($visible as $id => $pilot) {
        $query['pilot'] = (string) $id;
        $label = $pilot['name'] . ($pilot['username'] === '' ? '' : ' · ' . $pilot['username']) . ' · #' . $id;
        echo '<li><a href="', escape(pirepListUrl($query)), '">', escape($label), '</a></li>';
    }
    echo '</ul>';
}

function renderPirepPilot(?array $pilot, mixed $id): void
{
    $label = trim(field($pilot ?? [], 'name')) ?: (field($pilot ?? [], 'username') ?: (validBookingId($id) ? 'Pilot #' . $id : '—'));
    $url = vamsysPilotProfileUrl($pilot['username'] ?? null);
    if ($url !== null) {
        echo '<a href="', escape($url), '" target="_blank" rel="noopener noreferrer">', escape($label), '</a>';
    } elseif ($pilot === null && validBookingId($id)) {
        echo '<span data-pirep-pilot="', escape($id), '">', escape($label), '</span>';
    } else {
        echo escape($label);
    }
}

function pirepValue(mixed $value): string
{
    return is_scalar($value) && (string) $value !== '' ? (string) $value : '—';
}

function pirepDate(mixed $value): string
{
    $time = is_string($value) ? strtotime($value) : false;
    return $time === false ? '—' : gmdate('Y-m-d H:i', $time);
}

function renderPirepBadges(array $report): void
{
    [$label, $color] = match (true) {
        ($report['need_reply'] ?? false) === true => ['Awaiting pilot', 'pending'],
        ($report['status'] ?? '') === 'failed' => ['Pending review', 'pending'],
        ($report['status'] ?? '') === 'accepted' => ['Accepted', 'success'],
        ($report['status'] ?? '') === 'rejected' => ['Rejected', 'error'],
        default => [ucfirst(pirepValue($report['status'] ?? null)), ''],
    };
    echo '<span class="message-delivery" data-state="', $color, '">', escape($label), '</span>';
    if (($report['type'] ?? null) === 'claim') {
        echo '<span class="message-origin">Manual</span>';
    }
}

function renderPirepSort(string $field, string $label, array $query, ?string $shortLabel = null): void
{
    $sort = $query['sort'] ?? '-id';
    $selected = ltrim($sort, '-') === $field;
    $order = str_starts_with($sort, '-') ? 'desc' : 'asc';
    $ascending = $selected ? $order === 'desc' : !in_array($field, ['created_at', 'id'], true);
    $query['sort'] = $ascending ? $field : '-' . $field;
    $hint = 'Sort PIREPs by ' . ($field === 'pilot_id' ? 'Pilot ID' : $label) . ', ' . ($ascending ? 'ascending' : 'descending');
    renderSortControl(pirepListUrl($query), $field, $hint, $selected ? $order : '', $shortLabel);
}

function renderPirepList(array $listing, array $query, array $actor, bool $reviewEnabled, array $pilots): void
{
    $reports = $listing['data'];
    if ($reports === []) {
        echo '<p>No PIREPs on this page.</p>';
    } else {
        $columns = ['id' => 'PIREP', 'callsign' => 'Callsign', 'pilot_id' => 'Pilot', 'created_at' => 'Filed (UTC)',
            'status' => 'Status', 'points' => 'Points', 'bonus_sum' => 'Bonus points'];
        echo '<div class="mobile-sort" role="group" aria-label="Sort PIREPs"><strong>Sort by</strong>';
        foreach (PIREP_SORT_LABELS as $field => $shortLabel) {
            renderPirepSort($field, $columns[$field], $query, $shortLabel);
        }
        echo '</div>';
        echo '<div class="table-wrap"><table class="responsive-table" role="table"><thead><tr>';
        $sort = $query['sort'] ?? '-id';
        foreach ($columns as $field => $label) {
            echo '<th scope="col"', ltrim($sort, '-') === $field
                ? (str_starts_with($sort, '-') ? ' aria-sort="descending"' : ' aria-sort="ascending"') : '', '>';
            if (isset(PIREP_SORT_LABELS[$field])) {
                echo '<div class="message-heading-tools">', escape($label);
                renderPirepSort($field, $label, $query);
                echo '</div>';
            } else {
                echo escape($label);
            }
            echo '</th>';
        }
        echo '<th scope="col">Actions</th></tr></thead><tbody>';
        foreach ($reports as $report) {
            if (!is_array($report) || !validBookingId($report['id'] ?? null)) {
                continue;
            }
            $id = (string) $report['id'];
            $pilotId = $report['pilot_id'] ?? null;
            echo '<tr data-pirep-id="', escape($id), '" data-revision="', pirepRevision($report), '">';
            $values = ['id' => '#' . $id, 'callsign' => pirepValue($report['callsign'] ?? null),
                'created_at' => pirepDate($report['created_at'] ?? null),
                'points' => pirepValue($report['points'] ?? null), 'bonus_sum' => pirepValue($report['bonus_sum'] ?? null)];
            foreach ($columns as $field => $label) {
                echo '<td data-label="', escape($label), '">';
                if ($field === 'status') {
                    echo '<div class="message-status-line">';
                    renderPirepBadges($report);
                    echo '</div>';
                } elseif ($field === 'pilot_id') {
                    renderPirepPilot(validBookingId($pilotId) ? ($pilots[$pilotId] ?? null) : null, $pilotId);
                } else {
                    echo escape($values[$field]);
                }
                echo '</td>';
            }
            echo '<td class="flight-action" data-label="Actions"><div class="message-action-buttons">
                <button type="button" data-pirep-detail aria-label="Show details for PIREP ', escape($id), '">Show details</button>';
            if ($reviewEnabled && pirepReviewable($report)) {
                renderPirepDecisionButtons($id, false, pirepApprovalBlocker($report, $actor));
            }
            echo '</div></td></tr>';
        }
        echo '</tbody></table></div>';
    }
}

function renderPirepPagination(array $meta, array $query, ?int $page, string $cursor): void
{
    $url = pirepListUrl($query) . '#pireps-dashboard';
    $previousCursor = field($meta, 'prev_cursor');
    $nextCursor = field($meta, 'next_cursor');
    $previous = match (true) {
        $page === 1 => null,
        $page === 2 => '1',
        $previousCursor === '' => null,
        default => ($page === null ? 0 : $page - 1) . ':' . $previousCursor,
    };
    $next = $nextCursor === '' ? null : ($page === null ? 0 : $page + 1) . ':' . $nextCursor;
    $selected = $cursor === '' ? '1' : ($page ?? 0) . ':' . $cursor;
    $label = match (true) {
        $page === null => 'Current page',
        $page === 1 && $next === null => 'Page 1 of 1',
        default => 'Page ' . $page,
    };
    $options = ['1' => 'Page 1'];
    if ($previous !== null) {
        $options[$previous] = $page === null ? 'Previous page' : 'Page ' . ($page - 1);
    }
    $options[$selected] = $label;
    if ($next !== null) {
        $options[$next] = $page === null ? 'Next page' : 'Page ' . ($page + 1);
    }
    $singlePage = count($options) === 1;

    echo '<form method="get" action="./pireps#pireps-dashboard" class="message-pages" aria-label="PIREP pages">';
    foreach ($query as $name => $value) {
        echo '<input type="hidden" name="', escape($name), '" value="', escape($value), '">';
    }
    renderPagePicker(PIREP_PAGE_PARAMETER, $url, 'PIREP page (' . $label . ')', $selected, $options,
        $previous === null ? null : opsPageUrl($url, PIREP_PAGE_PARAMETER, $previous),
        $next === null ? null : opsPageUrl($url, PIREP_PAGE_PARAMETER, $next), $singlePage);
    if (!$singlePage) {
        echo '<noscript><button type="submit">Go</button></noscript>';
    }
    echo '</form>';
}

function renderPirepDecisionButtons(string $id, bool $includeReply, ?string $approvalBlocker): void
{
    $decisions = ['accept' => 'Accept', 'reject' => 'Reject'];
    if ($includeReply) {
        $decisions['reply'] = 'Request pilot reply';
    }
    foreach ($decisions as $value => $label) {
        echo '<button type="button" data-pirep-decision="', $value, '" aria-label="',
            escape($label . ' for PIREP ' . $id), '"',
            $value === 'accept' && $approvalBlocker !== null ? ' disabled data-disabled-reason="' . escape($approvalBlocker) . '"' : '',
            '>', $label, '</button>';
    }
}

function renderPirepDialog(string $csrf, bool $reviewEnabled): void
{
    echo '<dialog class="ops-dialog flight-info" data-pirep-dialog aria-labelledby="pirep-title">
        <header><h2 id="pirep-title" tabindex="-1" autofocus>PIREP</h2>
        <form method="dialog"><button data-pirep-close>Close</button></form></header>';
    renderActionNotice();
    echo '<div data-pirep-body></div>';
    if ($reviewEnabled) {
        echo '<form method="post" action="./pireps" data-pirep-review hidden>
            <input type="hidden" name="csrf" value="', escape($csrf), '">
            <input type="hidden" name="id"><input type="hidden" name="revision">
            <input type="hidden" name="decision">
            <p data-pirep-reply-note hidden>vAMSYS will require the pilot to reply before they can book again.</p>
            <label for="pirep-comment">Comment to pilot</label>
            <textarea name="comment" id="pirep-comment" rows="4" required></textarea>
            <button type="submit">Confirm decision</button>
        </form>';
    }
    echo '</dialog>';
}

/** @param array{seconds: int, network: string}|null $duration */
function renderPirepDetail(array $report, array $actor, bool $reviewEnabled, ?array $duration, ?array $pilot): void
{
    $id = (string) $report['id'];
    $claim = ($report['type'] ?? null) === 'claim';
    $observedTime = $duration === null ? null : pirepDuration($duration['seconds']) . ' (' . $duration['network'] . ' estimate)';
    echo '<div data-pirep-id="', escape($id), '" data-revision="', pirepRevision($report), '">
        <div class="flight-info-status">';
    renderPirepBadges($report);
    echo '</div><div class="flight-info-grid">';
    renderPirepCard('Flight', [
        'Callsign' => $report['callsign'] ?? null,
        'Pilot' => static fn () => renderPirepPilot($pilot, $report['pilot_id'] ?? null),
        'Departure' => $report['departure_airport']['icao'] ?? null,
        'Arrival' => $report['arrival_airport']['icao'] ?? null,
        'Aircraft type' => $report['fleet']['code'] ?? null,
        'Network' => $report['network'] ?? null,
        'Report type' => $claim ? 'Manual' : ($report['type'] ?? null),
        'Filed (UTC)' => pirepDate($report['created_at'] ?? null),
    ]);
    renderPirepCard('Scoring', [
        'Points' => $report['points'] ?? null, 'Bonus points' => $report['bonus_sum'] ?? null,
        'Landing rate (ft/min)' => $report['landing_rate'] ?? null, 'Landing G' => $report['landing_g'] ?? null,
        'Flight time' => ($claim ? $observedTime : null) ?? pirepDuration($report['flight_length'] ?? null),
        ...(!$claim && $observedTime !== null ? ['Observed flight time' => $observedTime] : []),
        'Block time' => pirepDuration($report['block_length'] ?? null),
    ]);
    echo '</div>';
    if ($reviewEnabled && pirepReviewable($report)) {
        echo '<div class="message-action-buttons">';
        renderPirepDecisionButtons($id, true, pirepApprovalBlocker($report, $actor));
        echo '</div>';
    }
    if ($report['comments'] ?? []) {
        echo '<section class="flight-info-plan" aria-label="Comments"><h3>Comments</h3>';
        foreach ($report['comments'] as $comment) {
            echo '<p class="muted">', escape(pirepValue($comment['commenter_name'] ?? null)), ' · ',
                escape(pirepDate($comment['created_at'] ?? null)), ' UTC</p><p>',
                nl2br(escape(pirepValue($comment['comment'] ?? null))), '</p>';
        }
        echo '</section>';
    }
    $log = $report['log'] ?? null;
    if (is_array($log) && ($lines = array_filter($log, 'is_string')) !== []) {
        echo '<details class="flight-info-plan"><summary>Flight log</summary><pre class="telex-text">',
            escape(implode("\n", $lines)), '</pre></details>';
    }
    echo '</div>';
}

function renderPirepCard(string $heading, array $fields): void
{
    echo '<div class="flight-info-card"><h3>', escape($heading), '</h3><dl>';
    foreach ($fields as $label => $value) {
        echo '<dt>', escape($label), '</dt><dd>';
        if ($value instanceof \Closure) {
            $value();
        } else {
            echo escape(pirepValue($value));
        }
        echo '</dd>';
    }
    echo '</dl></div>';
}

function pirepDuration(mixed $seconds): ?string
{
    return is_int($seconds) && $seconds >= 0 ? sprintf('%dh %02dm', intdiv($seconds, 3600), intdiv($seconds % 3600, 60)) : null;
}
