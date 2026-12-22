// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(async () => {
    const target = document.querySelector('#install');
    if (!target && location.hash) {
        const params = new URLSearchParams(location.hash.slice(1));
        const id = params.get('contact');
        if (id) history.replaceState(null, '', location.pathname);
        if (id && params.get('view') === scope && rights.includes('contacts.list') && rights.includes('messages.list')) {
            let cursor;
            const initial = generation;
            do {
                const args = new URLSearchParams({limit: '100'});
                if (cursor) args.set('cursor', cursor);
                const page = await request('contacts.list.v1?' + args);
                if (active || blocked || generation !== initial) return;
                const point = page.items.find(item => item.id === id);
                if (point) return select(point);
                cursor = page.next_cursor;
            } while (cursor);
        }
    }
    if (!target || !rights.includes('messages.inbox') || !rights.includes('messages.receive') || !('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) return;
    const label = target.querySelector('[role=status]');
    const control = target.querySelector('button');
    const registration = await navigator.serviceWorker.ready;
    async function change(action, endpoint) {
        const response = await fetch('/app/push', {method: 'POST', cache: 'no-store', redirect: 'error',
            headers: {'Content-Type': 'application/json', 'X-SoHub-View': scope},
            body: JSON.stringify({action, endpoint})});
        if ([401,403].includes(response.status)) disconnect();
        if (!response.ok) throw new Error('unavailable');
        return response.json();
    }
    let subscription = await registration.pushManager.getSubscription();
    const info = await change('status', subscription?.endpoint);
    if (!info.key) return;
    let enabled = info.enabled;
    function display() {
        label.textContent = enabled ? t.pushOn : t.pushOff;
        control.textContent = enabled ? t.pushDisable : t.pushEnable;
        control.hidden = false;
        control.disabled = false;
    }
    display();
    control.addEventListener('click', async () => {
        control.disabled = true;
        try {
            if (enabled) {
                await change('disable', subscription.endpoint);
                enabled = false;
                await subscription.unsubscribe();
                subscription = null;
            } else {
                if (await Notification.requestPermission() !== 'granted') throw new Error('denied');
                subscription ??= await registration.pushManager.subscribe({userVisibleOnly: true, applicationServerKey: info.key});
                await change('enable', subscription.endpoint);
                enabled = true;
            }
            display();
        } catch {
            display();
            label.textContent = t.pushUnavailable;
        }
    });
})().catch(() => { /* Keep the normal navigation and chat available. */ });

if ('serviceWorker' in navigator) navigator.serviceWorker.register('/app/worker.js').catch(() => {});
