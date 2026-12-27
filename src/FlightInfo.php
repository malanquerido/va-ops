<?php

declare(strict_types=1);

namespace VaAcars;

/** @return array{label: string, tone: string, basis: string}|null */
function flightInfoSchedule(array $vamsys, ?array $timing): ?array
{
    if (in_array($timing['label'] ?? '', ['ELDT', 'ALDT'], true)) {
        return null; // Runway times cannot be compared directly to a gate schedule.
    }
    $arrival = in_array($timing['label'] ?? '', ['ETA', 'ATA'], true);
    $scheduled = $vamsys[$arrival ? 'sta' : 'std'] ?? null;
    $difference = $arrival ? FlightPhase::scheduleDifference($scheduled, $timing['value'])
        : FlightForecast::departureDelay($scheduled, $timing ?? ['value' => $vamsys['atd'] ?? null],
            $vamsys['taxi_out'] ?? Config::DEFAULT_TAXI_OUT);
    if ($difference === null) {
        return null;
    }

    $label = match (true) {
        $difference > 15 => $difference . ' min late',
        $difference < -15 => abs($difference) . ' min early',
        default => 'On time',
    };
    return ['label' => $label, 'tone' => $difference > 15 ? 'pending' : 'success',
        'basis' => match ($timing['label'] ?? '') {
            'ETA', 'ATA' => 'Compared with scheduled arrival (STA)',
            'CTOT' => 'Compared with planned take-off (STD plus taxi-out)',
            default => 'Compared with scheduled departure (STD)',
        }];
}

function flightDestination(array $leg, string $arrival, bool $info = false): string
{
    if (empty($leg['original_arrival'])) {
        return escape($arrival);
    }
    return '<s class="muted">' . escape($leg['original_arrival']) . '</s><br><span class="diversion">'
        . ($info ? 'Diverted to ' : '↳ ') . escape($arrival) . '</span>';
}

function crewLinks(array $leg): string
{
    $links = [];
    foreach ([$leg, $leg['crew']] as $member) {
        [$name, $profile] = activeFlightPilot(['vamsys' => $member], ['vamsys' => true], $member['callsign']);
        $links[] = $profile === null ? escape($name) : '<a target="_blank" rel="noopener noreferrer" href="'
            . escape($profile) . '">' . escape($name) . '</a>';
    }
    return '<span class="crew-links">' . implode('<br>', $links) . '</span>';
}

function flightInfoSquawk(mixed $value): ?string
{
    $code = is_int($value) && $value >= 0 ? sprintf('%04d', $value) : $value;
    return is_string($code) && preg_match('/^[0-7]{4}$/D', $code) ? $code : null;
}

