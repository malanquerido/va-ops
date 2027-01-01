const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const feedbackScript = fs.readFileSync(path.join(__dirname, '../httpdocs/ops-feedback.js'), 'utf8');
const telexScript = fs.readFileSync(path.join(__dirname, '../httpdocs/ops-telex.js'), 'utf8');
const sharedScripts = feedbackScript + '\n' + telexScript + '\n';
const script = sharedScripts + fs.readFileSync(path.join(__dirname, '../httpdocs/settings.js'), 'utf8');

function noticeHarness() {
    const timers = new Map();
    const document = {
        defaultView: {
            setTimeout(callback, delay) {
                const timer = { callback, delay };
                timers.set(timer, delay);
                return timer;
            },
            clearTimeout(timer) { timers.delete(timer); },
        },
        createElement() {
            const element = {
                ownerDocument: document, dataset: {}, children: [], classList: new Set(),
                append(child) { child.parent = this; this.children.push(child); },
                remove() { this.parent.children = this.parent.children.filter(child => child !== this); },
                setAttribute() {},
                addEventListener(event, callback) { this[event] = callback; },
            };
            return element;
        },
    };
    const notice = document.createElement('div');
    return {
        notice, timers,
        get textContent() { return notice.children.at(-1)?.children[0].children[0].textContent ?? ''; },
        get state() { return notice.children.at(-1)?.dataset.state; },
    };
}

test('touch titles use the current notice region and leave links and desktop clicks alone', () => {
    const tapped = vm.runInNewContext(feedbackScript + '\nshowTappedTitle', { window: { matchMedia: () => ({ matches: false }) } });
    const view = noticeHarness();
    view.notice.querySelector = () => view.notice.children.find(child => child.dataset.state === 'tooltip');
    const item = { getAttribute: () => 'VATSIM: Online – No flight plan available', closest: () => null };
    const target = { closest: selector => selector === '[title]' ? item : null };
    tapped({ target, pointerType: 'mouse' }, view.notice);
    assert.equal(view.notice.children.length, 0);
    tapped({ target, pointerType: 'touch' }, view.notice);
    tapped({ target, pointerType: 'touch' }, view.notice);
    assert.equal(view.notice.children.length, 1);
    assert.equal(view.textContent, item.getAttribute());
    const dialog = noticeHarness();
    dialog.notice.querySelector = () => null;
    item.closest = () => ({ querySelector: () => dialog.notice });
    tapped({ target, pointerType: 'touch' }, view.notice);
    assert.equal(dialog.state, 'tooltip');
    target.closest = selector => selector === '[title]' ? item : { href: '/tracker' };
    item.getAttribute = () => 'Tracker';
    tapped({ target, pointerType: 'touch' }, view.notice);
    assert.notEqual(dialog.textContent, 'Tracker');
});

test('notices stack and dismiss independently with the configured lifetimes', () => {
    const { beginActionFeedback } = vm.runInNewContext(feedbackScript + '\n({ beginActionFeedback })');
    const view = noticeHarness();
    const save = beginActionFeedback(view.notice, 'Saving…');
    const refresh = beginActionFeedback(view.notice, 'Refreshing fleet…');
    save('success', 'Saved.');
    refresh('error', 'Fleet is unavailable.');
    assert.deepEqual(view.notice.children.map(toast => toast.dataset.state), ['success', 'error']);
    assert.equal(view.textContent, 'Fleet is unavailable.');
    const [success, error] = view.timers.keys();
    assert.equal(success.delay, 5000);
    assert.equal(error.delay, 20000);
    view.notice.children[1].children[0].children[1].click();
    assert.equal(view.timers.has(error), false);
    assert.equal(view.notice.children[1].classList.has('is-dismissing'), true);
    [...view.timers.keys()].find(timer => timer.delay === 180).callback();
    assert.equal(view.textContent, 'Saved.');
    success.callback();
    assert.equal(view.notice.children[0].classList.has('is-dismissing'), true);
});

function harness({ checkbox, mode = 'navigate', pending, fetch, cooldown, target, telexField = false }) {
    const listeners = {};
    const textListeners = {};
    const status = noticeHarness();
    const button = { disabled: false, textContent: 'Refresh fleet', dataset: { cooldown } };
    const textarea = {
        disabled: false, value: '', selectionStart: 0, selectionEnd: 0,
        addEventListener: (event, listener) => { textListeners[event] = listener; },
        setSelectionRange(start, end) { this.selectionStart = start; this.selectionEnd = end; },
    };
    const attributes = new Map();
    const locations = [];
    const timers = [];
    const form = {
        dataset: { save: mode, pending, target: target ? 'options' : undefined },
        elements: { enabled: checkbox },
        isConnected: true,
        action: 'https://ops.example.com/',
        getAttribute: name => attributes.get(name),
        setAttribute: (name, value) => attributes.set(name, value),
        removeAttribute: name => attributes.delete(name),
        querySelector: selector => selector === '[data-status]' ? status : cooldown === undefined ? null : button,
        querySelectorAll: () => [textarea, button],
        addEventListener: (event, listener) => { listeners[event] = listener; },
        requestSubmit: () => listeners.submit({ preventDefault() {} }),
    };
    textarea.form = form;
    vm.runInNewContext(script, {
        document: {
            querySelector: selector => selector === '[data-action-notice]' ? status.notice : null,
            getElementById: () => target,
            querySelectorAll: selector => {
                if (selector === '[data-telex-field]') return telexField ? [textarea] : [];
                if (selector === 'form[data-save]') return [form];
                return [checkbox, cooldown === undefined ? null : button].filter(Boolean);
            },
        },
        window: { location: { replace: url => locations.push(url) } },
        FormData: class {},
        fetch,
        setTimeout: (callback, delay) => { timers.push({ callback, delay }); },
    });
    const submit = () => listeners.submit({ preventDefault() {}, submitter: button });
    return { submit, textListeners, status, button, textarea, locations, timers };
}

