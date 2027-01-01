# Flight identity in OPS

A booking ID identifies a leg. A network session identifies a connection. A Hoppie callsign identifies a recipient on one network. A display link alone grants no permission to send.

## First contact

OPS keeps VATSIM and IVAO separate. The network selected in vAMSYS determines which one can match. Without a selection, all enabled ATC feeds must be current and only one flight may qualify. SI stays separate if it could belong to either flight.

A yellow question mark identifies a possible match while OPS waits for more data. The list can show one card, but histories remain separate. A conflicting update cancels the preview. A scheduled booking can preview ground traffic before Pegasus starts, including SI with a matching callsign, origin and type but no destination.

| Phase | Maximum lateral distance | Confirmation |
|---|---|---|
| Stand | 11.2 m, or 25 m for SI | One exact stationary match |
| Reported pushback | 100 m | Two updates over at least 60 seconds |
| Taxi before take-off, including stops | 250 m | Two updates over at least 60 seconds |
| Both airborne | 10 NM | Three updates over at least 120 seconds |

- At the stand, either callsign or type may differ after two observations over at least 60 seconds. A planless ATC connection with the same callsign within 11.2 m is provisional. Filing a plan starts a fresh check.
- SI airspeed can reflect wind. With nonzero airspeed OPS checks for positions within 3 m of the first fix over at least 60 seconds. A gap over 180 seconds restarts the check. Movement beyond 3 m counts even at zero airspeed.
- An SI track can appear with a callsign and route while its status is blank. If the callsign, origin and type agree and the destination is compatible, a unique scheduled booking can preview this track when there is no evidence it is airborne. The same SI session can stay provisional while Pegasus starts and has yet to report a position. Confirmation still requires live position evidence.
- Once either aircraft moves, both need the same callsign, origin and compatible type. OPS accepts A319/A19N, A320/A20N, A321/A21N, B738/B38M and B739/B39M. SI registration is optional. Ground destinations must agree when reported. SI may omit its destination.
- In flight, altitude and destination may differ. A third source can match either confirmed source, but must stay within range of the same one throughout confirmation.

## Continuity and diversions

A known ATC pilot can reconnect or change callsign on the same leg. A changed SI session requires a fresh check. Switching ATC networks requires 120 seconds of verified absence and two observations of the matching flight within 10 NM. Confirmation expires at the end of the leg or after 24 hours without contact.

When a confirmed source stops reporting fresh positions, Flights and FLT INFO keep the group together and mark the affected source with a yellow question mark. This also covers a booking briefly omitted from an otherwise healthy vAMSYS flight map. The next fresh report for the same flight clears the warning. TELEX routing and `NEXT` still require the usual live evidence. Conflicting evidence, such as a different pilot or a new leg, can separate the tracks.

OPS marks an ATC connection offline once successful feed snapshots spanning at least two minutes omit it. Repeated VATSIM snapshots with the same publication timestamp do not advance that interval. A feed outage resets the interval. The confirmed match remains available for a reconnect on the same leg.

Three airborne readings more than 10 NM apart over at least two minutes trigger a yellow position warning. The flight stays linked and delivery rules remain unchanged. A fresh fix within range clears the warning.

A concrete ATC destination takes priority. OPS displays changes immediately and waits for a second fresh report before updating arrival advice and connections. During an ATC outage OPS retains the last confirmed destination. With no ATC connection or a destination of `ZZZZ`, two fresh SI reports can confirm a diversion. Returning to the original destination restores schedule comparisons.

## Shared cockpit and turnaround

Scheduled bookings stay separate. Two parked live bookings with identical route, type and nonempty registration can link after two observations within 11.2 m. OPS shows both pilots without assigning crew roles. A handover to another pilot ID requires a confirmed shared crew, the same callsign, route and type within 10 NM.

After landing, the same session and flight plan remain Arrived. A new Preflight stays separate until the plan changes. A new plan releases the old leg even without a new booking. Automatic messages require renewed contact after landing.

## Using a confirmed match

Flights, FLT INFO, and the public feed use the available sources for the cached flight. Pilot briefings and automatic notices use the same vAMSYS booking. A confirmed diversion replaces the destination and clears the old arrival forecast. Automatic dispatch uses the primary booking for a shared cockpit.

OPS uses the ATC callsign for operational lookups and selects the delivery address from the latest cached Hoppie presence on the relevant network. For flight-specific requests an ambiguous address, a blocked leg or a stale alias produces `CHECK ACTIVE FLIGHT`. Only an unknown address can fall back to a standalone plan lookup where supported.

After a VATSIM or IVAO disconnect, a fresh vAMSYS airborne leg can retain its established Hoppie address. OPS checks that address on the same Hoppie route with the regular worker ping and pauses flight-linked delivery if the ping stops confirming it, the ATC feed is unavailable, or another flight claims the address. Manual TELEX and `ARRINFO` can continue on the retained address. `NEXT` can also continue if OPS previously cross-checked the live network ID for this leg with the ID on the pilot's vAMSYS account and the same grant is still valid. OPS expires the cached verification after 24 hours.

## Operational flight records

OPS associates source sessions, callsigns, route endpoints, and the diversion destination with the same flight record. Positions stay in the live cache. A scheduled booking stays separate from a network track during provisional matching. When OPS confirms a group, it brings the source references and messages together, including both shared cockpit bookings.

A new booking or a changed departure on a continuous ATC connection starts a separate leg. A reconnect needs a surviving identifier such as a confirmed booking. A Hoppie callsign alone cannot carry history across sessions. A flight with no remaining messages is eligible for daily cleanup after 48 hours of inactivity.

The worker logs inbound messages before processing feeds. Only messages from that polling pass can acquire a flight reference when routing is resolved. Composer history and draft checks use the stored ID. The ACARS callsign opens the associated active flight when available. It can also open the current live flight on the message's network, marked **Open current FLT INFO**. This link leaves the message's flight association intact. A changed or unavailable flight blocks retries of previously associated messages until the original flight is confirmed or the retry window expires.
