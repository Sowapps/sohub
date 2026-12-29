// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// UUID time prefixes can be identical. Keep the full identity for routing.
function distinguish(entries) {
    const groups = new Map();
    for (const {name,id,node} of entries) {
        if (!groups.has(name)) groups.set(name,[]);
        groups.get(name).push({id,node});
    }
    for (const group of groups.values()) {
        const ids = new Set(group.map(row=>row.id));
        for (const {id,node} of group) {
            let size = 6;
            while (size < id.length && [...ids].some(other=>other!==id && other.endsWith(id.slice(-size)))) size++;
            const text = ids.size>1 ? ' · '+id.slice(-size) : '';
            if (node.textContent !== text) node.textContent = text;
            node.hidden = !text;
        }
    }
}

(() => {
    function markPeers() {
        distinguish([...document.querySelectorAll('#rows .peerReference')].map(node=>{
            const {id,name} = node.closest('.row').point;
            return {id,name,node};
        }));
    }
    document.addEventListener('sohub-rows',markPeers);
    markPeers();
    const stop = document.querySelector('#access') ? disconnect : endAccess;
    const channel = typeof BroadcastChannel === 'function' ? new BroadcastChannel('sohub-view') : null;
    const messaging = !document.querySelector('#access');
    let checking = false, touched = performance.now();
    for (const name of ['pointerdown','keydown']) document.addEventListener(name,()=>{ touched = performance.now(); },{capture:true,passive:true});
    function safeToReload() {
        if (!messaging || blocked || document.hidden || connectingOffer || loadingDirectory
            || document.querySelector('dialog[open], [aria-busy=true]') || $('#search')?.value
            || (document.activeElement?.matches('input,textarea,select,[contenteditable]')
                // An empty editor that nobody has touched for a while holds nothing back.
                && !(document.activeElement.id === 'draft' && !document.activeElement.value && !active?.files?.length && performance.now()-touched > 8000))) return false;
        if (!document.dispatchEvent(new Event('sohub-before-update',{cancelable:true}))) return false;
        for (const chat of chats.values()) {
            if (chat.sending || chat.queue.length || chat.files?.length || chat.selecting || chat.guide != null
                || chat.formPending || chat.formEdited || chat.reply || chat.recovering || chat.draftSaving
                || (chat.text && chat.savedDraft !== chat.text)) return false;
        }
        return true;
    }
    document.addEventListener('input',event=>{
        if (messaging && active && event.target.closest('.questionCard')) active.formEdited = true;
    });
    async function check() {
        if (checking || !navigator.onLine || !document.body.firstElementChild || (messaging && blocked)) return;
        checking = true;
        try {
            const response = await fetch('/app/', {headers: {'X-SoHub-View': scope, 'X-SoHub-Check': '1'},
                cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(4500)});
            if ([401, 403].includes(response.status)) return stop();
            const next = response.headers.get('X-SoHub-Version');
            if (response.status === 204 && next && next !== document.body.dataset.version && safeToReload()) {
                location.reload();
            }
        } catch {
            // The offline view is still scoped to the current document.
        } finally { checking = false; }
    }
    if (messaging) setInterval(()=>{ if (!document.hidden) void check(); }, 60000);
    if (channel) {
        channel.onmessage = event => {
            if (event.data?.receipts === scope) {
                document.dispatchEvent(new Event('sohub-other-read'));
                return;
            }
            // An older tab may finish loading after the current login. Only
            // the authenticated view check can determine which tab is stale.
            void check();
        };
        channel.postMessage({view: scope});
        document.addEventListener('sohub-local-read', () => channel.postMessage({receipts: scope}));
    }
    window.addEventListener('focus', check);
    window.addEventListener('online', check);
    window.addEventListener('pagehide', () => { document.dispatchEvent(new Event('sohub-suspending')); channel?.close(); stop(true); });
    window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) check(); });
})();

