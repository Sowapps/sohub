// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(() => {
    const log = document.querySelector('#history');
    if (!log) return;
    const positions = new WeakMap();
    let pinned = true;
    let anchor, contact, sent, width, height;
    function remember() {
        if (!active || !log.clientHeight) return;
        width = log.clientWidth;
        height = log.clientHeight;
        pinned = log.scrollHeight - log.clientHeight - log.scrollTop <= 4;
        anchor = null;
        if (pinned) {
            positions.delete(active);
            return;
        }
        const top = log.getBoundingClientRect().top;
        const rows = log.querySelectorAll(':scope > article');
        for (let i = 0; i < rows.length; ++i) {
            if (rows[i].hidden) continue;
            const rect = rows[i].getBoundingClientRect();
            if (rect.bottom > top) {
                anchor = {id: active.history[i]?.id, offset: rect.top - top};
                if (anchor.id) positions.set(active,anchor);
                break;
            }
        }
    }
    function position() {
        if (!active || !log.clientHeight) return;
        if (contact !== active.point.id) {
            anchor = positions.get(active);
            pinned = !anchor;
        } else if (sent !== active.last?.request_id) pinned = true;
        contact = active.point.id;
        sent = active.last?.request_id;
        if (pinned) {
            log.scrollTop = log.scrollHeight;
        } else if (anchor) {
            const i = active.history.findIndex(item => item.id === anchor.id);
            const row = log.querySelectorAll(':scope > article')[i];
            if (row) log.scrollTop += row.getBoundingClientRect().top - log.getBoundingClientRect().top - anchor.offset;
            else log.scrollTop = log.scrollHeight;
        }
        remember();
    }
    log.addEventListener('scroll', () => {
        // A resize can clamp the scroll offset before ResizeObserver runs.
        // Keep the previous reader anchor until the new geometry is positioned.
        if (width === log.clientWidth && height === log.clientHeight) remember();
    }, {passive: true});
    // A deliberate jump outranks the pre-keyboard reading position even
    // when the field loses focus before the resize callback.
    log.addEventListener('sohub-reveal',remember);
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
    const recent = $('#shareRecent');
    const mode = $('#shareMode'), detail = $('#shareDetail'), save = $('#saveSharing');
    const status = $('#sharingStatus'), warning = $('#sourceStatus');
    let editing, selected, epoch = 0, checking = false;
    const eligible = chat => chat && !chat.point.archived_at && chat.point.capabilities.includes('sync.session.v1')
        && rights.includes('sessions.preferences') && rights.includes('sessions.configure');
    const read = chat => request('sessions.preferences.v1?contact_point_id='+chat.point.id);
    const configure = (policy, mode, detail, catch_up = policy.catch_up) => request('sessions.configure.v1', {
        request_id:crypto.randomUUID(), expected_revision:policy.revision,
        expires_at:new Date(Date.now()+60000).toISOString().replace(/\.\d+Z$/, 'Z'),
        input:{contact_point_id:policy.id, mode, detail, catch_up}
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
    async function refresh(chat, sequence, demand, confirmed) {
        if (!eligible(chat) || !navigator.onLine || blocked) return;
        try {
            let policy = confirmed ?? await read(chat);
            if (sequence !== epoch || active !== chat) return;
            const needsCheck = policy.mode === 'demand' || (policy.mode === 'continuous'
                && (policy.incomplete || Date.now()-Date.parse(policy.checked_at) > 60000));
            if (demand && needsCheck && policy.checked_at) {
                policy = await configure(policy, policy.mode, policy.detail);
                if (sequence !== epoch || active !== chat) return;
            }
            chat.policy = policy;
            if (!dialog.open) display(policy);
            if (!policy.checked_at && policy.mode !== 'explicit') {
                for (const delay of [1800,2300,3000,3500,4000]) {
                    await new Promise(resolve => setTimeout(resolve, delay));
                    if (sequence !== epoch || active !== chat || blocked || !navigator.onLine) return;
                    policy = await read(chat);
                    if (sequence !== epoch || active !== chat) return;
                    chat.policy = policy;
                    if (!dialog.open) display(policy);
                    if (policy.mode === 'explicit' || policy.checked_at) return;
                }
                failed();
            }
        } catch (error) {
            if (sequence === epoch && active === chat) {
                denied(chat,error);
                failed();
            }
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
    let sheet = 0;
    const same = (a,b) => a.mode === b.mode && a.detail === b.detail && a.catch_up === b.catch_up;
    const settings = () => ({mode:mode.value,detail:detail.value,
        catch_up:recent.disabled ? editing?.catch_up : Number(recent.value)});
    const label = (select,value) => [...select.options].find(option=>option.value===value)?.textContent;
    function help() {
        detail.disabled = mode.value === 'explicit';
        detail.closest('label').hidden = detail.disabled;
        recent.disabled = detail.disabled || !Number.isInteger(editing?.catch_up);
        recent.closest('label').hidden = recent.disabled;
        $('#shareHelp').textContent = {explicit:t.modeExplicit,demand:t.modeDemand,continuous:t.modeContinuous}[mode.value];
    }
    function fill(policy) {
        editing = policy;
        mode.disabled = false;
        mode.value = policy.mode;
        detail.value = policy.detail;
        recent.value = String(policy.catch_up ?? 1);
        help();
        $('#sharing').hidden = false;
    }
    function conflict(policy) {
        editing = policy;
        const description = [label(mode,policy.mode)];
        if (policy.mode !== 'explicit') description.push(label(detail,policy.detail));
        if (policy.mode !== 'explicit' && policy.catch_up) description.push(t.shareRecent+' · '+policy.catch_up);
        status.textContent = t.settingsConflict+' '+t.settingsCurrent+' · '+description.join(' · ');
        save.textContent = t.review;
    }
    const current = (chat,n) => !blocked && selected===chat && active===chat && sheet===n && dialog.open;
    function denied(chat,err) {
        if (['not_found','denied','unsupported_capability'].includes(err.message)) {
            chat.policy = null;
            editing = null;
            $('#sharing').hidden = true;
        }
    }
    $('#details').addEventListener('click', async () => {
        const chat = active;
        if (!chat || blocked) return;
        ++epoch; // An older background read must not repopulate the sheet cache.
        const n = ++sheet;
        selected = chat;
        editing = null;
        $('#technical').open = false;
        $('#detailTitle').textContent = chat.point.name;
        $('#detailState').hidden = !chat.point.activity;
        const date = chat.point.archived_at || chat.point.session_until;
        $('#detailExpiry').hidden = !date;
        if (date) $('#detailExpiry').textContent = (chat.point.archived_at ? t.archivedAt : t.sessionUntil)
            +' '+new Date(date).toLocaleString(document.documentElement.lang);
        $('#sharing').hidden = true;
        save.textContent = t.saveRights;
        save.disabled = true;
        status.textContent = '';
        if (eligible(chat) && chat.policy) fill(chat.policy);
        dialog.showModal();
        if (!eligible(chat)) return;
        if (!navigator.onLine) { status.textContent = t.settingsMissing; return; }
        if (!editing) status.textContent = t.settingsLoading;
        try {
            const policy = await read(chat);
            if (!current(chat,n)) return;
            chat.policy = policy;
            save.disabled = false;
            if (!editing || same(editing,settings()) || same(policy,settings())) fill(policy);
            else if (!same(editing,policy)) return conflict(policy);
            else editing = policy;
            display(policy);
        } catch (error) {
            if (!current(chat,n)) return;
            denied(chat,error);
            status.textContent = t.shareFailed;
        }
    });
    mode.addEventListener('change',help);
    $('#closeDetails').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => {
        if (!dialog.open) { ++sheet; selected = editing = null; }
    });
    let start;
    const handle = dialog.querySelector('.handle');
    handle.onpointerdown = event => {
        start = event.clientY;
        handle.setPointerCapture(event.pointerId);
    };
    handle.onpointercancel = () => {start = null};
    handle.onpointerup = event => {
        if (start != null && event.clientY-start > 50) dialog.close();
        start = null;
    };
    save.addEventListener('click', async () => {
        if (!editing || !selected || selected !== active || save.disabled) return;
        const chat = selected, n = sheet, draft = settings();
        save.disabled = mode.disabled = detail.disabled = recent.disabled = true;
        try {
            const fresh = await read(chat);
            if (!current(chat,n)) return;
            chat.policy = fresh;
            if (!same(fresh,editing) && !same(fresh,draft)) return conflict(fresh);
            const policy = same(fresh,draft) ? fresh : await configure(fresh,draft.mode,draft.detail,draft.catch_up);
            if (!current(chat,n)) return;
            chat.policy = policy;
            display(policy);
            dialog.close();
            refresh(chat, ++epoch, false, policy);
        } catch (error) {
            if (!current(chat,n)) return;
            denied(chat,error);
            status.textContent = t.shareFailed;
        } finally {
            if (current(chat,n)) {
                mode.disabled = false;
                help();
                save.disabled = !editing;
            }
        }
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
            field.style.height = (field.scrollHeight + field.offsetHeight - field.clientHeight) + 'px';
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
