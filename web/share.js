// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// A pending share is a suggestion from another app. Even a successful POST
// cannot select a destination, replace a draft or send a message.
(() => {
    const rows = document.querySelector('#rows');
    if (!rows) return;
    const owner = document.body.dataset.owner;
    const key = 'sohub.share.owner', path = '/app/share/pending';
    const lock = task=>navigator.locks.request('sohub-share',task);
    const mine = ()=>owner && localStorage.getItem(key)===owner;
    const usable = response=>{
        const age = Date.now()-Number(response.headers.get('X-At'));
        return response.headers.get('X-Owner')===owner && age>=0 && age<=3600000;
    };
    let pending, bar, leaving = false, expiry;
    function hide() {
        clearTimeout(expiry);
        bar?.remove();
        pending = null;
    }
    async function discard(share) {
        if (pending===share) hide();
        await lock(async()=>{
            const store = await caches.open('sohub-share');
            const current = await store.match(path);
            if (current?.headers.get('X-Share')===share.id) await caches.delete('sohub-share');
        });
    }
    function offer(share) {
        pending = share;
        bar = element('div');
        bar.id = 'shared';
        const summary = element('span',t.sharedReady);
        summary.style.overflowWrap = 'anywhere';
        if (share.text) summary.append(' « '+(share.text.length>60 ? share.text.slice(0,60)+'…' : share.text)+' »');
        const size = new Intl.NumberFormat(document.documentElement.lang,{style:'unit',unit:'byte'});
        for (const file of share.files)
            summary.append(element('br'),element('bdi',file.name),' · '+size.format(file.size));
        const cancel = element('button',t.cancel);
        cancel.type = 'button';
        cancel.onclick = ()=>void discard(share).catch(()=>touch.say(t.shareFailed));
        bar.append(summary,cancel);
        rows.before(bar);
        expiry = setTimeout(()=>void discard(share).catch(()=>{}),share.until-Date.now());
        directory('contacts');
    }
    async function read(requested,failed) {
        if (blocked || !owner) return;
        const same = mine();
        localStorage.setItem(key,owner);
        const profile = await caches.open('sohub-share-view');
        await profile.put('/app/share/owner',new Response(owner,{headers:{'X-SoHub-View':document.body.dataset.scope}}));
        if (failed) return touch.say(t.shareFailed);
        if (!await caches.has('sohub-share')) {
            if (requested) touch.say(t.shareFailed);
            return;
        }
        const store = await caches.open('sohub-share');
        const response = await store.match(path);
        // Old cache entries lack an owner and document identity.
        if (!same || !response || !usable(response)) {
            await caches.delete('sohub-share');
            if (requested) touch.say(t.shareFailed);
            return;
        }
        const id = response.headers.get('X-Share');
        if (!id || (requested && requested!==id)) return touch.say(t.shareFailed);
        const data = await response.formData();
        const names = data.getAll('name');
        const files = data.getAll('files').map((file,index)=>new File([file],names[index],{type:file.type}));
        if (!blocked && !leaving && mine())
            offer({id,files,text:data.get('text'),until:Number(response.headers.get('X-At'))+3600000});
    }
    function isPicture(file) {
        return ['image/jpeg','image/png','image/webp'].includes(file.type);
    }
    // A provider can deliver the same stream twice. A name alone is not
    // evidence of replay, especially after restoring a draft.
    async function alreadyAttached(chat,files) {
        for (const file of files) {
            if (isPicture(file)) continue;
            for (const prior of chat.files || []) {
                if (prior.document?.name!==file.name || prior.file.size!==file.size) continue;
                const bytes = new Uint8Array(await file.arrayBuffer());
                const saved = new Uint8Array(await prior.file.arrayBuffer());
                if (bytes.every((value,index)=>value===saved[index])) return true;
            }
        }
        return false;
    }
    async function join(chat,share) {
        const visit = chat.visit;
        const current = ()=>active===chat && chat.visit===visit && pending===share && !blocked && !leaving && mine();
        // Wait for this selection's authorized read and its restored draft.
        if (!chat.readDone) return touch.say(t.shareRefused);
        await chat.readDone;
        while (current() && chat.authorized && !chat.missed && !chat.recoveryFailed && recovery.pending(chat))
            await new Promise(resolve=>setTimeout(resolve,100));
        if (!current()) return;
        await lock(async()=>{
            if (!current()) return;
            const store = await caches.open('sohub-share');
            const response = await store.match(path);
            if (response?.headers.get('X-Share')!==share.id || !usable(response)) {
                hide();
                return touch.say(t.shareFailed);
            }
            // Until the sealed draft commits, an interrupted selection is
            // recoverable only in that conversation. Never switch recipients.
            const target = response.headers.get('X-Target');
            const writer = chat.writer || '';
            if (!current() || !chat.release || chat.draftUnavailable || chat.recoveryFailed ||
                (target && (target!==chat.point.id || response.headers.get('X-Writer')!==writer)))
                return touch.say(t.shareRefused);
            if (chat.importedShare===share.id) {
                if (!chat.draftSaving && !chat.draftFailed) {
                    await caches.delete('sohub-share');
                    hide();
                }
                return;
            }
            const duplicate = await alreadyAttached(chat,share.files);
            if (!current()) return;
            const field = document.querySelector('#draft');
            const text = field.value+(field.value && share.text && !/\s$/.test(field.value) ? '\n' : '')+share.text;
            if (duplicate || !chat.authorized || chat.participantHidden || chat.missed || !canWrite(chat.point)
                || recovery.pending(chat) || chat.draftUnavailable || chat.recoveryFailed || chat.sending || chat.selecting || !navigator.onLine
                || !attachments.supported(chat.point,share.files.map(file=>({document:!isPicture(file)})))
                || (chat.files?.length || 0)+share.files.length>4 || new TextEncoder().encode(text).length>16384)
                return touch.say(t.shareRefused);
            if (share.files.some(file=>!isPicture(file) && !attachments.validDocumentName(file.name)))
                return touch.say(t.documentName);
            const staged = [];
            const revision = chat.draftRevision;
            chat.selecting = 1;
            controls();
            try {
                for (const file of share.files) {
                    if (!current()) return;
                    staged.push(isPicture(file) ? await attachments.picture(file) : attachments.documentItem(file));
                }
                const ready = ()=>current() && chat.authorized && chat.release && !chat.missed && !chat.participantHidden
                    && canWrite(chat.point) && chat.selecting===1 && !chat.sending && !recovery.pending(chat)
                    && chat.draftRevision===revision && (chat.writer || '')===writer && navigator.onLine
                    && attachments.supported(chat.point,staged) && (chat.files?.length || 0)+staged.length<=4;
                if (!ready()) return touch.say(t.shareRefused);
                if (!target) {
                    const headers = new Headers(response.headers);
                    headers.set('X-Target',chat.point.id);
                    headers.set('X-Writer',writer);
                    await store.put(path,new Response(response.body,{headers}));
                    if (!ready()) return touch.say(t.shareRefused);
                }
                // No async gap between validating and appending the complete selection.
                for (const item of staged) if (item.url) item.ready = attachments.schedule(item.file);
                chat.files ??= [];
                chat.files.push(...staged.splice(0));
                chat.importedShare = share.id;
                if (share.text) {
                    field.value = text;
                    field.dispatchEvent(new Event('input',{bubbles:true}));
                }
                if (await recovery.draft(chat)) {
                    await caches.delete('sohub-share');
                    if (pending===share) hide();
                }
            } finally {
                for (const item of staged) if (item.url) URL.revokeObjectURL(item.url);
                --chat.selecting;
                if (active===chat && !blocked) controls();
            }
        });
    }
    // select() runs on the row first. Refresh, history restoration and deep
    // links can also open a thread but do not bubble a user click here.
    rows.addEventListener('click',event=>{
        const row = event.target.closest('button.row');
        if (event.isTrusted && pending && row?.point && row.point.id===active?.point.id)
            void join(active,pending).catch(()=>touch.say(t.shareFailed));
    });
    document.addEventListener('sohub-suspending',()=>{ leaving=true; hide(); },true);
    document.addEventListener('sohub-ended',()=>{
        if (leaving || !window.caches || !navigator.locks) return;
        hide();
        void lock(async()=>{
            if (!mine()) return;
            localStorage.removeItem(key);
            await caches.delete('sohub-share-view');
            await caches.delete('sohub-share');
        }).catch(()=>{});
    });
    window.addEventListener('storage',event=>{ if (event.key===key && event.newValue!==owner) hide(); });
    function open(event) {
        const requested = location.hash.startsWith('#shared=') ? location.hash.slice(8) : '';
        const failed = location.hash==='#share-failed';
        if (requested || failed || location.hash==='#shared') history.replaceState(history.state,'',location.pathname);
        else if (event.type==='hashchange') return;
        hide();
        if (!window.caches || !navigator.locks) {
            if (requested || failed) touch.say(t.shareFailed);
            return;
        }
        void lock(()=>read(requested,failed)).catch(()=>{ if (requested || failed) touch.say(t.shareFailed); });
    }
    addEventListener('load',open);
    addEventListener('hashchange',open);
})();
