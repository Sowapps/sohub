// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

module.exports = async function recoveryTest(context,base) {
    // A user can leave between deferred scripts. No outbox handler should
    // reference globals before the application has initialized them.
    const partial=await context.newPage();
    const startup=[];
    partial.on('pageerror',error=>startup.push(error.message));
    await partial.addScriptTag({path:__dirname+'/../../web/outbox.js'});
    await partial.evaluate(()=>{
        for (const name of ['online','offline','beforeunload']) window.dispatchEvent(new Event(name));
    });
    await partial.close();
    assert.deepEqual(startup,[]);
    const contact = {name:'Recovery',id:crypto.randomUUID(),capabilities:['text.receive.v1','image.receive.v1']};
    const errors=[], writes=[], uploads=[], receipts=new Map();
    let stall=true, denied=false, release, gate;
    const hold=new Promise(resolve=>{release=resolve});
    const open=async (offset=0,view=null)=>{
        const page=await context.newPage();
        const other=crypto.randomUUID();
        if (offset) await page.addInitScript(offset=>{
            const now=Date.now;
            Date.now=()=>now()+offset;
        },offset);
        page.setDefaultTimeout(20000);
        page.on('pageerror',err=>{errors.push(err.message);console.error(err.message)});
        await page.route(base+'/app/images/**',async route=>{
            const size=route.request().postDataBuffer().length;
            uploads.push([route.request().url(),route.request().headers()['x-sohub-digest'],size]);
            if (stall) return hold;
            if (gate) await gate;
            return route.fulfill({json:{offset:size}});
        });
        await page.route(base+'/app/v1/**',async route=>{
            const url=new URL(route.request().url());
            if (url.pathname.endsWith('messages.send.v1')) {
                const {request_id,input}=route.request().postDataJSON();
                if (['Remove me','Still here'].includes(input.content.text)) {
                    return route.fulfill({status:429,headers:{'Retry-After':'10'},json:{error:{code:'rate_limited'}}});
                }
                writes.push(input.content.text);
                const result={id:crypto.randomUUID(),original_request_id:request_id,contact_point_id:contact.id,
                    direction:'outgoing',created_at:new Date().toISOString(),content:input.content,deliveries:[{state:'recorded'}]};
                receipts.set(request_id,result);
                if (input.content.text==='Accepted') return hold;
                return route.fulfill({json:{request_id,result}});
            }
            if (url.pathname.endsWith('messages.get.v1')) {
                const result=receipts.get(url.searchParams.get('original_request_id'));
                if (!result) return route.fulfill({status:404,json:{error:{code:'not_found'}}});
                return route.fulfill({json:{result}});
            }
            if (denied && url.pathname.endsWith('messages.list.v1')) return route.fulfill({status:403});
            if (view && url.pathname.endsWith('contacts.list.v1')) {
                const target=url.searchParams.get('contact_point_id');
                const items=target===contact.id ? [contact] : [{...contact,id:other}];
                return route.fulfill({json:{result:{items}}});
            }
            return route.fulfill({json:{result:{items:url.pathname.endsWith('contacts.list.v1')?[contact]:[]}}});
        });
        if (view) {
            await page.goto(base+'/app/#'+new URLSearchParams({view,contact:contact.id}));
            await page.waitForFunction(id=>active?.point.id===id,contact.id);
        } else {
            await page.goto(base+'/app/');
            await page.getByText(contact.name,{exact:true}).click();
        }
        return page;
    };
    const storage=page=>page.evaluate(()=>new Promise((resolve,reject)=>{
        const req=indexedDB.open('sohub-outbox',1);
        req.onsuccess=()=>{
            const rows=req.result.transaction('pending').objectStore('pending').getAll();
            rows.onsuccess=()=>{resolve(rows.result.map(row=>[JSON.stringify(row),row.parts.length,row.body.data.byteLength]));req.result.close()};
            rows.onerror=()=>reject(rows.error);
        };
    }));
    const submit=async(page,text,image=false)=>{
        await page.locator('#draft').fill(text);
        if (image) {
            await page.evaluate(async ()=>{
                const data=new DataTransfer();
                data.items.add(new File([await (await fetch('/app/icon-192.png')).blob()],'img.png',{type:'image/png'}));
                document.querySelector('#draft').dispatchEvent(new ClipboardEvent('paste',{clipboardData:data}));
            });
            await page.locator('#imageRail img').waitFor();
        }
        await page.locator('.primary').tap();
        await page.waitForFunction(()=>active.queue.every(job=>job.slot));
    };
    try {
        let page=await open();
        await submit(page,'Private image',true);
        await submit(page,'Private second');
        await submit(page,'Private third');
        const rows=await storage(page);
        assert.equal(rows.length,3);
        assert(rows.every(([json,,len])=>!json.includes('Private') && len>100));
        assert.deepEqual(rows.map(row=>row[1]),[1,0,0]);
        const second=await open(0,await page.evaluate(()=>scope));
        await second.waitForFunction(()=>active.initialized);
        assert(await second.locator('#draft').isEditable());
        assert.equal(await second.locator('article.local').count(),0);
        await page.locator('#draft').fill('Window A');
        await second.locator('#draft').fill('Window B');
        await page.waitForFunction(()=>active.savedDraft==='Window A');
        await second.waitForFunction(()=>active.savedDraft==='Window B');
        await second.evaluate(()=>syncHistory(false,true));
        assert.equal(await page.locator('#draft').inputValue(),'Window A');
        assert.equal(await second.locator('#draft').inputValue(),'Window B');
        await submit(second,'New window');
        await second.waitForFunction(()=>active.queue[0]?.state==='waitingWindow');
        await second.locator('#draft').fill('Still my own draft');
        assert.deepEqual(writes,[]);
        await page.close();
        stall=false;
        let resume;
        gate=new Promise(resolve=>{resume=resolve});
        page=second;
        await page.evaluate(()=>syncHistory(false,true));
        await page.waitForFunction(()=>active.queue.length===4 && active.queue[0].state==='uploading');
        assert.equal(await page.locator('.resumeSending').count(),0);
        assert(await page.locator('#draft').isEditable());
        assert.equal(await page.locator('article.local').count(),4);
        assert.equal(await page.locator('#draft').inputValue(),'Still my own draft');
        assert.equal(await page.locator('article.local img').count(),1);
        await page.waitForFunction(()=>active.sending);
        assert.deepEqual(writes,[]);
        resume();
        gate=null;
        await page.waitForFunction(()=>!active.queue.length);
        assert.equal(uploads.length,2);
        assert.deepEqual(uploads[0],uploads[1]);
        assert.deepEqual(writes,['Private image','Private second','Private third','New window']);
        assert.deepEqual(await storage(page),[]);
        console.log('Concurrent drafts, stalled upload, owner exit and ordered recovery passed');
        gate=new Promise(resolve=>{resume=resolve});
        const peer=await open();
        await submit(page,'Live photo',true);
        await submit(peer,'Live text');
        await peer.waitForFunction(()=>active.queue[0]?.state==='waitingWindow');
        assert.equal(writes.length,4);
        resume();
        gate=null;
        for (const live of [page,peer]) await live.waitForFunction(()=>!active.queue.length);
        assert.deepEqual(writes.slice(-2),['Live photo','Live text']);
        await peer.close();
        console.log('Two live editors dispatched in order without a takeover');
        const sent=page.waitForRequest('**/messages.send.v1');
        await submit(page,'Accepted');
        await sent;
        await submit(page,'Remove me');
        await page.close();
        page=await open();
        await page.locator('article.local .retrySend:disabled').waitFor();
        assert.equal(await page.locator('article.local').count(),1);
        await page.locator('article.local').getByRole('button',{name:copy.cancel,exact:true}).tap();
        assert.deepEqual(await storage(page),[]);
        assert.equal(writes.length,7);
        stall=true;
        await submit(page,'Damaged',true);
        await submit(page,'Still here');
        await page.evaluate(()=>new Promise(resolve=>{
            const req=indexedDB.open('sohub-outbox',1);
            req.onsuccess=()=>{
                const tx=req.result.transaction('pending','readwrite');
                const cursor=tx.objectStore('pending').openCursor();
                cursor.onsuccess=()=>{
                    const row=cursor.result,record=row.value;
                    new Uint8Array(record.body.data)[0]^=1;
                    row.update(record);
                };
                tx.oncomplete=()=>{req.result.close();resolve()};
            };
        }));
        await page.close();
        page=await open();
        await page.getByText(/Envoi local illisible/).waitFor();
        await page.getByRole('button',{name:copy.removeSaved,exact:true}).tap();
        await page.locator('article.local .retrySend:disabled').waitFor();
        await page.getByText('Still here').waitFor();
        assert.equal(writes.length,7);
        await page.locator('article.local').getByRole('button',{name:copy.cancel,exact:true}).tap();
        await page.evaluate(()=>{
            const add=IDBObjectStore.prototype.add;
            IDBObjectStore.prototype.add=function(...args){
                IDBObjectStore.prototype.add=add;
                throw new DOMException('Full','QuotaExceededError');
            };
        });
        await page.locator('#draft').fill('Volatile');
        await page.evaluate(async ()=>{
            const data=new DataTransfer();
            data.items.add(new File([await (await fetch('/app/icon-192.png')).blob()],'img.png',{type:'image/png'}));
            document.querySelector('#draft').dispatchEvent(new ClipboardEvent('paste',{clipboardData:data}));
        });
        await page.locator('#imageRail img').waitFor();
        await page.locator('.primary').tap();
        await page.locator('article.local').getByText(/Stockage local/).waitFor();
        await page.close();
        page=await open();
        await submit(page,'Expired image',true);
        await page.close();
        page=await open(16*60000);
        await page.waitForFunction(()=>active.initialized);
        assert.equal(await page.locator('article.local').count(),0);
        assert.deepEqual(await storage(page),[]);
        await page.close();
        page=await open();
        await submit(page,'Secret',true);
        await page.close();
        denied=true;
        page=await open();
        await page.locator('.end').waitFor();
        assert(!await page.locator('body').innerText().then(s=>s.includes('Secret')));
        assert.deepEqual(await storage(page),[]);
        assert.deepEqual(errors,[]);
        await page.close();
        console.log('Sealed queue, same bytes and order, concurrent writers, automatic resume, lost receipt, discard and denial passed.');
    } finally { release(); }
};
