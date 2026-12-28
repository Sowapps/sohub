// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

// Use the browser's real hit testing, capture and scrolling. A check at release
// alone would miss a motionless sheet that simply disappeared after a swipe.
module.exports = async function dragSheets(page) {
    const cdp = await page.context().newCDPSession(page);
    const finger = (type,...touchPoints) => cdp.send('Input.dispatchTouchEvent',{type,touchPoints});
    const animate = panel => panel.evaluate(node=>Promise.all(node.getAnimations().map(m=>m.finished)));
    async function gesture(selector) {
        const panel = page.locator(selector);
        await panel.waitFor();
        await animate(panel);
        const grip = await panel.locator('.handle').boundingBox();
        assert(grip && grip.height>=20,selector+' grip');
        const {y:top} = await panel.boundingBox();
        const x = grip.x+grip.width/2, y = grip.y+grip.height/2;
        const at = async distance => {
            const delta = (await panel.boundingBox()).y-top;
            assert(Math.abs(delta-distance)<2,selector+' moved '+delta+' instead of '+distance);
        };
        const start = () => finger('touchStart',{x,y});
        async function move(dy,dx=0,distance=dy) {
            await finger('touchMove',{x:x+dx,y:y+dy});
            // Chromium can coalesce a move until the next rendering frame.
            await page.evaluate(()=>new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(done))));
            await at(distance);
            assert(await panel.evaluate(node=>node.open && !node.getAnimations().length));
        }
        async function stay(type='touchEnd') {
            await finger(type);
            await animate(panel);
            assert(await panel.evaluate(node=>node.open));
            await at(0);
        }
        await start();
        await move(34);
        await move(96);
        await move(17);
        await stay();
        await start();
        await move(90);
        await stay('touchCancel');
        await start();
        await move(4,60,0);
        await move(92,65,0);
        await stay();
        if (selector==='#sessionDetails') {
            await start();
            await move(72);
            await stay();
            await start();
            await move(90);
            await finger('touchStart',{x,y:y+90},{x:x+52,y:y+90});
            await stay();
            // Back closes the native dialog during a pull. The old finger
            // must not move or dismiss a newly opened sheet.
            await start();
            await move(90);
            await panel.evaluate(node=>node.requestClose());
            await panel.waitFor({state:'hidden'});
            await page.locator('#details').evaluate(node=>node.click());
            await animate(panel);
            await finger('touchMove',{x,y:y+104});
            await stay();
        }
        await start();
        await move(48);
        await move(96);
        await finger('touchEnd');
        assert(await panel.evaluate(node=>!node.open));
        await panel.waitFor({state:'hidden'});
    }

    const sheet = page.locator('#sessionDetails');
    await page.locator('#details').tap();
    await animate(sheet);
    await sheet.evaluate(node=>node.style.maxHeight='240px');
    const {x,y} = await sheet.boundingBox();
    await finger('touchStart',{x:x+12,y:y+180});
    for (let offset=165;offset>=60;offset-=15) await finger('touchMove',{x:x+12,y:y+offset});
    await finger('touchEnd');
    await page.waitForFunction(()=>document.querySelector('#sessionDetails').scrollTop>0);
    assert.equal((await sheet.locator('.handle').boundingBox()).y,y);
    await sheet.evaluate(node=>{node.style.maxHeight='';node.scrollTop=0});
    await gesture('#sessionDetails');
    await page.locator('.bubbleOptions').tap();
    await gesture('#messageOptions');
    await page.locator('#attach').tap();
    await gesture('#mediaDialog');
    await page.emulateMedia({reducedMotion:'reduce'});
    await page.locator('#details').tap();
    await page.evaluate(()=>touch.menu('Actions',[{label:'No action',icon:'copy',run(){throw Error('Unintended action')}}]));
    await gesture('#itemMenu');
    assert(await sheet.evaluate(node=>node.matches(':modal') && node.contains(document.activeElement)));
    await gesture('#sessionDetails');
    await cdp.detach();
    const viewport = page.viewportSize();
    await page.setViewportSize({width:1100,height:800});
    await page.locator('#details').click();
    assert(await sheet.locator('.handle').isHidden());
    await page.locator('#closeDetails').click();
    await sheet.waitFor({state:'hidden'});
    await page.setViewportSize(viewport);
    await page.emulateMedia({reducedMotion:'no-preference'});
};
