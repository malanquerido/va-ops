<?php

declare(strict_types=1);

return static function (\SQLite3 $db): void {
    $db->exec('CREATE TABLE next_leg_connections (
        pilot TEXT NOT NULL,
        airline TEXT NOT NULL,
        connection TEXT NOT NULL UNIQUE,
        tokens TEXT NOT NULL,
        refresh_expires_at INTEGER NOT NULL,
        PRIMARY KEY (pilot, airline)
    )');
    $db->exec('CREATE TABLE next_leg_bookings (
        source_booking TEXT PRIMARY KEY,
        destination TEXT NOT NULL,
        request TEXT NOT NULL,
        requested_at INTEGER NOT NULL,
        booked_callsign TEXT,
        booking_id TEXT
    )');
    $db->exec('CREATE INDEX next_leg_requested_at ON next_leg_bookings (requested_at)');
    $db->exec('CREATE INDEX next_leg_refresh_expires ON next_leg_connections (refresh_expires_at)');
};
