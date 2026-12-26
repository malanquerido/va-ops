<?php

declare(strict_types=1);

return static function (SQLite3 $db): void {
    $db->exec('CREATE TABLE IF NOT EXISTS cache (
        name TEXT PRIMARY KEY, value TEXT NOT NULL, expires_at INTEGER NOT NULL
    )');
};
