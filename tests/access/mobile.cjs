// @author Florent HAZARD <f.hazard@sowapps.com>
const {chromium} = require(process.env.PW);
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');
const base = process.argv[2];
assert.match(base, /^http:\/\/127\.0\.0\.1:[0-9]+$/);
(async () => {
    const browser = await chromium.launch();
    try {
        const headers = name => ({'X-Fixture-Key': process.env.SOHUB_FIXTURE_KEY, Authorization: 'Bearer test-web-' + name});
        const errors = [];
        async function open(name, width) {
            const page = await browser.newPage({locale: 'fr-FR', viewport: {width, height: 750},
                isMobile: true, extraHTTPHeaders: headers(name)});
            page.setDefaultTimeout(20000);
            page.on('pageerror', e => errors.push(e.message));
            await page.goto(base + (name === 'limited' ? '/app/' : '/app/access'));
            return page;
        }
        const desk = await open('phone', 1024);
        const phone = await open('limited', 320);
        assert.equal(await desk.locator('#administration').count(), 0);
        assert.equal(await phone.locator('#administration, #install, #accountTiming, nav.tabs').count(), 0);
        assert.equal(await desk.locator('#sections .personalGroup .card').getByRole('button', {name:copy.pairStart}).count(), 1);
        await phone.getByText(/ouvre (?:les )?Paramètres/).waitFor();
        const click = (p, name) => p.getByRole('button', {name, exact: true}).click();
        await click(desk, copy.pairStart);
        await click(desk, copy.confirm);
        const code = await desk.locator('dialog textarea').inputValue();
        await click(desk, copy.close);
        await click(desk, copy.pairReview);
        await desk.getByText(/Aucune demande/).waitFor();
        await click(phone, copy.pairPhone);
        await phone.getByLabel(copy.pairCode).fill(code);
        await phone.getByLabel(copy.accessName, {exact: true}).fill('Test phone');
        await click(phone, copy.confirm);
        await phone.getByText(/Confirme sur/).waitFor();
        await click(desk, copy.pairReview);
        await desk.locator('dialog').getByText(/Test phone/).waitFor();
        await click(desk, copy.confirm);
        await desk.locator('.row').getByText('Test phone', {exact:true}).waitFor();
        await phone.goto(base + '/app/');
        await phone.locator('#directory').waitFor();
        const cdp = await phone.context().newCDPSession(phone);
        await cdp.send('Page.enable');
        const manifest = await cdp.send('Page.getAppManifest');
        assert.equal(JSON.parse(manifest.data).start_url, '/app/');
        assert.deepEqual(manifest.errors, []);
        await phone.waitForFunction(async () => !!(await navigator.serviceWorker.getRegistration())?.active);
        const {installabilityErrors} = await cdp.send('Page.getInstallabilityErrors');
        assert.deepEqual(installabilityErrors, []);
        await phone.goto(base + '/app/access');
        await phone.locator('#install').getByText(/Notifications indisponibles/).waitFor();
        assert.equal(await phone.locator('.personalGroup #install').count(), 1);
        console.log('Personal settings available without administration, pairing kept separate');
        await phone.goto(base + '/app/');
        await phone.locator('#search').fill('private search');
        // The privacy boundary is synchronous. A successful recheck can navigate away
        // before a Playwright locator samples the short-lived access screen.
        async function switchView(page, name, privateElements) {
            await page.setExtraHTTPHeaders(headers(name));
            const state = await page.evaluate(selector => new Promise(resolve => {
                const observer = new MutationObserver(() => {
                    const box = document.querySelector('.accessEnded');
                    if (!box) return;
                    observer.disconnect();
                    clearTimeout(timeout);
                    resolve([box.checkVisibility(), document.querySelectorAll(selector).length]);
                });
                const timeout = setTimeout(() => { observer.disconnect(); resolve(null); }, 10000);
                observer.observe(document.body, {childList:true});
                window.dispatchEvent(new Event('focus'));
            }), privateElements);
            assert.deepEqual(state, [true, 0]);
        }
        await switchView(phone, 'other', 'input, textarea, #rows');
        await switchView(desk, 'limited', 'dialog, #sections');
        await desk.locator('#directory').waitFor();
        assert.equal(await desk.locator('#sections').count(), 0);
        assert.deepEqual(errors, []);
        console.log('Mobile enrollment and view changes passed');
    } finally { await browser.close(); }
})();
