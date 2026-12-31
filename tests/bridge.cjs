// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

// Require the next exact status. Never print an unexpected line from the driver.
async function expectStatus(lines, expected) {
    const {value, done} = await lines.next();
    assert(!done && value === expected, 'Missing or unexpected driver status. Expected '+expected);
}
module.exports = {expectStatus};
if (require.main !== module) return;

const {chromium, devices} = require(process.env.PW);
const copy = require('../web/locales/en.json');
const {spawn, execFileSync} = require('node:child_process');
const {createInterface} = require('node:readline');
const peers = require('./peers.cjs');
const e = process.env;
const hub = e.SOHUB_ORIGIN, account = e.SOHUB_ACCOUNT_ORIGIN;
const click = (p, name) => p.getByRole('button', {name, exact: true}).click();

let testPassword;
async function enroll(desk, phone) {
    const password = require('node:crypto').randomBytes(20).toString('hex');
    testPassword = password;
    await desk.goto(e.LINK);
    await desk.locator('[name=password]').fill(password);
    await click(desk, copy.confirm);
    await desk.waitForURL(account+'/sign-in');
    if (e.SOHUB_ENROLLMENT_DIR) {
        const token = await prepared(phone, password);
        await desk.goto(account+'/sign-in');
        await desk.locator('[name=email]').fill('alex@example.org');
        await desk.locator('[name=password]').fill(password);
        await click(desk, copy.signIn);
        await desk.waitForURL(account+'/home');
        return token;
    }
    for (const page of [desk, phone]) {
        await page.goto(hub+'/app/');
        await page.locator('[name=email]').fill('alex@example.org');
        await page.locator('[name=password]').fill(password);
        await click(page, copy.signIn);
        await page.waitForURL(hub+'/app/');
        if (page === desk) {
            assert.equal(await page.locator('.workspace').innerText(), 'Studio');
            assert.equal(await page.locator('a.profile[aria-label]').getAttribute('href'),account+'/home');
            assert.equal(await page.locator('a.profile svg').count(),1);
            assert.equal(await page.locator('#install, [name=organization], nav.tabs').count(), 0);
            assert(await page.locator('[name=name]').inputValue());
            await page.locator('[name=name]').fill('Computer');
            await click(page, copy.firstComputer);
            await page.locator('#directory').waitFor();
            await page.goto(hub+'/app/access');
        }
    }
    await click(desk, copy.pairStart);
    await click(desk, copy.confirm);
    const code = await desk.locator('dialog textarea').inputValue();
    await click(desk, copy.close);
    await click(phone, copy.pairPhone);
    await phone.locator('dialog input').first().fill(code);
    await phone.locator('dialog input').last().fill('Telephone');
    await click(phone, copy.confirm);
    await phone.getByText(/Confirm on your registered device/).waitFor();
    await click(desk, copy.pairReview);
    await desk.locator('dialog').getByText(/Telephone/).waitFor();
    await click(desk, copy.confirm);
    await desk.locator('.row').getByText('Telephone', {exact:true}).waitFor();
    await phone.goto(hub+'/app/access');
    await click(phone, copy.enrollNew);
    await phone.locator('dialog input').first().fill('Build host');
    await phone.locator('[type=datetime-local]').fill(new Date(Date.now()+3600000).toISOString().slice(0,16));
    await click(phone, copy.confirm);
    const token = await phone.locator('dialog textarea').inputValue();
    assert(/^sh_[a-f0-9]{64}$/.test(token));
    await click(phone, copy.close);
    await phone.goto(hub+'/app/');
    await phone.locator('#directory').waitFor();
    // Exercise the real front controller. A form resource prefix must never intercept static assets.
    assert(await phone.evaluate(()=>Boolean(window.SoHubFormSchema && window.SoHubFilePicker && window.SoHubDrafts
        && window.SoHubForms && window.SoHubContinuations
        && [...document.styleSheets].some(sheet=>sheet.href?.includes('/app/form-files.css?')))));
    console.log('Isolated account, two sign-ins, pairing, approval and host enrollment passed');
    return token;
}

async function prepared(phone, password) {
    const [actor, org] = execFileSync('psql', ['-XAtc', 'SELECT actor_id, organization_id FROM membership'],
        {encoding:'utf8'}).trim().split('|');
    const offer = (owner) => spawn('php', ['scripts/offer.php', owner, org, 'Temporary agent',
        new Date(Date.now()+3600000).toISOString().slice(0,19)+'Z'], {stdio:['pipe','pipe','pipe']});
    const other = offer(crypto.randomUUID());
    const waiting = async (command) => {
        const status = createInterface({input:command.stderr})[Symbol.asyncIterator]();
        assert.equal((await status.next()).value, 'Waiting for device approval.');
    };
    await waiting(other);
    let command;
    try {
        await phone.goto(hub+'/app/');
        await phone.locator('[name=email]').fill('alex@example.org');
        await phone.locator('[name=password]').fill(password);
        await click(phone, copy.signIn);
        await phone.waitForURL(hub+'/app/');
        assert.match(await phone.locator('[name=name]').inputValue(), /Android/);
        assert.equal(await phone.locator('.workspace').innerText(),'Studio');
        assert.equal(await phone.locator('[name=organization]').count(),0);
        assert.equal(await phone.locator('a.profile[aria-label]').getAttribute('href'),account+'/home');
        assert.equal(await phone.locator('a.profile svg').count(),1);
        assert.equal(await phone.locator('#install, #connection').count(), 0);
        await click(phone, copy.firstComputer);
        await phone.locator('#directory').waitFor();
        assert.equal(await phone.locator('#connection').count(), 0);
        command = offer(actor);
        await waiting(command);
        const output = createInterface({input:command.stdout})[Symbol.asyncIterator]();
        await phone.reload();
        const card = phone.locator('#connection');
        await card.getByText('Temporary agent').waitFor();
        const id = await card.locator('button').getAttribute('value');
        const approve = (key, stale) => phone.evaluate(async ([value, stale]) =>
            (await fetch('/app/connect', {method:'POST', headers:{'X-SoHub-View':stale ? 'wrong' : document.body.dataset.scope},
                body:value})).status, [key, stale]);
        assert.equal(await approve(id, true), 403);
        assert.equal(await approve(crypto.randomUUID(), false), 403);
        let release;
        const gate = new Promise(resolve=>{ release=resolve });
        await phone.route(hub+'/app/connect',async route=>{await gate;await route.continue()},{times:1});
        // The announced default is continuous. This journey later enables sharing itself.
        const sharing = card.locator('.offerSharing select');
        assert.equal(await sharing.locator('option:checked').innerText(),copy.shareDefault);
        await sharing.selectOption('explicit');
        await click(phone, copy.linkSession);
        await card.getByText(copy.serverWaiting).waitFor();
        assert(await card.locator('button').isDisabled());
        release();
        await card.waitFor({state:'detached'});
        const token = (await output.next()).value;
        assert(/^sh_[a-f0-9]{64}$/.test(token));
        assert.equal(await approve(id, false), 403);
        assert(!await phone.content().then(html => html.includes(token)));
        console.log('Prepared host, Android first registration, wrong owner, stale view, wrong offer and replay passed');
        return token;
    } finally {
        other.kill();
        command?.kill();
    }
}

