<?php

declare(strict_types=1);

namespace VaAcars;

function showPireps(Vamsys $vamsys, string $home, array $actor, string $csrf, array $preferences, bool $reviewEnabled,
    FlightObservations $observations): never {
    $action = field($_GET, 'action');
    $cursor = field($_GET, 'cursor');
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
        ob_start();
        renderPirepDetail($report, $actor, $reviewEnabled, $duration);
        respond(['detail' => ob_get_clean()]);
    }
    if (strlen($cursor) > 1024) {
        page(422, 'Invalid PIREP paging cursor.');
    }

    [$query, $filters, $sort] = pirepListQuery();
    try {
        $listing = $vamsys->pireps($preferences['page_size'], $cursor, $filters, $sort);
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
    if ($action === 'pirep-list') {
        ob_start();
        renderPirepList($listing, $query, $actor, $reviewEnabled);
        respond(['listing' => ob_get_clean()]);
    }

    beginPage();
    navigation($home, $csrf, $actor, false, 'PIREPs', refreshSeconds: $preferences['refresh_seconds']);
    echo '<section aria-label="Pilot reports">';
    renderDashboardHeading('PIREPs', null);
    if (!$reviewEnabled) {
        echo '<p class="muted">Review requires PIREP write permissions on the vAMSYS Operations API client.</p>';
    }
    renderPirepFilters($query);
    echo '<div data-pirep-list>';
    renderPirepList($listing, $query, $actor, $reviewEnabled);
    echo '</div></section>';
    renderPirepDialog($csrf, $reviewEnabled);
    endPage('ops-disabled.js', 'ops-feedback.js', 'ops.js');
}

function pirepListUrl(array $query): string
{
    return './pireps' . ($query === [] ? '' : '?' . http_build_query($query));
}

function renderPirepFilters(array $query): void
{
    echo '<form method="get" class="fleet-tools message-pages" action="./pireps" role="search" aria-label="Search PIREPs">';
    if (isset($query['sort'])) {
        echo '<input type="hidden" name="sort" value="', escape($query['sort']), '">';
    }
    foreach (['callsign' => 'Callsign', 'id' => 'PIREP ID', 'pilot_id' => 'Pilot ID'] as $name => $label) {
        echo '<label>', escape($label), '<input name="', $name, '" value="', escape($query[$name] ?? ''), '" size="11"',
            $name === 'callsign' ? ' maxlength="16" spellcheck="false"' : ' maxlength="20" inputmode="numeric" pattern="[1-9][0-9]{0,19}"',
            '></label>';
    }
    echo '<label>Status<select name="status">';
    renderOptions(PIREP_STATUSES, $query['status'] ?? '');
    echo '</select></label><label>Report type<select name="type">';
    renderOptions(['' => 'All types', 'claim' => 'Manual'], $query['type'] ?? '');
    echo '</select></label><button>Search</button><a class="button" href="',
        escape(pirepListUrl(array_intersect_key($query, ['sort' => true]))), '">Clear filters</a></form>';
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
    $hint = 'Sort PIREPs by ' . $label . ', ' . ($ascending ? 'ascending' : 'descending');
    renderSortControl(pirepListUrl($query), $field, $hint, $selected ? $order : '', $shortLabel);
}

function renderPirepList(array $listing, array $query, array $actor, bool $reviewEnabled): void
{
    $reports = $listing['data'];
    if ($reports === []) {
        echo '<p>No PIREPs on this page.</p>';
    } else {
        $columns = ['id' => 'PIREP', 'callsign' => 'Callsign', 'pilot_id' => 'Pilot ID', 'created_at' => 'Filed (UTC)',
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
            echo '<tr data-pirep-id="', escape($id), '" data-revision="', pirepRevision($report), '">';
            $values = ['id' => '#' . $id, 'callsign' => pirepValue($report['callsign'] ?? null),
                'pilot_id' => pirepValue($report['pilot_id'] ?? null), 'created_at' => pirepDate($report['created_at'] ?? null),
                'points' => pirepValue($report['points'] ?? null), 'bonus_sum' => pirepValue($report['bonus_sum'] ?? null)];
            foreach ($columns as $field => $label) {
                echo '<td data-label="', escape($label), '">';
                if ($field === 'status') {
                    echo '<div class="message-status-line">';
                    renderPirepBadges($report);
                    echo '</div>';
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

    $previous = pirepCursorUrl($listing['meta']['prev_cursor'] ?? null, $query);
    $next = pirepCursorUrl($listing['meta']['next_cursor'] ?? null, $query);
    if ($previous !== null || $next !== null) {
        echo '<div class="message-pages" role="group" aria-label="PIREP pages">';
        renderPageLink($previous, true);
        renderPageLink($next, false);
        echo '</div>';
    }
}

function pirepCursorUrl(mixed $cursor, array $query): ?string
{
    return is_string($cursor) && $cursor !== '' ? pirepListUrl($query + ['cursor' => $cursor]) : null;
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
function renderPirepDetail(array $report, array $actor, bool $reviewEnabled, ?array $duration): void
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
        'Pilot' => $report['pilot']['username'] ?? $report['pilot_id'] ?? null,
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
        echo '<dt>', escape($label), '</dt><dd>', escape(pirepValue($value)), '</dd>';
    }
    echo '</dl></div>';
}

function pirepDuration(mixed $seconds): ?string
{
    return is_int($seconds) && $seconds >= 0 ? sprintf('%dh %02dm', intdiv($seconds, 3600), intdiv($seconds % 3600, 60)) : null;
}
