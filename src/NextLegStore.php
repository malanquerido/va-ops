<?php

declare(strict_types=1);

namespace VaAcars;

use SQLite3;
use SQLite3Result;

/** Persist NEXT booking attempts separately from the pilot's authorization. */
final class NextLegStore
{
    public const BOOKING_TTL = 86400;

    private SQLite3 $db;

    public function __construct(Config $config)
    {
        $this->db = openDatabase($config->dataDirectory(), 'worker.sqlite3');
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
                SELECT 1 FROM vamsys_pilot_connections WHERE connection = ? AND refresh_expires_at > ?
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

    private function query(string $sql, array $arguments): SQLite3Result
    {
        $statement = $this->db->prepare($sql);
        foreach ($arguments as $index => $value) {
            $statement->bindValue($index + 1, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        return $statement->execute();
    }
}
