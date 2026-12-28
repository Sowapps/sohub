// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const t = require('../../web/locales/fr.json');

module.exports = async function launchLive(context,base) {
    const page = await context.newPage(), errors=[], starts=[];
    page.setDefaultTimeout(7500);
    page.on('pageerror', error => errors.push(error.message));
    page.on('request', request => {
        if (request.url().endsWith('/launches.request.v1')) starts.push(request.postDataJSON());
    });
    try {
        await page.goto(base+'/app/');
        await page.locator('#placeFilter summary').click();
        const view=page.locator('.folderRuns');
        const start=view.getByRole('button',{name:t.runStart});
        await start.waitFor();
        const select=view.locator('article').first().locator('select').first();
        const target = await select.locator('option').filter({hasText:'North'}).first().getAttribute('value');
        await select.selectOption(target);
        await start.evaluate(node=>{node.click();node.click();});
        const receipt=view.locator('article').nth(1);
        await receipt.getByText(t.runStop,{exact:true}).click();
        await receipt.getByText(t.runStopping,{exact:false}).first().waitFor();
        assert.equal(starts.length,1);
        assert.equal(starts[0].input.offer_id,target);
        assert.deepEqual(errors,[]);
        console.log('Unmocked browser, phone double tap, stored receipt and stop request passed.');
    } catch (error) {
        console.error(errors, (await page.locator('.folderRuns').allInnerTexts()).join(' ').slice(0,320));
        throw error;
    } finally { await page.close(); }
};
