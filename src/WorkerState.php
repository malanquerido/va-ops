<?php

declare(strict_types=1);

namespace VaAcars;

use DateTimeImmutable;
use RuntimeException;
use SQLite3;

final class WorkerState
{
    private const CRON_REMINDER_SECONDS = 3600;

    private SQLite3 $db;

    public function __construct(string $directory)
    {
        $this->db = openDatabase($directory, "worker.sqlite3");
        $this->db->exec('CREATE TABLE IF NOT EXISTS maintenance (
            task TEXT PRIMARY KEY, completed_on TEXT NOT NULL
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS cron_outages (
            service TEXT PRIMARY KEY, started_at INTEGER NOT NULL, last_notified_at INTEGER NOT NULL
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS cron_events (
            service TEXT NOT NULL, stamp INTEGER NOT NULL, event TEXT NOT NULL
        )');
        $this->db->exec('CREATE INDEX IF NOT EXISTS cron_events_stamp ON cron_events (stamp)');
    }

    private function query(string $sql, array $parameters): \SQLite3Result
    {
        $query = $this->db->prepare($sql);
        foreach ($parameters as $index => $value) {
            $query->bindValue($index + 1, $value);
        }
        return $query->execute();
    }

    public function historyPrunedOn(string $day): bool
    {
        $query = $this->db->prepare("SELECT 1 FROM maintenance WHERE task = 'history' AND completed_on = :day");
        $query->bindValue(':day', $day, SQLITE3_TEXT);
        return $query->execute()->fetchArray(SQLITE3_NUM) !== false;
    }

    /** @return array{event: string, started_at: int}|null */
    public function recordCronOutcome(string $service, bool $failed, int $now): ?array
    {
        $current = $this->query('SELECT started_at, last_notified_at FROM cron_outages WHERE service = ?', [$service])
            ->fetchArray(SQLITE3_ASSOC);
        if (!$failed && $current === false) {
            return null;
        }
        if ($failed && $current !== false && $now - (int) $current['last_notified_at'] < self::CRON_REMINDER_SECONDS) {
            return null;
        }
        $event = !$failed ? 'recovered' : ($current === false ? 'failed' : 'reminder');
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            switch ($event) {
                case 'failed':
                    $this->query(
                        'INSERT INTO cron_outages (service, started_at, last_notified_at) VALUES (?, ?, ?)',
                        [$service, $now, $now],
                    );
                    break;
                case 'reminder':
                    $this->query('UPDATE cron_outages SET last_notified_at = ? WHERE service = ?', [$now, $service]);
                    break;
                case 'recovered':
                    $this->query('DELETE FROM cron_outages WHERE service = ?', [$service]);
                    break;
            }
            $this->query('INSERT INTO cron_events VALUES (?, ?, ?)', [$service, $now, $event]);
            $this->db->exec('COMMIT');
        } catch (\Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
        return ['event' => $event, 'started_at' => $current === false ? $now : (int) $current['started_at']];
    }

    public function hasCronOutage(string $service): bool
    {
        return $this->query('SELECT 1 FROM cron_outages WHERE service = ?', [$service])
            ->fetchArray(SQLITE3_NUM) !== false;
    }

    public function pruneCronEvents(int $cutoff): void
    {
        $this->query('DELETE FROM cron_events WHERE stamp < ?', [$cutoff]);
    }

    public function markHistoryPruned(string $day): void
    {
        $query = $this->db->prepare("INSERT OR REPLACE INTO maintenance VALUES ('history', :day)");
        $query->bindValue(':day', $day, SQLITE3_TEXT);
        $query->execute();
    }

}

function pruneHistory(WorkerState $worker, DeliveryState $delivery, OpsLog $ops, DateTimeImmutable $now): void
{
    $day = $now->format("Y-m-d");
    if ($worker->historyPrunedOn($day)) {
        return;
    }
    $cutoff = $now->modify("-1 year");
    $delivery->pruneArrivals($cutoff);
    $worker->pruneCronEvents($cutoff->getTimestamp());
    $ops->pruneHistory($cutoff->getTimestamp());
    $worker->markHistoryPruned($day);
}

function openDatabase(string $directory, string $filename): SQLite3
{
    ensureStateDirectory($directory);
    $db = new SQLite3($directory . "/" . $filename);
    $db->enableExceptions(true);
    $db->busyTimeout(5000);
    $db->exec("PRAGMA secure_delete = ON");
    $db->exec("PRAGMA foreign_keys = ON");
    return $db;
}

function openWorkerLock(string $directory): mixed
{
    ensureStateDirectory($directory);
    $lock = @fopen($directory . '/worker.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Cannot open the worker lock.');
    }
    if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
        fclose($lock);
        if (!$wouldBlock) {
            throw new RuntimeException('Cannot lock the runtime directory.');
        }
        return null;
    }
    return $lock;
}

function ensureStateDirectory(string $directory): void
{
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Cannot create the runtime directory.');
    }
}
