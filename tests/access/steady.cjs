// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

// The app finds its way back alone: a late message, an update of the service, a quoted older message, an ended sign-in.
module.exports = async function steady(context, base) {
    const page = await context.browser().newPage({locale:'fr-FR', viewport:{width:360,height:780}, isMobile:true, hasTouch:true,
        extraHTTPHeaders:{'X-Fixture-Key':process.env.SOHUB_FIXTURE_KEY, Authorization:'Bearer test-web-phone'}});
    const report = require('./browser-health.cjs')(page.context());
    page.setDefaultTimeout(20000);
    const errors = [], shots = process.env.SOHUB_TEST_SHOTS;
    page.on('pageerror', e => { errors.push(e.message); console.error(e.message); });
    const later = new Date(Date.now()+3600000).toISOString(), stamp = new Date(Date.now()-60000).toISOString();
    const point = {name:'Orion Claude',id:crypto.randomUUID(),capabilities:['text.receive.v1','sync.session.v1'],session_until:later,
        activity:{client:'claude',project:'Journal',server:'Orion',state:'idle',observed_at:new Date().toISOString()}};
    const older = crypto.randomUUID(), gone = crypto.randomUUID(), delivery = crypto.randomUUID();
    const message = (text,more={}) => ({id:crypto.randomUUID(),contact_point_id:point.id,direction:'incoming',created_at:stamp,
        content:{text},deliveries:[{state:'received'}],...more});
    const waiting = {...message(),recoverable:true,content:undefined,deliveries:[{id:delivery,state:'recorded',revision:1}]};
    const items = [message('Réponse à un ancien',{in_reply_to:older}),message('Réponse à un disparu',{in_reply_to:gone})];
    let down = 0, refused = 0, check = 204;
    await page.route(base+'/app/**', route => {
        const url = new URL(route.request().url()), path = url.pathname, body = route.request().postDataJSON?.();
        if (route.request().headers()['x-sohub-check']) return route.fulfill({status:check});
        if (down) return route.fulfill({status:502,body:''});
        if (path === '/app/network.js' && route.request().method() === 'HEAD') return route.fulfill({status:200});
        if (!path.startsWith('/app/v1/')) return route.continue();
        point.activity.observed_at = new Date().toISOString();
        let result = {items:[]};
        if (path.includes('contacts.list')) result = {items:[point]};
        if (path.includes('messages.list')) result = {items,activity:point.activity,session_until:later};
        if (path.includes('messages.get')) {
            if (url.searchParams.get('message_id') === gone) return route.fulfill({status:404,json:{error:{code:'not_found'}}});
            result = {id:older,content:{text:'Le texte exact du vieux message'}};
        }
        if (path.includes('messages.inbox') && waiting.content === undefined && items.includes(waiting)) {
            if (refused < 5) { refused++; return route.fulfill({status:500,json:{error:{code:'unavailable'}}}); }
            result = {items:[{id:delivery,message_id:waiting.id,contact_point_id:point.id,revision:1,text:'Arrivé sans rien faire'}]};
        }
        if (path.includes('messages.receive')) { waiting.content = {text:'Arrivé sans rien faire'}; waiting.deliveries[0].state = 'received'; result = {id:delivery}; }
        return route.fulfill({json:{request_id:body?.request_id,result}});
    });
    const bubble = text => page.locator('#history article').filter({hasText:text});
    try {
        await page.goto(base+'/app/',{waitUntil:'domcontentloaded'});
        await page.locator('#rows .row').first().tap();
        // A quote always tells what it answers. Missing is only said when the server says so.
        await bubble('Réponse à un ancien').getByText('Le texte exact du vieux message').waitFor();
        assert.equal(await bubble('Réponse à un disparu').locator('.jump bdi').innerText(),await page.evaluate(() => t.missingQuote));
        // The first failures of a message stay silent, and nobody has to ask for it again.
        items.unshift(waiting);
        await page.evaluate(() => syncHistory(false,true));
        await page.waitForFunction(() => document.querySelector('#history').innerText.includes(t.recovering));
        await page.waitForTimeout(1200);
        assert(!(await page.locator('#history').innerText()).includes(await page.evaluate(() => t.stillLoading)));
        await bubble('Arrivé sans rien faire').waitFor();
        assert(refused === 5);
        // An update: nothing at the first refusal, one notice when it lasts, then everything resumes without a touch.
        down = 1;
        const notice = page.locator('#serviceState');
        await page.evaluate(() => load(false,true));
        await page.waitForTimeout(800);
        assert.equal(await notice.count(),0);
        await notice.waitFor();
        if (shots) await page.screenshot({path:shots+'/steady-update.png'});
        items.unshift(message('Écrit pendant la mise à jour'));
        down = 0;
        await notice.waitFor({state:'detached'});
        await bubble('Écrit pendant la mise à jour').waitFor();
        // An ended sign-in says so and leads back.
        check = 401;
        await page.evaluate(() => endAccess());
        await page.waitForFunction(() => document.querySelector('.accessEnded a:not([hidden])'));
        assert.equal(await page.locator('.accessEnded p').innerText(),JSON.parse(await page.locator('body').getAttribute('data-copy')).signedOut);
        if (shots) await page.screenshot({path:shots+'/steady-ended.png'});
        // A page left open while the person signed in again elsewhere only has to be read again.
        check = 403;
        page.once('framenavigated',() => { check = 204; });
        const reload = page.waitForNavigation();
        await page.evaluate(() => accessEnded(JSON.parse(document.body.dataset.copy),'former'));
        await reload;
        await page.locator('#history article').first().waitFor();
        assert.deepEqual(errors,[]);
        console.log('Late message, update, quoted message and ended sign-in recovered without help');
    } catch (error) {
        report('steady',error);
        throw error;
    } finally { await page.close(); }
};
