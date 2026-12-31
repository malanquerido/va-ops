# Administrator Guide

Configure airline-wide features after installing ACARS & OPS. For first installation see the [Quick Setup Guide](quick-setup.md).

## Access

The server .env controls provider credentials, deployment settings and access lists. OPS Admin settings control airline-wide features, templates and aircraft eligibility. Personal settings and `/vamsys` control individual preferences and booking grants.

Select **Sign in to dispatch** on the OPS home page and use an approved administrator account. Dispatchers can monitor flights, communicate with crews and manage delays; PIREP review depends on settings and scopes. Pilot access to `/vamsys` does not grant staff access. See OPS_ADMINS and OPS_DISPATCHERS in the [Configuration Reference](configuration.md#environment-variables).

## Providers

Configure the desired providers using the [Quick Setup Guide](quick-setup.md#connect-flight-networks-and-telex) and [Configuration Reference](configuration.md#integrations). Optional integrations stay disabled when required configuration is absent. SayIntentions live tracking is supported; TELEX from the OPS web interface via SayIntentions is not yet available.

Provide pilots with their correct company ground station and Hoppie route. The default station is the callsign prefix followed by OPS (e.g. EXVOPS). Station overrides apply to sending and receiving. See [station routing and length limits](configuration.md#environment-variables).

## Settings

Open **Settings → Admin settings**. Changes apply to the entire airline. Disabled controls explain missing prerequisites. Configure provider credentials and API scopes on the server.

![OPS settings showing personal preferences, shared templates and admin controls](images/ops-settings.png)

## Pilot requests

Use **Pilot requests** to control commands and replies, such as `LOGON`, `DLY` or `STANDINFO`. Edit the logon acknowledgement and `DEPINFO` and `ARRINFO` remarks here; the latter apply to both automatic and requested briefings. `METAR` is available on configured TELEX routes.

Network list commands require their feeds. `FRIENDS` includes traffic from feeds whose individual `VATSIM` or `IVAO` commands are enabled. Stand and slot features require the VATSIM feed and VATSIM Hoppie route.

See [Commands](pilot-guide.md#commands).

## Templates

Use **Templates** to manage shared canned messages for staff using the TELEX composer. Pilot requests use their own replies.

## Automatic TELEX

**Enable automatic TELEX** controls system-initiated messages. Choose individual departure, slot, arrival and stand updates. The Pegasus tracking reminder starts enabled when the Operations API is configured. **Send stand updates after `ARRINFO`** is off by default and requires automatic Arrival Info and UKCP.

**Send callsign mismatch notice** controls the `SYSINFO` OPS can send when an old callsign is in use by another flight.

For triggers and delivery rules see the [Automated Operations Guide](automation-guide.md).

### Aircraft eligibility

Enable **Send automated TELEX only to selected vAMSYS aircraft** to restrict automatic messages by aircraft registration. Select **Activate** for eligible aircraft. An empty selection pauses automatic messages while the fleet filter is enabled.

Choose **Single-line** for aircraft requiring that format. Select **Refresh fleet** after fleet changes.

## PIREPs

- **Show PIREPs management** controls access to the page and is on by default.
- **Allow only admins to manage PIREPs** gives dispatchers view-only access.

Enable both Operations write scopes in Orwell and .env for staff to take review actions. See [Scopes by feature](quick-setup.md#vamsys-scopes-by-feature) and [PIREPs](dispatcher-guide.md#pireps).

## `NEXT`

**Book next flight** under Pilot requests requires Pilot API scopes and at least one pair of matching ATC feed and Hoppie route. `NEXT` starts enabled when prerequisites are met and no preference has been saved. Turning it off pauses bookings and new authorizations for everyone. Existing grants and saved preferences are retained.

See [Pilot API scopes](configuration.md#vamsys-oauth-scopes), [`NEXT` bookings](pilot-guide.md#next-bookings) and [`NEXT` diagnostics](technical-documentation.md#next-diagnostics).

## Widgets

Enable OPS_PUBLIC_FLIGHTS and/or OPS_PUBLIC_EVENTS for the corresponding public feed. Follow the [Website Widgets Guide](widgets.md) for embedding, published fields and presentation.

## Timing

Server settings control taxi-out and taxi-in assumptions, minimum connection times and automatic arrival thresholds. See the [Configuration Reference](configuration.md#environment-variables) and [Flight times and forecasts](technical-documentation.md#flight-times-and-forecasts).

## Maintenance

Keep the scheduled worker running as described in the Quick Setup Guide. Validate configuration with `php cli.php check` and use `php cli.php smoke` on a configured installation. Preserve runtime files when upgrading. Keep credentials and session data private.

See [Security and privacy](technical-documentation.md#security-and-privacy), [Hosting and deployment](deployment.md) and [SQLite upgrades and recovery](database-upgrades.md).

## Troubleshooting

Check the disabled control's explanation, provider configuration, API scopes and worker output. For automated message issues see [Automation troubleshooting](automation-guide.md#troubleshooting); for bookings see [`NEXT` diagnostics](technical-documentation.md#next-diagnostics).
