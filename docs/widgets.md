# Website widgets

<img src="images/website-widgets.png" alt="Example Air live flights and events widgets at mobile width with fictional data" width="390">

*Live flights and events widgets at mobile width with example airline styling.*

Enable each widget in the OPS installation’s `.env`. Both are disabled in the example configuration. The enabled data is public. In the examples, replace `ops.example.com` with your OPS hostname.

| Widget | Enable with | JSON endpoint |
| --- | --- | --- |
| Company flights | `OPS_PUBLIC_FLIGHTS=1` | `/api.php?resource=flights` |
| Events | `OPS_PUBLIC_EVENTS=1` | `/api.php?resource=events` |

```html
<div id="va-ops-flights"></div>
<script src="https://ops.example.com/widgets/flights.js" defer></script>

<div id="va-ops-events"></div>
<script src="https://ops.example.com/widgets/events.js" defer></script>
```

The flight widget fetches data on load, every 60 seconds while visible, and when its tab becomes visible again. It uses the same gate times as the Flights list. The widget shows delays exceeding 15 minutes when a vAMSYS scheduled time is available. Callsigns link to VATSIM Radar or IVAO WebEye for live network flights, with vAMSYS as a fallback. Airports link to VATSIM Radar.

Events list visible upcoming and ongoing vAMSYS airline activities and link to Phoenix. Pilot-created personal rosters are excluded. Cron refreshes `data/events.json` at most every 15 minutes. A failed refresh keeps the last successful list. Website requests read the local snapshots.

## Public API

The endpoints in the table accept GET and HEAD and serve only enabled local snapshots. Custom clients can request the JSON from another origin. The public data excludes pilot account details, PIREPs, and TELEX. HTTP 404 indicates an unknown or disabled feed. HTTP 503 indicates unavailable data.

If your site uses a Content Security Policy, allow the OPS origin in its `script-src` and `connect-src`. For high-traffic sites, cache the API at the reverse proxy or CDN and limit requests to `/api.php` before they reach PHP. [API request limits](deployment.md#protect-private-files)

Use your site’s stylesheet. These examples can be used independently and keep the main columns visible on mobile.

## Flights CSS

```css
.va-ops-flights-results { overflow-x: auto; }
.va-ops-flights-table { width: 100%; border-collapse: collapse; }
.va-ops-flights-table th, .va-ops-flights-table td { padding: .4em .5em; text-align: start; }
.va-ops-flight-route { white-space: nowrap; }
.va-ops-flight-time { white-space: nowrap; }
.va-ops-flight-delay { color: var(--widget-delay-color, #b45b00); }

@media (max-width: 600px) {
    .va-ops-flight-time, .va-ops-flight-phase { display: none; }
    .va-ops-flights-table thead .va-ops-flight-aircraft span { display: none; }
    .va-ops-flights-table thead .va-ops-flight-aircraft::after { content: "A/C"; }
}
```

## Events CSS

Start and End take up only the space needed for their contents. The event name uses the remaining width. On mobile, the table shows the name and start date.

```css
#va-ops-events { overflow-x: auto; }
.va-ops-events-table { width: 100%; table-layout: auto; border-collapse: collapse; }
.va-ops-events-table th, .va-ops-events-table td {
    box-sizing: border-box;
    padding: .4em .5em;
    text-align: start;
    vertical-align: top;
}
.va-ops-event-title { overflow-wrap: anywhere; }
.va-ops-event-type { display: block; font-weight: normal; }
.va-ops-event-start, .va-ops-event-end { width: 1%; white-space: nowrap; }

@media (max-width: 600px) {
    .va-ops-event-end, .va-ops-event-clock { display: none; }
}
```
