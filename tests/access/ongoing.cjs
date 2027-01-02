// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const openScreen = require('./browser-open.cjs');
const assert=require('node:assert/strict');
const t=require('../../web/locales/fr.json');

module.exports=async function ongoingTest(context,base) {
    const page=await context.newPage(), writes=[], errors=[];
    page.setDefaultTimeout(5000);
    page.on('pageerror',err=>errors.push(err.message));
    const point={name:'Orion',id:crypto.randomUUID(),capabilities:['text.receive.v1']};
    const job={id:crypto.randomUUID(),plan_id:crypto.randomUUID(),title:'Vérification',state:'approved'};
    let paging=false, prompts, otherPage=false, currentWork, pauseRead;
    let ongoing={...job,pending:true};
    const items=[{id:crypto.randomUUID(),contact_point_id:point.id,direction:'incoming',
        created_at:new Date().toISOString(),content:{text:'Départ'},deliveries:[{state:'received'}]}];
    const update=(label,state='running')=>({
        id:crypto.randomUUID(),in_reply_to:job.id,contact_point_id:point.id,direction:'incoming',
        created_at:new Date().toISOString(),content:{text:label+' details',operation:{state,label}},deliveries:[{state:'received'}]});
    items[0].id=job.id;
    items[0].direction='outgoing';
    items[0].content.answers=[{id:'decision',values:['GO']}];
    await page.route(base+'/app/terminal-permission/**',route=>route.fulfill({json:{prompt:null}}));
    await page.route(base+'/app/v1/**',async route=>{
        const req=route.request(), url=new URL(req.url());
        const op=url.pathname.split('/').pop();
        let result={items:[]};
        if(op==='contacts.list.v1' && url.searchParams.get('filed')!=='true') result.items=[point];
        if(op==='messages.list.v1' && url.searchParams.get('contact_point_id')===point.id)
            result={items,history_scope:'same',ongoing};
        if (paging && result.items===items) {
            const start=Number(url.searchParams.get('cursor')||0);
            const end=start+Number(url.searchParams.get('limit'));
            result.items=url.searchParams.has('category') ? [] : items.slice(start,end);
            if (result.items.length && end<items.length) result.next_cursor=String(end);
        }
        if (prompts && result.items===items && url.searchParams.get('category')==='interactions') {
            result.items=prompts;
            if (otherPage) result.next_cursor='unverified';
            if (currentWork!==undefined) result.ongoing=currentWork;
        } else if (result.items===items && pauseRead) {
            const stop=pauseRead;
            pauseRead=null;
            await stop();
        }
        if(op==='messages.send.v1') {
            const payload=req.postDataJSON();
            writes.push(payload.input);
            result={...payload.input,id:crypto.randomUUID(),created_at:new Date().toISOString(),deliveries:[{state:'recorded'}]};
            return route.fulfill({json:{request_id:payload.request_id,result}});
        }
        await route.fulfill({json:{result}});
    });
    try {
        await openScreen(page,base+'/app/',page.locator('#rows .row').first());
        await page.locator('#rows .row').first().tap();
        const status=page.locator('#operationStatus');
        await status.getByText(t.workApproved,{exact:false}).or(page.locator('#operationStatus',{hasText:t.workApproved})).first().waitFor();
        await page.waitForFunction(()=>active.initialized && !active.syncing);
        assert(await status.isDisabled());
        await page.locator('#draft').fill('Ne pas envoyer ce brouillon');
        const first=update('Phase 1');
        const user={...items[0],id:crypto.randomUUID(),content:{text:'Between reports'}};
        const second=update('Phase 2');
        second.content.operation.percent=0;
        items.unshift(second,user,first);
        ongoing={...job,report_id:second.id,state:'running',label:'Phase 2',percent:0};
        await page.evaluate(()=>syncHistory(false,true));
        const reports=page.locator('#history > article.workReport');
        assert.equal(await reports.count(),2,'Two authored reports must stay in the thread');
        assert.equal(await page.locator('#history > #operationStatus').count(),0);
        assert.equal(await reports.first().evaluate(node=>node.nextElementSibling.textContent.includes('Between reports')),true);
        assert.match(await status.innerText(),/Phase 2 · 0 %/);
        const checks=await page.evaluate(()=>{
            const now=Date.now()+clockOffset;
            const chat={point:{activity:{state:'permission',observed_at:new Date(now).toISOString()}},
                ongoing:{...active.ongoing,reported_at:new Date(now-310000).toISOString()}};
            const held=workSummary(chat);
            chat.point.activity.state='working';
            const observed=workSummary(chat);
            chat.point.activity.observed_at=new Date(now-20000).toISOString();
            return [held,observed,workSummary(chat)];
        });
        const age=t.lastReportAge.replace('{minutes}','5');
        assert.deepEqual(checks.map(item=>item.value),[t.activityPermission+' · '+age,t.activityWorking+' · '+age,age]);
        assert.deepEqual(checks.map(item=>item.mode),['waiting','running','stale']);
        const paused=await page.evaluate(()=>{
            const now=Date.now()+clockOffset;
            return workSummary({point:{activity:{state:'idle',observed_at:new Date(now).toISOString()}},
                ongoing:{state:'waiting',label:'En pause',percent:52,reported_at:new Date(now-365000).toISOString()}});
        });
        assert.equal(paused.mode,'waiting');
        assert.equal(paused.value,'En pause · '+t.lastReportAge.replace('{minutes}','6'));
        const size=page.viewportSize();
        await page.setViewportSize({width:320,height:650});
        assert(await page.evaluate(()=>{
            const now=Date.now()+clockOffset;
            const chat={...active,point:{...active.point,activity:{state:'permission',observed_at:new Date(now).toISOString()}},
                ongoing:{...active.ongoing,reported_at:new Date(now-310000).toISOString()}};
            showWork(chat);
            const node=document.querySelector('#operationStatus span');
            const visible=node.scrollHeight<=node.clientHeight && node.scrollWidth<=node.clientWidth &&
                node.getBoundingClientRect().right<=320 && node.clientWidth>0;
            chat.point.activity.state='idle';
            showWork(chat);
            const stopped=node.parentElement.dataset.state==='stale' &&
                getComputedStyle(node.parentElement,'::before').animationName==='none';
            showWork(active);
            return visible && stopped;
        }));
        await page.setViewportSize(size);
        assert(await status.evaluate(node=>node.closest('article').textContent.includes('Phase 2 details')));
        assert(await status.evaluate(node=>{
            node.focus({preventScroll:true});
            renderChat();
            return document.activeElement===node;
        }), 'Preserve keyboard focus on the same live control');
        await status.tap();
        const ask=page.locator('#mediaDialog').getByRole('button',{name:t.askProgress});
        await ask.tap();
        await page.waitForFunction(()=>!active.sending && !active.queue.length);
        assert.equal(await page.locator('#draft').inputValue(),'Ne pas envoyer ce brouillon');
        assert.deepEqual(writes,[{in_reply_to:job.id,content:{type:'text',version:1,text:t.progressRequest}}]);
        const ended=update('Done','completed');
        const wait=update('Refroidissement','waiting');
        delete wait.in_reply_to;
        wait.content.operation.title='Appareil';
        items.unshift(wait,ended);
        ongoing={id:wait.id,report_id:wait.id,title:'Appareil',state:'waiting',label:'Refroidissement'};
        await page.evaluate(()=>syncHistory(false,true));
        assert.equal(await status.innerText(),'Refroidissement');
        assert.equal(await status.getAttribute('title'),'Appareil · Refroidissement');
        assert.equal(await status.getAttribute('data-state'),'waiting');
        const obstacle=update('Refroidissement','blocked');
        obstacle.in_reply_to=wait.id;
        items.unshift(obstacle);
        ongoing={...ongoing,report_id:obstacle.id,state:'blocked'};
        await page.evaluate(()=>syncHistory(false,true));
        assert.equal(await status.innerText(),t.workBlocked+' · Refroidissement');
        assert.equal(await status.getAttribute('title'),'Appareil · '+t.workBlocked+' · Refroidissement');
        const box = await status.boundingBox();
        assert(box.height >= 44 && box.height <= 48, 'Blocked status height: '+box.height);
        assert(box.x >= 0 && box.x+box.width <= size.width);
        assert(await status.locator('span').evaluate(node =>
            node.scrollHeight<=node.clientHeight && node.scrollWidth<=node.clientWidth));
        if (process.env.SOHUB_TEST_SHOTS) {
            await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/current-blocker.png'});
        }
        await page.locator('#attach').tap();
        await ask.waitFor();
        const done=update('Finished','completed');
        done.in_reply_to=wait.id;
        items.unshift(done);
        ongoing=null;
        await page.evaluate(()=>syncHistory(false,true));
        assert(await status.isHidden());
        if (await ask.isVisible()) await ask.tap();
        assert.equal(writes.length,1);
        await page.evaluate(()=>document.querySelector('#mediaDialog').close());
        await page.locator('#back').click();
        await page.locator('#rows .row').first().click();
        await page.waitForFunction(()=>active.initialized && !active.syncing);
        assert.equal(await reports.count(),6,'Closed reports survive re-entry without a live action');
        assert.equal(await reports.locator('#operationStatus').count(),0);
        assert.match(await reports.last().innerText(),/Finished details/);
        // No GO or work report. Observe actual terminal activity without producing a request.
        const sample = (state,client,age=0) => page.evaluate(({state,client,age})=>{
            active.point.activity={state,client,observed_at:new Date(Date.now()+clockOffset-age).toISOString()};
            showActivity();
        }, {state,client,age});
        for (const client of ['codex','claude']) {
            const resume = await page.evaluate(client=>{
                const notices=[];
                const previous=touch.say;
                touch.say=message=>notices.push(message);
                try {
                    for (const state of ['permission','permission','unknown','permission','working','working']) {
                        active.point.activity={state,client,observed_at:new Date(Date.now()+clockOffset).toISOString()};
                        showActivity();
                    }
                } finally { touch.say=previous; }
                return notices;
            },client);
            assert.deepEqual(resume,[t.permissionCleared],'Report the end of one permission prompt once');
            await page.locator('#details').click();
            await page.locator('#sessionDetails').waitFor();
            await page.evaluate(job=>{active.ongoing={...job,pending:true};},job);
            await sample('permission',client);
            assert(await status.isDisabled());
            assert.equal(await status.innerText(),t.workApproved);
            await page.evaluate(job=>{
                active.ongoing={...job,state:'running',label:'Phase 2',percent:40};
                showActivity();
            },job);
            assert.equal(await status.innerText(),t.activityPermission+' · 40 %');
            assert((await status.getAttribute('title')).includes(job.title));
            await page.evaluate(()=>{
                Object.assign(active.ongoing,{state:'waiting',label:'Motif déclaré'});
                showActivity();
            });
            assert.equal(await status.innerText(),'Motif déclaré · 40 %');
            await page.evaluate(()=>Object.assign(active.ongoing,{state:'running',label:'Phase 2'}));
            await sample('working',client);
            assert.equal(await status.innerText(),'Phase 2 · 40 %');
            await page.evaluate(()=>{
                acceptWork(active,{ongoing:null,items:[]});
                showActivity();
            });
            assert(await status.isHidden());
            await sample('thinking',client);
            assert.equal(await status.innerText(),t.activityThinking);
            await sample('working',client);
            assert.equal(await status.innerText(),t.activityWorking);
            await sample('permission',client);
            assert.equal(await status.innerText(),t.activityPermission);
            assert.equal(await status.getAttribute('data-state'),'waiting');
            assert.equal(await page.locator('#history > #operationStatus').count(),1);
            assert(await status.isEnabled());
            await sample('working',client);
            assert.equal(await status.getAttribute('data-state'),'running');
            await sample('idle',client);
            assert(await status.isHidden());
            await sample('working',client,15500);
            assert(await status.isHidden());
            await sample('working',client,14600);
            await status.waitFor({state:'hidden',timeout:2500});
            await sample('unknown',client);
            assert(await status.isHidden());
            await page.evaluate(()=>document.querySelector('#sessionDetails').close());
            for (const state of ['completed','failed','cancelled']) {
                const modes = await page.evaluate(state=>{
                    const time=Date.now()+clockOffset;
                    const point={id:'current',activity:{state:'working',observed_at:new Date(time-1000).toISOString()}};
                    const chat={point};
                    const close=(id,offset)=>({contact_point_id:id,created_at:new Date(time+offset).toISOString(),
                        content:{operation:{state}}});
                    acceptWork(chat,{items:[close('other',300),close('current',0),close('current',-2000)]});
                    const stale=workSummary(chat);
                    point.activity.observed_at=new Date(time+100).toISOString();
                    return [stale,workSummary(chat)?.mode];
                },state);
                assert.deepEqual(modes,[null,'running']);
            }
        }
        assert.equal(writes.length,1);
        // A report outside the last five is available through details only.
        const old=update('Paged work');
        delete old.in_reply_to;
        old.content.operation.title='Export';
        const later=Array.from({length:5},(_,i)=>({...user,id:crypto.randomUUID(),content:{text:'New '+i}}));
        items.splice(0,items.length,...later,old);
        ongoing={id:old.id,report_id:old.id,title:'Export',...old.content.operation};
        paging=true;
        await page.evaluate(()=>syncHistory(false,true));
        assert.equal(await reports.count(),0);
        await page.locator('#details').click();
        await page.locator('#sessionDetails #operationStatus').waitFor();
        assert.equal(await status.innerText(),'Paged work');
        await page.locator('#closeDetails').click();
        await page.locator('#older').click();
        await reports.first().waitFor();
        assert.equal(await reports.count(),1);
        assert.equal(await page.locator('#history > article').count(),6);
        assert.equal(await status.evaluate(node=>node.closest('article')===document.querySelector('#history > article')),true);
        // Refresh with an overlap while the older page is retained. The live
        // control must leave that exact row on closure, without removing it.
        await page.evaluate(()=>syncHistory(false,true));
        assert.equal(await reports.count(),1);
        assert.equal(await reports.locator('#operationStatus').count(),1);
        await page.evaluate(()=>{active.reading=true;});
        const final=update('Paged result','completed');
        final.in_reply_to=old.id;
        items.unshift(final);
        ongoing=null;
        await page.evaluate(()=>syncHistory(false,true));
        assert.equal(await reports.count(),2);
        assert.equal(await reports.locator('#operationStatus').count(),0);
        assert.match(await reports.first().innerText(),/Paged work details/);
        assert.match(await reports.last().innerText(),/Paged result details/);
        paging=false;
        const hold=update('Consultation du document public','waiting');
        items.unshift(hold);
        ongoing={...job,report_id:hold.id,state:'waiting',label:hold.content.operation.label};
        const prompt={
            ...update(''),content:{text:'Accéder au document ?',form:[{
                id:'sohub_choice_abc00123456789ef',kind:'single',required:true,label:'Lecture',cards:true,
                choices:[{value:'deny',label:'Refuser (n)'},{value:'read',label:'Une fois (y)'},
                    {value:'stop',label:'Interrompre (Esc)'}]
            }]},question_until:new Date(Date.now()+90000).toISOString()
        };
        const drawer=page.locator('#threadDrawer');
        const form=drawer.locator('.questionCard:visible');
        const dismiss=async()=>{await drawer.evaluate(node=>node.close()); await drawer.waitFor({state:'hidden'});};
        const openRequest=async()=>{
            await sample('permission','codex');
            await status.tap();
        };
        const verifyRequest=async()=>{
            await form.waitFor();
            assert.deepEqual(await form.locator('input[type=radio]').count(),3);
            assert.equal(await form.locator('input:checked').count(),0);
            assert.match(await form.innerText(),/Refuser \(n\)[\s\S]*Une fois \(y\)[\s\S]*Interrompre \(Esc\)/);
            assert(await page.locator('#mediaDialog').isHidden());
        };
        await page.evaluate(()=>syncHistory(false,true));
        const baseline=writes.length;
        for (const obsolete of [{superseded:true},{question_until:new Date(Date.now()-1000).toISOString()}]) {
            prompts=[{...prompt,...obsolete,id:crypto.randomUUID()}];
            await openRequest();
            const terminalAction=drawer.getByText(t.terminalOnly);
            await terminalAction.waitFor();
            assert(!await terminalAction.evaluate(node=>node.closest('.drawerMessage')!==null),
                'The terminal shortcut is a control, never a message');
            assert.equal(await form.count(),0);
            await dismiss();
        }
        prompts=[prompt,{...prompt,id:crypto.randomUUID()}];
        await openRequest();
        await drawer.locator('.drawerRows > button').nth(1).waitFor();
        assert.equal(await form.count(),0,'Do not guess which client request to answer');
        await dismiss();
        const read={...prompt,id:crypto.randomUUID(),in_reply_to:null,content:{
            text:'Proposition distincte',form:[{...prompt.content.form[0],id:'sohub_read_once_abcdef0123456789'}]}};
        for (const [group,more] of [[[prompt,read],false],[[prompt],true],[[{...read,id:crypto.randomUUID(),
            content:{...read.content,form:[{...read.content.form[0],defaults:['read']}]}}],false]]) {
            prompts=group;
            otherPage=more;
            await openRequest();
            await drawer.locator('.drawerRows > button').first().waitFor();
            assert.equal(await form.count(),0,'No shortcut to a prefilled or ambiguous question');
            await dismiss();
        }
        prompts=[prompt];
        for (const changed of [null,{...ongoing,report_id:crypto.randomUUID()}]) {
            currentWork=changed;
            await openRequest();
            await drawer.locator('.drawerRows > button').first().waitFor();
            assert.equal(await form.count(),0,'No shortcut after a newer report or closed operation');
            await dismiss();
        }
        currentWork=undefined;
        await openRequest();
        await verifyRequest();
        await dismiss();
        await page.locator('#details').tap();
        await page.locator('#reviewRequest').tap();
        await verifyRequest();
        await dismiss();
        await page.locator('#openDrawer').tap();
        await drawer.locator('[data-message="'+prompt.id+'"]').tap();
        await verifyRequest();
        await dismiss();
        // Exercise the same destination as a permission tap. On a cold
        // launch, the history and interaction page can arrive in either order.
        const view=await page.evaluate(()=>scope);
        const destination=base+'/app/#'+new URLSearchParams({view,contact:point.id,permission:'1'});
        point.activity={state:'permission',client:'codex',observed_at:new Date().toISOString()};
        await page.goto(destination);
        await verifyRequest();
        await dismiss();
        await page.waitForFunction(()=>!active.syncing);
        const newer=update('Nouvelle demande','waiting');
        items.unshift(newer);
        ongoing={...ongoing,report_id:newer.id,label:newer.content.operation.label};
        let resume;
        const gate=new Promise(resolve=>{resume=resolve;});
        const started=new Promise(resolve=>{pauseRead=()=>{resolve();return gate;};});
        await page.evaluate(()=>{void syncHistory(false,true);});
        await started;
        try {
            await page.goto(destination);
            await page.waitForFunction(()=>!pendingDestination && !location.hash);
            assert(await drawer.isHidden(),'An alert must join a refresh already in flight');
        } finally { resume(); }
        await verifyRequest();
        await dismiss();
        await page.goto('about:blank');
        point.activity.observed_at=new Date().toISOString();
        await openScreen(page,destination,page.locator('#conversation'));
        await verifyRequest();
        assert.equal(await page.evaluate(()=>active.point.id),point.id);
        assert.equal(new URL(page.url()).hash,'');
        await form.locator('label',{hasText:'Refuser (n)'}).tap();
        await form.locator('.questionSend').evaluate(button=>{button.click(); button.click();});
        await page.waitForFunction(()=>!active.formPending);
        assert.equal(writes.length,baseline+1);
        assert.equal(writes.at(-1).in_reply_to,prompt.id);
        assert.deepEqual(writes.at(-1).content.answers,[{id:prompt.content.form[0].id,values:['deny']}]);
        await dismiss();
        const survey={...prompt,id:crypto.randomUUID(),in_reply_to:null,content:{
            text:'Votre choix',form:[
                {id:'colors',kind:'multiple',label:'Colors',required:true,choices:[
                    {value:'blue',label:'Blue',labels:{fr:'Bleu',en:'Blue'}},
                    {value:'red',label:'Red',labels:{fr:'Rouge',en:'Red'}}
                ]},
                {id:'note',kind:'textarea',label:'Comment',required:false}
            ]}};
        prompts=[survey];
        await page.locator('#openDrawer').tap();
        await drawer.locator('[data-message="'+survey.id+'"]').tap();
        await form.getByLabel('Bleu').check();
        await form.getByLabel('Rouge').check();
        const note='Étape 1\nAutre ligne';
        await form.locator('textarea').fill(note);
        await form.locator('.questionSend').tap();
        await page.waitForFunction(()=>!active.formPending);
        assert.equal(writes.length,baseline+2);
        assert.equal(writes.at(-1).in_reply_to,survey.id);
        assert.deepEqual(writes.at(-1).content.answers,[
            {id:'colors',values:['blue','red']},{id:'note',values:[note]}
        ]);
        await dismiss();
        assert.deepEqual(errors,[]);
    } finally {await page.close();}
};
