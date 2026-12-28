<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;
use RuntimeException;
use SQLite3;
use SQLite3Result;

/** Durable consent and booking attempts, shared by OPS and cron. */
final class NextLegStore
{
    public const BOOKING_TTL = 86400;
    public const REFRESH_TTL = 30 * 86400;

    private SQLite3 $db;
    private ?string $key = null;

    public function __construct(private Config $config)
    {
        $this->db = openDatabase($config->databaseDirectory(), 'worker.sqlite3');
    }

    private function encryptionKey(): string
    {
        if ($this->key !== null) {
            return $this->key;
        }
        $directory = $this->config->databaseDirectory();
        $path = $directory . '/vamsys.key';
        if (!is_file($path)) {
            $temporary = tempnam($directory, 'pilot-token-');
            if ($temporary === false) {
                throw new RuntimeException('Could not create the pilot token key.');
            }
            try {
                $secret = sodium_crypto_secretbox_keygen();
                if (file_put_contents($temporary, $secret) !== strlen($secret)) {
                    throw new RuntimeException('Could not write the pilot token key.');
                }
                // Publish a complete key without replacing a key created by a concurrent worker.
                if (!@link($temporary, $path) && !is_file($path)) {
                    throw new RuntimeException('Could not install the pilot token key.');
                }
            } finally {
                @unlink($temporary);
            }
        }
        $mode = @fileperms($path);
        if (is_link($path) || $mode === false || ($mode & 0077) !== 0) {
            throw new RuntimeException('The pilot token key must be a private local file.');
        }
        $length = SODIUM_CRYPTO_SECRETBOX_KEYBYTES;
        $secret = @file_get_contents($path, length: $length + 1);
        if ($secret === false || strlen($secret) !== $length) {
            throw new RuntimeException('Could not read the pilot token key.');
        }
        return $this->key = hash_hmac('sha256', 'vamsys-pilot:' . $this->config->get('VAMSYS_PILOT_CLIENT_ID'), $secret, true);
    }

    /** @return ($onSignIn is true ? string|null : string) */
    public function connect(string $pilot, string $airline, array $tokens, ?int $now = null, bool $onSignIn = false): ?string
    {
        $id = bin2hex(random_bytes(24));
        return $this->changeConsent(function () use ($pilot, $airline, $id, $tokens, $now, $onSignIn): ?string {
            if ($onSignIn && $this->query('SELECT 1 FROM next_leg_opt_outs WHERE pilot = ? AND airline = ?', [$pilot, $airline])
                ->fetchArray(SQLITE3_NUM) !== false) {
                return null;
            }
            $this->query('INSERT INTO next_leg_connections (pilot, airline, connection, tokens, refresh_expires_at) VALUES (?, ?, ?, ?, ?)
                ON CONFLICT(pilot, airline) DO UPDATE SET connection = excluded.connection, tokens = excluded.tokens,
                    refresh_expires_at = excluded.refresh_expires_at',
                [$pilot, $airline, $id, $this->seal($id, $tokens), ($now ?? time()) + self::REFRESH_TTL]);
            if (!$onSignIn) {
                $this->query('DELETE FROM next_leg_opt_outs WHERE pilot = ? AND airline = ?', [$pilot, $airline]);
            }
            return $id;
        });
    }

    public function stopBookings(string $pilot, string $airline): void
    {
        $this->changeConsent(function () use ($pilot, $airline): void {
            $this->query('INSERT OR IGNORE INTO next_leg_opt_outs (pilot, airline) VALUES (?, ?)', [$pilot, $airline]);
            $this->query('DELETE FROM next_leg_connections WHERE pilot = ? AND airline = ?', [$pilot, $airline]);
        });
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
            FROM next_leg_connections WHERE pilot = ? AND airline = ? AND refresh_expires_at > ?', [$pilot, $airline, $now ?? time()]));
    }

