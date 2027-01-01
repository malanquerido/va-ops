const board = document.querySelector('#messages-dashboard');
const composerHost = document.querySelector('#composer-host');
const activeFlightsPanel = document.querySelector('[data-active-flights]');
const acarsAlerts = board ?? document.querySelector('[data-acars-alerts]');
const telexWarning = document.querySelector('[data-telex-warning]');
const dataHealthWarning = document.querySelector('[data-data-health]');
const pageActionNotice = document.querySelector('[data-action-notice]');
const opsNavigation = document.querySelector('[data-ops-navigation]');
const navUnread = opsNavigation?.querySelector('[data-nav-unread]');
const navPireps = opsNavigation?.querySelector('[data-nav-pireps]');
const pageTitle = document.title;
let latestNotification = Number(acarsAlerts?.dataset.latest ?? 0);
let latestMessage = Number(board?.dataset.latestMessage ?? 0);
let updatePending = false;
let readRevision = 0;
let composerRequest;
let flightListingRequest;
let flightListingRevision = 0;
const pendingReads = new Map();
const pendingResends = new Set();
const pendingDeletes = new Set();
const pendingDelays = new Set();
const resendSubmissions = new Map();
let notificationWorker;
let viewRevision = 0;
let filterTimer;
let listingRequest;

function registerNotificationWorker() {
    notificationWorker ??= navigator.serviceWorker.register(document.body.dataset.notificationWorker)
        .then(() => navigator.serviceWorker.ready)
        .catch(error => {
            notificationWorker = undefined;
            throw error;
        });
    return notificationWorker;
}

function inQuietHours(start, end, date = new Date()) {
    if (!start || !end || start === end) return false;
    const time = [date.getHours(), date.getMinutes()].map(part => String(part).padStart(2, '0')).join(':');
    return start < end ? time >= start && time < end : time >= start || time < end;
}

function notifyNewMessage(id, preferences) {
    if (id <= latestNotification) return;
    latestNotification = id;
    if (!preferences.systemAlerts || !('Notification' in window) || !('serviceWorker' in navigator)
        || Notification.permission !== 'granted' || inQuietHours(preferences.quietStart, preferences.quietEnd)) {
        return;
    }
    registerNotificationWorker().then(worker => worker.showNotification(`New message in ${pageTitle}`, {
        body: 'Open OPS to read the message.',
        tag: `ops-message-${id}`,
    })).catch(() => {
        // In-page alerts remain available if the browser cannot show a system notification.
    });
}

function initNotificationSettings(button) {
    const status = document.querySelector('[data-notification-status]');
    const checkbox = document.querySelector('input[name="setting"][value="system_alerts"]').form.elements.enabled;
    const supported = 'Notification' in window && 'serviceWorker' in navigator;
    const updateStatus = () => {
        const permission = supported ? Notification.permission : 'unsupported';
        button.disabled = permission !== 'default';
        status.textContent = {
            default: 'Allow notifications in your browser to use this option on this device.',
            granted: 'This device allows system notifications.',
            denied: 'This device blocks notifications. You can change that in your browser settings.',
            unsupported: 'This browser does not support system notifications here.',
        }[permission];
        button.dataset.disabledReason = status.textContent;
    };
    updateStatus();
    button.addEventListener('click', async () => {
        const report = beginActionFeedback(pageActionNotice, 'Requesting notification permission…');
        button.dataset.disabledReason = 'Respond to the browser’s notification permission prompt first.';
        button.disabled = true;
        try {
            if (await Notification.requestPermission() === 'granted') {
                await registerNotificationWorker();
                report('success', 'Notification permission granted.');
                if (!checkbox.checked) {
                    checkbox.click();
                }
            } else {
                report('error', 'Your browser did not grant notification permission.');
            }
            updateStatus();
        } catch {
            button.disabled = false;
            report('error', 'Could not enable device notifications.');
        }
    });
}

function initTemplateEditor(form) {
    const list = form.querySelector('[data-template-list]');
    const remove = form.querySelector('[data-delete-template]');
    const setBody = initTelexEditor(form.elements.body);
    const showTemplate = () => {
        const option = list.selectedOptions[0];
        const existing = option.value !== '0';
        form.elements.template_id.value = option.value;
        form.elements.title.value = existing ? option.textContent : '';
        setBody(existing ? option.dataset.text : '');
        remove.hidden = !existing;
    };
    list.addEventListener('change', showTemplate);
}

function setPreviewExpanded(box, expanded) {
    const button = box.querySelector('[data-telex-toggle]');
    button.setAttribute('aria-expanded', String(expanded));
    button.setAttribute('aria-label', expanded ? 'Collapse message' : 'Expand message');
    const preview = box.querySelector('[data-telex-preview]');
    const original = box.querySelector('[data-telex-original]');
    preview.classList.toggle('is-expanded', expanded);
    if (original) {
        original.hidden = !expanded;
        preview.hidden = expanded;
    }
}

function refreshPreviews(root, expandAll = false) {
    for (const box of root.querySelectorAll('[data-telex-message]')) {
        const button = box.querySelector('[data-telex-toggle]');
        if (button.getAttribute('aria-expanded') === 'false') {
            const preview = box.querySelector('[data-telex-preview]');
            const body = preview.firstElementChild;
            const overflow = body.scrollHeight > body.clientHeight + 1;
            preview.toggleAttribute('data-overflow', overflow);
            button.hidden = !overflow && !box.querySelector('[data-telex-original]');
            if (expandAll && !button.hidden) setPreviewExpanded(box, true);
        }
    }
    if (board) {
        const buttons = [...board.querySelectorAll('[data-telex-toggle]:not([hidden])')];
        const expanded = buttons.length > 0 && buttons.every(button => button.getAttribute('aria-expanded') === 'true');
        const label = expanded ? 'Collapse all messages' : 'Expand all messages';
        for (const button of board.querySelectorAll('[data-expand-all]')) {
            button.hidden = buttons.length === 0;
            button.setAttribute('aria-expanded', String(expanded));
            button.setAttribute('aria-label', label);
            button.title = label;
        }
    }
}

function showNavigationBadge(badge, description) {
    if (!badge) return;
    badge.hidden = !description;
    const link = badge.closest('a');
    if (description) {
        link.setAttribute('aria-label', description);
        link.title = description;
    } else {
        link.removeAttribute('aria-label');
        link.removeAttribute('title');
    }
}

function showPendingPireps(pending) {
    if (typeof pending !== 'boolean') return;
    showNavigationBadge(navPireps, pending ? 'PIREPs, reports awaiting review' : '');
}

function showUnread(count) {
    if (!Number.isInteger(count)) return;
    if (navUnread) {
        navUnread.textContent = count > 99 ? '99+' : String(count);
        showNavigationBadge(navUnread, count > 0 ? `ACARS, ${count} unread TELEX ${count === 1 ? 'message' : 'messages'}` : '');
    }
    if (!acarsAlerts) return;
    const notice = board?.querySelector('[data-message-notice]');
    const label = count === 1 ? '1 unread message' : `${count} unread messages`;
    if (notice) {
        notice.hidden = count === 0;
        notice.textContent = count > 0 ? label + ' across all pages' : '';
    }
    document.title = count > 0 && acarsAlerts.dataset.alerts === '1' ? `${label} · ${pageTitle}` : pageTitle;
}

async function jsonRequest(url, options = {}) {
    const response = await fetch(url, { ...options, headers: { Accept: 'application/json' } });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
        const message = typeof data?.message === 'string' && data.message.trim();
        throw new Error(message || `OPS could not complete the request (HTTP ${response.status}).`, { cause: data });
    }
    return data;
}