test('a failed checkbox save restores the previous value and unlocks the control', async () => {
    let respond;
    const checkbox = { checked: true, disabled: false, dataset: {}, addEventListener() {} };
    const target = { innerHTML: '' };
    const view = harness({ checkbox, target, mode: 'fragment', pending: 'Saving…',
        fetch: () => new Promise(resolve => { respond = resolve; }) });
    const saving = view.submit();
    assert.equal(checkbox.checked, true);
    assert.equal(checkbox.disabled, true);
    assert.equal(view.status.state, 'pending');
    respond({ ok: false, status: 503, json: async () => ({ message: 'The vAMSYS fleet is unavailable.' }) });
    await saving;
    assert.equal(checkbox.checked, false);
    assert.equal(checkbox.disabled, false);
    assert.equal(view.status.textContent, 'The vAMSYS fleet is unavailable.');
    assert.equal(target.innerHTML, '');
    assert.deepEqual(view.locations, []);
});

test('an automatic TELEX toggle replaces its dependent settings in place', async () => {
    const checkbox = { checked: true, disabled: false, dataset: {}, addEventListener() {} };
    const target = { innerHTML: '', querySelectorAll: () => [] };
    let html = '<h3>Select eligible aircraft</h3>';
    const view = harness({ checkbox, target, mode: 'fragment', pending: 'Saving…',
        fetch: async () => ({ ok: true, status: 200, json: async () => ({ html }) }) });

    await view.submit();
    assert.equal(target.innerHTML, html);
    assert.equal(view.status.textContent, 'Saved.');
    assert.equal(checkbox.disabled, false);
    checkbox.checked = false;
    html = '';
    await view.submit();
    assert.equal(target.innerHTML, '');
    assert.deepEqual(view.locations, []);
});

test('a TELEX text setting normalizes German characters as you type and saves on form submission', async () => {
    let saves = 0;
    const view = harness({ mode: 'inline', pending: 'Saving…', telexField: true,
        fetch: async () => { saves++; return { status: 204 }; } });
    view.textarea.value = 'Grüße';
    view.textarea.selectionStart = view.textarea.selectionEnd = 4;
    view.textListeners.input();
    assert.equal(view.textarea.value, 'GRUESSE');
    assert.equal(view.textarea.selectionStart, 6);
    await view.textListeners.change?.();
    await view.textListeners.blur?.();
    assert.equal(saves, 0);
    await view.submit();
    assert.equal(saves, 1);
    assert.equal(view.status.textContent, 'Saved.');
    assert.equal(view.textarea.disabled, false);
    assert.deepEqual(view.locations, []);
});

test('fleet refresh stays disabled for the server-provided cooldown', async () => {
    const view = harness({
        cooldown: '20',
        mode: 'fragment',
        pending: 'Refreshing fleet…',
        fetch: async () => ({
            ok: false,
            status: 429,
            headers: new Map([['Retry-After', '60']]),
            json: async () => ({ message: 'Fleet refresh is rate-limited.' }),
        }),
    });
    assert.equal(view.button.disabled, true);
    assert.equal(view.timers[0].delay, 20000);
    view.timers[0].callback();
    assert.equal(view.button.disabled, false);
    await view.submit();
    assert.equal(view.status.textContent, 'Fleet refresh is rate-limited.');
    assert.equal(view.button.disabled, true);
    assert.equal(view.timers[1].delay, 60000);
});

function composerHarness(fetch, { networks = ['hoppie'], value = 'CHECK IN WITH OPS', cols = 24 } = {}) {
    const script = sharedScripts + fs.readFileSync(path.join(__dirname, '../httpdocs/ops.js'), 'utf8');
    const listeners = {};
    const attributes = new Map([['action', 'https://ops.example.com/?aircraft=DLH123']]);
    const status = noticeHarness();
    const button = { disabled: false };
    const template = { disabled: false, selectedOptions: [{ dataset: { text: 'Advise ETA' } }], addEventListener() {} };
    let insertTemplate;
    let input;
    const editor = {
        disabled: false, value, cols, selectionStart: value.length, maxLength: networks.includes('sayintentions') ? 97 : 189, dataset: { framed: 'true' },
        addEventListener(event, listener) { input = listener; },
        closest: () => ({ addEventListener() {} }),
        setSelectionRange(start) { this.selectionStart = start; }, focus() {},
    };
    const locations = [];
    const alerts = [];
    const form = {
        action: { name: 'action', value: 'send' },
        dataset: {},
        elements: { message: editor, submission: { value: 'initial' } },
        getAttribute: name => attributes.get(name),
        setAttribute: (name, value) => attributes.set(name, value),
        removeAttribute: name => attributes.delete(name),
        querySelector: selector => ({
            '[data-template]': template,
            '[data-insert]': { dataset: {}, addEventListener(event, listener) { insertTemplate = listener; } },
        })[selector],
        addEventListener: (event, listener) => { listeners[event] = listener; },
    };
    const dialog = {
        dataset: {},
        querySelector: selector => ({
            form,
            '[data-action-notice]': status.notice,
            '[data-close-dialog]': { addEventListener() {} },
        })[selector],
        querySelectorAll: selector => selector === '[data-telex-message]' ? [] : [editor, template, button],
        addEventListener() {},
        showModal() {},
    };
    const globals = {
        document: {
            querySelector: selector => selector === '#composer-host' ? { querySelector: () => dialog } : null,
            querySelectorAll: () => [],
            addEventListener() {},
        },
        window: { addEventListener() {}, alert: text => alerts.push(text),
            location: { href: 'https://ops.example.com/', replace: url => locations.push(url) } },
        URL,
        FormData: class extends Map {
            constructor() { super(); }
        },
        fetch,
    };
    vm.runInNewContext(script, globals);
    return {
        submit: () => listeners.submit({ preventDefault() {} }),
        insertTemplate, input,
        wrapped: () => globals.wrapTelex(editor.value, editor.cols),
        inQuietHours: globals.inQuietHours,
        initTemplateEditor: globals.initTemplateEditor,
        initComposerHistory: globals.initComposerHistory,
        alerts, status, editor, button, locations, document: globals.document,
    };
}

test('a TELEX prevents duplicate clicks until the network accepts it', async () => {
    let requests = 0;
    let respond;
    const view = composerHarness((url, options) => {
        requests++;
        assert.equal(url, 'https://ops.example.com/?aircraft=DLH123');
        assert.equal(options.method, 'POST');
        return new Promise(resolve => { respond = resolve; });
    });
    const sending = view.submit();
    assert.equal(view.button.disabled, true);
    assert.equal(view.editor.disabled, true);
    assert.equal(view.status.textContent, 'Sending TELEX…');
    assert.equal(view.status.state, 'pending');
    await view.submit();
    assert.equal(requests, 1);
    respond({ ok: true, status: 200, json: async () => ({ success: true, message: 'Hoppie: Accepted.', submission: 'next' }) });
    await sending;
    assert.equal(view.button.disabled, false);
    assert.equal(view.status.textContent, 'Hoppie: Accepted.');
    assert.equal(view.status.state, 'success');
    assert.equal(view.editor.value, '');
    assert.deepEqual(view.locations, []);
});

