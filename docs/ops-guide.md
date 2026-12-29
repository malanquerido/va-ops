# User Guide

Use this guide for dispatch, PIREP review, and pilot workflows. For airline-wide settings, see the [Admin Guide](admin-guide.md).

## Flights, messages and settings

**Flights** shows company flights from vAMSYS and the enabled VATSIM, IVAO and SayIntentions feeds, along with Hoppie presence. Open **FLT INFO** for the route, timings and telemetry. **ACARS** shows the TELEX log and lets you reply or resend through Hoppie. **Personal settings** includes results per page, app refresh rate, notification preferences, and quiet hours.

The **ACARS** tab shows your unread TELEX count. A dot on **PIREPs** means a PIREP or manual claim is awaiting staff review. The indicators refresh with the app, and the worker refreshes the PIREP queue every five minutes. On mobile, swipe the navigation row to reach **Settings** and **Sign out**.

**FLT INFO** opens immediately. If the briefing fails to load, select **Retry**. Origin and destination METARs load separately once the briefing arrives. OPS and TELEX share a five-minute refresh interval per airport. If a refresh fails, OPS marks the last successful report as cached and shows it for up to 30 minutes from retrieval.

On mobile, use **Sort by** for Flights and ACARS. Flights also has overview cards for scheduled and airborne flights, Flight Watch, tight connections and open delays. The selected sort or view stays highlighted. A thin focus outline identifies the control reached by keyboard.

On mobile, select **Show unread** next to **Show filters**. On desktop, select the unread count above the ACARS filters to see all incoming manual messages you have not marked as read. The total includes other pages and messages outside the current filters. Resolving a delay and marking its message as read are separate actions. Select **Reset filters** on mobile or clear the desktop filters to leave the unread view.

![Example Air ACARS inbox with an open delay report and TELEX replies](images/ops-acars.png)

An OPS session starts with 24 hours. Active use extends the remaining time to at least 12 hours, up to seven days from sign-in. Background Flights and ACARS refreshes leave the deadline alone. Sign out to end the session immediately.

