// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

// Real account and session, deterministic second writer and network faults for contact choices.
module.exports = async function preferences(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    const errors = [];
    page.on('pageerror', e=>errors.push(e.message));
    const peers = ['Studio','Other','Legacy'].map((name,i)=>({name,id:crypto.randomUUID(),
        capabilities:['text.receive.v1',...(i===2?[]:['turn.steer.v1','image.receive.v1'])]}));
    const rows = new Map(peers.map(p=>[p.id,{mode:'inherit',revision:0}]));
    const sent = [], writes=[];
    let hold,release,lose=false,conflict=false;
    const block=()=>{hold=new Promise(resolve=>{release=resolve})};
    const resume=()=>{release?.();hold=null};
    const accountState=checked=>page.waitForFunction(checked=>{
        const node=document.getElementById('accountSwitch');
        return node.getAttribute('aria-checked')===String(checked)
            && document.querySelector('#accountTiming .preferenceFeedback').hidden;
    },checked);
    const shot=async name=>{
        if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/'+name+'.png'});
    };
    const contact=page.locator('#interrupt');
    const select=page.locator('#conversationTiming');
    const open=async name=>{
        await page.locator('#rows button').filter({hasText:name}).first().tap();
        await page.waitForFunction(()=>active?.initialized);
    };
    // The bolt only shows while writing.
    const flip=async ()=>{
        await page.locator('#draft').focus();
        assert(await contact.evaluate(node=>{
            const rect=node.getBoundingClientRect(), icon=node.querySelector('svg').getBoundingClientRect();
            return rect.width===44 && rect.height===44 && getComputedStyle(node).boxShadow==='none'
                && Math.abs(rect.y+22-icon.y-icon.height/2)<1 && Math.abs(rect.x+22-icon.x-icon.width/2)<1;
        }), 'The three timing symbols share the same centre and outline');
        await contact.tap();
        const mode=await contact.getAttribute('data-mode');
        const text={steer:copy.interruptOn, queue:copy.interruptOff, native:copy.nativeMode}[mode];
        assert(text);
        assert.equal(await page.locator('.toast:visible').textContent(),text);
    };
    const checked=async (value,pending=false)=>{
        await page.waitForFunction(([expected,dirty])=>{
            const node=document.querySelector('#interrupt');
            return !node.hidden && !node.disabled && node.getAttribute('aria-checked')===String(expected)
                && node.hasAttribute('data-pending')===dirty;
        },[value,pending]);
    };
    const until=async predicate=>{
        const start=Date.now();
        while(!predicate() && Date.now()-start<5000) await page.waitForTimeout(30);
        assert(predicate(),JSON.stringify({writes,sent}));
    };
    const send=async text=>{
        await page.locator('#draft').fill(text);
        await page.locator('.compose .primary:enabled').tap();
    };
    try {
        // Words while speaking: the person's choice is read, changed and kept on the server.
        let live = true;
        await page.route(base+'/app/dictation**', route => {
            if (!route.request().url().endsWith('/live')) return route.fulfill({status:204});
            if (route.request().method() === 'POST') live = route.request().postData() === '1';
            return route.fulfill({json:{live}});
        });
        await page.goto(base+'/app/access');
        await accountState(false);
        const spoken = page.locator('#liveSwitch');
        await page.waitForFunction(() => document.querySelector('#liveSwitch').getAttribute('aria-checked') === 'true');
        await spoken.tap();
        await page.waitForFunction(() => document.querySelector('#liveSwitch').getAttribute('aria-checked') === 'false' && !document.querySelector('#liveSwitch').disabled);
        assert.equal(live,false);
        await shot('liveSwitch');
        await page.locator('#accountSwitch').tap();
        await accountState(true);
        await page.reload();
        await accountState(true);
        await shot('accountTiming');
        await page.route(base+'/app/preferences?*',async route=>{
            const req=route.request(), id=new URL(req.url()).searchParams.get('contact_point_id');
            const row=rows.get(id);
            if(!row)return route.fulfill({status:404});
            if(req.method()==='POST'){
                const data=req.postDataJSON();
                writes.push(data.mode);
                if (hold) await hold;
                if(conflict){row.mode='queue';row.revision++;conflict=false}
                if(row.revision!==data.expected_revision)return route.fulfill({status:409});
                row.mode=data.mode;row.revision++;
                if(lose){lose=false;return route.abort()}
            }
            return route.fulfill({json:row});
        });
        await page.route(base+'/app/v1/**',async route=>{
            const req=route.request(),url=req.url();
            if (url.includes('messages.send')){
                const {request_id,input}=req.postDataJSON();
                sent.push([input.content.text,input.content.timing??'queue']);
                return route.fulfill({json:{request_id,result:{id:crypto.randomUUID(),
                    content:input.content,deliveries:[{state:'recorded'}]}}});
            }
            return route.fulfill({json:{result:{items:url.includes('contacts.list')?peers:[]}}});
        });
        await page.goto(base+'/app/');
        await open('Studio');
        await checked(true);
        for (const width of [320,393,1024]) {
            await page.setViewportSize({width,height:720});
            await page.locator('#draft').focus();
            await page.waitForTimeout(180);
            assert(await contact.evaluate(node=>{
                const r=node.getBoundingClientRect(), tools=node.parentNode, bolt=node.querySelector('svg');
                const format = document.querySelector('#formatDraft').getBoundingClientRect();
                return format.width===44 && format.right<=r.left && r.width===44 && r.height===44 && r.left>=0 && r.right<=innerWidth
                    && node.children.length===1 && node.getAttribute('role')==='switch'
                    && bolt.getBoundingClientRect().width===24 && getComputedStyle(bolt).fill!=='none'
                    && tools.scrollWidth<=tools.clientWidth+1 && document.documentElement.scrollWidth<=innerWidth;
            }),'One filled bolt must stay visible at '+width);
            await shot('timing'+width);
        }
        await page.setViewportSize({width:320,height:760});
        await page.locator('#attach').tap();
        const toggle = page.locator('#mediaDialog').getByRole('switch',{name:copy.guideNext});
        assert(await toggle.isChecked());
        await toggle.press('Space');
        assert(!await toggle.isChecked());
        await page.keyboard.press('Escape');
        await checked(true);
        assert.deepEqual(writes,[]);
        assert(await page.locator('#timing').isVisible());
        await send('One queue');
        assert(await page.locator('#timing').isHidden());
        await send('Inherit');
        await until(()=>sent.length===2);
        assert.deepEqual(sent,[['One queue','queue'],['Inherit','steer']]);

        block();
        await flip();
        await checked(false,true);
        await until(()=>writes.length===1);
        await send('Pending');
        await until(()=>sent.length===3);
        assert.deepEqual(sent.at(-1),['Pending','queue']);
        await flip();
        await checked(true,true);
        resume();
        await checked(true);
        assert.deepEqual(writes,['queue','steer']);
        // With a keyboard, on a large screen where the bolt always shows.
        await page.setViewportSize({width:1024,height:760});
        await contact.press('Space');
        await checked(false);
        assert.equal(await contact.locator('svg').evaluate(node=>getComputedStyle(node).fill),'none');
        assert(await contact.evaluate(node=>document.activeElement===node));
        assert.equal(await contact.getAttribute('aria-label'),copy.interruptChat);
        await shot('timingQueue');
        await page.setViewportSize({width:320,height:760});
        assert(await contact.isVisible(),'An active keyboard target must survive a resize');
        await contact.blur();
        assert(await contact.isHidden());
        await page.locator('#back').tap();
        await open('Other');
        await checked(true);
        await page.locator('#back').tap();
        await open('Studio');
        await checked(false);
        await page.locator('#details').tap();
        assert.equal(await select.inputValue(),'queue');
        await select.selectOption('inherit');
        await checked(true);
        await shot('timingDetails');
        await page.locator('#closeDetails').tap();

        // Persist an unsent exception, then reconnect with the same view and a changed server.
        const online = value=>page.evaluate(value=>{
            Object.defineProperty(navigator,'onLine',{value, configurable:true});
            window.dispatchEvent(new Event(value ? 'online' : 'offline'));
        },value);
        await online(false);
        await flip();
        await checked(false,true);
        rows.set(peers[0].id,{mode:'steer',revision:9});
        const before=writes.length;
        await page.reload();
        if(!await page.locator('#conversation').isVisible())await open('Studio');
        await page.locator('#interrupt[data-conflict]').waitFor();
        await page.locator('#details').tap();
        const feedback=page.locator('#timingPreferences .preferenceFeedback');
        assert.equal(writes.length,before);
        await feedback.getByText(copy.discardSharing).tap();
        await checked(true);
        assert.equal(writes.length,before);

        conflict=true;
        await select.selectOption('inherit');
        await feedback.getByText(copy.preferenceKeep).waitFor();
        await shot('timingConflict');
        await feedback.getByText(copy.preferenceKeep).tap();
        await checked(true);
        assert.equal(rows.get(peers[0].id).mode,'inherit');
        await page.locator('#closeDetails').tap();
        lose=true;
        const count=writes.length;
        await flip();
        await page.waitForFunction(()=>document.querySelector('#timingPreferences .preferenceFeedback').textContent.includes(t.retrySend));
        await online(true);
        await checked(false);
        assert.equal(writes.length,count+1);
        // A shared details panel must not reuse another contact's identical conflict handlers.
        for (const p of peers.slice(0,2)) rows.set(p.id,{mode:'steer',revision:40});
        await page.evaluate(ids=>{
            const prefix='sohub.timing.v1/'+document.body.dataset.preferenceScope+'/'+scope+'/';
            for(const id of ids) {
                const key=prefix+id;
                const newValue=JSON.stringify({server:{mode:'steer',revision:40},conflict:true,
                    edit:{mode:'queue',base:39,id:crypto.randomUUID(),at:Date.now()}});
                localStorage.setItem(key,newValue);
                window.dispatchEvent(new StorageEvent('storage',{key,newValue}));
            }
        },peers.slice(0,2).map(p=>p.id));
        await contact.and(page.locator('[data-conflict]')).waitFor();
        await page.locator('#back').tap();
        await open('Other');
        await page.locator('#details').tap();
        await feedback.getByText(copy.discardSharing).tap();
        await checked(true);
        await page.locator('#closeDetails').tap();
        await page.locator('#back').tap();
        await open('Studio');
        await checked(false,true);
        await send('Keep the displayed queue choice');
        await until(()=>sent.length===4);
        assert.deepEqual(sent.at(-1),['Keep the displayed queue choice','queue']);
        await page.locator('#details').tap();
        await feedback.getByText(copy.discardSharing).tap();
        await checked(true);
        await page.locator('#closeDetails').tap();
        await online(true);
        await page.locator('#back').tap();
        await open('Legacy');
        assert(await contact.isHidden());
        await send('Unsupported');
        await until(()=>sent.length===5);
        assert.deepEqual(sent.at(-1),['Unsupported','queue']);

        // A live capability adds one position without changing the account default.
        await page.locator('#back').tap();
        peers[0].capabilities.push('turn.native.v1');
        await page.goto(base+'/app/');
        await open('Studio');
        const mode = value=>page.waitForFunction(value=>document.querySelector('#interrupt:not([data-pending])')?.dataset.mode===value,value);
        await mode('steer');
        await flip();
        await mode('native');
        await send('Client queue');
        await until(()=>sent.length===6);
        assert.deepEqual(sent.at(-1),['Client queue','native']);
        await page.locator('#attach').tap();
        const override=page.locator('#mediaDialog .modeSwitch');
        assert.equal(await override.textContent(),copy.nextNative);
        await override.tap();
        assert.equal(await override.textContent(),copy.nextQueue);
        await page.keyboard.press('Escape');
        await send('Wait once');
        await until(()=>sent.length===7);
        assert.deepEqual(sent.at(-1),['Wait once','queue']);
        await mode('native');
        await flip();
        await mode('queue');
        await flip();
        await mode('steer');
        await flip();
        await mode('native');
        peers[0].capabilities.pop();
        await page.evaluate(()=>{
            active.point.capabilities=active.point.capabilities.filter(value=>value!=='turn.native.v1');
            controls();
        });
        await send('Keep this draft');
        assert.equal(await page.locator('#draft').inputValue(),'Keep this draft');
        assert.equal(sent.length,7);
        await page.locator('#details').tap();
        assert.match(await page.locator('#timingHelp').innerText(),/file séparée/);
        await select.selectOption('inherit');
        await checked(true);
        await page.locator('#closeDetails').tap();
        await page.locator('#draft').fill('');
        await page.goto(base+'/app/access');
        await accountState(true);
        await page.locator('#accountSwitch').tap();
        await accountState(false);
        assert(await page.evaluate(()=>{
            const scoped=()=>Object.keys(localStorage).filter(key=>key.startsWith('sohub.timing.v1/'+document.body.dataset.preferenceScope+'/'+scope+'/'));
            const initial=scoped().length;
            disconnect();
            return initial>0 && scoped().length===0;
        }));
        assert.deepEqual(errors,[]);
        console.log('Account default, conversation override, single send, concurrent sync and unsupported client passed.');
    } finally { resume();await page.close(); }
};
