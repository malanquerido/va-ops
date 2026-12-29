<?php

declare(strict_types=1);

namespace VaAcars;

function showPireps(Vamsys $vamsys, string $home, array $actor, string $csrf, int $pageSize, bool $reviewEnabled,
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
        renderPirepDetail($report, $reviewEnabled, $duration);
        respond(['detail' => ob_get_clean()]);
    }
    if (strlen($cursor) > 1024) {
        page(422, 'Invalid PIREP paging cursor.');
    }

    try {
        $listing = $vamsys->pireps($pageSize, $cursor);
    } catch (ApiFailure $error) {
        $message = pirepProviderError($error);
        if ($action === 'pirep-list') {
            page(502, $message);
        }
        http_response_code(502);
        beginPage();
        navigation($home, $csrf, $actor, false, 'PIREPs');
        renderDashboardHeading('PIREPs', null);
        echo '<p role="alert">', escape($message), '</p><a class="button" href="./pireps">Reload PIREPs</a>';
        endPage('ops-feedback.js', 'ops.js');
    }
    if ($action === 'pirep-list') {
        ob_start();
        renderPirepList($listing, $reviewEnabled);
        respond(['listing' => ob_get_clean()]);
    }

    beginPage();
    navigation($home, $csrf, $actor, false, 'PIREPs');
    echo '<section aria-label="Pilot reports">';
    renderDashboardHeading('PIREPs', null);
    if (!$reviewEnabled) {
        echo '<p class="muted">Review requires PIREP write permissions on the vAMSYS Operations API client.</p>';
    }
    echo '<div data-pirep-list>';
    renderPirepList($listing, $reviewEnabled);
    echo '</div></section>';
    renderPirepDialog($csrf, $reviewEnabled);
    endPage('ops-feedback.js', 'ops.js');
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

function renderPirepList(array $listing, bool $reviewEnabled): void
{
    $reports = $listing['data'];
    if ($reports === []) {
        echo '<p>No PIREPs on this page.</p>';
    } else {
        $columns = ['PIREP', 'Callsign', 'Pilot ID', 'Filed (UTC)', 'Status', 'Points', 'Bonus points'];
        echo '<div class="table-wrap"><table class="responsive-table"><thead><tr>';
        foreach ([...$columns, 'Actions'] as $label) {
            echo '<th scope="col">', escape($label), '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($reports as $report) {
            if (!is_array($report) || !validBookingId($report['id'] ?? null)) {
                continue;
            }
            $id = (string) $report['id'];
            echo '<tr data-pirep-id="', escape($id), '" data-revision="', pirepRevision($report), '">';
            $values = ['#' . $id, pirepValue($report['callsign'] ?? null), pirepValue($report['pilot_id'] ?? null),
                pirepDate($report['created_at'] ?? null), '', pirepValue($report['points'] ?? null), pirepValue($report['bonus_sum'] ?? null)];
            foreach ($values as $index => $value) {
                echo '<td data-label="', escape($columns[$index]), '">';
                if ($index === 4) {
                    echo '<div class="message-status-line">';
                    renderPirepBadges($report);
                    echo '</div>';
                } else {
                    echo escape($value);
                }
                echo '</td>';
            }
            echo '<td class="flight-action" data-label="Actions"><div class="message-action-buttons">
                <button type="button" data-pirep-detail aria-label="Show details for PIREP ', escape($id), '">Show details</button>';
            if ($reviewEnabled && pirepReviewable($report)) {
                renderPirepDecisionButtons($id, false);
            }
            echo '</div></td></tr>';
        }
        echo '</tbody></table></div>';
    }

    $previous = pirepCursorUrl($listing['meta']['prev_cursor'] ?? null);
    $next = pirepCursorUrl($listing['meta']['next_cursor'] ?? null);
    if ($previous !== null || $next !== null) {
        echo '<div class="message-pages" role="group" aria-label="PIREP pages">';
        renderPageLink($previous, true);
        renderPageLink($next, false);
        echo '</div>';
    }
}

function pirepCursorUrl(mixed $cursor): ?string
{
    return is_string($cursor) && $cursor !== '' ? './pireps?' . http_build_query(['cursor' => $cursor]) : null;
}

function renderPirepDecisionButtons(string $id, bool $includeReply): void
{
    $decisions = ['accept' => 'Accept', 'reject' => 'Reject'];
    if ($includeReply) {
        $decisions['reply'] = 'Request pilot reply';
    }
    foreach ($decisions as $value => $label) {
        echo '<button type="button" data-pirep-decision="', $value, '" aria-label="',
            escape($label . ' for PIREP ' . $id), '">', $label, '</button>';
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
function renderPirepDetail(array $report, bool $reviewEnabled, ?array $duration): void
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
        renderPirepDecisionButtons($id, true);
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
