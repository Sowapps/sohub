// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

// Isolate the warning clock from live polling. remote.cjs exercises the real
// failing inbox and recovery path against the same shell.
module.exports = async function warnings(context, base) {
    const page = await context.browser().newPage({
        locale:'fr-FR', viewport:{width:320,height:760}, isMobile:true,
        extraHTTPHeaders:{'X-Fixture-Key':process.env.SOHUB_FIXTURE_KEY, Authorization:'Bearer test-web-phone'}
    });
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    const mark = page.locator('[aria-describedby="refreshDelay"]');
    const status = page.locator('#refreshDelay');
    const inbox = failed => page.evaluate(value => document.getElementById('inboxStatus').hidden = !value, failed);
    const tick = ms => page.clock.fastForward(ms);
    try {
        await page.route(base+'/app/*.js', route => route.request().url().endsWith('/personal.js')
            ? route.continue() : route.fulfill({contentType:'text/javascript',body:''}));
        await page.clock.install({time:new Date(2030,0,1)});
        await page.clock.pauseAt(new Date(2030,0,1,0,1));
        await page.goto(base+'/app/');
        await inbox(true);
        await tick(1200);
        await inbox(false);
        await tick(10000);
        assert.equal(await status.textContent(),'');
        assert.equal(await mark.count(),0);
        await inbox(true);
        await tick(5000);
        await inbox(true);
        await tick(4999);
        assert.equal(await status.textContent(),'');
        await tick(1);
        assert.equal(await mark.getAttribute('id'),'refresh');
        assert.match(await status.textContent(), /Actualisation interrompue/);
        await page.evaluate(()=>{
            document.getElementById('directory').hidden=true;
            document.getElementById('conversation').hidden=false;
            document.getElementById('draft').value='Keep me';
            document.getElementById('syncStatus').setAttribute('data-interrupted','');
        });
        await inbox(false);
        assert.equal(await mark.getAttribute('id'),'sync');
        const draft = page.locator('#draft');
        const before = await draft.boundingBox();
        await page.evaluate(()=>document.getElementById('syncStatus').removeAttribute('data-interrupted'));
        assert.equal(await status.textContent(),'');
        assert.equal(await mark.count(),0);
        assert.deepEqual(await draft.boundingBox(),before);
        assert.equal(await draft.inputValue(),'Keep me');
        await page.evaluate(()=>{
            document.getElementById('syncStatus').textContent='First load failed';
            document.getElementById('network').hidden=false;
            document.getElementById('network').textContent='Offline';
        });
        await inbox(true);
        await tick(10001);
        assert.equal(await mark.count(),0);
        assert(await page.locator('#network').isVisible());
        assert(await page.locator('#syncStatus').isVisible());
        await page.goto(base+'/app/access');
        await inbox(true);
        await tick(10000);
        assert.equal(await status.innerText(),copy.refreshRetry);
        assert(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth));
        await inbox(false);
        assert.equal(await status.textContent(),'');
        assert.deepEqual(errors,[]);
        console.log('Refresh warnings delayed, deduplicated and cleared. Offline and first-load errors retained.');
    } finally { await page.close(); }
};
