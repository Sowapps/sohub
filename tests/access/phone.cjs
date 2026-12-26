// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const {createHmac} = require('node:crypto');
const copy = require('../../web/locales/fr.json');

// Inside the Android application: speech on the phone itself, with the installation as a fallback, a share from another
// application and the first screen. The native service is simulated on its real address.
module.exports = async function phone(context, base) {
    const {chromium} = require(process.env.PW), secret = 'ab'.repeat(24);
    const browser = await chromium.launch({args:['--use-fake-ui-for-media-stream','--use-fake-device-for-media-stream']});
    const view = await browser.newContext({locale:'fr-FR', viewport:{width:360,height:780}, isMobile:true, hasTouch:true, permissions:['microphone'], bypassCSP:true,
        extraHTTPHeaders:{'X-Fixture-Key':process.env.SOHUB_FIXTURE_KEY, Authorization:'Bearer test-web-phone'}});
    const page = await view.newPage(), errors = [], shots = process.env.SOHUB_TEST_SHOTS;
    page.setDefaultTimeout(15000);
    page.on('pageerror', e => { errors.push(e.message); console.error(e.message); });
    let state = {state:'absent',percent:0}, broken = false, impostor = false, native = 0, server = 0;
    const nonce = 'cd'.repeat(16), proof = words => createHmac('sha256',secret).update(words).digest('hex');
    await view.route('http://127.0.0.1:47821/**', async route => {
        const request = route.request(), headers = {'Access-Control-Allow-Origin':base,'Access-Control-Allow-Headers':'x-sohub-phone, content-type','Access-Control-Allow-Methods':'GET, POST, DELETE'};
        if (request.method() === 'OPTIONS') return route.fulfill({status:204,headers});
        assert(!JSON.stringify([request.url(),request.headers()]).includes(secret),'The secret never travels');
        const hello = request.url().split('/hello?')[1];
        if (hello) return route.fulfill({headers,json:{proof:impostor ? 'ab'.repeat(32) : proof('phone '+hello),nonce}});
        assert(!impostor,'Nothing is asked from an application that cannot prove itself');
        assert.equal(request.headers()['x-sohub-phone'],proof('page '+nonce));
        if (request.url().endsWith('/model')) state = request.method() === 'POST' ? {state:'loading',percent:12} : {state:'absent',percent:0};
        if (!request.url().endsWith('/text')) return route.fulfill({headers,json:state});
        native++;
        return broken ? route.abort() : route.fulfill({headers,json:{text:'écrit par le téléphone'}});
    });
    await view.route(url => /^\/app\/dictation(\/live)?$/.test(url.pathname), route => {
        if (route.request().url().endsWith('/live')) return route.fulfill({json:{live:false}});
        if (route.request().method() === 'GET') return route.fulfill({status:204});
        server++;
        return route.fulfill({json:{text:'écrit par le serveur'}});
    });
    await page.addInitScript(() => {
        if (!window.AudioWorklet) return;
        const plain = AudioWorklet.prototype.addModule;
        AudioWorklet.prototype.addModule = async function (url) {
            const code = await (await fetch(url)).text();
            return plain.call(this,URL.createObjectURL(new Blob([code],{type:'text/javascript'})));
        };
    });
    const later = new Date(Date.now()+3600000).toISOString();
    const point = {name:'Orion Claude',id:crypto.randomUUID(),capabilities:['text.receive.v1','sync.session.v1'],session_until:later};
    await view.route(base+'/app/v1/**', route => {
        const url = route.request().url(), body = route.request().postDataJSON();
        const result = url.includes('contacts.list') ? {items:[point]} : url.includes('messages.list') ? {items:[],session_until:later} : {items:[]};
        return route.fulfill({json:{request_id:body?.request_id,result}});
    });
    try {
        // Outside the application, the phone is never called.
        await page.goto(base+'/app/access');
        await page.locator('#liveDictation').waitFor();
        assert(await page.locator('#phoneSpeech').isHidden());
        // The application introduces itself, and its secret leaves the address at once.
        await page.goto('about:blank');
        await page.goto(base+'/app/#phone='+secret);
        await page.locator('#rows .row').waitFor();
        assert.equal(new URL(page.url()).hash,'');
        await page.goto(base+'/app/access');
        const card = page.locator('#phoneSpeech'), act = page.locator('#phoneModel'), pick = page.locator('#phoneSwitch');
        await card.waitFor();
        assert(await pick.isDisabled());
        await act.tap();
        await page.waitForFunction(text => document.querySelector('#phoneState').textContent === text,copy.phoneLoading.replace('%d','12'));
        state = {state:'ready',percent:100};
        await page.waitForFunction(() => !document.querySelector('#phoneSwitch').disabled);
        await pick.tap();
        assert.equal(await pick.getAttribute('aria-checked'),'true');
        if (shots) await page.screenshot({path:shots+'/phone.png',fullPage:true});
        // The words come from the phone, then from the installation when the phone does not answer.
        const say = async () => {
            await page.locator('#dictate').tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
            await page.waitForTimeout(800);
            await page.locator('#dictate').tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'idle');
        };
        await page.goto(base+'/app/');
        await page.locator('#rows .row').tap();
        await page.waitForFunction(() => active?.initialized);
        await say();
        assert.equal(await page.locator('#draft').inputValue(),'écrit par le téléphone');
        assert.deepEqual([native,server],[1,0]);
        broken = true;
        await page.locator('#draft').fill('');
        await say();
        assert.equal(await page.locator('#draft').inputValue(),'écrit par le serveur');
        // Another application on the same address: it receives neither the sound nor the secret.
        impostor = true;
        await page.reload();
        await page.waitForFunction(() => active?.initialized);
        await page.locator('#draft').fill('');
        await say();
        assert.equal(await page.locator('#draft').inputValue(),'écrit par le serveur');
        // A share waits for a conversation, then joins the draft without replacing it.
        await page.evaluate(async () => {
            const store = await caches.open('sohub-share');
            await store.put('/app/share/text',new Response('https://exemple.test/article',{headers:{'X-At':String(Date.now())}}));
            const picture = await fetch('/app/icon-192.png');
            await store.put('/app/share/0',new Response(await picture.blob(),{headers:{'Content-Type':'image/png'}}));
        });
        point.capabilities.push('image.receive.v1');
        await page.reload();
        await page.locator('#shared').waitFor();
        if (shots) await page.screenshot({path:shots+'/shared.png'});
        await page.locator('#rows .row').tap();
        await page.waitForFunction(() => document.querySelector('#draft').value === 'écrit par le serveur\nhttps://exemple.test/article');
        await page.waitForFunction(async () => !await caches.has('sohub-share'));
        // Somebody else used this device since: the share disappears unseen.
        await page.evaluate(async () => {
            const store = await caches.open('sohub-share');
            await store.put('/app/share/text',new Response('privé',{headers:{'X-At':String(Date.now())}}));
            localStorage.setItem('sohub.share.owner','another person');
        });
        await page.reload();
        await page.waitForFunction(async () => !await caches.has('sohub-share'));
        assert.equal(await page.locator('#shared').count(),0);
        assert.deepEqual(errors,[]);
        // First screen of the installed application, once.
        const first = await view.newPage();
        await first.addInitScript(() => {
            const plain = window.matchMedia.bind(window);
            window.matchMedia = text => text.includes('display-mode') ? {matches:true} : plain(text);
        });
        let open;
        const gate = new Promise(resolve => { open = resolve; });
        await first.route(base+'/app/app.js**', async route => { await gate; return route.continue(); });
        await first.goto(base+'/app/',{waitUntil:'commit'});
        await first.locator('#launch.on').waitFor();
        await first.waitForTimeout(700);
        const [size,shown] = await first.locator('#launch i').evaluate(node => [new DOMMatrix(getComputedStyle(node).transform).a,getComputedStyle(node).opacity]);
        assert(size > 0 && size < 1 && shown === '1','The line shows what is already loaded');
        assert.equal((await first.locator('#launch').innerText()).trim(),'');
        if (shots) await first.screenshot({path:shots+'/launch.png'});
        open();
        await first.locator('#rows .row').waitFor();
        await first.locator('#launch').waitFor({state:'detached'});
        await first.reload();
        assert.equal(await first.locator('#launch').count(),0);
        console.log('Phone speech, fallback, share and first screen passed');
    } finally { await browser.close(); }
};
