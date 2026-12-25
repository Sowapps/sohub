// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function parallel(context, base) {
    await pair(context,base,true);
    await pair(context,base,false);
    await administration(context,base);
};

async function pair(context,base,reverse) {
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    const errors = [], sent = [], accepted = new Map();
    page.on('pageerror', e=>errors.push(e.message));
    const id = () => crypto.randomUUID();
    const until = new Date(Date.now()+3600000).toISOString();
    const make = () => ({id:id(),name:'Studio · Codex',renewal:true,until});
    const left = make(), right = make();
    // Time-ordered IDs can share their prefix, and random suffixes can collide too.
    right.id = left.id.slice(0,-7)+(left.id.at(-7)==='a'?'b':'a')+left.id.slice(-6);
    const alpha = id(), beta = id();
    const checked = new Set();
    let unlock, delayedReads=0;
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
            const key = req.postData().split(' ')[0];
            sent.push(key);
            if (key === left.id) {
                if (reverse) await gate;
                visible.delete(left);
                return r.abort();
            }
            if (!reverse) await gate;
            visible.delete(right);
            accepted.set(key,beta);
            return r.fulfill({status:204});
        }
        const offer = req.headers()['x-sohub-offer'];
        if (offer===left.id && !visible.has(left) && ++delayedReads>1) accepted.set(left.id,alpha);
        const contact = accepted.get(offer);
        if (contact) checked.add(contact);
        return r.fulfill({json:{offers:[...visible],connection:contact?'linked':null,contact}});
    });
    try {
        await page.goto(base+'/app/');
        await page.evaluate(()=>window.dispatchEvent(new Event('online')));
        const group = page.locator('#connection');
        const a = group.locator('button[value="'+left.id+'"]');
        const b = group.locator('button[value="'+right.id+'"]');
        await b.waitFor();
        await page.locator('#rows .peerReference').first().waitFor();
        const labels = await page.locator('#rows .peerReference').allTextContents();
        assert.equal(new Set(labels).size,2);
        const refs = await group.locator('.reference').allTextContents();
        assert.equal(new Set(refs).size,2);
        assert(refs.every(x=>x.trim()));
        assert(await group.evaluate(node=>node.scrollWidth<=node.clientWidth && document.documentElement.scrollWidth<=innerWidth));
        await a.tap();
        assert(await a.isDisabled() && await b.isEnabled());
        if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/parallel.png'});
        await page.evaluate(()=>{
            window.opened=[];
            document.addEventListener('sohub-contact',()=>window.opened.push(active?.point.id));
        });
        await b.tap();
        if (reverse) await page.waitForFunction(key=>active?.point.id===key,beta);
        else await page.waitForFunction(key=>!(sessionStorage.getItem('sohub-receipts-'+scope)||'').includes(key),left.id);
        unlock();
        await page.waitForFunction(key=>active?.point.id===key,beta);
        await page.waitForFunction(()=>!sessionStorage.getItem('sohub-receipts-'+scope));
        assert.equal(await page.evaluate(()=>active.point.id),beta);
        assert.deepEqual(checked,new Set([alpha,beta]));
        assert(await page.locator('#connectionOutcome').isHidden());
        assert(!(await page.evaluate(()=>window.opened)).includes(alpha));
        assert.deepEqual(sent,[left.id,right.id]);
        await page.locator('#back').click();
        await group.waitFor({state:'detached'});
        assert.deepEqual(errors,[]);
        console.log('Concurrent same-name renewals, reversed replies, lost response and latest selected chat passed.');
    } finally { unlock(); await page.close(); }
};

async function administration(context, base) {
    const page=await context.newPage();
    page.setDefaultTimeout(20000);
    const make = name=>({id:crypto.randomUUID(),name,until:new Date(Date.now()+3600000).toISOString()});
    const a=make('First'),b=make('Second');
    let unlock;
    const gate=new Promise(resolve=>{unlock=resolve;});
    await page.route(base+'/app/connect',async r=>{
        if (r.request().method()==='GET') return r.fulfill({json:{offers:[a,b]}});
        if (r.request().postData()===b.id+' default') return r.fulfill({status:204});
        await gate;
        return r.fulfill({status:429,headers:{'Retry-After':'1'}});
    });
    try {
        await page.goto(base+'/app/access');
        await page.evaluate(()=>window.dispatchEvent(new Event('online')));
        const button = item=>page.locator('#connection button[value="'+item.id+'"]');
        await button(a).tap();
        await button(b).tap();
        await button(b).waitFor({state:'detached'});
        unlock();
        await page.waitForURL(base+'/app/');
        console.log('Management followed the accepted offer after the competing request was throttled.');
    } finally { unlock(); await page.close(); }
}
