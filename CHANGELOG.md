# Changelog

## v1.1.0 (Unreleased)

### New

- Show origin and destination METARs in FLT INFO without waiting for weather requests. Limit METAR requests to one per airport every five minutes across OPS and TELEX. Mark cached fallback reports and expire them after 30 minutes.
- Keep ACARS conversations and FLT INFO links with the confirmed flight across callsign changes, shared cockpits and diversions. Reusing the callsign starts a separate conversation for the next flight.
- Open FLT INFO from matched ACARS callsigns, show the last successful refresh in UTC and display when pending or expired messages changed.
- Allow five closely related aircraft pairs on SayIntentions while keeping the booked aircraft type.
- Show a provisional SayIntentions link for a compatible scheduled booking before the destination is available. Split the rows if the flight plan conflicts. Mark provisional network links with a yellow question mark and an explanatory tooltip.
- Keep the three newest marked pre-migration backup sets. Preserve manual backups and restore safety copies.
- Upgrade SQLite databases in order before worker startup. Back up affected files and support offline migration rehearsals, manual backups and guarded restoration through the CLI.
- Show both pilots of a confirmed shared cockpit and display diversions in Flights and FLT INFO.
- Use the reachable Hoppie alias for a confirmed flight. Flag conflicts in Flight Watch and support one neutral callsign notice.
- Include scheduled vAMSYS timetable departures in CONX and FLT INFO, including connections after midnight.
- Expand time abbreviations in FLT INFO, identify observed runway times and show the forecast source.
- Calculate landing times for supported ICAO types above 50 kt. Use ELDT for cockpit ETA and EIBT for onward connections.
- Review projected delays and tight connections together in Flight Watch.
- Request possible onward departures with CONX and review short transfer times in FLT INFO.
- Filter the Flights overview by scheduled, airborne or tight connections and jump to open delay reports.
- Track DLY reports in ACARS with the Open delays filter, ownership, handover and resolution. Acknowledge receipt by default when the aircraft is reachable. Saved opt-outs remain in effect.
- Send `STAND` on VATSIM to request the current UKCP arrival stand. OPS admins can toggle the command in Pilot requests.
- Show the UKCP stand and assignment source in FLT INFO and include the source in STAND replies when available.
- Optionally notify crews of first assignments, changes and withdrawals after automatic Arrival Info.

### Changed

- Refresh cached OPS stylesheets and scripts independently using their file modification times.
- Use monospaced FLT INFO data and uniform flight filter borders. Focus the briefing title when opening and follow the selected flight through list refreshes.
- Show a compact automatic route in the TELEX composer. Keep replies on their original network and stop delivery if the route changes.
- Limit post-landing holds to 24 hours, delivery state to 48 hours, cron events to 30 days and message history to 365 days.
- Apply individually confirmed vIFF times to forecasts for up to 15 minutes. Retire off-block targets at pushback and CTOT at takeoff. Expire inactive sessions after 30 minutes.
- Show delays beside flight times, shorten the forecast basis, show the Connecting flights heading above the empty result and rename Filed route to Route.
- Confirm exact parked matches within 10 metres on the selected ATC network. Recheck ambiguous and planless tracks. Allow late SayIntentions matches after two compatible observations.
- Recheck arrival advice and connections after a confirmed change of destination. Keep completed legs linked while the original network session and flight plan remain.
- Extend speed estimates to additional passenger, cargo, regional and historic aircraft. Accept B77F, MD1F and PA28 fleet codes.
- Rename the automatic stand update setting to “Send stand updates after Arrival Info” and retain its saved value.
- Estimate arrival from the departure delay until cruise stabilizes. Consider available vIFF TOBT, TSAT and CTOT before ATD and show the forecast basis in FLT INFO.
- Add Show unread and Reset filters on mobile ACARS. Group compact mobile sort controls and support sorting flights by destination. Time is used only to order flights with the same status.
- Display flight counts and filters in a responsive dashboard with highlighted alerts.
- Expire pending automatic TELEX after landing and wait for fresh aircraft contact on the same Hoppie network.
- Check UKCP for Arrival Info even when the destination has no arrival ATIS.
- Hide scheduled bookings more than two hours after their off-block time. Grounded flights already matched to a live network remain visible as preflight or their reported phase.
- Use standard button styling for FLT INFO radio and network links, with disabled offline network controls and a muted amber border for unknown network status.
- Keep the regular FLT INFO layout for scheduled bookings, with an empty progress bar and a note in Flight data.
- Left-align the Actions headings in Flights and ACARS and size the columns to fit their controls.
- Label the Pending DEPINFO preview as a draft in its tooltip.
- Show a dash for unsent drafts and sort conversations by actual send and receive times.
- Acknowledge ACARS logon commands before other automatic TELEX to the same callsign on that Hoppie network.
- Frame manual TELEX with COMPANY MSG FROM and scroll the entire composer without narrowing its 24-character text area.
- Rebuild pending ARRINFO at delivery so it uses current runway and weather data.
- Keep an open Arrived booking and its continuing network session together. Show when a booking is waiting for Pegasus tracking or completion.
- Use IVAO controller ATIS for arrival and departure runway advice on the IVAO Hoppie route.

### Removed

- Remove the generic ATC reminder from SLOTINFO.

### Fixed

- Use the same current flight data in Flights, FLT INFO and the public feed. Check pilot requests against the selected Hoppie address on the receiving network and reject ambiguous matches.

- Show connected VATSIM and IVAO flights without a flight plan as online with a yellow question mark in both Flights and FLT INFO. Tap unlinked indicators on touchscreens to read their tooltips.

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
