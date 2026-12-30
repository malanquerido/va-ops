<?php

declare(strict_types=1);

namespace VaAcars;

use RuntimeException;
use SQLite3;

function expectMigrationFailure(callable $run, string $reason): void
{
    try {
        $run();
    } catch (RuntimeException $error) {
        expect(str_contains($error->getMessage(), $reason), $error->getMessage());
        return;
    }
    throw new RuntimeException("Expected migration failure containing $reason.");
}

function exerciseMigrations(string $root): void
{
    $legacy = new SQLite3(':memory:');
    $legacy->enableExceptions(true);
    (require __DIR__ . '/../migrations/acars/001_initial.php')($legacy);
    $legacy->exec("INSERT INTO arrival_contacts(network, aircraft, waiting) VALUES('hoppie','EXV123',1)");
    $legacy->exec("INSERT INTO messages(stamp,station,aircraft,kind,body,status)
        VALUES(123,'EXV','EXV123','manual_in','OLD LEG','received')");
    (require __DIR__ . '/../migrations/acars/002_operations.php')($legacy);
    expect($legacy->querySingle("SELECT count(*) FROM messages WHERE body='OLD LEG' AND operational_flight_id IS NULL") === 1,
        'Upgrade v1 archives without assigning historical messages to current callsigns.');
    expect($legacy->querySingle("SELECT landed_at FROM arrival_contacts WHERE aircraft='EXV123'") > 0
        && $legacy->querySingle("SELECT count(*) FROM pragma_table_info('automatic_messages') WHERE name='departure_std'") === 1
        && $legacy->querySingle("SELECT count(*) FROM pragma_table_info('viff_timings') WHERE name='confirmed'") === 1
        && $legacy->querySingle('SELECT changed_at FROM messages') === null,
        'Preserve legacy contact holds and install departure, timing and message changes together.');
    $legacy->close();

    $directory = $root . '/migration-fixture';
    $lock = openWorkerLock($directory);
    $runner = new MigrationRunner($directory);
    $backups = new DatabaseBackups($directory);
    try {
        $runner->check();
        expect(!glob($directory . '/*.sqlite3'), 'A rehearsal must not create live databases.');
        $runner->migrate();
        expect($runner->versions() === Schema::TARGETS && !$backups->available(), 'Fresh install without backups.');
        $settings = new Settings($directory);
        $settings->setAutomaticAcars(false);
        $settings->savePreferences('sample', '', '', 40, 120);
        $settings->saveNotificationPreference('sample', 'system_alerts', true);
        $settings->saveTemplate(0, 'Fixture', 'EXISTING TEMPLATE');
        unset($settings);
        $log = new OpsLog($directory);
        $log->record('EXV', 'EXV123', 'manual_in', 'PRESERVE ME', 'received');
        unset($log);
        $db = openDatabase($directory, 'acars.sqlite3');
        $db->exec('PRAGMA user_version = 1');
        $db->close();
        $db = openDatabase($directory, 'worker.sqlite3');
        $db->exec('ALTER TABLE vamsys_pilot_connections RENAME TO next_leg_connections');
        $db->exec('ALTER TABLE vamsys_booking_opt_outs RENAME TO next_leg_opt_outs');
        $db->exec('DROP INDEX vamsys_pilot_refresh_expires');
        $db->exec('CREATE INDEX next_leg_refresh_expires ON next_leg_connections (refresh_expires_at)');
        $db->exec("INSERT INTO next_leg_connections VALUES ('12','34','fixture','fixture',unixepoch() + 3600)");
        $db->exec("INSERT INTO next_leg_opt_outs VALUES ('56', '34')");
        $db->exec('PRAGMA user_version = 3');
        $db->close();
        $path = $directory . '/settings.sqlite3';
        $db = openDatabase($directory, 'settings.sqlite3');
        $db->exec('PRAGMA user_version = 0');
        $db->close();
        $before = hash_file('sha256', $path);
        $runner->check();
        expect(hash_file('sha256', $path) === $before && !$backups->available(), 'Rehearsal left legacy data unchanged.');

        $reader = Schema::lock($directory, false);
        expectMigrationFailure($runner->migrate(...), 'lock unavailable');
        fclose($reader);
        $snapshot = $runner->migrate();
        expect($backups->available()[$snapshot] === ['settings' => 0, 'acars' => 1, 'worker' => 3], 'Only pending files are backed up.');
        expect($runner->migrate() === null && count($backups->available()) === 1, 'Repeat runs do nothing.');
        $db = openDatabase($directory, 'worker.sqlite3');
        expect($db->querySingle("SELECT tokens FROM vamsys_pilot_connections WHERE pilot = '12' AND airline = '34'") === 'fixture'
            && $db->querySingle("SELECT count(*) FROM vamsys_booking_opt_outs WHERE pilot = '56' AND airline = '34'") === 1,
            'Rename the tables without losing a pilot grant or a booking opt-out.');
        $db->close();
        $archived = DatabaseBackups::read("$directory/backups/$snapshot/worker.sqlite3");
        expect($archived->querySingle('SELECT count(*) FROM next_leg_connections') === 0,
            'Omit pilot grants even in the backup taken before the rename.');
        $archived->close();
        $settings = new Settings($directory);
        expect(!$settings->aircraftPolicy()['active'] && count($settings->templates()) === 4
            && $settings->preferences('sample')['page_size'] === 40
            && (new OpsLog($directory))->latest()[0]['body'] === 'PRESERVE ME', 'Preserve data and seed templates once.');
        $settings->setAutomaticAcars(true);
        unset($settings);
        expectMigrationFailure(fn () => $backups->restore('../invalid', 'settings'), 'Invalid backup');
        $exclusive = Schema::lock($directory, true);
        $damaged = $backups->create(['settings']);
        $manifest = "$directory/backups/$damaged/versions.json";
        file_put_contents($manifest, '{"settings":');
        $safety = $backups->restore($snapshot, 'settings');
        $warnings = [];
        $listed = $backups->available(static function (string $warning) use (&$warnings): void {
            $warnings[] = $warning;
        });
        expect(isset($listed[$snapshot], $listed[$safety]) && !isset($listed[$damaged])
            && count($warnings) === 1 && str_contains($warnings[0], $damaged),
            'An unreadable manifest must not hide valid sets or prevent restoring one.');
        $restored = hash_file('sha256', $path);
        foreach (['{"settings":', 'null', '{"settings":"0"}', '{"settings":-1}'] as $invalid) {
            file_put_contents($manifest, $invalid);
            expectMigrationFailure(fn () => $backups->restore($damaged, 'settings'), 'Invalid backup manifest');
            expect(hash_file('sha256', $path) === $restored, 'Reject invalid manifests before replacing live data.');
        }
        unlink($manifest);
        fclose($exclusive);
        expect(isset($backups->available()[$safety]) && $runner->versions()['settings'] === 0, 'Restore with a safety copy.');
        $runner->migrate();
        expect(!(new Settings($directory))->aircraftPolicy()['active'], 'Restored settings survive re-migration.');

        $manual = $backups->create(['settings']);
        $recent = [];
        for ($i = 0; $i < 4; ++$i) {
            $db = openDatabase($directory, 'acars.sqlite3');
            $db->exec('PRAGMA user_version = 1');
            $db->close();
            $recent[] = $runner->migrate(automatic: true);
        }
        $kept = $backups->available();
        expect(count($kept) === 5 && isset($kept[$manual], $kept[$safety])
            && !is_dir("$directory/backups/$snapshot") && !is_dir("$directory/backups/$recent[0]")
            && !array_diff(array_slice($recent, 1), array_keys($kept)),
            'Keep three latest migration sets plus manual and restore safety copies.');
        expect($backups->createMigration([]) === null && $backups->available() === $kept,
            'No rotation without a completed snapshot.');

        $log = new OpsLog($directory);
        $log->record('EXV', 'EXV123', 'automatic_in', 'NEXT EDDM', 'received',
            expiresAt: time() + NextLegStore::BOOKING_TTL);
        $db = openDatabase($directory, 'worker.sqlite3');
        $db->exec("INSERT INTO next_leg_bookings (source_booking, destination, request, requested_at)
            VALUES ('123','EDDM','{}',unixepoch())");
        $db->close();
        $full = $backups->create(['settings', 'acars']);
        $copies = $manuals = [];
        for ($i = 0; $i < 4; ++$i) {
            $manuals[] = $backups->create(['settings']);
            $copies[] = $backups->restore($full, 'settings');
        }
        $kept = $backups->available();
        expect(count($kept) === 10 && isset($kept[$full])
            && !array_intersect([$safety, $manual, $manuals[0], $copies[0]], array_keys($kept))
            && !array_diff([...array_slice($copies, 1), ...array_slice($manuals, 1), ...array_slice($recent, 1)], array_keys($kept)),
            'Rotate manual and restore copies independently without losing other databases or migration sets.');
        expect($backups->create([]) === null && $backups->available() === $kept,
            'No deletion without a new validated backup.');
        $nextBackup = $backups->create(['worker']);
        $archived = DatabaseBackups::read("$directory/backups/$nextBackup/worker.sqlite3");
        expect($archived->querySingle('SELECT count(*) FROM next_leg_bookings') === 0
            && $archived->querySingle('SELECT count(*) FROM vamsys_pilot_connections') === 0
            && $archived->querySingle("SELECT count(*) FROM vamsys_booking_opt_outs WHERE pilot = '56' AND airline = '34'") === 1,
            'Preserve personal opt-outs in worker snapshots and omit booking attempts and tokens.');
        $archived->close();
        $archived = DatabaseBackups::read("$directory/backups/$full/acars.sqlite3");
        expect($archived->querySingle("SELECT count(*) FROM messages WHERE body='NEXT EDDM'") === 0
            && $archived->querySingle("SELECT count(*) FROM messages WHERE body='PRESERVE ME'") === 1,
            'Exclude expiring NEXT TELEX while preserving ordinary ACARS backup data.');
        $archived->close();
        $kept = $backups->available();

        $db = openDatabase($directory, 'settings.sqlite3');
        $db->exec('PRAGMA user_version = 9999');
        $db->close();
        $newer = $backups->create(['settings']);
        expect(!array_diff_key($kept, $backups->available()) && !is_file("$directory/backups/$newer/manual-settings"),
            'An unsupported backup cannot displace a restorable copy.');
        expectMigrationFailure($runner->check(...), 'Downgrade refused');
        expectMigrationFailure(fn () => new Settings($directory), 'Incompatible');
        $db = openDatabase($directory, 'settings.sqlite3', migrating: true);
        $db->exec('PRAGMA user_version = 0');
        $db->close();

        $scripts = $directory . '/steps';
        mkdir("$scripts/settings", 0700, true);
        $broken = new MigrationRunner($directory, $scripts);
        file_put_contents("$scripts/settings/001_first.php", <<<'STEP'
<?php
return static function (SQLite3 $db): void {
    $db->exec('CREATE TABLE rollback_fixture(id INTEGER)');
};
STEP);
        expectMigrationFailure($broken->migrate(...), 'Missing or duplicate');
        file_put_contents("$scripts/settings/002_failure.php", <<<'STEP'
<?php
return static function (SQLite3 $db): void {
    if ($db->querySingle('PRAGMA user_version') === 1) {
        throw new RuntimeException('Deliberate upgrade failure');
    }
};
STEP);
        copy("$scripts/settings/002_failure.php", "$scripts/settings/002_duplicate.php");
        expectMigrationFailure($broken->migrate(...), 'Missing or duplicate');
        unlink("$scripts/settings/002_duplicate.php");
        expectMigrationFailure($broken->migrate(...), 'Deliberate upgrade failure');
        $db = DatabaseBackups::read($path);
        expect(!$db->querySingle("SELECT count(*) FROM sqlite_master WHERE name='rollback_fixture'")
            && $db->querySingle('PRAGMA user_version') === 0, 'Rollback includes earlier steps and version markers.');
        $db->close();
        $count = count($backups->available());
        expectMigrationFailure(fn () => $runner->migrate(automatic: true), 'earlier migration');
        expectMigrationFailure(fn () => Schema::lock($directory, false), 'Incomplete');
        expect(count($backups->available()) === $count, 'No backup loop after failure.');
        $runner->migrate();
        expect(!file_exists($directory . '/migration.pending'), 'A successful manual retry clears maintenance.');
    } finally {
        fclose($lock);
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($directory);
    }
}
