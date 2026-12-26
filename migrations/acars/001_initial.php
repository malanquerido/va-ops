<?php

declare(strict_types=1);

return static function (SQLite3 $db): void {
    $db->exec('CREATE TABLE IF NOT EXISTS arrivals (
        booking_id TEXT PRIMARY KEY, status TEXT NOT NULL, updated_at TEXT NOT NULL
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS arrivals_updated_at ON arrivals (updated_at)');
    $db->exec("CREATE TABLE IF NOT EXISTS departure_info (
        session TEXT PRIMARY KEY, callsign TEXT NOT NULL, airport TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'waiting', first_seen INTEGER NOT NULL, updated_at INTEGER NOT NULL
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS departure_info_updated_at ON departure_info (updated_at)');
    $db->exec('CREATE INDEX IF NOT EXISTS departure_info_route ON departure_info (callsign, airport, updated_at)');
    $db->exec("CREATE TABLE IF NOT EXISTS viff_timings (
        session TEXT PRIMARY KEY, tobt TEXT, ctot TEXT, airborne INTEGER NOT NULL, updated_at INTEGER NOT NULL,
        departure_details TEXT NOT NULL DEFAULT '{}'
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS viff_timings_updated_at ON viff_timings (updated_at)');
    $db->exec('CREATE TABLE IF NOT EXISTS messages (
        id INTEGER PRIMARY KEY AUTOINCREMENT, stamp INTEGER NOT NULL,
        station TEXT NOT NULL, aircraft TEXT NOT NULL, kind TEXT NOT NULL,
        body TEXT NOT NULL, status TEXT NOT NULL, actor TEXT
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS messages_status ON messages (status, id)');
    $db->exec('CREATE INDEX IF NOT EXISTS messages_stamp ON messages (stamp)');
    $db->exec('CREATE TABLE IF NOT EXISTS automatic_messages (
        delivery_key TEXT PRIMARY KEY, message_id INTEGER NOT NULL REFERENCES messages(id) ON DELETE CASCADE
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS automatic_message_id ON automatic_messages (message_id)');
    $db->exec('CREATE TABLE IF NOT EXISTS message_submissions (
        token TEXT PRIMARY KEY, stamp INTEGER NOT NULL
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS submissions_stamp ON message_submissions (stamp)');
    $db->exec('CREATE TABLE IF NOT EXISTS message_dispatches (
        message_id INTEGER PRIMARY KEY REFERENCES messages(id) ON DELETE CASCADE,
        submission TEXT NOT NULL REFERENCES message_submissions(token) ON DELETE CASCADE
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS dispatch_submission ON message_dispatches (submission)');
    $db->exec('CREATE INDEX IF NOT EXISTS messages_aircraft ON messages (aircraft, id)');
    $db->exec("CREATE TABLE IF NOT EXISTS message_details (
        message_id INTEGER PRIMARY KEY REFERENCES messages(id) ON DELETE CASCADE,
        type TEXT NOT NULL DEFAULT 'telex', network TEXT NOT NULL DEFAULT 'hoppie', error TEXT
    )");
    $db->exec('CREATE TABLE IF NOT EXISTS message_dispatchers (
        message_id INTEGER PRIMARY KEY REFERENCES messages(id) ON DELETE CASCADE,
        name TEXT NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS sayintentions_deliveries (
        message_id INTEGER PRIMARY KEY REFERENCES messages(id) ON DELETE CASCADE,
        account INTEGER NOT NULL, flight_id INTEGER NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS delay_reports (
        message_id INTEGER PRIMARY KEY REFERENCES messages(id) ON DELETE CASCADE,
        minutes INTEGER NOT NULL, owner TEXT, owner_name TEXT, resolved INTEGER NOT NULL DEFAULT 0,
        revision INTEGER NOT NULL DEFAULT 0
    )');
    $db->exec('CREATE INDEX IF NOT EXISTS open_delays ON delay_reports (resolved, message_id)');
    $db->exec('CREATE TABLE IF NOT EXISTS arrival_contacts (
        network TEXT NOT NULL, aircraft TEXT NOT NULL, track TEXT, booking TEXT,
        waiting INTEGER NOT NULL, PRIMARY KEY (network, aircraft)
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS message_reads (
        message_id INTEGER NOT NULL REFERENCES messages(id) ON DELETE CASCADE,
        actor TEXT NOT NULL, PRIMARY KEY (message_id, actor)
    )');
};
