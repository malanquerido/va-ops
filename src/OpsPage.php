<?php

declare(strict_types=1);

namespace VaAcars;

function escape(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function page(int $status, string $message, ?string $link = null): never
{
    http_response_code($status);
    if (wantsJson()) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['message' => $message], JSON_THROW_ON_ERROR);
        exit;
    }
    beginPage();
    echo '<p>', escape($message), '</p>';
    if ($link !== null) {
        echo '<p><a class="button nav-button" href="', escape($link), '">Sign in with vAMSYS</a></p>';
    }
    endPage();
}

function opsAppearance(): array
{
    static $appearance;
    if ($appearance === null) {
        try {
            $config = opsConfig();
            $appearance = ['name' => $config->opsName(), 'images' => $config->opsBranding(), 'links' => $config->opsLegalLinks()];
        } catch (\RuntimeException) {
            $appearance = ['name' => 'ACARS & OPS', 'images' => [], 'links' => []];
        }
    }
    return $appearance;
}

function opsVersion(): string
{
    static $version;
    return $version ??= trim((string) @file_get_contents(dirname(__DIR__) . '/VERSION'));
}

function opsAsset(string $url): string
{
    $parts = explode('#', $url, 2);
    [$path, $query] = array_pad(explode('?', $parts[0], 2), 2, '');
    $parameters = array_filter(explode('&', $query), static fn (string $parameter): bool =>
        $parameter !== '' && rawurldecode(explode('=', $parameter, 2)[0]) !== 'v');
    $modified = $path === basename($path) && (str_ends_with($path, '.css') || str_ends_with($path, '.js'))
        ? @filemtime(dirname(__DIR__) . '/httpdocs/' . $path)
        : false;
    $version = $modified === false ? opsVersion() : (string) $modified;
    if ($version !== '') {
        $parameters[] = 'v=' . rawurlencode($version);
    }
    return $path . ($parameters === [] ? '' : '?' . implode('&', $parameters))
        . (isset($parts[1]) ? '#' . $parts[1] : '');
}

function beginPage(string $base = '', bool $pilotOAuth = false, bool $withNavigation = false, bool $simbriefFrame = false): void
{
    ['name' => $name, 'images' => $branding] = opsAppearance();
    $sources = array_unique(array_column(array_filter($branding), 'origin'));
    $imageSource = $sources === [] ? "'none'" : implode(' ', $sources);
    $formSources = $pilotOAuth ? "'self' https://vamsys.io" : "'self'";
    $frameSource = $simbriefFrame ? ' frame-src ' . NextLeg::VAMSYS_OFP_SOURCE . ' ' . NextLeg::SIMBRIEF_PDF_SOURCE . ';' : '';
    header("Content-Security-Policy: default-src 'none'; img-src {$imageSource}; style-src 'self'; script-src 'self'; worker-src 'self'; manifest-src 'self'; connect-src 'self'; form-action {$formSources};{$frameSource} base-uri 'none'; frame-ancestors 'none'");
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">',
        '<meta name="viewport" content="width=device-width, initial-scale=1">',
        '<title>', escape($name), '</title><link rel="stylesheet" href="', escape($base . opsAsset('ops.css')), '">',
        '<link rel="manifest" href="', escape($base . opsAsset('?action=manifest')), '">';
    if (isset($branding['icon'])) {
        $icon = escape(opsAsset($branding['icon']['url']));
        echo '<link rel="icon" href="', $icon, '"><link rel="apple-touch-icon" href="', $icon, '">';
    }
    echo '</head><body data-notification-worker="', escape($base . opsAsset('ops-notifications.js')), '"><main><header class="page-header"><div class="branding">';
    if (isset($branding['logo'])) {
        echo '<a href="', escape($base ?: './'), '" aria-label="OPS home"><img src="', escape(opsAsset($branding['logo']['url'])),
            '" alt="" referrerpolicy="no-referrer"></a>';
    }
    echo '<h1>', escape($name), '</h1></div>', $withNavigation ? '' : '</header>';
}

function renderHeading(string $title, ?int $updated = null, ?string $id = null): void
{
    echo '<header class="heading"><h2 tabindex="-1"', $id === null ? '' : ' id="' . escape($id) . '"',
        '>', escape($title), '</h2>';
    if ($updated !== null) {
        $time = gmdate('H:i', $updated);
        echo '<time class="muted" data-updated-time datetime="', $time, '" title="Last updated (UTC)">', $time, ' UTC</time>';
    }
    echo '</header>';
}

function endPage(string ...$scripts): never
{
    ['name' => $name, 'links' => $links] = opsAppearance();
    echo '<footer class="ops-footer">', escape($name);
    if (($version = opsVersion()) !== '') {
        echo ' ', escape($version);
    }
    echo ' © by <a href="https://github.com/malanquerido">malanquerido</a>';
    foreach ($links as $label => $url) {
        echo ' · <a href="', escape($url), '">', escape($label), '</a>';
    }
    echo '</footer></main>';
    foreach ($scripts as $script) {
        echo '<script src="', escape(opsAsset($script)), '" defer></script>';
    }
    echo '</body></html>';
    exit;
}

