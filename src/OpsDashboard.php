<?php

declare(strict_types=1);

namespace VaAcars;

/** @param 'callsign'|'pilot'|'origin'|'destination'|'time'|'status' $field */
function mobileSortLabel(string $field): string
{
    return match ($field) {
        'callsign' => 'C/S', 'pilot' => 'PIC', 'origin' => 'DEP',
        'destination' => 'ARR', 'time' => 'UTC', 'status' => 'STS',
    };
}

function opsPageNumber(string $name): int
{
    return (int) (filter_var(field($_GET, $name), FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, 50)],
    ]) ?: 1);
}

function renderPageSelect(
    int $page,
    int $lastPage,
    string $parameter,
    string $url,
    string $label,
): void {
    if ($lastPage > 1) {
        renderPageArrow($url, $parameter, $page - 1, $lastPage, previous: true);
    }
    echo '<select class="page-select" name="', escape($parameter), '" data-page-url="', escape($url),
        '" data-current-page="', $page, '" aria-label="', escape($label . ' (' . $page . ' of ' . $lastPage . ')'), '"',
        $lastPage === 1 ? ' disabled' : '', '>';
    for ($number = 1; $number <= $lastPage; $number++) {
        echo '<option value="', $number, '"', $number === $page ? ' selected' : '', '>Page ', $number, ' of ', $lastPage, '</option>';
    }
    echo '</select>';
    if ($lastPage > 1) {
        renderPageArrow($url, $parameter, $page + 1, $lastPage, previous: false);
    }
}

function renderPageArrow(string $url, string $parameter, int $page, int $lastPage, bool $previous): void
{
    $href = null;
    if ($page >= 1 && $page <= $lastPage) {
        [$base, $fragment] = array_pad(explode('#', $url, 2), 2, '');
        $base = rtrim($base, '?');
        $href = $base . (str_contains($base, '?') ? '&' : '?') . http_build_query([$parameter => $page]);
        $href .= $fragment === '' ? '' : '#' . $fragment;
    }
    renderPageLink($href, $previous);
}

function renderPageLink(?string $href, bool $previous): void
{
    $label = $previous ? 'Previous page' : 'Next page';
    $tag = $href === null ? 'span' : 'a';
    echo '<', $tag, ' class="button page-arrow" aria-label="', $label, '" title="', $label, '"';
    if ($href !== null) {
        echo ' href="', escape($href), '" data-page-step="',
            $previous ? 'previous' : 'next', '"';
    } else {
        echo ' role="link" aria-disabled="true"';
    }
    echo '><svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5"',
        ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="',
        $previous ? 'm10 4-4 4 4 4' : 'm6 4 4 4-4 4', '"/></svg></', $tag, '>';
}

function renderDashboardHeading(string $title, ?int $updated): void
{
    echo '<header class="dashboard-heading"><h2 tabindex="-1">', escape($title), '</h2>';
    if ($updated !== null) {
        $time = gmdate('H:i', $updated);
        echo '<time class="muted" data-updated-time datetime="', $time, '" title="Last updated (UTC)">', $time, ' UTC</time>';
    }
    echo '</header>';
}

function renderClearFiltersLink(string $url): void
{
    echo '<a class="filter-icon" data-clear-filters href="', escape($url), '" aria-label="Clear filters" title="Clear filters">',
        '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"',
        ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">',
        '<path d="M4 5v5h5M4.5 10a8 8 0 1 1 1 7"/></svg></a>';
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
    string $telexWarning = '',
): never {
    $unread = $showTelex ? $log->unread($actor['id']) : ['count' => 0, 'latest' => 0];
    beginPage();
    navigation($home, $csrf, $actor, $dataOutdated, $acarsView ? 'ACARS' : 'Flights', field($_GET, 'sent') === '1' ? 'TELEX sent.' : '',
        $preferences['refresh_seconds'], (int) $unread['count']);
    if ($showTelex) {
        echo '<p class="data-health-warning" role="alert" data-telex-warning', $telexWarning === '' ? ' hidden' : '',
            '>', escape($telexWarning), '</p>';
    }
    if (!$acarsView) {
        echo '<div id="active-flights" data-active-flights',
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

/** @param 'flights'|'acars' $list */
function renderSortLink(string $list, string $field, string $label, string $column, string $order, array $query, bool $mobile = false): void
{
    $selected = $field === $column;
    $next = $selected ? ($order === 'asc' ? 'desc' : 'asc') : ($field === 'time' ? 'desc' : 'asc');
    if ($list === 'flights') {
        $query = [...$query, 'flight_sort' => $field, 'flight_order' => $next];
        $anchor = 'active-flights';
    } else {
        unset($query['message_sort'], $query['order']);
        if ($field !== 'time') {
            $query['message_sort'] = $field;
        }
        if ($next !== 'desc') {
            $query['order'] = $next;
        }
        $anchor = 'messages-dashboard';
    }
    $url = './' . $list . '?' . http_build_query($query) . '#' . $anchor;
    $direction = $next === 'asc' ? 'ascending' : 'descending';
    $hint = 'Sort ' . ($list === 'flights' ? 'flights' : 'messages') . ' by ' . $label . ', ' . $direction;
    renderSortControl($url, $field, $hint, $selected ? $order : '', $mobile ? mobileSortLabel($field) : null);
}

function renderSortControl(string $url, string $field, string $hint, string $order, ?string $shortLabel): void
{
    echo '<a class="message-header-icon sort-link" href="', escape($url), '" data-sort-link="', escape($field),
        '" data-sort-direction="', escape($order), '" aria-label="', escape($hint), '" title="', escape($hint), '">';
    if ($shortLabel !== null) {
        echo escape($shortLabel);
    }
    echo '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5"',
        ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">',
        '<path class="sort-arrow-up" d="M5 12V4m-2 2 2-2 2 2"/>',
        '<path class="sort-arrow-down" d="M11 4v8m-2-2 2 2 2-2"/></svg></a>';
}

/** @param 'flights'|'acars' $list */
function renderMobileSort(string $list, array $columns, string $column, string $order, array $query): void
{
    echo '<div class="mobile-sort" role="group" aria-label="',
        $list === 'flights' ? 'Sort active flights' : 'Sort messages', '"><strong>Sort by</strong>';
    foreach ($columns as $field => $label) {
        renderSortLink($list, $field, $label, $column, $order, $query, mobile: true);
    }
    if ($list === 'acars') {
        renderExpandMessages();
    }
    echo '</div>';
}

function renderOptions(array $options, string $selected): void
{
    foreach ($options as $value => $label) {
        echo '<option value="', escape($value), '"', (string) $value === $selected ? ' selected' : '',
            '>', escape($label), '</option>';
    }
}
