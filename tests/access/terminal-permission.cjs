// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert=require('node:assert/strict');
const t=require('../../web/locales/fr.json');

module.exports=async(context,base)=>{
    const page=await context.newPage(), errors=[], writes=[];
    page.setDefaultTimeout(7500);
    page.on('pageerror',error=>errors.push(error.message));
    const id=crypto.randomUUID();
    const point={id,name:'Sample session',session_until:new Date(Date.now()+3600000).toISOString(),
        capabilities:['sync.session.v1','text.receive.v1','terminal.capture.v1']};
    const sample=()=>({client:'Codex',state:'permission',observed_at:new Date().toISOString()});
    const offer=()=>({id:crypto.randomUUID(),text:'Would you like to run this command?\n\n$ git status -- '+ 'z'.repeat(100)+' <b>literal</b>',
        choices:[{id:2,label:'Allow once'},{id:4,label:'Allow this session'},
            {id:6,label:'Always allow git status -- '+'x'.repeat(160)},{id:7,label:'Deny'}]});
    let prompt=offer(), outcome='answered', ticket, pending, readOverride, companion, observation;
    await page.route(base+'/app/v1/**',async route=>{
        const url=route.request().url();
        let result={items:[]};
        if (url.includes('contacts.list') && !url.includes('filed=true')) result={items:[{...point,activity:sample()}]};
        if (url.includes('messages.list')) result={items:[],session_until:point.session_until,activity:sample()};
        if (companion && url.includes('category=interactions')) result.items=[companion];
        if (url.includes('sessions.preferences')) result={id,mode:'explicit',detail:'dialogue',catch_up:5,revision:1};
        return route.fulfill({json:{result}});
    });
    await page.route(base+'/app/terminal-permission/**',async route=>{
        const req=route.request();
        assert(req.headers()['x-sohub-view']);
        if (req.url().includes('/result/')) {
            assert.equal(req.method(),'GET');
            assert.equal(req.url(),base+'/app/terminal-permission/result/'+ticket);
            const state=pending ? 'pending' : outcome;
            pending=false;
            return route.fulfill({json:{state,observation}});
        }
        assert.equal(req.url(),base+'/app/terminal-permission/'+id);
        if (req.method()==='GET') {
            if (readOverride) return readOverride(route);
            return route.fulfill({json:{prompt}});
        }
        assert.equal(req.method(),'POST');
        writes.push(req.postDataJSON());
        if (outcome==='replaced') return route.fulfill({status:404});
        if (outcome==='lost') return route.abort();
        ticket=crypto.randomUUID();
        pending=outcome==='answered';
        return route.fulfill({status:202,json:{ticket,state:'pending'}});
    });
    const panel=page.locator('#threadDrawer'), card=panel.locator('.drawerPermission');
    const choices=card.getByRole('radio'), send=card.getByRole('button',{name:t.permissionSubmit});
    const close=async()=>{await panel.evaluate(node=>node.close()); await panel.waitFor({state:'hidden'});};
    const open=async()=>{
        await page.evaluate(activity=>{active.point.activity=activity;showActivity();},sample());
        await page.evaluate(()=>renderChat());
        await page.locator('#history > #operationStatus').tap();
    };
    const inspect=async()=>{
        await send.waitFor();
        assert.equal(await card.locator('pre').textContent(),prompt.text);
        assert.equal(await card.locator('pre *').count(),0);
        assert.deepEqual(await card.locator('label').allTextContents(),prompt.choices.map(item=>item.label));
        assert.equal(await choices.count(),prompt.choices.length);
        assert.equal(await card.locator(':checked').count(),0);
        assert(await send.isDisabled());
        assert(await card.evaluate(node=>node.scrollWidth<=node.clientWidth &&
            [...node.querySelectorAll('label')].every(label=>label.getBoundingClientRect().height>=44)));
    };
    try {
        await page.goto(base+'/app/',{timeout:15000});
        const view=await page.evaluate(()=>scope);
        await page.goto(base+'/app/#'+new URLSearchParams({view,contact:id,permission:'1'}));
        await inspect();
        await close();
        await page.locator('#details').tap();
        await page.locator('#reviewRequest').tap();
        await inspect();
        await choices.first().tap();
        await close();
        assert.equal(writes.length,0,'Review and selection are read only');

        prompt=null;
        await open();
        await panel.locator('.drawerTerminal').waitFor();
        prompt=offer();
        await inspect();
        assert(await panel.locator('.drawerTerminal').isHidden());
        await choices.first().tap();
        const hidden=value=>page.evaluate(value=>{
            Object.defineProperty(document,'hidden',{configurable:true,value});
            document.dispatchEvent(new Event('visibilitychange'));
        },value);
        await hidden(true);
        assert(await choices.first().isDisabled());
        await hidden(false);
        await card.getByText(t.permissionVerified).waitFor();
        assert(await choices.first().isChecked() && await send.isEnabled());
        readOverride=route=>route.fulfill({status:503});
        await send.tap();
        await card.getByText(t.permissionReconnect).waitFor();
        assert(await send.isDisabled());
        readOverride=null;
        await card.getByText(t.permissionVerified).waitFor();
        assert.equal(writes.length,0,'Recovery cannot replay the interrupted tap');
        assert(await send.isEnabled());

        // A preflight returning after an entire hide/show cycle cannot send.
        const paused=Promise.withResolvers(), checking=Promise.withResolvers();
        readOverride=async route=>{
            checking.resolve();
            await paused.promise;
            await route.fulfill({json:{prompt}});
        };
        await send.tap();
        await checking.promise;
        await hidden(true);
        readOverride=null;
        await hidden(false);
        await card.getByText(t.permissionVerified).waitFor();
        paused.resolve();
        await page.evaluate(()=>{delete document.hidden;});
        prompt=offer();
        await send.tap();
        await card.getByText(t.permissionReplaced).waitFor();
        await inspect();
        assert.equal(writes.length,0,'A replacement cannot use the old selection');
        await choices.first().tap();
        prompt={...prompt,text:'Different command under the same ID'};
        await send.tap();
        await card.getByText(t.permissionChanged).waitFor();
        assert(await send.isDisabled());
        assert.equal(writes.length,0,'Changed content under the same ID is never safe');
        await close();

        prompt=offer();
        await open();
        await inspect();
        await choices.first().tap();
        for (const code of [403,404]) {
            readOverride=route=>route.fulfill({status:code});
            await send.tap();
            await panel.locator('.drawerTerminal').waitFor();
            assert.equal(await card.locator('input').count(),0,'Revoked access discards every option');
            assert.equal(await card.locator('pre').textContent(),'');
            readOverride=null;
            await close();
            if (code===403) {
                prompt=offer();
                await open();
                await inspect();
                await choices.first().tap();
            }
        }
        assert.equal(writes.length,0);

        prompt=null;
        readOverride=route=>route.fulfill({status:503});
        await open();
        await card.getByText(t.permissionReconnect).waitFor();
        readOverride=null;
        await panel.locator('.drawerTerminal').waitFor();
        prompt=offer();
        await inspect();
        await close();

        companion={id:crypto.randomUUID(),contact_point_id:id,direction:'incoming',
            created_at:new Date().toISOString(),content:{text:'Another question',form:[
                {id:'one',kind:'text',required:true,label:'Another question'}]},deliveries:[{state:'received'}]};
        await open();
        await inspect();
        await choices.first().tap();
        const reading=Promise.withResolvers(), delayed=Promise.withResolvers();
        readOverride=async route=>{
            reading.resolve();
            await delayed.promise;
            await route.fulfill({json:{prompt}});
        };
        await send.tap();
        await reading.promise;
        await panel.locator('.drawerMessage').first().tap();
        readOverride=null;
        delayed.resolve();
        await panel.locator('.drawerBack').tap();
        await card.getByText(t.permissionVerified).waitFor();
        assert.equal(writes.length,0,'Opening another question cancels an outstanding decision check');
        companion=null;
        await close();

        for (const [result,index,label] of [['answered',3,t.permissionSent],['failed',1,t.permissionFailed],
            ['unknown',0,t.permissionUncertain],['replaced',2,t.permissionChanged],['lost',3,t.permissionUncertain]]) {
            prompt=offer();
            outcome=result;
            const before=writes.length;
            await open();
            await inspect();
            await choices.nth(index).tap();
            assert.equal(writes.length,before);
            await send.evaluate(button=>{button.click();button.click();});
            await card.getByText(label).waitFor();
            assert.equal(writes.length,before+1);
            assert.deepEqual(writes.at(-1),{prompt:prompt.id,choice:prompt.choices[index].id});
            assert(await send.isDisabled());
            assert(await choices.first().isDisabled());
            await close();
        }
        await open();
        await card.getByText(t.permissionUncertain).waitFor();
        assert(await send.isDisabled(),'An uncertain effect cannot be replayed');
        await close();

        for (const invalid of [null,{...offer(),choices:[]},{...offer(),choices:[{id:1,label:'Yes'},{id:1,label:'No'}]}]) {
            prompt=invalid;
            await open();
            await panel.getByText(t.terminalOnly).filter({visible:true}).waitFor();
            assert.equal(await choices.count(),0);
            assert.equal(await send.count(),0);
            await close();
        }
        assert.equal(writes.length,5);
        for (const [evidence,label] of [['successor',t.permissionSuccessor],['different',t.permissionDifferent],
            ['identical',t.permissionIdentical],[undefined,t.permissionUncertain]]) {
            observation=evidence;
            outcome='unknown';
            prompt=offer();
            await open();
            await inspect();
            const before=writes.length;
            await choices.nth(2).tap();
            await send.evaluate(button=>{button.click();button.click();});
            await card.getByText(label).waitFor();
            const old=prompt;
            prompt=null;
            await choices.first().waitFor({state:'hidden'});
            await card.getByText(label).waitFor();
            prompt={...old,id:crypto.randomUUID()};
            if (evidence==='different') prompt.text='A different request';
            await card.getByText(t.permissionReplaced).waitFor();
            await inspect();
            await card.getByText(label).waitFor();
            if (evidence==='identical') {
                await card.getByRole('button',{name:t.terminalCapture}).tap();
                await page.locator('#terminalViewer').waitFor();
                await page.locator('#terminalClose').tap();
                await card.getByText(t.permissionVerified).waitFor();
                await inspect();
            }
            assert.equal(writes.length,before+1,'The next decision requires another explicit choice');
            if (evidence==='identical') {
                await choices.first().tap();
                prompt={...prompt,id:crypto.randomUUID()};
                await send.tap();
                await card.getByText(t.permissionReplaced).waitFor();
                await inspect();
                await card.getByText(label).waitFor();
                assert.equal(writes.length,before+1,'A second refresh cannot erase uncertainty or submit a stale decision');
                observation=undefined;
                outcome='answered';
                await choices.last().tap();
                await send.tap();
                await card.getByText(t.permissionSent).waitFor();
                assert.equal(writes.length,before+2);
                assert.deepEqual(writes.at(-1),{prompt:prompt.id,choice:7});
            }
            await close();
        }
        assert.deepEqual(errors,[]);
    } finally {await page.close();}
};
