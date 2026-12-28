// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Delivery, a short preview and an opened receipt are independent. In
// particular, envelope text and preview rows never enter a chat's history.
// Only the authorized history page read for a preview can, through takeWarm.

// Hands the page preloaded for a conversation to its opening, once.
let takeWarm = () => null;

function watchInbox(managing, visible, stale) {
    if (!rights.includes('contacts.list')) return;
    const recent = new Map(), pending = new Map();
    // Full history pages stay in memory, bound to their preview record: they
    // expire, rotate and vanish with it and never reach the saved excerpt.
    const pages = new WeakMap();
    const current = () => !managing && active?.point.id;
    const read = (name, query) => managing ? request(name,null,query)
        : request(name+'.v1?'+new URLSearchParams(query));
    const checking = document.documentElement.lang === 'fr' ? 'Mise à jour…' : 'Checking for updates…';
    let ended = false, navigating = false, busy = false, next = 0, timer, expiry;
    let hint, toast, dismissal, panel, observer, failures = 0;
    const close = () => {
        clearTimeout(dismissal);
        toast?.remove();
        toast = hint = null;
    };
    function clearPanel() {
        observer?.disconnect();
        panel?.remove();
        panel = observer = null;
    }
    function announce(point) {
        if (current() === point.id || document.querySelector('dialog[open]') ||
            toast?.contains(document.activeElement)) return;
        close();
        hint = point;
        toast = document.createElement('aside');
        toast.id = 'inboxNotice';
        toast.setAttribute('aria-live','polite');
        const open = document.createElement('button'), dismiss = document.createElement('button');
        open.type = dismiss.type = 'button';
        // Keep the client suffix visible when the name is too long for the notice.
        const name = document.createElement('span'), suffix = /\s(?:Codex|Claude)$/.exec(point.name)?.[0] || '';
        name.textContent = suffix ? point.name.slice(0,-suffix.length) : point.name;
        open.append(name,suffix+' · '+t.newMessage);
        // The ring and the timer share one remaining duration, pauses included.
        dismiss.innerHTML = '<svg viewBox="0 0 36 36" aria-hidden="true"><circle cx="18" cy="18" r="15.9" pathLength="100"/></svg><span aria-hidden="true">×</span>';
        dismiss.setAttribute('aria-label',t.close);
        dismiss.onclick = close;
        open.onclick = () => {
            if (!visible() || hint !== point || current() === point.id) return close();
            close();
            if (managing) {
                location.assign('/app/#'+new URLSearchParams({view:scope,contact:point.id}));
            } else {
                if (view !== 'contacts') navigate('contacts');
                select(point);
            }
        };
        toast.append(open,dismiss);
        let left = 6000, since = 0;
        const box = toast, holds = new Set();
        const run = () => { since = Date.now(); dismissal = setTimeout(close,left); box.classList.remove('paused'); };
        const hold = event => {
            if (!holds.size) { clearTimeout(dismissal); left = Math.max(0,left-Date.now()+since); box.classList.add('paused'); }
            holds.add(event.type.slice(0,5));
        };
        const release = event => { if (holds.delete(event.type.slice(0,5)) && !holds.size && box===toast) run(); };
        box.addEventListener('focusin',hold);
        box.addEventListener('focusout',release);
        box.addEventListener('pointerenter',hold);
        box.addEventListener('pointerleave',release);
        document.body.append(toast);
        run();
    }

    // Only the most recent text preview travels between full page navigations.
    // The existing login key is never written to storage. Domain separation
    // excludes drafts, other views and other protocol versions.
    const storage = 'sohub.inbox.v1';
    const encoder = new TextEncoder();
    const additionalData = encoder.encode(JSON.stringify([storage,scope]));
    let keyRequest, savedId, transfer = 0;
    async function key() {
        if (!crypto.subtle || !['messages.send','messages.get'].every(name=>rights.includes(name))) return;
        if (!keyRequest) keyRequest = (async ()=>{
            const response = await fetch('/app/outbox-key',{headers:{'X-SoHub-View':scope},
                cache:'no-store',redirect:'error',signal:AbortSignal.timeout(4500)});
            if (ended) return;
            if ([401,403].includes(response.status)) return managing ? disconnect() : endAccess();
            if (response.status !== 200) return;
            return crypto.subtle.importKey('raw',await response.arrayBuffer(),'AES-GCM',false,['encrypt','decrypt']);
        })();
        // A failed or refused read must not disable previews for the rest of the page.
        const asked = keyRequest;
        const result = await asked.catch(()=>null);
        if (!result && keyRequest === asked) keyRequest = null;
        return result;
    }
    function erase() {
        ++transfer;
        savedId = null;
        try { sessionStorage.removeItem(storage); } catch {}
    }
    async function save(record) {
        erase();
        savedId = record.id;
        const generation = transfer;
        try {
            const secret = await key();
            if (!secret || ended || generation !== transfer) return;
            const iv = crypto.getRandomValues(new Uint8Array(12));
            const sealed = await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData},secret,
                encoder.encode(JSON.stringify(record)));
            if (!ended && generation === transfer) {
                sessionStorage.setItem(storage, JSON.stringify([[...iv],[...new Uint8Array(sealed)]]));
            }
        } catch { /* A tab without storage can still show its in-memory previews. */ }
    }
    function remember(record) {
        recent.delete(record.id);
        recent.set(record.id,record);
        while (recent.size>4) recent.delete(recent.keys().next().value);
        clearTimeout(expiry);
        expiry = setTimeout(sweep,Math.max(0,recent.values().next().value.until-Date.now()));
    }
    function sweep() {
        for (const [id,record] of recent) if (record.until<=Date.now()) recent.delete(id);
        if (!recent.size) erase();
        else expiry = setTimeout(sweep,Math.max(0,recent.values().next().value.until-Date.now()));
    }
    async function restore() {
        const generation = transfer;
        try {
            const raw = sessionStorage.getItem(storage);
            if (!raw) return;
            const [iv,body] = JSON.parse(raw);
            let secret = await key();
            // One slow or refused read must not lose the preview while the conversation is still loading.
            for (let pause = 300; !secret && pause < 3000 && !ended && generation === transfer; pause *= 2) {
                await new Promise(resolve => setTimeout(resolve,pause));
                secret = await key();
            }
            if (!secret || ended || generation !== transfer) return;
            const data = await crypto.subtle.decrypt({name:'AES-GCM',iv:new Uint8Array(iv),additionalData},
                secret,new Uint8Array(body));
            if (ended || generation !== transfer) return;
            const record = JSON.parse(new TextDecoder().decode(data));
            if (record.until<=Date.now()) return erase();
            savedId = record.id;
            remember(record);
            showPreview();
        } catch { if (generation === transfer) erase(); }
    }

    function showPreview() {
        if (managing || !visible() || !active?.syncing || active.queue.length || active.expanded || panel) return;
        const chat = active, point = chat.point, preview = point.preview;
        const cached = recent.get(point.id);
        const record = cached?.until>Date.now() && cached.latest===preview?.id && point.unread ? cached
            : preview?.text && !chat.history.length && {
                latest:preview.id,lines:[{text:preview.text,date:preview.created_at,direction:preview.direction}]
            };
        if (!record || point.archived_at || point.preview?.id!==record.latest ||
            chat.history.some(item=>item.id===record.latest)) return;
        const log = $('#history');
        panel = element('section','');
        panel.id = 'recentInbox';
        panel.append(element('p',checking));
        for (const line of record.lines) {
            const article = element('article','',line.direction);
            article.append(element('p',line.text));
            if (line.date) article.append(element('small',new Date(line.date).toLocaleTimeString(
                document.documentElement.lang,{hour:'2-digit',minute:'2-digit'})));
            panel.append(article);
        }
        log.before(panel);
        panel.scrollTop = panel.scrollHeight;
        // A background read can leave an empty status unchanged. Observe the
        // real rows and the disabled state of the refresh control as well.
        observer = new MutationObserver(()=>{
            if (active!==chat || !chat.syncing || chat.authorized || chat.queue.length || $('#conversation').hidden) clearPanel();
        });
        observer.observe(log,{childList:true});
        observer.observe($('#syncStatus'),{childList:true});
        if ($('#sync')) observer.observe($('#sync'),{attributes:true,attributeFilter:['disabled']});
        observer.observe($('#conversation'),{attributes:true,attributeFilter:['hidden']});
    }

    // Keep an expanded or filtered list intact. Replace only known rows, never
    // insert an entry which did not match the user's search.
    function update(point) {
        if (managing || view!=='contacts') return;
        if (touch.held()) return;
        const old = [...document.querySelectorAll('#rows .row')].find(item=>item.point?.id===point.id);
        if (!old || old.point.preview?.id===point.preview?.id && old.point.unread===point.unread) return;
        const focused = document.activeElement===old, replacement = row(point);
        old.replaceWith(replacement);
        // A nonempty snapshot keeps the hidden directory's five-second
        // refresh active. Its old comparison must not suppress a rollback.
        if (directorySnapshot) directorySnapshot = 'changed';
        document.dispatchEvent(new Event('sohub-rows'));
        if (focused) replacement.focus({preventScroll:true});
    }

    function forget(id) {
        if (hint?.id===id) close();
        if (id===current()) clearPanel();
        if (savedId===id) erase();
        recent.delete(id);
    }
    // A withdrawn request belongs in history, but a delayed delivery must not summon the reader.
    function relevant(item) {
        if (!item.unopened || item.direction!=='incoming') return false;
        if (!item.content?.form) return true;
        if (item.resolution || item.answered_by || item.superseded) return false;
        const now = Date.now() + (typeof clockOffset==='number' ? clockOffset : 0);
        return !item.question_until || Date.parse(item.question_until)>now;
    }
    async function preload(point, deliveries, epoch) {
        const id = point.id;
        update(point);
        if (!point.preview || !point.unread || point.archived_at) return forget(id);
        if (id===current()) return;
        const query = {contact_point_id:id,sessions:'continuous',limit:5}, started = Date.now();
        // Ask for the row stamps too, so that the opening read stays incremental.
        const result = await (managing ? read('messages.list',query)
            : request('messages.list.v1?'+new URLSearchParams(query),undefined,new Map()));
        if (stale(epoch) || ended || id===current() || pending.has(id)) return;
        if (result.archived_at || (point.session_until && !result.session_until)
            || result.items[0]?.id!==point.preview.id) return forget(id);
        const rows = result.items.slice(0,5).filter(item=>item.contact_point_id===id &&
            typeof item.content?.text==='string' && ['incoming','outgoing'].includes(item.direction));
        const latest = rows[0]?.id;
        if (latest!==point.preview.id || !rows.some(item=>item.unopened && item.direction==='incoming')) return forget(id);
        // The management shell can transfer plain previews but has no conversation controls.
        const previews = managing ? null : rows.map(item=>({
            id:item.id, direction:item.direction, text:item.content.text, form:item.content.form,
            caption:item.content.caption, decision:questionBoard.decision(item.content.answers),
            replyTo:item.in_reply_to, answeredBy:item.answered_by, resolution:item.resolution
        })).reverse();
        const record = {id,latest,until:Date.now()+60000,lines:rows.reverse().map((item,index)=>({
            text:(previews && questionBoard.summary(previews[index],previews) || item.content.text).slice(0,2048), date:item.created_at,
            direction:item.observed_as==='local'?'outgoing':item.direction
        }))};
        remember(record);
        if (!managing) pages.set(record,{result,started,epoch});
        const saved = save(record);
        if (managing) await saved;
        if (!ended && !stale(epoch) && !pending.has(id) && recent.get(id)===record && deliveries &&
            rows.some(item=>deliveries.has(item.id) && relevant(item))) announce(point);
    }
    async function flush(epoch, recover) {
        if (busy || ended || stale(epoch) || !pending.size && !recover) return;
        clearTimeout(timer);
        if (Date.now()<next) {
            timer = setTimeout(()=>flush(epoch,recover),next-Date.now());
            return;
        }
        busy = true;
        const wanted = new Map([...pending].slice(0,4));
        for (const id of wanted.keys()) pending.delete(id);
        try {
            // Only page farther for an actual delivery outside the first page.
            // A wake after a lost receipt should never crawl the address book.
            let cursor;
            const found = new Map(), visited = new Set();
            do {
                const query = {sessions:'continuous',limit:100};
                if (cursor) {
                    if (visited.has(cursor)) throw new Error('Repeated cursor');
                    visited.add(cursor);
                    query.cursor = cursor;
                }
                const page = await read('contacts.list',query);
                if (ended || stale(epoch)) return;
                for (const point of page.items) {
                    if (recover && wanted.size<4 && point.unread && point.id!==current() && !wanted.has(point.id) &&
                        point.preview?.id!==recent.get(point.id)?.latest) wanted.set(point.id,null);
                    if (wanted.has(point.id)) found.set(point.id,point);
                }
                cursor = page.next_cursor;
            } while (cursor && found.size<wanted.size);
            for (const [id,deliveries] of wanted) {
                if (ended || stale(epoch)) break;
                const point = found.get(id);
                if (point) await preload(point,deliveries,epoch);
                else forget(id);
                if (!stale(epoch)) wanted.delete(id);
            }
            failures = 0;
        } catch (error) {
            // The delivery receipt can succeed just before the directory goes
            // offline. Retry reads only. Never repeat a receipt or a shown hint.
            // Keep trying slowly: the new message must still be announced once reading works again.
            if (!ended && !document.hidden && navigator.onLine && ++failures
                && (!error.status || error.status===429 || error.status>=500)) {
                for (const [id,deliveries] of wanted) {
                    if (id!==current() && !pending.has(id)) pending.set(id,deliveries);
                }
            } else failures = 0;
        } finally {
            // A suspension can invalidate an in-flight authorized read after
            // the delivery was acknowledged. Carry IDs only, without an alert.
            if (!ended && stale(epoch)) {
                for (const id of wanted.keys()) {
                    if (id!==current() && !pending.has(id)) pending.set(id,null);
                }
            }
            busy = false;
            next = Date.now()+1000*Math.min(30,Math.max(1,2**(failures-1)));
            if (pending.size) void flush(epoch,false);
        }
    }

    document.addEventListener('sohub-contact',()=>{
        if (hint?.id===current()) close();
        clearPanel();
        queueMicrotask(showPreview);
    });
    document.addEventListener('sohub-rows',()=>{
        for (const item of document.querySelectorAll('#rows .row')) {
            const point = item.point;
            if (point && (point.archived_at || !point.unread ||
                recent.has(point.id) && recent.get(point.id).latest!==point.preview?.id)) forget(point.id);
        }
    });
    function suspend() {
        close();
        clearPanel();
        clearTimeout(timer);
        if (ended) pending.clear();
        else for (const id of pending.keys()) pending.set(id,null);
        failures = 0;
    }
    document.addEventListener('visibilitychange',suspend);
    window.addEventListener('offline',suspend);
    document.addEventListener('sohub-suspending',()=>{ navigating=true; });
    document.addEventListener('sohub-ended',()=>{
        ended = true;
        suspend();
        recent.clear();
        clearTimeout(expiry);
        keyRequest = null;
        if (!navigating) erase();
    });
    if (!managing) takeWarm = (point, since = 0) => {
        const record = recent.get(point.id), page = record && pages.get(record);
        if (!page) return null;
        pages.delete(record);
        // Refuse anything the page already knows to be behind: a newer arrival,
        // another preview, a closed instance, a suspension or a later own read.
        if (ended || stale(page.epoch) || record.until<=Date.now() || pending.has(point.id)
            || point.archived_at || !point.unread || point.preview?.id!==record.latest
            || (point.session_until && !page.result.session_until) || since>=page.started) return null;
        return page;
    };
    void restore();
    return {
        received(item) {
            const id = item.contact_point_id;
            if (id===current()) return;
            pages.delete(recent.get(id));
            if (!pending.get(id)) pending.set(id,new Set());
            pending.get(id).add(item.message_id);
        },
        flush
    };
}
