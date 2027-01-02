// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const openScreen = require('./browser-open.cjs');
const assert = require('node:assert/strict');
const t = require('../../web/locales/fr.json');

module.exports = async function lots(context,base) {
    const page = await context.newPage(), writes = [], errors = [];
    page.setDefaultTimeout(7500);
    page.on('pageerror',error=>errors.push(error.message));
    const uuid = ()=>crypto.randomUUID();
    const point = {name:'Orion',id:uuid(),capabilities:['text.receive.v1']};
    const job = {id:uuid(),plan_id:uuid(),title:'Vérification'};
    const first = {id:uuid(),name:'2/4 · Lecture'}, second = {id:uuid(),name:first.name};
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
    let ongoing = snapshot(current), reviewed, prompts = [], paged=false;
    await page.route(base+'/app/terminal-permission/**',route=>route.fulfill({json:{prompt:null}}));
    await page.route(base+'/app/v1/**',async route=>{
        const req=route.request(), url=new URL(req.url()), op=url.pathname.split('/').pop();
        let result={items:[]};
        if(op==='contacts.list.v1' && url.searchParams.get('filed')!=='true') result.items=[point];
        if(op==='messages.list.v1' && url.searchParams.get('contact_point_id')===point.id) {
            const interactions=url.searchParams.get('category')==='interactions';
            result={items:interactions ? prompts : items,history_scope:'same',
                ongoing:interactions && reviewed!==undefined ? reviewed : ongoing};
            if(paged && !interactions){
                const from=Number(url.searchParams.get('cursor')||0),to=from+Number(url.searchParams.get('limit'));
                result.items=items.slice(from,to);
                if(to<items.length) result.next_cursor=String(to);
            }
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
        const row = page.locator('#rows .row:visible').first();
        await openScreen(page,base+'/app/',row.or(steps.first()).first());
        if (await row.isVisible()) await row.tap();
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
        const icon=steps.first().locator('svg').first();
        const paint=await icon.evaluate(node=>{
            const style=getComputedStyle(node);
            return [style.fill,style.stroke===getComputedStyle(node.closest('button')).color,style.strokeLinecap];
        });
        assert.deepEqual(paint,['none',true,'round']);
        assert.equal(await steps.first().locator('span span').innerText(),'Deuxième');
        assert.match(await steps.first().innerText(),/Total 0 %/);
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
        assert.doesNotMatch(await steps.first().innerText(),/%/);
        const repeated=report(first,'  2/4 · LECTURE  ');
        items.unshift(repeated);
        ongoing=snapshot(repeated);
        await sync();
        assert.equal(await steps.first().locator('span span').innerText(),t.workRunning);
        assert.equal((await steps.first().getAttribute('aria-label')).match(/lecture/gi).length,1);
        assert.equal(await steps.first().locator('strong').innerText(),first.name);
        const other=report(second,'Très long '.repeat(11));
        other.content.operation.percent=25;
        items.unshift(other);
        ongoing=snapshot(other);
        await sync();
        assert.equal(await steps.count(),2);
        await steps.first().tap();
        assert(await action.isHidden());
        await close(dialog);
        const viewport=page.viewportSize();
        await page.setViewportSize({width:320,height:650});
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
                const total=button.querySelector('small');
                return blue && Math.abs(rect.height-65)<1 && rect.right<=innerWidth &&
                    total.innerText.includes('Total 25 %') && total.scrollWidth<=total.clientWidth &&
                    button.querySelector('strong').innerText.startsWith('2/4') &&
                    button.querySelector('strong').clientWidth>=40 &&
                    getComputedStyle(icon).animationName==='none' && button.querySelector('span span').clientHeight<=23;
            }),scheme+' compact, blue and motion-safe');
        }
        await page.evaluate(()=>{ document.documentElement.style.fontSize=''; });
        await page.setViewportSize(viewport);
        const stale=await steps.last().evaluate(button=>{
            const reported_at=new Date(Date.now()+clockOffset-310000).toISOString();
            workLots.refresh(active,workSummary({...active,ongoing:{...active.ongoing,reported_at}}));
            const text=button.innerText;
            workLots.refresh(active,workSummary(active));
            return text;
        });
        assert.doesNotMatch(stale,/%/);
        assert(stale.includes(t.lastReportAge.replace('{minutes}','5')));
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
        const final=report(second,second.name,'completed');
        final.content.operation.percent=100;
        items.unshift(final);
        ongoing=null;
        await sync();
        assert.equal(await steps.count(),2);
        assert.equal(await steps.last().locator('span span').innerText(),t.workCompleted);
        assert.match(await steps.last().innerText(),/Total 100 %/);
        await steps.last().tap();
        assert(await action.isHidden());
        await close(dialog);
        const failed={...report({id:uuid(),name:'Lecture'},'Lecture','failed'),in_reply_to:uuid()};
        const archived={...report(second,'Autre session','cancelled'),contact_point_id:uuid()};
        items.unshift(failed,archived,report(undefined,'Ancien'),report(undefined,'Ancien'));
        await sync();
        assert.equal(await steps.count(),4);
        const failure=page.locator('#history [data-work-state=failed] .lotStep');
        assert.equal(await failure.locator('strong').innerText(),'Lecture');
        assert.equal(await failure.locator('span span').innerText(),t.workFailed);
        assert.doesNotMatch(await failure.innerText(),/%/);
        for (const state of ['cancelled','failed','completed'])
            assert.equal(await page.locator('#history .lotProgress[data-work-state='+state+']').count(),1);
        assert.equal(await page.locator('#history article.workReport').count(),2);
        const measured=(position,state='running')=>{
            const lot={position,total:3,name:'Reprise',phase:'Recette',state,id:[first,second][position-1].id};
            const item=report(lot,'Lot '+position+'/3 · Recette');
            item.content.operation.percent=0;
            return item;
        };
        const left=measured(1), right=measured(2);
        const separator=message('Entre les lots');
        items.splice(0,items.length,right,separator,left);
        const verifyPositions=async()=>{
            const order=await page.locator('#history article').evaluateAll(rows=>rows.map(row=>{
                const name=row.querySelector('.lotStep strong');
                return name?.textContent.split(' ')[0] || (row.textContent.includes('Entre les lots')?'between':null);
            }).filter(Boolean));
            assert.deepEqual(order,['1/3','between','2/3']);
        };
        ongoing=snapshot(right);
        await sync();
        await verifyPositions();
        assert.match(await steps.first().innerText(),/En parallèle/);
        const spinning=page.locator('#history .lotLive');
        assert.equal(await spinning.count(),2);
        await page.evaluate(()=>workLots.refresh(active,{...workSummary(active),mode:'offline'}));
        assert.equal(await spinning.count(),0);
        await page.evaluate(()=>workLots.refresh(active,workSummary(active)));
        assert.equal(await spinning.count(),2);
        const blockedLot=measured(2,'blocked');
        items.unshift(blockedLot);
        ongoing=snapshot(blockedLot);
        await sync();
        assert.equal(await spinning.count(),1);
        assert.match(await steps.last().innerText(),/Bloqué/);
        await verifyPositions();
        const next=measured(2);
        next.content.operation.lot.completed_lot_id=first.id;
        next.content.operation.percent=33;
        items.unshift(next);
        ongoing=snapshot(next);
        await sync();
        assert.match(await steps.first().innerText(),/Terminé/);
        assert.equal(await spinning.count(),1);
        assert.equal(await page.locator('#history [data-work-state=completed].lotLive').count(),0);
        assert.match(await steps.first().innerText(),/33 %/);
        await verifyPositions();
        ongoing=null;
        items.unshift(report(undefined,'Arrêt','cancelled'));
        await sync();
        assert.match(await steps.last().innerText(),/Fin du lot non signalée/);
        assert.match(await steps.first().innerText(),/Terminé/);
        assert.equal(await spinning.count(),0);
        await verifyPositions();
        const quick = (short,state)=>{
            const item = report(undefined,'Contrôle',state);
            item.content.operation = {short,state,title:'Contrôle'};
            return item;
        };
        const taken=quick('start','running'), pause=quick('update','waiting'), done=quick('update','completed');
        items.splice(0,items.length,aside,taken);
        ongoing=snapshot(taken);
        await sync();
        const position=()=>steps.evaluate(button=>Array.from(button.closest('#history').children).indexOf(button.closest('article')));
        const initial=await position();
        assert.equal(await steps.count(),1);
        items.unshift(pause);
        ongoing=snapshot(pause);
        await sync();
        assert.equal(await position(),initial);
        assert.equal(await spinning.count(),0);
        items.unshift(done,...Array.from({length:6},(_,i)=>message('Intercalé '+i)));
        paged=true;
        ongoing=null;
        await page.goto('about:blank');
        await enter();
        assert.equal(await steps.count(),1);
        await page.waitForFunction(()=>active.history.length===5 && !active.syncing);
        const beforeAside=()=>page.evaluate(()=>{
            const button=document.querySelector('#history .lotStep');
            const later=[...document.querySelectorAll('#history article')].filter(row=>row.innerText.includes('Intercalé'));
            return later.length>0 && later.every(row=>!!(button.compareDocumentPosition(row)&Node.DOCUMENT_POSITION_FOLLOWING));
        });
        assert(await beforeAside());
        await page.evaluate(()=>syncHistory(true));
        assert.equal(await steps.count(),1);
        assert(await beforeAside());
        assert.match(await steps.innerText(),/Terminé/);
        await steps.click();
        assert.equal(await dialog.locator('.lotReports option').count(),3);
        await close(dialog);
        assert.equal(writes.length,1);
        assert.deepEqual(errors,[]);
    } finally { await page.close(); }
};