if (!document.querySelector('.shell.setup') && ['messages.inbox', 'messages.receive', 'messages.list']
    .every(name => rights.includes(name))) {
    // One device inbox, even while the directory or a different chat is visible.
    // Never put envelope content into the current conversation. Only a scoped
    // history response can render it, including forms, quotes and attachments.
    let receiving = null, again = false, timer;
    // A reply may be lost after commit. Keep only the identities of that
    // one batch until the next successful inbox read, never its bodies.
    let interrupted = [];
    const epochNow = () => managing ? adminEpoch : startRead();
    const managing = Boolean(document.querySelector('#access'));
    const visible = () => !document.hidden && navigator.onLine &&
        (managing ? !stopped && Date.now() >= adminRetryAt : !blocked && Date.now() >= retryAt);
    let adminEpoch = 0;
    if (managing) {
        const suspend = () => ++adminEpoch;
        document.addEventListener('visibilitychange',suspend);
        window.addEventListener('offline',suspend);
        window.addEventListener('pagehide',suspend);
    }
    const stale = epoch => !visible() || (managing ? epoch !== adminEpoch : lateRead(epoch));
    const inbox = typeof watchInbox === 'function' ? watchInbox(managing,visible,stale,epochNow) : null;
    let unread = false, missed = 0;
    const status = document.querySelector('#inboxStatus');
    function indicator(value) {
        const tab = document.querySelector('.tabs [data-view="contacts"], .tabs a[href="/app/"]');
        if (tab) {
            tab.toggleAttribute('data-new',value);
            if (value) tab.setAttribute('aria-label',t.messages+' · '+t.newMessage);
            else tab.removeAttribute('aria-label');
        }
        const back = document.querySelector('#back');
        if (!back) return;
        back.toggleAttribute('data-new',value);
        const label = value ? t.backMessages+' · '+t.newMessage : t.backMessages;
        back.setAttribute('aria-label', label);
        back.title = label;
    }
    function wake() {
        if (!visible()) return;
        // Browser timeouts can freeze while sleeping. Replace only a stale
        // inbox read. A receipt that has already been sent retains ownership.
        if (receiving && (!receiving.reading || receiving.epoch === epochNow())) { again = true; return; }
        if (!timer) timer = setTimeout(receive, 100);
    }
    async function acknowledge([item,...tail], presentation) {
        const input = {delivery_id:item.id,presentation};
        if (tail.length) input.following = tail.map(row=>({delivery_id:row.id,expected_revision:row.revision}));
        const receipt = await request(managing ? 'messages.receive' : 'messages.receive.v1', {
            request_id: crypto.randomUUID(), expected_revision: item.revision,
            expires_at: new Date(Date.now() + (managing ? 0 : clockOffset) + 60000).toISOString().replace(/\.\d+Z$/, 'Z'),
            input
        });
        return receipt.id === item.id;
    }
    async function receive() {
        timer = null;
        if (!visible()) return;
        const epoch = epochNow();
        if (receiving && (!receiving.reading || receiving.epoch === epoch)) return;
        const owner = receiving = {epoch,reading:true};
        let refresh = false;
        try {
            const result = managing ? await request('messages.inbox',null,{scope:'all'})
                : await request('messages.inbox.v1?scope=all');
            if (owner !== receiving || stale(epoch)) return;
            owner.reading = false;
            indicator(Boolean(result.unopened));
            const size = result.receipt_limit===5 ? 5 : 1;
            const current = managing ? null : active;
            const pending = result.items.filter(item=>item.contact_point_id && item.id &&
                Number.isInteger(item.revision) && typeof item.text==='string');
            // Prioritize the newest window of the active conversation. The
            // inbox text alone never authorizes rendering any part of a row.
            const here = item => item.contact_point_id===current?.point.id;
            function reconcile(group) {
                for (const item of group) inbox?.received(item);
                if (!current || current!==active || !group.some(here)) return;
                // A receipt can land behind the exact same visible tail.
                // Personal archives do not set the global indicator.
                if (current.point.filed) current.deferredRead = true;
                current.seen = null;
                if (current.sending) current.refreshAfterSend = true;
                // An older plan may now be readable even though the last
                // five IDs did not change. Only authorized history can show it.
                if (current.planPage && group.some(item=>here(item) &&
                    !current.history.slice(-5).some(row=>row.id===item.message_id))) {
                    current.planPage.dirty = true;
                }
            }
            // Still pending means the receipt itself needs a fresh attempt.
            // Otherwise refresh the views, which verify their own evidence.
            const retry = interrupted.filter(item=>!pending.some(next=>next.id===item.id));
            interrupted = [];
            if (retry.length) {
                reconcile(retry);
                refresh = true;
            }
            const priority = pending.filter(here).slice(-size);
            const remaining = pending.filter(row=>!priority.includes(row));
            const batches = priority.length ? [priority] : [];
            for (let i=0;i<remaining.length;i+=size) batches.push(remaining.slice(i,i+size));
            let startedRead = false, moreHere = false;
            for (const group of batches) {
                if (stale(epoch)) return;
                try {
                    interrupted = group.map(({id,contact_point_id,message_id,alert})=>({id,contact_point_id,message_id,alert}));
                    if (!await acknowledge(group, 'deferred')) throw new Error('unavailable');
                    if (!stale(epoch)) {
                        interrupted = [];
                        reconcile(group);
                        if (group!==priority && group.some(here)) moreHere = true;
                        if (current && current===active && group===priority && !current.sending) {
                            startedRead = true;
                            if (current.syncing) current.refreshAfterRead = true;
                            else void syncHistory(false,true);
                        }
                    }
                    refresh = true;
                    // Read the authoritative marker after the burst. A silent
                    // history import never warrants a new-message indicator.
                    again = true;
                } catch (error) {
                    // Another tab can win a receipt. Re-read before any further attempt.
                    if (error.status>=400 && error.status<500 || error.message==='not_found') interrupted=[];
                    if (error.message !== 'not_found') throw error;
                    refresh = true;
                    again = true;
                    break;
                }
            }
            if (stale(epoch)) return;
            missed = 0;
            document.dispatchEvent(new Event('sohub-inbox-ok'));
            const recover = result.unopened && !unread && !refresh;
            unread = Boolean(result.unopened || refresh);
            void inbox?.flush(epoch,recover);
            if (status) status.hidden = true;
            if (managing) return;
            const chat = active;
            if (chat?.receiptFailed) {
                chat.receiptFailed = false;
                renderChat();
            }
            if (refresh && chat && (!startedRead || moreHere || current!==chat) && !chat.sending
                && [...result.items,...retry].some(item=>item.contact_point_id===chat.point.id)) {
                if (chat.syncing) chat.refreshAfterRead = true;
                else await syncHistory(false, true);
            }
            // Confirm visible receipts before advancing through the last rendered
            // anchor. Never use a suspended view or a jump still being resolved.
            const visit = chat?.visit;
            const displayed = () => chat && chat === active && visit === chat.visit && chat.historyVisit === visit
                && chat.historyEpoch === epoch && !stale(epoch) && !chat.syncing && !chat.pendingJump && !chat.seeking
                && chat.authorized && !$('#recentInbox') && !$('#conversation').hidden && !document.querySelector('dialog[open]');
            if (displayed()) {
                const visibleRows=chat.history.filter(row=>row.unopened && row.direction==='incoming' && typeof row.text==='string');
                for (let i=0;i<visibleRows.length;i+=size) {
                    if (!displayed()) break;
                    const group=visibleRows.slice(i,i+size);
                    if (group.some(item=>!chat.history.includes(item) || !item.unopened)) break;
                    try {
                        if (await acknowledge(group.map(item=>item.unopened), 'opened')) {
                            for (const item of group) delete item.unopened;
                            again = refresh = true;
                        }
                    } catch (error) {
                        if (error.message !== 'not_found') throw error;
                        // Another window may have won the exact receipt.
                        // Never decrement a counter on the strength of a refusal.
                        if (!displayed()) { refresh = true; return; }
                        if (group.length===1) delete group[0].unopened;
                        else for (const item of group) {
                            if (!displayed()) break;
                            if (!chat.history.includes(item) || !item.unopened) continue;
                            const receipt=item.unopened;
                            try {
                                if (!await acknowledge([receipt], 'opened')) break;
                            } catch (individual) {
                                if (individual.message !== 'not_found') throw individual;
                            }
                            if (item.unopened===receipt) delete item.unopened;
                        }
                        again = true;
                        refresh = true;
                        if (displayed()) await syncHistory(false, true);
                        return;
                    }
                }
                if (displayed() && (result.unopened || chat.point.first_unread_id || chat.deferredRead)
                    && !chat.history.some(item => item.unopened) && await sessions.seen(chat)) again = refresh = true;
            }
        } catch {
            if (owner !== receiving || epoch !== epochNow()) return;
            if (status && navigator.onLine && !document.hidden) status.hidden = false;
            // Nobody else brings this message: try again, further apart, until it is here.
            missed = Math.min(missed+1,6);
            if (visible() && !managing && active && !active.receiptFailed && missed >= 4
                && active.history.some(row => row.direction === 'incoming' && row.text === undefined)) {
                active.receiptFailed = true;
                renderChat();
            }
        } finally {
            if (receiving !== owner) return;
            receiving = null;
            // A confirmed receipt remains valid after a tab goes into the
            // background. Notify its peers and defer its own list refresh.
            if (refresh && (managing ? !stopped : !blocked)) document.dispatchEvent(new Event('sohub-local-read'));
            if (again || missed) {
                again = false;
                if (visible() && !timer) timer = setTimeout(receive, missed ? Math.min(15000,250*2**missed) : 500);
            }
        }
    }
    for (const event of ['visibilitychange','resume','sohub-contact','sohub-change','sohub-unopened','sohub-other-read']) {
        document.addEventListener(event, wake);
    }
    window.addEventListener('online', wake);
    window.addEventListener('focus', wake);
    window.setInterval(wake, 5000);
    wake();
}
