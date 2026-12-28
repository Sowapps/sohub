// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(async () => {
    const target = document.querySelector('#install');
    if (!target && location.hash) {
        const params = new URLSearchParams(location.hash.slice(1));
        const id = params.get('contact');
        if (id) history.replaceState({scope,view}, '', location.pathname);
        if (id && params.get('view') === scope && rights.includes('contacts.list') && rights.includes('messages.list')) {
            history.pushState({scope,contact:id},'');
            await restoreThread(history.state);
        }
    }
    if (!rights.includes('messages.inbox') || !rights.includes('messages.receive') || !('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) return;
    // Keep an existing opt-in on the current sign-in. This never asks for permission or subscribes.
    const rotationKey = '/app/push/rotation';
    async function rotation(endpoint) {
        const storage = await caches.open('sohub-push-rotation');
        const record = await storage.match(rotationKey);
        if (!record) return;
        const {until, next, previous} = await record.json();
        if (!endpoint || !(until > Date.now())) {
            await storage.delete(rotationKey);
            return;
        }
        const bytes = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(endpoint));
        const digest = [...new Uint8Array(bytes)].map(byte => byte.toString(16).padStart(2, '0')).join('');
        if (next === digest) return {storage, previous};
    }
    let recovering;
    function recover() {
        return recovering ??= (async () => {
            if (Notification.permission === 'denied') await rotation().catch(() => {});
            if (document.hidden || !navigator.onLine || Notification.permission !== 'granted') return;
            const current = await (await navigator.serviceWorker.ready).pushManager.getSubscription();
            if (!current) return;
            const pending = await rotation(current.endpoint).catch(() => null);
            const response = await fetch('/app/push', {method: 'POST', cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(6000),
                headers: {'Content-Type': 'application/json', 'X-SoHub-View': scope},
                body: JSON.stringify({action: 'recover', endpoint: current.endpoint, previous: pending?.previous})});
            if (pending && response.ok && (await response.json()).enabled) await pending.storage.delete(rotationKey);
            if (response.ok) document.dispatchEvent(new Event('sohub:notifications'));
        })().catch(() => { /* The next resume tries again. */ }).finally(() => { recovering = undefined; });
    }
    let resume = recover;
    const resumed = () => void resume();
    window.addEventListener('online', resumed);
    window.addEventListener('pageshow', event => { if (event.persisted) resumed(); });
    for (const name of ['visibilitychange', 'resume']) document.addEventListener(name, resumed);
    navigator.serviceWorker.addEventListener?.('controllerchange', resumed);
    navigator.permissions?.query({name: 'notifications'})
        .then(permission => permission.addEventListener('change', resumed)).catch(() => {});
    if (!target) return recover();
    const label = target.querySelector('[role=status]');
    const control = target.querySelector('button');
    const registration = await navigator.serviceWorker.ready;
    async function change(action, endpoint) {
        const response = await fetch('/app/push', {method: 'POST', cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(6000),
            headers: {'Content-Type': 'application/json', 'X-SoHub-View': scope},
            body: JSON.stringify({action, endpoint})});
        if ([401,403].includes(response.status)) disconnect();
        if (!response.ok) throw Object.assign(new Error('unavailable'),{status:response.status});
        return response.json();
    }
    let subscription, info, enabled, reading = false, writing = false;
    function display() {
        if (!enabled && Notification.permission==='denied') {
            control.hidden = true;
            label.textContent = t.pushUnavailable;
            return;
        }
        label.textContent = enabled ? t.pushOn : t.pushOff;
        control.textContent = enabled ? t.pushDisable : t.pushEnable;
        control.hidden = false;
        control.disabled = false;
    }
    // On resume, recover an existing opt-in then read its state. Asking permission
    // or subscribing always needs an explicit gesture, even after an uncertain reply.
    async function refresh() {
        if (stopped || reading || writing || document.hidden || !navigator.onLine) return;
        reading = control.disabled = true;
        try {
            await recover();
            for (let attempt=0; attempt<2 && !stopped; ++attempt) {
                try {
                    const current = await registration.pushManager.getSubscription();
                    const status = await change('status',current?.endpoint);
                    if (stopped) return;
                    if (!status.key) {
                        control.hidden = true;
                        label.textContent = t.pushUnavailable;
                        return;
                    }
                    subscription = current;
                    info = status;
                    enabled = status.enabled;
                    display();
                    return;
                } catch (error) {
                    if (stopped || attempt || (error.status && ![502,503,504].includes(error.status))) break;
                    await new Promise(resolve=>setTimeout(resolve,750));
                }
            }
            if (!stopped) {
                control.hidden = true;
                label.textContent = t.pushUnavailable;
            }
        } finally { reading = false; }
    }
    resume = refresh;
    void refresh();
    control.addEventListener('click', async () => {
        if (stopped || reading || writing || !info) return;
        writing = control.disabled = true;
        try {
            if (enabled) {
                await change('disable', subscription.endpoint);
                enabled = false;
                await rotation().catch(() => {});
                await subscription.unsubscribe();
                subscription = null;
            } else {
                if (await Notification.requestPermission() !== 'granted') throw new Error('denied');
                subscription ??= await registration.pushManager.subscribe({userVisibleOnly: true, applicationServerKey: info.key});
                await change('enable', subscription.endpoint);
                enabled = true;
            }
            document.dispatchEvent(new Event('sohub:notifications'));
            display();
        } catch (error) {
            if (stopped) return;
            if (error.message==='denied') display();
            else if (!error.status || [502,503,504].includes(error.status)) {
                writing = false;
                return refresh();
            } else control.hidden = true;
            label.textContent = t.pushUnavailable;
        } finally { writing = false; }
    });
})().catch(() => { /* Keep the normal navigation and chat available. */ });

if ('serviceWorker' in navigator) navigator.serviceWorker.register('/app/worker.js').catch(() => {});
