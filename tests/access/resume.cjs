// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

// A phone that slept for hours, lost its reads or reloaded the page keeps its place, its draft and its alerts.
module.exports = async function resume(context, base) {
    const page = await context.browser().newPage({locale:'fr-FR', viewport:{width:360,height:780}, isMobile:true, hasTouch:true,
        extraHTTPHeaders:{'X-Fixture-Key':process.env.SOHUB_FIXTURE_KEY, Authorization:'Bearer test-web-phone'}});
    page.setDefaultTimeout(20000);
    const errors = [];
    page.on('pageerror', e => { errors.push(e.message); console.error(e.message); });
    let hold;
    let clock = Date.now(), failing = false, reads = 0;
    const iso = (ms=0) => new Date(clock+ms).toISOString();
    const point = {name:'Orion Claude',id:crypto.randomUUID(),capabilities:['text.receive.v1','sync.session.v1']};
    const message = text => ({id:crypto.randomUUID(),contact_point_id:point.id,direction:'incoming',created_at:iso(-1000),
        content:{text},deliveries:[{state:'received'}]});
    const items = [message('Avant la veille')];
    await page.route(base+'/app/v1/**', async route => {
        const url = route.request().url(), body = route.request().postDataJSON();
        if (failing) return route.abort();
        const live = {activity:{client:'claude',project:'Journal',server:'Orion',state:'idle',observed_at:iso()},session_until:iso(8*3600000)};
        if (url.includes('messages.list')) { reads++; if (hold) await hold; }
        const result = url.includes('contacts.list') ? {items:[{...point,...live}]} : url.includes('messages.list') ? {items,...live} : {items:[]};
        return route.fulfill({json:{request_id:body?.request_id,result}});
    });
    await page.route(base+'/app/quota', route => route.fulfill({json:{readings:[]}}));
    await page.addInitScript(() => {
        let hidden = false;
        Object.defineProperty(document,'hidden',{get:()=>hidden});
        Object.defineProperty(document,'visibilityState',{get:()=>hidden ? 'hidden' : 'visible'});
        window.sleepPage = value => { hidden = value; document.dispatchEvent(new Event('visibilitychange')); if (!value) window.dispatchEvent(new Event('focus')); };
    });
    const texts = () => page.locator('#history article').allInnerTexts();
    const shows = text => page.waitForFunction(value=>[...document.querySelectorAll('#history article')].some(node=>node.textContent.includes(value)),text);
    try {
        await page.clock.install({time:new Date(clock)});
        await page.goto(base+'/app/');
        await page.locator('#rows .row').first().tap();
        await shows('Avant la veille');
        await page.locator('#draft').fill('Brouillon à garder');

        // Three hours asleep. The first visible second reads again, without a reload or a new sign-in.
        await page.evaluate(()=>window.sleepPage(true));
        const before = reads;
        await page.clock.fastForward(3*3600000);
        clock += 3*3600000;
        assert(reads-before <= 1, 'A sleeping page does not keep reading');
        items.unshift(message('Arrivé pendant la veille'));
        let release;
        hold=new Promise(resolve=>{release=resolve;});
        await page.evaluate(()=>window.sleepPage(false));
        await page.clock.runFor(500);
        await page.locator('#syncStatus[data-loading]').waitFor({timeout:3000});
        assert(await page.locator('#syncStatus').evaluate(node=>{
            const rect=node.getBoundingClientRect();
            return node.textContent && rect.top>=0 && rect.bottom<=visualViewport.height
                && node.contains(document.elementFromPoint(rect.x+rect.width/2,rect.y+rect.height/2));
        }), 'The wake indicator is in the viewport above the retained thread');
        release();
        hold=null;
        await page.clock.runFor(2500);
        await shows('Arrivé pendant la veille');
        assert.equal(await page.locator('#syncStatus[data-loading]').count(),0);
        assert.equal(await page.locator('#draft').inputValue(),'Brouillon à garder');
        assert.equal(await page.locator('#conversation').isVisible(),true);

        // Waking without a network keeps the page, then recovers by itself.
        await page.evaluate(()=>window.sleepPage(true));
        await page.clock.fastForward(1800000);
        clock += 1800000;
        failing = true;
        items.unshift(message('Arrivé pendant la coupure'));
        await page.evaluate(()=>window.sleepPage(false));
        await page.clock.runFor(4000);
        assert(!(await texts()).some(text=>text.includes('Arrivé pendant la coupure')));
        assert.equal(await page.locator('#draft').inputValue(),'Brouillon à garder');
        failing = false;
        await page.clock.runFor(40000);
        await shows('Arrivé pendant la coupure');

        // A complete reload restores the draft for the same conversation and the full history.
        await page.reload();
        await page.clock.runFor(1500);
        if (await page.locator('#conversation').isHidden()) await page.locator('#rows .row').first().tap();
        await page.clock.runFor(1500);
        await shows('Arrivé pendant la coupure');
        assert.equal((await texts()).length,3);
        await page.waitForFunction(()=>document.querySelector('#draft').value==='Brouillon à garder');
        assert(await page.locator('#conversation form button[type=submit]').isEnabled());
        assert.deepEqual(errors,[]);
        console.log('Long sleep, wake without network and complete reload passed.');
    } finally { await page.close(); }
};
