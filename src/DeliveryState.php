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

    private const SESSION_TTL = 1800;
    private const SLOT_TTL = 900;
    private const SLOTS = ['tobt', 'tsat', 'ctot'];
    private const VIFF_FIELDS = [...self::SLOTS, 'runway', 'sid'];

    // Keep the notification baseline independent of what is still usable in forecasts.
    public function viffBaseline(string $session, int $now): array
    {
        $row = $this->departureQuery('SELECT tobt, ctot, airborne, departure_details, confirmed FROM viff_timings
            WHERE session = ? AND updated_at > ?', [$session, $now - self::SESSION_TTL])->fetchArray(SQLITE3_ASSOC);
        $defaults = ['tobt' => null, 'ctot' => null, 'airborne' => 0, 'tsat' => null, 'runway' => null,
            'sid' => null, 'is_cdm' => null, 'confirmed' => []];
        if (!$row) {
            return $defaults;
        }
        $details = json_decode($row['departure_details'], true, flags: JSON_THROW_ON_ERROR);
        $row['confirmed'] = json_decode($row['confirmed'], true, flags: JSON_THROW_ON_ERROR);
        unset($row['departure_details']);
        return $row + $details + $defaults;
    }

    public function viffTimings(string $session, int $now, array $flight = []): array
    {
        $times = $this->viffBaseline($session, $now);
        // Keep the assignment visible without treating an expired slot as a live constraint.
        $times['assigned_ctot'] = $times['ctot'] ?? $times['assigned_ctot'] ?? null;
        $leg = $flight['vamsys'] ?? [];
        $sample = $flight['vatsim']['sample'] ?? [];
        $times['airborne'] = (int) ($times['airborne'] || !empty($leg['airborne']) || !empty($leg['landed'])
            || !empty($sample['airborne']) || isset($sample['takeoff_at']) || isset($sample['landing_at']));
        $moving = !empty($sample['off_blocks']) || isset($leg['atd']) || FlightPhase::offBlocks($leg['phase'] ?? null)
            || FlightPhase::offBlocks($sample['phase'] ?? null) || ($flight['vatsim']['groundspeed'] ?? 0) > 2;
        foreach (self::VIFF_FIELDS as $field) {
            if ($times['airborne'] || ($moving && in_array($field, ['tobt', 'tsat'], true))
                || ($times['confirmed'][$field] ?? 0) <= $now - self::SLOT_TTL) {
                $times[$field] = null;
            }
        }
        unset($times['confirmed']);
        return $times;
    }

    public function saveViffTimings(string $session, array $times, int $now, ?array $observed = null): void
    {
        $observed ??= $times;
        if ($times['airborne'] && isset($times['ctot'])) {
            $times['assigned_ctot'] = $times['ctot'];
        } elseif (!$times['airborne']) {
            unset($times['assigned_ctot']);
        }
        $confirmed = $times['confirmed'] ?? [];
        foreach (self::VIFF_FIELDS as $field) {
            if ($times['airborne'] && in_array($field, self::SLOTS, true)) {
                $times[$field] = null;
            }
            if (!isset($times[$field])) {
                unset($confirmed[$field]);
            } elseif (($observed[$field] ?? null) === $times[$field]) {
                $confirmed[$field] = $now;
            }
        }
        $details = json_encode(array_intersect_key($times, array_flip(['tsat', 'runway', 'sid', 'is_cdm', 'assigned_ctot'])), JSON_THROW_ON_ERROR);
        $this->departureQuery('INSERT INTO viff_timings (session, tobt, ctot, airborne, updated_at, departure_details, confirmed)
            VALUES (?, ?, ?, ?, ?, ?, ?) ON CONFLICT(session) DO UPDATE SET tobt = excluded.tobt, ctot = excluded.ctot,
            airborne = excluded.airborne, updated_at = excluded.updated_at, departure_details = excluded.departure_details,
            confirmed = excluded.confirmed',
            [$session, $times['tobt'], $times['ctot'], $times['airborne'], $now, $details, json_encode($confirmed, JSON_THROW_ON_ERROR)]);
    }

    // Network presence keeps the leg alive without refreshing any vIFF values.
    public function touchViffSessions(array $sessions, int $now): void
    {
        foreach (array_chunk($sessions, 500) as $batch) {
            $keys = implode(',', array_fill(0, count($batch), '?'));
            $this->departureQuery("UPDATE viff_timings SET updated_at = ? WHERE updated_at > ? AND updated_at < ?
                AND session IN ($keys)", [$now, $now - self::SESSION_TTL, $now, ...$batch]);
        }
    }

    private function departureQuery(string $sql, array $parameters): \SQLite3Result
    {
        $query = $this->db->prepare($sql);
        foreach ($parameters as $index => $value) {
            $query->bindValue($index + 1, $value);
        }
        return $query->execute();
    }

    public function pruneOperational(DateTimeImmutable $now): void
    {
        $cutoff = $now->modify('-48 hours');
        $query = $this->db->prepare('DELETE FROM arrivals WHERE updated_at < :cutoff');
        $query->bindValue(':cutoff', $cutoff->format('Y-m-d H:i:s'), SQLITE3_TEXT);
        $query->execute();
        $this->departureQuery('DELETE FROM departure_info WHERE updated_at < ?', [$cutoff->getTimestamp()]);
        $this->departureQuery('DELETE FROM viff_timings WHERE updated_at <= ?', [$now->getTimestamp() - self::SESSION_TTL]);
    }

}
