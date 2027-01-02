// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const openScreen = require('./browser-open.cjs');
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
        await openScreen(page,base+'/app/',page.locator('#placeFilter summary'));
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

        // The gateway accepts the request, then the client loses the first response.
        const group = await select.locator('option').filter({hasText:t.runFirst+' · Studio'}).getAttribute('value');
        await select.selectOption(group);
        const path = '/app/v1/launches.request.v1';
        let accepted;
        await page.route(base+path, async route => {
            const response = await route.fetch();
            accepted = await response.json();
            await route.abort();
        }, {times:1});
        const replay = page.waitForResponse(response => response.url()===base+path && response.status()===200,
            {timeout:15000});
        await start.click();
        const recovered = await (await replay).json();
        assert.deepEqual(recovered,accepted);
        assert.equal(starts.length,3);
        assert.equal(starts[1].input.offer_id,group);
        assert.deepEqual(starts[1],starts[2]);
        assert.deepEqual(recovered.result.items.map(item => item.server),['South']);
        await receipt.locator('h2').filter({hasText:'South'}).waitFor();
        assert.deepEqual(errors,[]);
        console.log('Phone double tap, stop request and group receipt recovery over HTTP passed.');
    } catch (error) {
        console.error(errors, (await page.locator('.folderRuns').allInnerTexts()).join(' ').slice(0,320));
        throw error;
    } finally { await page.close(); }
};
