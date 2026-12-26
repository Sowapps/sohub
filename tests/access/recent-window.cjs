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
    let scope='original', expired=false, jumps=0;
    let release;
    const opening=new Promise(resolve=>{release=resolve;});
    await page.route(base+'/app/v1/**',async route=>{
        const url=new URL(route.request().url()), params=url.searchParams;
        let result={items:[]}, recent;
        if (url.pathname.endsWith('contacts.list.v1')) result.items=[point];
        if (url.pathname.endsWith('messages.list.v1')) {
            const start=Number(params.get('cursor')), limit=Number(params.get('limit'));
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
        const ids=async()=>page.evaluate(()=>active.history.map(row=>row.id));
        await refresh();
        assert.equal(transfers.at(-1),0);
        rows[0].deliveries[0].state='read';
        await refresh();
        assert.equal(transfers.at(-1),1);
        assert.equal(await page.evaluate(()=>active.history.at(-1).state),'read');
        for (let i=0;i<24;i++) {
            rows.unshift(message(500+i));
            await refresh();
            assert((await ids()).length<=25);
            if (!i) assert.equal((await ids()).length,6);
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
        await page.locator('#older').click();
        await page.waitForFunction(()=>active.history.length===30 && !active.syncing);
        await page.locator('#history').evaluate(log=>log.scrollTop=180);
        await page.waitForFunction(()=>active.reading);
        const anchor=(await ids())[0];
        for(let i=0;i<12;i++) rows.unshift(message(554+i));
        await refresh();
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
};