async function sendTelex(url, body) {
    const data = await jsonRequest(url, { method: 'POST', body });
    if (typeof data?.success !== 'boolean') throw new Error('Could not confirm TELEX delivery.');
    return data;
}

function sendErrorMessage(error) {
    return error instanceof TypeError ? 'Could not reach OPS. Delivery is unconfirmed.' : error.message;
}

function setResendPending(button, pending) {
    button.disabled = pending;
    if (pending) button.setAttribute('aria-busy', 'true');
    else button.removeAttribute('aria-busy');
}

async function resendTelex(button) {
    const id = button.dataset.resendId;
    if (button.disabled || pendingResends.has(id)) return;
    if (!window.confirm(`Do you really want to resend this TELEX to ${button.dataset.callsign}?`)) return;
    const body = new URLSearchParams({
        action: 'resend',
        csrf: board.dataset.csrf,
        message_id: id,
        submission: resendSubmissions.get(id) ?? button.dataset.submission,
    });
    const url = new URL(window.location.href);
    url.searchParams.delete('action');
    pendingResends.add(id);
    setResendPending(button, true);
    const report = beginActionFeedback(pageActionNotice, 'Resending TELEX…');
    let result;
    try {
        result = await sendTelex(url, body);
    } catch (error) {
        result = { success: false, message: sendErrorMessage(error) };
    } finally {
        pendingResends.delete(id);
        setResendPending(button, false);
    }
    result.submission ??= body.get('submission');
    resendSubmissions.set(id, result.submission);
    const current = button.isConnected ? button : board.querySelector(`[data-resend-id="${id}"]`);
    if (current) setResendPending(current, false);
    report(result.success ? 'success' : 'error', result.message ||
        (result.success ? 'TELEX resent.' : 'Could not resend the TELEX.'));
    if (result.success) void pollMessages(true);
}

async function updateDelay(button) {
    const id = button.closest('tr').dataset.messageId;
    if (pendingDelays.has(id)) return;
    const group = button.closest('[data-delay-revision]');
    const body = new URLSearchParams({ action: 'delay', command: button.dataset.delayAction,
        csrf: board.dataset.csrf, message_id: id, revision: group.dataset.delayRevision });
    pendingDelays.add(id);
    readRevision++;
    for (const control of group.querySelectorAll('button')) control.disabled = true;
    const report = beginActionFeedback(pageActionNotice, 'Updating delay report…');
    try {
        const data = await jsonRequest(window.location.pathname, { method: 'POST', body });
        if (!data?.saved) throw new Error('Could not confirm the update.');
        report('success', 'Delay report updated.');
    } catch (error) {
        report('error', error instanceof TypeError ? 'Could not confirm the update.' : error.message);
    } finally {
        pendingDelays.delete(id);
        for (const control of group.querySelectorAll('button')) control.disabled = false;
        void pollMessages(true);
    }
}

async function deleteMessage(button) {
    const id = button.dataset.deleteMessage;
    if (pendingDeletes.has(id) || !window.confirm(
        'Permanently delete this message from the OPS log? A message that has already been sent cannot be unsent.'
    )) return;
    const body = new URLSearchParams({ action: 'delete_message', csrf: board.dataset.csrf, message_id: id });
    pendingDeletes.add(id);
    readRevision++;
    button.disabled = true;
    const report = beginActionFeedback(pageActionNotice, 'Deleting from the OPS log…');
    let deleted = false;
    try {
        const data = await jsonRequest(window.location.pathname, { method: 'POST', body });
        if (typeof data?.unread !== 'number') throw new Error('Could not confirm message deletion.');
        board.querySelector(`tr[data-message-id="${id}"]`)?.remove();
        resendSubmissions.delete(id);
        showUnread(data.unread);
        deleted = true;
        report('success', 'Removed from the OPS log.');
    } catch (error) {
        report('error', error instanceof TypeError ? 'Could not confirm message deletion.' : error.message);
    } finally {
        pendingDeletes.delete(id);
        readRevision++;
        const current = board.querySelector(`[data-delete-message="${id}"]`);
        if (current) current.disabled = false;
        if (deleted) void pollMessages(true);
    }
}

function showMessageReadState(id, unread) {
    const toggle = board?.querySelector(`[data-read-toggle="${id}"]`);
    if (!toggle) return;
    const row = toggle.closest('tr');
    if (unread) row.dataset.unreadId = id;
    else delete row.dataset.unreadId;
    row.querySelector('.unread-label').hidden = !unread;
    toggle.textContent = unread ? 'Mark read' : 'Mark unread';
}

async function toggleMessageRead(button) {
    const id = button.dataset.readToggle;
    if (pendingReads.has(id)) return;
    const unread = !button.closest('tr').dataset.unreadId;
    pendingReads.set(id, unread);
    readRevision++;
    button.setAttribute('aria-disabled', 'true');
    showMessageReadState(id, unread);
    const body = new URLSearchParams({ action: unread ? 'unread' : 'read', csrf: board.dataset.csrf, message_id: id });
    try {
        const data = await jsonRequest(window.location.pathname, { method: 'POST', body });
        if (typeof data?.unread !== 'number') throw new Error('Could not update read status.');
        showMessageReadState(id, unread);
        if (pendingReads.size === 1) showUnread(data.unread);
    } catch (error) {
        showMessageReadState(id, !unread);
        beginActionFeedback(pageActionNotice)('error', error instanceof TypeError ? 'Could not update read status.' : error.message);
    } finally {
        pendingReads.delete(id);
        readRevision++;
        const current = board.querySelector(`[data-read-toggle="${id}"]`);
        current?.removeAttribute('aria-disabled');
        if (pendingReads.size === 0) void pollMessages(new URL(window.location.href).searchParams.get('type') === 'unread');
    }
}

function pageDestination(select) {
    const url = new URL(select.dataset.pageUrl, window.location.href);
    url.searchParams.set(select.name, select.value);
    select.value = select.dataset.currentPage;
    return url;
}

function focusDashboard(dashboard) {
    dashboard.querySelector('h2').focus({ preventScroll: true });
    dashboard.scrollIntoView({ block: 'start' });
}

function appendOlderRows(list, rows, id, focus = true) {
    const seen = new Set(Array.from(list.querySelectorAll(':scope > tr'), row => row.dataset[id]));
    const older = rows.filter(row => {
        const key = row.dataset[id];
        if (seen.has(key)) return false;
        seen.add(key);
        return true;
    });
    list.append(...older);
    if (focus && older.length) {
        older[0].tabIndex = -1;
        older[0].focus({ preventScroll: true });
    }
    return older.length > 0;
}

