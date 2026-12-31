// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const t = require('../../web/locales/fr.json');

module.exports = async function actions(context,base) {
    const page = await context.newPage(), errors = [], writes = [];
    page.setDefaultTimeout(7500);
    page.on('pageerror',error=>errors.push(error.message));
    const point = {name:'Action studio', id:crypto.randomUUID(), capabilities:['text.receive.v1'],
        activity:{state:'unknown',client:'claude',workstation:true,observed_at:new Date().toISOString()},
        session_until:new Date(Date.now()+3600000).toISOString()};
    const entry = {id:crypto.randomUUID(), key:'report', title:'Rapport', description:'Période',
        cancellable:true, version:3, revision:8};
    const compact = {...entry,id:crypto.randomUUID(),key:'night-plan',title:'Plan de nuit',icon:'moon',display:'icon'};
    const invalid = {...entry,id:crypto.randomUUID(),title:'Invalid',icon:'<svg>'};
    const schema = [{id:'subject',label:'Sujet',kind:'text',required:true}];
    const task = {id:crypto.randomUUID(), action_id:entry.id, key:entry.key, title:entry.title,
        cancellable:true, version:entry.version, revision:1, state:'recorded', created_at:new Date().toISOString()};
    let selected = {...entry,form:schema}, lost = false, started = false, checks = 0;
    let paged=false;
    const notice = {id:crypto.randomUUID(),contact_point_id:point.id,direction:'incoming',
        created_at:task.created_at,content:{type:'text',version:1,text:'Internal notification'},
        deliveries:[{state:'received'}]};
    let discoveries = 0;
    let interrupted = false, declared = true, revoked = false, outage = 0, hold;
    await page.route(base+'/app/v1/**',async route=>{
        const req=route.request(), url = new URL(req.url()), op = url.pathname.split('/').pop();
        const result = {items:[]};
        if (op==='contacts.list.v1' && url.searchParams.get('filed')!=='true') result.items=[point];
        if (op==='messages.list.v1') {
            result.session_until = point.session_until;
            result.activity = point.activity;
            if (started) result.items = [{...notice,task:{id:task.id,title:task.title,version:task.version,
                state:'recorded',expires_at:point.session_until}}];
        }
        if (op==='actions.list.v1') {
            discoveries++;
            if (outage) return route.fulfill({status:outage,json:{error:{code:'retry'}}});
            if (interrupted) return route.abort();
            assert.equal(url.searchParams.get('contact_point_id'),point.id);
            result.actions=declared ? [entry,compact,invalid] : [];
            if (url.searchParams.has('action_id')) {
                // A revoked contact is hidden. HTTP 403 would end the entire app session.
                if (revoked) return route.fulfill({status:404,json:{error:{code:'not_found'}}});
                result.actions=[url.searchParams.get('action_id')===compact.id ? compact : selected];
            }
            else if (started) result.items=[task];
            if (!url.searchParams.has('action_id') && hold) await hold;
            if (paged && !url.searchParams.has('task_id') && !url.searchParams.has('cursor')) {
                result.items=Array.from({length:15},(_,index)=>({...task,id:crypto.randomUUID(),title:'Autre '+index}));
                result.next_cursor='next';
            }
            if (url.searchParams.has('original_request_id')) {
                assert.equal(url.searchParams.get('original_request_id'),writes.at(-1).request_id);
                checks++;
            }
        }
        if (op==='actions.execute.v1' || op==='tasks.respond.v1') {
            const write=req.postDataJSON();
            assert(req.headers()['x-sohub-view']);
            writes.push(write);
            if (op==='actions.execute.v1') {
                assert.equal(write.expected_revision,8);
                assert.deepEqual(write.input,{contact_point_id:point.id,action_id:entry.id,version:3,
                    answers:[{id:'subject',values:['Avril']}]});
                entry.revision++;
                selected.revision++;
                started=true;
            } else {
                assert.equal(write.expected_revision,task.revision);
                assert.equal(write.input.task_id,task.id);
                task.state=write.input.cancel ? 'cancel_requested' : 'answered';
                task.revision++;
                if (!write.input.cancel) assert.deepEqual(write.input.answers,[{id:'detail',values:['Synthèse']}]);
            }
            if (lost) return route.abort();
            return route.fulfill({status:202,json:{request_id:write.request_id,result:task}});
        }
        return route.fulfill({json:{result}});
    });
    try {
        await page.goto(base+'/app/');
        await page.locator('#rows button').first().click();
        await page.waitForFunction(()=>active?.authorized);
        assert.deepEqual(await page.evaluate(()=>{
            const node=element('span','');
            updateLabel(node,active.point);
            const fresh=node.textContent;
            updateLabel(node,{...active.point,activity:{...active.point.activity,observed_at:new Date(Date.now()-30000).toISOString()}});
            const offline = node.textContent;
            updateLabel(node,{...active.point,activity:undefined,awaiting_workstation:true});
            const first = node.textContent;
            updateLabel(node,{...active.point,activity:{...active.point.activity,observed_at:new Date(Date.now()-20000).toISOString()}});
            const gap = node.textContent;
            const old={...active.point.activity,observed_at:new Date(Date.now()-90000).toISOString()};
            suspendedActivity.add(old);
            updateLabel(node,{...active.point,activity:old});
            const suspended=node.textContent;
            updateLabel(node,active.point);
            return [fresh,offline,first,gap,suspended,node.textContent,queueLabel(active.point)===t.waitUnread];
        }),[t.activityConnected,t.workstationOffline,t.activityWaiting,t.activityUnknown,t.activityUnknown,t.activityConnected,false]);
        // A stopped workstation is still a conversation. A fresh sample reuses it.
        const paired=await page.evaluate(()=>active.point.id);
        point.activity.observed_at=new Date(Date.now()-60000).toISOString();
        await page.evaluate(()=>syncHistory(false,true));
        await page.locator('#activity').filter({hasText:t.workstationOffline}).waitFor();
        await page.locator('#draft').fill('Mon brouillon');
        point.activity.observed_at=new Date().toISOString();
        await page.evaluate(()=>syncHistory(false,true));
        await page.locator('#activity').filter({hasText:t.activityConnected}).waitFor();
        assert.equal(await page.evaluate(()=>active.point.id),paired);
        assert.equal(await page.locator('#draft').inputValue(),'Mon brouillon');
        const panel = page.locator('#agentActions');
        const button = name => panel.getByRole('button',{name,exact:true});
        const action = panel.getByRole('button',{name:/Rapport · v3/}).first();
        const menu=page.locator('#mediaDialog');
        const open = async(name)=>{
            await page.locator('#attach').click();
            await menu.getByRole('button',{name,exact:true}).click();
        };
        await page.waitForFunction(()=>SoHubActions.snapshot(active)?.actions.length===2);
        const refreshShortcuts=()=>page.evaluate(async()=>{
            await SoHubActions.menu(active,true);
            return SoHubActions.snapshot(active)?.actions.length || 0;
        });
        outage=503;
        assert.equal(await refreshShortcuts(),2);
        outage=404;
        assert.equal(await refreshShortcuts(),0);
        outage=0;
        assert.equal(await refreshShortcuts(),2);
        assert.equal(writes.length,0);
        assert.deepEqual(await page.evaluate(()=>{
            const visit=active.visit, id=active.point.id;
            const check=()=>!!SoHubActions.snapshot(active);
            active.visit=Symbol();
            const same=check();
            active.point.id=crypto.randomUUID();
            const replaced=check();
            active.point.id=id;
            active.visit=visit;
            return [same,replaced,check()];
        }),[true,false,true]);
        // The only available control must open on the first tap even after expiry.
        await page.evaluate(()=>{
            const now=Date.now.bind(Date);
            Date.now=()=>now()+16000;
        });
        outage=503;
        assert.equal(await refreshShortcuts(),0);
        const attempts=discoveries;
        await page.evaluate(async()=>{
            for (let i=0;i<5;i++) await SoHubActions.menu(active);
        });
        assert.equal(discoveries,attempts);
        outage=0;
        assert.equal(await refreshShortcuts(),2);
        await page.evaluate(()=>{
            const now=Date.now.bind(Date);
            Date.now=()=>now()+16000;
        });
        let finishDiscovery;
        hold=new Promise(resolve=>{finishDiscovery=resolve;});
        await page.locator('#attach').click();
        await menu.locator('.pendingMedia').waitFor();
        hold=null;
        finishDiscovery();
        await menu.getByText(entry.title,{exact:true}).waitFor();
        await page.keyboard.press('Escape');
        await menu.waitFor({state:'hidden'});
        await page.evaluate(()=>{
            active.point.capabilities.push('image.receive.v1');
            controls();
        });
        let release;
        hold=new Promise(resolve=>{release=resolve;});
        await page.locator('#attach').click();
        await menu.getByRole('button',{name:t.gallery,exact:true}).waitFor();
        await menu.getByRole('button',{name:t.camera,exact:true}).waitFor();
        const icon=menu.getByRole('button',{name:compact.title,exact:true});
        assert.equal(await icon.innerText(),'');
        assert.equal(await icon.getAttribute('title'),compact.title);
        assert.equal(await icon.locator('svg').count(),1);
        assert.equal(await menu.getByText(entry.title,{exact:true}).count(),1);
        assert.equal(await menu.getByText(t.agentActions,{exact:true}).count(),0);
        const box=await icon.boundingBox();
        assert(box.width>=44 && box.height>=44);
        await icon.focus();
        hold=null;
        release();
        await page.evaluate(()=>SoHubActions.menu(active));
        assert.deepEqual(await icon.boundingBox(),box);
        assert(await icon.evaluate(node=>document.activeElement===node));
        await icon.click();
        await panel.getByText('Plan de nuit · v3').waitFor();
        await button(t.drawerBack).click();
        await panel.waitFor({state:'hidden'});
        await page.evaluate(()=>{
            active.point.capabilities=active.point.capabilities.filter(value=>value!=='image.receive.v1');
            controls();
        });
        revoked=true;
        await open(entry.title);
        await panel.getByText(t.actionRefused).waitFor();
        assert.equal(await panel.locator('.questionSend').count(),0);
        revoked=false;
        await button(t.drawerBack).click();
        await page.waitForFunction(()=>SoHubActions.snapshot(active)?.actions.length===2);
        declared = false;
        await page.locator('#attach').click();
        await page.locator('#mediaDialog').waitFor({state:'hidden'});
        assert(await page.locator('#attach').isHidden());
        declared = true;
        await page.evaluate(async()=>{ await SoHubActions.menu(active,true); controls(); });
        selected.version++;
        await open(entry.title);
        await panel.getByText(t.actionRefused).waitFor();
        assert.equal(writes.length,0);
        selected.version--;
        await button(t.refresh).click();
        await action.click();
        await button(t.actionRequest).click();
        assert.equal(writes.length,0);
        await panel.locator('input').fill('Avril');
        await page.keyboard.press('Enter');
        assert.equal(writes.length,0);
        await button(t.actionRequest).evaluate(el=>{el.click();el.click();});
        await panel.getByText(t.taskRecorded,{exact:false}).waitFor();
        await panel.getByText(t.taskAwaitingClaim).waitFor();
        assert.equal(writes.length,1);
        await button(t.drawerBack).click();
        await panel.locator('input').waitFor();
        assert.equal(writes.length,1,'Back restores the action without invoking it');
        await panel.locator('.sheetClose').click();
        assert.equal(await page.locator('#draft').inputValue(),'Mon brouillon');
        task.state='question';
        task.revision=3;
        task.form=[{...schema[0],id:'detail',label:'Détail'}];
        await open(t.taskHistory);
        await panel.getByRole('button',{name:new RegExp(t.taskQuestion)}).click();
        for (const width of [320,390,1280]) {
            await page.setViewportSize({width,height:710});
            await panel.locator('input').waitFor();
            assert(await panel.evaluate(node=>node.scrollWidth<=node.clientWidth+1));
        }
        await panel.locator('input').fill('Synthèse');
        lost=true;
        await button(t.questionSend).click();
        await panel.getByText(t.actionLost).waitFor();
        await page.evaluate(()=>window.dispatchEvent(new Event('online')));
        await button(t.actionCheck).click();
        await panel.getByText(t.taskAnswered,{exact:false}).waitFor();
        assert.equal(checks,1);
        assert.equal(writes.length,2);
        lost=false;
        await button(t.actionCancel).click();
        await panel.getByText(t.taskCancelling,{exact:false}).waitFor();
        assert.equal(writes.length,3);
        assert.equal(await button(t.actionCancel).count(),0);
        task.state='completed';
        task.result='<img src=x> · Résultat prêt';
        await button(t.refresh).click();
        await panel.getByText(task.result,{exact:true}).waitFor();
        assert.equal(await panel.locator('img').count(),0);
        await page.keyboard.press('Escape');
        await panel.getByText(t.actionHistory).waitFor();
        await page.keyboard.press('Escape');
        await panel.waitFor({state:'hidden'});
        const link = page.locator('#history .taskLink');
        await link.waitFor();
        assert(!(await page.locator('#history').innerText()).includes('Internal notification'));
        interrupted = true;
        await page.locator('#history').evaluate(log=>{log.style.paddingTop='1600px';});
        const start = await link.evaluate(node=>{
            node.scrollIntoView();
            const top=document.querySelector('#history').scrollTop;
            node.click();
            return top;
        });
        assert(start>0);
        await panel.getByText(t.actionReadFailed).waitFor();
        assert((await panel.innerText()).includes(t.taskRecorded));
        interrupted = false;
        await button(t.refresh).click();
        await panel.getByText(task.result,{exact:true}).waitFor();
        await page.evaluate(()=>{
            renderChat();
            document.querySelector('#history').scrollTop=0;
        });
        await button(t.drawerBack).click();
        await panel.waitFor({state:'hidden'});
        assert(await link.evaluate(n=>document.activeElement===n));
        assert.equal(await page.locator('#history').evaluate(n=>n.scrollTop),start);
        assert.equal(await page.locator('#draft').inputValue(),'Mon brouillon');
        declared = false;
        await page.locator('#attach').click();
        await page.locator('#mediaDialog').getByRole('button',{name:t.taskHistory,exact:true}).click();
        await panel.getByRole('button',{name:/Rapport/}).first().waitFor();
        assert.equal(await panel.getByText(t.actionNone).count(),0);
        paged=true;
        await button(t.refresh).click();
        await button(t.more).click();
        const latest = panel.locator('[data-entry="'+task.id+'"]');
        const top=await latest.evaluate(row=>{
            const sheet=row.closest('dialog');
            sheet.scrollTop=sheet.scrollHeight;
            const y=sheet.scrollTop;
            row.click();
            return y;
        });
        assert(top>0);
        await panel.getByText(task.result,{exact:true}).waitFor();
        await button(t.drawerBack).click();
        await latest.waitFor();
        assert.equal(await panel.evaluate(n=>n.scrollTop),top);
        assert(await latest.evaluate(n=>document.activeElement===n));
        paged=false;
        await panel.locator('.actionHeading').getByRole('button',{name:t.close,exact:true}).click();
        await page.locator('#openDrawer').click();
        await page.locator('#threadDrawer .drawerMessage').filter({hasText:'Rapport · v3'}).first().click();
        await panel.getByText(task.result,{exact:true}).waitFor();
        const source = page.locator('#threadDrawer [data-task-source]').first();
        await source.evaluate(node=>{node.dataset.old='yes'});
        await page.evaluate(()=>window.dispatchEvent(new Event('online')));
        await page.waitForFunction(()=>document.querySelector('#threadDrawer [data-task-source]:not([data-old])'));
        // A repeated system Back can force a non-cancelable close in Chromium.
        await panel.evaluate(node=>{
            node.dispatchEvent(new Event('cancel',{cancelable:false}));
            node.close();
        });
        await panel.waitFor({state:'hidden'});
        const drawer = page.locator('#threadDrawer[open]');
        await drawer.waitFor();
        // Native dialog close dispatches its event after the open attribute changes.
        await drawer.locator('.drawerMessage:focus').waitFor({timeout:2000});
        await drawer.locator('.drawerMessage').filter({hasText:'Rapport · v3'}).first().click();
        await panel.getByText(task.result,{exact:true}).waitFor();
        await button(t.drawerBack).click();
        await drawer.waitFor();
        await source.click();
        await panel.getByText(task.result,{exact:true}).waitFor();
        await source.evaluate(node=>node.remove());
        await page.keyboard.press('Escape');
        await panel.waitFor({state:'hidden'});
        assert.equal(await drawer.locator('.drawerMessage:focus').count(),0);
        assert.equal(writes.length,3);
        assert.deepEqual(errors,[]);
    } finally { await page.close(); }
};
