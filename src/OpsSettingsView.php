<?php

declare(strict_types=1);

namespace VaAcars;

function renderSettingsHeader(
    string $url, string $csrf, string $home, array $actor, bool $dataOutdated, string $notice, Settings $settings,
): void {
    beginPage();
    navigation($home, $csrf, $actor, $dataOutdated, 'Settings', $notice);
    renderPersonalSettings($url, $csrf, $settings->preferences($actor['id']));
}

function renderAdminSettings(
    string $url, string $csrf, Settings $settings, Vamsys $vamsys, array $policy, array $disabledPilotRequests,
): void {
    echo '<div class="admin-heading"><h2>Admin settings</h2></div>';
    renderTemplateSettings($url, $csrf, $settings->templates());
    echo '<section><h2>Pilot requests</h2><p>Choose which commands receive a reply. ARRINFO and DEPINFO remarks also apply to automatic messages.</p>',
        '<div class="telex-settings">';
    foreach (Settings::TELEX_REPLIES as $name => $description) {
        if (isset($disabledPilotRequests[$name])) {
            $reason = escape($disabledPilotRequests[$name]);
            echo '<label class="filter-toggle"><input type="checkbox" disabled title="', $reason,
                '" data-disabled-reason="', $reason, '"> ', escape($name . ' · ' . $description), '</label>';
            continue;
        }
        if ($name === 'METAR') {
            echo '<label class="filter-toggle"><input type="checkbox" checked disabled aria-label="METAR requests"',
                ' data-disabled-reason="METAR requests are always available and cannot be disabled.">',
                'METAR ICAO · Airport weather <span class="muted">Always available</span></label>';
            continue;
        }
        $text = match ($name) {
            'ARRINFO' => 'arr_remark',
            'DEPINFO' => 'dep_remark',
            default => isset(Settings::TELEX_TEXT[$name]) ? $name : null,
        };
        renderTelexSetting($url, $csrf, $settings, $name, $name . ' · ' . $description, $text);
    }
    echo '</div></section>';
    echo '<section><h2>Automatic TELEX</h2>';
    settingsCheckbox($url, $csrf, 'automatic_acars', $policy['active'], 'Enable automatic TELEX');
    echo '<div id="automatic-telex-options" class="fleet-options">';
    renderAutomaticTelexOptions($url, $csrf, $settings, $vamsys, $policy);
    echo '</div></section>';
}

function renderAutomaticTelexOptions(string $url, string $csrf, Settings $settings, Vamsys $vamsys, array $policy): void
{
    if (!$policy['active']) {
        return;
    }
    echo '<p>These controls apply to messages initiated by OPS. Pilot requests have their own settings.</p>';
    foreach (Settings::AUTOMATIC_TELEX as $name => $label) {
        renderTelexSetting($url, $csrf, $settings, $name, 'Send ' . $label);
    }
    settingsCheckbox($url, $csrf, 'fleet_filter', $policy['enabled'], 'Send automated TELEX only to selected vAMSYS aircraft');
    echo '<div id="fleet-eligibility">';
    renderFleetOptions($url, $csrf, $vamsys, $policy);
    echo '</div>';
}

function renderFleetOptions(string $url, string $csrf, Vamsys $vamsys, array $policy): void
{
    if (!$policy['enabled']) {
        echo '<p>Automatic messages can go to any aircraft with a matching company callsign, subject to the message rules.</p>';
        return;
    }
    $fleet = fleetForSettings($vamsys);
    $fleetStatus = $vamsys->fleetStatus();
    $loadedAt = $fleetStatus['loaded_at'];
    $retry = $fleetStatus['retry_in'];
    echo '<div class="fleet-eligibility"><h3>Select eligible aircraft</h3>',
        '<p>Use “Activate” to make a registration eligible for automatic messages. With no aircraft selected, automatic messages are paused. Changes save as you make them.</p>',
        '<form method="post" class="fleet-tools" data-save="fragment" data-target="fleet-eligibility"',
        ' data-pending="Refreshing fleet…" data-success="Fleet refreshed." action="', escape($url),
        '"><input type="hidden" name="csrf" value="', escape($csrf),
        '"><input type="hidden" name="setting" value="refresh_fleet">',
        '<button type="submit" aria-label="Refresh fleet" data-cooldown="', $retry, '"',
        $retry > 0 ? ' disabled' : '', '>Refresh fleet</button>',
        '<p class="muted">',
        $loadedAt === null ? 'Fleet has not loaded yet.' : 'Fleet last loaded ' . escape(gmdate('Y-m-d H:i:s', $loadedAt)) . ' UTC',
        '</p></form>';
    if ($fleet === null) {
        echo '<p role="status">The vAMSYS fleet could not be loaded. Existing selections are still in effect.</p>';
    } elseif ($fleet === []) {
        echo '<p>No aircraft found in vAMSYS.</p>';
    } else {
        echo '<div class="table-wrap"><table class="responsive-table" role="table"><thead><tr><th>Registration</th><th>Aircraft</th>',
            '<th>Fleet type</th><th>Activate</th><th>Single-line</th></tr></thead><tbody>';
        foreach ($fleet as $registration => $aircraft) {
            $registration = (string) $registration;
            $preferences = $policy['aircraft'][$registration] ?? [];
            $type = $aircraft['type'];
            if ($aircraft['code'] !== '' && $aircraft['code'] !== $type) {
                $type .= ' (' . $aircraft['code'] . ')';
            }
            echo '<tr><th scope="row">', escape($registration), '</th><td data-label="Aircraft">', escape($aircraft['name']),
                '</td><td data-label="Fleet type">', escape($type), '</td><td data-label="Activate">';
            settingsCheckbox($url, $csrf, 'selected', $preferences['selected'] ?? false,
                "Activate automatic TELEX for {$registration}", $registration);
            echo '</td><td data-label="Single-line">';
            settingsCheckbox($url, $csrf, 'single_line', $preferences['single_line'] ?? false,
                "Use single-line TELEX for {$registration}", $registration);
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</div>';
}

function settingsCheckbox(
    string $url,
    string $csrf,
    string $option,
    bool $checked,
    string $label,
    string $registration = ''
): void {
    $master = $registration === '';
    $target = match ($option) {
        'automatic_acars' => 'automatic-telex-options',
        'fleet_filter' => 'fleet-eligibility',
        default => null,
    };
    echo '<form method="post" class="setting" data-save="', $target === null ? 'inline' : 'fragment', '"',
        $target === null ? '' : ' data-target="' . $target . '"', ' data-pending="', match ($option) {
            'fleet_filter' => 'Updating filter…',
            default => 'Saving…',
        },
        '" action="', escape($url), '"><input type="hidden" name="csrf" value="', escape($csrf),
        '"><input type="hidden" name="setting" value="', escape($option),
        '"><input type="hidden" name="registration" value="', escape($registration), '">';
    if ($master) {
        echo '<label class="filter-toggle">';
    }
    echo '<input type="checkbox" name="enabled" value="1" aria-label="', escape($label), '"',
        $target === null ? '' : ' aria-controls="' . $target . '"',
        $checked ? ' checked' : '', '>';
    if ($master) {
        echo escape($label), '</label>';
    }
    echo '<noscript><button type="submit">Save</button></noscript></form>';
}