function initComposerHistory(dialog) {
    const history = dialog.querySelector('[data-composer-history]');
    if (!history) return () => {};
    const list = history.querySelector('tbody');
    const more = history.querySelector('[data-history-more]');
    const notice = dialog.querySelector('[data-action-notice]');
    let loading = false;
    let refreshPending = false;
    async function load(append = false) {
        if (loading) {
            if (!append) refreshPending = true;
            return;
        }
        loading = true;
        more.disabled = true;
        history.setAttribute('aria-busy', 'true');
        const report = append ? beginActionFeedback(notice, 'Loading messages…') : null;
        try {
            const data = await jsonRequest(append ? more.dataset.historyMore : history.dataset.url);
            if (typeof data?.rows !== 'string' || (data.more !== null && typeof data.more !== 'string')) {
                throw new Error('Could not load conversation history.');
            }
            if (!dialog.isConnected) return;
            const page = document.createElement('tbody');
            page.innerHTML = data.rows;
            const existing = new Map(Array.from(list.querySelectorAll('[data-message-id]'), row => [row.dataset.messageId, row]));
            const rows = [...page.rows].filter(row => row.dataset.messageId);
            if (rows.length) list.querySelector('.empty-messages')?.parentElement.remove();
            if (append) {
                appendOlderRows(list, rows, 'messageId');
            } else {
                for (const row of rows) existing.get(row.dataset.messageId)?.remove();
                list.prepend(...rows);
            }
            if (append || existing.size === 0) {
                more.dataset.historyMore = data.more ?? '';
                more.hidden = data.more === null;
            }
            report?.('');
        } catch (error) {
            if (dialog.isConnected) {
                const message = error instanceof TypeError ? 'Could not load conversation history.' : error.message;
                (report ?? beginActionFeedback(notice))('error', message);
            }
        } finally {
            history.removeAttribute('aria-busy');
            more.disabled = false;
            loading = false;
            if (refreshPending && dialog.isConnected) {
                refreshPending = false;
                void load();
            }
        }
    }
    more.addEventListener('click', () => load(true));
    return () => load();
}

function initComposer(dialog) {
    const form = dialog.querySelector('form');
    const editor = form.elements.message;
    const template = form.querySelector('[data-template]');
    const insert = form.querySelector('[data-insert]');
    const notice = dialog.querySelector('[data-action-notice]');
    const refreshHistory = initComposerHistory(dialog);
    const setBody = initTelexEditor(editor);
    dialog.querySelector('[data-close-dialog]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('cancel', event => {
        if (form.getAttribute('aria-busy') === 'true') event.preventDefault();
    });
    dialog.addEventListener('close', () => dialog.remove());
    const updateInsert = () => {
        insert.disabled = !template.value;
        if (insert.disabled) {
            insert.dataset.disabledReason = 'Choose a TELEX template before inserting it.';
        } else {
            delete insert.dataset.disabledReason;
        }
    };
    updateInsert();
    template.addEventListener('change', updateInsert);
    insert.addEventListener('click', () => {
        const inserted = setBody(template.selectedOptions[0].dataset.text);
        beginActionFeedback(notice)(inserted ? '' : 'error', inserted ? '' : 'This template is too long for the delivery route.');
        editor.focus();
    });
    form.addEventListener('reset', event => {
        event.preventDefault();
        setBody('');
        beginActionFeedback(notice);
        editor.focus();
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (form.getAttribute('aria-busy') === 'true') return;
        normalizeTelexField(editor);
        const body = new FormData(form);
        const limit = editor.maxLength;
        const message = wrapTelex(editor.value.replace(/^\n+|\n+$/g, ''), editor.cols);
        if (!message.trim() || message.length > limit || /[^\x20-\x7e\n]/.test(message)) {
            beginActionFeedback(notice)('error', `Enter between 1 and ${limit} characters in the message body using plain ASCII.`);
            return;
        }
        body.set('message', message);
        const controls = [...dialog.querySelectorAll('button:not(.action-toast-close, [data-history-more]), input, select, textarea')]
            .filter(control => !control.disabled);
        const sendButton = form.querySelector('[type="submit"]');
        controls.forEach(control => { control.disabled = true; });
        form.setAttribute('aria-busy', 'true');
        sendButton?.setAttribute('aria-busy', 'true');
        const report = beginActionFeedback(notice, 'Sending TELEX…');
        try {
            const result = await sendTelex(form.getAttribute('action'), body);
            report(result.success ? 'success' : 'error',
                result.message || (result.success ? 'TELEX sent.' : 'Could not send the TELEX.'));
            if (result.submission) form.elements.submission.value = result.submission;
            if (result.success) {
                if (board && Number(dialog.dataset.reply) > 0) {
                    readRevision++;
                    showMessageReadState(dialog.dataset.reply, false);
                    if (typeof result.unread === 'number') showUnread(result.unread);
                }
                setBody('');
                void refreshHistory();
                void pollMessages(true);
            }
        } catch (error) {
            report('error', sendErrorMessage(error));
        } finally {
            controls.forEach(control => { control.disabled = false; });
            sendButton?.removeAttribute('aria-busy');
            form.removeAttribute('aria-busy');
        }
    });
    dialog.showModal();
}

function loadFlightWeather(dialog, briefingUrl) {
    const fields = dialog.querySelectorAll('[data-metar]');
    if (!fields.length) return;
    const controller = new AbortController();
    dialog.addEventListener('close', () => controller.abort(), { once: true });
    const requests = new Map();
    for (const field of fields) {
        const station = field.dataset.metar;
        if (!requests.has(station)) {
            const url = new URL(briefingUrl);
            url.searchParams.set('action', 'flight-weather');
            url.searchParams.set('station', station);
            requests.set(station, jsonRequest(url, { signal: controller.signal }).catch(() => null));
        }
        requests.get(station).then(data => {
            if (controller.signal.aborted || !dialog.open) return;
            const report = data?.report;
            const unavailable = `${station} WX UNAVAIL - RETRY IN 5 MIN`;
            field.textContent = report?.text || unavailable;
            if (report?.fallback) {
                const note = document.createElement('small');
                note.textContent = 'Cached · ' + new Date(report.received * 1000).toISOString().slice(11, 16) + ' UTC';
                field.append(note);
                const expiry = setTimeout(() => {
                    field.textContent = unavailable;
                }, report.remaining * 1000);
                controller.signal.addEventListener('abort', () => clearTimeout(expiry), { once: true });
            }
            field.removeAttribute('aria-busy');
        });
    }
}

function detailPlaceholder(label) {
    return `<div role="status" aria-label="${label}">
        <div class="flight-placeholder"></div>
        <div class="flight-info-grid">
            <div class="flight-info-card flight-placeholder"></div>
            <div class="flight-info-card flight-placeholder"></div>
        </div>
    </div>`;
}

async function openFlightInfo(button) {
    if (!composerHost || composerRequest || composerHost.querySelector('dialog[open]')) return;
    composerHost.innerHTML = `
        <dialog class="ops-dialog flight-info" aria-labelledby="flight-info-title">
            <header><h2 id="flight-info-title" tabindex="-1" autofocus>FLT INFO</h2>
                <form method="dialog"><button class="dialog-close" aria-label="Close" title="Close">×</button></form></header>
            ${detailPlaceholder('Loading flight info')}
            <p role="alert"></p><button type="button" hidden>Retry</button>
        </dialog>`;
    const dialog = composerHost.querySelector('dialog');
    const loading = dialog.querySelector('[role="status"]');
    const errorText = dialog.querySelector('[role="alert"]');
    const retry = dialog.querySelector('button[type="button"]');
    let controller;
    dialog.addEventListener('close', () => {
        controller?.abort();
        dialog.remove();
        if (dialog.dataset.openingTelex === 'true' || composerHost.querySelector('dialog[open]')) return;
        const trigger = button.isConnected ? button
            : button.dataset.flightMessage
                ? board?.querySelector(`[data-flight-message="${CSS.escape(button.dataset.flightMessage)}"]`)
                : activeFlightsPanel?.querySelector(`[data-flight-info="${CSS.escape(button.dataset.flightInfo)}"]`);
        trigger?.focus({ preventScroll: true });
    });
    dialog.showModal();
    const url = new URL(window.location.href);
    url.searchParams.set('action', 'flight-info');
    url.searchParams.set('aircraft', button.dataset.flightInfo);
    url.searchParams.delete('flight_message');
    url.searchParams.delete('flight_id');
    if (button.dataset.flightMessage) url.searchParams.set('flight_message', button.dataset.flightMessage);
    else if (button.dataset.flightId) url.searchParams.set('flight_id', button.dataset.flightId);

    async function load() {
        loading.hidden = false;
        retry.hidden = true;
        errorText.textContent = '';
        controller = new AbortController();
        // Session renewal and staff verification can each take up to 12 seconds.
        const timeout = setTimeout(() => controller.abort(), 30000);
        try {
            const data = await jsonRequest(url, { signal: controller.signal });
            if (!dialog.open) return;
            const template = document.createElement('template');
            template.innerHTML = data?.flightInfo ?? '';
            const briefing = template.content.querySelector('dialog.flight-info');
            if (!briefing) throw new Error('Flight info is unavailable.');
            const closeFocused = document.activeElement === dialog.querySelector('form button');
            dialog.dataset.flightCallsign = briefing.dataset.flightCallsign;
            dialog.replaceChildren(...briefing.childNodes);
            dialog.querySelector(closeFocused ? 'form button' : 'h2').focus({ preventScroll: true });
            loadFlightWeather(dialog, url);
        } catch (error) {
            if (!dialog.open) return;
            loading.hidden = true;
            errorText.textContent = controller.signal.aborted ? 'Flight info timed out.'
                : error instanceof TypeError ? 'Could not load flight info.' : error.message;
            retry.hidden = false;
        } finally {
            clearTimeout(timeout);
        }
    }
    retry.addEventListener('click', load);
    await load();
}

