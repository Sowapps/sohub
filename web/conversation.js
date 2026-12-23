// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(() => {
    const log = document.querySelector('#history');
    if (!log) return;
    let pinned = true;
    let anchor, contact, sent, width, height;
    function remember() {
        if (!active || !log.clientHeight) return;
        width = log.clientWidth;
        height = log.clientHeight;
        pinned = log.scrollHeight - log.clientHeight - log.scrollTop <= 4;
        anchor = null;
        if (pinned) return;
        const top = log.getBoundingClientRect().top;
        for (let i = 0; i < log.children.length; ++i) {
            const rect = log.children[i].getBoundingClientRect();
            if (rect.bottom > top) {
                anchor = {id: active.history[i]?.id, offset: rect.top - top};
                break;
            }
        }
    }
    function position() {
        if (!active || !log.clientHeight) return;
        if (contact !== active.point.id || sent !== active.last?.request_id) pinned = true;
        contact = active.point.id;
        sent = active.last?.request_id;
        if (pinned) {
            log.scrollTop = log.scrollHeight;
        } else if (anchor) {
            const i = active.history.findIndex(item => item.id === anchor.id);
            const row = log.children[i];
            if (row) log.scrollTop += row.getBoundingClientRect().top - log.getBoundingClientRect().top - anchor.offset;
        }
        remember();
    }
    log.addEventListener('scroll', () => {
        // A resize can clamp the scroll offset before ResizeObserver runs.
        // Keep the previous reader anchor until the new geometry is positioned.
        if (width === log.clientWidth && height === log.clientHeight) remember();
    }, {passive: true});
    new MutationObserver(position).observe(log, {childList: true});
    new ResizeObserver(position).observe(log);
    new MutationObserver(() => {
        if (!active) {
            contact = anchor = sent = null;
            pinned = true;
        }
    }).observe(log.closest('#conversation'), {attributes:true, attributeFilter:['hidden']});
})();

if (location.hash === '#devices' && $('nav [data-view="devices"]')) {
    history.replaceState(null, '', location.pathname);
    directory('devices');
}

// Keep the real directory and its controls alongside the thread on large screens.
(() => {
    const thread = document.querySelector('#conversation');
    if (!thread) return;
    const directoryPanel = document.querySelector('#directory');
    const wide = matchMedia('(min-width: 1100px) and (min-height: 601px)');
    function arrange() {
        const hide = !thread.hidden && !wide.matches;
        if (directoryPanel.hidden !== hide) directoryPanel.hidden = hide;
    }
    const observer = new MutationObserver(arrange);
    for (const element of [thread, directoryPanel]) observer.observe(element, {attributeFilter: ['hidden']});
    wide.addEventListener('change', arrange);
    arrange();
})();

