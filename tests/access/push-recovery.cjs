// @author Florent HAZARD <f.hazard@sowapps.com>
// The messaging page recovers an existing opt-in, without ever prompting or subscribing.
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const source = fs.readFileSync(__dirname + '/../../web/install.js', 'utf8');
const settle = () => new Promise(resolve => setImmediate(resolve));

// Keep the app's route, suspension guards, permission freshness and install
// listener. Substitute the directory response, rendering and browser chrome.
async function destinations() {
    const [a,b]=[crypto.randomUUID(),crypto.randomUUID()];
    const peers=[a,b].map(id=>({id,name:'Studio'}));
    peers[1].activity={state:'permission',observed_at:new Date().toISOString()};
    const opened=[], reviews=[], reads=[], handlers={};
    const node={value:'',dataset:{view:'contacts'},addEventListener(){}};
    const context=vm.createContext({
        URLSearchParams,Event,opened,peers,reads,
        location:{hash:'#view=phone&contact='+b+'&permission=1',pathname:'/app/'},
        history:{replaceState(state){this.state=state;},pushState(state){this.state=state;}},
        window:{addEventListener(){},setInterval(){}},outbox:{bind(){}},
        document:{body:{dataset:{scope:'phone',copy:'{}',operations:'["contacts.list","messages.list"]'}},
            querySelector:key=>['#install','#draft'].includes(key)?null:node,querySelectorAll:()=>[],addEventListener(){},
            dispatchEvent:event=>reviews.push(event.type)},
        navigator:{onLine:true,serviceWorker:{controller:{},register:async()=>{},
            addEventListener:(key,handler)=>{ handlers[key]=handler; }}}
    });
    const file = name=>fs.readFileSync(__dirname+'/../../web/'+name+'.js','utf8');
    vm.runInContext(file('live'),context);
    vm.runInContext(file('editor'),context);
    vm.runInContext(file('app')+`
        function directory(name){view=name;active=null;}
        function select(point){active={point};opened.push(point.id);}
        function network(){}
        function controls(){}
        function showActivity(){}
        function syncHistory(){}
        async function request(path){reads.push(path);return {items:peers};}
    `,context);
    vm.runInContext(source,context);
    await settle();
    assert.deepEqual(opened,[b]);
    assert.deepEqual(reviews,['sohub-permission-notice']);
    assert.equal(context.history.state.notice,undefined);
    const replies=[];
    const port={close(){},postMessage:message=>replies.push(JSON.stringify(message))};
    const probe={ports:[port],data:{type:'sohub-notice-window'}};
    handlers.message({...probe,source:{}});
    assert.equal(replies.length,0);
    handlers.message({...probe,source:context.navigator.serviceWorker.controller});
    assert.deepEqual(replies,['{"view":"phone"}']);
    peers[1].activity.observed_at=new Date(Date.now()-20000).toISOString();
    port.onmessage({data:{view:'phone',contact:b,permission:true}});
    await settle();
    assert.equal(reviews.length,1,'A stale observation cannot open a permission review');
    context.openNotification({view:'other',contact:a});
    const absent=crypto.randomUUID();
    context.openNotification({view:'phone',contact:absent});
    await settle();
    assert.deepEqual(opened,[b]);
    assert.equal(reads.length,3);
    assert(reads.every(path=>path.startsWith('contacts.list.v1?')),'Never redirect an obsolete tap through a successor');
    assert.deepEqual(reads.map(path=>new URLSearchParams(path.split('?')[1]).get('contact_point_id')),[b,b,absent]);
    assert.equal(context.document.body.dataset.notice,'missing');
    peers[0].archived_at=new Date().toISOString();
    context.openNotification({view:'phone',contact:a});
    await settle();
    assert.deepEqual(opened,[b]);
    assert.equal(context.document.body.dataset.notice,'missing');
    delete peers[0].archived_at;
    // The first lookup finishes after a newer tap on the namesake.
    let release;
    context.request=path=>{
        const params=new URLSearchParams(path.split('?')[1]);
        assert.equal(params.get('limit'),'1');
        assert(!params.has('cursor'));
        if (params.get('contact_point_id')===a) return new Promise(resolve=>{release=resolve;});
        return {items:[peers[1]]};
    };
    context.openNotification({view:'phone',contact:a});
    context.openNotification({view:'phone',contact:b});
    await settle();
    release({items:[peers[0]]});
    await settle();
    assert.deepEqual(opened,[b,b]);
    assert.equal(context.document.body.dataset.notice,undefined);
    console.log('Cold permission tap, controller isolation, stale sample and missing target passed');
}