async function checkPwa(phone) {
    await phone.waitForFunction(async () => !!(await navigator.serviceWorker.getRegistration())?.active);
    const manifest = await phone.evaluate(async () => {
        const response = await fetch(document.querySelector('link[rel=manifest]').href);
        const config = await response.json();
        for (const icon of config.icons) {
            const image = new Image();
            image.src = icon.src;
            await image.decode();
            if (icon.sizes !== image.width+'x'+image.height) throw new Error('Icon size');
        }
        return config;
    });
    assert.equal(manifest.display, 'standalone');
    assert.equal(manifest.start_url, '/app/');
    assert.equal(manifest.scope, '/app/');
    assert.equal(manifest.icons.length, 2);
    const cdp = await phone.context().newCDPSession(phone);
    await cdp.send('Page.enable');
    const report = await cdp.send('Page.getInstallabilityErrors');
    assert.deepEqual(report.installabilityErrors, []);
    assert.notEqual(await phone.evaluate(() => Notification.permission), 'granted');
    console.log('Active service worker, manifest, icons and Chromium installability passed');
}

async function checkViewport(phone, width, height, expectEnd = true) {
    await phone.setViewportSize({width, height});
    await phone.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(() => resolve()))));
    const metrics = await phone.evaluate(() => {
        const log = document.querySelector('#history');
        const rect = selector => document.querySelector(selector).getBoundingClientRect();
        return {
            width: document.documentElement.scrollWidth,
            draft: rect('#draft').bottom, send: rect('.primary').bottom,
            top: rect('#draft').top, nav: rect('.tabs').height ? rect('.tabs').top : innerHeight,
            log: log.clientHeight, end: log.scrollHeight - log.clientHeight - log.scrollTop,
            height: innerHeight, body: document.documentElement.scrollHeight
        };
    });
    assert(metrics.width <= width && metrics.top >= 0 && metrics.log >= 60
        && Math.max(metrics.send, metrics.draft) <= Math.min(height, metrics.nav)
        && (!expectEnd || metrics.end <= 2), JSON.stringify(metrics));
}

async function checkNotification(phone) {
    const {view, contact} = await phone.evaluate(() => ({view:document.body.dataset.scope,
        contact:document.querySelector('#binding .identifier').title}));
    const target = phone.context();
    const open = async scope => {
        const page = await target.newPage();
        await page.goto(hub+'/app/#'+new URLSearchParams({view:scope,contact}));
        assert.equal(new URL(page.url()).hash, '');
        return page;
    };
    const stale = await open('different-view');
    await stale.locator('button.row').filter({hasText:'Temporary agent'}).waitFor();
    assert(await stale.locator('#conversation').isHidden());
    await stale.close();
    const current = await open(view);
    await current.locator('article.incoming').nth(2).waitFor();
    assert.equal(await current.locator('#binding .identifier').getAttribute('title'), contact);
    await checkViewport(current, 360, 460);
    await current.close();
    await phone.bringToFront();
}

const fs = require('node:fs');
const endpoint = 'https://fcm.googleapis.com/fcm/send/isolated-test';

async function enablePush(phone) {
    const context = phone.context();
    await context.grantPermissions(['notifications'], {origin:hub});
    await phone.addInitScript(endpoint => {
        PushManager.prototype.getSubscription = async () => null;
        PushManager.prototype.subscribe = async options => {
            if (!options.userVisibleOnly || !options.applicationServerKey) throw new Error('Invalid push options');
            return {endpoint};
        };
    }, endpoint);
    let reads=0;
    const inspect = route=>{
        if (route.request().postDataJSON().action==='status' && ++reads===1) return route.abort();
        return route.continue();
    };
    await phone.route(hub+'/app/push',inspect);
    await phone.goto(hub+'/app/access');
    const enable = phone.getByRole('button',{name:copy.pushEnable});
    await enable.waitFor();
    assert.equal(reads,2);
    await phone.unroute(hub+'/app/push',inspect);
    await phone.evaluate(()=>{
        Object.defineProperty(Notification,'permission',{value:'denied',configurable:true});
        window.dispatchEvent(new Event('online'));
    });
    await enable.waitFor({state:'hidden'});
    await phone.evaluate(()=>{
        delete Notification.permission;
        Object.defineProperty(Notification,'permission',{value:'granted',configurable:true});
        window.dispatchEvent(new Event('online'));
    });
    await enable.click();
    console.log('Notification settings recovered after interrupted status without automatic subscription');
    await phone.getByRole('button', {name:copy.pushDisable}).waitFor();
    await phone.goto(hub+'/app/');
}

async function wake(context, view, contact, name) {
    assert.deepEqual(context.pages().map(page => page.url()), ['about:blank']);
    // Keep the worker, the HTTP checks, the browser notification and the
    // reopened conversation real. Only replace the external push provider.
    execFileSync('php', ['-r', String.raw`
        require 'vendor/autoload.php';
        $db = new Sowapps\SoHub\Infrastructure\Database(new PDO(getenv('SOHUB_DSN')));
        $push = Sowapps\SoHub\Infrastructure\WebPush::configured($db);
        if (!$push->tick(static fn ($url) => $url === $argv[1] ? 201 : throw new LogicException())) exit(1);
    `, endpoint]);
    const worker = context.serviceWorkers().find(w => w.url() === hub+'/app/worker.js');
    assert(worker);
    const alert = await worker.evaluate(async endpoint => {
        let pending, target;
        const simulate = async event => {
            pending = null;
            Object.defineProperty(event, 'waitUntil', {value:promise => { pending = promise; }});
            self.dispatchEvent(event);
            if (!pending) throw new Error('Missing event handler');
            await pending;
        };
        self.registration.pushManager.getSubscription = async () => ({endpoint});
        await simulate(new PushEvent('push'));
        let list = await self.registration.getNotifications();
        for (let i=0; i<10 && !list.length; ++i) {
            await new Promise(resolve => setTimeout(resolve, 100));
            list = await self.registration.getNotifications();
        }
        if (list.length !== 1) throw new Error('Expected one notification, got '+list.length);
        const [notification] = list;
        // A synthetic click cannot grant user activation to openWindow.
        self.clients.openWindow = async value => { target = value; };
        await simulate(new NotificationEvent('notificationclick', {notification}));
        return {target, title:notification.title, body:notification.body, data:notification.data};
    }, endpoint);
    assert.deepEqual(alert, {title:name, body:copy.pushTitle, data:{view, contact},
        target:'/app/#'+new URLSearchParams({view,contact})});
    const page = await context.newPage();
    const receipt = page.waitForResponse(response => response.url().endsWith('/messages.receive.v1')
        && response.ok(), {timeout:15000});
    await page.goto(hub+alert.target);
    await receipt;
    await page.locator('article.incoming').nth(2).waitFor();
    // The cold notification view has five rows, including all three replies.
    // Fetch the missing original before checking all three request/reply pairs.
    assert.equal(await page.locator('#history article').count(),5);
    await page.locator('#older').click();
    await page.locator('#history article').nth(5).waitFor();
    await page.locator('#history').evaluate(log=>log.scrollTop=log.scrollHeight);
    // Opening the keyboard may race the last scroll event after a notification.
    await checkViewport(page, 360, 420);
    assert.equal(await page.locator('#binding .identifier').getAttribute('title'), contact);
    assert.equal(new URL(page.url()).hash, '');
    console.log('All app tabs closed, simulated push, private Chromium notification and correct conversation passed');
    return page;
}

