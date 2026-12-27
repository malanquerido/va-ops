<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;
use RuntimeException;

final class OpsAccess
{
    public const SESSION_LIFETIME = 86400;
    private const SESSION_IDLE_SECONDS = 43200;
    public const ACTOR_CACHE_SECONDS = 120;
    private const BASE_URL = 'https://vamsys.io';
    private const REFRESH_MARGIN = 60;
    private array $allowedPilots;
    private array $adminPilots;
    public readonly string $redirectUri;

    /** @param Closure(): Vamsys $operations */
    public function __construct(private Http $http, private Config $config, private Closure $operations)
    {
        $pattern = '/^(?:[1-9][0-9]{0,19}|[A-Z][A-Z0-9_-]*)$/D';
        $this->allowedPilots = $config->list('OPS_DISPATCHERS', $pattern);
        $this->adminPilots = $config->list('OPS_ADMINS', $pattern);
        $this->redirectUri = $config->get('OPS_REDIRECT_URI');
        $url = parse_url($this->redirectUri);
        if (filter_var($this->redirectUri, FILTER_VALIDATE_URL) === false
            || ($url['scheme'] ?? null) !== 'https'
            || isset($url['user']) || isset($url['fragment']) || isset($url['query'])) {
            throw new RuntimeException('Invalid OPS redirect URI.');
        }
    }

    public function authorize(string $state, string $verifier): string
    {
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        return self::BASE_URL . '/oauth/authorize?' . http_build_query([
            'client_id' => $this->config->get('VAMSYS_PILOT_CLIENT_ID'),
            'response_type' => 'code',
            'redirect_uri' => $this->redirectUri,
            'scope' => $this->config->get('VAMSYS_PILOT_SCOPE'),
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function exchange(string $code, string $verifier): array
    {
        $now = time();
        return $this->requestSession([
            'grant_type' => 'authorization_code',
            'redirect_uri' => $this->redirectUri,
            'code' => $code,
            'code_verifier' => $verifier,
        ], $now, $now + self::SESSION_LIFETIME, $now + 7 * 86400);
    }

    public function maintainSession(array $session, ?int $now = null): ?array
    {
        $now ??= time();
        $expires = $session['expires'] ?? 0;
        if ($expires <= $now || ($session['absolute_expiry'] ?? 0) <= $now) {
            return null;
        }
        $tokenExpires = $session['token_expires'] ?? $expires;
        $refreshToken = $session['refresh_token'] ?? null;
        if ($tokenExpires > $now + self::REFRESH_MARGIN || $refreshToken === null) {
            return $tokenExpires > $now ? $session : null;
        }
        try {
            return $this->requestSession([
                'grant_type' => 'refresh_token',
                'refresh_token' => $refreshToken,
            ], $now, $expires, $session['absolute_expiry'], $refreshToken);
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
        if ($expires <= $now || ($method === 'GET' && $action === 'message-updates')) {
            return $expires;
        }
        return min($absolute, max($expires, $now + self::SESSION_IDLE_SECONDS));
    }

    private function requestSession(array $grant, int $now, int $expires, int $absoluteExpiry, ?string $previousRefreshToken = null): array
    {
        $body = $this->http->request('vAMSYS Pilot OAuth', self::BASE_URL . '/oauth/token', form: [
            'client_id' => $this->config->get('VAMSYS_PILOT_CLIENT_ID'),
            ...$grant,
        ], headers: ['Accept: application/json']);
        $response = jsonResponse($body, 'vAMSYS Pilot OAuth');
        $token = $response['access_token'] ?? null;
        $refreshToken = $response['refresh_token'] ?? $previousRefreshToken;
        $ttl = filter_var($response['expires_in'] ?? null, FILTER_VALIDATE_INT);
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9._~+\/-]+=*$/D', $token) || $ttl < 1
            || ($refreshToken !== null && (!is_string($refreshToken) || !preg_match('/^[\x21-\x7e]{1,8192}$/D', $refreshToken)))) {
            throw new ApiFailure('vAMSYS Pilot OAuth: invalid token response.');
        }
        return [
            'token' => $token,
            'refresh_token' => $refreshToken,
            'token_expires' => $now + $ttl,
            'expires' => $expires,
            'absolute_expiry' => $absoluteExpiry,
        ];
    }

    /** @return array{id: string, name: string, admin: bool}|null */
    public function actor(string $token): ?array
    {
        $body = $this->http->request('vAMSYS Pilot profile', self::BASE_URL . '/api/v3/pilot/profile', headers: [
            'Accept: application/json', 'Authorization: Bearer ' . $token,
        ]);
        $response = jsonResponse($body, 'vAMSYS Pilot profile');
        $profile = $response['data'] ?? $response;
        $pilot = $profile['pilot_id'] ?? $profile['id'] ?? null;
        if ((!is_string($pilot) && !is_int($pilot)) || !preg_match('/^[1-9][0-9]{0,19}$/D', (string) $pilot)) {
            return null;
        }
        try {
            $record = ($this->operations)()->pilot((string) $pilot);
        } catch (ApiFailure) {
            throw new ApiFailure('vAMSYS Operations pilot: unable to verify the pilot account.');
        }
        if ($record === null || !empty($record['deleted_at']) || !empty($record['permanent_remove'])
            || !empty($record['airline_ban']) || !empty($record['platform_ban'])) {
            return null;
        }
        $username = is_string($record['username'] ?? null) ? strtoupper($record['username']) : '';
        $admin = in_array((string) $pilot, $this->adminPilots, true) || in_array($username, $this->adminPilots, true);
        $allowed = $admin || in_array((string) $pilot, $this->allowedPilots, true)
            || in_array($username, $this->allowedPilots, true);
        if (!$allowed) {
            return null;
        }
        $name = is_string($record['name'] ?? null) ? trim($record['name']) : '';
        return ['id' => (string) $pilot, 'name' => $name === '' ? $username : $name, 'admin' => $admin];
    }
}
