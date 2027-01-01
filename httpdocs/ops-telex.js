const telexReplacements = { ä: 'AE', Ä: 'AE', ö: 'OE', Ö: 'OE', ü: 'UE', Ü: 'UE', ß: 'SS', ẞ: 'SS' };

function normalizeTelex(text) {
    return text.normalize('NFC').replace(/[äÄöÖüÜßẞ]/g, letter => telexReplacements[letter])
        .replace(/[a-z]/g, letter => letter.toUpperCase());
}

const telexLineWidth = 24;

function wrapTelex(text, width = telexLineWidth) {
    const chunk = new RegExp(`[\\s\\S]{1,${width}}`, 'gu');
    return text.split('\n').map(line => line.match(chunk)?.join('\n') ?? '').join('\n');
}

function resizeTelex(editor, wrapped) {
    const lines = wrapped.split('\n').length;
    editor.rows = editor.dataset?.framed === 'true' ? lines : Math.max(4, lines + 1);
}

function normalizeTelexField(editor, normalized = normalizeTelex(editor.value)) {
    const text = editor.value;
    if (normalized === text) return;
    const { selectionStart, selectionEnd, selectionDirection } = editor;
    editor.value = normalized;
    editor.setSelectionRange(
        normalizeTelex(text.slice(0, selectionStart)).length,
        normalizeTelex(text.slice(0, selectionEnd)).length,
        selectionDirection
    );
}

function placeTelexCaret(editor, event) {
    if (editor.disabled || event.button !== 0 || event.detail !== 1 || event.shiftKey) return;
    if (event.target === editor) {
        if (editor.selectionStart !== editor.selectionEnd) return;
        const bounds = editor.getBoundingClientRect();
        const lineHeight = parseFloat(getComputedStyle(editor).lineHeight);
        const row = Math.floor((event.clientY - bounds.top) / lineHeight);
        const width = editor.cols || telexLineWidth;
        const line = wrapTelex(editor.value, width).split('\n')[row] ?? '';
        if (event.clientX - bounds.left < line.length * bounds.width / width) return;
    }

    const frame = event.currentTarget;
    const bounds = frame.getBoundingClientRect();
    // A click in a scrollbar gutter is for scrolling, not editing.
    if (event.clientX >= bounds.left + frame.clientLeft + frame.clientWidth
        || event.clientY >= bounds.top + frame.clientTop + frame.clientHeight) return;
    editor.focus({ preventScroll: true });
    const end = editor.value.length;
    editor.setSelectionRange(end, end);
    frame.scrollTop = frame.scrollHeight;
}

function initTelexEditor(editor, multiline = true) {
    normalizeTelexField(editor);
    if (editor.dataset?.framed === 'true') {
        editor.closest('.telex-frame').addEventListener('click', event => placeTelexCaret(editor, event));
    }
    let previous = editor.value;
    const initial = multiline ? wrapTelex(previous, editor.cols) : previous;
    let previousLength = initial.length;
    if (multiline) resizeTelex(editor, initial);

    const update = allowShorter => {
        const normalized = normalizeTelex(editor.value);
        const wrapped = multiline ? wrapTelex(normalized, editor.cols) : normalized;
        const limit = editor.maxLength >= 0 ? editor.maxLength : Infinity;
        // A shorter network limit may apply to an existing draft. Allow the user to shorten it.
        const allowed = allowShorter && normalized.length < previous.length ? Math.max(limit, previousLength - 1) : limit;
        if (wrapped.length <= allowed) {
            normalizeTelexField(editor, normalized);
            previous = editor.value;
            previousLength = wrapped.length;
            if (multiline) resizeTelex(editor, wrapped);
            return true;
        }
        const cursor = Math.max(0, editor.selectionStart - Math.max(0, editor.value.length - previous.length));
        editor.value = previous;
        editor.setSelectionRange(cursor, cursor);
        return false;
    };
    editor.addEventListener('input', event => {
        if (!event?.isComposing) update(true);
    });
    return value => {
        editor.value = value;
        return update(false);
    };
}