function admissionDelay() {
    const seconds = Number(execFileSync('psql',['-XAtq','-c',
        'SELECT coalesce(max(ceil(extract(epoch FROM resets_at-now()))),0) FROM request_budget '+
        'WHERE used*10>=capacity*7 AND resets_at>now()'],{encoding:'utf8'}));
    assert(Number.isInteger(seconds) && seconds>=0 && seconds<=60);
    return seconds;
}

async function sharing(phone, lines) {
    const history = phone.locator('#history');
    const details = phone.locator('#details');
    const articles = history.locator('article');
    const mux = (...args) => execFileSync('tmux', ['-S', e.TEST_SOCKET, ...args]);
    const local = async text => {
        mux('send-keys', '-t', e.TEST_PANE, '-l', '--', text);
        await phone.waitForTimeout(400);
        mux('send-keys', '-t', e.TEST_PANE, 'Enter');
    };
    const mode = async value => {
        await details.click();
        await phone.locator('#sharing').waitFor();
        await phone.locator('#technical summary').click();
        const id = phone.locator('#binding .identifier');
        assert.equal(await id.innerText(), await id.getAttribute('title'));
        await phone.locator('#shareMode').selectOption(value);
        if (value !== 'explicit') {
            const recent=phone.locator('#shareRecent');
            if (value==='demand') {
                assert.equal(await recent.inputValue(),'5');
                await recent.selectOption('1');
            } else assert.equal(await recent.inputValue(),await articles.count() ? '1' : '5');
        }
        await phone.locator('#saveSharing').click();
        await phone.locator('#sessionDetails').waitFor({state:'hidden'});
        // The sheet closes locally. Only the server policy authorizes the following host action.
        await phone.waitForFunction(mode=>active?.policy?.mode===mode,value);
    };
    await checkViewport(phone, 360, 460);
    // The empty-session explanation legitimately occupies part of the unpopulated log.
    // Check the header now and measure the usable log once the five articles have arrived.
    const header = await phone.locator('#conversation .heading').evaluate(node=>node.clientHeight);
    assert(header>=56 && header<=64, JSON.stringify({header}));
    assert(await phone.locator('#binding').isHidden());
    assert(await phone.getByRole('button', {name:copy.backMessages}).isVisible());
    await mode('continuous');
    // Inbox placeholders can appear before the authorized text is available.
    await articles.nth(4).filter({hasText:'Fixture metadata'}).waitFor();
    await phone.waitForFunction(() => !Array.from(document.querySelectorAll('#history article p'))
        .some(node=>node.textContent===t.recovering));
    assert.deepEqual(await articles.locator('p').allTextContents(),[
        'Fixture metadata','Previous input 1','Fixture metadata','Previous input 2','Fixture metadata'
    ]);
    console.log('Five eligible pre-existing messages in source order, oldest input excluded');
    await phone.locator('#emptySession').waitFor({state:'hidden'});
    const space = await phone.evaluate(() => ({
        header:document.querySelector('#conversation .heading').clientHeight,
        history:document.querySelector('#history').clientHeight
    }));
    assert(space.header >= 56 && space.header <= 64 && space.history > 200, JSON.stringify(space));
    console.log('Compact viewport', space);
    const draft = phone.locator('#draft');
    await draft.fill('Private');
    // Cross the real viewer, HTTP adapter, worker, bound host and editor once.
    mux('send-keys', '-t', e.TEST_PANE, '-l', '--', 'k');
    await phone.waitForFunction(()=>active.point.capabilities.includes('terminal.draft.v1'));
    await details.click();
    await phone.locator('#showDraft').click();
    await phone.locator('#draftView pre').waitFor();
    assert.equal(await phone.locator('#draftView pre').textContent(),'k');
    await phone.locator('#recoverDraft').click();
    assert.equal(await draft.evaluate(node=>node.value),'Private k');
    await phone.locator('#eraseDraft').click();
    await phone.getByText(copy.draftCleared,{exact:true}).waitFor();
    await phone.locator('#closeDraft').click();
    assert.equal(await articles.count(),5);
    console.log('Single character copied and cleared over the live editor link without submission');
    await draft.fill('Private draft');
    await local('Question from the terminal');
    await articles.nth(6).filter({hasText:'Fixture metadata'}).waitFor();
    assert.equal(await articles.nth(5).locator('p').textContent(), 'Question from the terminal');
    assert(await articles.nth(5).evaluate(node => node.classList.contains('outgoing')));
    assert.equal(await draft.evaluate(node=>node.value), 'Private draft');
    await mode('demand');
    await phone.locator('#sourceStatus').waitFor({state:'hidden'});
    await local('Later local question');
    await phone.waitForTimeout(4500);
    assert.equal(await articles.count(), 7);
    await phone.locator('#sync').click();
    await articles.nth(7).filter({hasText:'Fixture metadata'}).waitFor();
    assert.equal(await articles.nth(7).locator('p').textContent(), 'Fixture metadata');
    assert.equal(await articles.count(), 8);
    await mode('continuous');
    await phone.locator('#sourceStatus').waitFor({state:'hidden'});
    await draft.fill(e.TEST_SAMPLE);
    if (e.SOHUB_SESSION_IMAGES) {
        await phone.locator('#attach').click();
        const picker = phone.waitForEvent('filechooser');
        await click(phone, copy.gallery);
        await (await picker).setFiles('web/icon-192.png');
        await phone.locator('#imageRail img').waitFor();
        await articles.nth(7).locator('.bubbleOptions').click();
        await click(phone, copy.reply);
        assert.match(await phone.locator('#quoteDraft').innerText(),/Fixture metadata/);
    }
    if (e.SOHUB_SESSION_IMAGES) {
        // Lose the response after the real gateway stored the image, before
        // the quoted send can reach the server. Recover in a fresh document.
        // The preceding draft and history exercises share the login's minute.
        // Wait for admission before simulating a lost successful upload.
        const delay = admissionDelay();
        if (delay) await new Promise(resolve=>setTimeout(resolve,delay*1000));
        const sender=await phone.evaluate(()=>Boolean(navigator.serviceWorker.controller))
            ? phone.context().serviceWorkers().find(w=>w.url()===hub+'/app/worker.js') : phone;
        assert(sender);
        await sender.evaluate(()=>{
            const send=self.fetch;
            self.fetch=async (path,options)=>{
                const response=await send.call(self,path,options);
                if (options?.method==='POST' && String(path).startsWith('/app/images/')) {
                    self.uploaded=response.status;
                    self.fetch=send;
                    throw new TypeError('Interrupted response');
                }
                return response;
            };
        });
        await phone.locator('button.primary').click();
        await phone.locator('article.local .retrySend').waitFor();
        assert.equal(await sender.evaluate(()=>self.uploaded),200);
        const before = await phone.evaluate(()=>active.queue[0].intent);
        const selected = await phone.evaluate(()=>active.point.id);
        const submitted = phone.context().waitForEvent('request',{predicate:r=>r.url().endsWith('/messages.send.v1') && r.method()==='POST'});
        await phone.reload();
        await phone.waitForFunction(id=>active?.point.id===id,selected);
        assert(await phone.locator('#directory').isHidden());
        const after = (await submitted).postDataJSON();
        assert.equal(before.request_id,after.request_id);
        assert.equal(before.expires_at,after.expires_at);
        assert.equal(before.input.in_reply_to,after.input.in_reply_to);
        assert.equal(after.input.content.images.length,1);
        assert.equal(await phone.locator('.resumeSending').count(),0);
        console.log('Recovered quoted image after interrupted upload on a real Web login');
    } else await phone.locator('button.primary').click();
    // The restart barrier deliberately pauses the model. At high load the viewer
    // and relay also share one admission window. Keep the normal deadline unless
    // the actual fixture budget has already engaged its slowest polling rate.
    const extra = admissionDelay();
    const replacementMs = Number(e.TEST_REPLACEMENT_SECONDS) * 1000;
    const started = Date.now();
    const echo = articles.filter({hasText:'Echo local 42'});
    const recovery = e.TEST_RENEWAL && e.SOHUB_SESSION_SHARING;
    await echo.waitFor({timeout:(recovery ? replacementMs : 20000)+extra*1000});
    assert.equal(await echo.count(),1);
    console.log('Recovery ms', Date.now()-started, 'admission window remaining s', extra);
    await expectStatus(lines, 'Reply confirmed.');
    if (e.SOHUB_SESSION_IMAGES) {
        // Reload starts with five messages, then the recovered send and reply.
        // Request earlier rows explicitly and still verify the complete sequence.
        assert((await articles.count()) <= 7);
        await phone.locator('#older').click();
        await articles.nth(9).waitFor();
        assert.equal(await articles.nth(0).locator('p').textContent(),'Fixture metadata');
        await phone.locator('#history').evaluate(log=>log.scrollTop=log.scrollHeight);
    }
    await phone.waitForTimeout(3500);
    assert.equal(await articles.count(), 10);
    assert(await phone.locator('.retrySend').isHidden());
    await checkViewport(phone, 360, 420);
    await mode('explicit');
    const target = await phone.locator('#binding .identifier').getAttribute('title');
    // The local peer reader uses this live registration. No owner grant means no visible pair.
    assert.deepEqual(await peers.relay(target)(), {items:[],messages:[]});
    console.log('Private peer reader over a real relay returned no unapproved conversation.');
    const publish = ['scripts/publish.php',e.TEST_LEDGER,target,require('node:crypto').randomUUID(),
        new Date(Date.now()+120000).toISOString().slice(0,19)+'Z'];
    const send = () => execFileSync('php',publish,{input:'Independent notification',encoding:'utf8',timeout:92000});
    assert.equal(send(),send());
    await articles.filter({hasText:'Independent notification'}).waitFor();
    assert.equal(await articles.count(), 11);
    if (e.SOHUB_SESSION_CAPTURE) await require('./capture.cjs')(phone);
    if (e.SOHUB_SESSION_STEERING) {
        const interrupt = phone.locator('#interrupt');
        await interrupt.waitFor();
        await phone.waitForFunction(()=>active.point.capabilities.includes('turn.native.v1'));
        await interrupt.click();
        await phone.waitForFunction(()=>document.querySelector('#interrupt[data-mode=steer]:not([data-pending]):enabled'));
        await details.click();
        const timing = phone.locator('#conversationTiming');
        assert.equal(await timing.inputValue(),'steer');
        await timing.selectOption('inherit');
        await phone.waitForFunction(()=>document.querySelector('#interrupt[data-mode=queue]:not([data-pending]):enabled'));
        await phone.locator('#closeDetails').click();
        console.log('Real contact exception and inherited queue confirmed');
        await local('Active local task');
        await phone.waitForTimeout(1400);
        await draft.fill('Please review');
        await phone.locator('#attach').click();
        const toggle = phone.locator('#mediaDialog .modeSwitch');
        await toggle.click();
        assert.equal(await toggle.textContent(),copy.nextGuide);
        await phone.keyboard.press('Escape');
        await phone.locator('#timing').waitFor();
        await phone.locator('button.primary').click();
        const result = articles.filter({hasText:'Guided result'});
        await result.waitFor();
        assert.equal(await result.locator('blockquote bdi').textContent(), 'Please review');
        await expectStatus(lines, 'Reply confirmed.');
        assert(await phone.locator('#timing').isHidden());
        assert.equal(await articles.count(), 13);
        console.log('Guidance on active local work matched exactly one phone reply');
        if (e.SOHUB_SESSION_IMAGES) {
            await interrupt.click();
            await interrupt.click();
            await phone.waitForFunction(()=>document.querySelector('#interrupt[data-mode=native]:not([data-pending]):enabled'));
            // Hold a private turn until three transmissions are proven in the hub.
            const barrier = e.TEST_LEDGER+'/../held';
            const replies=[];
            await local('Private browser barrier');
            for (let i=0; i<80 && !fs.existsSync(barrier); ++i) await phone.waitForTimeout(100);
            assert(fs.existsSync(barrier));
            try {
                await phone.locator('#attach').click();
                const gallery = phone.waitForEvent('filechooser');
                await click(phone, copy.gallery);
                await (await gallery).setFiles(Array(3).fill('web/icon-192.png'));
                await phone.locator('#imageRail img').nth(2).waitFor();
                const batch=['Three images','queue 1','queue 2'];
                const budget = () => execFileSync('psql',['-XAtq','-v','ON_ERROR_STOP=1','-c',
                    'SELECT used,capacity,greatest(0,ceil(extract(epoch FROM resets_at-now()))) FROM request_budget '+
                    'WHERE used>0 ORDER BY used DESC LIMIT 1'],{encoding:'utf8'}).trim();
                console.log('Busy sample before burst · highest usage, capacity, reset seconds', budget());
                const tapped=[];
                for (const text of batch) {
                    // Whichever poll claims the middle message, only it quotes Guided result.
                    if (text==='queue 1') {
                        await result.locator('.bubbleOptions').click();
                        await click(phone, copy.reply);
                        assert.match(await phone.locator('#quoteDraft').innerText(),/Guided result/);
                    }
                    await draft.fill(text);
                    tapped.push(Date.now());
                    await phone.locator('button.primary').click();
                    assert(await draft.evaluate(node=>!node.value && !node.readOnly && document.activeElement===node));
                }
                await draft.fill('Unrelated text');
                // The same account has just exercised every sharing mode.
                // Keep the synthetic task open through a possible Retry-After.
                await phone.waitForFunction(()=>active.history.filter(item=>item.direction==='outgoing'
                    && item.state==='transmitted').length===3,undefined,{timeout:45000});
                await phone.waitForFunction(()=>active.history.filter(item=>item.direction==='outgoing'
                    && item.state==='transmitted' && item.queuedAt && !item.startedAt).length===3,undefined,{timeout:20000});
                assert(fs.existsSync(barrier));
                assert.equal(await articles.count(), 16);
                const queued=await phone.evaluate(()=>active.history.filter(m=>m.direction==='outgoing' &&
                    m.state==='transmitted').map(m=>({text:m.text,id:m.id,images:m.images?.length||0})));
                assert.deepEqual(queued.map(m=>m.text),batch);
                assert(await phone.evaluate(()=>active.history.filter(m=>m.queuedAt).slice(-3).every(m=>m.timing==='native')));
                assert.deepEqual(queued.map(m=>m.images),[3,0,0]);
                console.log('Busy sample after burst · highest usage, capacity, reset seconds', budget());
                const ids=queued.map(m=>m.id);
                assert(ids.every(id=>/^[0-9a-f-]{36}$/.test(id)) && new Set(ids).size===3);
                // Synthetic environment only. Use database precision, never rounded UI labels.
                const timings=execFileSync('psql',['-XAtq','-v','ON_ERROR_STOP=1','-c',
                    "SELECT round(extract(epoch from m.created_at)*1000),round(extract(epoch from d.queued_at)*1000),round(extract(epoch from e.observed_at)*1000),a.batch_head IS NULL "+
                    "FROM message m JOIN delivery d ON d.message_id=m.id JOIN delivery_attempt a ON a.delivery_id=d.id "+
                    "JOIN delivery_evidence e ON e.attempt_id=a.id AND e.evidence='transmitted' WHERE d.started_at IS NULL AND "+
                    "m.id IN ('"+ids.join("','")+"') ORDER BY m.created_at,m.id"],{encoding:'utf8'}).trim().split('\n')
                    .map(line=>line.split('|').map((field,index)=>index===3 ? field==='t' : Number(field)));
                assert.equal(timings.length,3);
                for (const [i,row] of timings.entries()) {
                    if (row[3]) replies.push({text:['Photos received','Reply to queue 1','Reply to queue 2'][i],ids:[]});
                    replies.at(-1).ids.push(ids[i]);
                }
                assert(timings.every(([accepted,native,submitted],i)=>accepted>=tapped[i] && submitted>=accepted && native>=accepted));
                console.log('Busy batch ms to hub / submission / native queue report',JSON.stringify(
                    timings.map(([accepted,native,submitted],i)=>[accepted-tapped[i],submitted-tapped[i],native-tapped[i]])));
                if (e.TEST_RENEWAL) {
                    const pending=e.TEST_LEDGER+'/../pending-turn';
                    fs.writeFileSync(pending,'',{flag:'wx'});
                    // Four earlier stops can put this replacement on a 15s backoff.
                    // Use the driver's upper bound plus registration, just like the held model.
                    const started = Date.now();
                    while (fs.existsSync(pending) && Date.now()-started < replacementMs)
                        await phone.waitForTimeout(100);
                    assert(!fs.existsSync(pending), 'No verified replacement during the queued turn');
                    assert(fs.existsSync(barrier), 'Model resumed before the driver was verified');
                    console.log('Replaced the driver with all three messages still queued');
                }
            } finally { fs.rmSync(barrier,{force:true}); }
            for (const [i,{text,ids}] of replies.entries()) {
                const answer=articles.nth(16+i).filter({hasText:text});
                await answer.waitFor();
                assert.deepEqual(await phone.evaluate(index=>{
                    const row=active.history[index];
                    return row.replySources ?? [row.replyTo];
                },16+i),ids);
                await expectStatus(lines, 'Reply confirmed.');
            }
            assert.equal(await draft.evaluate(node=>node.value),'Unrelated text');
            console.log('Three transmissions before local completion, image paths and linked answers in order');
        }
    }
    if (e.SOHUB_SESSION_IMAGES) {
        // Exercise the real session publisher, authenticated MCP and image ticket in one bubble.
        const source = await phone.evaluate(()=>active.history.find(item=>item.direction==='outgoing' && item.images?.length));
        assert(source?.id && source.images[0]);
        const proposal = {key:'AT',version:2,title:'One decision',progress:'0–100%',duration:'10 min',
            lots:[{name:'Review',result:'Preview',duration:'10 min'}]};
        const input = JSON.stringify({text:'**Combined report**',caption:true,reply:source.id,images:[source.images[0]],
            form:[{id:'decision',kind:'single',required:true,label:'Plan AT · version 2',options:['GO','Review'],plan:proposal}]});
        const command = ['scripts/publish.php',e.TEST_LEDGER,target,require('node:crypto').randomUUID(),
            new Date(Date.now()+300000).toISOString().slice(0,19)+'Z','--question'];
        const post = () => execFileSync('php',command,{input,encoding:'utf8',timeout:92000});
        assert.equal(post(),post());
        const combined = articles.filter({hasText:'Combined report'});
        await combined.locator('.planCard[data-state=open] .questionSend').waitFor();
        assert.equal(await combined.count(),1);
        assert.equal(await combined.locator('.messageBody strong').textContent(),'Combined report');
        await combined.locator('.imageRail').scrollIntoViewIfNeeded();
        await combined.locator('.imageRail img').waitFor();
        await combined.locator('.bubbleOptions').click();
        await click(phone,copy.showSource);
        assert.equal(await combined.locator('.messageBody').textContent(),'**Combined report**');
        assert.equal(await combined.locator('.questionSend:visible').count(),1);
        console.log('Combined report, original picture, raw source and unique approval passed.');
    }
    console.log(e.TEST_NAME, 'sharing modes, draft, local authorship and phone exchange without echo passed');
    return phone;
}

