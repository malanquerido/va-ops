<?php

declare(strict_types=1);

namespace VaAcars;

use SQLite3;
use SQLite3Result;

/** Persist the matcher's confirmed groups, never positions or provisional links. */
final class FlightRegistry
{
    private array $statements = [];

    public function __construct(private SQLite3 $db)
    {
    }

    private function query(string $sql, array $values): SQLite3Result
    {
        $statement = $this->statements[$sql] ??= $this->db->prepare($sql);
        $statement->reset();
        foreach ($values as $i => $value) {
            $statement->bindValue($i + 1, $value);
        }
        return $statement->execute();
    }

    public function sync(array &$rows, array $sources, int $now): void
    {
        if (!$rows) {
            return;
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            // Reserve bookings first so a split track cannot take a live booking's history.
            $claimed = [];
            $active = array_filter($sources);
            foreach ([true, false] as $booked) {
                foreach ($rows as $key => &$row) {
                    $fresh = array_intersect_key($row, $active);
                    if (isset($fresh['vamsys']) !== $booked) {
                        continue;
                    }
                    foreach (array_keys($row) as $source) {
                        unset($row[$source]['ops_id']);
                    }
                    $refs = [];
                    foreach ($fresh as $provider => $data) {
                        $session = (string) ($data['session'] ?? '');
                        if ($session === '' || !empty($data['provisional'])) {
                            continue;
                        }
                        $call = $data['callsign'] ?? ActiveFlights::callsign($key);
                        if (in_array($provider, ['vatsim', 'ivao'], true)) {
                            $session = (($data['cid'] ?? 0) ?: $call) . ':' . $session;
                        }
                        $refs[] = [$provider, $session, $call];
                        if ($provider === 'vamsys' && !empty($data['crew']['session'])) {
                            $refs[] = ['vamsys', $data['crew']['session'], $data['crew']['callsign']];
                        }
                    }
                    if (!$refs) {
                        continue;
                    }
                    $id = $this->identify(new Flight($fresh), $refs, $claimed, $now);
                    $claimed[$id] = true;
                    foreach ($refs as [$provider, $session, $call]) {
                        $row[$provider]['ops_id'] = $id;
                        $this->query('INSERT INTO flight_sources VALUES (?, ?, ?, ?, ?)
                            ON CONFLICT(flight, provider, session, callsign) DO UPDATE SET last_seen = excluded.last_seen',
                            [$id, $provider, $session, $call, $now]);
                    }
                }
                unset($row);
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    private function identify(Flight $leg, array $refs, array $claimed, int $now): int
    {
        $bookingIds = $standalone = $linked = [];
        foreach ($refs as [$provider, $session]) {
            $booking = $provider === 'vamsys';
            $prior = $this->query("SELECT f.*, EXISTS(SELECT 1 FROM flight_sources b
                    WHERE b.flight = f.id AND b.provider = 'vamsys') AS booked
                FROM flight_sources s JOIN operational_flights f ON f.id = s.flight
                WHERE s.provider = ? AND s.session = ? AND s.last_seen >= ?
                ORDER BY s.last_seen DESC, f.id DESC LIMIT 1",
                [$provider, $session, $booking ? 0 : $now - FlightMatching::RECONNECT_SECONDS])->fetchArray(SQLITE3_ASSOC);
            if (!$prior || isset($claimed[$prior['id']])) {
                continue;
            }
            $id = $prior['id'];
            if ($booking) {
                $bookingIds[$id] = true;
            } elseif ($leg->departure && $prior['departure'] && $leg->departure !== $prior['departure']) {
                // A new origin starts another leg even if ATC never disconnected.
                continue;
            } elseif ($prior['landed'] && $leg->arrival && $leg->arrival !== 'ZZZZ'
                && ($prior['diverted_to'] ?? $prior['destination']) !== $leg->arrival) {
                continue;
            } elseif ($prior['booked']) {
                $linked[$id] = true;
            } else {
                $standalone[$id] = true;
            }
        }
        // Never join two different bookings through a reused network connection.
        $ids = $bookingIds + $standalone;
        if (!$leg->booking && count($linked) === 1) {
            $ids = $linked + $ids;
        }
        $id = array_key_first($ids);
        $destination = $leg->booking['original_arrival'] ?? $leg->arrival;
        if ($destination === 'ZZZZ') {
            $destination = null;
        }
        $diversion = isset($leg->booking['original_arrival']) ? $leg->arrival : null;
        $landed = !empty($leg->booking['landed']) || !empty($leg->atc['sample']['landing_at'])
            || !empty($leg->si['sample']['landing_at']);
        if ($id === null) {
            $this->query('INSERT INTO operational_flights(departure,destination,diverted_to,first_seen,last_seen,landed)
                VALUES (?,?,?,?,?,?)', [$leg->departure, $destination, $diversion, $now, $now, (int) $landed]);
            return $this->db->lastInsertRowID();
        }
        unset($ids[$id]);
        foreach ($ids as $other => $_) {
            // Independently observed tracks can later be confirmed as one flight.
            $this->query('UPDATE messages SET operational_flight_id = ? WHERE operational_flight_id = ?', [$id, $other]);
            $this->query('UPDATE OR IGNORE flight_sources SET flight = ? WHERE flight = ?', [$id, $other]);
            $this->query('UPDATE operational_flights SET first_seen = min(first_seen,
                (SELECT first_seen FROM operational_flights WHERE id = ?)) WHERE id = ?', [$other, $id]);
            $this->query('DELETE FROM operational_flights WHERE id = ?', [$other]);
        }
        $this->query('UPDATE operational_flights SET last_seen = ?, departure = COALESCE(?, departure),
            destination = COALESCE(?, destination), diverted_to = ?, landed = max(landed, CAST(? AS INTEGER)) WHERE id = ?',
            [$now, $leg->departure, $destination, $diversion, (int) $landed, $id]);
        return $id;
    }

    /** A Hoppie address is evidence of routing only. Never reuse it as a leg identifier. */
    public function rememberAddress(int $flight, string $network, string $call): void
    {
        $this->query("INSERT INTO flight_sources (flight, provider, session, callsign, last_seen)
            SELECT id, 'hoppie', ?, ?, ? FROM operational_flights WHERE id = ?
            ON CONFLICT(flight, provider, session, callsign) DO UPDATE SET last_seen = excluded.last_seen
            WHERE last_seen < excluded.last_seen", [$network, $call, time(), $flight]);
    }

    public static function rowId(array $row, array $sources): ?int
    {
        $ids = [];
        foreach ($row as $source => $data) {
            if (!empty($data['provisional'])) {
                return null;
            }
            if (!empty($sources[$source]) && isset($data['ops_id'])) {
                $ids[$data['ops_id']] = true;
            }
        }
        return count($ids) === 1 ? array_key_first($ids) : null;
    }

    /** A provisional preview still belongs to the booking, but cannot own ACARS messages. */
    public static function briefingId(array $row, array $sources): ?int
    {
        if (!empty($sources['vamsys']) && isset($row['vamsys']['ops_id'])) {
            return $row['vamsys']['ops_id'];
        }
        return self::rowId($row, $sources);
    }

    /** A scheduled booking may acquire a different list key before the next refresh. */
    public static function activeKey(?array $snapshot, int $id, bool $forMessage = false): ?string
    {
        $match = null;
        foreach ($snapshot['flights'] ?? [] as $key => $row) {
            $candidate = $forMessage ? self::rowId($row, $snapshot['sources']) : self::briefingId($row, $snapshot['sources']);
            if ($candidate !== $id) {
                continue;
            }
            if ($match !== null) {
                return null;
            }
            $match = (string) $key;
        }
        return $match;
    }

    public static function draftMatches(string $submitted, int $history, int $current): bool
    {
        return $submitted === (string) $history && $history === $current;
    }

    public static function resolve(?array $snapshot, string $address, ?string $network): ?int
    {
        $id = null;
        foreach ($snapshot['flights'] ?? [] as $key => $row) {
            $route = ActiveFlights::hoppieRoute($row);
            if ($network !== null && $network !== 'sayintentions' && $route !== null && $route !== $network) {
                continue;
            }
            if (RecipientResolver::address($key, $row) !== $address || !empty($row['vamsys']['booking_only'])) {
                continue;
            }
            $source = $network === Hoppie::IVAO ? 'ivao' : 'vatsim';
            if (!empty($snapshot['previous_legs'][$source][ActiveFlights::callsign($key)])
                || $id !== null || !empty($row['vamsys']['no_live_telex'])) {
                return null;
            }
            $id = self::rowId($row, $snapshot['sources']);
            if ($id === null) {
                return null;
            }
        }
        return $id;
    }
}
