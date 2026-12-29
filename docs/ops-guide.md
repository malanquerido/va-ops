# Using OPS and ACARS

## Flights, messages and settings

**Flights** shows company flights from vAMSYS, Hoppie and the enabled VATSIM, IVAO and SayIntentions feeds. Open **FLT INFO** for the route, timings and telemetry. **ACARS** shows the TELEX log and lets you reply or resend through Hoppie. In **Settings**, **Results per page** and **App refresh rate** apply to both views. Settings also covers alerts, pilot requests, automatic notifications, fleet eligibility and templates.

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

When only an uncontested booked callsign is reachable on Hoppie, OPS can use it for the confirmed flight. If a former callsign belongs to another flight, OPS blocks normal automatic delivery. Admins can disable the neutral SYSINFO under **Send callsign mismatch notice**. [Flight matching](flight-matching.md)

## Review PIREPs

Open **PIREPs** to browse the airline's reports, newest first. Select a pilot's name to open their Orwell profile. Search by callsign, PIREP ID, or enter a name or numeric ID in **Pilot**. If several pilots match a name, select the pilot you want. Name search becomes available after the scheduled worker loads the vAMSYS pilot directory. Narrow results by status or report type. On mobile, select **Show filters** or jump straight to the review queue with **Show pending**. Select **Load more PIREPs** to append older reports that match your filters. In the **Points** column, `120 +30` means 120 regular points and 30 bonus points. Select **Details** for flight information, the score breakdown and comments.

OPS shares list results for five minutes. During a vAMSYS outage, OPS can show the last successful results for up to 30 minutes and displays when they were last fetched. Submitting a review checks the report live and refreshes the list immediately afterward.

On a report marked **Pending review**, select **Review** to open the report and choose **Accept**, **Reject** or **Request pilot reply**. Enter a comment to the pilot and confirm the decision. A request for a reply marks the report **Awaiting pilot** and blocks new bookings until the pilot replies.

Only OPS admins may accept a PIREP or manual claim they filed. OPS checks the signed-in pilot's staff access before processing PIREP decisions and manual TELEX actions.

Under **Settings → Admin settings → PIREPs**, admins can switch off the feature or give dispatchers view-only access. By default, eligible dispatchers can review reports.

Claims appear with a **Manual** badge in the combined list. Review the pilot's submission and proof links in the overlay. To accept a claim, confirm the awarded hours, minutes and points. OPS prefills hours and whole minutes when it observed takeoff and landing for a confirmed VATSIM or IVAO booking match. Otherwise, enter the award based on the claim evidence. A confirmed reconnect can carry the takeoff time forward. The estimate measures elapsed time and includes any offline gap. It is available for 24 hours after the observed landing. [Data retention](database-upgrades.md#live-data-retention)

