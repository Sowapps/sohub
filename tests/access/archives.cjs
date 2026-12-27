// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

// Two windows of the same phone. The retired segment has four unopened
// receipts followed by more outgoing messages than the initial window.
module.exports = async function archives(context, base) {
    const pages = await Promise.all([context.newPage(), context.newPage()]);
    const [page, other] = pages;
    const point = {id:crypto.randomUUID(), name:'ADP SoHub Claude', filed:true, capabilities:[],
        archived_at:new Date().toISOString()};
    const previous = crypto.randomUUID();
    const rows = Array.from({length:11}, (_,i) => ({
        id:crypto.randomUUID(), contact_point_id:i<4 ? previous : point.id,
        direction:i<4 ? 'incoming' : 'outgoing', unopened:i<4,
        created_at:new Date(Date.now() - (12-i)*60000).toISOString(),
        content:{text:'Message '+(i+1)}, deliveries:[{id:crypto.randomUUID(),state:i<4 ? 'received' : 'transmitted',revision:2}]
    }));
    const last = rows.at(-1), jumps = [], anchors = [], errors = [];
    let outage = true, interrupted = true, attempts = 0, release;
    const navigation = new Promise(resolve=>{ release = resolve; });
    const neighbour = {...point,id:crypto.randomUUID(),name:'Another archive'};
    async function routeApi(route, tab) {
        const request = route.request(), url = new URL(request.url()), q = url.searchParams;
        let result = {items:[]};
        if (url.pathname.includes('contacts.list') && q.get('filed') !== 'false') {
            const unread = rows.filter(row=>row.unopened);
            result.items = [{...point, unread:unread.length, first_unread_id:unread[0]?.id}];
            // The observing window has expanded a second directory page.
            if (tab===other && !q.has('cursor') && q.get('limit')==='25') {
                result = {items:[neighbour],next_cursor:'second'};
            }
        }
        if (url.pathname.includes('messages.inbox')) result.unopened = false;
        if (url.pathname.includes('messages.list')) {
            const id = q.get('message_id'), start = Number(q.get('cursor')), end = start+Number(q.get('limit'));
            if (id) {
                jumps.push(id);
                if (interrupted) return route.abort();
            }
            result = {archived_at:point.archived_at, history_scope:'same-authorized-thread',
                items:id ? rows.filter(row=>row.id===id) : [...rows].reverse().slice(start,end),
                next_cursor:!id && end<rows.length ? String(end) : undefined};
        }
        const body = request.postDataJSON();
        if (url.pathname.includes('messages.receive')) {
            const row = rows.find(row=>row.deliveries[0].id===body.input.delivery_id);
            assert.equal(body.input.presentation,'opened');
            assert.equal(row.id,rows[0].id);
            row.unopened = false;
            result = {id:row.deliveries[0].id};
        }
        return route.fulfill({json:{request_id:body?.request_id,result}});
    }
    const counters = (tab, n) => tab.waitForFunction(value => {
        const total = document.querySelector('.filedCount');
        return !total.hidden && total.textContent === value && document.querySelector('#rows .unread')?.textContent === value;
    }, String(n));
    try {
        for (const tab of pages) {
            tab.setDefaultTimeout(10000);
            tab.on('pageerror', error => errors.push(error.message));
            await tab.route(base+'/app/v1/**', route=>routeApi(route,tab));
            await tab.route(base+'/app/opened', async route => {
                attempts++;
                if (outage) return route.abort();
                const anchor = route.request().postData();
                anchors.push(anchor);
                const through = rows.slice(0,rows.indexOf(last)+1);
                if (anchors.length===2) await navigation;
                through.forEach(row=>row.unopened = false);
                // A delayed receipt lands inside the gap, leaving the last ID unchanged.
                if (anchors.length===1) rows.splice(4,0,{...rows[0], id:crypto.randomUUID(), unopened:true,
                    content:{text:'Received after opening'},deliveries:[{id:crypto.randomUUID(),state:'received',revision:1}]});
                return route.fulfill({status:204});
            });
            await tab.goto(base+'/app/');
            await tab.locator('#sessionFilter button[value=true]').tap();
            if (tab===other) await tab.locator('#more').tap();
            await counters(tab,4);
            assert.equal(await tab.locator('.tabs [data-view=contacts][data-new]').count(),0);
            assert.equal(await tab.locator('#rows .unread').getAttribute('title'),copy.firstUnread);
        }
        // Opening normally still starts at the latest message. No speculative clear.
        const failed = page.waitForEvent('requestfailed',{predicate:req=>req.url()===base+'/app/opened'});
        await page.locator('#rows .row strong').tap();
        await page.getByText('Message 11',{exact:true}).first().waitFor();
        await failed;
        await page.waitForFunction(()=>active.history.length===5 && !active.syncing);
        assert.equal(await page.locator('#history article').count(),5);
        await page.locator('#back').tap();
        await page.locator('#directory').waitFor();
        await counters(page,4);
        assert(attempts>0);
        assert.deepEqual(jumps,[]);
        // An interrupted jump must never acknowledge the latest page by itself.
        outage = false;
        const badge = await page.locator('#rows .unread').boundingBox();
        const interruptedJump = page.waitForEvent('requestfailed',{predicate:req=>req.url().includes('message_id=')});
        await page.touchscreen.tap(badge.x-4,badge.y+badge.height/2);
        await interruptedJump;
        await page.waitForFunction(()=>active?.pendingJump && !active.seeking && !active.syncing);
        assert.deepEqual(anchors,[]);
        await counters(other,4);
        interrupted = false;
        await page.evaluate(()=>syncHistory(false,true));
        await page.locator('#history .highlight').filter({hasText:'Message 1'}).waitFor();
        assert.deepEqual(jumps,[rows[0].id,rows[0].id]);
        await counters(other,1);
        assert.equal(await other.locator('#rows .row').count(),2);
        assert.deepEqual(anchors,[point.id+' '+last.id]);
        await page.locator('#back').tap();
        await page.locator('#directory').waitFor();
        await counters(page,1);
        // Reopening the same tail must retry the older receipt. A newer
        // arrival during navigation survives that in-flight acknowledgement.
        const opened = page.waitForRequest(base+'/app/opened');
        await page.locator('#rows .row strong').tap();
        await opened;
        await page.locator('#back').tap();
        await page.locator('#directory').waitFor();
        await counters(page,1);
        const arrival = {...rows[0],id:crypto.randomUUID(),unopened:true,content:{text:'During navigation'},
            created_at:new Date().toISOString(), deliveries:[{id:crypto.randomUUID(),state:'received',revision:1}]};
        rows.push(arrival);
        release();
        for (const tab of pages) {
            await tab.waitForFunction(id=>document.querySelector('#rows .unread')?.closest('.row').point.first_unread_id===id,arrival.id);
            await counters(tab,1);
        }
        assert.deepEqual(anchors,[point.id+' '+last.id,point.id+' '+last.id]);
        assert.deepEqual(errors,[]);
    } finally { release(); await Promise.all(pages.map(tab=>tab.close())); }
    await filedWhileSleeping(context,base);
};


