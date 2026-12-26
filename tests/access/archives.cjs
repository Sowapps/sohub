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
    let outage = true, attempts = 0;
    async function routeApi(route) {
        const request = route.request(), url = new URL(request.url()), q = url.searchParams;
        let result = {items:[]};
        if (url.pathname.includes('contacts.list') && q.get('filed') !== 'false') {
            const unread = rows.filter(row=>row.unopened);
            result.items = [{...point, unread:unread.length, first_unread_id:unread[0]?.id}];
        }
        if (url.pathname.includes('messages.inbox')) result.unopened = false;
        if (url.pathname.includes('messages.list')) {
            const id = q.get('message_id'), start = Number(q.get('cursor')), end = start+Number(q.get('limit'));
            if (id) jumps.push(id);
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
            await tab.route(base+'/app/v1/**', routeApi);
            await tab.route(base+'/app/opened', route => {
                attempts++;
                if (outage) return route.abort();
                const anchor = route.request().postData();
                anchors.push(anchor);
                // A receipt on the previous address finishes after the read.
                rows.forEach(row=>row.unopened = false);
                rows.push({...rows[0], id:crypto.randomUUID(), unopened:true, content:{text:'Arrival after opening'},
                    deliveries:[{id:crypto.randomUUID(),state:'received',revision:1}]});
                return route.fulfill({status:204});
            });
            await tab.goto(base+'/app/');
            await tab.locator('#sessionFilter button[value=true]').tap();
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
        // The small count has a larger hit area. One exact jump suffices.
        outage = false;
        const badge = await page.locator('#rows .unread').boundingBox();
        await page.touchscreen.tap(badge.x-4,badge.y+badge.height/2);
        await page.locator('#history .highlight').filter({hasText:'Message 1'}).waitFor();
        assert.deepEqual(jumps,[rows[0].id]);
        await counters(other,1);
        assert.deepEqual(anchors,[point.id+' '+last.id]);
        await page.locator('#back').tap();
        await page.locator('#directory').waitFor();
        await counters(page,1);
        assert.deepEqual(errors,[]);
    } finally { await Promise.all(pages.map(tab=>tab.close())); }
};
