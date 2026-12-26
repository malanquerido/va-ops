<?php

declare(strict_types=1);

namespace VaAcars;

use RuntimeException;
use SQLite3;

final class DatabaseBackups
{
    private const MIGRATION_LIMIT = 3;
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
        return $id;
    }

    /** Rotate only verified migration sets under the same exclusive locks as create(). */
    public function createMigration(array $names): ?string
    {
        $current = $this->create($names);
        if ($current === null) {
            return null;
        }
        // IDs have random suffixes, so retain sub-second ordering for rapid retries.
        $stamp = sprintf('%.0F', microtime(true) * 1000000);
        if (file_put_contents("$this->root/$current/migration", $stamp) !== strlen($stamp)) {
            throw new RuntimeException('Cannot mark migration backup.');
        }
        $older = [];
        foreach (scandir($this->root) ?: [] as $id) {
            $folder = "$this->root/$id";
            $marker = "$folder/migration";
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
        foreach (array_slice(array_keys($older), self::MIGRATION_LIMIT - 1) as $folder) {
            $this->removeMigration($folder);
        }
        return $current;
    }

    private function removeMigration(string $folder): void
    {
        $files = array_diff(scandir($folder) ?: [], ['.', '..']);
        $allowed = ['versions.json', 'migration'];
        foreach (array_keys(Schema::TARGETS) as $name) {
            $allowed[] = "$name.sqlite3";
        }
        // Never recurse into an unexpected directory or follow a link.
        foreach ($files as $file) {
            if (!in_array($file, $allowed, true) || is_link("$folder/$file") || !is_file("$folder/$file")) {
                error_log('Skipping unexpected migration backup contents in ' . basename($folder));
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

    public function available(): array
    {
        $sets = [];
        foreach (glob($this->root . '/*/versions.json') ?: [] as $file) {
            $sets[basename(dirname($file))] = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        }
        return $sets;
    }

    public function restore(string $id, string $name): string
    {
        if (!preg_match(self::ID_PATTERN, $id) || !isset(Schema::TARGETS[$name])) {
            throw new RuntimeException('Invalid backup ID or database.');
        }
        $version = $this->available()[$id][$name] ?? null;
        if (!is_int($version) || $version > Schema::TARGETS[$name]) {
            throw new RuntimeException('Backup missing or newer than this application.');
        }
        $source = self::read("$this->root/$id/$name.sqlite3");
        self::validate($source);
        if ($source->querySingle('PRAGMA user_version') !== $version) {
            throw new RuntimeException('Backup version mismatch.');
        }
        $safety = $this->create([$name]);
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
        return $safety ?? 'No previous file';
    }
}
