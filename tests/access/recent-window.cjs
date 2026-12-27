// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert=require('node:assert/strict');

module.exports=async function recentWindow(context,base) {
    const page=await context.newPage();
    page.setDefaultTimeout(10000);
    const errors=[], transfers=[];
    page.on('pageerror',err=>errors.push(err.message));
    const point={id:crypto.randomUUID(),name:'Reading',capabilities:['text.receive.v1']};
    const message=i=>({id:crypto.randomUUID(),direction:'incoming',contact_point_id:point.id,
        created_at:new Date().toISOString(),content:{text:'Row '+i+' '+('Line '.repeat(65))},deliveries:[{state:'received'}]});
    const rows=Array.from({length:500},(_,i)=>message(499-i));
    let scope='original', expired=false, jumps=0, receiptDuringRead=false;
    let release;
    const opening=new Promise(resolve=>{release=resolve;});
    await page.route(base+'/app/v1/**',async route=>{
        const url=new URL(route.request().url()), params=url.searchParams;
        let result={items:[]}, recent;
        if (url.pathname.endsWith('contacts.list.v1')) result.items=[point];
        if (url.pathname.endsWith('messages.list.v1')) {
            const start=Number(params.get('cursor')), limit=Number(params.get('limit'));
            if (start && receiptDuringRead) {
                receiptDuringRead=false;
                // A send confirmation advances this generation while an
                // explicit history request is in flight.
                await page.evaluate(()=>{active.change=(active.change||0)+1;});
            }
            if (start && expired) {
                expired=false;
                return route.fulfill({status:400,json:{error:{code:'invalid_input'}}});
            }
            result.history_scope=scope;
            if (params.get('message_id')) {
                jumps++;
                result.items=rows.filter(row=>row.id===params.get('message_id'));
            } else {
                if (!start && limit===1) await opening;
                result.items=rows.slice(start,start+limit);
                result.next_cursor=String(start+limit);
            }
            const known=route.request().headers()['x-sohub-recent'];
            if (known) {
                const hash=row=>require('node:crypto').createHash('sha256').update(JSON.stringify(row)).digest('hex');
                recent=result.items.map(hash);
                result.items=result.items.filter(row=>!known.split(',').includes(hash(row)));
                transfers.push(result.items.length);
            }
        }
        await route.fulfill({json:{result,recent}});
    });
    try {
        await page.goto(base+'/app/');
        await page.locator('#rows .row').first().click();
        const early=rows[400].id;
        await page.evaluate(id=>revealMessage(active,id,true),early);
        assert.equal(jumps,0);
        release();
        await page.locator('#history article.highlight').filter({hasText:'Row 99 '}).waitFor();
        await page.waitForFunction(()=>active.initialized && active.history.length===6 && !active.syncing);
        assert.equal(jumps,1);
        await page.locator('#jumpLatest').click();
        await page.waitForFunction(()=>!active.reading);
        scope='authorized';
        await page.evaluate(()=>syncHistory(false,true));
        await page.waitForFunction(()=>active.initialized && active.history.length===5 && !active.syncing);
        const refresh=async()=>page.evaluate(async()=>{await syncHistory(false,true);await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))});
        const wake=async (latest,count)=>{
            await page.evaluate(()=>{
                document.dispatchEvent(new Event('freeze'));
                document.dispatchEvent(new Event('resume'));
            });
            await page.waitForFunction(([id,length])=>active.history.at(-1)?.id===id && !active.syncing &&
                active.history.length===length && active.historyEpoch===readEpoch,[latest,count]);
        };
        const ids=async()=>page.evaluate(()=>active.history.map(row=>row.id));
        await refresh();
        assert.equal(transfers.at(-1),0);
        await wake(rows[0].id,5);
        await refresh();
        assert.deepEqual(transfers.slice(-2),[0,0]);
        rows[0].deliveries[0].state='read';
        await refresh();
        assert.equal(transfers.at(-1),1);
        assert.equal(await page.evaluate(()=>active.history.at(-1).state),'read');
        for (let i=0;i<24;i++) {
            rows.unshift(message(500+i));
            if (!i) {
                await wake(rows[0].id,5);
                assert.deepEqual(transfers.slice(-2),[1,0]);
            } else await refresh();
            assert((await ids()).length<=25);
            if (i===1) assert.equal((await ids()).length,6);
        }
        const target=rows[405].id;
        await page.evaluate(id=>revealMessage(active,id,true),target);
        assert.equal(jumps,2);
        assert.equal((await ids())[0],target);
        await page.locator('#jumpLatest').click();
        await page.waitForFunction(()=>!active.reading);
        for (let i=0;i<30;i++) {
            rows.unshift(message(524+i));
            await refresh();
            assert((await ids()).length<=25);
        }
        scope='changed';
        await refresh();
        assert(!(await ids()).includes(target));
        assert.equal((await ids()).length,5);
        receiptDuringRead=true;
        await page.locator('#older').click();
        await page.waitForFunction(()=>active.history.length===30 && !active.syncing,null,{timeout:3500});
        assert.equal(receiptDuringRead,false);
        await page.locator('#history').evaluate(log=>log.scrollTop=180);
        await page.waitForFunction(()=>active.reading);
        const anchor=(await ids())[0];
        await page.evaluate(()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r))));
        const reader=()=>page.locator('#history').evaluate(log=>{
            const top=log.getBoundingClientRect().top;
            const i=[...log.querySelectorAll(':scope > article')].findIndex(row=>row.getBoundingClientRect().bottom>top);
            return {id:active.history[i]?.id,offset:log.querySelectorAll(':scope > article')[i].getBoundingClientRect().top-top};
        });
        const position=await reader();
        for(let i=0;i<12;i++) rows.unshift(message(554+i));
        await wake(rows[0].id,35);
        assert.deepEqual(transfers.slice(-2),[1,4]);
        assert.deepEqual(await reader(),position);
        const burst=await ids();
        await page.locator('#jumpLatest').filter({hasText:'Nouveaux messages'}).waitFor();
        assert.equal(burst[0],anchor);
        assert.equal(burst.at(-1),rows[0].id);
        assert.equal(burst.length,new Set(burst).size);
        assert(await page.evaluate(()=>!!active.gap));
        await page.locator('#older').click();
        await page.waitForFunction(()=>!active.gap && !active.syncing);
        assert.deepEqual(await ids(),rows.slice(0,42).reverse().map(row=>row.id));
        await page.locator('#jumpLatest').click();
        await page.locator('#history article.highlight').filter({hasText:'Row 554 '}).waitFor();
        await page.evaluate(()=>revealMessage(active,active.history[3].id));
        assert.equal(await page.locator('#history article.highlight').count(),1);
        await page.waitForFunction(()=>document.querySelector('#jumpLatest').textContent.includes('Dernier message'));
        await page.locator('#jumpLatest').click();
        await page.waitForFunction(()=>!active.reading);
        expired=true;
        await page.locator('#older').click();
        await page.waitForFunction(()=>active.history.length===30 && !active.syncing);
        assert(!expired);
        await page.locator('#history').evaluate(log=>log.scrollTop=180);
        await page.waitForFunction(()=>active.reading);
        await page.locator('#jumpLatest').click();
        await page.waitForFunction(()=>!active.reading);
        const sent=message(566);
        sent.direction='outgoing';
        rows.unshift(sent);
        await page.evaluate(item=>active.history.push({id:item.id,text:item.content.text,direction:item.direction}),sent);
        await refresh();
        assert((await ids()).length<=25);
        assert.equal((await ids()).at(-1),sent.id);
        assert.deepEqual(errors,[]);
        console.log('Bounded deltas, changed receipt, direct jump, reduced access, burst, reader and expired cursor passed');
    } finally {await page.close();}
    // Playwright shares the clock across every page of a browser context.
    // Advancing it must not expire the next scenario's signed actions.
    const isolated=await context.browser().newContext({
        locale:'fr-FR',viewport:{width:320,height:760},isMobile:true,hasTouch:true,
        extraHTTPHeaders:{'X-Fixture-Key':process.env.SOHUB_FIXTURE_KEY,Authorization:'Bearer test-web-phone'}
    });
    try {await wakeAfterBacklog(isolated,base);}
    finally {await isolated.close();}
};

