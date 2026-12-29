// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../web/locales/en.json');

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
    const play = phone.locator('#terminalPlayback');
    await play.click();
    assert.equal(await phone.locator('#history .screenShot').count(),0);
    assert.deepEqual(await phone.evaluate(async key=>{
        const load=async view=>(await fetch('/app/terminal-image/'+key,{headers:{'X-SoHub-View':view}})).status;
        return [await load(crypto.randomUUID()),await load(scope)];
    },ticket),[403,404]);
    await image.click();
    assert.equal(await phone.locator('#terminalZoom').getAttribute('aria-pressed'),'true');
    const menu = phone.locator('#itemMenu[open]');
    await image.click({button:'right'});
    const dl=phone.waitForEvent('download');
    await menu.getByRole('button',{name:copy.saveImage,exact:true}).click();
    const file=await dl;
    assert.match(file.suggestedFilename(),/^ecran-[\d-]+\.png$/);
    assert.equal(require('node:fs').readFileSync(await file.path()).toString('hex',0,8),'89504e470d0a1a0a');
    const save = async count=>{
        await phone.locator('#terminalZoom').press('Shift+F10');
        await menu.getByRole('button',{name:copy.terminalKeep,exact:true}).click();
        await phone.waitForFunction(n=>document.querySelectorAll('#history .screenShot').length===n,count,{timeout:18000});
    };
    await save(1);
    const previous = await image.getAttribute('src');
    const picture = response=>response.url().includes('/app/terminal-image/')
        && response.request().method()==='GET' && response.status()===200;
    const streamed = phone.waitForResponse(response=>picture(response) ||
        (response.url().includes('/app/terminal-image/') && response.request().method()==='POST'
            && response.request().headers()['x-sohub-live']==='1' && response.status()===429),{timeout:31000});
    await play.click();
    let frame = await streamed;
    if (frame.status()===429) {
        // Only a refused live ticket may wait for a fresh quota window.
        const delay = Number(frame.headers()['retry-after']);
        assert(Number.isInteger(delay) && delay>0 && delay<=60);
        frame = await phone.waitForResponse(picture,{timeout:31000+delay*1000});
    }
    assert.equal(frame.request().headers()['x-sohub-live'],'1');
    assert.match(frame.headers()['cache-control'],/no-store/);
    assert.match(frame.headers()['sohub-idle-seconds'],/^[1346]$/);
    await phone.waitForFunction(src=>document.querySelector('#terminalImage').src!==src,previous);
    assert(await image.evaluate(node=>node.naturalWidth>100 && node.naturalHeight>60));
    await play.click();
    assert(await phone.locator('#terminalSave').isHidden());
    await save(2);
    await phone.locator('#terminalClose').click();
    assert.equal(await image.getAttribute('src'),null);
    assert.equal(await phone.locator('#history .screenShot').count(),2,'Only the two manual pictures remain');
    await phone.locator('#closeDetails').click();
    // Both stay in the conversation. Deleting one leaves the other.
    const kept = phone.locator('#history .screenShot');
    await kept.last().locator('button').first().click();
    await image.waitFor();
    assert(await play.isHidden());
    assert(await phone.locator('#terminalSave').isVisible());
    await phone.locator('#terminalDelete').click();
    await phone.waitForFunction(()=>document.querySelectorAll('#history .screenShot').length===1);
    await kept.locator('.bubbleOptions').click();
    await phone.locator('#itemMenu').getByRole('button',{name:/^(Supprimer|Delete)$/}).click();
    await kept.waitFor({state:'detached'});
    console.log('Verified terminal PNG, view isolation, one-time read, kept in the conversation, refresh, deletion and close');
};
