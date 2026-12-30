// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function remote(context,base,cycles=1) {
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    const errors = [], events = [], messages = [];
    const id = () => crypto.randomUUID();
    const [a,b] = [id(),id()];
    const peers = [a,b].map(key=>({id:key,name:'Studio',capabilities:['text.receive.v1']}));
    const wake = () => page.evaluate(()=>document.dispatchEvent(new Event('sohub-change')));
    let off = false, reject = false, loss = true, retry = false;
    const pending = () => messages.filter(item=>item.state==='recorded');
    const unopened = () => messages.filter(item=>item.unopened);
    const add = text => messages.unshift({text, id:id(), message_id:id(), revision:1, contact_point_id:b, state:'recorded'});
    page.on('pageerror',err=>errors.push(err.message));
    await page.route(base+'/app/v1/**',async route=>{
        const req=route.request(), url = new URL(req.url());
        const op=url.pathname.split('/').pop();
        const body = req.postDataJSON();
        let result={items:[]};
        if (!['contacts.list.v1','messages.inbox.v1','messages.list.v1','messages.receive.v1'].includes(op)) {
            return route.continue();
        }
        if (op==='contacts.list.v1' && url.searchParams.has('contact_point_id') && retry) {
            return route.fulfill({status:503,headers:{'Retry-After':'1'}});
        }
        if (op==='contacts.list.v1') result.items=[peers[0],{...peers[1],unread:unopened().length+pending().length}];
        if (op==='messages.inbox.v1') {
            assert.equal(url.searchParams.get('scope'),'all');
            if (off) return route.abort();
            if (reject) return route.fulfill({status:403});
            result={items:pending().slice(0,20),unopened:!!unopened().length};
        }
        if (op==='messages.list.v1' && url.searchParams.get('contact_point_id')===b) {
            result.items=messages.slice(0,25).map(item=>({id:item.message_id,contact_point_id:b,direction:'incoming',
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
        await page.waitForFunction(()=>!document.querySelector('#inboxStatus').hidden);
        assert(await page.locator('#inboxStatus').isHidden());
        assert.equal(await page.locator('#refreshDelay').textContent(),'');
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
            await page.waitForFunction(()=>document.querySelector('#inboxStatus').hidden);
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
        // The administration view can accept a new envelope without showing its text.
        const view = await page.evaluate(()=>scope);
        await page.goto(base+'/app/access');
        add('From another conversation');
        await wake();
        await page.locator('.tabs a[data-new]').waitFor();
        assert.equal(await page.getByText('From another conversation').count(),0);
        assert.equal(unopened().length,1);
        // An interrupted notification lookup must retry the exact ID even if names collide.
        retry=true;
        await page.addInitScript(()=>{
            if (!new URLSearchParams(location.hash.slice(1)).has('contact')) return;
            const visible=id=>document.getElementById(id)?.getClientRects().length;
            requestAnimationFrame(function firstContent() {
                if (!visible('launch')) {
                    if (visible('conversation')) {
                        window.firstNoticeFrame=active.point.id;
                        return;
                    }
                    if (visible('directory')) {
                        window.firstNoticeFrame='directory';
                        return;
                    }
                }
                requestAnimationFrame(firstContent);
            });
        });
        await page.goto(base+'/app/#'+new URLSearchParams({view,contact:b}));
        await page.waitForFunction(()=>retryAt>0);
        assert(await page.locator('#conversation').isHidden());
        assert(await page.locator('#directory').isHidden());
        assert(await page.locator('#noticeStatus').isVisible());
        retry=false;
        await page.waitForFunction(()=>Date.now()>=retryAt);
        const opened = page.waitForResponse(response=>response.url().endsWith('/messages.receive.v1')
            && response.request().postDataJSON().input.presentation==='opened' && response.ok());
        await page.evaluate(()=>window.dispatchEvent(new Event('online')));
        await page.getByText('From another conversation',{exact:true}).waitFor();
        await page.waitForFunction(()=>window.firstNoticeFrame);
        assert.equal(await page.evaluate(()=>window.firstNoticeFrame),b);
        assert.equal(await page.evaluate(()=>active.point.id),b);
        await opened;
        await page.locator('#back:not([data-new])').waitFor();
        assert.equal(unopened().length,0);
        // A controlled tab may already be showing the other Studio. The
        // discovery message carries no contact, only its private port does.
        const tap = (contact,scope=view,permission=false)=>page.evaluate(async destination=>{
            const worker = navigator.serviceWorker;
            const controller = new MessageChannel(), handoff = new MessageChannel();
            Object.defineProperty(worker,'controller',{value:controller.port1,configurable:true});
            try {
                return await new Promise((resolve,reject)=>{
                    const timeout=setTimeout(()=>reject(Error('Missing notification handoff')),2000);
                    handoff.port1.onmessage = ({data})=>{
                        if (data.view===document.body.dataset.scope) return handoff.port1.postMessage(destination);
                        clearTimeout(timeout);
                        resolve(data.accepted);
                    };
                    worker.dispatchEvent(new MessageEvent('message',{source:controller.port1,
                        data:{type:'sohub-notice-window'},ports:[handoff.port2]}));
                });
            } finally {
                delete worker.controller;
                for (const pair of [controller,handoff]) { pair.port1.close(); pair.port2.close(); }
            }
        },{view:scope,contact,permission});
        assert.equal(await tap(a,id()),false);
        assert.equal(await page.evaluate(()=>active.point.id),b);
        await hidden(true);
        assert.equal(await tap(a),true);
        assert.deepEqual(await page.evaluate(()=>[active?.point.id??null,pendingDestination]),[null,a]);
        assert(await page.locator('#directory').isHidden());
        assert(await page.locator('#conversation').isHidden());
        await hidden(false);
        await page.waitForFunction(id=>active?.point.id===id && !active.syncing,a);
        await draft.fill('Still here');
        await page.evaluate(()=>{
            window.noticeActions = [];
            document.addEventListener('sohub-permission-notice',()=>window.noticeActions.push(active.point.id));
        });
        assert.equal(await tap(a,view,true),true);
        await page.waitForFunction(()=>!pendingDestination && !restoring);
        assert.deepEqual(await page.evaluate(()=>window.noticeActions),[],'A cleared permission cannot reopen');
        assert.equal(await draft.inputValue(),'Still here');
        assert.equal(await tap(b),true);
        await page.waitForFunction(id=>active?.point.id===id,b);
        assert.equal(new URL(page.url()).hash,'');
        assert.equal(await draft.inputValue(),'');
        console.log('Same-label tabs, background tap, expired action and active draft preserved');
        await page.goBack();
        await page.locator('#directory').waitFor();
        reject=true;
        await wake();
        await page.locator('.accessEnded').waitFor();
        assert.equal(await page.locator('#draft').count(),0);
        assert.deepEqual(errors,[]);
        console.log('Scoped inbox, hidden view, lost receipt, unopened badge, same-name draft and withdrawal passed.');
    } finally { await page.close(); }
};
