// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

// Directory filters by server then project folder, over the loaded pages only.
module.exports = async function locations(context, base) {
    const page = await context.browser().newPage({locale:'fr-FR', viewport:{width:320,height:720}, hasTouch:true,
        extraHTTPHeaders:{'X-Fixture-Key':process.env.SOHUB_FIXTURE_KEY, Authorization:'Bearer test-web-phone'}});
    page.setDefaultTimeout(20000);
    const errors = [], shots = process.env.SOHUB_TEST_SHOTS;
    page.on('pageerror', e => { errors.push(e.message); console.error(e.message); });
    const later = new Date(Date.now()+3600000).toISOString();
    const session = (name,server,project,state='idle') => ({name,id:crypto.randomUUID(),
        capabilities:['text.receive.v1','sync.session.v1'],session_until:later,
        activity:{client:'claude',server,project,state,observed_at:new Date().toISOString()}});
    const first = [session('Alpha','Atlas','Sample'), session('Beta','Atlas','Journal'), session('Gamma','Orion','Journal','offline')];
    const second = [session('Delta','Nova','Deep')];
    let catalogue = [], writes = [], fresh = true, lifetime = 60;
    await page.route(base+'/app/agents', route => {
        if (route.request().method() === 'POST') {
            writes.push(route.request().postData());
            catalogue[0].state = 'pending';
            return route.fulfill({status:204});
        }
        return route.fulfill({json:{fresh, expires_in:fresh ? lifetime : 0, items:catalogue}});
    });
    await page.route(base+'/app/quota', route => route.fulfill({json:{readings:[]}}));
    await page.route(base+'/app/v1/**', async route => {
        const url = new URL(route.request().url()), body = route.request().postDataJSON();
        let result = {items:[]};
        if (url.pathname.includes('contacts.list') && url.searchParams.get('filed') !== 'true') {
            const query = (url.searchParams.get('query') || '').toLowerCase();
            const found = items => items.filter(item => item.name.toLowerCase().includes(query));
            result = url.searchParams.get('cursor') ? {items:found(second)} : {items:found(first),next_cursor:'second'};
        } else if (url.pathname.includes('messages.list')) {
            result = {items:[],session_until:later,activity:first[0].activity};
        }
        return route.fulfill({json:{request_id:body?.request_id,result}});
    });
    const names = () => page.locator('#rows .row:visible strong').allTextContents().then(list => list.sort());
    const options = id => page.locator(id+' option').evaluateAll(list => list.map(item => item.value));
    const box = page.locator('#placeFilter'), status = page.locator('#placeStatus');
    const server = page.locator('#placeServer'), project = page.locator('#placeProject');
    const refresh = () => page.evaluate(() => reload());
    try {
        await page.goto(base+'/app/');
        await box.waitFor();
        assert.equal(await box.getAttribute('open'), null, 'Collapsed at first');
        assert.equal(await status.innerText(), '');
        await box.locator('summary').click();
        for (const width of [320,390,1024]) {
            await page.setViewportSize({width,height:720});
            for (const control of [server,project,page.locator('#placeReset'),box.locator('summary')]) {
                assert((await control.boundingBox()).height >= 44, 'Touch size at '+width);
            }
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'No overflow at '+width);
            if (shots) await page.screenshot({path:shots+'/locations'+width+'.png'});
        }
        await page.setViewportSize({width:390,height:720});

        // Counterexample: an unloaded server is not offered, and the limit is said.
        assert.deepEqual(await options('#placeServer'), ['','Atlas','Orion']);
        assert.equal(await status.innerText(), copy.placePartial);

        await server.selectOption('Atlas');
        assert.deepEqual(await names(), ['Alpha','Beta']);
        assert.deepEqual(await options('#placeProject'), ['','Journal','Sample']);
        assert(await page.locator('#conversation').isHidden(), 'Choosing opens nothing');
        await project.selectOption('Sample');
        assert.deepEqual(await names(), ['Alpha']);

        // A project absent from the next server goes back to All. A shared one stays.
        await server.selectOption('Orion');
        assert.equal(await project.inputValue(), '');
        assert.deepEqual(await names(), ['Gamma']);
        assert.notEqual(await page.locator('#rows .row:visible .sessionState').innerText(), '', 'State of an unavailable session');
        await project.selectOption('Journal');
        await server.selectOption('Atlas');
        assert.equal(await project.inputValue(), 'Journal');
        assert.deepEqual(await names(), ['Beta']);

        // Search and filter combine. No match is stated, with a way to look further.
        await page.locator('#search').fill('alpha');
        await page.waitForFunction(text => document.querySelector('#placeStatus').textContent === text, copy.placeMore);
        assert.deepEqual(await names(), []);
        await page.locator('#search').fill('');
        await page.waitForFunction(() => document.querySelectorAll('#rows .row').length === 3);
        assert.deepEqual(await names(), ['Beta']);

        // Options wait while a select has focus, the rows still follow the refresh.
        await server.focus();
        first.push(session('Epsilon','Lyra','Sample'));
        first[1].activity.server = 'Orion';
        await refresh();
        assert.deepEqual(await options('#placeServer'), ['','Atlas','Orion']);
        assert.equal(await server.inputValue(), 'Atlas');
        assert.equal(await server.evaluate(node => document.activeElement === node), true);
        assert.deepEqual(await names(), []);
        await server.evaluate(node => node.blur());
        await page.waitForFunction(() => document.querySelector('#placeServer').options.length === 4);
        assert.equal(await server.inputValue(), 'Atlas', 'The choice is never replaced');

        await page.locator('#placeReset').click();
        assert.deepEqual(await names(), ['Alpha','Beta','Epsilon','Gamma']);
        assert(await page.locator('#placeReset').isDisabled());

        // Positive path: the appended page is offered and filtered, then the session opens.
        await page.locator('#more').click();
        await page.locator('#rows .row').filter({hasText:'Delta'}).waitFor();
        await server.selectOption('Nova');
        await project.selectOption('Deep');
        assert.deepEqual(await names(), ['Delta']);
        assert.equal(await status.innerText(), '');
        await page.locator('#rows .row:visible').click();
        await page.locator('#conversation').waitFor();
        await page.locator('#back').click();
        await box.waitFor();
        assert.equal(await server.inputValue(), 'Nova');
        await page.locator('#rows .row:visible').filter({hasText:'Delta'}).waitFor();

        // The authorized directory also works without loaded rows. A start is distinct from a link.
        catalogue = [{id:'a'.repeat(32),label:'Studio Codex',server:'Summit',project:'Studio',state:'stopped'},
            {id:'b'.repeat(32),label:'Other Codex',server:'Summit',project:'Other',state:'stopped'}];
        await page.locator('#placeReset').click();
        await page.locator('#search').fill('Missing');
        await page.waitForFunction(() => !document.querySelector('#rows .row'));
        const update = () => page.evaluate(() => window.dispatchEvent(new Event('online')));
        await update();
        await server.selectOption('Summit');
        await project.selectOption('Studio');
        const cards = page.locator('#folderAgents article');
        await cards.filter({hasText:'Studio Codex'}).waitFor();
        assert.equal(await cards.count(), 1);
        const action = cards.locator('button');
        assert.equal(await action.innerText(), copy.folderStart);
        await action.evaluate(button => { button.click(); button.click(); });
        await page.locator('#folderAgents [data-state="pending"]').waitFor();
        assert.deepEqual(writes, ['a'.repeat(32)]);
        assert(await action.isDisabled());
        catalogue[0] = {...catalogue[0], state:'running', id:'c'.repeat(32)};
        await update();
        await page.locator('#folderAgents [data-state="running"]').waitFor();
        assert.equal(await action.innerText(), copy.folderCheck);
        const checkOnly = async button => {
            const response = page.waitForResponse(reply => reply.url() === base+'/app/agents');
            await button.click();
            assert.equal((await response).request().method(), 'GET');
            assert.equal(writes.length, 1, 'A status check never launches an agent');
        };
        await checkOnly(action);
        assert(await page.locator('#conversation').isHidden());
        catalogue[0].state = 'unavailable';
        catalogue.push({...catalogue[0],label:'Studio Claude',id:'d'.repeat(32),state:'stopped'});
        await update();
        await page.locator('#folderAgents [data-state="unavailable"]').waitFor();
        assert.equal(await cards.last().locator('button').innerText(), copy.folderStart, 'Other profiles remain usable');
        const warning = page.locator('#folderAgents p.unreachable');
        fresh = false;
        await update();
        await warning.waitFor();
        assert.equal(await warning.innerText(), copy.folderUnreachable);
        assert.deepEqual(await cards.locator('button').allInnerTexts(), [copy.folderCheck,copy.folderCheck]);
        await checkOnly(cards.last().locator('button'));
        fresh = true;
        lifetime = 2;
        await update();
        await warning.waitFor({state:'hidden'});
        await warning.waitFor();
        await checkOnly(cards.last().locator('button'));
        lifetime = 60;
        catalogue.pop();
        catalogue[0].state = 'running';
        const linked = session('Studio Codex','Summit','Studio');
        second.push(linked);
        catalogue[0].contact = linked.id;
        await update();
        await page.locator('#folderAgents [data-state="connected"]').waitFor();
        assert(await warning.isHidden());
        assert.equal(await action.innerText(), copy.folderOpen);
        await action.evaluate(button => button.addEventListener('click', () => {
            sessions.places();
            if (!button.isConnected) throw Error('A refresh detached the agent while opening its conversation');
        }, {once:true}));
        await action.click();
        await page.locator('#conversation').waitFor();
        assert.equal(await page.evaluate(() => history.state.contact), linked.id);
        assert.equal(writes.length, 1, 'Opening the verified link never launches another session');
        assert.deepEqual(errors, []);
        console.log('Server and folder filters, refresh under focus, paging limit and selection passed.');
    } finally { await page.close(); }
};
