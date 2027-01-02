// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const { chromium } = require(process.env.PW);

// Speech becomes text in the editor, at the caret, and is never sent by itself. A refused try is repeated.
// SOHUB_SPEECH_SOUND and SOHUB_SPEECH_REAL use a real recording and the real service instead of the simulated one, SOHUB_SPEECH_LIVE from its first words.
module.exports = async function dictate(context, base, {androidCaret=false, fixtureBrowser=null}={}) {
    const sound = process.env.SOHUB_SPEECH_SOUND, real = process.env.SOHUB_SPEECH_REAL;
    const browser = fixtureBrowser || await chromium.launch(module.exports.launchOptions(sound));
    const page = await browser.newPage({
        ...(androidCaret ? {userAgent:require(process.env.PW).devices['Pixel 7'].userAgent} : {}),
        locale:'fr-FR', viewport:{width:360,height:780}, isMobile:true, hasTouch:true, permissions:['microphone'], bypassCSP:true,
        extraHTTPHeaders:{'X-Fixture-Key':process.env.SOHUB_FIXTURE_KEY, Authorization:'Bearer test-web-phone'}});
    const report = require('./browser-health.cjs')(page.context());
    page.setDefaultTimeout(20000);
    const errors = [], sizes = [], sends = [], shots = process.env.SOHUB_TEST_SHOTS;
    let refuse = true, live = !!process.env.SOHUB_SPEECH_LIVE, down = false, sample = false;
    page.on('pageerror', e => { errors.push(e.message); console.error(e.message); });
    const later = new Date(Date.now()+3600000).toISOString();
    const point = {name:'Orion Claude',id:crypto.randomUUID(),capabilities:['text.receive.v1','sync.session.v1'],session_until:later,
        activity:{client:'claude',project:'Journal',server:'Orion',state:'idle',observed_at:new Date().toISOString()}};
    await page.route(base+'/app/dictation', async route => {
        if (route.request().method() === 'GET') return route.fulfill({status:204,headers:{'X-SoHub-Live':live ? '1' : '0'}});
        const raw = route.request().postDataBuffer();
        sizes.push(raw.length);
        if (sample) return route.fulfill({json:{text:'Le rapport est prêt. Ready to review.'}});
        if (down) return route.fulfill({status:400});
        if (refuse) { refuse = false; return route.fulfill({status:503}); }
        if (!real) return route.fulfill({json:{text:live ? 'un deux trois sohub cinq six'.split(' ').slice(0,1+Math.floor(raw.length/32000)).join(' ') : 'so hub, sowapps, codex, omniscenda. moncodex et codex.fr'}});
        const answer = await fetch(real+'/text',{method:'POST',headers:{'Content-Type':'application/octet-stream'},body:raw});
        return route.fulfill({status:answer.status,contentType:'application/json',body:await answer.text()});
    });
    // The sound thread asks for its module without the headers that identify the test page. Hand it over instead.
    await page.addInitScript(() => {
        const plain = AudioWorklet.prototype.addModule;
        AudioWorklet.prototype.addModule = async function (url) {
            const code = await (await fetch(url)).text();
            return plain.call(this,URL.createObjectURL(new Blob([code],{type:'text/javascript'})));
        };
        const stop = MediaStreamTrack.prototype.stop;
        MediaStreamTrack.prototype.stop = function () { window.released = true; return stop.call(this); };
    });
    await page.route(base+'/app/v1/**', route => {
        const url = route.request().url(), body = route.request().postDataJSON();
        if (url.includes('messages.send')) {
            sends.push(body.input);
            return route.fulfill({json:{request_id:body.request_id,result:{
                id:crypto.randomUUID(),contact_point_id:point.id,created_at:new Date().toISOString(),
                content:body.input.content,deliveries:[{state:'recorded'}],
            }}});
        }
        const result = url.includes('contacts.list') ? {items:[point]} : url.includes('messages.list') ? {items:[],activity:point.activity,session_until:later} : {items:[]};
        return route.fulfill({json:{request_id:body?.request_id,result}});
    });
    try {
        await page.goto(base+'/app/');
        await page.locator('#rows .row').first().tap();
        const mic = page.locator('#dictate'), field = page.locator('#draft'), send = page.locator('.primary');
        const labels = require('../../web/locales/fr.json');
        const size = () => send.evaluate(node => [node.offsetWidth,node.offsetHeight]);
        const checkSendNow = async () => {
            assert(await send.isEnabled());
            assert.equal(await send.getAttribute('aria-label'),labels.sendNow);
            assert.equal(await send.innerText(),labels.sendNow);
        };
        await mic.waitFor();
        await field.fill('Avant après');
        await field.evaluate(node => node.setSelectionRange(5,5));
        const writingWidth = await field.evaluate(node => node.offsetWidth);
        const compact = await mic.evaluate(node => node.offsetWidth);
        await mic.tap();
        await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
        await page.waitForTimeout(sound ? 6500 : 1500);
        assert((await mic.boundingBox()).width > 2*compact);
        assert.equal(await field.evaluate(node => node.offsetWidth),writingWidth,'The microphone never takes space from the text');
        assert.equal(await mic.getAttribute('aria-label'),labels.dictateStop);
        assert(await mic.locator('.voiceLevel').isVisible());
        assert(await mic.evaluate(node => node.style.getPropertyValue('--level').length > 0));
        await page.waitForFunction(() => document.querySelector('#dictate .voiceDetails span').textContent !== '0:00');
        assert.match(await mic.locator('.voiceDetails span').first().textContent(),/^\d+:\d\d$/);
        if (shots) await page.screenshot({path:shots+'/dictate.png'});
        // A delivery during a dictation never reloads the page.
        assert.equal(await page.evaluate(() => document.dispatchEvent(new Event('sohub-before-update',{cancelable:true}))),false);
        await mic.tap();
        await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'writing');
        assert(await mic.isDisabled());
        await checkSendNow();
        await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'idle');
        await page.waitForFunction(width => document.querySelector('#dictate').offsetWidth === width,compact);
        const text = await field.evaluate(node=>node.value);
        if (!sizes.length) console.log('Nothing recorded');
        if (real) console.log('Heard:',text);
        else assert.equal(text,'Avant SoHub, Sowapps, Codex, Omniscenda. moncodex et codex.fr après');
        assert.equal(sizes.length,2,'One recording, asked again after a refusal');
        assert(sizes[0] === sizes[1] && sizes[0] > 16000 && sizes[0] < 32000*12);
        assert.equal(sends.length,0,'The person sends, never the dictation');
        if (androidCaret) {
            assert.equal(await field.getAttribute('contenteditable'),'true');
            assert.equal(await field.textContent(),text);
            assert.equal(await page.evaluate(()=>dictation.origin(active)),'mixed');
            await field.focus();
            await field.evaluate(node=>node.setSelectionRange(node.value.length,node.value.length));
            await page.keyboard.type(' suite');
            assert.equal(await field.textContent(),text+' suite');
            assert.equal(await page.evaluate(()=>dictation.origin(active)),'mixed');
            assert.deepEqual(errors,[]);
            return;
        }
        // Back to the list: the microphone closes at once, and the words wait for their conversation without touching its draft.
        await page.evaluate(() => { window.released = false; });
        const draft = await field.inputValue();
        await mic.tap();
        await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
        await checkSendNow();
        await page.waitForTimeout(900);
        await page.locator('#back').tap();
        await page.waitForFunction(() => window.released);
        await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'idle');
        await page.locator('#rows .row').first().tap();
        if (!real) await page.waitForFunction(() => document.querySelector('#draft').value.split('SoHub, Sowapps, Codex, Omniscenda. moncodex et codex.fr').length === 3);
        for (const word of draft.split(/\s+/)) assert((await field.inputValue()).includes(word),'The draft is still there');
        // Feed known samples into the editor. Silence must not elicit even a provisional response.
        if (!real && !live) {
            sample = true;
            const count = sizes.length;
            await page.evaluate(() => {
                AudioContext.prototype.createScriptProcessor = undefined;
                window.AudioWorkletNode = class extends GainNode {
                    constructor(context) {
                        super(context);
                        this.port = {};
                        const audio = new Float32Array(5 * 16000);
                        if (window.speechSample) {
                            audio.fill(.1,16000,24000);
                            audio.fill(.001,40000,48000);
                        }
                        queueMicrotask(() => this.port.onmessage({data:audio}));
                    }
                };
            });
            await page.evaluate(() => { active.point.activity.project = 'Rapport'; });
            await field.fill('Draft');
            for (const speech of [false,true]) {
                await page.evaluate(value => { window.speechSample = value; },speech);
                await mic.tap();
                await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
                await mic.tap();
                await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'idle');
                if (!speech) {
                    assert.equal(await field.inputValue(),'Draft');
                    assert.equal(sizes.length,count,'No words and no request on silent input');
                }
            }
            assert.deepEqual(sizes.slice(count),[2*(32000+2*5600)],'Preserve the pause, quiet ending and both 350 ms margins');
            assert.equal(await field.inputValue(),'Draft Le rapport est prêt. Ready to review.');
            assert.equal(sends.length,0);
            const suggestion = page.locator('#voiceTerm');
            await suggestion.getByRole('button',{name:labels.voiceTermKeep}).tap();
            assert(await suggestion.isHidden());
            assert.equal(await field.inputValue(),'Draft Le rapport est prêt. Ready to review.');
            await page.evaluate(project => { active.point.activity.project = project; },point.activity.project);
            sample = false;
        }
        // Live: the words appear while the person speaks, replace themselves, and respect a correction.
        if (!real) {
            await page.setViewportSize({width:320,height:680});
            await page.emulateMedia({reducedMotion:'reduce'});
            point.capabilities.push('image.receive.v1','turn.steer.v1');
            live = true;
            await page.reload();
            // The page comes back to its conversation.
            await mic.waitFor();
            await page.waitForFunction(() => active?.initialized);
            // Provisional words depend on PCM length. Chrome's test mic beeps
            // with variable silence. Step the live chunks at each assertion.
            await require('./dictation-start.cjs')(page);
            await page.evaluate(() => {
                AudioContext.prototype.createScriptProcessor = undefined;
                window.AudioWorkletNode = class extends GainNode {
                    constructor(context) {
                        super(context);
                        this.port = {};
                        window.samples = data => this.port.onmessage({data});
                        window.feed = (seconds,level) => window.samples(new Float32Array(seconds*16000).fill(level));
                        queueMicrotask(() => window.feed(1,0));
                    }
                };
            });
            const feed = seconds => page.evaluate(length => window.feed(length,.1),seconds);
            await field.fill('Avant après');
            await field.evaluate(node => { node.setSelectionRange(5,5); node.blur(); });
            const beforeLive = sizes.length;
            await mic.tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
            await page.waitForTimeout(600);
            assert.equal(sizes.length,beforeLive,'No provisional request on digital silence');
            assert.equal(await field.inputValue(),'Avant après');
            await feed(1);
            await page.waitForFunction(() => document.querySelector('#draft').value === 'Avant un deux après');
            assert.equal(sizes.at(-1),2*(16000+5600),'First word keeps a margin after leading silence');
            assert(await page.locator('#attach').isVisible());
            assert(await page.locator('#interrupt').isVisible());
            assert(await page.evaluate(() => {
                const mic = document.querySelector('#dictate'), bar = document.querySelector('.compose');
                return mic.getBoundingClientRect().right <= innerWidth && bar.clientWidth === bar.scrollWidth
                    && document.querySelector('#draft').offsetWidth === bar.clientWidth
                    && getComputedStyle(mic.querySelector('.voiceLevel i')).transform === 'none';
            }),'At 320 px the meter can stand still and the entire stop control remains visible');
            assert.equal(await field.evaluate(node => document.activeElement === node && node.inputMode),'none','Open without the keyboard');
            await feed(2);
            await page.waitForFunction(() => /^Avant un deux trois SoHub( cinq)?( six)? après$/.test(document.querySelector('#draft').value));
            if (shots) await page.screenshot({path:shots+'/dictate-live.png'});
            await field.evaluate(node => { node.setRangeText('2',9,13,'end'); node.dispatchEvent(new Event('input',{bubbles:true})); });
            await feed(1);
            await page.waitForFunction(() => /^Avant un 2 trois SoHub( cinq| six)* un deux.* après$/.test(document.querySelector('#draft').value));
            assert.equal(await field.evaluate(node => node.selectionStart),10,'The caret stays where the person corrects');
            await mic.tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'idle');
            assert.match(await field.inputValue(),/^Avant un 2 trois SoHub( cinq| six)* un( deux| trois| SoHub| cinq| six)* après$/);
            // The service stops: the words already written stay, and what is missing is marked.
            await page.evaluate(() => {
                active.point.capabilities = active.point.capabilities.filter(value => value !== 'image.receive.v1');
                controls();
            });
            await field.fill('');
            assert(await mic.evaluate(node => node.getBoundingClientRect().right <= innerWidth),'Dictate remains visible without image shortcuts');
            await mic.tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
            assert(await send.isDisabled(),'Silence alone provides nothing to send');
            const emptySize = await size();
            await feed(1);
            await page.waitForFunction(() => document.querySelector('#draft').value === 'un deux');
            await checkSendNow();
            assert.deepEqual(await size(),emptySize,'Send now occupies the same space as Send');
            assert(await mic.evaluate(node => node.getBoundingClientRect().right <= innerWidth),'Stop remains visible without image shortcuts');
            down = true;
            const refusal = page.waitForResponse(r => r.url().endsWith('/app/dictation') && r.status()===400);
            await feed(1);
            await refusal;
            await mic.tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'idle');
            assert.match(await field.inputValue(),/^un deux( trois)? \[…\]$/);
            // A failed final pass can lose just one quiet syllable. The same
            // duration of digital silence must not report a missing word.
            for (const level of [.0003,0]) {
                down = false;
                await field.fill('');
                await mic.tap();
                await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
                await feed(1);
                await page.waitForFunction(() => document.querySelector('#draft').value === 'un deux');
                down = true;
                const failed = page.waitForResponse(r => r.url().endsWith('/app/dictation') && r.status()===400);
                await page.evaluate(value => window.feed(.35,value),level);
                await mic.tap();
                await failed;
                await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'idle');
                assert.equal(await field.inputValue(),level ? 'un deux […]' : 'un deux');
            }
            down = false;
            // Ninety seconds, with a pause after each phrase. Each final request
            // must contain just the new passage, with every word still in order.
            await field.fill('');
            await mic.tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
            const first = sizes.length;
            let transcript = '';
            for (let phrase = 0; phrase < 9; phrase++) {
                await page.evaluate(duration => { window.feed(duration,.1); window.feed(1,0); },phrase ? 9 : 8);
                transcript += (phrase ? ' ' : '') + 'un deux trois SoHub cinq six';
                await page.waitForFunction(expected => document.querySelector('#draft').value === expected,transcript);
            }
            assert.deepEqual(sizes.slice(first),[8.7,...Array(8).fill(9.65)].map(seconds => seconds*32000));
            await feed(1);
            await page.waitForFunction(expected => document.querySelector('#draft').value === expected,transcript + ' un deux');
            await mic.tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'idle');
            assert.equal(sizes.length,first+10,'No repeated recognition for an unchanged live preview');
            assert.equal(await field.inputValue(),transcript + ' un deux');
            // Repeat the same words, correct only the provisional copy and keep speaking.
            await field.fill('Note un deux');
            await mic.tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
            await feed(1);
            await page.waitForFunction(() => document.querySelector('#draft').value === 'Note un deux un deux');
            await field.fill('Note un deux correction');
            await feed(1);
            await page.waitForFunction(() => document.querySelector('#draft').value === 'Note un deux correction un deux');
            await mic.tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'idle');
            // A 200 ms breath after ten seconds should settle the passage and
            // keep the next words independent of it.
            await field.fill('');
            await mic.tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
            const breath = sizes.length;
            await page.evaluate(() => { window.feed(9,.1); window.feed(.2,0); window.feed(1,.1); });
            await page.waitForFunction(() => document.querySelector('#draft').value === 'un deux trois SoHub cinq six un deux');
            await mic.tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'idle');
            assert.deepEqual(sizes.slice(breath),[302400,35200],'The short breath is split in the middle');
            // Use an early breath in fast speech. A single quiet frame
            // inside a word must not be enough to cut it.
            for (const gap of [.1,.2]) {
                await field.fill('');
                await mic.tap();
                await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
                const from = sizes.length;
                await page.evaluate(gap => { window.feed(5,.1); window.feed(gap,0); window.feed(1,.1); },gap);
                await page.waitForFunction(() => document.querySelector('#draft').value.length > 0);
                await mic.tap();
                await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'idle');
                assert.deepEqual(sizes.slice(from),gap === .2 ? [174400,35200] : [206400], 'Breath '+gap);
            }
            // A stop while the last preview is in flight must reuse it.
            // The same take offers the project's spelling for the dictated word only, never for the typed one.
            await field.fill('unique ');
            const { project } = point.activity;
            point.activity.project = 'Uniqué';
            await page.evaluate(name => { active.point.activity.project = name; },point.activity.project);
            await mic.tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
            await page.evaluate(() => {
                window.restorePhone = {...phone};
                window.released = false;
                window.calls = 0;
                phone.chosen = () => true;
                phone.write = () => ++window.calls === 1
                    ? new Promise(resolve => { window.finishPreview = resolve; })
                    : Promise.resolve('Repeated');
            });
            await feed(1);
            await page.waitForFunction(() => window.calls === 1);
            await mic.tap();
            await page.waitForFunction(() => window.released);
            await page.evaluate(() => window.finishPreview('Unique'));
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'idle');
            assert.equal(await page.evaluate(() => { Object.assign(phone,window.restorePhone); return window.calls; }),1);
            assert.equal(await field.inputValue(),'unique Unique');
            const offer = page.locator('#voiceTerm'), submitted = sends.length;
            await offer.getByRole('button',{name:labels.voiceTermApply}).tap();
            assert.equal(await field.inputValue(),'unique Uniqué');
            await offer.getByRole('button',{name:labels.voiceTermUndo}).tap();
            assert.equal(await field.inputValue(),'unique Unique');
            assert.equal(sends.length,submitted,'Neither the correction nor its undo sends');
            point.activity.project = project;
            await page.evaluate(name => { active.point.activity.project = name; },project);
            // The microphone keeps sending samples after the last words.
            // Only reuse the exact recognizer input of this passage.
            for (const ending of ['silence','quiet word','corrected','pending']) {
                await field.fill('');
                await mic.tap();
                await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
                await page.evaluate(ending => {
                    window.calls = 0;
                    window.released = false;
                    phone.chosen = () => true;
                    phone.write = () => {
                        if (++window.calls > 1) return Promise.resolve('Final word');
                        if (ending === 'pending') return new Promise(resolve => { window.finishPreview = resolve; });
                        return Promise.resolve('Preview');
                    };
                    window.feed(2,.1);
                    window.feed(.4,0);
                },ending);
                if (ending === 'pending') await page.waitForFunction(() => window.calls === 1);
                else await page.waitForFunction(() => document.querySelector('#draft').value === 'Preview');
                if (ending === 'corrected') await field.fill('My correction');
                if (ending === 'silence') {
                    await page.evaluate(() => window.feed(1.2,0));
                    await page.waitForTimeout(600);
                    assert.equal(await page.evaluate(() => window.calls),1,'No repeated preview during a pause');
                } else await page.evaluate(() => window.feed(.2,0));
                await mic.tap();
                await page.evaluate(ending => window.feed(.1,ending === 'quiet word' ? .0003 : 0),ending);
                await page.waitForFunction(() => window.released);
                if (ending === 'pending') await page.evaluate(() => window.finishPreview('Preview'));
                await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'idle');
                assert.equal(await page.evaluate(() => { Object.assign(phone,window.restorePhone); return window.calls; }),
                    ending === 'quiet word' ? 2 : 1,ending);
                assert.equal(await field.inputValue(),ending === 'corrected' ? 'My correction' :
                    ending === 'quiet word' ? 'Final word' : 'Preview',ending);
            }
            // A failed preview on identical sound must still be retried on Stop.
            await field.fill('');
            down = true;
            await mic.tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
            const retryAt = sizes.length;
            const failedPreview = page.waitForResponse(r => r.url().endsWith('/app/dictation') && r.status() === 400);
            await page.evaluate(() => { window.feed(2,.1); window.feed(.5,0); });
            await failedPreview;
            down = false;
            await mic.tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'idle');
            assert.deepEqual(sizes.slice(retryAt),[86400,86400]);
            assert.equal(await field.inputValue(),'un deux trois');
            // Continuous, accelerated 16 kHz audio including the first silent second.
            // A marker in every spoken second must reach the editor exactly once.
            for (const seconds of [30,60,90,120,180]) {
                await field.fill('');
                await mic.tap();
                await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
                await page.evaluate(seconds => {
                    window.restorePhone = {...phone};
                    const counts = window.counts = {longest:0,pending:0,peak:0,samples:0};
                    phone.chosen = () => true;
                    phone.write = async sound => {
                        counts.longest = Math.max(counts.longest,sound.length);
                        counts.peak = Math.max(counts.peak,++counts.pending);
                        counts.samples += sound.length;
                        await new Promise(resolve => setTimeout(resolve,25));
                        const words = [];
                        for (const sample of sound) if (sample >= 8192) words.push('mot'+(sample-8192));
                        counts.pending--;
                        return words.join(' ');
                    };
                    const stream = new Float32Array(16000*(seconds-1)).fill(.1);
                    for (let i=1; i<seconds; i++) stream[16000*i-8000] = (8192+i+.5)/32767;
                    for (let at=0; at<stream.length; at+=1024) window.samples(stream.subarray(at,at+1024));
                    document.querySelector('#dictate').click();
                },seconds);
                await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'idle');
                const counts = await page.evaluate(() => { Object.assign(phone,window.restorePhone); return window.counts; });
                assert.equal(counts.peak,1,'Final passages are serialized');
                assert(counts.longest <= 15*16000+1024,'The recognizer sees bounded passages under load');
                assert.equal(counts.samples,(seconds-1)*16000+5600,'Only leading silence was trimmed');
                assert.equal(await field.inputValue(),Array.from({length:seconds-1},(_,i) => 'mot'+(i+1)).join(' '));
                assert.equal(sends.length,0);
            }
            // Hold one recognition across each send. Feed 16 kHz samples in accelerated time.
            // The phone can still answer after a send, even when a fetch could have been aborted.
            const startSpeech = async () => {
                await mic.tap();
                await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
                await feed(1);
                await page.waitForFunction(() => document.querySelector('#draft').value === 'un deux');
            };
            const sendVisible = async text => {
                const sent = page.waitForRequest(r => r.url().endsWith('messages.send.v1'));
                await send.tap();
                assert.equal(await mic.getAttribute('data-state'),'idle');
                assert(await page.evaluate(() => window.released),'The microphone closes at the press');
                assert.equal(await field.inputValue(),'');
                assert.equal(await send.getAttribute('aria-label'),labels.send);
                assert(await send.isDisabled());
                const {input} = (await sent).postDataJSON();
                assert.equal(input.content.text,text);
                if (text.startsWith('  Correction ')) assert.equal(input.content.dictation,'mixed');
                assert.equal(input.target.id,point.id);
            };
            await field.fill('');
            await startSpeech();
            for (const seconds of [30,60,90,120,180]) {
                const before = sizes.length;
                await page.evaluate(() => {
                    window.released = false;
                    window.calls = 0;
                    window.restorePhone = {...phone};
                    phone.chosen = () => true;
                    phone.write = () => new Promise((resolve,reject) => {
                        window.calls++;
                        window.complete = fail => {
                            if (fail) reject(new Error('late failure'));
                            else resolve('Too late');
                        };
                    });
                });
                // Two seconds already recorded, including the initial second of silence.
                for (let left = seconds-2; left > 0; left -= 43) await feed(Math.min(left,43));
                await page.waitForFunction(() => window.calls > 0,null,{timeout:2500});
                assert.equal(await page.evaluate(() => window.calls),1,'One pending recognition at ' + seconds + ' seconds');
                const text = '  Correction ' + seconds + '\n' + await field.inputValue() + ' ';
                await field.fill(text);
                if (seconds === 60) {
                    await mic.tap();
                    await page.waitForFunction(() => window.released);
                    assert.equal(await mic.getAttribute('data-state'),'writing');
                }
                await checkSendNow();
                await sendVisible(text);
                await page.evaluate(() => Object.assign(phone,window.restorePhone));
                if (seconds < 180) {
                    // Begin the next recording before releasing the previous answer.
                    await startSpeech();
                } else await field.fill('Following draft');
                await page.evaluate(fail => window.complete(fail),seconds === 60);
                await page.waitForTimeout(400);
                assert.equal(await field.inputValue(),seconds < 180 ? 'un deux' : 'Following draft');
                assert.equal(await mic.getAttribute('data-state'),seconds < 180 ? 'listening' : 'idle');
                assert.equal(sizes.length,before + Number(seconds < 180),'No final pass, queued work or fallback after sending');
            }
            assert.equal(sends.length,5,'One message per tap');
            // A rejected draft must leave the microphone available for corrections.
            await field.fill('é'.repeat(8200));
            await mic.tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
            await send.tap();
            assert.equal(await mic.getAttribute('data-state'),'listening');
            assert.equal((await field.inputValue()).length,8200);
            assert.equal(sends.length,5);
            // Stop normally keeps another 350 ms of sound. Send now takes precedence even in this window.
            await field.fill('Dernière phrase');
            await page.evaluate(() => {
                window.released = false;
                const original = window.fetch;
                window.fetch = (url,options) => {
                    if (url !== '/app/dictation' || options?.method !== 'POST') return original(url,options);
                    window.fetch = original;
                    window.recognition = options.signal;
                    return new Promise((resolve,reject) => options.signal.addEventListener('abort',() => reject(options.signal.reason)));
                };
            });
            await feed(1);
            await page.waitForFunction(() => !!window.recognition);
            const count = sizes.length;
            const request = page.waitForRequest(r => r.url().endsWith('messages.send.v1'));
            assert(await page.evaluate(() => {
                document.querySelector('#dictate').click();
                document.querySelector('.primary').click();
                return window.released && window.recognition.aborted && !document.querySelector('#draft').value;
            }),'The track and pending recognition stop in the submit handler');
            assert.equal((await request).postDataJSON().input.content.text,'Dernière phrase');
            await page.waitForTimeout(400);
            assert.equal(sizes.length,count);
            assert.equal(sends.length,6);
            // A correction made during the first final pass survives a trip
            // through the directory. Both passages finish off-screen. Only
            // reopening the draft reveals that the first needs a repair.
            for (const sendEarly of [false,true]) {
                await field.fill('');
                await page.evaluate(() => {
                    window.released = false;
                    window.restorePhone = {...phone};
                    const test = window.repair = {lengths:[]};
                    phone.chosen = () => true;
                    phone.write = (sound,signal) => {
                        test.lengths.push(sound.length);
                        switch (test.lengths.length) {
                            case 1: return Promise.resolve('Début');
                            case 2: return new Promise(resolve => { test.final = resolve; });
                            case 3: return Promise.resolve('Ensuite');
                            case 4: return new Promise(resolve => {
                                test.signal = signal;
                                test.complete = resolve;
                            });
                            default: throw new Error('Unexpected dictation pass');
                        }
                    };
                });
                await mic.tap();
                await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
                await feed(1);
                await page.waitForFunction(() => document.querySelector('#draft').value === 'Début');
                await feed(13);
                await page.waitForFunction(() => !!window.repair.final);
                await field.fill('Corrigé');
                await page.locator('#back').tap();
                await page.waitForFunction(() => window.released && document.querySelector('#dictate').dataset.state === 'writing');
                await page.evaluate(() => window.repair.final('Début suite'));
                await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'idle');
                assert.equal(await page.evaluate(() => window.repair.lengths.length),3);
                await page.locator('#rows .row').first().tap();
                await page.waitForFunction(() => !!window.repair.complete);
                assert.equal(await field.inputValue(),'Corrigé','The second passage cannot overtake the correction');
                const [preview,first,second,rest] = await page.evaluate(() => window.repair.lengths);
                assert.equal(rest,first-preview);
                assert.equal(rest+second,13*16000,'Each remaining sample is written once');
                if (sendEarly) {
                    await sendVisible('Corrigé');
                    assert(await page.evaluate(() => window.repair.signal.aborted));
                    await field.fill('Brouillon suivant');
                }
                await page.evaluate(() => window.repair.complete('Suite'));
                await page.waitForTimeout(400);
                assert.equal(await field.inputValue(),sendEarly ? 'Brouillon suivant' : 'Corrigé Suite Ensuite');
                assert.equal(await page.evaluate(() => {
                    Object.assign(phone,window.restorePhone);
                    return window.repair.lengths.length;
                }),4);
                assert.equal(sends.length,sendEarly ? 7 : 6);
            }
            // Permission still pending or revoked: do not pulse red or leave the control stuck.
            await page.evaluate(() => {
                navigator.mediaDevices.getUserMedia = () => new Promise((resolve,reject) => {
                    window.denyMic = () => reject(new DOMException('Denied','NotAllowedError'));
                });
            });
            await mic.tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'opening');
            assert(!(await mic.locator('.voiceLevel').isVisible()));
            await page.evaluate(() => window.denyMic());
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'idle');
            assert.equal(await mic.evaluate(node => node.offsetWidth),compact);
            const sent = sends.length;
            const error = page.locator('#conversation .voiceError');
            const restart = error.locator('button');
            const shows = async message => {
                await error.getByText(message).waitFor();
                assert.equal(await mic.getAttribute('data-state'),'idle');
                assert.equal(await field.inputValue(),'Correction tapée');
            };
            await field.fill('Correction tapée');
            await shows(labels.dictateDenied);
            // Unanswered permission ends by itself. A stream granted later is released.
            await page.evaluate(() => {
                const real = window.setTimeout;
                window.setTimeout = (run,time,...rest) => real(run,time >= 5000 ? 2000 : time,...rest);
                navigator.mediaDevices.getUserMedia = () => new Promise(resolve => {
                    window.grantMic = () => resolve({getTracks:() => [{stop:() => { window.lateReleased = true; }}]});
                });
            });
            await restart.tap();
            await shows(labels.dictateAbsent);
            await page.evaluate(() => window.grantMic());
            await page.waitForFunction(() => window.lateReleased);
            // A granted microphone that never delivers a sample.
            await page.evaluate(() => {
                delete navigator.mediaDevices.getUserMedia;
                window.AudioWorkletNode = class extends GainNode {
                    constructor(context) { super(context); this.port = {}; }
                };
            });
            await restart.tap();
            await shows(labels.dictateAbsent);
            // A provider that never answers, nor listens to cancellation.
            await page.evaluate(() => {
                window.restorePhone = {...phone};
                phone.chosen = () => true;
                phone.write = () => new Promise(() => {});
                window.AudioWorkletNode = class extends GainNode {
                    constructor(context) {
                        super(context);
                        this.port = {};
                        queueMicrotask(() => this.port.onmessage({data:new Float32Array(16000).fill(.1)}));
                    }
                };
            });
            await restart.tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
            assert.equal(await restart.count(),0);
            await mic.tap();
            await shows(labels.dictateFailed);
            assert.equal(sends.length,sent);
            await page.evaluate(() => Object.assign(phone,window.restorePhone));
            await field.fill('Avant après');
            live = false;
            await page.reload();
            // The page comes back to its conversation.
            await mic.waitFor();
            await page.waitForFunction(() => active?.initialized);
        }
        // The session opens again during a dictation: its new editor receives the words.
        if (!real) {
            await page.setViewportSize({width:1280,height:800});
            await field.fill('');
            const desktopWidth = (await field.boundingBox()).width;
            await mic.tap();
            await page.waitForFunction(() => document.querySelector('#dictate').dataset.state === 'listening');
            assert((await field.boundingBox()).width >= desktopWidth,'Desktop editor can use the space beneath the tools');
            await page.waitForTimeout(900);
            await page.evaluate(() => {
                const former = active;
                former.point = {...former.point,archived_at:new Date().toISOString(),capabilities:[]};
                select({...former.point,id:crypto.randomUUID(),archived_at:undefined,capabilities:['text.receive.v1','sync.session.v1']},former);
            });
            await page.waitForFunction(() => document.querySelector('#draft').value.trim() === 'SoHub, Sowapps, Codex, Omniscenda. moncodex et codex.fr');
        }
        assert.deepEqual(errors,[]);
        console.log('Dictation written at the caret and left to the person');
    } catch (error) {
        report('dictate',error);
        throw error;
    } finally {
        if (fixtureBrowser) await page.context().close();
        else await browser.close();
    }
};

module.exports.launchOptions = sound => ({
    args:['--use-fake-ui-for-media-stream','--use-fake-device-for-media-stream',
        ...(sound ? ['--use-file-for-fake-audio-capture='+sound+'%noloop'] : [])]
});
