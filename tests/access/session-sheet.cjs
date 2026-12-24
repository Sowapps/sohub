// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function settings(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(4500);
    const errors = [];
    page.on('pageerror',e=>{errors.push(e.message);console.error(e.message)});
    const date='2026-12-24T11:12:07Z';
    const contact = {name:'Atlas · Codex', id:crypto.randomUUID(),session_until:new Date(Date.now()+3600000).toISOString(),
        activity:{state:'idle',server:'Studio',project:'Atlas',client:'Codex',observed_at:new Date().toISOString()},
        capabilities:['sync.session.v1','image.receive.v1','text.receive.v1'],
        unread:2,preview:{id:crypto.randomUUID(),direction:'outgoing',created_at:date,text:'Review the latest version'}};
    const old = {name:'Journal · Claude', id:crypto.randomUUID(),capabilities:[], archived_at:date};
    const history=[{id:contact.preview.id,content:{text:contact.preview.text},direction:'outgoing',created_at:date,
        contact_point_id:contact.id,transmitted_at:'2026-12-24T11:12:08Z',received_at:'2026-12-24T11:12:17Z',
        deliveries:[{state:'received'}]}];
    let release, hold, writes=0, policy={id:contact.id,mode:'explicit',detail:'dialogue',revision:1};
    await page.route(base+'/app/v1/**',async route=>{
        const url=route.request().url();
        let result={items:[]};
        if (url.includes('contacts.list')) result={items:[old,contact]};
        if (url.includes('messages.list')) result={items:history,session_until:contact.session_until,activity:contact.activity};
        if (url.includes('sessions.preferences')) {
            if (hold) await hold;
            result=policy;
        }
        if (url.includes('sessions.configure')) {
            ++writes;
            const data=route.request().postDataJSON();
            assert.equal(data.expected_revision,policy.revision);
            policy={...policy,mode:data.input.mode,detail:data.input.detail,revision:policy.revision+1};
            return route.fulfill({json:{request_id:data.request_id,result:policy}});
        }
        return route.fulfill({json:{result}});
    });
    async function shot(name) {
        if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/'+name+'.png'});
    }
    try {
        await page.goto(base+'/app/');
        await page.locator('#archives').waitFor();
        assert.equal(await page.locator('.unread').innerText(),'2');
        assert.equal(await page.locator('.excerpt').innerText(),contact.preview.text);
        assert.match(await page.locator('#rows .sessionState').innerText(),/Studio/);
        await shot('inbox');
        await page.getByText(contact.name,{exact:true}).tap();
        await page.waitForFunction(()=>active?.policy?.revision===1);
        await page.locator('.bubbleOptions').tap();
        assert.match(await page.locator('#messageOptions time').innerText(),/24.12.2026.*:12:07/);
        await page.getByText('Informations du message',{exact:true}).tap();
        const evidence=await page.locator('#messageOptions dl').innerText();
        assert(evidence.includes(contact.preview.id) && /:12:08/.test(evidence) && /:12:17/.test(evidence));
        await shot('evidence');
        await page.locator('.messageTitle button').tap();
        hold=new Promise(resolve=>{release=resolve});
        await page.locator('#details').tap();
        assert(await page.locator('#sharing').isVisible());
        assert(await page.locator('#saveSharing').isDisabled());
        assert.equal(await page.locator('#sharingStatus').innerText(),'');
        await page.locator('#shareMode').selectOption('continuous');
        policy={...policy,mode:'demand',revision:2};
        release();
        await page.getByText(/Le partage a changé/).waitFor();
        assert.equal(await page.locator('#shareMode').inputValue(),'continuous');
        assert.equal(writes,0);
        await shot('conflict');
        policy={...policy,revision:3};
        await page.locator('#saveSharing').tap();
        await page.locator('#sessionDetails').waitFor({state:'hidden'});
        assert.equal(writes,1);
        assert.equal(policy.mode,'continuous');
        await page.locator('#details').tap();
        await page.locator('#saveSharing:enabled').waitFor();
        await shot('sheet');
        await page.locator('#closeDetails').tap();
        const field=page.locator('#draft');
        await field.tap();
        await page.waitForTimeout(170);
        const box=await field.boundingBox(), tools=await page.locator('#shortcuts').boundingBox();
        const send=await page.locator('.primary').boundingBox();
        assert(box.width>280 && tools.y+tools.height<=box.y && box.y+box.height<=send.y);
        await shot('focused');
        await page.emulateMedia({reducedMotion:'reduce'});
        assert.equal(await page.locator('.primary').evaluate(el=>getComputedStyle(el).animationName),'none');
        assert.deepEqual(errors,[]);
        console.log('Preview, evidence, cached sheet, concurrent change, revision refresh and mobile focus passed.');
    } finally {release?.();await page.close();}
};
