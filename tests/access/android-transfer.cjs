// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const {devices} = require(process.env.PW);
const copy = require('../../web/locales/fr.json');

// Exercise Chrome's editing events. Only a physical keyboard can confirm
// whether a particular Android version offers a clipboard thumbnail.
async function androidKeyboard(page,draft) {
    assert.equal(await draft.getAttribute('contenteditable'),'true');
    const state = () => draft.evaluate(field=>{
        if (document.activeElement!==field) throw Error('Android keyboard lost focus');
        return [field.value,active.text,field.selectionStart,field.selectionEnd];
    });
    await draft.evaluate(field=>{
        field.blur();
        field.value='Prê';
        field.dispatchEvent(new Event('input',{bubbles:true}));
        field.focus();
    });
    await page.keyboard.type('t');
    await draft.press('Enter');
    const ime = await page.context().newCDPSession(page);
    await ime.send('Input.imeSetComposition',{text:'té',selectionStart:2,selectionEnd:2});
    await ime.send('Input.insertText',{text:'tête'});
    await ime.detach();
    assert.deepEqual(await state(),['Prêt\ntête','Prêt\ntête',9,9]);
    await draft.evaluate(field=>{
        field.setSelectionRange(5,9);
        const data = new DataTransfer();
        data.setData('text/html','<b>HTML</b>');
        data.setData('text/plain','A\r\nB');
        field.dispatchEvent(new ClipboardEvent('paste',{clipboardData:data,cancelable:true}));
    });
    assert.deepEqual(await state(),['Prêt\nA\nB','Prêt\nA\nB',8,8]);
    assert.equal(await draft.locator('b').count(),0);

    await draft.fill('Photo');
    const paste = valid => draft.evaluate(async (field,valid)=>{
        field.setSelectionRange(1,4);
        const data = new DataTransfer();
        data.setData('text/plain','Do not replace the caption');
        const content = valid ? await (await fetch('/app/icon-192.png')).blob() : 'Invalid';
        data.items.add(new File([content],'img.png',{type:'image/png'}));
        return field.dispatchEvent(new InputEvent('beforeinput',{
            inputType:'insertFromPaste',dataTransfer:data,cancelable:true,bubbles:true
        }));
    },valid);
    assert.equal(await paste(false),false);
    await page.waitForFunction(message=>active.notice===message && !active.selecting,copy.imageLimit);
    assert.equal(await page.locator('#imageRail img').count(),0);
    assert.deepEqual(await state(),['Photo','Photo',1,4]);
    assert.equal(await paste(true),false);
    await page.locator('#imageRail img').waitFor();
    assert.deepEqual(await state(),['Photo','Photo',1,4]);
    await page.getByRole('button',{name:copy.removeImage+' 1',exact:true}).tap();
    await page.locator('#imageRail img').waitFor({state:'detached'});

    // Use the headless browser's own clipboard and real paste dispatch.
    await page.context().grantPermissions(['clipboard-write']);
    try {
        await draft.focus();
        await draft.evaluate(async field=>{
            field.setSelectionRange(1,4);
            const png = await new Promise(resolve=>document.createElement('canvas').toBlob(resolve));
            await navigator.clipboard.write([new ClipboardItem({'image/png':png})]);
        });
        await page.keyboard.press('Control+v');
        await page.locator('#imageRail img').waitFor();
        assert.deepEqual(await state(),['Photo','Photo',1,4]);
        await page.getByRole('button',{name:copy.removeImage+' 1',exact:true}).tap();
        await page.locator('#imageRail img').waitFor({state:'detached'});
    } finally { await page.context().clearPermissions(); }

    // Chrome can insert a local image without a preceding paste event.
    await draft.focus();
    await draft.evaluate(field=>{
        field.setSelectionRange(1,4);
        document.execCommand('insertImage',false,document.createElement('canvas').toDataURL());
    });
    await page.locator('#imageRail img').waitFor();
    assert.equal(await draft.locator('img').count(),0);
    assert.deepEqual(await state(),['Photo','Photo',1,4]);
}

