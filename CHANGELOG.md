# Changelog

## v1.1.3 (Unreleased)

### Changed

- **Pilot briefing** — Keep compact departure weather, move the SimBrief OFP PDF into the SimBrief button with an optional desktop preview, and tighten flight detail spacing.
- **Navigation** — Place pilot navigation beside the airline branding where space permits; keep dispatcher navigation on its own row with greetings hidden when space is limited.
- **Dialogs** — Use consistent close icons and a lighter backdrop; dismiss dialogs by clicking outside, except during a pending submission.

## v1.1.2

### Before upgrading

- **Check ground stations.** OPS now requires 3–6 characters for every configured station. Set a valid `CALLSIGN_STATION_ROUTES` override if needed and run `php cli.php check`. [Configuration reference](https://github.com/malanquerido/va-ops/blob/v1.1.2/docs/configuration.md#environment-variables)

### New

- **Pilot briefing** — View the current ground booking until take-off, then the earliest onward booking, with departure ATIS, METAR, confirmed vIFF slot and clearance details, a direct SimBrief OFP PDF when available, and flight preparation links. The overview refreshes every minute while visible.

### Changed

- **OPS sign-in** — The home page offers separate entry points for dispatchers and pilots in a shared layout with consistent page widths.
- **Pilot navigation** — Sign out without withdrawing booking consent and switch back to OPS if authorized as staff.
- **Scheduled flights** — Current bookings remain eligible for display for four hours after STD in OPS, the public widget and the pilot overview.

### Fixed

- **TELEX formatting** — Standardize logon acknowledgements and wrap overlong lines without changing intentional line breaks or single-line formats.
- **Browser sessions** — Signing in on another device no longer replaces an existing valid vAMSYS connection.
- **Personal booking access** — Withdrawing next-flight booking access no longer signs the dispatcher out. Re-enabling requires explicit consent.

## v1.1.1

### Changed

- **Manual claims** — Prefill hours and minutes from claimed times when confirmed network observations are unavailable and link directly to the Orwell review.
- **Pilot messages** — Standalone logon acknowledgements distinguish already-online callsigns and include a `HELP` hint when enabled.
- **Network indicators** — Tooltips include each known network callsign for easier comparison.
- **Arrival information** — `ARRINFO` omits unavailable weather and times. Automatic stand updates and pilot requests use the same `STANDINFO` heading.
- **Pilot commands** — `NEXT` booking confirmations identify the ground station for the next flight.
- **Documentation** — Separate guides for pilots, dispatchers, automation and administrators. Website-only tutorials stay out of the installation ZIP.

### Fixed

- **Events widget** — Exclude pilot-created personal rosters from the public feed.
- **Incoming TELEX** — Empty or whitespace-only messages are ignored.

## v1.1.0

### Before upgrading

- **Back up and move runtime data.** Pause OPS and the worker with `MAINTENANCE=1`. Wait for active requests to finish, back up the installation and rename `db/` to `data/` before uploading the release. Keep the databases, key and backups together. [Upgrade procedure](https://github.com/malanquerido/va-ops/blob/v1.1.0/docs/database-upgrades.md#deploying-a-release)
- **Check PHP and configuration.** Enable Sodium for web and CLI PHP. Fill in missing or blank required values in `.env`, including both vAMSYS scope lists. Run `php cli.php check` with the new files in place. [Configuration reference](https://github.com/malanquerido/va-ops/blob/v1.1.0/docs/configuration.md)
- **Review vAMSYS permissions.** The example configuration requests PIREP review and `NEXT` access. Allow the corresponding scopes in Orwell or reduce the requested scopes for features you leave off. [Scope guide](https://github.com/malanquerido/va-ops/blob/v1.1.0/docs/quick-setup.md#vamsys-scopes-by-feature)
- **Sign in again.** OPS now encrypts stored vAMSYS tokens and uses new session cookies. Pilots with an older `NEXT` grant can reconnect at `/vamsys` to authorize the network ID check.

### New

- **PIREP review** — Find reports and manual claims by pilot, callsign, report ID or status. Review flight details and points, request a pilot reply, or accept or reject a report. Review comments include the dispatcher's vAMSYS username. Admins can restrict review access and are the only users who can approve their own reports.
- **Manual claims** — Award hours, minutes and points. OPS can prefill elapsed time from confirmed VATSIM or IVAO observations for 24 hours after landing.
- **`NEXT` by TELEX** — Send `NEXT EDDM` while airborne to book an onward leg with the same aircraft. OPS checks the pilot's VATSIM or IVAO ID for the leg and returns the new callsign. Open the booking from `/vamsys` to prepare the OFP and file the flight plan. Pilots can withdraw booking access there or in Personal settings.
- **Arrival information** — `ARRINFO` includes the transition level when the arrival ATIS provides it.

### Changed

- **Flight matching** — Confirmed flights stay together through brief feed outages and missing vAMSYS bookings. Flights and FLT INFO show when each network was last observed. Compatible SayIntentions tracks can appear with scheduled flights before Pegasus reports a position.
- **Hoppie delivery** — Manual TELEX and `ARRINFO` can continue after an in-flight ATC disconnect while the established address remains reachable and unclaimed. `NEXT` also requires a verified network ID for that leg.
- **Gate departure** — OPS uses the first Pegasus pushback or taxi-out report for AOBT and refines it with nearby confirmed VATSIM or IVAO movement.
- **Pilot messages** — A pending `DEPINFO` can include the logon acknowledgement. `SLOTINFO` refers to TOBT changes. `SYSINFO` explains how to correct malformed `METAR` and `DLY` requests or replace the literal ICAO placeholder.
- **Dispatch screens** — Open flight details from ACARS callsigns, load earlier TELEX messages in place and use the same sorting and paging controls across Flights and ACARS. Navigation shows unread messages and pending reviews.
- **Settings** — Notification preferences save immediately. Admins can see which connections or permissions a disabled option requires.

## v1.0.2

### Before upgrading

- **Taxi times** — Set both `TAXI_OUT_MIN` and `TAXI_IN_MIN` in `.env` to whole minutes from 0 to 30.
- **Deployment** — Back up your data and deploy the full release, including `migrations/`. Preserve `.env`, `data/` and `sessions/`.
- **SQLite** — The next cron run backs up affected databases and applies pending migrations. See [upgrades and recovery](docs/database-upgrades.md).
- **Sign-in** — Sign in again after upgrading if your session has no fixed expiry. Sessions now last at most seven days.

### New

- **Flight Watch** — Find tight connections and projected delays of 15 minutes or more.
- **Flight filters** — Show scheduled flights, airborne flights or tight connections.
- **Delay reports** — Dispatchers can claim, hand over and resolve `DLY` reports in ACARS.
- **Connections** — `CONX` and FLT INFO show booked and timetabled departures within three hours of gate arrival.
- **Short transfers** — Set `CONX_MIN_TRANSFER_MIN` to adjust the warning threshold, which defaults to 45 minutes.
- **Stand assignments** — Request `STANDINFO` at supported VATSIM airports or enable UKCP updates after `ARRINFO`.
- **Weather** — FLT INFO loads both airport METARs separately and marks cached reports up to 30 minutes old.
- **Shared cockpit** — Flights and FLT INFO show both pilots once the crew is confirmed.
- **Diversions** — See both destinations and get updated arrival advice and connections after confirmation.
- **Flight history** — Open FLT INFO from ACARS. Messages follow the flight even when a callsign changes or gets reused.
- **Pegasus reminders** — With vAMSYS, OPS waits two minutes before reminding a parked pilot to start tracking. Enabled by default.

### Changed

- **Flight matching** — A yellow question mark groups likely matches on one card while message histories stay separate.
- **Ground matching** — OPS can link flights at the stand, during pushback and while taxiing, including stops.
- **Airborne matching** — Three observations within 10 NM over two minutes can confirm a match. See [matching rules](docs/flight-matching.md).
- **SayIntentions** — Flights can match without a destination or matching registration. A confirmed ATC destination takes priority.
- **Scheduled flights** — FLT INFO shows pending Pegasus tracking. Unmatched bookings disappear two hours after off-block time.
- **Flight times** — Flights and widgets show gate times. Tap or hover over a time in OPS to see its source and calculation.
- **Arrival estimates** — `ARRINFO` uses landing time. Connections use gate arrival. In cruise, forecasts use groundspeed and aircraft type.
- **Delay indicators** — Flights and FLT INFO show deviations from five minutes. The public widget shows delays over 15 minutes.
- **FLT INFO** — Open the briefing immediately, retry failed loads and see time remaining to take-off or landing.
- **Mobile controls** — Sort by destination and use compact sorting and unread filters.
- **ACARS timestamps** — See the last refresh, message status changes and actual send and receive times.
- **Pilot requests** — `LOGON` and `START` share the `LOGON` switch and reply text.
- **TELEX routing** — OPS selects the delivery route automatically and replies on the incoming network.
- **Callsigns** — Flight Watch flags Hoppie conflicts. OPS can send a reminder and prioritizes sign-in replies.
- **After landing** — Pending automatic messages expire. Delivery waits for fresh contact or expiry of the 24-hour hold.
- **Arrival advice** — Queued `ARRINFO` refreshes weather and runway details. UKCP works without arrival ATIS.
- **IVAO** — Departure and arrival advice use controller ATIS.
- **vIFF** — Off-block targets disappear at pushback. The last assigned CTOT remains visible after take-off.
- **Traffic limits** — OPS limits sign-in attempts, API traffic, incoming Hoppie messages and automated replies.
- **Data retention** — OPS keeps delivery state for up to 48 hours, cron events for 30 days and messages for up to 365 days.

### Removed

- **`SLOTINFO`** — Removed the generic ATC reminder.

### Fixed

- **Taxi delays** — Estimates use the vIFF take-off slot or observed off-block time once the aircraft leaves the gate.
- **Flight status** — Flights, FLT INFO and the public feed use the same live data. Missing flight plans show a yellow question mark.
- **FLT INFO** — Refreshing the list keeps the selected flight open. Offline network controls are disabled.
- **Keyboard navigation** — TELEX opens with focus on the heading. Tab moves to Close.
- **Pilot requests** — OPS rejects ambiguous Hoppie addresses on the receiving network.
- **Message floods** — Commands have a separate allowance from free text and delay reports. Dispatchers see a warning when messages are dropped.
- **Hoppie polling** — A malformed message no longer discards valid messages that can be isolated safely.
- **Sign-in** — Repeated attempts from a few addresses leave capacity for other clients.
- **Backups** — A damaged manifest no longer blocks access to other backups.
- **Web access** — Apache blocks access to `tests/` if the project directory is served accidentally.
- **PHP 8.5** — Fixed warnings during landing detection and message linking with incomplete data.

## v1.0.1

### New

- **Update notices** — Admins can open the latest GitHub release or snooze the notice for 24 hours.
- **Stand matching** — OPS can match parked flights across networks even when callsigns differ.
- **Booking status** — OPS and the public widget show scheduled and arrived vAMSYS bookings.

### Changed

- **Navigation** — Flights, ACARS and Settings have separate pages with shared display preferences.
- **Sorting** — Sort flights by status, time, callsign, pilot or origin. Sort messages by time or callsign.
- **Scheduled flights** — OPS previews matching ground traffic and verifies it against live Pegasus positions.
- **Reconnects** — OPS can restore a confirmed match for the same booking and pilot within 24 hours.
- **Automatic TELEX** — OPS can use a reachable live callsign when the booked callsign is offline.
- **Flight plans** — OPS and the public widget hide standalone VATSIM and IVAO flights without a flight plan.

### Removed

- **Navigation** — Removed the external vAMSYS shortcut.

### Fixed

- **Desktop layout** — Flight details, badges and actions stay on one line, with booked aliases below.
- **ACARS** — Callsign details include matched aliases and use the message network to resolve duplicates.
- **Expired messages** — The log explains why automatic TELEX retries stopped.

## v1.0.0

First release of ACARS & OPS for virtual airlines using vAMSYS.

### New

- **OPS dashboard** — Monitor flights, network status, briefings, tracking links and radio feeds.
- **Hoppie TELEX** — Send messages on VATSIM and IVAO with templates, replies and searchable history.
- **Automatic messages** — Send `DEPINFO`, `ARRINFO` and vIFF `SLOTINFO`. Pilots can request weather and flight information.
- **Flight tracking** — Combine vAMSYS, VATSIM, IVAO and SayIntentions feeds.
- **Access** — Sign in with vAMSYS and manage dispatcher roles, preferences and aircraft eligibility.
- **Website widgets** — Embed live flights and upcoming events.
- **Self-hosting** — Deploy the tested ZIP with PHP, SQLite and a scheduled worker.
