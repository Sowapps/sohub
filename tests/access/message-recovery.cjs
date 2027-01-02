// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const {timeoutMs} = require('../../web/read-policy.json');

// A failed first read stops its indicator; quiet polls stay still and Retry reads once.
async function failedRead(context,base,copy,point) {
    const page = await context.newPage();
    await page.clock.install();
    const writes = [];
    let reads = 0, failing = true;
    await page.route(base+'/app/v1/**',route=>{
        const request = route.request(), url = new URL(request.url());
        if (request.method()==='POST') writes.push(url.pathname);
        if (!url.pathname.includes('messages.list'))
            return route.fulfill({json:{result:{items:url.pathname.includes('contacts.list') ? [point] : []}}});
        reads++;
        if (failing) return route.fulfill({status:500,json:{error:{code:'unavailable'}}});
        return route.fulfill({json:{result:{items:[],history_scope:point.id}}});
    });
    try {
        await page.goto(base+'/app/');
        await page.locator('#rows .row').first().tap();
        const row = page.locator('#history .historyState');
        const retry = row.getByRole('button',{name:copy.messageReadRetry,exact:true});
        await retry.waitFor();
        const first = reads;
        await page.clock.runFor(11000);
        assert(reads>first,'Quiet polls keep reading');
        assert.equal(await retry.count(),1);
        assert.equal(await page.locator('#syncStatus[data-loading]').count(),0);
        // Count only the read that Retry itself starts: the clock holds the polls.
        await page.clock.pauseAt(await page.evaluate(()=>Date.now()+1000));
        await page.waitForFunction(()=>!active.syncing);
        failing = false;
        const before = reads;
        await retry.tap();
        await row.waitFor({state:'detached'});
        assert.equal(reads,before+1);
        assert.deepEqual(writes,[]);
    } finally {
        await page.close();
    }
}

module.exports = async function messageRecovery(original,base,newContext) {
    for (const language of ['fr','en']) {
        const copy = require('../../web/locales/'+language+'.json');
        const context = language==='fr' ? original : await newContext('en-US');
        const report = require('./browser-health.cjs')(context);
        const page = await context.newPage();
        // The API read budget starts after the shell is available. Retain the
        // browser's navigation deadline for the initial document.
        await page.clock.install();
        const errors = [], writes = [], shots = process.env.SOHUB_TEST_SHOTS;
        const photo = name=>shots && page.screenshot({path:shots+'/message-'+language+'-'+name+'.png'});
        page.on('pageerror',error=>errors.push(error.message));
        const point = {name:'Orion '.repeat(8)+'Codex',id:crypto.randomUUID(),capabilities:['text.receive.v1']};
        const past = new Date(Date.now()-60000).toISOString();
        const pending = {id:crypto.randomUUID(),contact_point_id:point.id,direction:'incoming',created_at:past,
            recoverable:true,expires_at:past,deliveries:[{state:'expired'}]};
        const items = [pending,{...pending,id:crypto.randomUUID(),recoverable:false,message_expires_at:past},
            {...pending,id:crypto.randomUUID(),recoverable:false}];
        const history_scope = crypto.randomUUID();
        let exact = 0, refusal, withheld = false;
        await page.route(base+'/app/v1/**',route=>{
            const request = route.request(), url = new URL(request.url());
            if (request.method()==='POST') writes.push(url.pathname);
            let result = {items:[]};
            if (url.pathname.includes('contacts.list')) result = {items:[point]};
            if (url.pathname.includes('messages.list')) {
                if (url.searchParams.get('message_id')===pending.id) {
                    exact++;
                    if (refusal) {
                        withheld = true;
                        const forbidden = {...pending,content:{text:'Forbidden'}};
                        const result = refusal==='empty' ? {items:[]} : refusal==='archived'
                            ? {items:[forbidden],history_scope,archived_at:past}
                            : {items:[forbidden],history_scope:crypto.randomUUID()};
                        return route.fulfill({json:{result}});
                    }
                    pending.content = {text:'Atlas'};
                    pending.deliveries[0].state = 'received';
                }
                if (withheld) return route.fulfill({status:refusal==='hidden' ? 404 : 500,json:{error:{code:'unavailable'}}});
                result = {items,history_scope};
            }
            return route.fulfill({json:{result}});
        });
        try {
            await page.goto(base+'/app/');
            await page.evaluate(()=>document.documentElement.style.fontSize='125%');
            await page.locator('#rows .row').first().tap();
            page.setDefaultTimeout(timeoutMs+4000);
            const history = page.locator('#history');
            const status = label=>history.getByText(label,{exact:true});
            const retry = history.locator('article').getByRole('button',{name:copy.messageReadRetry,exact:true});
            await status(copy.recovering).waitFor();
            await status(copy.messageReadExpired).waitFor();
            await status(copy.messageReadUnavailable).waitFor();
            await page.evaluate(()=>renderChat());
            await page.clock.fastForward(timeoutMs);
            await status(copy.messageReadFailed).waitFor({timeout:timeoutMs+1500});
            assert.equal(await retry.count(),1);
            await retry.focus();
            assert(await retry.evaluate(node=>document.activeElement===node && node.offsetHeight>=44));
            assert(await history.evaluate(node=>node.scrollWidth<=node.clientWidth));
            await photo('interrupted');
            await context.setOffline(true);
            await status(copy.offlineMessage).waitFor();
            assert.equal(await retry.count(),0);
            await photo('offline');
            await context.setOffline(false);
            await retry.tap();
            await status('Atlas').waitFor();
            assert.equal(exact,1);
            assert.equal(await retry.count(),0);
            await photo('recovered');
            for (refusal of language==='fr' ? ['empty','archived'] : ['scope','hidden']) {
                withheld = false;
                delete pending.content;
                pending.deliveries[0].state = 'expired';
                await page.evaluate(()=>syncHistory());
                await page.clock.fastForward(timeoutMs);
                await retry.waitFor();
                if (refusal==='hidden') {
                    withheld = true;
                    await page.evaluate(()=>syncHistory());
                    await page.waitForFunction(()=>active.participantHidden);
                    const back = history.getByRole('button',{name:copy.backMessages,exact:true});
                    await back.waitFor();
                    await status(copy.missing).waitFor();
                    assert.equal(await history.locator('article').count(),0);
                    assert.equal(await page.locator('#draft').isVisible(),false);
                    await back.tap();
                    await page.locator('#rows .row').first().waitFor();
                    continue;
                }
                await retry.tap();
                await status(copy.messageReadUnavailable).nth(1).waitFor();
                await page.evaluate(()=>renderChat());
                assert.equal(await retry.count(),0);
                assert.equal(await status('Forbidden').count(),0);
            }
            assert.deepEqual(writes,[]);
            assert.deepEqual(errors,[]);
            await failedRead(context,base,copy,point);
        } catch (error) {
            report('message-recovery-'+language,error);
            throw error;
        } finally {
            await context.setOffline(false);
            await page.close();
            if (context!==original) await context.close();
        }
    }
};
