<?php

declare(strict_types=1);

namespace VaAcars;

use RuntimeException;
use SQLite3;

final class DatabaseBackups
{
    private const SET_LIMIT = 3;
    private const ID_PATTERN = '/^\d{8}-\d{6}-[a-f0-9]{10}$/D';
    private string $root;

    public function __construct(private string $directory)
    {
        $this->root = $directory . '/backups';
    }

    public static function read(string $path): SQLite3
    {
        $db = new SQLite3($path, SQLITE3_OPEN_READONLY);
        $db->enableExceptions(true);
        $db->busyTimeout(5000);
        return $db;
    }

    public static function validate(SQLite3 $db): void
    {
        if ($db->querySingle('PRAGMA integrity_check') !== 'ok' || $db->querySingle('PRAGMA foreign_key_check') !== null) {
            throw new RuntimeException('SQLite integrity or foreign key check failed.');
        }
    }

    /** The caller holds the worker lock and the exclusive schema lock. */
    public function create(array $names): ?string
    {
        return $this->snapshot($names, 'manual');
    }

    public function createMigration(array $names): ?string
    {
        return $this->snapshot($names, 'migration');
    }

    private function snapshot(array $names, string $kind): ?string
    {
        if (array_diff($names, array_keys(Schema::TARGETS))) {
            throw new RuntimeException('Unknown database for backup.');
        }
        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(5));
        $folder = $this->root . '/' . $id;
        $versions = [];
        foreach ($names as $name) {
            $file = $this->directory . "/$name.sqlite3";
            if (!is_file($file)) {
                continue;
            }
            ensureStateDirectory($folder);
            $source = self::read($file);
            $copy = new SQLite3($folder . "/$name.sqlite3");
            $copy->enableExceptions(true);
            try {
                if (!$source->backup($copy)) {
                    throw new RuntimeException("Could not back up $name.");
                }
                self::excludeTransientData($copy, $name);
                self::validate($copy);
                $versions[$name] = $copy->querySingle('PRAGMA user_version');
            } finally {
                $copy->close();
                $source->close();
            }
        }
        if (!$versions) {
            return null;
        }
        // Only complete sets appear in backup:list and can be restored.
        $json = json_encode($versions, JSON_THROW_ON_ERROR);
        if (file_put_contents("$folder/versions.tmp", $json) !== strlen($json)
            || !rename("$folder/versions.tmp", "$folder/versions.json")) {
            throw new RuntimeException('Could not finalize SQLite backups.');
        }
        foreach ($versions as $name => $version) {
            if ($version > Schema::TARGETS[$name]) {
                // A snapshot that this installation cannot restore must not trigger rotation.
                return $id;
            }
        }
        // A partial manual backup must never displace a complete one.
        $files = array_keys($versions);
        sort($files);
        $marker = $kind === 'migration' ? $kind : $kind . '-' . implode('-', $files);
        $this->markAndRotate($id, $marker, $kind !== 'restore');
        return $id;
    }

    private static function excludeTransientData(SQLite3 $copy, string $name): void
    {
        // Keep short-lived NEXT data and revocable credentials out of long-lived snapshots.
        if ($name === 'worker') {
            $copy->exec('PRAGMA secure_delete = ON');
            // A pre-upgrade backup must exclude grants under their previous table name too.
            foreach (['next_leg_bookings', 'vamsys_pilot_connections', 'next_leg_connections'] as $table) {
                if ($copy->querySingle("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '$table'")) {
                    $copy->exec("DELETE FROM $table");
                }
            }
        }
        if ($name === 'acars' && $copy->querySingle("SELECT 1 FROM pragma_table_info('messages') WHERE name = 'expires_at'")) {
            $copy->exec('PRAGMA secure_delete = ON');
            $copy->exec('PRAGMA foreign_keys = ON');
            $copy->exec('DELETE FROM messages WHERE expires_at IS NOT NULL');
        }
    }

    private function markAndRotate(string $current, string $kind, bool $rotate): void
    {
        // IDs have random suffixes, so retain sub-second ordering for rapid retries.
        $stamp = sprintf('%.0F', microtime(true) * 1000000);
        if (file_put_contents("$this->root/$current/$kind", $stamp) !== strlen($stamp)) {
            throw new RuntimeException('Cannot mark SQLite backup.');
        }
        if ($rotate) {
            $this->rotate($current, $kind);
        }
    }

    private function rotate(string $current, string $kind): void
    {
        $older = [];
        foreach (scandir($this->root) ?: [] as $id) {
            $folder = "$this->root/$id";
            $marker = "$folder/$kind";
            if ($id === $current || !preg_match(self::ID_PATTERN, $id) || is_link($folder)
                || is_link($marker) || !is_file($marker) || !is_file("$folder/versions.json")) {
                continue;
            }
            $created = file_get_contents($marker);
            if (is_string($created) && preg_match('/^[0-9]{16}$/D', $created)) {
                $older[$folder] = $created;
            }
        }
        arsort($older, SORT_STRING);
        foreach (array_slice(array_keys($older), self::SET_LIMIT - 1) as $folder) {
            $this->removeSet($folder, $kind);
        }
    }

    private function removeSet(string $folder, string $kind): void
    {
        $files = array_diff(scandir($folder) ?: [], ['.', '..']);
        $allowed = ['versions.json', $kind];
        foreach (array_keys(Schema::TARGETS) as $name) {
            $allowed[] = "$name.sqlite3";
        }
        // Never recurse into an unexpected directory or follow a link.
        foreach ($files as $file) {
            if (!in_array($file, $allowed, true) || is_link("$folder/$file") || !is_file("$folder/$file")) {
                error_log('Skipping unexpected SQLite backup contents in ' . basename($folder));
                return;
            }
        }
        foreach ($files as $file) {
            if (!unlink("$folder/$file")) {
                return;
            }
        }
        rmdir($folder);
    }

    private function manifest(string $id): array
    {
        $path = "$this->root/$id/versions.json";
        $json = is_readable($path) ? file_get_contents($path) : false;
        $versions = $json === false ? null : json_decode($json, true);
        if (!is_array($versions) || !$versions) {
            throw new RuntimeException("Invalid backup manifest for $id.");
        }
        foreach ($versions as $name => $version) {
            if (!isset(Schema::TARGETS[$name]) || !is_int($version) || $version < 0) {
                throw new RuntimeException("Invalid backup manifest for $id.");
            }
        }
        return $versions;
    }

    public function available(?callable $warn = null): array
    {
        $sets = [];
        foreach (glob($this->root . '/*/versions.json') ?: [] as $file) {
            $id = basename(dirname($file));
            if (!preg_match(self::ID_PATTERN, $id)) {
                continue;
            }
            try {
                $sets[$id] = $this->manifest($id);
            } catch (RuntimeException $error) {
                if ($warn !== null) {
                    $warn($error->getMessage());
                }
            }
        }
        return $sets;
    }

    public function restore(string $id, string $name): string
    {
        if (!preg_match(self::ID_PATTERN, $id) || !isset(Schema::TARGETS[$name])) {
            throw new RuntimeException('Invalid backup ID or database.');
        }
        $version = $this->manifest($id)[$name] ?? null;
        if (!is_int($version) || $version > Schema::TARGETS[$name]) {
            throw new RuntimeException('Backup missing or newer than this application.');
        }
        $source = self::read("$this->root/$id/$name.sqlite3");
        self::validate($source);
        if ($source->querySingle('PRAGMA user_version') !== $version) {
            throw new RuntimeException('Backup version mismatch.');
        }
        $safety = $this->snapshot([$name], 'restore');
        $target = new SQLite3("$this->directory/$name.sqlite3");
        $target->enableExceptions(true);
        try {
            if (!$source->backup($target)) {
                throw new RuntimeException('Restore failed.');
            }
            self::validate($target);
        } finally {
            $target->close();
            $source->close();
        }
        // Finish reading the restore source before rotating any safety copies.
        if ($safety !== null && is_file("$this->root/$safety/restore-$name")) {
            $this->rotate($safety, 'restore-' . $name);
        }
        return $safety ?? 'No previous file';
    }
}
