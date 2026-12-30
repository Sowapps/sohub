// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert=require('node:assert/strict');
const t=require('../../web/locales/fr.json');

// Two screens share the task, not their selection or draft. The real store
// and narrowed grants are exercised separately in access/actions.php.
module.exports=async function taskHandoff(context,base) {
    const phone=await context.newPage(), desktop=await context.newPage(), errors=[], writes=[];
    const uuid=()=>crypto.randomUUID();
    const point={name:'Alix',id:uuid(),capabilities:['text.receive.v1'],session_until:new Date(Date.now()+3600000).toISOString()};
    const entry={id:uuid(),key:'export',version:3,title:'Export',description:'Dossier',revision:4,cancellable:true};
    const task={id:uuid(),action_id:entry.id,version:entry.version,title:entry.title,created_at:new Date().toISOString(),
        expires_at:point.session_until,state:'question',revision:3,cancellable:true};
    const field={id:'detail',kind:'text',required:true,label:'Précision'};
    const preview={task_id:task.id,message_id:uuid(),created_at:task.created_at,
        form:[{id:'decision',kind:'single',required:true,label:'Plan Read · version 1',options:['GO'],
            plan:{key:'Read',version:1,title:'Studio',preview:'Consultation',schedule_unavailable:{time:'06:30',reason:'No wake'},duration:'10 min',progress:'0 %',
                lots:[{name:'Review',duration:'10 min',result:'Preview only'}]}}]};
    let projection, earlier;
    let withdrawn=false, otherVersion=false, forceConflict=false;
    const panel=page=>page.locator('#agentActions');
    async function setup(page,width) {
        page.setDefaultTimeout(7500);
        page.on('pageerror',error=>errors.push(error.message));
        await page.setViewportSize({width,height:710});
        await page.route(base+'/app/v1/**',async route=>{
            const req=route.request(),url=new URL(req.url()),op=url.pathname.split('/').pop(),params=url.searchParams;
            const result={items:[]};
            if(op==='contacts.list.v1' && params.get('filed')!=='true') result.items=[point];
            if(op==='messages.list.v1') result.session_until=point.session_until;
            if(op==='actions.list.v1') {
                assert.equal(params.get('contact_point_id'),point.id);
                if(withdrawn) return route.fulfill({status:404,json:{error:{code:'not_found'}}});
                result.actions=[entry];
                result.preview=projection;
                result.items=[task];
                if(params.has('action_id')){
                    assert.equal(params.get('action_id'),entry.id);
                    result.preview_task=earlier;
                    result.actions=[{...entry,form:[field]}];
                    if(otherVersion) result.items=[{...task,version:2}];
                }
                if(params.has('task_id')){
                    assert.equal(params.get('task_id'),task.id);
                    result.items=[{...task,input_text:'Dossier initial',form:[field]}];
                }
            }
            if(req.method()==='POST' && ['tasks.respond.v1','actions.execute.v1'].includes(op)) {
                const write=req.postDataJSON();
                writes.push(write);
                assert.equal(op,'tasks.respond.v1');
                assert.equal(write.input.task_id,task.id);
                assert.equal(write.expected_revision,3);
                if(forceConflict) return route.fulfill({status:409,json:{error:{code:'stale_revision'}}});
                Object.assign(task,{state:'answered',revision:4,answer_text:'Synthèse'});
                return route.fulfill({status:202,json:{request_id:write.request_id,result:task}});
            }
            await route.fulfill({json:{result}});
        });
        await page.goto(base+'/app/');
        await page.locator('#rows button').first().click();
        await page.waitForFunction(()=>active?.authorized);
        await page.evaluate(()=>SoHubActions.open(active));
        await panel(page).locator('.row').first().click();
        await panel(page).locator('input').waitFor();
    }
    const focusCheck=page=>Promise.all([
        page.waitForResponse(r=>r.url().includes('actions.list.v1?') && r.url().includes('task_id=')),
        page.evaluate(()=>window.dispatchEvent(new Event('focus')))
    ]);
    try {
        await setup(phone,320);
        const first=panel(phone), second=panel(desktop);
        await phone.setViewportSize({width:320,height:265});
        const anchor = await first.locator('.taskLatest').evaluate(node=>{
            node.scrollIntoView({block:'center'});
            const top=node.closest('dialog').scrollTop;
            node.click();
            return top;
        });
        assert(anchor>0);
        await first.getByText('Dossier initial').waitFor();
        const field=first.locator('input');
        await field.fill('Réponse en cours');
        await field.evaluate(input=>{input.dataset.original='true';input.setSelectionRange(3,5);});
        projection=preview;
        await focusCheck(phone);
        await phone.waitForTimeout(100);
        assert.equal(await first.locator('.planCard').count(),0);
        projection=undefined;
        assert.deepEqual(await field.evaluate(e=>[e.dataset.original,e.value,e.selectionStart,e.selectionEnd]),
            ['true','Réponse en cours',3,5]);
        await setup(desktop,1024);
        await second.locator('.taskLatest').click();
        await second.getByText('Dossier initial').waitFor();
        await second.locator('input').fill('Synthèse');
        await second.locator('.questionSend').evaluate(b=>{b.click(); b.click();});
        await second.getByText(t.taskAnswered,{exact:false}).waitFor();
        await first.getByText('Synthèse',{exact:true}).waitFor({timeout:11000});
        assert.equal(await first.locator('.questionSend').count(),0);
        assert.equal(writes.length,1);
        await phone.keyboard.press('Escape');
        await first.locator('.taskLatest').waitFor();
        assert.equal(await first.locator('input').inputValue(),'');
        assert.equal(await first.evaluate(el=>el.scrollTop),anchor);
        assert.equal(await first.locator('.taskLatest:focus').count(),1);
        await phone.setViewportSize({width:320,height:710});
        Object.assign(task,{revision:5,state:'completed',result:'PDF disponible'});
        await first.locator('.taskLatest').click();
        await first.getByText('PDF disponible').waitFor();
        for(const text of [t.taskInput,t.taskResponse,t.taskResult])await first.getByText(text,{exact:true}).waitFor();
        // A plan can arrive later without changing the completed task revision.
        projection=preview;
        await focusCheck(phone);
        await first.locator('.planCard .questionSend:disabled:not(.scheduleDisabled)').waitFor();
        assert.equal(await first.locator('.questionStatus').innerText(),'Consultation');
        assert(await first.getByRole('button',{name:'Programmer à 06:30'}).isDisabled());
        assert.equal(await first.locator('.taskResult').count(),0);
        await phone.keyboard.press('Escape');
        await first.getByText(t.actionUpdate,{exact:true}).waitFor();
        assert.equal(await first.locator('.planCard').count(),1);
        assert.equal(writes.length,1);
        projection={...preview,task_id:uuid()};
        await phone.evaluate(()=>window.dispatchEvent(new Event('focus')));
        await first.locator('.planCard').waitFor({state:'detached'});
        await first.getByText(t.actionRequest,{exact:true}).waitFor();
        assert.equal(writes.length,1);
        // A later failure must not relabel an earlier consultation or enable GO.
        earlier={...task,id:projection.task_id};
        task.state='failed';
        await phone.evaluate(()=>window.dispatchEvent(new Event('focus')));
        await first.locator('.taskLatest').filter({hasText:t.taskFailed}).waitFor();
        await first.locator('.planCard .questionSend:disabled:not(.scheduleDisabled)').waitFor();
        await first.getByText(new RegExp(t.taskPreview+' · ')).waitFor();
        earlier.version--;
        await phone.evaluate(()=>window.dispatchEvent(new Event('focus')));
        await first.locator('.planCard').waitFor({state:'detached'});
        earlier=undefined;
        task.state='completed';
        assert.equal(writes.length,1);
        await first.locator('.taskLatest').click();
        await first.getByText('PDF disponible').waitFor();
        assert.equal(await first.locator('.planCard').count(),0);
        assert.equal(writes.length,1);
        projection=preview;
        await focusCheck(phone);
        await first.locator('.planCard').waitFor();
        if(process.env.SOHUB_TEST_SHOTS)await phone.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/task-result.png'});
        withdrawn=true;
        await focusCheck(phone);
        await first.getByText(t.taskUnavailable).waitFor();
        assert.equal(await first.locator('input,.taskResult,.questionSend').count(),0);
        assert.doesNotMatch(await first.innerText(),/Dossier initial|Synthèse|PDF disponible/);
        withdrawn=false;
        otherVersion=true;
        await phone.keyboard.press('Escape');
        await first.locator('input').waitFor();
        assert.equal(await first.locator('.taskLatest,.planCard').count(),0);
        projection=undefined;
        assert.equal(writes.length,1);
        // A submission racing the other side must recover by reading, never replay.
        Object.assign(task,{state:'question',revision:3});
        delete task.answer_text;
        delete task.result;
        await phone.evaluate(()=>document.querySelector('#agentActions').close());
        await first.waitFor({state:'hidden'});
        await phone.evaluate(id=>SoHubActions.open(active,{id}),task.id);
        await first.getByText('Dossier initial').waitFor();
        await field.fill('Autre choix');
        forceConflict=true;
        Object.assign(task,{state:'answered',revision:4,answer_text:'Déjà répondu'});
        await first.locator('.questionSend').click();
        await first.getByText('Déjà répondu').waitFor();
        assert.equal(writes.length,2);
        assert.equal(await first.locator('.questionSend').count(),0);
        assert.deepEqual(errors,[]);
    } finally {await phone.close(); await desktop.close();}
};
