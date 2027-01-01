<?php

declare(strict_types=1);

namespace VaAcars;

const OPS_LOGIN_COOKIE = 'vaops_login';

function denyStaff(OpsAccess $access): never
{
    unset($_SESSION['access'], $_SESSION['verified_actor']);
    opsSignInPage($access, 'This vAMSYS pilot account is not authorized to use OPS.', 403);
}

function opsSignInPage(OpsAccess $access, string $message, int $status = 401): never
{
    if (wantsJson()) {
        page($status, $message);
    }
    $config = opsConfig();
    $pilotAccess = pilotAccessMode($config);
    http_response_code($status);
    beginPage('/');
    echo '<section class="access-portal" aria-labelledby="page-title">';
    renderHeading('Connect with vAMSYS', id: 'page-title');
    if ($message !== 'Sign in with vAMSYS to use OPS.') {
        echo '<p class="access-notice" role="alert">', escape($message), '</p>';
    }
    echo '<div class="access-options', $pilotAccess !== null ? '' : ' access-options-single', '">';
    if ($pilotAccess !== null) {
        echo '<div class="access-option"><h3><svg class="access-role-icon" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">',
            '<path d="M12 3c-1.1 0-1.7 1-1.7 2.2V9L3 13v2l7.3-2.2v4.6L7.5 19v2l4.5-1.4 4.5 1.4v-2l-2.8-1.6v-4.6L21 15v-2l-7.3-4V5.2C13.7 4 13.1 3 12 3Z"/></svg>Pilot</h3>',
            $pilotAccess === 'verify'
                ? '<p>View your next booking and departure briefing, verify your vAMSYS identity and allow next-flight bookings by TELEX. No staff access needed.</p>'
                : '<p>Next-flight booking is currently disabled. You can still manage your existing booking access.</p>',
            '<a class="button access-button" href="', escape($config->vamsysConnectionUrl()), '">',
            $pilotAccess === 'verify' ? 'Sign in as pilot' : 'Manage pilot access', '</a></div>';
    }
    echo '<div class="access-option"><h3><svg class="access-role-icon" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">',
        '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><path d="M12 12 19 5M3 12h2m14 0h2M12 3v2m0 14v2"/><circle cx="12" cy="12" r=".7" fill="currentColor"/><circle cx="15.5" cy="8.5" r=".9" fill="currentColor"/></svg>Dispatch</h3>',
        '<p>Monitor flights, exchange company TELEX and manage operations. For authorized dispatchers and administrators.</p>',
        '<a class="button access-button" href="', escape($access->redirectUri . '?action=login'), '">Sign in to dispatch</a></div>';
    echo '</div></section>';
    endPage();
}

function rejectOpsSession(OpsAccess $access): never
{
    unset($_SESSION['access'], $_SESSION['verified_actor']);
    opsSignInPage($access, 'Your vAMSYS session is no longer valid.');
}

function writeBrowserSessionCookie(string $name, string $value, int $expires): void
{
    $options = session_get_cookie_params();
    unset($options['lifetime']);
    setcookie($name, $value, ['expires' => $expires] + $options);
}

function endOpsBrowserSession(string $cookie, string $url): never
{
    $_SESSION = [];
    session_destroy();
    writeBrowserSessionCookie($cookie, '', 1);
    redirect($url);
}

function startOpsBrowserSession(string $cookie, string $directory, int $lifetime): void
{
    ensureStateDirectory($directory);
    session_name($cookie);
    if (session_id() !== '') {
        $id = field($_COOKIE, $cookie);
        session_id(preg_match('/^[a-zA-Z0-9,-]{1,256}$/D', $id) ? $id : '');
    }
    if (!session_start([
        'save_handler' => 'files',
        'save_path' => $directory,
        'use_strict_mode' => 1,
        'use_only_cookies' => 1,
        'gc_maxlifetime' => $lifetime,
        'gc_probability' => 1,
        'gc_divisor' => 100,
        'cookie_lifetime' => $lifetime,
        'cookie_secure' => 1,
        'cookie_httponly' => 1,
        'cookie_samesite' => 'Lax',
        'cookie_path' => '/',
    ])) {
        throw new \RuntimeException('Could not start the OPS session.');
    }
}

function startOpsSession(Config $config, OpsAccess $access, string $method, string $action): void
{
    if (!isset($_COOKIE[OPS_LOGIN_COOKIE]) && ($method !== 'GET' || $action !== 'login')) {
        opsSignInPage($access, 'Sign in with vAMSYS to use OPS.');
    }
    startOpsBrowserSession(OPS_LOGIN_COOKIE, $config->sessionDirectory(), OpsAccess::SESSION_LIFETIME);
}

