# Changelog

## Unreleased

### New

- OPS admins see an update notice for newer GitHub releases, with a manual update link and a 24-hour snooze.
- Match parked company flights across vAMSYS, VATSIM, IVAO and SayIntentions even when the callsigns differ.
- Show current vAMSYS bookings as **Scheduled** before live tracking and **Arrived** after a recorded arrival. TELEX stays visible and is disabled for scheduled flights and unreachable arrivals.

### Changed

- Automatic Hoppie TELEX uses a confirmed live callsign only when it is reachable and the booked callsign is offline.
- Restore a confirmed network match for the same booking and pilot within 24 hours. Each new booking needs a fresh match.
- Sort flights in OPS and the public widget by flight status and time. OPS also supports sorting by callsign, pilot, origin and destination.
- Use arrow controls to sort active flights and the message log. Messages can be sorted by time or callsign.

### Fixed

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
