// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const {createCipheriv,createDecipheriv,createHash,createHmac,randomBytes} = require('node:crypto');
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
    // The protocol of SpeechService: order, instant and mark, then the sound, all sealed with the secret.
    const key = createHash('sha256').update(secret).digest();
    const open = sealed => {
        const box = createDecipheriv('aes-256-gcm',key,sealed.subarray(0,12));
        box.setAAD(Buffer.from('page')).setAuthTag(sealed.subarray(-16));
        return Buffer.concat([box.update(sealed.subarray(12,-16)),box.final()]);
    };
    const seal = (value, mark) => {
        const iv = randomBytes(12), box = createCipheriv('aes-256-gcm',key,iv);
        box.setAAD(Buffer.concat([Buffer.from('phone'),mark]));
        return Buffer.concat([iv,box.update(JSON.stringify(value)),box.final(),box.getAuthTag()]);
    };
    await view.route('http://127.0.0.1:47821/**', async route => {
        const request = route.request(), headers = {'Access-Control-Allow-Origin':base,'Access-Control-Allow-Headers':'content-type','Access-Control-Allow-Methods':'POST'};
        if (request.method() === 'OPTIONS') return route.fulfill({status:204,headers});
        const body = request.postDataBuffer();
        assert(!JSON.stringify([request.url(),request.headers(),body.toString('latin1')]).includes(secret),'The secret never travels');
        const plain = open(body), order = plain[0], mark = plain.subarray(9,25);
        assert(Math.abs(Date.now()-Number(plain.readBigInt64BE(1))) < 60000);
        // Another application answers what it can: anything but the right seal.
        if (impostor) return route.fulfill({headers,body:randomBytes(80)});
        if (order === 1) state = {state:'loading',percent:12};
        if (order === 2) state = {state:'absent',percent:0};
        if (order !== 3) return route.fulfill({headers,body:seal(state,mark)});
        native++;
        return broken ? route.abort() : route.fulfill({headers,body:seal({text:'so hub pour claude. Ready to review.'},mark)});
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
    let sent = 0;
    await view.route(base+'/app/v1/**', route => {
        const url = route.request().url(), body = route.request().postDataJSON();
        if (url.includes('messages.send.v1')) sent++;
        const result = url.includes('contacts.list') ? {items:[point]} : url.includes('messages.list') ? {items:[],session_until:later} : {items:[]};
        return route.fulfill({json:{request_id:body?.request_id,result}});
    });
    try {
        // Outside the application, the phone is never called.
        await page.goto(base+'/app/access');
        await page.locator('#liveDictation').waitFor();
        assert(await page.locator('#phoneSpeech').isHidden());
        // The application introduces itself, and its secret leaves the address at once.
        const enter = async (value, from) => {
            const door = await view.newPage();
            await door.addInitScript(from => Object.defineProperty(document,'referrer',{value:from}),from);
            await door.goto(base+'/app/#phone='+value);
            await door.locator('#rows .row').waitFor();
            assert.equal(new URL(door.url()).hash,'');
            await door.close();
            return page.evaluate(() => localStorage.getItem('sohub.phone.v1'));
        };
        assert.equal(await enter('ef'.repeat(24),''),null,'A link gives no secret');
        assert.equal(await enter(secret,'android-app://com.sowapps.sohub/'),secret);
        assert.equal(await enter('ef'.repeat(24),'android-app://com.example.other/'),secret,'Another application cannot replace it');
        await page.goto(base+'/app/');
        await page.locator('#rows .row').waitFor();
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
            assert(await page.locator('#dictate .voiceLevel').isVisible());
            assert((await page.locator('#dictate').boundingBox()).width > 100,'Phone and installation offer the same stop control');
            await page.locator('#dictate').tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'idle');
        };
        await page.goto(base+'/app/');
        await page.locator('#rows .row').tap();
        await page.waitForFunction(() => active?.initialized);
        await page.evaluate(()=>{ AbortSignal.any=undefined; });
        await say();
        assert.equal(await page.locator('#draft').inputValue(),'SoHub pour Claude. Ready to review.','Keep both languages in the recognized text');
        assert.deepEqual([native,server],[1,0]);
        // A send during recognition cancels this request, not the next local dictation.
        assert(await page.evaluate(async () => {
            const stop = new AbortController();
            const reading = phone.write(new Int16Array(16000),stop.signal);
            stop.abort();
            try { await reading; return false; }
            catch (error) { return error.name==='AbortError' && phone.chosen(); }
        }));
        assert.deepEqual([native,server],[1,0]);
        broken = true;
        await page.locator('#draft').fill('');
        await say();
        assert.equal(await page.locator('#draft').inputValue(),'écrit par le serveur');
        // Another secret in its place, even with the right referrer: the phone is no longer used until the person agrees again.
        broken = false;
        await enter('ef'.repeat(24),'android-app://com.sowapps.sohub');
        const before = native;
        await page.reload();
        await page.waitForFunction(() => active?.initialized);
        await page.locator('#draft').fill('');
        await say();
        assert.equal(await page.locator('#draft').inputValue(),'écrit par le serveur');
        assert.equal(native,before);
        await enter(secret,'android-app://com.sowapps.sohub');
        // Another application on the same address: it receives neither the sound nor the secret.
        impostor = true;
        await page.reload();
        await page.waitForFunction(() => active?.initialized);
        await page.locator('#draft').fill('');
        await say();
        assert.equal(await page.locator('#draft').inputValue(),'écrit par le serveur');
        // A share waits for a conversation, then joins the draft without replacing it.
        // waitForFunction can accept a truthy Promise before it resolves to
        // false. Wait for the observable state and read the actual cache.
        async function expectConsumed() {
            await page.locator('#shared').waitFor({state:'detached'});
            await page.evaluate(async()=>{
                const deadline = performance.now()+10000;
                while (await caches.has('sohub-share')) {
                    if (performance.now()>=deadline) throw new Error('Pending share still stored');
                    await new Promise(resolve=>setTimeout(resolve,50));
                }
            });
        }
        await view.addCookies([{name:'fixture_worker',url:base+'/app/',httpOnly:true,sameSite:'Strict',
            value:createHmac('sha256',process.env.SOHUB_FIXTURE_KEY).update('phone-worker').digest('hex')}]);
        await page.evaluate(()=>navigator.serviceWorker.register('/app/worker.js').then(()=>true));
        await page.waitForFunction(()=>navigator.serviceWorker.controller);
        const share = kind=>page.evaluate(async kind=>{
            const form = new FormData();
            if (kind==='photo' || kind==='mixed') {
                if (kind==='mixed') form.append('files',new File(['# notes'],'first.md',{type:'text/markdown'}));
                form.set('text','https://exemple.test/article');
                const picture = await fetch('/app/icon-192.png');
                form.append('files',await picture.blob(),'photo.png');
            } else {
                form.append('files',new File(['# notes'],'réunion.md',{type:'text/markdown'}));
                form.append('files',new File([kind==='empty' ? '' : 'code()'],'script.js',{type:'text/plain'}));
            }
            await fetch('/app/share',{method:'POST',body:form,redirect:'manual'});
            const current = await caches.match('/app/share/pending',{cacheName:'sohub-share'});
            return current?.headers.get('X-Share');
        },kind);
        await page.evaluate(async()=>{
            const profile=await caches.open('sohub-share-view');
            const keys=await profile.keys();
            if (keys.length!==1 || new URL(keys[0].url).pathname!=='/app/share/owner')
                throw new Error('Unexpected shared view cache entry');
            const hint=await profile.match(keys[0]);
            if (await hint.text()!==document.body.dataset.owner ||
                hint.headers.get('X-SoHub-View')!==document.body.dataset.scope ||
                Array.from(hint.headers.keys()).some(name=>!['x-sohub-view','content-type'].includes(name)))
                throw new Error('The receiver must persist only the opaque identity hint');
            await profile.put('/app/share/owner',new Response(document.body.dataset.owner,
                {headers:{'X-SoHub-View':crypto.randomUUID()}}));
        });
        assert.equal(await share('documents'),undefined,'A stale session cannot accept a document');
        await page.evaluate(async()=>{
            const profile=await caches.open('sohub-share-view');
            await profile.put('/app/share/owner',new Response(document.body.dataset.owner,
                {headers:{'X-SoHub-View':document.body.dataset.scope}}));
        });
        assert(await share('photo'));
        point.capabilities.push('image.receive.v1');
        await page.reload();
        await page.locator('#shared').waitFor();
        if (shots) await page.screenshot({path:shots+'/shared.png'});
        await page.locator('#rows .row').tap();
        await page.waitForFunction(() => document.querySelector('#draft').value === 'écrit par le serveur\nhttps://exemple.test/article');
        await expectConsumed();
        assert.equal(await share('empty'),undefined);
        const docs = await share('documents');
        assert(docs);
        await page.evaluate(id=>{ location.hash='shared='+id; },docs);
        await page.locator('#shared').waitFor();
        assert.match(await page.locator('#shared').innerText(),/réunion\.md.*script\.js/s);
        // This destination accepts pictures but lacks the document capability.
        await page.locator('#rows .row').tap();
        await page.waitForFunction(()=>active?.authorized && active.initialized && !active.syncing);
        assert.equal(await page.evaluate(()=>active.files?.some(item=>item.document) || false),false);
        await page.locator('#back').tap();
        await page.locator('#shared button').tap();
        await expectConsumed();
        point.capabilities.push('send.device.v1');
        // Navigation while decoding a mixed offer must leave the pre-existing draft intact.
        assert(await share('mixed'));
        await page.reload();
        await page.locator('#shared').waitFor();
        await page.evaluate(()=>{
            const decode = HTMLImageElement.prototype.decode;
            HTMLImageElement.prototype.decode = async function() {
                if (this.src.startsWith('blob:') && !this.isConnected && active?.selecting) {
                    HTMLImageElement.prototype.decode = decode;
                    await new Promise(resolve=>window.finishDecode=resolve);
                }
                return decode.call(this);
            };
        });
        await page.locator('#rows .row').tap();
        await page.waitForFunction(()=>window.finishDecode!==undefined);
        assert.equal(await page.evaluate(()=>active.files.length),1);
        await page.locator('#back').tap();
        await page.evaluate(()=>window.finishDecode());
        await page.locator('#shared button').tap();
        await expectConsumed();
        assert(await share('documents'));
        await page.reload();
        await page.locator('#shared').waitFor();
        await page.reload();
        await page.locator('#shared').waitFor();
        // Simulate process loss after saving, before the share cache was removed.
        await page.evaluate(()=>{
            const remove = caches.delete.bind(caches);
            caches.delete = name=>name==='sohub-share' ? Promise.resolve(false) : remove(name);
        });
        await page.locator('#rows .row').tap();
        await page.waitForFunction(()=>active?.files?.filter(item=>item.document).length===2);
        await page.waitForFunction(()=>!active.draftSaving && !active.selecting);
        const other = await view.newPage();
        await other.goto(base+'/app/');
        await other.locator('#shared').waitFor();
        await other.locator('#rows .row').tap();
        await other.waitForFunction(()=>active?.initialized && active.authorized && !active.syncing);
        await other.evaluate(()=>navigator.locks.request('sohub-share',()=>true));
        assert.notEqual(await other.evaluate(()=>active.writer),await page.evaluate(()=>active.writer));
        assert.equal(await other.evaluate(()=>active.files?.length || 0),0);
        await other.close();
        await page.reload();
        await page.locator('#shared').waitFor();
        await page.locator('#rows .row').tap();
        await expectConsumed();
        await page.waitForFunction(()=>active?.initialized && active.authorized && !active.recovering);
        const files = ()=>page.evaluate(()=>Promise.all(active.files.filter(item=>item.document)
            .map(async item=>[item.document.name,await item.file.text()])));
        const expected = [['réunion.md','# notes'],['script.js','code()']];
        assert.deepEqual(await files(),expected);
        assert.equal(await page.locator('#draft').inputValue(),'écrit par le serveur\nhttps://exemple.test/article');
        await page.evaluate(()=>document.dispatchEvent(new Event('sohub-contact')));
        assert.deepEqual(await files(),expected);
        const replay = await share('documents');
        await page.evaluate(id=>{ location.hash='shared='+id; },replay);
        await page.locator('#shared').waitFor();
        await page.locator('#rows .row').tap();
        await page.waitForFunction(()=>active?.authorized && active.initialized && !active.syncing);
        await page.evaluate(()=>navigator.locks.request('sohub-share',()=>true));
        assert.deepEqual(await files(),expected);
        assert.equal(sent,0);
        // Somebody else used this device since: the share disappears unseen.
        await page.evaluate(async () => {
            localStorage.setItem('sohub.share.owner','another person');
        });
        await page.reload();
        await expectConsumed();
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