test('conversation history keeps existing messages and appends the next batch once', async () => {
    const url = 'https://ops.example.com/?aircraft=DLH123&action=composer-history';
    const next = url + '&history_through=15&history_before_time=123&history_before_id=12';
    let respond;
    const view = composerHarness(requested => {
        assert.equal(requested, next);
        return new Promise(resolve => { respond = resolve; });
    });
    const status = noticeHarness();
    let click;
    let focused;
    const row = id => ({ dataset: { messageId: id }, focus() { focused = id; } });
    const rows = [row('15'), row('12')];
    view.document.createElement = () => ({ rows: [row('12'), row('11'), row('10')] });
    const list = { querySelectorAll: () => rows, querySelector: () => null, append: (...older) => rows.push(...older) };
    const more = { dataset: { historyMore: next }, hidden: false, disabled: false, addEventListener(event, listener) { click = listener; } };
    const history = {
        dataset: { url }, querySelector: selector => selector === 'tbody' ? list : more,
        setAttribute() {}, removeAttribute() {},
    };
    view.initComposerHistory({
        isConnected: true,
        querySelector: selector => selector === '[data-composer-history]' ? history : status.notice,
    });
    const loading = click();
    assert.equal(more.disabled, true);
    await click();
    respond({ ok: true, json: async () => ({ rows: '<tr></tr>', more: null }) });
    await loading;
    assert.equal(more.disabled, false);
    assert.equal(more.hidden, true);
    assert.deepEqual(rows.map(item => item.dataset.messageId), ['15', '12', '11', '10']);
    assert.equal(focused, '11');
    assert.equal(view.editor.value, 'CHECK IN WITH OPS');
    assert.deepEqual(view.locations, []);
});

test('the composer uppercases text and wraps to 24 columns without extra rows before END', () => {
    const view = composerHarness(() => {}, { value: 'a'.repeat(77) });
    assert.deepEqual(view.wrapped().split('\n').map(line => line.length), [24, 24, 24, 5]);
    assert.equal(view.editor.value, 'A'.repeat(77));
    assert.equal(view.editor.rows, 4);
    assert.equal(view.editor.selectionStart, 77);
});

test('TELEX editor and submission use the column width declared by the server', async () => {
    let sent;
    const view = composerHarness(async (url, options) => {
        sent = options.body.get('message');
        return { ok: true, json: async () => ({ success: false }) };
    }, { value: 'ABCDEFGHIJKL', cols: 5 });
    assert.equal(view.editor.rows, 3);
    await view.submit();
    assert.equal(sent, 'ABCDE\nFGHIJ\nKL');
});

