// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

// The app finds its way back alone: a late message, an update of the service, a quoted older message, an ended sign-in.
module.exports = async function steady(context, base) {
    const page = await context.browser().newPage({locale:'fr-FR', viewport:{width:360,height:780}, isMobile:true, hasTouch:true,
        extraHTTPHeaders:{'X-Fixture-Key':process.env.SOHUB_FIXTURE_KEY, Authorization:'Bearer test-web-phone'}});
    const report = require('./browser-health.cjs')(page.context());
    await page.clock.install();
    const errors = [], shots = process.env.SOHUB_TEST_SHOTS;
    page.on('pageerror', e => { errors.push(e.message); console.error(e.stack); });
    const later = new Date(Date.now()+3600000).toISOString(), stamp = new Date(Date.now()-60000).toISOString();
    const point = {name:'Orion Claude',id:crypto.randomUUID(),capabilities:['text.receive.v1','sync.session.v1'],session_until:later,
        activity:{client:'claude',project:'Journal',server:'Orion',state:'idle',observed_at:new Date().toISOString()}};
    const older = crypto.randomUUID(), gone = crypto.randomUUID(), delivery = crypto.randomUUID();
    const message = (text,more={}) => ({id:crypto.randomUUID(),contact_point_id:point.id,direction:'incoming',created_at:stamp,
        content:{text},deliveries:[{state:'received'}],...more});
    const waiting = {...message(),recoverable:true,content:undefined,deliveries:[{id:delivery,state:'recorded',revision:1}]};
    const items = [message('Réponse à un ancien',{in_reply_to:older}),message('Réponse à un disparu',{in_reply_to:gone})];
    let down = 0, refused = 0, check = 204;
    const receipts = [];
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
        if (path.includes('messages.receive')) {
            receipts.push([body.input.delivery_id, body.expected_revision]);
            waiting.content = {text:'Arrivé sans rien faire'};
            waiting.deliveries[0].state = 'received';
            result = {id:delivery};
        }
        return route.fulfill({json:{request_id:body?.request_id,result}});
    });
    const bubble = text => page.locator('#history article').filter({hasText:text});
    try {
        await page.goto(base+'/app/',{waitUntil:'domcontentloaded'});
        page.setDefaultTimeout(20000);
        await page.locator('#rows .row').first().tap();
        // Entering never focuses the draft. Only a reply or the person's own tap does.
        const draft = page.locator('#draft');
        const focus = () => page.evaluate(() => document.activeElement === document.querySelector('#draft') ? 'draft'
            : document.activeElement === document.querySelector('#conversation h1') ? 'thread' : 'other');
        await page.waitForFunction(() => active?.initialized && !document.querySelector('#draft').readOnly);
        assert.equal(await focus(),'thread');
        await draft.fill('Brouillon conservé');
        const entered = async () => {
            await page.waitForFunction(() => active?.initialized && !document.querySelector('#draft').readOnly);
            assert.equal(await focus(),'thread');
            assert.equal(await draft.inputValue(),'Brouillon conservé');
        };
        await page.waitForFunction(() => !active.draftSaving && active.savedDraft === active.text);
        await page.locator('#back').tap();
        await page.locator('#rows .row').first().tap();
        await entered();
        await draft.focus();
        await page.evaluate(() => openNotification({contact:active.point.id,view:scope}));
        await page.waitForFunction(() => !document.body.dataset.notice);
        await entered();
        await draft.focus();
        await page.evaluate(() => select(active.point));
        await entered();
        await page.evaluate(() => selectReply(active,active.history.find(item => canReply(active,item))));
        assert.equal(await focus(),'draft');
        await page.evaluate(() => syncHistory(false,true));
        assert.equal(await focus(),'draft');
        await page.evaluate(() => cancelReply());
        await draft.fill('');
        // A quote always tells what it answers. Missing is only said when the server says so.
        await bubble('Réponse à un ancien').getByText('Le texte exact du vieux message').waitFor();
        assert.equal(await bubble('Réponse à un disparu').locator('.jump bdi').innerText(),await page.evaluate(() => t.missingQuote));
        // The first failures of a message stay silent, and nobody has to ask for it again.
        items.unshift(waiting);
        await page.evaluate(() => syncHistory(false,true));
        await page.waitForFunction(() => document.querySelector('#history').innerText.includes(t.recovering));
        await page.clock.fastForward(1200);
        assert(!(await page.locator('#history').innerText()).includes(await page.evaluate(() => t.stillLoading)));
        // Advance only browser time. Leave the actual network, inbox,
        // retries and receipt submission under application control.
        for (let step=0; step<32 && !receipts.length; step++) {
            await page.clock.fastForward(1000);
            await page.evaluate(() => new Promise(resolve=>requestAnimationFrame(()=>resolve())));
        }
        const arrived = bubble('Arrivé sans rien faire');
        await arrived.waitFor();
        assert.equal(refused,5);
        assert.equal(await arrived.count(),1);
        assert.deepEqual(receipts,[[delivery,1]]);
        // An update: nothing at the first refusal, one notice when it lasts, then everything resumes without a touch.
        down = 1;
        const notice = page.locator('#serviceState');
        await page.evaluate(() => load(false,true));
        await page.clock.fastForward(800);
        assert.equal(await notice.count(),0);
        await page.clock.fastForward(1000);
        await notice.waitFor();
        if (shots) await page.screenshot({path:shots+'/steady-update.png'});
        items.unshift(message('Écrit pendant la mise à jour'));
        down = 0;
        await page.clock.fastForward(1600);
        await notice.waitFor({state:'detached'});
        await bubble('Écrit pendant la mise à jour').waitFor();
        // An ended sign-in says so and leads back.
        check = 401;
        await page.evaluate(() => endAccess());
        await page.waitForFunction(() => document.querySelector('.accessEnded a:not([hidden])'));
        assert.equal(await page.locator('.accessEnded p').innerText(),JSON.parse(await page.locator('body').getAttribute('data-copy')).signedOut);
        // Late callbacks must not render controls after the shell was removed.
        await page.clock.fastForward(2*await page.evaluate(()=>readTimeout));
        await page.evaluate(()=>document.dispatchEvent(new Event('visibilitychange')));
        assert.deepEqual(errors,[]);
        if (shots) await page.screenshot({path:shots+'/steady-ended.png'});
        // A page left open while the person signed in again elsewhere only has to be read again.
        check = 403;
        page.once('framenavigated',() => { check = 204; });
        // Observe the actual return of the conversation below. Unrelated assets
        // are not evidence that the new sign-in restored message access.
        const {navigationMs} = require('./browser-policy.json');
        await Promise.all([
            page.waitForNavigation({waitUntil:'commit',timeout:navigationMs}),
            page.evaluate(() => accessEnded(JSON.parse(document.body.dataset.copy),'former'))
        ]);
        await arrived.waitFor();
        assert.deepEqual(receipts,[[delivery,1]]);
        assert.equal(await arrived.count(),1);
        assert.deepEqual(errors,[]);
        console.log('Late message, update, quoted message and ended sign-in recovered without help');
    } catch (error) {
        report('steady',error);
        throw error;
    } finally { await page.close(); }
};
