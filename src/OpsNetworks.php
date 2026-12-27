<?php

declare(strict_types=1);

namespace VaAcars;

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
    foreach ($flight as $data) {
        foreach ($data['preview_sources'] ?? [] as $source => $child) {
            $flight[$source] ??= ['provisional' => true, 'position_pending' => true];
        }
    }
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
            if (!empty($flight[$key]['provisional'])) {
                $networks[$key]['tooltip'] .= ' – Possible match – waiting for flight plan.';
                continue;
            }
        }
        if ($status === 'Online' && !empty($flight[$key]['position_warning'])) {
            $networks[$key]['provisional'] = true;
            $networks[$key]['tooltip'] = ($networks[$key]['tooltip'] ?? $label . ': Online')
                . ' – Positions differ by more than 10 NM. Flight match remains confirmed.';
        } elseif ($status === 'Online' && !empty($flight[$key]['provisional'])) {
            $reason = $key === 'sayintentions' && !isset($flight[$key]['arrival'])
                ? 'SI has not reported a destination. Showing the booked destination.'
                : 'Waiting for flight confirmation.';
            if (!empty($flight[$key]['position_pending'])) {
                $reason = 'Waiting for another position update.';
            }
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
