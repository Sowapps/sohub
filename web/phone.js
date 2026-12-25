// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// The Android application introduces itself at launch and offers speech to text on the phone itself, on the loopback address.
// Without the application nothing here is ever called, so the browser never asks anything.
const phone = (() => {
    const base = 'http://127.0.0.1:47821', secret = 'sohub.phone.v1', choice = 'sohub.phone.speech';
    const read = key => { try { return localStorage.getItem(key); } catch { return null; } };
    const keep = (key, value) => { try { if (value === null) localStorage.removeItem(key); else localStorage.setItem(key,value); } catch {} };
    const given = new URLSearchParams(location.hash.slice(1)).get('phone');
    if (/^[0-9a-f]{48}$/.test(given || '')) {
        keep(secret,given);
        history.replaceState(history.state,'',location.pathname+location.search);
    }
    let rest = 0;
    async function call(path, options = {}, time = 5000) {
        const answer = await fetch(base+path,{cache:'no-store',redirect:'error',credentials:'omit',signal:AbortSignal.timeout(time),...options,
            headers:{'X-SoHub-Phone':read(secret) || '',...options.headers}});
        if (!answer.ok) throw Object.assign(new Error('phone'),{status:answer.status});
        return answer.json();
    }
    return {
        present: () => !!read(secret),
        // After a failure the installation takes over for a while.
        chosen: () => !!read(secret) && read(choice) === '1' && Date.now() > rest,
        choose: on => keep(choice,on ? '1' : null),
        wanted: () => read(choice) === '1',
        state: () => call('/state'),
        install: () => call('/model',{method:'POST'}),
        remove: () => call('/model',{method:'DELETE'}),
        async write(sound) {
            // The first passage also loads the model.
            try { return (await call('/text',{method:'POST',headers:{'Content-Type':'audio/l16'},body:sound},45000)).text; }
            catch (error) { rest = Date.now()+60000; throw error; }
        },
    };
})();
