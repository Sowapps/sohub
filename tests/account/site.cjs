// @author Florent HAZARD <f.hazard@sowapps.com>
const openScreen = require('../access/browser-open.cjs');
const {navigationMs} = require('../access/browser-policy.json');
const {chromium} = require(process.env.PW);
const assert = require('node:assert/strict');
const base = process.argv[2];
assert.match(base, /^http:\/\/127\.0\.0\.1:[0-9]+$/);
(async () => {
    const browser = await chromium.launch();
    let report;
    try {
        const ctx = await browser.newContext({locale:'en', viewport:{width:390,height:820}, serviceWorkers:'block'});
        report = require('../access/browser-health.cjs')(ctx);
        const page = await ctx.newPage();
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        page.on('console', m => { if (m.type() === 'error') console.error(m.text().slice(0,100)); });
        page.setDefaultTimeout(4500);
        const account = 'https://account.example.org';
        const hub = 'https://hub.example.org';
        // Both logical HTTPS sites are routed in-process to the disposable loopback fixture.
        await ctx.route('**/*', async route => {
            const req = route.request();
            const url = new URL(req.url());
            if (![account, hub].includes(url.origin)) return route.abort();
            const headers = await req.allHeaders();
            const response = await fetch(base + url.pathname + url.search, {
                method: req.method(), body: req.postDataBuffer() || undefined, redirect: 'manual',
                headers: {'X-Fixture-Key': process.env.SOHUB_FIXTURE_KEY, 'X-Test-Site': url.origin,
                    'Content-Type': headers['content-type'] || 'text/plain', Cookie: headers.cookie || '',
                    Origin: headers.origin || '', ...(headers['x-sohub-view'] ? {'X-SoHub-View':headers['x-sohub-view']} : {})}
            });
            if (response.status >= 400) console.error(req.method(),url.pathname,response.status,headers.origin);
            const fields = Object.fromEntries(response.headers);
            const cookies = response.headers.getSetCookie();
            if (cookies.length) fields['set-cookie'] = cookies.join('\n');
            // Chromium follows a native redirect outside the route handler. Keep
            // every hop inside the test process and reject unexpected destinations.
            if (response.status === 302 || response.status === 303) {
                await response.body?.cancel();
                const dest = new URL(fields.location, url);
                assert([hub, account].includes(dest.origin));
                return route.fulfill({status:200, headers:{'content-type':'text/html',
                    ...(cookies.length ? {'set-cookie':fields['set-cookie']} : {})},
                    body:'<script>location.replace(' + JSON.stringify(dest.href) + ')</script>'});
            }
            await route.fulfill({status:response.status, headers:fields, body:Buffer.from(await response.arrayBuffer())});
        });
        await ctx.addCookies([{name:'__Host-sohub-device', value:process.env.TEST_DEVICE, url:hub, secure:true}]);
        const login = page.locator('button[value=login]');
        await openScreen(page,hub + '/app/',login);
        assert(await page.locator('.brand').isVisible());
        assert((await page.locator('[name=email]').boundingBox()).y < 330);
        assert((await login.boundingBox()).y < 550);
        if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/account.png'});
        await login.click();
        assert.equal(await login.getAttribute('aria-busy'),null);
        await page.evaluate(()=>document.addEventListener('submit',event=>{
            window.progress = event.submitter.textContent;
            event.preventDefault();
        },{once:true}));
        await page.locator('[name=email]').fill('alex@example.org');
        await page.locator('[name=password]').fill(process.env.TEST_PASSWORD);
        await login.click();
        assert.equal(await page.evaluate(()=>window.progress),'Signing in…');
        await page.evaluate(()=>window.dispatchEvent(new Event('pageshow')));
        await page.getByText('Sign in', {exact:true}).click();
        assert.equal(await page.locator('[name=organization]').inputValue(), '');
        await page.locator('[name=organization]').selectOption({label:'Studio'});
        await page.getByText('Open', {exact:true}).click();
        await page.waitForURL(hub + '/app/',{waitUntil:'domcontentloaded',timeout:navigationMs});
        await page.locator('#directory').waitFor();
        await page.waitForFunction(() => JSON.parse(localStorage.getItem('sohub.renewed.v1'))?.[0] === document.body.dataset.scope);
        assert.equal((await ctx.cookies(account)).filter(cookie => cookie.name === '__Host-account').length,1);
        await page.evaluate(() => localStorage.setItem('sohub.list.v1','private fixture'));
        await openScreen(page,account + '/home',page.getByText('Your apps'));
        assert.equal(await page.locator('a[href="/people"] svg').count(),1);
        await openScreen(page,account + '/people',page.getByText('Add a person'));
        await page.getByText('Add a person').click();
        await page.locator('[name=organization]').selectOption({label:'Studio'});
        await page.locator('[name=name]').fill('Lee');
        await page.locator('[name=email]').fill('lee@example.org');
        await page.getByText('Create link').click();
        assert.match(await page.locator('input[readonly]').inputValue(), /^https:\/\/account\.example\.org\/invite#[a-f0-9]{64}$/);
        // Sign out the current session on the account origin. Only the application can remove its own list.
        await openScreen(page,account + '/home',page.getByText('Your apps'));
        await page.locator('form:has(input[name=session]) button[value=logout]').first().click();
        await page.waitForURL(account + '/home');
        await page.waitForFunction(() => document.querySelector('button[value=login]'));
        const site = (await ctx.storageState()).origins.find(origin => origin.origin === hub);
        assert(!site?.localStorage.some(item => item.name === 'sohub.list.v1'));
        await ctx.addCookies([{name:'__Host-sohub', value:process.env.TEST_PHONE, url:hub, secure:true, httpOnly:true}]);
        const contact = process.env.TEST_CONTACT;
        await openScreen(page,hub + '/app/#view=wrong&contact=' + contact,page.locator('#rows button').first());
        assert.equal(await page.locator('#conversation').isVisible(), false);
        await openScreen(page,hub + '/app/?open=1#view=' + process.env.TEST_VIEW + '&contact=' + contact,
            page.locator('#conversation'));
        await page.locator('#history article').filter({hasText:'Correlated test reply'}).waitFor({timeout:15000});
        // The latest reply is available before its older context. Wait for
        // both real bubbles, never a transient preview or just the quotation.
        await page.locator('#history article.outgoing > .messageBody > p').filter({hasText:'Hello from the phone'}).waitFor({timeout:15000});
        assert.equal(await page.locator('article').filter({hasText:'Correlated test reply'}).count(), 1);
        assert.equal(await page.locator('article.outgoing > .messageBody > p').filter({hasText:'Hello from the phone'}).count(), 1);
        assert.equal(await page.locator('article.incoming blockquote bdi').textContent(), 'Hello from the phone');
        assert.deepEqual(errors, []);
        console.log('Two-origin browser sign-in and invitation passed');
    } catch (error) {
        report?.('account');
        throw error;
    } finally { await browser.close(); }
})();
