// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

async function sheetMotion(page) {
    const sheet = page.locator('#sessionDetails');
    const motion = await sheet.evaluate(node=>{
        const opener = document.querySelector('#details');
        opener.focus();
        opener.click();
        // Sample actual transitions on their own timeline, independent of host speed.
        function halfway() {
            const animations = node.getAnimations({subtree:true});
            for (const animation of animations) {
                animation.currentTime = animation.effect.getTiming().duration / 2;
            }
            const style = getComputedStyle(node);
            const between = value => value>0 && value<1;
            const y = new DOMMatrix(style.transform).m42;
            return {sheet:between(style.opacity), backdrop:between(getComputedStyle(node,'::backdrop').opacity),
                travel:y>0 && y<12};
        }
        const enter = halfway();
        for (const animation of node.getAnimations({subtree:true})) animation.finish();
        node.requestClose(); // Native cancel path also used for Android Back.
        const exit = halfway();
        const restored = !node.open && document.activeElement===opener;
        opener.click();
        const reverse = halfway();
        return {enter,exit,restored,reverse};
    });
    const moving = {sheet:true,backdrop:true,travel:true};
    assert.deepEqual(motion,{enter:moving,exit:moving,restored:true,reverse:moving});
    await sheet.evaluate(node=>Promise.all(node.getAnimations({subtree:true}).map(animation=>animation.finished)));
    assert(await sheet.evaluate(node=>node.matches(':modal') && node.contains(document.activeElement)));
    await page.keyboard.press('Escape');
    await sheet.waitFor({state:'hidden'});
    await page.emulateMedia({reducedMotion:'reduce'});
    await page.locator('#details').tap();
    assert(await sheet.evaluate(node=>node.open && !node.getAnimations().length));
    await page.touchscreen.tap(6,6);
    assert(await sheet.evaluate(node=>!node.open && getComputedStyle(node).display==='none'));
    await page.emulateMedia({reducedMotion:'no-preference'});
}

async function pullTitles(page) {
    const cdp = await page.context().newCDPSession(page);
    const finger = (type,...touchPoints) => cdp.send('Input.dispatchTouchEvent',{type,touchPoints});
    const settled = panel => panel.evaluate(node=>Promise.all(node.getAnimations().map(anim=>anim.finished)));
    async function pull(panel, selector, dismiss, control=false) {
        await settled(panel);
        const box = await panel.locator(selector).boundingBox();
        const x = box.x+box.width/2, y = box.y+box.height/2;
        const top = (await panel.boundingBox()).y;
        await finger('touchStart',{x,y});
        if (selector==='#detailTitle') await page.evaluate(()=>{
            const title=document.querySelector('#detailTitle');
            title.replaceChildren(title.textContent);
            window.dispatchEvent(new Event('resize'));
        });
        for (const distance of dismiss || control ? [36,96] : [96,18]) {
            await finger('touchMove',{x,y:y+distance});
            await page.evaluate(()=>new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(done))));
            const delta = (await panel.boundingBox()).y-top;
            assert(Math.abs(delta-(control ? 0 : distance))<2,selector+' moved '+delta);
        }
        await finger(control ? 'touchCancel' : 'touchEnd');
        await settled(panel);
        assert.equal(await panel.evaluate(node=>node.open),!dismiss);
    }
    try {
        const sheet = page.locator('#sessionDetails');
        await page.locator('#details').tap();
        assert(await sheet.locator('#detailTitle').evaluate(node=>node===document.activeElement));
        await page.keyboard.press('Tab');
        assert(await sheet.locator('#closeDetails').evaluate(node=>node===document.activeElement));
        await pull(sheet,'#closeDetails svg',false,true);
        await pull(sheet,'#detailTitle',false);
        await pull(sheet,'#detailTitle',true);
        await sheet.waitFor({state:'hidden'});
        await page.locator('#details').tap();
        await sheet.locator('button.sheetClose').tap();
        await sheet.waitFor({state:'hidden'});

        const menu = page.locator('#messageOptions');
        await page.locator('.bubbleOptions').tap();
        await pull(menu,'.messageTitle time',false);
        await pull(menu,'.messageTitle button',false,true);
        await menu.locator('.messageTitle button').tap();
        await menu.waitFor({state:'hidden'});
        await page.locator('.bubbleOptions').tap();
        await pull(menu,'.messageTitle time',true);
        await menu.waitFor({state:'hidden'});
    } finally { await cdp.detach(); }
}

