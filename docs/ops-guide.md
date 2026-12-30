# User Guide

## Overview

Dispatchers use **Flights** to follow company traffic and **ACARS** to talk to crews. Reviewers use **PIREPs** for pilot reports and manual claims. Pilots can use TELEX from the cockpit to request information, report delays and book an onward leg.

- [Flights](#flights)
- [ACARS](#acars)
- [PIREPs](#review-pireps)
- [Settings](#settings)
- [How pilots use ACARS and OPS](#how-pilots-use-acars-and-ops)
  - [Pilot commands](#pilot-commands)
  - [Book the next flight by TELEX](#book-the-next-flight-by-telex)

**If enabled** marks pages or features that depend on the airline's configuration. **Admin only** marks settings and actions reserved for OPS admins. Sign in with an approved vAMSYS account to use the staff pages. On mobile, swipe the navigation row to reach **Settings** and **Sign out**.

![OPS mobile navigation and the company flights page](images/ops-mobile-navigation.png)

## Flights

- **Filter the board.** Select an overview count to show scheduled or airborne flights, flights on **Flight Watch**, or flights with tight connections. **Open delays** goes to ACARS. Use the column headings on desktop or **Sort by** on mobile.
- **Open FLT INFO.** See the route, flight times, weather, network links and onward options. Hover or tap a time for its source and meaning. If the briefing fails to load, select **Retry**. Origin and destination weather load separately.
- **Read network indicators.** A check means online, a cross means offline and a grey question mark means status is unknown. A yellow question mark flags an uncertain match or incomplete live reports. The tooltip explains the status and shows the latest observation when available. Tap an unlinked indicator on a touchscreen. When VATSIM or IVAO is active, the board shows that ATC network. Standalone ATC connections appear once a flight plan is available. [Flight matching and feed outages](flight-matching.md#continuity-and-diversions)
- **Send TELEX.** Select **TELEX** for a reachable callsign to view its recent messages or contact the crew. Check the recipient and Hoppie route shown in the composer.

### Onward flights and OPS overview

**Flight Watch** flags tight connections and projected delays of at least 15 minutes. It compares estimated and scheduled departure before off-block, then estimated and scheduled arrival until landing. These alerts are visible to dispatch. Pilot-reported delays are tracked separately in **Open delays**.

**FLT INFO** shows booked onward flights and company services labelled **Timetable**. Results can be partial while data loads or a feed is unavailable. Pilots can request onward options with [CONX](#pilot-commands). [Flight time and forecast reference](technical-documentation.md#flight-times-and-forecasts)

## ACARS

**If enabled** · Requires a Hoppie connection configured by the airline.

![ACARS inbox with an open delay report, a departure message and a weather reply](images/ops-acars.png)

- **Find messages.** Search or use the filters and sort controls. On mobile, select **Show filters** or **Show unread**. On desktop, select the unread count to see incoming manual messages you have yet to mark as read. The count includes messages outside the current page and filters. Use **Clear filters** to return to the full inbox.
- **Open the flight.** Select a linked callsign to open **FLT INFO** while the flight is on the board. The TELEX overlay shows recent messages linked to the confirmed leg, including messages under earlier callsigns. Older or ambiguous messages remain in the ACARS archive. Select **Load more messages** in the overlay to see earlier entries.
- **Reply or resend.** Replies stay on the incoming Hoppie route. If a callsign appears on both routes, select the correct flight or reply to a received message. If the route changes while you draft, reopen the composer to review it before sending. Verify sensitive requests independently. [TELEX security](technical-documentation.md#security-and-privacy)
- **Handle delays.** Under **Type → Open delays**, use **Claim** to take responsibility, **Release** to hand a report back and **Resolve** to close it. **Admin only** · Release another dispatcher's report. Reading or closing a report leaves its original TELEX available for a separate reply. A delay report does not change the schedule or ETA.

When ACARS or Flights warns that incoming messages were dropped, ask the pilot to resend. [Message limits and cooldowns](technical-documentation.md#incoming-message-limits)

## Review PIREPs

**If enabled** · An admin can hide PIREPs or restrict review to admins. A dot on **PIREPs** indicates a report or claim awaiting staff review.

![PIREPs list showing filing times, points, report statuses and review actions](images/ops-pireps.png)

### Find and inspect a report

- Reports appear by filing time, newest first. Filter by callsign, PIREP ID, pilot name or ID, or status, then select **Search**. If several pilots match a name, select the pilot you want. Name search becomes available after OPS loads the pilot directory.
- On mobile, use **Show filters** or **Show pending**. Select **Clear filters** to go back to all reports. **Load more PIREPs** appends older results.
- Open **Details** for flight and block times, points, comments and the flight log. In **Points**, `120 +30` means 120 regular and 30 bonus points. Select a pilot's name to open their Orwell profile. Use Orwell to inspect individual scoring entries or adjust points on a filed report.

### Decide a report or manual claim

1. On a **Pending review** report, select **Review**. Choose **Accept**, **Request pilot reply** or **Reject**.
2. Enter a comment for every decision and confirm. OPS adds your vAMSYS username to the comment. **Request pilot reply** changes the status to **Awaiting pilot** and blocks new bookings until the pilot replies.
3. For a report marked **Manual**, review the evidence and proof links. To accept it, confirm the awarded hours, minutes and points. OPS can prefill elapsed time from confirmed network observations. Check it against the evidence, especially when the flight reconnected.

An admin can accept their own report or claim. Dispatchers need another eligible reviewer to approve a report they filed. If a pending report only shows **Details**, ask your admin to check the review permissions and API scopes. [Configure PIREP review](#configure-pirep-review)

If OPS reports that a comment posted but the decision failed, check the report in Orwell before trying again. Some reports require a landing selection in Orwell before they can be accepted. [Orwell PIREP guide](https://vamsys.co.uk/docs/orwell/pireps)

## Settings

### Personal settings

- **Show unread message count in the browser tab** controls the browser tab indicator. The **ACARS** navigation tab also shows unread TELEX.
- **Show system notifications for new messages** uses this device's permission and requires an open Flights or ACARS page. Use **Allow notifications on this device** if prompted. Set **Quiet hours** in the device's local time.
- **Results per page** and **App refresh rate** control list sizes and background updates. Use **Save preferences** for these fields and quiet hours. Notification checkboxes save when changed.
- **Allow creation of vAMSYS bookings for me** controls your personal booking grant when the option is available. [Manage your booking access](#manage-your-booking-access)

![OPS settings showing personal preferences, shared templates and admin controls](images/ops-settings.png)

### Airline settings

**Admin only** · Open **Settings → Admin settings**. Changes apply to the whole airline. Disabled controls show which prerequisites are missing. Configure provider credentials and API scopes on the server. [Quick Setup Guide](quick-setup.md)

#### Configure PIREP review

- **Show PIREPs management** controls access to the page and is on by default.
- **Allow only admins to manage PIREPs** gives dispatchers view-only access. Enable both Operations write scopes in Orwell and `.env` for staff to take review actions. [Scopes by feature](quick-setup.md#vamsys-scopes-by-feature)

#### Pilot requests and templates

- **Pilot requests** controls replies and commands such as `LOGON`, `DLY` or `STANDINFO`. Edit the logon acknowledgement and the DEPINFO and ARRINFO remarks here. The remarks apply to both automatic and requested briefings. `METAR` is available on configured TELEX routes.
- **Templates** are shared canned messages for staff using the TELEX composer. Pilot requests use their own replies.
- Network list commands require their feeds. `FRIENDS` includes the company traffic from feeds whose individual `VATSIM` or `IVAO` commands are enabled. Stand and slot features require the VATSIM feed and VATSIM Hoppie route. [Connect flight networks and TELEX](quick-setup.md#connect-flight-networks-and-telex)

#### Automatic TELEX

- **Enable automatic TELEX** controls system-initiated messages. Choose individual updates for departure, slots, arrival and stand changes. The Pegasus tracking reminder starts enabled when the Operations API is configured. **Send stand updates after ARRINFO** is off by default and requires automatic Arrival Info and UKCP.
- To restrict automatic messages by aircraft registration, enable **Send automated TELEX only to selected vAMSYS aircraft** and select **Activate** for eligible aircraft. An empty selection pauses automatic messages while the fleet filter is enabled. Choose **Single-line** for aircraft that need that format and **Refresh fleet** after fleet changes.
- **Send callsign mismatch notice** controls the SYSINFO OPS can send if an old callsign is in use by another flight. [Delivery rules](flight-matching.md) · [Automatic message timing](technical-documentation.md#automatic-telex-and-cached-views)

#### Configure NEXT bookings

**Book next flight** under **Pilot requests** requires the Pilot API scopes and at least one pair of matching ATC feed and Hoppie route. NEXT starts enabled when those prerequisites are met and no preference has been saved. Turning it off pauses bookings and new authorizations for everyone. Existing grants and saved preferences are retained. [Scopes by feature](quick-setup.md#vamsys-scopes-by-feature) · [NEXT diagnostics](technical-documentation.md#next-diagnostics)

## How pilots use ACARS and OPS

1. Connect the aircraft's ACARS client to Hoppie with your flight callsign. Send `LOGON` or `START` to your airline's ground station while at the departure stand.
2. Use `HELP` to see the commands enabled by your airline. Send free-text TELEX to reach dispatch.
3. After landing, send another company TELEX such as `LOGON` or `START` when you are ready to receive automatic messages for the next departure. If you request clearance from ATC, send a separate company TELEX to OPS.

### Pilot commands

| Send | What you get or report |
| --- | --- |
| `LOGON`, `START` or `LOGIN` | Establish contact with OPS. The acknowledgement can appear in a pending DEPINFO. |
| `HELP` | List commands available on your route. |
| `TEST` | Check your ACARS link. |
| `DEPINFO` | Request the departure briefing. |
| `ARRINFO` | Request the arrival briefing, including `TRL` when the arrival ATIS gives a clear transition level. |
| `METAR ICAO` | Request airport weather. Example `METAR EDDH`. |
| `STANDINFO` | Check the UKCP stand for your VATSIM flight-plan destination on the VATSIM Hoppie route. Try again closer to arrival if needed. Follow ATC instructions if the assignment changes. |
| `VATSIM` | List company traffic on VATSIM. |
| `IVAO` | List company traffic on IVAO. |
| `FRIENDS` | List company traffic across the enabled ATC networks. |
| `DLY m [reason]` | Report 1 to 999 whole minutes of delay, with an optional reason. Example `DLY 20 WX`. OPS acknowledges receipt when enabled and the callsign is reachable. |
| `CONX` | Request up to five company departures in the three hours after your estimated gate arrival. Send it while airborne. In `EXV305 EDDM 0015Z 25M!`, `25M` is the transfer time and `!` flags a tight connection. |
| `NEXT ICAO` | Book a company flight from your current destination while airborne. Example `NEXT EDDM`. |

Replace `ICAO` with the four-letter airport code. For enabled commands, OPS sends a SYSINFO hint for the literal placeholder or a malformed `METAR` or `DLY` request. `NEXT` is a command when followed by exactly four letters. Text such as `NEXT FLIGHT WILL BE DELAYED` goes to dispatch as a regular TELEX.

Depending on the airline's settings, OPS can also send DEPINFO at the stand, SLOTINFO when relevant slot values change, and ARRINFO near the destination. ARRINFO can include a UKCP stand when available. Assignments are advisory. [VATSIM UK stand guide](https://www.vatsim.uk/pilots/stand-guide)

### Book the next flight by TELEX

**If enabled**

1. Connect to Hoppie and fly on VATSIM or IVAO with the matching network ID in your vAMSYS profile. Send `NEXT EDDM` while airborne, using your intended destination. If OPS sends a link, select **Allow** on the airline's `/vamsys` page, authorize the app and resend the same command before landing.
2. Once OPS has verified your network ID on this leg, you can send NEXT after logging off ATC while still airborne. Keep Hoppie online on the same route. The network feed must be available and the callsign must remain unclaimed. If verification is missing, log on to VATSIM or IVAO and retry. If your ID is missing or differs, use **Set network ID** at `/vamsys`. [vAMSYS network settings](https://vamsys.io/user/social)
3. Check the TELEX confirmation for the new callsign. OPS can book one flight per active leg. It uses the same aircraft and network, starting from your current destination 45 minutes after estimated gate arrival. OPS uses the callsign assigned by vAMSYS to the selected company route. If the request times out, check your bookings in vAMSYS before trying again.
4. Open `/vamsys` in the same browser to see the booking summary. During preflight, select **Open VAMSYS booking** to generate your SimBrief OFP and submit the flight plan for VATSIM or IVAO. You can also cancel the booking in vAMSYS. Log on with the new callsign for the next departure.

**When to book manually.** Use vAMSYS after touchdown or if OPS replies `PLS BOOK MANUALLY.` If there is no company route, try another destination.

### Manage your booking access

OPS saves your grant when NEXT is enabled and **Sign in with vAMSYS** grants the required scopes, unless you previously opted out. Pilots can also authorize from `/vamsys` without staff access. Select **Reconnect** there to renew an older grant. Signing out of OPS leaves the booking grant available.

Turn off **Allow creation of vAMSYS bookings for me** in Personal settings, or select **Disconnect** at `/vamsys`, to stop future bookings. OPS removes the saved grant and remembers the choice across sign-ins. Turn the checkbox back on or use **Allow** to authorize again. If your OPS session used the removed grant, sign in again to continue using OPS. [Data retention](database-upgrades.md#live-data-retention)
