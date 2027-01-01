<?php

declare(strict_types=1);

namespace VaAcars;

use RuntimeException;

final class PilotOAuth
{
    public const TOKEN_REFRESH_MARGIN_SECONDS = 60;
    public const AUTHORIZATION_TTL_SECONDS = 600;

    private const BASE_URL = 'https://vamsys.io';

    private function __construct(
        private Http $http,
        private string $clientId,
        private string $redirectUri,
    ) {
    }

    public static function configured(Http $http, Config $config): self
    {
        $redirectUri = $config->opsRedirectUri();
        if ($redirectUri === '') {
            throw new RuntimeException('Set OPS_REDIRECT_URI to the HTTPS callback registered in Orwell.');
        }
        return new self($http, $config->get('VAMSYS_PILOT_CLIENT_ID', required: true),
            $redirectUri);
    }

    public function authorize(string $state, string $verifier, string $scope): string
    {
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        return self::BASE_URL . '/oauth/authorize?' . http_build_query([
            'client_id' => $this->clientId,
            'response_type' => 'code',
            'redirect_uri' => $this->redirectUri,
            'scope' => $scope,
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function exchange(string $code, string $verifier, int $now, string $requestedScope): array
    {
        return $this->tokens([
            'grant_type' => 'authorization_code',
            'redirect_uri' => $this->redirectUri,
            'code' => $code,
            'code_verifier' => $verifier,
        ], $now) + ['scope' => $requestedScope];
    }

    public function refresh(string $refreshToken, int $now): array
    {
        return $this->tokens([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ], $now, $refreshToken);
    }

    public function profile(string $token): array
    {
        $body = $this->http->request('vAMSYS Pilot profile', self::BASE_URL . '/api/v3/pilot/profile', headers: [
            'Accept: application/json', 'Authorization: Bearer ' . $token,
        ]);
        $response = jsonResponse($body, 'vAMSYS Pilot profile');
        return is_array($response['data'] ?? null) ? $response['data'] : $response;
    }

    public function user(string $token): array
    {
        $service = 'vAMSYS Pilot user';
        $body = $this->http->request($service, self::BASE_URL . '/api/v3/pilot/user', headers: [
            'Accept: application/json', 'Authorization: Bearer ' . $token,
        ]);
        $response = jsonResponse($body, $service);
        if (!is_array($response['data'] ?? null)) {
            throw new ApiFailure('vAMSYS Pilot user: invalid identity response.', service: $service);
        }
        return $response['data'];
    }

    private function tokens(array $grant, int $now, ?string $previousRefreshToken = null): array
    {
        $body = $this->http->request('vAMSYS Pilot OAuth', self::BASE_URL . '/oauth/token', form: [
            'client_id' => $this->clientId,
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
        ] + (is_string($response['scope'] ?? null) ? ['scope' => $response['scope']] : []);
    }
}
