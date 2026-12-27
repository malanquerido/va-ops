// ACARS & OPS Flights Widget v1.0.2
(() => {
    'use strict';

    const endpoint = new URL('../api.php?resource=flights', document.currentScript.src);
    const columns = [
        ['Callsign', 'callsign'],
        ['Route', 'route'],
        ['Aircraft', 'aircraft'],
        ['Time', 'time'],
        ['Phase', 'phase'],
    ];

    function externalLink(label, url, description) {
        if (!url) return label;
        const link = document.createElement('a');
        link.className = 'va-ops-flight-link';
        link.href = url;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.textContent = label;
        link.setAttribute('aria-label', description);
        return link;
    }

    function callsignContent(flight) {
        const links = flight.tracking_links;
        if (links?.vatsim) {
            return externalLink(flight.callsign, links.vatsim, 'Track ' + flight.callsign + ' on VATSIM Radar');
        }
        if (links?.ivao) {
            return externalLink(flight.callsign, links.ivao, 'Track ' + flight.callsign + ' on IVAO WebEye');
        }
        return externalLink(flight.callsign, links?.vamsys, 'Track ' + flight.callsign + ' on vAMSYS');
    }

    function airportLink(icao, role) {
        if (!icao) return '—';
        const url = new URL('https://vatsim-radar.com/');
        url.searchParams.set('airport', icao);
        return externalLink(icao, url.href, role + ' airport ' + icao + ' on VATSIM Radar');
    }

    function timeContent(flight) {
        const times = [];
        for (const time of [flight.departure_time, flight.arrival_time]) {
            if (!time) continue;
            const line = document.createElement('div');
            line.textContent = time.kind + ' ' + time.utc;
            if (time.observed) {
                line.title = time.kind === 'ATD' ? 'Departure estimated from the first observed movement or take-off' : 'First observed on the ground at the destination';
            }
            if (Number.isInteger(time.delay_minutes) && time.delay_minutes > 0) {
                const delay = document.createElement('small');
                delay.className = 'va-ops-flight-delay';
                delay.textContent = ' +' + time.delay_minutes + ' min';
                line.append(delay);
            }
            times.push(line);
        }
        return times.length ? times : ['—'];
    }

    function columnClass(field) {
        return 'va-ops-flight-' + field + (field === 'time' ? ' va-ops-flight-arrival-time' : '');
    }

    function renderFlights(flights) {
        const table = document.createElement('table');
        table.className = 'va-ops-flights-table';
        table.setAttribute('aria-label', 'Company flights');
        const heading = table.createTHead().insertRow();
        for (const [label, field] of columns) {
            const cell = document.createElement('th');
            cell.scope = 'col';
            cell.className = columnClass(field);
            if (field === 'aircraft') {
                const title = document.createElement('span');
                title.textContent = label;
                cell.setAttribute('aria-label', label);
                cell.append(title);
            } else {
                cell.textContent = label;
            }
            heading.append(cell);
        }
        const body = table.createTBody();
        for (const flight of flights) {
            const row = body.insertRow();
            row.className = 'va-ops-flight';
            const values = [
                [callsignContent(flight)],
                [airportLink(flight.departure, 'Departure'), ' → ', airportLink(flight.arrival, 'Arrival')],
                [flight.aircraft || '—'],
                timeContent(flight),
                [flight.phase || '—'],
            ];
            for (const [index, [, field]] of columns.entries()) {
                const cell = document.createElement(index === 0 ? 'th' : 'td');
                if (index === 0) cell.scope = 'row';
                cell.className = columnClass(field);
                cell.append(...values[index]);
                row.append(cell);
            }
        }
        return table;
    }

    function mount() {
        const container = document.getElementById('va-ops-flights');
        if (!container || container.dataset.vaOpsMounted) return;
        container.dataset.vaOpsMounted = 'true';

        const status = document.createElement('p');
        status.className = 'va-ops-flights-status';
        status.setAttribute('role', 'status');
        status.textContent = 'Loading company flights…';
        const results = document.createElement('div');
        results.className = 'va-ops-flights-results';
        container.replaceChildren(status, results);

        let pending = false;
        let rendered = '';

        function show(message, flights = []) {
            if (status.textContent !== message) status.textContent = message;
            status.hidden = message === '';
            const next = JSON.stringify(flights);
            if (next !== rendered) {
                results.replaceChildren(...(flights.length ? [renderFlights(flights)] : []));
                rendered = next;
            }
        }

        async function refresh() {
            if (document.hidden || pending) return;
            pending = true;
            container.setAttribute('aria-busy', 'true');
            try {
                const response = await fetch(endpoint, { credentials: 'omit', signal: AbortSignal.timeout(10000) });
                if (!response.ok) throw new Error('Flight feed unavailable');
                const data = await response.json();
                const partial = data.status === 'partial';
                const notice = partial ? 'Some flight data is temporarily unavailable.' : '';
                const empty = partial ? 'No company flights in the available data.' : 'No company flights.';
                show([data.flights.length ? '' : empty, notice].filter(Boolean).join(' '), data.flights);
            } catch {
                show('Flight data temporarily unavailable.');
            } finally {
                container.removeAttribute('aria-busy');
                pending = false;
            }
        }

        refresh();
        setInterval(refresh, 60000);
        document.addEventListener('visibilitychange', refresh);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', mount, { once: true });
    } else {
        mount();
    }
})();
