// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const path = require('node:path');
const t = require('../../web/locales/fr.json');

module.exports = async function terminalLive(context,base) {
    const page = await context.newPage(), errors = [];
    page.setDefaultTimeout(7500);
    page.on('pageerror',error=>errors.push(error.message));
    const point = {
        id:crypto.randomUUID(), name:'Session · Codex', session_until:new Date(Date.now()+3600000).toISOString(),
        capabilities:['sync.session.v1','terminal.capture.v1','text.receive.v1']
    };
    await page.route(base+'/app/v1/**',route=>{
        const url = route.request().url();
        const result = url.includes('contacts.list') ? {items:[point]} : {items:[],session_until:point.session_until};
        return route.fulfill({json:{result}});
    });
    const calls = [];
    let response = 'ready', release, ticket;
    await page.route(base+'/app/terminal-image/**',async route=>{
        const request = route.request();
        assert.equal(request.headers()['x-sohub-live'],'1');
        assert.equal(request.headers()['x-sohub-capture-episode'],undefined);
        assert(request.headers()['x-sohub-view']);
        calls.push(request.method());
        const period = request.headers()['x-sohub-capture-period'];
        if (request.method()==='GET') assert.equal(period,undefined);
        if (calls.length===1) assert.equal(period,'10');
        if (calls.length===3) assert.equal(period,'1');
        if (request.method()==='POST') {
            assert(request.url().endsWith(point.id));
            if (response!=='expired') ticket = crypto.randomUUID();
            if (response==='deny') return route.fulfill({status:404});
            if (response==='unavailable') return route.fulfill({status:503});
            if (response==='reserved') return route.fulfill({status:429,headers:{'Retry-After':'60'}});
            const headers = {'SoHub-Idle-Seconds': response==='slow' ? '6' : '1'};
            return route.fulfill({status:202,json:{ticket},headers});
        }
        assert(request.url().endsWith(ticket));
        if (response==='expired') return route.fulfill({status:404});
        if (response==='wait') await new Promise(resolve=>{ release = resolve; });
        const icon=response==='fresh' ? 'icon-512.png' : 'icon-192.png';
        return route.fulfill({contentType:'image/png',path:path.join(__dirname,'../../web',icon)});
    });
    const live = page.locator('#terminalCapture'), play = page.locator('#terminalPlayback');
    const interval = page.locator('#terminalPeriod'), image = page.locator('#terminalImage');
    const viewport = page.locator('#terminalViewport');
    const zoomIn = async () => {
        await image.tap();
        const {left, top, maxLeft, maxTop} = await viewport.evaluate(el=>({
            left:el.scrollLeft, top:el.scrollTop,
            maxLeft:el.scrollWidth-el.clientWidth, maxTop:el.scrollHeight-el.clientHeight
        }));
        assert(maxTop>40 && maxLeft>40,'The test grid must overflow on both axes');
        assert.deepEqual([left,top],[0,maxTop],'Zoom reveals the first column and last line');
    };
    const menu = page.locator('#itemMenu[open]');
    const press = async node => {
        await node.dispatchEvent('pointerdown',{isPrimary:true,pointerType:'touch'});
        await menu.waitFor();
        await node.dispatchEvent('pointerup',{isPrimary:true,pointerType:'touch'});
    };
    const album = () => page.evaluate(async ()=>(await pictures.album(active)).length);
    const dismissed = async () => {
        await page.locator('#terminalViewer').waitFor({state:'hidden'});
        assert.equal(await image.getAttribute('src'),null);
        assert.equal(await album(),0);
        assert.equal(await page.locator('#history .screenShot').count(),0);
    };
    try {
        await page.goto(base+'/app/');
        await page.locator('#rows .row').first().tap();
        await page.waitForFunction(()=>active?.authorized);
        await page.locator('#details').tap();
        await live.waitFor();
        assert.equal(await page.locator('#sessionDetails .terminalEntry').count(),1);
        const initial = page.viewportSize();
        for (const width of [320,390,960]) {
            await page.setViewportSize({width,height:760});
            const cancel = page.locator('#terminalCancel');
            const [left,right] = await page.locator('.terminalControls button').evaluateAll(nodes=>
                nodes.map(node=>node.getBoundingClientRect().toJSON()));
            assert(left.x+left.width < right.x && Math.abs(left.y-right.y)<1,JSON.stringify({width,left,right}));
            for (const control of [live,cancel]) {
                assert(await control.evaluate(n=>n.clientWidth>=n.scrollWidth && n.offsetHeight>=44 && n.offsetHeight<=50));
                assert(await control.getAttribute('aria-description'));
            }
        }
        await page.setViewportSize(initial);
        assert.deepEqual(calls,[],'Details alone cannot start any capture');
        await live.tap();
        await image.waitFor();
        assert.equal(await interval.textContent(),' · 10 s');
        assert.equal(await play.getAttribute('aria-label'),t.terminalPause);
        assert.deepEqual(calls,['POST','GET']);
        assert.equal(await album(),0);
        assert.deepEqual(await page.locator('#terminalActions button:visible').evaluateAll(nodes=>nodes.map(node=>node.id)),['terminalPlayback']);
        const close = await page.locator('#terminalClose').boundingBox();
        const screen = await image.boundingBox();
        assert(close.y+close.height<=screen.y && close.x>screen.x+screen.width/2);
        assert((await play.boundingBox()).y>=screen.y+screen.height);
        assert(await page.locator('#terminalViewer').evaluate(el=>el.scrollWidth<=el.clientWidth));
        if (process.env.SOHUB_TEST_SHOTS)
            await page.screenshot({path:path.join(process.env.SOHUB_TEST_SHOTS,'terminal-live.png')});
        await play.tap();
        await page.setViewportSize({width:320,height:600});
        const keepFrame = page.locator('#terminalKeepFrame');
        const downloadFrame = page.locator('#terminalDownloadFrame');
        await keepFrame.waitFor();
        const paused = await image.getAttribute('src');
        const [file] = await Promise.all([page.waitForEvent('download'),downloadFrame.tap()]);
        assert.match(file.suggestedFilename(),/^ecran-.*\.png$/);
        assert.equal(await album(),0,'Pause and download cannot store a conversation picture');
        assert.equal(await image.getAttribute('src'),paused);
        assert(await page.locator('#terminalViewer').evaluate(el=>el.scrollWidth<=el.clientWidth));
        if (process.env.SOHUB_TEST_SHOTS)
            await page.screenshot({path:path.join(process.env.SOHUB_TEST_SHOTS,'terminal-paused.png')});
        await zoomIn();
        await viewport.evaluate(el=>el.scrollTo(24,18));
        await image.tap();
        await zoomIn();
        await viewport.evaluate(el=>el.scrollTo(32,27));
        await press(play);
        assert.deepEqual(await menu.locator('button').allTextContents(),['1 s','2 s','5 s','10 s ✓','20 s','30 s','60 s',t.close]);
        await menu.getByRole('button',{name:'1 s',exact:true}).tap();
        assert.equal(await play.getAttribute('aria-label'),t.terminalResume);
        await page.waitForTimeout(1100);
        assert.equal(calls.length,2,'A period change cannot resume playback');
        const prior = await image.getAttribute('src');
        response = 'wait';
        await play.tap();
        assert(await keepFrame.isHidden() && await downloadFrame.isHidden());
        for (let i=0;i<60 && !release;i++) await page.waitForTimeout(50);
        assert(release);
        await page.waitForTimeout(1100);
        assert.deepEqual(calls,['POST','GET','POST','GET'],'No overlap even after a missed interval');
        response = 'slow';
        release();
        await page.getByText(t.terminalSlower,{exact:false}).first().waitFor();
        assert.notEqual(await image.getAttribute('src'),prior);
        assert(await page.evaluate(async url=>fetch(url).then(()=>false,()=>true),prior),'Old image released');
        assert.equal(await page.locator('#terminalZoom').getAttribute('aria-pressed'),'true');
        assert.deepEqual(await viewport.evaluate(el=>[el.scrollLeft,el.scrollTop]),[32,27],
            'A new live frame preserves the reading position');
        await page.setViewportSize(initial);
        await page.waitForTimeout(1100);
        assert.equal(calls.length,5,'A 6 s server hint takes priority over a 1 s request');
        await page.locator('#terminalClose').tap();
        await dismissed();
        response = 'deny';
        await page.reload();
        await page.locator('#rows .row:visible, #details:visible').first().waitFor();
        if (!(await page.locator('#details').isVisible())) await page.locator('#rows .row').first().tap();
        await page.waitForFunction(()=>active?.authorized);
        await page.locator('#details').tap();
        assert.equal(calls.length,5,'A reload remembers only the interval');
        await live.tap();
        await page.getByText(t.terminalLiveFailed).waitFor();
        assert.equal(await interval.textContent(),' · 1 s');
        assert.equal(await play.getAttribute('aria-label'),t.terminalResume);
        assert.equal(await image.getAttribute('src'),null);
        await play.click({button:'right'});
        await menu.waitFor();
        await page.keyboard.press('Escape');
        await play.press('Shift+F10');
        await menu.getByRole('button',{name:'10 s',exact:true}).tap();
        assert.equal(await interval.textContent(),' · 10 s');
        assert.equal(calls.length,6,'A refusal pauses playback');
        await page.clock.install({time:new Date()});
        response = 'reserved';
        await play.tap();
        await page.getByText(t.terminalSlower,{exact:false}).first().waitFor();
        await page.clock.fastForward(45000);
        assert.equal(calls.length,7,'No early live retry or 30 s image timeout before a ticket');
        response = 'ready';
        await page.clock.fastForward(16000);
        await image.waitFor();
        assert.deepEqual(calls.slice(6,9),['POST','POST','GET'],'One fresh request after admission reopens');
        await page.evaluate(()=>{
            Object.defineProperty(document,'hidden',{value:true,configurable:true});
            document.dispatchEvent(new Event('visibilitychange'));
            delete document.hidden;
        });
        await dismissed();
        response = 'reserved';
        await live.tap();
        await page.getByText(t.terminalSlower,{exact:false}).first().waitFor();
        const stopped = calls.length;
        await page.evaluate(()=>document.dispatchEvent(new Event('sohub-contact')));
        await dismissed();
        await page.clock.fastForward(61000);
        assert.equal(calls.length,stopped,'Conversation change cancels a deferred retry');
        assert.equal(calls.at(-1),'POST','No late read after a conversation change');
        response = 'ready';
        await live.tap();
        await image.waitFor();
        await image.click({button:'right'});
        await menu.waitFor();
        response = 'unavailable';
        await page.clock.fastForward(11000);
        await page.getByText(t.terminalRetry.replace('{seconds}','2')).waitFor();
        assert(await menu.isVisible() && await image.isVisible());
        await page.keyboard.press('Escape');
        assert.equal(await album(),0,'A failed refresh never saves the selected frame');
        response = 'ready';
        const failed = calls.length;
        const stale = await image.getAttribute('src');
        await page.evaluate(()=>{
            const original=touch.say;
            window.notices=[];
            touch.say=text=>{notices.push(text);original(text);};
        });
        await page.clock.fastForward(2100);
        await page.waitForFunction(old=>{
            const photo = document.querySelector('#terminalImage');
            return photo.src && photo.src!==old && photo.naturalWidth>0;
        },stale);
        assert.deepEqual(calls.slice(failed),['POST','GET'],'Resume the same viewer after a temporary fault');
        const missing = calls.length;
        const claimed = ticket;
        response='expired';
        await page.clock.fastForward(11000);
        await page.getByText(t.terminalRetry.replace('{seconds}','2')).waitFor();
        assert.equal(await image.getAttribute('src'),null);
        assert.equal(ticket,claimed);
        response='fresh';
        await page.clock.fastForward(2100);
        await image.waitFor();
        assert.notEqual(ticket,claimed);
        assert.equal(await image.evaluate(node=>node.naturalWidth),512);
        assert.deepEqual(await page.evaluate(()=>window.notices),[t.terminalRestored,t.terminalRestored],
            'One recovery notice for each of the two failed episodes');
        assert.deepEqual(calls.slice(missing),['POST','GET','POST','GET'],'Revalidate access after ticket expiry');
        const reads = calls.length;
        await press(image);
        await page.keyboard.press('Escape');
        assert.equal(await album(),0,'A dismissed menu cannot save a picture');
        assert.equal(await page.locator('#terminalZoom').getAttribute('aria-pressed'),'false');
        const keep = menu.getByRole('button',{name:t.terminalKeep,exact:true});
        await image.click({button:'right'});
        await keep.waitFor();
        // Keep delivery of the click in the same task as the revocation.
        // A scheduled contacts refresh can otherwise restore the fixture's grant.
        await keep.evaluate(button=>{
            active.authorized = false;
            button.click();
            active.authorized = true;
        });
        await menu.waitFor({state:'hidden'});
        assert.equal(await album(),0,'A revoked grant invalidates the open menu');
        await page.locator('#terminalZoom').press('Shift+F10');
        // A delayed close event from the previous menu must not discard this selection.
        await menu.dispatchEvent('close');
        await keep.press('Enter');
        await page.waitForFunction(async()=> (await pictures.album(active)).length===1);
        await page.locator('#history .screenShot').waitFor();
        assert.equal(await album(),1);
        await play.tap();
        assert(await keepFrame.isDisabled(),'The same image cannot be kept twice');
        await page.locator('#terminalClose').tap();
        await page.clock.fastForward(11000);
        assert.equal(calls.length,reads,'Manual capture stores the visible image without another request');
        assert.equal(await album(),1,'Closing preserves the explicit capture');
        await page.locator('#closeDetails').tap();
        await page.setViewportSize({width:390,height:760});
        await page.locator('#history .screenShot button').first().tap();
        await image.waitFor();
        assert(await play.isHidden());
        await zoomIn();
        await page.locator('#terminalDelete').tap();
        await page.locator('#history .screenShot').waitFor({state:'detached'});
        assert.equal(await album(),0);
        await page.locator('#details').tap();
        await live.tap();
        await image.waitFor();
        await play.tap();
        const beforeSave = calls.length;
        await keepFrame.tap();
        await page.waitForFunction(async()=> (await pictures.album(active)).length===1);
        assert.equal(calls.length,beforeSave,'Saving the paused image cannot request another frame');
        await page.locator('#terminalClose').tap();
        await page.locator('#closeDetails').tap();
        await page.evaluate(()=>{
            const bubble = document.createElement('div');
            const url = document.createElement('canvas').toDataURL();
            attachments.queued(bubble,{files:[{url}]});
            bubble.querySelector('button').click();
        });
        const photo = page.locator('#mediaDialog[open] img');
        await photo.waitFor();
        await photo.tap();
        assert(await page.locator('#terminalViewer').isHidden(),'An attachment never enters terminal zoom');
        assert(await photo.isVisible());
        assert.deepEqual(errors,[]);
        console.log('Single PNG viewer, intervals, zoom, refusal, throttling and explicit image retention passed.');
    } finally { release?.(); await page.close(); }
};
