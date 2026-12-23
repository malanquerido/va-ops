<?php

declare(strict_types=1);

namespace VaAcars;

use SQLite3;

final class Cache
{
    private SQLite3 $db;

    public function __construct(string $directory, bool $readOnly = false)
    {
        if ($readOnly) {
            $this->db = new SQLite3($directory . '/cache.sqlite3', SQLITE3_OPEN_READONLY);
            $this->db->enableExceptions(true);
            $this->db->busyTimeout(100);
            return;
        }
        $this->db = openDatabase($directory, 'cache.sqlite3');
        $this->db->exec('CREATE TABLE IF NOT EXISTS cache (
            name TEXT PRIMARY KEY, value TEXT NOT NULL, expires_at INTEGER NOT NULL
        )');
    }

    public function pruneExpired(?int $now = null): void
    {
        $query = $this->db->prepare('DELETE FROM cache WHERE expires_at <= :now');
        $query->bindValue(':now', $now ?? time(), SQLITE3_INTEGER);
        $query->execute();
    }

    public function cached(string $name): ?array
    {
        $query = $this->db->prepare('SELECT value FROM cache WHERE name = :name AND expires_at > :now');
        $query->bindValue(':name', $name, SQLITE3_TEXT);
        $query->bindValue(':now', time(), SQLITE3_INTEGER);
        $row = $query->execute()->fetchArray(SQLITE3_ASSOC);
        return $row === false ? null : json_decode($row['value'], true, flags: JSON_THROW_ON_ERROR);
    }

    public function has(string $name): bool
    {
        $query = $this->db->prepare('SELECT 1 FROM cache WHERE name = ? AND expires_at > ?');
        $query->bindValue(1, $name, SQLITE3_TEXT);
        $query->bindValue(2, time(), SQLITE3_INTEGER);
        return $query->execute()->fetchArray(SQLITE3_NUM) !== false;
    }

    public function store(string $name, array $value, ?int $ttl = null): void
    {
        $query = $this->db->prepare('INSERT OR REPLACE INTO cache VALUES (:name, :value, :expires)');
        $query->bindValue(':name', $name, SQLITE3_TEXT);
        $query->bindValue(':value', json_encode($value, JSON_THROW_ON_ERROR), SQLITE3_TEXT);
        $query->bindValue(':expires', $ttl === null ? PHP_INT_MAX : time() + $ttl, SQLITE3_INTEGER);
        $query->execute();
    }

    public function retain(string $name): void
    {
        $query = $this->db->prepare('UPDATE cache SET expires_at = :permanent WHERE name = :name AND expires_at < :permanent');
        $query->bindValue(':name', $name, SQLITE3_TEXT);
        $query->bindValue(':permanent', PHP_INT_MAX, SQLITE3_INTEGER);
        $query->execute();
    }

    public function update(string $name, \Closure $update, \Closure $ttl): array
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $current = $this->cached($name) ?? [];
            $value = $update($current);
            if ($value !== $current) {
                $this->store($name, $value, $ttl($value));
            }
            $this->db->exec('COMMIT');
            return $value;
        } catch (\Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    public function expire(string $name): void
    {
        $this->store($name, [], 0);
    }

    public function claim(string $name, int $ttl): bool
    {
        $now = time();
        $query = $this->db->prepare("INSERT INTO cache VALUES (:name, :value, :expires)
            ON CONFLICT(name) DO UPDATE SET value = excluded.value, expires_at = excluded.expires_at
            WHERE cache.expires_at <= :now");
        $query->bindValue(':name', $name, SQLITE3_TEXT);
        $query->bindValue(':value', json_encode(['until' => $now + $ttl], JSON_THROW_ON_ERROR), SQLITE3_TEXT);
        $query->bindValue(':expires', $now + $ttl, SQLITE3_INTEGER);
        $query->bindValue(':now', $now, SQLITE3_INTEGER);
        $query->execute();
        return $this->db->changes() === 1;
    }
}
