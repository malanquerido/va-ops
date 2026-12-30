# Changelog

## v1.1.0 (Unreleased)

### Before upgrading

- **Runtime data** — Move an existing `db/` directory to `data/` before deploying. Keep its databases, key, and backups together. [Upgrade procedure](docs/database-upgrades.md#deploying-a-release)
- **Required configuration** — Add missing settings and replace blank required values using [.env.example](.env.example). Run `php cli.php check` before deployment. [Configuration reference](docs/configuration.md#environment-variables)
- **NEXT configuration** — Allow `identity:networks`, `flights:read` and `flights:write` in `VAMSYS_PILOT_SCOPE` and Orwell. Renew existing NEXT grants to allow the network ID check. [NEXT setup](docs/quick-setup.md#vamsys-scopes-by-feature)
- **OPS sign-in** — Enable PHP Sodium to protect session tokens. [Deployment guide](docs/quick-setup.md#prepare-the-host)

### New

- **PIREPs** — Browse reports and point totals, accept or reject with a comment, and request a pilot reply. Observed flight times for confirmed network matches are available for 24 hours after landing. [Dispatcher guide](docs/ops-guide.md#review-pireps)
- **PIREP review controls** — Search reports and reserve self-approval for OPS admins.
- **Navigation** — See unread TELEX and pending PIREPs in the page controls. Swipe the single navigation row on mobile to reach Settings and Sign out, with the scrollbar hidden.
- **PIREP layout and settings** — Show linked pilot names, collapse filters on mobile, and let admins enable PIREPs or restrict review to admins.
- **NEXT by TELEX** — Book a follow-on flight with the same aircraft using the existing Pilot API client, then open it in vAMSYS. [Pilot guide](docs/ops-guide.md#book-the-next-flight-by-telex)

### Changed

- **Guides** — Follow the full setup and OAuth scope checklist, or find staff workflows, admin settings and cockpit commands in the User Guide. [Quick Setup Guide](docs/quick-setup.md) · [User Guide](docs/ops-guide.md)
- **Example configuration** — Request the vAMSYS scopes for PIREP review and NEXT by default in `.env.example`. [Scopes by feature](docs/quick-setup.md#vamsys-scopes-by-feature)
- **TELEX punctuation** — End built-in statements with a period when it fits on the same line.
- **ACARS logon** — Include the configured acknowledgement in waiting DEPINFO when both can be sent together.
- **ARRINFO** — Show the transition level from VATSIM or IVAO ATIS below the weather when available.
- **vAMSYS access** — Disable features when their required OAuth scopes are missing. [Scope reference](docs/configuration.md#vamsys-oauth-scopes)
- **Pilot requests** — Show commands in inline TELEX boxes with italic arguments for NEXT, METAR and DLY.
- **Command formats** — Reply with a SYSINFO hint for malformed METAR and DLY requests and for the literal `NEXT ICAO`. Treat other text beginning with `NEXT` as free text unless it matches `NEXT` followed by exactly four letters.
- **NEXT connection** — Open `/vamsys` to connect, see a TELEX example and go directly to booking in Phoenix.
- **Browser sessions** — Use `vaops_login` for OPS sign-in and `vaops_vamsys` for the pilot connection under `sessions/vamsys/`. Sign in or reconnect after upgrading from the old cookie names.
- **NEXT replies** — Name the command to resend after authorization and retain vAMSYS failure codes in the worker.
- **NEXT network identity** — Cross-check the pilot's VATSIM or IVAO ID once per leg and keep NEXT available after ATC logoff while the established Hoppie route remains valid.
- **NEXT cutoff** — Accept follow-on booking requests in flight until touchdown.
- **Flights and ACARS layout** — Keep network groups aligned, show Hoppie consistently and place the last update beside each dashboard heading.
- **Page navigation** — Label page selectors with the current page and total, and show previous and next arrows when there are multiple pages.
- **PIREP list** — Browse newest first, load older reports in place, and refresh the list when an opened report has changed status.
- **PIREP filters** — Filter by PIREP ID, callsign, pilot and status. Use the reset icon to clear filters and refresh unfiltered results older than 30 seconds.
- **PIREP points** — Show regular and bonus points together in the list.
- **PIREP columns** — Show the Filed date and Zulu time first, with Points before Status.
- **PIREP and claim review** — Use equally sized **Accept**, **Request pilot reply** and **Reject** buttons in the review overlay. Award time and points when accepting a manual claim.
- **PIREP comments** — Append the signed-in dispatcher's vAMSYS username to review comments.
- **PIREP cache** — Refresh list results every five minutes and use the last successful results for up to 30 minutes during an outage.
- **PIREP details** — Use the same loading animation as FLT INFO and consistent section headings in the overlay.
- **Flight details labels** — Use Pilot in FLT INFO and show the pilot first in PIREP details with the Origin, Dest. and Aircraft labels.
- **PIREP pilot search** — Find reports by pilot ID or name in the Pilot filter.
- **Dashboard controls** — Use the same sort controls on Flights and ACARS and a thin keyboard focus outline for sorting and flight views.
- **Gate departure** — Use the first Pegasus pushback or taxi-out report for AOBT and refine it with nearby confirmed VATSIM or IVAO movement.
- **TELEX history** — Load earlier messages into the open conversation.
- **FLT INFO tracker links** — Keep VATSIM and IVAO tracker links available while a flight match awaits another position update.
- **Network status** — Show when each online source was last observed in Flights and FLT INFO.
- **SayIntentions previews** — Group a compatible scheduled booking with its SayIntentions track while waiting for Pegasus position data, even when the tracker has no flight phase.
- **Flight continuity** — Keep confirmed flights grouped during feed outages and brief vAMSYS booking omissions. Wait for repeated reports of absence before showing an ATC connection as offline.
- **Hoppie continuity** — Keep manual TELEX and ARRINFO available on an established Hoppie address after an in-flight ATC disconnect while the address remains reachable and unclaimed.
- **ACARS callsigns** — Open current flight details from messages even when they have no saved association with the active flight.
- **ACARS status** — Show the message type beside the delivery status when its callsign links to FLT INFO.
- **Personal preferences** — Save notification checkboxes immediately and keep the save button beside the remaining fields.
- **SLOTINFO** — Refer pilots to TOBT changes in the slot update.
- **NEXT aircraft lookup** — Read the aircraft through its fleet so the booking and preview can use the supported vAMSYS endpoint.
- **NEXT permissions** — Enable configured NEXT by default and let pilots turn off their booking consent in Personal settings or on the connection page.
- **Personal settings** — Put the booking permission first as **Allow creation of vAMSYS bookings for me**.
- **Personal settings layout** — Match the size and alignment of booking access and notification checkboxes.
- **Settings layout** — Use the same checkbox row height in Personal and Admin settings.
- **Flights layout** — Stack networks and actions in narrower tables. Give the side-by-side actions the full width of mobile flight cards.
- **Network badges** — Show the active ATC network and group the badges consistently in Flights and FLT INFO.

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
- **Stand assignments** — Request `STANDINFO` at supported VATSIM airports or enable UKCP updates after ARRINFO.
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
- **Arrival estimates** — ARRINFO uses landing time. Connections use gate arrival. In cruise, forecasts use groundspeed and aircraft type.
- **Delay indicators** — Flights and FLT INFO show deviations from five minutes. The public widget shows delays over 15 minutes.
- **FLT INFO** — Open the briefing immediately, retry failed loads and see time remaining to take-off or landing.
- **Mobile controls** — Sort by destination and use compact sorting and unread filters.
- **ACARS timestamps** — See the last refresh, message status changes and actual send and receive times.
- **Pilot requests** — `LOGON` and `START` share the LOGON switch and reply text.
- **TELEX routing** — OPS selects the delivery route automatically and replies on the incoming network.
- **Callsigns** — Flight Watch flags Hoppie conflicts. OPS can send a reminder and prioritizes sign-in replies.
- **After landing** — Pending automatic messages expire. Delivery waits for fresh contact or expiry of the 24-hour hold.
- **Arrival advice** — Queued ARRINFO refreshes weather and runway details. UKCP works without arrival ATIS.
- **IVAO** — Departure and arrival advice use controller ATIS.
- **vIFF** — Off-block targets disappear at pushback. The last assigned CTOT remains visible after take-off.
- **Traffic limits** — OPS limits sign-in attempts, API traffic, incoming Hoppie messages and automated replies.
- **Data retention** — OPS keeps delivery state for up to 48 hours, cron events for 30 days and messages for up to 365 days.

### Removed

- **SLOTINFO** — Removed the generic ATC reminder.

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
- **Automatic messages** — Send DEPINFO, ARRINFO and vIFF SLOTINFO. Pilots can request weather and flight information.
- **Flight tracking** — Combine vAMSYS, VATSIM, IVAO and SayIntentions feeds.
- **Access** — Sign in with vAMSYS and manage dispatcher roles, preferences and aircraft eligibility.
- **Website widgets** — Embed live flights and upcoming events.
- **Self-hosting** — Deploy the tested ZIP with PHP, SQLite and a scheduled worker.
