<?php

declare(strict_types=1);

return static function (SQLite3 $db): void {
    $db->exec('CREATE TABLE IF NOT EXISTS maintenance (
        task TEXT PRIMARY KEY, completed_on TEXT NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS cron_outages (
        service TEXT PRIMARY KEY, started_at INTEGER NOT NULL, last_notified_at INTEGER NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS cron_events (
        service TEXT NOT NULL, stamp INTEGER NOT NULL, event TEXT NOT NULL
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS cron_events_stamp ON cron_events (stamp)');
};