function initPireps(dialog) {
    const listing = document.querySelector('[data-pirep-list]');
    const dashboard = listing.closest('section');
    const filters = dashboard.querySelector('#pirep-filters');
    const pendingToggle = dashboard.querySelector('[data-pirep-pending-toggle]');
    const title = dialog.querySelector('h2');
    const body = dialog.querySelector('[data-pirep-body]');
    const fallbackNotice = dashboard.querySelector('[data-pirep-fallback]');
    const close = dialog.querySelector('[data-pirep-close]');
    const form = dialog.querySelector('[data-pirep-review]');
    const award = form?.querySelector('[data-pirep-award]');
    const notice = dialog.querySelector('[data-action-notice]');
    let detailRequest;
    let opener;
    let listRequest;
    let shownBatches = 1;
    let shownCursors = new Set();
    let refreshAt = Date.now() + Number(listing.dataset.refreshIn) * 1000;
    let expiresAt = listing.dataset.expiresIn === '' ? Infinity : Date.now() + Number(listing.dataset.expiresIn) * 1000;
    let expiryTimer;
    let loadingPilots = false;
    const attemptedPilots = new Set();
    initFilterDisclosure(dashboard.querySelector('[data-message-filter-toggle]'));
    const urlFor = action => {
        const url = new URL(window.location.href);
        url.searchParams.set('action', action);
        return url;
    };

    async function loadPilotNames() {
        if (loadingPilots) return;
        loadingPilots = true;
        const placeholders = '[data-pirep-pilot]';
        try {
            while (true) {
                const ids = [...new Set([...listing.querySelectorAll(placeholders), ...body.querySelectorAll(placeholders)]
                    .map(pilot => pilot.dataset.pirepPilot).filter(id => !attemptedPilots.has(id)))].slice(0, 3);
                if (!ids.length) break;
                const results = await Promise.allSettled(ids.map(async id => {
                    const url = urlFor('pirep-pilot');
                    url.searchParams.set('pilot_id', id);
                    const data = await jsonRequest(url);
                    if (typeof data?.pilot !== 'string') throw new Error('Pilot information is unavailable.');
                    attemptedPilots.add(id);
                    const selector = `[data-pirep-pilot="${CSS.escape(id)}"]`;
                    for (const pilot of [...listing.querySelectorAll(selector), ...body.querySelectorAll(selector)]) {
                        pilot.innerHTML = data.pilot;
                        pilot.removeAttribute('data-pirep-pilot');
                    }
                }));
                if (results.some(result => result.status === 'rejected')) break;
            }
        } finally {
            loadingPilots = false;
        }
    }

    function listingInUse() {
        return dialog.open || listing.contains(document.activeElement) || filters?.contains(document.activeElement)
            || listing.querySelector('button:active, a:active');
    }

    function moreForm(results) {
        return results.querySelector('[data-pirep-more]');
    }

    function showListFallback(fallback) {
        clearTimeout(expiryTimer);
        fallbackNotice.hidden = !fallback;
        if (fallback && Number.isFinite(expiresAt)) {
            expiryTimer = setTimeout(() => {
                listing.textContent = 'PIREPs are temporarily unavailable.';
                fallbackNotice.hidden = true;
            }, Math.max(0, expiresAt - Date.now()));
        }
    }

    async function readBatch(more, signal, destination, refresh = false) {
        const url = new URL(destination ?? window.location.href);
        url.searchParams.set('action', 'pirep-list');
        url.searchParams.delete('refresh');
        if (refresh) url.searchParams.set('refresh', '1');
        if (more) url.searchParams.set('before', more.elements.before.value);
        const data = await jsonRequest(url, { signal });
        if (typeof data?.listing !== 'string' || typeof data.refreshIn !== 'number'
            || (data.expiresIn !== null && typeof data.expiresIn !== 'number')) {
            throw new Error('Could not load PIREPs.');
        }
        const template = document.createElement('template');
        template.innerHTML = data.listing;
        const now = Date.now();
        return { data, content: template.content, refresh: now + data.refreshIn * 1000,
            expiry: data.expiresIn === null ? Infinity : now + data.expiresIn * 1000 };
    }

    function appendBatch(results, content, focus) {
        const oldMore = moreForm(results);
        const nextMore = moreForm(content);
        if (nextMore) oldMore.replaceWith(nextMore);
        else oldMore.remove();
        if (!appendOlderRows(results.querySelector('tbody'), [...content.querySelectorAll('tr[data-pirep-id]')], 'pirepId', focus) && focus) {
            (nextMore?.querySelector('button') ?? dashboard.querySelector('h2')).focus({ preventScroll: true });
        }
    }

    async function updateListing(more = null, { allowInUse = false, destination, refresh = false } = {}) {
        listRequest?.abort();
        const request = new AbortController();
        listRequest = request;
        const button = more?.querySelector('button');
        if (button) button.disabled = true;
        listing.setAttribute('aria-busy', 'true');
        const feedback = more ? 'Loading older PIREPs…' : refresh ? 'Updating PIREPs…' : '';
        const report = feedback ? beginActionFeedback(pageActionNotice, feedback) : null;
        try {
            const first = await readBatch(more, request.signal, destination, refresh);
            const { content, data } = first;
            const batches = [first];
            const cursors = more ? new Set(shownCursors).add(more.elements.before.value) : new Set();
            if (!more && !destination) {
                // Refresh the batches already opened, using the new cursors to avoid gaps after reviews.
                let next = moreForm(content);
                while (next && batches.length < shownBatches && !cursors.has(next.elements.before.value)) {
                    const cursor = next.elements.before.value;
                    try {
                        const older = await readBatch(next, request.signal);
                        cursors.add(cursor);
                        appendBatch(content, older.content, false);
                        batches.push(older);
                        next = moreForm(content);
                    } catch (error) {
                        if (request.signal.aborted) throw error;
                        break;
                    }
                }
            }
            if (listRequest !== request || (more && !more.isConnected) || (!more && !allowInUse && listingInUse())) return false;
            const next = moreForm(content);
            if (next && cursors.has(next.elements.before.value)) next.remove();
            if (more) {
                appendBatch(listing, content, true);
                shownBatches++;
            } else {
                listing.replaceChildren(content);
                shownBatches = batches.length;
                showDashboardUpdate(dashboard, data.checkedUtc);
            }
            shownCursors = cursors;
            expiresAt = Math.min(more ? expiresAt : Infinity, ...batches.map(batch => batch.expiry));
            refreshAt = Math.min(more ? refreshAt : Infinity, ...batches.map(batch => batch.refresh), expiresAt);
            showListFallback((more && !fallbackNotice.hidden) || batches.some(batch => batch.data.fallback));
            showUnread(data.unread);
            showPendingPireps(data.pendingPireps);
            void loadPilotNames();
            return true;
        } catch (error) {
            if (listRequest !== request) return false;
            if (report) {
                const message = more ? 'Could not load older PIREPs.' : 'Could not refresh the PIREP list.';
                report('error', error instanceof TypeError ? message : error.message);
                return false;
            }
            refreshAt = Date.now() + 60000;
            showListFallback(Number.isFinite(expiresAt));
            if (allowInUse) throw error;
            return false;
        } finally {
            report?.('');
            if (button) button.disabled = false;
            if (listRequest === request) {
                listRequest = undefined;
                listing.removeAttribute('aria-busy');
            }
        }
    }

    async function changeFilters(destination, refresh = false) {
        if (!await updateListing(null, { allowInUse: true, destination, refresh })) return;
        for (const input of filters.elements) {
            if (!input.name) continue;
            input.value = destination.searchParams.get(input.name)
                ?? (input.name === 'pilot' ? destination.searchParams.get('pilot_id') : null) ?? '';
        }
        if (pendingToggle) {
            const pending = destination.searchParams.get('status') === 'pending';
            pendingToggle.textContent = pending ? 'Reset filters' : 'Show pending';
            pendingToggle.href = pending ? './pireps?refresh=1#pireps-dashboard' : './pireps?status=pending';
            pendingToggle.toggleAttribute('data-clear-filters', pending);
        }
        if (refresh && destination.href !== window.location.href) window.history.pushState(null, '', destination);
    }

    function open(button, heading) {
        if (!dialog.open) {
            opener = button;
            body.replaceChildren();
            notice.replaceChildren();
            if (form) {
                form.hidden = true;
                form.reset();
            }
            dialog.showModal();
        }
        title.textContent = heading;
    }

    async function showDetails(button, id) {
        open(button, `PIREP #${id}`);
        const row = button.closest('[data-pirep-id]');
        const controller = new AbortController();
        detailRequest = controller;
        const url = urlFor('pirep-detail');
        url.searchParams.set('id', id);
        url.searchParams.set('list_page', row.dataset.pirepPage);
        body.setAttribute('aria-busy', 'true');
        body.innerHTML = detailPlaceholder('Loading PIREP details');
        notice.replaceChildren();
        try {
            const data = await jsonRequest(url, { signal: controller.signal });
            if (detailRequest !== controller || !dialog.open) return;
            if (typeof data?.detail !== 'string' || !data.detail) throw new Error('PIREP details are unavailable.');
            body.innerHTML = data.detail;
            void loadPilotNames();
            if (typeof data.status === 'string' && data.status !== row.dataset.pirepStatus) {
                void updateListing(null, { allowInUse: true }).catch(() => {
                    if (detailRequest === controller && dialog.open) {
                        beginActionFeedback(notice)('error', 'Could not refresh the PIREP list.');
                    }
                });
            }
        } catch (error) {
            if (detailRequest !== controller || !dialog.open) return;
            beginActionFeedback(notice)('error', error instanceof TypeError ? 'Could not load the PIREP.' : error.message);
            const retry = document.createElement('button');
            retry.type = 'button';
            retry.textContent = 'Retry';
            retry.addEventListener('click', () => void showDetails(button, id));
            body.replaceChildren(retry);
        } finally {
            if (detailRequest === controller) body.removeAttribute('aria-busy');
        }
    }

    function showReview(button, row) {
        if (button.disabled || !form || form.getAttribute('aria-busy') === 'true') return;
        const decision = button.dataset.pirepDecision;
        const label = button.textContent;
        open(button, `${label} · PIREP #${row.dataset.pirepId}`);
        form.elements.id.value = row.dataset.pirepId;
        form.elements.revision.value = row.dataset.revision;
        form.elements.decision.value = decision;
        form.querySelector('[data-pirep-reply-note]').hidden = decision !== 'reply';
        const acceptClaim = decision === 'accept' && row.hasAttribute('data-pirep-claim');
        award.hidden = award.disabled = !acceptClaim;
        if (acceptClaim) {
            form.elements.hours.value ||= row.dataset.claimHours ?? '';
            form.elements.minutes.value ||= row.dataset.claimMinutes ?? '';
        }
        const submit = form.querySelector('button[type="submit"]');
        submit.textContent = label;
        submit.classList.toggle('delete-button', decision === 'reject');
        delete submit.dataset.disabledReason;
        submit.disabled = false;
        form.hidden = false;
        const firstAwardField = form.elements.hours.value === '' ? form.elements.hours : form.elements.points;
        (acceptClaim ? firstAwardField : form.elements.comment).focus();
    }

    listing.addEventListener('submit', event => {
        const more = event.target.closest('[data-pirep-more]');
        if (!more) return;
        event.preventDefault();
        void updateListing(more);
    });
    listing.addEventListener('click', event => {
        const button = event.target.closest('[data-pirep-detail]');
        if (button) void showDetails(button, button.closest('[data-pirep-id]').dataset.pirepId);
    });
    dashboard.addEventListener('click', event => {
        const link = event.target.closest('a[data-clear-filters]');
        if (!link || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        const destination = new URL(link.href);
        destination.searchParams.delete('refresh');
        void changeFilters(destination, true);
    });
    window.addEventListener('popstate', () => {
        void changeFilters(new URL(window.location.href)).catch(() => window.location.reload());
    });
    dialog.addEventListener('click', event => {
        const button = event.target.closest('[data-pirep-decision]');
        if (button) showReview(button, button.closest('[data-pirep-id]'));
    });
    dialog.addEventListener('cancel', event => {
        if (form?.getAttribute('aria-busy') === 'true') event.preventDefault();
    });
    dialog.addEventListener('close', () => {
        detailRequest?.abort();
        detailRequest = undefined;
        body.removeAttribute('aria-busy');
        const row = opener?.closest('[data-pirep-id]');
        const current = row && listing.querySelector(`[data-pirep-id="${CSS.escape(row.dataset.pirepId)}"]`);
        const target = opener?.isConnected && !opener.disabled
            ? opener : current?.querySelector('[data-pirep-detail]') ?? dashboard.querySelector('h2');
        target.focus({ preventScroll: true });
    });
    form?.addEventListener('submit', async event => {
        event.preventDefault();
        if (form.getAttribute('aria-busy') === 'true') return;
        if (!form.elements.comment.value.trim()) {
            beginActionFeedback(notice)('error', 'Enter a comment.');
            form.elements.comment.focus();
            return;
        }
        const fields = new FormData(form);
        const submit = form.querySelector('button[type="submit"]');
        form.setAttribute('aria-busy', 'true');
        form.elements.comment.readOnly = submit.disabled = close.disabled = true;
        award.disabled = true;
        const report = beginActionFeedback(notice, 'Submitting PIREP review…');
        let stopped = false;
        try {
            const result = await jsonRequest(window.location.pathname, { method: 'POST', body: fields });
            if (result?.success !== true) throw new TypeError('Unconfirmed review');
            const pageReport = beginActionFeedback(pageActionNotice);
            try {
                await updateListing(null, { allowInUse: true });
                pageReport('success', result.message);
            } catch {
                pageReport('success', `${result.message} Reload the page to update the list.`);
            }
            report();
            dialog.close();
        } catch (error) {
            stopped = error instanceof TypeError || error.cause?.reviewStopped === true;
            const message = error instanceof TypeError
                ? 'OPS could not confirm the review. Check the PIREP in Orwell before trying again.'
                : error.message;
            if (stopped) {
                // Require a fresh view before offering another decision on the same report.
                for (const button of body.querySelectorAll('[data-pirep-decision]')) {
                    button.dataset.disabledReason = message;
                    button.disabled = true;
                }
                submit.dataset.disabledReason = message;
            }
            report('error', message);
        } finally {
            form.removeAttribute('aria-busy');
            form.elements.comment.readOnly = close.disabled = false;
            award.disabled = award.hidden;
            submit.disabled = stopped;
        }
    });
    showListFallback(!fallbackNotice.hidden);
    void loadPilotNames();
    return async () => {
        if (document.hidden || updatePending) return;
        if (listRequest || listingInUse() || Date.now() < refreshAt) return pollNavigation();
        updatePending = true;
        try {
            await updateListing();
        } finally {
            updatePending = false;
        }
    };
}

function backdropDialog(event) {
    const dialog = event.target;
    if (!dialog?.matches?.('.ops-dialog[open]')) return null;
    const { top, right, bottom, left } = dialog.getBoundingClientRect();
    return event.clientX < left || event.clientX > right || event.clientY < top || event.clientY > bottom
        ? dialog : null;
}

let pressedBackdrop;
document.addEventListener('pointerdown', event => { pressedBackdrop = backdropDialog(event); });
document.addEventListener('click', async event => {
    const dialog = backdropDialog(event);
    const dismiss = dialog && dialog === pressedBackdrop;
    pressedBackdrop = null;
    if (dismiss) {
        if (dialog.dispatchEvent(new Event('cancel', { cancelable: true }))) dialog.close();
        return;
    }
    showTappedTitle(event, pageActionNotice);
    const flightInfoButton = event.target.closest('[data-flight-info]');
    if (flightInfoButton) {
        await openFlightInfo(flightInfoButton);
        return;
    }
    const delay = event.target.closest('[data-delay-action]');
    if (delay && board) {
        await updateDelay(delay);
        return;
    }
    const remove = event.target.closest('[data-delete-message]');
    if (remove && board) {
        await deleteMessage(remove);
        return;
    }
    const resend = event.target.closest('[data-resend-id]');
    if (resend && board) {
        await resendTelex(resend);
        return;
    }
    const readToggle = event.target.closest('[data-read-toggle]');
    if (readToggle && board) {
        await toggleMessageRead(readToggle);
        return;
    }
    const expandAll = event.target.closest('[data-expand-all]');
    if (board && expandAll) {
        const expanded = expandAll.getAttribute('aria-expanded') !== 'true';
        for (const button of board.querySelectorAll('[data-telex-toggle]:not([hidden])')) {
            setPreviewExpanded(button.closest('[data-telex-message]'), expanded);
        }
        refreshPreviews(board);
        return;
    }
    const box = event.target.closest('[data-telex-message]');
    const toggle = box?.querySelector('[data-telex-toggle]:not([hidden])');
    const clickedToggle = toggle?.contains(event.target);
    const selection = toggle && !clickedToggle ? window.getSelection() : null;
    if (selection?.type === 'Range' && selection.containsNode(box, true)) return;
    const expanded = toggle?.getAttribute('aria-expanded') === 'true';
    if (toggle && (clickedToggle || !expanded)) {
        setPreviewExpanded(box, !expanded);
        refreshPreviews(board);
    }
    const link = event.target.closest('[data-composer]');
    if (!link || event.metaKey || event.ctrlKey || event.altKey || event.shiftKey) return;
    event.preventDefault();
    if (composerRequest) return;
    composerRequest = link;
    const briefing = composerHost.querySelector('dialog.flight-info[open]');
    const report = beginActionFeedback(briefing?.querySelector('[data-action-notice]') ?? pageActionNotice);
    link.setAttribute('aria-busy', 'true');
    const url = new URL(link.href);
    if (board) {
        const view = new URL(window.location.href);
        for (const key of ['date_from', 'date_to', 'station', 'callsign', 'type', 'message', 'message_sort', 'order', 'message_page']) {
            url.searchParams.delete(key);
            if (view.searchParams.has(key)) url.searchParams.set(key, view.searchParams.get(key));
        }
    }
    url.searchParams.set('action', 'composer');
    try {
        const data = await jsonRequest(url);
        if (!data.composer) throw new Error('This conversation is no longer available.');
        if (briefing?.open) {
            briefing.dataset.openingTelex = 'true';
            briefing.close();
        }
        composerHost.innerHTML = data.composer;
        const dialog = composerHost.querySelector('dialog');
        if (briefing) {
            dialog.addEventListener('close', () => {
                activeFlightsPanel?.querySelector(`[data-flight-info="${CSS.escape(briefing.dataset.flightCallsign)}"]`)
                    ?.focus({ preventScroll: true });
            });
        }
        initComposer(dialog);
    } catch (failure) {
        report('error', failure.message);
    } finally {
        link.removeAttribute('aria-busy');
        composerRequest = undefined;
    }
});

async function loadFlightListing(destination, mode, focus) {
    flightListingRequest?.abort();
    const request = new AbortController();
    flightListingRequest = request;
    flightListingRevision++;
    const endpoint = new URL(destination);
    endpoint.searchParams.set('action', 'active-flights');
    activeFlightsPanel.setAttribute('aria-busy', 'true');
    try {
        const data = await jsonRequest(endpoint, { signal: request.signal });
        if (flightListingRequest !== request) return;
        if (typeof data.activeFlights !== 'string') throw new Error('Could not load company flights.');
        if (mode === 'push') window.history.pushState(null, '', destination);
        if (mode === 'replace') window.history.replaceState(null, '', destination);
        activeFlightsPanel.innerHTML = data.activeFlights;
        if (focus) activeFlightsPanel.querySelector(focus)?.focus({ preventScroll: true });
    } catch (error) {
        if (flightListingRequest === request) {
            beginActionFeedback(pageActionNotice)('error', error.name === 'TypeError' ? 'Could not load company flights.' : error.message);
        }
    } finally {
        if (flightListingRequest === request) {
            flightListingRequest = undefined;
            activeFlightsPanel.removeAttribute('aria-busy');
        }
    }
}

function sortLinkFocus(link) {
    const region = link.closest('.mobile-sort') ? '.mobile-sort' : 'thead .message-heading-tools';
    return region + ' [data-sort-link="' + CSS.escape(link.dataset.sortLink) + '"]';
}

function keyboardLinkActivation(event) {
    return event.detail === 0 && !event.pointerType;
}

activeFlightsPanel?.addEventListener('click', event => {
    const link = event.target.closest('[data-sort-link], [data-flight-view], [data-page-step]');
    if (!link || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    if (link.dataset?.pageStep) {
        loadFlightListing(new URL(link.href), 'push', '[data-page-url]');
        return;
    }
    if (link.dataset.flightView) {
        const focus = keyboardLinkActivation(event) ? '[data-flight-view="' + CSS.escape(link.dataset.flightView) + '"]' : undefined;
        loadFlightListing(new URL(link.href), 'push', focus);
        return;
    }
    loadFlightListing(new URL(link.href), 'replace', keyboardLinkActivation(event) ? sortLinkFocus(link) : undefined);
});

activeFlightsPanel?.addEventListener('change', event => {
    const select = event.target.closest('[data-page-url]');
    if (select) loadFlightListing(pageDestination(select), 'push', '[data-page-url]');
});

if (activeFlightsPanel) {
    window.addEventListener('popstate', () => loadFlightListing(new URL(window.location.href)));
}

async function pollMessages(refresh = false) {
    if ((!board && !activeFlightsPanel) || updatePending || pendingReads.size > 0 || pendingResends.size > 0 || pendingDeletes.size > 0 || pendingDelays.size > 0 || listingRequest || filterTimer !== undefined) return;
    updatePending = true;
    const revision = readRevision;
    const view = viewRevision;
    const flightView = flightListingRevision;
    const url = new URL(window.location.href);
    url.searchParams.set('action', 'message-updates');
    url.searchParams.set('after', latestMessage);
    if (activeFlightsPanel) url.searchParams.set('active_flights', '1');
    if (board) url.searchParams.set('flight_update', board.dataset.flightUpdate || '0');
    if (board && (refresh || url.searchParams.get('type') === 'unread' || board.querySelector('[data-pending-delivery], [data-open-delay]'))) url.searchParams.set('refresh', '1');
    try {
        const data = await jsonRequest(url);
        if (revision !== readRevision || view !== viewRevision || pendingReads.size > 0) return;
        showPendingPireps(data.pendingPireps);
        if (telexWarning && typeof data.telexWarning === 'string' && telexWarning.textContent !== data.telexWarning) {
            telexWarning.textContent = data.telexWarning;
            telexWarning.hidden = !data.telexWarning;
        }
        if (dataHealthWarning && typeof data.dataOutdated === 'boolean') {
            dataHealthWarning.hidden = !data.dataOutdated;
        }
        const messages = board?.querySelector('[data-messages]');
        // Replacing a button between pointer-down and click cancels the tap.
        const pressingFlight = document.querySelector('[data-flight-info]:active');
        if (!pressingFlight && activeFlightsPanel && typeof data.activeFlights === 'string' && flightView === flightListingRevision
            && !flightListingRequest && !activeFlightsPanel.contains(document.activeElement)) {
            activeFlightsPanel.innerHTML = data.activeFlights;
        }
        if (!pressingFlight && messages && data.listing && (refresh || !messages.contains(document.activeElement))) {
            updateMessageListing(data);
        } else if (messages && !data.listing) {
            showAcarsUpdate(data);
        }
        if (acarsAlerts) {
            showUnread(data.unread);
            if (data.notifications) notifyNewMessage(Number(data.latest), data.notifications);
        }
    } catch {
        // Keep the displayed messages during a temporary outage.
    } finally {
        updatePending = false;
    }
}

async function pollNavigation() {
    if (document.hidden || updatePending) return;
    updatePending = true;
    try {
        const data = await jsonRequest(new URL('./?action=navigation-updates', window.location.href));
        showUnread(data.unread);
        showPendingPireps(data.pendingPireps);
    } catch {
        // Keep the last navigation indicators during a temporary outage.
    } finally {
        updatePending = false;
    }
}

function showDashboardUpdate(dashboard, checkedUtc) {
    if (!checkedUtc) return;
    const updated = dashboard.querySelector('[data-updated-time]');
    if (!updated) return;
    updated.dateTime = checkedUtc;
    updated.textContent = checkedUtc + ' UTC';
}

function showAcarsUpdate(data) {
    if (!data.checkedUtc) return;
    showDashboardUpdate(board, data.checkedUtc);
    board.dataset.flightUpdate = String(data.flightUpdate ?? 0);
}

function updateMessageListing(data, updateSorting = false) {
    showAcarsUpdate(data);
    const messages = board.querySelector('[data-messages]');
    const expandAll = board.querySelector('[data-expand-all]')?.getAttribute('aria-expanded') === 'true';
    if (updateSorting) {
        board.querySelector('[data-message-mobile-sort]').innerHTML = data.listing.mobileSort;
        board.querySelector('[data-message-headings]').innerHTML = data.listing.headings;
    }
    const focusedResend = document.activeElement?.dataset.resendId;
    messages.innerHTML = data.listing.rows;
    for (const button of messages.querySelectorAll('[data-read-toggle]')) {
        const id = button.dataset.readToggle;
        if (pendingReads.has(id)) {
            button.setAttribute('aria-disabled', 'true');
            showMessageReadState(id, pendingReads.get(id));
        }
    }
    for (const button of messages.querySelectorAll('[data-delete-message]')) {
        button.disabled = pendingDeletes.has(button.dataset.deleteMessage);
    }
    for (const button of messages.querySelectorAll('[data-resend-id]')) {
        const id = button.dataset.resendId;
        setResendPending(button, pendingResends.has(id));
        if (id === focusedResend) button.focus({ preventScroll: true });
    }
    board.querySelector('[data-pagination]').innerHTML = data.listing.pagination;
    latestMessage = Number(data.latestMessage);
    refreshPreviews(messages, expandAll);
}

function initFilterDisclosure(button) {
    if (!button) return;
    button.hidden = false;
    button.addEventListener('click', () => {
        const expanded = button.getAttribute('aria-expanded') === 'true';
        button.setAttribute('aria-expanded', String(!expanded));
        button.textContent = expanded ? 'Show filters' : 'Hide filters';
    });
}

function initMessageFilters(form) {
    const clearButtons = form.querySelectorAll('[data-clear-filter]');
    let cancelFeedback;
    const unreadToggle = board.querySelector('[data-unread-toggle]');
    function syncUnreadToggle(url) {
        if (!unreadToggle) return;
        const unread = url.searchParams.get('type') === 'unread';
        unreadToggle.textContent = unread ? 'Reset filters' : 'Show unread';
        unreadToggle.href = unread ? './acars#messages-dashboard' : './acars?type=unread#messages-dashboard';
        unreadToggle.toggleAttribute('data-clear-filters', unread);
        unreadToggle.hidden = false;
    }
    syncUnreadToggle(new URL(window.location.href));
    initFilterDisclosure(board.querySelector('[data-message-filter-toggle]'));

    function syncClearButtons() {
        for (const button of clearButtons) {
            button.hidden = form.elements.namedItem(button.dataset.clearFilter).value === '';
        }
    }

    function cancelListing() {
        viewRevision++;
        clearTimeout(filterTimer);
        filterTimer = undefined;
        listingRequest?.abort();
        listingRequest = undefined;
        cancelFeedback?.();
        cancelFeedback = undefined;
    }

    async function loadListing(destination, mode, { scrollToMessages = false, focus } = {}) {
        cancelListing();
        const request = new AbortController();
        listingRequest = request;
        const endpoint = new URL(destination);
        endpoint.searchParams.set('action', 'message-updates');
        endpoint.searchParams.set('refresh', '1');
        form.setAttribute('aria-busy', 'true');
        const report = beginActionFeedback(pageActionNotice, 'Updating messages…');
        cancelFeedback = () => report('');
        try {
            const data = await jsonRequest(endpoint, { signal: request.signal });
            if (listingRequest !== request) return;
            if (!data.listing) throw new Error('Could not refresh the message list.');
            updateMessageListing(data, true);
            syncUnreadToggle(destination);
            form.elements.message_sort.value = destination.searchParams.get('message_sort') === 'callsign' ? 'callsign' : 'time';
            form.elements.order.value = destination.searchParams.get('order') === 'asc' ? 'asc' : 'desc';
            showUnread(data.unread);
            showPendingPireps(data.pendingPireps);
            if (data.notifications) notifyNewMessage(Number(data.latest), data.notifications);

            if (mode === 'push') {
                window.history.pushState(null, '', destination);
            }
            if (scrollToMessages) focusDashboard(board);
            if (mode === 'replace') window.history.replaceState(null, '', destination);
            if (focus) board.querySelector(focus)?.focus({ preventScroll: true });
            report('');
        } catch (error) {
            if (listingRequest !== request) return;
            report('error', error.name === 'TypeError' ? 'Could not refresh the message list.' : error.message);
        } finally {
            if (listingRequest === request) {
                listingRequest = undefined;
                cancelFeedback = undefined;
                form.removeAttribute('aria-busy');
            }
        }
    }

    function filterDestination(sort) {
        const url = new URL(form.action);
        for (const [name, input] of new FormData(form)) {
            const value = sort && (name === 'order' || name === 'message_sort') ? (sort.searchParams.get(name) ?? '') : input;
            if (name === 'message') {
                const term = value.trim();
                if (Array.from(term).length >= 3) url.searchParams.set(name, term);
                continue;
            }
            if (value !== '' && !(name === 'order' && value === 'desc') && !(name === 'message_sort' && value === 'time')) {
                url.searchParams.set(name, value);
            }
        }
        url.hash = sort?.hash ?? window.location.hash;
        return url;
    }

    function applyFilters() {
        clearTimeout(filterTimer);
        filterTimer = undefined;
        const url = filterDestination();
        if (url.href === window.location.href && !listingRequest) {
            form.removeAttribute('aria-busy');
            return;
        }
        loadListing(url, 'replace');
    }

    form.addEventListener('submit', event => {
        event.preventDefault();
        applyFilters();
    });
    form.addEventListener('input', event => {
        syncClearButtons();
        if (!['callsign', 'message'].includes(event.target.name)) return;
        cancelListing();
        filterTimer = setTimeout(applyFilters, 180);
    });
    form.addEventListener('change', event => {
        syncClearButtons();
        if (!['callsign', 'message'].includes(event.target.name)) applyFilters();
    });
    form.addEventListener('click', event => {
        const button = event.target.closest('[data-clear-filter]');
        if (!button) return;
        const input = form.elements.namedItem(button.dataset.clearFilter);
        input.value = '';
        input.focus({ preventScroll: true });
        syncClearButtons();
        cancelListing();
        applyFilters();
    });
    board.addEventListener('change', async event => {
        const select = event.target.closest('[data-page-url]');
        if (!select) return;
        const url = pageDestination(select);
        select.disabled = true;
        try {
            await loadListing(url, 'push', { scrollToMessages: true });
        } finally {
            select.disabled = false;
        }
    });
    board.addEventListener('click', event => {
        const link = event.target.closest('[data-clear-filters], [data-page-step], [data-sort-link]');
        if (!link || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (link.dataset?.sortLink) {
            const focus = keyboardLinkActivation(event) ? sortLinkFocus(link) : undefined;
            loadListing(filterDestination(new URL(link.href)), 'replace', { focus });
            return;
        }
        if (link.dataset?.pageStep) {
            loadListing(new URL(link.href), 'push', { scrollToMessages: true });
            return;
        }
        for (const element of form.elements) {
            if (element.name && element.name !== 'view') {
                element.value = element.name === 'order' ? 'desc' : element.name === 'message_sort' ? 'time' : '';
            }
        }
        syncClearButtons();
        loadListing(new URL(link.href), 'push');
    });
    window.addEventListener('popstate', () => {
        const url = new URL(window.location.href);
        for (const element of form.elements) {
            if (!element.name) continue;
            const value = url.searchParams.get(element.name)
                ?? (element.name === 'order' ? 'desc' : element.name === 'message_sort' ? 'time' : '');
            element.value = element.type === 'datetime-local' && /^\d{4}-\d{2}-\d{2}$/.test(value)
                ? value + (element.name === 'date_from' ? 'T00:00' : 'T23:59') : value;
        }
        syncClearButtons();
        loadListing(url);
    });
    syncClearButtons();
}

const templateEditor = document.querySelector('[data-template-editor]');
if (templateEditor) initTemplateEditor(templateEditor);
const permissionButton = document.querySelector('[data-notification-permission]');
if (permissionButton) initNotificationSettings(permissionButton);
const initialComposer = composerHost?.querySelector('dialog');
const pirepDialog = document.querySelector('[data-pirep-dialog]');
const pollPireps = pirepDialog ? initPireps(pirepDialog) : null;
if (pageActionNotice?.dataset.initialSuccess) {
    showActionToast(pageActionNotice, 'success', pageActionNotice.dataset.initialSuccess);
}
if (initialComposer) initComposer(initialComposer);
refreshPreviews(document);
window.addEventListener('resize', () => refreshPreviews(document));
if (board) initMessageFilters(board.querySelector('[data-message-filters]'));
if (acarsAlerts) showUnread(Number(acarsAlerts.dataset.unread));
const pageHeader = document.querySelector('.page-header');
const headerNav = pageHeader?.querySelector('nav');
const welcome = headerNav?.querySelector('.welcome');
if (welcome) {
    const branding = pageHeader.querySelector('.branding');
    const fitNavigation = () => {
        welcome.hidden = false;
        const availableWidth = opsNavigation ? headerNav.clientWidth
            : pageHeader.clientWidth - branding.offsetWidth - parseFloat(getComputedStyle(pageHeader).columnGap);
        welcome.hidden = headerNav.scrollWidth > availableWidth;
    };
    const observer = new ResizeObserver(fitNavigation);
    for (const element of [pageHeader, branding, ...headerNav.children]) observer.observe(element);
    fitNavigation();
}
if (opsNavigation) {
    const activeTab = opsNavigation.querySelector('[aria-current="page"]');
    if (activeTab && opsNavigation.scrollWidth > opsNavigation.clientWidth) {
        const overflow = activeTab.getBoundingClientRect().right - opsNavigation.getBoundingClientRect().right;
        if (overflow > 0) opsNavigation.scrollLeft += overflow + 4;
    }
}
const ofpDialog = document.querySelector('[data-ofp-dialog]');
const ofpLink = document.querySelector('[data-ofp-preview]');
if (ofpDialog && ofpLink && navigator.pdfViewerEnabled && navigator.maxTouchPoints === 0) {
    const frame = ofpDialog.querySelector('iframe');
    ofpLink.addEventListener('click', event => {
        if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        frame.src = ofpLink.href;
        ofpDialog.showModal();
    });
    ofpDialog.querySelector('[data-ofp-external]').addEventListener('click', () => ofpDialog.close());
    ofpDialog.addEventListener('close', () => frame.removeAttribute('src'));
}
const pilotRefresh = document.querySelector('[data-pilot-refresh]');
const refreshMs = Number((pilotRefresh ?? opsNavigation)?.dataset.refreshSeconds) * 1000;
if (refreshMs > 0) {
    let lastRefresh = Date.now();
    const pollPilot = () => {
        if (document.hidden || ofpDialog?.open || Date.now() - lastRefresh < refreshMs) return;
        lastRefresh = Date.now();
        window.location.reload();
    };
    const pollPage = pilotRefresh ? pollPilot : (board || activeFlightsPanel ? pollMessages : (pollPireps ?? pollNavigation));
    setInterval(pollPage, refreshMs);
    if (pilotRefresh) window.addEventListener('pageshow', event => {
        if (event.persisted) pollPilot();
    });
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) pollPage();
    });
}
