// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function ordered(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(6000);
    const errors = [], writes = [], receipts = new Map(), uploads = new Set();
    page.on('pageerror',err=>{errors.push(err.message);console.error(err.message)});
    const contact = {name:'Queue',id:crypto.randomUUID(),capabilities:['text.receive.v1','image.receive.v1']};
    let resume, checks=0;
    const slow = new Promise(resolve=>{resume=resolve});
    await page.route(base+'/app/images/**', async r=>{
        await slow;
        uploads.add(r.request().url());
        await r.fulfill({json:{offset:r.request().postDataBuffer().length}});
    });
    await page.route(base+'/app/v1/**',async r=>{
        const url = new URL(r.request().url());
        if (url.pathname.endsWith('messages.send.v1')) {
            const {request_id,input}=r.request().postDataJSON();
            writes.push(input.content);
            const result = {id:crypto.randomUUID(),original_request_id:request_id,contact_point_id:contact.id,
                direction:'outgoing',created_at:new Date().toISOString(),content:input.content,deliveries:[{state:'recorded'}]};
            receipts.set(request_id,result);
            if (writes.length===5) return r.abort();
            return r.fulfill({json:{request_id,result}});
        }
        if (url.pathname.endsWith('messages.get.v1')) {
            ++checks;
            return r.fulfill({json:{result:receipts.get(url.searchParams.get('original_request_id'))}});
        }
        const items=url.pathname.endsWith('contacts.list.v1')?[contact]:url.pathname.endsWith('messages.list.v1')?
            [...receipts.values()].reverse():[];
        return r.fulfill({json:{result:{items}}});
    });
    try {
        await page.goto(base+'/app/');
        await page.getByText('Queue',{exact:true}).click();
        const draft=page.locator('#draft');
        for (let i=0;i<10;++i) {
            if (i===0 || i===3) {
                await page.evaluate(async ()=>{
                    const data=new DataTransfer();
                    data.items.add(new File([await (await fetch('/app/icon-192.png')).blob()],'img.png',{type:'image/png'}));
                    document.querySelector('#draft').dispatchEvent(new ClipboardEvent('paste',{clipboardData:data}));
                });
                await page.locator('#imageRail img').waitFor();
            }
            await draft.fill('Item '+i);
            await page.locator('.primary').tap();
            assert(await draft.evaluate(node=>document.activeElement===node && !node.value && !node.readOnly));
        }
        assert.equal(await page.locator('article.local').count(),10);
        assert.equal(writes.length,0);
        await draft.fill('Next draft');
        resume();
        await page.waitForFunction(()=>active.queue.length===0);
        assert.deepEqual(writes.map(r=>r.text),Array.from({length:10},(_,i)=>'Item '+i));
        assert.deepEqual(writes.flatMap((r,i)=>r.images?[i]:[]),[0,3]);
        assert.equal(uploads.size,2);
        assert.equal(checks,1);
        assert.equal(receipts.size,10);
        assert.equal(await draft.inputValue(),'Next draft');
        await page.evaluate(()=>syncHistory(false,true));
        assert.equal(await page.locator('article.outgoing').count(),10);
        assert.deepEqual(errors,[]);
        console.log('Ten immediate sends, two photos, delayed upload, lost acknowledgement and retained draft passed.');
    } finally { resume(); await page.close({runBeforeUnload:false}); }
};
