// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function continuity(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    const errors = [], sent = [];
    page.on('pageerror',err=>{errors.push(err.message);console.error(err.message)});
    const first = {id:crypto.randomUUID(),name:'Paired agent',capabilities:['text.receive.v1']};
    const second = {...first,id:crypto.randomUUID(),name:'Other agent'};
    const rows = Array.from({length:24},(_,index)=>({id:crypto.randomUUID(),contact_point_id:first.id,
        direction:'incoming',deliveries:[{state:'received'}],content:{text:'Answer '+index+' · '+'Details '.repeat(8)}}));
    rows[23].in_reply_to=rows[0].id;
    rows[23].content.text='| Lot | Time |\r\n|:-|-:|\r\n| A | 15 |';
    let pages=0, deny=false, updates=0, updating=false;
    await page.route(base+'/app/',route=>{
        if (!updating || !route.request().headers()['x-sohub-check']) return route.continue();
        updates++;
        return route.fulfill({status:204,headers:{'X-SoHub-Version':'next-fixture-release'}});
    });
    await page.route(base+'/app/v1/**',r=>{
        const url=new URL(r.request().url());
        let result={items:[]};
        if (url.pathname.endsWith('contacts.list.v1')) result.items=[first,second];
        if (url.pathname.endsWith('messages.list.v1')) {
            if (deny) return r.fulfill({status:403});
            if (url.searchParams.get('contact_point_id')===first.id) {
                if (url.searchParams.has('cursor')) { pages++;result.items=rows.slice(0,4).reverse(); }
                else result={items:rows.slice(4).reverse(),next_cursor:'page'};
            }
        }
        if (r.request().method()==='POST') sent.push(r.request().postDataJSON());
        return r.fulfill({json:{result}});
    });
    try {
        await page.goto(base+'/app/');
        await page.getByText(first.name,{exact:true}).click();
        await page.waitForFunction(()=>active?.initialized && active.authorized);
        await page.locator('#history table').waitFor();
        assert(await page.locator('#draft').evaluate(n=>n!==document.activeElement));
        await page.locator('#history button.jump').tap();
        await page.locator('#history article.highlight').waitFor();
        assert.equal(pages,1);
        await page.evaluate(()=>new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(()=>done()))));
        assert(await page.locator('#history article.highlight').evaluate(node=>{
            const log=node.parentNode.getBoundingClientRect(), box=node.getBoundingClientRect();
            return box.top>=log.top-1 && box.bottom<=log.bottom+1;
        }));
        const text='Draft · line one\nline two';
        await page.locator('#draft').fill('Earlier');
        await page.locator('#draft').fill(text);
        await page.waitForFunction(text=>active.savedDraft===text,text);
        assert(!await page.evaluate(()=>JSON.stringify(localStorage).includes('line one')));
        const anchor = page.locator('#history article').nth(8);
        await anchor.evaluate(row=>row.scrollIntoView({block:'start'}));
        await page.waitForTimeout(100);
        const offset = () => anchor.evaluate(row=>row.getBoundingClientRect().top-row.parentNode.getBoundingClientRect().top);
        const original = await offset();
        assert(Math.abs(original)<2);
        await page.goBack();
        await page.locator('#directory').waitFor();
        assert.equal(page.url(),base+'/app/');
        await page.getByText(second.name,{exact:true}).click();
        await page.waitForFunction(()=>active?.initialized);
        assert.equal(await page.locator('#draft').inputValue(),'');
        await page.locator('#back').click();
        await page.getByText(first.name,{exact:true}).click();
        await page.waitForFunction(()=>active?.initialized);
        await page.waitForTimeout(100);
        assert(Math.abs(await offset()-original)<2,'Switching between conversations lost the reading anchor');
        await page.reload();
        await page.waitForFunction(()=>active?.initialized);
        assert.equal(await page.locator('#draft').inputValue(),text);
        updating=true;
        await page.locator('#draft').focus();
        await page.evaluate(()=>window.dispatchEvent(new Event('focus')));
        await page.waitForTimeout(200);
        assert(updates>0);
        assert(await page.locator('#draft').evaluate(node=>node===document.activeElement));
        const reloaded=page.waitForEvent('load');
        await page.locator('#draft').blur();
        await page.evaluate(()=>window.dispatchEvent(new Event('focus')));
        await reloaded;
        updating=false;
        await page.waitForFunction(()=>active?.initialized);
        assert.equal(await page.locator('#draft').inputValue(),text);
        assert.deepEqual(sent,[]);
        deny=true;
        await page.reload();
        await page.locator('.end').waitFor();
        assert(!await page.evaluate(()=>Object.keys(localStorage).some(name=>name.startsWith('sohub.draft.v1/'))));
        // Closing the page after denial repeats the cleanup on a page whose content is gone.
        await page.evaluate(()=>document.dispatchEvent(new Event('sohub-suspending')));
        assert.deepEqual(errors,[]);
        console.log('Mobile Back, older quotation, compact Markdown, sealed draft, safe update and denial passed.');
    } finally { await page.close(); }
};