module.exports = async function androidTransfer(parent,base) {
    // Keep the worker's requests on the page routes. background.cjs exercises the
    // real worker lifecycle against an HTTP fixture after its client disappears.
    const context = await parent.browser().newContext({
        ...devices['Pixel 7'],locale:'fr-FR',serviceWorkers:'block',
        extraHTTPHeaders:{'X-Fixture-Key':process.env.SOHUB_FIXTURE_KEY,Authorization:'Bearer test-web-phone'}
    });
    const contact = {name:'Android',id:crypto.randomUUID(),capabilities:['text.receive.v1','image.receive.v1']};
    const errors = [], writes = [], images = [], checks = [], receipts = new Map();
    let finishImage, finishFirst;
    const imageGate = new Promise(resolve=>{finishImage=resolve;});
    const firstGate = new Promise(resolve=>{finishFirst=resolve;});
    try {
        const page = await context.newPage();
        page.setDefaultTimeout(15000);
        page.on('pageerror',error=>errors.push(error.message));
        await context.route(base+'/app/images/**',async route=>{
            const request = route.request();
            if (request.method()!=='POST') return route.fulfill({status:404});
            images.push(new URL(request.url()).pathname.split('/').pop());
            await imageGate;
            return route.fulfill({json:{offset:request.postDataBuffer().length}});
        });
        await context.route(base+'/app/v1/**',async route=>{
            const request = route.request(), url = new URL(request.url());
            if (url.pathname.endsWith('messages.send.v1')) {
                const {request_id,input,expires_at} = request.postDataJSON();
                writes.push(input.content.text);
                if (input.content.text==='Volatile') await firstGate;
                const result = {id:crypto.randomUUID(),original_request_id:request_id,contact_point_id:contact.id,
                    direction:'outgoing',created_at:new Date().toISOString(),expires_at,content:input.content,deliveries:[{state:'recorded'}]};
                receipts.set(request_id,result);
                // The write returns a receipt only. The authorized GET includes the body.
                const {id,created_at,deliveries}=result;
                return route.fulfill({json:{request_id,result:{id,created_at,deliveries,expires_at}}});
            }
            if (url.pathname.endsWith('messages.get.v1')) {
                const id = url.searchParams.get('original_request_id');
                checks.push(id);
                const result = receipts.get(id);
                if (!result) return route.fulfill({status:404,json:{error:{code:'not_found'}}});
                return route.fulfill({json:{result}});
            }
            const items = url.pathname.endsWith('contacts.list.v1') ? [contact]
                : url.pathname.endsWith('messages.list.v1') ? [...receipts.values()].reverse() : [];
            return route.fulfill({json:{result:{items}}});
        });
        await page.goto(base+'/app/');
        await page.getByText(contact.name,{exact:true}).click();
        await page.waitForFunction(()=>active?.initialized);
        await page.evaluate(()=>{
            const committed = [];
            window.handoffs = [];
            const add = IDBObjectStore.prototype.add;
            IDBObjectStore.prototype.add = function(record,...args) {
                const request = add.call(this,record,...args);
                if (this.name==='pending' && this.transaction.db.name==='sohub-outbox') {
                    if (window.failNextInsert) {
                        window.failNextInsert = false;
                        this.transaction.abort();
                    } else {
                        this.transaction.addEventListener('complete',()=>{
                            committed.push({id:record.id,background:record.background,parts:record.parts.length});
                        },{capture:true});
                    }
                }
                return request;
            };
            const controller = {
                postMessage(message,ports) {
                    const {data,port} = structuredClone({data:message,port:ports[0]},{transfer:ports});
                    window.handoffs.push({data,committed:[...committed]});
                    port.postMessage('accepted');
                    transmission.run(data.view,data.target).catch(error=>{
                        if (error.message!=='offline') throw error;
                    }).finally(()=>port.postMessage('finished'));
                }
            };
            Object.defineProperty(navigator.serviceWorker,'controller',{value:controller});
        });

        const draft = page.locator('#draft'), send = page.locator('.primary');
        await androidKeyboard(page,draft);
        const uploading = page.waitForRequest(request=>request.method()==='POST' && request.url().startsWith(base+'/app/images/'));
        await send.tap();
        await uploading;
        await page.locator('article.local').getByText(copy.backgroundSend,{exact:true}).waitFor();
        const {id,view,handoffs} = await page.evaluate(()=>({
            id:active.queue[0].intent.request_id,view:scope,handoffs:window.handoffs
        }));
        assert.deepEqual(handoffs,[{data:{type:'outbox',view,target:contact.id},committed:[{id,background:true,parts:1}]}]);
        assert.deepEqual(writes,[]);
        finishImage();
        await page.waitForFunction(()=>!active.queue.length);
        assert.deepEqual(writes,['Photo']);
        assert.equal(images.length,1);
        assert.deepEqual(receipts.get(id).content.images,images);
        assert.deepEqual(checks,[id,id]);

        // Withdrawal during asynchronous preparation must not create a ghost slot.
        const cancelled=await page.evaluate(async ()=>{
            const chat=active;
            const intent={request_id:crypto.randomUUID(),expires_at:new Date(Date.now()+60000).toISOString(),
                input:{content:{type:'text',version:1,text:'Cancelled'}}};
            let release, start;
            const ready=new Promise(resolve=>{release=resolve;});
            const preparing=new Promise(resolve=>{start=resolve;});
            const job={intent,target:chat.point.id,files:[{id:crypto.randomUUID(),get ready(){start();return ready;}}]};
            chat.queue.push(job);
            const saved=recovery.save(chat,job);
            await preparing;
            chat.queue.splice(chat.queue.indexOf(job),1);
            release(new Blob(['removed'],{type:'image/png'}));
            await saved;
            return Boolean(job.slot || job.transfer);
        });
        assert.equal(cancelled,false);
        assert.equal(await page.evaluate(()=>window.handoffs.length),1);

        // A failed insertion leaves the first send in RAM. Even an independent
        // background wake must not send its durable successor out of order.
        await page.evaluate(()=>{window.failNextInsert=true;});
        await draft.fill('Volatile');
        const sending = page.waitForRequest('**/messages.send.v1');
        await send.tap();
        await sending;
        await page.locator('article.local').getByText(copy.memoryOnly,{exact:true}).waitFor();
        await draft.fill('Following');
        await send.tap();
        await page.waitForFunction(()=>active.queue.length===2 && !active.queue[1].saving);
        await page.evaluate(()=>transmission.resume());
        assert.deepEqual(writes,['Photo','Volatile']);
        finishFirst();
        await page.waitForFunction(()=>!active.queue.length);
        assert.deepEqual(writes,['Photo','Volatile','Following']);
        assert.equal(receipts.size,3);

        // Start disconnected, including selection. Text alone and an unavailable
        // local store must still leave the draft intact.
        await page.evaluate(async ()=>{
            window.sample = await (await fetch('/app/icon-192.png')).blob();
        });
        await context.setOffline(true);
        await page.waitForFunction(()=>!navigator.onLine);
        await draft.fill('Offline caption');
        assert(await send.isDisabled());
        const paste = count=>page.evaluate(count=>{
            const data = new DataTransfer();
            for (let i=0;i<count;++i) data.items.add(new File([window.sample],i+'.png',{type:'image/png'}));
            document.querySelector('#draft').dispatchEvent(new ClipboardEvent('paste',{clipboardData:data}));
        },count);
        await paste(2);
        await page.waitForFunction(()=>active.files?.length===2 && !active.selecting);
        await page.evaluate(()=>{active.memoryOnly=true;controls();});
        assert(await send.isDisabled());
        await page.evaluate(()=>{active.memoryOnly=false;controls();});
        const queued = copy.localQueued+' · '+copy.offlineMessage;
        const pending = page.locator('article.local');
        // A storage failure after tapping Send requires keeping the page open.
        // Never report a durable local queue or hand it to the worker.
        const beforeFailure = await page.evaluate(()=>{window.failNextInsert=true;return window.handoffs.length;});
        await send.tap();
        await pending.getByText(copy.memoryOnly,{exact:true}).waitFor();
        assert.equal(await pending.getByText(queued,{exact:true}).count(),0);
        assert.equal(await page.evaluate(()=>window.handoffs.length),beforeFailure);
        assert.equal(writes.length,3);
        assert.equal(images.length,1);
        await context.setOffline(false);
        await page.waitForFunction(()=>navigator.onLine && !active.queue.length);
        assert.deepEqual(writes.slice(3),['Offline caption']);
        assert.equal(images.length,3);

        await context.setOffline(true);
        await page.waitForFunction(()=>!navigator.onLine);
        await draft.fill('Saved caption');
        await paste(2);
        await page.waitForFunction(()=>active.files?.length===2 && !active.selecting);
        await send.tap();
        await pending.first().getByText(queued,{exact:true}).waitFor();
        assert.equal(await pending.first().locator('img').count(),2);
        await paste(1);
        await page.locator('#imageRail img').waitFor();
        await send.tap();
        await pending.nth(1).getByText(queued,{exact:true}).waitFor();
        await pending.nth(1).getByText(copy.image+' · 1',{exact:true}).waitFor();
        await page.waitForFunction(()=>!active.draftSaving && active.queue.every(job=>job.slot && job.background));
        const offline = await page.evaluate(async ()=>{
            await Promise.all(active.queue.map(job=>job.transfer));
            return active.queue.map(job=>({id:job.intent.request_id,images:job.files.map(file=>file.id)}));
        });
        assert.equal(writes.length,4);
        assert.equal(images.length,3);
        await page.close();
        await context.setOffline(false);
        // No worker control on the new page. Recover the committed slots after
        // a new authorized history read and reconcile the same request IDs.
        const reopened = await context.newPage();
        reopened.on('pageerror',error=>errors.push(error.message));
        await reopened.goto(base+'/app/');
        await reopened.getByText(contact.name,{exact:true}).click();
        await reopened.waitForFunction(()=>active?.initialized && !active.queue.length);
        assert.deepEqual(writes.slice(4),['Saved caption',copy.image]);
        assert.deepEqual(images.slice(3),offline.flatMap(job=>job.images));
        for (const job of offline) assert.deepEqual(receipts.get(job.id).content.images,job.images);
        assert.equal(await reopened.locator('#draft').evaluate(field=>field.value),'');
        assert.equal(await reopened.locator('#imageRail img').count(),0);
        assert.deepEqual(errors,[]);
        console.log('Android handoff, offline photo queue after page close, receipt lookup and volatile queue ordering passed');
    } finally {
        finishImage();
        finishFirst();
        await context.close();
    }
    await require('./dictate.cjs')(parent,base,{androidCaret:true});
};
