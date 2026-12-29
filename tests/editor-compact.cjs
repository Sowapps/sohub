// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Isolate the actual composer, Android input adapter and message renderer from transport.
const {chromium} = require(process.env.PW || 'playwright');
const assert = require('node:assert/strict');

async function exercise(browser, android) {
    const page = await browser.newPage(android
        ? {viewport:{width:320,height:560},hasTouch:true,isMobile:true,userAgent:'Android Chrome'}
        : {viewport:{width:1024,height:700}});
    const errors = [];
    page.on('pageerror',error=>errors.push(error.message));
    page.on('request',request=>errors.push(request.url()));
    page.setDefaultTimeout(3000);
    await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1">
        <section id="conversation" style="padding-inline:18px"><form><div class="draftContext">file.png · Reply</div>
        <div class="compose"><div class="composeTools"><button id="attach" type="button">+</button>
        <div id="shortcuts" hidden></div><button id="dictate" type="button">Mic</button></div>
        <textarea id="draft" required maxlength="16384"></textarea>
        <button class="primary" type="submit">Send</button></div></form></section>`);
    for (const style of ['app','conversation','touch']) await page.addStyleTag({path:'web/'+style+'.css'});
    for (const script of ['keyboard','messages','editor']) await page.addScriptTag({path:'web/'+script+'.js'});
    await page.evaluate(copy=>{
        Object.assign(window,{t:copy,$:selector=>document.querySelector(selector),blocked:false,
            element:(tag,text,className='')=>Object.assign(document.createElement(tag),{textContent:text,className}),
            active:{point:{name:'Mobile Codex',id:'here'},authorized:true,initialized:true,text:''},
            chats:new Map([['other',{point:{name:'Unrelated Claude'}}]]),
            canWrite:point=>!point.archived_at,dictation:null,submits:0});
        bindDraftKeyboard($('#draft'),()=>{},()=>{});
        window.field = $('#draft');
        // The conversation keeps the keyboard open when a composer button is tapped.
        $('#conversation').addEventListener('pointerdown',event=>{
            if (document.activeElement===field && event.target.closest('button')) event.preventDefault();
        });
        window.editor = bindDraftEditor(field);
        window.write = (text,from=0,to=text.length)=>{
            field.focus();
            field.value = text;
            field.setSelectionRange(from,to);
            field.dispatchEvent(new Event('input',{bubbles:true}));
        };
        field.form.onsubmit = event=>{ event.preventDefault(); submits++; };
        field.oninput = ()=>{ active.text = field.value; editor.sync(); };
        write('😀 guide ici',3,8);
    },require(android ? '../web/locales/fr.json' : '../web/locales/en.json'));
    const click = action=>page.locator('[data-edit="'+action+'"]').click();
    const text = ()=>page.evaluate(()=>field.value);
    const toggle = page.locator('#formatDraft');
    assert.equal(await page.locator('#draftTools').isVisible(),false);
    assert.equal(await page.locator('#draft').evaluate(node=>node.tagName),android?'DIV':'TEXTAREA');
    if (android) {
        await page.evaluate(()=>{
            $('#dictate').hidden = true;
            $('#shortcuts').hidden = false;
            for (const label of [t.galleryShort,t.cameraShort]) {
                const node = element('button',label);
                node.type = 'button';
                node.prepend(document.createElementNS('http://www.w3.org/2000/svg','svg'));
                $('#shortcuts').append(node);
            }
        });
        const [left,right] = await page.evaluate(()=>[
            $('#shortcuts button:last-child').getBoundingClientRect().right, field.getBoundingClientRect().right]);
        assert.equal(left,right);
    }
    await toggle.click();
    assert.deepEqual(errors,[]);
    assert.equal(await toggle.getAttribute('aria-expanded'),'true');
    await click('bold');
    assert.equal(await text(),'😀 **guide** ici');
    await click('preview');
    assert.equal(await page.locator('#draftTools strong').textContent(),'guide');
    await click('undo');
    assert.equal(await text(),'😀 guide ici');
    await click('italic');
    assert.equal(await text(),'😀 *guide* ici');
    await click('undo');
    await click('code');
    assert.equal(await text(),'😀 `guide` ici');
    await click('undo');
    await click('link');
    const address = page.locator('#draftTools input');
    assert.equal(await address.evaluate(node=>node.form),null);
    for (const url of ['javascript:alert(1)','https://user:pass@example.org/','https://example.org/)bad']) {
        await address.fill(url);
        await address.press('Enter');
        assert.equal(await text(),'😀 guide ici');
    }
    await address.fill('https://example.org/ok');
    await address.press('Enter');
    assert.equal(await text(),'😀 [guide](https://example.org/ok) ici');
    await click('preview');
    assert.equal(await page.locator('#draftTools a[href]').count(),0);
    assert.equal(await page.locator('#draftTools .draftLink').textContent(),'guide');
    assert.equal(await page.evaluate(()=>submits),0);
    await page.evaluate(()=>write('`quoted`'));
    await click('code');
    assert.equal(await text(),'`quoted`');
    await page.evaluate(()=>write('old position',0,3));
    await click('mention');
    await page.evaluate(()=>$('#draft').setSelectionRange(5,5));
    await page.getByRole('button',{name:'@Mobile Codex'}).click();
    assert.equal(await text(),'old position');
    await page.evaluate(()=>$('#draft').setSelectionRange(0,3));
    await click('link');
    await address.fill('https://example.org/');
    await page.evaluate(()=>$('#draft').setSelectionRange(6,6));
    await address.press('Enter');
    assert.equal(await text(),'old position');
    await page.evaluate(()=>write('Hello ',6));
    await click('mention');
    assert.equal(await page.getByText('Unrelated Claude').count(),0);
    await page.getByRole('button',{name:'@Mobile Codex'}).click();
    assert.equal(await text(),'Hello @Mobile Codex');
    await page.evaluate(()=>write('manual edit'));
    assert.equal(await page.locator('[data-edit="undo"]').isDisabled(),true);
    await click('link');
    await address.fill('https://example.org/');
    await page.evaluate(()=>write('changed while entering address'));
    assert.equal(await address.count(),0);
    await page.evaluate(()=>write('manual edit'));
    await page.evaluate(()=>field.dispatchEvent(new CompositionEvent('compositionstart')));
    await page.evaluate(()=>$('[data-edit="bold"]').click());
    assert.equal(await text(),'manual edit');
    await page.evaluate(()=>{
        field.dispatchEvent(new CompositionEvent('compositionend'));
        dictation = {owns:()=>true};
        editor.sync();
        $('[data-edit="bold"]').click();
    });
    assert.equal(await text(),'manual edit');
    await page.evaluate(()=>{dictation=null; editor.sync(); write('x'.repeat(16384));});
    assert.equal(await page.locator('#draftTools').isVisible(),false);
    await toggle.click();
    await click('bold');
    assert.equal((await text()).length,16384);
    await page.evaluate(()=>write('**<img src=x>**'));
    await click('preview');
    assert.equal(await page.locator('#draftTools img').count(),0);
    assert.equal(await page.locator('#draftTools strong').textContent(),'<img src=x>');
    await click('mention');
    await page.evaluate(()=>{active.authorized=false; editor.sync();});
    assert.equal(await page.getByRole('button',{name:'@Mobile Codex'}).count(),0);
    await page.evaluate(()=>{active={...active,point:{name:'Other',id:'next'}}; editor.sync();});
    assert.equal(await page.locator('#draftTools').isVisible(),false);
    assert.equal(await page.locator('.draftContext').textContent(),'file.png · Reply');
    assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
    assert.deepEqual(errors,[]);
    await page.close();
}

(async()=>{
    const browser = await chromium.launch();
    try {
        await exercise(browser,false);
        await exercise(browser,true);
        console.log('Compact editor checked on desktop and Android input adapters.');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error); process.exitCode=1;});
