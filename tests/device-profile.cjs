// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require(process.env.PW || 'playwright');

(async () => {
    const browser = await chromium.launch();
    const origin = 'https://hub.test';
    const referrer = 'android-app://com.sowapps.sohub/';
    const given = '#phone='+'ab'.repeat(24)+'&apk=v1.2.0-r27&model=Pixel%208&android=15';
    try {
        const page = await browser.newPage();
        const calls = [], errors = [];
        page.setDefaultTimeout(5000);
        page.on('pageerror',error => errors.push(error.message));
        await page.addInitScript(referrer => {
            if (new URLSearchParams(location.search).has('native')) Object.defineProperty(document,'referrer',{value:referrer});
            window.watch = new EventTarget();
            navigator.permissions.query = async () => window.watch;
            window.permission = 'default';
            Object.defineProperty(Notification,'permission',{get:() => window.permission});
            Notification.requestPermission = () => { throw Error('Must never request permission'); };
            window.receipts = 0;
            document.addEventListener('sohub-device-synced',()=>window.receipts++);
        },referrer);
        let pause;
        await page.route('**/*',async route=>{
            const url = new URL(route.request().url());
            if (url.origin !== origin) {
                errors.push('Unexpected request');
                return route.abort();
            }
            if (url.pathname === '/app/device-profile') {
                const request = route.request();
                calls.push({scope:request.headers()['x-sohub-view'],body:request.postDataJSON()});
                if (pause) await pause;
                return route.fulfill({status:204});
            }
            if (url.pathname === '/app/') return route.fulfill({contentType:'text/html',body:
                '<!doctype html><body data-version="v1.2.0-r28"><script>const scope="view"</script>'+
                '<script src="/phone.js"></script><script src="/device-profile.js"></script>'});
            if (['/phone.js','/device-profile.js'].includes(url.pathname)) {
                return route.fulfill({path:path.join(__dirname,'../web',url.pathname)});
            }
            return route.abort();
        });
        const open = async suffix => {
            await page.goto(origin+'/app/'+suffix);
            await page.waitForFunction(()=>window.receipts === 1);
            assert.equal(new URL(page.url()).hash,'');
            assert.equal(calls.at(-1).scope,'view');
            const body = calls.at(-1).body;
            assert.equal(body.web_version,'v1.2.0-r28');
            assert(!JSON.stringify(body).includes('ab'.repeat(24)));
            return body;
        };
        const ordinary = await open(given);
        assert.equal(ordinary.client,'browser');
        assert(!('apk_version' in ordinary || 'model' in ordinary));
        const android = await open('?native'+given);
        assert.equal(android.model,'Pixel 8');
        assert.equal(android.apk_version,'v1.2.0-r27');
        assert.equal(android.system,'Android 15');
        assert.equal(android.client,'android');
        assert.deepEqual(Object.keys(android).sort(),['apk_version','capabilities','client','model','notifications','system','web_version']);
        await page.reload();
        await page.waitForFunction(()=>window.receipts===1);
        assert.deepEqual(calls.at(-1).body,android);
        let release;
        pause = new Promise(resolve=>{release=resolve;});
        const requested = page.waitForRequest(origin+'/app/device-profile');
        await page.evaluate(()=>{
            window.permission='granted';
            window.watch.dispatchEvent(new Event('change'));
        });
        await requested;
        await page.evaluate(()=>{
            window.permission='denied';
            document.dispatchEvent(new Event('sohub:notifications'));
        });
        release();
        await page.waitForFunction(()=>window.receipts===3);
        assert.equal(calls.at(-2).body.notifications,'granted');
        assert.equal(calls.at(-1).body.notifications,'denied');
        const legacy = await open('?native=legacy'+given.split('&')[0]);
        assert.equal(legacy.client,'android');
        assert(!('apk_version' in legacy || 'model' in legacy));
        const untrusted = await open(given);
        assert.equal(untrusted.client,'browser');
        assert(!('apk_version' in untrusted || 'model' in untrusted));
        assert.deepEqual(errors,[]);
        console.log('Launch source, version separation, unknowns, tab reload, change during sync and privacy passed');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1;});
