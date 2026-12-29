// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert=require('node:assert/strict');
const t=require('../../web/locales/fr.json');

module.exports=async(context,base)=>{
    const page=await context.newPage(), errors=[];
    page.setDefaultTimeout(9000);
    page.on('pageerror',error=>errors.push(error.message));
    const key=()=>crypto.randomUUID();
    const id=key(), hint=key(), picture=key(), ticket=key(), live=key();
    const activity={client:'Claude',state:'unknown',observed_at:new Date().toISOString(),capture_hint:hint};
    const point={id,name:'Sample session',activity,session_until:new Date(Date.now()+3600000).toISOString(),
        capabilities:['sync.session.v1','terminal.capture.v1','text.receive.v1']};
    const control={automatic:false,auto_supported:true,live,client:'Claude'};
    const second={...point,id:key(),name:'Other conversation',activity:{...activity,capture_hint:undefined}};
    let another=false,holdFirst=false,releaseFirst;
    let delayed,unblock,lose=true;
    let count=0,commands=0,down=false,results=0,details=0,deny=false;
    let captureQuery=null,withdrawals=0;
    const answers=[];
    await page.route(base+'/app/saved-captures**',async route=>{
        const req=route.request();
        if (req.method()==='GET') return route.fulfill({json:{items:captureQuery ? [captureQuery] : []}});
        if (req.url().endsWith('/app/saved-captures')) {
            assert.deepEqual(req.postDataJSON(),{withdraw:true});
            assert.equal(req.headers()['x-sohub-contact'],id);
            withdrawals++;
            return route.fulfill({json:{ok:true}});
        }
        assert.equal(req.headers()['x-sohub-contact'],captureQuery.contact);
        assert(req.url().endsWith('/'+captureQuery.request));
        answers.push(req.headers()['content-type']==='image/png' ? req.postDataBuffer() : req.postDataJSON());
        captureQuery=null;
        return route.fulfill({json:{ok:true}});
    });
    await page.route(base+'/app/v1/**',async route=>{
        const url=route.request().url();
        let result={items:[]};
        if (url.includes('contacts.list') && !url.includes('filed=true')) result={items:another?[point,second]:[point]};
        if (url.includes('messages.list')) result={items:[],session_until:point.session_until,activity};
        if (url.includes('sessions.preferences')) result={id,mode:'explicit',detail:'dialogue',catch_up:5,revision:1};
        return route.fulfill({json:{result}});
    });
    await page.route(base+'/app/terminal-image/**',async route=>{
        const req=route.request();
        if (req.method()==='POST') {
            assert.equal(req.headers()['x-sohub-capture-episode'],hint);
            count++;
            return route.fulfill({status:202,json:{ticket:picture}});
        }
        assert(req.url().endsWith(picture));
        return route.fulfill({contentType:'image/png',body:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNgYGAAAAAEAAH2FzhVAAAAAElFTkSuQmCC','base64')});
    });
    await page.route(base+'/app/terminal-cancel/**',async route=>{
        const req=route.request();
        if (delayed && req.method()==='GET') {
            delayed=false;
            await new Promise(resolve=>{unblock=resolve;});
        }
        if (down) return route.abort();
        if (req.url().includes('/preferences/')) {
            details++;
            return route.fulfill({json:{...control,live:undefined}});
        }
        if (deny) return route.fulfill({status:404});
        if (req.url().endsWith(ticket) && !results++) return route.abort();
        if (holdFirst && req.url().endsWith(ticket)) {
            holdFirst=false;
            await new Promise(resolve=>{releaseFirst=resolve;});
        }
        if (req.method()==='GET') return route.fulfill({json:req.url().endsWith(ticket)?{state:'sent'}:control});
        const data=req.postDataJSON();
        assert.equal(data.live,live);
        if(data.action==='configure') {
            control.automatic=data.automatic;
            if (lose) {lose=false;return route.abort();}
            return route.fulfill({json:control});
        }
        assert.deepEqual(data,{live,action:'cancel'});
        commands++;
        if (req.url().endsWith(second.id)) {
            await page.evaluate(()=>active.point.archived_at=new Date().toISOString());
            return route.abort();
        }
        return route.fulfill({status:202,json:{ticket,state:'pending'}});
    });
    try {
        await page.goto(base+'/app/');
        await page.locator('#rows button').first().tap();
        await page.locator('#history .screenShot').waitFor();
        await page.evaluate(async()=>{for(let i=0;i<3;i++)await syncHistory(false,true);});
        assert.equal(count,1);
        assert.equal(await page.locator('#history .screenShot').count(),1);
        assert((await page.locator('.screenShot figcaption').textContent()).includes(t.autoPicture));
        await page.locator('#details').click();
        const access=page.locator('#allowScreens');
        await page.waitForFunction(()=>document.querySelector('#allowScreens').checked);
        const query=async (contact=id,image_id)=>{
            const before=answers.length;
            captureQuery={contact,request:key(),image_id};
            await page.evaluate(()=>document.dispatchEvent(new Event('sohub-screen-request')));
            for(let i=0;i<80 && answers.length===before;i++) await page.waitForTimeout(50);
            assert.equal(answers.length,before+1);
            return answers.at(-1);
        };
        const {items}=await query();
        assert.equal(items.length,1);
        assert.deepEqual(Object.keys(items[0]).sort(),['at','id']);
        assert.deepEqual(await query(second.id,items[0].id),{denied:true});
        assert.equal((await query(id,items[0].id)).subarray(1,4).toString(),'PNG');
        await access.uncheck();
        await page.waitForFunction(()=>!document.querySelector('#allowScreens').disabled);
        assert.equal(withdrawals,1);
        assert.deepEqual(await query(),{denied:true});
        assert.deepEqual(await query(id,items[0].id),{denied:true});
        assert.equal(count,1,'Reading a saved screen never captures a new one');
        await access.check();
        await page.waitForFunction(()=>!document.querySelector('#allowScreens').disabled);
        const otherTab=await context.newPage();
        try {
            await otherTab.goto(base+'/app/');
            await page.evaluate(()=>{
                const put=IDBObjectStore.prototype.put;
                IDBObjectStore.prototype.put=function(value,...args){
                    if(value.enabled===false){
                        IDBObjectStore.prototype.put=put;
                        this.transaction.abort();
                        return;
                    }
                    return put.call(this,value,...args);
                };
            });
            await access.uncheck();
            await page.waitForFunction(()=>!document.querySelector('#allowScreens').disabled);
            assert(!await page.evaluate(id=>pictures.access(id),id));
            assert(!await otherTab.evaluate(id=>pictures.access(id),id));
            await access.check();
            await page.waitForFunction(()=>!document.querySelector('#allowScreens').disabled);
            assert(await otherTab.evaluate(id=>pictures.access(id),id));
        } finally { await otherTab.close(); }
        await page.locator('#autoCancel').check();
        await page.waitForFunction(()=>!document.querySelector('#autoCancel').disabled);
        assert(control.automatic);
        assert(await page.locator('#terminalResume').isHidden(),'An old relay never offers return to live');
        assert(await page.locator('#autoCancel').isChecked());
        assert(!await page.locator('#autoCancel').evaluate(el=>el.indeterminate));
        await page.evaluate(()=>{const el=document.querySelector('#terminalCancel'); el.click(); el.click();});
        await page.evaluate(()=>document.querySelector('#sessionDetails').close());
        await page.locator('#details').click();
        await page.getByText(t.cancelSent,{exact:true}).waitFor();
        assert(details>=2 && results===2,'Opening Details does not issue a challenge. Retry only the lost read.');
        assert.equal(commands,1);
        deny=true;
        await page.locator('#terminalCancel').click();
        await page.getByText(t.cancelUnavailable,{exact:true}).waitFor();
        deny=false;
        down=true;
        await page.locator('#terminalCancel').click();
        await page.getByText(t.cancelFailed,{exact:true}).waitFor();
        down=false;
        await page.evaluate(()=>{window.dispatchEvent(new Event('online'));});
        assert.equal(commands,1);
        delayed=true;
        await page.locator('#terminalCancel').click();
        for (let i=0;i<40 && !unblock;i++) await page.waitForTimeout(25);
        assert(unblock);
        await context.setOffline(true);
        await page.waitForFunction(()=>!navigator.onLine);
        await context.setOffline(false);
        await page.waitForFunction(()=>navigator.onLine);
        unblock();
        await page.getByText(t.cancelFailed,{exact:true}).waitFor();
        assert.equal(commands,1,'Never replay a press across a network boundary');
        await page.evaluate(()=>document.querySelector('#sessionDetails').close());
        await page.locator('.screenShot .bubbleOptions').click();
        await page.locator('#itemMenu[open]').waitFor();
        await page.evaluate(()=>{
            const then=Date.now();Date.now=()=>then+610000;
            document.dispatchEvent(new Event('visibilitychange'));
        });
        await page.locator('.screenShot').waitFor({state:'detached'});
        await page.locator('#itemMenu[open]').waitFor({state:'detached'});
        assert.equal(await page.locator('#itemMenu button').count(),0);
        // A delayed result must not replace another chat's uncertain receipt.
        another=true;
        holdFirst=true;
        await page.locator('#details').click();
        await page.locator('#terminalCancel').click();
        for(let i=0;!releaseFirst && i<100;i++) await page.waitForTimeout(25);
        assert(releaseFirst);
        await page.evaluate(()=>document.querySelector('#sessionDetails').close());
        await page.locator('#back').click();
        await page.getByText(second.name,{exact:true}).first().click();
        await page.locator('#details').click();
        await page.locator('#terminalCancel').click();
        await page.getByText(t.cancelUnknown,{exact:true}).waitFor();
        releaseFirst();
        await page.waitForTimeout(200);
        await page.evaluate(()=>{delete active.point.archived_at;document.querySelector('#sessionDetails').close();});
        await page.locator('#details').click();
        await page.getByText(t.cancelUnknown,{exact:true}).waitFor();
        assert.equal(commands,3);
        assert.deepEqual(errors,[]);
        console.log('Single temporary capture, double press, sent status and no offline replay passed.');
    } finally {await page.close();}
};
