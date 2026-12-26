// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

// Hold the receipt lookup across both history reads. The latest message
// must be usable while all three outgoing messages are still in the queue.
module.exports = async function wakeQueue(context,base) {
    for (const ownFirst of [false,true]) await simulateWake(context,base,ownFirst);
};

async function simulateWake(context,base,ownFirst) {
    const page = await context.browser().newPage({locale:'fr-FR',viewport:{width:360,height:780},isMobile:true,hasTouch:true,
        extraHTTPHeaders:{'X-Fixture-Key':process.env.SOHUB_FIXTURE_KEY,Authorization:'Bearer test-web-phone'}});
    page.setDefaultTimeout(10000);
    const errors=[], writes=[], history=[], checks=[], images=[];
    page.on('pageerror',error=>errors.push(error.message));
    const point = {id:crypto.randomUUID(),name:'Mobile queue',capabilities:['text.receive.v1','image.receive.v1']};
    const message = text=>({id:crypto.randomUUID(),contact_point_id:point.id,direction:'incoming',
        created_at:new Date().toISOString(),content:{text},deliveries:[{state:'received'}]});
    const rows=[message('Before sleep')];
    const gate = ()=>{
        let release;
        const wait = new Promise(resolve=>{release=resolve;});
        return {release,wait};
    };
    const lost=gate(), lookup=gate(), supplement=gate(), upload=gate();
    const receipts=new Map();
    await page.route(base+'/app/v1/**',async route=>{
        const req=route.request(), url=new URL(req.url()), params=url.searchParams;
        if (url.pathname.endsWith('messages.send.v1')) {
            const {request_id,input}=req.postDataJSON();
            const result={...message(input.content.text),content:input.content,direction:'outgoing',original_request_id:request_id};
            writes.push({id:request_id,text:input.content.text,images:input.content.images});
            receipts.set(request_id,result);
            if (writes.length===1) { await lost.wait; return route.abort(); }
            if (input.content.text==='Lost again') return route.abort();
            rows.unshift(result);
            return route.fulfill({json:{request_id,result}});
        }
        if (url.pathname.endsWith('messages.get.v1')) {
            const id=params.get('original_request_id');
            checks.push(id);
            await lookup.wait;
            const result=receipts.get(id);
            if (!result || result.content.text==='Lost again') return route.abort();
            if (!rows.includes(result)) rows.unshift(result);
            return route.fulfill({json:{result}});
        }
        if (url.pathname.endsWith('messages.list.v1')) {
            const start=Number(params.get('cursor')), size=Number(params.get('limit'));
            history.push([start,size]);
            const result={items:rows.slice(start,start+size),history_scope:'authorized'};
            if (start+size<rows.length) result.next_cursor=String(start+size);
            if (start) await supplement.wait;
            return route.fulfill({json:{result}});
        }
        const items=url.pathname.endsWith('contacts.list.v1')?[point]:[];
        return route.fulfill({json:{result:{items}}});
    });
    await page.route(base+'/app/images/**',async route=>{
        const req=route.request();
        if (req.method()!=='POST') return route.abort();
        images.push([req.url().split('/').pop(),req.postDataBuffer()]);
        await upload.wait;
        return route.fulfill({json:{offset:images.at(-1)[1].length}});
    });
    const draft=page.locator('#draft');
    const send=async text=>{
        await draft.fill(text);
        await page.locator('.primary').tap();
    };
    const shows=text=>page.locator('#history article').getByText(text,{exact:true}).first().waitFor();
    try {
        await page.clock.install({time:new Date()});
        await page.goto(base+'/app/');
        await page.getByText(point.name,{exact:true}).tap();
        await shows('Before sleep');
        await page.waitForFunction(()=>active.initialized && !active.syncing);
        await send('First');
        await page.evaluate(async ()=>{
            const data=new DataTransfer();
            data.items.add(new File([await (await fetch('/app/icon-192.png')).blob()],'mobile.png',{type:'image/png'}));
            document.querySelector('#draft').dispatchEvent(new ClipboardEvent('paste',{clipboardData:data}));
        });
        await page.locator('#imageRail img').waitFor();
        await send('Picture');
        await send('Third');
        await draft.fill('Still composing');
        await page.waitForFunction(()=>active.queue.length===3 && active.queue.every(job=>job.slot) && !active.draftSaving);
        lost.release();
        await page.waitForFunction(()=>active.queue[0]?.uncertain && !active.sending);
        assert.match(await page.locator('article.local small').first().innerText(),new RegExp(copy.checkAgain));
        await page.evaluate(()=>{
            Object.defineProperty(navigator,'onLine',{configurable:true,value:false});
            window.dispatchEvent(new Event('offline'));
            Object.defineProperty(document,'hidden',{configurable:true,value:true});
            document.dispatchEvent(new Event('visibilitychange'));
            document.dispatchEvent(new Event('freeze'));
        });
        await page.clock.fastForward(20000);
        assert.equal(writes.length,1);
        assert.deepEqual(checks,[]);
        assert.equal(images.length,0);
        rows.unshift(...['Newest','Earlier 3','Earlier 2','Earlier 1'].map(message));
        if (ownFirst) {
            rows.unshift(receipts.get(writes[0].id));
            supplement.release();
        }
        history.length=0;
        await page.evaluate(()=>{
            delete document.hidden;
            document.dispatchEvent(new Event('resume'));
            document.dispatchEvent(new Event('visibilitychange'));
            delete navigator.onLine;
            window.dispatchEvent(new Event('online'));
        });
        await shows('Newest');
        await page.waitForFunction(own=>active.sending && (own || active.syncing) && active.queue[0].state==='checkingSend',ownFirst);
        assert.equal(await draft.inputValue(),'Still composing');
        assert.equal(await page.locator('article.local').count(),3);
        assert.equal(await page.getByText('Earlier 3',{exact:true}).count(),ownFirst ? 1 : 0);
        supplement.release();
        await shows('Earlier 1');
        assert.deepEqual(history,[[0,1],[1,4]]);
        assert.deepEqual(checks,[writes[0].id]);
        assert.equal(writes.length,1);
        assert.equal(images.length,0);
        lookup.release();
        await page.waitForFunction(()=>active.queue[0]?.state==='uploading');
        assert.equal(writes.length,1);
        upload.release();
        await page.waitForFunction(()=>!active.sending && !active.queue.length);
        assert.deepEqual(writes.map(item=>item.text),['First','Picture','Third']);
        assert.equal(new Set(writes.map(item=>item.id)).size,3);
        assert.equal(images.length,1);
        assert.deepEqual(images[0][1],require('node:fs').readFileSync(__dirname+'/../../web/icon-192.png'));
        assert.deepEqual(writes[1].images,[images[0][0]]);
        assert.equal(await draft.inputValue(),'Still composing');
        await page.evaluate(()=>syncHistory(false,true));
        assert.deepEqual(await page.locator('#history article.outgoing').evaluateAll(nodes=>nodes.map(node=>node.textContent)
            .map(text=>['First','Picture','Third'].find(label=>text.includes(label)))),['First','Picture','Third']);

        // History cannot retire a lost send by identifier alone.
        await send('Lost again');
        await page.waitForFunction(()=>active.queue[0]?.uncertain && !active.sending && !active.syncing);
        const id=writes.at(-1).id;
        rows.unshift(message('Independent incoming'),{...receipts.get(id),content:{text:'Wrong receipt'}});
        await page.evaluate(()=>syncHistory(false,true));
        await shows('Independent incoming');
        assert.equal(await page.getByText('Wrong receipt',{exact:true}).count(),0);
        assert.equal(await page.evaluate(()=>active.queue[0]?.intent.request_id),id);
        assert.equal(await page.locator('article.local').count(),1);
        assert.equal(writes.length,4);
        // Navigate away between a valid receipt and the durable removal
        // of the last pending entry. The old draft lock must be released.
        rows[1]=receipts.get(id);
        await page.evaluate(()=>{
            const chat=active;
            clearTimeout(chat.queue[0].wake);
            chat.queue[0].resumeAt=Date.now()+60000;
            const forget=recovery.forget;
            recovery.forget=async job=>{
                recovery.forget=forget;
                await new Promise(resolve=>{ window.allowRemoval=resolve; });
                return forget(job);
            };
            window.priorView=chat;
            void syncHistory(false,true);
        });
        await page.waitForFunction(()=>window.allowRemoval && priorView.sending);
        await page.locator('#back').tap();
        await page.waitForFunction(()=>active!==priorView);
        await page.evaluate(()=>window.allowRemoval());
        await page.waitForFunction(()=>!priorView.sending && !priorView.queue.length);
        assert(await page.evaluate(()=>!priorView.authorized && !priorView.initialized && !priorView.release));
        assert.equal(writes.length,4);
        assert.deepEqual(errors,[]);
        console.log('Twenty-second outage, latest before supplement, encrypted FIFO, draft and uncertain receipt passed');
    } finally {
        for (const latch of [lost,lookup,supplement,upload]) latch.release();
        await page.close({runBeforeUnload:false});
    }
}