function opsManifest(): never
{
    $name = opsConfig()->opsName();
    header('Content-Type: application/manifest+json; charset=UTF-8');
    echo json_encode([
        'name' => $name,
        'short_name' => $name,
        'start_url' => './',
        'scope' => './',
        'display' => 'standalone',
        'background_color' => '#10191e',
        'theme_color' => '#10191e',
    ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function renderActionNotice(string $message = ''): void
{
    echo '<div class="action-notice-region" role="log" aria-label="Notifications" data-action-notice',
        $message === '' ? '' : ' data-initial-success="' . escape($message) . '"', '></div>';
}

/** @return array{unread: int, pendingPireps: bool} */
function opsNavigationStatus(Config $config, bool $pirepsEnabled, string $actor, ?int $unread = null): array
{
    $networks = $config->flightNetworks();
    $unread ??= $networks['vatsim'] || $networks['ivao']
        ? (int) (new OpsLog($config->dataDirectory()))->unread($actor)['count'] : 0;
    return ['unread' => $unread, 'pendingPireps' => $pirepsEnabled && Vamsys::hasPendingPireps(opsCache(), $config->get('VAMSYS_CLIENT_ID'))];
}

function navigation(string $home, string $csrf, array $actor, bool $dataOutdated, string $current, string $notice = '',
    int $refreshSeconds = Settings::DEFAULT_REFRESH_SECONDS, ?int $unread = null): void
{
    $config = opsConfig();
    $settings = new Settings($config->dataDirectory());
    $pirepsEnabled = $settings->pirepsEnabled();
    $status = opsNavigationStatus($config, $pirepsEnabled, $actor['id'], $unread);
    echo '<nav aria-label="Main navigation" data-ops-navigation data-refresh-seconds="', $refreshSeconds, '"><div class="nav-links">';
    $networks = $config->flightNetworks();
    $links = ['Flights' => './flights'];
    if ($networks['vatsim'] || $networks['ivao']) {
        $links['ACARS'] = './acars';
    }
    if ($pirepsEnabled) {
        $links['PIREPs'] = './pireps';
    }
    foreach ($links as $label => $href) {
        $description = match ($label) {
            'ACARS' => $status['unread'] > 0
                ? 'ACARS, ' . $status['unread'] . ' unread TELEX ' . ($status['unread'] === 1 ? 'message' : 'messages') : '',
            'PIREPs' => $status['pendingPireps'] ? 'PIREPs, reports awaiting review' : '',
            default => '',
        };
        echo '<a class="button nav-button" href="', escape($href), '"',
            $current === $label ? ' aria-current="page"' : '',
            $description !== '' ? ' aria-label="' . escape($description) . '" title="' . escape($description) . '"' : '',
            '>', $label;
        if ($label === 'ACARS') {
            echo '<span class="nav-badge" data-nav-unread aria-hidden="true"', $description === '' ? ' hidden' : '',
                '>', $status['unread'] > 99 ? '99+' : $status['unread'], '</span>';
        } elseif ($label === 'PIREPs') {
            echo '<span class="nav-badge nav-badge-dot" data-nav-pireps aria-hidden="true"', $description === '' ? ' hidden' : '', '></span>';
        }
        echo '</a>';
    }
    echo '</div><div class="session-controls">';
    renderWelcome($actor);
    if (pilotAccessMode($config, $settings) !== null) {
        echo '<a class="button nav-button" href="', escape($config->vamsysConnectionUrl()), '" title="Pilot access and next flight">Pilot</a>';
    }
    echo '<a class="button nav-button" href="./settings"', $current === 'Settings' ? ' aria-current="page"' : '', '>Settings</a>';
    renderSignOut($home, $csrf);
    echo '</div></nav></header><div role="status"><p class="data-health-warning" data-data-health', $dataOutdated ? '' : ' hidden',
        '>Data shown may be outdated. If this message persists, please contact your system administrator to check if the cron is running.</p></div>';
    if ($actor['admin']) {
        $release = (new ReleaseUpdates(opsCache()))->available(opsVersion(), $actor['id']);
        if ($release !== null) {
            renderReleaseNotice($release, $home, $csrf, $current);
        }
    }
    renderActionNotice($notice);
}

function renderWelcome(array $actor): void
{
    echo '<span class="welcome">Welcome',
        $actor['name'] === '' ? '' : ', ' . escape($actor['name']),
        $actor['admin'] ? ' <span class="muted">(Admin)</span>' : '', '</span>';
}

function renderSignOut(string $url, string $csrf): void
{
    echo '<form method="post" action="', escape($url),
        '"><input type="hidden" name="csrf" value="', escape($csrf),
        '"><button class="button nav-button" name="action" value="logout">Sign out</button></form>';
}

function renderReleaseNotice(string $release, string $home, string $csrf, string $current): void
{
    echo '<aside class="release-notice" aria-label="Software update"><p>ACARS &amp; OPS ', escape($release),
        ' is available.</p><form method="post" action="', escape($home), '">',
        '<input type="hidden" name="csrf" value="', escape($csrf), '">',
        '<input type="hidden" name="release" value="', escape($release), '">',
        '<input type="hidden" name="return_to" value="', escape($current), '">',
        '<button name="action" value="snooze-release">Later</button>',
        '<a class="button" href="', escape(ReleaseUpdates::url($release)),
        '" target="_blank" rel="noopener noreferrer">Update manually</a>',
        '<button name="action" value="snooze-release" aria-label="Dismiss update notice for 24 hours"',
        ' title="Dismiss for 24 hours">×</button></form></aside>';
}
