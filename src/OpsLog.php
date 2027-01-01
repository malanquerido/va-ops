<?php

declare(strict_types=1);

namespace VaAcars;

use InvalidArgumentException;
use SQLite3;
use SQLite3Result;

final class OpsLog
{
    public const AUTOMATIC_WAIT_SECONDS = 600;
    public const DEPARTURE_KEY_PREFIX = 'departure:';
    public const LOGON_KEY_PREFIX = 'logon:';
    public const DEPARTURE_WAIT_SECONDS = 7200;
    private const ARRIVAL_CONTACT_TTL = 86400;
    private const WAITS_AT_GATE = "EXISTS (SELECT 1 FROM automatic_messages queued
        WHERE queued.message_id = m.id AND queued.delivery_key GLOB '" . self::DEPARTURE_KEY_PREFIX . "*')";
    private const UNREAD = "m.status = 'received' AND m.kind = 'manual_in' AND NOT EXISTS (
        SELECT 1 FROM message_reads r WHERE r.actor = ? AND r.message_id = m.id
    )";
    private const MESSAGE_FIELDS = "m.*, COALESCE(d.type, 'telex') AS type,
        COALESCE(d.network, 'hoppie') AS network, d.error, a.name AS dispatcher_name,
        CASE WHEN m.status = 'pending' THEN " . self::WAITS_AT_GATE . ' ELSE 0 END AS waits_at_gate';
    private const MESSAGE_TABLES = 'messages m LEFT JOIN message_details d ON d.message_id = m.id
        LEFT JOIN message_dispatchers a ON a.message_id = m.id';

    private SQLite3 $db;

    public function __construct(string $directory)
    {
        $this->db = openDatabase($directory, 'acars.sqlite3');
    }

    private ?array $board = null;
    private array $awaitingBoard = [];

    public function registry(): FlightRegistry
    {
        return new FlightRegistry($this->db);
    }

    /** Inbound messages are logged immediately, before this worker pass has matched its feeds. */
    public function useFlights(?array $board, ?string $network = null): void
    {
        $this->board = $board;
        if ($network !== null) {
            foreach ($board['flights'] ?? [] as $row) {
                $alias = $row['vamsys']['hoppie_callsign'] ?? null;
                if ($alias && ($id = FlightRegistry::resolve($board, $alias, $network)) !== null) {
                    $this->registry()->rememberAddress($id, $network, $alias);
                }
            }
        }
        foreach ($this->awaitingBoard[$network ?? ''] ?? [] as $id => $call) {
            $flight = FlightRegistry::resolve($board, $call, $network);
            if ($flight !== null) {
                $this->registry()->rememberAddress($flight, $network, $call);
                $this->query('UPDATE messages SET operational_flight_id = ? WHERE id = ? AND operational_flight_id IS NULL',
                    [$flight, $id]);
            }
        }
        unset($this->awaitingBoard[$network ?? '']);
    }

    public static function delayMinutes(string $text): ?int
    {
        return preg_match('/\ADLY ([1-9][0-9]{0,2})(?: .+)?\z/is', trim($text), $delay)
            ? (int) $delay[1] : null;
    }

    public function record(
        string $station,
        string $aircraft,
        string $kind,
        string $body,
        string $status,
        ?string $actor = null,
        string $type = 'telex',
        string $network = 'hoppie',
        ?string $error = null,
        ?string $dispatcherName = null,
        ?int $stamp = null,
        ?int $expiresAt = null,
        ?int $flightId = null,
    ): int {
        $flight = $flightId ?? FlightRegistry::resolve($this->board, $aircraft, $network);
        $this->query(
            'INSERT INTO messages (stamp, station, aircraft, kind, body, status, actor, operational_flight_id, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, (SELECT id FROM operational_flights WHERE id = ?), ?)',
            [$stamp ?? time(), $station, $aircraft, $kind, substr($body, 0, 4096), $status, $actor, $flight, $expiresAt]
        );
        $id = $this->db->lastInsertRowID();
        if ($flight !== null && isset(Hoppie::LABELS[$network])) {
            $this->registry()->rememberAddress($flight, $network, $aircraft);
        }
        if ($this->board === null && str_ends_with($kind, '_in')) {
            $this->awaitingBoard[$network][$id] = $aircraft;
        }
        if ($type !== 'telex' || $network !== 'hoppie' || $error !== null) {
            $this->query('INSERT INTO message_details VALUES (?, ?, ?, ?)',
                [$id, $type, $network, $error]);
        }
        if ($dispatcherName !== null) {
            $this->query('INSERT INTO message_dispatchers (message_id, name) VALUES (?, ?)', [$id, $dispatcherName]);
        }
        if ($kind === 'manual_in' && $type === 'telex' && $status === 'received'
            && ($minutes = self::delayMinutes($body)) !== null) {
            $this->query('INSERT INTO delay_reports (message_id, minutes) VALUES (?, ?)', [$id, $minutes]);
        }
        return $id;
    }

    public function viffFlightId(string $session, string $address): ?int
    {
        if (empty($this->board['sources']['vatsim'])) {
            return null;
        }
        $id = null;
        foreach ($this->board['flights'] as $key => $row) {
            if (($row['vatsim']['viff_session'] ?? null) !== $session || RecipientResolver::address($key, $row) !== $address) {
                continue;
            }
            $flight = FlightRegistry::rowId($row, $this->board['sources']);
            if ($id !== null || $flight === null) {
                return null;
            }
            $id = $flight;
        }
        return $id;
    }

    public function updateDelay(int $id, int $revision, string $action, array $actor): bool
    {
        // Only one dispatcher can claim a revision, even across simultaneous browser requests.
        [$change, $guard, $values] = match ($action) {
            'claim' => ['owner = ?, owner_name = ?', 'owner IS NULL', [$actor['id'], $actor['name'] ?: $actor['id'], $id, $revision]],
            'release' => $actor['admin']
                ? ['owner = NULL, owner_name = NULL', 'owner IS NOT NULL', [$id, $revision]]
                : ['owner = NULL, owner_name = NULL', 'owner = ?', [$id, $revision, $actor['id']]],
            'resolve' => ['resolved = 1', 'owner = ?', [$id, $revision, $actor['id']]],
            default => throw new InvalidArgumentException('Invalid delay action.'),
        };
        $this->query("UPDATE delay_reports SET $change, revision = revision + 1
            WHERE message_id = ? AND revision = ? AND resolved = 0 AND $guard", $values);
        return $this->db->changes() === 1;
    }

    public function latest(array $filters = [], string $actor = '', int $limit = 20, int $offset = 0): array
    {
        [$where, $parameters] = self::messageCriteria($filters, $actor);
        $order = ($filters['order'] ?? '') === 'asc' ? 'ASC' : 'DESC';
        $sort = ($filters['sort'] ?? '') === 'callsign' ? "m.aircraft $order, COALESCE(m.changed_at, m.stamp) DESC, m.id DESC"
            : "COALESCE(m.changed_at, m.stamp) $order, m.id $order";
        return $this->rows('SELECT ' . self::MESSAGE_FIELDS . ", t.minutes AS delay_minutes, t.owner, t.owner_name, t.resolved, t.revision,
            r.actor IS NULL AND m.kind = 'manual_in' AND m.status = 'received' AS unread FROM "
            . self::MESSAGE_TABLES . ' LEFT JOIN delay_reports t ON t.message_id = m.id LEFT JOIN message_reads r ON r.message_id = m.id AND r.actor = ?'
            . $where . " ORDER BY $sort LIMIT ? OFFSET ?", [$actor, ...$parameters, $limit, $offset]);
    }

    public function countMessages(array $filters, string $actor = ''): int
    {
        [$where, $parameters] = self::messageCriteria($filters, $actor);
        $tables = 'messages m' . (($filters['type'] ?? '') === '' ? '' : ' LEFT JOIN message_details d ON d.message_id = m.id');
        return (int) $this->query('SELECT COUNT(*) FROM ' . $tables . $where, $parameters)->fetchArray(SQLITE3_NUM)[0];
    }

    private static function messageCriteria(array $filters, string $actor): array
    {
        $conditions = [];
        $parameters = [];
        if (($filters['type'] ?? '') === 'unread') {
            $conditions[] = self::UNREAD;
            $parameters[] = $actor;
            unset($filters['type']);
        } elseif (($filters['type'] ?? '') === 'delays') {
            $conditions[] = 'm.id IN (SELECT message_id FROM delay_reports WHERE resolved = 0)';
            unset($filters['type']);
        }
        foreach (['station' => 'm.station = ?', 'callsign' => 'instr(m.aircraft, ?) = 1',
            'type' => "COALESCE(d.type, 'telex') = ?", 'message' => 'instr(lower(m.body), lower(?)) > 0'] as $field => $condition) {
            if (($filters[$field] ?? '') !== '') {
                $conditions[] = $condition;
                $parameters[] = $filters[$field];
            }
        }
        foreach (['from' => '>=', 'to' => '<'] as $field => $operator) {
            if (isset($filters[$field])) {
                $conditions[] = "COALESCE(m.changed_at, m.stamp) $operator ?";
                $parameters[] = $filters[$field];
            }
        }
        return [$conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions), $parameters];
    }

    public function types(): array
    {
        return array_values(array_unique(['telex', ...array_column(
            $this->rows('SELECT DISTINCT type FROM message_details ORDER BY type'), 'type'
        )]));
    }

    /** @param array{stamp: int, id: int}|null $before */
    public function history(string $aircraft, array $stations, int $limit = Settings::DEFAULT_PAGE_SIZE, int $offset = 0, ?int $through = null,
        ?string $network = null, ?int $flightId = null, ?array $before = null): array
    {
        [$where, $parameters] = self::historyCriteria($aircraft, $stations, $through, $network, $flightId);
        if ($before !== null) {
            $where .= ' AND (COALESCE(m.changed_at, m.stamp), m.id) < (?, ?)';
            $parameters[] = $before['stamp'];
            $parameters[] = $before['id'];
        }
        return $this->rows('SELECT ' . self::MESSAGE_FIELDS . ' FROM ' . self::MESSAGE_TABLES
            . $where . ' ORDER BY COALESCE(m.changed_at, m.stamp) DESC, m.id DESC LIMIT ? OFFSET ?', [...$parameters, $limit, $offset]);
    }

    public function countHistory(string $aircraft, array $stations, int $through, ?string $network, ?int $flightId = null): int
    {
        [$where, $parameters] = self::historyCriteria($aircraft, $stations, $through, $network, $flightId);
        $tables = 'messages m' . ($network === null ? '' : ' LEFT JOIN message_details d ON d.message_id = m.id');
        return (int) $this->query('SELECT COUNT(*) FROM ' . $tables . $where, $parameters)->fetchArray(SQLITE3_NUM)[0];
    }

    private static function historyCriteria(string $aircraft, array $stations, ?int $through, ?string $network, ?int $flightId): array
    {
        $placeholders = implode(', ', array_fill(0, count($stations), '?'));
        if ($flightId !== null) {
            return [" WHERE m.operational_flight_id = ? AND m.station IN ($placeholders)" . ($through === null ? '' : ' AND m.id <= ?'),
                [$flightId, ...$stations, ...($through === null ? [] : [$through])]];
        }
        return [" WHERE m.aircraft = ? AND m.station IN ($placeholders)" . ($through === null ? '' : ' AND m.id <= ?')
            . ($network === null ? '' : " AND COALESCE(d.network, 'hoppie') = ?"),
            [$aircraft, ...$stations, ...($through === null ? [] : [$through]), ...($network === null ? [] : [$network])]];
    }

    public function unread(string $actor): array
    {
        return $this->query('SELECT COUNT(*) AS count, COALESCE(MAX(m.id), 0) AS latest FROM messages m WHERE '
            . self::UNREAD, [$actor])->fetchArray(SQLITE3_ASSOC);
    }

    public function latestMessageId(): int
    {
        return (int) $this->db->querySingle('SELECT COALESCE(MAX(id), 0) FROM messages');
    }

    public function markRead(string $actor, int $id): void
    {
        $this->query("INSERT OR IGNORE INTO message_reads SELECT id, ? FROM messages
            WHERE id = ? AND status = 'received' AND kind = 'manual_in'",
            [$actor, $id]);
    }

    public function markUnread(string $actor, int $id): void
    {
        $this->query('DELETE FROM message_reads WHERE actor = ? AND message_id = ?', [$actor, $id]);
    }

    public function flightMessage(int $id): ?array
    {
        return $this->query("SELECT m.aircraft, m.stamp, m.operational_flight_id, COALESCE(d.network, 'hoppie') AS network
            FROM messages m LEFT JOIN message_details d ON d.message_id = m.id WHERE m.id = ?", [$id])
            ->fetchArray(SQLITE3_ASSOC) ?: null;
    }

    public function replyTarget(int $messageId): ?array
    {
        return $this->query(
            'SELECT m.station, m.aircraft, COALESCE(d.network, \'hoppie\') AS network FROM ' . self::MESSAGE_TABLES
            . " WHERE m.id = ? AND m.kind = 'manual_in'",
            [$messageId]
        )->fetchArray(SQLITE3_ASSOC) ?: null;
    }

    /** A landing can be visible through both telemetry and a later vAMSYS update. */
    public function updateContacts(string $network, array $landings, array $contacts, ?int $now = null): array
    {
        $now ??= time();
        $newLandings = [];
        foreach ($landings as $aircraft => $leg) {
            $track = $leg['track'] ?? null;
            $booking = $leg['booking'] ?? null;
            $old = $this->query('SELECT track, booking FROM arrival_contacts WHERE network = ? AND aircraft = ?',
                [$network, $aircraft])->fetchArray(SQLITE3_ASSOC);
            if ($old && ($track === null || $track === $old['track']) && ($booking === null || $booking === $old['booking'])) {
                continue;
            }
            $same = $old && ($booking !== null && $old['booking'] !== null
                ? $booking === $old['booking'] : $track !== null && $track === $old['track']);
            if ($same) {
                $this->query('UPDATE arrival_contacts SET track = COALESCE(?, track), booking = COALESCE(?, booking)
                    WHERE network = ? AND aircraft = ?', [$track, $booking, $network, $aircraft]);
                continue;
            }
            $newLandings[] = (string) $aircraft;
            $this->db->exec('BEGIN IMMEDIATE');
            try {
                foreach ($this->rows("SELECT m.id FROM messages m LEFT JOIN message_details d ON d.message_id = m.id
                    WHERE m.aircraft = ? AND m.status = 'pending' AND m.kind IN ('automatic_out', 'automatic_reply_out')
                    AND COALESCE(d.network, 'hoppie') = ?", [$aircraft, $network]) as $pending) {
                    $this->setStatus($pending['id'], 'expired', 'The aircraft landed before delivery.');
                }
                $this->query('INSERT OR REPLACE INTO arrival_contacts (network, aircraft, track, booking, waiting, landed_at)
                    VALUES (?, ?, ?, ?, 1, ?)', [$network, $aircraft, $track, $booking, $leg['landed_at'] ?? $now]);
                $this->db->exec('COMMIT');
            } catch (\Throwable $error) {
                $this->db->exec('ROLLBACK');
                throw $error;
            }
        }
        foreach ($contacts as $aircraft) {
            $this->query('UPDATE arrival_contacts SET waiting = 0 WHERE network = ? AND aircraft = ? AND waiting = 1',
                [$network, $aircraft]);
        }
        return $newLandings;
    }

    public function awaitingContact(string $network, string $callsign, ?int $now = null): bool
    {
        $row = $this->query('SELECT waiting FROM arrival_contacts WHERE network = ? AND aircraft = ? AND landed_at > ?',
            [$network, $callsign, ($now ?? time()) - self::ARRIVAL_CONTACT_TTL])->fetchArray(SQLITE3_NUM);
        return !empty($row[0]);
    }

    public function recentAircraft(string $network = Hoppie::VATSIM): array
    {
        return array_column($this->rows(
            "SELECT m.aircraft FROM messages m LEFT JOIN message_details d ON d.message_id = m.id
            WHERE m.status = 'received' AND m.stamp >= ? AND COALESCE(d.network, 'hoppie') = ?
            GROUP BY m.aircraft ORDER BY MAX(m.stamp) DESC LIMIT 60",
            [time() - 1800, $network]
        ), 'aircraft');
    }

    public function setStatus(int $id, string $status, ?string $error = null, ?int $stamp = null, ?int $changedAt = null): void
    {
        // The retry deadline uses stamp. Repeated polls with the same reason are not changes.
        if ($status === 'pending' && $stamp === null && $this->query(
            "SELECT 1 FROM messages m LEFT JOIN message_details d ON d.message_id = m.id
             WHERE m.id = ? AND m.status = 'pending' AND (d.error IS ? OR ? IS NULL)", [$id, $error, $error]
        )->fetchArray(SQLITE3_NUM)) {
            return;
        }
        $stamp ??= $status === 'sent' ? time() : null;
        $changed = in_array($status, ['pending', 'expired'], true) ? ($changedAt ?? time()) : null;
        $this->query('UPDATE messages SET status = ?, stamp = COALESCE(?, stamp), changed_at = ? WHERE id = ?',
            [$status, $stamp, $changed, $id]);
        if ($error !== null) {
            $this->query('INSERT INTO message_details (message_id, error) SELECT id, ? FROM messages WHERE id = ?
                ON CONFLICT(message_id) DO UPDATE SET error = excluded.error', [$error, $id]);
        } elseif ($status === 'sent') {
            $this->query('UPDATE message_details SET error = NULL WHERE message_id = ?', [$id]);
        }
    }

    public function refreshPendingBody(int $id, string $body): void
    {
        $this->query("UPDATE messages SET body = ?, changed_at = ? WHERE id = ? AND status = 'pending' AND body != ?",
            [$body, time(), $id, $body]);
    }

    public function retargetPending(int $id, string $station, string $aircraft, string $body): void
    {
        $this->query("UPDATE messages SET station = ?, aircraft = ?, body = ?, changed_at = ?
            WHERE id = ? AND status = 'pending' AND (station != ? OR aircraft != ? OR body != ?)",
            [$station, $aircraft, $body, time(), $id, $station, $aircraft, $body]);
    }

    public function deferAutomatic(?string $key, string $station, string $aircraft, string $kind, string $text, string $reason,
        string $network = Hoppie::VATSIM, ?int $departureStd = null, ?int $flightId = null): void
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $id = $this->record($station, $aircraft, $kind, $text, 'pending', network: $network, error: $reason, flightId: $flightId);
            if ($key !== null) {
                $this->query('INSERT INTO automatic_messages (delivery_key, message_id, departure_std) VALUES (?, ?, ?)
                    ON CONFLICT(delivery_key) DO UPDATE SET message_id = excluded.message_id, departure_std = excluded.departure_std',
                    [$key, $id, $departureStd]);
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    public function deferredAutomatic(string $key): ?array
    {
        return $this->query('SELECT ' . self::MESSAGE_FIELDS . ', aqueue.departure_std FROM ' . self::MESSAGE_TABLES
            . ' JOIN automatic_messages aqueue ON aqueue.message_id = m.id WHERE aqueue.delivery_key = ?', [$key])
            ->fetchArray(SQLITE3_ASSOC) ?: null;
    }

    public function pendingAutomaticReplies(string $station, string $network = Hoppie::VATSIM): array
    {
        return $this->rows('SELECT ' . self::MESSAGE_FIELDS . ", EXISTS (SELECT 1 FROM automatic_messages queued
                WHERE queued.message_id = m.id AND queued.delivery_key GLOB '" . self::LOGON_KEY_PREFIX . "*') AS logon_reply
            FROM " . self::MESSAGE_TABLES . " WHERE m.kind = 'automatic_reply_out' AND m.status = 'pending' AND m.station = ?
                AND COALESCE(d.network, 'hoppie') = ? ORDER BY m.id", [$station, $network]);
    }

    /** @return array<string, array<string, true>> Stations and recipients with queued DEPINFO on this network. */
    public function pendingDepartureRecipients(string $network): array
    {
        $recipients = [];
        foreach ($this->rows('SELECT m.station, m.aircraft FROM ' . self::MESSAGE_TABLES . "
            JOIN automatic_messages queued ON queued.message_id = m.id
            WHERE m.status = 'pending' AND queued.delivery_key GLOB ? AND COALESCE(d.network, 'hoppie') = ?",
            [self::DEPARTURE_KEY_PREFIX . '*', $network]) as $row) {
            $recipients[$row['station']][$row['aircraft']] = true;
        }
        return $recipients;
    }

    public function expirePendingDeparture(array $message, int $now): bool
    {
        $std = $message['departure_std'];
        if (($std ?? $message['stamp']) > $now - self::DEPARTURE_WAIT_SECONDS) {
            return false;
        }
        $this->setStatus($message['id'], 'expired', $std === null
            ? 'OPS stopped retrying DEPINFO after two hours because no scheduled departure time was available.'
            : 'OPS stopped retrying DEPINFO two hours after the scheduled departure at ' . gmdate('H:i', $std) . ' UTC.', changedAt: $now);
        return true;
    }

    public function expireAutomatic(int $now): void
    {
        foreach ($this->rows("SELECT m.id, m.stamp, queued.departure_std FROM messages m
            JOIN automatic_messages queued ON queued.message_id = m.id
            WHERE m.status = 'pending' AND queued.delivery_key GLOB '" . self::DEPARTURE_KEY_PREFIX . "*'
            AND COALESCE(queued.departure_std, m.stamp) <= ?", [$now - self::DEPARTURE_WAIT_SECONDS]) as $message) {
            $this->expirePendingDeparture($message, $now);
        }
        foreach ($this->rows("SELECT m.id, d.error FROM " . self::MESSAGE_TABLES
            . " WHERE m.status = 'pending' AND m.stamp <= ? AND NOT " . self::WAITS_AT_GATE,
            [$now - self::AUTOMATIC_WAIT_SECONDS]) as $message) {
            $lastIssue = trim((string) $message['error']);
            $this->setStatus($message['id'], 'expired', 'OPS stopped retrying after 10 minutes.'
                . ($lastIssue === '' ? '' : ' Last delivery issue: ' . $lastIssue), changedAt: $now);
        }
    }

    public function deleteMessage(int $id): bool
    {
        $this->query('DELETE FROM messages WHERE id = ?', [$id]);
        return $this->db->changes() === 1;
    }

    public function pruneContacts(int $now): void
    {
        $this->query('DELETE FROM arrival_contacts WHERE landed_at <= ?', [$now - self::ARRIVAL_CONTACT_TTL]);
    }

    public function pruneExpiredMessages(int $now): void
    {
        $this->query('DELETE FROM messages WHERE expires_at <= ?', [$now]);
    }

    public function pruneHistory(int $cutoff): void
    {
        $this->query('DELETE FROM messages WHERE stamp < ?', [$cutoff]);
        $this->query('DELETE FROM message_submissions WHERE stamp < ?', [$cutoff]);
        $this->query('DELETE FROM operational_flights WHERE last_seen < ? AND NOT EXISTS
            (SELECT 1 FROM messages WHERE operational_flight_id = operational_flights.id)', [time() - 172800]);
    }

    public function prepareDispatch(
        array $target,
        string $text,
        string $actor,
        string $submission,
        array $networks = ['hoppie'],
        ?array $sayRecipient = null,
        ?string $dispatcherName = null,
        array $hoppieNetworks = [Hoppie::VATSIM],
    ): array
    {
        $available = $sayRecipient === null ? $hoppieNetworks : [...$hoppieNetworks, 'sayintentions'];
        if ($networks === [] || array_diff($networks, $available) !== []) {
            throw new InvalidArgumentException('Select at least one available network.');
        }
        $limit = self::manualTelexBodyLimit(in_array('sayintentions', $networks, true), $target['station']);
        $text = frameTelex($target['station'], self::validateTelex($text, $limit));
        return $this->submitOnce($submission, $actor, function () use ($networks, $target, $text, $actor, $sayRecipient, $submission, $dispatcherName): void {
            foreach (array_unique($networks) as $network) {
                $id = $this->record($target['station'], $target['aircraft'], 'manual_out', $text, 'unknown', $actor,
                    network: $network, dispatcherName: $dispatcherName);
                $this->query('INSERT INTO message_dispatches VALUES (?, ?)', [$id, $submission]);
                if ($network === 'sayintentions') {
                    $this->query('INSERT INTO sayintentions_deliveries VALUES (?, ?, ?)',
                        [$id, $sayRecipient['account'], $sayRecipient['flight_id']]);
                }
            }
        });
    }

    public static function canResend(array $message, array $stations): bool
    {
        return ($message['expires_at'] ?? PHP_INT_MAX) > time()
            && in_array($message['kind'], ['automatic_out', 'automatic_reply_out'], true)
            && isset(Hoppie::LABELS[$message['network']]) && $message['type'] === 'telex'
            && in_array($message['status'], ['sent', 'rejected', 'unknown', 'expired'], true)
            && in_array($message['station'], $stations, true)
            && preg_match(Hoppie::STATION_PATTERN, $message['aircraft']) === 1 && trim($message['body']) !== '';
    }

    public function belongsToAnotherFlight(array $message, ?int $flightId = null): bool
    {
        $id = $message['operational_flight_id'] ?? null;
        return $id !== null
            && ($flightId ?? FlightRegistry::resolve($this->board, $message['aircraft'], $message['network'])) !== $id;
    }

    public function prepareResend(
        int $originalId,
        array $stations,
        string $actor,
        string $submission,
        ?string $dispatcherName = null,
        array $hoppieNetworks = [Hoppie::VATSIM],
    ): array
    {
        return $this->submitOnce($submission, $actor, function () use ($originalId, $stations, $actor, $submission, $dispatcherName, $hoppieNetworks): void {
            $original = $this->query('SELECT ' . self::MESSAGE_FIELDS . ' FROM ' . self::MESSAGE_TABLES
                . ' WHERE m.id = ?', [$originalId])->fetchArray(SQLITE3_ASSOC);
            if ($original === false || !self::canResend($original, $stations)) {
                throw new InvalidArgumentException('This automatic TELEX cannot be resent.');
            }
            if ($this->belongsToAnotherFlight($original)) {
                throw new InvalidArgumentException('This TELEX no longer matches the active flight.');
            }
            if (!in_array($original['network'], $hoppieNetworks, true)) {
                throw new InvalidArgumentException('Set the Hoppie logon for this TELEX route in .env to resend.');
            }
            $id = $this->record($original['station'], $original['aircraft'], 'manual_out', $original['body'], 'unknown', $actor,
                network: $original['network'], dispatcherName: $dispatcherName, expiresAt: $original['expires_at']);
            $this->query('INSERT INTO message_dispatches VALUES (?, ?)', [$id, $submission]);
        });
    }

    private function submitOnce(string $submission, string $actor, \Closure $write): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $submission)) {
            throw new InvalidArgumentException('Reload the conversation before sending this message.');
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->query('INSERT OR IGNORE INTO message_submissions VALUES (?, ?)', [$submission, time()]);
            $created = $this->db->changes() === 1;
            if ($created) {
                $write();
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
        return ['created' => $created, 'messages' => $this->rows('SELECT ' . self::MESSAGE_FIELDS . ', s.flight_id FROM '
            . self::MESSAGE_TABLES . ' JOIN message_dispatches x ON x.message_id = m.id
            LEFT JOIN sayintentions_deliveries s ON s.message_id = m.id
            WHERE x.submission = ? AND m.actor = ? ORDER BY m.id', [$submission, $actor])];
    }

    public static function manualTelexBodyLimit(bool $sayIntentions, string $station = 'A'): int
    {
        return ($sayIntentions ? SayIntentions::TELEX_MAX_LENGTH : Hoppie::TELEX_MAX_LENGTH) - strlen(frameTelex($station, ''));
    }

    public static function validateTelex(string $text, int $max = Hoppie::TELEX_MAX_LENGTH, bool $allowWrap = false): string
    {
        $text = normalizeTelex(trim(str_replace(["\r\n", "\r"], "\n", $text), "\n"));
        if (trim($text) === '' || strlen($text) > $max || preg_match('/[^\x20-\x7e\n]/', $text)) {
            throw new InvalidArgumentException("Enter between 1 and {$max} characters using plain ASCII.");
        }
        $lineLengths = array_map('strlen', explode("\n", $text));
        if ($allowWrap) {
            $breaks = array_sum(array_map(static fn (int $length): int => intdiv(max(0, $length - 1), Hoppie::TELEX_LINE_WIDTH), $lineLengths));
            if (strlen($text) + $breaks > $max) {
                throw new InvalidArgumentException("The wrapped message exceeds {$max} characters.");
            }
        } elseif (max($lineLengths) > Hoppie::TELEX_LINE_WIDTH) {
            throw new InvalidArgumentException('Use at most ' . Hoppie::TELEX_LINE_WIDTH . ' characters per line.');
        }
        return $text;
    }

    private function rows(string $sql, array $parameters = []): array
    {
        $result = $this->query($sql, $parameters);
        $rows = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }
        return $rows;
    }

    private function query(string $sql, array $parameters = []): SQLite3Result
    {
        $query = $this->db->prepare($sql);
        foreach ($parameters as $index => $value) {
            $query->bindValue($index + 1, $value);
        }
        return $query->execute();
    }
}