async function signInAgain(phone) {
    const sql = query=>execFileSync('psql',['-XAtq','-v','ON_ERROR_STOP=1','-c',query],{encoding:'utf8'}).trim();
    const view = await phone.locator('body').getAttribute('data-scope');
    assert.match(view,/^[0-9a-f-]{36}$/);
    sql("UPDATE login_session SET deadline=now()-interval '1 minute' WHERE id IN (SELECT login_id FROM web_login WHERE context_id='"+view+"')");
    sql("UPDATE access_context SET expires_at=now()-interval '1 minute' WHERE id='"+view+"'");
    await phone.goto(hub+'/app/');
    await phone.locator('[name=email]').fill('alex@example.org');
    await phone.locator('[name=password]').fill(testPassword);
    await click(phone,copy.signIn);
    await phone.waitForURL(hub+'/app/');
}

async function renew(phone) {
    const sql = query=>execFileSync('psql',['-XAtq','-v','ON_ERROR_STOP=1','-c',query],{encoding:'utf8'}).trim();
    const [actor,org,prior,instance] = sql(
        'SELECT o.actor_id,o.organization_id,b.target_id,b.instance_id FROM host_binding b '+
        'JOIN managed_credential k ON k.context_id=b.context_id JOIN access_context o ON o.id=k.issuer_id').split('|');
    const before = sql('SELECT count(*) FROM device');
    await signInAgain(phone);
    const old = phone.locator('.row[data-archived]');
    await old.click();
    await phone.locator('#archive').waitFor();
    // The original exchange predates the steering and interruption tests.
    // Archived conversations also start at the newest message.
    if (e.SOHUB_SESSION_SHARING) {
        await phone.locator('#older').click();
    }
    await phone.locator('#history').getByText('Echo local 42',{exact:true}).first().waitFor();
    assert(await phone.locator('#draft').isHidden());
    await click(phone,copy.backMessages);
    const offer = spawn('php',['scripts/offer.php',actor,org,'Temporary agent',
        new Date(Date.now()+3600000).toISOString().slice(0,19)+'Z',prior,instance],{stdio:['pipe','pipe','pipe']});
    try {
        const input = createInterface({input:offer.stderr})[Symbol.asyncIterator]();
        const output = createInterface({input:offer.stdout})[Symbol.asyncIterator]();
        assert.equal((await input.next()).value,'Waiting for device approval.');
        await phone.evaluate(()=>window.dispatchEvent(new Event('online')));
        await click(phone,copy.renewSession);
        const token = (await output.next()).value;
        assert(/^sh_[a-f0-9]{64}$/.test(token));
        assert.equal(sql('SELECT count(*) FROM device'),before);
        await exchange(phone,token,true);
        console.log('Re-authenticated same device, read-only archive, new authorized instance and reply passed');
    } finally { offer.kill(); }
}

