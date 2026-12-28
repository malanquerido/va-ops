// ACARS & OPS Events Widget v1.1.0c
(() => {
    'use strict';

    const endpoint = new URL('../api.php?resource=events', document.currentScript.src);
    const columns = [['Event', 'title'], ['Start', 'start'], ['End', 'end']];

    function eventTime(utc) {
        if (!utc) return '—';
        const time = document.createElement('time');
        time.dateTime = utc;
        const clock = document.createElement('span');
        clock.className = 'va-ops-event-clock';
        clock.textContent = ' ' + utc.slice(11, 16).replace(':', '') + 'Z';
        time.append(utc.slice(0, 10), clock);
        return time;
    }

    function renderEvents(events) {
        const table = document.createElement('table');
        table.className = 'va-ops-events-table';
        table.setAttribute('aria-label', 'Airline events');
        const heading = table.createTHead().insertRow();
        for (const [label, field] of columns) {
            const cell = document.createElement('th');
            cell.scope = 'col';
            cell.className = 'va-ops-event-' + field;
            cell.textContent = label;
            heading.append(cell);
        }
        const body = table.createTBody();
        for (const event of events) {
            const row = body.insertRow();
            row.className = 'va-ops-event';
            const link = document.createElement('a');
            link.className = 'va-ops-event-link';
            link.href = event.url;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            link.textContent = event.title;
            const title = document.createElement('th');
            title.scope = 'row';
            title.className = 'va-ops-event-title';
            title.append(link);
            if (event.type) {
                const type = document.createElement('small');
                type.className = 'va-ops-event-type';
                type.textContent = ' (' + event.type + ')';
                title.append(type);
            }
            row.append(title);
            for (const field of ['start', 'end']) {
                const cell = row.insertCell();
                cell.className = 'va-ops-event-' + field;
                cell.append(eventTime(event[field]));
            }
        }
        return table;
    }

    async function mount() {
        const container = document.getElementById('va-ops-events');
        if (!container || container.dataset.vaOpsMounted) return;
        container.dataset.vaOpsMounted = 'true';
        const status = document.createElement('p');
        status.className = 'va-ops-events-status';
        status.setAttribute('role', 'status');
        status.textContent = 'Loading events…';
        container.replaceChildren(status);
        container.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(endpoint, { credentials: 'omit', signal: AbortSignal.timeout(10000) });
            if (!response.ok) throw new Error('Events feed unavailable');
            const data = await response.json();
            if (data.events.length) {
                container.append(renderEvents(data.events));
            }
            status.textContent = data.status === 'stale' ? 'Events may be out of date.'
                : (data.events.length ? '' : 'No upcoming or ongoing events.');
            status.hidden = status.textContent === '';
        } catch {
            status.textContent = 'Events temporarily unavailable.';
        } finally {
            container.removeAttribute('aria-busy');
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', mount, { once: true });
    } else {
        mount();
    }
})();
