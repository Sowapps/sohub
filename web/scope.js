// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(() => {
    const stop = document.querySelector('#access') ? disconnect : endAccess;
    const channel = typeof BroadcastChannel === 'function' ? new BroadcastChannel('sohub-view') : null;
    async function check() {
        if (!navigator.onLine || !document.body.firstElementChild) return;
        try {
            const response = await fetch('/app/', {headers: {'X-SoHub-View': scope, 'X-SoHub-Check': '1'},
                cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(4500)});
            if ([401, 403, 404].includes(response.status)) stop();
        } catch {
            // The offline view is still scoped to the current document.
        }
    }
    if (channel) {
        channel.onmessage = event => {
            if (event.data?.view && event.data.view !== scope) stop();
            else check();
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
            && !active.history.some(item=>item.direction==='incoming' && item.text === undefined)) return;
        receive();
    }, 2000);
}
