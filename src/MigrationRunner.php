<?php

declare(strict_types=1);

namespace VaAcars;

use Closure;
use RuntimeException;
use SQLite3;
use Throwable;

final class MigrationRunner
{
    public function __construct(private string $directory, private string $scripts = __DIR__ . '/../migrations')
    {
    }

    public function versions(): array
    {
        $versions = [];
        foreach (Schema::TARGETS as $name => $target) {
            $file = "$this->directory/$name.sqlite3";
            $versions[$name] = 0;
            if (is_file($file)) {
                $db = DatabaseBackups::read($file);
                $versions[$name] = $db->querySingle('PRAGMA user_version');
                $db->close();
            }
        }
        return $versions;
    }

    public function verifyFiles(): void
    {
        $this->plan(array_fill_keys(array_keys(Schema::TARGETS), 0));
    }

    private function plan(array $versions): array
    {
        $plan = [];
        foreach ($versions as $name => $current) {
            $target = Schema::TARGETS[$name];
            if ($current < 0 || $current > $target) {
                throw new RuntimeException("Unsupported $name schema $current (expected $target). Downgrade refused.");
            }
            for ($step = $current + 1; $step <= $target; $step++) {
                $prefix = sprintf('%03d', $step);
                $files = glob("$this->scripts/$name/{$prefix}_*.php") ?: [];
                if (count($files) !== 1) {
                    throw new RuntimeException("Missing or duplicate migration $name/$prefix.");
                }
                $action = require $files[0];
                if (!$action instanceof Closure) {
                    throw new RuntimeException("Invalid migration $name/$prefix.");
                }
                $plan[$name][$step] = $action;
            }
        }
        return $plan;
    }

    /** Rehearse on private temporary SQLite databases, including legacy data. */
    public function check(): void
    {
        $this->verifyFiles();
        $plan = $this->plan($this->versions());
        foreach (Schema::TARGETS as $name => $target) {
            $file = "$this->directory/$name.sqlite3";
            $db = new SQLite3('');
            $db->enableExceptions(true);
            try {
                if (is_file($file)) {
                    $source = DatabaseBackups::read($file);
                    if (!$source->backup($db)) {
                        throw new RuntimeException("Failed to prepare $name migration rehearsal.");
                    }
                    $source->close();
                }
                $db->exec('PRAGMA foreign_keys = ON');
                $this->apply($db, $name, $plan[$name] ?? []);
            } finally {
                $db->close();
            }
        }
    }

    /** Caller holds worker.lock. The steady-state path loads no migration scripts. */
    public function migrate(bool $automatic = false): ?string
    {
        $marker = $this->directory . '/migration.pending';
        if ($automatic && is_file($marker)) {
            throw new RuntimeException('An earlier migration did not finish. Check backups and run php cli.php migrate:check, then migrate.');
        }
        $versions = $this->versions();
        if ($versions === Schema::TARGETS && !is_file($marker)) {
            return null;
        }
        $lock = Schema::lock($this->directory, true);
        try {
            if (!touch($marker)) {
                throw new RuntimeException('Cannot enable database maintenance.');
            }
            $plan = $this->plan($versions);
            $backup = (new DatabaseBackups($this->directory))->createMigration(array_keys($plan));
            foreach ($plan as $name => $steps) {
                $db = openDatabase($this->directory, "$name.sqlite3", migrating: true);
                try {
                    $this->apply($db, $name, $steps);
                } finally {
                    $db->close();
                }
            }
            if (!unlink($marker)) {
                throw new RuntimeException('Cannot clear database maintenance.');
            }
            return $backup;
        } finally {
            fclose($lock);
        }
    }

    // IF NOT EXISTS alone would also accept unrelated or incomplete legacy tables.
    private function checkStructure(SQLite3 $db, string $name): void
    {
        $reference = new SQLite3(':memory:');
        $reference->enableExceptions(true);
        foreach ($this->plan([$name => 0])[$name] as $version => $action) {
            $action($reference);
            $reference->exec("PRAGMA user_version = $version");
        }
        $columns = $reference->query("SELECT m.name AS tbl, c.name AS col FROM sqlite_master m,
            pragma_table_info(m.name) c WHERE m.type = 'table' AND m.name NOT LIKE 'sqlite_%'");
        $required = [];
        while ($column = $columns->fetchArray(SQLITE3_ASSOC)) {
            $required[$column['tbl']][] = $column['col'];
        }
        foreach ($required as $table => $fields) {
            $actual = $db->query("SELECT name FROM pragma_table_info('" . SQLite3::escapeString($table) . "')");
            $found = [];
            while ($row = $actual->fetchArray(SQLITE3_NUM)) {
                $found[] = $row[0];
            }
            if (array_diff($fields, $found)) {
                throw new RuntimeException("Unexpected structure of $name.$table.");
            }
        }
        $reference->close();
    }

    private function apply(SQLite3 $db, string $name, array $steps): void
    {
        $step = 'validation';
        $db->exec('BEGIN IMMEDIATE');
        try {
            foreach ($steps as $step => $action) {
                if ($db->querySingle('PRAGMA user_version') !== $step - 1) {
                    throw new RuntimeException('Unexpected version before migration.');
                }
                $action($db);
                $db->exec("PRAGMA user_version = $step");
            }
            Schema::requireCurrent($db, $name);
            $this->checkStructure($db, $name);
            DatabaseBackups::validate($db);
            $db->exec('COMMIT');
        } catch (Throwable $e) {
            $db->exec('ROLLBACK');
            throw new RuntimeException("Migration $name/$step failed. " . $e->getMessage(), 0, $e);
        }
    }
}
