// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const {createHash, randomBytes, randomUUID} = require('node:crypto');
const {readFileSync} = require('node:fs');
const {createServer} = require('node:http');
const path = require('node:path');
const {setTimeout: delay} = require('node:timers/promises');
const {chromium} = require(process.env.PW || 'playwright');

const view = randomUUID(), target = randomUUID(), image = randomUUID();
const key = randomBytes(32), chunk = 1048576;
const photo = Buffer.alloc(2*chunk+123,7);
const digest = createHash('sha256').update(photo).digest('hex');
const envelope = {type:'outbox',view,target};
const expired = randomUUID(), first = randomUUID(), second = randomUUID(), denied = randomUUID();

// Use the existing encrypted outbox format, without a document sender or an open connection.
async function seed(page,items) {
    await page.evaluate(async ({view,target,image,raw,size,items})=>{
        const key = await crypto.subtle.importKey('raw',new Uint8Array(raw),'AES-GCM',false,['encrypt']);
        const writer = crypto.randomUUID(), encoder = new TextEncoder();
        const rows = [];
        for (const {id,text,picture,expired} of items) {
            const expires_at = new Date(Date.now()+(expired ? -60000 : 900000)).toISOString().replace(/\.\d+Z$/,'Z');
            const until = Date.parse(expires_at);
            const seal = async (data,index)=>{
                const iv = crypto.getRandomValues(new Uint8Array(12));
                const additionalData = encoder.encode(JSON.stringify(['sohub.outbox.v1',view,target,id,until,index]));
                return {iv,data:await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData},key,data)};
            };
            const input = {target:{kind:'contact_point',id:target},content:{type:'text',version:1,text}};
            const intent = {request_id:id,expires_at,input};
            const files = picture ? [{id:image,type:'image/jpeg'}] : [];
            const parts = picture ? [await seal(new Uint8Array(size).fill(7),1)] : [];
            const body = await seal(encoder.encode(JSON.stringify({intent,files})),0);
            rows.push({view,target,id,until,writer,background:true,parts,body});
        }
        const db = await new Promise((resolve,reject)=>{
            const open = indexedDB.open('sohub-outbox',1);
            open.onupgradeneeded = ()=>{
                const store = open.result.createObjectStore('pending',{autoIncrement:true});
                store.createIndex('contact',['view','target']);
                store.createIndex('expiry',['view','target','until']);
            };
            open.onsuccess = ()=>resolve(open.result);
            open.onerror = ()=>reject(open.error);
        });
        await new Promise((resolve,reject)=>{
            const tx = db.transaction('pending','readwrite');
            tx.onabort = ()=>reject(tx.error);
            tx.oncomplete = resolve;
            for (const row of rows) tx.objectStore('pending').add(row);
        });
        db.close();
    },{view,target,image,raw:[...key],size:photo.length,items});
}

async function trigger(page) {
    // Mirror recovery.handoff. An active registration alone does not prove that
    // this page is controlled or that the transfer was accepted. Never post
    // from a polling predicate or let the page fallback hide a lost handoff.
    await page.waitForFunction(()=>navigator.serviceWorker.controller?.state==='activated',
        null,{timeout:10000});
    await page.evaluate(data=>new Promise((resolve,reject)=>{
        const {port1,port2}=new MessageChannel();
        const timer=setTimeout(()=>reject(new Error('Worker did not acknowledge the transfer')),1500);
        port1.onmessage=({data:reply})=>{
            clearTimeout(timer);
            port1.close();
            if (reply==='accepted') resolve();
            else reject(new Error('Unexpected transfer acknowledgement'));
        };
        navigator.serviceWorker.controller.postMessage(data,[port2]);
    }),envelope);
}

