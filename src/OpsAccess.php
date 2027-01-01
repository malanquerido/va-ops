<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;

final class OpsAccess
{
    public const SESSION_LIFETIME = 86400;
    private const SESSION_IDLE_SECONDS = 43200;
    public const ACTOR_CACHE_SECONDS = 120;
    private const TOKEN_FIELDS = ['token' => true, 'refresh_token' => true];
    private PilotOAuth $oauth;
    private VamsysTokenCipher $cipher;
    public readonly string $redirectUri;

    /** @param Closure(): Vamsys $operations */
    public function __construct(Http $http, private Config $config, private Closure $operations)
    {
        $this->redirectUri = $config->opsRedirectUri();
        $this->oauth = PilotOAuth::configured($http, $config);
        $this->cipher = new VamsysTokenCipher($config, VamsysTokenCipher::OPS_SESSION);
    }

    public function authorize(string $state, string $verifier, ?string $scope = null): string
    {
        return $this->oauth->authorize($state, $verifier, $scope ?? $this->config->pilotScope());
    }

    public function exchange(string $code, string $verifier, ?string $scope = null): array
    {
        $now = time();
        return $this->oauth->exchange($code, $verifier, $now, $scope ?? $this->config->pilotScope())
            + ['expires' => $now + self::SESSION_LIFETIME, 'absolute_expiry' => $now + 7 * 86400];
    }

    public function sealSession(array $session, string $sessionId): array
    {
        $stored = array_diff_key($session, self::TOKEN_FIELDS);
        if (!isset($stored['pilot_connection'])) {
            $stored['encrypted_tokens'] = $this->cipher->seal(['session_id' => $sessionId]
                + array_intersect_key($session, self::TOKEN_FIELDS));
        }
        return $stored;
    }

    public function unsealSession(array $stored, string $sessionId): ?array
    {
        if (array_intersect_key($stored, self::TOKEN_FIELDS)) {
            return null;
        }
        if (!array_key_exists('encrypted_tokens', $stored)) {
            return isset($stored['pilot_connection']) ? $stored : null;
        }
        if (!is_string($stored['encrypted_tokens']) || isset($stored['pilot_connection'])) {
            return null;
        }
        $credentials = $this->cipher->open($stored['encrypted_tokens']);
        if (($credentials['session_id'] ?? null) !== $sessionId || !is_string($credentials['token'] ?? null)) {
            return null;
        }
        unset($stored['encrypted_tokens']);
        return array_intersect_key($credentials, self::TOKEN_FIELDS) + $stored;
    }

    /** Detach an authenticated dispatcher session before deleting background booking consent. */
    public function withdrawBookingAccess(array $stored, string $sessionId, string $pilot, string $airline): array
    {
        $tokens = (new VamsysPilotConnections($this->config))->stopBookings($pilot, $airline, $stored['pilot_connection'] ?? null);
        if ($tokens === null) {
            return $stored;
        }
        unset($stored['pilot_connection']);
        return $this->sealSession($tokens + $stored, $sessionId);
    }

    public function maintainSession(array $session, ?int $now = null): ?array
    {
        $now ??= time();
        $expires = $session['expires'] ?? 0;
        if ($expires <= $now || ($session['absolute_expiry'] ?? 0) <= $now) {
            return null;
        }
        if (isset($session['pilot_connection'])) {
            if (!$this->config->vamsysConnectionReady()) {
                return null;
            }
            $connections = new VamsysPilotConnections($this->config);
            $connection = $connections->connectionById($session['pilot_connection'], $now);
            if ($connection === null) {
                return null;
            }
            try {
                $token = $connections->pilotToken($this->oauth, $connection, $now);
            } catch (ApiFailure $error) {
                if ($connection['token_expires'] <= $now) {
                    throw $error;
                }
                $token = $connection['token'];
            }
            return $token === null ? null : ['token' => $token] + $session;
        }
        $tokenExpires = $session['token_expires'] ?? $expires;
        $refreshToken = $session['refresh_token'] ?? null;
        if ($tokenExpires > $now + PilotOAuth::TOKEN_REFRESH_MARGIN_SECONDS || $refreshToken === null) {
            return $tokenExpires > $now ? $session : null;
        }
        try {
            return $this->oauth->refresh($refreshToken, $now) + $session;
        } catch (ApiFailure $error) {
            if (in_array($error->status, [400, 401, 403], true)) {
                return null;
            }
            if ($tokenExpires > $now) {
                return $session;
            }
            throw $error;
        }
    }

