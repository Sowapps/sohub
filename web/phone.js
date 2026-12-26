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
    const hex = bytes => [...new Uint8Array(bytes)].map(value => value.toString(16).padStart(2,'0')).join('');
    async function proof(words) {
        const key = await crypto.subtle.importKey('raw',new TextEncoder().encode(read(secret) || '-'),{name:'HMAC',hash:'SHA-256'},false,['sign']);
        return hex(await crypto.subtle.sign('HMAC',key,new TextEncoder().encode(words)));
    }
    // Any application of the phone can answer on this address. This one first proves that it knows the secret, which never
    // travels, and only then receives a request. Asked again each time: the application can have been closed meanwhile.
    async function greet() {
        const nonce = hex(crypto.getRandomValues(new Uint8Array(16)));
        const answer = await fetch(base+'/hello?'+nonce,{cache:'no-store',redirect:'error',credentials:'omit',signal:AbortSignal.timeout(3000)});
        const reply = answer.ok ? await answer.json() : {};
        if (reply.proof !== await proof('phone '+nonce) || !/^[0-9a-f]{32}$/.test(reply.nonce)) throw new Error('unknown application');
        return proof('page '+reply.nonce);
    }
    async function call(path, options = {}, time = 5000) {
        const pass = await greet();
        const answer = await fetch(base+path,{cache:'no-store',redirect:'error',credentials:'omit',signal:AbortSignal.timeout(time),...options,
            headers:{'X-SoHub-Phone':pass,...options.headers}});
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