(async ()=>{
    const browser = await chromium.launch();
    const context = await browser.newContext();
    const writes = [], offsets = [], checks = [], errors = [];
    let closed = false, refused = false, receipt, release;
    const gate = new Promise(resolve=>{ release = resolve; });
    const server = createServer((request,response)=>{
        handle(request,response).catch(error=>{ errors.push(error); response.destroy(); });
    });
    async function handle(request,response) {
        const {pathname,searchParams} = new URL(request.url,'http://localhost');
        const headers = request.headers;
        const send = (status,body,type='application/json')=>{
            response.writeHead(status,{'Content-Type':type,'Cache-Control':'no-store'});
            response.end(type==='application/json' ? JSON.stringify(body) : body);
        };
        if (pathname==='/app/') return send(200,'<!doctype html><title>Outbox</title>','text/html');
        if (pathname==='/favicon.ico') return send(204);
        if (['/app/worker.js','/app/transfer.js'].includes(pathname)) {
            return send(200,readFileSync(path.join(__dirname,'../../web',path.basename(pathname))),'text/javascript');
        }
        assert.equal(headers['x-sohub-view'],view);
        if (pathname==='/app/outbox-key' && headers.cookie==='account=other') {
            refused = true;
            return send(403,{});
        }
        assert.equal(headers.cookie,'account=original');
        if (pathname==='/app/outbox-key') return send(200,key,'application/octet-stream');
        if (pathname==='/app/v1/messages.get.v1') {
            const id = searchParams.get('original_request_id');
            assert([first,second].includes(id),'No lookup of expired or denied entries');
            checks.push(id);
            if (id===first && receipt) return send(200,{result:receipt});
            return send(404,{error:{code:'not_found'}});
        }
        assert.equal(request.method,'POST');
        const parts = [];
        for await (const bytes of request) parts.push(bytes);
        const body = Buffer.concat(parts);
        if (pathname==='/app/images/'+image) {
            assert.equal(headers['x-sohub-target'],target);
            assert.equal(headers['x-sohub-digest'],digest);
            assert.equal(headers['x-sohub-size'],String(photo.length));
            const offset = Number(headers['x-sohub-offset']);
            assert.equal(offset,offsets.length ? 2*chunk : 0);
            assert(body.equals(photo.subarray(offset,offset+chunk)));
            offsets.push(offset);
            if (!offset) {
                // Two chunks already reached the server before the original interruption.
                await gate;
                return send(200,{offset:2*chunk});
            }
            assert(closed,'The worker must resume the upload after the document is gone');
            return send(200,{offset:photo.length});
        }
        assert.equal(pathname,'/app/v1/messages.send.v1');
        const {request_id,input,expires_at} = JSON.parse(body);
        assert.equal(request_id,[first,second][writes.length]);
        assert.equal(checks.at(-1),request_id);
        assert.deepEqual(input.target,{kind:'contact_point',id:target});
        const picture = request_id===first;
        assert.deepEqual(input.content,{type:'text',version:1,text:picture ? 'Picture' : 'Next',...(picture ? {images:[image]} : {})});
        assert.deepEqual(offsets,[0,2*chunk]);
        const result = {id:randomUUID(),original_request_id:request_id,contact_point_id:target,expires_at,
            created_at:new Date().toISOString(),content:input.content,deliveries:[{state:'recorded'}]};
        writes.push(request_id);
        if (picture) {
            assert.equal(context.pages().length,0);
            receipt = result;
            response.writeHead(200,{'Content-Type':'application/json','Content-Length':512});
            response.write('{"request_id":');
            await delay(50);
            return response.destroy(); // Committed, but the client never receives the receipt.
        }
        const {id,created_at,deliveries}=result;
        return send(200,{request_id,result:{id,created_at,deliveries,expires_at}});
    }
    async function until(description,done) {
        const end = Date.now()+10000;
        while (!await done()) {
            if (errors.length) throw errors[0];
            assert(Date.now()<end,description);
            await delay(50);
        }
    }
    try {
        await new Promise((resolve,reject)=>server.once('error',reject).listen(0,'127.0.0.1',resolve));
        const url = 'http://127.0.0.1:'+server.address().port+'/app/';
        const account = value=>context.addCookies([{name:'account',value,url,httpOnly:true}]);
        await account('original');
        const page = await context.newPage();
        await page.goto(url);
        await page.evaluate(async ()=>{ await navigator.serviceWorker.register('/app/worker.js'); });
        await seed(page,[{id:expired,text:'Expired',expired:true},{id:first,text:'Picture',picture:true},{id:second,text:'Next'}]);
        await trigger(page);
        await until('Worker did not probe the saved upload',()=>offsets.length);
        await page.close();
        closed = true;
        release();
        await until('No message committed with the page closed',()=>receipt);
        await delay(2000);
        const next = await context.newPage();
        await next.goto(url);
        await trigger(next);
        await until('The queue did not drain after receipt recovery',()=>next.evaluate(async ()=>{
            return new Promise((resolve,reject)=>{
                const open = indexedDB.open('sohub-outbox',1);
                open.onerror = ()=>reject(open.error);
                open.onsuccess = ()=>{
                    const count = open.result.transaction('pending').objectStore('pending').count();
                    count.onsuccess = ()=>resolve(count.result===0);
                    count.onerror = ()=>reject(count.error);
                    open.result.close();
                };
            });
        }));
        assert.deepEqual(writes,[first,second]);
        assert.deepEqual(checks,[first,first,second]);
        await account('other');
        await seed(next,[{id:denied,text:'Previous account'}]);
        await trigger(next);
        await until('The changed account must be refused a key',()=>refused);
    } finally {
        release();
        await browser.close();
        server.close();
    }
    assert.deepEqual(errors,[]);
    console.log('Background upload after page close, expiry, lost receipt, FIFO and changed account passed');
})().catch(error=>{console.error(error);process.exitCode=1;});
