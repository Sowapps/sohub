// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const path = require('node:path');
const t = require('../../web/locales/fr.json');
const uuid = () => crypto.randomUUID();
const later = (ms = 900000) => new Date(Date.now() + ms).toISOString();
const button = (parent, name) => parent.getByRole('button',{name,exact:true});

// Standalone exercise for a delegated checkout, before the shell serves the
// new asset. The browser suite opens the installed shell and uses its views.
async function local(page,base) {
    const scripts=['form-drafts','form-schema','forms','continuations','questions','actions'];
    const styles=['app','questions','forms','actions'];
    for (const name of [...scripts.map(name=>name+'.js'), ...styles.map(name=>name+'.css')]) {
        await page.route(base+'/app/'+name,route=>route.fulfill({path:path.resolve(__dirname,'../../web',name)}));
    }
    await page.route(base+'/app/',route=>route.fulfill({contentType:'text/html',body:
        '<!doctype html><html lang="fr"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'+
        styles.map(name=>'<link rel="stylesheet" href="/app/'+name+'.css">').join('')+
        scripts.map(name=>'<script defer src="/app/'+name+'.js"></script>').join('')+
        '<body data-scope="test"><div class="shell"><main><button id="refresh">Refresh</button>'+
        '<div id="continuations" hidden></div><dialog id="continuationEditor"></dialog>'+
        '<article id="history"></article><dialog id="agentActions"></dialog></main></div></body></html>'}));
    await page.addInitScript(copy=>{
        Object.assign(window,{
            t:copy, view:'contacts', active:null, rights:['actions.list'], canWrite:()=>true, blocked:false, clockOffset:0,
            touch:{say(){}, fillSheet(dialog,...nodes){dialog.replaceChildren(...nodes)}},
            element(tag,value,cls='') {
                const node=document.createElement(tag);
                node.className=cls;
                node.textContent=value;
                return node;
            },
            request:async op=>(await (await fetch('/app/v1/'+op)).json()).result
        });
    },t);
}

