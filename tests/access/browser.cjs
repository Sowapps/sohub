// @author Florent HAZARD <f.hazard@sowapps.com>
const { chromium } = require(process.env.PW);
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');
const base = process.argv[2];
assert.match(base, /^http:\/\/127\.0\.0\.1:[0-9]+$/);
(async () => {
    const spoken = process.env.SOHUB_SPOKEN_FIXTURE === '1';
    const options = spoken ? require('./dictate.cjs').launchOptions(process.env.SOHUB_SPEECH_SOUND) : {};
    const browser = await chromium.launch(options);
    try {
        const newContext = (locale='fr-FR') => browser.newContext({
            locale, viewport: {width: 320, height: 760}, isMobile: true, hasTouch: true,
            extraHTTPHeaders: {'X-Fixture-Key': process.env.SOHUB_FIXTURE_KEY, Authorization: 'Bearer test-web-phone'}
        });
        if (spoken) {
            const standalone = await browser.newContext({locale:'fr-FR',hasTouch:true,isMobile:true});
            const report = require('./browser-health.cjs')(standalone);
            try {
                await require('./forms-r27.cjs')(standalone);
            } catch (error) {
                report('standalone',error);
                throw error;
            } finally {
                await standalone.close();
            }
        }
        const context = await newContext();
        if (process.env.SOHUB_BROWSER_ONLY==='launch-live') {
            const report = require('./browser-health.cjs')(context);
            try { return await require('./launch-live.cjs')(context,base); }
            catch (error) { report('launch-live',error); throw error; }
        }
        if (process.env.SOHUB_REMOTE_CYCLES) {
            return await require('./remote.cjs')(context,base,Number(process.env.SOHUB_REMOTE_CYCLES));
        }
        // Independent parts, each with its own context. SOHUB_BROWSER_PART=2/3 runs one share of them, the last one with the journey below.
        const parts = ['acceptance', 'remote', 'warnings', 'network', 'force', 'continuity', 'parallel', 'thread', 'session-sheet', 'peers', 'offer', 'guided', 'lists', 'touch', 'steady', 'dictate', 'phone', 'resume', 'inbox', 'retry', 'preferences', 'conversation', 'messages', 'outbox', 'recovery', 'reconnect', 'attachments'];
        parts.push('recent','thread-drawer','recent-window','wake-queue');
        parts.push('archives','burst','session-control','review-plan','named-action');
        parts.push('pending-menu','trees');
        parts.push('geometry','quota-gauge','receipt-send','foreground');
        parts.push('terminal-live','terminal-draft');
        parts.push('warm-recent','locations','forms-r27');
        parts.push('actions','task-handoff');
        parts.push('form-resources','launch-structure','continuations');
        parts.push('device-profile','reactions','boreal','theme','folder-runs','shared-text','preload-navigation');
        const [share, of] = (process.env.SOHUB_BROWSER_PART || '1/1').split('/').map(Number);
        assert(share >= 1 && share <= of && of <= 6);
        parts.push('android-transfer');
        parts.push('ongoing','lots');
        parts.push('links','terminal-permission','reception-ui');
        parts.push('device-guides','responsiveness');
        parts.push('chat-documents','message-recovery');
        const selected = process.env.SOHUB_BROWSER_ONLY?.split(',');
        if (selected) assert(selected.every(name=>parts.includes(name)),'Unknown browser case');
        for (const [index, name] of parts.entries()) {
            if (selected ? !selected.includes(name) : of > 1 && index % of !== share-1) continue;
            const begun = Date.now();
            // Playwright's simulated clock spans all pages in a context. A terminal
            // retry test must not expire the next scenario's approval request.
            const isolated = await newContext();
            const report = require('./browser-health.cjs')(isolated);
            try {
                const scenario = require('./'+name+'.cjs');
                if (name==='dictate' && spoken) await scenario(isolated, base, {fixtureBrowser:browser});
                else await scenario(isolated, base, name==='message-recovery' ? newContext : undefined);
            } catch (error) {
                report(name,error);
                throw error;
            } finally {
                await isolated.close();
            }
            console.log('Part '+name+' '+((Date.now()-begun)/1000).toFixed(1)+' s');
        }
        if (share !== of || process.env.SOHUB_BROWSER_ONLY) return;
        const page = await context.newPage();
        page.setDefaultTimeout(20000);
        const errors = [];
        page.on('pageerror', e => { errors.push(e.message); console.error(e.message); });
        const writes = [];
        await page.route('**/*', route => {
            if (!route.request().url().startsWith(base + '/')) return route.abort();
            if (route.request().method() === 'POST') writes.push(new URL(route.request().url()).pathname);
            return route.continue();
        });
        await page.goto(base + '/app/');
        const tabs = page.locator('nav.tabs > *');
        const labels = () => tabs.evaluateAll(nodes => nodes.map(n => n.innerText.trim()));
        await page.getByRole('link', {name:copy.settings, exact:true}).click();
        await page.locator('#access').waitFor();
        const administration = page.getByRole('region', {name:copy.administration});
        const item = name => page.locator('.row').filter({hasText: name});
        const click = (region, name) => region.getByRole('button', {name, exact: true}).click();
        const confirm = () => click(page.locator('dialog'), copy.confirm);
        const fit = async () => assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth
            && [...document.querySelectorAll('dialog[open], #access')].every(e => e.scrollWidth <= e.clientWidth)), true);
        await item("Shared").first().waitFor();
        await page.locator('#install').getByRole('heading', {name:copy.notifications}).waitFor();
        assert.deepEqual(await page.locator('.personalGroup > h2').allTextContents(),
            [copy.messaging,copy.quota,copy.thisDevice,copy.devices,copy.accountAccess]);
        const cards = page.locator('.personalGroup > .card:visible');
        const expected = ['accountTiming','quota','install','browserLinks',copy.devices,copy.accountAccess];
        assert.deepEqual(await cards.evaluateAll(nodes=>nodes.map(node=>
            node.id || node.parentElement.querySelector('h2').textContent)),expected);
        await page.locator('#browserLinks').getByRole('switch',{name:copy.browserLinks}).waitFor();
        // The token fixture has no browser device name and must not invent one.
        assert.equal(await page.locator('#install .current').count(), 0);
        assert.equal(await page.locator('.tabs [aria-current] svg path').count(), 1);
        assert.equal(await administration.locator('#adminTitle svg').count(), 1);
        assert.equal(await administration.locator('.personalGroup').count(), 0);
        await administration.getByRole('button', {name:copy.enroll, exact:true}).waitFor();
        await administration.getByText(copy.registrations, {exact:true}).waitFor();
        await administration.getByRole('heading', {name:copy.members, exact:true}).waitFor();
        await page.locator('#sections').getByRole('button', {name:copy.createToken}).waitFor();
        await page.locator('#sections').getByText('Mobile', {exact:true}).waitFor();
        assert.equal(await page.locator('#sections').getByText('Shared', {exact:true}).count(), 0);
        assert.equal(await administration.locator('#install').count(), 0);
        assert.equal(await administration.getByRole('button', {name:copy.createToken}).count(), 0);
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
        await click(item('Shared'), copy.removeSaved);
        await fit();
        await click(page, copy.cancel);
        assert(writes.includes('/app/device-profile'), 'Device reports are independent of administrative changes');
        assert.deepEqual(writes.filter(path => path !== '/app/device-profile'), []);
        await click(item(copy.outgoing), copy.demote);
        await confirm();
        await page.getByText(copy.preserve, {exact: true}).waitFor();
        await click(item(/^Membre/), copy.suspend);
        await confirm();
        await click(item(copy.suspended), copy.restore);
        await confirm();
        await click(item(/^Membre/), copy.promote);
        await confirm();
        await page.getByRole('button', {name: copy.demote}).nth(1).waitFor();
        await fit();
        await click(item(copy.registrations), copy.lock);
        await confirm();
        await click(item(copy.registrations), copy.unlock);
        await confirm();
        await item(copy.registrations).getByText(copy.open).waitFor();
        await click(item('Shared'), copy.enroll);
        await page.getByLabel(copy.accessName, {exact: true}).fill('Test client');
        const expiry = new Date(Date.now() + 1800000).toISOString().slice(0, 16);
        await page.locator('[type=datetime-local]').fill(expiry);
        await confirm();
        await page.locator('textarea').waitFor();
        assert.equal(/^sh_[0-9a-f]{64}$/.test(await page.locator('textarea').inputValue()), true);
        await fit();
        await click(page, copy.close);
        await page.locator('textarea').waitFor({state: 'detached'});
        await click(page, copy.createToken);
        await page.getByLabel(copy.accessName, {exact: true}).fill('Mobile inventory');
        await page.locator('[type=datetime-local]').fill(expiry);
        const submit = page.getByRole('button', {name: copy.confirm});
        assert.equal(await submit.isDisabled(), true);
        await page.getByRole('checkbox', {name: /Shared/}).check();
        await page.getByLabel(copy.operation).selectOption('contacts.list.v1');
        await page.getByRole('checkbox', {name: /Same name/}).waitFor();
        assert.equal(await submit.isDisabled(), true);
        await page.getByLabel(copy.operation).selectOption('devices.list.v1');
        await page.getByRole('checkbox', {name: /Shared/}).check();
        await fit();
        await confirm();
        await page.locator('textarea').waitFor();
        await click(page, copy.close);
        await item('Mobile inventory').getByText(/Jamais utilisé/).waitFor();
        await click(item('Mobile inventory'), copy.withdraw);
        await confirm();
        await item('Mobile inventory').waitFor({state: 'detached'});
        await click(item('Shared'), copy.removeSaved);
        await confirm();
        await page.getByText(copy.saved).waitFor();
        await item('Mobile').waitFor();
        assert.equal(await item('Shared').count(), 0);
        const idle = await page.context().newPage();
        await idle.goto(base + '/app/access');
        await idle.getByText('Mobile', {exact: true}).waitFor();
        await click(item('Mobile'), copy.removeSaved);
        await confirm();
        await page.locator('.accessEnded').waitFor();
        await idle.locator('.accessEnded').waitFor({timeout: 7500});
        assert.equal((await page.reload()).status(), 403);
        assert.deepEqual(errors, []);
        console.log('Mobile access checks passed.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
