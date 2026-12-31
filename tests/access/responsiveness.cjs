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
        assert(first.selected);
        resume();
        await page.locator('#devices-organization .row').waitFor();
        const back = await sample('contacts');
        await page.waitForFunction(()=>!loadingDirectory);
        await context.setOffline(true);
        await page.waitForFunction(()=>!navigator.onLine);
        const offline = await sample('devices');
        console.log('Directory latency',JSON.stringify({first,back,offline}));
    } finally {
        resume();
        await page.close();
    }
};
