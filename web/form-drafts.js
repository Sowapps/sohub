// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Same authorization as answering the original question. Never store content in the HTTP cache.
window.SoHubDrafts = (() => {
    const records = new Map();
    function entry(id) {
        if (!records.has(id)) records.set(id, {revision:null, timer:null, attempts:0});
        return records.get(id);
    }
    function notice(state, text = '') {
        if (state.label) {
            state.label.hidden = !text;
            state.label.textContent = text;
        }
    }
    async function exchange(id, state, snapshot, revision = state.revision) {
        const headers = {'X-SoHub-View':document.body.dataset.scope};
        if (snapshot) headers['Content-Type']='application/json';
        const response = await fetch('/app/form-drafts/'+id, {method:snapshot ? 'POST' : 'GET',
            headers, redirect:'error', cache:'no-store', signal:AbortSignal.timeout(6000),
            body:snapshot ? JSON.stringify({...snapshot,revision}) : undefined});
        if (!response.ok) throw response.status;
        return response.json();
    }
    function observe(state, data) {
        state.until = data.shared && data.shared_until || null;
        state.notify?.();
    }
    function conflict(state, data) {
        state.conflict = true;
        state.remote = data;
        notice(state,t.formDraftConflict);
        observe(state,data);
    }
    function load(id, label) {
        const state = entry(id);
        state.label = label;
        if (state.pending || state.inflight) {
            if (state.conflict) notice(state,t.formDraftConflict);
            return Promise.resolve(state.pending || state.inflight);
        }
        if (!state.opening) state.opening = exchange(id,state).then(data => {
            if (records.get(id)!==state) return null;
            if (state.pending && data.draft) {
                conflict(state,data);
                return null;
            }
            state.revision = data.revision;
            observe(state,data);
            return data.draft;
        }).catch(() => null).finally(()=>{state.opening=null;});
        return state.opening;
    }
    function matches(a,b) {
        return !!a && !!b && a.step===b.step && Object.keys(a.values).length===Object.keys(b.values).length
            && Object.entries(a.values).every(([k,v])=>JSON.stringify(v)===JSON.stringify(b.values[k]));
    }
    function flush(id,state) {
        if (state.writing) return state.writing;
        if (state.conflict || !state.pending || records.get(id)!==state) return;
        state.writing=write(id,state).finally(()=>{state.writing=null;});
        return state.writing;
    }
    async function write(id,state) {
        await state.opening;
        if (state.conflict || records.get(id)!==state) return;
        const snapshot=state.inflight=state.pending;
        state.pending=null;
        try {
            // An unavailable first read can create a new draft but cannot replace an existing one.
            state.revision ??= 0;
            const data=await exchange(id,state,snapshot);
            if (records.get(id)!==state) return;
            state.revision=data.revision;
            state.attempts=0;
            state.uncertain=null;
            notice(state);
            if ('shared' in data) observe(state,data);
        } catch (status) {
            if (records.get(id)!==state) return;
            if (status===409) {
                const actual=await exchange(id,state).catch(()=>null);
                if (records.get(id)!==state) return;
                if (actual && (matches(snapshot,actual.draft) || matches(state.uncertain,actual.draft))) {
                    if (!matches(snapshot,actual.draft)) state.pending ??= snapshot;
                    state.revision=actual.revision;
                    state.attempts=0;
                    state.uncertain=null;
                    notice(state);
                    observe(state,actual);
                    return;
                }
                if (actual) conflict(state,actual);
            } else if (status>=400 && status<500 && status!==429) {
                clear(id);
                notice(state,t.formDraftOffline);
                return;
            } else state.uncertain ??= snapshot;
            state.pending ??= snapshot;
            state.attempts++;
            notice(state, state.conflict ? t.formDraftConflict : t.formDraftOffline);
        } finally {
            state.inflight=null;
            if (records.get(id)===state && state.pending && !state.conflict && state.attempts<=5) {
                schedule(id,state,state.attempts ? 500 * 2**state.attempts : 350);
            }
        }
    }
    function schedule(id,state,ms=350) {
        clearTimeout(state.timer);
        state.timer=setTimeout(()=>flush(id,state),ms);
    }
    function save(id,snapshot) {
        const state=entry(id);
        state.pending=snapshot;
        schedule(id,state);
    }
    function clear(id) {
        clearTimeout(records.get(id)?.timer);
        records.delete(id);
    }

    // Sharing changes access only. A newer draft is held separately until
    // the owner explicitly chooses it. Automatic saves retain their old CAS.
    function watch(id, notify) {
        const state = entry(id);
        state.notify = notify;
        return () => { if (state.notify === notify) delete state.notify; };
    }
    function status(id) {
        const state = records.get(id);
        return {until:state?.until, remote:state?.remote?.revision, conflict:!!state?.conflict};
    }
    async function inspect(id) {
        const state = records.get(id);
        if (!state) return;
        await state.opening;
        await state.writing;
        const before = state.revision;
        const data = await exchange(id,state);
        if (records.get(id)!==state || state.writing || state.revision !== before) return;
        if (data.draft && data.revision !== before) conflict(state,data);
        else observe(state,data);
    }
    async function share(id, enabled, snapshot) {
        const state = entry(id);
        await state.opening;
        await state.writing;
        if (records.get(id)!==state) return;
        if (enabled) {
            if (state.conflict) throw 409;
            if (!state.revision && !state.pending) state.pending = snapshot;
            await flush(id,state);
            if (records.get(id)!==state || state.pending || state.conflict || !state.revision)
                throw state.conflict ? 409 : 503;
        }
        // Stopping remains possible when another device has edited the draft.
        // Use the observed revision without adopting it for the next local write.
        const revision = state.remote?.revision ?? state.revision;
        try {
            const data = await exchange(id,state,{share:enabled},revision);
            if (records.get(id)===state) observe(state,data);
        } catch (error) {
            await inspect(id).catch(()=>{});
            throw error;
        }
    }
    function accept(id, revision, restore) {
        const state = records.get(id);
        if (!state?.remote?.draft || state.remote.revision!==revision || state.writing || !restore(state.remote.draft))
            return false;
        clearTimeout(state.timer);
        state.revision=revision;
        state.pending=state.remote=state.uncertain=null;
        state.attempts=0;
        state.conflict=false;
        notice(state);
        state.notify?.();
        return true;
    }
    document.addEventListener('visibilitychange',()=>{
        if (document.hidden) for (const [id,state] of records) flush(id,state);
    });
    window.addEventListener('online',()=>{
        for (const [id,state] of records) flush(id,state);
    });
    document.addEventListener('sohub-ended',()=>{ for (const id of records.keys()) clear(id); });
    return {load,save,clear,watch,status,inspect,share,accept};
})();
