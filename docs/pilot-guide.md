# Pilot Guide

ACARS & OPS connects virtual airline pilots with their operations team through company TELEX. Communicate with dispatch, receive automatic updates, request information and, where enabled, book your next flight from the cockpit.

## Setup

You need a personal Hoppie logon code, a compatible aircraft or external ACARS client, your current flight callsign and your airline's OPS ground station. The aircraft and OPS station must use the same Hoppie network affiliation.

See [Hoppie registration](https://www.hoppie.nl/acars/system/register.html). Keep the code private. Ask your airline for its OPS ground station (3–6 characters). A client supporting ATC CPDLC does not necessarily support company TELEX.

## First contact

At the departure stand, connect your aircraft to Hoppie using your flight callsign. Send `LOGON` to your airline's OPS station using company free text, not an ATC CPDLC logon. For example:

```text
TO: EXVOPS
LOGON
```

Replace EXVOPS with your airline's station. The acknowledgement may arrive within a pending `DEPINFO`. Send `TEST` to check the link and `HELP` to see the commands enabled on your route. When a reply highlights a command using asterisks, send it without the asterisks.

Free-text company messages go to dispatch. Do not send passwords, account details or Hoppie logon codes.

## Flight workflow

| Phase | What to do |
| --- | --- |
| Departure stand | Establish contact with `LOGON`; receive or request `DEPINFO`. |
| Departure | Receive relevant `SLOTINFO` where supported. |
| En route | Request information, contact dispatch or report a delay (e.g. `DLY 20 WX`). |
| Before landing | Receive or request `ARRINFO`, check your stand with `STANDINFO`, request `CONX` or `NEXT ICAO` while airborne. |
| Turnaround | Send fresh company TELEX, such as `LOGON` or `START`, when ready for the next departure. |

Automatic messages depend on airline settings and eligibility. Use the [online booking and briefing](#booking-and-briefing) before departure as a companion to cockpit TELEX. If requesting clearance from ATC, send a separate company TELEX to OPS. See [Automated Operations](automation-guide.md).

## Commands

| Send | What you get or report |
| --- | --- |
| `LOGON`, `START` or `LOGIN` | Establish contact; acknowledgement may appear in `DEPINFO`. |
| `HELP` | List commands enabled on your route. |
| `TEST` | Check your ACARS link. |
| `DEPINFO` | Departure briefing. |
| `ARRINFO` | Arrival briefing, including TRL when the arrival ATIS gives a clear transition level. |
| `METAR ICAO` | Airport weather; e.g. `METAR EDDH`. |
| `STANDINFO` | Check UKCP stand for your VATSIM flight-plan destination on the VATSIM Hoppie route. Retry nearer arrival if needed. |
| `VATSIM` | Company traffic on VATSIM. |
| `IVAO` | Company traffic on IVAO. |
| `FRIENDS` | Company traffic across enabled ATC networks. |
| `DLY m [reason]` | Report 1–999 whole minutes of delay, with optional reason; e.g. `DLY 20 WX`. OPS acknowledges receipt when enabled and reachable. |
| `CONX` | Up to five company departures in the three hours after estimated gate arrival. Send while airborne. |
| `NEXT ICAO` | Book a company flight from your current destination while airborne; e.g. `NEXT EDDM`. |

Replace `ICAO` with a four-letter airport code. Enabled commands provide a `SYSINFO` hint for the literal placeholder or malformed `METAR` or `DLY` requests. `NEXT` is a command when followed by exactly four letters. Text such as `NEXT FLIGHT WILL BE DELAYED` is ordinary TELEX.

A delay acknowledgement confirms receipt, not dispatcher action; the report does not change the schedule or ETA. In a `CONX` result such as `EXV305 EDDM 0015Z 25M!`, 25M is the transfer time and ! flags a tight connection. Stand assignments are advisory: follow ATC instructions. See the [VATSIM UK stand guide](https://www.vatsim.uk/pilots/stand-guide).

## Booking and briefing

Open your airline's OPS website and select **Sign in as pilot** (or open `/vamsys` directly). Select **Authenticate** to connect your vAMSYS account if required. The **Booking, Briefing & Pilot Identity** page complements `DEPINFO` in the cockpit, even when your aircraft is not connected to Hoppie. It shows the next current booking, whether created manually in vAMSYS or by `NEXT`.

Example departure briefing (illustrative data):

```text
C/S       EXV1234
DEP/ARR   EDDF/EDDM
REG       D-EXVA
A/C       A320
STD       1435Z
STA       1530Z
TOBT      1435Z
TSAT      1440Z
RWY       25C
ATIS      INFO B
WX METAR  T10 D09 Q1013
NETW      VATSIM
```

- **Prepare the flight:** review the route, aircraft and UTC times. Departure ATIS, weather and confirmed vIFF slot or clearance details appear when available; these are advisory, not ATC clearances.
- **Open booking:** review the vAMSYS booking, generate the SimBrief OFP, file the flight plan or cancel the booking. If no current booking is shown, use **Create booking**.
- **SimBrief / VDGS:** open SimBrief, or select **SimBrief OFP** when vAMSYS supplies the PDF. Supported desktop browsers can preview a vAMSYS- or SimBrief-hosted PDF in OPS and open it in a new tab from the preview; other devices and PDF hosts use the direct link. For VATSIM bookings, VDGS opens in a new tab to update TOBT and report ready at supported airports.

The overview refreshes every minute while visible, pauses while the OFP preview is open, and catches up when you return to it. Your tracked ground flight stays visible until confirmed take-off, even during taxi or the take-off roll. OPS then shows the earliest remaining valid booking. Untracked scheduled bookings remain eligible for four hours after STD while still current in vAMSYS. Availability depends on the airline enabling `NEXT` and your [booking access](#booking-access).

## `NEXT` bookings

If enabled:

1. Connect to Hoppie and fly on VATSIM or IVAO with the matching network ID in your vAMSYS profile. Send `NEXT ICAO` with the intended destination while airborne. If OPS asks you to verify your identity, open the airline's OPS home page, select **Sign in as pilot**, then **Authenticate** and grant access in vAMSYS. Resend the same command before landing.
2. Once OPS has verified your network ID on this leg, `NEXT` can continue after logging off ATC while still airborne. Keep Hoppie online on the same route; the network feed must be available and the callsign unclaimed. If verification is missing, log on to VATSIM or IVAO and retry. If your ID is missing or differs, use **Set network ID** on the pilot access page. See [vAMSYS network settings](https://vamsys.io/user/social).
3. Check the TELEX confirmation for the new callsign. OPS can book one flight per active leg. It uses the same aircraft and network, starting from your current destination 45 minutes after estimated gate arrival. vAMSYS assigns the callsign for the selected company route. If a request times out, check your bookings in vAMSYS before retrying.
4. Open the [booking and briefing](#booking-and-briefing) to prepare your new flight. Log on with the new callsign for the next departure.

Book manually after touchdown or when OPS replies `PLS BOOK MANUALLY.` If there is no company route, try another destination.

## Booking access

OPS saves your grant when `NEXT` is enabled and **Sign in to dispatch** grants the required scopes, unless you previously opted out. Pilots can authorize without staff access: select **Sign in as pilot** on the OPS home page or open `/vamsys` directly. Already signed-in staff can select **Pilot** in the navigation; authorized dispatchers and admins can return via the airline’s OPS button. Select **Reconnect** to renew an older grant. **Sign out** ends only the current pilot browser session, not the booking grant or any separate dispatcher session. Signing out of dispatch likewise leaves the booking grant available.

Turn off **Allow creation of vAMSYS bookings for me** in Personal settings, or select **Disconnect** on the pilot access page, to stop future bookings. OPS removes the saved booking grant and remembers the choice across sign-ins. Unchecking the Personal setting keeps your current dispatcher session signed in. Turn the checkbox back on or use **Authenticate** to grant access again. Disconnecting from the separate pilot access page may end dispatcher sessions that still reference the removed grant.

See [Data retention](database-upgrades.md#live-data-retention).

## Troubleshooting

If a reply is missing, check the Hoppie configuration, network affiliation, exact callsign, OPS station, client support for company TELEX and command availability. Allow time for delivery; do not resend repeatedly. See [Incoming message limits](technical-documentation.md#incoming-message-limits). Contact your airline's staff if the problem persists.
