# Admin Guide

Sign in with an account on the `OPS_ADMINS` list and open **Settings → Admin settings**. Admin settings apply to the airline. For individual preferences and dispatch workflows, see the [User Guide](ops-guide.md). To grant staff access or configure provider credentials, start with the [Quick Setup Guide](quick-setup.md).

## Configure PIREP review

The Operations client can list PIREPs and open their details with `ops:read`. For review actions, allow `ops:flights:write` and `ops:moderation:write` on that client in Orwell and request both in `.env`. [Operations API reference](https://vamsys.io/docs/operations)

```dotenv
VAMSYS_SCOPE="ops:read ops:flights:write ops:moderation:write"
```

In **Settings → Admin settings → PIREPs**, **Show PIREPs management** is enabled by default. Turn on **Allow only admins to manage PIREPs** to give dispatchers view-only access. OPS admins can accept reports they filed. Dispatchers need another eligible reviewer to approve their own submissions. [Review workflow](ops-guide.md#review-pireps)

## Shared TELEX templates

Use **Templates** to manage the canned messages available in the TELEX composer. Pilot requests use their own remarks and responses.

## Pilot requests

Turn commands on or off under **Pilot requests**. Edit the logon acknowledgement and the DEPINFO and ARRINFO remarks there. DEPINFO and ARRINFO remarks apply to both pilot requests and automatic messages. METAR is always available on configured TELEX routes. Send `HELP` to see which commands are available to a pilot. [Using pilot commands](ops-guide.md#pilot-commands) · [Message limits](technical-documentation.md#incoming-message-limits)

OPS shows a tooltip on controls whose prerequisites are missing. TELEX requires at least one configured Hoppie logon. VATSIM and IVAO list requests require their respective live feeds. STANDINFO, stand updates and SLOTINFO require both the VATSIM feed and `HOPPIE_LOGON_VATSIM`. `VIFF_API_KEY` is optional for SLOTINFO. OPS keeps existing preferences when a provider is disabled in `.env`. See [Configure NEXT bookings](#configure-next-bookings) for NEXT prerequisites.

`FRIENDS` includes VATSIM or IVAO traffic only when that feed and its company flights command are both enabled.

## Configure NEXT bookings

Allow `identity:networks`, `flights:read` and `flights:write` on the same Pilot client in Orwell and request them at sign-in.

```dotenv
VAMSYS_PILOT_SCOPE="identity:basic identity:networks pilot:read flights:read flights:write"
```

NEXT also needs a matching live feed and Hoppie logon. Configure either `VATSIM_ENABLED=1` with `HOPPIE_LOGON_VATSIM` or `IVAO_ENABLED=1` with `HOPPIE_LOGON_IVAO`.

With these prerequisites in place, **Book next flight** (`NEXT ICAO`) is available under **Settings → Admin settings → Pilot requests**. It starts enabled when no preference has been saved. A saved Admin choice survives upgrades and configuration changes. Turning NEXT off pauses bookings and new connections for everyone. Existing grants are retained.

### Troubleshoot NEXT settings

- **Admin checkbox is disabled.** Open its tooltip to see the missing prerequisite. Check the effective settings and PHP extensions for both the web server and cron. Process environment values take precedence over `.env`.
- **Personal checkbox is missing.** The current Settings page shows it when OPS can identify the vAMSYS pilot and airline. If Settings has no personal booking control, check the installed build.
- **Personal checkbox is unchecked.** OPS has no complete NEXT grant for this pilot. Turn it on and approve the booking and network identity scopes. Pilots with an older grant can also select **Reconnect** on `/vamsys`. An earlier personal opt-out stays in effect across sign-ins. Turning NEXT off globally pauses new grants.
- **The pilot receives `PLS BOOK MANUALLY.`** Check the worker output around the request's UTC time. `vAMSYS NEXT preflight` identifies local checks such as the arrival forecast or aircraft eligibility. `vAMSYS NEXT booking` identifies a provider rejection and includes the vAMSYS error code when available.

See [booking access and preflight](ops-guide.md#book-the-next-flight-by-telex) and [data retention](database-upgrades.md#live-data-retention).

## Automatic TELEX

**Enable automatic TELEX** controls system-initiated messages. Use the individual options to choose which updates OPS sends. To restrict delivery by registration, enable **Send automated TELEX only to selected vAMSYS aircraft** and select **Activate** for eligible aircraft. An empty selection pauses automatic messages while the fleet filter is enabled. Choose **Single-line** for aircraft that need that TELEX format. Use **Refresh fleet** when the fleet changes. Existing selections still apply if a fleet refresh fails.

Automatic TELEX targets a reachable callsign on its Hoppie subnetwork. When the worker observes a landing, it expires pending automatic messages for that callsign and pauses automatic delivery, even if the callsign is still online. A new incoming TELEX such as `LOGON` or `START` reopens the link. The hold expires 24 hours after landing. Sending still requires a reachable callsign. OPS can only detect a PDC if the station actually receives it. When requesting clearance from ATC, send a separate company TELEX to resume automatic messages. Manual dispatch remains available subject to normal Hoppie checks. Landing detection depends on available flight telemetry.

## Pegasus tracking reminder

**Send Pegasus tracking reminder** is on by default when the vAMSYS Operations API is configured. It respects the fleet filter. Disable it in **Automatic TELEX** to opt out. OPS requires fresh vAMSYS data, a unique booking within two hours of scheduled departure, a matching VATSIM or IVAO flight plan and an online Hoppie callsign on that network.

OPS waits two minutes to let the pilot start tracking. Starting Pegasus cancels the reminder. OPS attempts one SYSINFO per ATC connection and waits at least another minute before automatic DEPINFO. Movement ends eligibility, even if the aircraft stops again. Reminders are never queued. Clearing the cache removes the reminder history.

## Arrival stand updates

To receive changes, an admin must enable **Send stand updates after ARRINFO** under automatic TELEX (off by default). UKCP is currently the only provider. Keep automatic Arrival Info enabled. After a successful automatic ARRINFO with a matching VATSIM track, the worker reports a late assignment or a changed stand. Two successful lookups at least 30 seconds apart must show no assignment before OPS reports its disappearance. A provider outage does not count. Source-only changes are silent. No updates are sent within 4 NM or after landing. A change of flight, destination or network session ends tracking for that combination. Clearing the cache also clears watches, which expire after six hours without changes. Use `STANDINFO` for a fresh check.
