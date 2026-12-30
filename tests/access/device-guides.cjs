// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function(context, base) {
    for (const language of ['fr','en']) {
        const t = require('../../web/locales/'+language+'.json');
        const english = language === 'en' ? await context.browser().newContext({
            locale:'en-GB', viewport:{width:320,height:760}, isMobile:true, hasTouch:true,
            extraHTTPHeaders:{'X-Fixture-Key':process.env.SOHUB_FIXTURE_KEY, Authorization:'Bearer test-web-phone'}
        }) : null;
        const page = await (english || context).newPage();
        const errors = [], writes = [];
        page.on('pageerror', error => errors.push(error.message));
        page.setDefaultTimeout(7500);
        let interrupt = false;
        await page.route(base+'/app/guides**', async route => {
            if (route.request().method() !== 'POST') return route.continue();
            const payload = route.request().postDataJSON();
            writes.push(payload);
            if (interrupt) {
                // Commit before dropping the response. A retry would now be a duplicate.
                const receipt = await route.fetch();
                assert.equal(receipt.status(), 200);
                return route.abort();
            }
            return route.continue();
        });
        try {
            await page.goto(base+'/app/access');
            assert.equal(await page.locator('html').getAttribute('lang'),language);
            const device = page.locator('#sections .row').filter({hasText:'Mobile'});
            await device.getByRole('button',{name:t.deviceGuides}).click();
            const panel = page.locator('dialog .deviceGuides');
            const plans = panel.locator('details').filter({hasText:t.guides_plans});
            const adopt = plans.getByRole('button',{name:t.guides_adopt.replace('%d',2)});
            const withdraw = plans.getByRole('button',{name:t.guides_withdraw.replace('%d',2)});
            await plans.locator('summary').click();
            await adopt.waitFor();
            await page.evaluate(() => document.documentElement.style.fontSize = '125%');
            assert.ok(await adopt.evaluate(button=>button.getBoundingClientRect().height >= 44));
            assert.ok(await panel.evaluate(panel=>panel.scrollWidth <= panel.clientWidth+1));
            assert.equal(await panel.locator('details').count(),4);
            await adopt.evaluate(button=>{button.click(); button.click();});
            await withdraw.waitFor();
            assert.equal(writes.length,1);
            assert.equal(writes[0].module,'plans');
            assert.equal(writes[0].decision,'adopt');
            assert.ok((await panel.locator('[role=status]').innerText()).includes(t.saved));
            assert.ok((await panel.locator('details').filter({hasText:t.guides_night}).locator('summary').innerText())
                .includes(t.guidesAvailable.replace('%d',1)));
            interrupt = true;
            await withdraw.click();
            await panel.getByText(t.guidesUnknown).waitFor();
            assert.equal(await panel.locator('details').count(),0);
            await panel.getByRole('button',{name:t.guidesCheck}).click();
            await adopt.waitFor();
            assert.equal(writes.length,2);
            assert.equal(writes[1].decision,'withdraw');
            assert.ok((await plans.locator('summary').innerText()).includes(t.guidesWithdrawn));
            assert.deepEqual(errors,[]);
        } finally {
            await page.close();
            await english?.close();
        }
    }
};
