<?php

declare(strict_types=1);

return static function (SQLite3 $db): void {
    $db->exec('CREATE TABLE IF NOT EXISTS departure_info_settings (
        id INTEGER PRIMARY KEY CHECK (id = 1), enabled INTEGER NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS telex_settings (
        name TEXT PRIMARY KEY, enabled INTEGER, text TEXT
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS fleet_filter (
        id INTEGER PRIMARY KEY CHECK (id = 1), enabled INTEGER NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS automatic_acars (
        id INTEGER PRIMARY KEY CHECK (id = 1), enabled INTEGER NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS aircraft_options (
        registration TEXT PRIMARY KEY, selected INTEGER NOT NULL DEFAULT 0,
        single_line INTEGER NOT NULL DEFAULT 0
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS notification_preferences (
        actor TEXT PRIMARY KEY, alerts INTEGER NOT NULL, system_alerts INTEGER NOT NULL,
        quiet_start TEXT NOT NULL, quiet_end TEXT NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS telex_templates (
        id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, body TEXT NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS ops_initialization (name TEXT PRIMARY KEY)');
    $db->exec("INSERT OR IGNORE INTO ops_initialization VALUES ('telex_templates')");
    if ($db->changes() && !$db->querySingle('SELECT COUNT(*) FROM telex_templates')) {
        $db->exec("INSERT INTO telex_templates (title, body) VALUES
            ('Contact dispatch', 'PLEASE CONTACT COMPANY\nDISPATCH.'),
            ('Request ETA', 'PLEASE ADVISE CURRENT\nETA.'),
            ('Confirm arrival', 'PLEASE CONFIRM ARRIVAL\nON STAND.')");
    }
};
