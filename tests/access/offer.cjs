// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function offer(context,base) {
    const page=await context.newPage();
    page.setDefaultTimeout(20000);
    const errors=[];
    page.on('pageerror',err=>errors.push(err.message));
    const until=new Date(Date.now()+3600000).toISOString();
    const point={id:crypto.randomUUID(),name:'Filed desk',capabilities:['text.receive.v1','sync.session.v1'],session_until:until};
    const other={...point,id:crypto.randomUUID(),name:'Filed earlier',filed:true};
    let pending={id:crypto.randomUUID(),name:point.name,renewal:true,until}, approved=false, items=[];
    await page.route(base+'/app/v1/**',r=>{
        const url=new URL(r.request().url()), filed=url.searchParams.get('filed');
        if (url.pathname.includes('contacts.list')) {
            const restored=approved ? [point] : [];
            return r.fulfill({json:{result:{items:filed==='true' ? [other] : filed==='false' ? restored : [...restored,other]}}});
        }
        return r.fulfill({json:{result:url.pathname.includes('messages.list')
            ? {items,session_until:until} : {items:[]}}});
    });
    await page.route(base+'/app/connect**',async r=>{
        if (r.request().method()==='POST') {
            approved=true;
            pending=null;
            return r.fulfill({status:204});
        }
        const checking=r.request().headers()['x-sohub-offer'];
        return r.fulfill({json:{offer:pending,connection:approved && checking ? 'linked' : null,contact:point.id}});
    });
    try {
        await page.goto(base+'/app/');
        const copy=await page.evaluate(()=>JSON.parse(document.body.dataset.copy));
        const filedList=page.locator('#sessionFilter button[value="true"]');
        await filedList.click();
        await page.locator('#rows button').filter({hasText:other.name}).waitFor();
        await page.evaluate(()=>window.dispatchEvent(new Event('online')));
        // Only the person's own selection of the offer opens the session.
        await page.locator('#connection button').waitFor();
        assert(await page.locator('#conversation').isHidden());
        await page.locator('#connection button').click();
        await page.locator('#conversation').waitFor();
        assert.equal(await page.locator('#recipient').textContent(),point.name);
        assert.equal(await filedList.getAttribute('aria-pressed'),'false');
        await page.locator('#emptySession').getByText(copy.sessionEmpty).waitFor();
        items=[{id:crypto.randomUUID(),contact_point_id:point.id,direction:'incoming',created_at:new Date().toISOString(),
            content:{text:'Recent result'},deliveries:[{state:'received'}]}];
        await page.evaluate(()=>syncHistory());
        await page.locator('#history').getByText('Recent result').waitFor();
        assert(await page.locator('#emptySession').isHidden());
        assert.deepEqual(errors,[]);
        console.log('Explicit offer selection, return to Messages and empty linked session passed.');
    } finally { await page.close(); }
};
