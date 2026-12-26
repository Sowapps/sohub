// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

module.exports = async function automatic(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    const errors = [], writes = [], checks = [], uploads = [];
    const contact = {name:'Retry',id:crypto.randomUUID(),capabilities:['text.receive.v1','image.receive.v1']};
    // Keep the clock still until each boundary has been inspected. The outbox
    // and attachment fixtures also exercise the real timer and manual retry.
    await page.addInitScript(now=>{
        window.now = now;
        Date.now = ()=>window.now;
    },Date.now());
    page.on('pageerror',error=>errors.push(error.message));
    let unavailable = true, lookupDown = true, imageDown = true;
    await page.route(base+'/app/images/**',async route=>{
        const req = route.request();
        const body = req.postDataBuffer();
        uploads.push([req.url(),req.headers()['x-sohub-target'],req.headers()['x-sohub-digest'],body]);
        if (imageDown) return route.abort();
        return route.fulfill({json:{offset:body.length}});
    });
    await page.route(base+'/app/v1/**',async route=>{
        const req = route.request(), url = new URL(req.url());
        if (url.pathname.endsWith('messages.send.v1')) {
            const {request_id,input} = req.postDataJSON();
            const text = input.content.text;
            writes.push(req.postData());
            if (text==='Rejected') return route.fulfill({status:400,json:{error:{code:'invalid_input'}}});
            if (text==='Throttled') return route.fulfill({status:429,headers:{'Retry-After':'90'},body:''});
            if (text==='Temporary' && unavailable) return route.fulfill({status:503,body:'Unavailable'});
            if (text==='Conflict') return route.fulfill({status:409,json:{error:{code:'request_conflict'}}});
            if (text==='Expired') return route.abort();
            const result = {id:crypto.randomUUID(),contact_point_id:contact.id,content:input.content,deliveries:[{state:'recorded'}]};
            return route.fulfill({json:{request_id,result}});
        }
        if (url.pathname.endsWith('messages.get.v1')) {
            checks.push(url.searchParams.get('original_request_id'));
            if (lookupDown) return route.fulfill({status:503,body:''});
            return route.fulfill({status:404,json:{error:{code:'not_found'}}});
        }
        const items = url.pathname.endsWith('contacts.list.v1') ? [contact] : [];
        return route.fulfill({json:{result:{items}}});
    });
    const send = async text=>{
        await page.locator('#draft').fill(text);
        await page.locator('.primary').tap();
    };
    const ready = ()=>page.waitForFunction(()=>active?.initialized && !active.sending);
    const delayed = ()=>page.waitForFunction(()=>!active.sending && active.queue[0]?.state==='retryScheduled');
    const due = ()=>page.evaluate(()=>{
        window.now=active.queue[0].resumeAt;
        return outbox.drain(active);
    });
    const connection = online=>page.evaluate(online=>{
        Object.defineProperty(navigator,'onLine',{configurable:true,value:online});
        window.dispatchEvent(new Event(online?'online':'offline'));
    },online);
    const cancel = async (label=copy.cancel)=>{
        await page.locator('article.local').getByRole('button',{name:label,exact:true}).tap();
        await page.waitForFunction(()=>active.queue.length===0);
        const pending = await page.evaluate(()=>new Promise((resolve,reject)=>{
            const req = indexedDB.open('sohub-outbox',1);
            req.onsuccess = ()=>{
                const rows = req.result.transaction('pending').objectStore('pending').index('contact')
                    .count([scope,active.point.id]);
                rows.onsuccess = ()=>{resolve(rows.result);req.result.close()};
                rows.onerror = ()=>reject(rows.error);
            };
        }));
        assert.equal(pending,0,'A removed request must not be replayed after reload');
    };
    const attach = async ()=>{
        await page.evaluate(async ()=>{
            const data=new DataTransfer();
            data.items.add(new File([await (await fetch('/app/icon-192.png')).blob()],'img.png',{type:'image/png'}));
            document.querySelector('#draft').dispatchEvent(new ClipboardEvent('paste',{clipboardData:data}));
        });
        await page.locator('#imageRail img').waitFor();
    };
    try {
        await page.goto(base+'/app/');
        await page.getByText(contact.name,{exact:true}).click();
        await ready();
        await send('Temporary');
        await delayed();
        const first = JSON.parse(writes[0]);
        // A lost acknowledgement is shown as uncertain, not as a plain new send.
        assert((await page.locator('article.local small').first().innerText()).startsWith(copy.unknown+' · '+copy.checkAgain));
        await send('Next');
        for (const seconds of [1,2,5,10,30,60,60]) {
            await delayed();
            const wait = await page.evaluate(()=>active.queue[0].resumeAt-Date.now());
            assert(wait>=seconds*900 && wait<=seconds*1100, 'Backoff outside its jitter window');
            assert.equal(writes.length,1);
            assert.equal(await page.locator('article.local').count(),2);
            assert.equal(await page.locator('article.local').getByText(copy.cancel,{exact:true}).count(),0);
            await due();
        }
        assert.deepEqual(checks,Array(7).fill(first.request_id));
        assert.equal(writes.length,1);
        lookupDown = unavailable = false;
        await connection(false);
        await page.getByText(copy.retryOnline,{exact:true}).waitFor();
        await connection(true);
        await page.waitForFunction(()=>active.queue.length===0);
        assert.equal(writes[1],writes[0]);
        assert.equal(JSON.parse(writes[2]).input.content.text,'Next');
        assert.equal(writes.length,3);
        assert.deepEqual(checks,Array(8).fill(first.request_id));
        console.log('Retry backoff, unavailable lookup, immediate online replay and FIFO passed');

        await send('Rejected');
        await page.waitForFunction(()=>!active.sending && active.queue[0]?.stop==='invalid');
        await page.reload();
        await ready();
        await connection(false);
        await connection(true);
        await page.evaluate(()=>outbox.drain(active));
        assert.equal(writes.length,4);
        assert.equal(checks.length,8);
        // An interrupted local deletion must leave a visible barrier.
        await page.evaluate(()=>{
            const remove = IDBObjectStore.prototype.delete;
            IDBObjectStore.prototype.delete = function(...args) {
                if (this.name==='pending') {
                    IDBObjectStore.prototype.delete = remove;
                    this.transaction.abort();
                    return;
                }
                return remove.apply(this,args);
            };
        });
        await page.locator('article.local').getByRole('button',{name:copy.cancel,exact:true}).tap();
        await page.waitForFunction(()=>!active.sending && active.queue[0]?.stop==='heldSend');
        assert.equal(writes.length,4);
        await cancel();

        await send('Throttled');
        await delayed();
        assert.equal(await page.evaluate(()=>active.queue[0].serverAt-Date.now()),90000);
        await page.reload();
        await ready();
        await connection(false);
        await connection(true);
        await page.evaluate(()=>outbox.drain(active));
        assert.equal(await page.evaluate(()=>active.queue[0].resumeAt-Date.now()),90000);
        assert(await page.locator('article.local .retrySend').isDisabled());
        assert.equal(writes.length,5);
        assert.equal(checks.length,8);
        // Once the wait is over a fresh document checks for a receipt first.
        await due();
        await delayed();
        assert.equal(checks.length,9);
        assert.equal(writes.length,6);
        assert.equal(writes[5],writes[4]);
        await cancel();
        console.log('Definite refusal and 90-second Retry-After survived reload and reconnect');

        await attach();
        await send(copy.cameraShort);
        await delayed();
        assert.equal(writes.length,6);
        await send('Behind the photo');
        imageDown = false;
        await connection(false);
        await connection(true);
        await page.waitForFunction(()=>active.queue.length===0);
        assert.equal(uploads.length,2);
        assert.deepEqual(uploads[0],uploads[1]);
        assert.equal(writes.length,8);
        const photo = JSON.parse(writes[6]).input;
        assert.equal(photo.content.images[0],uploads[0][0].split('/').pop());
        assert.equal(JSON.parse(writes[7]).input.content.text,'Behind the photo');

        await send('Expired');
        await delayed();
        await page.evaluate(()=>{
            window.now=Date.parse(active.queue[0].intent.expires_at);
            return outbox.drain(active);
        });
        await connection(false);
        await connection(true);
        assert.equal(writes.length,9);
        assert.equal(checks.length,9);
        assert.equal(await page.locator('article.local .retrySend').count(),0);
        await cancel(copy.removeSaved);
        await send('Conflict');
        await page.waitForFunction(()=>!active.sending && active.queue[0]?.stop==='uncertain');
        await connection(false);
        await connection(true);
        assert.equal(await page.locator('article.local .retrySend').count(),0);
        assert.equal(writes.length,10);
        await cancel(copy.removeSaved);

        imageDown = true;
        await attach();
        await send('Revoked image capability');
        await delayed();
        assert.equal(uploads.length,3);
        imageDown = false;
        await page.evaluate(()=>{active.point.capabilities=['text.receive.v1']});
        await due();
        assert.equal(await page.evaluate(()=>active.queue[0].stop),'missing');
        assert.equal(uploads.length,3);
        assert.equal(writes.length,10);
        await cancel();
        assert.deepEqual(errors,[]);
        console.log('Image bytes and ordering on reconnect, manual cancellation, conflict, capability loss and expiry passed');
    } finally { await page.close({runBeforeUnload:false}); }
};
