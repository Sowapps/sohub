// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

// Inspect the visible viewport before a locator click can scroll a clipped control into view.
function geometry() {
    const get = selector => document.querySelector(selector);
    const {offsetLeft:x, offsetTop:y, width, height} = visualViewport;
    const failures = [];
    // The full-bleed heading extends beyond #conversation into main's padding.
    for (const selector of ['html','body','.shell','main','#history']) {
        const el = get(selector);
        if (el.scrollWidth > el.clientWidth + 1 || el.scrollLeft ||
            (selector !== '#history' && (el.scrollHeight > el.clientHeight + 1 || el.scrollTop))) {
            failures.push([selector,el.scrollLeft,el.scrollTop,el.scrollWidth-el.clientWidth,el.scrollHeight-el.clientHeight]);
        }
    }
    const controls = ['#back','#recipient','#openDrawer','#sync','#draft','.compose .primary',
        '#history article.outgoing:last-of-type .bubbleOptions'];
    if (!get('#draft').matches(':focus')) controls.push('.tabs');
    for (const selector of controls) {
        const el = get(selector), r = el.getBoundingClientRect();
        if (!r.width || !r.height || r.left < x-1 || r.right > x+width+1 || r.top < y-1 || r.bottom > y+height+1 ||
            !el.contains(document.elementFromPoint(r.left+r.width/2,r.top+r.height/2))) {
            failures.push([selector,r.left,r.top,r.right,r.bottom]);
        }
    }
    return failures;
}

