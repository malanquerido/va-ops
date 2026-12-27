# Changelog

## v1.0.2 (Unreleased)

### New

- Pegasus tracking reminders before pushback are enabled by default with vAMSYS. OPS checks the scheduled booking and waits two minutes before sending SYSINFO.
- Flights shows one card with a yellow question mark while a unique match awaits another position update. Message histories stay separate until confirmation.
- Filter the Flights dashboard by scheduled flights, airborne flights or tight connections. Flight Watch highlights tight connections and projected delays of at least 15 minutes. Flights and FLT INFO show flights running at least five minutes early or late. The public widget shows delays over 15 minutes.
- Track `DLY` reports in a shared ACARS queue. Dispatchers can take ownership, hand reports over and mark them resolved. Automatic acknowledgements are enabled by default and respect existing opt-outs.
- Request onward flights with `CONX` or review them in FLT INFO. OPS checks bookings and the vAMSYS timetable for the three hours after estimated gate arrival, including departures after midnight. Set `CONX_MIN_TRANSFER_MIN` to flag short transfers (default 45 minutes).
- Request an assigned stand with `STANDINFO` at supported VATSIM airports. FLT INFO and replies show the UKCP assignment source when available. Operators can enable notifications for assignments, changes and withdrawals after Arrival Info.
- View origin and destination METARs in FLT INFO while the rest of the briefing remains available. If a refresh fails, OPS marks the cached report and keeps it for up to 30 minutes.
- See both pilots of a confirmed shared cockpit and the original and diverted destinations in Flights and FLT INFO. OPS recalculates arrival advice and connections once a diversion is confirmed.
- Open FLT INFO from matched ACARS messages. Conversations follow the confirmed flight through callsign changes and stay separate when another flight reuses the callsign.
- Flights and the public widget show gate times. FLT INFO lists gate and runway events in order. Hover or tap an OPS time for its source and calculation. OPS uses departure delays and current vIFF targets before cruise, then groundspeed and aircraft-specific speed profiles when available.
- **Upgrade:** Deploy the full release, including `httpdocs/`, `src/` and `migrations/` together. The next cron run backs up affected SQLite databases before applying upgrades in order. OPS rotates migration, manual and pre-restore backups separately. See [SQLite upgrades and recovery](docs/database-upgrades.md) for dry runs, manual backups and restoration.

### Changed

- LOGON and START share one switch and reply text in Pilot requests. Both use the LOGON settings.

- FLT INFO opens immediately with loading placeholders and an option to retry failed requests. The route panel shows flight status or minutes to take-off or landing when available.

- OPS limits sign-in attempts, public API traffic, incoming Hoppie messages and automated replies. Pilots can request different airports or update delay reports immediately. Repeated commands and excess incoming messages are discarded before storage.
- OPS requires a fresh sign-in after seven days. Existing sessions without a fixed deadline require sign-in after the upgrade.
- ARRINFO reports estimated landing time (ELDT) as cockpit ETA. OPS and connections use estimated gate arrival (EIBT). `TAXI_OUT_MIN` and `TAXI_IN_MIN` are required. Set each to 0–30 whole minutes.
- Stand matching allows 11.2 m for ATC and shared cockpits and 25 m for SayIntentions. OPS uses position changes to distinguish taxiing from wind at the stand.
- OPS can now link vAMSYS to VATSIM or IVAO during pushback and taxi before take-off, including stops. Matching flight details and two consecutive positions within 100 m during pushback or 250 m during taxi at least 60 seconds apart are required.
- New airborne matches require three observations within 10 NM over at least two minutes. OPS respects the booked ATC network and warns when confirmed flights repeatedly report positions more than 10 NM apart.
- SayIntentions can match without a destination or matching registration. Two destination reports can confirm a diversion when no concrete ATC destination is available. OPS retains the last confirmed ATC destination during a feed outage.
- Scheduled bookings use the regular FLT INFO layout and show when Pegasus tracking or completion is pending. Unmatched bookings disappear two hours after off-block time. Arrived bookings stay linked to their continuing network session.
- Sort flights by destination and use compact sorting and unread filters on mobile. Active flights use time only to order flights within the same status. ACARS shows its last refresh in UTC.
- ACARS identifies pending DEPINFO drafts, shows when pending or expired messages changed and orders conversations by actual send and receive times.
- Manual TELEX uses the `COMPANY MSG FROM` header and selects the delivery route automatically. Replies stay on the incoming network. Delivery stops if the route changes.
- OPS uses the reachable Hoppie callsign, flags conflicts in Flight Watch and can send a callsign reminder. Logon acknowledgements take priority over other automatic messages.
- After landing, OPS expires pending automatic TELEX and waits for fresh contact on the same Hoppie network. Landing holds expire after 24 hours.
- OPS refreshes runway and weather information before sending queued ARRINFO, checks UKCP even without arrival ATIS and uses IVAO controller ATIS for departure and arrival advice on IVAO.
- OPS retires off-block targets at pushback and keeps the last assigned CTOT visible after take-off for reference. It uses confirmed vIFF times for up to 15 minutes and clears inactive sessions after 30 minutes.
- OPS retains delivery state for up to 48 hours, cron events for 30 days and message history for up to 365 days.