The public Operations API provides the current status and point totals. Use Orwell to inspect scoring entries or adjust points. If OPS reports that a comment was posted but the decision could not be completed, check the report in Orwell before trying again. [PIREP review permissions](configuration.md#vamsys-oauth-scopes) · [Orwell PIREP guide](https://vamsys.co.uk/docs/orwell/pireps)

## Onward flights and OPS overview

Send `CONX` by TELEX while airborne. OPS matches the current callsign and Hoppie network to a vAMSYS flight with an estimated in-block time (EIBT). The reply lists up to five company departures from the destination in the next three hours after EIBT, subject to packet size. For example, `EXV305 EDDM 0015Z 25M!` means 25 minutes between EIBT and the onward TOBT, EOBT or scheduled off-block time. `!` indicates a gap below the company threshold. The threshold is advisory. These are possible itineraries only. Passenger bookings and confirmed connections are unavailable.

On the Flights dashboard, select a count to filter the list. **Open delays** goes to ACARS. A yellow question mark flags a provisional match, a missing ATC flight plan, or missing or conflicting position reports for a confirmed match. A grey question mark indicates unknown network status. Hover for details or tap an unlinked indicator on a touchscreen. When VATSIM or IVAO is active, only that ATC network is shown. Standalone connections without a flight plan stay hidden. [Flight matching and feed outages](flight-matching.md#continuity-and-diversions)

Online network tooltips in Flights and FLT INFO show the UTC time of the latest observation. VATSIM and IVAO use the network report time when available. vAMSYS and SayIntentions use the feed receipt time. Hoppie uses the last successful online presence check for the flight.

**Gate times** on Flights and the public widget follow the flight. Flights and FLT INFO show deviations of at least five minutes early or late. Scheduled flights show STD and STA. Before pushback the list shows ETD and STA. From off-block through taxi-in it shows ATD and ETA, then ATD and ATA on blocks. Missing actual times stay blank. Hover or tap an OPS time for its meaning, source and calculation.

**FLT INFO** shows minutes to take-off (active CTOT, otherwise ETOT) or landing (ELDT) when opened. Early and late minutes compare estimated gate arrival with STA. The time panel keeps STD and STA and replaces estimates as events occur. The last assigned CTOT remains visible after take-off. A cancelled slot is removed.

For gate departure, OPS prefers vAMSYS ATD, then the first Pegasus pushback or taxi report. A simulator reposition can show up as network movement. If Pegasus still reports Preflight, OPS keeps ETD and STA until it has evidence of departure. Without a conflicting Pegasus phase, network movement can provide an approximate departure time. Actual gate arrival time comes from vAMSYS.

**Forecasts** use TOBT, otherwise EOBT or STD. A later TSAT or CTOT minus `TAXI_OUT_MIN` can delay ETD. During taxi-out, a current CTOT takes priority over actual off-block time. Before cruise, OPS adjusts scheduled gate arrival by departure delay, comparing CTOT or observed take-off (ATOT) with STD plus taxi-out. During taxi-in OPS adds `TAXI_IN_MIN` to observed landing (ALDT). ARRINFO uses estimated landing (ELDT) for cockpit ETA. CONX uses estimated gate arrival (EIBT).

After three consecutive cruise observations, during subsequent step climbs or during descent and approach, OPS uses current groundspeed above 50 kt and remaining distance from vAMSYS, then direct distance from VATSIM or IVAO. The nominal speeds in [AircraftSpeeds.php](../src/AircraftSpeeds.php) apply inside 100 NM and are capped at current groundspeed. Inside 5 NM the calculation uses actual groundspeed. No speed history is stored. Missing data or an unknown ICAO type leaves only provider or schedule estimates. SayIntentions airspeed alone cannot supply a forecast. OPS adds `TAXI_IN_MIN` to estimated landing time to predict gate arrival.

**Flight Watch** lists flights with a tight connection or a projected delay of at least 15 minutes. It compares ETD with STD before departure and ETA with STA after off-block until landing. A flight with both alerts appears once. These indicators use the existing board data and never send a TELEX. Pilot-reported delays remain in **Open delays**.

**Flights** filters the whole board by scheduled or airborne flights and by arrivals with tight connections. **FLT INFO** lists onward options. **Open delays** opens the shared ACARS queue. CONX combines vAMSYS live flights and current bookings with visible scheduled routes from the Operations API. FLT INFO labels unbooked services as Timetable. The worker checks operating days and validity at departure in UTC, including connections after midnight. Booked departures take precedence. Routes are cached for six hours per arrival airport. Each run loads at most one route page, one origin lookup and two destination lookups for the timetable. Results can be partial while data loads or a feed is unavailable. Admins can disable replies in **Pilot requests**. Replies are never queued for later delivery.

## Book the next flight by TELEX

Send `NEXT EDDM` while airborne. Include the four-letter ICAO code. If OPS sends a connection link, select **Allow** at `/vamsys`, authorize the app in vAMSYS and resend the command before landing. After touchdown, book any remaining onward flight directly in vAMSYS.

OPS remembers your consent and can make one booking per active leg. It uses the current destination, the same aircraft and Hoppie network, and a departure time 45 minutes after estimated gate arrival. It selects the compatible company route closest to that time and uses the callsign assigned by vAMSYS. If two routes are equally close, book in vAMSYS. After a timeout, check vAMSYS for the booking before creating one manually.

Open `/vamsys` in the browser you connected with to see the upcoming booking. The card shows the callsign, route, aircraft, type, estimated departure in UTC and network. Select **Open VAMSYS booking** during preflight to generate a SimBrief OFP if needed and file your flight plan for VATSIM or IVAO. You can also cancel the booking in Phoenix.

### Manage your booking access

If NEXT is enabled and vAMSYS grants both booking scopes at **Sign in with vAMSYS**, OPS saves your grant unless you previously opted out. Pilots outside OPS can grant access through **Allow** at `/vamsys`. Signing out of OPS leaves the booking grant available.

At the top of **Settings → Personal settings**, turn off **Allow creation of vAMSYS bookings for me** to stop future bookings. **Disconnect** at `/vamsys` does the same. OPS deletes the saved grant and remembers your choice across sign-ins. Turn the checkbox back on or use **Allow** at `/vamsys` to authorize again with the same pilot account. If the OPS session used the deleted grant, sign in again to continue using OPS.

Booking records and the associated NEXT TELEX expire after 24 hours. OPS keeps encrypted consent until you disconnect, vAMSYS rejects the refresh token or the refresh token expires. A newly issued refresh token starts a new validity period. [Data retention](database-upgrades.md#live-data-retention) · [vAMSYS token lifetimes](https://vamsys.co.uk/docs/orwell/api)

For operator setup and unavailable controls, see [Configure NEXT bookings](configuration.md#configure-next-bookings).

## Admin settings availability

OPS shows a tooltip on controls whose prerequisites are missing. TELEX requires at least one configured Hoppie logon. VATSIM and IVAO list requests require their respective live feeds. STANDINFO, stand updates and SLOTINFO require both the VATSIM feed and `HOPPIE_LOGON_VATSIM`. `VIFF_API_KEY` is optional for SLOTINFO. OPS keeps existing preferences when a provider is disabled in `.env`. See [Configure NEXT bookings](configuration.md#configure-next-bookings) for NEXT prerequisites.

## Incoming message limits

Hoppie does not authenticate sender callsigns. Verify sensitive requests independently. Free text and delay reports share one allowance. Commands and other automatic traffic use a separate allowance. The limits below apply independently to each group across all stations and networks, measured at poll time.

Replace `ICAO` in `METAR ICAO` and `NEXT ICAO` with a four-letter airport code. OPS replies with a SYSINFO hint to the literal placeholders or to malformed `METAR` and `DLY` requests when the commands are enabled. Dispatch can still see the original message. OPS interprets `NEXT` as a command only when the rest of the message is exactly four letters. Text such as `NEXT FLIGHT WILL BE DELAYED` goes to dispatch as a regular TELEX.

| Rolling window | Per callsign | All callsigns |
|---|---:|---:|
| 1 minute | 15 | 200 |
| 10 minutes | 40 | 800 |
| 1 hour | 100 | 3,000 |

Pilots can request different information in one batch. Repeated commands from the same callsign count toward the limits and have these cooldowns.

| Minimum interval | Commands |
|---|---|
| 60 seconds shared | `LOGON`, `LOGIN`, `START` |
| 60 seconds per airport | `METAR` |
| 60 seconds per identical report | `DLY`. Changes to minutes or reason are accepted immediately. |
| 60 seconds each | `STANDINFO`, `TEST` |
| 120 seconds each | Other commands, including `HELP`, `CONX`, `NEXT`, `DEPINFO`, `ARRINFO` and flight lists |

Free text has no cooldown. OPS discards excess messages and repeated valid commands before storage. Malformed commands use a separate cooldown for SYSINFO hints and remain in ACARS within the incoming limits. Flights and ACARS show a warning for one hour after the last incoming limit drop. Ask pilots to resend missing reports. Routine command cooldowns do not trigger this warning. The worker logs one summary per affected run without callsigns or message content.

Automatic pilot replies and retries share a separate limit of 16 packets per callsign and 160 overall per UTC minute. OPS skips new replies over budget. Queued replies keep their original expiry. Manual dispatcher messages are unaffected.

## Delay reports and turnarounds

Send `DLY 20 WX` by TELEX to report 20 minutes of delay due to weather. Use one space after `DLY`, a whole number from 1 to 999 and, optionally, a space followed by the reason. In **ACARS**, select **Type → Open delays**. **Claim** takes responsibility, **Release** hands the report back and **Resolve** closes it. Admins can release another dispatcher's report. Reading or closing a report does not contact the aircraft. The original TELEX remains in the log and can be answered separately. Delay reports do not change the schedule or add minutes to the ETA.

OPS acknowledges delay reports by default when the callsign is reachable. Admins can disable **DLY** in **Pilot requests**. Previously saved choices are preserved. This confirms receipt only. OPS never queues a delay receipt for later delivery.

Automatic TELEX targets a reachable callsign on its Hoppie subnetwork. When the worker observes a landing, it expires pending automatic messages for that callsign and pauses automatic delivery, even if the callsign is still online. A new incoming TELEX such as `LOGON` or `START` reopens the link. The hold expires 24 hours after landing. Sending still requires a reachable callsign. OPS can only detect a PDC if the station actually receives it. When requesting clearance from ATC, send a separate company TELEX to resume automatic messages. Manual dispatch remains available subject to normal Hoppie checks. Landing detection depends on available flight telemetry.

## Pegasus tracking reminder

**Send Pegasus tracking reminder** is on by default when the vAMSYS Operations API is configured. It respects the fleet filter. Disable it in **Automatic TELEX** to opt out. OPS requires fresh vAMSYS data, a unique booking within two hours of scheduled departure, a matching VATSIM or IVAO flight plan and an online Hoppie callsign on that network.

OPS waits two minutes to let the pilot start tracking. Starting Pegasus cancels the reminder. OPS attempts one SYSINFO per ATC connection and waits at least another minute before automatic DEPINFO. Movement ends eligibility, even if the aircraft stops again. Reminders are never queued. Clearing the cache removes the reminder history.

## Arrival stand updates

For airborne company flights within 150 NM of a supported VATSIM destination, **FLT INFO** shows the arrival stand and its [UKCP source](https://github.com/VATSIM-UK/uk-controller-api/blob/HEAD/docs/openapi.yaml) when available. `AUTO` is a system assignment, `USER` a user assignment, and `RESERVATION` and `VAA` identify the other allocators. The worker shares one assignment list across all flights and pilot requests in a run. Opening the dashboard does not contact UKCP.

To receive changes, an admin must enable **Send stand updates after ARRINFO** under automatic TELEX (off by default). UKCP is currently the only provider. Keep automatic Arrival Info enabled. After a successful automatic ARRINFO with a matching VATSIM track, the worker reports a late assignment or a changed stand. Two successful lookups at least 30 seconds apart must show no assignment before OPS reports its disappearance. A provider outage does not count. Source-only changes are silent. No updates are sent within 4 NM or after landing. A change of flight, destination or network session ends tracking for that combination. Clearing the cache also clears watches, which expire after six hours without changes. Use `STANDINFO` for a fresh check.

In **Pilot requests**, the VATSIM and IVAO controls require their respective feeds to be enabled in `.env`. An enabled feed makes its command available by default. A choice saved in OPS is retained when the feed is turned off and on again. `FRIENDS` includes VATSIM and IVAO data only when their feed and command are enabled.
