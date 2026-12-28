// @author Florent HAZARD <f.hazard@sowapps.com>
// Another device received the messages. Only the directory reveals the second unread contact.
'use strict';
const assert = require('node:assert/strict');
const {createHash} = require('node:crypto');

module.exports = async function preloadNavigation(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    const key = () => crypto.randomUUID();
    const errors = [], receipts = [], scans = [];
    let opening = false, release;
    let throttle, rejected;
    const attempts=[];
    let unpause, held;
    const slow = new Promise(resolve=>{unpause=resolve;});
    const gate = new Promise(resolve=>{ release = resolve; });
    function contact(name) {
        const point = {id:key(),name,capabilities:['text.receive.v1']};
        const messages = Array.from({length:7},(_,i)=>({
            id:key(),contact_point_id:point.id,direction:'incoming',unopened:i===0,
            created_at:new Date(Date.now()-1000*i).toISOString(),
            content:{text:name+' full message '+i},deliveries:[{id:key(),state:'received',revision:2}]
        }));
        return {point,messages,reads:[],listed:false};
    }
    const first = contact('North'), second = contact('South');
    const contacts = [first,second];
    first.listed = true;
    page.on('pageerror',err=>errors.push(err.message));
    await page.route(base+'/app/v1/**',async route=>{
        const req = route.request(), url = new URL(req.url()), op = url.pathname.split('/').pop();
        const body = req.postDataJSON(), query = url.searchParams;
        let result = {items:[]}, recent;
        if (op==='contacts.list.v1' && query.get('filed')!=='true') {
            if (query.has('cursor')) scans.push(query.get('cursor'));
            else {
                result.items = contacts.map(({point,messages:[head],listed})=>listed ?
                    {...point,unread:head.unopened ? 1 : 0,preview:{id:head.id,text:head.content.text,
                        direction:head.direction,created_at:head.created_at}} : {...point,unread:0});
                result.next_cursor = 'unrelated';
            }
        } else if (op==='messages.inbox.v1') {
            result.unopened = true;
        } else if (op==='messages.receive.v1') {
            const {delivery_id,presentation} = body.input;
            receipts.push({delivery_id,presentation});
            if (presentation==='opened' && delivery_id===second.messages[0].deliveries[0].id) {
                second.messages[0].unopened = false;
            }
            result = {id:delivery_id};
        } else if (op==='messages.list.v1' && !query.has('category')) {
            const peer = contacts.find(({point})=>point.id===query.get('contact_point_id'));
            if (peer) {
                const size = Number(query.get('limit')), cursor = query.get('cursor');
                if (peer===throttle) {
                    throttle=null;
                    return route.fulfill({status:429,headers:{'Retry-After':'3'}});
                }
                if (peer===rejected) return route.fulfill({status:404,json:{error:{code:'not_found'}}});
                if (held===peer) await slow;
                attempts.push(peer.point.id);
                if (opening && peer===second) await gate;
                else peer.reads.push({size,cursor});
                const start = Number(cursor || 0), items = peer.messages.slice(start,start+size);
                result = {history_scope:'current',items};
                if (start+size<peer.messages.length) result.next_cursor = String(start+size);
                const stamps = req.headers()['x-sohub-recent'];
                if (stamps) {
                    const known = stamps.split(',').slice(1);
                    recent = items.map(item=>createHash('sha256').update(JSON.stringify(item)).digest('hex'));
                    result.items = items.filter((item,index)=>!known.includes(recent[index]));
                }
            }
        }
        await route.fulfill({json:{request_id:body?.request_id,result,recent}});
    });
    const read = (peer,timeout = 4000) => page.waitForResponse(response=>{
        const url = new URL(response.url());
        return url.pathname.endsWith('/messages.list.v1') && !url.searchParams.has('category') &&
            url.searchParams.get('contact_point_id')===peer.point.id && response.ok();
    },{timeout});
    const directory = () => page.waitForResponse(response=>{
        const url = new URL(response.url());
        return url.pathname.endsWith('/contacts.list.v1') && url.searchParams.has('query') && response.ok();
    });
    const five = {size:5,cursor:null};
    const silent = async () => {
        assert.deepEqual(scans,[],'Another device receiving a message must not trigger directory pagination');
        assert.deepEqual(receipts,[],'No receipt before the visible conversation has been authorized');
        assert.equal(await page.evaluate(()=>window.sawNotice),false,'No toast without a new envelope');
    };
    try {
        await page.addInitScript(()=>{
            window.sawNotice = false;
            new MutationObserver(records=>{
                for (const record of records) for (const node of record.addedNodes) {
                    if (node.id==='inboxNotice') window.sawNotice = true;
                }
            }).observe(document,{subtree:true,childList:true});
        });
        await Promise.all([read(first,20000),page.goto(base+'/app/')]);
        await page.locator('#back[data-new]').waitFor({state:'attached'});
        const row = page.locator('#rows .row').filter({hasText:second.point.name});
        await row.waitFor();
        assert.deepEqual(second.reads,[]);

        // A steady inbox flag cannot signal this change. Refresh the directory alone.
        second.listed = true;
        const refresh = () => page.locator('#refresh').click();
        await Promise.all([read(second),directory(),refresh()]);
        await row.filter({hasText:second.messages[0].content.text}).waitFor();
        assert.deepEqual(second.reads,[five]);
        await Promise.all([directory(),refresh()]);
        await page.waitForTimeout(4000);
        assert.deepEqual(second.reads,[five],'An unchanged directory reuses the authorized page');
        await silent();

        // Only a short plain preview is available without a current authorized history.
        await page.evaluate(()=>{
            Object.defineProperty(navigator,'onLine',{value:false,configurable:true});
            window.dispatchEvent(new Event('offline'));
        });
        await row.click();
        const lines=page.locator('#recentInbox article');
        await lines.nth(4).waitFor({timeout:3000});
        assert.equal(await lines.count(),5);
        assert.equal(await page.locator('#recentInbox :is(a,button,img,form),#history article').count(),0);
        for (const [i,item] of second.messages.slice(0,5).entries()) {
            assert.ok((await lines.nth(4-i).textContent()).includes(item.content.text));
        }
        await silent();
        await page.locator('#back').click();
        await row.waitFor();
        assert.equal(await row.locator('.unread').innerText(),'1');

        // The preview and unread count stay identical, but the old page cannot survive a disconnect.
        second.messages[2].content.text = 'Updated during the disconnect';
        await Promise.all([read(second),directory(),page.evaluate(()=>{
            delete navigator.onLine;
            window.dispatchEvent(new Event('online'));
        })]);
        await page.waitForTimeout(400);
        assert.deepEqual(second.reads,[five,five]);
        await silent();

        // Block the opening read so only the page fetched after reconnect can supply these rows.
        opening = true;
        await row.click();
        const articles = page.locator('#history article');
        await articles.nth(4).waitFor({timeout:4000});
        assert.equal(await articles.count(),5);
        for (const item of second.messages.slice(0,5)) {
            assert.equal(await articles.filter({hasText:item.content.text}).count(),1);
        }
        await silent();
        const opened = page.waitForResponse(response=>new URL(response.url()).pathname.endsWith('/messages.receive.v1'));
        release();
        await opened;
        assert.deepEqual(receipts,[{delivery_id:second.messages[0].deliveries[0].id,presentation:'opened'}]);
        // A slow peer cannot block the next one or trigger a scan or preload of every contact.
        await page.locator('#back').click();
        await row.waitFor();
        const burst=Array.from({length:10},(_,i)=>contact('New '+i));
        for (const peer of burst) peer.listed=true;
        held=burst[0];
        contacts.unshift(...burst);
        // Observe the held reply immediately, even when a parallel assertion fails.
        const firstPending=read(held,15000);
        const parallel=Promise.all([read(burst[3],8000),directory(),refresh()]).then(()=>{
            assert.equal(held.reads.length,0);
            unpause();
        });
        await Promise.all([firstPending,parallel]);
        await Promise.all([directory(),refresh()]);
        await page.waitForTimeout(1400);
        assert.deepEqual(burst.map(peer=>peer.reads.length),[1,1,1,1,0,0,0,0,0,0]);
        assert.equal(receipts.length,1);
        assert.deepEqual(scans,[]);
        assert.deepEqual(errors,[]);
        // A 429 during speculation pauses the remaining work, both on
        // this pass and across an otherwise immediate directory refresh.
        const more=Array.from({length:4},(_,i)=>contact('Next '+i));
        for (const peer of more) peer.listed=true;
        const [limited,other]=more;
        throttle=limited;
        contacts.unshift(...more);
        const hit=page.waitForResponse(response=>response.status()===429);
        await Promise.all([hit,directory(),refresh()]);
        await page.waitForTimeout(1400);
        const seen=more.filter(peer=>attempts.includes(peer.point.id));
        assert(seen.every(peer=>peer===other),'Only the second parallel preload may finish during Retry-After');
        await page.waitForFunction(()=>Date.now()>=retryAt);
        await page.waitForFunction(point=>!!takeWarm(point),{...more[3].point,unread:1,preview:{id:more[3].messages[0].id}});
        // A refusal when opening must invalidate an old read that is still in flight.
        const stale=contact('Removed');
        stale.listed=true;
        contacts.unshift(stale);
        let releaseOld;
        const old=new Promise(resolve=>{releaseOld=resolve;});
        const isOld=url=>url.includes('messages.list.v1') && url.includes(stale.point.id) && !url.includes('category=');
        await page.route(base+'/app/v1/messages.list.v1?*',async route=>{
            if (isOld(route.request().url()) && !rejected) {
                rejected=stale;
                await old;
                return route.fulfill({json:{result:{items:stale.messages.slice(0,5),history_scope:'current'}}});
            }
            return route.fallback();
        });
        const oldRequest=page.waitForRequest(request=>isOld(request.url()));
        await Promise.all([oldRequest,directory(),refresh()]);
        const denied=page.waitForResponse(response=>response.status()===404 && isOld(response.url()));
        await page.locator('#rows .row').filter({hasText:stale.point.name}).first().click();
        await (await denied).finished();
        await page.waitForFunction(()=>!active.syncing);
        await page.locator('#back').click();
        const oldResult=read(stale);
        releaseOld();
        await (await oldResult).finished();
        await page.waitForTimeout(150);
        assert.equal(await page.evaluate(point=>!!takeWarm(point),
            {...stale.point,unread:1,preview:{id:stale.messages[0].id}}),false,'No warm page after a refused read');
        console.log('Directory preloads: steady unread flag, reuse, reconnect and visible receipt passed.');
    } finally {
        unpause();
        release();
        await page.close();
    }
};
