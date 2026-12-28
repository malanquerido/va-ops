<?php

declare(strict_types=1);

namespace VaAcars;

function denyStaff(): never
{
    unset($_SESSION['access'], $_SESSION['verified_actor']);
    page(403, 'This vAMSYS pilot account is not authorized to use OPS.');
}

function opsSignInPage(OpsAccess $access, string $message): never
{
    page(401, $message, $access->redirectUri . '?action=login');
}

function rejectOpsSession(OpsAccess $access): never
{
    unset($_SESSION['access'], $_SESSION['verified_actor']);
    opsSignInPage($access, 'Your vAMSYS session is no longer valid.');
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
        opsSignInPage($access, 'Sign in with vAMSYS to use OPS.');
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

function beginOpsOAuth(Config $config, OpsAccess $access, ?string $verifyPilot = null): never
{
    $state = bin2hex(random_bytes(32));
    $verifier = bin2hex(random_bytes(32));
    $scope = $verifyPilot !== null ? Config::nextPilotScope() : $config->pilotScope();
    $_SESSION['oauth'] = ['state' => $state, 'verifier' => $verifier, 'expires' => time() + 600,
        'scope' => $scope, 'verify_pilot' => $verifyPilot];
    redirect($access->authorize($state, $verifier, $scope));
}

function handleOpsSignIn(Config $config, OpsAccess $access, string $method, string $action): void
{
    if ($method === 'GET' && $action === 'login') {
        beginOpsOAuth($config, $access);
    }
    if ($method === 'GET' && (isset($_GET['code']) || isset($_GET['error']) || isset($_GET['state']))) {
        $oauth = $_SESSION['oauth'] ?? [];
        unset($_SESSION['oauth']);
        $code = field($_GET, 'code');
        if (($oauth['expires'] ?? 0) <= time() || !hash_equals($oauth['state'], field($_GET, 'state'))) {
            page(403, 'The vAMSYS sign-in request is invalid or has expired.', $access->redirectUri . '?action=login');
        }
        $verifyPilot = $oauth['verify_pilot'] ?? null;
        if ($code === '' || strlen($code) > 4096 || isset($_GET['error'])) {
            if ($verifyPilot !== null) {
                redirect('/settings?notice=next-scopes-unverified');
            }
            page(403, 'The vAMSYS sign-in request is invalid or has expired.', $access->redirectUri . '?action=login');
        }
        $previousSession = $_SESSION['access'] ?? [];
        if ($verifyPilot !== null && min($previousSession['expires'] ?? 0, $previousSession['absolute_expiry'] ?? 0) <= time()) {
            opsSignInPage($access, 'Sign in to OPS before verifying NEXT permissions.');
        }
        try {
            $session = $access->exchange($code, $oauth['verifier'], $oauth['scope'] ?? null);
            $profile = $access->profile($session['token']);
            $actor = $access->actor($session['token'], $profile);
        } catch (ApiFailure $error) {
            if ($verifyPilot !== null) {
                redirect('/settings?notice=next-scopes-unverified');
            }
            throw $error;
        }
        if ($verifyPilot !== null) {
            if ($actor === null || !$actor['admin'] || $actor['id'] !== $verifyPilot
                || !Config::hasNextPilotScopes($session['scope']) || empty($session['refresh_token'])) {
                redirect('/settings?notice=next-scopes-unverified');
            }
            NextLeg::rememberScopeVerification($config, opsCache());
            redirect('/settings?notice=next-scopes-verified');
        }
        if ($actor === null) {
            denyStaff();
        }
        if (!session_regenerate_id(true)) {
            throw new \RuntimeException('Could not renew the OPS session ID.');
        }
        $connection = $access->rememberNextConsent($session, $profile, opsCache());
        if ($connection !== null) {
            // Store rotating credentials in one place for the dispatcher and worker.
            unset($session['token'], $session['refresh_token']);
            $session['pilot_connection'] = $connection;
        }
        $_SESSION = ['access' => $session, 'csrf' => bin2hex(random_bytes(32)),
            'verified_actor' => ['actor' => $actor, 'until' => time() + OpsAccess::ACTOR_CACHE_SECONDS]];
        if ($connection !== null) {
            session_write_close();
            startNextLegSession($config);
            rememberNextLegConnection($connection);
        }
        redirect($access->redirectUri);
    }
}

/** @return array{array{id: string, name: string, admin: bool}, string} Verified actor and CSRF token. */
function authorizeOpsRequest(Config $config, OpsAccess $access, string $method, string $action): array
{
    startOpsSession($config, $access, $method, $action);
    handleOpsSignIn($config, $access, $method, $action);
    $session = $_SESSION['access'] ?? [];
    if (($session['expires'] ?? 0) <= time()) {
        unset($_SESSION['access'], $_SESSION['verified_actor']);
        opsSignInPage($access, 'Sign in with vAMSYS to use OPS.');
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
            rejectOpsSession($access);
        }
        $persisted = isset($renewed['pilot_connection']) ? array_diff_key($renewed, ['token' => true]) : $renewed;
        if ($persisted !== $session) {
            $_SESSION['access'] = $persisted;
            unset($_SESSION['verified_actor']);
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
    if ($method === 'POST' && $action === 'settings' && field($_POST, 'setting') === 'verify_next_scopes') {
        if (!$actor['admin']) {
            page(403, 'Only OPS admins can verify NEXT permissions.');
        }
        $blocker = $config->nextLegCommandBlocker();
        if ($blocker !== null) {
            page(409, $blocker);
        }
        $retry = WebSecurity::retryAfter($config->databaseDirectory(), 'login', $_SERVER['REMOTE_ADDR'] ?? '');
        if ($retry) {
            header("Retry-After: $retry");
            page(429, 'Too many sign-in requests. Try again in a minute.');
        }
        beginOpsOAuth($config, $access, $actor['id']);
    }
    session_write_close();
    return [$actor, $csrf];
}
