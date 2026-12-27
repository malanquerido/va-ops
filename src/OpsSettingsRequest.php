<?php

declare(strict_types=1);

namespace VaAcars;

function fleetSettings(
    string $method,
    Settings $settings,
    Vamsys $vamsys,
    string $csrf,
    string $home,
    array $actor,
    bool $dataOutdated,
    array $flightNetworks,
): never {
    $url = './settings';
    $disabledPilotRequests = [];
    foreach (['VATSIM' => 'vatsim', 'IVAO' => 'ivao'] as $command => $network) {
        if (!$flightNetworks[$network]) {
            $disabledPilotRequests[$command] = "Set {$command}_ENABLED=1 in .env to enable this command.";
        }
    }
    if (isset($disabledPilotRequests['VATSIM'])) {
        $disabledPilotRequests['STANDINFO'] = $disabledPilotRequests['VATSIM'];
    }
    $option = field($_POST, 'setting');
    $enabled = field($_POST, 'enabled') === '1';
    if ($method === 'POST' && $option === 'personal') {
        $refresh = field($_POST, 'refresh_seconds');
        try {
            $settings->savePreferences($actor['id'], field($_POST, 'alerts') === '1', field($_POST, 'system_alerts') === '1',
                field($_POST, 'quiet_start'), field($_POST, 'quiet_end'), (int) field($_POST, 'page_size'),
                $refresh === '' ? Settings::DEFAULT_REFRESH_SECONDS : (int) filter_var($refresh, FILTER_VALIDATE_INT));
        } catch (\InvalidArgumentException $error) {
            page(422, $error->getMessage());
        }
        completeSettingsSave($url . '?notice=preferences-saved');
    }
    if (!$actor['admin'] && $method === 'POST') {
        page(403, 'Only OPS admins can change dispatch settings.');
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
        'template-saved' => 'TELEX template saved.',
        'template-deleted' => 'TELEX template deleted.',
        default => '',
    };
    if (!$actor['admin']) {
        renderSettingsHeader($url, $csrf, $home, $actor, $dataOutdated, $notice, $settings);
        endSettings();
    }
    if ($method === 'POST' && $option === 'automatic_acars') {
        $settings->setAutomaticAcars($enabled);
        completeSettingsSave($url, static fn () => renderAutomaticTelexOptions($url, $csrf, $settings, $vamsys, $settings->aircraftPolicy()));
    }
    if ($method === 'POST' && in_array($option, ['telex_toggle', 'telex_text'], true)) {
        try {
            $name = field($_POST, 'telex_name');
            if ($option === 'telex_toggle') {
                if (isset($disabledPilotRequests[$name])) {
                    page(409, $disabledPilotRequests[$name]);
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
        $fleet = $policy['enabled'] ? fleetForSettings($vamsys) : null;
        $registration = field($_POST, 'registration');
        if (!isset($fleet[$registration])
            || !in_array($option, ['selected', 'single_line'], true)
            || !$settings->setAircraftOption($registration, $option, $enabled)) {
            page(409, 'Could not save aircraft setting. Reload Settings and try again.');
        }
        completeSettingsSave($url);
    }

    renderSettingsHeader($url, $csrf, $home, $actor, $dataOutdated, $notice, $settings);
    renderAdminSettings($url, $csrf, $settings, $vamsys, $policy, $disabledPilotRequests);
    endSettings();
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
