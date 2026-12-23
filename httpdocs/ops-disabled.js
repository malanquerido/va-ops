const explainableControl = 'button, input[type="checkbox"]';
const disabledHints = new WeakMap();

function disabledControlReason(control) {
    return control.dataset.disabledReason || control.closest('[data-disabled-context]')?.dataset.disabledContext
        || 'This control is temporarily unavailable while OPS completes a request.';
}

function syncDisabledHint(control) {
    const hint = disabledHints.get(control);
    if (!control.disabled || control.hidden) {
        if (hint) {
            const restoreFocus = document.activeElement === hint || document.activeElement === control;
            hint.parentElement.replaceWith(control);
            disabledHints.delete(control);
            if (restoreFocus && !control.hidden) control.focus({ preventScroll: true });
        }
        return;
    }
    if (hint) {
        hint.title = disabledControlReason(control);
        return;
    }

    const wrapper = document.createElement('span');
    wrapper.className = 'disabled-control';
    const explanation = document.createElement('span');
    explanation.className = 'disabled-control-hint';
    explanation.setAttribute('role', 'button');
    explanation.tabIndex = 0;
    const label = control.getAttribute('aria-label') || control.labels?.[0]?.textContent.trim()
        || control.textContent.trim() || 'this setting';
    explanation.setAttribute('aria-label', `Why ${label} is unavailable`);
    explanation.title = disabledControlReason(control);
    control.before(wrapper);
    wrapper.append(control, explanation);
    disabledHints.set(control, explanation);
}

function findDisabledControls(root) {
    if (root.matches?.(explainableControl)) syncDisabledHint(root);
    root.querySelectorAll('button:disabled, input[type="checkbox"]:disabled').forEach(syncDisabledHint);
}

document.addEventListener('click', event => {
    const hint = event.target.closest('.disabled-control-hint');
    const control = hint?.previousElementSibling ?? event.target.closest('label')?.querySelector('input[type="checkbox"]:disabled');
    if (!control?.disabled || control.hidden) return;
    event.preventDefault();
    event.stopPropagation();
    window.alert(disabledControlReason(control));
}, true);

document.addEventListener('keydown', event => {
    const hint = event.target.closest('.disabled-control-hint');
    if (!hint || !['Enter', ' '].includes(event.key)) return;
    event.preventDefault();
    if (!event.repeat) hint.click();
});

findDisabledControls(document);
new MutationObserver(records => {
    for (const record of records) {
        if (record.type === 'attributes') {
            if (record.target.matches(explainableControl)) syncDisabledHint(record.target);
        } else {
            for (const node of record.addedNodes) {
                if (node.nodeType === 1) findDisabledControls(node);
            }
        }
    }
}).observe(document.body, {
    childList: true, subtree: true, attributes: true, attributeFilter: ['disabled', 'hidden', 'data-disabled-reason'],
});
