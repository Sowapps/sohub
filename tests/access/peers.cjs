// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const openScreen = require('./browser-open.cjs');
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

// Real shell and session list shape, simulated dialogue service: authority stays covered by the server checks.
module.exports = async function peers(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    const errors = [];
    page.on('pageerror',e=>errors.push(e.message));
    const until = new Date(Date.now()+3600000).toISOString();
    const point = (name,extra={}) => ({name,id:crypto.randomUUID(),session_until:until,
        capabilities:['sync.session.v1','text.receive.v1','send.device.v1'],...extra});
    const atlas = point('Atlas · Codex');
    const hostile = point('<img src=x onerror="window.injected=1">');
    const studio = point('Studio · Claude');
    const expired = point('Expired · Codex',{session_until:'2020-01-01T00:00:00Z'});
    const ended = point('Ended · Claude',{capabilities:[],archived_at:'2026-12-24T11:12:07Z'});
    const reader = point('Read only', {capabilities:['sync.session.v1','text.receive.v1']});
    const contacts = [atlas,hostile,studio,expired,ended,reader];
    const text = '<b onclick="window.injected=1">Is there a test device?</b>';
    let grants = [], fault = 0, lose = false, hold = null;
    const writes = [];
    let assistants=[];

    await page.route(base+'/app/v1/**',route=>{
        const url = route.request().url();
        let result = {items:[]};
        if (url.includes('contacts.list')) result = {items:contacts};
        if (url.includes('messages.list')) result = {items:[],session_until:until};
        if (url.includes('sessions.preferences')) result = {id:atlas.id,mode:'explicit',detail:'dialogue',revision:1};
        return route.fulfill({json:{result}});
    });
    await page.route(base+'/app/dialogues',async route=>{
        const req = route.request(), input = req.method()==='POST' ? req.postDataJSON() : null;
        assert(req.headers()['x-sohub-view']);
        const gate = !input && hold;
        if (gate) hold = null;
        // The reply is fixed before any delay, so a held one is really obsolete.
        const items = structuredClone(grants);
        if (gate) await gate;
        if (fault) return route.fulfill({status:fault,json:{}});
        if (input && input.action!=='read') {
            writes.push(input);
            if (['allow','allow_assistant'].includes(input.action)) grants.push({id:crypto.randomUUID(),first:input.first,second:input.second});
            else grants = grants.filter(item=>item.id!==input.dialogue_id);
            if (lose) { lose = false; return route.abort(); }
            return route.fulfill({json:{items:grants,messages:[]}});
        }
        const grant = items.find(row=>row.id === input?.dialogue_id);
        if (input) assert.equal(input.paged,true);
        if (input?.before_id) {
            assert.equal(input.before_id,atlas.id);
            return route.fulfill({json:{items,has_more:false,messages:[
                {id:studio.id,source_id:hostile.id,text:'**First page**',requested_at:until,created_at:until}
            ]}});
        }
        return route.fulfill({json:{items,assistants,has_more:!!input,messages:input
            ? [{id:atlas.id,created_at:until,source_id:grant?.first_head ? grant.first : atlas.id,text}] : []}});
    });

    const panel = page.locator('#peers'), choice = page.locator('#peerChoice'), allow = page.locator('#allowPeer');
    const cards = page.locator('.peerDialogue'), status = page.locator('#peerStatus');
    const thread = page.locator('#peerThread');
    const confirm = () => page.getByRole('button',{name:copy.peerRevoke,exact:true}).tap();
    const open = async target=>{
        await page.locator('#rows button').filter({hasText:target.name}).first().tap();
        await page.waitForFunction(id=>active?.point.id===id,target.id);
        await page.locator('#details').tap();
        assert.equal(await cards.count(),0);
        await page.locator('#openPeers').tap();
    };
    const close = async ()=>{
        if (await thread.isVisible()) await page.locator('#leaveThread').tap();
        await page.locator('#leavePeers').tap();
        await page.locator('#closeDetails').tap();
        await page.locator('#back').tap();
    };
    const said = expected=>page.waitForFunction(value=>document.querySelector('#peerStatus').textContent===value,expected);
    const online = value=>page.evaluate(value=>{
        Object.defineProperty(navigator,'onLine',{value,configurable:true});
        window.dispatchEvent(new Event(value ? 'online' : 'offline'));
    },value);
    try {
        await openScreen(page,base+'/app/',page.locator('#rows button').filter({hasText:atlas.name}).first());
        await open(atlas);
        await choice.waitFor();
        // Only other valid sessions, named as text, and nothing is chosen for the person.
        assert.deepEqual(await choice.locator('option').allTextContents(),[copy.questionChoose,hostile.name,studio.name]);
        assert(await allow.isDisabled());
        await choice.selectOption(hostile.id);
        await allow.tap();
        await said(copy.peerAllowed);
        assert.equal(await panel.locator('.peerExchange').count(),0);
        await cards.locator('.peerShow').tap();
        await thread.getByText(text,{exact:true}).waitFor();
        await thread.getByText(copy.peerPending,{exact:false}).waitFor();
        await thread.getByText(copy.older).tap();
        await thread.locator('strong').filter({hasText:'First page'}).first().waitFor();
        await thread.getByText(copy.peerRetrieved,{exact:false}).waitFor();
        assert.equal(await thread.locator('.peerMessage').count(),2);
        assert.deepEqual(writes.at(-1),{action:'allow',first:atlas.id,second:hostile.id});
        assert.equal(await thread.locator('img, b').count(),0);
        assert.equal(await page.evaluate(()=>window.injected),undefined);
        assert.equal(await page.locator('#history').getByText(text).count(),0);
        for (const width of [320,393,1024]) {
            await page.setViewportSize({width,height:760});
            assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth
                && document.querySelector('#sessionDetails').scrollWidth<=document.querySelector('#sessionDetails').clientWidth));
        }
        await page.setViewportSize({width:320,height:760});

        await page.locator('#leaveThread').tap();
        assert(await page.locator('#peerForm').evaluate(node=>parseFloat(getComputedStyle(node).marginTop)>=16));
        // A lost response shows what the server holds, without sending twice.
        lose = true;
        await choice.selectOption(studio.id);
        await allow.tap();
        await said(copy.peerUnconfirmed);
        await page.waitForFunction(()=>document.querySelectorAll('.peerDialogue').length===2);
        const collapsed=cards.locator('.peerShow').last();
        assert((await collapsed.boundingBox()).height<=52);
        assert.equal(writes.length,2);

        // Offline changes nothing.
        await online(false);
        await cards.first().locator('.peerRevoke').tap();
        await confirm();
        await said(copy.offlineMessage);
        assert.equal(writes.length,2);
        await online(true);
        await close();

        // The other agent left the list: the grant stays visible and can be withdrawn.
        contacts.splice(contacts.indexOf(hostile),1);
        grants = [{id:crypto.randomUUID(),first:hostile.id,second:atlas.id}];
        await open(atlas);
        await cards.filter({hasText:copy.peerGone}).locator('.peerRevoke').tap();
        await confirm();
        await said(copy.peerRevoked);
        await cards.waitFor({state:'detached'});
        assert.equal(writes.at(-1).action,'revoke');
        await close();

        // A late reply for a former conversation is dropped.
        grants = [{id:crypto.randomUUID(),first:atlas.id,second:hostile.id}];
        let release;
        hold = new Promise(resolve=>{release=resolve});
        await open(atlas);
        await close();
        await open(studio);
        await choice.waitFor();
        release();
        await page.waitForTimeout(500);
        assert.equal(await cards.count(),0);

        // Browser back leaves no sheet and no former content.
        await page.goBack();
        await page.locator('#sessionDetails').waitFor({state:'hidden'});
        assert.equal(await page.locator('#peerList > *').count(),0);

        // The first failures stay silent, a lasting one says its cause. A removed access empties the list.
        fault = 503;
        await open(atlas);
        await said(copy.peerLoading);
        for (let i=0;i<2;i++) {
            await page.waitForTimeout(300);
            await online(true);
        }
        await said(copy.peerUpdating);
        fault = 0;
        await online(true);
        await cards.first().waitFor();
        fault = 404;
        await online(true);
        await said(copy.peerDenied);
        assert.equal(await cards.count(),0);
        assert(await allow.isHidden());
        fault = 0;
        await close();

        // A live replacement cannot rename the original author or inherit its grant.
        const historic = {id:crypto.randomUUID(),first:crypto.randomUUID(),first_head:atlas.id,
            first_name:'Original · Codex',first_ended:true,second:studio.id,second_name:studio.name,
            second_ended:false,second_available_until:new Date(Date.now()+3000).toISOString()};
        grants = [historic];
        await open(atlas);
        await cards.getByText(copy.peerAvailable,{exact:true}).waitFor();
        assert.equal(await cards.locator('strong').innerText(),studio.name);
        await cards.locator('.peerShow').tap();
        await thread.locator('.peerMessage').waitFor();
        assert.equal(await thread.locator('.peerMessage small:first-child').innerText(),historic.first_name);
        assert.equal(await thread.locator('.peerMessage.other').count(),0);
        await page.locator('#leaveThread').tap();
        await cards.getByText(copy.peerUnavailable,{exact:true}).waitFor();
        await close();
        await open(studio);
        await cards.getByText(copy.peerEnded,{exact:true}).waitFor();
        assert.equal(await cards.locator('strong').innerText(),historic.first_name);
        await cards.locator('.peerRevoke').tap();
        await confirm();
        await said(copy.peerRevoked);
        await close();

        // An explicitly withheld name wins over a still-cached directory row.
        grants = [{id:crypto.randomUUID(),first:atlas.id,second:studio.id,second_name:null,second_ended:null}];
        await open(atlas);
        await cards.getByText(copy.peerGone,{exact:true}).waitFor();
        assert.equal(await cards.locator('small').innerText(),copy.peerUnavailable);
        assert(!(await cards.innerText()).includes(studio.name));
        await close();

        assistants=[1,2].map(()=>({id:crypto.randomUUID(),name:'Studio',revision:crypto.randomUUID()}));
        grants=[];
        await open(atlas);
        const chosen=assistants[1];
        await choice.selectOption(chosen.id);
        await page.locator('#peerShared').waitFor();
        const labels=await choice.locator('option').allTextContents();
        assert(labels.some(label=>label.includes(chosen.id.slice(-6))));
        const before=writes.length;
        await allow.evaluate(button=>{button.click(); button.click()});
        await said(copy.peerAllowed);
        await cards.first().waitFor();
        assert.equal(writes.length,before+1);
        assert.deepEqual(writes.at(-1),{action:'allow_assistant',first:chosen.id,second:atlas.id,revision:chosen.revision});
        assert.equal(await choice.locator('option[value="'+chosen.id+'"]').count(),0);
        await close();
        assistants=[];

        // An ended session starts nothing and can still withdraw.
        grants = [{id:crypto.randomUUID(),first:ended.id,second:studio.id}];
        await page.locator('#rows button').filter({hasText:ended.name}).first().tap();
        await page.locator('#details').tap();
        assert.equal(await cards.count(),0);
        await page.locator('#openPeers').tap();
        await cards.locator('.peerRevoke').waitFor();
        assert(await page.locator('#peerForm').isHidden());
        await cards.locator('.peerRevoke').tap();
        await confirm();
        await said(copy.peerRevoked);
        assert.equal(await status.innerText(),copy.peerRevoked);
        assert.deepEqual(errors,[]);
        console.log('Agent dialogue allow, private reading, withdrawal, stale replies and failures passed.');
    } finally { await page.close(); }
};
