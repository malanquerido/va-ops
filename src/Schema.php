<?php

declare(strict_types=1);

namespace VaAcars;

use RuntimeException;
use SQLite3;

final class Schema
{
    // Explicit targets catch a missing last migration in an incomplete deployment.
    public const TARGETS = ['settings' => 2, 'acars' => 3, 'worker' => 4, 'cache' => 1];

    public static function requireCurrent(SQLite3 $db, string $name): void
    {
        $version = $db->querySingle('PRAGMA user_version');
        if ($version !== self::TARGETS[$name]) {
            throw new RuntimeException("Incompatible $name schema ($version). Run php cli.php migrate:status.");
        }
    }

    /** Hold for the request lifetime so a deployment waits for active OPS writers. */
    public static function lock(string $directory, bool $exclusive)
    {
        $handle = @fopen($directory . '/schema.lock', 'c');
        if (!$handle || !flock($handle, ($exclusive ? LOCK_EX : LOCK_SH) | LOCK_NB)) {
            throw new RuntimeException('Database maintenance lock unavailable. Retry after active requests finish.');
        }
        if (!$exclusive && is_file($directory . '/migration.pending')) {
            throw new RuntimeException('Incomplete database migration.');
        }
        return $handle;
    }
}
