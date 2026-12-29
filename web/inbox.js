// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Delivery, a short preview and an opened receipt are independent. In
// particular, envelope text and preview rows never enter a chat's history.
// Only the authorized history page read for a preview can, through takeWarm.

// Hands the page preloaded for a conversation to its opening, once.
let takeWarm = () => null;
let primeDirectory, forgetPreview;

function watchInbox(managing, visible, stale, epochNow) {
    if (!rights.includes('contacts.list')) return;
    const capacity = 4;
    const recent = new Map(), pending = new Map(), candidates = new Map();
    const loading = new Set();
    let candidateEpoch, previewTimer;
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
        toast = hint = showing = null;
    };
    function clearPanel() {
        clearTimeout(previewTimer);
        observer?.disconnect();
        panel?.remove();
        panel = observer = null;
    }
    function toastKind(item) {
        if (item.content.form) return 'actions';
        return item.content.images?.length || item.content.actions?.items?.some(action=>action.kind==='download')
            ? 'download' : 'messages';
    }
    const artwork=use=>document.querySelector('#noticeArtwork').content
        .querySelector('[data-use="'+use+'"]').cloneNode(true);
    let deferred, showing;
    const covered=()=>document.querySelector('dialog[open]');
    function cancelHint() {
        deferred=showing=null;
        close();
    }
    // Keep only an address while a modal owns focus. Never trust a saved
    // question after an answer, withdrawal or grant change.
    async function resumeHint() {
        const saved=deferred;
        if (!saved || ended || !visible() || covered()) return;
        const epoch=epochNow();
        try {
            const point=(await locate(new Map([[saved.id,null]]),epoch,false)).get(saved.id);
            if (!point || point.archived_at || stale(epoch) || deferred!==saved) {
                if (deferred===saved) deferred=null;
                return;
            }
            const item=saved.permission ? null : await exactAlert(saved.id,saved.message);
            if (deferred!==saved || ended || !visible() || covered()) return;
            deferred=null;
            if (saved.permission) {
                const sample=point.activity;
                if (sample?.state!=='permission' || !(Date.parse(sample.observed_at)>Date.now()-15000)) return;
            } else if (!item) return;
            foreground.route(point.id,mode=>{
                if (mode==='toast' && !deferred && !showing && !ended && !stale(epoch))
                    announce(point,item,saved.permission);
            });
        } catch { if (deferred===saved) deferred=null; }
    }
    document.addEventListener('close',()=>void resumeHint(),true);
    new MutationObserver(()=>{
        if (toast && covered()) {
            deferred=showing;
            close();
        }
    }).observe(document.body,{subtree:true,attributes:true,attributeFilter:['open']});
    document.addEventListener('sohub-alert-mode',cancelHint);
    document.addEventListener('sohub-intervention',({detail})=>{
        if (!ended && visible() && foreground.mode()==='toast')
            announce({name:detail.name,id:detail.contact},null,true);
    });
    function announce(point,item,permission=false) {
        if (current()===point.id || toast?.contains(document.activeElement)) return;
        const kind=permission ? 'actions' : toastKind(item);
        const message=item?.id;
        if ((deferred || (toast && showing))?.kind==='actions' && kind!=='actions') return;
        const candidate={id:point.id,message,kind,permission};
        if (covered()) {
            deferred=candidate;
            return;
        }
        cancelHint();
        showing=candidate;
        hint = point;
        toast = document.createElement('aside');
        toast.id = 'inboxNotice';
        toast.setAttribute('aria-live','polite');
        const open = document.createElement('button'), dismiss = document.createElement('button');
        open.type = dismiss.type = 'button';
        // Keep the client suffix visible when the name is too long for the notice.
        const name = document.createElement('span'), suffix = /\s(?:Codex|Claude)$/.exec(point.name)?.[0] || '';
        name.textContent = suffix ? point.name.slice(0,-suffix.length) : point.name;
        const label={actions:t.replyToast,messages:t.messageToast,download:t.fileToast}[kind];
        open.append(artwork(kind),name,suffix+' · '+label);
        open.setAttribute('aria-label',point.name+' · '+label);
        // The ring and the timer share one remaining duration, pauses included.
        dismiss.innerHTML = '<svg class="countdown" viewBox="0 0 36 36" aria-hidden="true"><circle cx="18" cy="18" r="15.9" pathLength="100"/></svg>';
        dismiss.append(artwork('dismiss'));
        dismiss.setAttribute('aria-label',t.close);
        dismiss.onclick = close;
        open.onclick = () => {
            if (!visible() || hint !== point || current() === point.id) return close();
            close();
            if (managing) {
                location.assign('/app/#'+new URLSearchParams({view:scope,contact:point.id,...(permission?{permission:'1'}:{message})}));
            } else {
                if (permission) return openNotification({view:scope,contact:point.id,permission});
                if (view !== 'contacts') navigate('contacts');
                select(point,null,false,message);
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
        while (recent.size>capacity) recent.delete(recent.keys().next().value);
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
        if (managing || ended || document.hidden || !active || active.queue.length || active.expanded || panel) return;
        const offline = !navigator.onLine;
        if (offline ? blocked || active.history.length : !visible() || !active.syncing) return;
        const chat = active, point = chat.point, preview = point.preview;
        const cached = recent.get(point.id);
        const record = cached?.until>Date.now() && cached.latest===preview?.id && point.unread ? cached
            : !offline && preview?.text && !chat.history.length && {
                latest:preview.id,lines:[{text:preview.text,literal:preview.literal,date:preview.created_at,direction:preview.direction}]
            };
        if (!record || point.archived_at || point.preview?.id!==record.latest ||
            chat.history.some(item=>item.id===record.latest)) return;
        const log = $('#history');
        panel = element('section','');
        panel.id = 'recentInbox';
        if (!offline) panel.append(element('p',checking));
        else previewTimer = setTimeout(clearPanel,Math.max(0,record.until-Date.now()));
        for (const line of record.lines) {
            // Directory previews are capped at 120 code points. A cut fence
            // or link would otherwise change meaning on the next frame.
            if (record!==cached || line.directory ? [...line.text].length>=120 : line.text.length>=2048) continue;
            const article = element('article','',line.direction);
            article.append(messageView.passive(line.text,line.literal));
            if (line.date) article.append(element('small',new Date(line.date).toLocaleTimeString(
                document.documentElement.lang,{hour:'2-digit',minute:'2-digit'})));
            panel.append(article);
        }
        if (!panel.childElementCount) return clearPanel();
        log.before(panel);
        panel.scrollTop = panel.scrollHeight;
        // A background read can leave an empty status unchanged. Observe the
        // real rows and the disabled state of the refresh control as well.
        observer = new MutationObserver(()=>{
            if (active!==chat || (!offline && (!chat.syncing || chat.authorized))
                || (offline && (navigator.onLine || chat.history.length))
                || chat.queue.length || $('#conversation').hidden) clearPanel();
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
        loading.delete(id);
        if (hint?.id===id) close();
        if (id===current()) clearPanel();
        if (savedId===id) erase();
        recent.delete(id);
    }
    if (!managing) forgetPreview = forget;
    // A withdrawn request belongs in history, but a delayed delivery must not summon the reader.
    function relevant(item) {
        if (!item.unopened || item.direction!=='incoming') return false;
        if (!item.content?.form) return !['running','waiting'].includes(item.content?.operation?.state);
        if (item.resolution || item.answered_by || item.superseded) return false;
        const now = Date.now() + (typeof clockOffset==='number' ? clockOffset : 0);
        return !item.question_until || Date.parse(item.question_until)>now;
    }
    // The global unread bit need not change when a different device receives a
    // second conversation. Reuse an authorized list page, never walk its cursor.
    function ready(point,epoch) {
        const record = recent.get(point.id);
        return record?.until>Date.now() && record.latest===point.preview?.id
            && (managing || pages.get(record)?.epoch===epoch);
    }
    if (!managing) primeDirectory = (items,epoch) => {
        if (ended || stale(epoch)) return;
        candidates.clear();
        candidateEpoch = epoch;
        let remaining = capacity;
        for (const point of items) {
            if (point.archived_at || !point.preview || !point.unread || point.id===current()) continue;
            if (remaining--<=0) break;
            if (!pending.has(point.id) && !ready(point,epoch)) candidates.set(point.id,point);
        }
        // Give an arriving receipt priority over a speculative read.
        if (candidates.size && !busy && !pending.size) {
            clearTimeout(timer);
            timer = setTimeout(()=>flush(epoch,false),120);
        }
    };
    async function exactAlert(contact,id) {
        try {
            const result=await read('messages.list',{contact_point_id:contact,sessions:'continuous',message_id:id,limit:1});
            if (result.archived_at) return;
            return result.items.find(item=>item.id===id && item.contact_point_id===contact && relevant(item));
        } catch (error) {
            if (error.status!==404 && error.message!=='not_found') throw error;
        }
    }
    async function arrival(contact,deliveries,rows) {
        const eligible=rows.filter(item=>deliveries.has(item.id) && relevant(item));
        const question=eligible.findLast(item=>item.content.form);
        if (question) return question;
        const outside=Array.from(deliveries).reverse().filter(([key,kind])=>
            kind && !rows.some(item=>item.id===key));
        const preferred=outside.find(([,kind])=>kind==='reply') || (!eligible.length && outside[0]);
        return (preferred && await exactAlert(contact,preferred[0])) || eligible.at(-1);
    }
    async function preload(point, deliveries, epoch, fromDirectory=false) {
        const id = point.id;
        if (!fromDirectory) update(point);
        if (!point.preview || !point.unread || point.archived_at) return forget(id);
        if (id===current() || !deliveries && ready(point,epoch)) return;
        const query = {contact_point_id:id,sessions:'continuous',limit:5}, started = Date.now();
        // Ask for the row stamps too, so that the opening read stays incremental.
        let result;
        // The serialized flush never starts two reads of the same contact.
        // A foreground refusal must also invalidate an unfinished preload.
        loading.add(id);
        try {
            result = await (managing ? read('messages.list',query)
                : request('messages.list.v1?'+new URLSearchParams(query),undefined,new Map()));
        } catch (error) {
            loading.delete(id);
            if ([403,404].includes(error.status)) return forget(id);
            throw error;
        }
        if (!loading.delete(id) || stale(epoch) || ended || id===current() || pending.has(id)) return;
        if (fromDirectory && (!point.unread || ![...document.querySelectorAll('#rows .row')].some(row=>
            row.point?.id===id && row.point.unread && row.point.preview?.id===point.preview.id && !row.point.archived_at))) return;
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
        const record = {id,latest,until:Date.now()+60000,lines:rows.reverse().map((item,index)=>{
            const full = previews && questionBoard.summary(previews[index],previews);
            const label = full || (item.id===point.preview?.id && point.preview.literal && point.preview.text);
            return {text:(label || item.content.text).slice(0,2048), literal:!!label, directory:!!label && !full,
                date:item.created_at,
                direction:item.observed_as==='local'?'outgoing':item.direction};
        })};
        remember(record);
        if (!managing) pages.set(record,{result,started,epoch});
        const saved = save(record);
        if (managing) await saved;
        const incoming=deliveries && await arrival(id,deliveries,rows);
        if (incoming && !ended && !stale(epoch) && !pending.has(id) && recent.get(id)===record)
            foreground.route(id,mode=>{
                if (ended || stale(epoch) || pending.has(id) || recent.get(id)!==record) return;
                if (mode==='system') foreground.system(point,incoming);
                else announce(point,incoming);
            });
    }
    async function locate(wanted,epoch,recover) {
        const found = new Map(), visited = new Set();
        if (!recover && !wanted.size) return found;
        // Only a concrete delivery outside the first page warrants pagination.
        let cursor;
        do {
            const query = {sessions:'continuous',limit:100};
            if (cursor) {
                if (visited.has(cursor)) throw new Error('Repeated cursor');
                visited.add(cursor);
                query.cursor = cursor;
            }
            const page = await read('contacts.list',query);
            if (ended || stale(epoch)) return found;
            for (const point of page.items) {
                if (recover && wanted.size<capacity && point.unread && point.id!==current() && !wanted.has(point.id) &&
                    point.preview && !ready(point,epoch)) wanted.set(point.id,null);
                if (wanted.has(point.id)) found.set(point.id,point);
            }
            cursor = page.next_cursor;
        } while (cursor && found.size<wanted.size);
        return found;
    }
    async function prepareVisible(epoch) {
        // One slow conversation must not block its neighbours. Limit parallel
        // reads and leave the next slot free as soon as a receipt arrives.
        const queue = [...candidates.keys()];
        let limited = false;
        async function readNext() {
            while (queue.length && !limited && !ended && !stale(epoch) && !pending.size) {
                // A directory refresh can replace an equivalent row while
                // another read is in flight. Use the latest authorized row.
                const id = queue.shift();
                const point = candidates.get(id);
                if (!point) continue;
                candidates.delete(id);
                try { await preload(point,null,epoch,true); }
                catch (error) {
                    // A directory refresh retries an unavailable preview.
                    if (error.status===429) limited = true;
                }
            }
        }
        await Promise.all([readNext(),readNext()]);
    }
    async function flush(epoch, recover) {
        if (busy || ended || stale(epoch)) return;
        if (candidateEpoch!==epoch) candidates.clear();
        if (!pending.size && !recover && !candidates.size) return;
        clearTimeout(timer);
        if (Date.now()<next) {
            timer = setTimeout(()=>flush(epoch,recover),next-Date.now());
            return;
        }
        busy = true;
        const wanted = new Map([...pending].slice(0,capacity));
        for (const id of wanted.keys()) pending.delete(id);
        try {
            const found = await locate(wanted,epoch,recover);
            for (const [id,deliveries] of wanted) {
                if (ended || stale(epoch)) break;
                candidates.delete(id);
                const point = found.get(id);
                if (point) await preload(point,deliveries,epoch);
                else forget(id);
                if (!stale(epoch)) wanted.delete(id);
            }
            if (candidates.size) await prepareVisible(epoch);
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
            if (pending.size || candidates.size) void flush(stale(epoch) ? candidateEpoch : epoch,false);
        }
    }

    document.addEventListener('sohub-contact',()=>{
        if (hint?.id===current() || deferred?.id===current()) cancelHint();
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
        cancelHint();
        clearPanel();
        clearTimeout(timer);
        candidates.clear();
        loading.clear();
        if (ended) pending.clear();
        else for (const id of pending.keys()) pending.set(id,null);
        failures = 0;
    }
    document.addEventListener('visibilitychange',suspend);
    // Use the ordinary deferred receipt and five-row prefetch. A push is
    // never evidence that a specific conversation has been displayed.
    navigator.serviceWorker?.addEventListener?.('message',event=>{
        if (!ended && visible() && event.data?.type==='sohub-inbox' && event.source
            && event.source===navigator.serviceWorker.controller) document.dispatchEvent(new Event('sohub-change'));
    });
    window.addEventListener('offline',()=>{
        suspend();
        if (!managing) queueMicrotask(showPreview);
    });
    window.addEventListener('online',clearPanel);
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
            if (!pending.get(id)) pending.set(id,new Map());
            pending.get(id).set(item.message_id,item.alert);
        },
        flush
    };
}
