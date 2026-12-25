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
    const {staleInbox, refreshRetry} = JSON.parse(document.body.dataset.copy);
    let timer, marked;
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
    }
    const observer = new MutationObserver(render);
    for (const source of [inbox, chat, history, network]) {
        if (source) observer.observe(source, {attributes:true, attributeFilter:['hidden','data-interrupted']});
    }
    window.addEventListener('offline', render);
    window.addEventListener('online', render);
    document.addEventListener('sohub-ended', () => {
        clearTimeout(timer);
        observer.disconnect();
        window.removeEventListener('offline', render);
        window.removeEventListener('online', render);
    }, {once:true});
    render();
})();
