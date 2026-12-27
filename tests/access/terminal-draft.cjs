// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert=require('node:assert/strict');
const t=require('../../web/locales/fr.json');

module.exports=async(context,base)=>{
    const page=await context.newPage(), errors=[];
    page.setDefaultTimeout(7500);
    page.on('pageerror',error=>errors.push(error.message));
    const id=crypto.randomUUID(), activity={client:'Codex',state:'draft',observed_at:new Date().toISOString()};
    const point={id,name:'Sample session',activity,session_until:new Date(Date.now()+3600000).toISOString(),
        capabilities:['sync.session.v1','terminal.draft.v1','text.receive.v1']};
    await page.route(base+'/app/v1/**',async route=>{
        const url=route.request().url();
        let result={items:[]};
        if (url.includes('contacts.list') && !url.includes('filed=true')) result={items:[point]};
        if (url.includes('messages.list')) result={items:[],session_until:point.session_until,activity};
        if (url.includes('sessions.preferences')) result={id,mode:'explicit',detail:'dialogue',catch_up:5,revision:1};
        return route.fulfill({json:{result}});
    });
    let count=0,clears=0,preview,lost=false,delay=false;
    const replies=new Map();
    await page.route(base+'/app/terminal-draft/**',async route=>{
        const req=route.request(), key=req.url().split('/').pop();
        assert(req.headers()['x-sohub-view']);
        if (req.method()==='POST') {
            assert.equal(key,id);
            const ticket=crypto.randomUUID(), body=req.postDataJSON();
            count++;
            if (body.action==='clear') {
                assert.deepEqual(body,{action:'clear',preview});
                clears++;
                if (lost) return route.abort();
                replies.set(ticket,{state:'cleared'});
            } else {
                assert.deepEqual(body,{action:'read'});
                preview=ticket;
                replies.set(ticket,{state:'ready',text:'k'});
            }
            return route.fulfill({status:202,json:{ticket}});
        }
        if (delay) await new Promise(resolve=>setTimeout(resolve,700));
        return route.fulfill({json:replies.get(key)});
    });
    const details=page.locator('#details'), show=page.locator('#showDraft'), copy=page.locator('#recoverDraft');
    const erase=page.locator('#eraseDraft'), field=page.locator('#draft');
    const open=async()=>{ await details.click(); await show.click(); };
    try {
        await page.goto(base+'/app/');
        await page.locator('#rows button').first().tap();
        await field.fill('Mobile');
        await details.click();
        assert.equal(count,0);
        await show.click();
        await copy.click();
        assert.equal(await field.inputValue(),'Mobile k');
        assert.equal(clears,0);
        await erase.evaluate(b=>{b.click(); b.click();});
        await page.getByText(t.draftCleared,{exact:true}).waitFor();
        assert.equal(clears,1);
        await page.locator('#closeDraft').click();
        lost=true;
        await open();
        await erase.click();
        await page.getByText(t.draftUncertain,{exact:true}).waitFor();
        await page.locator('#closeDraft').click();
        delay=true;
        await open();
        await page.waitForRequest(req=>req.method()==='GET' && req.url().includes('terminal-draft/'));
        await page.evaluate(()=>document.dispatchEvent(new Event('sohub-suspending')));
        await page.waitForTimeout(800);
        assert.equal(await page.locator('#draftView pre').textContent(),'');
        assert.equal(await field.inputValue(),'Mobile k');
        assert.equal(clears,2);
        assert.equal(count,5);
        assert.deepEqual(errors,[]);
    } finally { await page.close(); }
};
