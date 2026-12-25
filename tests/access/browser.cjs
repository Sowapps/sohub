// @author Florent HAZARD <f.hazard@sowapps.com>
const { chromium } = require(process.env.PW);
const assert = require('node:assert/strict');
const base = process.argv[2];
assert.match(base, /^http:\/\/127\.0\.0\.1:[0-9]+$/);
(async () => {
    const browser = await chromium.launch();
    try {
        const context = await browser.newContext({
            locale: 'fr-FR', viewport: {width: 320, height: 760}, isMobile: true, hasTouch: true,
            extraHTTPHeaders: {'X-Fixture-Key': process.env.SOHUB_FIXTURE_KEY, Authorization: 'Bearer test-web-phone'}
        });
        if (process.env.SOHUB_REMOTE_CYCLES) {
            return await require('./remote.cjs')(context,base,Number(process.env.SOHUB_REMOTE_CYCLES));
        }
        await require('./acceptance.cjs')(context,base);
        await require('./remote.cjs')(context,base);
        await require('./warnings.cjs')(context,base);
        await require('./network.cjs')(context,base);
        await require('./force.cjs')(context,base);
        await require('./continuity.cjs')(context, base);
        await require('./parallel.cjs')(context, base);
        await require('./thread.cjs')(context, base);
        await require('./session-sheet.cjs')(context, base);
        await require('./guided.cjs')(context, base);
        await require('./lists.cjs')(context, base);
        await require('./touch.cjs')(context, base);
        await require('./resume.cjs')(context, base);
        await require('./inbox.cjs')(context, base);
        await require('./retry.cjs')(context, base);
        await require('./preferences.cjs')(context, base);
        await require('./conversation.cjs')(context, base);
        await require('./messages.cjs')(context, base);
        await require('./outbox.cjs')(context, base);
        await require('./recovery.cjs')(context, base);
        await require('./reconnect.cjs')(context, base);
        await require('./attachments.cjs')(context, base);
        const page = await context.newPage();
        page.setDefaultTimeout(5000);
        const errors = [];
        page.on('pageerror', e => { errors.push(e.message); console.error(e.message); });
        let writes = 0;
        await page.route('**/*', route => {
            if (!route.request().url().startsWith(base + '/')) return route.abort();
            if (route.request().method() === 'POST') writes++;
            return route.continue();
        });
        await page.goto(base + '/app/');
        const tabs = page.locator('nav.tabs > *');
        const labels = () => tabs.evaluateAll(nodes => nodes.map(n => n.innerText.trim()));
        assert.deepEqual(await labels(), ['Messages', 'Appareils', 'Paramètres']);
        await page.getByRole('link', {name:'Paramètres', exact:true}).click();
        await page.locator('#access').waitFor();
        assert.deepEqual(await labels(), ['Messages', 'Appareils', 'Paramètres']);
        assert.equal((await page.locator('nav.tabs [aria-current=page]').innerText()).trim(), 'Paramètres');
        assert.equal(await page.locator('#access h1').innerText(), 'Paramètres');
        const administration = page.getByRole('region', {name:'Administration'});
        const item = name => page.locator('.row').filter({hasText: name});
        const click = (region, name) => region.getByRole('button', {name, exact: true}).click();
        const confirm = () => click(page.locator('dialog'), 'Confirmer');
        const fit = async () => assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth
            && [...document.querySelectorAll('dialog[open], #access')].every(e => e.scrollWidth <= e.clientWidth)), true);
        await item("Shared").first().waitFor();
        await page.locator('#install').getByRole('heading', {name:'Notifications'}).waitFor();
        assert.deepEqual(await page.locator('.personalGroup > h2').allTextContents(),
            ['Messagerie','Quotas','Cet appareil','Appareils','Accès au compte']);
        assert.equal(await page.locator('.personalGroup > .card').count(), 5);
        // The token fixture has no browser device name and must not invent one.
        assert.equal(await page.locator('#install .current').count(), 0);
        assert.equal(await page.locator('.tabs [aria-current] svg path').count(), 1);
        assert.equal(await administration.locator('#adminTitle svg').count(), 1);
        assert.equal(await administration.locator('.personalGroup').count(), 0);
        await administration.getByRole('button', {name:'Enrôler un hôte', exact:true}).waitFor();
        await administration.getByText('Inscriptions', {exact:true}).waitFor();
        await administration.getByRole('heading', {name:'Membres', exact:true}).waitFor();
        await page.locator('#sections').getByRole('button', {name:'Créer un jeton'}).waitFor();
        await page.locator('#sections').getByText('Mobile', {exact:true}).waitFor();
        assert.equal(await page.locator('#sections').getByText('Shared', {exact:true}).count(), 0);
        assert.equal(await administration.locator('#install').count(), 0);
        assert.equal(await administration.getByRole('button', {name:'Créer un jeton'}).count(), 0);
        console.log('Personal settings and authorized administration grouped separately');
        for (const width of [1280, 860, 768, 360, 320]) {
            await page.setViewportSize({width, height:760});
            await fit();
            const shell = await page.locator('.shell').boundingBox();
            assert.equal(shell.width, Math.min(width, width >= 860 ? 1184 : 660));
            if (width < 860) assert(await administration.locator('.actions').evaluateAll(groups => groups.every(group => {
                const buttons = [...group.children].map(node => node.getBoundingClientRect());
                return buttons.every(rect => buttons.some(other => other !== rect && other.top === rect.top)
                    || Math.abs(rect.width - group.getBoundingClientRect().width) < 1);
            })), 'A solitary action fills its line even when sibling buttons wrap');
            if (process.env.SOHUB_TEST_SHOTS) await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/access'+width+'.png'});
        }
        if (process.env.SOHUB_TEST_SHOTS) {
            await administration.evaluate(node => node.scrollIntoView());
            await page.screenshot({path:process.env.SOHUB_TEST_SHOTS+'/administration320.png'});
        }
        await click(item('Shared'), 'Retirer');
        await fit();
        await click(page, 'Annuler');
        assert.equal(writes, 0);
        await click(item('Vous'), 'Rétrograder en membre');
        await confirm();
        await page.getByText('Garde au moins un administrateur actif.', {exact: true}).waitFor();
        await click(item(/^Membre/), 'Suspendre');
        await confirm();
        await click(item('Suspendu'), 'Réactiver');
        await confirm();
        await click(item(/^Membre/), 'Nommer administrateur');
        await confirm();
        await page.getByRole('button', {name: 'Rétrograder en membre'}).nth(1).waitFor();
        await fit();
        await click(item('Inscriptions'), 'Verrouiller');
        await confirm();
        await click(item('Inscriptions'), 'Déverrouiller');
        await confirm();
        await item('Inscriptions').getByText('Ouvert').waitFor();
        await click(item('Shared'), 'Enrôler un hôte');
        await page.getByLabel('Nom', {exact: true}).fill('Test client');
        const expiry = new Date(Date.now() + 1800000).toISOString().slice(0, 16);
        await page.locator('[type=datetime-local]').fill(expiry);
        await confirm();
        await page.locator('textarea').waitFor();
        assert.equal(/^sh_[0-9a-f]{64}$/.test(await page.locator('textarea').inputValue()), true);
        await fit();
        await click(page, 'Fermer');
        await page.locator('textarea').waitFor({state: 'detached'});
        await click(page, 'Créer un jeton');
        await page.getByLabel('Nom', {exact: true}).fill('Mobile inventory');
        await page.locator('[type=datetime-local]').fill(expiry);
        const submit = page.getByRole('button', {name: 'Confirmer'});
        assert.equal(await submit.isDisabled(), true);
        await page.getByRole('checkbox', {name: /Shared/}).check();
        await page.getByLabel('Autorisation').selectOption('contacts.list.v1');
        await page.getByRole('checkbox', {name: /Same name/}).waitFor();
        assert.equal(await submit.isDisabled(), true);
        await page.getByLabel('Autorisation').selectOption('devices.list.v1');
        await page.getByRole('checkbox', {name: /Shared/}).check();
        await fit();
        await confirm();
        await page.locator('textarea').waitFor();
        await click(page, 'Fermer');
        await item('Mobile inventory').getByText(/Jamais utilisé/).waitFor();
        await click(item('Mobile inventory'), 'Révoquer');
        await confirm();
        await item('Mobile inventory').waitFor({state: 'detached'});
        await click(item('Shared'), 'Retirer');
        await confirm();
        await page.getByText('Modification enregistrée.').waitFor();
        await item('Mobile').waitFor();
        assert.equal(await item('Shared').count(), 0);
        const idle = await page.context().newPage();
        await idle.goto(base + '/app/access');
        await idle.getByText('Mobile', {exact: true}).waitFor();
        await click(item('Mobile'), 'Retirer');
        await confirm();
        await page.getByText('Accès indisponible').waitFor();
        await idle.getByText('Accès indisponible').waitFor({timeout: 7500});
        assert.equal((await page.reload()).status(), 403);
        assert.deepEqual(errors, []);
        console.log('Mobile access checks passed.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
