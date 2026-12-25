// @author Florent HAZARD <f.hazard@sowapps.com>
const {chromium} = require(process.env.PW);
const assert = require('node:assert/strict');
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
        assert.equal(await desk.locator('#access h1').innerText(), 'Paramètres');
        assert.equal(await desk.locator('#administration').count(), 0);
        assert.equal(await phone.locator('#administration, #install, #accountTiming, nav.tabs').count(), 0);
        assert.equal(await desk.locator('#sections .personalGroup .card').getByRole('button', {name:'Obtenir un code'}).count(), 1);
        await phone.getByText(/ouvre (?:les )?Paramètres/).waitFor();
        const click = (p, name) => p.getByRole('button', {name, exact: true}).click();
        await click(desk, 'Obtenir un code');
        await click(desk, 'Confirmer');
        const code = await desk.locator('dialog textarea').inputValue();
        await click(desk, 'Fermer');
        await click(desk, 'Examiner la demande');
        await desk.getByText(/Aucune demande/).waitFor();
        await click(phone, 'Associer cet appareil');
        await phone.getByLabel('Code à usage unique').fill(code);
        await phone.getByLabel('Nom', {exact: true}).fill('Test phone');
        await click(phone, 'Confirmer');
        await phone.getByText(/Confirme sur/).waitFor();
        await click(desk, 'Examiner la demande');
        await desk.locator('dialog').getByText(/Test phone/).waitFor();
        await click(desk, 'Confirmer');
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
        assert.equal(await phone.locator('#access h1').innerText(), 'Paramètres');
        console.log('Personal settings available without administration, pairing kept separate');
        await phone.goto(base + '/app/');
        await phone.locator('#search').fill('private search');
        await phone.setExtraHTTPHeaders(headers('other'));
        await phone.evaluate(() => window.dispatchEvent(new Event('focus')));
        await phone.getByText('Accès indisponible').waitFor();
        assert.equal(await phone.locator('input, textarea, #rows').count(), 0);
        await desk.setExtraHTTPHeaders(headers('limited'));
        await desk.evaluate(() => window.dispatchEvent(new Event('focus')));
        await desk.getByText('Accès indisponible').waitFor();
        assert.equal(await desk.locator('dialog, #sections').count(), 0);
        assert.deepEqual(errors, []);
        console.log('Mobile enrollment and view changes passed');
    } finally { await browser.close(); }
})();
