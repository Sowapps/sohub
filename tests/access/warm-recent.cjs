// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const {createHash} = require('node:crypto');

module.exports = async function warmRecent(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    const errors = [], opened = [];
    const key = () => crypto.randomUUID();
    const home = {id:key(),name:'Warm home',capabilities:['text.receive.v1']};
    const peers = [];
    let revoked = false;
    const pause = () => {
        let resume;
        const wait = new Promise(resolve=>{resume=resolve;});
        return {resume,wait};
    };
    // A new peer with seven messages, the latest one carrying a form and a picture.
    function arrive(name) {
        const point = {id:key(),name,capabilities:['text.receive.v1']};
        const messages = Array.from({length:7},(_,i)=>({
            id:key(),contact_point_id:point.id,direction:'incoming',created_at:new Date().toISOString(),
            content:{text:name+' message '+i},deliveries:[{id:key(),state:'received',revision:2}]
        }));
        messages[0].content.form = [{id:'note',kind:'text',required:true,label:'Warm note'}];
        messages[0].content.images = [key()];
        messages[0].deliveries = [{id:key(),state:'recorded',revision:1}];
        const peer = {point,messages,gate:pause(),refuse:false,preview:messages[0].id,preloads:0,reads:[]};
        peers.push(peer);
        return peer;
    }
    page.on('pageerror',err=>errors.push(err.message));
    await page.route(base+'/app/v1/**',async route=>{
        const req = route.request(), url = new URL(req.url()), op = url.pathname.split('/').pop();
        const body = req.postDataJSON();
        let result = {items:[]}, recent;
        if (revoked) return route.fulfill({status:403});
        if (op==='contacts.list.v1') {
            if (url.searchParams.get('filed')!=='true') result.items = [home,...peers.map(peer=>{
                const waiting = peer.messages[0].deliveries[0].state==='recorded' || peer.messages[0].unopened;
                return {...peer.point,unread:waiting ? 1 : 0,preview:{id:peer.preview,
                    text:peer.messages[0].content.text,direction:'incoming',created_at:peer.messages[0].created_at}};
            })];
        } else if (op==='messages.inbox.v1') {
            result = {items:peers.map(peer=>peer.messages[0]).filter(item=>item.deliveries[0].state==='recorded')
                .map(item=>({id:item.deliveries[0].id,message_id:item.id,contact_point_id:item.contact_point_id,
                    revision:item.deliveries[0].revision,text:item.content.text})),
                unopened:peers.some(peer=>peer.messages[0].unopened)};
        } else if (op==='messages.receive.v1') {
            const item = peers.map(peer=>peer.messages[0]).find(row=>row.deliveries[0].id===body.input.delivery_id);
            if (body.input.presentation==='opened') {
                opened.push(item.contact_point_id);
                item.unopened = false;
            } else item.unopened = true;
            item.deliveries[0] = {...item.deliveries[0],state:'received',revision:item.deliveries[0].revision+1};
            result = {id:body.input.delivery_id};
        } else if (op==='messages.list.v1' && !url.searchParams.has('category')) {
            const target = url.searchParams.get('contact_point_id');
            const peer = peers.find(row=>row.point.id===target);
            result = {items:[],history_scope:'current'};
            if (peer) {
                const here = await page.evaluate(id=>active?.point.id===id,target);
                const size = Number(url.searchParams.get('limit'));
                const from = Number(url.searchParams.get('cursor') || 0);
                const stamps = req.headers()['x-sohub-recent'];
                if (here) {
                    peer.reads.push({size,stamps});
                    await peer.gate.wait;
                    if (peer.refuse) return route.fulfill({status:404,json:{error:{code:'not_found'}}});
                } else peer.preloads++;
                const items = peer.messages.slice(from,from+size);
                result.items = items;
                result.ongoing={id:crypto.randomUUID(),title:'Warm task',state:'running'};
                if (from+size<peer.messages.length) result.next_cursor = String(from+size);
                if (stamps) {
                    const known = stamps.split(',').slice(1);
                    recent = items.map(item=>createHash('sha256').update(JSON.stringify(item)).digest('hex'));
                    result.items = items.filter((item,index)=>!known.includes(recent[index]));
                }
            }
        }
        return route.fulfill({json:{request_id:body?.request_id,result,recent}});
    });
    const articles = page.locator('#history article');
    const notice = page.locator('#inboxNotice');
    const announce = async name => {
        const peer = arrive(name);
        await page.evaluate(()=>document.dispatchEvent(new Event('sohub-change')));
        await notice.filter({hasText:name}).waitFor();
        assert.equal(peer.preloads,1);
        return peer;
    };
    const list = async () => {
        await page.locator('#back').click();
        await page.locator('#rows .row').first().waitFor();
    };
    const row = peer => page.locator('#rows .row').filter({hasText:peer.point.name});
    const goHome = async () => {
        await list();
        await page.locator('#rows .row').filter({hasText:home.name}).click();
        await page.waitForFunction(()=>active.authorized);
    };
    try {
        await page.goto(base+'/app/');
        await page.locator('#rows .row').filter({hasText:home.name}).click();
        await page.waitForFunction(()=>active.authorized);

        // The preloaded page is the conversation itself, before any new answer.
        const first = await announce('Warm first');
        await notice.locator('button').first().click();
        await articles.first().waitFor();
        assert.equal(await page.evaluate(()=>active.history.length),5);
        assert.equal(await articles.count(),5);
        assert.equal(await page.locator('#recentInbox').count(),0);
        assert.equal(await page.locator('#history .questionCard').count(),1);
        assert.equal(await page.locator('#history .imageRail > *').count(),1);
        assert.equal(await page.locator('#syncStatus').textContent(),'');
        assert(await page.evaluate(()=>!active.authorized && !!active.cursor));
        assert(await page.evaluate(()=>!JSON.stringify([localStorage,sessionStorage]).includes('message 4')));
        await page.waitForTimeout(400);
        assert(!opened.includes(first.point.id),'A warm render alone does not open a message');
        first.messages[1].content = {text:'Corrected by the server'};
        first.gate.resume();
        await page.locator('#history').getByText('Corrected by the server').waitFor();
        await page.waitForFunction(()=>active.authorized && !active.syncing);
        await page.locator('#back:not([data-new])').waitFor();
        assert(opened.includes(first.point.id));
        assert.equal(await articles.count(),5);
        assert.equal(first.reads[0].size,5);
        assert.equal(first.reads[0].stamps.split(',').length,6,'The first read is incremental');
        await goHome();

        // A refused read takes back what only the preload had shown.
        const refused = await announce('Warm refused');
        refused.refuse = true;
        await notice.locator('button').first().click();
        await articles.first().waitFor();
        assert.equal(await articles.count(),5);
        await page.waitForFunction(()=>active?.ongoing?.title==='Warm task');
        assert.equal(await page.locator('#history > #operationStatus').count(),0);
        refused.gate.resume();
        await page.waitForFunction(()=>!active.history.length);
        assert.equal(await articles.count(),0);
        assert(!opened.includes(refused.point.id));
        assert(await page.locator('#operationStatus').evaluate(node=>node.hidden));
        await page.evaluate(()=>{
            Object.defineProperty(navigator,'onLine',{value:false,configurable:true});
            window.dispatchEvent(new Event('offline'));
        });
        assert.equal(await page.locator('#recentInbox').count(),0,'Refused excerpts cannot reappear offline');
        await page.evaluate(()=>{
            delete navigator.onLine;
            window.dispatchEvent(new Event('online'));
        });
        await goHome();

        // Another preview in the directory discards the preload.
        const moved = await announce('Warm moved');
        moved.preview = key();
        await list();
        await page.waitForFunction(([name,id])=>[...document.querySelectorAll('#rows .row')]
            .some(item=>item.point.name===name && item.point.preview.id===id),[moved.point.name,moved.preview]);
        await row(moved).click();
        assert.equal(await articles.count(),0);
        moved.gate.resume();
        await articles.first().waitFor();
        assert.equal(moved.reads[0].size,1,'A cold opening keeps its single first row');
        await goHome();

        // A suspension makes the preload unusable.
        const slept = await announce('Warm slept');
        await page.evaluate(()=>{
            Object.defineProperty(document,'hidden',{value:true,configurable:true});
            document.dispatchEvent(new Event('visibilitychange'));
            delete document.hidden;
            document.dispatchEvent(new Event('visibilitychange'));
        });
        await list();
        await row(slept).click();
        assert.equal(await articles.count(),0);
        slept.gate.resume();
        await articles.first().waitFor();
        await goHome();

        // Withdrawn access leaves nothing to hand over.
        const last = await announce('Warm withdrawn');
        revoked = true;
        await page.evaluate(()=>document.dispatchEvent(new Event('sohub-change')));
        await page.locator('.accessEnded').waitFor();
        assert.equal(await page.evaluate(id=>takeWarm({id,unread:1}),last.point.id),null);
        assert(!opened.includes(last.point.id));
        assert.deepEqual(errors,[]);
        console.log('Warm conversations: full rows on opening, no early receipt, reconciliation and discarded preloads passed.');
    } finally { for (const peer of peers) peer.gate.resume(); await page.close(); }
};
