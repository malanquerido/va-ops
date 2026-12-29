# Quick Setup Guide

Use this guide for a new OPS installation. For an existing installation, use the [upgrade procedure](database-upgrades.md#deploying-a-release).

## Prepare the host

1. Download the latest `va-ops.zip` from [GitHub Releases](https://github.com/malanquerido/va-ops/releases) and extract it to the application directory.
2. Install PHP 8.2 or newer with `curl`, `sqlite3`, and `sodium` enabled for the web app and the PHP binary that runs cron.
3. Serve `httpdocs/` as the HTTPS document root. Give PHP and cron access to the private `data/` and `sessions/` directories. Apache needs `mod_rewrite` and `AllowOverride FileInfo`. On other servers, route `/flights`, `/acars`, `/pireps`, `/settings`, and `/vamsys` to `index.php` and preserve the query string. [Server configuration](deployment.md#protect-private-files)

## Connect vAMSYS

1. In **Orwell → Settings → API → API v3**, create a **Client Credentials** Operations API client with `ops:read` for the airline.
2. Create a Pilot API client of type **Authorization Code + PKCE**. Register the exact public OPS URL as its callback and supply a public privacy policy URL. Ask the VA owner to **Attest & Activate**. Allow `identity:basic` and `pilot:read`. [Orwell API setup](https://vamsys.co.uk/docs/orwell/api) · [Scope reference](configuration.md#vamsys-oauth-scopes)

## Set up .env

Copy [.env.example](../.env.example) to `.env`. In your copy, set the values below and keep the other required keys from the example. Replace the example callsign prefix, approved pilot, credentials, and callback with your airline's values. At least one of `OPS_ADMINS` or `OPS_DISPATCHERS` must contain an approved vAMSYS username or numeric pilot ID.

```dotenv
OPS_ENABLED=1
CALLSIGN_PREFIXES="EXV"
OPS_ADMINS="EXV0001"
VAMSYS_CLIENT_ID="<Operations client ID>"
VAMSYS_CLIENT_SECRET="<Operations client secret>"
VAMSYS_SCOPE="ops:read"
OPS_REDIRECT_URI="https://ops.example.com/"
VAMSYS_PILOT_CLIENT_ID="<Pilot client ID>"
VAMSYS_PILOT_SCOPE="identity:basic pilot:read"
```

Use whole minutes for `TAXI_OUT_MIN` and `TAXI_IN_MIN` and keep `CONX_MIN_TRANSFER_MIN` set. Optional credentials can stay empty until their integrations are needed. [Full environment reference](configuration.md#environment-variables)

For TELEX, set `HOPPIE_LOGON_VATSIM`, `HOPPIE_LOGON_IVAO`, or both. Use a separate code with the correct affiliation for each network. If `CALLSIGN_STATION_ROUTES` is empty, the prefix plus `OPS` is the ground station, for example `EXVOPS`. [Provider credentials](configuration.md#provider-credentials)

From the application directory, validate the configuration and initialize SQLite with `php cli.php check`.

## Schedule the worker

Create one scheduled task that runs `cron.php` every minute with PHP 8.2 or newer and no arguments. Use the script in the project root, outside `httpdocs/`.

In **Plesk → Scheduled Tasks**, select **Run a PHP script**, enter the path to `cron.php` as shown by your hosting panel, and set the schedule to every minute (`* * * * *`). Select a supported PHP version if prompted. [Plesk scheduled tasks](https://docs.plesk.com/en/administrator-documentation/website-management/customer-account-administration/scheduling-tasks/)

For a host managed through a crontab, use the appropriate PHP binary and script paths.

```cron
* * * * * /usr/bin/php /opt/va-acars/cron.php
```

## Verify the installation

Keep the supplied `.maintenance` marker in the application root and set `MAINTENANCE=0` when ready. The next worker run clears the marker after its checks pass. Sign in with an approved vAMSYS account and open **Flights**. For TELEX, connect a configured aircraft client and send `TEST` to the ground station. [Troubleshooting](deployment.md#diagnostics)

Continue with the [User Guide](ops-guide.md) for dispatch and the [Admin Guide](admin-guide.md) to enable PIREP review actions or NEXT bookings.