// Keep a read issued before sleep in flight. Its timeout can also sleep on
// Android, so a fresh request must start without waiting for that answer.
async function wakeAfterBacklog(context,base) {
    const page=await context.newPage();
    page.setDefaultTimeout(9000);
    const errors=[], reads=[], writes=[];
    page.on('pageerror',error=>errors.push(error.message));
    const point={id:crypto.randomUUID(),name:'Wake',capabilities:['text.receive.v1','image.receive.v1']};
    const row=i=>({id:crypto.randomUUID(),direction:'incoming',contact_point_id:point.id,
        created_at:new Date().toISOString(),content:{text:'Wake '+i},deliveries:[{state:'received'}]});
    const rows=[row(0)];
    function gate() {
        let release;
        const wait=new Promise(resolve=>{release=resolve;});
        return {wait,release};
    }
    const stale=gate(), latest=gate(), supplement=gate(), parked=gate(), resumed=gate();
    async function intercepted(gate) {
        let timeout;
        try {
            await Promise.race([gate.wait,new Promise((_,reject)=>{
                timeout=setTimeout(()=>reject(new Error('Read was never intercepted')),3000);
            })]);
        } finally { clearTimeout(timeout); }
    }
    const lookup=gate(), firstLookup=gate();
    const hiddenLookup=gate(), hiddenReleased=gate();
    let hold, lookups=0, unread=0, hideNext=false;
    await page.route(base+'/app/v1/**',async route=>{
        const url=new URL(route.request().url()), query=url.searchParams;
        if (route.request().method()!=='GET') writes.push(url.pathname);
        const result={items:[]};
        if (url.pathname.endsWith('contacts.list.v1')) {
            result.items=[point];
            if (query.get('filed')==='true') result.items=[{...point,id:'archived',unread}];
            if (query.get('limit')==='100' && !query.has('filed') && hideNext) {
                hideNext=false;
                hiddenLookup.release();
                await hiddenReleased.wait;
            } else if (query.get('limit')==='100' && !query.has('filed') && ++lookups===1) {
                firstLookup.release();
                await lookup.wait;
                result.items=[{...point,name:'Obsolete'}];
            }
        }
        if (url.pathname.endsWith('messages.list.v1') && !query.has('category')) {
            const start=Number(query.get('cursor')), size=Number(query.get('limit'));
            reads.push([start,size]);
            result.items=rows.slice(start,start+size);
            result.history_scope='current';
            if (start+size<rows.length) result.next_cursor=String(start+size);
            if (hold===stale) parked.release();
            if (hold===latest) resumed.release();
            if (hold) await (start?supplement:hold).wait;
        }
        await route.fulfill({json:{result}});
    });
    try {
        await page.clock.install({time:new Date()});
        await page.goto(base+'/app/');
        await page.locator('#rows .row').first().click();
        await page.waitForFunction(()=>active.initialized && !active.syncing);
        const draft=page.locator('#draft');
        await draft.fill('Draft before picking a picture');
        await page.locator('#attach').tap();
        const file=page.waitForEvent('filechooser');
        await page.getByRole('button',{name:require('../../web/locales/fr.json').gallery}).tap();
        const chooser=await file;
        hold=stale;
        const pending=page.waitForRequest(req=>req.url().includes('/messages.list.v1?') && !req.url().includes('category='));
        await page.evaluate(()=>{
            // Browser timeouts use active time, which can stop while frozen.
            const timeout=AbortSignal.timeout;
            AbortSignal.timeout=()=>new AbortController().signal;
            try {window.oldRead=syncHistory(false,true);}
            finally {AbortSignal.timeout=timeout;}
        });
        await pending;
        await intercepted(parked);
        await page.evaluate(()=>{
            Object.defineProperty(document,'hidden',{configurable:true,value:true});
            document.dispatchEvent(new Event('visibilitychange'));
            Object.defineProperty(navigator,'onLine',{configurable:true,value:false});
            window.dispatchEvent(new Event('offline'));
            document.dispatchEvent(new Event('freeze'));
        });
        reads.length=0;
        rows.unshift(...Array.from({length:2000},(_,i)=>row(2000-i)));
        rows[2].content.form=[{id:'one',kind:'text',required:true,label:'Reply once'}];
        rows[2].question_until=new Date(Date.now()+3*60*60*1000).toISOString();
        await page.clock.fastForward(2*60*60*1000);
        await page.evaluate(()=>{
            delete document.hidden;
            document.dispatchEvent(new Event('resume'));
            document.dispatchEvent(new Event('visibilitychange'));
        });
        const log=page.locator('#history');
        await chooser.setFiles(__dirname+'/../../web/icon-192.png');
        await page.locator('#imageRail img').waitFor();
        await log.getByText('Wake 0',{exact:true}).waitFor();
        assert.deepEqual(reads,[]);
        hold=latest;
        const fresh=page.waitForRequest(req=>req.url().includes('/messages.list.v1?') && !req.url().includes('category='),
            {timeout:3000});
        await page.evaluate(()=>{
            delete navigator.onLine;
            window.dispatchEvent(new Event('online'));
        });
        await fresh;
        await intercepted(resumed);
        assert.deepEqual(reads,[[0,1]]);
        assert(await log.getByText('Wake 0',{exact:true}).isVisible());
        latest.release();
        await log.getByText('Wake 2000',{exact:true}).waitFor();
        await page.waitForFunction(()=>active.syncing);
        stale.release();
        await page.evaluate(()=>window.oldRead);
        assert(await page.evaluate(()=>active.syncing && active.history.at(-1).text==='Wake 2000'));
        supplement.release();
        await page.waitForFunction(()=>!active.syncing);
        assert.deepEqual(reads,[[0,1],[1,4]]);
        assert.deepEqual(await page.evaluate(()=>active.history.map(item=>item.id)),rows.slice(0,5).reverse().map(item=>item.id));
        assert.equal(await draft.inputValue(),'Draft before picking a picture');
        assert.equal(await page.locator('#imageRail img').count(),1);
        assert.equal(await log.locator('.questionCard[data-state=open]').count(),1);
        assert.deepEqual(writes,[]);
        await page.waitForFunction(()=>!active.draftSaving);
        console.log('Two-hour offline picker return retained the draft and fetched one row then four');

        // A notification can itself be interrupted before its destination is known.
        hold=null;
        const view=await page.evaluate(()=>scope);
        await page.goto('about:blank');
        await page.goto(base+'/app/#'+new URLSearchParams({view,contact:point.id}));
        await intercepted(firstLookup);
        await page.waitForFunction(()=>document.querySelector('.filedCount').textContent==='0');
        unread=3;
        await page.evaluate(()=>{
            document.dispatchEvent(new Event('freeze'));
            document.dispatchEvent(new Event('resume'));
        });
        const restored=()=>[Boolean(active?.initialized && !active.syncing),document.querySelector('.filedCount').textContent];
        try {
            await page.waitForFunction(()=>active?.initialized && !active.syncing &&
                document.querySelector('.filedCount').textContent==='3',null,{timeout:2500});
        } finally {
            assert.deepEqual([lookups,...await page.evaluate(restored)],[2,true,'3']);
            lookup.release();
        }
        assert.deepEqual(await page.evaluate(()=>[active.point.id,active.point.name]),[point.id,point.name]);
        assert.deepEqual(await page.evaluate(()=>active.history.map(item=>item.id)),rows.slice(0,5).reverse().map(item=>item.id));
        assert.equal(await draft.inputValue(),'Draft before picking a picture');
        assert.equal(await page.locator('#imageRail img').count(),1);
        assert.equal(await log.locator('.questionCard[data-state=open]').count(),1);
        assert.deepEqual(writes,[]);
        assert.deepEqual(errors,[]);
        console.log('Interrupted notification recovered the exact draft, five rows and filed badge');
        hideNext=true;
        await page.goto('about:blank');
        await page.goto(base+'/app/#'+new URLSearchParams({view,contact:point.id}));
        await intercepted(hiddenLookup);
        await page.evaluate(()=>{
            Object.defineProperty(document,'hidden',{configurable:true,value:true});
            document.dispatchEvent(new Event('visibilitychange'));
        });
        hiddenReleased.release();
        await page.waitForFunction(()=>restoring===null);
        assert.deepEqual(await page.evaluate(()=>[!!active,pendingDestination,history.state.contact]),[false,point.id,point.id]);
        assert.deepEqual(writes,[]);
        await page.evaluate(()=>{
            delete document.hidden;
            document.dispatchEvent(new Event('visibilitychange'));
        });
        await page.waitForFunction(id=>active?.point.id===id && active.initialized && !active.syncing,point.id);
        assert.equal(lookups,3);
        assert.deepEqual(errors,[]);
        console.log('A hidden notification destination waited for the visible visit');
    } finally {hiddenReleased.release();lookup.release();stale.release();latest.release();supplement.release();await page.close();}
}
