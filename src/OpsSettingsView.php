<?php

declare(strict_types=1);

namespace VaAcars;

function renderSettingsHeader(
    string $url, string $csrf, string $home, array $actor, bool $dataOutdated, string $notice, Settings $settings,
    ?bool $nextConnected, bool $nextEnabled,
): void {
    beginPage(pilotOAuth: $nextConnected !== null && $nextEnabled);
    $preferences = $settings->preferences($actor['id']);
    navigation($home, $csrf, $actor, $dataOutdated, 'Settings', $notice, $preferences['refresh_seconds']);
    renderPersonalSettings($url, $csrf, $preferences, $nextConnected, $nextEnabled);
}

function renderAdminSettings(
    string $url, string $csrf, Settings $settings, Vamsys $vamsys, array $policy, array $unavailable,
): void {
    echo '<div class="admin-heading"><h2>Admin settings</h2></div>';
    echo '<section id="pirep-settings"><h2>PIREPs</h2><div class="settings-toggles">';
    settingsCheckbox($url, $csrf, 'pireps_enabled', $settings->pirepsEnabled(), 'Show PIREPs management');
    settingsCheckbox($url, $csrf, 'pireps_admins_only', $settings->pirepsAdminsOnly(), 'Allow only admins to manage PIREPs');
    echo '</div></section>';
    renderTemplateSettings($url, $csrf, $settings->templates());
    echo '<section><h2>Pilot requests</h2><p>Choose which commands receive a reply. ARRINFO and DEPINFO remarks also apply to automatic messages.</p>',
        '<div class="telex-settings">';
    foreach (Settings::TELEX_REPLIES as $name => $description) {
        if (isset($unavailable[$name])) {
            renderDisabledSetting($description, $unavailable[$name], command: $name);
            continue;
        }
        if ($name === 'METAR') {
            renderDisabledSetting($description, 'METAR requests are always available on configured TELEX routes.', checked: true, command: $name);
            continue;
        }
        $text = match ($name) {
            'ARRINFO' => 'arr_remark',
            'DEPINFO' => 'dep_remark',
            default => isset(Settings::TELEX_TEXT[$name]) ? $name : null,
        };
        renderTelexSetting($url, $csrf, $settings, $name, $description, $text);
    }
    echo '</div></section>';
    echo '<section><h2>Automatic TELEX</h2>';
    settingsCheckbox($url, $csrf, 'automatic_acars', $policy['active'], 'Enable automatic TELEX',
        reason: $unavailable['automatic_acars'] ?? null);
    echo '<div id="automatic-telex-options" class="fleet-options">';
    renderAutomaticTelexOptions($url, $csrf, $settings, $vamsys, $policy, $unavailable);
    echo '</div></section>';
}

