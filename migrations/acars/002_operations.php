<?php

declare(strict_types=1);

return static function (SQLite3 $db): void {
    if (!$db->querySingle("SELECT 1 FROM pragma_table_info('automatic_messages') WHERE name = 'departure_std'")) {
        $db->exec('ALTER TABLE automatic_messages ADD COLUMN departure_std INTEGER');
    }

    if (!$db->querySingle("SELECT 1 FROM pragma_table_info('arrival_contacts') WHERE name = 'landed_at'")) {
        $db->exec('ALTER TABLE arrival_contacts ADD COLUMN landed_at INTEGER NOT NULL DEFAULT 0');
        // Legacy landings have no timestamp. Preserve their block for one final contact window.
        $db->exec("UPDATE arrival_contacts SET landed_at = strftime('%s','now')");
    }
    $db->exec('CREATE INDEX IF NOT EXISTS contacts_landed ON arrival_contacts (landed_at)');
    if (!$db->querySingle("SELECT 1 FROM pragma_table_info('viff_timings') WHERE name = 'confirmed'")) {
        $db->exec("ALTER TABLE viff_timings ADD COLUMN confirmed TEXT NOT NULL DEFAULT '{}'");
    }

    // Existing messages have only their original timestamp. Do not invent a change on upgrade.
    if (!$db->querySingle("SELECT 1 FROM pragma_table_info('messages') WHERE name = 'changed_at'")) {
        $db->exec('ALTER TABLE messages ADD COLUMN changed_at INTEGER');
    }
    $db->exec('CREATE INDEX IF NOT EXISTS messages_display_time ON messages (COALESCE(changed_at, stamp))');

    $db->exec('CREATE TABLE IF NOT EXISTS operational_flights (
        id INTEGER PRIMARY KEY AUTOINCREMENT, departure TEXT, destination TEXT, diverted_to TEXT,
        first_seen INTEGER NOT NULL, last_seen INTEGER NOT NULL, landed INTEGER NOT NULL DEFAULT 0
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS flights_last_seen ON operational_flights(last_seen)');
    $db->exec('CREATE TABLE IF NOT EXISTS flight_sources (
        flight INTEGER NOT NULL REFERENCES operational_flights(id) ON DELETE CASCADE,
        provider TEXT NOT NULL, session TEXT NOT NULL, callsign TEXT NOT NULL,
        last_seen INTEGER NOT NULL, PRIMARY KEY (flight, provider, session, callsign)
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS flight_sessions ON flight_sources(provider, session, last_seen DESC)');
    // An old callsign cannot establish which leg owned an archived message.
    if (!$db->querySingle("SELECT 1 FROM pragma_table_info('messages') WHERE name = 'operational_flight_id'")) {
        $db->exec('ALTER TABLE messages ADD COLUMN operational_flight_id INTEGER REFERENCES operational_flights(id)');
    }
    $db->exec('CREATE INDEX IF NOT EXISTS messages_flight ON messages(operational_flight_id, id)');
};
