// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function burst(context,base) {
    const page = await context.newPage();
    const id = crypto.randomUUID();
    let messages=[], started=0, deferred=0, opened=0, trips=0;
    const wait = ms=>new Promise(resolve=>setTimeout(resolve,ms));
    const errors=[];
    page.on('pageerror',e=>errors.push(e.message));
    await page.route(base+'/app/v1/**',async route=>{
        const req=route.request(), url=new URL(req.url()), op=url.pathname.split('/').pop();
        const body=req.postDataJSON();
        let result={items:[]};
        if (op==='contacts.list.v1') {
            if (url.searchParams.get('filed')!=='true') result.items=[{id,name:'Burst',capabilities:['text.receive.v1']}];
        } else if (op==='messages.inbox.v1') {
            result.receipt_limit=5;
            result.items=messages.filter(m=>m.state==='recorded');
            result.unopened=messages.some(m=>!!m.unopened);
        } else if (op==='messages.receive.v1') {
            trips++;
            const batch=[{...body.input,expected_revision:body.expected_revision},...body.input.following||[]];
            await wait(230);
            const first=body.input.presentation==='deferred';
            for (const entry of batch) {
                const m=messages.find(m=>m.id===entry.delivery_id);
                if (!m || m.revision!==entry.expected_revision || first!==(m.state==='recorded')) {
                    errors.push('Repeated receipt');return route.abort();
                }
                if (first) deferred++; else opened++;
                m.state='received';
                m.revision++;
                m.unopened=first?{id:m.id,revision:m.revision}:undefined;
            }
            result={id:body.input.delivery_id};
        } else if (op==='messages.list.v1') {
            await wait(120);
            result.items=messages.slice(0,Number(url.searchParams.get('limit'))).map(m=>({
                id:m.message_id,contact_point_id:id,direction:'incoming',content:{text:m.text},unopened:m.unopened,
                deliveries:[{id:m.id,state:m.state,revision:m.revision}]
            }));
        } else return route.continue();
        await route.fulfill({json:{result,request_id:body?.request_id}});
    });
    try {
        await page.goto(base+'/app/');
        await page.locator('#rows button').first().click();
        await page.waitForFunction(()=>active?.authorized && !active.syncing);
        await page.locator('#draft').fill('keep this draft');
        await page.evaluate(()=>new Promise(r=>setTimeout(r,150)));
        messages=Array.from({length:5},(_,i)=>({id:crypto.randomUUID(),message_id:crypto.randomUUID(),
            revision:1,contact_point_id:id,text:'Burst message '+(5-i),state:'recorded'}));
        started=Date.now();
        await page.evaluate(()=>document.dispatchEvent(new Event('sohub-change')));
        await page.waitForFunction(()=>document.querySelector('#history').textContent.includes('Burst message 5'));
        const visible=Date.now()-started,confirmed=deferred,initial=opened;
        console.log('Burst of 5 visible in '+visible+' ms with '+confirmed+' receipts and '+initial+' openings');
        for(let i=0;i<80 && opened!==5;i++) await wait(100);
        assert.equal(await page.locator('#draft').inputValue(),'keep this draft');
        assert.equal(deferred,5);assert.equal(opened,5);
        assert.equal(await page.locator('#history article').count(),5);
        assert.deepEqual(errors,[]);
        assert.equal(trips,2,'One group receipt and one background open');
        assert.equal(initial,0,'Rendering must not wait for the background open');
    } finally {await page.close();}
};