function renderAutomaticTelexOptions(
    string $url, string $csrf, Settings $settings, Vamsys $vamsys, array $policy, array $unavailable = [],
): void
{
    if (!$policy['active']) {
        return;
    }
    echo '<p>These controls apply to messages initiated by OPS. Pilot requests have their own settings.</p>';
    foreach (Settings::AUTOMATIC_TELEX as $name => $label) {
        if (isset($unavailable[$name])) {
            renderDisabledSetting('Send ' . $label, $unavailable[$name]);
        } else {
            renderTelexSetting($url, $csrf, $settings, $name, 'Send ' . $label);
        }
    }
    settingsCheckbox($url, $csrf, 'fleet_filter', $policy['enabled'], 'Send automated TELEX only to selected vAMSYS aircraft',
        reason: $unavailable['fleet_filter'] ?? null);
    echo '<div id="fleet-eligibility">';
    if (!isset($unavailable['fleet_filter'])) {
        renderFleetOptions($url, $csrf, $vamsys, $policy);
    }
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

function settingLabel(string $label, ?string $command = null): string
{
    if ($command === null) {
        return escape($label);
    }
    $code = static fn (string $contents): string => '<code class="telex-text">' . $contents . '</code>';
    $syntax = match ($command) {
        'LOGON' => $code('LOGON') . ' / ' . $code('START'),
        'METAR', 'NEXT' => $code(escape($command) . ' <var>ICAO</var>'),
        'DLY' => $code('DLY <var>m REASON</var>'),
        default => $code(escape($command)),
    };
    return '<span>' . $syntax . ' ' . escape($label) . '</span>';
}

function renderDisabledSetting(string $label, string $reason, bool $checked = false, ?string $command = null): void
{
    $reason = escape($reason);
    echo '<label class="filter-toggle" title="', $reason, '"><input type="checkbox" disabled',
        $checked ? ' checked' : '', ' data-disabled-reason="', $reason, '"> ', settingLabel($label, $command), '</label>';
}

function settingsCheckbox(
    string $url,
    string $csrf,
    string $option,
    bool $checked,
    string $label,
    string $registration = '',
    ?string $reason = null,
): void {
    if ($reason !== null) {
        renderDisabledSetting($label, $reason);
        return;
    }
    $master = $registration === '';
    $target = match ($option) {
        'automatic_acars' => 'automatic-telex-options',
        'fleet_filter' => 'fleet-eligibility',
        default => null,
    };
    $mode = $target !== null ? 'fragment' : ($option === 'pireps_enabled' ? 'navigate' : 'inline');
    echo '<form method="post" class="setting" data-save="', $mode, '"',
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

function renderPersonalSettings(
    string $url, string $csrf, array $preferences, ?bool $nextConnected = null, bool $nextEnabled = false,
): void
{
    echo '<section><h2>Personal settings</h2>',
        '<div class="personal-settings"><div class="settings-fields"><div class="settings-toggles">';
    if ($nextConnected !== null) {
        $label = 'Allow creation of vAMSYS bookings for me';
        if (!$nextConnected && !$nextEnabled) {
            renderDisabledSetting($label, 'Next flight booking is disabled.');
        } else {
            echo '<form method="post" class="setting" data-save="navigate" data-pending="Updating booking access…" action="', escape($url), '">',
                '<input type="hidden" name="csrf" value="', escape($csrf), '">',
                '<input type="hidden" name="setting" value="booking_access">',
                '<label class="filter-toggle"><input type="checkbox" name="enabled" value="1"', $nextConnected ? ' checked' : '',
                '> ', escape($label), '</label><noscript><button>Save booking access</button></noscript></form>';
        }
    }
    if (field($_GET, 'notice') === 'booking-access-denied') {
        echo '<p role="alert">Booking access was not granted. Sign in with the same vAMSYS pilot account and approve the booking permissions.</p>';
    }
    settingsCheckbox($url, $csrf, 'alerts', (bool) $preferences['alerts'], 'Show unread message count in the browser tab');
    settingsCheckbox($url, $csrf, 'system_alerts', (bool) $preferences['system_alerts'], 'Show system notifications for new messages');
    echo '</div><p class="muted">System notifications require permission on this device and an open Flights or ACARS page.</p>',
        '<button type="button" data-notification-permission>Allow notifications on this device</button>',
        '<p class="action-status" data-notification-status role="status"></p></div>',
        '<form method="post" class="settings-fields" data-save="inline"',
        ' data-pending="Saving preferences…" data-success="Preferences saved." action="', escape($url),
        '"><input type="hidden" name="csrf" value="', escape($csrf),
        '"><input type="hidden" name="setting" value="personal">',
        '<fieldset><legend>Quiet hours (local device time)</legend><div class="form-pair">',
        '<label>From<span class="temporal-field"><input type="time" name="quiet_start" value="', escape($preferences['quiet_start']), '"></span></label>',
        '<label>Until<span class="temporal-field"><input type="time" name="quiet_end" value="', escape($preferences['quiet_end']), '"></span></label>',
        '</div><p class="muted">Leave both times empty to disable quiet hours.</p></fieldset>',
        '<div class="form-pair"><label>Results per page<select name="page_size">';
    $sizes = [];
    foreach (Settings::PAGE_SIZES as $size) {
        $sizes[$size] = $size . ' results';
    }
    renderOptions($sizes, (string) $preferences['page_size']);
    echo '</select></label><label>App refresh rate<select name="refresh_seconds">';
    $rates = [];
    foreach (Settings::REFRESH_INTERVALS as $seconds) {
        $rates[$seconds] = $seconds . ' seconds';
    }
    renderOptions($rates, (string) $preferences['refresh_seconds']);
    echo '</select></label></div><div class="personal-save"><button>Save preferences</button></div></form></div></section>';
}

function renderTemplateSettings(string $url, string $csrf, array $templates): void
{
    $byId = array_column($templates, null, 'id');
    $selected = $byId[(int) field($_GET, 'template')] ?? (isset($_GET['template']) ? null : ($templates[0] ?? null));
    $id = $selected['id'] ?? 0;
    echo '<section id="telex-templates"><h2>TELEX templates</h2>',
        '<p class="muted">Templates are shared with OPS staff.</p>',
        '<form method="post" class="template-editor" data-template-editor data-save="navigate" data-pending="Updating templates…" action="',
        escape($url), '"><input type="hidden" name="csrf" value="', escape($csrf),
        '"><input type="hidden" name="template_id" value="', $id, '">',
        '<label class="template-list">Templates<select data-template-list size="8"><option value="0"',
        $id === 0 ? ' selected' : '', '>-- Create new template --</option>';
    foreach ($templates as $template) {
        echo '<option value="', $template['id'], '" data-text="', escape($template['body']), '"',
            $id === $template['id'] ? ' selected' : '', '>', escape($template['title']), '</option>';
    }
    echo '</select></label><div class="template-fields settings-fields">',
        '<label>Title<input name="title" maxlength="80" required value="', escape($selected['title'] ?? ''), '"></label>',
        '<label>Text<textarea class="telex-text" name="body" cols="', Hoppie::TELEX_LINE_WIDTH, '" rows="4" maxlength="',
        OpsLog::manualTelexBodyLimit(false), '" required>',
        escape($selected['body'] ?? ''), '</textarea></label>',
        '<div class="button-row"><button name="setting" value="save_template">Save template</button>',
        '<button class="delete-button" name="setting" value="delete_template" data-delete-template formnovalidate',
        ' data-confirm="Permanently delete this TELEX template?" title="Delete template"', $id ? '' : ' hidden',
        '><span class="trash-icon" aria-hidden="true"></span>Delete template</button></div>',
        '</div></form></section>';
}

function renderTelexSetting(string $url, string $csrf, Settings $settings, string $name, string $label, ?string $text = null): void
{
    $controls = '<input type="hidden" name="csrf" value="' . escape($csrf) . '">';
    echo '<div class="telex-setting-row" id="telex-', escape($name), '">',
        '<form method="post" class="setting" data-save="inline" data-pending="Saving…" action="', escape($url), '">',
        $controls, '<input type="hidden" name="setting" value="telex_toggle">',
        '<input type="hidden" name="telex_name" value="', escape($name), '">',
        '<label class="filter-toggle"><input type="checkbox" name="enabled" value="1"',
        $settings->telexEnabled($name) ? ' checked' : '', '> ', settingLabel($label, isset(Settings::TELEX_REPLIES[$name]) ? $name : null), '</label>',
        '<noscript><button type="submit">Save</button></noscript></form>';
    if ($text !== null) {
        $caption = match ($text) {
            'HELP' => 'Intro text',
            'arr_remark', 'dep_remark' => 'Remark',
            default => 'Reply text',
        };
        echo '<form method="post" class="telex-text-setting" data-save="inline" data-pending="Saving…" action="', escape($url), '">',
            $controls, '<input type="hidden" name="setting" value="telex_text">',
            '<input type="hidden" name="telex_name" value="', escape($text), '">',
            '<label>', escape($caption), '<input class="telex-text" type="text" name="telex_text" data-telex-field maxlength="',
            Settings::TELEX_TEXT[$text]['limit'], '" spellcheck="false" value="', escape($settings->telexText($text)), '"></label>',
            '<button type="submit">Save</button></form>';
    }
    echo '</div>';
}

function endSettings(): never
{
    endPage('ops-disabled.js', 'ops-feedback.js', 'ops-telex.js', 'settings.js', 'ops.js');
}