async function exchange(phone, token, renewed=false) {
    const crash = !renewed && e.TEST_RENEWAL && e.SOHUB_SESSION_SHARING;
    const prefix = crash ? ['-IB','tests/reconnect.py','php'] : [];
    const link = spawn(crash ? 'python3' : 'php', [...prefix,'-d', 'openssl.cafile='+e.TEST_CERT, 'scripts/link.php', e.TEST_NAME,
        e.TEST_EXE, e.TEST_SOCKET, e.TEST_PANE, e.TEST_LOG, e.TEST_LEDGER, 'Temporary agent',
        new Date(Date.now()+300000).toISOString().slice(0,19)+'Z'], {
        stdio: ['pipe', 'pipe', 'inherit'], env: {...e, SOHUB_ORIGIN:'https://127.0.0.1:'+e.PORT,
            SOHUB_MCP_ORIGIN:'https://localhost:'+e.PORT}
    });
    const exited = new Promise(resolve => link.on('exit', resolve));
    let failed = false;
    try {
        const lines = createInterface({input:link.stdout})[Symbol.asyncIterator]();
        if (e.TEST_OUTAGE) {
            const fd = '/proc/'+link.pid+'/fd/';
            const pinned = () => fs.readdirSync(fd).some(n => {
                try { return fs.readlinkSync(fd+n) === e.TEST_LOG; }
                catch (err) { if (err.code !== 'ENOENT') throw err; }
            });
            for (let i=0; i<100 && !pinned(); ++i) await new Promise(resolve => setTimeout(resolve, 30));
            assert(pinned());
            const mux = (...args) => execFileSync('tmux', ['-S', e.TEST_SOCKET, ...args]);
            mux('copy-mode', '-t', e.TEST_PANE);
            try {
                link.stdin.end(token+'\n');
                await new Promise(resolve => setTimeout(resolve, 700));
                assert.equal(link.exitCode, null);
                assert.equal(execFileSync('psql', ['-XAtc','SELECT count(*) FROM host_binding'],
                    {encoding:'utf8'}).trim(), '0');
            } finally {
                mux('send-keys', '-t', e.TEST_PANE, '-X', 'cancel');
            }
        } else {
            link.stdin.end(token+'\n');
        }
        await expectStatus(lines, 'Session registered.');
        if (crash) {
            assert.equal(execFileSync('psql',['-XAtc','SELECT count(*),count(revoked_at) FROM host_binding'],
                {encoding:'utf8'}).trim(),'1|0');
            console.log('Same contact after driver crash without another approval');
        }
        if (renewed || e.SOHUB_ENROLLMENT_DIR) {
            await phone.waitForFunction(()=>!connectionStarted);
            assert.equal(await phone.evaluate(()=>sessionStorage.getItem('sohub-offer-'+scope)),null);
        }
        // Reproduce loss of connectivity before the first history response.
        let firstRead;
        const historyRoute='**/messages.list.v1?*';
        if (e.TEST_OUTAGE && !renewed) {
            let started;
            firstRead=new Promise(resolve=>{started=resolve});
            await phone.route(historyRoute,async route=>{
                started();
                await route.abort();
            });
        }
        if (!renewed) await phone.locator('button.row:not([data-archived])').filter({hasText:'Temporary agent'}).click();
        if (e.TEST_CANCEL) {
            const screen=()=>execFileSync('tmux',['-S',e.TEST_SOCKET,'capture-pane','-p','-t',e.TEST_PANE],{encoding:'utf8'});
            const button=phone.locator('#terminalCancel');
            await phone.locator('#activity[data-state=permission]').waitFor();
            assert(screen().includes('esc to cancel'));
            execFileSync('tmux',['-S',e.TEST_SOCKET,'copy-mode','-t',e.TEST_PANE]);
            await phone.locator('#activity[data-state=paused]').waitFor();
            await phone.locator('#details').click();
            await phone.locator('#terminalResume').tap();
            await phone.locator('#cancelResult').filter({hasText:copy.resumeDone}).waitFor();
            // Resume and cancel share the two-second cooldown in docs/protocol/cancel.md.
            // Measure from confirmed resume. tests/access/cancel.php covers early presses.
            const cancelAfter = performance.now() + 2000;
            assert(screen().includes('esc to cancel'),'Returning to live must not dismiss a permission');
            await phone.locator('#sessionDetails').evaluate(node => node.close());
            await phone.locator('#activity[data-state=permission]').waitFor();
            await phone.locator('#draft').fill(e.TEST_SAMPLE);
            await phone.locator('button.primary').click();
            await phone.locator('article.outgoing').filter({hasText:e.TEST_SAMPLE}).waitFor();
            await phone.waitForTimeout(1200);
            assert(screen().includes('esc to cancel'),'Queued chat must not answer a permission');
            if (e.TEST_CHOICE) {
                const writes=[];
                phone.on('request',req=>{
                    if (req.url().includes('/terminal-permission/') && req.method()==='POST') writes.push(req.postDataJSON());
                });
                await phone.locator('#history #operationStatus').tap();
                const card=phone.locator('#threadDrawer .drawerPermission');
                const choices=card.getByRole('radio');
                await choices.last().waitFor();
                assert((await card.locator('pre').textContent()).includes('fixture.txt'));
                assert.equal(await choices.count(),3);
                assert.equal(await card.locator(':checked').count(),0);
                assert.match(await card.locator('label').last().textContent(),/^No\b/);
                // Real isolated relay, queued phone message and a pending native prompt.
                const captureStart=performance.now();
                await card.getByRole('button',{name:copy.terminalCapture}).tap();
                await phone.locator('#terminalImage').waitFor({timeout:18000});
                assert(await phone.locator('#terminalImage').evaluate(img=>img.naturalWidth>100 && img.naturalHeight>60));
                const captureMs=Math.round(performance.now()-captureStart);
                await phone.locator('#terminalClose').tap();
                await card.getByText(copy.permissionVerified).waitFor();
                assert.equal(await card.locator(':checked').count(),0);
                assert(screen().includes('esc to cancel'),'Viewing the prompt cannot answer it');
                await choices.last().tap();
                assert.equal(writes.length,0);
                const tapStart=performance.now();
                await card.getByRole('button',{name:copy.permissionSubmit}).tap();
                await card.getByText(copy.permissionSent).waitFor();
                console.log('Queued chat, terminal frame and permission receipt (ms)',captureMs,Math.round(performance.now()-tapStart));
                assert(!screen().includes('esc to cancel'));
                await phone.locator('#threadDrawer').evaluate(node=>node.close());
                await phone.locator('article.incoming').filter({hasText:'Echo local 42'}).waitFor();
                await phone.locator('#activity[data-state=idle]').waitFor();
                assert.deepEqual(writes.map(input=>input.choice),[3]);
                await expectStatus(lines,'Reply confirmed.');
                console.log('One mobile refusal, no fixture write, ordinary chat resumed');
                return phone;
            }
            await phone.locator('#details').click();
            const requests=[];
            phone.on('response',resp=>{
                if (resp.url().includes('/terminal-cancel/')) requests.push([resp.request().method(),resp.status()]);
            });
            const remaining = Math.ceil(cancelAfter - performance.now());
            if (remaining > 0) await phone.waitForTimeout(remaining);
            await button.tap();
            await phone.waitForFunction(()=>document.querySelector('#cancelResult').textContent && !document.querySelector('#terminalCancel').disabled);
            const result=await phone.locator('#cancelResult').textContent();
            console.log('After one Escape, prompt remains:',screen().includes('esc to cancel'));
            console.log('Mobile cancellation',requests,result);
            assert.equal(requests.filter(([method])=>method==='POST').length,1);
            assert.equal(result,copy.cancelDismissed);
            assert(!screen().includes('esc to cancel'));
            await phone.locator('#sessionDetails').evaluate(node => node.close());
            const resumed=phone.locator('article.incoming').filter({hasText:'Echo local 42'});
            await resumed.waitFor();
            assert.equal(await resumed.count(),1);
            await phone.locator('#activity[data-state=idle]').waitFor();
            assert.equal(requests.filter(([method])=>method==='POST').length,1,'A second cancellation was issued');
            await expectStatus(lines, 'Reply confirmed.');
            return phone;
        }
        if (renewed) {
            await phone.locator('#history .sessionBoundary').first().waitFor();
            assert.equal(await phone.locator('#rows .row[data-archived]').count(),0);
            const archived = await phone.evaluate(()=>active.history.filter(item=>item.earlier).length);
            assert(archived>0);
            assert(await phone.evaluate(()=>active.history.filter(item=>item.earlier).every(item=>!canReply(active,item))));
            assert.equal(await phone.locator('#draft').evaluate(node=>node.value),'');
            await phone.locator('#draft').fill('After renewal');
            await phone.locator('button.primary').click();
            await phone.locator('#history article.incoming').getByText('Renewal confirmed',{exact:true}).waitFor();
            await expectStatus(lines, 'Reply confirmed.');
            assert.equal(await phone.evaluate(()=>active.history.filter(item=>!item.earlier).length),2);
            assert(await phone.evaluate(()=>active.history.some(item=>item.earlier)));
            // Count the original and renewed instances before adding the independent peers.
            assert.equal(execFileSync('psql',['-XAtc','SELECT count(DISTINCT instance_id) FROM host_binding'],
                {encoding:'utf8'}).trim(),'2');
            if (e.SOHUB_SESSION_SHARING) {
                await peers.exchange(phone,token);
                await signInAgain(phone);
                await phone.locator('button.row:not([data-archived])').filter({hasText:'Temporary agent'}).click();
                await phone.locator('#activity[data-state=idle]').waitFor();
                await phone.locator('#details').click();
                assert.match(await phone.locator('#observation').textContent(),/Orion · Journal/);
                await phone.locator('#sessionDetails').evaluate(node => node.close());
                const target = await phone.locator('#binding .identifier').getAttribute('title');
                const publish = ['scripts/publish.php',e.TEST_LEDGER,target,require('node:crypto').randomUUID(),
                    new Date(Date.now()+120000).toISOString().slice(0,19)+'Z','--question'];
                const input = JSON.stringify({text:'Pick a priority',form:[
                    {id:'priority',kind:'single',label:'Priority',required:true,options:['Low','High']}]});
                execFileSync('php',publish,{input,encoding:'utf8',timeout:92000});
                const card = phone.locator('.questionCard:not(.planCard)');
                await card.locator('select').selectOption({label:'High'});
                // A plan from before the renewal stays readable but can no longer be approved.
                if (e.SOHUB_SESSION_IMAGES) {
                    assert.equal(await phone.locator('.planCard[data-state=archived]').count(),1);
                    assert.equal(await phone.locator('.planCard .questionSend:visible:disabled').count(),1);
                }
                await phone.locator('#draft').fill('Unrelated draft');
                await card.locator('.questionSend').click();
                await phone.locator('#history article.incoming').getByText('Priority confirmed',{exact:true}).waitFor();
                await expectStatus(lines, 'Reply confirmed.');
                assert.equal(await phone.locator('#draft').evaluate(node=>node.value),'Unrelated draft');
                assert.equal(await card.getAttribute('data-state'),'answered');
                console.log(e.TEST_NAME,'activity, structured question, terminal answer, reply and draft passed');
                const action = {text:'Synthetic release',form:[{id:'action',kind:'single',label:'Studio v1.2.3',
                    required:true,options:['Mettre en production'],action:{key:'studio-main',version:3}}]};
                const args = ['scripts/publish.php',e.TEST_LEDGER,target,require('node:crypto').randomUUID(),
                    new Date(Date.now()+300000).toISOString().slice(0,19)+'Z','--question'];
                execFileSync('php',args,{input:JSON.stringify(action),encoding:'utf8',timeout:92000});
                const release = phone.locator('#history .questionCard').filter({hasText:'Studio v1.2.3'});
                const button = release.getByRole('button',{name:'Mettre en production',exact:true});
                await button.waitFor();
                assert.equal(await release.locator('button:visible').count(),1);
                assert.equal(await release.locator('select').count(),0);
                await button.tap();
                await phone.locator('#history article.incoming').getByText('Synthetic decision received',{exact:true}).waitFor();
                await expectStatus(lines, 'Reply confirmed.');
                assert.equal(await phone.locator('#draft').evaluate(node=>node.value),'Unrelated draft');
                assert.equal(await release.getAttribute('data-state'),'answered');
                console.log(e.TEST_NAME,'one named decision and linked response on a fictional release passed');
            }
            return phone;
        }
        if (e.SOHUB_SESSION_SHARING) return await sharing(phone, lines);
        const draft = phone.locator('#draft');
        const send = phone.locator('button.primary');
        let writes = 0;
        phone.context().on('request', r => { if (r.url().endsWith('/messages.send.v1') && r.method()==='POST') writes++; });
        if (firstRead) await firstRead;
        await phone.context().setOffline(true);
        await phone.locator('#network').waitFor();
        await draft.fill(e.TEST_SAMPLE);
        if (firstRead) {
            assert(await phone.evaluate(()=>!active.authorized && !!active.offlineWriter && !active.release));
            await phone.unroute(historyRoute);
            console.log('Offline typing before first read isolated from saved drafts');
        }
        assert(await send.isDisabled());
        await phone.context().setOffline(false);
        await phone.locator('#network').waitFor({state:'hidden'});
        await phone.waitForFunction(() => !document.querySelector('#sync').disabled);
        assert.equal(await draft.evaluate(node=>node.value), e.TEST_SAMPLE);
        assert.equal(writes, 0);
        await send.click();
        await phone.locator('article.outgoing').filter({hasText:e.TEST_SAMPLE}).waitFor();
        const reply = phone.locator('article.incoming').filter({hasText:'Echo local 42'});
        await reply.waitFor({timeout:25000});
        await expectStatus(lines, 'Reply confirmed.');
        await phone.locator('#sync').click();
        await phone.waitForFunction(() => !document.querySelector('#sync').disabled);
        assert.equal(await reply.count(), 1);
        assert.equal(writes, 1);
        assert.equal(await phone.locator('#history article').count(), 2);
        assert(await phone.evaluate(() => navigator.userAgent.includes('Android') && navigator.maxTouchPoints > 0));
        await draft.focus();
        await draft.fill(e.TEST_LONG);
        await checkViewport(phone, 360, 420);
        await send.click();
        await phone.locator('article.outgoing:not(.local)').nth(1).waitFor();
        await phone.context().setOffline(true);
        await phone.locator('#network').waitFor();
        await expectStatus(lines, 'Reply confirmed.');
        await phone.context().setOffline(false);
        const second = phone.locator('article.incoming').nth(1);
        await second.locator('p').filter({hasText:'With another line.'}).waitFor();
        assert.equal(await phone.locator('article.outgoing p').nth(1).textContent(), e.TEST_LONG);
        assert.equal(await second.locator('p').textContent(), e.TEST_SECOND);
        assert.match(await second.locator('blockquote').textContent(), /First line Long text/);
        await checkViewport(phone, 320, 460);
        await checkViewport(phone, 390, 840);
        await checkViewport(phone, 360, 420);
        const log = phone.locator('#history');
        await log.evaluate(el => { el.scrollTop = 0; });
        await phone.waitForFunction(() => document.querySelector('#history').scrollTop === 0);
        await phone.locator('#sync').click();
        await phone.waitForFunction(() => !document.querySelector('#sync').disabled);
        assert.equal(await log.evaluate(el => el.scrollTop), 0);
        await draft.fill(e.TEST_SAMPLE);
        if (e.TEST_OUTAGE) {
            const context = phone.context();
            const view = await phone.locator('body').getAttribute('data-scope');
            const contact = await phone.locator('#binding .identifier').getAttribute('title');
            const name = await phone.evaluate(()=>active.point.name);
            fs.writeFileSync(e.TEST_OUTAGE, '');
            try {
                await send.click();
                await phone.locator('article.outgoing:not(.local)').nth(2).waitFor();
                // Cover a service replacement longer than the old retry window.
                // Keep Chromium running with no SoHub tab, as on a locked phone.
                await context.newPage();
                await phone.close();
                await new Promise(resolve => setTimeout(resolve, 26000));
                assert.equal(link.exitCode, null);
            } finally {
                fs.unlinkSync(e.TEST_OUTAGE);
                const requests = fs.readFileSync(e.PGHOST+'/requests.log', 'utf8');
                assert((requests.match(/GET \/api\/v1\/deliveries\.poll\.v1 503/g) ?? []).length >= 2,
                    'Expected repeated discovery failures');
            }
            await expectStatus(lines, 'Reply confirmed.');
            phone = await wake(context, view, contact, name);
        } else {
            await send.click();
            await reply.nth(1).waitFor({timeout:25000});
            await expectStatus(lines, 'Reply confirmed.');
        }
        await checkViewport(phone, 360, 420);
        await checkNotification(phone);
        console.log('Android emulation, reduced viewport, history and notification links passed');
        assert.equal(writes, 3);
        assert.equal(await phone.locator('#history article').count(), 6);
        assert.equal(await phone.locator('article.incoming blockquote').count(), 3);
        if (e.TEST_OUTAGE) {
            const counts = execFileSync('psql', ['-XqAt', '-v', 'ON_ERROR_STOP=1', '-f', 'scripts/dev/receipts.sql'],
                {encoding:'utf8'}).trim().split('\n');
            assert.deepEqual(counts.slice(0,5), ['Devices|2', 'Session bindings|1', 'Subscriptions|1',
                'Web to session (24h)|received|3', 'Replies to web (24h)|received|3']);
            assert.equal(counts.length,10);
            const [login,revoked,expired,valid] = counts[8].split('|');
            assert.equal(login,'Login sessions (24h)');
            assert(Number(revoked)>=0 && Number(expired)>=0 && Number(valid)>=1);
            const [registration,linked,pending,typical,longest] = counts[9].split('|');
            assert.match(registration,/^Host approval to first registration/);
            assert(linked==='1' && pending==='0' && typical && Number(typical)>=0 && Number(longest)===Number(typical));
            for (const row of counts.slice(5,8)) {
                const [label,stage,count,median,maximum] = row.split('|');
                assert.match(label,/^Seconds/);
                assert(stage && count==='3' && Number(median)>=0 && Number(maximum)>=Number(median));
            }
        }
        console.log(e.TEST_NAME, 'offline draft, multiline reply across outage and repeated text without duplicates');
        return phone;
    } catch (error) {
        failed = true;
        throw error;
    } finally {
        link.kill('SIGTERM');
        const code = await exited;
        if (crash && !failed) assert.equal(code,0,'Recovery fixture exited without a verified driver');
    }
}

