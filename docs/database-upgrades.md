# SQLite upgrades and recovery

Keep `db/` private and persistent across releases. Give the worker and OPS access to the same directory. Keep an independent off-host backup. Local snapshots contain operational and personal data and share the server's failure domain.

## Schema versions

Each SQLite file stores its installed version in `PRAGMA user_version`. Run `php cli.php migrate:status` from the application root to compare the installed versions with the targets for your build. [Schema targets](../src/Schema.php)

## Deploying a release

1. Back up `db/settings.sqlite3`, `db/acars.sqlite3` and `db/worker.sqlite3` before deploying. Use `php cli.php backup` or another consistent SQLite backup method. If you copy database files, first set `MAINTENANCE=1` and wait for active requests and worker runs to finish. [SQLite backup](https://www.sqlite.org/backup.html)
2. Deploy the supplied `.maintenance` marker and the complete application including `migrations/`. Preserve `.env`, `db/` and `sessions/`.
3. Leave `MAINTENANCE=0`. The next `php cron.php` backs up affected databases, applies pending migrations and runs deployment smoke checks. The marker clears on success, and normal operations resume on the following tick.
4. Verify OPS sign-in after the marker clears. If it stays in place, check cron output. The worker also checks schema versions during regular runs, including when a cache file needs to be recreated.

For a supervised upgrade, set `MAINTENANCE=1` before deploying. Run the following in the application root with the worker's PHP binary.

| Command | Result |
|---|---|
| `php cli.php migrate:status` | Show installed and target versions for each database. Zero means absent or unversioned. |
| `php cli.php migrate:check` | Rehearse on private temporary SQLite copies. No live schema or backup changes. Allow temporary disk space for the largest database. |
| `php cli.php migrate` | Back up affected existing files and apply pending steps. |
| `php cli.php backup` | Save all existing SQLite databases under one backup ID. |
| `php cli.php backup:list` | List completed backup sets and their database versions. Invalid manifests are reported and skipped. |

Both `check` and `smoke` initialize or upgrade the installation. Use `migrate:check` for a dry run. After manual work, leave the deployment marker in place and set `MAINTENANCE=0` so cron can complete the smoke checks.

## Failure and recovery

Each database is an independent transaction. If a later step fails, the worker rolls back every step and version change **in that file**. Already committed files remain upgraded. The worker takes all required snapshots before the first transaction. Existing files are backed up using SQLite's online backup API. Fresh files have no previous snapshot.

The worker and maintenance commands share the worker lock. OPS writers hold a shared schema lock. A busy lock delays automatic migration until a later tick. An interrupted or failed migration leaves `db/migration.pending` in place to block OPS and repeated automatic backups. Inspect cron output, address the reported error, then run `migrate:check` and `migrate`. Only outstanding versions run against live data. Leave maintenance markers in place for the software to clear. A smoke-test failure after migration does not undo committed changes.

**Restoring replaces all later changes in the selected database.** A code revert alone does not roll back SQLite. Prefer fixing the upgrade and resuming it. To restore deliberately, set `MAINTENANCE=1`, wait for active workers to finish, and identify a compatible backup with `backup:list`. For example, replace `BACKUP_ID` in the following command.

```sh
php cli.php restore BACKUP_ID settings --confirm
```

Choose one of `settings`, `acars`, `worker`, or `cache` per command. Restore related files from the same backup when necessary. The command creates a safety copy of the current file first. Check the target code's schema versions before resuming. This release refuses newer database versions. Software predating the migration runner has no such guard. Restoring ACARS may lose recent messages or cause duplicate notifications. Review pending deliveries before re-enabling the worker.

## Backup retention

OPS keeps three migration sets overall, three manual sets per combination of databases and three pre-restore copies per database in `db/backups/`. Rotation runs after a successful operation with a verified replacement. A partial manual backup cannot displace a full one.

Retention is count-based. Backups can contain deleted messages indefinitely if no new backups are made. Review disk usage and remove obsolete unmarked or incomplete sets manually. Keep separate backups of your configuration. SQLite snapshots exclude `.env`, sessions, NEXT booking attempts, NEXT TELEX and NEXT consent. Pilots reconnect after restoring a worker database.

## Live data retention

The worker checks expiry on operational reads, removes expired operational records hourly and prunes history once per UTC day. Backups keep their original contents independently of live cleanup.

| Database | Retention |
|---|---|
| Settings | Preferences, templates and fleet configuration persist until changed or removed. |
| ACARS | Messages and related records have a 365-day cutoff. NEXT requests and replies expire after 24 hours and are removed on the next regular worker run. Arrival and departure delivery records have a 48-hour cutoff since the last update. A landing blocks automatic delivery per network and callsign for at most 24 hours. An observed TELEX or PDC ends the hold earlier. |
| Worker | Cron events have a 30-day cutoff. Outage state clears on recovery. The last cleanup day is overwritten. The worker removes NEXT booking attempts after 24 hours and deletes encrypted NEXT consent when it expires. Disconnect and detected revocation delete consent immediately. A personal opt-out retains the pilot and airline IDs until the pilot explicitly reconnects. |
| Cache | Each regular run removes expired entries. The flight board lasts twice the configured live data age. Confirmed matches support reconnection for 24 hours. For PIREP review, the latest observed state and takeoff and landing times for confirmed VATSIM or IVAO booking matches expire 24 hours after observed landing, or 24 hours after the last observation if landing was missed. Some snapshots such as airports, fleet and UKCP stands remain until replaced. |

[ACARS migration 002](../migrations/acars/002_operations.php) adds flight IDs and records when pending drafts change or expire. Earlier drafts and expirations show the original recorded time until updated. Retry deadlines still use the original queue time. Successful delivery replaces the displayed time with the send time.

The same migration assigns existing landing holds without a timestamp one final 24-hour window starting at migration. The worker caches fingerprints of continuously reported landings to avoid treating them as new events after cleanup.

vIFF timings are scoped to callsign, CID, logon, departure, destination and a recognized next booking where available. Each TOBT, TSAT and CTOT requires confirmation within 15 minutes. A partial response refreshes only the fields supplied. After pushback only CTOT can constrain the forecast. After takeoff no slot time is used. Network presence retains the notification baseline independently of forecast validity. After 30 minutes without the session, the baseline is ignored and removed on the next hourly pass. Pre-upgrade timings need fresh confirmation.

SQLite can reuse freed pages without immediately reducing file size.

## Adding a migration

- Increment the affected target in `src/Schema.php` by one. App build numbers and SQLite versions advance independently.
- Add a single numbered PHP file such as `migrations/acars/003_example.php`. Leave released files unchanged. Each file returns a static closure taking a SQLite3 connection.
- Only change data and schema through that connection. The runner owns transactions and `PRAGMA user_version`. Avoid external side effects. Checks also build a pristine reference schema in memory to validate required columns.
- Keep upgrades compatible with older data, including installations that skip app releases. Add a regression fixture for data preservation, failure and retry. Test fresh installation and upgrades on supported PHP versions.
