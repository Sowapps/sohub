// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

module.exports = async function pendingMenu(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    const errors = [], writes = [];
    page.on('pageerror',error=>errors.push(error.message));
    const later = new Date(Date.now()+3600000).toISOString();
    const point = {name:'Orion Codex',id:crypto.randomUUID(),capabilities:['text.receive.v1','image.receive.v1']};
    const message = (text,more={}) => ({id:crypto.randomUUID(),contact_point_id:point.id,direction:'incoming',
        created_at:'2026-12-27T11:53:41Z',content:{text},deliveries:[{state:'received'}],...more});
    const delivery = crypto.randomUUID();
    const photo = message('Photo',{content:{text:'Photo',images:[crypto.randomUUID()]}});
    const card = message('Review',{question_until:later,
        content:{text:'Review',form:[{id:'note',kind:'text',required:true,label:'Note'}]}});
    const pending = message(undefined,{content:undefined,recoverable:true,in_reply_to:photo.id,deliveries:[{id:delivery,state:'recorded',revision:1}]});
    let down = true, failures = 0, received = 0;
    await page.route(base+'/app/v1/**',route=>{
        const request = route.request(), url = request.url(), body = request.postDataJSON();
        let result = {items:[]};
        if (url.includes('contacts.list')) result = {items:[point]};
        if (url.includes('messages.list')) result = {items:[pending,card,photo]};
        if (url.includes('messages.inbox') && !pending.content) {
            if (down) {
                failures++;
                return route.fulfill({status:500,json:{error:{code:'unavailable'}}});
            }
            result = {items:[{id:delivery,message_id:pending.id,contact_point_id:point.id,revision:1,text:'Reply'}]};
        }
        if (url.includes('messages.receive')) {
            received++;
            pending.content = {text:'Reply'};
            pending.deliveries[0].state = 'received';
            pending.received_at = new Date().toISOString();
            result = {id:delivery};
        }
        if (url.includes('messages.send')) writes.push(body);
        return route.fulfill({json:{request_id:body?.request_id,result}});
    });
    const cdp = await page.context().newCDPSession(page);
    async function press(node) {
        await node.scrollIntoViewIfNeeded();
        const {x,y,width,height} = await node.boundingBox();
        await cdp.send('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[{x:x+width/2,y:y+height/2}]});
        await page.waitForTimeout(620);
        await cdp.send('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]});
    }
    const menu = page.locator('#messageOptions');
    const close = () => menu.locator('.messageTitle button').tap();
    const reply = page.locator('#history article:has(.jump)');
    const info = menu.getByText(copy.messageInfo,{exact:true});
    try {
        await page.goto(base+'/app/');
        await page.locator('#rows .row').first().tap();
        const status = reply.locator(':scope > p');
        await status.tap();
        assert(await menu.isHidden());
        assert.equal(await reply.locator('.byline time').getAttribute('datetime'),pending.created_at);
        await reply.locator('.bubbleOptions').tap();
        await info.waitFor();
        assert.deepEqual(await menu.locator(':scope > button').allInnerTexts(),[copy.messageInfo,copy.close]);
        assert.match(await menu.locator('time').innerText(),/:53:41/);
        assert.equal(await menu.locator('p').innerText(),await status.innerText());
        await close();
        await status.click({button:'right'});
        await info.waitFor();
        await close();
        await press(status);
        await info.tap();
        await menu.getByText(pending.id,{exact:true}).waitFor();
        await menu.getByText(copy.messageReadFailed,{exact:true}).waitFor();
        assert(failures>=4);
        assert.equal(received,0);
        down = false;
        await reply.getByText('Reply',{exact:true}).waitFor();
        await menu.getByText(copy.received,{exact:true}).waitFor();
        assert.equal(received,1);
        assert(await menu.getByText(pending.id,{exact:true}).isVisible());
        assert(await menu.getByText(copy.confirmedAt,{exact:true}).isVisible());
        assert(await menu.getByText(copy.messageReadFailed,{exact:true}).isHidden());
        await close();
        // A loaded reply, a picture and a question keep the normal message menu.
        for (const row of [reply,page.locator('#history article:has(.imageRail)'),page.locator('#history article:has(.questionCard)')]) {
            await press(row.locator('.byline'));
            await menu.getByText(copy.copyText,{exact:true}).waitFor();
            await menu.getByText(copy.reply,{exact:true}).waitFor();
            await close();
        }
        await press(page.locator('#history .questionCard input[type=text]'));
        assert(await menu.isHidden());
        assert(await page.locator('#quoteDraft').isHidden());
        assert.deepEqual(writes,[]);
        assert.deepEqual(errors,[]);
        console.log('Pending message actions, receipt recovery, picture, quote and question passed');
    } finally { await page.close(); }
};
