// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const path = require('node:path');
const t = require('../../web/locales/fr.json');

// Isolate the browser interactions from authentication, host execution and the data store.
async function exercise(browser) {
    const page = await browser.newPage({locale:'fr-FR', viewport:{width:320,height:680}, hasTouch:true});
    page.setDefaultTimeout(5000);
    const errors = [], writes = [], reads = [], actions = [];
    page.on('pageerror', error => errors.push(error.message));
    const base = 'https://workshop.test';
    const target = {id:crypto.randomUUID(), folder:'Workshop', server:'North', group:'Studio',
        revision:'one', available:true, scope:'target'};
    const offers = [target, ...['group','network','all'].map(scope => ({...target,scope,id:crypto.randomUUID()})),
        {...target, id:crypto.randomUUID(), server:'South', available:false}];
    const agent = {id:crypto.randomUUID(), label:'Reviewer', server:'North', project:'Workshop',
        state:'stopped',actions:['background']};
    const contact = crypto.randomUUID();
    let agents = [agent], fresh = true, conflict = false, lost = true;
    let listing, denied = false;
    const run = {id:crypto.randomUUID(), folder:'Workshop', server:'North', state:'waiting', revision:1, percent:50,
        author:'Sam', retryable:false, created_at:new Date().toISOString(), kind:'images', question:'include_count'};
    const older = {...run,id:crypto.randomUUID(),author:'Earlier',state:'completed',percent:100};
    const rights = ['launches.list','launches.request','launches.respond'];
    const shell = () => '<!doctype html><html lang="fr"><meta charset="utf-8"><link rel="stylesheet" href="/sessions.css">'
        + '<link rel="stylesheet" href="/folder-runs.css"><body><details id="placeFilter" hidden><summary>Places</summary>'
        + '<select id="placeServer"><option value="">All</option></select>'
        + '<select id="placeProject"><option value="">All</option></select>'
        + '<span id="placeChosen"></span><button id="placeReset">Reset</button>'
        + '<section id="folderAgents"><p></p><div></div></section></details><div id="rows"></div><p id="placeStatus"></p>'
        + '<script src="/folder-runs.js"></script><script src="/sessions.js"></script><script>'
        + 'const t='+JSON.stringify(t)+',rights='+JSON.stringify(rights)+',scope="workshop",clockOffset=0,retryAt=0;'
        + 'const startRead=()=>0,lateRead=()=>false,view="contacts",blocked=false;let active=null;'
        + 'const element=(tag,text,css="")=>Object.assign(document.createElement(tag),{textContent:text,className:css});'
        + 'const select=p=>window.opened=p.id,currentSession=async id=>({id});'
        + 'const touch={copy:async text=>{window.copied=text;return true},say:text=>window.notice=text};'
        + 'async function request(path,body){ const res=await fetch("/app/v1/"+path,body?{method:"POST",body:JSON.stringify(body)}:{});'
        + 'if(!res.ok)throw Object.assign(Error(),{status:res.status});return (await res.json()).result; }'
        + 'sessions.places(true);</script></body></html>';
    await page.route(base+'/**', async route => {
        const req = route.request(), url = new URL(req.url()), query = Object.fromEntries(url.searchParams);
        if (url.pathname === '/') return route.fulfill({contentType:'text/html', body:shell()});
        if (/^\/(sessions|folder-runs)\.(js|css)$/.test(url.pathname)) {
            return route.fulfill({path:path.join(__dirname,'../../web',url.pathname)});
        }
        if (url.pathname === '/app/agents') {
            if (req.method() === 'GET') return route.fulfill({json:{items:agents,fresh,expires_in:60}});
            actions.push(req.postData());
            if (req.postData().endsWith(' join')) return route.fulfill({json:{contact}});
            const stopping = req.postData().endsWith(' stop');
            agents = [{...agent,state:stopping?'stopped':'running',actions:[stopping?'restart':'stop']}];
            return route.fulfill({status:204});
        }
        if (url.pathname === '/app/v1/launches.list.v1') {
            reads.push(query);
            if (query.run_id && denied) return route.fulfill({status:404});
            if (query.run_id && listing) {
                const first = query.cursor ? 20 : 0;
                const names = listing.filter(name=>name.toLowerCase().includes((query.name || '').toLowerCase()));
                const result = {items:[run], offers:[], lines:names.slice(first,first+20),
                    next:names.length>first+20?'2':undefined};
                return route.fulfill({json:{result}});
            }
            const result = query.run_id ? {items:[run], offers:[], lines:query.cursor?['Last file']:['README.md','Guide.md'],
                next:query.cursor?undefined:'2'} : {items:query.cursor?[older]:[run], offers,next:query.cursor?undefined:older.id};
            return route.fulfill({json:{result}});
        }
        if (['/app/v1/launches.request.v1','/app/v1/launches.respond.v1'].includes(url.pathname)) {
            const body = req.postDataJSON();
            writes.push(body);
            if (lost) { lost = false; return route.abort(); }
            if (conflict) return route.fulfill({status:409});
            if (body.input.action) {
                run.revision++;
                if (body.input.action === 'stop') Object.assign(run,{state:'stop_requested'});
                else if (body.input.action === 'retry') Object.assign(run,{state:'running',retryable:false});
                else Object.assign(run,{state:'running',answer:body.input.action});
            }
            return route.fulfill({json:{request_id:body.request_id,result:{items:[run]}}});
        }
        return route.abort();
    });
    const panel = page.locator('.folderRuns'), history = panel.locator('.runList');
    const button = (name, from = panel) => from.getByRole('button',{name,exact:true});
    const action = page.locator('#folderAgents button');
    const refresh = () => page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
    const open = () => page.locator('#placeFilter summary').click();
    const double = node => node.evaluate(item => { item.click(); item.click(); });
    try {
        await page.goto(base);
        await open();
        await history.locator('button').waitFor();
        const choices = panel.getByLabel(t.runInspect);
        assert.equal(await choices.locator('option').count(),5);
        assert(await choices.locator('option').last().isDisabled());
        for (const width of [320,390,1024]) {
            await page.setViewportSize({width,height:680});
            assert((await button(t.runStart).boundingBox()).height >= 44);
            assert(await panel.evaluate(n=>n.scrollWidth<=n.clientWidth));
        }
        await page.setViewportSize({width:320,height:680});
        await choices.selectOption(offers[2].id);
        await panel.getByLabel(t.runType).selectOption('images');
        await double(button(t.runStart));
        await panel.getByText(t.runChecking).waitFor();
        await refresh();
        await button(t.runYes).waitFor();
        await panel.getByText(t.runCount).waitFor();
        assert.equal(writes.length,2);
        assert.deepEqual(writes[0],writes[1],'Lost receipt retries the identical request');
        assert.deepEqual(writes[0].input,{offer_id:offers[2].id,revision:'one',kind:'images'});
        offers.splice(2,1);
        await refresh();
        await page.waitForFunction(()=>document.querySelector('.folderRuns select').value==='');
        assert(await button(t.runStart).isDisabled(),'A withdrawn offer cannot silently redirect a start');
        await page.reload();
        await open();
        await history.locator('button').click();
        await button(t.runNo).waitFor();
        await button(t.runCopy).click();
        assert.equal(await page.evaluate(()=>window.copied),'README.md\nGuide.md');
        await panel.locator('textarea').evaluate(n=>n.setSelectionRange(0,6));
        await button(t.runSelection).click();
        assert.equal(await page.evaluate(()=>window.copied),'README');
        await button(t.runNext).first().click();
        await page.waitForFunction(()=>document.querySelector('.folderRuns textarea')?.value==='Last file');
        assert.deepEqual(reads.at(-1),{run_id:run.id,cursor:'2'});
        await button(t.runPrevious).first().click();
        await button(t.runCopy).click();
        await double(button(t.runNo));
        await panel.locator('strong').waitFor();
        assert.deepEqual(writes[2].input,{run_id:run.id,expected_revision:1,action:'no'});
        assert.equal(writes.length,3);
        assert.equal(await button(t.runYes).count(),0);
        conflict = true;
        await button(t.runStop).click();
        await panel.getByText(t.runRefused).waitFor();
        conflict = false;
        await button(t.runStop).click();
        await button(t.runStop).waitFor({state:'detached'});
        assert.equal(writes.at(-1).input.action,'stop');
        Object.assign(run,{state:'failed',retryable:true});
        await refresh();
        await button(t.runRetry).click();
        await button(t.runRetry).waitFor({state:'detached'});
        assert.equal(writes.at(-1).input.action,'retry');
        await button(t.close).click();
        await button(t.runFilters).click();
        const filters = panel.locator('form');
        await filters.getByLabel(t.runFolder).fill('Workshop');
        await filters.getByLabel(t.runAuthor).fill('Sam');
        await filters.getByLabel(t.runStatus).selectOption('running');
        await filters.getByLabel(t.runDate).fill('2026-03-08');
        await button(t.runApply).click();
        await button(t.runNext).click();
        await history.getByText(/Earlier/).waitFor();
        assert.deepEqual(reads.at(-1),{folder:'Workshop',author:'Sam',state:'running',date:'2026-03-08',cursor:older.id});
        await button(t.runPrevious).click();
        await history.getByText(/Sam/).waitFor();
        await page.locator('#placeServer').selectOption('North');
        await page.locator('#placeProject').selectOption('Workshop');
        await double(action);
        await page.getByText(t.folderEnd,{exact:true}).click();
        await page.getByText(t.folderRestart,{exact:true}).click();
        await page.getByText(t.folderEnd,{exact:true}).waitFor();
        assert.deepEqual(actions,['background','stop','restart'].map(name=>agent.id+' '+name));
        agents = [{...agent,state:'running',actions:[]}];
        await refresh();
        await action.waitFor({state:'detached'});
        agents[0].actions = ['join'];
        await refresh();
        await action.click();
        await page.waitForFunction(id=>window.opened===id,contact);
        assert.equal(actions.at(-1),agent.id+' join');
        fresh = false;
        await refresh();
        await action.waitFor({state:'detached'});
        // Only a current grant and an explicit choice enable hidden names.
        const hidden = panel.getByLabel(t.runHidden);
        assert(await hidden.isDisabled());
        target.hidden_names=true;
        await refresh();
        await choices.selectOption(target.id);
        assert(!await hidden.isChecked());
        await hidden.check();
        await choices.selectOption(offers[1].id);
        assert(!await hidden.isChecked() && await hidden.isDisabled());
        await choices.selectOption(target.id);
        await hidden.check();
        await panel.getByLabel(t.runType).selectOption('documents');
        listing = [...Array.from({length:20},(_,i)=>'File-'+i+'.md'),'.plan.md'];
        Object.assign(run,{state:'completed',kind:'documents',hidden_names:true,percent:100});
        delete run.question;
        await button(t.runStart).click();
        const search = panel.getByLabel(t.runSearch), names = panel.getByLabel(t.runOutput);
        await names.waitFor();
        assert.deepEqual(writes.at(-1).input,{offer_id:target.id,revision:'one',kind:'documents',hidden_names:true});
        const count = writes.length;
        await search.fill('PLAN');
        await page.waitForFunction(()=>document.querySelector('.runResults textarea')?.value==='.plan.md');
        assert.deepEqual(reads.at(-1),{run_id:run.id,name:'PLAN'});
        assert(await search.evaluate(node=>document.activeElement===node));
        await search.fill('missing');
        await panel.getByText(t.runNoMatch).waitFor();
        assert.equal(await names.count(),0);
        listing = [];
        await search.fill('');
        await panel.getByText(t.runEmpty).waitFor();
        listing = ['.visible.md'];
        await refresh();
        await names.waitFor();
        const navigate = value => page.evaluate(next => {
            document.dispatchEvent(new Event('sohub-navigating'));
            active = next;
        },value);
        await navigate({});
        assert(!await panel.isVisible());
        assert.equal(await names.count(),0);
        assert.equal(await button(t.runCopy).count(),0);
        denied = true;
        delete target.hidden_names;
        await navigate(null);
        await panel.getByText(t.runDenied).waitFor();
        assert.equal(await names.count(),0);
        assert(await hidden.isDisabled() && !await hidden.isChecked());
        assert.equal(writes.length,count,'Searching and withdrawal cannot trigger another inspection');
        listing = undefined;
        denied = false;
        delete run.hidden_names;
        await page.context().setOffline(true);
        await panel.getByText(t.offlineMessage).waitFor();
        assert(await button(t.runStart).isDisabled());
        await page.context().setOffline(false);
        rights.splice(1);
        await page.reload();
        await open();
        await history.locator('button').click();
        await button(t.runCopy).waitFor();
        assert.equal(await button(t.runStart).count(),0);
        assert.equal(await button(t.runStop).count(),0);
        rights.length = 0;
        await page.reload();
        assert.equal(await panel.count(),0);
        assert.deepEqual(errors,[]);
        console.log('Folder selection, host actions, receipt replay, responses, output and filtered history passed.');
    } finally { await page.close(); }
    await require('./agent-start.cjs')(browser);
}

module.exports = async context => exercise(context.browser());
if (require.main === module) {
    require('playwright').chromium.launch().then(async browser => {
        try { await exercise(browser); } finally { await browser.close(); }
    }).catch(error => { console.error(error); process.exitCode = 1; });
}
