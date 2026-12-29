// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Inspect the dispatch without navigating away or requiring an installed APK.
const vm = require('node:vm');
const fs = require('node:fs');
const assert = require('node:assert/strict');
const source = fs.readFileSync(require.resolve('../web/phone.js'),'utf8');
const storage = () => {
    const data = new Map();
    return {getItem:key=>data.get(key)??null,setItem:(key,value)=>data.set(key,value),removeItem:key=>data.delete(key)};
};
const localStorage = storage(), sessionStorage = storage();
const navigations = [], userActivation = {isActive:true};
const destination = 'https://other.example/test?q=2&v=1#article';
function launch(browser,referrer='android-app://com.sowapps.sohub/') {
    const hash = browser===undefined ? '' : '#phone='+'ab'.repeat(24)+'&browser='+encodeURIComponent(browser);
    const context = {URL, URLSearchParams, TextEncoder, TextDecoder, sessionStorage, localStorage,
        navigator:{userActivation}, document:{referrer}, history:{replaceState(){}},
        location:{hash,pathname:'/app/',search:'',hostname:'hub.test',assign:uri=>navigations.push(uri)}};
    return vm.runInNewContext(source+'\nphone;',context);
}
assert.equal(launch('org.browser','').openBrowser(destination),false);
assert.equal(launch('com.sowapps.sohub').openBrowser(destination),false);
assert.equal(launch('org.browser;end').openBrowser(destination),false);
const client = launch('org.browser');
for (const refused of ['https://hub.test/','http://name@external.test/','https://outside.test/#Intent;end','data:,abc']) {
    assert.equal(client.openBrowser(refused),false);
}
userActivation.isActive = false;
assert.equal(client.openBrowser(destination),false);
assert.equal(navigations.length,0);
userActivation.isActive = true;
assert.equal(launch().openBrowser(destination),true);
assert.deepEqual(navigations,['intent://other.example/test?q=2&v=1#article#Intent;scheme=https;package=org.browser;S.browser_fallback_url='+encodeURIComponent(destination)+';end']);
assert.equal(launch('').openBrowser(destination),false);
console.log('Android browser selection, tab reload, gesture and web fallback passed');
