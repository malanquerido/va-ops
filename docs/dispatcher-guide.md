# Dispatcher Guide

Monitor company traffic, communicate with crews, manage delays and review PIREPs.

## Access

Select **Sign in to dispatch** on the OPS home page and sign in with an approved vAMSYS account. Optional features depend on airline settings and permissions. On mobile, swipe the navigation row to reach Settings and Sign out.

![OPS mobile navigation and company flights](images/ops-mobile-navigation.png)

## Flights

![Company flights dashboard](images/ops-dashboard.png)

- **Filter the board.** Select an overview count for scheduled or airborne flights, Flight Watch or tight connections. **Open delays** goes to ACARS. Use column headings on desktop or **Sort by** on mobile.
- **Open FLT INFO.** View route, flight times, weather, network links and onward options. Hover or tap a time for its source and meaning. If the briefing fails to load, select **Retry**. Origin and destination weather load separately.
- **Read network indicators.** A check means online, a cross offline, a grey question mark unknown. A yellow question mark indicates an uncertain match or incomplete live reports. The tooltip explains the status, latest observation and individual network callsign when available. Tap an unlinked indicator on a touchscreen. When VATSIM or IVAO is active, the board shows that ATC network. Standalone ATC connections appear once a flight plan is available.
- **Contact crews.** Select **TELEX** for a reachable callsign to view its recent messages or contact the crew.

See [Flight matching](flight-matching.md) and [Flight times and forecasts](technical-documentation.md#flight-times-and-forecasts).

## Flight Watch

Flight Watch flags tight connections and projected delays of at least 15 minutes. It compares estimated and scheduled departure before off-block, then estimated and scheduled arrival until landing. Pilot-reported delays are tracked separately in Open delays.

FLT INFO shows booked onward flights and company services labelled **Timetable**. Results can be partial while data loads or a feed is unavailable. Pilots can request onward options with `CONX`; see [Commands](pilot-guide.md#commands).

## ACARS

Requires an enabled Hoppie connection.

![ACARS inbox](images/ops-acars.png)

- **Send.** Select TELEX, check the recipient and Hoppie route, compose a message or choose a shared template, then send. Manual Send and Resend are submitted immediately.
- **Find messages.** Search or use the filters and sort controls. On mobile select **Show filters** or **Show unread**. On desktop select the unread count to see incoming manual messages not yet marked as read; the count includes messages outside the current page and filters. Select **Clear filters** to return to the full inbox.
- **Open the flight.** Select a linked callsign to open FLT INFO when available. The TELEX overlay shows recent messages linked to the confirmed leg, including earlier callsigns. Select **Load more messages** for older entries. Older or ambiguous messages remain in the ACARS archive. **Open current FLT INFO** opens the current flight on that network without changing the saved message association.
- **Reply or resend.** Replies stay on the original incoming Hoppie route. If a callsign appears on both routes, select the correct flight or reply to a received message. If the route changes while drafting, reopen the composer and verify it before sending. Verify sensitive requests independently; see [Security and privacy](technical-documentation.md#security-and-privacy).

## Delay reports

Under **Type → Open delays**, select **Claim** to take responsibility, **Release** to return a report to the queue and **Resolve** to close it. Only administrators can release another dispatcher's report.

Reading or closing a report leaves its original TELEX available for a separate reply. A delay report does not change the schedule or ETA.

When Flights or ACARS warns that incoming messages were dropped, ask the pilot to resend. See [Incoming message limits](technical-documentation.md#incoming-message-limits).

## PIREPs

An administrator can hide the page or restrict review to administrators. A dot on PIREPs indicates a report or claim awaiting review.

![PIREPs list showing filing times, points, report statuses and review actions](images/ops-pireps.png)

### Find a report

Reports appear by filing time, newest first. Filter by callsign, PIREP ID, pilot name or ID, or status, then select **Search**. If several pilots match a name, select the intended pilot. Name search becomes available after OPS loads the pilot directory.

On mobile use **Show filters** or **Show pending**. Select **Clear filters** to return to all reports. **Load more PIREPs** appends older results.

Open **Details** for flight and block times, points, comments and flight log. In Points, 120 +30 means 120 regular and 30 bonus points. Select a pilot's name to open the Orwell profile. Use Orwell to inspect scoring entries or adjust points on a filed report.

### Review

1. On a Pending review report select **Review**. Choose Accept, Request pilot reply or Reject.
2. Enter a comment for every decision and confirm. OPS adds your vAMSYS username. Request pilot reply changes the status to Awaiting pilot and blocks new bookings until the pilot replies.
3. For a report marked Manual, inspect evidence and proof links, or select **View attachments in Orwell** to open the report in Orwell. To accept it, confirm awarded hours, minutes and points. OPS prefills elapsed time from confirmed network observations when available, otherwise from the claimed departure and arrival (labelled Claimed elapsed time). Verify against the evidence, especially if the flight reconnected. Points require a manual award.

An administrator can accept their own report or claim. Dispatchers require another eligible reviewer to approve a report they filed. If a pending report only shows Details, ask an administrator to check permissions and API scopes. See [PIREP review settings](admin-guide.md#pireps).

If a comment posted but the decision failed, check the report in Orwell before trying again. Some reports require a landing selection in Orwell before acceptance. See the [Orwell PIREP guide](https://vamsys.co.uk/docs/orwell/pireps).

## Preferences

Open Settings.

- **Show unread message count in the browser tab:** controls the browser tab indicator. The ACARS navigation tab also shows unread TELEX.
- **Show system notifications for new messages:** uses device permission and requires an open Flights or ACARS page. Select **Allow notifications on this device** if prompted. Set Quiet hours in device-local time.
- **Results per page** and **App refresh rate:** list sizes and background updates. Select **Save preferences** for these fields and quiet hours. Notification checkboxes save when changed.
- **Allow creation of vAMSYS bookings for me:** controls the personal booking grant when available. Unchecking it keeps your dispatcher session active; re-enabling requires booking consent. See [Booking access](pilot-guide.md#booking-access).

For shared settings see the [Administrator Guide](admin-guide.md). For system-generated messages see [Automated Operations](automation-guide.md).
