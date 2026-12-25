// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

// The browser reports that it is offline while the server answers, then during a real outage. Emulated offline mode
// sends the native event and flag. Requests answered by the route play a network that still works.
module.exports = async function network(context, base) {
    const own = await context.browser().newContext({locale:'fr-FR', viewport:{width:390,height:800}, isMobile:true, hasTouch:true,
        extraHTTPHeaders:{'X-Fixture-Key':process.env.SOHUB_FIXTURE_KEY, Authorization:'Bearer test-web-phone'}});
    const page = await own.newPage(), errors = [];
    page.on('pageerror', e => errors.push(e.message));
    let works = true, lists = 0;
    await page.route(base+'/app/**', async route => {
        if (!works) return route.abort('internetdisconnected');
        if (route.request().url().includes('contacts.list')) ++lists;
        try { await route.fulfill({response: await route.fetch()}); } catch { await route.abort().catch(()=>{}); }
    });
    const notice = page.locator('#network'), refresh = page.locator('#refresh');
    const reported = () => page.evaluate(() => Object.getOwnPropertyDescriptor(Navigator.prototype,'onLine').get.call(navigator));
    try {
        await page.goto(base+'/app/');
        await page.locator('#rows .row').first().waitFor();
        await page.evaluate(() => {
            window.shown = 0;
            new MutationObserver(() => { if (!document.getElementById('network').hidden) ++window.shown; })
                .observe(document.getElementById('network'),{attributes:true});
        });
        await own.setOffline(true);
        await page.waitForFunction(() => !Object.getOwnPropertyDescriptor(Navigator.prototype,'onLine').get.call(navigator));
        const before = lists;
        await page.waitForTimeout(6000);
        assert.equal(await reported(),false,'The browser keeps its wrong report');
        assert.equal(await page.evaluate(() => navigator.onLine),true);
        assert.equal(await page.evaluate(() => window.shown),0,'A wrong report never shows the offline notice');
        assert(await refresh.isEnabled());
        assert(lists > before,'Background reads continue');

        works = false;
        await notice.waitFor({state:'visible',timeout:12000});
        assert.match(await notice.innerText(),/Hors ligne/);

        works = true;
        await notice.waitFor({state:'hidden',timeout:12000});
        assert(await refresh.isEnabled());
        assert.equal(await reported(),false,'The app recovers before the browser');

        // Opened while the browser already has its wrong report.
        const late = lists;
        await page.reload();
        await page.locator('#rows .row').first().waitFor();
        assert(await notice.isHidden() && lists > late);
        await own.setOffline(false);
        await page.waitForFunction(() => navigator.onLine);
        assert(await notice.isHidden());
        assert.deepEqual(errors,[]);
    } finally { await own.close(); }
};