module.exports = async function continuations(context, origin) {
    const base=origin || 'http://127.0.0.1';
    const source=await context.newPage(), desktop=await context.newPage();
    const errors=[], sends=[], uploads=[], toggles=[];
    const point={id:uuid(),name:'Office',capabilities:['text.receive.v1'],session_until:later()};
    const action={id:uuid(),title:'Report',key:'report',version:1,revision:7,description:'Visit'};
    const form=[{id:'city',kind:'text',required:true,label:'Lieu de visite'}];
    const row={id:uuid(),direction:'incoming',contact_point_id:point.id,created_at:new Date().toISOString(),
        content:{text:'Private conversation',form},deliveries:[{state:'received'}],question_until:later()};
    const draft={id:uuid(),label:form[0].label,form,revision:0,shared:false};
    const job={id:uuid(),label:'Report',form,revision:0,shared:false};
    const file=uuid();
    const files={id:uuid(),label:'Pièce jointe',revision:4,shared:false,
        form:[{...form[0],page:2},{id:'proof',label:'Proof',kind:'file',required:true,page:2}],
        draft:{step:2,values:{city:['Paris'],proof:[file]}}};
    const items=[draft,job,files];
    let anotherRead, finishRead;
    const reads=[];
    async function setup(page) {
        page.setDefaultTimeout(7500);
        page.on('pageerror',error=>errors.push(error.message));
        if (!origin) await local(page,base);
        await page.route(base+'/app/v1/**',async route=>{
            const url=new URL(route.request().url()), op=url.pathname.split('/').pop();
            const result={items:[]};
            if (['messages.send.v1','actions.execute.v1','tasks.respond.v1'].includes(op)) sends.push(op);
            if (op==='contacts.list.v1' && page===source && url.searchParams.get('filed')!=='true') result.items=[point];
            if (op==='messages.list.v1' && page===source) Object.assign(result,{items:[row],history_scope:'office',session_until:point.session_until});
            if (op==='actions.list.v1') result.actions=[{...action,form}];
            await route.fulfill({json:{result}});
        });
        await page.route(base+'/app/form-files/**',route=>{uploads.push(route.request().url());return route.abort();});
        await page.route(base+'/app/form-drafts/**',async route=>{
            const request=route.request(), url=new URL(request.url());
            assert.equal(page===source,true);
            assert(request.headers()['x-sohub-view']);
            const item=url.pathname.endsWith(row.id) ? draft : job;
            if (item===job) {
                assert.equal(url.searchParams.get('kind'),'action');
                assert.equal(url.searchParams.get('contact'),point.id);
                assert.equal(url.searchParams.get('revision'),'7');
            }
            if (request.method()==='POST') {
                const input=request.postDataJSON();
                if (input.revision!==item.revision) return route.fulfill({status:409});
                if ('share' in input) {
                    assert(item.revision>0);
                    assert.deepEqual(Object.keys(input).sort(),['revision','share']);
                    toggles.push(input.share);
                    item.shared=input.share;
                    item.until=input.share ? later() : null;
                } else {
                    item.revision++;
                    item.draft={step:input.step,values:input.values};
                }
            }
            await route.fulfill({json:{revision:item.revision,draft:item.draft || null,shared:item.shared,shared_until:item.until}});
        });
        await page.route(base+'/app/form-continuations**',async route=>{
            const req=route.request(), url=new URL(req.url());
            assert(req.headers()['x-sohub-view']);
            const available=items.filter(item=>item.shared && Date.parse(item.until)>Date.now());
            if (url.pathname==='/app/form-continuations') {
                if (page===desktop) reads.push(url.pathname);
                return route.fulfill({json:{items:page===desktop ? available.map(({id,label,until})=>({id,label,until})) : []}});
            }
            assert.equal(page===desktop,true);
            const item=available.find(entry=>url.pathname.endsWith('/'+entry.id));
            if (!item) return route.fulfill({status:404});
            if (req.method()==='POST') {
                assert.equal(req.headers()['content-type'],'application/json');
                const data=req.postDataJSON();
                assert.deepEqual(Object.keys(data).sort(),['revision','step','values']);
                assert.equal('proof' in data.values,false);
                if (data.revision!==item.revision) return route.fulfill({status:409});
                item.draft={step:data.step,values:{...item.draft.values,...data.values}};
                return route.fulfill({json:{revision:++item.revision}});
            }
            if (anotherRead) {anotherRead(); await new Promise(resolve=>{finishRead=resolve});}
            const {form,revision,draft,until}=item;
            await route.fulfill({json:{form,revision,draft,until}});
        });
        await page.goto(base+'/app/');
    }
    try {
        await source.setViewportSize({width:320,height:760});
        await desktop.setViewportSize({width:1100,height:800});
        await setup(desktop);
        await setup(source);
        if (origin) {
            await source.locator('#rows button').first().click();
            await source.waitForFunction(()=>active?.authorized);
        } else await source.evaluate(({row,point})=>{
            const incoming={...row,state:'received',text:row.content.text,form:row.content.form};
            window.active={point,history:[incoming],queue:[]};
            document.querySelector('#history').append(questionCard(active,incoming));
        },{row,point});
        const card=source.locator('#history .questionCard');
        const city=card.locator('input[type=text]');
        const list=desktop.locator('#continuations');
        const edit=desktop.locator('#continuationEditor');
        const remote=edit.locator('input[type=text]');
        const focus=page=>page.evaluate(()=>window.dispatchEvent(new Event('focus')));
        await card.waitFor();
        assert(reads.length>0);
        assert.equal(await list.isVisible(),false);
        assert.equal(await button(card,t.continueDevices).isVisible(),false);
        await city.fill('Lille');
        await button(card,t.continueDevices).click();
        assert.deepEqual(toggles,[]);
        await button(card,t.startSharing).click();
        await button(card,t.stopSharing).waitFor();
        assert.deepEqual(draft.draft.values.city,['Lille']);
        const observed=reads.length;
        await desktop.evaluate(()=>{
            for (let i=0;i<8;i++) document.dispatchEvent(new Event('sohub-rows'));
        });
        await desktop.waitForTimeout(100);
        assert.equal(reads.length,observed,'Contact redraws cannot flood draft discovery');
        await desktop.locator('#refresh').click();
        await list.getByText(draft.label,{exact:false}).click();
        assert.equal(await remote.inputValue(),'Lille');
        assert.equal(await edit.locator('.questionSend, [type=submit], a').count(),0);
        assert(!/Private conversation|GO/.test(await edit.textContent()));
        await remote.fill('Lyon');
        await remote.press('Enter');
        assert.deepEqual(draft.draft.values.city,['Lille']);
        await button(edit,t.saveSharedDraft).click();
        await edit.getByText(t.sharedDraftSaved).waitFor();
        await focus(source);
        await button(card,t.getDraft).waitFor();
        assert.equal(await city.inputValue(),'Lille');
        await city.fill('Tours');
        await button(card,t.keepDraft).click();
        assert.equal(await city.inputValue(),'Tours');
        assert.deepEqual(draft.draft.values.city,['Lyon']);
        await button(card,t.checkDraft).click();
        await button(card,t.getDraft).click();
        assert.equal(await city.inputValue(),'Lyon');
        const saved=source.waitForResponse(r=>r.url().includes('/form-drafts/') && r.request().method()==='POST' && r.ok());
        await city.fill('Angers');
        await saved;
        await remote.fill('Brest');
        await button(edit,t.saveSharedDraft).click();
        await edit.getByText(t.formDraftConflict).waitFor();
        assert.deepEqual(draft.draft.values.city,['Angers']);
        assert.equal(await remote.inputValue(),'Brest');
        const read=new Promise(resolve=>{anotherRead=resolve});
        await button(edit,t.getDraft).click();
        await read;
        await remote.fill('Nancy');
        anotherRead=null;
        finishRead();
        await edit.getByText(t.formDraftConflict).waitFor();
        assert.equal(await remote.inputValue(),'Nancy');
        await button(edit,t.getDraft).click();
        await edit.getByText(t.draftRecovered).waitFor();
        assert.equal(await remote.inputValue(),'Angers');
        await button(card,t.stopSharing).click();
        await card.getByText(t.sharingStopped).waitFor();
        await button(edit,t.saveSharedDraft).click();
        await edit.waitFor({state:'hidden'});
        await list.waitFor({state:'hidden'});
        assert.deepEqual(toggles,[true,false]);

        files.shared=true;
        files.until=later();
        await focus(desktop);
        await list.getByText(files.label,{exact:false}).click();
        await edit.getByText(t.formFileCount.replace('%s','1')).waitFor();
        assert.equal(await edit.locator('input[type=file],a,img').count(),0);
        assert(!(await edit.textContent()).includes(file));
        await remote.fill('Dijon');
        await button(edit,t.saveSharedDraft).click();
        await edit.getByText(t.sharedDraftSaved).waitFor();
        assert.deepEqual(files.draft.values,{city:['Dijon'],proof:[file]});
        files.until=later(1000);
        await focus(desktop);
        await edit.waitFor({state:'hidden'});
        assert.equal(await list.isVisible(),false);

        await source.evaluate(()=>SoHubActions.open(active));
        const panel=source.locator('#agentActions');
        await panel.waitFor();
        await panel.getByText(t.loading).waitFor({state:'hidden'});
        assert.match(await panel.textContent(),/Report/,errors.join(' '));
        await panel.getByRole('button',{name:/Report · v1/}).first().click();
        await panel.locator('input[type=text]').fill('Paris');
        await button(panel,t.continueDevices).click();
        await button(panel,t.startSharing).click();
        await button(panel,t.stopSharing).waitFor();
        assert.deepEqual(job.draft.values.city,['Paris']);
        await focus(desktop);
        await list.getByText(job.label,{exact:false}).click();
        assert.equal(await remote.inputValue(),'Paris');
        await desktop.evaluate(()=>document.dispatchEvent(new Event('sohub-ended')));
        assert.equal(await edit.locator('input').count(),0);
        assert.equal(await list.locator('button').count(),0);
        assert.deepEqual([...uploads,...sends,...errors],[]);
        console.log('Explicit device continuation, source and destination conflicts, stop, expiry, action and file isolation passed');
    } finally {await source.close();await desktop.close();}
};

if (require.main===module) {
    (async()=>{
        const {chromium}=require(process.env.PW);
        const browser=await chromium.launch();
        try {await module.exports(await browser.newContext({locale:'fr-FR',hasTouch:true,isMobile:true}));}
        finally {await browser.close();}
    })();
}
