function startCooldown(button, seconds) {
    if (seconds > 0) {
        button.dataset.disabledReason = 'The fleet was refreshed recently. Wait for the cooldown before refreshing it again.';
        button.disabled = true;
        const label = button.textContent;
        button.textContent = 'Refresh available shortly';
        setTimeout(() => {
            button.disabled = false;
            delete button.dataset.disabledReason;
            button.textContent = label;
        }, seconds * 1000);
    }
}

function bindSettingsForm(form) {
    const checkbox = form.elements.enabled;
    const refresh = form.querySelector('[data-cooldown]');
    if (refresh) {
        startCooldown(refresh, Number(refresh.dataset.cooldown));
    }
    if (checkbox) {
        checkbox.addEventListener('change', () => form.requestSubmit());
    }
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (form.getAttribute('aria-busy') === 'true') {
            return;
        }
        const confirmation = event.submitter?.dataset?.confirm;
        if (confirmation && !window.confirm(confirmation)) {
            return;
        }

        const previous = checkbox ? !checkbox.checked : false;
        const body = new FormData(form, event.submitter ?? undefined);
        const controls = checkbox || refresh
            ? [...document.querySelectorAll('form.setting input[type=checkbox], form.fleet-tools button')]
            : [...form.querySelectorAll('input, select, textarea, button')];
        const activeControls = controls.filter(control => !control.disabled);
        const focused = document.activeElement;
        form.setAttribute('aria-busy', 'true');
        activeControls.forEach(control => { control.disabled = true; });
        const report = beginActionFeedback(document.querySelector('[data-action-notice]'), form.dataset.pending);
        const success = form.dataset.success ?? 'Saved.';

        let navigating = false;
        let retry = 0;
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body,
                headers: { Accept: 'application/json' },
            });
            if (refresh && !response.ok) {
                retry = Number(response.headers.get('Retry-After')) || 0;
            }
            if (response.status === 204 && form.dataset.save === 'inline') {
                report('success', success);
                return;
            }
            const data = await response.json().catch(() => ({}));
            const target = form.dataset.target ? document.getElementById(form.dataset.target) : null;
            if (response.ok && form.dataset.save === 'fragment' && target && typeof data.html === 'string') {
                target.innerHTML = data.html;
                bindSettings(target);
                report('success', success);
                return;
            }
            if (!response.ok || form.dataset.save !== 'navigate' || typeof data.location !== 'string') {
                throw new Error(data.message || 'Could not save changes. Try again.');
            }
            window.location.replace(data.location);
            navigating = true;
        } catch (error) {
            if (checkbox) {
                checkbox.checked = previous;
            }
            report('error', error instanceof TypeError ? 'Could not reach OPS. Try saving again.' : error.message);
        } finally {
            if (!navigating) {
                form.removeAttribute('aria-busy');
                activeControls.forEach(control => { control.disabled = false; });
                if (refresh) {
                    startCooldown(refresh, retry);
                }
                if (activeControls.includes(focused) && focused.isConnected && document.activeElement === document.body) {
                    focused.focus({ preventScroll: true });
                }
            }
        }
    });
}

function bindSettings(root) {
    root.querySelectorAll('form[data-save]').forEach(bindSettingsForm);
    for (const input of root.querySelectorAll('[data-telex-field]')) {
        initTelexEditor(input, false);
    }
}

bindSettings(document);
