# Changelog

## Unreleased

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
