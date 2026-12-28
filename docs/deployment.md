# Deployment and diagnostics

## Setup

1. Install PHP 8.2 or newer with `curl` and `sqlite3`. Enable `sodium` in the web and CLI PHP installations for OPS and in the CLI for deployment smoke checks. Serve `httpdocs/` as the HTTPS document root and give PHP and cron access to the private runtime directories. On Apache, enable `mod_rewrite` and allow `FileInfo` overrides for `httpdocs/.htaccess`. On other servers, route `/flights`, `/acars`, `/settings` and `/vamsys` to `index.php` and preserve the query string.
2. Copy `.env.example` to `.env`. Set `CALLSIGN_PREFIXES` and configure [OPS sign-in](configuration.md#set-up-ops-sign-in). For TELEX, set `HOPPIE_LOGON_VATSIM`, `HOPPIE_LOGON_IVAO`, or both. Leave `CALLSIGN_STATION_ROUTES` empty to use a station such as `DLHOPS` for `DLH` callsigns.
3. Run `php cli.php check` to validate configuration and initialize SQLite. Schedule `cron.php` using the [worker setup](#schedule-the-worker).
4. Keep the supplied `.maintenance` marker in the project root and set `MAINTENANCE=0` when ready. The next scheduled run checks the deployment and clears the marker on success. Then verify OPS sign-in.

### Protect private files

Set the HTTPS document root to `httpdocs/`. Keep both Apache `.htaccess` files when deploying. Apache 2.4 needs `mod_rewrite` and `AllowOverride FileInfo` for the rules to apply. The project-level rules also block private paths if the parent directory is served by mistake.

For nginx, keep the same document root and place this rule before PHP and other regex locations in the server block. Apply it at any proxy that serves static files directly.

```nginx
location ~* ^/(?:\.env(?:\.|/|$)|(?:db|sessions|src|tests|migrations|\.git)(?:/|$)) {
    return 404;
}
```

OPS and API HTTPS responses enable HSTS for one year on this host only. If a proxy terminates TLS, configure the trusted server to pass `HTTPS=on` to PHP for secure requests. Apache also covers static files with `mod_headers`. On nginx, set `add_header Strict-Transport-Security "max-age=31536000" always;` in the HTTPS server block and suppress duplicate upstream headers.

OPS allows up to 10 sign-in starts per IPv4 address or IPv6 /64 per minute. Of the 120 starts available each minute, the last 30 are reserved for clients making their first attempt that minute. The public API allows 120 requests per IPv4 address or IPv6 /64 and 1,200 overall per minute. Clients receiving HTTP 429 should wait for `Retry-After`. Behind a reverse proxy, configure the web server to set `REMOTE_ADDR` from trusted proxies only.

### Schedule the worker

Create one scheduled task that runs `cron.php` every minute with PHP 8.2 or newer and no arguments. Use the script in the project root, outside `httpdocs/`. With one Hoppie route configured, polling starts after a random delay of 0–15 seconds. With both routes configured, VATSIM starts after 0–10 seconds and IVAO is scheduled 3–5 seconds after the last VATSIM station poll starts. If processing VATSIM already took that long, IVAO starts without an additional wait. [Hoppie polling guidance](https://www.hoppie.nl/acars/system/tech.html)

If a Hoppie poll contains malformed messages, OPS keeps messages it can safely separate and logs the station and message counts without message content. If a message boundary is unclear, OPS discards the rest of that response. Hoppie’s documentation gives no redelivery guarantee. Ask the sender to resend a missing message if needed.

In **Plesk → Scheduled Tasks**, select **Run a PHP script**, enter the path to `cron.php` as shown by your hosting panel, and set the schedule to every minute (`* * * * *`). Select a supported PHP version if prompted. [Plesk scheduled tasks](https://docs.plesk.com/en/administrator-documentation/website-management/customer-account-administration/scheduling-tasks/)

For a host managed through a crontab, use the appropriate PHP binary and script paths.

```cron
* * * * * /usr/bin/php /opt/va-acars/cron.php
```

## Deploy an update

OPS admins see a notice when the scheduled worker finds a newer GitHub release. **Later** and **×** hide that release for 24 hours for the current admin. **Update manually** opens the release page.

**Upgrading from v1.0.2 or earlier** requires explicit values for every required setting. Compare your existing `.env` with [.env.example](../.env.example), keep your valid custom values and fill in missing or blank required entries. Set `TAXI_OUT_MIN` and `TAXI_IN_MIN` to whole minutes from 0 to 30 and `CONX_MIN_TRANSFER_MIN` to a whole number from 1 to 180.

1. Create `.maintenance` on the server and back up `db/settings.sqlite3`, `db/acars.sqlite3` and `db/worker.sqlite3`. Use a consistent [SQLite backup](https://www.sqlite.org/backup.html), or let in-flight requests and worker runs finish before copying the files.
2. Download `va-ops.zip` from [GitHub Releases](https://github.com/malanquerido/va-ops/releases) or run `git archive --format=zip --output=../va-ops.zip HEAD`. Upload over the existing installation. Preserve `.env`, `db/`, `sessions/` and the server’s ACME challenge directory. Keep private runtime files outside the `httpdocs/` document root, and disable deletion of destination files absent from the archive.
3. Deploy the supplied `.maintenance` marker and leave `MAINTENANCE=0`. The next cron run backs up affected SQLite files, applies pending migrations from `migrations/`, performs smoke checks and removes the marker on success. If it stays in place, check cron output. After it clears, verify OPS sign-in.

Set `MAINTENANCE=1` to deliberately pause OPS, cron and deployment checks.

See [SQLite upgrades and recovery](database-upgrades.md) for version checks, manual backups, migration failures and restore instructions. Use `php cli.php migrate:check` to rehearse without changing live databases. Keep `db/backups/` private and monitor disk usage. OPS rotates migration, manual and pre-restore backups separately. Review [backup retention](database-upgrades.md#backup-retention) and remove obsolete unmarked copies manually.

Maintainers publish releases through **Actions → Publish Release**. The workflow verifies the tagged archive, attaches `va-ops.zip` and uses the matching changelog section as release notes. See [Contributing](../CONTRIBUTING.md#releases) for versioning and tagging.

OPS uses each local stylesheet and script’s modification time as its URL version. Deploy changed files with updated timestamps so browsers refresh them even within the same release. The footer, other assets and the fallback for unavailable timestamps use the shipped `VERSION` file. For widgets embedded on another site, update the script URL with the release version, for example `/widgets/events.js?v=v1.0.0`, to refresh a previously cached script.

## Diagnostics and tests

| Command | Purpose |
| --- | --- |
| `php cli.php check` | Validate local configuration and initialize SQLite offline. |
| `php cli.php smoke` | Run regression tests and check configured live providers without sending TELEX or polling the inbox. |
| `php cli.php help` | List commands for manual TELEX and resolving uncertain Arrival Info deliveries. |

Run `php tests/regression.php` and `node --test tests/ops-actions.test.js` for offline regression coverage. GitHub Actions checks syntax and the example configuration on PHP 8.2 and 8.5. See the [contribution guide](../CONTRIBUTING.md#static-analysis) for PHPStan and ESLint checks and the [security policy](../SECURITY.md) for private reporting.

Cron reports `OUTAGE` when a feed fails, `OUTAGE ONGOING` at most hourly during continued failures, and `RECOVERED` when it returns. If the dashboard shows **Unknown**, check cron output and `LIVE_DATA_MAX_AGE_SECONDS`. The cache database and events snapshot can be rebuilt. Preserve the settings, ACARS and worker databases when diagnosing an issue.

Hoppie HTTP 429 pauses both Hoppie routes for the worker and OPS. The pause honors `Retry-After` when supplied and otherwise increases on repeated throttling. Other flight feeds continue during the pause.