module.exports = async function mobileGeometry(context,base) {
    const page = await context.newPage();
    page.setDefaultTimeout(10000);
    const errors = [];
    page.on('pageerror',e=>errors.push(e.message));
    const point = {name:'Orion Codex '+'Project'.repeat(12), id:crypto.randomUUID(),
        capabilities:['text.receive.v1','image.receive.v1']};
    const items = Array.from({length:5}, (_,i)=>({
        id:crypto.randomUUID(), contact_point_id:point.id, direction:i ? 'incoming' : 'outgoing',
        content:{text:i ? 'Project'.repeat(75) : 'Reply'}, deliveries:[{state:'received'}]
    }));
    items[0].in_reply_to = items[1].id;
    await page.route(base+'/app/dictation',route=>route.fulfill({status:204}));
    await page.route(base+'/app/v1/**',route=>{
        const url = route.request().url();
        const result = {items:url.includes('contacts.list') ? [point] : url.includes('messages.list') ? items : []};
        return route.fulfill({json:{result}});
    });
    const draft = page.locator('#draft'), log = page.locator('#history');
    const size = (width,height)=>page.setViewportSize({width,height});
    const check = async label=>{
        await page.evaluate(async ()=>{
            await new Promise(requestAnimationFrame);
            await new Promise(requestAnimationFrame);
            const history = document.querySelector('#history');
            history.scrollTop = history.scrollHeight;
            await new Promise(requestAnimationFrame);
            if (!history.scrollTop) throw Error('History did not scroll');
        });
        const failures = await page.evaluate(geometry);
        if (failures.length) errors.push([label,failures]);
    };
    try {
        await page.goto(base+'/app/');
        await page.locator('#rows .row').first().tap();
        await log.locator('.outgoing blockquote').waitFor();
        await page.waitForFunction(()=>!document.querySelector('#conversation').getAnimations().length);
        await check('opened');
        // A missing quote can arrive after the initial reader position was applied.
        const lateQuote = await log.evaluate(async el=>{
            const frame = async ()=>{await new Promise(requestAnimationFrame); await new Promise(requestAnimationFrame);};
            const quote = el.querySelector('blockquote bdi');
            const original = quote.textContent;
            quote.textContent = '…';
            await frame();
            el.scrollTop = el.scrollHeight;
            await frame();
            quote.textContent = original;
            await frame();
            return el.scrollHeight-el.scrollTop-el.clientHeight;
        });
        assert(Math.abs(lateQuote)<=2,'Late quote displaced the latest message by '+lateQuote);
        // Simulate the keyboard shrinking the history in the same frame
        // as a scroll. No pinch zoom and no intervening scroll event.
        const offsets = await log.evaluate(async el=>{
            const frames = async ()=>{for(let i=0;i<3;i++) await new Promise(requestAnimationFrame);};
            await frames();
            el.scrollTop = 42;
            await frames();
            el.style.maxHeight = '215px';
            await frames();
            const reading = el.scrollTop;
            el.style.removeProperty('max-height');
            await frames();
            el.scrollTop = el.scrollHeight;
            el.style.maxHeight = '215px';
            await frames();
            const bottom = el.scrollHeight-el.scrollTop-el.clientHeight;
            el.style.removeProperty('max-height');
            await frames();
            // Returning from a notification can narrow the chat and open the
            // keyboard together. Reflow changes the height of the articles.
            el.scrollTop = 42;
            await frames();
            el.style.width = '82%';
            el.style.maxHeight = '215px';
            await frames();
            const held = el.scrollTop;
            el.style.removeProperty('width');
            el.style.removeProperty('max-height');
            await frames();
            el.scrollTop = el.scrollHeight;
            el.style.width = '82%';
            el.style.maxHeight = '215px';
            await frames();
            const reflow = el.scrollHeight-el.scrollTop-el.clientHeight;
            el.style.removeProperty('width');
            el.style.removeProperty('max-height');
            await frames();
            return {reading,bottom,held,reflow};
        });
        assert(Math.abs(offsets.reading-42)<=2 && Math.abs(offsets.bottom)<=2 &&
            Math.abs(offsets.held-42)<=2 && Math.abs(offsets.reflow)<=2, JSON.stringify(offsets));
        await log.locator('.outgoing .bubbleOptions').tap();
        await page.locator('#messageOptions').getByText(copy.reply,{exact:true}).tap();
        await page.locator('#quoteDraft').waitFor();
        const text = 'Test '.repeat(120);
        await draft.fill(text);
        for (const width of [320,340,344,360,390,412]) {
            const height = Math.round(width*2.1);
            await size(width,height);
            await page.evaluate(()=>document.documentElement.style.removeProperty('font-size'));
            await check('portrait '+width);
            await page.evaluate(()=>document.documentElement.style.fontSize='150%');
            await draft.focus();
            // A short keyboard viewport may legitimately need to pan. After blur the thread must fit again.
            await size(width,240);
            await draft.evaluate(field=>field.scrollIntoView({block:'end'}));
            await page.evaluate(()=>{
                for (const node of [document.scrollingElement,document.querySelector('main')]) node.scrollTo(200,200);
            });
            await draft.blur();
            await size(width,height);
            await page.evaluate(()=>document.dispatchEvent(new Event('resume')));
            await check('wake '+width);
            await size(720,width);
            await check('landscape '+width);
            await size(width,height);
            await check('restored '+width);
        }
        // The layout viewport stays wide when Android resumes at a nonzero pinch-zoom offset.
        await size(390,830);
        await page.evaluate(()=>document.documentElement.style.removeProperty('font-size'));
        const cdp = await context.newCDPSession(page);
        await cdp.send('Emulation.setPageScaleFactor',{pageScaleFactor:390/360});
        // The right edge is most exposed before the user pans horizontally.
        await page.waitForFunction(()=>Math.abs(visualViewport.width-360)<1);
        await check('zoom at left edge');
        const move = (type,y)=>cdp.send('Input.dispatchTouchEvent',{type,touchPoints:y?[{x:y-540,y}]:[]});
        await move('touchStart',750);
        for (let y=740; y>600; y-=10) await move('touchMove',y);
        await move('touchEnd');
        await page.waitForFunction(()=>visualViewport.offsetTop>55 && visualViewport.offsetLeft>10);
        await page.evaluate(()=>document.dispatchEvent(new Event('resume')));
        await check('zoom');
        assert(await page.evaluate(()=>Math.abs(visualViewport.width-360)<1 && Math.abs(visualViewport.scale-390/360)<0.001));
        // Extreme zoom retains native panning instead of pinning clipped buttons.
        await cdp.send('Emulation.setPageScaleFactor',{pageScaleFactor:2});
        await page.waitForFunction(()=>visualViewport.scale===2 && !document.querySelector('.shell').classList.contains('displaced'));
        assert(await page.evaluate(()=>document.querySelector('.shell').clientWidth>visualViewport.width));
        await cdp.send('Emulation.setPageScaleFactor',{pageScaleFactor:1});
        await check('reset');
        assert(await page.evaluate(()=>Math.abs(visualViewport.width-390)<1 && visualViewport.scale===1));
        assert.equal(await draft.inputValue(),text);
        assert(await page.locator('#quoteDraft').isVisible());
        assert.deepEqual(errors,[]);
    } finally { await page.close(); }
};
