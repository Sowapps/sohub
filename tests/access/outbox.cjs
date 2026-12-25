// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function ordered(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    const errors = [], writes = [], receipts = new Map(), uploads = new Set();
    page.on('pageerror',err=>{errors.push(err.message);console.error(err.message)});
    const contact = {name:'Queue',id:crypto.randomUUID(),capabilities:['text.receive.v1','image.receive.v1']};
    let resume, checks=0, failed, jpegBytes=0, refused;
    const slow = new Promise(resolve=>{resume=resolve});
    await page.route(base+'/app/images/**', async r=>{
        await slow;
        uploads.add(r.request().url());
        const size=r.request().postDataBuffer().length;
        if (uploads.size===3) jpegBytes+=size;
        await r.fulfill({json:{offset:Number(r.request().headers()['x-sohub-offset'])+size}});
    });
    await page.route(base+'/app/v1/**',async r=>{
        const url = new URL(r.request().url());
        if (url.pathname.endsWith('messages.send.v1')) {
            const {request_id,input}=r.request().postDataJSON();
            if (input.content.text==='Item 2') {
                if (!refused) {
                    refused = r.request().postData();
                    return r.fulfill({status:429,headers:{'Retry-After':'1'},json:{error:{code:'rate_limited'}}});
                }
                assert.equal(r.request().postData(),refused);
            }
            if (input.content.text==='Lost before commit') {
                if (!failed) { failed=r.request().postData();return r.abort(); }
                assert.equal(r.request().postData(),failed);
            }
            writes.push(input.content);
            const result = {id:crypto.randomUUID(),original_request_id:request_id,contact_point_id:contact.id,
                direction:'outgoing',created_at:new Date().toISOString(),content:input.content,deliveries:[{state:'recorded'}]};
            receipts.set(request_id,result);
            if (writes.length===5) return r.abort();
            return r.fulfill({json:{request_id,result}});
        }
        if (url.pathname.endsWith('messages.get.v1')) {
            ++checks;
            const result=receipts.get(url.searchParams.get('original_request_id'));
            if (!result) return r.fulfill({status:404,json:{error:{code:'not_found'}}});
            return r.fulfill({json:{result}});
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
                await draft.fill('Item '+i);
                assert(await page.evaluate(async ()=>{
                    const data=new DataTransfer();
                    data.items.add(new File([await (await fetch('/app/icon-192.png')).blob()],'img.png',{type:'image/png'}));
                    document.querySelector('#draft').dispatchEvent(new ClipboardEvent('paste',{clipboardData:data}));
                    return document.querySelector('.primary').disabled;
                }));
                await page.locator('#imageRail img').waitFor();
            }
            await draft.fill('Item '+i);
            await page.locator('.primary').tap();
            assert(await draft.evaluate(node=>document.activeElement===node && !node.value && !node.readOnly));
        }
        assert.equal(await page.locator('article.local').count(),10);
        assert.equal(writes.length,0);
        await draft.fill('Next draft');
        // Keep the initiating origin alive through a freeze and a network change.
        await page.evaluate(()=>{
            document.dispatchEvent(new Event('freeze'));
            document.dispatchEvent(new Event('resume'));
            window.dispatchEvent(new Event('online'));
        });
        await page.waitForFunction(()=>active.queue.length===10 && !active.queue.some(job=>job.saving));
        assert.equal(await draft.inputValue(),'Next draft');
        assert.equal(writes.length,0);
        console.log('Ten saved sends behind a photo survived resume before upload');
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
        await draft.fill('Lost before commit');
        await page.locator('.primary').tap();
        await page.locator('article.local .retrySend').waitFor();
        await draft.fill('After loss');
        await page.locator('.primary').tap();
        assert.equal(writes.length,10);
        // A missing receipt permits an automatic replay of exactly that request.
        await page.waitForFunction(()=>active.queue.length===0);
        assert.deepEqual(writes.slice(-2).map(row=>row.text),['Lost before commit','After loss']);
        const original=await page.evaluate(async ()=>{
            const canvas=new OffscreenCanvas(1600,1250);
            const ctx=canvas.getContext('2d'), pixels=ctx.createImageData(1600,1250);
            let seed=5;
            for(let i=0;i<pixels.data.length;i+=4){
                seed=(Math.imul(seed,1664525)+1013904223)>>>0;
                pixels.data[i]=seed&255;
                pixels.data[i+1]=(seed>>>8)&255;
                pixels.data[i+2]=(seed>>>16)&255;
                pixels.data[i+3]=255;
            }
            ctx.putImageData(pixels,0,0);
            const blob=await canvas.convertToBlob({type:'image/jpeg',quality:1});
            const data=new DataTransfer();
            data.items.add(new File([blob],'photo.jpg',{type:blob.type}));
            document.querySelector('#draft').dispatchEvent(new ClipboardEvent('paste',{clipboardData:data}));
            return blob.size;
        });
        await page.locator('#imageRail img').waitFor();
        const dims=await page.evaluate(async ()=>{
            const bitmap=await createImageBitmap(await active.files[0].ready);
            const dims=[bitmap.width,bitmap.height];
            bitmap.close();
            return dims;
        });
        assert.deepEqual(dims,[1600,1250]);
        await page.locator('.primary').tap();
        await page.waitForFunction(()=>active.queue.length===0);
        assert.equal(uploads.size,3);
        console.log('JPEG bytes at original dimensions',original,jpegBytes);
        assert(jpegBytes>0 && jpegBytes<=original*.8);
        assert.deepEqual(errors,[]);
        console.log('Ten immediate sends, two photos, delayed upload, lost acknowledgement and retained draft passed.');
    } finally { resume(); await page.close({runBeforeUnload:false}); }
};
