// @author Florent HAZARD <f.hazard@sowapps.com>
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const listeners = {};
const alerts = [];
const hints = [];
const opened = [];
let result = {}, endpoint='test', calls=0, responses=[];
const registration = {
    pushManager: {getSubscription: async () => ({endpoint})},
    showNotification: async (name, value) => alerts.push({name, ...value})
};
const self = {registration, addEventListener: (name, callback) => { listeners[name] = callback; }};
const wakes=[], saved=new Map();
const storage = {put:async(k,v)=>saved.set(k,await v.text()), delete:async k=>saved.delete(k)};
const context = {
    caches:{open:async()=>storage}, crypto:require('node:crypto').webcrypto, TextEncoder, Response,
    self, clients: {openWindow: async path => opened.push(path), matchAll: async options=>{
        assert.equal(options.type,'window');
        assert(!options.includeUncontrolled);
        return ['visible','hidden'].map(visibilityState=>({visibilityState,
            postMessage:message=>hints.push([visibilityState,JSON.stringify(message)])}));
    }}, URLSearchParams,
    AbortSignal, setTimeout:fn=>fn(),
    fetch: async (_,options) => {
        wakes.push(JSON.parse(options.body).request_id);
        calls++;
        const status=responses.shift()??200;
        if (status===0) throw Error('Network change');
        if (status===-1) endpoint='replaced';
        if (status===-2) { endpoint='changed during retry'; throw Error('Disconnected'); }
        return {status:status===-1?200:status, json: async () => result};
    }
};
vm.runInNewContext(fs.readFileSync(__dirname + '/../../web/worker.js', 'utf8'), context);
function fire(name, notification) {
    return new Promise(resolve => listeners[name]({waitUntil: resolve, notification}));
}
(async () => {
    await fire('push');
    assert.equal(alerts.length, 0);
    result = {name:'Orion · Préparation Codex', title: 'New message', contact: 'peer', view: 'viewer', content: 'private'};
    await fire('push');
    assert.equal(alerts.length, 1);
    assert.equal(alerts[0].name,result.name);
    assert.equal(alerts[0].body,result.title);
    assert.equal(alerts[0].renotify,false);
    assert.deepEqual(Object.keys(alerts[0].data).sort(),['contact','view']);
    assert.deepEqual(hints,[['visible','{"type":"sohub-inbox"}']]);
    assert(!JSON.stringify(alerts).includes('private'));
    // On wake the first subscription lookup can be interrupted. Recover
    // without reissuing a consumed receipt or notifying the wrong session.
    const subscription=registration.pushManager.getSubscription;
    for (const [failAt,reason,replaced,reads,posted,shown] of [
        [1,'AbortError',false,3,1,1],
        [2,'NetworkError',false,3,1,1],
        [2,'AbortError',true,3,1,0],
        [1,'NotAllowedError',false,1,0,0],
        [1,'TimeoutError',false,2,0,0]
    ]) {
        let attempts=0;
        const before=wakes.length;
        registration.pushManager.getSubscription=async()=>{
            if (++attempts===failAt || reason==='TimeoutError') throw Object.assign(Error(),{name:reason});
            return {endpoint:replaced && attempts>failAt ? 'different' : endpoint};
        };
        await fire('push');
        assert.deepEqual([attempts,wakes.length-before,alerts.length-1],[reads,posted,shown]);
        if (shown) {
            assert.equal(alerts.pop().name,result.name);
            assert.equal(hints.pop()[0],'visible');
        }
    }
    registration.pushManager.getSubscription=subscription;
    result = {...result, intervention:true, title:'Local approval needed'};
    await fire('push');
    assert.equal(alerts.length,2);
    assert.equal(alerts[1].name,result.name);
    assert.equal(hints.length,1);
    assert.notEqual(alerts[0].tag,alerts[1].tag);
    assert.equal(alerts[1].renotify,true);
    await fire('notificationclick', {...alerts[0], close() {}});
    assert.deepEqual(opened, ['/app/#view=viewer&contact=peer']);
    for (const [sequence,requests,shown] of [[[0,200],2,1],[[503,200],2,1],[[0,0],2,0],
        [[504,403],2,0],[[0,401],2,0],[[-2,200],1,0],
        [[403],1,0],[[429],1,0],[[-1],1,0]]) {
        const before=alerts.length;
        calls=0; endpoint='test'; responses=sequence;
        await fire('push');
        assert.equal(calls,requests);
        assert.match(wakes.at(-1),/^[\da-f-]{36}$/);
        if (calls === 2) assert.equal(wakes.at(-1),wakes.at(-2));
        assert.notEqual(wakes.at(-1),wakes.at(-1-calls));
        assert.equal(alerts.length-before,shown);
    }
    console.log('Subscription changes and expired access during retry suppressed');

    endpoint='test'; responses=[];
    result = {name:'Orion Claude',title:'Your reply is needed', contact:'peer', view:'viewer', reply:true};
    await fire('push');
    assert.equal(alerts.at(-1).name,result.name);
    assert.equal(hints.length,2);
    assert.equal(alerts.at(-1).tag,'peer:reply');
    assert.equal(alerts.at(-1).renotify,true);

    // An operation always opens the exact view and contact from its wake,
    // even if another conversation sent a more recent alert.
    const work = [];
    for (const phase of ['start','progress','result']) {
        result = {name:'Orion Codex',contact:'work',view:'phone',title:'Generic update',phase,label:'private'};
        await fire('push');
        const notice = alerts.at(-1);
        assert.equal(notice.name,result.name);
        assert.equal(notice.body,result.title);
        assert.equal(notice.icon,'/app/notice-'+phase+'.png');
        assert.equal(notice.tag,'work');
        assert.equal(notice.renotify,false);
        assert.deepEqual(Object.keys(notice.data).sort(),['contact','view']);
        assert(!JSON.stringify(notice).includes('private'));
        work.push(notice);
    }
    result = {name:'Other Claude',contact:'another',view:'desktop',phase:'../from-input'};
    await fire('push');
    assert.equal(alerts.at(-1).icon,'/app/icon-192.png');
    for (const notice of work) {
        await fire('notificationclick',{...notice,close(){}});
        assert.equal(opened.at(-1),'/app/#view=phone&contact=work');
    }
    const count = alerts.length;
    for (const partial of [{contact:'work'},{view:'phone'}]) {
        result = {...partial, phase:'result'};
        await fire('push');
    }
    assert.equal(alerts.length,count);
    result = {quota:true,view:'phone',title:'Quota'};
    await fire('push');
    assert.equal(alerts.at(-1).icon,'/app/notice-quota.png');
    assert.equal(alerts[1].icon,'/app/notice-permission.png');
    assert.equal(alerts.find(a=>a.tag==='peer:reply').icon,'/app/notice-reply.png');
    assert(alerts.every(a=>a.badge==='/app/notice-sh.png'));
    for (const file of new Set(alerts.flatMap(a=>[a.icon,a.badge]))) {
        const png = fs.readFileSync(__dirname+'/../../web/'+file.split('/').pop());
        const size = file.endsWith('-sh.png') ? 96 : 192;
        assert.equal(png.readUInt32BE(16),size);
        assert.equal(png.readUInt32BE(20),size);
    }
    console.log('Work phases, generic artwork fallback and exact click destinations checked');

    // Recovery: nothing without permission, nothing new without the server's confirmation.
    const posts=[], subscribed=[];
    let held=true;
    context.fetch=async (url,options)=>{ posts.push(JSON.parse(options.body)); return {status:200,json:async()=>({enabled:held})}; };
    registration.pushManager.getSubscription=async()=>null;
    registration.pushManager.subscribe=async options=>{ subscribed.push(options); return {endpoint:'new'}; };
    const change=extra=>new Promise(resolve=>listeners.pushsubscriptionchange({waitUntil:resolve,
        oldSubscription:{endpoint:'old',options:{applicationServerKey:'key'}},...extra}));
    self.Notification={permission:'denied'};
    await change();
    assert.equal(posts.length+subscribed.length,0);
    self.Notification.permission='granted';
    held=false;
    await change();
    assert.equal(posts.length,1);
    assert.equal(subscribed.length,0);
    held=true; posts.length=0;
    await change();
    assert.equal(subscribed.length,1);
    assert.deepEqual(posts.map(post=>[post.action,post.endpoint,post.previous]),
        [['recover','old',undefined],['recover','new','old']]);
    posts.length=0;
    await change({newSubscription:{endpoint:'given'}});
    assert.equal(subscribed.length,1);
    assert.deepEqual(posts.map(post=>[post.endpoint,post.previous]),[['given','old']]);
    assert.equal(saved.size,0);
    context.fetch=async()=>{ throw Error('Offline'); };
    await change({newSubscription:{endpoint:'some-new-endpoint'}});
    assert.equal(saved.size,1);
    const cached=saved.get('/app/push/rotation');
    assert(!cached.includes('some-new-endpoint') && !cached.includes('old'));
    const metadata = JSON.parse(cached);
    assert.deepEqual(Object.keys(metadata).sort(),['next','previous','until']);
    assert.match(metadata.next,/^[0-9a-f]{64}$/);
    assert(metadata.until>Date.now() && metadata.until<=Date.now()+86400000);
    assert.match(JSON.parse(cached).previous,/^sha256:[0-9a-f]{64}$/);
    context.fetch=async()=>({status:200,json:async()=>({enabled:false,replaceable:true})});
    await change();
    assert.equal(subscribed.length,2);
    assert.equal(saved.size,1);
    console.log('Permission-bound subscription recovery checks passed');
    console.log('Notification wake and click checks passed');
})();
