# Automated Operations Guide

Understand which messages OPS initiates, which respond to pilot requests and when delivery is possible.

## Overview

| Function | System-initiated | Pilot request |
| --- | --- | --- |
| `LOGON` acknowledgement | No | `LOGON`, `START`, `LOGIN` |
| Pegasus tracking reminder | Yes | No |
| Departure briefing | Yes | `DEPINFO` |
| `SLOTINFO` | Yes | No |
| Arrival briefing | Yes | `ARRINFO` |
| Stand updates | Yes | `STANDINFO` |
| Callsign mismatch notice | Yes | No |
| Weather, company flight lists, onward connections | No | `METAR ICAO`, `VATSIM`, `IVAO`, `FRIENDS`, `CONX` |
| Delay acknowledgement, booking result, help and link check | No | `DLY`, `NEXT ICAO`, `HELP`, `TEST` |

The worker handles automatic notifications and pilot-command replies. Manual dispatcher messages are submitted immediately. See [Commands](pilot-guide.md#commands) and [Automatic TELEX settings](admin-guide.md#automatic-telex).

## Eligibility

Delivery depends on airline settings, optional integrations, sufficiently fresh provider data, confirmed flight identity, flight phase, recipient reachability and, if enabled, aircraft eligibility.

OPS distinguishes a booking, network session and Hoppie address. A provisional display link alone cannot authorize delivery. See [Flight identity](flight-matching.md) for precise routing, diversions, reconnects and shared cockpit rules.

## `LOGON`

An enabled `LOGON` acknowledgement is `LOGON OK.` and can appear in a pending `DEPINFO` rather than a separate message. Standalone acknowledgements use `LINK ACTIVE.` if Hoppie presence was already confirmed when OPS received the request, and include a `HELP` hint when that command is enabled. The pilot initiates contact using company TELEX; see [First contact](pilot-guide.md#first-contact).

## Pegasus reminder

OPS looks for fresh vAMSYS data, a unique booking within two hours of scheduled departure, a matching live VATSIM or IVAO flight plan and Hoppie presence on the matching route.

OPS allows two minutes to start tracking. Starting Pegasus or moving cancels eligibility. OPS attempts one reminder per ATC connection and waits at least another minute before automatic `DEPINFO`.

Reminders are never queued. Clearing the cache removes reminder history.

## `DEPINFO`

Automatic departure information is intended for eligible aircraft at the departure stand. OPS expires automatic `DEPINFO` when pushback or movement begins. Pilots can also request the briefing using `DEPINFO`.

## `SLOTINFO`

OPS sends slot updates when relevant values change and can continue doing so during taxi. Requires the VATSIM feed, VATSIM Hoppie route and supported departure data. See [vIFF API documentation](https://github.com/rpuig2001/CDM/wiki/vIFF-API-Documentation).

## `ARRINFO`

OPS can send an arrival briefing near the destination according to the configured altitude and distance thresholds. Pilots can also request it. `ARRINFO` can include a UKCP stand where available; assignments are advisory. Weather, STA and ETA are omitted individually when unavailable. The cockpit ETA is estimated landing time (ELDT), not estimated gate arrival time. See [Flight times and forecasts](technical-documentation.md#flight-times-and-forecasts).

## Stand updates

If enabled, a successful automatic `ARRINFO` for a matched VATSIM flight can start a UKCP stand watch. OPS reports a late or changed assignment using the same `STANDINFO` heading as pilot-requested stand information. Removal requires two successful lookups at least 30 seconds apart.

Provider outages and source-only changes leave the watch in place. OPS stops updates within 4 NM or after landing. A change of flight, destination or network session ends the watch. Watches expire after six hours without changes and are removed when the cache is cleared.

## Callsign mismatch

If enabled, OPS can send `SYSINFO` when an old callsign is in use by another flight. The notice does not authorize delivery of the original flight's messages to a different flight.

## Pilot requests

OPS responds to enabled commands when their prerequisites are met. An ordinary free-text message goes to dispatch. A flight-specific request with an ambiguous recipient, blocked leg or stale alias can receive CHECK ACTIVE FLIGHT. See [Commands](pilot-guide.md#commands) and [Using a confirmed match](flight-matching.md#using-a-confirmed-match).

## Turnaround

An observed landing expires pending automatic messages and pauses automatic delivery for that callsign. A new company TELEX or a PDC delivered to the station clears the hold. It also expires after 24 hours. Normal Hoppie reachability still applies. Pilots should establish fresh company contact for the next departure.

## Delivery limits

Automatic messages may be skipped, delayed or expire if delivery prerequisites are not met. Automated replies and retries share a separate budget. Manual dispatcher messages are unaffected by that budget. If an acknowledgement is missing, do not assume the message was never submitted. See [Incoming message limits](technical-documentation.md#incoming-message-limits).

## Troubleshooting

Check enabled features, configured providers, fleet eligibility, flight identity, reachability, flight phase and renewed contact after landing. Review the message history and worker diagnostics. For configuration see the [Administrator Guide](admin-guide.md).
