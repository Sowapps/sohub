// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

module.exports = async function reviewPlan(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(6000);
    const errors=[], writes=[], history=[], interactions=[];
    page.on('pageerror',err=>errors.push(err.message));
    const point={id:crypto.randomUUID(),name:'Review studio',capabilities:['text.receive.v1']};
    const other={...point,id:crypto.randomUUID(),name:'Other studio'};
    let hold, release, recorded=false, envelope, unopened=false;
    const receipts=[], lookups=[];
    let decision;
    const rows=Array.from({length:50},(_,i)=>({id:crypto.randomUUID(),contact_point_id:point.id,
        direction:'incoming',created_at:new Date(Date.now()-i*60000).toISOString(),
        content:{text:'Update '+i+' '+ 'Text '.repeat(60)},deliveries:[{state:'received'}]}));
    const plan=rows[18], expired=new Date(Date.now()-60000).toISOString();
    for (const index of [10,32]) {
        rows[index].content={text:'Question',form:[{id:'one',kind:'text',required:true,label:'Choice '+index}]};
        rows[index].question_until=expired;
    }
    plan.content={text:'Proposal',form:[{id:'decision',kind:'single',required:true,label:'Plan Mobile · version 1',options:['GO'],
        plan:{key:'Mobile',version:1,title:'Review a build',progress:'0–100%',duration:'10 min',
            lots:[{name:'Review',result:'Preview',duration:'10 min'}]}}]};
    plan.question_until=new Date(Date.now()+3600000).toISOString();
    await page.route(base+'/app/v1/**',async route=>{
        const request=route.request(), url=new URL(request.url()), p=url.searchParams;
        if (url.pathname.endsWith('messages.inbox.v1')) {
            return route.fulfill({json:{result:{items:envelope?[envelope]:[],unopened}}});
        }
        if (url.pathname.endsWith('messages.receive.v1')) {
            const body=request.postDataJSON();
            receipts.push(body.input);
            assert.equal(body.expected_revision,envelope.revision);
            assert.equal(body.input.delivery_id,envelope.id);
            assert.equal(body.input.presentation,'deferred');
            recorded=false;
            envelope=null;
            unopened=true;
            return route.abort();
        }
        if (request.method()!=='GET') {
            decision=request.postDataJSON();
            writes.push(decision.input);
            return route.abort(); // Lost response must never result in a second GO.
        }
        let result={items:[]};
        if (url.pathname.endsWith('messages.get.v1') && p.has('original_request_id')) {
            lookups.push(p.get('original_request_id'));
            if (lookups.length===1) return route.fulfill({status:404,json:{error:{code:'not_found'}}});
            result={...decision.input,id:crypto.randomUUID(),contact_point_id:point.id,
                deliveries:[{state:'recorded'}],created_at:new Date().toISOString()};
        }
        if (url.pathname.endsWith('messages.get.v1') && p.get('message_id')===plan.id) result=plan;
        if (url.pathname.endsWith('contacts.list.v1')) result.items=[point,other];
        if (url.pathname.endsWith('messages.list.v1')) {
            const start=Number(p.get('cursor')), limit=Number(p.get('limit'));
            result.history_scope='authorized';
            if (p.get('contact_point_id')===other.id) {
                result.items=[{...rows[0],id:crypto.randomUUID(),contact_point_id:other.id,content:{text:'Other thread'}}];
            } else if (p.has('message_id')) {
                assert.equal(limit,1);
                result.items=rows.filter(row=>row.id===p.get('message_id'));
            } else if (p.get('category')==='interactions') {
                assert.deepEqual(history.slice(0,2),[[0,1],[1,4]]);
                interactions.push([p.get('contact_point_id'),p.get('sessions'),start,limit]);
                if (hold) await hold;
                result.items=rows.filter(item=>item.content.form && !(recorded && item===plan)).slice(start,start+limit);
            } else {
                history.push([start,limit]);
                result.items=rows.slice(start,start+limit);
                result.next_cursor=String(start+limit);
            }
        }
        await route.fulfill({json:{result}});
    });
    await page.route(base+'/app/opened',async route=>{
        assert.equal(route.request().postData(),point.id+' '+rows[0].id);
        unopened=false;
        await route.fulfill({status:204});
    });
    try {
        await page.goto(base+'/app/');
        await page.getByText(point.name,{exact:true}).first().tap();
        await page.waitForFunction(()=>active.initialized && !active.syncing && active.history.length===5);
        const log=page.locator('#history'), shortcut=log.locator('.reviewPlan');
        const panel=page.locator('#threadDrawer'), detail=panel.locator('.drawerDetail');
        await shortcut.waitFor();
        assert.equal(await shortcut.innerText(),'Revoir le plan · Review a build');
        assert.equal(await log.locator('.planCard').count(),0);
        assert.deepEqual(history.slice(0,2),[[0,1],[1,4]]);
        assert.deepEqual(interactions,[[point.id,'continuous',0,12]]);
        // Wait for the inserted shortcut to be positioned before recording the anchor.
        await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
        const position=await log.evaluate(node=>node.scrollTop);
        await shortcut.tap();
        await detail.locator('.planCard[data-state=open]').waitFor();
        assert.deepEqual(await detail.locator('button:visible').allTextContents(),['GO']);
        await panel.locator('.drawerBack').tap();
        await panel.getByText(copy.expired,{exact:true}).nth(1).waitFor();
        assert.equal(await panel.locator('.drawerMessage').count(),3);
        await panel.getByText('Choice 10',{exact:true}).tap();
        await detail.locator('[data-state=expired]').waitFor();
        assert.equal(await detail.locator('.questionSend:visible:disabled').count(),1);
        await page.keyboard.press('Escape');
        await panel.waitFor({state:'hidden'});
        // Closing the sheet restores focus and resizes the composer.
        await page.waitForFunction(value=>document.querySelector('#history').scrollTop===value,position,{timeout:3000});
        assert.equal(await log.evaluate(node=>node.scrollTop),position);
        assert.equal(await log.locator('article').count(),5);
        assert.deepEqual(writes,[]);
        await shortcut.tap();
        const approve=detail.getByRole('button',{name:'GO',exact:true});
        // After a swipe Chromium can omit the synthetic click. The completed tap still counts.
        await approve.evaluate(node=>node.addEventListener('click',event=>event.stopImmediatePropagation(),
            {capture:true,once:true}));
        await approve.tap();
        await detail.locator('[data-state=unconfirmed]').waitFor();
        await page.keyboard.press('Escape');
        await panel.waitFor({state:'hidden'});
        await page.evaluate(()=>syncHistory(false,true));
        assert(await shortcut.isHidden());
        await page.locator('#openDrawer').tap();
        await panel.getByText('Review a build',{exact:true}).tap();
        await detail.locator('[data-state=unconfirmed]').waitFor();
        assert(await detail.locator('.questionSend').isHidden());
        assert.equal(writes.length,1);
        assert.equal(writes[0].in_reply_to,plan.id);
        assert.deepEqual(writes[0].content.answers,[{id:'decision',values:['GO']}]);
        assert(history.slice(2).every(([start,size])=>!start && size===5));
        const verify=detail.locator('.questionCheck');
        await verify.tap();
        await detail.getByText(copy.noProof,{exact:true}).waitFor();
        assert(await detail.locator('.questionSend').isHidden());
        await verify.tap();
        await detail.getByText(copy.planApproved,{exact:true}).waitFor();
        assert.deepEqual(lookups,[decision.request_id,decision.request_id]);
        assert.equal(writes.length,1);
        assert(await detail.locator('.questionSend').isDisabled());

        // A fresh visit cannot revive an expired decision. Opening the list
        // and its detail is still possible and sends no new message.
        plan.question_until=expired;
        await page.reload();
        await page.waitForFunction(()=>active?.initialized && !active.syncing && active.history.length===5);
        await page.locator('#openDrawer').tap();
        await panel.getByText('Review a build',{exact:true}).tap();
        await detail.locator('.planCard[data-state=expired]').waitFor();
        assert.equal(await detail.locator('.questionSend:visible:disabled').count(),1);
        await panel.locator('.drawerBack').tap();
        await panel.getByRole('checkbox',{name:copy.drawerPending}).check();
        await panel.getByText(copy.drawerNoPending,{exact:true}).waitFor();
        assert.equal(await panel.locator('.drawerMessage:visible').count(),0);
        await page.keyboard.press('Escape');
        await panel.waitFor({state:'hidden'});
        assert.equal(await shortcut.count(),0);

        // A preview remains legible from either entry. The plan itself is
        // sufficient to prevent a GO even before closure metadata arrives.
        const preview=structuredClone(plan);
        preview.id=crypto.randomUUID();
        preview.question_until=point.session_until || new Date(Date.now()+3600000).toISOString();
        delete preview.answered_by;
        const reason='Consultation uniquement. Demande une mise à jour.';
        Object.assign(preview.content.form[0],{label:'Plan Reserve · version 1'});
        Object.assign(preview.content.form[0].plan,{key:'Reserve',title:'Night work',preview:reason,schedule_unavailable:{time:'23:00',reason:'No local wake'}});
        const original=rows[1];
        rows[1]=preview;
        await page.reload();
        const checkPreview=async root=>{
            const card=root.locator('.planCard').filter({hasText:'Night work'});
            await card.getByText(copy.planPreview,{exact:true}).waitFor();
            const go=card.getByRole('button',{name:'GO',exact:true});
            assert(await go.isVisible() && await go.isDisabled());
            await go.evaluate(el=>el.click());
            const schedule=card.getByRole('button',{name:'Programmer à 23 h'});
            assert(await schedule.isVisible() && await schedule.isDisabled());
            await schedule.evaluate(el=>el.click());
            await card.getByText('No local wake',{exact:true}).waitFor();
            assert.equal(await card.locator('.questionStatus').innerText(),reason);
            assert((await card.locator('.questionStatus').boundingBox()).y>(await go.boundingBox()).y);
        };
        await checkPreview(log);
        preview.resolution='closed';
        preview.question_until=expired;
        await page.locator('#openDrawer').tap();
        const row=panel.locator('.drawerMessage').filter({hasText:'Night work'});
        await row.getByText(copy.planPreview,{exact:true}).waitFor();
        await row.tap();
        await checkPreview(detail);
        assert.equal(writes.length,1);
        rows[1]=original;
        // A keyboard decision closes the same off-screen card without a phone answer.
        plan.question_until=new Date(Date.now()+3600000).toISOString();
        await page.reload();
        await page.waitForFunction(()=>active?.initialized && !active.syncing && active.history.length===5);
        await shortcut.tap();
        await detail.locator('.planCard[data-state=open]').waitFor();
        plan.resolution='handled';
        await page.evaluate(()=>document.dispatchEvent(new Event('sohub-change')));
        await detail.locator('.planCard[data-state=handled]').waitFor();
        assert.equal(await detail.locator('button:visible:disabled').count(),1);
        assert.equal(await detail.locator('button:visible:enabled').count(),0);
        await detail.locator('.questionSend').evaluate(button=>button.click());
        await page.keyboard.press('Escape');
        await panel.waitFor({state:'hidden'});
        assert.equal(await shortcut.count(),0);
        assert.equal(writes.length,1);
        delete plan.resolution;
        // The channel may be disconnected throughout sleep. With the detail
        // visible, a newer revision must retire the action on wake as well.
        await page.reload();
        await page.waitForFunction(()=>active?.initialized && !active.syncing && active.history.length===5);
        await shortcut.tap();
        await detail.locator('.planCard[data-state=open]').waitFor();
        await panel.locator('.drawerMessage').nth(2).waitFor({state:'attached'});
        await page.evaluate(()=>{
            Object.defineProperty(document,'hidden',{value:true,configurable:true});
            document.dispatchEvent(new Event('visibilitychange'));
        });
        plan.superseded=true;
        await page.evaluate(()=>{
            delete document.hidden;
            document.dispatchEvent(new Event('visibilitychange'));
        });
        await detail.locator('.planCard[data-state=aside]').waitFor({timeout:3000});
        assert.equal(await detail.locator('button:visible:disabled').count(),1);
        assert.equal(await detail.locator('button:visible:enabled').count(),0);
        await detail.locator('.questionSend').evaluate(button=>button.click());
        await panel.locator('.drawerBack').tap();
        await panel.getByText(copy.planAside,{exact:true}).waitFor();
        await panel.getByRole('checkbox',{name:copy.drawerPending}).check();
        await panel.getByText(copy.drawerNoPending,{exact:true}).waitFor();
        await page.keyboard.press('Escape');
        await panel.waitFor({state:'hidden'});
        assert.equal(writes.length,1);
        delete plan.superseded;
        // The interactions page and the open drawer both predate a receipt
        // for an older plan. Its response is lost, with no second push.
        recorded=true;
        await page.reload();
        await page.waitForFunction(()=>active?.planPage?.states && !active.syncing && active.history.length===5);
        await page.locator('#openDrawer').tap();
        await panel.getByText('Choice 10',{exact:true}).waitFor();
        const title=panel.getByText('Review a build',{exact:true});
        assert.equal(await title.count(),0);
        assert.equal(await shortcut.count(),0);
        envelope={id:crypto.randomUUID(),message_id:plan.id,contact_point_id:point.id,revision:1,text:'Private envelope'};
        await page.evaluate(()=>document.dispatchEvent(new Event('sohub-change')));
        await title.waitFor({timeout:3500});
        await page.locator('#back[data-new]').waitFor({state:'attached'});
        assert.equal(unopened,true);
        assert.equal(await page.getByText('Private envelope',{exact:true}).count(),0);
        await page.keyboard.press('Escape');
        await panel.waitFor({state:'hidden'});
        await shortcut.waitFor({timeout:3500});
        await page.waitForFunction(()=>!document.querySelector('#back[data-new]'));
        assert.equal(unopened,false);
        assert.equal(receipts.length,1);
        assert.equal(await log.locator('article').count(),5);
        assert.equal(writes.length,1);
        // Do not surface an active decision returned after switching contacts.
        plan.question_until=new Date(Date.now()+3600000).toISOString();
        hold=new Promise(resolve=>{release=resolve;});
        const probe=page.waitForRequest(req=>new URL(req.url()).searchParams.get('category')==='interactions');
        await page.reload();
        const pending=await probe;
        await page.locator('#back').tap();
        await page.getByText(other.name,{exact:true}).first().tap();
        await log.getByText('Other thread',{exact:true}).waitFor();
        release();
        await (await pending.response()).finished();
        await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
        assert.equal(await shortcut.count(),0);
        assert.equal(writes.length,1);
        assert.deepEqual(errors,[]);
        console.log('Five recent messages, off-page plan, expired questions and lost GO receipt passed');
    } finally { release?.(); await page.close(); }
    await startChoice(context,base);
};

