<?php

declare(strict_types=1);

return static function (SQLite3 $db): void {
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