module.exports = async function settings(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    const errors = [];
    page.on('pageerror',e=>{errors.push(e.message);console.error(e.message)});
    const date='2026-12-24T11:12:07Z';
    const contact = {name:'Atlas · Codex', id:crypto.randomUUID(),session_until:new Date(Date.now()+3600000).toISOString(),
        activity:{state:'idle',server:'Studio',project:'Atlas',client:'Codex',observed_at:new Date().toISOString()},
        capabilities:['sync.session.v1','image.receive.v1','text.receive.v1'],
        unread:2,preview:{id:crypto.randomUUID(),direction:'outgoing',created_at:date,text:'Review the latest version'}};
    const old = {name:'Journal · Claude', id:crypto.randomUUID(),capabilities:[], archived_at:date};
    const history=[{id:contact.preview.id,content:{text:contact.preview.text},direction:'outgoing',created_at:date,
        queued_at:'2026-12-24T11:12:09Z',started_at:'2026-12-24T11:12:12Z',answered:true,
        contact_point_id:contact.id,transmitted_at:'2026-12-24T11:12:08Z',received_at:'2026-12-24T11:12:17Z',
        deliveries:[{state:'received'}]}];
    let release, hold, writes=0, policy={id:contact.id,mode:'explicit',detail:'dialogue',catch_up:5,revision:1};
    let refusals=0, loseResponse=false, revoked=false, holdWrite;
    const intercept = async route=>{
        const url=route.request().url();
        let result={items:[]};
        if (url.includes('contacts.list')) result={items:[old,contact]};
        if (url.includes('messages.list')) result={items:history,session_until:contact.session_until,activity:contact.activity};
        if (url.includes('sessions.preferences')) {
            if (hold) await hold;
            if (revoked) return route.fulfill({status:404,json:{error:{code:'not_found'}}});
            result=policy;
        }
        if (url.includes('sessions.configure')) {
            ++writes;
            if (refusals) { --refusals; return route.fulfill({status:503,json:{error:{code:'unavailable'}}}); }
            const data=route.request().postDataJSON();
            if (data.expected_revision!==policy.revision) {
                errors.push('Unexpected write on obsolete policy');
                return route.fulfill({status:409,json:{error:{code:'stale_revision'}}});
            }
            if (holdWrite) await holdWrite;
            policy={...policy,mode:data.input.mode,detail:data.input.detail,catch_up:data.input.catch_up,revision:policy.revision+1};
            if (loseResponse) return route.abort();
            return route.fulfill({json:{request_id:data.request_id,result:policy}});
        }
        return route.fulfill({json:{result}});
    };
    await page.route(base+'/app/v1/**',intercept);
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
        await sheetMotion(page);
        await pullTitles(page);
        await require('./sheet-drag.cjs')(page);
        assert.equal(await page.locator('#history article small').innerText(),copy.replyReceived);
        assert.deepEqual(await page.evaluate(()=>{
            const first = {state:'transmitted',direction:'outgoing',queuedAt:1};
            const forced = {state:'recorded',direction:'outgoing',forcedAt:1};
            const chat = {point:active.point, history:[first,forced]};
            const behind = deliveryLabel(forced,chat);
            first.startedAt=2;
            forced.state='transmitted';
            const submitted = deliveryLabel(forced,chat);
            forced.startedAt=3;
            return [behind,submitted,deliveryLabel(forced,chat)];
        }),[copy.guideBehind,copy.guideSent,copy.clientStarted]);
        assert.deepEqual(await page.evaluate(()=>{
            const message = {state:'transmitted',direction:'outgoing'};
            const show = patch=>deliveryLabel({...message,...patch},active);
            return [show({}),show({queuedAt:1}),show({queuedAt:1,startedAt:2}),show({timing:'steer'}),
                show({startedAt:2,timing:'steer'}),show({direction:'incoming'}),show({startedAt:1,withheldAt:2})];
        }),[copy.submittedOnly,copy.clientQueue,copy.clientStarted,copy.guideSent,
            copy.clientStarted,copy.transmitted,copy.replyWithheld]);
        assert.deepEqual(await page.evaluate(()=>{
            const sent={direction:'outgoing',state:'transmitted',timing:'steer',queuedAt:1};
            const show=patch=>deliveryLabel({...sent,...patch},active);
            return [show({}),show({startedAt:2}),show({answered:true}),show({withdrawnAt:2}),
                show({timing:null,forcedAt:1}),show({queuedAt:null}),show({withheldAt:3})];
        }),[copy.separateQueued,copy.clientStarted,copy.replyReceived,copy.withdrawn,
            copy.separateQueued,copy.guideSent,copy.replyWithheld]);
        // A busy status alone never enables steering. Normal queueing consumes no row.
        await page.evaluate(()=>{
            active.point.activity.state='working';
            active.point.activity.observed_at=new Date().toISOString();
            showActivity();
        });
        const plus = page.locator('#attach');
        const size = await page.evaluate(()=>{
            const before=document.querySelector('#history').clientHeight;
            const source=document.querySelector('#sourceStatus');
            source.textContent=t.shareStale;
            source.hidden=false;
            const older=document.querySelector('#older');
            older.hidden=false;
            const delta=before-document.querySelector('#history').clientHeight;
            const shared=source.closest('#details') && !older.closest('.heading') && older.closest('#history');
            older.hidden=source.hidden=true;
            return [delta,Boolean(shared)];
        });
        assert.deepEqual(size,[0,true]);
        const dialog = page.locator('#mediaDialog');
        await plus.tap();
        assert.equal(await dialog.getByRole('switch').count(),0);
        await page.keyboard.press('Escape');
        await page.evaluate(()=>{active.point.capabilities.push('turn.steer.v1'); showActivity(); controls()});
        await plus.tap();
        const toggle = dialog.getByRole('switch',{name:copy.guideNext});
        assert(!await toggle.isChecked());
        assert.deepEqual(await toggle.evaluate(node=>({
            bolt:!!node.querySelector('svg'), switch:!!node.querySelector('i'),
            fits:node.scrollWidth<=node.clientWidth, height:node.offsetHeight
        })),{bolt:true,switch:true,fits:true,height:48});
        await toggle.tap();
        assert(await toggle.isChecked());
        assert.equal(await page.locator('#interrupt').getAttribute('aria-checked'),'false');
        await dialog.getByRole('button',{name:copy.close}).tap();
        assert(await page.locator('#timing').isVisible());
        await page.locator('#timing').tap();
        assert(await toggle.isChecked());
        await toggle.tap();
        assert(!await toggle.isChecked());
        await page.keyboard.press('Escape');
        assert(await page.locator('#timing').isHidden());
        assert.equal(await page.locator('.draftContext').evaluate(node=>node.clientHeight),0);
        for (const state of ['permission','paused','error']) {
            await page.evaluate(state=>{
                active.point.activity.state=state;
                active.point.activity.observed_at=new Date(Date.now()+clockOffset).toISOString();
                showActivity();
            },state);
            assert(await page.locator('#timing').isHidden());
            assert.match(await page.locator('#localAttention').innerText(),/terminal/);
        }
        await page.evaluate(()=>{active.point.activity.observed_at=new Date(0).toISOString();showActivity()});
        assert(await page.locator('#localAttention').isHidden());
        await page.locator('.bubbleOptions').tap();
        assert.match(await page.locator('#messageOptions time').innerText(),/24.12.2026.*:12:07/);
        await page.getByText(copy.messageInfo,{exact:true}).tap();
        const evidence=await page.locator('#messageOptions dl').innerText();
        assert(evidence.includes(copy.clientQueue) && /:12:09/.test(evidence) && /:12:12/.test(evidence));
        assert(evidence.includes(contact.preview.id) && /:12:08/.test(evidence) && /:12:17/.test(evidence));
        await shot('evidence');
        await page.locator('.messageTitle button').tap();
        assert(!evidence.includes(copy.separateExplanation));
        const saved=history[0];
        const group='f5a36dc3-415c-4454-b56a-6b4cec41e66e';
        history[0]={...saved,answered:false,queued_at:null,started_at:null,received_at:null,
            referenced_at:'2026-12-24T11:12:09Z',group_reference:group,deliveries:[{state:'transmitted'}]};
        await page.evaluate(()=>syncHistory());
        await page.getByText(copy.referenceOnly,{exact:true}).waitFor();
        assert.equal(await page.locator('.receiptMark').innerText(),'✓');
        await page.locator('.bubbleOptions').tap();
        await page.getByText(copy.messageInfo,{exact:true}).tap();
        assert((await page.locator('#messageOptions dl').innerText()).includes(group));
        await page.getByText(copy.groupRecoveryHelp,{exact:true}).waitFor();
        await page.getByText(copy.copyGroupReference,{exact:true}).waitFor();
        await page.locator('.messageTitle button').tap();
        history[0].withheld_at='2026-12-24T11:12:10Z';
        await page.evaluate(()=>syncHistory());
        await page.getByText(copy.replyWithheld,{exact:true}).waitFor();
        await page.locator('.bubbleOptions').tap();
        await page.getByText(copy.messageInfo,{exact:true}).tap();
        await page.getByText(copy.groupRecoveryHelp,{exact:true}).waitFor();
        await page.locator('.messageTitle button').tap();
        await page.evaluate(()=>{active.point.archived_at=new Date().toISOString()});
        await page.locator('.bubbleOptions').tap();
        await page.getByText(copy.messageInfo,{exact:true}).tap();
        await page.getByText(copy.textUnconfirmed,{exact:true}).waitFor();
        assert.equal(await page.getByText(copy.groupRecoveryHelp,{exact:true}).count(),0);
        await page.locator('.messageTitle button').tap();
        await page.evaluate(()=>{delete active.point.archived_at});
        delete history[0].withheld_at;
        history[0].retrieved_at='2026-12-24T11:12:11Z';
        await page.evaluate(()=>syncHistory());
        await page.getByText(copy.textRetrieved,{exact:true}).waitFor();
        assert.equal(await page.locator('.receiptMark').innerText(),'✓');
        assert.equal(await page.getByText(copy.clientStarted,{exact:true}).count(),0);
        history[0]={...saved,answered:false,content:{...saved.content,timing:'steer'},
            started_at:null,received_at:null,deliveries:[{state:'transmitted'}]};
        await page.evaluate(()=>syncHistory());
        await page.getByText(copy.separateQueued,{exact:true}).waitFor();
        await page.locator('.bubbleOptions').tap();
        await page.getByText(copy.messageInfo,{exact:true}).tap();
        await page.getByText(copy.separateExplanation,{exact:true}).waitFor();
        await shot('separate');
        await page.locator('.messageTitle button').tap();
        history[0]=saved;
        await page.evaluate(()=>syncHistory());
        hold=new Promise(resolve=>{release=resolve});
        await page.locator('#details').tap();
        assert(await page.locator('#sharing').isVisible());
        assert(await page.locator('#saveSharing').isEnabled());
        assert.equal(await page.locator('#sharingStatus').innerText(),'');
        const recent = page.locator('#shareRecent');
        assert(await recent.isHidden());
        await page.locator('#shareMode').selectOption('continuous');
        assert.equal(await recent.inputValue(),'5');
        await recent.selectOption('8');
        assert(await recent.evaluate(el=>el.offsetHeight>=44 && el.closest('dialog').scrollWidth<=el.closest('dialog').clientWidth));
        await shot('recent');
        policy={...policy,mode:'demand',revision:2};
        release();
        await page.getByText(/Le partage a changé/).waitFor();
        assert.equal(await page.locator('#shareMode').inputValue(),'continuous');
        assert.equal(writes,0);
        await shot('conflict');
        policy={...policy,revision:3};
        hold=new Promise(resolve=>{release=resolve});
        await page.locator('#saveSharing').tap();
        await page.locator('#sessionDetails').waitFor({state:'hidden'});
        assert.equal(writes,0,'The sheet closes without waiting for the server read');
        await page.locator('#details').tap();
        await page.getByText(/Synchronisation en attente/).last().waitFor();
        // The top margin holds while the sheet scrolls. The rounded edge never cuts the text.
        assert.deepEqual(await page.locator('#sessionDetails').evaluate(node=>
            Array.from(node.querySelectorAll('#sessionQuota,#cancelPanel,#showDraft,#conversationTiming,#shareMode,#terminalCapture,#screenAccess,#autoCancelLabel,#openPeers,#technical,#sessionActions'),el=>el.id)),
            ['sessionQuota','cancelPanel','terminalCapture','showDraft','conversationTiming','shareMode','screenAccess','autoCancelLabel','openPeers','technical','sessionActions']);
        assert.equal(await page.locator('#conversationSettings #shareMode').count(),1);
        const edge = await page.locator('#sessionDetails').evaluate(sheet => {
            const height = sheet.style.maxHeight;
            sheet.style.maxHeight = '240px';
            sheet.scrollTop = 40;
            const box = sheet.getBoundingClientRect(), moved = sheet.scrollTop;
            const seen = [4, 12, 19].map(y => document.elementFromPoint(box.x + 60, box.y + y)?.className);
            sheet.scrollTop = 0;
            sheet.style.maxHeight = height;
            return {moved, seen};
        });
        assert.deepEqual(edge, {moved: 40, seen: ['handle', 'handle', 'handle']}, 'Fixed top margin on the session sheet');
        assert.equal(await recent.inputValue(),'8');
        assert.equal(await page.locator('#shareMode').inputValue(),'continuous');
        release();
        await page.waitForFunction(()=>active?.policy?.revision===4);
        assert.equal(writes,1);
        assert.equal(policy.mode,'continuous');
        assert.equal(policy.catch_up,8);
        await page.locator('#saveSharing:enabled').waitFor();
        await page.locator('#technical summary').click();
        await page.evaluate(()=>renderChat());
        assert.equal(await page.locator('#binding .identifier').innerText(),contact.id);
        await shot('sheet');
        await page.locator('#closeDetails').tap();

        const online = value=>page.evaluate(value=>{
            Object.defineProperty(navigator,'onLine',{value, configurable:true});
            window.dispatchEvent(new Event(value ? 'online' : 'offline'));
        },value);
        const save = async value=>{
            await page.locator('#details').tap();
            await page.locator('#shareMode').selectOption(value);
            await page.locator('#saveSharing').tap();
            await page.locator('#sessionDetails').waitFor({state:'hidden'});
        };
        await online(false);
        await save('demand');
        await page.locator('#details').tap();
        assert.equal(await page.locator('#shareMode').inputValue(),'demand');
        assert.match(await page.locator('#sharingStatus').innerText(),/Synchronisation en attente/);
        assert.equal(writes,1);
        policy={...policy,mode:'explicit',revision:5};
        await online(true);
        await page.locator('#discardSharing').waitFor();
        assert.match(await page.locator('#sharingStatus').innerText(),/Le partage a changé/);
        assert.equal(await page.locator('#shareMode').inputValue(),'demand');
        await page.locator('#discardSharing').tap();
        assert.equal(writes,1,'Retaining the server selection needs no write');
        await page.locator('#details').tap();
        assert.equal(await page.locator('#shareMode').inputValue(),'explicit');
        await page.locator('#closeDetails').tap();

        loseResponse=true;
        const failure=page.waitForEvent('requestfailed',req=>req.url().includes('sessions.configure'));
        await save('demand');
        await failure;
        loseResponse=false;
        await online(true);
        await page.waitForFunction(()=>active?.policy?.revision===6);
        assert.equal(writes,2,'A lost acknowledgement must not repeat the write');
        // A second local click while the first write is blocked must win.
        holdWrite=new Promise(resolve=>{release=resolve});
        const writing = page.waitForRequest(req=>req.url().includes('sessions.configure'));
        await save('continuous');
        await writing;
        await save('explicit');
        release();
        await page.waitForFunction(()=>active?.policy?.revision===8);
        assert.equal(policy.mode,'explicit');
        assert.equal(writes,4);

        // One touch on the refresh control is enough, even if the first request is refused for a moment.
        const kept = policy;
        policy = {...policy,mode:'demand',checked_at:new Date(Date.now()-600000).toISOString()};
        refusals = 1;
        await page.locator('#sync').tap();
        for (let i=0; i<60 && writes<6; ++i) await page.waitForTimeout(100);
        assert.equal(writes,6,'A refused refresh is asked once more');
        assert.equal(refusals,0);
        await page.waitForTimeout(1600);
        assert.equal(writes,6,'It is never asked for ever');
        policy = kept; writes = 4;
        await page.evaluate(()=>{ active.policy = null; });
        await page.locator('#sync').tap();
        await page.waitForFunction(()=>active?.policy?.mode==='explicit');

        await online(false);
        await save('continuous');
        await page.evaluate(()=>{
            const name=Object.keys(localStorage).find(k=>k.startsWith('sohub.sharing.v1/') && k.endsWith('/'+active.point.id));
            const draft=JSON.parse(localStorage.getItem(name));
            draft.time-=16*60*1000;
            localStorage.setItem(name,JSON.stringify(draft));
        });
        await online(true);
        await page.locator('#details').tap();
        await page.locator('#discardSharing').waitFor();
        assert(await page.evaluate(()=>!!t.sharingExpired && $('#sharingStatus').innerText.includes(t.sharingExpired)));
        assert.equal(writes,4,'An old edit needs a new review even with an unchanged policy');
        await page.locator('#discardSharing').tap();

        // Keep the draft across reload and let one of two windows synchronize it.
        const peer=await context.newPage();
        peer.setDefaultTimeout(20000);
        await peer.route(base+'/app/v1/**',intercept);
        try {
            await peer.goto(base+'/app/');
            await peer.getByText(contact.name,{exact:true}).tap();
            await peer.waitForFunction(()=>active?.policy?.revision===8);
            hold=new Promise(resolve=>{release=resolve});
            await online(false);
            await save('continuous');
            await page.reload();
            await page.locator('#details').tap();
            assert.equal(await page.locator('#shareMode').inputValue(),'continuous');
            assert.match(await page.locator('#sharingStatus').innerText(),/Synchronisation en attente/);
            await page.locator('#closeDetails').tap();
            release();
            for (const window of [page,peer]) await window.waitForFunction(()=>active?.policy?.revision===9);
            assert.equal(writes,5);
            assert.equal(policy.mode,'continuous');
        } finally {release();await peer.close();}
        hold=new Promise(resolve=>{release=resolve});
        await save('demand');
        await page.locator('#back').tap();
        await page.locator('#directory').waitFor();
        release();
        await page.waitForFunction(id=>chats.get(id)?.policy?.revision===10,contact.id);
        assert.equal(policy.mode,'demand','Leaving the chat must not lose a saved edit');
        await page.locator('#rows').getByText(contact.name,{exact:true}).tap();
        await page.evaluate(()=>{
            const write=Storage.prototype.setItem;
            Storage.prototype.setItem=function(name,value) {
                if (name.startsWith('sohub.sharing.v1/')) throw new DOMException('Full','QuotaExceededError');
                return write.call(this,name,value);
            };
            window.restoreSharingStorage=()=>{Storage.prototype.setItem=write};
        });
        hold=new Promise(resolve=>{release=resolve});
        await save('continuous');
        await page.locator('#details').tap();
        assert(await page.evaluate(()=>$('#sharingStatus').innerText===t.preferenceMemory));
        await page.locator('#closeDetails').tap();
        const canUpgrade=()=>page.evaluate(()=>document.dispatchEvent(new Event('sohub-before-update',{cancelable:true})));
        assert(!await canUpgrade(),'Version change would discard the only copy of this edit');
        assert.equal(writes,6,'Memory-only changes still require a fresh authorized read');
        release();
        await page.waitForFunction(()=>active?.policy?.revision===11);
        assert.equal(policy.mode,'continuous');
        await page.evaluate(()=>window.restoreSharingStorage());
        assert(await canUpgrade(),'Saved preferences should not delay a version change');
        console.log('Version update held until memory-only changes were synchronized');
        await online(false);
        await save('explicit');
        // An older read matching our draft must not make it look acknowledged.
        const currentPolicy=policy;
        policy={...policy,revision:8,mode:'explicit'};
        const obsolete=page.waitForResponse(r=>r.url().includes('sessions.preferences'));
        await online(true);
        await (await obsolete).finished();
        await page.evaluate(()=>navigator.locks.request('sohub.sharing.v1/'+document.body.dataset.preferenceScope+'/'+scope+'/'+active.point.id,()=>true));
        assert(await page.evaluate(()=>Object.keys(localStorage).some(k=>k.startsWith('sohub.sharing.v1/') && k.endsWith('/'+active.point.id))),
            'An obsolete read cannot acknowledge a new local edit');
        assert.equal(await page.evaluate(()=>active.policy.revision),11);
        console.log('Older policy matching a new draft ignored.');
        policy=currentPolicy;
        revoked=true;
        await online(true);
        await page.waitForFunction(()=>active.policy===null);
        await page.locator('#details').tap();
        assert(await page.locator('#sharing').isHidden());
        assert.equal(writes,7,'Revoked sharing cannot resume an offline edit');
        assert(await page.evaluate(()=>!Object.keys(localStorage).some(k=>k.startsWith('sohub.sharing.v1/') && k.endsWith('/'+active.point.id))));
        await page.locator('#closeDetails').tap();
        console.log('Sharing saved locally, offline conflict, lost acknowledgement and withdrawal passed.');
        const field=page.locator('#draft');
        await field.tap();
        await page.waitForTimeout(170);
        for (const [width,height] of [[320,420],[360,460],[393,487],[430,720]]) {
            await page.setViewportSize({width,height});
            const [box,plus,format,gallery,camera,send]=await Promise.all(
                ['#draft','#attach','#formatDraft','#shortcuts button:first-child','#shortcuts button:last-child','.primary']
                    .map(selector=>page.locator(selector).boundingBox()));
            const right=rect=>rect.x+rect.width;
            const bottom=rect=>rect.y+rect.height;
            const bar = await page.locator('#conversation .heading').boundingBox();
            assert(bar.height>=56 && bar.height<=64,JSON.stringify(bar));
            assert.equal(bar.x,0);
            assert.equal(bar.width,width);
            assert.equal((await page.locator('#back').boundingBox()).x,0);
            assert.equal(right(await page.locator('#sync').boundingBox()),width);
            assert.equal(box.x,12);
            assert.equal(box.width,width-24);
            assert.equal(plus.x,box.x);
            assert.equal(plus.width,44);
            assert(format.x>=right(plus)+4 && gallery.x>=right(format)+4 && camera.x>=right(gallery)+4);
            for (const control of [plus,format,gallery,camera]) {
                assert.equal(control.width,44);
                assert.equal(control.height,44);
                assert.equal(control.y,plus.y);
            }
            assert(await page.locator('#shortcuts button').evaluateAll(nodes=>nodes.length===2 &&
                nodes.every(b=>b.getAttribute('aria-label') && !b.innerText && b.querySelector('svg').getBoundingClientRect().width>0)));
            assert(await page.locator('#formatDraft').evaluate(b=>getComputedStyle(b).backgroundColor===
                getComputedStyle(document.querySelector('#attach')).backgroundColor));
            assert.equal(right(camera),right(box));
            assert.equal(send.x,box.x);
            assert.equal(send.width,box.width);
            assert.equal(right(send),right(box));
            assert.equal(box.y-bottom(gallery),10);
            assert.equal(send.y-bottom(box),10);
            assert(height-bottom(send)>=12);
            assert(await field.evaluate(node=>document.activeElement===node &&
                getComputedStyle(node).outlineOffset==='-2px' && document.documentElement.scrollWidth<=innerWidth));
            await shot('focused'+width);
        }
        await page.setViewportSize({width:1100,height:800});
        assert(await page.locator('#shortcuts').isHidden());
        await page.setViewportSize({width:393,height:487});
        await field.blur();
        for (const width of [320,360,393]) {
            await page.setViewportSize({width,height:487});
            assert(await page.locator('#formatDraft').isHidden());
            assert(await page.locator('#shortcuts button').first().isVisible());
            assert(await page.locator('#shortcuts button').last().isVisible());
            assert(await field.evaluate(node=>node.getBoundingClientRect().width>=64 &&
                node.closest('.compose').scrollWidth<=node.closest('.compose').clientWidth));
        }
        // All six controls, even on a fixture which has no live microphone or timing grant.
        await page.setViewportSize({width:320,height:560});
        // Measure the simulated grants in one browser task so a real capability
        // refresh cannot withdraw either control between setup and measurement.
        const widthsWithAllControls = () => field.evaluate(draft=>{
            const controls=['#interrupt','#dictate'].map(id=>document.querySelector(id));
            const hidden=controls.map(el=>el.hidden);
            try {
                for (const el of controls) el.hidden=false;
                return [draft,...controls].map(el=>el.getBoundingClientRect().width);
            } finally {
                controls.forEach((el,i)=>{el.hidden=hidden[i];});
            }
        });
        const format=page.locator('#formatDraft');
        assert((await widthsWithAllControls())[0]>=64);
        await field.tap();
        await page.waitForTimeout(170);
        await format.tap();
        await field.blur();
        assert(await page.locator('#draftTools').isVisible());
        const [expandedWidth,timingWidth] = await widthsWithAllControls();
        assert.equal(expandedWidth,296);
        assert.equal(timingWidth,44);
        await format.tap();
        await field.blur();
        assert(await format.isHidden());
        assert((await widthsWithAllControls())[0]>=64);
        await field.focus();
        for (let steps=0;steps<6;steps++) {
            await page.keyboard.press('Shift+Tab');
            await page.evaluate(()=>new Promise(requestAnimationFrame));
            assert(await format.isVisible(),'Keyboard traversal must keep the toolbar expanded');
            if (await format.evaluate(el=>document.activeElement===el)) break;
        }
        assert(await format.evaluate(el=>document.activeElement===el),'Aa must be keyboard reachable');
        await field.focus();
        for (const [index,id] of [[0,'gallery'],[1,'camera']]) {
            const [chooser]=await Promise.all([page.waitForEvent('filechooser'),page.locator('#shortcuts button').nth(index).tap()]);
            assert.equal(await chooser.element().getAttribute('id'),id);
            await chooser.setFiles([]);
            await field.focus();
        }
        await field.blur();
        await page.setViewportSize({width:393,height:487});
        const compact=await field.boundingBox();
        assert(compact.width<393-24-44);
        await field.tap();
        await page.waitForTimeout(170);
        await shot('focused');
        await page.emulateMedia({reducedMotion:'reduce'});
        assert.equal(await page.locator('.primary').evaluate(el=>getComputedStyle(el).animationName),'none');
        // The management form remains a centred native dialog on a phone.
        await page.unroute(base+'/app/v1/**',intercept);
        await page.goto(base+'/app/access');
        await page.locator('#sections').getByRole('button',{name:copy.createToken}).click();
        const form=page.locator('#access dialog');
        await form.waitFor();
        assert.equal(await form.locator('.handle').count(),0);
        await form.getByLabel(copy.accessName,{exact:true}).fill('Cancelled');
        await form.getByRole('button',{name:copy.cancel,exact:true}).tap();
        await form.waitFor({state:'hidden'});
        assert.deepEqual(errors,[]);
        console.log('Preview, evidence, cached sheet, concurrent change, revision refresh and mobile focus passed.');
    } finally {release?.();await page.close();}
};