(async () => {
    const args = ['--ignore-certificate-errors-spki-list='+e.PIN,
        '--host-resolver-rules=MAP *.sohub.test:443 127.0.0.1:'+e.PORT+', MAP * ~NOTFOUND', '--no-proxy-server'];
    const browser = await chromium.launch({args});
    let profile;
    const errors = [];
    async function open(width) {
        const options = {...(width < 500 ? devices['Pixel 7'] : {}),
            locale:'en', timezoneId:'UTC', viewport:{width,height:840}, isMobile:width<500};
        // A temporary regular profile exercises notification permission and installability.
        if (width < 500 && e.TEST_OUTAGE) {
            profile = await chromium.launchPersistentContext('', {...options, args, channel:'chromium'});
        }
        const context = profile ?? await browser.newContext(options);
        const page = context.pages()[0] ?? await context.newPage();
        page.setDefaultTimeout(20000);
        page.on('pageerror', err => errors.push(err.stack || err.message));
        page.on('response', r => { if (r.status() >= 500) errors.push([r.status(), new URL(r.url()).pathname]); });
        return page;
    }
    try {
        const desk = await open(1100);
        let phone = await open(390);
        const token = await enroll(desk, phone);
        await checkPwa(phone);
        const tabs = phone.locator('nav.tabs');
        const names = async () => tabs.locator(':scope > *').evaluateAll(nodes => nodes.map(n => n.innerText.trim()));
        const navigation = await names();
        assert.deepEqual(navigation, [copy.messages, copy.devices, copy.settings]);
        await tabs.getByText(copy.settings).click();
        await phone.waitForURL(hub+'/app/access');
        assert.deepEqual(await names(), navigation);
        await tabs.getByText(copy.devices).click();
        await phone.locator('#title').getByText(copy.devices, {exact:true}).or(phone.locator('#title:text-is("Devices")')).waitFor();
        await tabs.getByText(copy.messages).click();
        await phone.locator('#title').filter({hasText:copy.messages}).waitFor();
        assert.equal((await phone.locator('#title').innerText()).trim(),copy.messages);
        console.log('Same navigation on all three pages passed');
        if (e.TEST_OUTAGE) await enablePush(phone);
        phone = await exchange(phone, token);
        if (e.TEST_RENEWAL) await renew(phone);
        await phone.goto(hub+'/app/');
        await desk.goto(account+'/home');
        const logout = desk.waitForResponse(r=>r.request().method()==='POST' && r.url()===account+'/home');
        await click(desk, copy.logoutAll);
        assert.equal((await logout).status(),303,'Sign out must invalidate the login and redirect');
        await desk.waitForURL(account+'/home');
        await desk.locator('[name=email]').waitFor();
        await phone.locator('.accessEnded').waitFor();
        if (e.TEST_OUTAGE) {
            const worker = profile.serviceWorkers().find(w => w.url() === hub+'/app/worker.js');
            const result = await worker.evaluate(async endpoint => {
                let pending, status;
                const original = self.fetch;
                self.fetch = async (...args) => {
                    const response = await original(...args);
                    status = response.status;
                    return response;
                };
                self.registration.pushManager.getSubscription = async () => ({endpoint});
                const event = new PushEvent('push');
                Object.defineProperty(event, 'waitUntil', {value:p => { pending = p; }});
                self.dispatchEvent(event);
                await pending;
                return [status, (await self.registration.getNotifications()).length];
            }, endpoint);
            assert.deepEqual(result, [403, 0]);
            console.log('Revoked login prevents another wake');
        }
        assert.deepEqual(errors, []);
        console.log('Cross-device logout passed');
    } finally {
        await profile?.close();
        await browser.close();
    }
})();
