<?php

declare(strict_types=1);

namespace VaAcars;

function disablePersonalBookingAccess(OpsAccess $access, array $actor): never
{
    if (!isset($actor['airline'])) {
        page(409, 'Your vAMSYS pilot account could not be identified.');
    }
    try {
        $_SESSION['access'] = $access->withdrawBookingAccess($_SESSION['access'], session_id(), $actor['id'], $actor['airline']);
    } catch (ApiFailure) {
        page(409, 'Could not update booking access. Try again shortly.');
    }
    session_write_close();
    redirect('./settings?notice=booking-access-disabled');
}

function fleetSettings(
    string $method,
    Settings $settings,
    Vamsys $vamsys,
    string $csrf,
    string $home,
    array $actor,
    bool $dataOutdated,
    Config $config,
    Http $http,
): never {
    $url = './settings';
    $unavailable = dispatchSettingBlockers($config);
    $option = field($_POST, 'setting');
    $enabled = field($_POST, 'enabled') === '1';
    if ($method === 'POST' && in_array($option, ['alerts', 'system_alerts'], true)) {
        $settings->saveNotificationPreference($actor['id'], $option, $enabled);
        completeSettingsSave($url);
    }
    if ($method === 'POST' && $option === 'personal') {
        $refresh = field($_POST, 'refresh_seconds');
        try {
            $settings->savePreferences($actor['id'], field($_POST, 'quiet_start'), field($_POST, 'quiet_end'), (int) field($_POST, 'page_size'),
                $refresh === '' ? Settings::DEFAULT_REFRESH_SECONDS : (int) filter_var($refresh, FILTER_VALIDATE_INT));
        } catch (\InvalidArgumentException $error) {
            page(422, $error->getMessage());
        }
        completeSettingsSave($url . '?notice=preferences-saved');
    }
    $nextEnabled = !isset($unavailable['NEXT']) && $settings->telexEnabled('NEXT');
    if ($method === 'POST' && $option === 'booking_access') {
        if (!isset($actor['airline'])) {
            page(409, 'Your vAMSYS pilot account could not be identified.');
        }
        $connections = new VamsysPilotConnections($config);
        if (!$nextEnabled) {
            page(409, 'Next flight booking is disabled.');
        }
        $grant = $connections->connection($actor['id'], $actor['airline']);
        if (Config::hasNextPilotScopes($grant['scope'] ?? '')) {
            redirect($url);
        }
        startVamsysConnectionSession($config);
        beginVamsysConsent($config, PilotOAuth::configured($http, $config), $actor);
    }
    $nextConnected = isset($actor['airline'])
        ? Config::hasNextPilotScopes((new VamsysPilotConnections($config))->connection($actor['id'], $actor['airline'])['scope'] ?? '') : null;
    if (!$actor['admin'] && $method === 'POST') {
        page(403, 'Only OPS admins can change dispatch settings.');
    }
    if ($method === 'POST' && in_array($option, ['pireps_enabled', 'pireps_admins_only'], true)) {
        $settings->setPirepOption($option, $enabled);
        if ($option === 'pireps_enabled') {
            redirect($url . '?notice=pireps-saved#pirep-settings');
        }
        completeSettingsSave($url . '?notice=pireps-saved#pirep-settings');
    }
    if ($method === 'POST' && in_array($option, ['save_template', 'delete_template'], true)) {
        $id = max(0, (int) field($_POST, 'template_id'));
        try {
            if ($option === 'delete_template') {
                $settings->deleteTemplate($id);
                $id = 0;
            } else {
                $id = $settings->saveTemplate($id, field($_POST, 'title'), field($_POST, 'body'));
            }
        } catch (\InvalidArgumentException $error) {
            page(422, $error->getMessage());
        }
        $notice = $option === 'delete_template' ? 'template-deleted' : 'template-saved';
        redirect($url . '?template=' . $id . '&notice=' . $notice . '#telex-templates');
    }
    $notice = match (field($_GET, 'notice')) {
        'preferences-saved' => 'Preferences saved.',
        'pireps-saved' => 'PIREP settings saved.',
        'template-saved' => 'TELEX template saved.',
        'template-deleted' => 'TELEX template deleted.',
        'booking-access-enabled' => 'vAMSYS booking access enabled.',
        'booking-access-disabled' => 'vAMSYS booking access disabled.',
        default => '',
    };
    if (!$actor['admin']) {
        renderSettingsHeader($url, $csrf, $home, $actor, $dataOutdated, $notice, $settings, $nextConnected, $nextEnabled);
        endSettings();
    }
    if ($method === 'POST' && $option === 'automatic_acars') {
        rejectUnavailableSetting($unavailable, $option);
        $settings->setAutomaticAcars($enabled);
        completeSettingsSave($url, static fn () => renderAutomaticTelexOptions($url, $csrf, $settings, $vamsys, $settings->aircraftPolicy(), $unavailable));
    }
    if ($method === 'POST' && in_array($option, ['telex_toggle', 'telex_text'], true)) {
        try {
            $name = field($_POST, 'telex_name');
            if ($option === 'telex_toggle') {
                if ($name !== 'NEXT' || $enabled) {
                    rejectUnavailableSetting($unavailable, $name);
                }
                $settings->setTelexEnabled($name, $enabled);
            } else {
                $settings->saveTelexText($name, field($_POST, 'telex_text'));
            }
        } catch (\InvalidArgumentException $error) {
            page(422, $error->getMessage());
        }
        completeSettingsSave($url);
    }
    if ($method === 'POST' && $option === 'fleet_filter') {
        rejectUnavailableSetting($unavailable, $option);
        if ($enabled) {
            try {
                $vamsys->aircraft();
            } catch (ApiFailure) {
                page(503, 'Could not enable the filter. The vAMSYS fleet is unavailable.');
            }
        }
        $settings->setFleetFilter($enabled);
        completeSettingsSave($url, static fn () => renderFleetOptions($url, $csrf, $vamsys, $settings->aircraftPolicy()));
    }

    $policy = $settings->aircraftPolicy();
    if ($method === 'POST' && $option === 'refresh_fleet') {
        rejectUnavailableSetting($unavailable, 'fleet_filter');
        if (!$policy['enabled']) {
            page(409, 'Enable the aircraft filter before refreshing the fleet.');
        }
        try {
            $vamsys->aircraft(refresh: true);
        } catch (ApiFailure $error) {
            $retry = $vamsys->fleetStatus()['retry_in'];
            if ($retry > 0) {
                header('Retry-After: ' . $retry);
            }
            page($error->status === 429 ? 429 : 503, 'Could not refresh the fleet. Try again when Refresh fleet is available.');
        }
        completeSettingsSave($url, static fn () => renderFleetOptions($url, $csrf, $vamsys, $policy));
    }

    if ($method === 'POST') {
        rejectUnavailableSetting($unavailable, 'fleet_filter');
        $fleet = $policy['enabled'] ? fleetForSettings($vamsys) : null;
        $registration = field($_POST, 'registration');
        if (!isset($fleet[$registration])
            || !in_array($option, ['selected', 'single_line'], true)
            || !$settings->setAircraftOption($registration, $option, $enabled)) {
            page(409, 'Could not save aircraft setting. Reload Settings and try again.');
        }
        completeSettingsSave($url);
    }

    renderSettingsHeader($url, $csrf, $home, $actor, $dataOutdated, $notice, $settings, $nextConnected, $nextEnabled);
    renderAdminSettings($url, $csrf, $settings, $vamsys, $policy, $unavailable);
    endSettings();
}

