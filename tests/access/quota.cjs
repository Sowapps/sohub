// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

// Two pages of one browser see the same synthetic reading at the same time.
// The server has already established the thresholds. No real account is read.
module.exports = async function quota(browser) {
    const context = await browser.newContext({locale:'fr-FR', viewport:{width:320,height:740}});
    const errors = [];
    const scope = crypto.randomUUID();
    const stamp = Math.floor(Date.now()/1000);
    const renewal = Math.ceil(stamp/7200)*7200 + 3600;
    const initial = {provider:'claude',account:'Example',minutes:300,known:true,observed:stamp,
        remaining:19,threshold:20,renews:renewal-1};
    const notice = page => page.locator('#quotaNotice');
    const start = async () => {
        const page = await context.newPage();
        page.setDefaultTimeout(5000);
        page.on('pageerror', e=>errors.push(e.message));
        await page.goto('https://quota.example/');
        await page.evaluate(({scope,copy})=>{
            Object.assign(document.body.dataset,{scope,copy:JSON.stringify(copy)});
            window.readings = [];
            window.fetch = async path=>{
                if (path!=='/app/quota') throw Error('Unexpected request');
                const readings = window.readings;
                return {status:200,headers:new Headers(),json:async()=>({readings})};
            };
        },{scope,copy:require('../../web/locales/fr.json')});
        await page.addStyleTag({path:__dirname+'/../../web/quota.css'});
        await page.addScriptTag({path:__dirname+'/../../web/foreground.js'});
        await page.addScriptTag({path:__dirname+'/../../web/quota.js'});
        return page;
    };
    const read = async (page,rows) => page.evaluate(async rows=>{
        window.readings = rows;
        document.dispatchEvent(new Event('visibilitychange'));
        // Let the same-origin quota lock finish before counting notices.
        await new Promise(resolve=>setTimeout(resolve,0));
        await navigator.locks.request('sohub.quota.v1/'+document.body.dataset.scope,()=>{});
    },rows);
    try {
        await context.route('**/*',route=>route.fulfill({contentType:'text/html',body:
            '<!doctype html><html lang="fr"><body><section id="quota"><span class="quotaEmpty"></span><div class="quotaList"></div></section></body></html>'}));
        const pages = await Promise.all([start(),start()]);
        const both = async row => {
            await Promise.all(pages.map(page=>read(page,[row])));
            return Promise.all(pages.map(page=>notice(page).count()));
        };
        const counts = await both(initial);
        assert.equal(counts[0]+counts[1],1);
        const first = pages[counts.indexOf(1)];
        const second = pages[counts.indexOf(0)];
        await read(second,[{...initial,remaining:9,threshold:10}]);
        await read(first,[{...initial,remaining:9,threshold:10}]);
        assert.equal(await notice(first).count(),0);
        assert.equal(await notice(second).count(),1);
        await notice(second).locator('button').click();
        // Two seconds apart across a rounding boundary is still the same period.
        let row = {...initial,remaining:9,threshold:10,renews:renewal+1};
        assert.deepEqual(await both(row),[0,0]);
        for (const threshold of [5,1]) {
            row = {...row,threshold,remaining:threshold};
            await read(first,[row]);
            assert.equal(await notice(first).count(),1);
            assert.match(await notice(first).innerText(),/Claude : reste/);
            assert((await notice(first).boundingBox()).height <= 56);
            await notice(first).locator('button').click();
            assert.deepEqual(await both(row),[0,0]);
        }
        row = {...row,remaining:0};
        assert.deepEqual(await both(row),[0,0]);
        const card = first.locator('#quota');
        assert.match(await card.innerText(),/Quota épuisé/);
        row = {...row,renews:renewal+18000};
        await read(first,[row]);
        assert.match(await notice(first).innerText(),/Quota épuisé/);
        await read(first,[{...row,remaining:0.01}]);
        assert.match(await card.innerText(),/< 0,1/);
        assert.doesNotMatch(await notice(first).innerText(),/épuisé/);
        await read(first,[{...row,observed:stamp-1800}]);
        assert.match(await notice(first).innerText(),/Reste inconnu.*Relevé ancien/s);
        assert.doesNotMatch(await card.innerText(),/épuisé/);
        await read(first,[{...row,renews:stamp-5}]);
        assert.match(await notice(first).innerText(),/Reste inconnu.*Renouvelé/s);
        await read(first,[{...row,renews:null,threshold:null}]);
        assert.match(await card.innerText(),/Quota épuisé.*Renouvellement inconnu/s);
        assert.equal(await notice(first).count(),0);
        await read(first,[]);
        assert.equal(await card.locator('section').count(),0);
        // Age on the screen even when the network delivers no new sample.
        await first.clock.install({time:new Date(stamp*1000)});
        const aging = {...row,observed:stamp-1490,renews:renewal+36000};
        await read(first,[aging]);
        assert.match(await notice(first).innerText(),/Quota épuisé/);
        await first.clock.fastForward(11000);
        assert.match(await notice(first).innerText(),/Reste inconnu.*Relevé ancien/s);
        assert.doesNotMatch(await card.innerText(),/épuisé/);
        assert.deepEqual(errors,[]);
        console.log('Concurrent quota notices, drift, thresholds, exhaustion, renewal and unknown readings passed.');
    } finally { await context.close(); }
};
