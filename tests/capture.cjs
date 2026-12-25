// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function capture(phone) {
    await phone.locator('#details').click();
    const button = phone.locator('#terminalCapture');
    await button.waitFor({timeout:6000});
    const pending = phone.waitForResponse(r=>r.url().includes('/app/terminal-image/') && r.request().method()==='POST');
    await button.click();
    const request = await pending;
    assert.equal(request.status(),202);
    const {ticket} = await request.json();
    const image = phone.locator('#terminalImage');
    await image.waitFor({timeout:18000});
    assert(await image.evaluate(node=>node.naturalWidth>100 && node.naturalHeight>60));
    assert.deepEqual(await phone.evaluate(async key=>{
        const load=async view=>(await fetch('/app/terminal-image/'+key,{headers:{'X-SoHub-View':view}})).status;
        return [await load(crypto.randomUUID()),await load(scope)];
    },ticket),[403,404]);
    await phone.locator('#terminalZoom').click();
    assert.equal(await phone.locator('#terminalZoom').getAttribute('aria-pressed'),'true');
    const dl=phone.waitForEvent('download');
    await phone.locator('#terminalSave').click();
    const file=await dl;
    assert.equal(file.suggestedFilename(),'terminal.png');
    assert.equal(require('node:fs').readFileSync(await file.path()).toString('hex',0,8),'89504e470d0a1a0a');
    await phone.evaluate(()=>{
        const original=Date.now;
        Date.now=()=>original()+301000;
        document.dispatchEvent(new Event('visibilitychange'));
        Date.now=original;
    });
    assert.equal(await image.getAttribute('src'),null);
    assert(await phone.locator('#terminalSave').isHidden());
    await phone.locator('#terminalRefresh').click();
    await image.waitFor({timeout:18000});
    await phone.locator('#terminalClose').click();
    assert.equal(await image.getAttribute('src'),null);
    await phone.locator('#closeDetails').click();
    console.log('Verified terminal PNG, view isolation, one-time read, expiry, refresh and close');
};
