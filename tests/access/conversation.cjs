// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

// Exercise layout with deterministic pages. The bridge exercise covers real receipts.
module.exports = async function conversation(context, base) {
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    const errors = [];
    page.on('pageerror', err => errors.push(err.message));
    const point = {name:'Studio', id:crypto.randomUUID(), capabilities:['text.receive.v1']};
    const rows = Array.from({length:31}, (_, i) => ({
        id:crypto.randomUUID(), contact_point_id:point.id, content:{text:'Test '+i+' '+ 'content '.repeat(14)},
        deliveries:[{state:'received'}], direction:i%2 ? 'outgoing' : 'incoming'
    }));
    const replacement = {...point,id:crypto.randomUUID()};
    let end = 30, connected = false, archived = false;
    await page.route(base+'/app/v1/**', async route => {
        const url = new URL(route.request().url());
        let result = {items:[]};
        if (connected && url.pathname.endsWith('/contacts.list.v1')) result.items = [point];
        if (url.pathname.endsWith('/messages.list.v1')) {
            if (url.searchParams.get('contact_point_id')===replacement.id) return route.fulfill({json:{result}});
            if (url.searchParams.has('cursor')) result.items = rows.slice(0,10).reverse();
            else result = {items:rows.slice(10,end).reverse(), next_cursor:'older'};
        }
        if (archived && url.searchParams.get('sessions')==='continuous') {
            if (url.pathname.endsWith('/contacts.list.v1')) result.items = [replacement,point];
            if (url.pathname.endsWith('/messages.list.v1')) result.archived_at = point.archived_at;
        }
        await route.fulfill({json:{result}});
    });
    try {
        await page.goto(base+'/app/');
        await page.getByText(copy.blank, {exact:true}).waitFor();
        await page.evaluate(() => {
            sessionStorage.setItem('sohub-connecting-'+document.body.dataset.scope, String(Date.now()-13200));
        });
        await page.reload();
        await page.getByText(/Accord reçu/).waitFor();
        await page.evaluate(() => load(false,true));
        assert.match(await page.locator('#feedback').textContent(), /Accord reçu/);
        await page.locator('#search').fill('Missing');
        await page.getByText(copy.blank, {exact:true}).waitFor();
        connected = true;
        await page.locator('#search').fill('');
        await page.locator('#rows button').filter({hasText:point.name}).click();
        const log = page.locator('#history');
        const reading = log.locator('article').filter({hasText:'Test 14 '});
        await reading.waitFor();
        for (const width of [1280, 880, 768, 360, 320]) {
            await page.setViewportSize({width, height:760});
            await page.locator('#directory').waitFor({state:width >= 1100 ? 'visible' : 'hidden'});
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth
                && document.querySelector('#draft').getBoundingClientRect().bottom <= innerHeight), true);
            if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/thread'+width+'.png'});
        }
        for (const [width, height] of [[320,460],[390,840],[360,420],[390,840],[320,760]]) {
            await page.setViewportSize({width,height});
            await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
            assert(await log.evaluate(el=>el.scrollHeight-el.clientHeight-el.scrollTop <= 2),
                'A viewport change detached the latest message');
        }
        const offset = () => reading.evaluate(row => row.getBoundingClientRect().top -
            row.parentElement.getBoundingClientRect().top);
        await reading.evaluate(row => row.scrollIntoView({block:'start'}));
        await page.waitForFunction(() => document.querySelector('#history').scrollTop > 0);
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => resolve())));
        assert(Math.abs(await offset()) <= 1);
        await log.evaluate(el=>el.scrollTop=0);
        await page.waitForFunction(()=>document.querySelector('#history').scrollTop===0);
        await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
        assert.equal(await log.locator(':scope > #older:first-child').count(),1);
        const top = await offset();
        await page.locator('#older').click();
        await log.getByText(/^Test 0 /).waitFor();
        assert(Math.abs(await offset() - top) <= 1, 'Loading older items moved the reader');
        end++;
        await page.locator('#sync').click();
        await log.getByText(/^Test 30 /).waitFor();
        assert(Math.abs(await offset() - top) <= 1, 'New messages moved the reader');
        await page.setViewportSize({width:320,height:400});
        await page.locator('#draft').fill('Long draft '.repeat(70));
        const layout = await page.evaluate(() => {
            const rect = id => document.querySelector(id).getBoundingClientRect();
            return [innerWidth >= document.documentElement.scrollWidth,
                (rect('.tabs').height === 0 || rect('#draft').bottom <= rect('.tabs').top), rect('.primary').bottom <= innerHeight,
                rect('#history').bottom <= rect('#draft').top];
        });
        assert(layout.every(Boolean), JSON.stringify(layout));
        await page.setViewportSize({width:320,height:260});
        await page.locator('#draft').evaluate(field => field.scrollIntoView({block:'end'}));
        assert(await page.evaluate(() => {
            const field = document.querySelector('#draft').getBoundingClientRect();
            const nav = document.querySelector('.tabs').getBoundingClientRect();
            return field.top >= 0 && field.bottom <= (nav.height ? nav.top : innerHeight) && nav.bottom <= innerHeight;
        }), 'Short-screen navigation covers the composer');
        await page.setViewportSize({width:360,height:720});
        archived = true;
        point.archived_at = new Date().toISOString();
        point.capabilities = [];
        await page.evaluate(()=>syncHistory(false,true));
        await page.getByText(copy.archived).waitFor();
        assert(await page.locator('#draft').isHidden());
        assert(await log.getByText(/^Test 30 /).isVisible());
        await page.locator('#back').click();
        await page.getByText(/Lecture seule · Fermée le/).waitFor();
        await page.locator('#rows button').first().click();
        await page.locator('#draft').waitFor();
        assert.equal(await page.locator('#draft').inputValue(),'');
        assert.equal(await log.locator('article').count(),0);
        assert.deepEqual(errors, []);
        console.log('Reading position and reduced French viewport passed.');
    } finally {
        await page.close();
    }
};
