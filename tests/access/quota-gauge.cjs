// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const path = require('node:path');
const copy = require('../../web/locales/fr.json');
require('./connection-features.cjs');

module.exports = async function quotaGauge(context,base) {
    const page = await context.newPage(), errors = [];
    page.setDefaultTimeout(6000);
    page.on('pageerror',err=>errors.push(err.message));
    const at = Math.floor(Date.now()/1000), point = {
        id:crypto.randomUUID(), name:'Long project name with many parts · Claude',
        session_until:new Date(Date.now()+3600000).toISOString(),
        activity:{state:'idle',server:'STUDIO',client:'Claude',observed_at:new Date().toISOString()},
        capabilities:['sync.session.v1','text.receive.v1']
    };
    const initial = {provider:'claude',account:'studio',minutes:300,observed:at,remaining:50,renews:at+7200,known:true};
    const weekly = {...initial,minutes:10080,remaining:100,renews:at+90000};
    let rows = [initial,weekly,{...initial,provider:'codex',remaining:3}];
    const gauge = page.locator('#quotaGauge'), details = page.locator('#sessionQuota');
    const features = page.locator('#connectionFeatures');
    await page.route(base+'/app/quota',route=>route.fulfill(rows===null ? {status:403} : {json:{readings:rows}}));
    await page.route(base+'/app/dialogues',route=>{
        assert.equal(route.request().method(),'GET');
        return route.fulfill({json:{items:[],messages:[]}});
    });
    await page.route(base+'/app/v1/**',route=>{
        const url = route.request().url();
        const result = url.includes('contacts.list') ? {items:[point]} : {items:[],activity:point.activity,session_until:point.session_until};
        return route.fulfill({json:{result}});
    });
    const read = async values=>{
        rows=values;
        const seen=page.waitForResponse(r=>r.url().endsWith('/app/quota'));
        await page.evaluate(()=>document.dispatchEvent(new Event('resume')));
        await seen;
    };
    const expect = async (label,level)=>{
        await page.waitForFunction(([text,level])=>{
            const ring=document.querySelector('#quotaGauge');
            return !ring.hidden && ring.textContent===text && ring.dataset.level===level;
        },[label,level]);
        assert.equal(await page.locator('#sessionChevron').isVisible(),false);
        assert.equal(await page.evaluate(()=>{
            const ring=document.querySelector('#quotaGauge'), rect=ring.getBoundingClientRect();
            const parent=ring.closest('button');
            return Math.round(rect.width)===28 && rect.right<=parent.getBoundingClientRect().right+1
                && document.elementFromPoint(rect.x+14,rect.y+14)?.closest('button')===parent
                && document.documentElement.scrollWidth<=innerWidth;
        }),true);
    };
    try {
        await page.goto(base+'/app/');
        await page.locator('#rows .row').first().tap();
        await expect('50','normal');
        const height=()=>page.locator('#conversation .heading').evaluate(el=>el.offsetHeight);
        const before=await height();
        await page.waitForFunction(()=>document.querySelector('#recipient span'));
        assert(await page.locator('#recipient').evaluate(el=>{
            const range=document.createRange();
            range.selectNodeContents(el.lastChild);
            return el.lastChild.textContent.trim()==='Claude' && range.getBoundingClientRect().right<=el.getBoundingClientRect().right+1;
        }));
        await gauge.tap();
        await details.waitFor();
        assert(await features.isVisible());
        assert.equal(await features.locator('button, input, select').count(),0);
        assert.equal(await features.locator('#featureTerminal').innerText(),copy.featureUnavailable);
        assert.equal(await features.locator('#featureImages').innerText(),copy.featureNotOffered);
        assert.equal(await features.locator('#featurePeers').innerText(),copy.featureNotOffered);
        const text=await details.innerText();
        for(const label of ['5 heures','7 jours','50','100','Relevé','Se renouvelle']) assert(text.includes(label),text);
        assert(!text.includes('Codex'));
        if(process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:path.join(process.env.SOHUB_TEST_SHOTS,'shared-quota.png')});
        await page.keyboard.press('Escape');
        await page.locator('#sessionDetails').waitFor({state:'hidden'});
        for(const value of [0,0.5,1,5,10,20,50,99,100]){
            await read([{...initial,remaining:value},weekly]);
            await expect(value===0?'×':value===0.5?'<1':String(value),value<=5?'low':value<=20?'short':'normal');
            assert.equal(await height(),before);
            assert.equal(await gauge.locator('b').evaluate(el=>getComputedStyle(el).fontSize),
                value===0?'18px':value===100?'10px':'12px');
            assert.equal(await gauge.locator('circle').last().getAttribute('stroke-dasharray'),value+' 100');
            if (value===0) {
                assert.equal(await gauge.locator('b').evaluate(el=>getComputedStyle(el).color),'rgb(183, 33, 82)');
                assert.match(await gauge.getAttribute('aria-label'),/0\s*%/);
                await gauge.tap();
                assert.match(await details.locator('.quotaRow').first().innerText(),/0\s*%/);
                await page.keyboard.press('Escape');
                await page.locator('#sessionDetails').waitFor({state:'hidden'});
            }
        }
        if(process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:path.join(process.env.SOHUB_TEST_SHOTS,'full-quota.png')});
        await read([initial,{...weekly,remaining:14}]);
        await expect('14','short');
        for(const values of [[{...initial,remaining:0},{...weekly,observed:at-1600}],[{...initial,remaining:0,renews:at-1}],
            [{...initial,known:false}],[{...initial,account:'another'}],[initial,{...weekly,account:'Studio'}],[initial,{...weekly,account:'other'}],[]]){
            await read(values);
            await expect('–','unknown');
        }
        await read([{...initial,remaining:0,observed:at-1600}]);
        await gauge.tap();
        await details.locator('.quotaOld').first().waitFor();
        assert((await details.innerText()).includes(copy.quotaUnknown));
        assert(!(await details.innerText()).includes(copy.quotaExhausted.split('·')[0]));
        await page.keyboard.press('Escape');
        await page.locator('#sessionDetails').waitFor({state:'hidden'});
        await read([initial,{...weekly,provider:'codex',remaining:1}]);
        await expect('50','normal');
        // A shared account and a workstation can have the same provider and host label.
        // Only the actual capabilities on this contact belong to the open sheet.
        const change = async (remote,capabilities) => {
            point.activity.workstation = remote;
            point.activity.observed_at = new Date().toISOString();
            point.capabilities = capabilities;
            await page.evaluate(async ({activity})=>{
                active.point.activity = activity;
                active.nextProbe = 0;
                await refreshCapabilities(active);
                showActivity();
            },point);
        };
        const basic = point.capabilities;
        const extras = [...basic,'send.device.v1','image.receive.v1','terminal.capture.v1'];
        await page.waitForFunction(()=>active?.authorized);
        await change(false,extras);
        await gauge.tap();
        assert.equal(await features.locator('#featureTerminal').innerText(),copy.featureAvailable);
        assert.equal(await features.locator('#featureImages').innerText(),copy.featureSupported);
        assert.equal(await features.locator('#featurePeers').innerText(),copy.featureByPermission);
        await change(false,basic);
        assert.equal(await features.locator('#featureTerminal').innerText(),copy.featureUnavailable);
        assert.equal(await features.locator('#featureImages').innerText(),copy.featureNotOffered);
        assert.equal(await page.locator('#terminalCapture').isVisible(),false);
        const cancel = page.locator('#terminalCancel');
        assert(await cancel.isVisible(),'Cancel does not depend on capturing capability');
        await change(true,extras);
        assert.equal(await cancel.isVisible(),false);
        assert.equal(await page.locator('#terminalCapture').isVisible(),false);
        await change(false,basic);
        assert(await cancel.isVisible());
        await change(true,extras);
        assert.equal(await features.locator('#featureTerminal').innerText(),copy.featureUnsupported);
        assert.equal(await features.locator('#featureImages').innerText(),copy.featureSupported);
        assert.equal(await details.locator('.quotaList').innerText(),copy.quotaChannel);
        assert.equal(await gauge.locator('b').textContent(),'–');
        assert(await features.evaluate(node=>node.closest('dialog').scrollWidth<=node.closest('dialog').clientWidth));
        await page.keyboard.press('Escape');
        await page.locator('#sessionDetails').waitFor({state:'hidden'});
        await read([{...initial,remaining:0,threshold:1}]);
        await page.evaluate(()=>navigator.locks.request('sohub.quota.v1/'+document.body.dataset.scope,()=>{}));
        assert.equal(await details.locator('.quotaRow').count(),0);
        assert.equal(await page.locator('#quotaNotice').count(),0);
        await read([initial,{...weekly,provider:'codex',remaining:1}]);
        await change(false,basic);
        await expect('50','normal');
        // Keep history reads on resume consistent with the new activity identity.
        // The first redraw must work without a new quota response.
        point.activity.client='Codex';
        await page.evaluate(()=>{active.point.activity.client='Codex';showActivity();});
        await expect('1','low');
        point.activity.server='Remote';
        await page.evaluate(()=>{active.point.activity.server='Remote';showActivity();});
        await expect('–','unknown');
        await read([{...weekly,provider:'codex',account:'remote',remaining:29}]);
        await expect('29','normal');
        await read(null);
        await expect('–','unknown');
        assert.equal(await details.locator('.quotaRow').count(),0);
        delete point.activity;
        await page.evaluate(()=>{delete active.point.activity;showActivity();});
        assert(await gauge.isHidden());
        assert(await page.locator('#sessionChevron').isVisible());
        assert.equal(await height(),before);
        assert.deepEqual(errors,[]);
        console.log('Quota at 320px, full and fractional labels, limiting period, stale and ambiguous readings, changed provider and human conversation passed');
    } finally { await page.close(); }
};