test('editing before a soft wrap reflows the draft and preserves explicit breaks and the caret', async () => {
    let sent;
    const view = composerHarness(async (url, options) => {
        sent = options.body.get('message');
        return { ok: true, json: async () => ({ success: false }) };
    }, { value: 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789\nLATER LINE' });
    view.editor.value = 'ABCDE12fGHIJKLMNOPQRSTUVWXYZ0123456789\nLATER LINE';
    view.editor.selectionStart = 8;
    view.input();
    assert.equal(view.editor.selectionStart, 8);
    assert.equal(view.editor.value, 'ABCDE12FGHIJKLMNOPQRSTUVWXYZ0123456789\nLATER LINE');
    await view.submit();
    assert.equal(sent, 'ABCDE12FGHIJKLMNOPQRSTUV\nWXYZ0123456789\nLATER LINE');
    assert.equal(view.editor.value, 'ABCDE12FGHIJKLMNOPQRSTUVWXYZ0123456789\nLATER LINE');
});

test('TELEX drafts normalize German characters before wrapping and enforcing length', () => {
    const view = composerHarness(() => {}, { value: 'O\u0308l üben' });
    assert.equal(view.editor.value, 'OEL UEBEN');
    view.editor.value = 'A'.repeat(23) + 'ß';
    view.editor.selectionStart = 24;
    view.input();
    assert.equal(view.editor.value, 'A'.repeat(23) + 'SS');
    assert.equal(view.wrapped(), 'A'.repeat(23) + 'S\nS');
    view.editor.maxLength = 27;
    view.editor.value += 'ä';
    view.editor.selectionStart = 26;
    view.input();
    assert.equal(view.editor.value, 'A'.repeat(23) + 'SS');
});

test('a rejected submission leaves the draft editable and shows the reason', async () => {
    const view = composerHarness(async () => ({
        ok: true,
        json: async () => ({ success: false, message: 'Hoppie: Rejected.', submission: 'next' }),
    }));
    await view.submit();
    assert.equal(view.button.disabled, false);
    assert.equal(view.editor.value, 'CHECK IN WITH OPS');
    assert.equal(view.status.state, 'error');
    assert.equal(view.status.textContent, 'Hoppie: Rejected.');
});

test('a 24-character TELEX reaches the server and a non-JSON rejection shows its HTTP status', async () => {
    const value = '123456789012345678901234';
    const view = composerHarness(async () => ({
        ok: false,
        status: 403,
        json: async () => { throw new SyntaxError('HTML response'); },
    }), { value });
    await view.submit();
    assert.equal(view.button.disabled, false);
    assert.equal(view.editor.value, value);
    assert.equal(view.status.state, 'error');
    assert.equal(view.status.textContent, 'OPS could not complete the request (HTTP 403).');
});

test('FLT INFO opens the authenticated briefing and opens TELEX without a loading toast', async () => {
    const script = sharedScripts + fs.readFileSync(path.join(__dirname, '../httpdocs/ops.js'), 'utf8');
    let close;
    let modalOpened = false;
    let focusRestored = false;
    let click;
    let request;
    let composerOpened = false;
    let failComposer = true;
    const composer = { addEventListener() {} };
    const notice = noticeHarness();
    const loading = {};
    const errorText = {};
    const retry = { addEventListener(event, callback) { this.click = callback; } };
    let content;
    const dialog = {
        dataset: { flightCallsign: 'DLH123' },
        querySelectorAll: () => [],
        open: false,
        addEventListener(event, listener) { if (event === 'close') close = listener; },
        showModal() { modalOpened = this.open = true; },
        close() { this.open = false; close(); },
        querySelector(selector) {
            return ({ '[role="status"]': loading, '[role="alert"]': errorText,
                'button[type="button"]': retry, h2: { focus() {} } })[selector] ?? notice.notice;
        },
        replaceChildren(html) { content = html; },
        remove() {},
    };
    const host = {
        innerHTML: '',
        querySelector(selector) {
            if (selector === 'dialog' && this.innerHTML) return this.innerHTML.includes('composer') ? composer : dialog;
            return dialog.open ? dialog : null;
        },
    };
    const globals = {
        document: {
            createElement() {
                const template = { content: { querySelector: () => ({ dataset: dialog.dataset, childNodes: [template.innerHTML] }) } };
                return template;
            },
            querySelector: selector => ({ '#composer-host': host, '[data-action-notice]': notice.notice })[selector],
            querySelectorAll: () => [], addEventListener(event, listener) { if (event === 'click') click = listener; },
        },
        window: { location: new URL('https://ops.example.com/?station=DLHOPS'), addEventListener() {} },
        URL, AbortController, setTimeout, clearTimeout,
        fetch: async (url, options) => {
            request = { url, options };
            if (url.searchParams.get('action') === 'composer') {
                if (failComposer) throw new Error('Could not open TELEX.');
                return { ok: true, json: async () => ({ composer: '<dialog>TELEX composer</dialog>' }) };
            }
            return { ok: true, json: async () => ({ flightInfo: '<dialog>Flight briefing</dialog>' }) };
        },
    };
    vm.runInNewContext(script, globals);
    globals.initComposer = opened => { composerOpened = opened === composer; };
    const button = {
        dataset: { flightInfo: 'DLH123' }, isConnected: true,
        setAttribute() {}, removeAttribute() {}, focus() { focusRestored = true; },
    };
    const originalFetch = globals.fetch;
    let finish;
    globals.fetch = () => new Promise(resolve => { finish = resolve; });
    const slow = globals.openFlightInfo({ ...button, dataset: { flightInfo: 'DLH999' } });
    assert.equal(dialog.open, true);
    assert.equal(loading.hidden, false);
    assert.match(host.innerHTML, /flight-placeholder/);
    dialog.close();
    finish({ ok: true, json: async () => ({ flightInfo: 'obsolete' }) });
    await slow;
    assert.equal(dialog.open, false);
    assert.equal(content, undefined);
    globals.fetch = async () => { throw new Error('Temporary outage'); };
    button.dataset.flightId = '42';
    await globals.openFlightInfo(button);
    assert.equal(errorText.textContent, 'Temporary outage');
    assert.equal(retry.hidden, false);
    let expire;
    globals.setTimeout = callback => { expire = callback; };
    globals.fetch = (url, { signal }) => new Promise((resolve, reject) => {
        signal.addEventListener('abort', () => reject(new Error('Aborted')));
    });
    const stalled = retry.click();
    expire();
    await stalled;
    assert.equal(dialog.open, true);
    assert.equal(errorText.textContent, 'Flight info timed out.');
    assert.equal(retry.hidden, false);
    globals.setTimeout = setTimeout;
    globals.fetch = originalFetch;
    await retry.click();
    assert.equal(content, '<dialog>Flight briefing</dialog>');
    assert.equal(request.url.searchParams.get('flight_id'), '42');
    assert.equal(request.url.searchParams.get('action'), 'flight-info');
    assert.equal(request.url.searchParams.get('aircraft'), 'DLH123');
    assert.equal(request.options.headers.Accept, 'application/json');
    assert.equal(modalOpened, true);
    dialog.close();
    assert.equal(focusRestored, true);
    button.dataset.flightMessage = '713';
    await globals.openFlightInfo(button);
    assert.equal(request.url.searchParams.get('flight_message'), '713');
    focusRestored = false;
    const link = { href: 'https://ops.example.com/?aircraft=DLH123', textContent: 'TELEX', setAttribute() {}, removeAttribute() {} };
    const event = { target: { closest: selector => selector === '[data-composer]' ? link : null }, preventDefault() {} };
    await click(event);
    assert.equal(dialog.open, true);
    assert.equal(composerOpened, false);
    failComposer = false;
    await click(event);
    assert.equal(link.textContent, 'TELEX');
    assert.equal(dialog.open, false);
    assert.equal(composerOpened, true);
    assert.equal(focusRestored, false);
});

test('the composer enforces the server-provided limit for automatic dual delivery', async () => {
    const view = composerHarness(() => assert.fail('The overlong draft must not be sent.'), {
        networks: ['hoppie', 'sayintentions'],
        value: 'A'.repeat(100),
    });
    await view.submit();
    assert.match(view.status.textContent, /between 1 and 97 characters/);
});

test('inserting a template replaces the draft and the editor blocks overflow after wrapping', () => {
    const view = composerHarness(() => assert.fail('Editing must not send a request.'));
    view.insertTemplate();
    assert.equal(view.editor.value, 'ADVISE ETA');
    view.editor.maxLength = 25;
    view.editor.value = 'a'.repeat(25);
    view.editor.selectionStart = 25;
    view.input();
    assert.equal(view.editor.value, 'ADVISE ETA');
    view.editor.value = 'a'.repeat(24);
    view.editor.selectionStart = 24;
    view.input();
    assert.equal(view.editor.value, 'A'.repeat(24));
});

test('disabled control hints announce the reason and block the original click', () => {
    const listeners = {};
    const alerts = [];
    const script = fs.readFileSync(path.join(__dirname, '../httpdocs/ops-disabled.js'), 'utf8');
    vm.runInNewContext(script, {
        document: { addEventListener: (event, fn) => { listeners[event] = fn; }, querySelectorAll: () => [] },
        MutationObserver: class { observe() {} },
        window: { alert: text => alerts.push(text) },
    });
    const control = { disabled: true, dataset: { disabledReason: 'TELEX via SayIntentions is currently unavailable.' } };
    const hint = { previousElementSibling: control };
    let blocked = 0;
    const click = {
        target: { closest: () => hint },
        preventDefault: () => { blocked++; },
        stopPropagation: () => { blocked++; },
    };
    listeners.click(click);
    assert.deepEqual(alerts, [control.dataset.disabledReason]);
    assert.equal(blocked, 2);
    control.disabled = false;
    listeners.click(click);
    assert.equal(alerts.length, 1);
    assert.equal(blocked, 2);
});

test('notification quiet hours work across midnight and end at the selected time', () => {
    const { inQuietHours } = composerHarness(() => {});
    assert.equal(inQuietHours('22:00', '06:00', new Date(2026, 11, 20, 23, 0)), true);
    assert.equal(inQuietHours('22:00', '06:00', new Date(2026, 11, 20, 1, 0)), true);
    assert.equal(inQuietHours('22:00', '06:00', new Date(2026, 11, 20, 6, 0)), false);
    assert.equal(inQuietHours('12:00', '14:00', new Date(2026, 11, 20, 12, 0)), true);
    assert.equal(inQuietHours('', '', new Date()), false);
});

test('the shared template editor switches between editing and a new template', () => {
    const { initTemplateEditor } = composerHarness(() => {});
    let change;
    const select = {
        value: '2',
        get selectedOptions() {
            return this.value === '0' ? [{ value: '0' }] : [{ value: '2', textContent: 'Advise ETA', dataset: { text: 'Advise ETA' } }];
        },
        addEventListener: (event, listener) => { change = listener; },
    };
    const remove = {};
    const status = {};
    const elements = { template_id: {}, title: {},
        body: { value: '', selectionStart: 0, addEventListener() {}, setSelectionRange() {} } };
    const form = {
        elements,
        querySelector: name => ({
            '[data-template-list]': select,
            '[data-delete-template]': remove,
            '[data-status]': status,
        })[name],
    };
    initTemplateEditor(form);
    change();
    assert.equal(elements.template_id.value, '2');
    assert.equal(elements.title.value, 'Advise ETA');
    assert.equal(elements.body.value, 'ADVISE ETA');
    assert.equal(remove.hidden, false);
    select.value = '0';
    change();
    assert.equal(elements.template_id.value, '0');
    assert.equal(elements.title.value, '');
    assert.equal(elements.body.value, '');
    assert.equal(remove.hidden, true);
});

test('message filters debounce callsign input and replace the listing without navigating away', async () => {
    const script = sharedScripts + fs.readFileSync(path.join(__dirname, '../httpdocs/ops.js'), 'utf8');
    const handlers = {};
    const makeButton = () => ({
        hidden: true, textContent: '', attributes: { 'aria-expanded': 'false' },
        getAttribute(name) { return this.attributes[name]; },
        setAttribute(name, value) { this.attributes[name] = value; },
    });
    const expandAll = makeButton();
    const boxes = [40, 100, 120, 40].map((scrollHeight, index) => {
        const preview = {
            hidden: false,
            firstElementChild: { clientHeight: 40, scrollHeight },
            classList: { toggle() {} },
            toggleAttribute(name, value) { this[name] = value; },
        };
        const original = index % 2 === 1 ? { hidden: true } : null;
        const toggle = makeButton();
        const box = {
            preview, original, toggle,
            querySelector: selector => ({
                '[data-telex-preview]': preview,
                '[data-telex-original]': original,
                '[data-telex-toggle]': toggle,
                '[data-telex-toggle]:not([hidden])': toggle.hidden ? null : toggle,
            })[selector],
        };
        toggle.closest = selector => selector === '[data-telex-message]' ? box : null;
        toggle.contains = target => target === toggle;
        return box;
    });
    const findPreviews = selector => selector === '[data-telex-message]' ? boxes : [];
    const rows = { innerHTML: '', contains: () => false, querySelectorAll: findPreviews };
    const pages = {};
    const mobileSort = {};
    const headings = {};
    let sortFocus = '';
    const notice = {};
    const actionNotice = noticeHarness();
    const filterToggle = {
        hidden: true, textContent: 'Show filters', expanded: 'false',
        getAttribute() { return this.expanded; },
        setAttribute(name, value) { this.expanded = value; },
        addEventListener(event, listener) { handlers.toggleFilters = listener; },
    };
    const field = { name: 'callsign', value: '' };
    const message = { name: 'message', value: '', focus() {} };
    const clearMessage = { dataset: { clearFilter: 'message' } };
    const order = { name: 'order', type: 'hidden', value: 'desc' };
    const messageSort = { name: 'message_sort', type: 'hidden', value: 'time' };
    const from = { name: 'date_from', type: 'datetime-local', value: '' };
    const elements = Object.assign([field, order, messageSort, from, message], {
        order, message_sort: messageSort, namedItem: name => elements.find(element => element.name === name),
    });
    function sortMessages(field, direction, activation = { detail: 0 }) {
        const href = 'https://ops.example.com/?message_sort=' + field + '&order=' + direction + '#messages-dashboard';
        const link = { href, dataset: { sortLink: field }, closest: selector => selector === '.mobile-sort' ? {} : null };
        handlers.boardClick({ ...activation, preventDefault() {}, target: { closest: () => link } });
    }
    const form = {
        action: 'https://ops.example.com/',
        elements,
        querySelector: () => null,
        querySelectorAll: () => [clearMessage],
        setAttribute() {},
        removeAttribute() {},
        addEventListener: (event, listener) => { handlers[event] = listener; },
    };
    let deleted = false;
    let allowDelete = false;
    let deletePrompt;
    const deleteButton = { disabled: false, dataset: { deleteMessage: '24' } };
    const unreadLabel = { hidden: false };
    const readRow = { dataset: { unreadId: '25' }, querySelector: () => unreadLabel };
    const readAttributes = new Map();
    const readToggle = {
        dataset: { readToggle: '25' }, closest: () => readRow, textContent: 'Mark read',
        setAttribute: (name, value) => readAttributes.set(name, value),
        removeAttribute: name => readAttributes.delete(name),
    };
    const board = {
        dataset: { latest: '0', unread: '0', csrf: 'sample-csrf' },
        addEventListener: (event, listener) => { handlers[event === 'change' ? 'boardChange' : 'boardClick'] = listener; },
        querySelectorAll(selector) {
            if (selector === '[data-expand-all]') return [expandAll];
            if (selector === '[data-telex-toggle]:not([hidden])') return boxes.map(box => box.toggle).filter(button => !button.hidden);
            return findPreviews(selector);
        },
        scrollIntoView() {},
        querySelector: name => ({
            '[data-message-filters]': form,
            '[data-messages]': rows,
            '[data-pagination]': pages,
            '[data-message-notice]': notice,
            '[data-message-filter-toggle]': filterToggle,
            '[data-expand-all]': expandAll,
            '[data-message-mobile-sort]': mobileSort,
            '[data-message-headings]': headings,
            '.mobile-sort [data-sort-link="callsign"]': { focus() { sortFocus = 'callsign'; } },
            h2: { focus() {} },
            'tr[data-message-id="24"]': { remove() { deleted = true; } },
            '[data-delete-message="24"]': deleteButton,
            '[data-read-toggle="25"]': readToggle,
        })[name],
    };
    const requests = [];
    const history = [];
    const timers = new Map();
    let timerId = 0;
    let respondToResend;
    let dashboardInterval;
    let selection;
    let response = { listing: { rows: '<tr></tr>', pagination: '' }, latest: 0, latestMessage: 7, unread: 0 };
    const welcome = { hidden: false };
    let fitNavigation;
    const navigation = {
        dataset: { refreshSeconds: '240' }, clientWidth: 1000, children: [],
        get scrollWidth() { return Math.max(this.clientWidth, welcome.hidden ? 560 : 900); },
        querySelector: selector => selector === '.welcome' ? welcome : null,
    };
    const globals = {
        ResizeObserver: class {
            constructor(callback) { fitNavigation = callback; }
            observe() {}
        },
        document: {
            querySelector: selector => ({
                '#messages-dashboard': board,
                '[data-action-notice]': actionNotice.notice,
                '.page-header': { querySelector: selector => selector === 'nav' ? navigation : {} },
                '[data-ops-navigation]': navigation,
            })[selector] ?? null,
            querySelectorAll: findPreviews,
            addEventListener: (event, listener) => { if (event === 'click') handlers.documentClick = listener; },
        },
        window: {
            getSelection: () => selection,
            addEventListener: (event, listener) => { handlers[event] = listener; },
            confirm: prompt => { deletePrompt = prompt; return allowDelete; },
            history: {
                replaceState(state, title, url) {
                    history.push(url.href);
                    globals.window.location = new URL(url);
                },
                pushState(state, title, url) { this.replaceState(state, title, url); },
            },
            location: new URL('https://ops.example.com/?message_page=2'),
        },
        URL, URLSearchParams, AbortController, CSS: { escape: field => field },
        FormData: class { *[Symbol.iterator]() { for (const element of elements) yield [element.name, element.value]; } },
        setTimeout: callback => { timers.set(++timerId, callback); return timerId; },
        clearTimeout: id => timers.delete(id),
        setInterval: (callback, delay) => { dashboardInterval = delay; },
        fetch: async (url, options) => {
            if (options.method === 'POST') {
                requests.push(options.body);
                return new Promise(resolve => { respondToResend = resolve; });
            }
            requests.push(url);
            return { ok: true, json: async () => response };
        },
    };
    vm.runInNewContext(script, globals);
    for (const [width, hidden] of [[1000, false], [800, true], [390, true], [1000, false]]) {
        navigation.clientWidth = width;
        fitNavigation();
        assert.equal(welcome.hidden, hidden);
    }
    const [oneLine, longMessage, otherLongMessage, shortFramed] = boxes.map(box => box.toggle);
    const clickExpand = (selector, button) => handlers.documentClick({ target: { closest: name => name === selector ? button : null } });
    assert.equal(oneLine.hidden, true);
    assert.equal(longMessage.hidden, false);
    assert.equal(shortFramed.hidden, false);
    assert.equal(boxes[1].preview['data-overflow'], true);
    assert.equal(boxes[3].preview['data-overflow'], false);
    assert.equal(expandAll.title, 'Expand all messages');
    selection = { type: 'Range', containsNode: node => node === boxes[1] };
    await clickExpand('[data-telex-message]', boxes[1]);
    assert.equal(longMessage.getAttribute('aria-expanded'), 'false');
    await handlers.documentClick({ target: longMessage });
    assert.equal(longMessage.getAttribute('aria-label'), 'Collapse message');
    assert.equal(boxes[1].preview.hidden, true);
    assert.equal(boxes[1].original.hidden, false);
    selection = null;
    await clickExpand('[data-telex-message]', boxes[1]);
    assert.equal(longMessage.getAttribute('aria-expanded'), 'true');
    await handlers.documentClick({ target: longMessage });
    assert.equal(longMessage.getAttribute('aria-expanded'), 'false');
    await clickExpand('[data-telex-message]', boxes[1]);
    assert.equal(longMessage.getAttribute('aria-expanded'), 'true');
    assert.equal(otherLongMessage.getAttribute('aria-expanded'), 'false');
    await clickExpand('[data-expand-all]', expandAll);
    assert.equal(otherLongMessage.getAttribute('aria-label'), 'Collapse message');
    assert.equal(boxes[3].original.hidden, false);
    assert.equal(expandAll.title, 'Collapse all messages');
    await clickExpand('[data-expand-all]', expandAll);
    assert.equal(longMessage.getAttribute('aria-label'), 'Expand message');
    assert.equal(otherLongMessage.getAttribute('aria-label'), 'Expand message');
    assert.equal(boxes[1].preview.hidden, false);
    assert.equal(boxes[1].original.hidden, true);
    assert.equal(boxes[3].original.hidden, true);
    assert.equal(expandAll.title, 'Expand all messages');
    assert.equal(dashboardInterval, 240000);
    assert.equal(filterToggle.hidden, false);
    assert.equal(filterToggle.expanded, 'false');
    handlers.toggleFilters();
    assert.equal(filterToggle.expanded, 'true');
    assert.equal(filterToggle.textContent, 'Hide filters');
    field.value = 'MQ';
    handlers.input({ target: field });
    field.value = 'MQT';
    handlers.input({ target: field });
    assert.equal(requests.length, 0);
    assert.equal(timers.size, 1);
    timers.get(timerId)();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(requests.length, 1);
    assert.equal(requests[0].searchParams.get('callsign'), 'MQT');
    assert.equal(requests[0].searchParams.has('message_page'), false);
    assert.equal(rows.innerHTML, '<tr></tr>');
    assert.deepEqual(history, ['https://ops.example.com/?callsign=MQT']);
    assert.equal(filterToggle.expanded, 'true');
    handlers.toggleFilters();
    assert.equal(filterToggle.expanded, 'false');
    assert.equal(filterToggle.textContent, 'Show filters');
    assert.equal(field.value, 'MQT');
    assert.equal(requests.length, 1);
    from.value = '2026-02-20T14:37';
    handlers.change({ target: from });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(requests[1].searchParams.get('date_from'), '2026-02-20T14:37');
    sortMessages('time', 'asc');
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(requests[2].searchParams.get('order'), 'asc');
    assert.equal(order.value, 'asc');

    const resendAttributes = new Map();
    const resend = {
        disabled: false, isConnected: true,
        setAttribute: (name, value) => resendAttributes.set(name, value),
        removeAttribute: name => resendAttributes.delete(name),
        dataset: { resendId: '23', callsign: 'DLH123', submission: 'fixture-submission' },
    };
    await globals.resendTelex(resend);
    assert.match(deletePrompt, /really want to resend this TELEX to DLH123/);
    assert.equal(requests.length, 3);
    allowDelete = true;
    const pending = globals.resendTelex(resend);
    assert.equal(resend.disabled, true);
    assert.equal(resendAttributes.get('aria-busy'), 'true');
    await globals.resendTelex(resend);
    assert.equal(requests.length, 4);
    assert.equal(requests[3].get('action'), 'resend');
    assert.equal(requests[3].get('submission'), 'fixture-submission');
    respondToResend({ ok: false, json: async () => ({ message: 'This automatic TELEX cannot be resent.' }) });
    await pending;
    assert.equal(resend.disabled, false);
    assert.equal(resendAttributes.has('aria-busy'), false);
    assert.equal(actionNotice.textContent, 'This automatic TELEX cannot be resent.');

    allowDelete = false;
    await globals.deleteMessage(deleteButton);
    assert.match(deletePrompt, /from the OPS log.*cannot be unsent/);
    assert.equal(requests.length, 4);
    allowDelete = true;
    const deletion = globals.deleteMessage(deleteButton);
    assert.equal(deleteButton.disabled, true);
    assert.equal(actionNotice.textContent, 'Deleting from the OPS log…');
    assert.equal(requests[4].get('action'), 'delete_message');
    assert.equal(requests[4].get('message_id'), '24');
    assert.equal(requests[4].get('csrf'), 'sample-csrf');
    respondToResend({ ok: true, json: async () => ({ unread: 0, latest: 0 }) });
    await deletion;
    assert.equal(deleted, true);
    assert.equal(actionNotice.textContent, 'Removed from the OPS log.');

    await new Promise(resolve => setImmediate(resolve));
    const before = requests.length;
    message.value = 'AB';
    handlers.input({ target: message });
    timers.get(timerId)();
    assert.equal(requests.length, before);
    assert.equal(clearMessage.hidden, false);

    message.value = '  ETA  ';
    handlers.input({ target: message });
    timers.get(timerId)();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(requests.at(-1).searchParams.get('message'), 'ETA');
    assert.equal(requests.at(-1).searchParams.get('callsign'), 'MQT');
    assert.equal(requests.at(-1).searchParams.get('order'), 'asc');

    const pageSelect = { name: 'message_page', value: '2', dataset: { pageUrl: '?message=ETA&callsign=MQT', currentPage: '1' } };
    await handlers.boardChange({ target: { closest: () => pageSelect } });
    assert.equal(requests.at(-1).searchParams.get('message_page'), '2');
    assert.equal(requests.at(-1).searchParams.get('message'), 'ETA');

    handlers.click({ target: { closest: () => clearMessage } });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(clearMessage.hidden, true);
    assert.equal(requests.at(-1).searchParams.has('message'), false);
    assert.equal(requests.at(-1).searchParams.get('callsign'), 'MQT');

    globals.window.location = new URL('?message=STAND&callsign=MQT', form.action);
    handlers.popstate();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(message.value, 'STAND');
    assert.equal(clearMessage.hidden, false);
    const resetLink = { href: form.action, hasAttribute: () => true };
    handlers.boardClick({ preventDefault() {}, target: { closest: () => resetLink } });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(clearMessage.hidden, true);
    assert.equal(field.value, '');
    assert.equal(requests.at(-1).searchParams.has('message'), false);

    response = { listing: { rows: '<tr><td>DEPINFO</td></tr>', pagination: '' }, latest: 0, latestMessage: 8, unread: 0 };
    await globals.pollMessages();
    assert.equal(requests.at(-1).searchParams.get('after'), '7');
    assert.equal(rows.innerHTML, '<tr><td>DEPINFO</td></tr>');
    response = { latest: 0, latestMessage: 8, unread: 0 };
    await globals.pollMessages();
    assert.equal(requests.at(-1).searchParams.get('after'), '8');

    const read = globals.toggleMessageRead(readToggle);
    assert.equal(requests.at(-1).get('action'), 'read');
    assert.equal(readAttributes.get('aria-disabled'), 'true');
    assert.equal(readRow.dataset.unreadId, undefined);
    assert.equal(unreadLabel.hidden, true);
    assert.equal(readToggle.textContent, 'Mark unread');
    respondToResend({ ok: true, json: async () => ({ unread: 0 }) });
    await read;
    assert.equal(notice.hidden, true);
    assert.equal(readRow.dataset.unreadId, undefined);
    assert.equal(unreadLabel.hidden, true);
    assert.equal(readToggle.textContent, 'Mark unread');

    const unread = globals.toggleMessageRead(readToggle);
    assert.equal(requests.at(-1).get('action'), 'unread');
    assert.equal(readRow.dataset.unreadId, '25');
    assert.equal(unreadLabel.hidden, false);
    response = { ...response, unread: 1 };
    respondToResend({ ok: true, json: async () => ({ unread: 1 }) });
    await unread;
    assert.equal(notice.textContent, '1 unread message across all pages');
    assert.equal(notice.hidden, false);
    assert.equal(readRow.dataset.unreadId, '25');
    assert.equal(unreadLabel.hidden, false);
    assert.equal(readToggle.textContent, 'Mark read');
    assert.equal(readAttributes.has('aria-disabled'), false);

    const failed = globals.toggleMessageRead(readToggle);
    assert.equal(readRow.dataset.unreadId, undefined);
    respondToResend({ ok: false, json: async () => ({ message: 'Could not save.' }) });
    await failed;
    assert.equal(readRow.dataset.unreadId, '25');
    assert.equal(readToggle.textContent, 'Mark read');

    response = { listing: { rows: '<tr><td>Sorted by callsign</td></tr>', pagination: '',
        mobileSort: '<a data-sort-direction="asc">C/S</a>', headings: '<th aria-sort="ascending">OPS ↔ C/S</th>' },
        latest: 0, latestMessage: 8, unread: 1 };
    sortMessages('callsign', 'asc');
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(requests.at(-1).searchParams.get('message_sort'), 'callsign');
    assert.equal(requests.at(-1).searchParams.get('order'), 'asc');
    assert.equal(sortFocus, 'callsign');
    assert.equal(mobileSort.innerHTML, response.listing.mobileSort);
    assert.equal(headings.innerHTML, response.listing.headings);
    sortFocus = '';
    sortMessages('callsign', 'desc', { detail: 0, pointerType: 'touch' });
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(order.value, 'desc');
    assert.equal(sortFocus, '');
});

test('flight pagination and sorting share the URL and ignore a refresh started before the page change', async () => {
    const script = sharedScripts + fs.readFileSync(path.join(__dirname, '../httpdocs/ops.js'), 'utf8');
    const requests = [];
    let completeOldPoll;
    const panel = {
        dataset: {},
        innerHTML: 'initial',
        addEventListener() {},
        setAttribute() {},
        removeAttribute() {},
        querySelector: () => null,
        contains: () => false,
    };
    const window = {
        location: new URL('https://ops.example.com/'),
        history: {
            replaceState(_state, _title, url) { window.location = new URL(url); },
            pushState(_state, _title, url) { window.location = new URL(url); },
        },
        addEventListener() {},
    };
    const context = {
        URL, AbortController, window, setInterval() {},
        document: {
            title: 'OPS',
            querySelector: selector => selector === '[data-active-flights]' ? panel : null,
            querySelectorAll: () => [],
            addEventListener() {},
        },
        fetch(url) {
            requests.push(new URL(url));
            if (requests.length === 1) {
                return new Promise(resolve => {
                    completeOldPoll = () => resolve({ ok: true, json: async () => ({ activeFlights: 'old default' }) });
                });
            }
            return Promise.resolve({ ok: true, json: async () => ({ activeFlights: 'sorted list' }) });
        },
    };
    const actions = vm.runInNewContext(script + '\n({ loadFlightListing, pollMessages })', context);
    const oldPoll = actions.pollMessages();
    await actions.loadFlightListing(new URL('?flight_sort=pilot&flight_order=desc', window.location), 'replace', 'a');
    assert.equal(requests[1].searchParams.get('action'), 'active-flights');
    assert.equal(window.location.searchParams.get('flight_sort'), 'pilot');
    assert.equal(window.location.searchParams.get('flight_order'), 'desc');
    await actions.loadFlightListing(new URL('?flight_sort=pilot&flight_order=desc&flight_page=3', window.location), 'push');
    assert.equal(window.location.searchParams.get('flight_page'), '3');
    completeOldPoll();
    await oldPoll;
    assert.equal(panel.innerHTML, 'sorted list');
    await actions.pollMessages();
    assert.equal(requests[3].searchParams.get('flight_sort'), 'pilot');
    assert.equal(requests[3].searchParams.get('flight_order'), 'desc');
    assert.equal(requests[3].searchParams.get('flight_page'), '3');
    assert.equal(requests[3].searchParams.has('message_page'), false);
});

test('pilot overview uses the supplied default refresh interval only when visible and catches up on return', () => {
    const script = sharedScripts + fs.readFileSync(path.join(__dirname, '../httpdocs/ops.js'), 'utf8');
    let now = 0;
    let reloads = 0;
    const listeners = {};
    const timers = [];
    const ofpEvents = {};
    const pdf = { removeAttribute: name => { delete pdf[name]; } };
    const external = { addEventListener: (event, listener) => { ofpEvents.external = listener; } };
    const ofpLink = { href: 'https://cdn.vamsys.xyz/sb_ofp/1234567890-1234567',
        addEventListener: (event, listener) => { ofpEvents.preview = listener; } };
    const ofpDialog = {
        open: false, querySelector: selector => selector === 'iframe' ? pdf : external,
        addEventListener: (event, listener) => { ofpEvents[event] = listener; },
        showModal() { this.open = true; }, close() { this.open = false; ofpEvents.close(); },
    };
    const document = {
        hidden: false,
        querySelector: selector => ({
            '[data-pilot-refresh]': { dataset: { refreshSeconds: '120' } },
            '[data-ofp-dialog]': ofpDialog, '[data-ofp-preview]': ofpLink,
        })[selector] ?? null,
        querySelectorAll: () => [],
        addEventListener: (event, listener) => { listeners[event] = listener; },
    };
    vm.runInNewContext(script, {
        document, navigator: { pdfViewerEnabled: true, maxTouchPoints: 0 },
        window: { addEventListener: (event, listener) => { listeners[event] = listener; }, location: { reload: () => { reloads++; } } },
        Date: { now: () => now },
        setInterval: (callback, delay) => timers.push({ callback, delay }),
    });
    assert.equal(timers.length, 1);
    assert.equal(timers[0].delay, 120000);
    now = 60000;
    document.hidden = true;
    listeners.visibilitychange();
    document.hidden = false;
    listeners.visibilitychange();
    assert.equal(reloads, 0);
    now = 120000;
    timers[0].callback();
    assert.equal(reloads, 1);
    document.hidden = true;
    now = 360000;
    timers[0].callback();
    assert.equal(reloads, 1);
    document.hidden = false;
    listeners.visibilitychange();
    assert.equal(reloads, 2);
    timers[0].callback();
    assert.equal(reloads, 2);
    now = 480000;
    let prevented = false;
    ofpEvents.preview({ button: 0, ctrlKey: true, preventDefault: () => { prevented = true; } });
    assert.equal(prevented, false);
    ofpEvents.preview({ button: 0, preventDefault: () => { prevented = true; } });
    assert.equal(prevented, true);
    assert.equal(pdf.src, ofpLink.href);
    assert.equal(ofpDialog.open, true);
    timers[0].callback();
    assert.equal(reloads, 2);
    ofpEvents.external();
    assert.equal(ofpDialog.open, false);
    assert.equal(pdf.src, undefined);
    listeners.pageshow({ persisted: true });
    assert.equal(reloads, 3);
});
