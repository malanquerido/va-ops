# Quick Setup Guide

Install ACARS & OPS and connect the services used by Flights, ACARS, PIREP review and `NEXT` bookings. For an existing installation, follow the [upgrade procedure](database-upgrades.md#deploying-a-release). For hosting options, security and the complete server configuration, see the [Technical Documentation](technical-documentation.md).

See the [browser requirements](technical-documentation.md#browser-requirements) for pilot and dispatcher clients.

## Prepare the host

1. Download the latest `va-ops.zip` from [GitHub Releases](https://github.com/malanquerido/va-ops/releases) and extract it to the application directory.
2. Install PHP 8.2 or newer with `curl`, `sqlite3` and `sodium` enabled for both the web app and the PHP binary that runs cron.
3. Serve `httpdocs/` as the HTTPS document root. Give PHP and cron access to the private `data/` and `sessions/` directories. Apache needs `mod_rewrite` and `AllowOverride FileInfo`. On other servers, route `/flights`, `/acars`, `/pireps`, `/settings` and `/vamsys` to `index.php` and preserve the query string. [Server configuration](deployment.md#protect-private-files)

## Connect vAMSYS

1. In **Orwell → Settings → API → API v3**, create a **Client Credentials** Operations API client for your airline.
2. Create a Pilot API client of type **Authorization Code + PKCE**. Register the exact public OPS URL as its callback and supply a public privacy policy URL. Ask the VA owner to **Attest & Activate** the client. [Orwell API setup](https://vamsys.co.uk/docs/orwell/api)
3. Allow the scopes below on their respective clients in Orwell and request them in `.env`. Orwell determines what each client can request. The scope lists in `.env` determine what OPS actually requests.

### vAMSYS scopes by feature

| Feature | Client | Required scopes |
| --- | --- | --- |
| Company flights, schedules, fleet, events and PIREP viewing | Operations | `ops:read` |
| PIREP and manual claim review | Operations | `ops:read`, plus `ops:flights:write` for comments and requests for a pilot reply and `ops:moderation:write` for decisions |
| OPS sign-in and pilot profile | Pilot | `identity:basic` and `pilot:read` |
| `NEXT` bookings | Pilot | Sign-in scopes, plus `identity:networks` for the VATSIM/IVAO ID, `flights:read` for booking lookups and `flights:write` to create the booking |

`.env.example` includes the full lists below. For read-only PIREPs, use `VAMSYS_SCOPE="ops:read"`. For OPS sign-in without `NEXT`, use `VAMSYS_PILOT_SCOPE="identity:basic pilot:read"`. `NEXT` uses the same Pilot client as OPS sign-in. [OAuth and consent reference](configuration.md#vamsys-oauth-scopes)

## Set up .env

Copy [.env.example](../.env.example) to `.env`. Update your copy and keep the other required keys from the example. Replace the sample callsign prefix, approved pilot, credentials and callback with your airline's values. At least one of `OPS_ADMINS` or `OPS_DISPATCHERS` must contain an approved vAMSYS username or numeric pilot ID. Include an admin to manage airline-wide settings.

```dotenv
OPS_ENABLED=1
CALLSIGN_PREFIXES="EXV"
OPS_ADMINS="EXV0001"
VAMSYS_CLIENT_ID="<Operations client ID>"
VAMSYS_CLIENT_SECRET="<Operations client secret>"
VAMSYS_SCOPE="ops:read ops:flights:write ops:moderation:write"
OPS_REDIRECT_URI="https://ops.example.com/"
VAMSYS_PILOT_CLIENT_ID="<Pilot client ID>"
VAMSYS_PILOT_SCOPE="identity:basic identity:networks pilot:read flights:read flights:write"
```

Use whole minutes for `TAXI_OUT_MIN` and `TAXI_IN_MIN` and keep `CONX_MIN_TRANSFER_MIN` set. Optional credentials can stay empty until their integrations are needed. [Full environment reference](configuration.md#environment-variables)

## Connect flight networks and TELEX

| Service | Set in `.env` | What it enables |
| --- | --- | --- |
| VATSIM | `VATSIM_ENABLED=1` | Company traffic, VATSIM ID checks for `NEXT`, and VATSIM-based stand and slot updates. The public feed needs no key. |
| IVAO | `IVAO_ENABLED=1` | Company traffic and IVAO ID checks for `NEXT`. The public feed needs no key. |
| SayIntentions | `SAYINTENTIONS_ENABLED=1` and `SAYINTENTIONS_API_KEY` | SayIntentions traffic in Flights. Enter the SayIntentions pilot API key. |
| Hoppie | `HOPPIE_LOGON_VATSIM`, `HOPPIE_LOGON_IVAO` or both | ACARS inbox, manual and automatic TELEX, and pilot commands. `NEXT` needs a Hoppie logon and the matching live ATC feed. |

Use a separate Hoppie code with the correct affiliation for each network. New codes default to VATSIM. Set the IVAO affiliation in **My ACARS** for the IVAO code. With `CALLSIGN_STATION_ROUTES` empty, the default ground station is the callsign prefix plus `OPS`, for example `EXVOPS`. Ground stations must be 3–6 characters long; configure an override if the default is too long. [Configuration reference](configuration.md#environment-variables)

For public website widgets, enable `OPS_PUBLIC_FLIGHTS=1` and/or `OPS_PUBLIC_EVENTS=1` and add the matching embed. [Website widgets](widgets.md)

## Schedule the worker

From the application directory, validate the configuration and initialize SQLite with `php cli.php check`. Create one scheduled task that runs `cron.php` every minute with PHP 8.2 or newer and no arguments. Use the script in the project root, outside `httpdocs/`.

In **Plesk → Scheduled Tasks**, select **Run a PHP script**, enter the path to `cron.php` as shown by your hosting panel, and set the schedule to every minute (`* * * * *`). Select a supported PHP version if prompted. [Plesk scheduled tasks](https://docs.plesk.com/en/administrator-documentation/website-management/customer-account-administration/scheduling-tasks/)

For a host managed through crontab, use your PHP binary and script paths.

```cron
* * * * * /usr/bin/php /opt/va-acars/cron.php
```

## Verify the installation

1. Keep the supplied `.maintenance` marker in the application root and set `MAINTENANCE=0` when ready. The next worker run clears the marker after its checks pass.
2. Select **Sign in to dispatch** and use an approved vAMSYS account. In **Flights**, check your configured networks when company traffic is online. For TELEX, connect a configured aircraft client and send `TEST` to the ground station.
3. As an admin, check **Settings → Admin settings**. PIREPs management and `NEXT` start enabled when their prerequisites are met and no preference has been saved. Check that the **PIREPs** page opens and that **Book next flight** is available under **Pilot requests**.
4. To book an onward flight, use a pilot account with a matching VATSIM or IVAO ID in its vAMSYS profile. Select **Sign in as pilot** on the OPS home page (or open `/vamsys` directly) and authorize the app if needed. While airborne, send `NEXT` followed by the destination code. A successful request creates a booking in vAMSYS. [Pilot booking walkthrough](pilot-guide.md#next-bookings)

For airline-wide settings, see the [Administrator Guide](admin-guide.md). For everyday use, see the [User Guide](ops-guide.md). For server options and troubleshooting, see the [Technical Documentation](technical-documentation.md).
