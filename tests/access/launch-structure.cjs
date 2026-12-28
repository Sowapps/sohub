// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert=require('node:assert/strict');

module.exports=async function cachedStructure(context,base) {
    // No Playwright interception here. Routing disables Chromium's network cache.
    const view=await context.browser().newContext({locale:'fr-FR', viewport:{width:390,height:815},
        extraHTTPHeaders:{'X-Fixture-Key':process.env.SOHUB_FIXTURE_KEY, Authorization:'Bearer test-web-phone'}});
    const page=await view.newPage();
    try {
        const first=await page.goto(base+'/app/');
        assert.match(first.headers()['cache-control'],/no-store/);
        const initial=await first.text();
        assert(!initial.includes('data-copy=')&&!initial.includes('id="sessionDetails"'));
        const check=()=>page.evaluate(()=>{
            const entry=performance.getEntriesByType('resource').filter(r=>/\/app\/(ui-fr|app)\.js\?v=/.test(r.name));
            return {ready:Math.round(performance.now()), idle:document.querySelectorAll('#sessionDetails').length, words:JSON.parse(document.body.dataset.copy).placeServer,
                timing:entry.map(r=>[new URL(r.name).pathname,r.transferSize]),version:document.body.dataset.version};
        });
        const cold=await check();
        assert.equal(cold.idle,1);
        assert.equal(cold.timing.length,2);
        assert(cold.timing.every(([,bytes])=>bytes>0));
        await page.goto(base+'/app/access');
        await page.goto(base+'/app/');
        const warm=await check();
        assert.equal(warm.idle,1);
        assert.equal(warm.words,cold.words);
        assert.equal(warm.timing.length,2);
        assert(warm.timing.every(([,bytes])=>bytes===0),JSON.stringify(warm.timing));
        console.log('Chromium navigation to shell sample (ms), first',cold.ready,'return',warm.ready);
        const other=await view.request.get(base+'/app/ui-en.js?v='+warm.version);
        assert.equal(other.status(),200);
        assert.match(other.headers()['cache-control'],/private/);
        assert.match(other.headers()['cache-control'],/immutable/);
        assert(!(await other.text()).includes(await page.locator('body').getAttribute('data-scope')));
        assert.equal((await view.request.get(base+'/app/ui-fr.js?v=previous')).status(),409);
        console.log('Navigation cache bytes for app.js and localized template',cold.timing,warm.timing);
    } finally {await view.close();}
};
