# ACARS & OPS

ACARS & OPS is a dispatch application for virtual airlines using vAMSYS. The OPS web app uses vAMSYS for dispatcher sign-in and airline data. It sends and receives TELEX through Hoppie's ACARS network. A PHP worker handles pilot commands and automatic notifications. A standalone Hoppie worker can also run without the OPS web app.

## Contents

- [Setup](#setup)
- [Integrations](#integrations)
- [OPS web app](#ops-web-app)
- [Website widgets](#website-widgets)
- [Deploy an update](#deploy-an-update)
- [Configuration reference](#configuration-reference)
- [Diagnostics and tests](#diagnostics-and-tests)
- [License](#license)

## Setup

1. Install PHP 8.2 or newer with `curl` and `sqlite3`. Serve `httpdocs/` as the HTTPS document root and give PHP and cron access to the private runtime directories. On Apache, enable `mod_rewrite` and allow `FileInfo` overrides for `httpdocs/.htaccess`. On other servers, route `/flights`, `/acars`, `/settings` and `/vamsys` to `index.php` and preserve the query string.
2. Copy `.env.example` to `.env`. Set `CALLSIGN_PREFIXES` and configure [OPS sign-in](#ops-web-app). For TELEX, set `HOPPIE_LOGON_VATSIM`, `HOPPIE_LOGON_IVAO`, or both. Leave `CALLSIGN_STATION_ROUTES` empty to use a station such as `DLHOPS` for `DLH` callsigns.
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

### Getting credentials

- **Hoppie.** Request a separate logon code for each subnetwork you want to use. Check the network affiliation in your Hoppie account. [Hoppie registration](https://www.hoppie.nl/acars/system/register.html) · [Hoppie ACARS FAQ](https://www.hoppie.nl/acars/system/faq.html)
- **vAMSYS Operations API.** In **Orwell → Settings → API → API v3**, create a **Client Credentials** client with `ops:read`. Set `VAMSYS_CLIENT_ID` and `VAMSYS_CLIENT_SECRET` for OPS, Arrival Info or public events. Use `VAMSYS_SCOPE="ops:read"` to read scheduled flights and company routes. [vAMSYS API setup](https://vamsys.co.uk/docs/orwell/api)
- **SayIntentions.AI.** Set `SAYINTENTIONS_ENABLED=1` and `SAYINTENTIONS_API_KEY` to include its live flights. Manual `say-send` also uses `SAYINTENTIONS_DEVELOPER_KEY`. [Active Flights API](https://kb.sayintentions.ai/article/active-flights-api) · [SAPI authentication](https://p2.sayintentions.ai/p2/docs/#authentication)

## Integrations

- **Hoppie** handles TELEX delivery, inbox polling and reachability checks. Each configured logon enables its own route. The dispatcher station and the pilot's ACARS client must use the same Hoppie subnetwork. Both routes use the airline's prefix and station mapping. Leave both logons empty to run OPS with TELEX disabled. [Hoppie ACARS FAQ](https://www.hoppie.nl/acars/system/faq.html)
- **vAMSYS** provides OPS sign-in, airline flight data, fleet eligibility and the events feed. [vAMSYS API setup](https://vamsys.co.uk/docs/orwell/api)
- **VATSIM and vIFF** work without separate credentials. Set `VATSIM_ENABLED=0` to stop VATSIM tracking, UKCP stand lookups and vIFF departure lookups. METAR requests then use the Aviation Weather Center. A vIFF API key is optional. [VATSIM Data API](https://vatsim.dev/api/data-api/vatsim-data-api/) · [vIFF API documentation](https://github.com/rpuig2001/CDM/wiki/vIFF-API-Documentation) · [Aviation Weather Center Data API](https://aviationweather.gov/data/api/)
- **IVAO** is off in the example configuration. Set `IVAO_ENABLED=1` to include matching flights in Active Flights, FLT INFO, the live-flights widget and `FRIENDS` replies. Pilots can send `IVAO` for the IVAO company flight list when the command is enabled in OPS. Its public feed needs no key. TELEX still uses the configured Hoppie subnetwork. [IVAO Tracker API](https://api.ivao.aero/docs?api=tracker)
- **SayIntentions.AI** currently adds live flights when configured. TELEX from the OPS web app via SayIntentions is planned. [SayIntentions Active Flights API](https://kb.sayintentions.ai/article/active-flights-api)

The worker filters live feeds by `CALLSIGN_PREFIXES`. VATSIM and IVAO stay separate. These limits apply to new live matches.

| Phase | vAMSYS and ATC | SayIntentions and a live flight |
|---|---|---|
| At the stand before movement | 11.2 m | 25 m |
| Reported pushback | 100 m | 100 m |
| Taxi before take-off, including stops | 250 m | 250 m |
| Airborne | 10 NM | 10 NM |

An exact, unique match at the stand can link immediately. OPS checks for stable positions when wind affects SI airspeed. Pushback and taxi require two observations over at least one minute. Airborne matches require three over at least two minutes, with the same callsign, origin and compatible aircraft type. OPS uses lateral distance because altitude and destination can change during flight.

A yellow question mark can indicate a pending match, missing flight plan or position warning. Hover or tap for details. A preview alone cannot authorize TELEX. See [flight matching](docs/flight-matching.md) for network selection, diversions and reconnects.

When only an uncontested booked callsign is reachable on Hoppie, OPS can use it for the confirmed flight. If a former callsign belongs to another flight, OPS blocks normal automatic delivery. Admins can disable the neutral SYSINFO under **Send callsign mismatch notice**.

## OPS web app

1. Create a separate **Authorization Code + PKCE** client in Orwell. Register the exact public OPS URL as the callback, supply a public privacy policy URL, and ask the VA owner to **Attest & Activate**. [vAMSYS API setup](https://vamsys.co.uk/docs/orwell/api)
2. Set `OPS_REDIRECT_URI`, `VAMSYS_PILOT_CLIENT_ID` and `VAMSYS_PILOT_SCOPE="identity:basic pilot:read"`. Allow those scopes on the Pilot API client. Configure the Operations API client for the same airline. [Pilot API](https://vamsys.io/docs/pilot)
3. Add at least one approved pilot to `OPS_ADMINS` or `OPS_DISPATCHERS` and set `OPS_ENABLED=1`. Run `php cli.php check` before signing in.

**Flights** shows company flights from vAMSYS, Hoppie and the enabled VATSIM, IVAO and SayIntentions feeds. Open **FLT INFO** for the route, timings and telemetry. **ACARS** shows the TELEX log and lets you reply or resend through Hoppie. In **Settings**, **Results per page** and **App refresh rate** apply to both views. Settings also covers alerts, pilot requests, automatic notifications, fleet eligibility and templates.

**FLT INFO** opens immediately. If the briefing fails to load, select **Retry**. Origin and destination METARs load separately once the briefing arrives. OPS and TELEX share a five-minute refresh interval per airport. If a refresh fails, OPS marks the last successful report as cached and shows it for up to 30 minutes from retrieval.

On mobile, select **Show unread** next to **Show filters**. On desktop, select the unread count above the ACARS filters to see all incoming manual messages you have not marked as read. The total includes other pages and messages outside the current filters. Resolving a delay and marking its message as read are separate actions. Select **Reset filters** on mobile or clear the desktop filters to leave the unread view.

![Example Air Flights dashboard with Flight Watch, delays and network status](docs/images/ops-dashboard.png)

<details>
<summary>View ACARS messages and delay reports</summary>

![Example Air ACARS inbox with an open delay report and TELEX replies](docs/images/ops-acars.png)

</details>

<details>
<summary>View personal and admin settings</summary>

![Example Air OPS settings showing personal preferences, TELEX templates, pilot requests and automatic TELEX options](docs/images/ops-settings.png)

</details>

The screenshots use fictional Example Air flights, messages and settings.

An OPS session starts with 24 hours. Active use extends the remaining time to at least 12 hours, up to seven days from sign-in. Background Flights and ACARS refreshes leave the deadline alone. Sign out to end the session immediately.

At the departure stand, pilots connect with their flight callsign and send `LOGON` or `START` by TELEX to their ground station. Send `HELP` for enabled commands. Eligible flights can receive automatic Departure Info when they connect to Hoppie while still parked at their departure airport. Automatic Departure Info expires when pushback or movement begins. vIFF slot updates can still be sent during taxi when relevant values change. Arrival Info can include UKCP stands even without an arrival ATIS. On the VATSIM Hoppie route, send `STANDINFO` to check the current UKCP assignment for your VATSIM flight plan destination. If no stand is available, try again closer to arrival. Assignments are advisory and may change. Follow ATC instructions. Admins can disable the standalone request in **Pilot requests** without changing Arrival Info. [vIFF API documentation](https://github.com/rpuig2001/CDM/wiki/vIFF-API-Documentation) · [VATSIM UK stand guide](https://www.vatsim.uk/pilots/stand-guide)

OPS keeps recent messages with the confirmed flight, including earlier callsigns on the same leg. The ACARS archive retains older or ambiguous messages without assigning them by callsign. A linked callsign opens FLT INFO while that flight remains listed.

The TELEX composer shows the delivery route below the editor. Replies stay on the incoming Hoppie subnetwork. When both subnetworks have the same callsign, select the matching flight or reply to a received message. If the recipient or route changes while drafting, reopen the composer to review the new route before sending.

### Onward flights and OPS overview

Send `CONX` by TELEX while airborne. OPS matches the current callsign and Hoppie network to a vAMSYS flight with an estimated in-block time (EIBT). The reply lists up to five company departures from the destination in the next three hours after EIBT, subject to packet size. For example, `EXV305 EDDM 0015Z 25M!` means 25 minutes between EIBT and the onward TOBT, EOBT or scheduled off-block time. `!` indicates a gap below the company threshold. The threshold is advisory. These are possible itineraries only. Passenger bookings and confirmed connections are unavailable.

On the Flights dashboard, select a count to filter the list. **Open delays** goes to ACARS. A yellow question mark indicates a provisional match or a VATSIM or IVAO connection without a flight plan. Hover for details or tap an unlinked indicator on a touchscreen. A grey question mark means the network status is unknown. OPS shows this on an existing vAMSYS row and in FLT INFO. Standalone connections without a flight plan stay hidden.

**Gate times** on Flights and the public widget follow the flight. Flights and FLT INFO show deviations of at least five minutes early or late. Scheduled flights show STD and STA. Before pushback the list shows ETD and STA. From off-block through taxi-in it shows ATD and ETA, then ATD and ATA on blocks. Missing actual times stay blank. Hover or tap an OPS time for its meaning, source and calculation.

**FLT INFO** shows minutes to take-off (active CTOT, otherwise ETOT) or landing (ELDT) when opened. Early and late minutes compare estimated gate arrival with STA. The time panel keeps STD and STA and replaces estimates as events occur. The last assigned CTOT remains visible after take-off. A cancelled slot is removed. Network event times are approximate because reports are periodic. OPS uses observed off-block movement when available and treats vAMSYS ATD and ATA as gate references. A network landing alone never establishes gate arrival.

**Forecasts** use TOBT, otherwise EOBT or STD. A later TSAT or CTOT minus `TAXI_OUT_MIN` can delay ETD. During taxi-out, a current CTOT takes priority over actual off-block time. Before cruise, OPS adjusts scheduled gate arrival by departure delay, comparing CTOT or observed take-off (ATOT) with STD plus taxi-out. During taxi-in OPS adds `TAXI_IN_MIN` to observed landing (ALDT). ARRINFO uses estimated landing (ELDT) for cockpit ETA. CONX uses estimated gate arrival (EIBT).

After three consecutive cruise observations, during subsequent step climbs or during descent and approach, OPS uses current groundspeed above 50 kt and remaining distance from vAMSYS, then direct distance from VATSIM or IVAO. The nominal speeds in `src/AircraftSpeeds.php` apply inside 100 NM and are capped at current groundspeed. Inside 5 NM the calculation uses actual groundspeed. No speed history is stored. Missing data or an unknown ICAO type leaves only provider or schedule estimates. SayIntentions airspeed alone cannot supply a forecast. OPS adds `TAXI_IN_MIN` to estimated landing time to predict gate arrival.

**Flight Watch** lists flights with a tight connection or a projected delay of at least 15 minutes. It compares ETD with STD before departure and ETA with STA after off-block until landing. A flight with both alerts appears once. These indicators use the existing board data and never send a TELEX. Pilot-reported delays remain in **Open delays**.

**Flights** filters the whole board by scheduled or airborne flights and by arrivals with tight connections. **FLT INFO** lists onward options. **Open delays** opens the shared ACARS queue. CONX combines vAMSYS live flights and current bookings with visible scheduled routes from the Operations API. FLT INFO labels unbooked services as Timetable. The worker checks operating days and validity at departure in UTC, including connections after midnight. Booked departures take precedence. Routes are cached for six hours per arrival airport. Each run loads at most one route page, one origin lookup and two destination lookups for the timetable. Results can be partial while data loads or a feed is unavailable. Admins can disable replies in **Pilot requests**. Replies are never queued for later delivery.

### Book the next flight by TELEX

In Orwell, allow `identity:basic`, `pilot:read`, `flights:read` and `flights:write` on the existing Pilot API client. Keep its exact `OPS_REDIRECT_URI`, set `VAMSYS_PILOT_SCOPE="identity:basic pilot:read"` for OPS, and enable PHP Sodium. NEXT needs a live feed and the matching Hoppie logon. Use `VATSIM_ENABLED=1` with `HOPPIE_LOGON_VATSIM` or `IVAO_ENABLED=1` with `HOPPIE_LOGON_IVAO`. [vAMSYS API setup](https://vamsys.co.uk/docs/orwell/api)

In OPS **Settings → Pilot requests**, an admin selects **Check vAMSYS booking access** and authorizes the check with their dispatcher account. When vAMSYS returns the required scopes, the admin has ten minutes to enable **NEXT _ICAO_** for a new activation. The check saves only the client verification. Verify again after changing the Pilot client or callback URL, or after clearing the application cache. An already-enabled NEXT command resumes once the client is verified.

**Sign in with vAMSYS** requests the scopes configured in `VAMSYS_PILOT_SCOPE`. Keep the base list to let pilots grant booking access separately at `/vamsys`. Add both `flights:read` and `flights:write` to let dispatchers authorize NEXT during OPS sign-in once NEXT is enabled. OPS logout ends the dispatcher session and leaves the saved NEXT grant available to the worker. OPS creates the private encryption key at `db/vamsys.key` on first connection. Preserve `db/` across deployments. Pilots reconnect if the key is lost or the Pilot Client ID changes.

Send `NEXT EDDM` during a confirmed airborne vAMSYS flight. Include the four-letter ICAO code of the destination. If asked to connect, follow the TELEX link to allow access in vAMSYS and send the command again. OPS remembers your consent and can make one booking per active leg. A matched Hoppie request can book automatically. Use **Disconnect** on the connection page to stop future bookings. An OPS session that shares the connection then needs a new sign-in. Disabling **NEXT _ICAO_** stops bookings for everyone and pauses new connections.

OPS uses the current destination, the same aircraft and Hoppie network, and a departure time 45 minutes after estimated gate arrival. It selects the compatible company route closest to that time and uses the callsign assigned by vAMSYS. If two routes are equally close, book in vAMSYS. Generate a missing OFP in vAMSYS and submit the ATC flight plan to your network. If OPS asks you to check vAMSYS after a timeout, look for the booking before creating one manually.

Open `/vamsys` in the browser you connected with to see your upcoming NEXT booking. The card shows the callsign, route, aircraft, type, estimated departure in UTC and network. **Open VAMSYS booking** opens the selected booking in Phoenix. During preflight for the next leg, generate a SimBrief OFP if needed and use the VATSIM or IVAO filing form to submit your flight plan. You can also cancel the booking in Phoenix.

NEXT booking records and their TELEX history expire after 24 hours. OPS keeps encrypted consent until you disconnect, vAMSYS rejects the refresh token, or the refresh token reaches its documented 30-day lifetime. A newly issued refresh token starts a new validity period. [Data retention](docs/database-upgrades.md#live-data-retention) · [vAMSYS token lifetimes](https://vamsys.co.uk/docs/orwell/api)

### Admin settings availability

OPS shows a tooltip on controls whose prerequisites are missing. TELEX requires at least one configured Hoppie logon. VATSIM and IVAO list requests require their respective live feeds. STANDINFO, stand updates and SLOTINFO require both the VATSIM feed and `HOPPIE_LOGON_VATSIM`. `VIFF_API_KEY` is optional for SLOTINFO. OPS keeps existing preferences when a provider is disabled in `.env`. NEXT stays off until an admin enables it.

### Incoming message limits

Hoppie does not authenticate sender callsigns. Verify sensitive requests independently. Free text and delay reports share one allowance. Commands and other automatic traffic use a separate allowance. The limits below apply independently to each group across all stations and networks, measured at poll time.

| Rolling window | Per callsign | All callsigns |
|---|---:|---:|
| 1 minute | 15 | 200 |
| 10 minutes | 40 | 800 |
| 1 hour | 100 | 3,000 |

Pilots can request different information in one batch. Repeated commands from the same callsign count toward the limits and have these cooldowns.

| Minimum interval | Commands |
|---|---|
| 60 seconds shared | `LOGON`, `LOGIN`, `START` |
| 60 seconds per airport | `METAR` |
| 60 seconds per identical report | `DLY`. Changes to minutes or reason are accepted immediately. |
| 60 seconds each | `STANDINFO`, `TEST` |
| 120 seconds each | Other commands, including `HELP`, `CONX`, `NEXT`, `DEPINFO`, `ARRINFO` and flight lists |

Free text has no cooldown. OPS discards excess messages and repeated enabled commands before storage. Flights and ACARS show a warning for one hour after the last incoming limit drop. Ask pilots to resend missing reports. Routine command cooldowns do not trigger this warning. The worker logs one summary per affected run without callsigns or message content.

Automatic pilot replies and retries share a separate limit of 16 packets per callsign and 160 overall per UTC minute. OPS skips new replies over budget. Queued replies keep their original expiry. Manual dispatcher messages are unaffected.

### Delay reports and turnarounds

Send `DLY 20 WX` by TELEX to report 20 minutes of delay due to weather. Use 1–999 minutes and an optional short reason. In **ACARS**, select **Type → Open delays**. **Claim** takes responsibility, **Release** hands the report back and **Resolve** closes it. Admins can release another dispatcher's report. Reading or closing a report does not contact the aircraft. The original TELEX remains in the log and can be answered separately. Delay reports do not change the schedule or add minutes to the ETA.

OPS acknowledges delay reports by default when the callsign is reachable. Admins can disable **DLY** in **Pilot requests**. Previously saved choices are preserved. This confirms receipt only. OPS never queues a delay receipt for later delivery.

Automatic TELEX targets a reachable callsign on its Hoppie subnetwork. When the worker observes a landing, it expires pending automatic messages for that callsign and pauses automatic delivery, even if the callsign is still online. A new incoming TELEX such as `LOGON` or `START` reopens the link. The hold expires 24 hours after landing. Sending still requires a reachable callsign. OPS can only detect a PDC if the station actually receives it. When requesting clearance from ATC, send a separate company TELEX to resume automatic messages. Manual dispatch remains available subject to normal Hoppie checks. Landing detection depends on available flight telemetry.

### Pegasus tracking reminder

**Send Pegasus tracking reminder** is on by default when the vAMSYS Operations API is configured. It respects the fleet filter. Disable it in **Automatic TELEX** to opt out. OPS requires fresh vAMSYS data, a unique booking within two hours of scheduled departure, a matching VATSIM or IVAO flight plan and an online Hoppie callsign on that network.

OPS waits two minutes to let the pilot start tracking. Starting Pegasus cancels the reminder. OPS attempts one SYSINFO per ATC connection and waits at least another minute before automatic DEPINFO. Movement ends eligibility, even if the aircraft stops again. Reminders are never queued. Clearing the cache removes the reminder history.

### Arrival stand updates

For airborne company flights within 150 NM of a supported VATSIM destination, **FLT INFO** shows the arrival stand and its [UKCP source](https://github.com/VATSIM-UK/uk-controller-api/blob/HEAD/docs/openapi.yaml) when available. `AUTO` is a system assignment, `USER` a user assignment, and `RESERVATION` and `VAA` identify the other allocators. The worker shares one assignment list across all flights and pilot requests in a run. Opening the dashboard does not contact UKCP.

To receive changes, an admin must enable **Send stand updates after ARRINFO** under automatic TELEX (off by default). UKCP is currently the only provider. Keep automatic Arrival Info enabled. After a successful automatic ARRINFO with a matching VATSIM track, the worker reports a late assignment or a changed stand. Two successful lookups at least 30 seconds apart must show no assignment before OPS reports its disappearance. A provider outage does not count. Source-only changes are silent. No updates are sent within 4 NM or after landing. A change of flight, destination or network session ends tracking for that combination. Clearing the cache also clears watches, which expire after six hours without changes. Use `STANDINFO` for a fresh check.

In **Pilot requests**, the VATSIM and IVAO controls require their respective feeds to be enabled in `.env`. An enabled feed makes its command available by default. A choice saved in OPS is retained when the feed is turned off and on again. `FRIENDS` includes VATSIM and IVAO data only when their feed and command are enabled.

## Website widgets

<img src="docs/images/website-widgets.png" alt="Example Air live flights and events widgets at mobile width with fictional data" width="390">

*Live flights and events widgets at mobile width with example airline styling.*

Enable each widget in the OPS installation’s `.env`. Both are disabled in the example configuration. The enabled data is public. In the examples, replace `ops.example.com` with your OPS hostname.

| Widget | Enable with | JSON endpoint |
| --- | --- | --- |
| Company flights | `OPS_PUBLIC_FLIGHTS=1` | `/api.php?resource=flights` |
| Events | `OPS_PUBLIC_EVENTS=1` | `/api.php?resource=events` |

```html
<div id="va-ops-flights"></div>
<script src="https://ops.example.com/widgets/flights.js" defer></script>

<div id="va-ops-events"></div>
<script src="https://ops.example.com/widgets/events.js" defer></script>
```

The flight widget fetches data on load, every 60 seconds while visible, and when its tab becomes visible again. It uses the same gate times as the Flights list. The widget shows delays exceeding 15 minutes when a vAMSYS scheduled time is available. Callsigns link to VATSIM Radar or IVAO WebEye for live network flights, with vAMSYS as a fallback. Airports link to VATSIM Radar.

Events list visible upcoming and ongoing vAMSYS activities and link to Phoenix. Cron refreshes `db/events.json` at most every 15 minutes. A failed refresh keeps the last successful list. Website requests read the local snapshots.

Use your site’s stylesheet. These examples can be used independently and keep the main columns visible on mobile.

### Flights CSS

```css
.va-ops-flights-results { overflow-x: auto; }
.va-ops-flights-table { width: 100%; border-collapse: collapse; }
.va-ops-flights-table th, .va-ops-flights-table td { padding: .4em .5em; text-align: start; }
.va-ops-flight-route { white-space: nowrap; }
.va-ops-flight-time { white-space: nowrap; }
.va-ops-flight-delay { color: var(--widget-delay-color, #b45b00); }

@media (max-width: 600px) {
    .va-ops-flight-time, .va-ops-flight-phase { display: none; }
    .va-ops-flights-table thead .va-ops-flight-aircraft span { display: none; }
    .va-ops-flights-table thead .va-ops-flight-aircraft::after { content: "A/C"; }
}
```

### Events CSS

Start and End take up only the space needed for their contents. The event name uses the remaining width. On mobile, the table shows the name and start date.

```css
#va-ops-events { overflow-x: auto; }
.va-ops-events-table { width: 100%; table-layout: auto; border-collapse: collapse; }
.va-ops-events-table th, .va-ops-events-table td {
    box-sizing: border-box;
    padding: .4em .5em;
    text-align: start;
    vertical-align: top;
}
.va-ops-event-title { overflow-wrap: anywhere; }
.va-ops-event-type { display: block; font-weight: normal; }
.va-ops-event-start, .va-ops-event-end { width: 1%; white-space: nowrap; }

@media (max-width: 600px) {
    .va-ops-event-end, .va-ops-event-clock { display: none; }
}
```

If your website uses a Content Security Policy, allow the OPS origin in its `script-src` and `connect-src`. Custom clients can read the JSON directly. The public API accepts GET and HEAD and serves only the enabled local snapshots. It does not expose pilot account details or TELEX and makes no upstream requests. HTTP 404 indicates an unknown or disabled feed, and HTTP 503 indicates unavailable data. For high-traffic sites, cache the API at the reverse proxy or CDN and apply a request limit to `/api.php` before traffic reaches PHP.

## Deploy an update

OPS admins see a notice when the scheduled worker finds a newer GitHub release. **Later** and **×** hide that release for 24 hours for the current admin. **Update manually** opens the release page.

**Upgrading to v1.0.3** requires explicit values for every required setting. Compare your existing `.env` with [.env.example](.env.example), keep your valid custom values and fill in missing or blank required entries. Set `TAXI_OUT_MIN` and `TAXI_IN_MIN` to whole minutes from 0 to 30 and `CONX_MIN_TRANSFER_MIN` to a whole number from 1 to 180.

1. Create `.maintenance` on the server and back up `db/settings.sqlite3`, `db/acars.sqlite3` and `db/worker.sqlite3`. Use a consistent [SQLite backup](https://www.sqlite.org/backup.html), or let in-flight requests and worker runs finish before copying the files.
2. Download `va-ops.zip` from [GitHub Releases](https://github.com/malanquerido/va-ops/releases) or run `git archive --format=zip --output=../va-ops.zip HEAD`. Upload over the existing installation. Preserve `.env`, `db/`, `sessions/` and the server’s ACME challenge directory. Keep private runtime files outside the `httpdocs/` document root, and disable deletion of destination files absent from the archive.
3. Deploy the supplied `.maintenance` marker and leave `MAINTENANCE=0`. The next cron run backs up affected SQLite files, applies pending migrations from `migrations/`, performs smoke checks and removes the marker on success. If it stays in place, check cron output. After it clears, verify OPS sign-in.

Set `MAINTENANCE=1` to deliberately pause OPS, cron and deployment checks.

See [SQLite upgrades and recovery](docs/database-upgrades.md) for version checks, manual backups, migration failures and restore instructions. Use `php cli.php migrate:check` to rehearse without changing live databases. Keep `db/backups/` private and monitor disk usage. OPS rotates migration, manual and pre-restore backups separately. Review [backup retention](docs/database-upgrades.md#backup-retention) and remove obsolete unmarked copies manually.

Maintainers publish releases through **Actions → Publish Release**. The workflow verifies the tagged archive, attaches `va-ops.zip` and uses the matching changelog section as release notes. See [Contributing](CONTRIBUTING.md#releases) for versioning and tagging.

OPS uses each local stylesheet and script’s modification time as its URL version. Deploy changed files with updated timestamps so browsers refresh them even within the same release. The footer, other assets and the fallback for unavailable timestamps use the shipped `VERSION` file. For widgets embedded on another site, update the script URL with the release version, for example `/widgets/events.js?v=v1.0.0`, to refresh a previously cached script.

## Configuration reference

`.env.example` provides suggested values. Put every required value in `.env` or supply it through the process environment. A missing, empty or invalid required value fails validation. Use `0` for a disabled switch. Unused credentials, optional links and station overrides may be left blank or omitted.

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
| `VAMSYS_PILOT_SCOPE` | Yes | `"identity:basic pilot:read"` | Space-separated [scopes requested at OPS sign-in](#vamsys-oauth-scopes). Include both booking scopes to authorize NEXT at the same time. |
| `ARRIVAL_MIN_ALTITUDE_FT` | Yes | `10000` | Initially trigger Arrival Info above this altitude in feet (0–60,000). |
| `ARRIVAL_MAX_DISTANCE_NM` | Yes | `150` | Initially trigger Arrival Info below this remaining distance in nautical miles (1–2,000). |
| `TAXI_OUT_MIN` | Yes | `10` | Whole minutes from gate departure to take-off (0–30). |
| `TAXI_IN_MIN` | Yes | `8` | Whole minutes from landing to gate arrival (0–30). |
| `CONX_MIN_TRANSFER_MIN` | Yes | `45` | Flag shorter connections as tight (1–180 minutes). |

### vAMSYS OAuth scopes

The OAuth client in Orwell defines which scopes vAMSYS may grant. `.env` specifies the scopes OPS requests for Operations API access and OPS sign-in. The NEXT connection at `/vamsys` requests its required booking scopes on the same Pilot client. vAMSYS applies the pilot's authorization and the client permissions to the issued token.

| API client | Scope | Used by OPS |
| --- | --- | --- |
| Operations | `ops:read` | Read the airline pilot record for dispatcher access. Read the flight map, bookings, airports, routes, fleet and events for flight information, automatic TELEX, CONX, NEXT and the widgets. |
| Operations | `ops:flights:write` | Unused. NEXT creates the booking with the pilot's own grant. |
| Pilot | `identity:basic` | Authorize the base identity. vAMSYS requires it for Pilot OAuth. |
| Pilot | `pilot:read` | Read the airline pilot profile to identify the pilot during OPS sign-in and NEXT connection. |
| Pilot | `flights:read` | Read pilot booking data, including any linked SimBrief OFP for NEXT. |
| Pilot | `flights:write` | Create the follow-on booking for NEXT. |
| Pilot | `identity:networks` | Unused by OPS. This scope exposes the account's network IDs. NEXT uses the matched active flight and the pilot ID on its vAMSYS booking. |

OPS sign-in requires `ops:read`, `identity:basic` and `pilot:read`. NEXT additionally requires `flights:read` and `flights:write` in Orwell. The Admin verification confirms that vAMSYS granted both permissions at the time of the check. Each pilot authorizes NEXT for their own account, and vAMSYS enforces those permissions on subsequent API requests. [Orwell API setup](https://vamsys.co.uk/docs/orwell/api) · [Pilot API reference](https://vamsys.io/docs/pilot)

## Diagnostics and tests

| Command | Purpose |
| --- | --- |
| `php cli.php check` | Validate local configuration and initialize SQLite offline. |
| `php cli.php smoke` | Run regression tests and check configured live providers without sending TELEX or polling the inbox. |
| `php cli.php help` | List commands for manual TELEX and resolving uncertain Arrival Info deliveries. |

Run `php tests/regression.php` and `node --test tests/ops-actions.test.js` for offline regression coverage. GitHub Actions checks syntax and the example configuration on PHP 8.2 and 8.5. See the [contribution guide](CONTRIBUTING.md#static-analysis) for PHPStan and ESLint checks and the [security policy](SECURITY.md) for private reporting.

Cron reports `OUTAGE` when a feed fails, `OUTAGE ONGOING` at most hourly during continued failures, and `RECOVERED` when it returns. If the dashboard shows **Unknown**, check cron output and `LIVE_DATA_MAX_AGE_SECONDS`. The cache database and events snapshot can be rebuilt. Preserve the settings, ACARS and worker databases when diagnosing an issue.

Hoppie HTTP 429 pauses both Hoppie routes for the worker and OPS. The pause honors `Retry-After` when supplied and otherwise increases on repeated throttling. Other flight feeds continue during the pause.

## License

ACARS & OPS is available for non-commercial use under its [license](LICENSE.md), which permits genuine virtual airline cost-sharing and requires the linked credit in the OPS footer. See the [contribution guide](CONTRIBUTING.md) to submit changes.
