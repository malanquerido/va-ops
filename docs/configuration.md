# Configuration

## Set up OPS sign-in

1. In **Orwell → Settings → API → API v3**, create a Pilot API client of type **Authorization Code + PKCE**. Register the exact public OPS URL as its callback, supply a public privacy policy URL, and ask the VA owner to **Attest & Activate**. Use this same Pilot client for booking consent. [vAMSYS API setup](https://vamsys.co.uk/docs/orwell/api)
2. Set `OPS_REDIRECT_URI`, `VAMSYS_PILOT_CLIENT_ID` and `VAMSYS_PILOT_SCOPE="identity:basic pilot:read"` for basic OPS access. Allow the corresponding scopes on the Pilot client. Configure the Operations API client for the same airline. [Pilot API](https://vamsys.io/docs/pilot)
3. Add at least one approved pilot to `OPS_ADMINS` or `OPS_DISPATCHERS`, set `OPS_ENABLED=1` and run `php cli.php check`.

OPS has one **Sign in with vAMSYS** button. It requests the scopes configured in `VAMSYS_PILOT_SCOPE`. Orwell defines which scopes vAMSYS may grant. The Operations client uses its own credentials in the background.

OPS requires PHP Sodium and generates the private key at `db/vamsys.key` the first time it stores tokens. OPS-only sessions and saved NEXT grants use the same key file with separate encryption contexts. An OPS session that shares a NEXT grant stores a reference to that grant. Existing OPS sessions with plaintext tokens are encrypted on their next valid request. Preserve `db/` across deployments. If the key is lost or the Pilot Client ID changes, sign in again and renew booking access as needed.

## Configure NEXT bookings

Allow `flights:read` and `flights:write` on the same Pilot client in Orwell and request them at sign-in.

```dotenv
VAMSYS_PILOT_SCOPE="identity:basic pilot:read flights:read flights:write"
```

NEXT also needs a matching live feed and Hoppie logon. Configure either `VATSIM_ENABLED=1` with `HOPPIE_LOGON_VATSIM` or `IVAO_ENABLED=1` with `HOPPIE_LOGON_IVAO`.

With these prerequisites in place, **NEXT _ICAO_ · Book next flight** is available under **Settings → Admin settings → Pilot requests**. It starts enabled when no preference has been saved. A saved Admin choice survives upgrades and configuration changes. Turning NEXT off pauses bookings and new connections for everyone. Existing grants are retained.

### Troubleshoot NEXT settings

- **Admin checkbox is disabled.** Open its tooltip to see the missing prerequisite. Check the effective settings and PHP extensions for both the web server and cron. Process environment values take precedence over `.env`.
- **Personal checkbox is missing.** The current Settings page shows it when OPS can identify the vAMSYS pilot and airline. If Settings has no personal booking control, check the installed build.
- **Personal checkbox is unchecked.** OPS has no usable booking grant for this pilot. Check that the vAMSYS consent included both booking scopes. An earlier personal opt-out stays in effect across sign-ins. Turn the checkbox on to authorize again. If global NEXT is off, existing users can still remove a grant, and new grants are paused.
- **The pilot receives `PLS BOOK MANUALLY.`** Check the worker output around the request's UTC time. `vAMSYS NEXT preflight` identifies local checks such as the arrival forecast or aircraft eligibility. `vAMSYS NEXT booking` identifies a provider rejection and includes the vAMSYS error code when available.

See [booking access and preflight](ops-guide.md#book-the-next-flight-by-telex) and [data retention](database-upgrades.md#live-data-retention).

## Provider credentials

- **Hoppie.** Request a separate logon code for each subnetwork you want to use. Check the network affiliation in your Hoppie account. [Hoppie registration](https://www.hoppie.nl/acars/system/register.html) · [Hoppie ACARS FAQ](https://www.hoppie.nl/acars/system/faq.html)
- **vAMSYS Operations API.** In **Orwell → Settings → API → API v3**, create a **Client Credentials** client with `ops:read`. Set `VAMSYS_CLIENT_ID` and `VAMSYS_CLIENT_SECRET` for OPS, Arrival Info or public events. Use `VAMSYS_SCOPE="ops:read"` to read scheduled flights and company routes. [vAMSYS API setup](https://vamsys.co.uk/docs/orwell/api)
- **SayIntentions.AI.** Set `SAYINTENTIONS_ENABLED=1` and `SAYINTENTIONS_API_KEY` to include its live flights. Manual `say-send` also uses `SAYINTENTIONS_DEVELOPER_KEY`. [Active Flights API](https://kb.sayintentions.ai/article/active-flights-api) · [SAPI authentication](https://p2.sayintentions.ai/p2/docs/#authentication)

## Integrations

- **Hoppie** handles TELEX delivery, inbox polling and reachability checks. Each configured logon enables its own route. The dispatcher station and the pilot's ACARS client must use the same Hoppie subnetwork. Both routes use the airline's prefix and station mapping. Leave both logons empty to run OPS with TELEX disabled. [Hoppie ACARS FAQ](https://www.hoppie.nl/acars/system/faq.html)
- **vAMSYS** provides OPS sign-in, airline flight data, fleet eligibility and the events feed. [vAMSYS API setup](https://vamsys.co.uk/docs/orwell/api)
- **VATSIM and vIFF** work without separate credentials. Set `VATSIM_ENABLED=0` to stop VATSIM tracking, UKCP stand lookups and vIFF departure lookups. METAR requests then use the Aviation Weather Center. A vIFF API key is optional. [VATSIM Data API](https://vatsim.dev/api/data-api/vatsim-data-api/) · [vIFF API documentation](https://github.com/rpuig2001/CDM/wiki/vIFF-API-Documentation) · [Aviation Weather Center Data API](https://aviationweather.gov/data/api/)
- **IVAO** is off in the example configuration. Set `IVAO_ENABLED=1` to include matching flights in Active Flights, FLT INFO, the live-flights widget and `FRIENDS` replies. Pilots can send `IVAO` for the IVAO company flight list when the command is enabled in OPS. Its public feed needs no key. TELEX still uses the configured Hoppie subnetwork. [IVAO Tracker API](https://api.ivao.aero/docs?api=tracker)
- **SayIntentions.AI** currently adds live flights when configured. TELEX from the OPS web app via SayIntentions is planned. [SayIntentions Active Flights API](https://kb.sayintentions.ai/article/active-flights-api)

## Environment variables

[.env.example](../.env.example) provides suggested values. Put every required value in `.env` or supply it through the process environment, which takes precedence. A missing, empty or invalid required value fails validation. Use `0` for a disabled switch. Unused credentials, optional links and station overrides may be left blank or omitted.

| Variable | Required | Example | Purpose |
| --- | --- | --- | --- |
| `MAINTENANCE` | Yes | `0` | Set to `1` to pause the OPS site and worker, including automatic deployment smoke tests. |
| `OPS_ENABLED` | Yes | `0` | Set to `1` to enable OPS and message history. |
| `CALLSIGN_PREFIXES` | Yes | `"DLH"` | Comma-separated prefixes that identify company callsigns in flight feeds and dispatch. OPS ignores incoming Hoppie messages from other callsigns. |
| `LIVE_DATA_MAX_AGE_SECONDS` | Yes | `300` | Seconds since the last successful check before a network status becomes **Unknown**. Minimum `150` to cover two worker intervals with the default jitter. Flight details are retained for twice this duration during an outage. |
| `OPS_NAME` | Yes | `"ACARS & OPS"` | Display name for the OPS web app. |
| `OPS_LOGO_URL` | Optional | `"https://cdn.example.com/airline-logo.png"` | Direct HTTPS URL for a horizontal header logo. |
| `OPS_ICON_URL` | Optional | `"https://cdn.example.com/airline-icon.png"` | Direct HTTPS URL for a square favicon. |
| `OPS_TERMS_URL` | Optional | `"#"` | Terms link. Use a public HTTP(S) URL or leave empty to hide it. |
| `OPS_PRIVACY_URL` | Optional | `"#"` | Privacy link. Use a public HTTP(S) URL or leave empty to hide it. |
| `OPS_IMPRINT_URL` | Optional | `"#"` | Imprint link. Use a public HTTP(S) URL or leave empty to hide it. |
| `OPS_ADMINS` | At least one OPS list | `"DLH0001"` | Comma-separated vAMSYS usernames or numeric pilot IDs with dispatch and admin settings access. |
| `OPS_DISPATCHERS` | At least one OPS list | `"DLH0003,DLH0017,12345"` | Comma-separated vAMSYS usernames or numeric pilot IDs with dispatch access. |
| `OPS_PUBLIC_FLIGHTS` | Yes | `0` | Set to `1` to publish company flights, including current Scheduled and Arrived bookings, for public website widgets. Requires a configured OPS installation and a running worker. |
| `OPS_PUBLIC_EVENTS` | Yes | `0` | Set to `1` to publish visible vAMSYS activities for public website widgets. Requires a vAMSYS Operations API client with read access and a running worker. |
| `VATSIM_ENABLED` | Yes | `1` | Set to `0` to disable the VATSIM live feed, UKCP stands and vIFF lookups. |
| `VIFF_API_KEY` | Optional | `""` | If supplied, OPS includes this key when reading vIFF departure data. An empty value uses the public callsign lookup. |
| `IVAO_ENABLED` | Yes | `0` | Set to `1` to read the public IVAO live flight feed. |
| `SAYINTENTIONS_ENABLED` | Yes | `0` | Set to `1` to enable live tracking with a configured API key. |
| `SAYINTENTIONS_API_KEY` | For the flight feed or `say-send` | `"<pilot API key>"` | Authenticates tracker requests. For `say-send`, it identifies the account that receives the TELEX. |
| `SAYINTENTIONS_DEVELOPER_KEY` | For `say-send` | `"<developer key>"` | SAPI developer credential for the manual CLI send command. |
| `SAYINTENTIONS_TELEX_PILOTS` | Reserved | `""` | Leave empty. SayIntentions TELEX delivery from OPS is disabled. |
| `HOPPIE_LOGON_VATSIM` | Optional | `"<VATSIM logon code>"` | Enables Hoppie TELEX on VATSIM. New Hoppie logons use VATSIM by default. [Hoppie registration](https://www.hoppie.nl/acars/system/register.html) |
| `HOPPIE_LOGON_IVAO` | Optional | `"<IVAO logon code>"` | Enables Hoppie TELEX on IVAO. Set the code's **Network Affiliation** to **IVAO** in [My ACARS Account](https://www.hoppie.nl/acars/system/account.html) before using it. |
| `CALLSIGN_STATION_ROUTES` | Optional | `""` | Override the ACARS ground station used for both sending and receiving. Use `PREFIX=STATION` and separate multiple overrides with commas. By default, the station name is the prefix followed by `OPS`. |
| `VAMSYS_CLIENT_ID` | For Arrival Info or OPS | `"123"` | vAMSYS Operations API client ID. |
| `VAMSYS_CLIENT_SECRET` | For Arrival Info or OPS | `"<Operations client secret>"` | Secret for the Operations API client. |
| `VAMSYS_SCOPE` | Yes | `"ops:read"` | Space-separated [scopes requested for the Operations client](#vamsys-oauth-scopes). |
| `OPS_REDIRECT_URI` | For OPS | `"https://ops.example.com/"` | Exact HTTPS callback URL registered with the Pilot API client. |
| `VAMSYS_PILOT_CLIENT_ID` | For OPS | `"456"` | Pilot API client ID for OPS and optional NEXT consent. |
| `VAMSYS_PILOT_SCOPE` | Yes | `"identity:basic pilot:read"` | Space-separated [scopes requested at OPS sign-in](#vamsys-oauth-scopes). Include both booking scopes to enable NEXT. |
| `ARRIVAL_MIN_ALTITUDE_FT` | Yes | `10000` | Initially trigger Arrival Info above this altitude in feet (0–60,000). |
| `ARRIVAL_MAX_DISTANCE_NM` | Yes | `150` | Initially trigger Arrival Info below this remaining distance in nautical miles (1–2,000). |
| `TAXI_OUT_MIN` | Yes | `10` | Whole minutes from gate departure to take-off (0–30). |
| `TAXI_IN_MIN` | Yes | `8` | Whole minutes from landing to gate arrival (0–30). |
| `CONX_MIN_TRANSFER_MIN` | Yes | `45` | Flag shorter connections as tight (1–180 minutes). |

## vAMSYS OAuth scopes

The OAuth client in Orwell defines which scopes vAMSYS may grant. `.env` specifies the scopes OPS requests for Operations API access and OPS sign-in. The NEXT connection at `/vamsys` requests its required booking scopes on the same Pilot client. vAMSYS applies the pilot's authorization and the client permissions to the issued token.

| API client | Scope | Used by OPS |
| --- | --- | --- |
| Operations | `ops:read` | Read the airline pilot record for dispatcher access. Read PIREPs, the flight map, bookings, airports, routes, fleet and events for OPS and the widgets. |
| Operations | `ops:flights:write` | Post PIREP comments and request replies. |
| Operations | `ops:moderation:write` | Accept and reject PIREPs. |
| Pilot | `identity:basic` | Authorize the base identity. vAMSYS requires it for Pilot OAuth. |
| Pilot | `pilot:read` | Read the airline pilot profile to identify the pilot during OPS sign-in and NEXT connection. |
| Pilot | `flights:read` | Read pilot booking data, including any linked SimBrief OFP for NEXT. |
| Pilot | `flights:write` | Create the follow-on booking for NEXT. |
| Pilot | `identity:networks` | Unused by OPS. This scope exposes the account's network IDs. NEXT uses the matched active flight and the pilot ID on its vAMSYS booking. |

OPS sign-in requires `ops:read`, `identity:basic` and `pilot:read`. NEXT additionally requires `flights:read` and `flights:write` in both `.env` and Orwell. OPS checks that vAMSYS grants both scopes for each pilot before saving their booking access. [Orwell API setup](https://vamsys.co.uk/docs/orwell/api) · [Pilot API reference](https://vamsys.io/docs/pilot)

To enable PIREP review for OPS dispatchers and admins, allow `ops:flights:write` and `ops:moderation:write` on the Operations client in Orwell and set `VAMSYS_SCOPE="ops:read ops:flights:write ops:moderation:write"` in `.env`. With the default `ops:read` scope, staff can browse PIREPs and their details. [Operations API reference](https://vamsys.io/docs/operations)
