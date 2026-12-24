// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function parallel(context, base) {
    const page = await context.newPage();
    page.setDefaultTimeout(7500);
    const errors = [], sent = [], accepted = new Map();
    page.on('pageerror', e=>errors.push(e.message));
    const id = () => crypto.randomUUID();
    const until = new Date(Date.now()+3600000).toISOString();
    const make = () => ({id:id(),name:'Studio · Codex',renewal:true,until});
    const left = make(), right = make();
    const alpha = id(), beta = id();
    let unlock;
    const gate = new Promise(resolve=>{unlock=resolve;});
    const visible = new Set([left,right]);
    await page.route(base+'/app/v1/**',r=>{
        const url = new URL(r.request().url());
        const items = url.pathname.endsWith('contacts.list.v1')
            ? [alpha,beta].map(key=>({id:key,name:left.name,session_until:until,capabilities:['text.receive.v1']})) : [];
        return r.fulfill({json:{result:{items,session_until:until}}});
    });
    await page.route(base+'/app/connect',async r=>{
        const req = r.request();
        if (req.method()==='POST') {
            const key = req.postData();
            sent.push(key);
            if (key === left.id) {
                await gate;
                visible.delete(left);
                accepted.set(key,alpha);
                return r.abort();
            }
            visible.delete(right);
            accepted.set(key,beta);
            return r.fulfill({status:204});
        }
        const contact = accepted.get(req.headers()['x-sohub-offer']);
        return r.fulfill({json:{offers:[...visible],connection:contact?'linked':null,contact}});
    });
    try {
        await page.goto(base+'/app/');
        await page.evaluate(()=>window.dispatchEvent(new Event('online')));
        const group = page.locator('#connection');
        const a = group.locator('button[value="'+left.id+'"]');
        const b = group.locator('button[value="'+right.id+'"]');
        await b.waitFor();
        const refs = await group.locator('.reference').allTextContents();
        assert.equal(new Set(refs).size,2);
        assert(refs.every(x=>x.trim()));
        assert(await group.evaluate(node=>node.scrollWidth<=node.clientWidth && document.documentElement.scrollWidth<=innerWidth));
        await a.tap();
        assert(await a.isDisabled() && await b.isEnabled());
        if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/parallel.png'});
        await b.tap();
        await page.waitForFunction(key=>active?.point.id===key,beta);
        unlock();
        await page.waitForFunction(()=>!sessionStorage.getItem('sohub-receipts-'+scope));
        assert.equal(await page.evaluate(()=>active.point.id),beta);
        assert.deepEqual(sent,[left.id,right.id]);
        await page.locator('#back').click();
        await group.waitFor({state:'detached'});
        assert.deepEqual(errors,[]);
        console.log('Concurrent same-name renewals, reversed replies, lost response and latest selected chat passed.');
    } finally { unlock(); await page.close(); }
};
