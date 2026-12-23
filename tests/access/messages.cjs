// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function messages(context, base) {
    const page = await context.newPage();
    page.setDefaultTimeout(4000);
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    const point = {name:'Studio',id:crypto.randomUUID(),capabilities:['text.receive.v1','sync.session.v1']};
    const link='https://example.org/studio/composer.html';
    const markdown = ['## Plan', '', '| Lot | Durée |', '| --- | --- |', '| **Chat** | 10 min |',
        '', '1. Lire', '2. Tester', '', link, 'Voir aussi [le site](https://example.org/a).',
        '```js','const n = 1 < 2;', '```'].join('\n');
    const danger = '<script>alert(1)</script> [test](javascript:null) https://foo@example.org/x (https://example.org/ok).';
    const items = [danger,markdown].map(text=>({id:crypto.randomUUID(), contact_point_id:point.id,
        direction:'incoming',content:{text},deliveries:[{state:'received'}]}));
    const missed = {id:crypto.randomUUID(), contact_point_id:point.id,
        direction:'incoming',deliveries:[{state:'expired'}]};
    const envelope = {id:crypto.randomUUID(), revision:3, contact_point_id:point.id, text:'After unlock'};
    let unlocked = false, sent;
    let reject = true;
    await page.route(base+'/app/v1/**',r=>{
        const url = r.request().url();
        if (url.includes('messages.send')) {
            const intent = r.request().postDataJSON();
            sent = intent.input;
            if (reject) return r.fulfill({status:400,json:{error:{code:'invalid_input'}}});
            const result = {id:crypto.randomUUID(),in_reply_to:sent.in_reply_to,
                contact_point_id:point.id,direction:'outgoing',content:sent.content,deliveries:[{state:'recorded'}]};
            items.unshift(result);
            return r.fulfill({json:{request_id:intent.request_id,result}});
        }
        if (url.includes('messages.receive') && r.request().postDataJSON().input.delivery_id === envelope.id) {
            missed.recovered = true;
            missed.content = {text:envelope.text};
            missed.deliveries[0].state = 'received';
        }
        return r.fulfill({json:{request_id:r.request().postDataJSON()?.request_id, result:{items:url.includes('contacts.list') ? [point]
            :url.includes('messages.list') ? [missed,...items]
            :url.includes('messages.inbox') && unlocked && !missed.content ? [envelope] : []}}});
    });
    await page.addInitScript(()=>Object.defineProperty(navigator,'clipboard',{value:{
        writeText:async text=>{window.copied=text}
    }}));
    try {
        await page.goto(base+'/app/');
        await page.locator('#rows button').first().click();
        const plan=page.locator('article').first();
        const content=plan.locator('.messageBody');
        await plan.locator('table strong').waitFor();
        assert.equal(await plan.locator('li').count(),2);
        assert.equal(await plan.locator('pre').textContent(),'const n = 1 < 2;');
        assert.equal(await plan.locator('a').first().getAttribute('href'),link);
        assert.equal(await page.locator('article script').count(),0);
        const other=page.locator('article').nth(1);
        assert.equal(await other.locator('a').count(),1);
        assert.equal(await other.locator('a').getAttribute('href'),'https://example.org/ok');
        const options=page.locator('#messageOptions');
        const button=label=>options.getByRole('button',{name:label,exact:true});
        await plan.locator('h3').scrollIntoViewIfNeeded();
        const rect=await plan.locator('h3').boundingBox();
        const input=await context.newCDPSession(page);
        await input.send('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[{x:rect.x+10,y:rect.y+10}]});
        await page.waitForTimeout(600);
        await input.send('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]});
        if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/menu.png'});
        await button('Afficher le texte brut').tap();
        assert.equal(await content.textContent(),markdown);
        assert.equal(await content.locator('a').first().getAttribute('href'),link);
        assert.equal(await other.locator('.source').count(),0);
        await page.setViewportSize({width:1100,height:740});
        await content.click({button:'right',position:{x:10,y:8}});
        await button('Copier la source Markdown').click();
        assert.equal(await page.evaluate(()=>window.copied),markdown);
        await plan.press('Shift+F10');
        await button('Afficher le Markdown').click();
        await plan.locator('table').waitFor();
        await plan.press('Enter');
        await button('Copier le texte').click();
        assert.match(await page.evaluate(()=>window.copied),/Chat\t10 min/);
        const late=page.locator('article').last();
        assert.doesNotMatch(await late.innerText(), /attente|expir/i);
        assert.equal(await page.locator('#attach').isVisible(), false);
        await page.locator('#draft').fill('Still writing');
        point.capabilities.push('image.receive.v1','turn.steer.v1');
        await page.evaluate(()=>{active.nextProbe=0});
        unlocked = true;
        await page.evaluate(()=>window.dispatchEvent(new Event('online')));
        await late.getByText('After unlock').waitFor();
        assert.equal(await page.getByText('After unlock').count(),1);
        assert.equal(await late.locator('small').innerText(),'Récupéré à la reconnexion');
        await page.locator('#attach').waitFor();
        assert.equal(await page.locator('#draft').inputValue(), 'Still writing');
        await page.setViewportSize({width:360,height:720});
        const quote=page.locator('#quoteDraft');
        const swipe = async distance => {
            const row = late.locator('.messageBody p');
            await row.scrollIntoViewIfNeeded();
            const r = await row.boundingBox();
            const move = async (type,x) => input.send('Input.dispatchTouchEvent',{type,
                touchPoints:type==='touchEnd'?[]:[{x:r.x+6+x,y:r.y+6}]});
            await move('touchStart',0);
            for (let x=10; x<=distance; x+=10) await move('touchMove',x);
            await move('touchEnd',0);
        };
        await swipe(30);
        assert.equal(await quote.isVisible(),false);
        await swipe(90);
        await quote.waitFor();
        assert.match(await quote.innerText(),/After unlock/);
        await page.locator('#cancelReply').tap();
        await quote.waitFor({state:'hidden'});
        assert.equal(await page.locator('#draft').inputValue(), 'Still writing');
        await page.evaluate(()=>syncHistory(false,true));
        await plan.locator('.bubbleOptions').tap();
        await button('Répondre').tap();
        await quote.waitFor();
        assert.match(await quote.innerText(),/Studio — Plan/);
        if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/reply.png'});
        await page.locator('.primary').tap();
        await page.waitForFunction(()=>!active.sending && active.notice);
        assert.equal(sent.in_reply_to, items[1].id);
        assert.equal(sent.target,undefined);
        assert.equal(sent.content.text,'Still writing');
        assert.equal(await quote.isVisible(),true);
        reject=false;
        await page.locator('.primary').tap();
        await quote.waitFor({state:'hidden'});
        assert.match(await page.locator('article.outgoing blockquote').innerText(),/Plan/);
        await page.locator('article.outgoing .bubbleOptions').tap();
        assert.equal(await button('Répondre').count(),0);
        await page.locator('#messageOptions button').first().tap();
        assert.deepEqual(errors,[]);
        console.log('Touch and keyboard menus, exact source, safe links and formatted copy passed.');
    } finally { await page.close(); }
};
