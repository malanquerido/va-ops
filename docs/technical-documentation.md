# Technical Documentation

Reference for people installing, operating, or troubleshooting an ACARS & OPS deployment.

| Topic | What it covers |
| --- | --- |
| [Configuration reference](configuration.md) | Every `.env` variable, vAMSYS OAuth scopes, and integration credentials |
| [Hosting and deployment](deployment.md) | HTTPS, private files, network request limits, updates, and diagnostics |
| [SQLite upgrades, backups, and retention](database-upgrades.md) | Data directory, migration checks, backup rotation, and recovery |
| [Flight matching and callsign changes](flight-matching.md) | Provisional matches, feed outages, reconnections, and TELEX routing |
| [Public API and widgets](widgets.md) | Public endpoints, publishing controls, and website integration |

## Browser requirements

Use an up-to-date browser with JavaScript enabled. The minimum versions for the OPS dashboard and pilot briefing are:

| Browser | Minimum | Limiting feature |
| --- | --- | --- |
| Google Chrome | 112 | Form submission with a submitter |
| Microsoft Edge | 112 | Form submission with a submitter |
| Mozilla Firefox | 121 | CSS `:has()` selectors |
| Safari (macOS, iOS and iPadOS) | 16.4 | CSS media query range syntax and form submission with a submitter |

These are compatibility minimums based on the CSS and JavaScript features in use, not a guarantee of security updates or testing on every version. Older browsers may render incomplete layouts or fail to save settings correctly. Some cosmetic scrollbar properties require newer versions (Chrome/Edge 121 or Safari 18.2). Browser notifications additionally depend on the platform's permissions and notification support.

## Security and privacy

Serve only `httpdocs/` over HTTPS. Store `.env`, `data/`, and `sessions/` outside the document root. OPS checks the signed-in pilot's staff access and protects browser form submissions with session-specific tokens. OPS encrypts saved vAMSYS tokens using the private key in `data/vamsys.key`. Preserve the key when moving an installation. Keep Operations and Pilot API credentials private and grant the scopes that each enabled feature needs. [Hosting protections](deployment.md#protect-private-files) · [Session and OAuth reference](configuration.md#sign-in-and-token-storage)

Hoppie does not authenticate sender callsigns. Verify sensitive requests independently. For `NEXT` booking, OPS also verifies the pilot's VATSIM or IVAO ID on the current leg. The public API serves the enabled flight and event snapshots. It excludes TELEX, pilot account details, and PIREPs. [Flight matching](flight-matching.md) · [Public API](widgets.md#public-api)

## Incoming message limits

Free text and delay reports share one allowance. Commands and other automatic traffic use a separate allowance. The limits below apply independently to each group across all stations and networks, measured at poll time.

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

Free text has no cooldown. OPS discards excess messages and repeated valid commands before storage. Malformed commands use a separate cooldown for `SYSINFO` hints and remain in ACARS within the incoming limits. Flights and ACARS show a warning for one hour after the last incoming limit drop. Ask pilots to resend missing reports. Routine command cooldowns do not trigger this warning. The worker logs one summary per affected run without callsigns or message content.

Automatic pilot replies and retries share a separate limit of 16 packets per callsign and 160 overall per UTC minute. OPS skips new replies over budget. Queued replies keep their original expiry. Manual dispatcher messages are unaffected.

## Flight times and forecasts

**Gate times** on Flights and the public widget follow the flight. Flights and FLT INFO show deviations of at least five minutes early or late. Scheduled flights show STD and STA. Before pushback the list shows ETD and STA. From off-block through taxi-in it shows ATD and ETA, then ATD and ATA on blocks. Missing actual times stay blank. Hover or tap an OPS time for its meaning, source and calculation.

Untracked scheduled bookings remain eligible for the pilot overview until four hours after STD, provided they remain current in vAMSYS. The same deadline applies to unmatched scheduled bookings in Flights and the public widget. The pilot overview prioritizes the current tracked ground leg; it excludes departed bookings based on the recorded take-off or an unambiguous airborne/later Pegasus phase, using the existing booking-progress cache. The remaining earliest departure is shown regardless of whether its STD is past or future. Matched online flights remain visible in Flights and the public widget.

