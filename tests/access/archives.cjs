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
};
