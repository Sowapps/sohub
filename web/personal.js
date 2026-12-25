// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Background reads can overlap. Keep a single timer and a single announcement
// until both the inbox and the visible conversation have recovered.
(() => {
    const find = id => document.getElementById(id);
    const inbox = find('inboxStatus');
    const status = find('refreshDelay');
    if (!inbox || !status) return;
    const chat = find('conversation');
    const history = find('syncStatus');
    const network = find('network');
    const settings = find('access');
    const source = find('sourceStatus');
    const {staleInbox, refreshRetry} = JSON.parse(document.body.dataset.copy);
    let timer, marked, busy, failing;
    // One shape per state on the refresh control. A quick success never flickers.
    function indicate() {
        const target = chat && !chat.hidden ? find('sync') : find('refresh');
        if (!target) return;
        const names = JSON.parse(document.body.dataset.copy);
        const loading = target.disabled && navigator.onLine;
        // A late session feed used to be a triangle beside the name. The text stays readable here.
        const late = target.id === 'sync' && source && !source.hidden ? source.textContent : '';
        if (loading && !busy) busy = setTimeout(() => { busy = -1; indicate(); }, 400);
        if (!loading && busy) { clearTimeout(busy); busy = undefined; }
        if (!status.textContent) { clearTimeout(failing); failing = undefined; }
        else if (failing === undefined) failing = setTimeout(() => { failing = -1; indicate(); }, 50000);
        const state = !navigator.onLine ? 'offline' : failing === -1 ? 'failed' : status.textContent || late ? 'delayed'
            : busy === -1 ? 'updating' : 'idle';
        target.dataset.sync = state;
        const label = state === 'idle' ? names.refresh : names.refresh + ' · ' + (state === 'delayed' && late || names['sync' + state[0].toUpperCase() + state.slice(1)]);
        if (target.title === label) return;
        target.setAttribute('aria-label', label);
        target.title = label;
    }
    function mark(target) {
        if (target === marked) return;
        if (marked) marked.removeAttribute('aria-describedby');
        marked = target;
        if (marked) marked.setAttribute('aria-describedby', status.id);
    }
    function render() {
        const reading = chat && !chat.hidden;
        const delayed = !inbox.hidden || (reading && history?.hasAttribute('data-interrupted'));
        if (!delayed || !navigator.onLine || (network && !network.hidden)) {
            clearTimeout(timer);
            timer = undefined;
            mark(null);
            if (status.textContent) status.textContent = '';
            indicate();
            return;
        }
        if (status.textContent) {
            mark(reading ? find('sync') || find('back') : find('refresh'));
        } else if (timer === undefined) {
            timer = setTimeout(() => {
                status.textContent = settings ? refreshRetry : staleInbox;
                render();
            }, 10000);
        }
        indicate();
    }
    const observer = new MutationObserver(render);
    for (const item of [inbox, chat, history, network, source]) {
        if (item) observer.observe(item, {attributes:true, attributeFilter:['hidden','data-interrupted']});
    }
    for (const control of [find('sync'), find('refresh')]) {
        if (control) observer.observe(control, {attributes:true, attributeFilter:['disabled']});
    }
    window.addEventListener('offline', render);
    window.addEventListener('online', render);
    document.addEventListener('sohub-ended', () => {
        clearTimeout(timer);
        clearTimeout(busy);
        clearTimeout(failing);
        observer.disconnect();
        window.removeEventListener('offline', render);
        window.removeEventListener('online', render);
    }, {once:true});
    render();
})();
