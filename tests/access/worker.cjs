// @author Florent HAZARD <f.hazard@sowapps.com>
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const listeners = {};
const alerts = [];
const visible = new Set();
const hints = [];
const opened = [];
let result = {}, endpoint='test', calls=0, responses=[];
const registration = {
    pushManager: {getSubscription: async () => ({endpoint})},
    getNotifications: async () => [...visible],
    showNotification: async (name, value) => {
        for (const prior of visible) if (prior.tag===value.tag) prior.close();
        const notice = {name,title:name,...value,close:()=>visible.delete(notice)};
        visible.add(notice);
        alerts.push(notice);
    }
};
const self = {location:{origin:'https://hub.test'},registration, addEventListener: (name, callback) => { listeners[name] = callback; }};
const checks=[];
let flags=[], promote=[];
const wakes=[], saved=new Map();
const storage = {put:async(k,v)=>saved.set(k,await v.text()), delete:async k=>saved.delete(k)};
let context = {
    caches:{open:async()=>storage}, crypto:require('node:crypto').webcrypto, TextEncoder, Response,
    self, clients: {openWindow: async path => opened.push(path), matchAll: async options=>{
        assert.equal(options.type,'window');
        assert(!options.includeUncontrolled);
        return ['visible','hidden'].map(visibilityState=>({visibilityState,
            postMessage:message=>hints.push([visibilityState,JSON.stringify(message)])}));
    }}, URL, URLSearchParams, MessageChannel,
    AbortSignal, setTimeout:fn=>setTimeout(fn,15), clearTimeout,
    fetch: async (_,options) => {
        if (JSON.parse(options.body).action==='current') {
            checks.push([options.headers['X-SoHub-View'],JSON.parse(options.body)]);
            if (flags===null) throw Error('Offline');
            return {status:200,json:async()=>({current:flags,restore_reply:promote,reply_title:'Action'})};
        }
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
    assert.equal(alerts[0].tag,alerts[1].tag);
    assert.deepEqual([...visible],[alerts[1]]);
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
    flags=[false,true];
    await fire('push');
    assert.equal(alerts.at(-1).name,result.name);
    assert.equal(hints.length,2);
    assert.equal(alerts.at(-1).tag,'peer');
    assert.equal(alerts.at(-1).renotify,true);

    // An operation always opens the exact view and contact from its wake,
    // even if another conversation sent a more recent alert.
    const work = [];
    for (const phase of ['start','progress','result']) {
        result = {name:'Orion Codex',contact:'work',view:'phone',title:'Generic update',phase,label:'private'};
        await fire('push');
        const notice = alerts.at(-1);
        if (phase!=='result') {
            assert.notEqual(notice.tag,'work','Old active phases stay quiet');
            continue;
        }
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
    flags=[true];
    const count = alerts.length;
    for (const partial of [{contact:'work'},{view:'phone'}]) {
        result = {...partial, phase:'result'};
        await fire('push');
    }
    assert.equal(alerts.length,count);
    result = {quota:true,view:'phone',title:'Quota'};
    await fire('push');
    assert.equal(alerts.at(-1).icon,'/app/notice-quota.png');
    await fire('notificationclick',{...alerts.at(-1),close(){}});
    assert.equal(opened.at(-1),'/app/access#quota');
    const contact = 'peer&phone=synthetic';
    await fire('notificationclick',{data:{view:'https://other.invalid/',contact},close(){}});
    const click = new URL(opened.at(-1),'https://hub.invalid/');
    assert.equal(click.origin,'https://hub.invalid');
    assert.equal(click.pathname,'/app/');
    assert.equal(click.search,'');
    const target = new URLSearchParams(click.hash.slice(1));
    assert.equal(target.get('contact'),contact);
    assert.equal(target.has('phone'),false);
    assert.equal(alerts[1].icon,'/app/notice-permission.png');
    assert.equal(alerts.find(a=>a.body==='Your reply is needed').icon,'/app/notice-reply.png');
    assert(alerts.every(a=>a.badge==='/app/notice-sh.png'));
    for (const file of new Set(alerts.flatMap(a=>[a.icon,a.badge]))) {
        const png = fs.readFileSync(__dirname+'/../../web/'+file.split('/').pop());
        const size = file.endsWith('-sh.png') ? 96 : 192;
        assert.equal(png.readUInt32BE(16),size);
        assert.equal(png.readUInt32BE(20),size);
    }
    console.log('Work phases, generic artwork fallback and exact click destinations checked');

    // A worker restart loses in-memory hints. The registration remains the
    // source of truth, even for an old split tag or a successful deferred receipt.
    const active = contact=>[...visible].filter(item=>item.data.contact===contact);
    const question = active('peer')[0];
    result = {name:question.name,title:'Update',view:'viewer',contact:'peer'};
    flags=[true,true];
    await fire('push');
    assert.deepEqual(active('peer'),[question]);
    assert.deepEqual(checks.at(-1),['viewer',{action:'current',endpoint:'test',
        notices:[{contact:'peer',kind:'reply'},{contact:'peer',kind:'message'}]}]);
    flags=null;
    await fire('push');
    assert.deepEqual(active('peer'),[question],'A network error cannot displace an action');
    flags=[false,true];
    await fire('push');
    assert.equal(active('peer')[0].body,'Update');
    assert.equal(active('work').length,1);
    assert.equal(active('work')[0].icon,'/app/notice-result.png');
    visible.clear();
    const legacy={tag:'peer:permission',data:{view:'viewer',contact:'peer'},close:()=>visible.delete(legacy)};
    visible.add(legacy);
    flags=[true,true];
    await fire('push');
    assert.deepEqual([...visible],[legacy]);
    result.intervention=true;
    await fire('push');
    assert.deepEqual([...visible],[alerts.at(-1)]);
    const review = ()=>new Promise(resolve=>listeners.message({waitUntil:resolve,source:{url:'https://hub.test/app/'},
        data:{type:'sohub-notices'}}));
    const duplicate={tag:'peer:reply',data:legacy.data,close:()=>visible.delete(duplicate)};
    visible.add(duplicate);
    await review();
    assert.equal(visible.size,1);
    flags=[false];
    await review();
    assert.equal(visible.size,0);
    assert.equal(checks.at(-1)[1].notices[0].kind,'permission');
    result.notice = 'b'.repeat(64);
    promote=[0];
    await fire('push');
    assert.equal(active('peer').length,0,'An offer answered during wake cannot sound or promote a synthetic question');
    promote=[];
    flags=[true];
    await fire('push');
    assert.equal(active('peer')[0].data.notice,result.notice);
    flags=[false];
    await review();
    assert.equal(checks.at(-1)[1].notices[0].notice,result.notice);
    assert.equal(active('peer').length,0,'Obsolete occurrence is removed even if its contact is unchanged');
    for (const permissionFirst of [true,false]) {
        flags=[true,true];
        for (const permission of [permissionFirst,!permissionFirst]) {
            result={name:'Twin',title:permission?'Permission':'Action',view:'viewer',contact:'peer',
                intervention:permission,reply:!permission};
            await fire('push');
        }
        assert.equal(active('peer')[0].body,'Permission');
        // Restart with only the browser registration and a fresh server check.
        context = {...context};
        vm.runInNewContext(fs.readFileSync(__dirname + '/../../web/worker.js', 'utf8'), context);
        promote=[0];
        if (permissionFirst) {
            flags=[false,true];
            result={name:'Twin',title:'Info',view:'viewer',contact:'peer'};
            await fire('push');
        } else {
            flags=[false];
            await review();
        }
        assert.equal(active('peer').length,1);
        assert.equal(active('peer')[0].body,'Action');
        assert.equal(active('peer')[0].title,'Twin');
        assert.equal(active('peer')[0].renotify,false);
        promote=[];
        flags=[false];
        await review();
        assert.equal(active('peer').length,0);
    }
    // Crossed pushes still leave one current action and preserve other conversations.
    result={name:'Twin',title:'Action',view:'viewer',contact:'one',reply:true};
    await fire('push');
    result={name:'Twin',title:'Info',view:'viewer',contact:'one'};
    flags=[true,true];
    await Promise.all([fire('push'),fire('push')]);
    assert.equal(active('one').length,1);
    assert.equal(active('one')[0].body,'Action');
    result.contact='two';
    await fire('push');
    assert.equal(active('two').length,1);
    flags=[false,true];
    await review();
    assert.equal(active('one').length,0);
    assert.equal(active('two').length,1);
    const before=checks.length;
    listeners.message({data:{type:'sohub-notices'},source:{url:'https://other.test/app/'}});
    listeners.message({data:{type:'sohub-notices'},source:{url:'https://hub.test/another'}});
    assert.equal(checks.length,before);
    console.log('One live notification per contact, action precedence and withdrawal passed');

    const clients = context.clients;
    // The inbox and the push worker can encounter the same message in
    // either order. The current visible view owns ordinary notifications.
    const windows=[];
    clients.matchAll=async()=>windows;
    const prompt=[];
    function foreground(mode,reading=null,view='viewer',path='/app/access'){
        return {url:'https://hub.test'+path,visibilityState:'visible',postMessage(data,ports) {
            if (data.type!=='sohub-visible') return;
            assert.deepEqual(Object.keys(data),['type']);
            const port=ports[0];
            port.onmessage=e=>prompt.push(e.data);
            port.postMessage({view,mode,reading});
            if (mode!=='toast') port.close();
            else setTimeout(()=>port.close(),40);
        }};
    }
    const beforeWake=alerts.length;
    result={name:'Studio',contact:'day',view:'viewer',title:'New'};
    const local=()=>new Promise(resolve=>listeners.message({waitUntil:resolve,source:windows[0],
        data:{type:'sohub-system',...result}}));
    flags=[true];
    for (const mode of ['none','toast','system']) {
        windows.splice(0,windows.length,foreground(mode),foreground(mode,'day','viewer','/app/'));
        await fire('push');
        await local();
        windows.pop();
        await fire('push');
        if (mode!=='system') await local();
        assert.equal(alerts.length,beforeWake);
    }
    await local();
    assert.equal(alerts.length,beforeWake+1);
    flags=[false];
    await local();
    assert.equal(alerts.length,beforeWake+1,'Stale receipt cannot display');
    windows[0]=foreground('none',null,'previous');
    await fire('push');
    windows[0].visibilityState='hidden';
    await fire('push');
    assert.equal(alerts.length,beforeWake+3,'Hidden and foreign views must not silence the current one');
    windows[0]=foreground('toast');
    result.intervention=true;
    await fire('push');
    await new Promise(resolve=>setTimeout(resolve,10));
    assert.deepEqual(prompt,[{view:'viewer',contact:'day',name:'Studio',intervention:true}]);
    assert.equal(alerts.length,beforeWake+3);
    console.log('Three foreground choices, same contact, settings, second tab, hidden and stale view passed');
    result={view:'viewer',quota:true,title:'Quota'};
    await fire('push');
    assert.equal(alerts.length,beforeWake+3,'In-app quota notice owns the visible alert');
    const probes=[], visits=[];
    function tab(view,visibilityState) {
        return {url:'https://hub.test/app/',visibilityState,focus:async()=>visits.push(view),
            postMessage(data, [port]) {
                probes.push(JSON.stringify(data));
                port.onmessage=event=>{ visits.push(event.data); port.postMessage({accepted:true}); port.close(); };
                port.postMessage({view});
            }};
    }
    const permission = {data:{view:'viewer',contact:'two'},icon:'https://hub.test/app/notice-permission.png',close(){}};
    for (const state of ['visible','hidden']) {
        clients.matchAll=async()=>[tab('another','visible'),tab('viewer',state)];
        await fire('notificationclick',permission);
        await new Promise(resolve=>setTimeout(resolve,25));
        assert.deepEqual(visits.splice(0),['viewer',{view:'viewer',contact:'two',permission:true}]);
    }
    assert(probes.every(item=>item==='{"type":"sohub-notice-window"}'));
    clients.matchAll=async()=>[tab('other','visible')];
    await fire('notificationclick',permission);
    assert.equal(opened.at(-1),'/app/#view=viewer&contact=two&permission=1');
    assert.equal(visits.length,0);
    console.log('Foreground, background and cold permission routes stay on the exact view');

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