    public static function sessionExpiryAfterRequest(array $session, string $method, string $action, ?int $now = null): int
    {
        $now ??= time();
        $absolute = $session['absolute_expiry'] ?? 0;
        $expires = min($session['expires'], $absolute);
        if ($expires <= $now || ($method === 'GET' && in_array($action,
            ['message-updates', 'navigation-updates', 'pirep-list', 'pirep-pilot'], true))) {
            return $expires;
        }
        return min($absolute, max($expires, $now + self::SESSION_IDLE_SECONDS));
    }

    public function profile(string $token): array
    {
        return $this->oauth->profile($token);
    }

    /** Save the booking grant only after dispatcher access has been verified. */
    public function rememberVamsysConsent(array $session, array $profile): ?string
    {
        $pilot = $profile['pilot_id'] ?? $profile['id'] ?? null;
        $airline = $profile['airline_id'] ?? null;
        if (!validBookingId($pilot) || !validBookingId($airline)
            || !empty($profile['banned']) || empty($session['refresh_token'])
            || !Config::hasNextPilotScopes($session['scope'] ?? '')
            || !NextLeg::enabled($this->config, new Settings($this->config->dataDirectory()))) {
            return null;
        }
        $tokens = array_intersect_key($session, ['token' => true, 'refresh_token' => true, 'token_expires' => true, 'scope' => true]);
        return (new VamsysPilotConnections($this->config))->connect((string) $pilot, (string) $airline, $tokens, onSignIn: true);
    }

    /** @return array{id: string, name: string, admin: bool, username?: string, airline?: string}|null */
    public function actor(string $token, ?array $profile = null): ?array
    {
        $profile ??= $this->profile($token);
        $pilot = $profile['pilot_id'] ?? $profile['id'] ?? null;
        if ((!is_string($pilot) && !is_int($pilot)) || !preg_match('/^[1-9][0-9]{0,19}$/D', (string) $pilot)) {
            return null;
        }
        try {
            $record = ($this->operations)()->pilot((string) $pilot);
        } catch (ApiFailure) {
            throw new ApiFailure('vAMSYS Operations pilot: unable to verify the pilot account.');
        }
        $actor = self::pilotActor($this->config, (string) $pilot, $record, $profile['airline_id'] ?? null);
        if ($actor === null || !$actor['dispatcher']) {
            return null;
        }
        unset($actor['dispatcher']);
        return $actor;
    }

    /** @return array{id: string, name: string, admin: bool, dispatcher: bool, username?: string, airline?: string}|null */
    public static function pilotActor(Config $config, string $pilot, ?array $record, mixed $airline): ?array
    {
        if ($record === null || !empty($record['deleted_at']) || !empty($record['permanent_remove'])
            || !empty($record['airline_ban']) || !empty($record['platform_ban'])) {
            return null;
        }
        $username = is_string($record['username'] ?? null) ? strtoupper($record['username']) : '';
        $admins = $config->list('OPS_ADMINS', Config::OPS_PILOT_PATTERN);
        $dispatchers = $config->list('OPS_DISPATCHERS', Config::OPS_PILOT_PATTERN);
        $admin = in_array($pilot, $admins, true) || in_array($username, $admins, true);
        $allowed = $admin || in_array($pilot, $dispatchers, true) || in_array($username, $dispatchers, true);
        $name = is_string($record['name'] ?? null) ? trim($record['name']) : '';
        return ['id' => $pilot, 'name' => $name === '' ? $username : $name, 'admin' => $admin, 'dispatcher' => $allowed]
            + (Vamsys::validPilotUsername($username) ? ['username' => $username] : [])
            + (validBookingId($airline) ? ['airline' => (string) $airline] : []);
    }
}