function renderFlightInfo(
    string $callsign,
    array $flight,
    array $sources,
    ?string $station,
    ?string $hoppie,
    int $updated,
    bool $canTelex,
    ?string $flightKey = null,
    ?string $hoppieRoute = null,
    ?string $telexDisabledReason = null,
    bool $showHoppie = true,
): string {
    $model = Flight::fresh($flight, $sources);
    $fresh = $model->row;
    $vamsys = $model->booking;
    $vatsim = $fresh['vatsim'] ?? [];
    $live = $model->atc;
    $si = $model->si;
    $timing = $model->timing();
    $schedule = flightInfoSchedule($vamsys, $timing);
    $departure = $model->departure ?? '—';
    $arrival = $model->arrival ?? '—';
    $progress = $live['sample']['route_progress'] ?? null;
    if ($departure === ($vamsys['departure'] ?? null) && $arrival === ($vamsys['arrival'] ?? null)) {
        $progress = !empty($vamsys['landed']) ? 100 : ($progress ?? $vamsys['route_progress'] ?? null);
    }
    $phase = $model->phase;
    $scheduled = $phase === 'Scheduled';
    $squawk = flightInfoSquawk($live['squawk'] ?? null);
    $assignedSquawk = flightInfoSquawk($live['assigned_squawk'] ?? null);
    $formatNumber = static fn (mixed $value, string $unit): ?string => is_numeric($value) && is_finite((float) $value)
        ? number_format((float) $value) . ' ' . $unit : null;
    $numericName = is_string($vatsim['name'] ?? null) && preg_match('/^\s*\d+\s*$/D', $vatsim['name']);
    $name = ($vamsys['name'] ?? '') ?: ((!$numericName ? ($vatsim['name'] ?? '') : '') ?: ($si['name'] ?? ''));
    $speed = $live['groundspeed'] ?? $vamsys['groundspeed'] ?? null;
    $rules = ($live['flight_rules'] ?? '') ?: ($si['flight_rules'] ?? '');

    ob_start();
    echo '<dialog class="ops-dialog flight-info" aria-labelledby="flight-info-title" data-flight-callsign="', escape($flightKey ?? $callsign), '">',
        '<div class="action-notice-region" role="log" aria-label="Notifications" data-action-notice></div>',
        '<header><h2 id="flight-info-title" tabindex="-1" autofocus>FLT INFO · ', escape($callsign), '</h2><div class="flight-actions">';
    if ($canTelex) {
        composerLink(['aircraft' => $flightKey ?? $callsign], 'TELEX');
    } elseif ($telexDisabledReason !== null) {
        echo '<button type="button" disabled title="', escape($telexDisabledReason), '" data-disabled-reason="',
            escape($telexDisabledReason), '">TELEX</button>';
    }
    echo '<form method="dialog"><button>Close</button></form></div></header>',
        '<div class="flight-info-route"><div><small>Origin</small><strong>', escape($departure), '</strong></div>',
        '<span aria-hidden="true">→</span><div class="flight-info-destination"><small>Destination</small><strong>',
        flightDestination($vamsys, $arrival, true), '</strong></div>';
    if ($scheduled) {
        echo '<progress class="flight-route-progress" max="100" value="0" aria-label="Route progress"></progress>';
    } elseif ($progress !== null) {
        echo '<progress class="flight-route-progress" max="100" value="', (int) $progress,
            '" aria-label="Estimated route progress" title="Estimated route progress: ', (int) $progress, '%"></progress>';
    } else {
        echo '<small class="flight-route-unavailable">Progress unavailable</small>';
    }
    echo '</div><div class="flight-info-status">';
    if ($phase !== null) {
        echo '<span class="message-delivery">', escape($phase), '</span>';
    }
    if (!empty($vamsys['diversion_pending'])) {
        echo '<span class="message-delivery" data-state="pending">Diversion pending</span>';
    }
    if ($schedule !== null) {
        echo '<span class="message-delivery" data-state="', $schedule['tone'], '" title="', escape($schedule['basis']),
            '">', escape($schedule['label']), '</span>';
    }
    if ($squawk === '7700') {
        echo '<span class="message-delivery" data-state="error">Emergency · Squawk 7700</span>';
    }
    if ($fresh === []) {
        echo '<span class="message-delivery" data-state="pending">Live flight details unavailable</span>';
    }
    echo '</div><div class="flight-info-grid flight-weather">';
    foreach (['WX origin' => $departure, 'WX destination' => $arrival] as $heading => $icao) {
        echo '<div class="flight-info-card"><h3>', $heading, '</h3>';
        if (Vatsim::weatherStation($icao)) {
            echo '<p data-metar="', escape($icao), '" aria-live="polite" aria-busy="true" aria-label="METAR ',
                escape($icao), '"></p>';
        } else {
            echo '<p>WX UNAVAIL</p>';
        }
        echo '</div>';
    }
    echo '</div><div class="flight-info-grid">';
    if (isset($vamsys['crew'])) {
        echo '<div class="flight-info-card"><h3>Shared cockpit</h3>', crewLinks($vamsys), '</div>';
    }
    renderFlightInfoFields('Flight plan', [
        'PIC' => isset($vamsys['crew']) ? null : $name,
        'Booked C/S' => ($vamsys['callsign'] ?? $callsign) !== $callsign ? $vamsys['callsign'] : null,
        'Hoppie C/S' => $vamsys['hoppie_callsign'] ?? null,
        'ATC type' => isset($live['aircraft'], $vamsys['aircraft']) && $live['aircraft'] !== $vamsys['aircraft'] ? $live['aircraft'] : null,
        'Aircraft' => $model->aircraft,
        'Registration' => ($vamsys['registration'] ?? '') ?: ($si['registration'] ?? null),
        'Flight rules' => match ($rules) { 'I' => 'IFR', 'V' => 'VFR', default => $rules },
        'Alternate' => $live['alternate'] ?? null,
        'OPS station' => $station,
    ]);
    $offBlocks = FlightForecast::offBlocksAt($fresh);
    $times = ['STD' => $vamsys['std'] ?? null, 'EOBT' => $live['eobt'] ?? $vamsys['eobt'] ?? null, 'TOBT' => $vatsim['tobt'] ?? null,
        'TSAT' => $vatsim['tsat'] ?? null, 'CTOT' => $vatsim['ctot'] ?? null, 'ATD' => $vamsys['atd'] ?? null,
        'AOBT' => $offBlocks === null ? null : gmdate('Hi', $offBlocks) . 'Z',
        'ATOT (observed)' => isset($live['sample']['takeoff_at']) ? gmdate('Hi', $live['sample']['takeoff_at']) . 'Z' : null,
        'STA' => $vamsys['sta'] ?? null];
    if (empty($vamsys['airborne']) && empty($vamsys['landed']) && empty($live['sample']['airborne'])
        && empty($si['sample']['airborne']) && empty($si['sample']['landing_at'])) {
        $times['ETOT'] = FlightForecast::takeoff($fresh);
    }
    $landing = $live['sample']['landing_at'] ?? $si['sample']['landing_at'] ?? null;
    if ($landing !== null) {
        $times['ALDT (observed)'] = gmdate('Hi', $landing) . 'Z';
    }
    if ($timing !== null && !in_array($timing['label'], ['OBT', 'ETA', 'ELDT'], true) && $timing['value'] !== '—') {
        $times[$timing['estimated'] ? 'ALDT (observed)' : $timing['label']] = $timing['value'];
    }
    if (isset($timing['forecast'])) {
        $times['ELDT'] = $timing['forecast']['eldt'];
        $times['EIBT'] = $timing['forecast']['value'];
        $times['Estimate source'] = $timing['forecast']['source'];
        $times['Estimate basis'] = $timing['forecast']['basis'];
    }
    renderFlightInfoFields('Time', $times);
    echo '</div><div class="flight-info-grid">';
    if ($scheduled) {
        echo '<div class="flight-info-card"><h3>Flight data</h3><p class="muted">Flight is scheduled. No live data available.</p></div>';
    } else {
        renderFlightInfoFields('Flight data', [
            'Altitude' => $formatNumber($live['altitude'] ?? $vamsys['altitude'] ?? $si['altitude'] ?? null, 'ft'),
            'Groundspeed' => $formatNumber($speed, 'kt'),
            'Airspeed' => $speed === null ? $formatNumber($si['airspeed'] ?? null, 'kt') : null,
            'Heading' => $formatNumber($live['heading'] ?? $si['heading'] ?? null, '°'),
            'Dist. to dest.' => $formatNumber($vamsys['distance'] ?? $live['sample']['distance'] ?? null, 'NM'),
            'Arrival stand' => isset($vatsim['ukcp']['stand'])
                ? $vatsim['ukcp']['stand'] . ' (UKCP' . (isset($vatsim['ukcp']['source']) ? ' ' . $vatsim['ukcp']['source'] : '') . ')' : null,
            'Current squawk' => $squawk,
            'Assigned squawk' => $assignedSquawk,
            'Assigned squawk (SI)' => $assignedSquawk === null ? flightInfoSquawk($si['assigned_squawk'] ?? null) : null,
        ]);
    }
    echo '<div class="flight-info-communications">';
    renderFlightConnections($callsign, $flight, $sources, $hoppie, $vamsys, $vatsim, $hoppieRoute, $showHoppie);
    renderFlightRadio($callsign, $vatsim['frequencies'] ?? [], isset($fresh['sayintentions']));
    echo '</div></div>';
    $flightPlanText = ['Route' => ($live['route'] ?? '') ?: ($si['route'] ?? ''), 'Remarks' => $live['remarks'] ?? null];
    foreach ($flightPlanText as $heading => $value) {
        $text = is_string($value) ? trim($value) : '';
        if ($text !== '') {
            echo '<div class="flight-info-card flight-info-plan"><h3>', escape($heading), '</h3><p>',
                escape(substr($text, 0, 1024)), '</p></div>';
        }
    }
    if (isset($vamsys['connections'])) {
        $conx = $vamsys['connections'];
        if (!$conx['options']) {
            echo '<div class="flight-info-card flight-info-empty"><h3>Connecting flights</h3><p class="muted">No flights found within 3 hours.</p>';
        } else {
            echo '<div class="flight-info-card flight-info-plan"><h3>Possible connections · ', escape($conx['airport']), '</h3>',
                '<p class="muted"><span title="Estimated in-block time">EIBT</span> <span class="flight-value">', gmdate('Hi', $conx['eta']),
                'Z</span> · Off-block times in UTC · Tight below ', (int) $conx['minimum'], ' min',
                $conx['partial'] ? ' · Partial data' : '', '</p>';
        }
        foreach ($conx['options'] as $out) {
            echo '<p>', gmdate('Hi', $out['at']), 'Z · ', escape($out['callsign']), ' → ', escape($out['to']), ' · ',
                (int) $out['minutes'], ' min', !empty($out['timetable']) ? ' · Timetable' : '', $out['tight'] ? ' <strong class="tight-conx">Tight</strong>' : '', '</p>';
        }
        echo '</div>';
    }
    echo '<p class="muted flight-info-updated">Flight data updated <span class="flight-value">', escape(gmdate('H:i', $updated)), ' UTC</span></p></dialog>';
    return ob_get_clean();
}

