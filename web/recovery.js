// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Drafts and submitted intents have separate stores. The session key
// is never persisted. Only the owner of a draft can change that draft.
const recovery = (() => {
    let opening, db, key, withdrawn = false;
    const counts = new Map(), encoder = new TextEncoder();
    const eligible = () => ['messages.send','messages.get','messages.list'].every(op=>rights.includes(op));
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
        drafts = await openDrafts().catch(()=>null);
        await purgeDrafts(withdrawn);
        if (!blocked) await sweep();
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
    // Keep unsent content separate from pending transmissions. Older tabs can
    // finish their sends without blocking an upgrade to the outbox database.
    const draftPrefix = 'sohub.draft.v1/'+document.body.dataset.scope+'/';
    const keyFor = chat => 'sohub-outbox/'+scope+'/'+chat.point.id;
    const draftName = (chat,writer=chat.writer) => draftPrefix+chat.point.id+(writer ? '/'+writer : '');
    let drafts;
    const sealedFiles = new WeakMap();
    function draftStore(mode, action) {
        return new Promise((resolve,reject)=>{
            const tx = drafts.transaction('drafts',mode);
            tx.onabort = () => reject(tx.error);
            const result = action(tx.objectStore('drafts'));
            tx.oncomplete = () => resolve(result?.result);
        });
    }
    function openDrafts() {
        return new Promise((resolve,reject)=>{
            const req = indexedDB.open('sohub-drafts',1);
            req.onupgradeneeded = () => req.result.createObjectStore('drafts');
            req.onsuccess = () => resolve(req.result);
            req.onerror = () => reject(req.error);
        });
    }
    async function purgeDrafts(withdraw) {
        const remove = name=>name.startsWith(draftPrefix) === withdraw;
        try {
            for (const name of Object.keys(localStorage)) {
                if (name.startsWith('sohub.draft.v1/') && remove(name)) localStorage.removeItem(name);
            }
        } catch { /* Legacy text storage may be disabled. */ }
        if (drafts) await draftStore('readwrite',store=>{
            const cursor = store.openKeyCursor();
            cursor.onsuccess = () => {
                const row = cursor.result;
                if (!row) return;
                if (remove(row.key)) store.delete(row.key);
                row.continue();
            };
        });
    }
    const purpose = (name,id='body') => encoder.encode(JSON.stringify(['sohub.draft.v2',name,id]));
    async function sealDraft(name,bytes,id) {
        const iv = crypto.getRandomValues(new Uint8Array(12));
        const cipher = await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData:purpose(name,id)},key,bytes);
        return {iv,blob:new Blob([cipher])};
    }
    async function openPart(name,part,id) {
        const bytes = await part.blob.arrayBuffer();
        return crypto.subtle.decrypt({name:'AES-GCM',iv:part.iv,additionalData:purpose(name,id)},key,bytes);
    }
    function draft(chat) {
        if (blocked || !canWrite(chat.point)) return;
        if (!chat.initialized && !chat.authorized && !chat.release) {
            // No current history means an older encrypted draft may exist.
            // Treat this composer as another window until access is restored.
            if (!chat.offlineWriter) {
                chat.priorWriter = chat.writer;
                chat.offlineWriter = crypto.randomUUID();
            }
            chat.writer = chat.offlineWriter;
        }
        const name = draftName(chat);
        const text = chat.text, reply = chat.reply || null, images = [...(chat.files || [])];
        const voice = chat.voice?.value===text && /[12]/.test(chat.voice.mask) ? chat.voice.mask : undefined;
        const revision = chat.draftRevision = (chat.draftRevision || 0)+1;
        if (!key || !chat.release || !drafts) {
            chat.draftFailed = !!(text || reply || images.length);
            return;
        }
        chat.draftSaving = true;
        const save = async () => {
            try {
                const files = images.map(({id,file,document})=>({id,type:file.type,document}));
                const body = await sealDraft(name,encoder.encode(JSON.stringify({text,reply,files,voice,share:chat.importedShare})));
                const parts = [];
                for (const image of images) {
                    if (revision !== chat.draftRevision || blocked) return;
                    if (!sealedFiles.has(image)) {
                        const pending = image.file.arrayBuffer().then(bytes=>sealDraft(name,bytes,image.id));
                        sealedFiles.set(image,pending);
                        // Concurrent edits may share one read. A transient failure
                        // must not poison the cache for every subsequent edit.
                        pending.catch(()=>{ if (sealedFiles.get(image)===pending) sealedFiles.delete(image); });
                    }
                    parts.push(await sealedFiles.get(image));
                }
                if (revision !== chat.draftRevision || blocked || !key || !chat.release || !canWrite(chat.point)) return;
                await draftStore('readwrite',store=>text || reply || files.length
                    ? store.put({body,parts},name) : store.delete(name));
                try { localStorage.removeItem(name); } catch { /* No legacy storage. */ }
                if (revision !== chat.draftRevision) return;
                chat.draftUnavailable = false;
                chat.savedDraft = text;
                chat.draftFailed = false;
                return true;
            } catch {
                if (revision === chat.draftRevision) chat.draftFailed = true;
            } finally {
                if (revision === chat.draftRevision) {
                    chat.draftSaving = false;
                    if (active !== chat) leave(chat);
                    else if (!blocked) controls();
                }
            }
        };
        return save();
    }
    async function readDraft(chat) {
        if (chat.draftRevision || chat.text || chat.files?.length || chat.reply) {
            if (chat.draftFailed) draft(chat);
            return;
        }
        const name = draftName(chat);
        const saved = drafts && await draftStore('readonly',store=>store.get(name));
        let text, reply, voice, share, files = [];
        if (saved) {
            const contents = JSON.parse(new TextDecoder().decode(await openPart(name,saved.body)));
            share = contents.share;
            text = contents.text;
            if (typeof contents.voice==='string' && contents.voice.length===text.length && /^[012]+$/.test(contents.voice))
                voice = {value:text,mask:contents.voice};
            reply = contents.reply;
            if (contents.files.length !== saved.parts.length) throw new Error('incomplete');
            for (const [index,{id,type,document}] of contents.files.entries()) {
                const part = saved.parts[index];
                const file = new Blob([await openPart(name,part,id)],{type});
                const image = {id,file,document,ready:document ? Promise.resolve(file) : attachments.schedule(file)};
                sealedFiles.set(image,Promise.resolve(part));
                files.push(image);
            }
        } else {
            // Support the previous release's text-only draft on the same login.
            let legacy;
            try { legacy = localStorage.getItem(name); } catch { return; }
            if (!legacy) return;
            const bytes = Uint8Array.from(atob(legacy),c=>c.charCodeAt(0));
            const plain = await crypto.subtle.decrypt({name:'AES-GCM',iv:bytes.slice(0,12),
                additionalData:encoder.encode(name)},key,bytes.slice(12));
            text = new TextDecoder().decode(plain);
        }
        if (blocked || !chat.authorized || !chat.release || !canWrite(chat.point) || chat.draftRevision) return;
        if (!attachments.supported(chat.point,files)) throw new Error('attachments unavailable');
        for (const image of files) if (!image.document) image.url = URL.createObjectURL(image.file);
        chat.files = files;
        chat.importedShare = share;
        chat.reply = reply || null;
        chat.text = chat.savedDraft = text;
        chat.voice = voice;
    }
    // Take the insertion ticket before any image work. The next window may
    // compose immediately but must not overtake this send in the shared store.
    function save(chat,job) {
        if (!db || !chat.release || blocked) return;
        return navigator.locks.request(keyFor(chat)+'/insert',()=>persist(chat,job));
    }
    const seal = (record,bytes,index) => transmission.seal(record,bytes,index,key);
    function header(job) {
        return {view:scope,target:job.target,id:job.intent.request_id,until:Date.parse(job.intent.expires_at)};
    }
    async function persist(chat,job) {
        if (!db || !key || blocked) return;
        // A failed local insertion has no slot. Keep its successors in the
        // foreground so a worker cannot skip that first, still-visible send.
        const position = chat.queue.indexOf(job);
        const background = Boolean(/Android/i.test(navigator.userAgent) && navigator.serviceWorker?.controller
            && position>=0 && chat.queue.slice(0,position).every(previous=>previous.slot));
        const record = {writer:chat.writer,background,...header(job)};
        if (background && job.intent.input.content.documents) record.background=transmission.documentTransfer;
        const files = [];
        record.parts = [];
        for (const item of job.files) {
            const blob = await item.ready;
            files.push({id:item.id,type:blob.type});
            record.parts.push(await seal(record,await blob.arrayBuffer(),files.length));
        }
        record.body = await seal(record,encoder.encode(JSON.stringify({intent:job.intent,files})),0);
        if (blocked || !key || !db || !chat.queue.includes(job) || !canWrite(chat.point) || record.until <= Date.now()) return;
        job.slot = await transaction('readwrite',store=>store.add(record));
        job.background = background;
        if (background) {
            // Each committed slot can outlive the page, including a second
            // message saved during the first upload.
            job.transfer = handoff(job);
        }
        expire(job);
    }

    function handoff(job) {
        const target = job.target;
        const type = job.intent.input.content.documents ? transmission.documentTransfer : 'outbox';
        const worker = navigator.serviceWorker?.controller;
        if (!worker) return transmission.run(scope,target).catch(()=>{});
        return new Promise(resolve=>{
            const {port1,port2} = new MessageChannel();
            let timer;
            const finish = () => { clearTimeout(timer); port1.close(); resolve(); };

            timer = setTimeout(()=>{
                // A page may still be controlled by the preceding worker.
                transmission.run(scope,target).catch(()=>{}).finally(finish);
            },1500);
            port1.onmessage = ({data})=>{
                clearTimeout(timer);
                if (data==='accepted') timer=setTimeout(finish,30000);
                else finish();
            };
            try { worker.postMessage({type,view:scope,target},[port2]); }
            catch { /* The page fallback uses the same lock. */ }
        });
    }
    async function reconcile(job) {
        await (job.transfer || handoff(job));
        job.transfer = null;
        if (blocked || !job.slot) return false;
        const record = await transaction('readonly',store=>store.get(job.slot));
        // A retired slot may only be looked up. Never issue another write.
        if (!record) return true;
        if (record.id!==job.intent.request_id || record.view!==scope || record.target!==job.target) throw new Error('request_conflict');
        const latest = await restore(record,job.slot);
        job.stop = latest.stop;
        job.uncertain ||= latest.uncertain;
        job.attempt = latest.attempt;
        job.serverAt = latest.serverAt;
        job.resumeAt = Math.max(latest.resumeAt || 0,Date.now()+1000);
        job.state = 'retryScheduled';
        return false;
    }
    // Only the sealed metadata changes. Preserve the insertion slot, prepared
    // image bytes and writer lease. Never recreate a retired transmission.
    async function checkpoint(job) {
        const slot = job.slot;
        if (!slot || !db || !key || blocked) return;
        const {intent,attempt,resumeAt,serverAt,stop} = job;
        const files = job.files.map(item=>({id:item.id,type:item.file.type}));
        const body = await seal(header(job),encoder.encode(JSON.stringify({
            intent,files,retry:{attempt,resumeAt,serverAt,stop,uncertain:Boolean(job.uncertain)}
        })),0);
        if (slot !== job.slot || blocked || !key) return;
        await transaction('readwrite',store=>{
            const request = store.get(slot);
            request.onsuccess = () => {
                const record = request.result;
                if (record && slot===job.slot && !blocked && record.view===scope && record.id===intent.request_id
                    && record.target===job.target && record.until>Date.now()) store.put({...record,body},slot);
            };
        });
    }
    function expire(job) {
        job.cleanup = setTimeout(()=>{
            forget(job);
            if (!blocked && active?.queue.includes(job)) renderChat();
        },Math.max(0,Date.parse(job.intent.expires_at)-Date.now()));
    }
    async function forget(job) {
        clearTimeout(job.wake);
        if (job.slot && db) {
            try { await transaction('readwrite',store=>store.delete(job.slot)); }
            catch { return false; }
        }
        clearTimeout(job.cleanup);
        job.slot = null;
        return true;
    }
    const restore = (record,slot) => transmission.restore(record,slot,key);
    function lease(chat,writer) {
        return new Promise((resolve,reject)=>{
            navigator.locks.request(keyFor(chat)+(writer ? '/'+writer : ''),{ifAvailable:true}, lock=>{
                if (!lock || blocked) return resolve(null);
                return new Promise(release=>resolve(release));
            }).catch(reject);
        });
    }
    // A window can have a newer local draft and an earlier encrypted one.
    // Remember only opaque writer names. Never move a sealed record or merge
    // it with a new composition. Hints do not bypass the per-writer lock.
    const validWriter = value => value === '' || /^[a-f0-9-]{36}$/.test(value);
    function hint(chat,name) {
        try { return chat.hints?.get(name) ?? sessionStorage.getItem(name); }
        catch { return chat.hints?.get(name); }
    }
    function remember(chat,name,value) {
        const hints = chat.hints ??= new Map();
        if (value == null) hints.delete(name);
        else hints.set(name,value);
        try {
            if (value == null) sessionStorage.removeItem(name);
            else sessionStorage.setItem(name,value);
        } catch { /* Memory still covers closing and reopening this chat. */ }
    }
    async function hasDraft(chat,writer) {
        const name = draftName(chat,writer);
        if (drafts && await draftStore('readonly',store=>store.getKey(name))) return true;
        try { return !!localStorage.getItem(name); } catch { return false; }
    }
    async function resumeWriter(chat,prior) {
        const previous = writer => keyFor(chat)+'/previous/'+writer;
        if (chat.offlineWriter === chat.writer && prior !== chat.writer) {
            const unlock = await lease(chat,prior);
            if (!unlock) return;
            try {
                if (blocked || !chat.authorized) return;
                const saved = await hasDraft(chat,prior) || validWriter(hint(chat,previous(prior)));
                if (saved && !blocked && chat.authorized && canWrite(chat.point)) {
                    remember(chat,previous(chat.writer),prior);
                    chat.leases.set(prior,unlock);
                }
            } finally {
                if (!chat.leases.has(prior)) unlock();
            }
        }
        // Retain the older editor across reload as well. A new window
        // without session hints must not accidentally open its default slot.
        let writer = chat.writer;
        const seen = new Set([writer]);
        let empty = !chat.text && !chat.reply && !chat.files?.length && !chat.queue.length;
        while (chat.authorized && !blocked) {
            const name = previous(writer);
            const parent = hint(chat,name);
            if (!validWriter(parent) || seen.has(parent)) return;
            const unlock = chat.leases.get(parent) || await lease(chat,parent);
            if (!unlock) return;
            if (blocked || !chat.authorized || !canWrite(chat.point)) { unlock(); return; }
            chat.leases.set(parent,unlock);
            seen.add(parent);
            // An active edit or an unfinished send takes precedence.
            if (empty && (await hasDraft(chat,writer)
                || await transaction('readonly',s=>s.index('contact').count([scope,chat.point.id])))) empty = false;
            writer = parent;
            if (!empty || blocked || !chat.authorized) continue;
            chat.writer = parent;
            chat.draftRevision = 0;
            remember(chat,name,null);
        }
    }
    // Duplicate tabs can inherit sessionStorage. The live lease, rather than
    // that hint, determines which editor can open an encrypted draft.
    async function claim(chat) {
        const name = keyFor(chat);
        const prior = chat.priorWriter ?? hint(chat,name) ?? '';
        let writer = chat.writer ?? prior;
        if (!validWriter(writer)) writer = '';
        let release = await lease(chat,writer);
        if (!release && !blocked) {
            writer = crypto.randomUUID();
            release = await lease(chat,writer);
        }
        if (!release) throw new Error('writer');
        if (blocked || !chat.authorized || !canWrite(chat.point)) { release(); return; }
        chat.writer = writer;
        chat.leases = new Map([[writer,release]]);
        chat.release = ()=>{
            for (const unlock of chat.leases.values()) unlock();
            chat.leases.clear();
        };
        if (validWriter(prior)) await resumeWriter(chat,prior);
        if (!blocked && chat.authorized) remember(chat,name,chat.writer);
        chat.priorWriter = undefined;
    }

    async function collect(chat) {
        const owned = chat.leases;
        if (!owned?.size || !db || blocked || !chat.authorized || !canWrite(chat.point)) return;
        const jobs = [];
        await transaction('readwrite',store=>{
            const cursor = store.index('contact').openCursor([scope,chat.point.id]);
            cursor.onsuccess = () => {
                const row = cursor.result;
                if (!row) return;
                if (row.value.until > Date.now()) jobs.push([row.value,row.primaryKey]);
                else row.delete(); // A closed window cannot fire its expiry timer.
                row.continue();
            };
        });
        const foreign = new Set(jobs.map(([r])=>r.writer || ''));
        for (const writer of foreign) {
            if (owned.has(writer) || (writer && !/^[a-f0-9-]{36}$/.test(writer))) continue;
            const unlock = await lease(chat,writer);
            if (!unlock) continue;
            if (owned!==chat.leases || !owned.size || blocked) { unlock(); return; }
            owned.set(writer,unlock);
        }
        const restored = [];
        for (const [record,slot] of jobs) {
            const writer = record.writer || '';
            if (!owned.has(writer) || (chat.initialized && writer === chat.writer)
                || chat.queue.some(job=>job.slot===slot)) continue;
            // The previous writer may have received a rejection, a server wait
            // or a receipt after the scan but before releasing the lease.
            const latest = writer===chat.writer ? record : await transaction('readonly',store=>store.get(slot));
            if (!latest || latest.id!==record.id || latest.view!==scope || latest.target!==chat.point.id) continue;
            try { restored.push(await restore(latest,slot)); }
            catch {
                restored.push({slot,files:[],damaged:true,
                    intent:{expires_at:new Date(record.until).toISOString(), input:{content:{}}}});
            }
        }
        if (blocked || !canWrite(chat.point) || owned!==chat.leases || !owned.size || !chat.authorized) return;
        for (const job of restored) {
            expire(job);
            for (const file of job.files) if (!file.document) file.url = URL.createObjectURL(file.file);
            job.uncertain = !job.damaged && !job.stop;
            transmission.bindFiles(job.intent.input.content,job.files);
            chat.queue.push(job);
        }
        if (restored.length) {
            chat.queue.sort((a,b)=>(a.slot ?? Infinity)-(b.slot ?? Infinity));
            if (active===chat) renderChat();
        }
    }

    async function revisit(chat) {
        if (!chat.initialized || chat.collecting || chat.sending || chat.memoryOnly || !chat.release) return;
        chat.collecting = true;
        try { await collect(chat); }
        catch { chat.recoveryFailed = true; }
        finally {
            chat.collecting = false;
            if (chat.queue.length) void outbox.drain(chat);
        }
    }
    async function first(chat,job) {
        if (!db || !chat.release) return true;
        const head = await transaction('readonly',store=>store.index('contact').getKey([scope,chat.point.id]));
        // A failed local write has no key. Never make it wait on
        // its own successor if storage becomes writable again.
        return head == null || head===job.slot
            || (!job.slot && chat.queue.slice(1).some(later=>later.slot===head));
    }
    function leave(chat) {
        if (!chat || chat.queue.length || chat.recovering || chat.draftSaving) return;
        // A normally retired contact may still have a local draft. Do not
        // discard it or transfer it into the replacement editor. Access loss
        // follows the separate purge path in close().
        if (canWrite(chat.point) && chat.release && chat.savedDraft === chat.text && !chat.draftFailed) {
            for (const item of chat.files || []) URL.revokeObjectURL(item.url);
            chat.files = [];
            chat.reply = null;
            chat.text = '';
            chat.savedDraft = undefined;
            chat.importedShare = undefined;
            chat.draftRevision = 0;
        }
        chat.release?.();
        chat.release = null;
        chat.initialized = chat.authorized = false;
    }
    async function start(chat) {
        if (chat.initialized || chat.recovering || !canWrite(chat.point) || !eligible()) return;
        chat.recovering = true;
        chat.recoveryFailed = false;
        controls();
        try {
            await ready();
            if (blocked || !chat.authorized) return;
            if (!db) {
                chat.memoryOnly = true;
                chat.initialized = true;
                return;
            }
            await claim(chat);
            // A fresh history is required before displaying saved content.
            if (blocked || !chat.authorized || !chat.release || !canWrite(chat.point)) {
                chat.recoveryFailed = !chat.syncing;
                return;
            }
            // An unreadable, unsent draft must never block the ordered send queue.
            // Preserve it until the writer edits or withdraws this conversation.
            try {
                await readDraft(chat);
                chat.draftUnavailable = false;
            } catch {
                chat.draftUnavailable = true;
            }
            chat.recoveryFailed = false;
            await collect(chat);
            if (blocked || !canWrite(chat.point) || !chat.authorized) return;
            chat.initialized = true;
            chat.offlineWriter = null;
            if (chat.queue.length) void outbox.drain(chat);
        } catch {
            chat.recoveryFailed = true;
        } finally {
            chat.recovering = false;
            if (!chat.initialized || active !== chat) {
                const authorized = chat.authorized;
                leave(chat);
                // A history response may have arrived while opening the database.
                if (active === chat && authorized && !chat.initialized && !chat.recoveryFailed && !blocked) {
                    chat.authorized = true;
                    queueMicrotask(()=>start(chat));
                }
            }
            if (!blocked && active === chat) renderChat();
        }
    }
    function close(preserve) {
        withdrawn = !preserve;
        if (withdrawn) void purgeDrafts(true).catch(()=>{});
        for (const chat of chats.values()) chat.release?.();
        key = null;
        if (withdrawn && db) void sweep(true).catch(()=>{});
    }
    function badge(item,body) {
        if (!canWrite(item)) return;
        void ready().then(()=>{
            const count = chats.get(item.id)?.queue.length ?? counts.get(item.id);
            const former = body.querySelector('.savedHere'), text = t.savedHere+' · '+count;
            if (!count || blocked) former?.remove();
            else if (former) former.textContent = text;
            else if (body.isConnected) body.append(element('small',text,'savedHere'));
        }).catch(()=>{});
    }
    const pending = chat => eligible() && !chat.initialized;
    return {start,leave,reconcile,save,checkpoint,first,revisit,forget,close,badge,eligible,draft,pending};
})();
