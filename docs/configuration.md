# Configuration Reference

Use the [Quick Setup Guide](quick-setup.md) for a first installation and the [Administrator Guide](admin-guide.md#settings) for airline-wide features and permissions.

## Sign-in and token storage

The OPS home page has separate entry points. **Sign in to dispatch** requests the scopes configured in `VAMSYS_PILOT_SCOPE`. **Sign in as pilot** opens `/vamsys` for booking consent when available; it does not grant staff access. Orwell defines which scopes vAMSYS may grant. The Operations client uses its own credentials in the background.

OPS requires PHP Sodium and generates the private key at `data/vamsys.key` the first time it stores tokens. OPS-only sessions and saved vAMSYS Pilot grants use the same key file with separate encryption contexts. An OPS session that shares a Pilot grant stores a reference to that grant. Withdrawing booking consent in Personal settings transfers the latest credentials to the encrypted dispatcher session and removes the worker’s grant; normal dispatcher session expiry rules still apply, and the rotating refresh token remains in one place. Preserve `data/` across deployments. If the key is lost or the Pilot Client ID changes, sign in again and renew booking access as needed.

OPS sign-in uses the `vaops_login` cookie and stores browser sessions in `sessions/`. The `/vamsys` connection uses `vaops_vamsys` and `sessions/vamsys/`. Sign in to OPS again or reconnect at `/vamsys` if you still have a session from before the cookie rename. Saved vAMSYS grants can be used by the worker after the browser closes.

An OPS sign-in lasts 24 hours initially. Active use extends the remaining time to at least 12 hours, up to seven days after sign-in. Background Flights and ACARS refreshes leave the deadline alone. Signing in on another browser keeps existing valid sessions active. Signing out ends only the current dispatcher browser session. Withdrawing shared booking consent still removes the grant for all linked devices.

## Provider credentials

- **Hoppie.** Request a separate logon code for each subnetwork you want to use. Check the network affiliation in your Hoppie account. [Hoppie registration](https://www.hoppie.nl/acars/system/register.html) · [Hoppie ACARS FAQ](https://www.hoppie.nl/acars/system/faq.html)
- **vAMSYS Operations API.** In **Orwell → Settings → API → API v3**, create a **Client Credentials** client and allow the scopes requested in `VAMSYS_SCOPE`. Set `VAMSYS_CLIENT_ID` and `VAMSYS_CLIENT_SECRET` for OPS, Arrival Info or public events. [vAMSYS API setup](https://vamsys.co.uk/docs/orwell/api) · [Scopes by feature](quick-setup.md#vamsys-scopes-by-feature)
- **SayIntentions.AI.** Set `SAYINTENTIONS_ENABLED=1` and `SAYINTENTIONS_API_KEY` to include its live flights. Manual `say-send` also uses `SAYINTENTIONS_DEVELOPER_KEY`. [Active Flights API](https://kb.sayintentions.ai/article/active-flights-api) · [SAPI authentication](https://p2.sayintentions.ai/p2/docs/#authentication)

## Integrations

- **Hoppie** handles TELEX delivery, inbox polling and reachability checks. Each configured logon enables its own route. The dispatcher station and the pilot's ACARS client must use the same Hoppie subnetwork. Both routes use the airline's prefix and station mapping. Leave both logons empty to run OPS with TELEX disabled. [Hoppie ACARS FAQ](https://www.hoppie.nl/acars/system/faq.html)
- **vAMSYS** provides OPS sign-in, airline flight data, fleet eligibility and the events feed. [vAMSYS API setup](https://vamsys.co.uk/docs/orwell/api)
- **VATSIM and vIFF** work without separate credentials. Set `VATSIM_ENABLED=0` to stop VATSIM tracking, UKCP stand lookups and vIFF departure lookups. `METAR` requests then use the Aviation Weather Center. A vIFF API key is optional. [VATSIM Data API](https://vatsim.dev/api/data-api/vatsim-data-api/) · [vIFF API documentation](https://github.com/rpuig2001/CDM/wiki/vIFF-API-Documentation) · [Aviation Weather Center Data API](https://aviationweather.gov/data/api/)
- **IVAO** is off in the example configuration. Set `IVAO_ENABLED=1` to include matching flights in Active Flights, FLT INFO, the live-flights widget and `FRIENDS` replies. Pilots can send `IVAO` for the IVAO company flight list when the command is enabled in OPS. Its public feed needs no key. TELEX still uses the configured Hoppie subnetwork. [IVAO Tracker API](https://api.ivao.aero/docs?api=tracker)
- **SayIntentions.AI** currently adds live flights when configured. TELEX from the OPS web app via SayIntentions is planned. [SayIntentions Active Flights API](https://kb.sayintentions.ai/article/active-flights-api)

## Environment variables

[.env.example](../.env.example) provides suggested values. Put every required value in `.env` or supply it through the process environment, which takes precedence. A missing, empty or invalid required value fails validation. Use `0` for a disabled switch. Unused credentials, optional links and station overrides may be left blank or omitted.

| Variable | Required | Example | Purpose |
| --- | --- | --- | --- |
| `MAINTENANCE` | Yes | `0` | Set to `1` to pause the OPS site and worker, including automatic deployment smoke tests. |
| `OPS_ENABLED` | Yes | `0` | Set to `1` to enable OPS and message history. |
| `CALLSIGN_PREFIXES` | Yes | `"EXV"` | Comma-separated prefixes that identify company callsigns in flight feeds and dispatch. OPS ignores incoming Hoppie messages from other callsigns. |
| `LIVE_DATA_MAX_AGE_SECONDS` | Yes | `300` | Seconds since the last successful check before a network status becomes **Unknown**. Minimum `150` to cover two worker intervals with the default jitter. Flight details are retained for twice this duration during an outage. |
| `OPS_NAME` | Yes | `"ACARS & OPS"` | Display name for the OPS web app. |
| `OPS_LOGO_URL` | Optional | `"https://cdn.example.com/airline-logo.png"` | Direct HTTPS URL for a horizontal header logo. |
| `OPS_ICON_URL` | Optional | `"https://cdn.example.com/airline-icon.png"` | Direct HTTPS URL for a square favicon. |
| `OPS_TERMS_URL` | Optional | `"#"` | Terms link. Use a public HTTP(S) URL or leave empty to hide it. |
| `OPS_PRIVACY_URL` | Optional | `"#"` | Privacy link. Use a public HTTP(S) URL or leave empty to hide it. |
| `OPS_IMPRINT_URL` | Optional | `"#"` | Imprint link. Use a public HTTP(S) URL or leave empty to hide it. |
| `OPS_ADMINS` | At least one OPS list | `"EXV0001"` | Comma-separated vAMSYS usernames or numeric pilot IDs with dispatch and admin settings access. |
| `OPS_DISPATCHERS` | At least one OPS list | `"EXV0003,EXV0017,12345"` | Comma-separated vAMSYS usernames or numeric pilot IDs with dispatch access. |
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
| `CALLSIGN_STATION_ROUTES` | Optional | `""` | Override the ACARS ground station used for both sending and receiving. Use `PREFIX=STATION` and separate multiple overrides with commas. Ground stations must be 3–6 characters long. By default, the station name is the prefix followed by `OPS`; prefixes longer than three characters require an explicit override (e.g. `EXLONG=EXLOPS`). This limit does not apply to aircraft callsigns. |
| `VAMSYS_CLIENT_ID` | For Arrival Info or OPS | `"123"` | vAMSYS Operations API client ID. |
| `VAMSYS_CLIENT_SECRET` | For Arrival Info or OPS | `"<Operations client secret>"` | Secret for the Operations API client. |
| `VAMSYS_SCOPE` | Yes | `"ops:read ops:flights:write ops:moderation:write"` | Space-separated [scopes requested for the Operations client](#vamsys-oauth-scopes). |
| `OPS_REDIRECT_URI` | For OPS | `"https://ops.example.com/"` | Exact HTTPS callback URL registered with the Pilot API client. |
| `VAMSYS_PILOT_CLIENT_ID` | For OPS | `"456"` | Pilot API client ID for OPS and optional `NEXT` consent. |
| `VAMSYS_PILOT_SCOPE` | Yes | `"identity:basic identity:networks pilot:read flights:read flights:write"` | Space-separated [scopes requested at OPS sign-in](#vamsys-oauth-scopes). |
| `ARRIVAL_MIN_ALTITUDE_FT` | Yes | `10000` | Initially trigger Arrival Info above this altitude in feet (0–60,000). |
| `ARRIVAL_MAX_DISTANCE_NM` | Yes | `150` | Initially trigger Arrival Info below this remaining distance in nautical miles (1–2,000). |
| `TAXI_OUT_MIN` | Yes | `10` | Whole minutes from gate departure to take-off (0–30). |
| `TAXI_IN_MIN` | Yes | `8` | Whole minutes from landing to gate arrival (0–30). |
| `CONX_MIN_TRANSFER_MIN` | Yes | `45` | Flag shorter connections as tight (1–180 minutes). |

## vAMSYS OAuth scopes

The OAuth client in Orwell defines which scopes vAMSYS may grant. `.env` specifies the scopes OPS requests for Operations API access and OPS sign-in. The `NEXT` connection at `/vamsys` requests its required booking scopes on the same Pilot client. vAMSYS applies the pilot's authorization and the client permissions to the issued token.

| API client | Scope | Used by OPS |
| --- | --- | --- |
| Operations | `ops:read` | Read the airline pilot record for dispatcher access. Read PIREPs, the flight map, bookings, airports, routes, fleet and events for OPS and the widgets. |
| Operations | `ops:flights:write` | Post PIREP comments and request replies. |
| Operations | `ops:moderation:write` | Accept and reject PIREPs. |
| Pilot | `identity:basic` | Authorize the base identity. vAMSYS requires it for Pilot OAuth. |
| Pilot | `identity:networks` | Read the pilot's VATSIM or IVAO ID from `/api/v3/pilot/user` to cross-check the matched flight for `NEXT`. |
| Pilot | `pilot:read` | Read the airline pilot profile to identify the pilot during OPS sign-in and `NEXT` connection. |
| Pilot | `flights:read` | Read pilot booking data, including any linked SimBrief OFP for `NEXT`. |
| Pilot | `flights:write` | Create the follow-on booking for `NEXT`. |

The example configuration requests the full scope lists. For read-only Operations access, set `VAMSYS_SCOPE="ops:read"`. For OPS sign-in without `NEXT`, set `VAMSYS_PILOT_SCOPE="identity:basic pilot:read"`. `NEXT` requires `identity:networks`, `flights:read` and `flights:write` in both `.env` and Orwell. Pilots who authorized `NEXT` before the network ID check was introduced need to grant `identity:networks` as well. [Orwell API setup](https://vamsys.co.uk/docs/orwell/api) · [Pilot API reference](https://vamsys.io/docs/pilot)