async function open({permission='granted', subscribed=true, rights=['messages.inbox','messages.receive']} = {}) {
    const listeners = {}, posts = [];
    const listen = (name, callback) => { (listeners[name] ??= []).push(callback); };
    const forbidden = () => { throw Error('Recovery must not prompt or subscribe'); };
    const subscription = subscribed ? {endpoint:'device'} : null;
    const registration = {pushManager:{getSubscription:async()=>subscription, subscribe:forbidden}};
    const status = {addEventListener:listen};
    const Notification = {permission, requestPermission:forbidden};
    const context = {
        rights, scope:'view', Notification, AbortSignal, URLSearchParams, location:{hash:''},
        window:{PushManager:{}, Notification, addEventListener:listen},
        document:{hidden:false, querySelector:()=>null, addEventListener:listen},
        navigator:{onLine:true, permissions:{query:async()=>status}, serviceWorker:{
            ready:Promise.resolve(registration), register:async()=>{}, addEventListener:listen}},
        fetch:async (url, options) => { posts.push({url, view:options.headers['X-SoHub-View'], ...JSON.parse(options.body)}); return {ok:true}; }
    };
    vm.runInNewContext(source, context);
    await settle();
    const fire = async (name, event={}) => { for (const callback of listeners[name] ?? []) callback(event); await settle(); };
    return {posts, fire, context};
}

(async () => {
    await destinations();
    const page = await open();
    const expected = {url:'/app/push', view:'view', action:'recover', endpoint:'device'};
    assert.deepEqual(page.posts, [expected]);
    for (const name of ['online','visibilitychange','resume','controllerchange','change']) await page.fire(name);
    await page.fire('pageshow', {persisted:true});
    assert.equal(page.posts.length, 7);
    assert.deepEqual(page.posts.at(-1), expected);
    page.context.document.hidden = true;
    await page.fire('visibilitychange');
    page.context.document.hidden = false;
    page.context.navigator.onLine = false;
    await page.fire('resume');
    assert.equal(page.posts.length, 7);

    for (const refused of [{permission:'default'}, {permission:'denied'}, {subscribed:false}, {rights:['messages.inbox']}]) {
        const closed = await open(refused);
        await closed.fire('online');
        assert.equal(closed.posts.length, 0);
    }
    const cache = new Map(), key = '/app/push/rotation';
    const old = 'sha256:' + 'b'.repeat(64);
    const next = require('node:crypto').createHash('sha256').update('device').digest('hex');
    const storage = {match:async k=>cache.has(k)?{json:async()=>cache.get(k)}:undefined, delete:async k=>cache.delete(k)};
    page.context.caches = {open:async()=>storage};
    page.context.crypto = {subtle:{digest:async(_,v)=>require('node:crypto').createHash('sha256').update(v).digest()}};
    page.context.TextEncoder = TextEncoder;
    page.context.navigator.onLine=true;
    const pending = {previous:old, next, until:Date.now()+10000};
    cache.set(key,{...pending,next:'another'});
    await page.fire('online');
    assert.deepEqual(page.posts.at(-1),expected);
    cache.set(key,{...pending,until:Date.now()-1});
    await page.fire('online');
    assert.equal(cache.size,0);
    cache.set(key,pending);
    let enabled=false;
    page.context.fetch=async(_, options)=>{
        page.posts.push(JSON.parse(options.body));
        return {ok:true,json:async()=>({enabled})};
    };
    await page.fire('online');
    assert.equal(page.posts.at(-1).previous,old);
    assert.equal(cache.size,1);
    enabled=true;
    await page.fire('online');
    assert.equal(cache.size,0);
    cache.set(key,pending);
    page.context.Notification.permission='denied';
    await page.fire('change');
    assert.equal(cache.size,0);
    console.log('Page push recovery checks passed');
})().catch(error => { console.error(error); process.exitCode = 1; });
