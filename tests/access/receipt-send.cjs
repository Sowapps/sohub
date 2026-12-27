// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function receiptDuringSend(context, base) {
    const page = await context.newPage();
    page.setDefaultTimeout(6000);
    const contact = {name:'Receipt test',id:crypto.randomUUID(),capabilities:['text.receive.v1']};
    const incoming = {id:crypto.randomUUID(),contact_point_id:contact.id, direction:'incoming',
        created_at:new Date().toISOString(),content:{text:'New response'},deliveries:[{state:'received'}]};
    let envelope, received = 0, retries = 0, sends = 0, outgoing, release;
    const hold = new Promise(resolve=>{ release=resolve; });
    const errors = [];
    page.on('pageerror',err=>errors.push(err.message));
    await page.route(base+'/app/v1/**',async route=>{
        const req=route.request(), url = new URL(req.url());
        let result={items:[]};
        if (url.pathname.endsWith('contacts.list.v1')) result.items=[contact];
        if (url.pathname.endsWith('messages.send.v1')) {
            ++sends;
            const {request_id,input}=req.postDataJSON();
            await hold;
            outgoing={...incoming,id:crypto.randomUUID(),direction:'outgoing',content:input.content,
                original_request_id:request_id,deliveries:[{state:'recorded'}]};
            return route.fulfill({json:{request_id,result:outgoing}});
        }
        if (url.pathname.endsWith('messages.inbox.v1')) {
            if (received) ++retries;
            result={items:envelope?[envelope]:[],unopened:!!received};
        }
        if (url.pathname.endsWith('messages.receive.v1')) {
            ++received;
            envelope=undefined;
            return route.abort();
        }
        if (url.pathname.endsWith('messages.list.v1') && !url.searchParams.has('category')) {
            result.items=[outgoing,received && incoming].filter(Boolean);
        }
        await route.fulfill({json:{result}});
    });
    try {
        await page.goto(base+'/app/');
        await page.getByText(contact.name,{exact:true}).click();
        await page.waitForFunction(()=>active?.initialized && !active.syncing);
        await page.locator('#draft').fill('Still sending');
        const started=page.waitForRequest('**/messages.send.v1');
        await page.locator('button.primary').click();
        await started;
        envelope={id:crypto.randomUUID(),message_id:incoming.id,contact_point_id:contact.id,revision:1,text:'Private payload'};
        await page.evaluate(()=>document.dispatchEvent(new Event('sohub-change')));
        await page.locator('#back[data-new]').waitFor({state:'attached'});
        assert(retries>0);
        assert.equal(await page.getByText('Private payload').count(),0);
        assert(await page.evaluate(()=>active.sending));
        release();
        await page.locator('#history').getByText('New response',{exact:true}).waitFor({timeout:1800});
        await page.waitForFunction(()=>!active.sending && !active.syncing);
        assert.equal(await page.locator('#history article.incoming').count(),1);
        assert.equal(await page.locator('#history article.outgoing').count(),1);
        assert.deepEqual([sends,received],[1,1]);
        assert.deepEqual(errors,[]);
        console.log('A lost receipt during a send still refreshed authorized history once without resending');
    } finally { release(); await page.close(); }
};
