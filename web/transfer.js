// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// The page and service worker share one stored intent, one transfer and one receipt check.
const transmission = (() => {
    const encoder = new TextEncoder();
    const label = (record,index) => encoder.encode(JSON.stringify([
        'sohub.outbox.v1',record.view,record.target,record.id,record.until,index
    ]));
    async function seal(record,bytes,index,key) {
        const iv = crypto.getRandomValues(new Uint8Array(12));
        const data = await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData:label(record,index)},key,bytes);
        return {iv,data};
    }
    // Older workers accept only boolean true. They must leave document slots
    // in place, even on a background sync initiated by an unrelated message.
    const documentTransfer = 'outbox-documents-v1';
    const delegated = record => record.background===true || record.background===documentTransfer;

    async function restore(record,slot,key) {
        const unseal = ({iv,data},index) => crypto.subtle.decrypt({
            name:'AES-GCM',iv,additionalData:label(record,index)
        },key,data);
        const {intent,files,retry} = JSON.parse(new TextDecoder().decode(await unseal(record.body,0)));
        if (record.id !== intent.request_id || Date.parse(intent.expires_at) !== record.until
            || (intent.input.target && intent.input.target.id !== record.target)
            || files.length !== record.parts.length) throw new Error('invalid');
        for (const [i,file] of files.entries()) {
            const bytes = await unseal(record.parts[i],i+1);
            file.file = new Blob([bytes],{type:file.type});
            file.document = intent.input.content.documents?.find(doc=>doc.id===file.id);
            file.ready = Promise.resolve(file.file);
        }
        return {slot,background:delegated(record),intent,files,target:record.target,state:'localQueued',...retry};
    }
    const digest = async file => Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', await file.arrayBuffer())),
        byte => byte.toString(16).padStart(2, '0')).join('');

    // Older encrypted records only contain image IDs in the parts table.
    function bindFiles(content,files) {
        const images = files.filter(item=>!item.document).map(item=>item.id);
        const documents = files.filter(item=>item.document).map(item=>item.document);
        if (images.length) content.images = images;
        else delete content.images;
        if (documents.length) content.documents = documents;
        else delete content.documents;
    }

    async function upload(job,guard,exchange) {
        for (const item of job.files) {
            if (item.uploaded) continue;
            const id = item.id;
            const file = await item.ready;
            guard();
            item.hash ??= await digest(file);
            const metadata = item.document ? {
                'X-SoHub-Document':'1','X-SoHub-Media':'application/octet-stream',
                'X-SoHub-Name':encodeURIComponent(item.document.name)
            } : {};
            // Probe a committed prefix on retry, including when a reservation has expired.
            let offset = 0;
            while (offset < file.size) {
                guard();
                const response = await exchange(id, {method:'POST', headers:{...metadata,
                    'Content-Type':'application/octet-stream','X-SoHub-Target':job.target,
                    'X-SoHub-Digest':item.hash,'X-SoHub-Size':String(file.size),'X-SoHub-Offset':String(offset),
                },body:file.slice(offset,offset+1048576)},'',!!item.document);
                const next = (await response.json()).offset;
                if (!Number.isInteger(next) || next <= offset || next > file.size) throw new Error();
                offset = next;
            }
            item.uploaded = true;
        }
    }

    function sameDocuments(expected=[],actual=[]) {
        return expected.length===actual.length && expected.every(({id,name,size},i)=>
            actual[i].id===id && actual[i].name===name && actual[i].size===size);
    }

    function verify(job,result) {
        const {input} = job.intent;
        if (!result?.id || !result.deliveries?.[0] || (job.uncertain && !result.content)) throw new Error('unavailable');
        if (result.in_reply_to !== input.in_reply_to
            || (result.expires_at && result.expires_at !== job.intent.expires_at)
            || (result.contact_point_id && result.contact_point_id !== job.target)
            || (result.original_request_id && result.original_request_id !== job.intent.request_id)
            || (result.content && (result.content.text !== input.content.text
                || result.content.timing !== input.content.timing
                || result.content.dictation !== input.content.dictation
                || !sameDocuments(input.content.documents,result.content.documents)
                || JSON.stringify(result.content.images || []) !== JSON.stringify(input.content.images || [])))) {
            throw new Error('request_conflict');
        }
    }
    function lock(view,target,work) {
        return navigator.locks.request('sohub.send/'+view+'/'+target,work);
    }
    // Background work owns the stored submission, never the draft writer lease.
    // A worker can be terminated after any await. The next one must reconcile first.
    const tag = 'sohub.outbox.v1';
    const valid = value => typeof value === 'string' && /^[a-f0-9-]{36}$/.test(value);
    function database() {
        return new Promise((resolve,reject)=>{
            const open = indexedDB.open('sohub-outbox',1);
            // Only a signed-in page initializes the store.
            open.onupgradeneeded = () => open.transaction.abort();
            open.onsuccess = () => resolve(open.result);
            open.onerror = () => reject(open.error);
        });
    }
    function transaction(db,mode,action) {
        return new Promise((resolve,reject)=>{
            const tx = db.transaction('pending',mode);
            tx.onabort = () => reject(tx.error);
            let result;
            tx.oncomplete = () => resolve(result);
            action(tx.objectStore('pending'), value=>{result=value;});
        });
    }
    function first(db,view,target) {
        return transaction(db,'readonly',(store,done)=>{
            const cursor = store.index('contact').openCursor([view,target]);
            cursor.onsuccess = () => {
                const row = cursor.result;
                if (row && delegated(row.value)) done({slot:row.primaryKey, record:row.value});
            };
        });
    }
    function replace(db,entry,body) {
        return transaction(db,'readwrite',(store,done)=>{
            const current = store.get(entry.slot);
            current.onsuccess = () => {
                const record = current.result;
                if (!record || record.id!==entry.record.id || record.view!==entry.record.view
                    || record.target!==entry.record.target || !record.background) return;
                if (body) store.put({...record,body},entry.slot);
                else store.delete(entry.slot);
                done(true);
            };
        });
    }
    async function exchange(view,path,options={}) {
        const response = await fetch('/app/'+path,{
            ...options, headers:{'X-SoHub-View':view,...options.headers},
            cache:'no-store', credentials:'same-origin', redirect:'error', signal:AbortSignal.timeout(20000)
        });
        if (!response.ok) {
            const after = response.headers.get('Retry-After')?.trim() || '';
            const deadline = /^\d+$/.test(after) ? Date.now()+Number(after)*1000 : Date.parse(after);
            const payload = await response.json().catch(()=>null);
            throw Object.assign(new Error(payload?.error?.code || 'unavailable'),{
                status:response.status, resumeAt:Number.isSafeInteger(deadline) ? deadline : 0
            });
        }
        return response;
    }
    async function send(db,entry,job) {
        const {record:{view,target,until,id}} = entry;
        const {intent,files} = job;
        bindFiles(intent.input.content,files);
        const guard = () => {
            if (until<=Date.now()) throw new Error('expired');
        };
        async function authorized() {
            if ((await first(db,view,target))?.slot!==entry.slot) throw new Error('withdrawn');
            guard();
        }
        const part = async (id,options,suffix,opaque)=>{
            if (!valid(id)) throw new Error('invalid_input');
            await authorized();
            return exchange(view,(opaque ? 'form-files/' : 'images/')+id+suffix,options);
        };
        const lookup = 'v1/messages.get.v1?original_request_id='+id;
        let result;
        try {
            result = (await (await exchange(view,lookup)).json()).result;
            job.uncertain = true;
        } catch (error) {
            if (error.status!==404 || error.message!=='not_found') throw error;
            await upload(job,guard,part);
            await authorized();
            job.uncertain = true;
            const answer = await (await exchange(view,'v1/messages.send.v1',{
                method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(intent)
            })).json();
            if (answer.request_id!==id) throw new Error('unavailable');
            // The matching send receipt is compact. Only recovery by lookup
            // returns the original content to compare.
            job.uncertain = false;
            result = answer.result;
        }
        verify(job,result);
        await replace(db,entry);
    }
    async function work(db,view,target) {
        let key;
        for (let count=0;count<32;++count) {
            const entry = await first(db,view,target);
            if (!entry) return;
            const record = entry.record;
            if (record.until<=Date.now()) {
                await replace(db,entry);
                continue;
            }
            if (!valid(record.id)) return;
            // A page can commit photos while offline. Keep the wakeup pending
            // without attempting a key fetch or consuming a retry.
            if (navigator.onLine === false) throw new Error('offline');
            if (!key) {
                const response = await exchange(view,'outbox-key');
                key = await crypto.subtle.importKey('raw',await response.arrayBuffer(),'AES-GCM',false,['decrypt','encrypt']);
            }
            const job = await restore(record,entry.slot,key);
            if (job.stop) return;
            if (job.resumeAt>Date.now()) throw new Error('delayed');
            try { await send(db,entry,job); }
            catch (error) {
                if (error.message==='withdrawn') return;
                const attempt = Math.min(6,(job.attempt || 0)+1);
                const serverAt = error.resumeAt || 0;
                const resumeAt = Math.max(serverAt, Date.now()+[1,2,5,10,30,60][attempt-1]*1000);
                const permanent = error.status>=400 && error.status<500 && ![408,425,429].includes(error.status);
                if (permanent && error.message!=='request_conflict') job.uncertain = false;
                const stop = error.message==='request_conflict' ? 'uncertain'
                    : permanent ? ([401,403,404].includes(error.status) ? 'missing' : 'invalid') : null;
                const files = job.files.map(({id,type})=>({id,type}));
                const body = await seal(record,encoder.encode(JSON.stringify({
                    intent:job.intent, files, retry:{attempt,serverAt,resumeAt,stop,uncertain:Boolean(job.uncertain)}
                })),0,key);
                await replace(db,entry,body);
                if (stop) return;
                throw error;
            }
        }
        throw new Error('remaining');
    }
    async function run(view,target) {
        if (!valid(view) || !valid(target)) return;
        return lock(view,target,async()=>{
            const db = await database();
            try { await work(db,view,target); }
            finally { db.close(); }
        });
    }
    async function resume() {
        const db = await database();
        const threads = new Map();
        try {
            await transaction(db,'readonly',store=>{
                const cursor = store.index('contact').openKeyCursor(null,'nextunique');
                cursor.onsuccess = () => {
                    const row = cursor.result;
                    if (!row) return;
                    threads.set(row.key.join('/'),row.key);
                    row.continue();
                };
            });
        } finally { db.close(); }
        let retry = false;
        for (const [view,target] of threads.values()) {
            try { await run(view,target); }
            catch (error) { if (![401,403].includes(error.status)) retry = true; }
        }
        if (retry) throw new Error('pending');
    }
    return {seal,restore,digest,bindFiles,upload,verify,lock,run,resume,tag,documentTransfer};
})();
