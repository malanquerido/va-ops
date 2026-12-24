# Changelog

## Unreleased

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
