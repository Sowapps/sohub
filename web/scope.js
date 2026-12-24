// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(() => {
    const stop = document.querySelector('#access') ? disconnect : endAccess;
    const channel = typeof BroadcastChannel === 'function' ? new BroadcastChannel('sohub-view') : null;
    const messaging = !document.querySelector('#access');
    let checking = false;
    function safeToReload() {
        if (!messaging || blocked || document.hidden || connectingOffer || loadingDirectory
            || document.querySelector('dialog[open], [aria-busy=true]') || $('#search')?.value
            || document.activeElement?.matches('input,textarea,select,[contenteditable]')) return false;
        for (const chat of chats.values()) {
            if (chat.sending || chat.queue.length || chat.files?.length || chat.selecting || chat.guide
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
            // An older tab may finish loading after the current login. Only
            // the authenticated view check can determine which tab is stale.
            void check();
        };
        channel.postMessage({view: scope});
    }
    window.addEventListener('focus', check);
    window.addEventListener('online', check);
    window.addEventListener('pagehide', () => { channel?.close(); stop(true); });
    window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) check(); });
})();

if (!document.querySelector('#access') && ['messages.inbox', 'messages.receive', 'messages.list']
    .every(name => rights.includes(name))) {
    let receiving = false;
    async function receive() {
        if (receiving || blocked || !active || active.point.archived_at || document.hidden || !navigator.onLine || Date.now() < retryAt) return;
        const chat = active;
        receiving = true;
        try {
            const result = await request('messages.inbox.v1?contact_point_id=' + chat.point.id);
            for (const item of result.items) {
                if (active !== chat || blocked || document.hidden || item.contact_point_id !== chat.point.id
                    || typeof item.text !== 'string') return;
                await request('messages.receive.v1', {
                    request_id: crypto.randomUUID(), expected_revision: item.revision,
                    expires_at: new Date(Date.now() + 60000).toISOString().replace(/\.\d+Z$/, 'Z'),
                    input: {delivery_id: item.id}
                });
            }
            const previous = chat.receiptFailed;
            chat.receiptFailed = false;
            if (result.items.length && active === chat) await syncHistory(false, true);
            if (previous && active === chat) renderChat();
        } catch {
            if (active === chat && !blocked && !chat.receiptFailed
                && chat.history.some(row => row.direction === 'incoming' && row.text === undefined)) {
                chat.receiptFailed = true;
                renderChat();
            }
        } finally { receiving = false; }
    }
    document.addEventListener('visibilitychange', receive);
    window.addEventListener('online', receive);
    document.addEventListener('sohub-contact', receive);
    document.addEventListener('sohub-change', receive);
    window.setInterval(() => {
        // A fresh history already says whether the active contact has an
        // incoming body to collect. Explicit wake signals still run immediately.
        if (active && Date.now() - active.updated < (liveConnected ? 5400 : 1400) && !active.receiptFailed
            && !active.history.some(item=>!item.earlier && item.direction==='incoming' && item.text === undefined)) return;
        receive();
    }, 2000);
}
