<?php

declare(strict_types=1);

namespace VaAcars;

function denyStaff(): never
{
    unset($_SESSION['access'], $_SESSION['verified_actor']);
    page(403, 'This vAMSYS pilot account is not authorized to use OPS.');
}

function writeOpsSessionCookie(string $value, int $expires): void
{
    $options = session_get_cookie_params();
    unset($options['lifetime']);
    setcookie(session_name(), $value, ['expires' => $expires] + $options);
}

function startOpsSession(Config $config, OpsAccess $access, string $method, string $action): void
{
    session_name('VAOPS');
    if (!isset($_COOKIE[session_name()]) && ($method !== 'GET' || $action !== 'login')) {
        page(401, 'Sign in with vAMSYS to use OPS.', $access->redirectUri . '?action=login');
    }
    $sessionDirectory = $config->sessionDirectory();
    if (!is_dir($sessionDirectory) && !@mkdir($sessionDirectory, 0700) && !is_dir($sessionDirectory)) {
        throw new \RuntimeException('Could not create the OPS session directory.');
    }
    if (!session_start([
        'save_handler' => 'files',
        'save_path' => $sessionDirectory,
        'use_strict_mode' => 1,
        'use_only_cookies' => 1,
        'gc_maxlifetime' => OpsAccess::SESSION_LIFETIME,
        'gc_probability' => 1,
        'gc_divisor' => 100,
        'cookie_lifetime' => OpsAccess::SESSION_LIFETIME,
        'cookie_secure' => 1,
        'cookie_httponly' => 1,
        'cookie_samesite' => 'Lax',
    ])) {
        throw new \RuntimeException('Could not start the OPS session.');
    }
}

function handleOpsSignIn(OpsAccess $access, string $method, string $action): void
{
    if ($method === 'GET' && $action === 'login') {
        $state = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        $_SESSION['oauth'] = ['state' => $state, 'verifier' => $verifier, 'expires' => time() + 600];
        redirect($access->authorize($state, $verifier));
    }
    if ($method === 'GET' && (isset($_GET['code']) || isset($_GET['error']) || isset($_GET['state']))) {
        $oauth = $_SESSION['oauth'] ?? [];
        unset($_SESSION['oauth']);
        $code = field($_GET, 'code');
        if (($oauth['expires'] ?? 0) <= time() || $code === '' || strlen($code) > 4096
            || !hash_equals($oauth['state'], field($_GET, 'state')) || isset($_GET['error'])) {
            page(403, 'The vAMSYS sign-in request is invalid or has expired.', $access->redirectUri . '?action=login');
        }
        $session = $access->exchange($code, $oauth['verifier']);
        $actor = $access->actor($session['token']);
        if ($actor === null) {
            denyStaff();
        }
        if (!session_regenerate_id(true)) {
            throw new \RuntimeException('Could not renew the OPS session ID.');
        }
        $_SESSION = ['access' => $session, 'csrf' => bin2hex(random_bytes(32)),
            'verified_actor' => ['actor' => $actor, 'until' => time() + OpsAccess::ACTOR_CACHE_SECONDS]];
        redirect($access->redirectUri);
    }
}

/** @return array{array{id: string, name: string, admin: bool}, string} Verified actor and CSRF token. */
function authorizeOpsRequest(Config $config, OpsAccess $access, string $method, string $action): array
{
    startOpsSession($config, $access, $method, $action);
    handleOpsSignIn($access, $method, $action);
    $session = $_SESSION['access'] ?? [];
    if (($session['expires'] ?? 0) <= time()) {
        unset($_SESSION['access'], $_SESSION['verified_actor']);
        page(401, 'Sign in with vAMSYS to use OPS.', $access->redirectUri . '?action=login');
    }
    $csrf = field($_SESSION, 'csrf');
    if ($method === 'POST' && ($csrf === '' || !hash_equals($csrf, field($_POST, 'csrf')))) {
        page(403, 'Invalid request. Reload the page and try again.');
    }
    if ($method === 'POST' && field($_POST, 'action') === 'logout') {
        $_SESSION = [];
        session_destroy();
        writeOpsSessionCookie('', 1);
        redirect($access->redirectUri);
    }

    try {
        $renewed = $access->maintainSession($session);
        if ($renewed === null) {
            unset($_SESSION['access'], $_SESSION['verified_actor']);
            page(401, 'Your vAMSYS session is no longer valid.', $access->redirectUri . '?action=login');
        }
        if ($renewed !== $session) {
            $_SESSION['access'] = $renewed;
            unset($_SESSION['verified_actor']);
        }
        // Settings and all mutations require a fresh authorization decision.
        $cachedActor = $method === 'GET' && $action !== 'settings' ? ($_SESSION['verified_actor'] ?? null) : null;
        $canReuseActor = ($cachedActor['until'] ?? 0) > time();
        $actor = $canReuseActor ? $cachedActor['actor'] : $access->actor($renewed['token']);
    } catch (ApiFailure $error) {
        if (in_array($error->status, [401, 403], true)) {
            unset($_SESSION['access'], $_SESSION['verified_actor']);
            page(401, 'Your vAMSYS session is no longer valid.', $access->redirectUri . '?action=login');
        }
        throw $error;
    }
    if ($actor === null) {
        denyStaff();
    }
    if (!$canReuseActor) {
        $_SESSION['verified_actor'] = ['actor' => $actor, 'until' => time() + OpsAccess::ACTOR_CACHE_SECONDS];
    }
    $expires = OpsAccess::sessionExpiryAfterRequest($renewed, $method, $action);
    if ($expires > $renewed['expires']) {
        $_SESSION['access']['expires'] = $expires;
        writeOpsSessionCookie(session_id(), $expires);
    }
    session_write_close();
    return [$actor, $csrf];
}
