// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

// v1.1.0-r2 on a phone: plan approval, waiting reasons, session options, quotas, notices and sync state.
module.exports = async function guided(context, base) {
    const options = {locale:'fr-FR', viewport:{width:360,height:780}, isMobile:true, hasTouch:true,
        extraHTTPHeaders:{'X-Fixture-Key':process.env.SOHUB_FIXTURE_KEY, Authorization:'Bearer test-web-phone'}};
    const page = await context.browser().newPage(options);
    page.setDefaultTimeout(20000);
    const errors = [], shots = process.env.SOHUB_TEST_SHOTS;
    const shot = name => shots ? page.screenshot({path:shots+'/'+name+'.png'}) : null;
    page.on('pageerror', e => { errors.push(e.message); console.error(e.message); });
    const point = {name:'Orion Claude', id:crypto.randomUUID(), instance:crypto.randomUUID(),
        capabilities:['text.receive.v1','sync.session.v1','terminal.capture.v1'], session_until:new Date(Date.now()+3600000).toISOString()};
    const activity = state => { point.activity = {client:'claude',project:'Journal',server:'Orion',state,observed_at:new Date().toISOString()}; };
    activity('working');
    const plan = version => ({key:'AB',version,title:'Retrouver un document depuis le téléphone',objective:'Lire un fichier sans ordinateur',
        duration:'25–40 min',progress:'40 % → 55 %',lots:[{name:'1 · Recherche',result:'Trouver par titre et par date',duration:'10–15 min'},
            {name:'2 · Livraison',style:'opening',result:'Essais puis mise en service',duration:'15–25 min'}]});
    let second = 0;
    const stamp = () => new Date(Date.now()-60000+1000*second++).toISOString();
    const proposal = version => ({id:crypto.randomUUID(),contact_point_id:point.id,direction:'incoming',created_at:stamp(),
        deliveries:[{state:'received'}],question_until:new Date(Date.now()+3600000).toISOString(),
        content:{text:'**Plan AB**',form:[{id:'decision',label:'Plan AB · version '+version,kind:'single',required:true,options:version===2?['GO']:['GO','À revoir'],plan:plan(version)}]}});
    const text = (body,state='recorded') => ({id:crypto.randomUUID(),contact_point_id:point.id,direction:'outgoing',created_at:stamp(),
        content:{text:body},deliveries:[{state}]});
    const items = [proposal(1)], sends = [], otherWindows = [];
    let quota = {known:true,provider:'claude',account:'orion',minutes:10080,remaining:17,renews:Math.floor(Date.now()/1000)+90000,resets:null,
        observed:Math.floor(Date.now()/1000),threshold:20};
    await page.route(base+'/app/quota', route => route.fulfill({json:{readings:[quota,
        {...quota,known:false,provider:'codex',remaining:2,threshold:null,resets:0}, ...otherWindows]}}));
    await page.route(base+'/app/v1/**', route => {
        const url = route.request().url(), body = route.request().postDataJSON();
        if (url.includes('messages.send')) {
            sends.push(body.input);
            const result = {id:crypto.randomUUID(),contact_point_id:point.id,direction:'outgoing',created_at:stamp(),
                in_reply_to:body.input.in_reply_to,content:body.input.content,deliveries:[{state:'recorded'}]};
            items.unshift(result);
            const asked = items.find(item=>item.id===body.input.in_reply_to);
            if (asked && body.input.content.answers) asked.answered_by = result.id;
            return route.fulfill({json:{request_id:body.request_id,result}});
        }
        const result = url.includes('contacts.list') ? {items:[point]} : url.includes('messages.list')
            ? {items,activity:point.activity,session_until:point.session_until} : {items:[]};
        return route.fulfill({json:{request_id:body?.request_id,result}});
    });
    const reread = async () => { await page.evaluate(()=>syncHistory(false,true)); };
    try {
        await page.goto(base+'/app/');
        // Quota notice: once for this threshold, on this device.
        const warning = page.locator('#quotaNotice');
        await warning.waitFor();
        assert.match(await warning.innerText(),/Claude : reste 17/);
        await shot('quota-notice');
        await warning.locator('button').click();
        await page.reload();
        await page.locator('#rows button').first().waitFor();
        await page.waitForTimeout(400);
        assert.equal(await warning.count(),0);
        await page.locator('#rows button').first().click();

        // The card replaces its own text. The ordinary composer remains available.
        const cards = page.locator('#history .planCard'), go = card => card.locator('.questionSend');
        await cards.first().waitFor();
        const title = plan(1).title, revision = title+' · version 2';
        assert.equal(await cards.first().locator('h3').innerText(),title);
        assert.doesNotMatch(await cards.first().innerText(),/\bAB\b|\b(?:v|version )1\b/i);
        assert.equal(await go(cards.first()).innerText(),'GO');
        assert(await page.locator('#draft').isEnabled());
        assert.equal(await page.locator('article .messageBody:visible').count(),0);
        assert.equal(await cards.first().locator('.planLots li').count(),2);
        assert.equal(await cards.first().locator('.planLots li.openingLot').count(),1);
        const box = await go(cards.first()).boundingBox();
        assert(box.height >= 44 && box.width > 200);
        assert(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth));
        await shot('plan');

        // A text after the card keeps GO available. Only a new version replaces it.
        items.unshift(text('Change le premier lot'));
        await reread();
        await page.waitForFunction(()=>document.querySelector('#history').innerText.includes('Change le premier lot'));
        assert(await go(cards.first()).isVisible());
        assert.equal(await page.locator('#history .reviewPlan').innerText(),'Revoir le plan · '+title);
        await page.locator('#history .reviewPlan').click();
        const drawer = page.locator('#threadDrawer');
        const detail = drawer.locator('.drawerDetail .planCard');
        await detail.waitFor();
        assert.equal(sends.length,0);
        assert(await go(detail).isVisible());
        assert.deepEqual(await detail.locator('button:visible').allTextContents(),['GO']);
        const revised = proposal(2);
        items.unshift(revised);
        await reread();
        await page.waitForFunction(()=>/version 2/i.test(document.querySelector('#history .planCard')?.innerText));
        assert.equal(await detail.getAttribute('data-state'),'aside');
        assert(await go(detail).isVisible() && await go(detail).isDisabled());
        assert(await detail.locator('.planAlternative').isHidden());
        await page.keyboard.press('Escape');
        await drawer.waitFor({state:'hidden'});
        // The native close event restores the live card after the dialog disappears.
        await page.locator('#history .questionCard[inert]').waitFor({state:'detached',timeout:1500});
        assert.equal(await cards.count(),1);
        assert.equal(await page.locator('#history article:visible').first().locator('.planCard').count(),1);
        assert.equal(sends.length,0);
        await page.reload();
        await page.waitForFunction(()=>/version 2/i.test(document.querySelector('.planCard')?.innerText));
        assert.equal(await cards.count(),1);
        assert.equal(await cards.first().locator('h3').innerText(),revision);
        assert.equal(await page.locator('#history .reviewPlan').innerText(),'Revoir le plan · '+revision);
        assert.match(await page.locator('#history').innerText(),/Change le premier lot/);
        await page.locator('#history .reviewPlan').click();
        await go(detail).dblclick();
        await drawer.locator('.planCard[data-state=answered]').waitFor();
        await page.keyboard.press('Escape');
        await drawer.waitFor({state:'hidden'});
        // The native close event restores the live card after the dialog disappears.
        await page.locator('#history .questionCard[inert]').waitFor({state:'detached',timeout:1500});
        await page.waitForFunction(()=>document.querySelector('#history .planCard')?.dataset.state==='answered');
        assert.equal(sends.length,1);
        assert.equal(sends[0].in_reply_to,revised.id);
        assert.deepEqual(sends[0].content.answers,[{id:'decision',values:['GO']}]);
        assert.equal(sends[0].content.text,'Plan AB · version 2: "GO"');
        assert.match(await cards.first().innerText(),/GO envoyé/);
        const decision = page.locator('#history article.outgoing').last();
        assert.equal(await decision.locator('.messageBody').innerText(),'GO · '+revision);
        assert.equal(await decision.locator('blockquote bdi').innerText(),revision);
        const composite = proposal(3);
        Object.assign(composite.content,{text:'**Bilan** terminé',caption:true,parts:['images','interaction'],images:[crypto.randomUUID()]});
        composite.in_reply_to = items[0].id;
        composite.reply_sources = [items[0].id, revised.id];
        items.unshift(composite);
        await reread();
        await cards.nth(1).waitFor();
        assert.match(await cards.first().innerText(),/GO envoyé/);
        assert(await go(cards.nth(1)).isVisible());
        const combined = page.locator('article.withCaption');
        assert.equal(await combined.locator('.messageBody strong').innerText(),'Bilan');
        assert.equal(await combined.locator('blockquote').count(),2);
        assert.deepEqual(await combined.locator('blockquote bdi').allTextContents(),['GO · '+revision,revision]);
        assert.equal(await combined.locator('.imageRail button').count(),1);
        assert.equal(await combined.locator('.questionSend:visible').count(),1);
        await shot('composite');
        // A pasted protocol line in an ordinary reply must keep its original words.
        const pasted = text(sends[0].content.text,'received');
        pasted.in_reply_to = revised.id;
        const review = text('Plan AB · version 3: "À revoir"','received');
        review.content.answers = [{id:'decision',values:['À revoir']}];
        review.in_reply_to = composite.id;
        composite.answered_by = review.id;
        items.unshift(review,pasted);
        await reread();
        await combined.locator('[data-state=answered]').waitFor();
        assert.doesNotMatch(await combined.innerText(),/GO envoyé/);
        assert.equal(await combined.locator('.questionSend:visible:disabled').count(),1);
        const replies = page.locator('#history article.outgoing .messageBody');
        assert.equal(await replies.nth(-2).innerText(),pasted.content.text);
        assert.equal(await replies.last().innerText(),'À revoir · '+title+' · version 3');

        // The reason for waiting follows the observed state.
        const receipt = page.locator('#history article small[data-queued]').first();
        assert.match(await receipt.innerText(),/L’agent travaille/);
        // A provider reading does not overwrite activity or diagnose the wait.
        activity('working');
        otherWindows.push({...quota,minutes:300,remaining:0,threshold:1});
        await page.evaluate(()=>document.dispatchEvent(new Event('visibilitychange')));
        await warning.waitFor();
        assert.match(await warning.innerText(),/Quota épuisé/);
        assert.equal(await receipt.innerText(),require('../../web/locales/fr.json').waitWorking);
        assert.equal(sends.length,1);
        await warning.locator('button').click();
        otherWindows.pop();
        await page.waitForFunction(()=>!active.syncing);
        activity('unknown');
        await reread();
        await page.waitForFunction(()=>/non reconnu/.test(document.querySelector('#history article small[data-queued]').textContent));
        await shot('waiting');

        // Session sheet: a missing option is explained and the capture looks like an action.
        await page.locator('#details').click();
        const sheet = page.locator('#sessionDetails');
        assert.match(await sheet.locator('#timingUnavailable').innerText(),/Indisponible avec Claude/);
        assert(await sheet.locator('#timingPreferences').isHidden());
        assert((await sheet.locator('#terminalCapture').innerText()).includes(require('../../web/locales/fr.json').terminalShort));
        assert.deepEqual(await sheet.evaluate(node=>{
            const handle=node.querySelector('.handle'), title=node.querySelector('h2');
            return [getComputedStyle(handle).paddingTop, Math.round(title.getBoundingClientRect().top-node.getBoundingClientRect().top)];
        }),['8px',20]);
        await shot('session');

        // The sheet separates a local decision from work in progress, and admits an old sample.
        const copy = require('../../web/locales/fr.json');
        const explain = (state, age = 0) => page.evaluate(([state, age]) => {
            active.point.activity = {...active.point.activity, state, observed_at:new Date(Date.now()+clockOffset-age).toISOString()};
            showActivity();
            const note = document.querySelector('#detailHold');
            return [note.hidden ? '' : note.textContent, document.querySelector('#history article small[data-queued]').textContent];
        }, [state, age]);
        assert.deepEqual(await explain('permission'),[copy.explainPermission,copy.waitPermission]);
        assert.deepEqual(await explain('question'),[copy.explainQuestion,copy.waitQuestion]);
        assert(await sheet.locator('#detailHold').isVisible());
        await shot('session-decision');
        assert.deepEqual(await explain('working'),[copy.explainWorkingQueued,copy.waitWorking]);
        assert.deepEqual(await explain('error'),[copy.explainError,copy.waitError]);
        assert.deepEqual(await explain('unknown'),[copy.explainUnread,copy.waitUnread]);
        assert.deepEqual(await explain('permission',60000),[copy.explainStale,copy.recorded]);
        assert.equal((await explain('idle'))[0],'');
        assert(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth));
        await page.keyboard.press('Escape');

        // Identical data writes nothing in the option list. A real change still applies.
        point.capabilities.push('turn.steer.v1');
        await page.evaluate(()=>{ active.point.capabilities.push('turn.steer.v1'); timingPreferences.update(); });
        await page.waitForTimeout(300);
        const writes = await page.evaluate(async ()=>{
            let count = 0;
            const watch = new MutationObserver(list=>{ count += list.length; });
            for (const node of document.querySelectorAll('#timingPreferences,#interrupt'))
                watch.observe(node,{subtree:true,childList:true,attributes:true,characterData:true});
            for (let i=0;i<5;i++) timingPreferences.update();
            await new Promise(resolve=>setTimeout(resolve,50));
            const still = count;
            active.point.capabilities = active.point.capabilities.filter(name=>name!=='turn.steer.v1');
            timingPreferences.update();
            await new Promise(resolve=>setTimeout(resolve,50));
            return {still, changed:count>still, hidden:document.querySelector('#timingPreferences').hidden};
        });
        assert.deepEqual(writes,{still:0,changed:true,hidden:true});

        // Sync state on the refresh control: distinct shapes, no flicker on a quick success.
        const sync = page.locator('#sync');
        await page.evaluate(()=>{ document.querySelector('#sourceStatus').hidden=true; });
        await page.waitForFunction(()=>document.querySelector('#sync').dataset.sync==='idle');
        await page.evaluate(()=>{ const late=document.querySelector('#sourceStatus'); late.textContent='Retard'; late.hidden=false; });
        await page.waitForFunction(()=>document.querySelector('#sync').dataset.sync==='delayed');
        assert.match(await sync.getAttribute('aria-label'),/Retard/);
        assert.equal(await page.locator('#sourceStatus').evaluate(node=>node.offsetWidth),1);
        await shot('delayed');
        await page.evaluate(()=>{ document.querySelector('#sourceStatus').hidden=true; });
        await page.context().setOffline(true);
        await page.waitForFunction(()=>document.querySelector('#sync').dataset.sync==='offline');
        // Every state is drawn with a solid line, and the control can still ask the server.
        assert.equal(await sync.evaluate(node=>getComputedStyle(node,'::before').borderTopStyle),'solid');
        assert(await sync.isEnabled());
        assert.match(await sync.getAttribute('aria-label'),/Hors ligne/);
        await page.context().setOffline(false);
        await page.waitForFunction(()=>document.querySelector('#sync').dataset.sync!=='offline');

        // Quotas in settings: an unknown value is never displayed as zero.
        await page.goto(base+'/app/access');
        const card = page.locator('#quota');
        await card.locator('section').nth(1).waitFor();
        const written = await card.innerText();
        assert.match(written,/Reste 17/);
        assert.match(written,/Reste inconnu/);
        assert.match(written,/Dernière valeur connue : 2/);
        assert.doesNotMatch(written,/Reste 0/);
        assert(await page.evaluate(()=>document.documentElement.scrollWidth <= innerWidth));
        await card.scrollIntoViewIfNeeded();
        await shot('quotas');
        quota = {...quota,remaining:4,threshold:5};
        await page.reload();
        await warning.waitFor();
        assert.match(await warning.innerText(),/reste 4/);

        // An open warning and the card stop presenting an old value as current.
        const claude = card.locator('section').first(), stale = require('../../web/locales/fr.json').quotaStale;
        quota = {...quota,observed:Math.floor(Date.now()/1000)-3600};
        await page.evaluate(()=>document.dispatchEvent(new Event('visibilitychange')));
        await page.waitForFunction(()=>/Reste inconnu/.test(document.querySelector('#quotaNotice')?.textContent));
        assert.match(await warning.innerText(),/Reste inconnu/);
        assert.match(await claude.innerText(),/Dernière valeur connue : 4/);
        assert.match(await claude.innerText(),/Relevé ancien/);
        assert((await claude.innerText()).includes(stale));
        await shot('quota-old');

        // A recent reading of a renewed window is unknown without being called old.
        quota = {...quota,known:false,observed:Math.floor(Date.now()/1000),renews:Math.floor(Date.now()/1000)-60};
        await page.evaluate(()=>document.dispatchEvent(new Event('visibilitychange')));
        await page.waitForFunction(()=>/Renouvelé/.test(document.querySelector('#quota section')?.textContent));
        assert.doesNotMatch(await claude.innerText(),/Relevé ancien/);
        assert.match(await claude.innerText(),/Reste inconnu/);
        assert.deepEqual(errors,[]);
        console.log('Plan approval, waiting reasons, session options, quotas and sync state passed.');
    } finally { await page.close(); }

    // The notice ring and its timer pause together.
    const desk = await context.browser().newPage({...options,viewport:{width:1000,height:700},isMobile:false,hasTouch:false});
    try {
        await desk.goto(base+'/app/');
        await desk.setContent('<html lang="fr"><head><link rel="stylesheet" href="'+base+'/app/inbox.css"></head><body><aside id="inboxNotice" class="paused">'
            +'<button><span>Un nom de session vraiment très long pour une notification</span> Claude · Nouveau message</button>'
            +'<button><svg viewBox="0 0 36 36"><circle cx="18" cy="18" r="15.9" pathLength="100"/></svg></button></aside></body></html>');
        await desk.locator('#inboxNotice').evaluate(node=>{ node.style.width='300px'; });
        await desk.waitForFunction(()=>getComputedStyle(document.querySelector('circle')).animationName==='noticeRing');
        assert.equal(await desk.locator('circle').evaluate(node=>getComputedStyle(node).animationPlayState),'paused');
        assert.equal(await desk.locator('circle').evaluate(node=>getComputedStyle(node).animationDuration),'6s');
        const name = desk.locator('#inboxNotice button span').first();
        assert(await name.evaluate(node=>node.scrollWidth>node.clientWidth), 'Only the long part is shortened');
        await desk.emulateMedia({reducedMotion:'reduce'});
        assert.equal(await desk.locator('circle').evaluate(node=>getComputedStyle(node).animationName),'none');
    } finally { await desk.close(); }
    console.log('Notice ring, pause, visible client suffix and reduced motion passed.');
    await require('./quota.cjs')(context.browser());
    // An obsolete request must never release the next answer's queue slot.
    const race=await context.browser().newPage(options);
    const earlier=proposal(2), later=proposal(2);
    later.content.form[0].plan.key='CD';
    later.content.form[0].label='Plan CD · version 2';
    later.content.form[0].plan.title='Nouvelle demande';
    const holds=new Map(), livePlans=[earlier];
    race.setDefaultTimeout(7500);
    try {
        await race.route(base+'/app/v1/**',async route=>{
            const url=route.request().url();
            if (url.includes('messages.send')) {
                const id=route.request().postDataJSON().input.in_reply_to;
                await new Promise(resolve=>holds.set(id,resolve));
                return route.fulfill({status:409,json:{error:{code:'interaction_closed'}}});
            }
            const result=url.includes('contacts.list')?{items:[point]}:
                url.includes('messages.list')?{items:livePlans,session_until:point.session_until}:{items:[]};
            return route.fulfill({json:{result}});
        });
        await race.goto(base+'/app/');
        await race.locator('#rows button').first().click();
        const buttons=race.locator('#history .planCard[data-state=open] .questionSend');
        await buttons.first().waitFor();
        await race.waitForFunction(()=>active.initialized);
        const finger=await race.context().newCDPSession(race);
        const gesture=(type,point)=>finger.send('Input.dispatchTouchEvent',{type,touchPoints:point?[point]:[]});
        const press=async ()=>{
            await buttons.last().scrollIntoViewIfNeeded();
            const box=await buttons.last().boundingBox();
            const point={x:box.x+box.width/2,y:box.y+box.height/2};
            await gesture('touchStart',point);
            return point;
        };
        await press();
        await gesture('touchCancel');
        const start=await press();
        await gesture('touchMove',{...start,x:start.x+24});
        await gesture('touchMove',start);
        await gesture('touchEnd');
        // The second finger lands and lifts outside the button while the first
        // remains still. The button itself sees only the first start and end.
        await buttons.last().evaluate(button=>{
            const box=button.getBoundingClientRect();
            const first=new Touch({identifier:1,target:button,clientX:box.left+box.width/2,clientY:box.top+box.height/2});
            const second=new Touch({identifier:2,target:document.body,clientX:5,clientY:5});
            const dispatch=(type,changed,touches)=>changed.target.dispatchEvent(new TouchEvent(type,
                {bubbles:true,cancelable:true,touches,changedTouches:[changed]}));
            for (const simultaneous of [false,true]) {
                dispatch('touchstart',first,[first]);
                dispatch('touchstart',second,[first,second]);
                dispatch('touchend',second,simultaneous?[]:[first]);
                dispatch('touchend',first,[]);
            }
            dispatch('touchstart',first,[first]);
            window.dispatchEvent(new Event('blur'));
            dispatch('touchend',first,[]);
        });
        assert.equal(await race.evaluate(()=>!!active.formPending),false);
        assert.equal(await buttons.last().innerText(),'GO');
        assert.equal(holds.size,0);
        const send=async ()=>{
            const sent=race.waitForRequest(req=>req.url().includes('messages.send'));
            await press();
            await race.evaluate(()=>renderChat());
            await gesture('touchEnd');
            assert.equal(await buttons.last().innerText(),require('../../web/locales/fr.json').pending);
            assert(await buttons.last().isDisabled());
            return (await sent).postDataJSON().input.in_reply_to;
        };
        assert.equal(await send(),earlier.id);
        earlier.resolution='closed';
        livePlans.unshift(later);
        await race.evaluate(()=>syncHistory(false,true));
        await race.waitForFunction(()=>!active.formPending);
        assert.equal(await send(),later.id);
        const refused=race.waitForResponse(res=>res.status()===409);
        holds.get(earlier.id)();
        await (await refused).finished();
        await race.waitForFunction(()=>!active.syncing);
        assert.equal(await race.evaluate(()=>active.formPending?.id),later.id);
        holds.get(later.id)();
        await race.waitForFunction(()=>!active.formPending);
    } finally {
        for(const resume of holds.values()) resume();
        await race.close();
    }
};
