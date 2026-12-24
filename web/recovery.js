// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// The browser stores sealed, already submitted intents only. The session key
// is never persisted. A tab owns a single recipient's writer until it leaves.
const recovery = (() => {
    let opening, db, key, withdrawn = false;
    const counts = new Map(), encoder = new TextEncoder();
    const eligible = () => ['messages.send','messages.get','messages.list'].every(op=>rights.includes(op));
    const label = (record,index) => encoder.encode(JSON.stringify([
        'sohub.outbox.v1',record.view,record.target,record.id,record.until,index
    ]));
    function transaction(mode, action) {
        return new Promise((resolve,reject)=>{
            const tx = db.transaction('pending',mode);
            tx.onabort = () => reject(tx.error);
            const result = action(tx.objectStore('pending'));
            tx.oncomplete = () => resolve(result?.result);
        });
    }
    function sweep(all = false) {
        return transaction('readwrite',store=>{
            const cursor = store.index('expiry').openKeyCursor();
            cursor.onsuccess = () => {
                const row = cursor.result;
                if (!row) return;
                const [view, target, until] = row.key;
                if (all ? view === scope : view !== scope || until <= Date.now()) store.delete(row.primaryKey);
                else if (!all) counts.set(target,(counts.get(target) || 0)+1);
                row.continue();
            };
        });
    }
    async function open() {
        if (!eligible() || !navigator.locks || !crypto.subtle || !window.indexedDB) return;
        const response = await fetch('/app/outbox-key',{headers:{'X-SoHub-View':scope},
            cache:'no-store',redirect:'error',signal:AbortSignal.timeout(5000)});
        if ([401,403].includes(response.status)) return endAccess();
        if (response.status !== 200 || (blocked && !withdrawn)) throw new Error('unavailable');
        key = await crypto.subtle.importKey('raw',await response.arrayBuffer(),'AES-GCM',false,['encrypt','decrypt']);
        db = await new Promise((resolve,reject)=>{
            const request = indexedDB.open('sohub-outbox',1);
            request.onupgradeneeded = () => {
                const store = request.result.createObjectStore('pending',{autoIncrement:true});
                store.createIndex('contact',['view','target']);
                store.createIndex('expiry',['view','target','until']);
            };
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error);
        });
        if (!blocked) { await sweep(); purgeDrafts(false); }
        else {
            key = null;
            if (withdrawn) await sweep(true);
        }
    }
    function ready() {
        return opening ??= open().catch(error=>{
            db = key = opening = null;
            throw error;
        });
    }
    // A draft never enters the delivery journal. Reuse the authorized view's
    // in-memory key with a distinct purpose and a fresh IV on each edit.
    const draftPrefix = 'sohub.draft.v1/'+document.body.dataset.scope+'/';
    const draftName = chat => draftPrefix+chat.point.id;
    function purgeDrafts(withdraw) {
        try {
            for (const name of Object.keys(localStorage)) {
                if (name.startsWith('sohub.draft.v1/') && name.startsWith(draftPrefix) === withdraw)
                    localStorage.removeItem(name);
            }
        } catch { /* Storage can be disabled. */ }
    }
    function draft(chat) {
        const name = draftName(chat);
        const text = chat.text;
        const revision = chat.draftRevision = (chat.draftRevision || 0)+1;
        if (blocked || !canWrite(chat.point)) return;
        if (!key || !chat.release) {
            chat.draftFailed = !!text;
            return;
        }
        chat.draftSaving = true;
        const save = async () => {
            try {
                if (!text) localStorage.removeItem(name);
                else {
                    const iv = crypto.getRandomValues(new Uint8Array(12));
                    const cipher = await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData:encoder.encode(name)},
                        key,encoder.encode(text));
                    if (revision !== chat.draftRevision || blocked || !key || !canWrite(chat.point)) return;
                    const bytes = new Uint8Array(iv.length+cipher.byteLength);
                    bytes.set(iv);
                    bytes.set(new Uint8Array(cipher),iv.length);
                    localStorage.setItem(name,btoa(String.fromCharCode(...bytes)));
                }
                chat.savedDraft = text;
                chat.draftFailed = false;
            } catch {
                chat.draftFailed = true;
            } finally {
                if (revision === chat.draftRevision) {
                    chat.draftSaving = false;
                    if (active !== chat) leave(chat);
                    else if (!blocked) controls();
                }
            }
        };
        void save();
    }
    async function readDraft(chat) {
        if (chat.draftRevision || chat.text) {
            if (chat.savedDraft !== chat.text) draft(chat);
            return;
        }
        try {
            const name = draftName(chat);
            const saved = localStorage.getItem(name);
            if (!saved) return;
            const bytes = Uint8Array.from(atob(saved),c=>c.charCodeAt(0));
            const plain = await crypto.subtle.decrypt({name:'AES-GCM',iv:bytes.slice(0,12),
                additionalData:encoder.encode(name)},key,bytes.slice(12));
            if (!blocked && chat.authorized && !chat.draftRevision && !chat.text && canWrite(chat.point))
                chat.text = chat.savedDraft = new TextDecoder().decode(plain);
        } catch { chat.draftFailed = true; }
    }
    async function save(job) {
        if (!db || !key || blocked) return;
        const record = {view:scope,target:job.target,id:job.intent.request_id,until:Date.parse(job.intent.expires_at)};
        async function seal(bytes,index) {
            const iv = crypto.getRandomValues(new Uint8Array(12));
            const data = await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData:label(record,index)},key,bytes);
            return {iv,data};
        }
        const files = [];
        record.parts = [];
        for (const item of job.files) {
            const blob = await item.ready;
            files.push({id:item.id,type:blob.type});
            record.parts.push(await seal(await blob.arrayBuffer(),files.length));
        }
        record.body = await seal(encoder.encode(JSON.stringify({intent:job.intent,files})),0);
        if (blocked || record.until <= Date.now()) return;
        job.slot = await transaction('readwrite',store=>store.add(record));
        expire(job);
    }
    function expire(job) {
        job.cleanup = setTimeout(()=>{
            forget(job);
            if (!blocked && active?.queue.includes(job)) renderChat();
        },Math.max(0,Date.parse(job.intent.expires_at)-Date.now()));
    }
    function forget(job) {
        clearTimeout(job.cleanup);
        if (job.slot && db) void transaction('readwrite',store=>store.delete(job.slot)).catch(()=>{});
        job.slot = null;
    }
    async function restore(record,slot) {
        const unseal = ({iv,data},index) => crypto.subtle.decrypt({
            name:'AES-GCM',iv,additionalData:label(record,index)
        },key,data);
        const {intent,files} = JSON.parse(new TextDecoder().decode(await unseal(record.body,0)));
        if (record.id !== intent.request_id || Date.parse(intent.expires_at) !== record.until
            || files.length !== record.parts.length) throw new Error('invalid');
        for (const [i,file] of files.entries()) {
            const bytes = await unseal(record.parts[i],i+1);
            file.file = new Blob([bytes],{type:file.type});
            file.ready = Promise.resolve(file.file);
        }
        return {slot,intent,files,target:record.target,state:'localQueued',held:true};
    }
    function claim(chat) {
        return new Promise((resolve,reject)=>{
            navigator.locks.request('sohub-outbox/'+scope+'/'+chat.point.id,{ifAvailable:true}, lock=>{
                if (!lock || blocked) return resolve(false);
                return new Promise(release=>{ chat.release = release; resolve(true); });
            }).catch(reject);
        });
    }
    function leave(chat) {
        if (!chat || chat.queue.length || chat.recovering || chat.draftSaving) return;
        if (!canWrite(chat.point)) {
            try { localStorage.removeItem(draftName(chat)); } catch {}
        }
        // Once ownership passes to another tab its newer saved draft wins.
        if (chat.release && chat.savedDraft === chat.text && !chat.draftFailed) {
            chat.text = '';
            chat.savedDraft = undefined;
            chat.draftRevision = 0;
        }
        chat.release?.();
        chat.release = null;
        chat.initialized = chat.authorized = false;
    }
    async function start(chat) {
        if (chat.initialized || chat.recovering || !canWrite(chat.point) || !eligible()) return;
        chat.recovering = true;
        chat.locked = false;
        controls();
        try {
            await ready();
            if (blocked) return;
            if (!db) {
                chat.memoryOnly = true;
                chat.initialized = true;
                return;
            }
            if (!await claim(chat)) { chat.locked = true; return; }
            const jobs = [];
            await transaction('readonly',store=>{
                const cursor = store.index('contact').openCursor([scope,chat.point.id]);
                cursor.onsuccess = () => {
                    const row = cursor.result;
                    if (!row) return;
                    if (row.value.until > Date.now()) jobs.push([row.value,row.primaryKey]);
                    row.continue();
                };
            });
            // A fresh history is required before displaying saved content.
            if (!chat.authorized) {
                chat.recoveryFailed = !chat.syncing;
                return;
            }
            await readDraft(chat);
            chat.recoveryFailed = false;
            const restored = [];
            for (const [record,slot] of jobs) {
                try { restored.push(await restore(record,slot)); }
                catch {
                    // Preserve the position of a damaged record. Never silently
                    // advance the following sends or trust its stored metadata.
                    restored.push({slot,files:[],damaged:true,held:true,
                        intent:{expires_at:new Date(record.until).toISOString(), input:{content:{}}}});
                }
            }
            if (blocked || !canWrite(chat.point)) return;
            for (const job of restored) {
                expire(job);
                for (const file of job.files) file.url = URL.createObjectURL(file.file);
                job.uncertain = !job.damaged;
                if (job.files.length) job.intent.input.content.images = job.files.map(file=>file.id);
                chat.queue.push(job);
            }
            chat.initialized = true;
            if (restored.length) void outbox.drain(chat);
        } catch {
            chat.recoveryFailed = true;
        } finally {
            chat.recovering = false;
            if (!chat.initialized || active !== chat) leave(chat);
            if (!blocked && active === chat) renderChat();
        }
    }
    function close(preserve) {
        withdrawn = !preserve;
        if (withdrawn) purgeDrafts(true);
        for (const chat of chats.values()) chat.release?.();
        key = null;
        if (withdrawn && db) void sweep(true).catch(()=>{});
    }
    function badge(item,body) {
        if (!canWrite(item)) return;
        void ready().then(()=>{
            const count = chats.get(item.id)?.queue.length ?? counts.get(item.id);
            if (count && body.isConnected && !blocked) body.append(element('small',t.savedHere+' · '+count,'savedHere'));
        }).catch(()=>{});
    }
    return {start,leave,save,forget,close,badge,eligible,draft};
})();