// Session settings apply only to an opted-in contact on this device.
(() => {
    const dialog = $('#sessionDetails');
    if (!dialog) return;
    const mode = $('#shareMode'), detail = $('#shareDetail'), save = $('#saveSharing');
    const status = $('#sharingStatus'), warning = $('#sourceStatus');
    let editing, selected, epoch = 0, checking = false;
    const eligible = chat => chat && chat.point.capabilities.includes('sync.session.v1')
        && rights.includes('sessions.preferences') && rights.includes('sessions.configure');
    const read = chat => request('sessions.preferences.v1?contact_point_id='+chat.point.id);
    const configure = (policy, mode, detail) => request('sessions.configure.v1', {
        request_id:crypto.randomUUID(), expected_revision:policy.revision,
        expires_at:new Date(Date.now()+60000).toISOString().replace(/\.\d+Z$/, 'Z'),
        input:{contact_point_id:policy.id, mode, detail}
    });
    function display(policy) {
        const last = policy.checked_at && new Date(policy.checked_at);
        const stale = policy.incomplete || (policy.mode === 'continuous' && last && Date.now()-last > 60000);
        const waiting = !last && policy.mode !== 'explicit';
        warning.hidden = policy.mode === 'explicit' || (!stale && !waiting);
        warning.textContent = warning.hidden ? '' : stale ? t.shareStale : t.shareWaiting;
        if (dialog.open) status.textContent = warning.textContent || (last
            ? t.shareChecked+' · '+last.toLocaleString(document.documentElement.lang) : '');
    }
    function failed() {
        warning.hidden = false;
        warning.textContent = t.shareStale;
    }
    async function refresh(chat, sequence, demand) {
        if (!eligible(chat) || !navigator.onLine || blocked) return;
        try {
            let policy = await read(chat);
            if (sequence !== epoch || active !== chat) return;
            if (demand && policy.mode !== 'explicit' && policy.checked_at) {
                policy = await configure(policy, policy.mode, policy.detail);
                if (sequence !== epoch || active !== chat) return;
            }
            display(policy);
            if (!policy.checked_at && policy.mode !== 'explicit') {
                for (let i=0; i<5; ++i) {
                    await new Promise(resolve => setTimeout(resolve, 1300));
                    if (sequence !== epoch || active !== chat || blocked || !navigator.onLine) return;
                    policy = await read(chat);
                    if (sequence !== epoch || active !== chat) return;
                    display(policy);
                    if (policy.mode === 'explicit' || policy.checked_at) return;
                }
                failed();
            }
        } catch {
            if (sequence === epoch && active === chat) failed();
        }
    }
    document.addEventListener('sohub-contact', () => {
        warning.hidden = true;
        refresh(active, ++epoch, true);
    });
    setInterval(async () => {
        if (checking || document.hidden || !eligible(active) || dialog.open || Date.now() < retryAt) return;
        checking = true;
        try { await refresh(active, epoch, false); } finally { checking = false; }
    }, 30000);
    $('#details').addEventListener('click', async () => {
        const chat = active;
        if (!chat || blocked) return;
        selected = chat;
        editing = null;
        $('#detailTitle').textContent = chat.point.name;
        $('#binding .identifier').textContent = chat.point.id;
        $('#sharing').hidden = true;
        status.textContent = '';
        dialog.showModal();
        if (!eligible(chat)) return;
        status.textContent = t.loading;
        try {
            const policy = await read(chat);
            if (selected !== chat || !dialog.open || active !== chat) return;
            editing = policy;
            mode.value = policy.mode;
            detail.value = policy.detail;
            detail.disabled = mode.value === 'explicit';
            save.disabled = false;
            $('#sharing').hidden = false;
            display(policy);
        } catch { status.textContent = t.shareFailed; }
    });
    mode.addEventListener('change', () => { detail.disabled = mode.value === 'explicit'; });
    $('#closeDetails').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => { selected = editing = null; });
    save.addEventListener('click', async () => {
        if (!editing || !selected || selected !== active || save.disabled) return;
        const chat = selected;
        save.disabled = true;
        try {
            const policy = await configure(editing, mode.value, detail.value);
            if (active === chat) display(policy);
            if (selected === chat && dialog.open) dialog.close();
            if (active === chat) refresh(chat, ++epoch, false);
        } catch { status.textContent = t.shareFailed; }
    });
})();

// Do not move a button between pointerdown and click when the editor loses focus.
(() => {
    const field = $('#draft');
    if (!field) return;
    const shell = field.closest('.shell');
    let height = innerHeight;
    function resize() {
        const editing = document.activeElement === field;
        const visible = window.visualViewport?.height ?? innerHeight;
        if (!editing && visible >= innerHeight) height = innerHeight;
        shell.classList.toggle('editing', editing && height - visible > 100);
        if (!CSS.supports('field-sizing','content')) {
            field.style.height = 'auto';
            field.style.height = (field.scrollHeight + 2) + 'px';
        }
    }
    field.closest('#conversation').addEventListener('pointerdown', event => {
        if (document.activeElement === field && event.target.closest('button')) event.preventDefault();
    });
    for (const event of ['focus','blur','input']) field.addEventListener(event, resize);
    window.addEventListener('resize',resize);
    window.visualViewport?.addEventListener('resize',resize);
    new MutationObserver(resize).observe($('#history'),{childList:true});
})();
