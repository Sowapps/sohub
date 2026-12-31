// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(() => {
    const log = document.querySelector('#history');
    if (!log) return;
    const positions = new WeakMap();
    const jump = document.querySelector('#jumpLatest');
    let tail, firstNew, beforeBurst;
    function showJump() {
        if (!jump) return;
        jump.hidden = pinned || !active;
        if (jump.hidden) firstNew = beforeBurst = null;
        jump.textContent = '↓ ' + (firstNew ? t.jumpNew : t.jumpLatest);
    }
    if (jump) jump.onclick = () => {
        if (firstNew && active?.history.some(row=>row.id===firstNew)) {
            const target = firstNew;
            firstNew = beforeBurst = null;
            void revealMessage(active,target);
        } else {
            log.scrollTop = log.scrollHeight;
            remember();
        }
    };
    let pinned = true;
    let anchor, contact, sent, width, height, extent;
    function remember() {
        if (!active || !log.clientHeight) return;
        width = log.clientWidth;
        height = log.clientHeight;
        extent = log.scrollHeight;
        pinned = log.scrollHeight - log.clientHeight - log.scrollTop <= 4;
        active.reading = !pinned;
        showJump();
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
        // A scroll to the end can share a frame with keyboard opening.
        // The scroll event then sees the shorter box, before ResizeObserver
        // has restored the old reading position. The width can also change
        // when returning from a notification. Compare with the previous end
        // only when the new range grew and could not clamp a reader to it.
        const oldEnd = extent - height;
        if (!pinned && contact === active.point.id && height > log.clientHeight &&
            oldEnd > 4 && log.scrollHeight-log.clientHeight > oldEnd &&
            Math.abs(oldEnd-log.scrollTop) <= 4) pinned = true;
        if (contact !== active.point.id) {
            firstNew = beforeBurst = null;
            anchor = positions.get(active);
            pinned = !anchor;
        } else if (sent !== active.last?.request_id) pinned = true;
        else if (!pinned && tail) {
            const previous = active.history.findIndex(row=>row.id===(beforeBurst || tail));
            if (previous>=0) {
                firstNew = active.history.slice(previous+1).find(row=>row.direction==='incoming')?.id;
                if (firstNew) beforeBurst = active.history[previous].id;
            } else firstNew = beforeBurst = null;
        }
        tail = active.history.at(-1)?.id;
        contact = active.point.id;
        sent = active.last?.request_id;
        if (pinned) {
            log.scrollTop = log.scrollHeight;
        } else if (anchor) {
            const i = active.history.findIndex(item => item.id === anchor.id);
            const slot = log.querySelectorAll(':scope > article')[i];
            const row = slot?.planSlot ?? slot;
            if (row) log.scrollTop += row.getBoundingClientRect().top - log.getBoundingClientRect().top - anchor.offset;
            else log.scrollTop = log.scrollHeight;
        }
        remember();
    }
    log.addEventListener('scroll', () => {
        // A resize can clamp the scroll offset before ResizeObserver runs.
        // Keep the previous reader anchor until the new geometry is positioned.
        if (width === log.clientWidth && height === log.clientHeight && extent === log.scrollHeight) remember();
    }, {passive: true});
    // A deliberate jump outranks the pre-keyboard reading position even
    // when the field loses focus before the resize callback.
    log.addEventListener('sohub-reveal',remember);
    // Media and fonts can resize a row without resizing the scroll container.
    const sizes = new ResizeObserver(position);
    sizes.observe(log);
    new MutationObserver(records => {
        for (const {target,addedNodes,removedNodes} of records) {
            if (target!==log) continue;
            for (const row of removedNodes) if (row.nodeType===1) sizes.unobserve(row);
            for (const row of addedNodes) if (row.nodeType===1) sizes.observe(row);
        }
        if (records.some(({target}) => target === log || target.closest('blockquote'))) position();
    }).observe(log, {childList: true, subtree: true});
    new ResizeObserver(position).observe(document.querySelector('#operationStatus'));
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
        if (directoryPanel.closest('#sessionDrawer[open]')) return;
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
    const status = $('#sharingStatus'), warning = $('#sourceStatus'), discard = $('#discardSharing');
    let editing, selected, epoch = 0, checking = false;
    const eligible = chat => chat && !chat.point.archived_at && chat.point.capabilities.includes('sync.session.v1')
        && rights.includes('sessions.preferences') && rights.includes('sessions.configure');
    const read = chat => request('sessions.preferences.v1?contact_point_id='+chat.point.id);
    const configure = (policy, mode, detail, catch_up = policy.catch_up) => request('sessions.configure.v1', {
        request_id:crypto.randomUUID(), expected_revision:policy.revision,
        expires_at:new Date(Date.now()+60000).toISOString().replace(/\.\d+Z$/, 'Z'),
        input:{contact_point_id:policy.id, mode, detail, catch_up}
    });
    // Keep only the selected options and the values they replace. A stored
    // edit is never evidence of authority or a reusable server request.
    const prefix = 'sohub.sharing.v1/'+document.body.dataset.preferenceScope+'/'+scope+'/';
    const key = chat => prefix+chat.point.id;
    const memory = new Map();
    const options = ({mode,detail,catch_up}) => ({mode,detail,catch_up});
    const valid = value => value && ['explicit','continuous','demand'].includes(value.mode)
        && ['final','dialogue','progress'].includes(value.detail)
        && (value.catch_up===undefined || Number.isInteger(value.catch_up) && value.catch_up>=1 && value.catch_up<=10);
    document.addEventListener('sohub-before-update',event=>{
        if (memory.size) event.preventDefault();
    });

    function pending(chat) {
        if (memory.has(key(chat))) return memory.get(key(chat));
        try {
            const item = JSON.parse(localStorage.getItem(key(chat)));
            if (item && typeof item.stamp==='string' && valid(item.base) && valid(item.draft)
                && Number.isSafeInteger(item.time)) return item;
        } catch { /* An unavailable store must never authorize a change. */ }
    }
    function keep(chat,item) {
        try {
            localStorage.setItem(key(chat),JSON.stringify(item));
            memory.delete(key(chat));
        } catch {
            // A disabled or full store must not prevent an authorized online
            // edit. Do not retain an obsolete selection across a reload.
            memory.set(key(chat),item);
            try { localStorage.removeItem(key(chat)); } catch {}
        }
    }
    function forget(chat) {
        memory.delete(key(chat));
        try { localStorage.removeItem(key(chat)); } catch {}
    }
    let leaving = false;
    document.addEventListener('sohub-suspending',()=>{ leaving = true; },true);
    window.addEventListener('pageshow',()=>{ leaving=false; });
    document.addEventListener('sohub-ended',()=>{
        memory.clear();
        if (leaving) return;
        try {
            for (const name of Object.keys(localStorage)) if (name.startsWith(prefix)) localStorage.removeItem(name);
        } catch {}
    });
    function notice(text) {
        warning.hidden = false;
        warning.textContent = text;
        if (dialog.open) status.textContent = text;
    }
    function display(policy) {
        const last = policy.checked_at && new Date(policy.checked_at);
        const stale = policy.incomplete || (policy.mode === 'continuous' && last && Date.now()-last > 60000);
        const waiting = !last && policy.mode !== 'explicit';
        warning.hidden = policy.mode === 'explicit' || (!stale && !waiting);
        warning.textContent = warning.hidden ? '' : stale ? t.shareStale : t.shareWaiting;
        if (dialog.open) status.textContent = warning.textContent || (last
            ? t.shareChecked+' · '+last.toLocaleString(document.documentElement.lang) : '');
    }
    const failed = () => notice(t.shareStale);
    async function refresh(chat, sequence, demand, confirmed, again = false) {
        if (!eligible(chat) || !navigator.onLine || blocked) return;
        try {
            let policy = confirmed ?? await read(chat);
            if (sequence !== epoch || active !== chat || policy.revision < chat.policy?.revision) return;
            const needsCheck = policy.mode === 'demand' || (policy.mode === 'continuous'
                && (policy.incomplete || Date.now()-Date.parse(policy.checked_at) > 60000));
            if (demand && needsCheck && policy.checked_at && !pending(chat)) {
                policy = await configure(policy, policy.mode, policy.detail);
                if (sequence !== epoch || active !== chat || policy.revision < chat.policy?.revision) return;
            }
            chat.policy = policy;
            if (!dialog.open) display(policy);
            if (!policy.checked_at && policy.mode !== 'explicit') {
                for (const delay of [2000,3200,4500,5000]) {
                    await new Promise(resolve => setTimeout(resolve, Math.max(delay, retryAt - Date.now())));
                    if (sequence !== epoch || active !== chat || blocked || !navigator.onLine) return;
                    policy = await read(chat);
                    if (sequence !== epoch || active !== chat || policy.revision < chat.policy?.revision) return;
                    chat.policy = policy;
                    if (!dialog.open) display(policy);
                    if (policy.mode === 'explicit' || policy.checked_at) return;
                }
                failed();
            }
        } catch (error) {
            if (sequence !== epoch || active !== chat) return;
            if (denied(chat,error)) return;
            // A throttled status check resumes once after the server's deadline. Never
            // repeat a configuration write to learn whether the original succeeded.
            if (!again && error.message === 'rate_limited' && error.resumeAt > Date.now()) {
                await new Promise(resolve => setTimeout(resolve, error.resumeAt - Date.now()));
                if (sequence === epoch && active === chat && !blocked && !pending(chat))
                    return refresh(chat, sequence, false, undefined, true);
                return;
            }
            // One touch must be enough. Read again before the only other attempt: the first one may have been recorded.
            if (demand && !again && navigator.onLine) {
                await new Promise(resolve => setTimeout(resolve, Math.max(1200, retryAt - Date.now())));
                if (sequence === epoch && active === chat && !blocked) return refresh(chat, sequence, true, undefined, true);
                return;
            }
            failed();
        }
    }
    document.addEventListener('sohub-contact', () => {
        warning.hidden = true;
        ++epoch;
        if (!eligible(active)) {
            if (active) active.policy = null;
            return;
        }
        if (pending(active)) resume(active);
        else refresh(active, epoch, true);
    });
    setInterval(async () => {
        if (checking || document.hidden || !eligible(active) || dialog.open || Date.now() < retryAt || pending(active)) return;
        checking = true;
        try { await refresh(active, epoch, false); } finally { checking = false; }
    }, 30000);
    let sheet = 0, presented;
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
        presented = editing = policy;
        save.disabled = false;
        save.textContent = t.saveRights;
        discard.hidden = true;
        mode.disabled = false;
        mode.value = policy.mode;
        detail.value = policy.detail;
        recent.value = String(policy.catch_up ?? 1);
        help();
        $('#sharing').hidden = false;
    }
    function conflict(policy, expired = false) {
        editing = policy;
        const description = [label(mode,policy.mode)];
        if (policy.mode !== 'explicit') description.push(label(detail,policy.detail));
        if (policy.mode !== 'explicit' && policy.catch_up) description.push(t.shareRecent+' · '+policy.catch_up);
        status.textContent = (expired ? t.sharingExpired : t.settingsConflict)+' '+t.settingsCurrent+' · '+description.join(' · ');
        save.textContent = t.review;
        discard.hidden = false;
    }
    const current = (chat,n) => !blocked && selected===chat && active===chat && sheet===n && dialog.open;
    function denied(chat,err) {
        if (['not_found','denied','unsupported_capability'].includes(err.message)) {
            forget(chat);
            chat.policy = null;
            if (active===chat) notice(t.shareFailed);
            if (selected === chat) {
                editing = null;
                $('#sharing').hidden = true;
                status.textContent = t.shareFailed;
            }
            return true;
        }
        return false;
    }
    // Sharing and timing are independent. Never redraw unsaved choices when
    // an older response or another tab catches up with the current sheet.
    function present(chat, policy, item) {
        if (policy && policy.revision < chat.policy?.revision) return;
        if (policy) chat.policy = policy;
        if (active!==chat || blocked) return;
        if (item) notice(item.conflict ? t.sharingConflict : memory.has(key(chat)) ? t.preferenceMemory : t.sharingPending);
        else display(policy);
        if (!dialog.open || selected!==chat) return;
        if (!editing || same(presented,settings()) || policy && same(policy,settings())) {
            fill(item?.draft ?? policy);
            editing = item?.base ?? policy;
        }
        if (!policy) return;
        if (item?.conflict || !same(editing,policy) && !same(policy,settings())) {
            conflict(policy,item?.conflict && same(item.base,policy));
        }
        else editing = policy;
    }

    // A lock serializes the server round trips across windows. A new local
    // selection remains possible while an older read or write is in flight.
    async function apply(chat) {
        const item = pending(chat);
        if (!item || blocked || !eligible(chat) || !navigator.onLine || Date.now()<retryAt) return;
        const matches = () => !blocked && eligible(chat) && pending(chat)?.stamp===item.stamp;
        try {
            const fresh = await read(chat);
            if (!matches() || fresh.id!==chat.point.id || !valid(fresh) || !navigator.onLine) return;
            // Keep the draft pending for the next refresh, even if an old read matches it.
            if (fresh.revision < chat.policy?.revision) return;
            let policy = fresh;
            if (!same(fresh,item.draft)) {
                // A long-disconnected viewer should review a change before
                // resuming it, especially when it would broaden sharing.
                if (item.conflict || !same(fresh,item.base) || Math.abs(Date.now()-item.time)>15*60000) {
                    if (!item.conflict) {
                        item.conflict = true;
                        keep(chat,item);
                    }
                    return present(chat,fresh,item);
                }
                const {mode,detail,catch_up} = item.draft;
                policy = await configure(fresh,mode,detail,catch_up);
                if (policy.id!==chat.point.id || !same(policy,item.draft) || blocked || !eligible(chat)) return;
                if (!matches()) {
                    // A second local save superseded an in-flight write.
                    // Rebase just that edit on our own acknowledged change.
                    const next = pending(chat);
                    if (next && !next.conflict && same(next.base,item.base)) {
                        next.base = options(policy);
                        keep(chat,next);
                    }
                    return;
                }
            }
            forget(chat);
            present(chat,policy);
            if (active===chat) refresh(chat,++epoch,false,policy);
        } catch (error) {
            if (denied(chat,error) || !matches()) return;
            // The server may have committed even if the response was lost.
            // Always start the next attempt with a read and compare values.
            if (error.message==='stale_revision') setTimeout(()=>resume(chat),500);
        }
    }
    const syncing = new Set();
    function resume(chat) {
        const item = pending(chat);
        if (!item || blocked || !eligible(chat)) return;
        if (active===chat) {
            ++epoch;
            present(chat,chat.policy,item);
        }
        const id = chat.point.id;
        if (syncing.has(id) || !navigator.onLine || Date.now()<retryAt) return;
        syncing.add(id);
        const job = navigator.locks ? navigator.locks.request(key(chat),()=>apply(chat)) : apply(chat);
        job.catch(()=>{}).finally(()=>{
            syncing.delete(id);
            const next = pending(chat);
            if (next && next.stamp!==item.stamp) resume(chats.get(id) ?? chat);
            else if (!next && active?.point.id===id && active!==chat) refresh(active,++epoch,false);
        });
    }
    function retry() {
        if (blocked || document.hidden || !navigator.onLine) return;
        const known = new Map(chats);
        // After reload the directory may be open instead of the edited chat.
        // Only resume contacts returned by the authorized directory.
        for (const {point} of document.querySelectorAll('#rows .row')) {
            if (point && !known.has(point.id) && point.capabilities?.includes('sync.session.v1')) {
                known.set(point.id,{point});
            }
        }
        for (const chat of known.values()) {
            const item = pending(chat);
            if (item && !item.conflict) resume(chat);
        }
    }
    window.addEventListener('online',retry);
    document.addEventListener('visibilitychange',retry);
    setInterval(retry,10000);
    window.addEventListener('storage',event=>{
        if (!event.key?.startsWith(prefix) || blocked) return;
        const chat = chats.get(event.key.slice(prefix.length));
        if (!eligible(chat)) return;
        if (pending(chat)) resume(chat);
        else if (active===chat && navigator.onLine) {
            const sequence = ++epoch;
            read(chat).then(policy=>{
                if (sequence===epoch && active===chat && !blocked) present(chat,policy);
            }).catch(error=>denied(chat,error));
        }
    });
    $('#details').addEventListener('click', async () => {
        const chat = active;
        if (!chat || blocked) return;
        ++epoch; // An older background read must not repopulate the sheet cache.
        const n = ++sheet;
        selected = chat;
        editing = null;
        $('#technical').open = false;
        $('#detailTitle').textContent = chat.point.name;
        showConnectionFeatures(chat);
        $('#detailState').hidden = !chat.point.activity && !chat.point.awaiting_workstation;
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
        if (pending(chat)) return resume(chat);
        if (!navigator.onLine) {
            if (!editing) status.textContent = t.settingsMissing;
            return;
        }
        if (!editing) status.textContent = t.settingsLoading;
        try {
            const policy = await read(chat);
            if (!current(chat,n) || pending(chat) || policy.revision<chat.policy?.revision) return;
            present(chat,policy);
        } catch (error) {
            if (!current(chat,n)) return;
            denied(chat,error);
            status.textContent = t.shareFailed;
        }
    });
    mode.addEventListener('change',help);
    dialog.setAttribute('closedby','any');
    $('#closeDetails').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => {
        if (!dialog.open) { ++sheet; selected = editing = null; }
    });
    discard.addEventListener('click',()=>{
        if (!editing || !selected || selected!==active || blocked || discard.hidden) return;
        forget(selected);
        present(selected,selected.policy);
        dialog.close();
    });
    save.addEventListener('click', () => {
        if (!editing || !selected || selected !== active || save.disabled) return;
        const chat = selected, draft = settings();
        if (blocked || !eligible(chat) || !valid(draft)) return;
        keep(chat,{stamp:crypto.randomUUID(),time:Date.now(),base:options(editing),draft});
        dialog.close();
        resume(chat);
    });
})();

