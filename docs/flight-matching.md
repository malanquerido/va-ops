# Flight identity in OPS

A booking ID identifies a leg. A network session identifies a connection. A Hoppie callsign identifies a recipient on one network. A display link alone grants no permission to send.

## Initial association

1. Keep VATSIM and IVAO separate. Prefer the booking's selected network.
2. Lead with the confirmed ATC callsign. Use the booked alias only when it alone is reachable and unclaimed.
3. Pair two live parked bookings after two observations within 11.2 m with identical route, type and nonempty registration. Keep scheduled bookings separate.
4. At the stand, allow a different callsign or a different type, never both.
5. Require the same origin and destination before departure. Once airborne, follow confirmed ATC changes. Treat ZZZZ as unknown.
6. A stationary planless ATC namesake within 11.2 m is provisional.
7. A valid plan may finish that association during taxi.
8. The same applies in flight with continuity of pilot and session.

## Continuity

9. A known pilot can reconnect to the same leg without another position check.
10. Follow that pilot across callsign changes. Protect the old alias against reuse.
11. A different pilot ID requires a confirmed shared crew, same callsign, route and type within 10 NM.
12. Recheck a changed SI flight ID using the ground or airborne rules below.
13. A planless reconnect remains provisional.
14. Expire confirmation after 24 hours without contact or at the end of the leg.
15. Switching ATC networks requires 120 seconds of verified absence and two observations of the matching flight within 10 NM. An outage proves nothing.
16. Start each new booking afresh. After landing wait for renewed inbound contact.
17. Apply SI checks to standalone ATC flights too.
18. Leave ambiguous candidates separate. While a unique pair waits for another position update, show one card with a yellow question mark. This display does not link histories or authorize TELEX.
19. During pushback and taxi, match vAMSYS to the selected VATSIM or IVAO session while both are on the ground before take-off. Require identical callsign, origin, destination and aircraft type. Confirm after two consecutive unambiguous fixes within 100 m during reported pushback or 250 m during taxi at least 60 seconds apart. A taxi stop or return to the stand follows the same rule. A conflicting or ambiguous fix resets the check.
20. Show both pilots without guessing CM1 or CM2.

## First contact in flight

Require three distinct observations over at least two minutes within 10 NM for both ATC and SI. Both sources must show the aircraft airborne. For ATC, require the selected network, identical callsign, origin, destination and type, and at most 1,000 ft vertical separation. A competing ATC callsign on the other network prevents confirmation. Confirmed reconnects and diversions retain their own rules.

## SI and destination changes

A unique scheduled booking may preview a fresh SI session with matching callsign, origin and type before SI reports its destination. Evidence of flight prevents this preview. Keep the booked destination and Scheduled phase until SI supplies a plan. Recheck on each refresh and separate conflicting plans. The preview does not authorize dispatch.

SI reports airspeed, which can reflect wind at the stand. With nonzero airspeed, OPS looks for fixes within 3 m of the first ground position over at least 60 seconds in the same SI session. A gap over 180 seconds restarts this check. Movement beyond 3 m counts as leaving the stand even at zero airspeed.

For live flights, require a unique callsign or confirmed alias, matching origin and compatible type. Ignore SI registration. A missing destination is acceptable. A conflicting plan breaks the link. A confirmed session stays linked if its destination or position goes missing.

21. A parked SI aircraft at zero airspeed can match immediately within 25 m on first contact. On the ground after movement or a change of SI session, require two fresh observations at least 60 seconds apart. Allow 25 m if either feed still shows the aircraft at the stand, 100 m during reported pushback, 250 m during taxi and 10 NM if both show it airborne. Standalone VATSIM and IVAO tracks use the taxi limit when the feed cannot distinguish pushback from taxi. A taxi stop does not reset movement. Only SI accepts these variant pairs in either direction for previews and confirmed links — A319/A19N, A320/A20N, A321/A21N, B738/B38M and B739/B39M. The booked designator remains authoritative.
22. Accept an uncontested booked or confirmed ATC alias.
23. Accept the original or confirmed diversion destination.
24. Keep the last confirmed diversion during ZZZZ and suspend destination messages.
25. Returning to the original restores schedule comparisons.
26. Change arrival advice and stand context on confirmation. No separate diversion message.
27. Show the first change immediately. Require a second fresh observation before dispatch.
28. Compare against the last arrival sent, including returns to the original.

## Delivery and turnaround

29. When only a conflicting old alias is online for two minutes, suppress normal delivery and allow one neutral SYSINFO subject to contact and settings.
30. Prefer ATC when both aliases are online.
31. Keep Arrived while the same network session and plan remain.
32. Show a new Preflight separately until the plan changes.
33. Release the old leg on a new plan, including without a new booking.
34. Before first movement, one unambiguous exact parked match suffices at 0 kt within 11.2 lateral metres. Require two observations for an alias or type discrepancy.

## Using a confirmed match

`Flight` projects the cached row for Flights, FLT INFO and the public feed using the available sources. Pilot briefings and automatic notices look up the same vAMSYS booking by ID. A confirmed diversion replaces the destination and clears the old arrival forecast. The second shared cockpit booking is excluded from automatic dispatch.

`RecipientResolver` keeps the ATC callsign for operational lookups and selects the delivery address from the worker's cached Hoppie presence on the relevant network. For flight-specific requests an ambiguous address, a blocked leg or a stale alias produces `CHECK ACTIVE FLIGHT`. Only an unknown address can fall back to a standalone plan lookup where supported.

## Operational flight records

ACARS migration 002 adds an internal flight ID. The worker stores source sessions, callsigns, route endpoints and the diversion destination. It keeps positions in the live cache. A scheduled booking stays separate from a network track during provisional matching. When the matcher confirms a group, OPS consolidates its source references and messages, including both shared cockpit bookings.

A new booking or a changed departure on a continuous ATC connection starts a separate leg. A reconnect needs a surviving identifier such as a confirmed booking. A Hoppie callsign alone cannot carry history across sessions. A flight with no remaining messages is eligible for daily cleanup after 48 hours of inactivity.

The worker logs inbound messages before processing feeds. Only messages from that polling pass can acquire a flight reference when routing is resolved. Unassigned and pre-upgrade messages stay in ACARS. FLT INFO links, composer history and draft checks use the stored ID. A changed or unavailable flight blocks retries of previously associated messages until the original flight is confirmed or the retry window expires.
