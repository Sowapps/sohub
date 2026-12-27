// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function capture(phone) {
    await phone.locator('#details').click();
    const button = phone.locator('#terminalCapture');
    await button.waitFor({timeout:6000});
    let refusedAt;
    await phone.route('**/app/terminal-image/**',route=>{
        assert.equal(route.request().method(),'POST');
        refusedAt=Date.now();
        return route.fulfill({status:429,headers:{'Retry-After':'1'},body:''});
    },{times:1});
    const pending = phone.waitForResponse(r=>r.url().includes('/app/terminal-image/')
        && r.request().method()==='POST' && r.status()!==429,{timeout:31000});
    await button.click();
    const request = await pending;
    assert.equal(request.status(),202);
    assert(Date.now()-refusedAt>=1000);
    console.log('Terminal image respected the admission delay before creating its ticket');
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
    assert.match(file.suggestedFilename(),/^ecran-[\d-]+\.png$/);
    assert.equal(require('node:fs').readFileSync(await file.path()).toString('hex',0,8),'89504e470d0a1a0a');
    await phone.locator('#terminalRefresh').click();
    await phone.waitForFunction(()=>document.querySelectorAll('#history .screenShot').length===2,null,{timeout:18000});
    await image.waitFor({timeout:18000});
    await phone.locator('#terminalClose').click();
    assert.equal(await image.getAttribute('src'),null);
    const streamed = phone.waitForResponse(response=>response.url().includes('/app/terminal-image/')
        && response.request().method()==='GET' && response.status()===200,{timeout:31000});
    await phone.locator('#terminalLive').click();
    const frame = await streamed;
    assert.equal(frame.request().headers()['x-sohub-live'],'1');
    assert.match(frame.headers()['cache-control'],/no-store/);
    assert.match(frame.headers()['sohub-idle-seconds'],/^[1246]$/);
    await image.waitFor();
    assert(await image.evaluate(node=>node.naturalWidth>100 && node.naturalHeight>60));
    await phone.locator('#terminalPlayback').click();
    assert(await phone.locator('#terminalSave').isHidden());
    await phone.locator('#terminalClose').click();
    assert.equal(await image.getAttribute('src'),null);
    assert.equal(await phone.locator('#history .screenShot').count(),2,'Only the two manual pictures remain');
    await phone.locator('#closeDetails').click();
    // Both stay in the conversation. Deleting one leaves the other.
    const kept = phone.locator('#history .screenShot');
    await kept.last().locator('button').first().click();
    await image.waitFor();
    assert(await phone.locator('#terminalRefresh').isHidden());
    await phone.locator('#terminalDelete').click();
    await phone.waitForFunction(()=>document.querySelectorAll('#history .screenShot').length===1);
    await kept.locator('.bubbleOptions').click();
    await phone.locator('#itemMenu').getByRole('button',{name:/^(Supprimer|Delete)$/}).click();
    await kept.waitFor({state:'detached'});
    console.log('Verified terminal PNG, view isolation, one-time read, kept in the conversation, refresh, deletion and close');
};
