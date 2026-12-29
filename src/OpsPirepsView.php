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
    $cursor = field($_GET, 'before');
    if (strlen($cursor) > 1024 || !preg_match('//u', $cursor)) {
        page(422, 'Invalid PIREP paging cursor.');
    }
    [$query, $filters] = pirepListQuery();
    $searchingPilotName = isset($query['pilot']) && !isset($filters['pilot_id']);
    $pilotMatches = $searchingPilotName ? $vamsys->pirepPilotsByName($query['pilot']) : null;
    if ($pilotMatches !== null && count($pilotMatches) === 1) {
        $filters['pilot_id'] = (string) array_key_first($pilotMatches);
    }
    try {
        $listing = $searchingPilotName && !isset($filters['pilot_id']) ? null
            : $vamsys->pireps($preferences['page_size'], $cursor, $filters);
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
    $clock = time();
    $checkedAt = $listing['received'] ?? $clock;
    $fallback = $listing['fallback'] ?? false;
    $refreshIn = $listing === null || $fallback ? Settings::DEFAULT_REFRESH_SECONDS
        : max(0, $checkedAt + Vamsys::PIREP_LIST_REFRESH - $clock);
    $expiresIn = $listing === null ? null : max(0, $checkedAt + Vamsys::PIREP_LIST_MAX_AGE - $clock);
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
        renderPirepList($listing['data'], $actor, $reviewEnabled, $pilots, $listing['next'] !== null);
        renderMorePireps($listing['next'], $query);
    }
    $results = ob_get_clean();
    if ($action === 'pirep-list') {
        respond(['listing' => $results, 'checkedUtc' => gmdate('H:i', $checkedAt), 'refreshIn' => $refreshIn,
            'expiresIn' => $expiresIn, 'fallback' => $fallback]
            + opsNavigationStatus(opsConfig(), true, $actor['id']));
    }

    beginPage();
    navigation($home, $csrf, $actor, false, 'PIREPs', refreshSeconds: $preferences['refresh_seconds']);
    echo '<section id="pireps-dashboard" aria-label="Pilot reports" data-filter-panel>';
    renderDashboardHeading('PIREPs', $checkedAt);
    renderPirepFilters($query, true);
    echo '<p class="muted" data-pirep-fallback', $fallback ? '' : ' hidden',
        '>Showing cached PIREPs while waiting for an update from vAMSYS.</p>',
        '<div data-pirep-list data-refresh-in="', $refreshIn, '" data-expires-in="', $expiresIn ?? '', '">', $results, '</div></section>';
    renderPirepDialog($csrf, $reviewEnabled);
    endPage('ops-disabled.js', 'ops-feedback.js', 'ops.js');
}

function pirepListUrl(array $query): string
{
    return './pireps' . ($query === [] ? '' : '?' . http_build_query($query));
}

function renderPirepFilters(array $query, bool $mobileToggle = false): void
{
    $pending = ($query['status'] ?? null) === 'pending';
    if ($mobileToggle) {
        echo '<div class="mobile-message-actions">',
            '<button type="button" class="message-filter-toggle" data-message-filter-toggle',
            ' aria-expanded="false" aria-controls="pirep-filters" hidden>Show filters</button>',
            '<a class="button" href="', escape(pirepListUrl($pending ? [] : ['status' => 'pending'])),
            '">', $pending ? 'Reset filters' : 'Show pending', '</a></div>';
    }
    echo '<form id="pirep-filters" method="get" class="message-filter-row pirep-filters" action="./pireps" role="search" aria-label="Search PIREPs">';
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
        escape(pirepListUrl([])), '">Clear filters</a></div></form>';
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

function renderPirepList(array $reports, array $actor, bool $reviewEnabled, array $pilots, bool $hasMore): void
{
    if ($reports === [] && !$hasMore) {
        echo '<p>No PIREPs match these filters.</p>';
    } else {
        $columns = ['id' => 'PIREP', 'callsign' => 'Callsign', 'pilot_id' => 'Pilot', 'created_at' => 'Filed (UTC)',
            'status' => 'Status', 'points' => 'Points'];
        echo '<div class="table-wrap"><table class="responsive-table" role="table"><thead><tr>';
        foreach ($columns as $field => $label) {
            echo '<th scope="col"', $field === 'created_at' ? ' aria-sort="descending"' : '', '>', escape($label), '</th>';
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
                'created_at' => pirepDate($report['created_at'] ?? null)];
            foreach ($columns as $field => $label) {
                echo '<td data-label="', escape($label), '">';
                if ($field === 'status') {
                    echo '<div class="message-status-line">';
                    renderPirepBadges($report);
                    echo '</div>';
                } elseif ($field === 'pilot_id') {
                    renderPirepPilot(validBookingId($pilotId) ? ($pilots[$pilotId] ?? null) : null, $pilotId);
                } elseif ($field === 'points') {
                    echo escape(pirepValue($report['points'] ?? null));
                    $bonus = filter_var($report['bonus_sum'] ?? null, FILTER_VALIDATE_INT);
                    if ($bonus !== false && $bonus !== 0) {
                        printf(' <small class="%s" title="Bonus points">%+d</small>', $bonus > 0 ? 'watch-early' : 'watch-delay', $bonus);
                    }
                } else {
                    echo escape($values[$field]);
                }
                echo '</td>';
            }
            echo '<td class="flight-action" data-label="Actions"><div class="message-action-buttons">
                <button type="button" data-pirep-detail aria-label="Details for PIREP ', escape($id), '">Details</button>';
            if ($reviewEnabled && pirepReviewable($report)) {
                renderPirepDecisionButtons($id, false, pirepApprovalBlocker($report, $actor));
            }
            echo '</div></td></tr>';
        }
        echo '</tbody></table></div>';
    }
}

function renderMorePireps(?string $cursor, array $query): void
{
    if ($cursor === null) {
        return;
    }
    echo '<form method="get" action="./pireps#pireps-dashboard" data-pirep-more>';
    foreach ($query + ['before' => $cursor] as $name => $value) {
        echo '<input type="hidden" name="', escape($name), '" value="', escape($value), '">';
    }
    echo '<button type="submit" class="history-more" data-disabled-reason="OPS is loading older PIREPs.">Load more PIREPs</button></form>';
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
