// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function remote(context,base,cycles=1) {
    const page = await context.newPage();
    page.setDefaultTimeout(6000);
    const errors = [], events = [], messages = [];
    const id = () => crypto.randomUUID();
    const [a,b] = [id(),id()];
    const peers = [a,b].map(key=>({id:key,name:'Studio',capabilities:['text.receive.v1']}));
    const wake = () => page.evaluate(()=>document.dispatchEvent(new Event('sohub-change')));
    let off = false, reject = false, loss = true;
    const pending = () => messages.filter(item=>item.state==='recorded');
    const unopened = () => messages.filter(item=>item.unopened);
    const add = text => messages.unshift({text, id:id(), message_id:id(), revision:1, contact_point_id:b, state:'recorded'});
    page.on('pageerror',err=>errors.push(err.message));
    await page.route(base+'/app/v1/**',async route=>{
        const req=route.request(), url = new URL(req.url());
        const op=url.pathname.split('/').pop();
        const body = req.postDataJSON();
        let result={items:[]};
        if (op==='contacts.list.v1') result.items=[peers[0],{...peers[1],unread:unopened().length+pending().length}];
        if (op==='messages.inbox.v1') {
            assert.equal(url.searchParams.get('scope'),'all');
            if (off) return route.abort();
            if (reject) return route.fulfill({status:403});
            result={items:pending().slice(0,20),unopened:!!unopened().length};
        }
        if (op==='messages.list.v1' && url.searchParams.get('contact_point_id')===b) {
            result.items=messages.map(item=>({id:item.message_id,contact_point_id:b,direction:'incoming',
                content:item.state==='received'?{text:item.text}:undefined,unopened:item.unopened,
                deliveries:[{id:item.id,state:item.state,revision:item.revision}]}));
        }
        if (op==='messages.receive.v1') {
            const item = messages.find(row=>row.id===body.input.delivery_id);
            assert(item);
            const mode=body.input.presentation;
            assert.equal(item.revision,body.expected_revision);
            assert.equal(mode,item.state==='recorded'?'deferred':'opened');
            if (mode==='opened') assert(item.unopened);
            item.revision++;
            item.state='received';
            item.unopened=mode==='deferred';
            events.push([item.id,mode]);
            result={id:item.id};
            if (loss) { loss=false; return route.abort(); }
        }
        return route.fulfill({json:{request_id:body?.request_id,result}});
    });
    try {
        await page.goto(base+'/app/');
        const rows=page.locator('#rows button');
        await rows.first().click();
        const draft=page.locator('#draft');
        await draft.fill('Private draft A');
        const hidden = value=>page.evaluate(value=>{
            Object.defineProperty(document,'hidden',{value,configurable:true});
            document.dispatchEvent(new Event('visibilitychange'));
        },value);
        await hidden(true);
        add('Missed B');
        await wake();
        await page.waitForTimeout(300);
        assert.equal(events.length,0);
        off=true;
        await hidden(false);
        await page.waitForTimeout(300);
        assert.equal(events.length,0);
        off=false;
        for (let i=0;i<cycles;i++) {
            add('Answer B '+i);
            await wake();
            if (!i) {
                await page.waitForResponse(r=>r.url().includes('messages.inbox'));
                await page.waitForTimeout(220);
                await wake();
            }
            await page.locator('#back[data-new]').waitFor();
            await page.waitForFunction(()=>document.querySelector('#back').hasAttribute('data-new'));
            assert.equal(await draft.inputValue(),'Private draft A');
            assert.equal(await page.locator('#history article').count(),0);
            await page.locator('#back').click();
            await rows.nth(1).locator('.unread').waitFor();
            await rows.nth(1).click();
            await page.getByText('Answer B '+i,{exact:true}).waitFor();
            await page.locator('#back:not([data-new])').waitFor();
            assert.equal(await draft.inputValue(),'');
            assert.equal(events.length,(i+2)*2);
            assert.equal(unopened().length+pending().length,0);
            await page.locator('#back').click();
            await rows.first().click();
            await page.waitForFunction(()=>document.querySelector('#draft').value==='Private draft A');
            assert.equal(await page.locator('#history article').count(),0);
            if (i%10===9) console.log('Round trips',i+1, 'receipts',events.length);
        }
        assert.equal(events.length,new Set(events.map(event=>event.join('/'))).size);
        reject=true;
        await wake();
        await page.locator('.accessEnded').waitFor();
        assert.equal(await page.locator('#draft').count(),0);
        assert.deepEqual(errors,[]);
        console.log('Scoped inbox, hidden view, lost receipt, unopened badge, same-name draft and withdrawal passed.');
    } finally { await page.close(); }
};
