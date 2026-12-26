// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function thread(context, base) {
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    const errors = [];
    page.on('pageerror',err=>errors.push(err.message));
    const id = () => crypto.randomUUID();
    const until = new Date(Date.now()+3600000).toISOString();
    const previous = id(), current = id(), unrelated = id();
    const point = key => ({id:key,name:'Studio',capabilities:['text.receive.v1'],session_until:until});
    const message = (key,text) => ({id:id(),contact_point_id:key,content:{text},direction:'incoming',
        created_at:new Date().toISOString(),deliveries:[{state:'received'}]});
    const older = message(previous,'Past answer'), latest = message(current,'New answer');
    const offer = {id:id(),name:'Studio',renewal:true,until};
    let sent = 0, polls = 0, granted = true, probes = 0;
    await page.route(base+'/app/',route=>{
        if (!route.request().headers()['x-sohub-check']) return route.continue();
        probes++;
        return route.fulfill({status:204});
    });
    await page.route(base+'/app/connect',async route=>{
        const request=route.request();
        if (request.method()==='POST') {
            assert.equal(request.postData(),offer.id+' default');
            sent++;
            return route.abort();
        }
        if (request.headers()['x-sohub-offer']!==offer.id) return route.fulfill({json:{offer:sent?null:offer}});
        polls++;
        if (polls===1) return route.fulfill({status:503});
        if (polls===2) return route.fulfill({json:{connection:'approved'}});
        return route.fulfill({json:{connection:'linked',contact:current}});
    });
    await page.route(base+'/app/v1/**',r=>{
        const url=new URL(r.request().url());
        let result={items:[]};
        if (url.pathname.endsWith('contacts.list.v1')) {
            assert.equal(url.searchParams.get('sessions'),'continuous');
            result.items=[point(unrelated),point(sent?current:previous)];
        }
        if (url.pathname.endsWith('messages.list.v1')) {
            assert.equal(url.searchParams.get('contact_point_id'),current);
            const cursor=url.searchParams.has('cursor');
            const first=granted && !cursor && url.searchParams.get('limit')==='1';
            result={session_until:until,history_scope:granted?'both':'current',
                items:!granted || first ? [latest] : cursor ? [older] : [latest,older],next_cursor:first?'page':undefined};
        }
        return r.fulfill({json:{result}});
    });
    try {
        await page.goto(base+'/app/');
        await page.evaluate(()=>window.dispatchEvent(new Event('online')));
        const button=page.locator('#connection button');
        await button.waitFor();
        for (const width of [320,390,430]) {
            await page.setViewportSize({width,height:740});
            assert(await button.evaluate(b=>{
                const card=b.parentNode, style=getComputedStyle(card);
                return Math.abs(b.offsetWidth-card.clientWidth+parseFloat(style.paddingLeft)+parseFloat(style.paddingRight))<2
                    && b.offsetHeight>=44 && document.documentElement.scrollWidth<=innerWidth;
            }));
            if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/renew'+width+'.png'});
        }
        await button.tap();
        await page.locator('#connection [role=status]').getByText(/Vérification/).waitFor();
        await page.reload();
        await page.getByText('New answer',{exact:true}).waitFor();
        assert.equal(await page.evaluate(()=>active.point.id),current);
        assert.equal(sent,1);
        assert(polls>=3);
        // The authorized supplement already covers this two-row conversation.
        await page.getByText('Past answer',{exact:true}).waitFor();
        const allowed = await page.evaluate(()=>active.history.map(item=>canReply(active,item)));
        assert.deepEqual(allowed,[false,true]);
        assert.equal(await page.locator('.sessionBoundary').count(),2);
        await page.setViewportSize({width:320,height:740});
        const display = await page.evaluate(()=>{
            const previous = active.history;
            const missing = Array.from({length:4},()=>({id:crypto.randomUUID(), direction:'incoming',
                earlier:previous[0].earlier, replyTo:previous[0].id, state:'expired'}));
            const queued = {id:crypto.randomUUID(),direction:'outgoing',text:'Previous',state:'transmitted',queuedAt:'then'};
            const guide = {id:crypto.randomUUID(),direction:'outgoing',text:'Next',state:'recorded',timing:'steer'};
            active.history = [...missing,...previous,queued,guide];
            renderChat();
            const notes = [...document.querySelectorAll('#history .missingHistory')].filter(n=>n.getClientRects().length);
            const thread = document.querySelector('#history');
            const bubble = [...thread.querySelectorAll('.incoming:has(.sessionBoundary)')].at(-1);
            const date = bubble.querySelector('.sessionBoundary');
            const left = date.getBoundingClientRect().left;
            bubble.style.setProperty('--drag','20px');
            const checks = [notes.length===1 && notes[0].offsetWidth===thread.clientWidth,
                Math.abs(date.getBoundingClientRect().left-left)<.1 && thread.scrollWidth===thread.clientWidth, !document.querySelector('#history').innerText.includes(t.undelivered),
                deliveryLabel(guide,active)===t.guideBehind];
            queued.startedAt='now';
            checks.push(deliveryLabel(guide,active)===t.guidePending);
            active.history = previous;
            renderChat();
            return checks;
        });
        assert.deepEqual(display,[true,true,true,true,true]);
        await page.setViewportSize({width:430,height:740});
        console.log('Missing archived bodies grouped without false failure, queued guidance distinguished');
        if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/renewed.png'});
        const before=probes;
        await page.evaluate(()=>{
            const old=new BroadcastChannel('sohub-view');
            old.postMessage({view:'old-tab'});
            old.close();
        });
        await page.waitForTimeout(250);
        assert(probes>before);
        assert(await page.locator('#draft').isVisible());
        granted=false;
        await page.evaluate(()=>syncHistory(false,true));
        assert.equal(await page.locator('.sessionBoundary').count(),0);
        assert.equal(await page.getByText('Past answer',{exact:true}).count(),0);
        // A replaced contact can disappear from the directory while its old
        // read-only view is still open. A look-alike never receives the draft.
        await page.locator('#draft').fill('Never send this draft');
        await page.waitForFunction(()=>active.savedDraft==='Never send this draft');
        const replacement=id();
        let same=false;
        await page.route(base+'/app/v1/**',r=>{
            const url=new URL(r.request().url());
            if (url.pathname.endsWith('contacts.list.v1')) return r.fulfill({json:{result:{
                items:[point(unrelated),point(replacement)]}}});
            if (url.pathname.endsWith('messages.list.v1')) {
                const old=url.searchParams.get('contact_point_id')===current;
                const result=old ? {archived_at:new Date().toISOString(),items:[],
                    successor_id:same?replacement:undefined} : {session_until:until,items:[]};
                return r.fulfill({json:{result}});
            }
            return r.fallback();
        });
        await page.evaluate(()=>syncHistory(false,true));
        assert.equal(await page.evaluate(()=>active.point.id),current);
        assert(await page.locator('#draft').isHidden());
        same=true;
        await page.evaluate(()=>syncHistory(false,true));
        await page.waitForFunction(id=>active?.point.id===id && active.initialized,replacement);
        assert(await page.locator('#draft').isEditable());
        assert.equal(await page.evaluate(()=>history.state.contact),replacement);
        assert.equal(await page.locator('#draft').inputValue(),'');
        assert.equal(await page.locator('.retainedDraft p').textContent(),'Never send this draft');
        assert.equal(await page.evaluate(()=>active.queue.length),0);
        assert.equal(sent,1);
        console.log('Open archive followed only its verified replacement without another connection prompt');
        await page.locator('#back').click();
        await page.locator('#directory').waitFor();
        let available=true;
        const closing={...offer,id:id(),until:new Date(Date.now()+61300).toISOString()};
        await page.route(base+'/app/connect',async route=>{
            if (route.request().method()==='POST') {
                available=false;
                await new Promise(resolve=>setTimeout(resolve,1900));
                return route.fulfill({status:403});
            }
            return route.fulfill({json:{offer:available?closing:null}});
        });
        await page.evaluate(()=>window.dispatchEvent(new Event('online')));
        await button.tap();
        await page.waitForTimeout(1400);
        assert(await button.isVisible() && await button.isDisabled());
        const refusal = page.locator('#connectionOutcome').getByText(/non confirmée/);
        await refusal.waitFor();
        await page.evaluate(()=>load(false,true));
        assert(await refusal.isVisible());
        await page.evaluate(()=>load());
        assert(await refusal.isVisible());
        assert.deepEqual(errors,[]);
        console.log('Full-width renewal, lost response, automatic exact selection, archive withdrawal and stale tab passed.');
    } finally { await page.close(); }
};
