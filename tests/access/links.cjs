// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const copy = require('../../web/locales/fr.json');

// Use trusted browser gestures and an inert handset adapter. No external traffic.
module.exports = async function links(context,base) {
    const page = await context.newPage(), settings = await context.newPage();
    const errors = [];
    for (const tab of [page,settings]) {
        tab.setDefaultTimeout(8000);
        tab.on('pageerror',error=>errors.push(error.message));
    }
    const address = 'https://outside.example/report?v=33#details';
    const messages = base+'/app/', preferences = base+'/app/access';
    const toggle = settings.getByRole('switch',{name:copy.browserLinks});
    const once = page.getByRole('button',{name:copy.openBrowser,exact:true});
    const link = page.getByRole('link',{name:'Report',exact:true});
    const observed = () => page.evaluate(()=>window.linkTest);
    try {
        await settings.goto(preferences);
        assert.equal(await toggle.getAttribute('aria-checked'),'false');
        await page.goto(messages);
        await page.evaluate(address=>{
            const test = window.linkTest = {native:[],tabs:[],prevented:[],accept:true};
            phone.openBrowser = url=>{test.native.push(url);return test.accept;};
            window.open = (...args)=>test.tabs.push(args);
            const host = document.createElement('article');
            host.id = 'linkTestBody';
            const text = [
                '[Report]('+address+')',
                '[Internal]('+location.origin+'/app/)',
                '[Signed](https://outside.example/a?token=private)',
                '[Login](https://outside.example/oauth2/authorize)',
                '[Invite](https://identity.example/invite#synthetic)',
                '[Fragment](https://outside.example/#phone=private)',
                '[Invalid](https://secret@outside.example/path)',
                '[Binary](https://outside.example/client.apk)',
            ].join('\n');
            host.append(messageView.formatted({text},{}));
            const items = [{kind:'download',url:'https://outside.example/file',label:'Download'}];
            host.append(messageView.actions({layout:'card',items}));
            document.querySelector('.shell').hidden = true;
            document.body.prepend(host);
            host.addEventListener('click',event=>{
                if (!event.target.closest('a')) return;
                test.prevented.push(event.defaultPrevented);
                event.preventDefault();
            });
        },address);
        assert.equal(await once.count(),1);
        assert.equal(await page.locator('#linkTestBody a').count(),8);
        assert.equal(await page.locator('#linkTestBody a[download]').count(),1);
        assert(!(await page.locator('#linkTestBody').textContent()).includes(copy.openBrowser));
        assert((await once.boundingBox()).height>=44);
        assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
        await link.tap();
        await once.evaluate(node=>node.click());
        assert.deepEqual((await observed()).native,[]);
        await once.tap();
        assert.deepEqual((await observed()).native,[address]);
        assert.equal(await toggle.getAttribute('aria-checked'),'false');
        await page.evaluate(()=>{window.linkTest.accept=false;});
        await once.press('Enter');
        assert.deepEqual((await observed()).tabs,[[address,'_blank','noopener,noreferrer']]);
        await page.getByText(copy.browserFallback,{exact:true}).waitFor();

        await toggle.click();
        await once.waitFor({state:'hidden'});
        await settings.reload();
        assert.equal(await toggle.getAttribute('aria-checked'),'true');
        await page.evaluate(()=>{window.linkTest.accept=true;});
        await link.press('Enter');
        assert.equal((await observed()).prevented.at(-1),true);
        await link.evaluate(node=>node.click());
        for (const other of await page.locator('#linkTestBody a').all()) {
            if (await other.getAttribute('href') !== address) await other.click();
        }
        assert.deepEqual((await observed()).native,[address,address,address]);
        assert.equal((await observed()).prevented.filter(Boolean).length,1);
        await page.evaluate(()=>{window.linkTest.accept=false;});
        await link.tap();
        assert.equal((await observed()).prevented.at(-1),false);
        assert(await link.evaluate(node=>node.matches('[target="_blank"][rel~="noopener"][rel~="noreferrer"]')));

        // A different person on the same browser keeps the ordinary default.
        await settings.route(preferences,async route=>{
            const response = await route.fetch();
            await route.fulfill({response,body:(await response.text()).replace(/data-theme-owner="[^"]+"/,'data-theme-owner="other"')});
        });
        await settings.reload();
        assert.equal(await toggle.getAttribute('aria-checked'),'false');
        await settings.unroute(preferences);
        await settings.reload();
        await toggle.click();
        await once.waitFor();
        await settings.evaluate(()=>{
            const write = Storage.prototype.setItem;
            Storage.prototype.setItem = function(key,value) {
                if (key.startsWith('sohub.browser.v1/')) throw new DOMException('Denied','SecurityError');
                return write.call(this,key,value);
            };
        });
        await toggle.click();
        assert.equal(await toggle.getAttribute('aria-checked'),'false');
        assert(await settings.getByText(copy.browserUnsaved,{exact:true}).isVisible());
        assert.deepEqual(errors,[]);
        console.log('One-time and per-user external links, protected destinations and new-tab fallback passed.');
    } finally { await page.close(); await settings.close(); }
};
