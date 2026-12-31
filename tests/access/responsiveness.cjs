// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

// Hold the transport past the first frame. Record scheduling separately from DOM feedback.
module.exports = async function responsiveness(context, base) {
    const page = await context.newPage();
    page.setDefaultTimeout(9000);
    const device = {name:'Orion',id:crypto.randomUUID(),owner_kind:'organization',revision:1};
    let resume;
    const pending = new Promise(resolve=>{resume=resolve;});
    try {
        await page.route(base+'/app/v1/devices.list.v1**', async route=>{
            await pending;
            await route.fulfill({json:{result:{items:[device]}}});
        });
        await page.goto(base+'/app/');
        await page.waitForFunction(()=>view==='contacts' && !loadingDirectory);
        const sample = async name=>page.evaluate(async name=>{
            const start = performance.now();
            document.querySelector('nav [data-view="'+name+'"]').click();
            const directory = document.querySelector('#directory');
            const selected = directory.dataset.view===name && !directory.hidden;
            const elapsed = () => Math.round(performance.now()-start);
            const dom = elapsed();
            await new Promise(requestAnimationFrame);
            return {selected,dom,frame:elapsed(),rows:document.querySelectorAll('#rows .row').length,
                busy:directory.getAttribute('aria-busy'),loading:document.querySelector('#feedback').offsetHeight};
        },name);
        const first = await sample('devices');
        assert(first.selected && first.busy==='true' && first.loading>=54);
        assert.equal(first.rows,0);
        assert(await page.evaluate(()=>getComputedStyle(document.querySelector('#feedback'),'::after').content!=='none'));
        resume();
        await page.locator('#devices-organization .row').waitFor();
        const back = await sample('contacts');
        await page.waitForFunction(()=>!loadingDirectory);
        assert(back.selected);
        await page.route(base+'/app/v1/devices.list.v1**',route=>route.fulfill({status:503,json:{}}),{times:1});
        const cached = await sample('devices');
        assert.equal(cached.rows,1);
        await page.waitForFunction(()=>!loadingDirectory && document.querySelector('#feedback').textContent===t.listFailed);
        assert.equal(await page.locator('#rows .row').count(),1);
        await sample('contacts');
        await page.waitForFunction(()=>!loadingDirectory);
        await page.route(base+'/app/v1/contacts.list.v1**',route=>route.fulfill({status:503,json:{}}));
        await page.evaluate(async ()=>{
            connectionStarted=Date.now();
            next='next-fixture';
            await load(true);
        });
        assert(await page.evaluate(()=>document.querySelector('#feedback').textContent===t.listFailed),
            'A failed page must not claim a pending connection or an automatic retry');
        await page.unroute(base+'/app/v1/contacts.list.v1**');
        await context.setOffline(true);
        await page.waitForFunction(()=>!navigator.onLine);
        const offline = await sample('devices');
        console.log('Directory latency',JSON.stringify({first,back,cached,offline}));
        assert(offline.selected && offline.busy==='false' && offline.rows===1);
        await context.setOffline(false);
        await page.addInitScript(()=>sessionStorage.setItem('sohub.devices.v1', JSON.stringify({
            scope:'other',items:[{id:'foreign',name:'Private device',owner_kind:'organization'}]
        })));
        await page.route(base+'/app/v1/devices.list.v1**',route=>route.abort());
        await page.reload();
        assert.equal(await page.evaluate(()=>deviceList.read(JSON.stringify(['devices',null,'']))),undefined);
    } finally {
        resume();
        await page.close();
    }
};