function handleOpsSignIn(Config $config, OpsAccess $access, string $method, string $action): void
{
    if ($method === 'GET' && $action === 'login') {
        $state = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        $scope = $config->pilotScope();
        $_SESSION['oauth'] = ['state' => $state, 'verifier' => $verifier, 'expires' => time() + PilotOAuth::AUTHORIZATION_TTL_SECONDS, 'scope' => $scope];
        redirect($access->authorize($state, $verifier, $scope));
    }
    if ($method === 'GET' && (isset($_GET['code']) || isset($_GET['error']) || isset($_GET['state']))) {
        $oauth = $_SESSION['oauth'] ?? [];
        unset($_SESSION['oauth']);
        $code = field($_GET, 'code');
        if (($oauth['expires'] ?? 0) <= time() || $code === '' || strlen($code) > 4096
            || !hash_equals($oauth['state'], field($_GET, 'state')) || isset($_GET['error'])) {
            opsSignInPage($access, 'The vAMSYS sign-in request is invalid or has expired.', 403);
        }
        $session = $access->exchange($code, $oauth['verifier'], $oauth['scope'] ?? null);
        $profile = $access->profile($session['token']);
        $actor = $access->actor($session['token'], $profile);
        if ($actor === null) {
            denyStaff($access);
        }
        if (!session_regenerate_id(true)) {
            throw new \RuntimeException('Could not renew the OPS session ID.');
        }
        $connection = $access->rememberVamsysConsent($session, $profile);
        if ($connection !== null) {
            // Store rotating credentials in one place for the dispatcher and worker.
            $session['pilot_connection'] = $connection;
        }
        $_SESSION = ['access' => $access->sealSession($session, session_id()), 'csrf' => bin2hex(random_bytes(32)),
            'verified_actor' => ['actor' => $actor, 'until' => time() + OpsAccess::ACTOR_CACHE_SECONDS]];
        if ($connection !== null) {
            session_write_close();
            startVamsysConnectionSession($config);
            rememberVamsysConnection($connection);
        }
        redirect($access->redirectUri);
    }
}

/** @return array{array{id: string, name: string, admin: bool, username?: string, airline?: string}, string} Verified actor and CSRF token. */
function authorizeOpsRequest(Config $config, OpsAccess $access, string $method, string $action): array
{
    startOpsSession($config, $access, $method, $action);
    handleOpsSignIn($config, $access, $method, $action);
    $stored = $_SESSION['access'] ?? [];
    if (($stored['expires'] ?? 0) <= time()) {
        unset($_SESSION['access'], $_SESSION['verified_actor']);
        opsSignInPage($access, 'Sign in with vAMSYS to use OPS.');
    }
    $csrf = field($_SESSION, 'csrf');
    if ($method === 'POST' && ($csrf === '' || !hash_equals($csrf, field($_POST, 'csrf')))) {
        page(403, 'Invalid request. Reload the page and try again.');
    }
    if ($method === 'POST' && field($_POST, 'action') === 'logout') {
        endOpsBrowserSession(OPS_LOGIN_COOKIE, $access->redirectUri);
    }

    try {
        $session = $access->unsealSession($stored, session_id());
        if ($session === null) {
            rejectOpsSession($access);
        }
        $renewed = $access->maintainSession($session);
        if ($renewed === null) {
            rejectOpsSession($access);
        }
        $persisted = isset($renewed['pilot_connection']) ? array_diff_key($renewed, ['token' => true]) : $renewed;
        if ($persisted !== $session) {
            unset($_SESSION['verified_actor']);
        }
        if ($persisted !== $session) {
            $_SESSION['access'] = $access->sealSession($persisted, session_id());
        }
        // Settings and all mutations require a fresh authorization decision.
        $cachedActor = $method === 'GET' && $action !== 'settings' ? ($_SESSION['verified_actor'] ?? null) : null;
        $canReuseActor = ($cachedActor['until'] ?? 0) > time();
        $actor = $canReuseActor ? $cachedActor['actor'] : $access->actor($renewed['token']);
    } catch (ApiFailure $error) {
        if (in_array($error->status, [401, 403], true)) {
            rejectOpsSession($access);
        }
        throw $error;
    }
    if ($actor === null) {
        denyStaff($access);
    }
    if (!$canReuseActor) {
        $_SESSION['verified_actor'] = ['actor' => $actor, 'until' => time() + OpsAccess::ACTOR_CACHE_SECONDS];
    }
    $expires = OpsAccess::sessionExpiryAfterRequest($renewed, $method, $action);
    if ($expires > $renewed['expires']) {
        $_SESSION['access']['expires'] = $expires;
        writeBrowserSessionCookie(OPS_LOGIN_COOKIE, session_id(), $expires);
    }
    // Keep the session locked until a personal booking opt-out has detached its credentials.
    if ($method === 'POST' && $action === 'settings' && field($_POST, 'setting') === 'booking_access'
        && field($_POST, 'enabled') !== '1') {
        disablePersonalBookingAccess($access, $actor);
    }
    session_write_close();
    return [$actor, $csrf];
}