// A resumed or zoomed browser can show a displaced slice of its layout
// viewport. Follow that slice without changing the person's zoom or scroll.
(() => {
    const viewport = window.visualViewport;
    const chat = $('#conversation');
    if (!viewport || !chat) return;
    const shell = chat.closest('.shell');
    const mobile = matchMedia('(max-width:859px)');
    function frame() {
        if (!mobile.matches || chat.hidden || document.hidden) return;
        const {width,height,offsetLeft,offsetTop} = viewport;
        if (width <= 0 || height <= 0) return;
        // Prefer normal CSS sizing when both viewports agree. In particular,
        // dvh follows a keyboard resize before the JS resize event arrives.
        // At extreme magnification a 44px action row cannot shrink any
        // further. Keep the native pan range instead of chasing the gesture.
        const displaced = width >= 260 && height >= 220 &&
            (offsetTop > 0 || offsetLeft > 0 || width < document.documentElement.clientWidth - 1 ||
                height < innerHeight - 1);
        shell.classList.toggle('displaced',displaced);
        if (!displaced) return;
        for (const [key,value] of Object.entries({width,height,left:offsetLeft,top:offsetTop})) {
            const property = '--chat-'+key;
            if (shell.style.getPropertyValue(property) !== value+'px') shell.style.setProperty(property,value+'px');
        }
    }
    viewport.addEventListener('resize',frame);
    viewport.addEventListener('scroll',frame);
    window.addEventListener('pageshow',frame);
    window.addEventListener('resize',frame);
    for (const event of ['resume','visibilitychange','sohub-contact']) document.addEventListener(event,frame);
    new MutationObserver(frame).observe(chat,{attributes:true,attributeFilter:['hidden']});
    frame();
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
    let place = null;
    // One line is left: show the first one, and come back to the same place on the next touch.
    field.addEventListener('blur', () => {
        if (!matchMedia('(max-width:859px)').matches) return;
        place ||= [field.selectionStart,field.selectionEnd];
        field.scrollTop = 0;
    });

    // Reading comes first while a person scrolls the thread. The editor folds to one line and gives the keyboard
    // back. A touch opens it again at the same place. A scroll made by the app itself never does this.
    const form = field.form, log = $('#history');
    let from = null, moved = -Infinity;
    const open = () => { from = null; form.classList.remove('reading'); resize(); };
    log.addEventListener('touchstart', () => { from = log.scrollTop; }, {passive:true});
    log.addEventListener('touchmove', () => { moved = performance.now(); }, {passive:true});
    log.addEventListener('wheel', () => { if (from === null || performance.now()-moved > 1500) from = log.scrollTop; moved = performance.now(); }, {passive:true});
    log.addEventListener('scroll', () => {
        if (from === null || performance.now()-moved > 1500 || Math.abs(log.scrollTop-from) < 24
            || form.classList.contains('reading') || (document.activeElement !== field && field.offsetHeight <= 46)) return;
        place = [field.selectionStart,field.selectionEnd];
        form.classList.add('reading');
        field.blur();
        field.scrollTop = 0;
        resize();
    }, {passive:true});
    field.addEventListener('focus', open);
    let entered = -Infinity;
    field.addEventListener('focus', () => { entered = performance.now(); });
    field.addEventListener('click', () => {
        // Only the touch that opens the editor. The next ones move the caret as usual.
        if (place && performance.now()-entered < 500) field.setSelectionRange(...place);
        place = null;
    });
    field.addEventListener('input', () => { place = null; });
    document.addEventListener('sohub-contact', () => { place = null; open(); });
    window.addEventListener('resize',resize);
    window.visualViewport?.addEventListener('resize',resize);
    new MutationObserver(resize).observe($('#history'),{childList:true});
})();
