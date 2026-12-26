// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function reconnect(context,base) {
    const page=await context.newPage();
    page.setDefaultTimeout(20000);
    const errors=[], approvals=[];
    page.on('pageerror',err=>errors.push(err.stack || err.message));
    const previous={id:crypto.randomUUID(),name:'Same name',capabilities:['text.receive.v1'],
        session_until:new Date(Date.now()+3600000).toISOString(),
        activity:{state:'working',client:'Codex',observed_at:new Date().toISOString()}};
    let offer={id:crypto.randomUUID(),name:previous.name,renewal:true,until:previous.session_until};
    let linked=false, fresh=true;
    const wake=()=>page.evaluate(()=>window.dispatchEvent(new Event('online')));
    await page.route(base+'/app/v1/**',r=>r.fulfill({json:{result:{
        items:r.request().url().includes('contacts.list')?[previous]:[],
        session_until:previous.session_until,activity:fresh?previous.activity:undefined}}}));
    await page.route(base+'/app/connect**',async r=>{
        if (r.request().method()==='POST') {
            approvals.push(r.request().postData().split(' ')[0]);
            if (approvals.length===1) return r.fulfill({status:429,headers:{'Retry-After':'1'}});
            if (approvals.length===2) return r.abort();
            offer=null;
            return r.fulfill({status:204});
        }
        const check=r.request().headers()['x-sohub-offer'];
        return r.fulfill({json:{offer,connection:linked && check===approvals[2] ? 'linked' : null}});
    });
    try {
        await page.goto(base+'/app/');
        await page.locator('#rows button').waitFor();
        await wake();
        const button=page.locator('#connection button');
        await button.waitFor();
        await page.locator("#rows button").focus();
        previous.activity={...previous.activity,state:"thinking",observed_at:new Date().toISOString()};
        await page.evaluate(()=>load(false,true));
        await page.locator("#rows .sessionState[data-state=thinking]").waitFor();
        assert(await page.locator("#rows button").evaluate(node=>document.activeElement===node));
        previous.activity.state="working";
        const old=offer.id;
        offer={...offer,id:crypto.randomUUID()};
        await wake();
        await page.waitForFunction(old=>document.querySelector('#connection button')?.value!==old,old);
        const expected=offer.id;
        await button.tap();
        await page.locator('#connection [role=status]').getByText(/non confirmée/).waitFor();
        assert(await button.isDisabled());
        await button.tap();
        await page.waitForFunction(()=>!document.querySelector('#connection button')?.disabled,null,{timeout:8500});
        assert.equal(approvals.length,2);
        await button.tap();
        await page.locator('#connection').waitFor({state:'detached'});
        await page.evaluate(()=>load(false,true));
        assert.match(await page.locator('#feedback').textContent(),/Connexion à la session/);
        assert.deepEqual(approvals,[expected,expected,expected]);
        linked=true;
        await wake();
        await page.waitForFunction(()=>!connectionStarted && !document.querySelector('#feedback').textContent);
        await page.locator('#rows button').click();
        await page.locator('#activity[data-state=working]').waitFor();
        await page.waitForFunction(()=>!active.syncing && !loadingDirectory);
        // The last sample is recent. Require a new read, even if the server still has the same sample.
        const resumed=await page.evaluate(async ()=>{
            Object.defineProperty(navigator,'onLine',{configurable:true,value:false});
            window.dispatchEvent(new Event('offline'));
            const paused=document.querySelector('#activity').dataset.state;
            delete navigator.onLine;
            showActivity();
            const cached=document.querySelector('#activity').dataset.state;
            window.dispatchEvent(new Event('online'));
            return [paused,cached];
        });
        assert.deepEqual(resumed,['unknown','unknown']);
        await page.locator('#activity[data-state=working]').waitFor();
        await page.waitForFunction(()=>!active.syncing);
        await page.evaluate(()=>{
            Object.defineProperty(document,'hidden',{configurable:true,value:true});
            document.dispatchEvent(new Event('visibilitychange'));
            if (document.querySelector('#activity').dataset.state!=='unknown') throw Error('Suspended status');
            delete document.hidden;
            document.dispatchEvent(new Event('visibilitychange'));
        });
        await page.locator('#activity[data-state=working]').waitFor();
        await page.waitForFunction(()=>!active.syncing);
        // A visible freeze can resume without a focus, visibility or online event.
        previous.activity.observed_at=new Date().toISOString();
        await page.locator('#draft').fill('Before sleep');
        await page.evaluate(()=>{
            document.dispatchEvent(new Event('freeze'));
            document.dispatchEvent(new Event('resume'));
            if (!active.syncing || document.querySelector('#activity').dataset.state!=='unknown')
                throw Error('Missing immediate resume read');
        });
        await page.locator('#activity[data-state=working]').waitFor();
        await page.waitForFunction(()=>!active.syncing);
        assert.equal(await page.locator('#draft').inputValue(),'Before sleep');
        await page.locator('#draft').fill('');
        // A request sent before hiding the document must not restore its previous status.
        await page.evaluate(async ()=>{
            const previousHistory=active.history, sample=active.point.activity;
            const pending=syncHistory(false,true);
            Object.defineProperty(document,'hidden',{configurable:true,value:true});
            document.dispatchEvent(new Event('visibilitychange'));
            delete document.hidden;
            document.dispatchEvent(new Event('visibilitychange'));
            await pending;
            if (active.history!==previousHistory || active.point.activity!==sample ||
                document.querySelector('#activity').dataset.state!=='unknown') throw Error('Late pre-sleep read');
        });
        previous.activity.observed_at=new Date().toISOString();
        await page.evaluate(()=>syncHistory(false,true));
        await page.locator('#activity[data-state=working]').waitFor();
        // Inspect the late read before the next refresh task restores a verified sample.
        for (const directoryView of [false,true]) {
            if (directoryView) {
                await page.evaluate(()=>directory('contacts'));
                await page.waitForFunction(()=>!loadingDirectory);
                await page.locator('#rows button').focus();
            }
            previous.activity.observed_at = new Date(Date.now()+1000).toISOString();
            const markers = await page.evaluate(async list=>{
                const node = () => document.querySelector(list?'#rows .sessionState':'#activity');
                Object.defineProperty(document,'hidden',{configurable:true,value:true});
                document.dispatchEvent(new Event('visibilitychange'));
                const pending=list?load(false,true):syncHistory(false,true);
                delete document.hidden;
                document.dispatchEvent(new Event('visibilitychange'));
                await pending;
                return [node().dataset.state, !list || document.activeElement===document.querySelector('#rows button')];
            },directoryView);
            assert.deepEqual(markers,['unknown',true]);
            await page.locator(directoryView?'#rows .sessionState[data-state=working]':'#activity[data-state=working]').waitFor();
            await page.waitForFunction(()=>!active?.syncing && !loadingDirectory);
        }
        await page.locator('#rows button').click();
        await page.waitForFunction(()=>active && !active.syncing);
        fresh=false;
        await page.evaluate(()=>syncHistory(false,true));
        assert(await page.locator('#activity').isHidden());
        assert.equal(await page.locator('#detailState').textContent(),'');
        // The directory can still hold its previous node when the open
        // conversation has just lost its activity sample. Exercise the
        // periodic status update before the next directory refresh.
        const missing=await page.evaluate(()=>{
            const node=document.querySelector('#rows .sessionState');
            updateLabel(node,active.point);
            return [node.dataset.state,node.textContent];
        });
        assert.deepEqual(missing,['unknown',await page.evaluate(()=>t.activityUnknown)]);
        assert.deepEqual(errors,[]);
        console.log('Replaced offer, explicit delayed retry, same-name isolation and stale activity removal passed.');
    } finally { await page.close(); }
};
