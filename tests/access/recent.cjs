// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function recent(context,base) {
    await openLatest(context,base,true);
    await openLatest(context,base,false);
};

async function openLatest(context,base,cut) {
    const page = await context.newPage();
    page.setDefaultTimeout(9000);
    const errors = [], reads = [], sends = [];
    page.on('pageerror',err=>errors.push(err.message));
    const point = {name:'Latest',id:crypto.randomUUID(),capabilities:['text.receive.v1']};
    const messages = Array.from({length:500},(_,i)=>({id:crypto.randomUUID(),contact_point_id:point.id,
        direction:'incoming',created_at:new Date().toISOString(),content:{text:'Update '+i},deliveries:[{state:'received'}]}));
    point.preview = {id:messages[0].id,text:'Update 0',direction:'incoming'};
    messages[0].content.text = point.preview.text = '**Update 0** [link](https://example.test/)';
    if (cut) point.preview.text = '**'+'x'.repeat(118);
    let first, more;
    const opening = new Promise(resolve=>{first=resolve}), supplement = new Promise(resolve=>{more=resolve});
    await page.route(base+'/app/v1/**',async route=>{
        const url=new URL(route.request().url()), query=url.searchParams;
        let result={items:[]};
        if (url.pathname.endsWith('contacts.list.v1')) result.items=[point];
        if (url.pathname.endsWith('messages.list.v1')) {
            if (query.get('category')==='interactions') return route.fulfill({json:{result}});
            const from=Number(query.get('cursor')), size=Number(query.get('limit'));
            reads.push([from,size]);
            result={items:messages.slice(from,from+size),next_cursor:String(from+size),history_scope:'current'};
            if (reads.length===1) await opening;
            if (from===1) await supplement;
        }
        if (url.pathname.endsWith('messages.send.v1')) {
            const {request_id,input}=route.request().postDataJSON();
            sends.push(input.content.text);
            const reply={...messages[0],id:crypto.randomUUID(),content:input.content,direction:'outgoing',original_request_id:request_id};
            messages.unshift(reply);
            return route.fulfill({json:{request_id,result:reply}});
        }
        return route.fulfill({json:{result}});
    });
    try {
        await page.goto(base+'/app/');
        await page.getByText('Latest',{exact:true}).click();
        if (cut) {
            await page.locator('#recentInbox > p').waitFor();
            assert.equal(await page.locator('#recentInbox article').count(),0);
            first();
            await page.locator('#history strong').first().waitFor();
            return;
        }
        await page.locator('#recentInbox article').waitFor();
        assert.equal(await page.locator('#recentInbox strong').count(),1);
        assert.equal(await page.evaluate(()=>messageView.passive('GO · **Export**',true).textContent),'GO · **Export**');
        assert.equal(await page.locator('#recentInbox a,#recentInbox button').count(),0);
        assert(!(await page.locator('#recentInbox').textContent()).includes('**'));
        await page.locator('#draft:not([readonly])').fill('During slow read');
        assert(await page.locator('.primary').isDisabled());
        first();
        await page.locator('#history').getByText('Update 0',{exact:true}).waitFor();
        await page.waitForFunction(()=>active.initialized && active.syncing);
        assert.equal(await page.inputValue('#draft'),'During slow read');
        await page.locator('.primary').click();
        await page.waitForFunction(()=>active.history.some(m=>m.text==='During slow read'));
        assert.deepEqual(reads,[[0,1],[1,4]]);
        more();
        await page.waitForFunction(()=>!active.syncing);
        assert.deepEqual(await page.evaluate(()=>active.history.map(m=>m.text)),[point.preview.text,'During slow read']);
        await page.evaluate(()=>syncHistory(false,true));
        assert.deepEqual(sends,['During slow read']);
        assert.deepEqual(reads.at(-1),[0,5]);
        assert.equal(await page.evaluate(()=>active.history.length),5);
        // A read from a previous visit cannot authorize a draft on return.
        let resumeOld, resumeNew;
        const old = new Promise(resolve=>{resumeOld=resolve}), fresh = new Promise(resolve=>{resumeNew=resolve});
        let visits = 0;
        await page.route(base+'/app/v1/messages.list.v1?*',async route=>{
            if (++visits===1) await old;
            else await fresh;
            await route.fallback();
        });
        await page.waitForFunction(()=>!active.recovering && !active.draftSaving);
        const pending = page.waitForRequest('**/messages.list.v1?*');
        await page.evaluate(()=>{void syncHistory(true,true,true);});
        await pending;
        await page.locator('#back').click();
        await page.locator('#directory').waitFor();
        const current = page.waitForRequest('**/messages.list.v1?*');
        await page.locator('#rows .row').first().click();
        await current;
        const done = page.waitForResponse('**/messages.list.v1?*');
        resumeOld();
        await done;
        await page.waitForFunction(()=>!document.querySelector('#draft').readOnly);
        assert(await page.evaluate(()=>active.syncing && !active.authorized && !active.initialized));
        resumeNew();
        await page.waitForFunction(()=>active.initialized && active.authorized);
        // Late layout changes must respect both a pinned conversation and a reader.
        const firstRow = page.locator('#history > article').first();
        await firstRow.evaluate(el=>el.style.minHeight='1500px');
        await page.waitForFunction(()=>{const el=document.querySelector('#history');return el.scrollHeight-el.clientHeight-el.scrollTop<=4 && el.scrollTop>0;});
        await page.locator('#history').evaluate(log=>log.scrollTop=70);
        await page.waitForFunction(()=>active.reading);
        await firstRow.evaluate(el=>el.style.minHeight='1650px');
        await page.evaluate(()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r))));
        assert.equal(await page.locator('#history').evaluate(el=>el.scrollTop),70);
        assert.deepEqual(errors,[]);
        console.log('500 rows, cached preview, draft before first response, reply before supplement, no stale overwrite');
    } finally {first();more();await page.close();}
}
