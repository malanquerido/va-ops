<?php

declare(strict_types=1);

namespace VaAcars;

use DateTimeImmutable;
use SQLite3;

final class DeliveryState
{
    private SQLite3 $db;

    public function __construct(string $directory)
    {
        $this->db = openDatabase($directory, "acars.sqlite3");
        $this->db->exec('CREATE TABLE IF NOT EXISTS arrivals (
            booking_id TEXT PRIMARY KEY, status TEXT NOT NULL, updated_at TEXT NOT NULL
        )');
        $this->db->exec('CREATE INDEX IF NOT EXISTS arrivals_updated_at ON arrivals (updated_at)');
        $this->db->exec("CREATE TABLE IF NOT EXISTS departure_info (
            session TEXT PRIMARY KEY, callsign TEXT NOT NULL, airport TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'waiting', first_seen INTEGER NOT NULL, updated_at INTEGER NOT NULL
        )");
        $this->db->exec('CREATE INDEX IF NOT EXISTS departure_info_updated_at ON departure_info (updated_at)');
        $this->db->exec('CREATE INDEX IF NOT EXISTS departure_info_route ON departure_info (callsign, airport, updated_at)');
        $this->db->exec("CREATE TABLE IF NOT EXISTS viff_timings (
            session TEXT PRIMARY KEY, tobt TEXT, ctot TEXT, airborne INTEGER NOT NULL, updated_at INTEGER NOT NULL,
            departure_details TEXT NOT NULL DEFAULT '{}'
        )");
        $this->db->exec('CREATE INDEX IF NOT EXISTS viff_timings_updated_at ON viff_timings (updated_at)');
    }

    public function arrivalStatus(string $id, ?string $destination = null): ?string
    {
        $query = $this->db->prepare('SELECT status FROM arrivals WHERE booking_id = :id');
        $query->bindValue(':id', $id, SQLITE3_TEXT);
        $row = $query->execute()->fetchArray(SQLITE3_ASSOC);
        if (!$row) {
            return null;
        }
        [$status, $airport] = explode(':', $row['status'] . ':', 3);
        return $status === 'sent' && $destination && $airport && $airport !== $destination ? null : $status;
    }

    // Preserve the last successful destination during a diversion retry. A pending
    // reservation with unknown transport outcome always blocks another send.
    public function reserveArrival(string $id, ?string $destination = null): bool
    {
        $query = $this->db->prepare(
            "INSERT INTO arrivals VALUES (:id, 'pending', CURRENT_TIMESTAMP)
             ON CONFLICT(booking_id) DO UPDATE SET status = 'pending:' || status, updated_at = CURRENT_TIMESTAMP
             WHERE status LIKE 'sent:%' AND status != 'sent:' || :destination"
        );
        $query->bindValue(':id', $id, SQLITE3_TEXT);
        $query->bindValue(':destination', $destination, $destination === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $query->execute();
        return $this->db->changes() === 1;
    }

    public function finishArrival(string $id, bool $sent, ?string $destination = null): void
    {
        $query = $this->db->prepare("UPDATE arrivals SET status = COALESCE(:sent, substr(status, 9)), updated_at = CURRENT_TIMESTAMP
            WHERE booking_id = :id AND (status LIKE 'pending:%' OR (status = 'pending' AND :sent IS NOT NULL))");
        $query->bindValue(':id', $id, SQLITE3_TEXT);
        $query->bindValue(':sent', $sent ? 'sent' . ($destination ? ':' . $destination : '') : null, $sent ? SQLITE3_TEXT : SQLITE3_NULL);
        $query->execute();
        if (!$sent) {
            $query = $this->db->prepare("DELETE FROM arrivals WHERE booking_id = :id AND status = 'pending'");
            $query->bindValue(':id', $id, SQLITE3_TEXT);
            $query->execute();
        }
    }

    public function pendingArrivals(): array
    {
        $result = $this->db->query("SELECT booking_id, updated_at FROM arrivals WHERE status LIKE 'pending%'");
        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }
        return $rows;
    }

    public function observeDeparture(string $session, string $callsign, string $airport, int $now, bool $moving = false): array
    {
        $this->departureQuery("INSERT INTO departure_info (session, callsign, airport, first_seen, updated_at, status)
            VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT(session) DO UPDATE SET status = excluded.status, updated_at = excluded.updated_at
            WHERE excluded.status = 'closed' AND departure_info.status = 'waiting'",
            [$session, $callsign, $airport, $now, $now, $moving ? 'closed' : 'waiting']);
        return $this->departureQuery('SELECT first_seen, status FROM departure_info WHERE session = ?', [$session])
            ->fetchArray(SQLITE3_ASSOC);
    }

    public function reserveDeparture(string $session, int $now, bool $newBooking = false): bool
    {
        $this->departureQuery("UPDATE departure_info AS target SET status = 'pending', updated_at = ?
            WHERE session = ? AND status = 'waiting' AND (? OR NOT EXISTS (
                SELECT 1 FROM departure_info AS recent WHERE recent.callsign = target.callsign
                AND recent.airport = target.airport AND recent.status IN ('pending', 'sent') AND recent.updated_at >= ?
            ))", [$now, $session, (int) $newBooking, $now - 1800]);
        return $this->db->changes() === 1;
    }

    public function finishDeparture(string $session, bool $sent, int $now): void
    {
        $this->departureQuery("UPDATE departure_info SET status = ?, updated_at = ? WHERE session = ? AND status = 'pending'",
            [$sent ? 'sent' : 'waiting', $now, $session]);
    }

    public function viffTimings(string $session): array
    {
        $row = $this->departureQuery('SELECT tobt, ctot, airborne, departure_details FROM viff_timings WHERE session = ?', [$session])
            ->fetchArray(SQLITE3_ASSOC) ?: ['tobt' => null, 'ctot' => null, 'airborne' => 0, 'departure_details' => '{}'];
        $details = json_decode($row['departure_details'], true, flags: JSON_THROW_ON_ERROR);
        unset($row['departure_details']);
        return $row + $details + ['tsat' => null, 'runway' => null, 'sid' => null, 'is_cdm' => null];
    }

    public function saveViffTimings(string $session, array $times, int $now): void
    {
        $details = json_encode(array_intersect_key($times, array_flip(['tsat', 'runway', 'sid', 'is_cdm'])), JSON_THROW_ON_ERROR);
        $this->departureQuery('INSERT INTO viff_timings (session, tobt, ctot, airborne, updated_at, departure_details)
            VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT(session) DO UPDATE SET tobt = excluded.tobt, ctot = excluded.ctot,
            airborne = excluded.airborne, updated_at = excluded.updated_at, departure_details = excluded.departure_details',
            [$session, $times['tobt'], $times['ctot'], $times['airborne'], $now, $details]);
    }

    private function departureQuery(string $sql, array $parameters): \SQLite3Result
    {
        $query = $this->db->prepare($sql);
        foreach ($parameters as $index => $value) {
            $query->bindValue($index + 1, $value);
        }
        return $query->execute();
    }

    public function pruneArrivals(DateTimeImmutable $cutoff): void
    {
        $query = $this->db->prepare('DELETE FROM arrivals WHERE updated_at < :cutoff');
        $query->bindValue(':cutoff', $cutoff->format('Y-m-d H:i:s'), SQLITE3_TEXT);
        $query->execute();
        $this->departureQuery('DELETE FROM departure_info WHERE updated_at < ?', [$cutoff->getTimestamp()]);
        $this->departureQuery('DELETE FROM viff_timings WHERE updated_at < ?', [$cutoff->getTimestamp()]);
    }

}
