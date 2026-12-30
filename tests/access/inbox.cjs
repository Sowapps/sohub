// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function inbox(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    const errors = [], events = [], messages = [], reads = [];
    const key = () => crypto.randomUUID();
    const [a,b] = [key(),key()];
    const peers = [a,b].map(id=>({id,name:'Studio',capabilities:['text.receive.v1']}));
    const wake = () => page.evaluate(()=>document.dispatchEvent(new Event('sohub-change')));
    const add = (text,silent=false) => messages.unshift({id:key(),message_id:key(),contact_point_id:b,
        revision:1,text,state:'recorded',silent});
    const pending = () => messages.filter(item=>item.state==='recorded');
    const unopened = () => messages.filter(item=>item.unopened);
    const pause = () => {
        let resume;
        const wait = new Promise(resolve=>{resume=resolve;});
        return {resume,wait};
    };
    // Four failures in a row used to drop the alert for good.
    let pausedInbox;
    let interrupt = 4, refuseKey = false, refusedKeys = 0, gate, prefetchGate, missing = false, foreign = false, revoked = false, paged = 0;
    page.on('pageerror',err=>errors.push(err.message));
    await page.route(base+'/app/v1/**',async route=>{
        const req=route.request(), url = new URL(req.url()), op=url.pathname.split('/').pop();
        const body = req.postDataJSON();
        let result={items:[]};
        if (op==='contacts.list.v1') {
            // Both contacts in this scenario are active. Archive recounts have a separate cursor.
            if (url.searchParams.get('filed')==='true') return route.fulfill({json:{result:{items:[]}}});
            const last = messages[0];
            const preview = last && {id:last.message_id,text:last.text.slice(0,120),direction:'incoming',created_at:'2026-12-24T11:24:00Z'};
            result.items = missing || url.searchParams.get('query')==='filter' ? [peers[0]] :
                [peers[0],{...peers[1],preview,unread:unopened().length+pending().length}];
            if (url.searchParams.get('limit')==='100' && !missing) {
                if (interrupt && unopened().length) {
                    interrupt--;
                    return route.abort();
                }
                if (url.searchParams.get('cursor')==='further') {
                    ++paged;
                    result.items.shift();
                } else {
                    result.items=[peers[0]];
                    result.next_cursor='further';
                }
            }
        } else if (op==='messages.inbox.v1') {
            if (revoked) return route.fulfill({status:403});
            result={items:pending(),unopened:!!unopened().length};
            if (pausedInbox && !pausedInbox.held) {
                pausedInbox.held = true;
                await pausedInbox.wait;
                result = {items:[],unopened:false};
            }
        } else if (op==='messages.list.v1') {
            const target = url.searchParams.get('contact_point_id');
            const preview = target===b && url.searchParams.get('limit')==='5'
                && !(await page.evaluate(id=>typeof active !== 'undefined' && active?.point.id===id,b).catch(()=>false));
            if (preview) reads.push(target);
            if (preview && prefetchGate) await prefetchGate.wait;
            if (!preview && target===b && gate) await gate.wait;
            const wanted=url.searchParams.get('message_id');
            const selection=wanted ? messages.filter(m=>m.message_id===wanted) : messages.slice(0,preview ? 5 : 25);
            if (target===b) result.items=selection.map(item=>({
                id:item.message_id,contact_point_id:foreign && preview ? a : b,direction:'incoming',
                ...item.lifecycle,content:{text:item.text,operation:item.operation,form:item.lifecycle ? [{id:"team",kind:"text",label:"Team",required:true}] : undefined,images:item.image ? [key()] : undefined},
                unopened:item.unopened,deliveries:[{id:item.id,state:item.state,revision:item.revision}]
            }));
        } else if (op==='messages.receive.v1') {
            const item = messages.find(row=>row.id===body.input.delivery_id);
            const mode=body.input.presentation;
            assert.equal(item.revision,body.expected_revision);
            assert.equal(mode,item.state==='recorded'?'deferred':'opened');
            if (mode==='opened') assert(item.unopened);
            item.revision++;
            item.state='received';
            item.unopened=mode==='deferred' && !item.silent;
            events.push([item.id,mode]);
            // This contact is hidden by the search and already has an unread
            // message. The global indicator cannot signal another arrival.
            if (mode==='deferred' && item.text==='Other tab won')
                return route.fulfill({status:404,json:{error:{code:'not_found'}}});
            if (mode==='deferred' && item.text==='Second reply B') return route.abort();
            result={id:item.id};
        } else return route.continue();
        return route.fulfill({json:{request_id:body?.request_id,result}});
    });
    await page.route(base+'/app/outbox-key',route=>{
        if (!refuseKey) return route.continue();
        refuseKey = false;
        refusedKeys++;
        return route.fulfill({status:503});
    });
    const notice = page.locator('#inboxNotice'), open = notice.locator('button').first();
    const rows = page.locator('#rows button'), draft = page.locator('#draft');
    const provisional = page.locator('#recentInbox');
    const message = 'Private reply B';
    try {
        await page.goto(base+'/app/');
        await rows.first().click();
        await draft.fill('Private draft A');
        refuseKey = true;
        add(message);
        // The worker signal is content-free. A different sender must not
        // invalidate the view. A controlled wake starts the normal inbox path.
        assert.deepEqual(await page.evaluate(()=>{
            const worker = navigator.serviceWorker, changes = [];
            const {port1,port2} = new MessageChannel();
            const change = ()=>changes.push('read');
            document.addEventListener('sohub-change',change);
            Object.defineProperty(worker,'controller',{value:port1,configurable:true});
            try {
                const signal = source=>worker.dispatchEvent(new MessageEvent('message',{source,data:{type:'sohub-inbox'}}));
                signal(port2);
                changes.push('controlled');
                signal(port1);
                return changes;
            } finally {
                delete worker.controller;
                document.removeEventListener('sohub-change',change);
                port1.close();
                port2.close();
            }
        }),['controlled','read']);
        await notice.waitFor({timeout:25000});
        assert.equal(await draft.inputValue(),'Private draft A');
        assert(await draft.evaluate(node=>document.activeElement===node));
        assert.equal(await page.locator('#history article').count(),0);
        assert.equal(await rows.nth(1).locator('.excerpt').textContent(),message);
        assert.equal(await rows.nth(1).locator('.unread').textContent(),'1');
        assert.equal(await notice.locator('button').count(),2);
        assert.equal(await open.locator('svg').getAttribute('data-use'),'messageNotice');
        assert(await notice.evaluate(node=>node.getBoundingClientRect().right<=innerWidth &&
            [...node.children].every(button=>button.offsetHeight>=44) && !node.textContent.includes('Private')));
        assert.deepEqual(reads,[b]);
        assert.equal(paged,1);
        assert.equal(interrupt,0);
        assert.equal(refusedKeys,1);
        assert.equal(await page.evaluate(()=>sessionStorage.getItem('sohub.inbox.v1')),null);
        assert.equal(events.length,1);
        assert.equal(events[0][1],'deferred');
        console.log('Interrupted preview recovered without replaying a receipt');
        await notice.locator('button').last().click();
        await wake();
        await page.locator('#back[data-new]').waitFor();
        assert.equal(unopened().length,1);
        assert.equal(await notice.count(),0);
        await page.locator('#back').click();
        const search = page.locator('#search');
        await search.fill('filter');
        await rows.first().waitFor();
        add('Second reply B');
        await wake();
        await notice.waitFor();
        // One refused key read does not disable previews for the rest of the page.
        await page.waitForFunction(()=>sessionStorage.getItem('sohub.inbox.v1'));
        assert.deepEqual(events.map(([,mode])=>mode),['deferred','deferred']);
        assert.equal(await search.inputValue(),'filter');
        assert.equal(await rows.count(),1);
        gate=pause();
        await open.click();
        // Same document: the preloaded window is already a real history.
        // A full navigation below must still use the encrypted text-only preview.
        await page.locator('#history').getByText('Second reply B',{exact:true}).waitFor();
        assert.equal(await page.evaluate(()=>active.point.id),b);
        assert.equal(await page.locator('#history article').count(),2);
        assert.equal(await provisional.count(),0);
        assert.equal(unopened().length,2);
        gate.resume();
        await page.locator('#history article').last().waitFor();
        await page.locator('#back:not([data-new])').waitFor();
        assert.equal(await provisional.count(),0);
        assert.equal(unopened().length,0);
        await page.locator('#back').click();
        await rows.first().click();
        await page.waitForFunction(()=>document.querySelector('#draft').value==='Private draft A');

        // A silent import and a mismatched contact cannot produce a notification.
        add('Imported',true);
        const silent=page.waitForResponse(r=>r.url().includes('contacts.list.v1?') && r.url().includes('limit=100'));
        await wake();
        await silent;
        assert.equal(unopened().length,0);
        assert.equal(await notice.count(),0);
        const previewRead = r=>r.url().includes('messages.list.v1?') && r.url().includes('limit=5')
            && new URL(r.url()).searchParams.get('contact_point_id')===b;
        const incoming = page.waitForResponse(previewRead);
        foreign=true;
        add('Foreign result');
        await wake();
        await incoming;
        await page.waitForTimeout(120);
        assert.equal(await notice.count(),0);
        assert.equal(await provisional.count(),0);
        foreign=false;

        // A different full document can prefetch, but cannot display message
        // text on the settings page or restore it in another view.
        await page.goto(base+'/app/access');
        await page.locator('#access').waitFor();
        // The previous message can still be announced here. Let it settle, then follow the new one only.
        for (let quiet = 0, seen = -1; quiet < 6; await page.waitForTimeout(200)) {
            quiet = !pending().length && reads.length === seen ? quiet+1 : 0;
            seen = reads.length;
        }
        const preference=page.locator('#foregroundMode');
        assert.equal(await preference.inputValue(),'toast');
        for (const mode of ['none','system']) {
            await preference.selectOption(mode);
            add('Setting '+mode);
            const loaded=page.waitForResponse(previewRead);
            await wake();
            await loaded;
            await page.waitForTimeout(140);
            assert.equal(await notice.count(),0,'No duplicate toast for '+mode);
            assert(messages[0].unopened);
        }
        await page.reload();
        assert.equal(await preference.inputValue(),'system');
        await preference.selectOption('toast');
        const older = await page.evaluate(()=>sessionStorage.getItem('sohub.inbox.v1'));
        add('Across settings');
        messages[0].image=true;
        await wake();
        await page.waitForFunction(old=>{
            const saved = sessionStorage.getItem('sohub.inbox.v1');
            return saved && saved !== old;
        },older,{timeout:15000});
        await notice.waitFor();
        assert.equal(await page.getByText('Across settings').count(),0);
        assert.equal(await open.locator('svg').getAttribute('data-use'),'download');
        assert(await page.evaluate(()=>!!sessionStorage.getItem('sohub.inbox.v1') &&
            !JSON.stringify([localStorage,sessionStorage]).includes('Across settings')));
        if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/inbox-settings.png'});
        gate=pause();
        // The first read of the preview key is refused. The preview still appears while the history loads.
        refuseKey = true;
        await open.click();
        await provisional.getByText('Across settings').waitFor();
        assert.equal(await provisional.locator('img,button,a').count(),0);
        assert.equal(await page.evaluate(()=>active.point.id),b);
        assert.equal(unopened().length,4);
        if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/inbox-preview.png'});
        gate.resume();
        await page.locator('#history article').last().waitFor();
        await page.locator('#back:not([data-new])').waitFor();
        assert.equal(unopened().length,0);
        await page.locator('#back').click();
        await page.locator('button[data-view=devices]').click();
        add('From devices');
        await wake();
        await notice.waitFor();
        assert.equal(await page.evaluate(()=>view),'devices');
        await open.click();
        await page.locator('#history').getByText('From devices').waitFor();
        assert.equal(await page.evaluate(()=>active.point.id),b);
        await page.locator('#back:not([data-new])').waitFor();
        await page.locator('#back').click();
        await page.locator('nav [data-view=contacts]').click();
        await rows.first().click();
        missing=true;
        add('Withdrawn peer');
        const lookup=page.waitForResponse(r=>r.url().includes('contacts.list.v1?') && r.url().includes('limit=100')
            && !new URL(r.url()).searchParams.has('filed'));
        await wake();
        await lookup;
        assert.equal(await notice.count(),0);
        missing=false;
        prefetchGate=pause();
        add('Across sleep');
        const asleep = page.waitForRequest(previewRead);
        await wake();
        await asleep;
        await page.evaluate(()=>{
            Object.defineProperty(document,'hidden',{value:true,configurable:true});
            document.dispatchEvent(new Event('visibilitychange'));
        });
        const late=page.waitForResponse(previewRead);
        prefetchGate.resume();
        await late;
        const fresh=page.waitForResponse(previewRead);
        await page.evaluate(()=>{
            delete document.hidden;
            document.dispatchEvent(new Event('visibilitychange'));
        });
        await wake();
        await fresh;
        await page.waitForFunction(()=>!!sessionStorage.getItem('sohub.inbox.v1'));
        assert.equal(await notice.count(),0,'Do not resurrect a stale notification');
        assert.equal(await draft.inputValue(),'Private draft A');
        assert(unopened().length>0);
        console.log('Suspended preview reread after wake, draft and unread retained');
        // A late request stays in the history and generates no call to action.
        missing=false;
        assert.equal(await notice.count(),0);
        for (const lifecycle of [{resolution:'closed'},{answered_by:key()},{superseded:true},
            {question_until:new Date(Date.now()-60000).toISOString()}]) {
            add('Retired');
            messages[0].lifecycle=lifecycle;
            const loaded=page.waitForResponse(async response=>previewRead(response) &&
                (await response.json()).result.items[0]?.id===messages[0].message_id);
            await wake();
            await loaded;
            await page.waitForTimeout(120);
            assert.equal(await notice.count(),0,JSON.stringify(lifecycle));
        }
        for (const state of ['running','waiting','completed']) {
            add('Update '+state);
            messages[0].operation={state};
            const ready=page.waitForResponse(previewRead);
            await wake();
            await ready;
            if (state==='completed') {
                await notice.waitFor();
                await notice.locator('button').last().click();
            } else {
                await page.waitForTimeout(150);
                assert.equal(await notice.count(),0,'Silent operation '+state);
            }
            assert(messages[0].unopened);
        }
        // The losing tab must not interpret a definitive conflict as a
        // receipt with a lost response (the earlier Second reply B case).
        add('Other tab won');
        const conflict=page.waitForResponse(r=>r.status()===404 && r.url().endsWith('messages.receive.v1'));
        await wake();
        await conflict;
        await page.waitForResponse(r=>r.url().includes('messages.inbox.v1?'));
        await page.waitForTimeout(1200);
        assert.equal(await notice.count(),0);
        add('Decision outside window');
        const urgent=messages[0];
        urgent.alert='reply';
        urgent.image=true;
        urgent.lifecycle={question_until:new Date(Date.now()+90000).toISOString()};
        for(let i=0;i<5;i++){
            add('Quiet '+i);
            messages[0].operation={state:'running'};
        }
        const probe=page.waitForResponse(r=>new URL(r.url()).searchParams.get('message_id')===urgent.message_id);
        await wake();
        await probe;
        await notice.waitFor();
        assert.equal(await open.locator('svg').getAttribute('data-use'),'actions');
        assert.equal(await notice.count(),1);
        await notice.locator('button').last().click();
        for(const withdrawn of [true,false]){
            await page.evaluate(()=>{
                const modal=document.createElement('dialog');
                modal.id='testModal';
                modal.append(document.createElement('input'));
                document.body.append(modal);
                modal.showModal();
            });
            add('Action under dialog');
            const row=messages[0];
            row.lifecycle={question_until:new Date(Date.now()+90000).toISOString()};
            const ready=page.waitForResponse(previewRead);
            await wake();
            await ready;
            await page.waitForTimeout(250);
            assert.equal(await notice.count(),0);
            if(withdrawn) row.lifecycle.resolution='closed';
            const check=page.waitForResponse(r=>new URL(r.url()).searchParams.get('message_id')===row.message_id);
            await page.evaluate(()=>{
                const modal=document.querySelector('#testModal');
                modal.close();
                setTimeout(()=>modal.remove(),200);
            });
            await check;
            if(withdrawn){
                await page.waitForTimeout(250);
                assert.equal(await notice.count(),0);
            } else {
                await notice.waitFor();
                assert.equal(await open.locator('svg').getAttribute('data-use'),'actions');
                const target=page.waitForRequest(r=>new URL(r.url()).searchParams.get('message_id')===row.message_id);
                await open.click();
                await target;
                await page.waitForFunction(id=>active?.highlight?.id===id,row.message_id);
                assert.equal(await page.evaluate(()=>active.point.id),b);
                await page.locator('#back').click();
                await rows.first().click();
                await page.waitForFunction(()=>document.querySelector('#draft').value==='Private draft A');
            }
        }
        // Withdrawal between displaying a toast and tapping it must not
        // paint a single warm row for a contact absent from the directory.
        add('Removed before tap');
        await wake();
        await notice.waitFor();
        missing=true;
        const revalidation=page.waitForResponse(r=>r.url().includes('contacts.list.v1?')
            && new URL(r.url()).searchParams.get('contact_point_id')===b);
        await open.click();
        await revalidation;
        await page.waitForFunction(()=>!active && !history.state?.notice);
        assert.equal(await page.locator('#history').getByText('Removed before tap').count(),0);
        assert(await page.locator('#directory').isHidden());
        assert(await page.locator('#noticeStatus').isVisible());
        missing=false;
        await page.locator('#noticeReturn').click();
        await rows.first().click();
        await page.waitForFunction(()=>document.querySelector('#draft').value==='Private draft A');
        // One suspended inbox GET cannot hold the device-wide indicator after wake.
        pausedInbox=pause();
        await wake();
        for(let i=0;!pausedInbox.held && i<60;i++) await page.waitForTimeout(50);
        assert(pausedInbox.held);
        await page.evaluate(()=>{
            Object.defineProperty(document,'hidden',{value:true,configurable:true});
            document.dispatchEvent(new Event('visibilitychange'));
        });
        add('Waiting on the other thread');
        const arrived=page.waitForRequest(req=>req.url().endsWith('messages.receive.v1')
            && req.postDataJSON().input.delivery_id===messages[0].id,{timeout:3500});
        await page.evaluate(()=>{
            delete document.hidden;
            document.dispatchEvent(new Event('visibilitychange'));
        });
        await arrived;
        await page.waitForFunction(()=>document.querySelector('#back').hasAttribute('data-new'));
        pausedInbox.resume();
        await page.waitForTimeout(180);
        assert(await page.locator('#back[data-new]').count());
        assert.equal(await draft.inputValue(),'Private draft A');
        console.log('A pre-sleep inbox read cannot delay the new receipt or clear its indicator');
        // A delayed response must not reintroduce a notice or storage after revocation.
        missing=false;
        prefetchGate=pause();
        add('Late result');
        const fetching=page.waitForRequest(previewRead);
        await wake();
        await fetching;
        revoked=true;
        await wake();
        await page.locator('.accessEnded').waitFor();
        const completed=page.waitForResponse(previewRead);
        prefetchGate.resume();
        await completed;
        await page.waitForTimeout(100);
        assert.equal(await notice.count(),0);
        assert.equal(await provisional.count(),0);
        assert.equal(await page.evaluate(()=>sessionStorage.getItem('sohub.inbox.v1')),null);
        assert.equal(events.length,new Set(events.map(event=>event.join('/'))).size);
        assert.deepEqual(errors,[]);
        console.log('Other conversations: filtered list, drafts, settings, devices, unread previews, silent imports and withdrawal passed.');
    } finally { pausedInbox?.resume(); gate?.resume(); prefetchGate?.resume(); await page.close(); }
};