### Removed

- Removed the generic ATC reminder from SLOTINFO.

### Fixed

- Opening TELEX focuses the heading. Press Tab to move to Close with a visible focus ring.
- During taxi, use the vIFF take-off slot or observed off-block time for delays and arrival estimates instead of the filed EOBT.
- A damaged backup manifest no longer prevents listing or restoring other backups.
- Block web access to `tests/` if the project directory is accidentally served.
- Reserve sign-in capacity for new clients when other addresses retry repeatedly.
- Command floods no longer consume the allowance for free text and delay reports. Flights and ACARS warn dispatchers when incoming limits cause message loss.
- Avoid PHP 8.5 warnings when processing landings or linking messages with incomplete flight data.
- Keep valid Hoppie messages when another message in the same poll is malformed and can be safely isolated.
- Flights, FLT INFO and the public feed use the same current flight data. Connected VATSIM and IVAO flights without a flight plan show a yellow question mark. Tap unlinked indicators to read their tooltips.
- FLT INFO follows the selected flight through list refreshes. Offline network controls are disabled and uncertain network status is marked separately.
- Pilot requests are checked against the selected Hoppie address on the receiving network. OPS rejects ambiguous matches.

## v1.0.1

### New

- OPS admins see an update notice for newer GitHub releases, with a manual update link and a 24-hour snooze.
- Match parked company flights across vAMSYS, VATSIM, IVAO and SayIntentions even when the callsigns differ.
- Show current vAMSYS bookings as **Scheduled** before live tracking and **Arrived** after a recorded arrival. TELEX stays visible and is disabled for scheduled flights and unreachable arrivals.

### Changed

- Automatic Hoppie TELEX uses a confirmed live callsign only when it is reachable and the booked callsign is offline.
- Restore a confirmed network match for the same booking and pilot within 24 hours. Each new booking needs a fresh match.
- Sort flights in OPS and the public widget by flight status and time. OPS also supports sorting by callsign, pilot and origin.
- Use arrow controls to sort flights and the message log. Messages can be sorted by time or callsign.
- Give **Flights** and **ACARS** separate pages, with shared settings for results per page and refresh rate.
- Open **Flights**, **ACARS** and **Settings** at `/flights`, `/acars` and `/settings`.
- Keep the Flights and ACARS page selectors visible and disable them when all results fit on one page.
- Include current **Scheduled** and **Arrived** bookings in the public flights widget.
- Hide VATSIM and IVAO flights without a filed flight plan in OPS and the public widget.
- Show matching ground traffic alongside scheduled vAMSYS bookings in OPS and the widget, then verify the link against live Pegasus positions.

### Removed

- Remove the external vAMSYS shortcut from the main navigation.

### Fixed

- Keep desktop flight details, network badges and actions on one line, with a second line for a different booked callsign.
- Show ACARS callsign details for matched booking aliases and resolve duplicate callsigns using the message network.
- Automatic TELEX is marked **Expired** when retries end or the message no longer applies to the flight. DEPINFO expires on leaving the gate or two hours after scheduled departure. The message log explains the reason.

## v1.0.0

The first release of ACARS & OPS, a self-hosted dispatch application for virtual airlines using vAMSYS.

### New

- **OPS dashboard** with active flights, network status, flight briefings, tracking links and access to VATSIM Listen or the SayIntentions Radio Scanner where available.
- **Hoppie TELEX** on VATSIM and IVAO, with a searchable message log, conversation history, dispatch templates and manual replies.
- **Automatic flight messages** including DEPINFO while parked, ARRINFO with arrival details, and vIFF SLOTINFO updates. Pilots can also request METAR, flight information and other ACARS commands.
- **Live flight tracking** from vAMSYS, VATSIM, IVAO and SayIntentions, with configurable callsign prefixes and optional network feeds.
- **vAMSYS sign-in** with separate dispatcher and administrator access, personal preferences and configurable aircraft eligibility.
- **Website widgets** for live airline flights and upcoming events, with styleable embeds.
- **Self-hosted deployment** using PHP, SQLite and a scheduled worker, with installation checks and a tested release ZIP.
