// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

// A held series on a phone: visible reason, author and time, and one gesture that hands over everything before.
module.exports = async function force(context, base) {
    const page = await context.browser().newPage({locale:'fr-FR', viewport:{width:360,height:780}, isMobile:true, hasTouch:true,
        extraHTTPHeaders:{'X-Fixture-Key':process.env.SOHUB_FIXTURE_KEY, Authorization:'Bearer test-web-phone'}});
    page.setDefaultTimeout(20000);
    const errors = [], posts = [], shots = process.env.SOHUB_TEST_SHOTS;
    const shot = name => shots ? page.screenshot({path:shots+'/'+name+'.png'}) : null;
    page.on('pageerror', e => { errors.push(e.message); console.error(e.message); });
    const point = {name:'Orion Claude',id:crypto.randomUUID(),capabilities:['text.receive.v1','sync.session.v1','turn.steer.v1'],
        session_until:new Date(Date.now()+3600000).toISOString(),
        activity:{client:'claude',project:'Journal',server:'Orion',state:'draft',observed_at:new Date().toISOString()}};
    const at = minutes => new Date(Date.now()-minutes*60000).toISOString();
    const message = (text,minutes,more={}) => ({id:crypto.randomUUID(),contact_point_id:point.id,direction:'outgoing',
        created_at:at(minutes),content:{text},deliveries:[{state:'recorded'}],...more});
    const items = [message('Troisième',1,{content:{text:'Troisième',timing:'steer'}}), message('Deuxième',2), message('Premier',3,{content:{text:'Premier',timing:'steer'}}),
        message('Réponse',2000,{direction:'incoming',deliveries:[{state:'received'}]})];
    let refuse = true;
    await page.route(base+'/app/force', route => {
        const id = route.request().postData();
        posts.push(id);
        if (refuse) return route.fulfill({status:409});
        for (const item of items.slice(items.findIndex(row=>row.id===id),3)) item.forced_at = new Date().toISOString();
        return route.fulfill({status:204});
    });
    let hidden = 0;
    const seen = [];
    await page.route(base+'/app/opened', route => { seen.push(route.request().postData()); hidden = 0; return route.fulfill({status:204}); });
    await page.route(base+'/app/v1/**', route => {
        const url = new URL(route.request().url());
        point.activity.observed_at = new Date().toISOString();
        const result = url.pathname.includes('contacts.list') ? {items:[point]}
            : url.pathname.includes('messages.list') ? {items,activity:point.activity,session_until:point.session_until}
            : url.pathname.includes('messages.inbox') ? {items:[],unopened:hidden>0} : {items:[]};
        return route.fulfill({json:{request_id:route.request().postDataJSON()?.request_id,result}});
    });
    const bubble = text => page.locator('#history article').filter({hasText:text});
    const menu = async text => { await bubble(text).locator('button').last().tap(); return page.locator('dialog[open]'); };
    try {
        await page.goto(base+'/app/');
        await page.locator('#rows .row').first().tap();
        await bubble('Premier').waitFor();
        assert.match(await bubble('Premier').locator('.byline').innerText(),/^Toi · \d\d:\d\d$/);
        assert.match(await bubble('Réponse').locator('.byline').innerText(),/^Orion Claude · \d\d\/\d\d.*\d\d:\d\d$/);
        await page.waitForFunction(()=>/Brouillon sur l/.test(document.querySelector('#history').innerText));
        assert.match(await bubble('Premier').locator('small').innerText(),/Brouillon sur l’ordinateur/);
        assert.match(await bubble('Deuxième').locator('small').innerText(),/Derrière un message précédent/);
        assert(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth));
        await shot('held');
        let options = await menu('Réponse');
        assert.equal(await options.getByText('Forcer l’envoi').count(),0);
        await page.keyboard.press('Escape');
        options = await menu('Premier');
        assert.match(await options.innerText(),/Brouillon sur l’ordinateur/);
        assert.equal(await options.locator('.force small').count(),0);
        await page.keyboard.press('Escape');
        options = await menu('Deuxième');
        assert.match(await options.locator('.force').innerText(),/Forcer l’envoi[^]*Le message avant part aussi/);
        assert.deepEqual(await options.locator('.holdReason').allInnerTexts(),['En attente · Derrière un message précédent','En attente · Brouillon sur l’ordinateur']);
        assert.match(await options.locator(':scope > button').first().innerText(),/Forcer l’envoi/);
        assert((await options.locator('.force').boundingBox()).height >= 44);
        await shot('force');
        await options.locator('.force').tap();
        await options.getByText('Trop tard').waitFor();
        await page.keyboard.press('Escape');
        refuse = false;
        options = await menu('Deuxième');
        await options.locator('.force').tap();
        await page.waitForFunction(()=>[...document.querySelectorAll('#history article small')].filter(n=>n.textContent==='Envoi forcé · En attente · Brouillon sur l’ordinateur').length===2);
        // A state that no longer holds anything leaves the plain label.
        point.activity.state = 'working';
        await page.waitForFunction(()=>[...document.querySelectorAll('#history article small')].filter(n=>n.textContent==='Envoi forcé').length===2,null,{timeout:9000});
        assert.match(await bubble('Troisième').locator('small').innerText(),/Derrière un message précédent/);
        options = await menu('Deuxième');
        assert.equal(await options.locator('.force').count(),0);
        await page.keyboard.press('Escape');
        // Ten new messages are older than the loaded page. Reading the last one clears the counter, once.
        assert.deepEqual(seen,[]);
        hidden = 10;
        for (let i=0; i<80 && hidden; ++i) await page.waitForTimeout(100);
        assert.deepEqual(seen,[point.id+' '+items[3].id]);
        hidden = 10;
        await page.waitForTimeout(6000);
        assert.equal(seen.length,1,'The same last message is reported once');
        // An uncertain message holds the ordinary ones until its deadline, and is named as the reason until then only.
        const doubtful = message('Incertain',4,{deliveries:[{state:'unknown'}],expires_at:new Date(Date.now()+600000).toISOString()});
        for (const item of items.slice(0,2)) item.deliveries[0].state = 'transmitted';
        delete items[2].forced_at; items[2].content = {text:'Premier'};
        items.splice(3,0,doubtful);
        point.activity.state = 'draft';
        await page.waitForFunction(()=>[...document.querySelectorAll('#history article')].some(n=>n.innerText.includes('Premier') && n.innerText.includes('Derrière un message précédent')),null,{timeout:9000});
        doubtful.expires_at = new Date(Date.now()-1000).toISOString();
        await page.waitForFunction(()=>[...document.querySelectorAll('#history article')].some(n=>n.innerText.includes('Premier') && n.innerText.includes('Brouillon sur l’ordinateur')),null,{timeout:9000});
        assert.deepEqual(posts,[items[1].id,items[1].id]);
        assert.deepEqual(errors,[]);
    } finally { await page.close(); }
};
