<?php

declare(strict_types=1);

namespace VaAcars;

use InvalidArgumentException;
use RuntimeException;
use SQLite3;

final class Settings
{
    public const TELEX_REPLIES = [
        'HELP' => 'Available commands',
        'LOGON' => 'Confirm ACARS sign-in',
        'START' => 'Confirm ACARS sign-in',
        'VATSIM' => 'Company flights on VATSIM',
        'IVAO' => 'Company flights on IVAO',
        'FRIENDS' => 'Company flights on all sources',
        'CONX' => 'Possible onward flights',
        'ARRINFO' => 'Arrival information',
        'DEPINFO' => 'Departure information',
        'DLY' => 'Acknowledge delay reports',
        'STAND' => 'Arrival stand (VATSIM UK)',
        'TEST' => 'Check the ACARS link',
        'METAR' => 'Airport weather',
    ];
    public const TELEX_TEXT = [
        'HELP' => ['text' => '', 'limit' => 24],
        'LOGON' => ['text' => 'LOGON ACCEPTED.', 'limit' => 24],
        'START' => ['text' => 'LOGON ACCEPTED.', 'limit' => 24],
        'arr_remark' => ['text' => 'THX FOR YOUR FLT', 'limit' => 48],
        'dep_remark' => ['text' => 'PLS TRACK FLT', 'limit' => 48],
    ];
    public const AUTOMATIC_TELEX = ['arrival_info' => 'Arrival Info', 'departure_info' => 'Departure Info',
        'callsign_notice' => 'callsign mismatch notices', 'viff' => 'vIFF updates', 'stand_updates' => 'stand updates after Arrival Info'];

    public const DEFAULT_PAGE_SIZE = 20;
    public const PAGE_SIZES = [10, 20, 30, 40, 50];
    public const DEFAULT_REFRESH_SECONDS = 60;
    public const REFRESH_INTERVALS = [30, 60, 120, 180, 240, 300];

    private SQLite3 $db;

