<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;
use SQLite3;
use SQLite3Result;

/** Saved vAMSYS Pilot grants and booking consent, shared by OPS and the worker. */
final class VamsysPilotConnections
{
    public const REFRESH_TTL = 30 * 86400;

    private SQLite3 $db;
    private VamsysTokenCipher $cipher;

    public function __construct(private Config $config)
    {
        $this->db = openDatabase($config->dataDirectory(), 'worker.sqlite3');
        $this->cipher = new VamsysTokenCipher($config, VamsysTokenCipher::PILOT_GRANT);
    }

    /** @return ($onSignIn is true ? string|null : string) */
    public function connect(string $pilot, string $airline, array $tokens, ?int $now = null, bool $onSignIn = false): ?string
    {
        $now ??= time();
        return $this->withRefreshLock(fn () => $this->changeConsent(function () use ($pilot, $airline, $tokens, $now, $onSignIn): ?string {
            if ($onSignIn && $this->query('SELECT 1 FROM vamsys_booking_opt_outs WHERE pilot = ? AND airline = ?', [$pilot, $airline])
                ->fetchArray(SQLITE3_NUM) !== false) {
                return null;
            }
            // Keep existing browser references, but require a new network identity check after authorization.
            $authorization = bin2hex(random_bytes(24));
            $id = $this->connection($pilot, $airline, $now)['connection'] ?? $authorization;
            $this->query('INSERT INTO vamsys_pilot_connections (pilot, airline, connection, tokens, refresh_expires_at) VALUES (?, ?, ?, ?, ?)
                ON CONFLICT(pilot, airline) DO UPDATE SET connection = excluded.connection, tokens = excluded.tokens,
                    refresh_expires_at = excluded.refresh_expires_at',
                [$pilot, $airline, $id, $this->cipher->seal(['connection' => $id, 'authorization' => $authorization] + $tokens), $now + self::REFRESH_TTL]);
            if (!$onSignIn) {
                $this->query('DELETE FROM vamsys_booking_opt_outs WHERE pilot = ? AND airline = ?', [$pilot, $airline]);
            }
            return $id;
        }), wait: true);
    }

    /** Return the latest credentials only when the current dispatcher session owns this grant. */
    public function stopBookings(string $pilot, string $airline, ?string $sessionConnection = null): ?array
    {
        $stop = fn (): ?array => $this->changeConsent(function () use ($pilot, $airline, $sessionConnection): ?array {
            $grant = $sessionConnection === null ? null : $this->connection($pilot, $airline);
            $this->query('INSERT OR IGNORE INTO vamsys_booking_opt_outs (pilot, airline) VALUES (?, ?)', [$pilot, $airline]);
            $this->query('DELETE FROM vamsys_pilot_connections WHERE pilot = ? AND airline = ?', [$pilot, $airline]);
            return $grant !== null && $grant['connection'] === $sessionConnection
                ? array_intersect_key($grant, ['token' => true, 'refresh_token' => true, 'token_expires' => true, 'scope' => true]) : null;
        });
        // Do not move an outdated refresh token while cron is rotating it.
        return $sessionConnection === null ? $stop() : $this->withRefreshLock($stop);
    }

