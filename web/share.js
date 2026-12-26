// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// A text or pictures shared by another application wait here until the person chooses a conversation. They join its draft
// and leave with it only when the person sends.
(() => {
    if (location.hash === '#shared') history.replaceState(history.state,'',location.pathname);
    if (!window.caches || !document.querySelector('#rows')) return;
    let text = '', files = [], bar, joining = false, since = '';
    const forget = () => { bar?.remove(); text = ''; files = []; return caches.delete('sohub-share'); };
    // A share belongs to the person who last used SoHub on this device, for an hour. Nobody else ever sees it.
    function mine() {
        const owner = document.body.dataset.owner || '';
        try {
            const former = localStorage.getItem('sohub.share.owner');
            localStorage.setItem('sohub.share.owner',owner);
            return !!owner && former === owner;
        } catch { return false; }
    }
    async function read() {
        const same = mine();
        if (!await caches.has('sohub-share')) return;
        const store = await caches.open('sohub-share'), words = await store.match('/app/share/text');
        if (!same || !words || Date.now()-Number(words.headers.get('X-At')) > 3600000) return forget();
        text = await words.text();
        since = words.headers.get('X-At');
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
        bar.append(element('span'),cancel);
        name();
        document.querySelector('#rows').before(bar);
        if (active) directory('contacts');
    }
    // Always say what is shared: a page of the web could also have prepared it.
    function name() {
        const words = [text && '« '+(text.length > 60 ? text.slice(0,60)+'…' : text)+' »',files.length && files.length+' '+t.image.toLowerCase()].filter(Boolean);
        if (bar) bar.firstChild.textContent = t.sharedReady+' '+words.join(' · ');
    }
    // Only what remains is kept, at once: nothing joins twice.
    async function remain() {
        if (!text && !files.length) return void await forget();
        const store = await caches.open('sohub-share');
        await store.put('/app/share/text',new Response(text,{headers:{'X-At':since}}));
        for (const key of await store.keys()) if (!key.url.endsWith('/text')) await store.delete(key);
        for (const [index,file] of files.entries()) await store.put('/app/share/'+index,new Response(file,{headers:{'Content-Type':file.type}}));
        name();
    }
    // The draft saved in this conversation comes back first, however long it takes. What the conversation refuses stays
    // shared, for another one.
    async function join(chat) {
        if (joining) return;
        joining = true;
        try {
            while (active === chat && recovery.pending(chat)) await new Promise(resolve => setTimeout(resolve,100));
            if (active !== chat || !canWrite(chat.point)) return;
            if (text) {
                const field = document.querySelector('#draft');
                field.value += (field.value && !/\s$/.test(field.value) ? '\n' : '')+text;
                field.dispatchEvent(new Event('input',{bubbles:true}));
                text = '';
                await remain();
            }
            if (files.length) {
                const joined = await attachments.add(chat,files) || [];
                files = files.filter(file => !joined.includes(file));
            }
            await remain();
        } finally {
            joining = false;
            // Another conversation was opened meanwhile.
            if (active && active !== chat && (text || files.length)) void join(active);
        }
    }
    document.addEventListener('sohub-contact',() => { if (active && (text || files.length)) void join(active); });
    // Leaving the page keeps the share, signing out does not.
    let leaving = false;
    document.addEventListener('sohub-suspending',() => { leaving = true; },true);
    document.addEventListener('sohub-ended',() => { if (!leaving) void forget(); });
    addEventListener('load',() => void read().catch(() => {}));
})();