/** @return array<string, string> Reasons a configured feature is unavailable. */
function dispatchSettingBlockers(Config $config): array
{
    $reasons = [];
    $feeds = $config->flightNetworks();
    $hoppie = $config->hoppieNetworks();
    if ($hoppie === []) {
        $reason = 'Set HOPPIE_LOGON_VATSIM or HOPPIE_LOGON_IVAO in .env.';
        $reasons = array_fill_keys(
            [...array_keys(Settings::TELEX_REPLIES), ...array_keys(Settings::AUTOMATIC_TELEX), 'automatic_acars', 'fleet_filter'],
            $reason,
        );
    }
    foreach (['VATSIM', 'IVAO'] as $network) {
        if (!$feeds[strtolower($network)]) {
            $reasons[$network] ??= "Set {$network}_ENABLED=1 in .env.";
        }
    }
    if (!$feeds['vatsim'] || !in_array(Hoppie::VATSIM, $hoppie, true)) {
        $reason = 'Set VATSIM_ENABLED=1 and HOPPIE_LOGON_VATSIM in .env.';
        foreach (['STANDINFO', 'stand_updates', 'viff'] as $name) {
            $reasons[$name] = $reason;
        }
    }
    if (!$config->operationsReadScope()) {
        foreach (['CONX', 'arrival_info', 'pegasus_reminder', 'stand_updates', 'fleet_filter'] as $name) {
            $reasons[$name] ??= 'Include ops:read in VAMSYS_SCOPE in .env.';
        }
    }
    $next = $config->nextLegCommandBlocker();
    if ($next !== null) {
        $reasons['NEXT'] = $next;
    }
    return $reasons;
}

function rejectUnavailableSetting(array $unavailable, string $name): void
{
    if (isset($unavailable[$name])) {
        page(409, $unavailable[$name]);
    }
}

function completeSettingsSave(string $url, ?\Closure $render = null): never
{
    if (wantsJson()) {
        if ($render !== null) {
            ob_start();
            $render();
            respond(['html' => ob_get_clean()]);
        }
        http_response_code(204);
        exit;
    }
    redirect($url);
}

function fleetForSettings(Vamsys $vamsys): ?array
{
    try {
        return $vamsys->aircraft();
    } catch (ApiFailure) {
        return null;
    }
}
