// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// A local choice for this person on this browser. Never persist destinations.
(() => {
    const root = document.documentElement, owner = root.dataset.themeOwner;
    if (!owner) return;
    const key = 'sohub.browser.v1/'+owner;
    const panel = document.querySelector('#browserLinks');
    const control = panel?.querySelector('#browserSwitch');
    function read() {
        let enabled = false;
        try { enabled = localStorage.getItem(key)==='on'; } catch {}
        root.toggleAttribute('data-browser-links',enabled);
        control?.setAttribute('aria-checked',String(enabled));
    }
    read();
    window.addEventListener('pageshow',read);
    window.addEventListener('storage',event=>{
        if (event.key===key || event.key===null) read();
    });
    if (!control) return;
    panel.hidden = false;
    control.addEventListener('click',()=>{
        const alert = panel.querySelector('[role=alert]');
        try {
            if (root.hasAttribute('data-browser-links')) localStorage.removeItem(key);
            else localStorage.setItem(key,'on');
            alert.hidden = true;
        } catch { alert.hidden = false; }
        read();
    });
})();

// These are personal choices, never evidence of authority or of a client's ability to steer.
// A confirmed value and an unsent edit have different lifetimes. Only an authenticated
// view can retry its own edits. No message bodies or credentials enter this store.
const timingPreferences = (() => {
    const find = selector => document.querySelector(selector);
    const managing = !!find('#access');
    const partition = document.body.dataset.preferenceScope;
    const prefix = 'sohub.timing.v1/'+partition+'/'+document.body.dataset.scope+'/';
    const states = new Map();
    const account = 'account';
    const validMode = (key,mode) => mode==='queue' || mode==='steer' || (key!==account && ['inherit','native'].includes(mode));
    const validServer = (key,value) => validMode(key,value?.mode) && Number.isSafeInteger(value.revision) && value.revision>=0;
    const enabled = chat => !!chat && canWrite(chat.point) && chat.point.capabilities.includes('turn.steer.v1');
    const alive = () => partition && (managing ? !stopped : !blocked);
    const local = record => record.edit?.mode ?? record.server?.mode ?? (record.key===account?'queue':'inherit');
    const label = mode => mode==='inherit'? t.accountDefault : mode==='native'? t.nativeMode : mode==='steer'? t.interruptOn : t.interruptOff;
    const native = chat => enabled(chat) && chat.point.capabilities.includes('turn.native.v1');
    const nextLabel = mode => mode==='native' ? t.nextNative : mode==='steer' ? t.nextGuide : t.nextQueue;
    const modes = {queue:'queue',steer:'timing',native:'native'};
    function cycle(chat,mode) {
        if (mode==='queue') return 'steer';
        return mode==='steer' && native(chat) ? 'native' : 'queue';
    }
    const readKey = key => prefix+key;

    document.addEventListener('sohub-before-update',event=>{
        if ([...states.values()].some(record=>record.memory && record.edit)) event.preventDefault();
    });

    function load(record) {
        if (record.memory) return;
        try {
            const saved = JSON.parse(localStorage.getItem(readKey(record.key)));
            if (!saved) return;
            if (saved.server && !validServer(record.key,saved.server)) return;
            const edit = saved.edit;
            if (edit && (!validMode(record.key,edit.mode) || !Number.isSafeInteger(edit.base)
                || typeof edit.id!=='string' || !Number.isFinite(edit.at))) return;
            if ((saved.server?.revision ?? -1)<(record.server?.revision ?? -1)) return;
            record.server = saved.server;
            record.edit = edit;
            record.conflict = !!saved.conflict;
        } catch { record.memory = true; }
    }
    function state(key) {
        if (!states.has(key)) {
            const record = {key, next:0};
            load(record);
            states.set(key,record);
        }
        return states.get(key);
    }
    function persist(record) {
        const {key,server,edit,conflict} = record;
        try {
            localStorage.setItem(readKey(key),JSON.stringify({server,edit,conflict}));
            record.memory = false;
        } catch { record.memory = true; }
        update();
    }
    function clear(record) {
        record.server = record.edit = null;
        record.conflict = false;
        record.denied = true;
        try { localStorage.removeItem(readKey(record.key)); } catch {}
        update();
    }
    async function requestMode(record,change) {
        const query = record.key===account ? '' : '?contact_point_id='+encodeURIComponent(record.key);
        const headers = {'X-SoHub-View':scope};
        if (change) headers['Content-Type']='application/json';
        const response = await fetch('/app/preferences'+query, {
            method:change?'POST':'GET',headers,body:change && JSON.stringify(change),
            cache:'no-store',credentials:'same-origin',redirect:'error',signal:AbortSignal.timeout(6000),
        });
        if (!response.ok) throw Object.assign(new Error('preference'),{
            status:response.status, delay:Number(response.headers.get('Retry-After'))
        });
        const result = await response.json();
        if (!validServer(record.key,result)) throw new Error('preference');
        return result;
    }

    async function reconcile(record) {
        if (!alive() || !navigator.onLine || document.hidden) return;
        let server = await requestMode(record);
        if (!alive()) return;
        load(record);
        if (record.server && server.revision<record.server.revision) return;
        record.server = server;
        record.failed = record.denied = false;
        record.next = Date.now()+30000;
        const edit = record.edit;
        if (!edit || edit.mode===server.mode) {
            record.edit = null;
            record.conflict = false;
            return persist(record);
        }
        if (record.conflict || edit.base!==server.revision || Date.now()-edit.at>86400000) {
            record.conflict = true;
            return persist(record);
        }
        if (document.hidden || !navigator.onLine) return;
        try {
            server = await requestMode(record,{mode:edit.mode,expected_revision:server.revision});
        } catch (error) {
            if (error.status!==409) throw error;
            // Another device committed between the read and the write. Never retry
            // against its new revision without comparing both choices first.
            server = await requestMode(record);
        }
        if (!alive()) return;
        load(record);
        if (record.server && server.revision<record.server.revision) return;
        record.server = server;
        if (record.edit?.mode===server.mode) {
            record.edit = null;
            record.conflict = false;
        } else if (record.edit && record.edit.id!==edit.id && server.mode===edit.mode
                && record.edit.base===edit.base && server.revision===edit.base+1) {
            // A second local click superseded this in-flight write.
            record.edit.base = server.revision;
            record.again = true;
        } else if (record.edit) record.conflict = true;
        persist(record);
    }
    async function sync(record,force=false) {
        if (!alive() || !navigator.onLine || document.hidden || Date.now()<record.retryAt) return;
        if (!force && Date.now()<record.next) return;
        if (record.running) { if (force) record.again=true; return; }
        record.running = true;
        try {
            if (navigator.locks) await navigator.locks.request(readKey(record.key),()=>reconcile(record));
            else await reconcile(record);
        } catch (error) {
            if (!alive()) return;
            if ([400,401,403,404].includes(error.status)) {
                clear(record);
                record.next = Date.now()+30000;
                if (error.status===401) managing ? disconnect() : endAccess();
            } else {
                record.failed = true;
                record.next = Date.now()+5000;
                if (error.status===429) record.retryAt=Date.now()+1000*Math.min(60,error.delay||30);
                update();
            }
        } finally {
            record.running = false;
            if (record.again) { record.again=false; void sync(record,true); }
        }
    }

    function choose(record,mode) {
        if (!alive() || record.denied || !validMode(record.key,mode)) return;
        record.edit = {mode,base:record.server?.revision ?? 0,id:crypto.randomUUID(),at:Date.now()};
        record.conflict = record.failed = false;
        persist(record);
        void sync(record,true);
    }
    function feedback(panel,record) {
        const box = panel.querySelector('.preferenceFeedback');
        const text = record.denied ? t.preferenceUnavailable
            : record.conflict ? t.preferenceConflict+' · '+label(record.server?.mode)
            : record.failed ? t.preferenceRetry
            : record.edit ? record.memory ? t.preferenceMemory : t.preferencePending
            : !record.server ? t.preferenceUnknown : '';
        if (box.dataset.text===text && box.dataset.contact===record.key) return;
        box.dataset.contact=record.key;
        box.dataset.text=text;
        box.hidden=!text;
        const status=document.createElement('span');
        status.setAttribute('role','status');
        status.textContent=text;
        box.replaceChildren(status);
        const action = (name,run) => {
            const button=document.createElement('button');
            button.type='button';
            button.textContent=name;
            button.onclick=run;
            box.append(button);
        };
        if (record.conflict) {
            action(t.preferenceKeep,()=>{if (record.conflict && record.edit) choose(record,record.edit.mode);});
            action(t.discardSharing,()=>{
                if (!record.conflict || !record.edit) return;
                record.edit=null;
                record.conflict=false;
                persist(record);
                void sync(record,true);
            });
        } else if (record.failed) {
            box.replaceChildren();
            action(t.preferenceRetry,()=>sync(record,true));
        }
    }

    function effective(chat) {
        if (!partition || !enabled(chat)) return 'queue';
        const contact = state(chat.point.id);
        const mode = local(contact);
        if (mode!=='inherit') return mode;
        // Never interrupt by inference before learning an existing contact exception.
        return contact.server || contact.edit ? local(state(account)) : 'queue';
    }
    // An open native list redraws on any write, even an identical one. Write real changes only.
    const put = (node,name,value) => { if (node[name]!==value) node[name]=value; };
    const attribute = (node,name,value) => { if (node.getAttribute(name)!==value) node.setAttribute(name,value); };
    function update() {
        if (!alive()) return;
        const defaults = state(account);
        if (managing) {
            const button = find('#accountSwitch');
            if (!button) return;
            button.setAttribute('aria-checked',String(local(defaults)==='steer'));
            button.disabled=!!defaults.denied;
            feedback(find('#accountTiming'),defaults);
            return;
        }
        if (!active || !find('#interrupt')) return;
        const switcher=find('#interrupt'), panel=find('#timingPreferences');
        const visible=enabled(active), absent=find('#timingUnavailable');
        put(switcher,'hidden',!visible);
        put(panel,'hidden',!visible);
        // Say why the choice is missing on a live session. An ordinary contact has no such option.
        put(absent,'hidden',visible || !canWrite(active.point) || !active.point.capabilities.includes('sync.session.v1'));
        if (!absent.hidden) {
            const name=active.point.activity?.client;
            put(absent.lastElementChild,'textContent',t.interruptAbsent.replace('%s',name ? name[0].toUpperCase()+name.slice(1) : t.thisAgent));
        }
        if (!visible) return;
        const record=state(active.point.id);
        const mode=effective(active);
        const three=native(active);
        const parent=local(record)==='inherit';
        const pending = record.edit || parent && defaults.edit;
        const conflict = record.conflict || parent && defaults.conflict;
        attribute(switcher,'data-mode',mode);
        attribute(switcher.querySelector('path'),'d',touch.path(modes[mode]));
        if (three || mode==='native') {
            switcher.removeAttribute('role');
            switcher.removeAttribute('aria-checked');
            attribute(switcher,'aria-label',t.sendTiming+' · '+label(mode));
        } else {
            attribute(switcher,'role','switch');
            attribute(switcher,'aria-checked',String(mode==='steer'));
            attribute(switcher,'aria-label',t.interruptChat);
        }
        switcher.toggleAttribute('data-pending',!!pending);
        switcher.toggleAttribute('data-conflict',!!conflict);
        put(switcher,'disabled',!!record.denied);
        put(switcher,'title',t.sendTiming+' · '+label(mode)+(parent?' · '+t.accountDefault:'')
            +(conflict?' · '+t.preferenceConflict:pending?' · '+t.preferencePending:''));
        const select=find('#conversationTiming');
        const option=select.querySelector('[value=native]');
        put(option,'disabled',!three);
        put(option,'hidden',!three && mode!=='native');
        put(find('#timingHelp'),'textContent',three ? t.nativeHelp : t.interruptChatHelp+' '+t.nativeUnavailable);
        put(select.options[0],'textContent',t.accountDefault+' · '+(defaults.server || defaults.edit ? label(local(defaults)) : t.preferenceUnknown));
        attribute(switcher,'aria-busy',String(!record.server && !record.edit && !record.denied && !record.failed));
        put(select,'value',local(record));
        put(select,'disabled',!!record.denied);
        feedback(panel,record);
    }
    function wake(force=false) {
        if (!alive()) return;
        const current = !managing && enabled(active) && active.point.id;
        state(account);
        if (current) state(current);
        for (const record of states.values()) {
            if (record.edit || record.key===account || record.key===current) void sync(record,force);
        }
        update();
    }
    if (partition && (find('#accountSwitch') || find('#interrupt'))) document.addEventListener('DOMContentLoaded',()=>{
        let leaving=false;
        document.addEventListener('sohub-suspending',()=>{ leaving=true; },true);
        window.addEventListener('pageshow',()=>{ leaving=false; });
        document.addEventListener('sohub-ended',()=>{
            states.clear();
            if (leaving) return;
            try {
                for (const name of Object.keys(localStorage)) if (name.startsWith(prefix)) localStorage.removeItem(name);
            } catch {}
        });
        // Resume writes even when the user has left the conversation.
        try {
            for (const name of Object.keys(localStorage)) {
                if (!name.startsWith(prefix)) continue;
                const id = name.slice(prefix.length);
                if (/^[a-f0-9-]{36}$/.test(id)) state(id);
            }
        } catch {}
        find('#accountSwitch')?.addEventListener('click',()=>{
            const record=state(account);
            choose(record,local(record)==='steer'?'queue':'steer');
        });
        find('#interrupt')?.addEventListener('pointerdown',event=>event.preventDefault());
        find('#interrupt')?.addEventListener('click',()=>{
            if (!enabled(active)) return;
            const mode=cycle(active,effective(active));
            active.guide=null;
            choose(state(active.point.id),mode);
            controls();
            touch.say(label(effective(active)));
        });
        find('#conversationTiming')?.addEventListener('change',event=>{
            if (!enabled(active)) return;
            active.guide=null;
            choose(state(active.point.id),event.target.value);
            controls();
        });
        // Opening the sheet does not invalidate two recently synchronized settings.
        // Changes still synchronize immediately and the server rechecks every send.
        find('#details')?.addEventListener('click',()=>wake());
        document.addEventListener('sohub-contact',()=>wake(true));
        document.addEventListener('visibilitychange',()=>{if (!document.hidden) wake(true);});
        window.addEventListener('online',()=>wake(true));
        window.addEventListener('focus',()=>wake());
        window.addEventListener('storage',event=>{
            if (!alive() || !event.key?.startsWith(prefix)) return;
            const record=state(event.key.slice(prefix.length));
            if (event.newValue===null) {record.server=record.edit=null;record.conflict=false;}
            else load(record);
            update();
            if (record.edit && !record.conflict) void sync(record);
        });
        setInterval(()=>{if (!document.hidden && navigator.onLine) wake();},5000);
        wake();
    });
    return {effective,update,native,cycle,nextLabel};
})();