// Filed conversations do not participate in the global indicator. Even
// behind five outgoing rows, later receipts must clear in this same visit.
async function filedWhileSleeping(context,base) {
    const page=await context.newPage();
    page.setDefaultTimeout(5000);
    const point={name:'Filed Studio',id:crypto.randomUUID(),filed:true,capabilities:['text.receive.v1']};
    const last=Array.from({length:5},(_,i)=>({id:crypto.randomUUID(),contact_point_id:point.id,
        direction:'outgoing', created_at:new Date(Date.now()-i*60000).toISOString(),
        content:{text:'Latest '+i},deliveries:[{state:'transmitted'}]}));
    let pending=null, unread=0, interrupted=false;
    const anchors=[],errors=[];
    page.on('pageerror',err=>errors.push(err.message));
    await page.route(base+'/app/v1/**',async route=>{
        const req=route.request(), url=new URL(req.url()), q=url.searchParams;
        const body=req.postDataJSON();
        let result={items:[]};
        if(url.pathname.includes('contacts.list') && q.get('filed')!=='false') result.items=[{...point,unread}];
        if(url.pathname.includes('messages.list') && !q.has('category')) {
            const start=Number(q.get('cursor')), end=start+Number(q.get('limit'));
            result={items:last.slice(start,end),history_scope:'same-grant',next_cursor:String(end)};
        }
        if(url.pathname.includes('messages.inbox')) result={items:pending?[pending]:[],unopened:false};
        if(url.pathname.includes('messages.receive')) {
            assert.equal(body.input.delivery_id,pending.id);
            assert.equal(body.input.presentation,'deferred');
            // The first attempt for the third receipt fails before commit.
            if (anchors.length===2 && !interrupted) {
                interrupted=true;
                return route.abort();
            }
            result={id:pending.id};
            pending=null;
            unread++;
            // The second receipt commits just as the connection drops.
            if (anchors.length===1) return route.abort();
        }
        await route.fulfill({json:{request_id:body?.request_id,result}});
    });
    await page.route(base+'/app/opened',async route=>{
        assert.equal(pending,null);
        anchors.push(route.request().postData());
        unread=0;
        await route.fulfill({status:204});
    });
    try {
        await page.goto(base+'/app/');
        await page.locator('#sessionFilter button[value=true]').tap();
        await page.locator('#rows .row strong').tap();
        await page.waitForFunction(()=>active.initialized && !active.syncing && active.history.length===5);
        for(let i=0;i<3;i++) {
            pending={id:crypto.randomUUID(),message_id:crypto.randomUUID(),contact_point_id:point.id,revision:1,text:'Earlier receipt'};
            const ack=page.waitForResponse(base+'/app/opened',{timeout:3500});
            await page.evaluate(()=>document.dispatchEvent(new Event('sohub-change')));
            await ack;
            assert.equal(unread,0);
            assert.equal(anchors.at(-1),point.id+' '+last[0].id);
            assert.equal(await page.locator('#back[data-new]').count(),0);
        }
        await page.evaluate(()=>document.dispatchEvent(new Event('sohub-change')));
        await page.waitForTimeout(700);
        assert.equal(interrupted,true);
        assert.equal(anchors.length,3);
        assert.deepEqual(errors,[]);
        console.log('Late filed receipts behind the same tail cleared once per arrival');
    } finally { await page.close(); }
}
