// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');

module.exports = async function earlyVoice(page) {
    const field = page.locator('#draft'), mic = page.locator('#dictate'), erase = page.locator('#eraseDictation');
    await field.fill('Avant');
    await page.evaluate(()=>{
        const test = window.voiceTest = {phone:{...phone},calls:[],module:AudioWorklet.prototype.addModule,
            early:AudioContext.prototype.createScriptProcessor,node:AudioWorkletNode};
        const gate = new Promise(resolve=>{test.load=resolve;});
        AudioWorklet.prototype.addModule = ()=>gate;
        AudioContext.prototype.createScriptProcessor = function() {
            const node = new GainNode(this);
            test.begin = ()=>node.onaudioprocess({inputBuffer:{getChannelData:()=>new Float32Array(16000).fill(.1)}});
            return node;
        };
        window.AudioWorkletNode = class extends GainNode {
            constructor(context) {
                super(context);
                this.port = {};
                test.feed = ()=>this.port.onmessage({data:new Float32Array(16000).fill(.2)});
            }
        };
        phone.chosen = ()=>true;
        phone.write = async (sound,signal)=>{
            test.calls.push([sound.length,sound[0]]);
            if (test.calls.length===1) return 'Ancien';
            if (test.calls.length===2) {
                test.signal = signal;
                return new Promise(resolve=>{test.late=resolve;});
            }
            return 'Nouveau';
        };
    });
    assert(await erase.isHidden());
    await mic.tap();
    await page.waitForFunction(()=>!!window.voiceTest.begin);
    await page.evaluate(()=>window.voiceTest.begin());
    await page.waitForFunction(()=>document.querySelector('#draft').value==='Avant Ancien');
    await erase.waitFor();
    await page.evaluate(()=>window.voiceTest.load());
    await page.waitForFunction(()=>!!window.voiceTest.feed);
    await field.fill('Avant Ancien manuel');
    await page.evaluate(()=>window.voiceTest.feed());
    await page.waitForFunction(()=>!!window.voiceTest.late);
    await erase.tap();
    assert.equal(await field.inputValue(),'Avant manuel');
    assert.equal(await mic.getAttribute('data-state'),'listening');
    assert(await page.evaluate(()=>window.voiceTest.signal.aborted));
    await page.evaluate(()=>{
        window.voiceTest.late('Réponse effacée');
        window.voiceTest.feed();
    });
    await page.waitForFunction(()=>document.querySelector('#draft').value==='Avant manuel Nouveau');
    assert.deepEqual(await page.evaluate(()=>window.voiceTest.calls),[[16000,3276],[32000,3276],[16000,6553]]);
    await mic.tap();
    await page.waitForFunction(()=>document.querySelector('#dictate').dataset.state==='idle');
    assert(await erase.isHidden());
    await page.evaluate(()=>{
        const test = window.voiceTest;
        test.feed = null;
        const controller = new AbortController();
        const take = dictation.short({signal:controller.signal,onPreview:text=>test.partial=text});
        test.stop = take.stop;
        test.comment = take.result;
    });
    await page.waitForFunction(()=>!!window.voiceTest.feed);
    await page.evaluate(()=>window.voiceTest.feed());
    await page.waitForFunction(()=>window.voiceTest.partial==='Nouveau');
    const comment = await page.evaluate(()=>{
        window.voiceTest.stop();
        return window.voiceTest.comment;
    });
    assert.equal(comment,'Nouveau');
    assert.equal(await page.evaluate(()=>window.voiceTest.calls.length),4);
    assert.equal(await field.inputValue(),'Avant manuel Nouveau');
    const undo = page.locator('#voiceUndo');
    await field.fill('🌿 mardi matin');
    await field.evaluate(node=>node.setSelectionRange(3,8));
    await page.evaluate(()=>{
        window.voiceTest.feed = null;
        phone.write = async ()=>'Thank you';
    });
    await mic.tap();
    await page.waitForFunction(()=>!!window.voiceTest.feed);
    // A changed caret during recognition must not redirect the replacement.
    await field.evaluate(node=>node.setSelectionRange(0,0));
    await page.evaluate(()=>window.voiceTest.feed());
    await page.waitForFunction(()=>document.querySelector('#draft').value==='🌿 Thank you matin');
    assert.equal(await field.evaluate(node=>node.selectionStart),0);
    await mic.tap();
    await page.waitForFunction(()=>document.querySelector('#dictate').dataset.state==='idle');
    assert.equal(await page.evaluate(()=>dictation.origin(active)),'mixed');
    await field.focus();
    await field.evaluate(node=>node.setSelectionRange(3,12));
    await page.locator('#formatDraft').tap();
    await page.locator('[data-edit="bold"]').tap();
    assert.equal(await field.inputValue(),'🌿 **Thank you** matin');
    assert.equal(await page.evaluate(()=>dictation.origin(active)),'mixed');
    await page.locator('[data-edit="undo"]').tap();
    assert.equal(await page.evaluate(()=>dictation.origin(active)),'mixed');
    await page.locator('#formatDraft').tap();
    await undo.tap();
    assert.equal(await field.inputValue(),'🌿 mardi matin');
    assert.equal(await page.evaluate(()=>dictation.origin(active)),undefined);
    await undo.tap();
    assert.equal(await field.inputValue(),'🌿 Thank you matin');
    await undo.tap();
    const fail = route => route.fulfill({status:400,body:''});
    await page.route('**/app/dictation',fail);
    await page.evaluate(()=>{
        window.voiceTest.feed = null;
        phone.write = async ()=>{ throw Error('unavailable'); };
    });
    await field.evaluate(node=>node.setSelectionRange(3,8));
    await mic.tap();
    await page.waitForFunction(()=>!!window.voiceTest.feed);
    await page.evaluate(()=>window.voiceTest.feed());
    await mic.tap();
    await page.waitForFunction(()=>document.querySelector('#dictate').dataset.state==='idle');
    assert.equal(await field.inputValue(),'🌿 mardi matin');
    assert.equal(await page.evaluate(()=>dictation.origin(active)),undefined);
    await page.unroute('**/app/dictation',fail);
    await field.fill('Tout autre texte');
    assert(await undo.isHidden(),'Manual changes invalidate redo');
    await page.evaluate(()=>{
        window.voiceTest.feed = null;
        phone.write = async (_,signal)=>{
            window.voiceTest.cancel = signal;
            return new Promise(resolve=>{ window.voiceTest.afterCancel = resolve; });
        };
    });
    await mic.tap();
    await page.waitForFunction(()=>!!window.voiceTest.feed);
    await page.evaluate(()=>window.voiceTest.feed());
    await page.waitForFunction(()=>!!window.voiceTest.afterCancel);
    await undo.tap();
    assert.equal(await mic.getAttribute('data-state'),'idle');
    assert(await page.evaluate(()=>window.voiceTest.cancel.aborted));
    await page.evaluate(()=>window.voiceTest.afterCancel('Too late'));
    assert.equal(await field.inputValue(),'Tout autre texte');
    await page.evaluate(()=>{
        const test = window.voiceTest;
        Object.assign(phone,test.phone);
        AudioWorklet.prototype.addModule = test.module;
        AudioContext.prototype.createScriptProcessor = test.early;
        window.AudioWorkletNode = test.node;
        delete window.voiceTest;
    });
};