function renderFlightConnections(string $callsign, array $flight, array $sources, ?string $hoppie, array $vamsys, array $vatsim,
    ?string $hoppieRoute = null, bool $showHoppie = true): void
{
    $cid = (int) ($vatsim['cid'] ?? 0);
    $flightId = filter_var($vamsys['flight_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $vamsysMap = 'https://vamsys.io/phoenix/flight-center/map';
    $links = [
        'vamsys' => $flightId ? $vamsysMap . '/' . $flightId : $vamsysMap,
        'vatsim' => $cid > 0 ? 'https://vatsim-radar.com/?pilot=' . $cid : null,
        'ivao' => Ivao::trackingUrl($callsign),
        'sayintentions' => 'https://tracker.sayintentions.ai/',
        'hoppie' => $hoppieRoute === null ? null : 'https://www.hoppie.nl/acars/system/callsign.html?' . http_build_query([
            'network' => $hoppieRoute === Hoppie::IVAO ? 'IVAO' : 'VATSIM', 'callsign' => $vamsys['hoppie_callsign'] ?? $callsign,
        ]),
    ];

    echo '<div class="flight-info-card"><h3>Networks</h3><div class="flight-networks">';
    foreach (flightNetworks($flight, $sources, $hoppie, $showHoppie, combineAtcNetworks: false) as $key => $network) {
        $status = $network['status'];
        $url = $status === 'Online' ? ($links[$key] ?? null) : null;
        $tag = $url === null ? 'button' : 'a';
        echo '<', $tag, ' class="flight-connection button" data-state="', escape(strtolower($status)), '"';
        if ($url !== null) {
            echo ' href="', escape($url), '" target="_blank" rel="noopener noreferrer"';
        } else {
            $reason = $status === 'Online' ? ($network['tooltip'] ?? $network['label'] . ': Online') . '. Tracking link unavailable.'
                : ($network['tooltip'] ?? ($network['label'] . ': ' . $status));
            echo ' type="button" disabled title="', escape($reason), '" data-disabled-reason="', escape($reason), '"';
        }
        echo '>';
        renderFlightNetwork(...$network);
        echo '</', $tag, '>';
    }
    echo '</div></div>';
}

function renderFlightRadio(string $callsign, array $frequencies, bool $sayIntentionsOnline): void
{
    echo '<div class="flight-info-card flight-info-radio"><h3>Radio</h3>';
    if ($frequencies === [] && !$sayIntentionsOnline) {
        echo '<p class="muted">No live radio available for this flight.</p></div>';
        return;
    }
    echo '<div class="flight-radio-actions">';
    if ($frequencies !== []) {
        echo '<a class="button flight-connection" href="https://listen.vatsim.net/live/', rawurlencode($callsign),
            '" target="_blank" rel="noopener noreferrer" title="Open this flight in VATSIM Listen">',
            'VATSIM · ', escape(implode(' / ', $frequencies)), ' MHz <span class="radio-available" aria-hidden="true">✓</span></a>';
    }
    if ($sayIntentionsOnline) {
        echo '<a class="button flight-connection" href="https://api.sayintentions.ai/tracker/" target="_blank"',
            ' rel="noopener noreferrer" title="Open the SayIntentions Radio Scanner">SI · Radio Scanner</a>';
    }
    echo '</div></div>';
}

function renderFlightInfoFields(string $heading, array $fields): void
{
    $fields = array_filter($fields, static fn (mixed $value): bool => (is_string($value) && $value !== '') || is_int($value));
    if ($fields === []) {
        return;
    }
    echo '<div class="flight-info-card"><h3>', escape($heading), '</h3><dl>';
    foreach ($fields as $label => $value) {
        $hint = $heading === 'Time' ? match ($label) {
            'STD' => 'Scheduled time of departure',
            'ETD' => 'Estimated time of departure',
            'EOBT' => 'Estimated off-block time',
            'TOBT' => 'Target off-block time',
            'TSAT' => 'Target start-up approval time',
            'CTOT' => 'Calculated take-off time',
            'ETOT' => 'Estimated take-off time',
            'AOBT' => 'Actual off-block time, approximated from first observed movement',
            'ATOT (observed)' => 'Actual take-off time, approximated from network observations',
            'ATD' => 'Actual time of departure reported by vAMSYS',
            'STA' => 'Scheduled time of arrival',
            'ELDT', 'ELDT basis' => 'Estimated landing time',
            'ALDT (observed)' => 'Actual landing time, approximated from network observations',
            'EIBT' => 'Estimated in-block time',
            'ETA', 'ETA basis' => 'Estimated time of arrival',
            'ATA' => 'Actual time of arrival',
            default => null,
        } : null;
        echo '<dt>', $hint === null ? escape($label) : '<span title="' . escape($hint) . '">' . escape($label) . '</span>',
            '</dt>', in_array($label, ['PIC', 'Estimate source', 'Estimate basis'], true) ? '<dd class="flight-text">' : '<dd>',
            escape($value), '</dd>';
    }
    echo '</dl></div>';
}