    /**
     * @template T
     * @param Closure(): T $change
     * @return T
     */
    private function changeConsent(Closure $change): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $change();
            $this->db->exec('COMMIT');
            return $result;
        } catch (\Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    public function connection(string $pilot, string $airline, ?int $now = null): ?array
    {
        return $this->readConnection($this->query('SELECT pilot, airline, connection, tokens, refresh_expires_at
            FROM vamsys_pilot_connections WHERE pilot = ? AND airline = ? AND refresh_expires_at > ?', [$pilot, $airline, $now ?? time()]));
    }

    public function connectionById(string $id, ?int $now = null): ?array
    {
        return $this->readConnection($this->query('SELECT pilot, airline, connection, tokens, refresh_expires_at
            FROM vamsys_pilot_connections WHERE connection = ? AND refresh_expires_at > ?', [$id, $now ?? time()]));
    }

    private function readConnection(SQLite3Result $result): ?array
    {
        $row = $result->fetchArray(SQLITE3_ASSOC);
        $result->finalize();
        if ($row === false) {
            return null;
        }
        $tokens = $this->cipher->open($row['tokens']);
        if ($tokens === null || ($tokens['connection'] ?? null) !== $row['connection']) {
            // Credentials encrypted for a different client or installation require new consent.
            $this->query('DELETE FROM vamsys_pilot_connections WHERE connection = ? AND tokens = ?',
                [$row['connection'], $row['tokens']]);
            return null;
        }
        return $tokens + ['pilot' => $row['pilot'], 'airline' => $row['airline'], 'refresh_expires_at' => $row['refresh_expires_at']];
    }

    public function connected(string $id, ?int $now = null): bool
    {
        return $this->connectionById($id, $now) !== null;
    }

    public function pilotToken(PilotOAuth $oauth, array $connection, int $now, bool $force = false): ?string
    {
        if (!$force && $connection['token_expires'] > $now + PilotOAuth::TOKEN_REFRESH_MARGIN_SECONDS) {
            return $connection['token'];
        }
        // Cron and the pilot's browser share rotating refresh tokens.
        return $this->withRefreshLock(function () use ($oauth, $connection, $now, $force): ?string {
            $latest = $this->connectionById($connection['connection'], $now);
            if ($latest === null) {
                return null;
            }
            if ($latest['token_expires'] > $now + PilotOAuth::TOKEN_REFRESH_MARGIN_SECONDS && (!$force || $latest['token'] !== $connection['token'])) {
                return $latest['token'];
            }
            try {
                $tokens = $oauth->refresh($latest['refresh_token'], $now);
            } catch (ApiFailure $error) {
                if ($error->providerCode === 'invalid_grant' || $error->status === 401) {
                    $this->disconnect($connection['connection']);
                    return null;
                }
                throw $error;
            }
            if (isset($tokens['scope']) && !Config::hasBookingPilotScopes($tokens['scope'])) {
                $this->disconnect($connection['connection']);
                return null;
            }
            $expiresAt = $tokens['refresh_token'] !== $latest['refresh_token']
                ? $now + self::REFRESH_TTL : $latest['refresh_expires_at'];
            $tokens += array_intersect_key($latest, ['scope' => true, 'authorization' => true]);
            return $this->refresh($connection['connection'], $tokens, $expiresAt) ? $tokens['token'] : null;
        });
    }

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    private function withRefreshLock(Closure $operation, bool $wait = false): mixed
    {
        $lock = @fopen($this->config->dataDirectory() . '/vamsys-refresh.lock', 'c');
        if ($lock === false) {
            throw new ApiFailure('vAMSYS Pilot OAuth: could not open the refresh lock.');
        }
        try {
            if (!flock($lock, LOCK_EX | ($wait ? 0 : LOCK_NB))) {
                throw new ApiFailure('vAMSYS Pilot OAuth: a token refresh is already running.');
            }
            return $operation();
        } finally {
            fclose($lock);
        }
    }

    public function refresh(string $id, array $tokens, int $expiresAt): bool
    {
        $this->query('UPDATE vamsys_pilot_connections SET tokens = ?, refresh_expires_at = ? WHERE connection = ?',
            [$this->cipher->seal(['connection' => $id] + $tokens), $expiresAt, $id]);
        return $this->db->changes() === 1;
    }

    public function disconnect(string $id, ?string $token = null, ?int $now = null): void
    {
        $this->changeConsent(function () use ($id, $token, $now): void {
            // A rejected request using old credentials must not revoke a newer authorization.
            if ($token === null || ($this->connectionById($id, $now)['token'] ?? null) === $token) {
                $this->query('DELETE FROM vamsys_pilot_connections WHERE connection = ?', [$id]);
            }
        });
    }

    private function query(string $sql, array $arguments): SQLite3Result
    {
        $statement = $this->db->prepare($sql);
        foreach ($arguments as $index => $value) {
            $statement->bindValue($index + 1, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        return $statement->execute();
    }
}
