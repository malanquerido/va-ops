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

/** @return array{status: string, observed_at: ?int}|null */
function hoppiePresence(array $clients, string $station, string $callsign, ?string $only = null): ?array
{
    $statuses = [];
    $observedAt = null;
    foreach (Hoppie::forRoute($clients, $only) as $client) {
        $observation = $client->cachedPresenceObservation($station, $callsign);
        $status = $observation['status'] ?? null;
        $statuses[] = $status;
        if ($status === 'online' && isset($observation['checked_at'])) {
            $observedAt = max($observedAt, $observation['checked_at']);
        }
    }
    $status = match (true) {
        in_array('online', $statuses, true) => 'online',
        $statuses === [] || in_array(null, $statuses, true) => null,
        in_array('offline', $statuses, true) => 'offline',
        default => 'station_offline',
    };
    return $status === null ? null : ['status' => $status, 'observed_at' => $observedAt];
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
    if (!empty($flight['vatsim']['no_live_telex']) || !empty($flight['ivao']['no_live_telex'])) {
        return 'This callsign is still associated with a different flight.';
    }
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

function flightNetworks(array $flight, array $sources, ?string $presence, ?int $hoppieObservedAt = null,
    ?string $hoppieCallsign = null): array
{
    foreach ($flight as $data) {
        foreach ($data['preview_sources'] ?? [] as $source => $preview) {
            $flight[$source] ??= ['provisional' => empty($preview['confirmed']), 'position_pending' => true,
                'waiting' => !empty($preview['waiting']), 'listed' => !empty($preview['live']),
                'observed_at' => $preview['observed_at'] ?? null, 'callsign' => $preview['callsign'] ?? null];
        }
    }
    $atcNetwork = match (true) {
        isset($flight['vatsim']) && (!empty($sources['vatsim']) || !empty($flight['vatsim']['waiting'])) => 'vatsim',
        isset($flight['ivao']) && (!empty($sources['ivao']) || !empty($flight['ivao']['waiting'])) => 'ivao',
        default => null,
    };
    $networks = [];
    foreach (['vamsys' => 'vAMSYS', 'vatsim' => 'VATSIM', 'ivao' => 'IVAO',
        'hoppie' => 'Hoppie', 'sayintentions' => 'SayIntentions'] as $key => $label) {
        if ($atcNetwork !== null && in_array($key, ['vatsim', 'ivao'], true) && $key !== $atcNetwork) {
            continue;
        }
        if ($key === 'hoppie') {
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
                : (isset($flight[$key]) && empty($flight[$key]['booking_only']) ? 'Online' : 'Offline');
        } else {
            continue;
        }
        $networks[$key] = ['label' => $label, 'status' => $status];
        $observedAt = $key === 'hoppie' ? $hoppieObservedAt : ($flight[$key]['observed_at'] ?? null);
        $online = $label . ': Online' . (is_int($observedAt) ? ' at ' . gmdate('H:i:s', $observedAt) . ' UTC' : '');
        if ($status === 'Online') {
            $networks[$key]['tooltip'] = $online;
        }
        if (!empty($flight[$key]['waiting'])) {
            $listed = $flight[$key]['listed'] && $status === 'Online';
            $networks[$key] = ['label' => $label, 'status' => $listed ? 'Online' : 'Unknown', 'provisional' => true,
                'tooltip' => ($listed ? $online . ' – ' : $label . ': ')
                    . 'Waiting for a fresh position update. Flight match remains confirmed.'];
            continue;
        }
        if ($key === $atcNetwork && $status === 'Online' && ($flight[$key]['has_flight_plan'] ?? null) === false) {
            $networks[$key]['noPlan'] = true;
            $networks[$key]['tooltip'] .= ' – No flight plan available';
            if (!empty($flight[$key]['provisional'])) {
                $networks[$key]['tooltip'] .= ' – Possible match – waiting for flight plan.';
                continue;
            }
        }
        if ($status === 'Online' && !empty($flight[$key]['position_warning'])) {
            $networks[$key]['provisional'] = true;
            $networks[$key]['tooltip'] .= ' – Positions differ by more than 10 NM. Flight match remains confirmed.';
        } elseif ($status === 'Online' && !empty($flight[$key]['provisional'])) {
            $reason = match (true) {
                !empty($flight[$key]['position_pending']) => 'Waiting for another position update.',
                $key === 'sayintentions' && !isset($flight[$key]['arrival']) =>
                    'SayIntentions has not reported a destination. Showing the booked destination.',
                $key === 'sayintentions' && (!isset($flight[$key]['sample']['phase']) || !empty($flight['vamsys']['booking_only'])) =>
                    'Waiting for Pegasus position and flight confirmation.',
                default => 'Waiting for flight confirmation.',
            };
            $networks[$key]['provisional'] = true;
            $networks[$key]['tooltip'] .= ' – Provisional match. ' . $reason;
        }
    }
    foreach ($networks as $key => &$network) {
        $callsign = $key === 'hoppie' ? $hoppieCallsign : ($flight[$key]['callsign'] ?? null);
        if ($callsign !== null && $callsign !== '') {
            $network['tooltip'] = ($network['tooltip'] ?? ($network['label'] . ': ' . $network['status']))
                . ' – Callsign: ' . $callsign;
        }
    }
    unset($network);
    return $networks;
}

/** @param array<string, string|null>|null $links Tracker links for FLT INFO. */
function renderFlightNetworks(array $networks, ?array $links = null): void
{
    $secondary = array_intersect_key($networks, ['hoppie' => true, 'sayintentions' => true]);
    echo '<div class="flight-networks">';
    foreach (array_filter([array_diff_key($networks, $secondary), $secondary]) as $group) {
        echo '<div>';
        foreach ($group as $key => $network) {
            if ($links === null) {
                renderFlightNetwork(...$network);
                continue;
            }
            $status = $network['status'];
            $url = $status === 'Online' ? ($links[$key] ?? null) : null;
            $tag = $url === null ? 'button' : 'a';
            echo '<', $tag, ' class="flight-connection button" data-state="', strtolower($status), '"';
            if ($url !== null) {
                echo ' href="', escape($url), '" target="_blank" rel="noopener noreferrer"';
            } else {
                $reason = $network['tooltip'] ?? ($network['label'] . ': ' . $status);
                if ($status === 'Online') {
                    $reason = rtrim($reason, '.') . '. Tracking link unavailable.';
                }
                $reason = escape($reason);
                echo ' type="button" disabled title="', $reason, '" data-disabled-reason="', $reason, '"';
            }
            echo '>';
            renderFlightNetwork(...$network);
            echo '</', $tag, '>';
        }
        echo '</div>';
    }
    echo '</div>';
}

function renderFlightNetwork(string $label, string $status, ?string $tooltip = null, bool $noPlan = false, bool $provisional = false): void
{
    $question = $noPlan || $provisional;
    $icon = match ($question ? 'Unconfirmed' : $status) {
        'Online' => '<path d="m4.7 8 2.2 2.2 4.4-4.4"/>',
        'Offline' => '<path d="m5.6 5.6 4.8 4.8m0-4.8-4.8 4.8"/>',
        default => '<path d="M6.3 6.3a1.7 1.7 0 1 1 2.6 1.4c-.6.4-.9.7-.9 1.4m0 1.9v.1"/>',
    };
    echo '<span class="flight-network" data-state="', strtolower($status), '" title="', escape($tooltip ?? ($label . ': ' . $status)), '">',
        escape($label), '<svg', $noPlan ? ' class="missing-plan"' : ($provisional ? ' class="provisional-match"' : ''),
        ' viewBox="0 0 16 16" role="img" aria-label="',
        escape($question ? ($tooltip ?? $status) : $status),
        '" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round" stroke-linejoin="round">',
        '<circle cx="8" cy="8" r="7"/>', $icon, '</svg></span>';
}
