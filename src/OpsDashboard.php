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
    string $telexWarning = '',
): never {
    beginPage();
    navigation($home, $csrf, $actor, $dataOutdated, $acarsView ? 'ACARS' : 'Flights', field($_GET, 'sent') === '1' ? 'TELEX sent.' : '');
    if ($showTelex) {
        echo '<p class="data-health-warning" role="alert" data-telex-warning', $telexWarning === '' ? ' hidden' : '',
            '>', escape($telexWarning), '</p>';
    }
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

function renderOptions(array $options, string $selected): void
{
    foreach ($options as $value => $label) {
        echo '<option value="', escape($value), '"', (string) $value === $selected ? ' selected' : '',
            '>', escape($label), '</option>';
    }
}