// Two mutually exclusive decisions. Neither can be replayed after an uncertain send.
async function startChoice(context,base) {
    const page=await context.newPage(), writes=[], checks=[], errors=[];
    page.setDefaultTimeout(7500);
    page.on('pageerror',error=>errors.push(error.message));
    const point={id:crypto.randomUUID(),name:'Plan studio',capabilities:['text.receive.v1']};
    function offer(version,extra={},options=['GO','GON']) {
        const key='Start'+version, plan={key,version,title:key,progress:'50 %',duration:'15 min',
            lots:[{name:'Review',result:'Findings',duration:'15 min'}],...extra};
        return {id:crypto.randomUUID(),contact_point_id:point.id,direction:'incoming',created_at:new Date().toISOString(),
            question_until:new Date(Date.now()+3600000).toISOString(),deliveries:[{state:'received'}],
            content:{text:key,form:[{id:'decision',label:'Plan '+key+' · version '+version,
                kind:'single',required:true,options,plan}]}};
    }
    const night=offer(1,{night_start:'23:00'}),now=offer(2,{night_start:'23:00'}),legacy=offer(3);
    const rows=[night,now,legacy,offer(4,{night_start:'23:00',preview:'Read'}),offer(5,{night_start:'23:00'},['GO'])];
    let release;
    await page.route(base+'/app/v1/**',async route=>{
        const request=route.request(), url=new URL(request.url());
        let result={items:[]};
        if (url.pathname.endsWith('contacts.list.v1')) result.items=[point];
        if (url.pathname.endsWith('messages.list.v1')) result.items=rows;
        if (url.pathname.endsWith('messages.send.v1')) {
            writes.push(request.postDataJSON());
            await new Promise(resolve=>{release=resolve;});
            return route.abort();
        }
        if (url.pathname.endsWith('messages.get.v1')) {
            const intent=writes.at(-1);
            checks.push(url.searchParams.get('original_request_id'));
            result={...intent.input,id:crypto.randomUUID(),contact_point_id:point.id,
                deliveries:[{state:'recorded'}],created_at:new Date().toISOString()};
        }
        return route.fulfill({json:{result}});
    });
    try {
        await page.setViewportSize({width:320,height:680});
        await page.goto(base+'/app/');
        await page.locator('#rows button').first().click();
        await page.waitForFunction(()=>active.initialized);
        const cards=page.locator('#history .planCard');
        const card=n=>cards.filter({hasText:'Start'+n});
        await card(1).waitFor();
        assert.equal(await cards.count(),3);
        assert.deepEqual(await card(3).locator('.questionSend').allTextContents(),['GO']);
        for (const [row,value,n] of [[night,'GON',1],[now,'GO',2]]) {
            const current=card(n);
            assert.deepEqual(await current.locator('.questionSend').allTextContents(),[copy.planNow,copy.planNight]);
            assert(await current.evaluate(node=>node.scrollWidth<=node.clientWidth+1));
            const selected=current.getByRole('button',{name:n===1?copy.planNight:copy.planNow,exact:true});
            const sent=page.waitForRequest(request=>request.url().includes('messages.send.v1'));
            await selected.tap();
            await sent;
            assert.equal(await current.locator('.questionSend:disabled').count(),2);
            await current.locator('.questionSend').evaluateAll(nodes=>nodes.forEach(node=>node.click()));
            assert.equal(writes.length,n);
            assert.equal(writes.at(-1).input.in_reply_to,row.id);
            assert.deepEqual(writes.at(-1).input.content.answers,[{id:'decision',values:[value]}]);
            assert.equal(writes.at(-1).input.content.text,'Plan Start'+n+' · version '+n+': '+JSON.stringify(value));
            if (n===1) await current.getByText(copy.planNightPending,{exact:true}).waitFor();
            release();
            await current.locator('.questionCheck:visible').waitFor();
            assert.equal(await current.locator('.questionSend:visible').count(),0);
            await current.locator('.questionCheck').click();
            await current.getByText(n===1?copy.planNightSent:copy.planApproved,{exact:true}).waitFor();
            assert.equal(await current.locator('.questionSend:disabled').count(),2);
            assert.equal(writes.length,n);
            assert.deepEqual(checks,writes.map(write=>write.request_id));
            if (n===1) assert.equal(await page.evaluate(()=>!!active.ongoing),false);
        }
        assert.deepEqual(errors,[]);
    } finally { release?.(); await page.close(); }
}
