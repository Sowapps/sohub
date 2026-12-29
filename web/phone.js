// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Local and hosted speech share the same cancellation boundary. Older browsers
// with timeout but no AbortSignal.any must still try the selected local model.
function speechSignal(time, cancel) {
    const deadline = AbortSignal.timeout(time);
    if (!cancel) return deadline;
    if (cancel.aborted) return cancel;
    if (AbortSignal.any) return AbortSignal.any([cancel,deadline]);
    const joined = new AbortController();
    const abort = event => joined.abort(event.target.reason);
    for (const source of [cancel,deadline]) {
        source.addEventListener('abort',abort,{once:true,signal:joined.signal});
    }
    return joined.signal;
}

// The Android application introduces itself at launch and offers speech to text on the phone itself, on the loopback address.
// Without the application nothing here is ever called, so the browser never asks anything.
const phone = (() => {
    const base = 'http://127.0.0.1:47821', secret = 'sohub.phone.v1', choice = 'sohub.phone.speech';
    const read = key => { try { return localStorage.getItem(key); } catch { return null; } };
    const keep = (key, value) => { try { if (value === null) localStorage.removeItem(key); else localStorage.setItem(key,value); } catch {} };
    const launch = new URLSearchParams(location.hash.slice(1)), given = launch.get('phone');
    const handler = 'sohub.phone.browser', packageName = /^[a-zA-Z]\w*(?:\.[a-zA-Z]\w*)+$/;
    let introduction;
    if (given !== null) {
        try { sessionStorage.removeItem(handler); } catch {}
        // The browser itself names the application that opened this page. A link or another application cannot give a secret.
        if (/^[0-9a-f]{48}$/.test(given) && document.referrer.replace(/\/$/,'') === 'android-app://com.sowapps.sohub') {
            keep(secret,given);
            const browser = launch.get('browser');
            if (packageName.test(browser) && browser!=='com.sowapps.sohub') {
                try { sessionStorage.setItem(handler,browser); } catch {}
            }
            introduction = {client:'android', system:'Android'};
            const apk = launch.get('apk'), model = launch.get('model'), android = launch.get('android');
            if (apk && apk.length <= 32 && /^v\d+\.\d+\.\d+(-r\d+)?$/.test(apk)) introduction.apk_version = apk;
            if (model && /^[A-Za-z0-9][-A-Za-z0-9 ._()+]{0,63}$/.test(model)) introduction.model = model;
            if (android && /^\d{1,2}$/.test(android)) introduction.system += ' '+android;
        }
        history.replaceState(history.state,'',location.pathname+location.search);
    }
    let rest = 0;
    // The person agreed for this secret only. If another one ever takes its place, the sound goes to the installation until
    // the person agrees again in the settings.
    const wanted = () => !!read(secret) && read(choice) === read(secret);
    // Any application of the phone can listen on this address, or stand in between. Everything is therefore encrypted with the
    // secret, which never travels: another application only sees noise, and its answers are refused.
    const bytes = text => new TextEncoder().encode(text);
    const join = parts => new Uint8Array(parts.flatMap(part => [...part]));
    async function call(order, sound, time = 5000, cancel) {
        cancel?.throwIfAborted();
        const key = await crypto.subtle.importKey('raw',await crypto.subtle.digest('SHA-256',bytes(read(secret) || '')),'AES-GCM',false,['encrypt','decrypt']);
        const iv = crypto.getRandomValues(new Uint8Array(12)), mark = crypto.getRandomValues(new Uint8Array(16)), now = new DataView(new ArrayBuffer(8));
        now.setBigInt64(0,BigInt(Date.now()));
        // Order, instant and mark of this request, then the sound.
        const head = join([[order],new Uint8Array(now.buffer),mark]), plain = new Uint8Array(head.length+(sound?.byteLength || 0));
        plain.set(head);
        if (sound) plain.set(new Uint8Array(sound.buffer,sound.byteOffset,sound.byteLength),head.length);
        const sealed = new Uint8Array(await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData:bytes('page')},key,plain));
        const answer = await fetch(base+'/',{method:'POST',headers:{'Content-Type':'application/octet-stream'},body:new Blob([iv,sealed]),
            cache:'no-store',redirect:'error',credentials:'omit',
            signal:speechSignal(time,cancel)});
        if (!answer.ok) throw Object.assign(new Error('phone'),{status:answer.status});
        const reply = new Uint8Array(await answer.arrayBuffer());
        const text = await crypto.subtle.decrypt({name:'AES-GCM',iv:reply.slice(0,12),additionalData:join([bytes('phone'),mark])},key,reply.slice(12));
        return JSON.parse(new TextDecoder().decode(text));
    }
    // Called synchronously by the ordinary external link control. Only the
    // current Android tab supplies a package. A handoff is not a receipt.
    function openBrowser(href) {
        if (!navigator.userActivation?.isActive || !read(secret)) return false;
        try {
            const browser = sessionStorage.getItem(handler);
            if (!packageName.test(browser) || browser==='com.sowapps.sohub') return false;
            const url = new URL(href);
            if (!/^https?:$/.test(url.protocol) || url.username || url.password || url.hostname===location.hostname
                || href!==url.href || href.length>2048 || (url.hash && !/^#[\w.-]+$/.test(url.hash))) return false;
            const intent = 'intent:'+href.slice(url.protocol.length)+'#Intent;scheme='+url.protocol.slice(0,-1)
                +';package='+browser+';S.browser_fallback_url='+encodeURIComponent(href)+';end';
            location.assign(intent);
            return true;
        } catch { return false; }
    }
    return {
        introduction,
        openBrowser,
        introduced: given !== null,
        present: () => !!read(secret),
        // After a failure the installation takes over for a while.
        chosen: () => wanted() && Date.now() > rest,
        choose: on => keep(choice,on ? read(secret) : null),
        wanted,
        state: () => call(0),
        install: () => call(1),
        remove: () => call(2),
        async write(sound, cancel) {
            // The first passage also loads the model.
            try {
                const {text} = await call(3,sound,45000,cancel);
                if (typeof text !== 'string') throw new Error('phone');
                return text;
            } catch (error) {
                // Sending the visible words early is not a failure of the local model.
                if (!cancel?.aborted) rest = Date.now()+60000;
                throw error;
            }
        },
    };
})();
