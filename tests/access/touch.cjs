// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

// v1.1.0-r8 on a phone: long press, swipe, pull, folded editor, copy, selection, resend and the plan card.
module.exports = async function gestures(context, base) {
    const page = await context.browser().newPage({locale:'fr-FR', viewport:{width:360,height:780}, isMobile:true, hasTouch:true,
        extraHTTPHeaders:{'X-Fixture-Key':process.env.SOHUB_FIXTURE_KEY, Authorization:'Bearer test-web-phone'}});
    page.setDefaultTimeout(20000);
    const errors = [], posts = [], sent = [], shots = process.env.SOHUB_TEST_SHOTS;
    const shot = name => shots ? page.screenshot({path:shots+'/touch-'+name+'.png'}) : null;
    page.on('pageerror', e => { errors.push(e.message); console.error(e.message); });
    await page.addInitScript(() => Object.defineProperty(navigator,'clipboard',{value:{writeText:async text => { window.copied = text; }}}));
    const later = new Date(Date.now()+3600000).toISOString();
    const session = (name,more={}) => ({name,id:crypto.randomUUID(),capabilities:['text.receive.v1','sync.session.v1','turn.steer.v1'],session_until:later,
        activity:{client:'claude',project:'Journal',server:'Orion',state:'idle',observed_at:new Date().toISOString()},...more});
    const first = session('Orion Claude'), second = session('Altair Codex'),
        ended = session('Vega Claude',{capabilities:[],archived_at:new Date(Date.now()-86400000).toISOString(),session_until:undefined}), points = [first,second,ended];
    const message = (text,state,more={}) => ({id:crypto.randomUUID(),contact_point_id:first.id,direction:'outgoing',
        created_at:new Date(Date.now()-60000).toISOString(),content:{text},deliveries:[{state}],...more});
    const plan = {key:'AK',version:6,title:'Des gestes partout',objective:'Piloter au doigt.',duration:'5 h 15 à 8 h 10, hors attentes',
        progress:'v1.1 : 81 % → 100 %, neuf besoins ajoutés',lots:[{name:'Lot 1 · Corrections',duration:'20–30 min',result:'Marge fixe.'}]};
    const incoming = (text,more={}) => message(text,'received',{direction:'incoming',...more});
    const card = incoming('Plan AK',{content:{text:'Plan AK',form:[{id:'decision',label:'Plan AK · version 6',kind:'single',required:true,options:['GO','À revoir'],plan}]},
        question_until:later});
    const lost = message('Message perdu','failed',{content:{text:'Message perdu',timing:'steer'}}), unsure = message('Remise douteuse','unknown');
    const items = [card,lost,unsure,...Array.from({length:14},(_,i) => incoming('Paragraphe '+i+' '+'Un texte à lire tranquillement. '.repeat(6)))];
    let lists = 0;
    const approvals = [], wanted = crypto.randomUUID();
    await page.route(base+'/app/connect', route => {
        if (route.request().method() === 'POST') { approvals.push(route.request().postData()); return route.fulfill({status:204}); }
        const until = new Date(Date.now()+3600000).toISOString();
        const offers = posts.includes('reopen') && !approvals.length ? [{id:crypto.randomUUID(),name:'Autre',until,renewal:true,contact:crypto.randomUUID()},
            {id:wanted,name:'Vega Claude',until,renewal:true,contact:ended.id}] : [];
        return route.fulfill({json:{connection:null,contact:null,offers,offer:offers[0] ?? null}});
    });
    let refuse = false;
    await page.route(base+'/app/session', route => {
        const [id,action] = route.request().postData().split(' ');
        if (refuse) { refuse = false; return route.fulfill({status:500}); }
        posts.push(action);
        const point = points.find(item => item.id === id);
        if (action === 'file') point.filed = true;
        if (action === 'unfile') delete point.filed;
        if (action === 'close') Object.assign(point,{archived_at:new Date().toISOString(),capabilities:[],session_until:undefined});
        return route.fulfill({status:204});
    });
    await page.route(base+'/app/v1/**', route => {
        const url = new URL(route.request().url()), body = route.request().postDataJSON(), filed = url.searchParams.get('filed');
        for (const point of points) if (point.activity) point.activity.observed_at = new Date().toISOString();
        if (url.pathname.includes('messages.send')) {
            sent.push(body.input);
            const result = {id:crypto.randomUUID(),contact_point_id:first.id,direction:'outgoing',created_at:new Date().toISOString(),
                content:body.input.content,deliveries:[{state:'recorded'}]};
            items.unshift(result);
            return route.fulfill({json:{request_id:body.request_id,result}});
        }
        if (url.pathname.includes('contacts.list') && filed === 'false') lists++;
        const result = url.pathname.includes('contacts.list') ? {items:points.filter(item => filed === null || String(!!item.filed) === filed)}
            : url.pathname.includes('devices.list') ? {items:[{id:crypto.randomUUID(),name:'Orion',owner_kind:'organization',revision:1}]}
            : url.pathname.includes('messages.list') ? {items,activity:first.activity,session_until:later} : {items:[]};
        return route.fulfill({json:{request_id:body?.request_id,result}});
    });
    const cdp = await context.browser().newBrowserCDPSession().then(() => page.context().newCDPSession(page));
    const finger = (type,x,y) => cdp.send('Input.dispatchTouchEvent',{type,touchPoints:type === 'touchEnd' ? [] : [{x,y}]});
    const press = async node => {
        await node.scrollIntoViewIfNeeded();
        const box = await node.boundingBox();
        await finger('touchStart',box.x+box.width/2,box.y+Math.min(box.height/2,30));
        await page.waitForTimeout(620);
        await finger('touchEnd');
    };
    const drag = async (x,y,dx,dy,steps = 12) => {
        await finger('touchStart',x,y);
        for (let i = 1; i <= steps; i++) { await finger('touchMove',x+dx*i/steps,y+dy*i/steps); await page.waitForTimeout(16); }
    };
    const row = name => page.locator('#rows .row').filter({hasText:name});
    const sheet = page.locator('#itemMenu');
    const toast = text => page.locator('.toast').filter({hasText:text}).waitFor();
    // A turning circle once widened its screen: Android then showed a grey scroll bar during each refresh.
    const wider = button => page.evaluate(id => {
        const node = document.getElementById(id), before = node.dataset.sync, found = {};
        for (const state of ['idle','updating','delayed','offline','failed']) {
            node.dataset.sync = state;
            const moves = node.getAnimations({subtree:true}).filter(move => move.effect.getComputedTiming().duration);
            for (let step = 0; step < 40; step++) {
                for (const move of moves) { move.pause(); move.currentTime = move.effect.getComputedTiming().duration*step/40; }
                for (let up = node; up; up = up.parentElement) {
                    const scrolls = up === document.documentElement || ['auto','scroll'].includes(getComputedStyle(up).overflowX);
                    if (scrolls && up.scrollWidth > up.clientWidth)
                        found[state+' '+(up.id || up.localName)] = Math.max(found[state+' '+(up.id || up.localName)] ?? 0,up.scrollWidth-up.clientWidth);
                }
            }
        }
        node.dataset.sync = before;
        return found;
    },button);
    try {
        await page.goto(base+'/app/');
        await row('Orion Claude').waitFor();
        assert.equal(JSON.stringify(await wider('refresh')),'{}','The list never scrolls sideways');
        // Long press opens the menu and never the conversation.
        await press(row('Altair Codex'));
        await sheet.waitFor();
        assert.deepEqual(await sheet.locator('button').allInnerTexts(),[copy.fileSession,copy.closeSession,copy.close]);
        assert.equal(await page.locator('#conversation').isVisible(),false);
        for (const box of await sheet.locator('button').evaluateAll(nodes => nodes.map(n => n.offsetHeight))) assert(box >= 44);
        await shot('menu');
        await sheet.getByText(copy.closeSession,{exact:true}).tap();
        await sheet.getByText(copy.closeQuestion).waitFor();
        assert.deepEqual(posts,[],'Closing asks first');
        await sheet.getByText(copy.cancel).tap();
        assert.deepEqual(posts,[]);
        // A short swipe and a vertical move do nothing. A long one archives. The conversation stays closed.
        let box = await row('Altair Codex').boundingBox();
        await drag(box.x+250,box.y+20,-60,0);
        await finger('touchEnd');
        await drag(box.x+250,box.y+20,-30,-60);
        await finger('touchEnd');
        await page.waitForTimeout(250);
        assert.deepEqual(posts,[]);
        assert.equal(await page.locator('.swipeUnder').count(),0);
        // Refused by the server: the row comes back by itself.
        refuse = true;
        box = await row('Altair Codex').boundingBox();
        await drag(box.x+280,box.y+20,-170,4);
        await finger('touchEnd');
        await page.waitForFunction(() => document.querySelector('.leaving'));
        await page.waitForFunction(() => !document.querySelector('.leaving'));
        await row('Altair Codex').waitFor();
        assert.deepEqual(posts,[]);
        box = await row('Altair Codex').boundingBox();
        await drag(box.x+280,box.y+20,-170,4);
        await page.locator('.swipeUnder.left.ready').waitFor();
        assert.equal(await page.locator('.swipeUnder').innerText(),copy.fileSession);
        await shot('swipe');
        await finger('touchEnd');
        await toast('Session archivée');
        assert.deepEqual(posts,['file']);
        await page.waitForFunction(() => !document.querySelector('.swipeUnder') && !document.querySelector('.leaving'),null,{timeout:1500});
        await row('Altair Codex').waitFor({state:'detached'});
        assert.equal(await page.locator('#conversation').isVisible(),false);
        // To the right: close, after a confirmation.
        box = await row('Orion Claude').boundingBox();
        await drag(box.x+30,box.y+20,180,0);
        await page.locator('.swipeUnder.right.danger.ready').waitFor();
        await finger('touchEnd');
        await sheet.getByText(copy.closeQuestion).waitFor();
        assert.deepEqual(posts,['file']);
        await page.keyboard.press('Escape');
        // A closed session is asked again, then approved for this very session only.
        await press(row('Vega Claude'));
        assert.deepEqual(await sheet.locator('button').allInnerTexts(),[copy.fileSession,copy.reopenSession,copy.close]);
        await sheet.getByText(copy.reopenSession).tap();
        await toast('Réouverture demandée');
        for (let i = 0; i < 60 && !approvals.length; i++) await page.waitForTimeout(100);
        await toast(copy.sessionReopened);
        assert.equal(posts.at(-1),'reopen');
        assert.deepEqual(approvals,[wanted+' default']);
        // Pull the list: a short pull gives nothing, a long one reads it again.
        const before = lists;
        await drag(180,box.y+90,0,60);
        await finger('touchEnd');
        await page.waitForTimeout(200);
        assert.equal(lists,before);
        await drag(180,box.y+90,0,190);
        assert.equal(await page.locator('.pull').evaluate(node => node.offsetHeight >= 60),true);
        await page.evaluate(() => load(false)); // The list is drawn again under the finger.
        await shot('pull');
        await page.evaluate(() => {
            const ring = document.querySelector('.pull');
            new MutationObserver(() => { window.turned ||= ring.classList.contains('turning'); }).observe(ring,{attributes:true});
        });
        await finger('touchEnd');
        await page.waitForFunction(() => window.turned);
        await page.waitForFunction(() => !document.querySelector('.pull.turning') && !document.querySelector('.pull').offsetHeight);
        assert(lists > before);
        // A device has its own menu.
        await page.getByRole('button',{name:copy.devices}).tap();
        await press(row('Orion'));
        await sheet.getByText(copy.copyId).tap();
        await toast(copy.copied);
        assert.match(await page.evaluate(() => window.copied),/^[\da-f-]{36}$/);
        await page.getByRole('button',{name:copy.messages,exact:true}).tap();
        // The plan card: readable facts, then author, time and options on the last line.
        await row('Orion Claude').tap();
        const bubble = text => page.locator('#history article').filter({hasText:text});
        await page.locator('.planCard').waitFor();
        const layout = await page.evaluate(() => {
            const node = document.querySelector('.planCard').closest('article');
            const at = selector => node.querySelector(selector).getBoundingClientRect();
            const facts = [...node.querySelectorAll('.planFacts div')].map(item => item.getBoundingClientRect());
            return {below:at('.byline').top >= at('.planCard').bottom, options:at(".bubbleOptions").top+8 >= at(".planCard").bottom,
                width:Math.min(...facts.map(item => item.width)), whole:at('.planCard').width};
        });
        assert(layout.below && layout.options,'Author and options below the card');
        assert(layout.width > layout.whole*.4,'No squeezed fact');
        await page.locator('.planCard').scrollIntoViewIfNeeded();
        await shot('card');
        assert.equal(JSON.stringify(await wider('sync')),'{}','The conversation never scrolls sideways');
        // Copy confirms, and a passage can be selected.
        await bubble('Message perdu').locator('.bubbleOptions').tap();
        const options = page.locator('#messageOptions');
        await options.getByText(copy.copyText,{exact:true}).tap();
        await toast(copy.copied);
        assert.equal(await page.evaluate(() => window.copied),'Message perdu');
        await bubble('Paragraphe 0').locator('.bubbleOptions').tap();
        await options.getByText(copy.selectText).tap();
        assert.equal(await options.locator('.selectable p').evaluate(node => getComputedStyle(node).userSelect),'text');
        await options.locator('.selectable p').dblclick({position:{x:20,y:12}});
        assert(await page.evaluate(() => getSelection().toString().length > 1),'A word can be selected');
        await shot('select');
        await page.keyboard.press('Escape');
        // Only a message that certainly never left can be sent again.
        await bubble('Remise douteuse').locator('.bubbleOptions').tap();
        assert.equal(await options.getByText(copy.resendMessage).count(),0);
        await page.keyboard.press('Escape');
        await bubble('Message perdu').locator('.bubbleOptions').tap();
        await options.getByText(copy.resendMessage).tap();
        await page.waitForFunction(() => document.querySelectorAll('#history article.outgoing').length === 3);
        for (let i = 0; i < 40 && !sent.length; i++) await page.waitForTimeout(100);
        assert.deepEqual(sent.map(item => item.content),[{type:'text',version:1,text:'Message perdu',timing:'steer'}]);
        await bubble('Message perdu').first().locator('.bubbleOptions').tap();
        await page.evaluate(() => syncHistory(false,true));
        await page.waitForTimeout(300);
        assert.equal(await page.evaluate(id => outbox.repeatable(active,active.history.find(row => row.id === id)),lost.id),false,'Sent again once, even after a new read');
        await page.keyboard.press('Escape');
        // Reading folds the editor. A touch opens it again with the same text and place.
        const field = page.locator('#draft');
        await field.tap();
        await field.fill('Une première ligne\nUne deuxième\nUne troisième\nUne quatrième');
        await field.evaluate(node => node.setSelectionRange(7,7));
        const tall = (await field.boundingBox()).height;
        await page.evaluate(() => { document.querySelector('#history').scrollTop = 300; });
        await page.waitForTimeout(120);
        assert.equal(await page.evaluate(() => document.activeElement.id),'draft','A scroll made by the app keeps the editor open');
        const log = await page.locator('#history').boundingBox();
        await drag(180,log.y+60,0,150);
        await finger('touchEnd');
        await page.locator('form.reading').waitFor();
        assert.equal(Math.round((await field.boundingBox()).height),44);
        assert.notEqual(await page.evaluate(() => document.activeElement.id),'draft');
        await shot('reading');
        await page.waitForTimeout(900); // The browser ignores a touch that only stops the running scroll.
        await field.tap();
        assert((await field.boundingBox()).height >= tall-1);
        assert.deepEqual(await field.evaluate(node => [node.selectionStart,node.value.length]),[7,'Une première ligne\nUne deuxième\nUne troisième\nUne quatrième'.length]);
        // A screen picture stays between the messages after a reload, until deleted. Another person never sees it.
        const draw = () => page.evaluate(async () => {
            const canvas = new OffscreenCanvas(600,400), pen = canvas.getContext('2d');
            pen.fillStyle = '#16191f'; pen.fillRect(0,0,600,400); pen.fillStyle = '#a0d791'; pen.font = '28px monospace'; pen.fillText('● Tests passed',20,360);
            await pictures.add(active,await canvas.convertToBlob({type:'image/png'}));
        });
        await draw();
        const figure = page.locator('#history .screenShot');
        await figure.waitFor();
        assert.match(await figure.innerText(),new RegExp(copy.computerScreen+' · \\d\\d:\\d\\d'));
        await page.reload();
        await figure.waitFor();
        assert.equal(await page.evaluate(() => [...document.querySelectorAll('#history > article')].length),await page.evaluate(() => active.history.length));
        await figure.scrollIntoViewIfNeeded();
        await shot('picture');
        await figure.locator('button').first().tap();
        await page.locator('#terminalImage').waitFor();
        assert.deepEqual(await page.locator('#terminalActions button:visible').evaluateAll(nodes => nodes.map(n => n.title)),[copy.saveImage,copy.removeItem]);
        assert.equal(await page.locator('#terminalClose').getAttribute('aria-label'),copy.close);
        await page.locator('#terminalImage').tap();
        assert.equal(await page.locator('#terminalZoom').getAttribute('aria-pressed'),'true');
        await shot('viewer');
        await page.locator('#terminalClose').tap();
        await press(figure);
        await sheet.waitFor();
        assert((await sheet.locator('button').allInnerTexts()).includes(copy.removeItem));
        await page.keyboard.press('Escape');
        await page.route(base+'/app/', async route => {
            const answer = await route.fetch();
            return route.fulfill({response:answer,body:(await answer.text()).replace(/data-owner="[^"]*"/,'data-owner="someone-else"')});
        });
        await page.reload();
        await page.locator('#history article').first().waitFor();
        await page.waitForTimeout(300);
        assert.equal(await figure.count(),0);
        await page.unroute(base+'/app/');
        await page.reload();
        await page.locator('#history article').first().waitFor();
        await page.waitForTimeout(300);
        assert.equal(await figure.count(),0,'Removed when another person signed in');
        // Coming back draws nothing again, and the editor keeps one line without the focus.
        await field.fill('Une première ligne\nUne deuxième\nUne troisième');
        await page.locator('#conversation h1').evaluate(node => node.focus());
        assert.equal(Math.round((await field.boundingBox()).height),44);
        await page.evaluate(() => { window.former = [...document.querySelectorAll('#rows .row')]; });
        await page.locator('#back').tap();
        await page.evaluate(() => load());
        assert(await page.evaluate(() => window.former.length > 0 && window.former.every(node => node.isConnected)),'The same rows stay');
        // The next opening shows the last list before any answer.
        let release;
        const gate = new Promise(resolve => { release = resolve; });
        await page.route(base+'/app/v1/contacts.list.v1**', async route => { await gate; return route.fallback(); });
        await page.reload();
        await row('Orion Claude').waitFor();
        release();
        assert.deepEqual(errors,[]);
        console.log('Long press, swipe, pull, folded editor, copy, selection, resend, plan card and kept pictures passed');
    } finally { await page.close(); }
};