**FLT INFO** shows minutes to take-off (active CTOT, otherwise ETOT) or landing (ELDT) when opened. Early and late minutes compare estimated gate arrival with STA. The time panel keeps STD and STA and replaces estimates as events occur. The last assigned CTOT remains visible after take-off. A cancelled slot is removed.

For gate departure, OPS uses the first Pegasus pushback or taxi-out report. An earlier confirmed VATSIM or IVAO movement can refine AOBT if it occurred within three minutes of that report. For flights without Pegasus, a second position report confirms the first movement time. OPS rejects isolated jumps and runway-roll-only observations. If the only gate estimate falls at or after observed take-off, AOBT stays blank. Actual gate arrival time comes from vAMSYS.

**Forecasts** use TOBT, otherwise EOBT or STD. A later TSAT or CTOT minus `TAXI_OUT_MIN` can delay ETD. During taxi-out, a current CTOT takes priority over actual off-block time. Before cruise, OPS adjusts scheduled gate arrival by departure delay, comparing CTOT or observed take-off (ATOT) with STD plus taxi-out. During taxi-in OPS adds `TAXI_IN_MIN` to observed landing (ALDT). `ARRINFO` uses estimated landing (ELDT) for cockpit ETA. `CONX` uses estimated gate arrival (EIBT).

After three consecutive cruise observations, during subsequent step climbs or during descent and approach, OPS uses current groundspeed above 50 kt and remaining distance from vAMSYS, then direct distance from VATSIM or IVAO. Nominal aircraft-type speeds apply inside 100 NM and are capped at current groundspeed. Inside 5 NM the calculation uses actual groundspeed. No speed history is stored. Missing data or an unknown ICAO type leaves only provider or schedule estimates. SayIntentions airspeed alone cannot supply a forecast. OPS adds `TAXI_IN_MIN` to estimated landing time to predict gate arrival.

For onward options, OPS combines vAMSYS live flights and current bookings with visible scheduled routes from the Operations API. It checks operating days and validity in UTC, including connections after midnight. Booked departures take precedence. Routes are cached for six hours per arrival airport. Each worker run loads at most one route page, one origin lookup, and two destination lookups for the timetable. Results can be partial while data loads or a feed is unavailable. [Flight Watch](dispatcher-guide.md#flight-watch) · [Pilot commands](pilot-guide.md#commands)

## Cached views

For automatic TELEX timing and delivery conditions, see the [Automated Operations Guide](automation-guide.md).

**Booking references.** OPS and the pilot overview share cached airport and fleet references for 24 hours, aircraft references for one hour and empty results for five minutes. The worker keeps its existing request budget.

**Weather.** FLT INFO and the `METAR` TELEX command share a five-minute weather refresh interval per airport. If refresh fails, the last successful report is marked cached and can be shown for up to 30 minutes from retrieval.

**PIREPs.** The worker checks the review queue every five minutes. List results are shared for five minutes. **Clear filters** asks for a fresh result when the unfiltered cache is older than 30 seconds. Opening a report refreshes the list if its status changed. Review actions check the report live and refresh the list after submission. During an outage, OPS can serve the last successful results for up to 30 minutes and shows their fetch time. A manual claim can use matched take-off and landing observations for 24 hours after landing. The observed elapsed time includes any offline gap from a confirmed reconnect. Without confirmed observations, valid claimed departure and arrival timestamps provide the editable time suggestion.

## `NEXT` diagnostics

- **Admin checkbox disabled.** Check its tooltip, requested and authorized Pilot scopes, and the matching ATC feed and Hoppie route. Check the effective settings and PHP extensions for both the web server and cron. Process environment values take precedence over `.env`. [`NEXT` setup](quick-setup.md#vamsys-scopes-by-feature)
- **Personal checkbox missing or unchecked.** OPS needs to identify the vAMSYS pilot and airline to show the checkbox. An unchecked setting means the pilot has no complete active grant. Enable it and authorize the booking and network scopes, or select **Reconnect** at `/vamsys` to renew an older grant.
- **Pilot receives `PLS BOOK MANUALLY.`** Check the worker output around the UTC request time. `vAMSYS NEXT preflight` identifies local checks such as the arrival forecast or aircraft eligibility. `vAMSYS NEXT booking` identifies a provider rejection and includes the vAMSYS error code when available.