At the departure stand, pilots connect with their flight callsign and send `LOGON` or `START` by TELEX to their ground station. Send `HELP` for enabled commands. Eligible flights can receive automatic Departure Info when they connect to Hoppie while still parked at their departure airport. OPS can include the configured logon confirmation in a waiting DEPINFO when both messages can be sent together. Automatic Departure Info expires when pushback or movement begins. vIFF slot updates can still be sent during taxi when relevant values change. Arrival Info can include UKCP stands even without an arrival ATIS. On the VATSIM Hoppie route, send `STANDINFO` to check the current UKCP assignment for your VATSIM flight plan destination. If no stand is available, try again closer to arrival. Assignments are advisory and may change. Follow ATC instructions. Admins can disable the standalone request in **Pilot requests** without changing Arrival Info. [vIFF API documentation](https://github.com/rpuig2001/CDM/wiki/vIFF-API-Documentation) · [VATSIM UK stand guide](https://www.vatsim.uk/pilots/stand-guide)

ARRINFO reports the published transition level as `TRL` below the weather when the VATSIM or IVAO arrival ATIS provides an unambiguous value.

OPS keeps recent messages with the confirmed flight, including earlier callsigns on the same leg. The ACARS archive retains older or ambiguous messages without assigning them by callsign. A linked callsign opens FLT INFO while that flight remains listed.

The TELEX composer shows the delivery route below the editor. Replies stay on the incoming Hoppie subnetwork. When both subnetworks have the same callsign, select the matching flight or reply to a received message. If the recipient or route changes while drafting, reopen the composer to review the new route before sending.

Verify sensitive pilot requests independently. [TELEX security](technical-documentation.md#security-and-privacy)

When only an uncontested booked callsign is reachable on Hoppie, OPS can use it for the confirmed flight. If a former callsign belongs to another flight, OPS blocks normal automatic delivery. Admins can disable the neutral SYSINFO under **Send callsign mismatch notice**. [Flight matching](flight-matching.md)

## Review PIREPs

Open **PIREPs** to browse reports and manual claims by filing time, newest first. Select a pilot's name to open their Orwell profile. Filter by PIREP ID, callsign, pilot name or ID, or status, then select **Search**. If several pilots match a name, select the pilot you want. Name search becomes available after the worker loads the vAMSYS pilot directory. On mobile, select **Show filters** or jump straight to the review queue with **Show pending**. Select **Load more PIREPs** to append older results.

In the **Points** column, `120 +30` means 120 regular points and 30 bonus points. Open **Details** for flight and block times, point totals, comments and the flight log when available. Use Orwell to inspect individual scoring entries or adjust points on a filed report.

OPS shares list results for five minutes. The **Clear filters** icon reloads the unfiltered list from vAMSYS when its cached results are over 30 seconds old. Opening a report refreshes the list if its status has changed. Submitting a review checks the report live and refreshes the list immediately afterward. During a vAMSYS outage, OPS can show the last successful results for up to 30 minutes and displays when they were last fetched.

On a report marked **Pending review**, select **Review** to open the report and choose **Accept**, **Request pilot reply** or **Reject**. Enter a comment to the pilot and confirm the decision. OPS appends your vAMSYS username to the comment so the pilot can identify you. A request for a reply marks the report **Awaiting pilot** and blocks new bookings until the pilot replies.

OPS admins can accept their own PIREPs and manual claims. Dispatchers need another eligible reviewer to approve a report they filed. If a pending report shows **Details** instead of **Review**, check the Operations API scopes and whether reviews are restricted to admins. [PIREP setup](admin-guide.md#configure-pirep-review)

Claims appear with a **Manual** badge in the combined list. Review the pilot's submission and proof links in the overlay. To accept a claim, confirm the awarded hours, minutes and points. OPS prefills hours and whole minutes when it observed takeoff and landing for a confirmed VATSIM or IVAO booking match. Otherwise, enter the award based on the claim evidence. A confirmed reconnect can carry the takeoff time forward. The estimate measures elapsed time and includes any offline gap. It is available for 24 hours after the observed landing. [Data retention](database-upgrades.md#live-data-retention)

If OPS reports that a comment was posted but the decision could not be completed, check the report in Orwell before trying again. Some reports require a landing selection in Orwell before they can be accepted. [Orwell PIREP guide](https://vamsys.co.uk/docs/orwell/pireps)

## Onward flights and OPS overview

Send `CONX` by TELEX while airborne. OPS matches the current callsign and Hoppie network to a vAMSYS flight with an estimated in-block time (EIBT). The reply lists up to five company departures from the destination in the next three hours after EIBT, subject to packet size. For example, `EXV305 EDDM 0015Z 25M!` means 25 minutes between EIBT and the onward TOBT, EOBT or scheduled off-block time. `!` indicates a gap below the company threshold. The threshold is advisory. These are possible itineraries only. Passenger bookings and confirmed connections are unavailable.

On the Flights dashboard, select a count to filter the list. **Open delays** goes to ACARS. A yellow question mark flags a provisional match, a missing ATC flight plan, or missing or conflicting position reports for a confirmed match. A grey question mark indicates unknown network status. Hover for details or tap an unlinked indicator on a touchscreen. When VATSIM or IVAO is active, only that ATC network is shown. Standalone connections without a flight plan stay hidden. [Flight matching and feed outages](flight-matching.md#continuity-and-diversions)

Online network tooltips in Flights and FLT INFO show the UTC time of the latest observation. VATSIM and IVAO use the network report time when available. vAMSYS and SayIntentions use the feed receipt time. Hoppie uses the last successful online presence check for the flight.

Hover or tap a time in Flights or **FLT INFO** for its meaning and source. [Flight times and forecasts](technical-documentation.md#flight-times-and-forecasts)

**Flight Watch** lists flights with a tight connection or a projected delay of at least 15 minutes. It compares ETD with STD before departure and ETA with STA after off-block until landing. A flight with both alerts appears once. These indicators use the existing board data and never send a TELEX. Pilot-reported delays remain in **Open delays**.

**FLT INFO** lists onward options. Unbooked services are labelled **Timetable**. Results can be partial while data loads or a feed is unavailable. CONX replies are sent only for the current request.

## Book the next flight by TELEX

Send `NEXT EDDM` while airborne. Include the four-letter ICAO code. If OPS sends a connection link, select **Allow** at `/vamsys`, authorize the app in vAMSYS and resend the command before landing. After touchdown, book any remaining onward flight directly in vAMSYS.

OPS compares the VATSIM or IVAO ID in your vAMSYS profile with the live network ID for this leg. Once verified, NEXT still works after you disconnect from ATC as long as Hoppie stays online on the same route, the ATC feed is available and the callsign stays unclaimed. If your ID is missing or differs, use **Set network ID** at `/vamsys` to check your profile. If the leg still needs verification, log on to VATSIM or IVAO and resend NEXT. [vAMSYS network settings](https://vamsys.io/user/social)

OPS remembers your consent and can make one booking per active leg. It uses the current destination, the same aircraft and Hoppie network, and a departure time 45 minutes after estimated gate arrival. It selects the compatible company route closest to that time and uses the callsign assigned by vAMSYS. If two routes are equally close, book in vAMSYS. After a timeout, check vAMSYS for the booking before creating one manually.

Open `/vamsys` in the browser you connected with to see the upcoming booking. The card shows the callsign, route, aircraft, type, estimated departure in UTC and network. Select **Open VAMSYS booking** during preflight to generate a SimBrief OFP if needed and file your flight plan for VATSIM or IVAO. You can also cancel the booking in Phoenix.

### Manage your booking access

If NEXT is enabled and vAMSYS grants the booking and network identity scopes at **Sign in with vAMSYS**, OPS saves your grant unless you previously opted out. Pilots outside OPS can grant access through **Allow** at `/vamsys`. Select **Reconnect** there to renew an older grant. Signing out of OPS leaves the booking grant available.

At the top of **Settings → Personal settings**, turn off **Allow creation of vAMSYS bookings for me** to stop future bookings. **Disconnect** at `/vamsys` does the same. OPS deletes the saved grant and remembers your choice across sign-ins. Turn the checkbox back on or use **Allow** at `/vamsys` to authorize again with the same pilot account. If the OPS session used the deleted grant, sign in again to continue using OPS.

Booking records and the associated NEXT TELEX expire after 24 hours. OPS keeps encrypted consent until you disconnect, vAMSYS rejects the refresh token or the refresh token expires. A newly issued refresh token starts a new validity period. [Data retention](database-upgrades.md#live-data-retention) · [vAMSYS token lifetimes](https://vamsys.co.uk/docs/orwell/api)

For operator setup and unavailable controls, see [Configure NEXT bookings](admin-guide.md#configure-next-bookings).

## Pilot commands

Replace `ICAO` in `METAR ICAO` and `NEXT ICAO` with a four-letter airport code. OPS replies with a SYSINFO hint to the literal placeholders or to malformed `METAR` and `DLY` requests when the commands are enabled. Dispatch can still see the original message. OPS interprets `NEXT` as a command only when the rest of the message is exactly four letters. Text such as `NEXT FLIGHT WILL BE DELAYED` goes to dispatch as a regular TELEX.

If Flights or ACARS reports that incoming messages were dropped, ask the pilot to resend. [Message limits and cooldowns](technical-documentation.md#incoming-message-limits)

## Delay reports

Send `DLY 20 WX` by TELEX to report 20 minutes of delay due to weather. Use one space after `DLY`, a whole number from 1 to 999 and, optionally, a space followed by the reason. In **ACARS**, select **Type → Open delays**. **Claim** takes responsibility, **Release** hands the report back and **Resolve** closes it. Admins can release another dispatcher's report. Reading or closing a report does not contact the aircraft. The original TELEX remains in the log and can be answered separately. Delay reports do not change the schedule or add minutes to the ETA.

OPS acknowledges delay reports by default when the callsign is reachable. Admins can disable **DLY** in **Pilot requests**. Previously saved choices are preserved. This confirms receipt only. OPS never queues a delay receipt for later delivery.

## Turnaround contact and arrival stands

After landing, send another company TELEX such as `LOGON` or `START` to resume automatic messages. Use a company TELEX if you requested clearance from ATC, because OPS only sees a PDC delivered to its station. Manual dispatch remains available for a reachable callsign. [Automatic TELEX settings](admin-guide.md#automatic-telex)

For airborne flights within 150 NM of a supported VATSIM destination, **FLT INFO** shows the arrival stand when UKCP has assigned one. Use `STANDINFO` on the VATSIM Hoppie route for a fresh check when enabled. [Stand update settings](admin-guide.md#arrival-stand-updates)
