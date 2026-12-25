// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// A text or pictures shared by another application wait here until the person chooses a conversation. They join its draft
// and leave with it only when the person sends.
(() => {
    if (location.hash === '#shared') history.replaceState(history.state,'',location.pathname);
    if (!window.caches || !document.querySelector('#rows')) return;
    let text = '', files = [], bar;
    const forget = () => { bar?.remove(); text = ''; files = []; return caches.delete('sohub-share'); };
    async function read() {
        if (!await caches.has('sohub-share')) return;
        const store = await caches.open('sohub-share');
        text = await (await store.match('/app/share/text'))?.text() || '';
        for (const key of await store.keys()) {
            if (key.url.endsWith('/text')) continue;
            const blob = await (await store.match(key)).blob();
            files.push(new File([blob],'partage',{type:blob.type}));
        }
        if (!text && !files.length) return forget();
        bar = element('div');
        bar.id = 'shared';
        const cancel = element('button',t.cancel);
        cancel.type = 'button';
        cancel.addEventListener('click',() => void forget());
        bar.append(element('span',t.sharedReady),cancel);
        document.querySelector('#rows').before(bar);
        if (active) directory('contacts');
    }
    // The draft saved in this conversation comes back first.
    async function join(chat) {
        for (let n = 0; n < 100 && recovery.pending(chat); n++) await new Promise(resolve => setTimeout(resolve,100));
        if (active !== chat || !canWrite(chat.point) || (!text && !files.length)) return;
        const field = document.querySelector('#draft'), pictures = files;
        if (text) {
            field.value += (field.value && !/\s$/.test(field.value) ? '\n' : '')+text;
            field.dispatchEvent(new Event('input',{bubbles:true}));
        }
        await forget();
        if (pictures.length) await attachments.add(chat,pictures);
    }
    document.addEventListener('sohub-contact',() => { if (active && (text || files.length)) void join(active); });
    // Leaving the page keeps the share, signing out does not.
    let leaving = false;
    document.addEventListener('sohub-suspending',() => { leaving = true; },true);
    document.addEventListener('sohub-ended',() => { if (!leaving) void forget(); });
    addEventListener('load',() => void read().catch(() => {}));
})();