    public function browserConnection(string $id, ?int $now = null): ?array
    {
        return $this->readConnection($this->query('SELECT pilot, airline, connection, tokens, refresh_expires_at
            FROM next_leg_connections WHERE connection = ? AND refresh_expires_at > ?', [$id, $now ?? time()]));
    }

    private function readConnection(SQLite3Result $result): ?array
    {
        $row = $result->fetchArray(SQLITE3_ASSOC);
        $result->finalize();
        if ($row === false) {
            return null;
        }
        $data = base64_decode($row['tokens'], true);
        $size = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        $plain = $data !== false && strlen($data) >= $size + SODIUM_CRYPTO_SECRETBOX_MACBYTES
            ? sodium_crypto_secretbox_open(substr($data, $size), substr($data, 0, $size), $this->encryptionKey())
            : false;
        $tokens = $plain === false ? [] : json_decode($plain, true, flags: JSON_THROW_ON_ERROR);
        if (($tokens['connection'] ?? null) !== $row['connection']) {
            // Credentials encrypted for a different client or installation require new consent.
            $this->query('DELETE FROM next_leg_connections WHERE connection = ? AND tokens = ?',
                [$row['connection'], $row['tokens']]);
            return null;
        }
        return $tokens + ['pilot' => $row['pilot'], 'airline' => $row['airline'], 'refresh_expires_at' => $row['refresh_expires_at']];
    }

    public function connected(string $id, ?int $now = null): bool
    {
        return $this->browserConnection($id, $now) !== null;
    }

    public function pilotToken(PilotOAuth $oauth, array $connection, int $now, bool $force = false): ?string
    {
        if (!$force && $connection['token_expires'] > $now + 60) {
            return $connection['token'];
        }
        // Cron and the pilot's browser share rotating refresh tokens.
        $path = $this->config->databaseDirectory() . '/next-refresh.lock';
        $lock = @fopen($path, 'c');
        if ($lock === false) {
            throw new ApiFailure('vAMSYS NEXT: could not open the refresh lock.');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new ApiFailure('vAMSYS NEXT: a token refresh is already running.');
            }
            $latest = $this->browserConnection($connection['connection'], $now);
            if ($latest === null) {
                return null;
            }
            if ($latest['token_expires'] > $now + 60 && (!$force || $latest['token'] !== $connection['token'])) {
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
            if (isset($tokens['scope']) && !Config::hasNextPilotScopes($tokens['scope'])) {
                $this->disconnect($connection['connection']);
                return null;
            }
            $expiresAt = $tokens['refresh_token'] !== $latest['refresh_token']
                ? $now + self::REFRESH_TTL : $latest['refresh_expires_at'];
            return $this->refresh($connection['connection'], $tokens, $expiresAt) ? $tokens['token'] : null;
        } finally {
            fclose($lock);
        }
    }

    public function refresh(string $id, array $tokens, int $expiresAt): bool
    {
        $this->query('UPDATE next_leg_connections SET tokens = ?, refresh_expires_at = ? WHERE connection = ?',
            [$this->seal($id, $tokens), $expiresAt, $id]);
        return $this->db->changes() === 1;
    }

    public function disconnect(string $id): void
    {
        $this->query('DELETE FROM next_leg_connections WHERE connection = ?', [$id]);
    }

    public function attempt(string $source, ?int $now = null): ?array
    {
        return $this->query('SELECT * FROM next_leg_bookings WHERE source_booking = ? AND requested_at > ?',
            [$source, ($now ?? time()) - self::BOOKING_TTL])
            ->fetchArray(SQLITE3_ASSOC) ?: null;
    }

    public function hasConfirmedBookings(int $now): bool
    {
        return $this->query('SELECT 1 FROM next_leg_bookings WHERE booking_id IS NOT NULL AND requested_at > ? LIMIT 1',
            [$now - self::BOOKING_TTL])->fetchArray() !== false;
    }

    /** @param list<string> $ids IDs returned by the authenticated pilot's current bookings. */
    public function confirmedBookings(array $ids, int $now): array
    {
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $result = $this->query("SELECT booking_id FROM next_leg_bookings WHERE requested_at > ? AND booking_id IN ({$marks})", [$now - self::BOOKING_TTL, ...$ids]);
        $confirmed = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $confirmed[$row['booking_id']] = true;
        }
        return $confirmed;
    }

    public function claim(string $source, string $destination, array $request, int $now, string $connection): bool
    {
        // Persist before the POST so an interrupted worker cannot submit it again.
        $this->query('INSERT INTO next_leg_bookings (source_booking, destination, request, requested_at)
            SELECT ?, ?, ?, ? WHERE EXISTS (
                SELECT 1 FROM next_leg_connections WHERE connection = ? AND refresh_expires_at > ?
            ) ON CONFLICT(source_booking) DO UPDATE SET destination = excluded.destination,
                request = excluded.request, requested_at = excluded.requested_at, booked_callsign = NULL, booking_id = NULL
            WHERE next_leg_bookings.requested_at <= ?',
            [$source, $destination, json_encode($request, JSON_THROW_ON_ERROR), $now, $connection, $now, $now - self::BOOKING_TTL]);
        return $this->db->changes() === 1;
    }

    public function booked(string $source, string $callsign, string $id): void
    {
        $this->query('UPDATE next_leg_bookings SET booked_callsign = ?, booking_id = ? WHERE source_booking = ?', [$callsign, $id, $source]);
    }

    public function rejected(string $source): void
    {
        $this->query('DELETE FROM next_leg_bookings WHERE source_booking = ? AND booked_callsign IS NULL', [$source]);
    }

    private function seal(string $id, array $tokens): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce . sodium_crypto_secretbox(
            json_encode(['connection' => $id] + $tokens, JSON_THROW_ON_ERROR), $nonce, $this->encryptionKey()));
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
