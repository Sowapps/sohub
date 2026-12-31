// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const t = require('../../web/locales/fr.json');

module.exports = async function lots(context,base) {
    const page = await context.newPage(), writes = [], errors = [];
    page.setDefaultTimeout(7500);
    page.on('pageerror',error=>errors.push(error.message));
    const uuid = ()=>crypto.randomUUID();
    const point = {name:'Orion',id:uuid(),capabilities:['text.receive.v1']};
    const job = {id:uuid(),plan_id:uuid(),title:'Vérification'};
    const first = {id:uuid(),name:'Lecture'}, second = {id:uuid(),name:first.name};
    const message = text=>({id:uuid(),contact_point_id:point.id,direction:'incoming',
        created_at:new Date().toISOString(),content:{text},deliveries:[{state:'received'}]});
    const report = (lot,label,state='running')=>{
        const item = {...message(label+' · rapport complet'),in_reply_to:job.id};
        item.content.operation = {state,label,lot};
        return item;
    };
    const snapshot = item=>({...job,...item.content.operation,report_id:item.id,reported_at:item.created_at});
    const start = report(first,'Premier'), aside = message('Réponse à part');
    const current = report(first,'Deuxième');
    current.content.operation.percent = 0;
    const items = [current,aside,start];
    let ongoing = snapshot(current), reviewed, prompts = [];
    await page.route(base+'/app/terminal-permission/**',route=>route.fulfill({json:{prompt:null}}));
    await page.route(base+'/app/v1/**',async route=>{
        const req=route.request(), url=new URL(req.url()), op=url.pathname.split('/').pop();
        let result={items:[]};
        if(op==='contacts.list.v1' && url.searchParams.get('filed')!=='true') result.items=[point];
        if(op==='messages.list.v1' && url.searchParams.get('contact_point_id')===point.id) {
            const interactions=url.searchParams.get('category')==='interactions';
            result={items:interactions ? prompts : items,history_scope:'same',
                ongoing:interactions && reviewed!==undefined ? reviewed : ongoing};
        }
        if(op==='messages.send.v1') {
            const payload=req.postDataJSON();
            writes.push(payload.input);
            result={...payload.input,id:uuid(),created_at:new Date().toISOString(),deliveries:[{state:'recorded'}]};
            return route.fulfill({json:{request_id:payload.request_id,result}});
        }
        await route.fulfill({json:{result}});
    });
    const steps=page.locator('#history .lotStep'), dialog=page.locator('#messageOptions');
    const action=dialog.locator('.lotAction'), drawer=page.locator('#threadDrawer');
    const sync=async()=>{
        await page.waitForFunction(()=>!active.syncing);
        await page.evaluate(()=>syncHistory(false,true));
    };
    const close=async panel=>panel.evaluate(node=>node.close());
    const enter=async()=>{
        await page.goto(base+'/app/',{timeout:15000});
        if (await page.locator('#directory').isVisible()) await page.locator('#rows .row').first().tap();
        await steps.first().waitFor();
        await page.waitForFunction(()=>active.initialized && !active.syncing);
    };
    const level=async value=>{
        await page.locator('#details').click();
        await page.locator('#progressLevel').selectOption(value);
        await close(page.locator('#sessionDetails'));
    };
    try {
        await enter();
        assert.equal(await steps.count(),1);
        assert.match(await steps.first().innerText(),/Deuxième · 0 %/);
        assert.equal(await steps.first().evaluate(button=>{
            window.firstStep=button;
            return button.closest('article').nextElementSibling.textContent.includes('Réponse à part');
        }),true);
        await steps.first().tap();
        assert.equal(await action.innerText(),t.askProgress);
        await dialog.locator('.lotReports').selectOption(start.id);
        assert.match(await dialog.innerText(),/Premier · rapport complet/);
        assert(await action.isHidden());
        await close(dialog);
        await page.evaluate(id=>revealMessage(active,id),current.id);
        assert.equal(await page.locator('#history article.highlight .lotStep').count(),1);
        const updated=report(first,'Vérification de la reprise');
        items.unshift(updated);
        ongoing=snapshot(updated);
        await sync();
        await sync();
        assert.equal(await steps.count(),1);
        assert(await steps.first().evaluate(node=>node===window.firstStep));
        assert.match(await steps.first().innerText(),/Vérification de la reprise/);
        const other=report(second,'Très long '.repeat(11));
        items.unshift(other);
        ongoing=snapshot(other);
        await sync();
        assert.equal(await steps.count(),2);
        await steps.first().tap();
        assert(await action.isHidden());
        await close(dialog);
        for (const scheme of ['light','dark']) {
            await page.emulateMedia({colorScheme:scheme,reducedMotion:'reduce'});
            await page.evaluate(()=>{ document.documentElement.style.fontSize='20px'; });
            assert(await steps.last().evaluate(button=>{
                const rect=button.getBoundingClientRect();
                const icon=button.querySelector('svg');
                const reference=document.createElement('span');
                reference.style.color='var(--primary)';
                document.body.append(reference);
                const blue=getComputedStyle(reference).color===getComputedStyle(button).color;
                reference.remove();
                return blue && Math.abs(rect.height-65)<1 && rect.right<=innerWidth &&
                    getComputedStyle(icon).animationName==='none' && button.querySelector('span span').clientHeight<=23;
            }),scheme+' compact, blue and motion-safe');
        }
        await page.evaluate(()=>{ document.documentElement.style.fontSize=''; });
        await level('plan');
        assert.equal(await steps.count(),1);
        assert.match(await steps.first().innerText(),/Vérification/);
        await level('lot');
        await page.goto('about:blank');
        await enter();
        assert.equal(await steps.count(),2);
        assert.equal(await page.locator('#progressLevel').inputValue(),'lot');
        await level('server');
        assert.equal(await steps.count(),2);

        const hold=report(second,'Accord requis','waiting');
        items.unshift(hold);
        ongoing=snapshot(hold);
        const prompt={...message('Autorisation'),in_reply_to:hold.id,question_until:new Date(Date.now()+90000).toISOString(),
            content:{text:'Accéder au document ?',form:[{id:'sohub_choice_abc00123456789ef',kind:'single',required:true,
                label:'Lecture',cards:true,choices:[{value:'deny',label:'Refuser (n)'},{value:'read',label:'Une fois (y)'}]}]}};
        prompts=[prompt];
        await sync();
        const openRequest=async()=>{
            await steps.last().tap();
            assert.equal(await action.innerText(),t.reviewRequest);
            await action.tap();
            await drawer.waitFor();
        };
        // A report replacement while the sheet is open must withdraw the review, never send a progress request.
        await steps.last().tap();
        assert.equal(await action.innerText(),t.reviewRequest);
        assert(await action.evaluate(button=>{
            const previous=active.ongoing;
            active.ongoing={...previous,state:'running',report_id:crypto.randomUUID()};
            showWork(active);
            button.click();
            active.ongoing=previous;
            showWork(active);
            return button.hidden && !active.queue.length;
        }));
        await close(dialog);
        reviewed={...ongoing,report_id:uuid()};
        await openRequest();
        await drawer.locator('.drawerRows > button').first().waitFor();
        assert.equal(await drawer.locator('.questionCard:visible').count(),0);
        await close(drawer);
        assert.equal(writes.length,0);
        reviewed=undefined;
        await openRequest();
        const form=drawer.locator('.questionCard:visible');
        await form.locator('label',{hasText:'Refuser (n)'}).tap();
        await form.locator('.questionSend').evaluate(button=>{button.click(); button.click();});
        await page.waitForFunction(()=>!active.formPending);
        assert.equal(writes.length,1);
        assert.equal(writes[0].in_reply_to,prompt.id);
        assert.deepEqual(writes[0].content.answers,[{id:prompt.content.form[0].id,values:['deny']}]);
        await close(drawer);
        prompts=[];
        const final=report(second,'Fin','completed');
        items.unshift(final);
        ongoing=null;
        await sync();
        assert.equal(await steps.count(),2);
        await steps.last().tap();
        assert(await action.isHidden());
        await close(dialog);
        const failed={...report(second,'Incident','failed'),in_reply_to:uuid()};
        const archived={...report(second,'Autre session','cancelled'),contact_point_id:uuid()};
        items.unshift(failed,archived,report(undefined,'Ancien'),report(undefined,'Ancien'));
        await sync();
        assert.equal(await steps.count(),4);
        for (const state of ['cancelled','failed','completed'])
            assert.equal(await page.locator('#history .lotProgress[data-work-state='+state+']').count(),1);
        assert.equal(await page.locator('#history article.workReport').count(),2);
        assert.equal(writes.length,1);
        assert.deepEqual(errors,[]);
    } finally { await page.close(); }
};