    public function __construct(string $directory)
    {
        $this->db = openDatabase($directory, 'settings.sqlite3');
        $this->db->exec('CREATE TABLE IF NOT EXISTS departure_info_settings (
            id INTEGER PRIMARY KEY CHECK (id = 1), enabled INTEGER NOT NULL
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS telex_settings (
            name TEXT PRIMARY KEY, enabled INTEGER, text TEXT
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS fleet_filter (
            id INTEGER PRIMARY KEY CHECK (id = 1), enabled INTEGER NOT NULL
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS automatic_acars (
            id INTEGER PRIMARY KEY CHECK (id = 1), enabled INTEGER NOT NULL
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS aircraft_options (
            registration TEXT PRIMARY KEY, selected INTEGER NOT NULL DEFAULT 0,
            single_line INTEGER NOT NULL DEFAULT 0
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS notification_preferences (
            actor TEXT PRIMARY KEY, alerts INTEGER NOT NULL, system_alerts INTEGER NOT NULL,
            quiet_start TEXT NOT NULL, quiet_end TEXT NOT NULL
        )');
        $this->initializeMessageViewPreferences();
        $this->db->exec('CREATE TABLE IF NOT EXISTS telex_templates (
            id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, body TEXT NOT NULL
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS ops_initialization (name TEXT PRIMARY KEY)');
        if ($this->db->querySingle("SELECT 1 FROM ops_initialization WHERE name = 'telex_templates'")) {
            return;
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->db->exec("INSERT OR IGNORE INTO ops_initialization VALUES ('telex_templates')");
            if ($this->db->changes() === 1) {
                foreach ([
                    'Contact dispatch' => "PLEASE CONTACT COMPANY\nDISPATCH.",
                    'Request ETA' => "PLEASE ADVISE CURRENT\nETA.",
                    'Confirm arrival' => "PLEASE CONFIRM ARRIVAL\nON STAND.",
                ] as $title => $body) {
                    $this->saveTemplate(0, $title, $body);
                }
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    private function initializeMessageViewPreferences(): void
    {
        $sizes = implode(', ', self::PAGE_SIZES);
        $create = "CREATE TABLE IF NOT EXISTS message_view_preferences (
            actor TEXT PRIMARY KEY, page_size INTEGER NOT NULL CHECK (page_size IN ({$sizes})),
            refresh_seconds INTEGER NOT NULL DEFAULT 60 CHECK (refresh_seconds IN (30, 60, 120, 180, 240, 300))
        )";
        $this->db->exec($create);
        $sql = "SELECT sql FROM sqlite_master WHERE name = 'message_view_preferences'";
        if (str_contains($this->db->querySingle($sql), "page_size IN ({$sizes})")) {
            return;
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            if (!str_contains($this->db->querySingle($sql), "page_size IN ({$sizes})")) {
                $this->db->exec('ALTER TABLE message_view_preferences RENAME TO previous_message_view_preferences');
                $this->db->exec($create);
                $this->db->exec('INSERT INTO message_view_preferences (actor, page_size, refresh_seconds)
                    SELECT actor, page_size, refresh_seconds FROM previous_message_view_preferences');
                $this->db->exec('DROP TABLE previous_message_view_preferences');
            }
            $this->db->exec('COMMIT');
        } catch (\Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    public function departureInfoEnabled(): bool
    {
        return (bool) $this->db->querySingle('SELECT COALESCE((SELECT enabled FROM departure_info_settings WHERE id = 1), 1)');
    }

    public function setDepartureInfo(bool $enabled): void
    {
        $this->query('INSERT OR REPLACE INTO departure_info_settings VALUES (1, ?)', [(int) $enabled]);
    }

    public function telexEnabled(string $name): bool
    {
        if ($name === 'METAR') {
            return true;
        }
        if ($name === 'departure_info') {
            return $this->departureInfoEnabled();
        }
        if (!isset(self::TELEX_REPLIES[$name]) && !isset(self::AUTOMATIC_TELEX[$name])) {
            return false;
        }
        $result = $this->query('SELECT enabled FROM telex_settings WHERE name = ?', [$name])->fetchArray(SQLITE3_ASSOC);
        return (bool) ($result['enabled'] ?? ($name !== 'stand_updates'));
    }

    public function setTelexEnabled(string $name, bool $enabled): void
    {
        if ($name === 'METAR' || (!isset(self::TELEX_REPLIES[$name]) && !isset(self::AUTOMATIC_TELEX[$name]))) {
            throw new \InvalidArgumentException('This TELEX setting cannot be toggled.');
        }
        if ($name === 'departure_info') {
            $this->setDepartureInfo($enabled);
            return;
        }
        $this->query('INSERT INTO telex_settings (name, enabled) VALUES (?, ?)
            ON CONFLICT(name) DO UPDATE SET enabled = excluded.enabled', [$name, (int) $enabled]);
    }

    public function telexText(string $name): string
    {
        $result = $this->query('SELECT text FROM telex_settings WHERE name = ?', [$name])->fetchArray(SQLITE3_ASSOC);
        return $result['text'] ?? self::TELEX_TEXT[$name]['text'];
    }

    public function saveTelexText(string $name, string $text): void
    {
        $option = self::TELEX_TEXT[$name] ?? null;
        $text = normalizeTelex(trim($text, ' '));
        if ($option === null || strlen($text) > $option['limit'] || preg_match('/[^\x20-\x7e]/', $text)
            || ($text === '' && in_array($name, ['LOGON', 'START'], true))) {
            throw new \InvalidArgumentException('Enter a single line of plain ASCII within the field limit.');
        }
        $this->query('INSERT INTO telex_settings (name, text) VALUES (?, ?)
            ON CONFLICT(name) DO UPDATE SET text = excluded.text', [$name, $text]);
    }

    public function aircraftPolicy(): array
    {
        $result = $this->db->query('SELECT active, enabled, registration, selected, single_line FROM
            (SELECT COALESCE((SELECT enabled FROM fleet_filter WHERE id = 1), 0) AS enabled,
                COALESCE((SELECT enabled FROM automatic_acars WHERE id = 1), 1) AS active)
            LEFT JOIN aircraft_options ON 1 = 1');
        $active = true;
        $enabled = false;
        $aircraft = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $active = (bool) $row['active'];
            $enabled = (bool) $row['enabled'];
            if ($row['registration'] !== null) {
                $aircraft[$row['registration']] = [
                    'selected' => (bool) $row['selected'],
                    'single_line' => (bool) $row['single_line'],
                ];
            }
        }
        return ['active' => $active, 'enabled' => $enabled, 'aircraft' => $aircraft];
    }

    public function setAutomaticAcars(bool $enabled): void
    {
        $query = $this->db->prepare('INSERT OR REPLACE INTO automatic_acars (id, enabled) VALUES (1, :enabled)');
        $query->bindValue(':enabled', (int) $enabled, SQLITE3_INTEGER);
        $query->execute();
    }

    public function setFleetFilter(bool $enabled): void
    {
        $query = $this->db->prepare('INSERT OR REPLACE INTO fleet_filter (id, enabled) VALUES (1, :enabled)');
        $query->bindValue(':enabled', (int) $enabled, SQLITE3_INTEGER);
        $query->execute();
    }

    public function setAircraftOption(string $registration, string $option, bool $enabled): bool
    {
        $column = match ($option) {
            'selected' => 'selected',
            'single_line' => 'single_line',
            default => throw new RuntimeException('Invalid aircraft option.'),
        };
        $query = $this->db->prepare("INSERT INTO aircraft_options (registration, {$column})
            SELECT :registration, :enabled WHERE EXISTS (SELECT 1 FROM fleet_filter WHERE enabled = 1)
            ON CONFLICT(registration) DO UPDATE SET {$column} = excluded.{$column}");
        $query->bindValue(':registration', $registration, SQLITE3_TEXT);
        $query->bindValue(':enabled', (int) $enabled, SQLITE3_INTEGER);
        $query->execute();
        return $this->db->changes() === 1;
    }

    public function preferences(string $actor): array
    {
        $saved = $this->query('SELECT alerts, system_alerts, quiet_start, quiet_end
            FROM notification_preferences WHERE actor = ?', [$actor])->fetchArray(SQLITE3_ASSOC);
        if ($saved === false) {
            $saved = ['alerts' => 1, 'system_alerts' => 0, 'quiet_start' => '', 'quiet_end' => ''];
        }
        $view = $this->query('SELECT page_size, refresh_seconds FROM message_view_preferences WHERE actor = ?', [$actor])
            ->fetchArray(SQLITE3_ASSOC);
        return $saved + [
            'page_size' => (int) ($view['page_size'] ?? self::DEFAULT_PAGE_SIZE),
            'refresh_seconds' => (int) ($view['refresh_seconds'] ?? self::DEFAULT_REFRESH_SECONDS),
        ];
    }

    public function savePreferences(
        string $actor,
        bool $alerts,
        bool $systemAlerts,
        string $quietStart,
        string $quietEnd,
        int $pageSize = self::DEFAULT_PAGE_SIZE,
        int $refreshSeconds = self::DEFAULT_REFRESH_SECONDS
    ): void
    {
        if (($quietStart !== '' || $quietEnd !== '') && (!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $quietStart)
                || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $quietEnd) || $quietStart === $quietEnd)) {
            throw new InvalidArgumentException('Choose two different quiet-hour times or leave both empty.');
        }
        if (!in_array($pageSize, self::PAGE_SIZES, true)) {
            throw new InvalidArgumentException('Choose an available number of messages per page.');
        }
        if (!in_array($refreshSeconds, self::REFRESH_INTERVALS, true)) {
            throw new InvalidArgumentException('Choose an available dashboard refresh interval.');
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->query('INSERT INTO notification_preferences VALUES (?, ?, ?, ?, ?) ON CONFLICT(actor)
                DO UPDATE SET alerts = excluded.alerts, system_alerts = excluded.system_alerts,
                quiet_start = excluded.quiet_start, quiet_end = excluded.quiet_end',
                [$actor, (int) $alerts, (int) $systemAlerts, $quietStart, $quietEnd]);
            $this->query('INSERT INTO message_view_preferences (actor, page_size, refresh_seconds) VALUES (?, ?, ?)
                ON CONFLICT(actor) DO UPDATE SET page_size = excluded.page_size, refresh_seconds = excluded.refresh_seconds',
                [$actor, $pageSize, $refreshSeconds]);
            $this->db->exec('COMMIT');
        } catch (\Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    public function templates(): array
    {
        return $this->rows('SELECT id, title, body FROM telex_templates ORDER BY title COLLATE NOCASE, id');
    }

    public function saveTemplate(int $id, string $title, string $body): int
    {
        $title = trim($title);
        if ($title === '' || strlen($title) > 80) {
            throw new InvalidArgumentException('Enter a template title of at most 80 bytes.');
        }
        $body = OpsLog::validateTelex($body, OpsLog::manualTelexBodyLimit(false), allowWrap: true);
        if ($id === 0) {
            $this->query('INSERT INTO telex_templates (title, body) VALUES (?, ?)', [$title, $body]);
            return $this->db->lastInsertRowID();
        }
        $this->query('UPDATE telex_templates SET title = ?, body = ? WHERE id = ?', [$title, $body, $id]);
        if ($this->db->changes() === 0) {
            throw new InvalidArgumentException('This template no longer exists. Reload Settings.');
        }
        return $id;
    }

    public function deleteTemplate(int $id): void
    {
        $this->query('DELETE FROM telex_templates WHERE id = ?', [$id]);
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

    private function query(string $sql, array $parameters = []): \SQLite3Result
    {
        $query = $this->db->prepare($sql);
        foreach ($parameters as $index => $value) {
            $query->bindValue($index + 1, $value);
        }
        return $query->execute();
    }
}
