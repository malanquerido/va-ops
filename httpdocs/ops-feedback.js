function beginActionFeedback(notice, pending = '') {
    if (!notice) return () => {};
    const pendingToast = pending ? showActionToast(notice, 'pending', pending) : null;
    return (state, text = '') => {
        pendingToast?.remove();
        if (state && text) showActionToast(notice, state, text);
    };
}

function showActionToast(notice, state, text) {
    const document = notice.ownerDocument;
    const clock = document.defaultView;
    const toast = document.createElement('div');
    toast.className = 'action-toast';
    toast.dataset.state = state;
    const content = document.createElement('div');
    content.className = 'action-toast-content';
    const message = document.createElement('span');
    message.textContent = text;
    content.append(message);
    toast.append(content);

    if (state !== 'pending') {
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'action-toast-close';
        close.textContent = '×';
        close.setAttribute('aria-label', 'Dismiss notification');
        const dismiss = () => {
            clock.clearTimeout(timer);
            close.disabled = true;
            toast.classList.add('is-dismissing');
            clock.setTimeout(() => toast.remove(), 180);
        };
        const timer = clock.setTimeout(dismiss, state === 'error' ? 20000 : 5000);
        close.addEventListener('click', dismiss);
        content.append(close);
    }

    notice.append(toast);
    return toast;
}
