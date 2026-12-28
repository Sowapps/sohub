// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

// Use the shipped composer and two inert bubbles without sending messages.
function contrast() {
    const canvas = document.createElement('canvas').getContext('2d',{willReadFrequently:true});
    const luminance = (element,property) => {
        canvas.fillStyle = getComputedStyle(element)[property];
        canvas.fillRect(0,0,1,1);
        const [r,g,b] = Array.from(canvas.getImageData(0,0,1,1).data,x=>x/255)
            .map(c=>c<=.04045?c/12.92:((c+.055)/1.055)**2.4);
        return .2126*r+.7152*g+.0722*b;
    };
    const ratio = (a,b) => (Math.max(a,b)+.05)/(Math.min(a,b)+.05);
    if (document.querySelector('#appearance')) {
        const card = luminance(document.querySelector('#install'),'backgroundColor');
        const text=[],graphics=[],sizes=[],rows=new Set();
        for (const el of document.querySelectorAll('#appearance button')) {
            const {width,height} = el.getBoundingClientRect();
            sizes.push(width,height);
            rows.add(el.offsetTop);
            const pressed = el.getAttribute('aria-pressed') === 'true';
            text.push(ratio(luminance(el,'color'),pressed?luminance(el,'backgroundColor'):card));
            graphics.push(ratio(luminance(el,'borderTopColor'),card));
        }
        for (const el of document.querySelectorAll('#appearance h3,#appearance p')) {
            text.push(ratio(luminance(el,'color'),card));
        }
        const focus = document.querySelector('#appearance button:focus-visible');
        graphics.push(ratio(luminance(focus,'outlineColor'),card));
        return {rows:rows.size,width:document.documentElement.scrollWidth,size:Math.min(...sizes),
            text:Math.min(...text),graphics:Math.min(...graphics)};
    }
    const thread = document.querySelector('#history');
    const card = luminance(document.querySelector('.shell'),'backgroundColor');
    const draft = document.querySelector('#draft');
    const text = [ratio(luminance(draft,'color'),card)];
    for (const direction of ['incoming','outgoing']) {
        const article = document.createElement('article');
        article.className = direction;
        const caption = document.createElement('small');
        article.append(caption);
        thread.append(article);
        const surface = luminance(article,'backgroundColor');
        text.push(ratio(luminance(article,'color'),surface),ratio(luminance(caption,'color'),surface));
        article.remove();
    }
    return {text:Math.min(...text),border:ratio(luminance(draft,'outlineColor'),card)};
}

module.exports = async function theme(context, base) {
    const page = await context.newPage();
    page.setDefaultTimeout(8000);
    const settings = base + '/app/access';
    const choice = mode => page.getByRole('group',{name:copy.appearance})
        .getByRole('button',{name:copy['theme_'+mode],exact:true});
    const check = async (choiceMode, effective) => {
        await page.waitForFunction(mode => document.documentElement.dataset.mode === mode, effective);
        assert.equal(await page.locator('#appearance button[aria-pressed=true]').count(),1);
        assert.equal(await choice(choiceMode).getAttribute('aria-pressed'),'true');
        assert.equal(await page.locator('#appearance span').innerText(),copy['theme_'+effective]);
        const colors = await page.evaluate(() => {
            const style = getComputedStyle(document.documentElement);
            return [style.colorScheme, style.backgroundColor, document.querySelector('meta[name=theme-color]').content];
        });
        const floor = effective === 'light' ? 'rgb(237, 245, 248)' : 'rgb(11, 24, 33)';
        assert.deepEqual(colors,[effective,floor,floor]);
    };
    const key = () => 'sohub.theme.v1/' + document.documentElement.dataset.themeOwner;
    try {
        await page.goto(settings);
        const owner = await page.evaluate(key);
        assert.match(owner,/^sohub\.theme\.v1\/[a-f0-9]{64}$/);
        for (const width of [320,390,1024]) {
            await page.setViewportSize({width,height:780});
            for (const colorScheme of ['light','dark']) {
                await page.emulateMedia({colorScheme});
                await check('system',colorScheme);
                await choice('light').focus();
                await page.keyboard.press('Tab');
                const metrics = await page.evaluate(contrast);
                assert.ok(metrics.rows===1 && metrics.width<=width && metrics.size>=44 && metrics.text>=4.5 && metrics.graphics>=3,
                    JSON.stringify({width,colorScheme,metrics}));
                if (width === 320) console.log('Appearance',colorScheme,metrics);
                if (process.env.SOHUB_TEST_SHOTS && width !== 390) {
                    await page.locator('#install').screenshot({path:process.env.SOHUB_TEST_SHOTS+'/theme-'+width+'-'+colorScheme+'.png'});
                }
            }
        }
        await choice('light').click();
        await page.reload();
        await check('light','light');
        await choice('dark').click();
        await page.emulateMedia({colorScheme:'light'});
        await check('dark','dark');
        await page.goto(base+'/app/');
        assert.equal(await page.locator('html').getAttribute('data-mode'),'dark');
        assert.equal(await page.evaluate(key),owner);

        // Simulate another person's opaque partition on the same origin.
        await page.route(settings,async route=>{
            const response = await route.fetch();
            await route.fulfill({response,body:(await response.text()).replace(/data-theme-owner="[^"]+"/,'data-theme-owner="second"')});
        });
        await page.goto(settings);
        await check('system','light');
        await choice('light').click();
        await page.unroute(settings);
        await page.goto(settings);
        await check('dark','dark');
        await page.evaluate(key => localStorage.setItem(key,'invalid'),owner);
        await page.reload();
        await check('system','light');
        await page.evaluate(key => {
            localStorage.removeItem(key);
            localStorage.removeItem('sohub.theme.v1/second');
        },owner);
        await page.addInitScript(() => {
            const save = Storage.prototype.setItem;
            Storage.prototype.setItem = function(key,value) {
                if (key.startsWith('sohub.theme.v1/')) throw new DOMException('Denied','SecurityError');
                return save.call(this,key,value);
            };
        });
        await page.reload();
        await choice('dark').click();
        await check('dark','dark');
        assert.ok(await page.locator('#appearance [role=alert]').isVisible());
        await page.reload();
        await check('system','light');
    } finally { await page.close(); }

    const desktop = await context.browser().newContext({
        viewport:{width:1280,height:800}, locale:'en-GB',
        extraHTTPHeaders:{'X-Fixture-Key':process.env.SOHUB_FIXTURE_KEY, Authorization:'Bearer test-web-phone'}
    });
    try {
        const pc = await desktop.newPage();
        await pc.goto(base+'/app/');
        for (const colorScheme of ['light','dark']) {
            await pc.emulateMedia({colorScheme});
            await pc.waitForFunction(mode=>document.documentElement.dataset.mode===mode,colorScheme);
            const metrics = await pc.evaluate(contrast);
            assert.ok(metrics.text>=4.5 && metrics.border>=3,JSON.stringify({colorScheme,metrics}));
            console.log('Thread',colorScheme,metrics);
        }
    } finally { await desktop.close(); }
};
