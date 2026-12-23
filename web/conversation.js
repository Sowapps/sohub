// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

(() => {
    const log = document.querySelector('#history');
    if (!log) return;
    let pinned = true;
    let anchor, contact, sent;
    function remember() {
        if (!active || !log.clientHeight) return;
        pinned = log.scrollHeight - log.clientHeight - log.scrollTop <= 4;
        anchor = null;
        if (pinned) return;
        const top = log.getBoundingClientRect().top;
        for (let i = 0; i < log.children.length; ++i) {
            const rect = log.children[i].getBoundingClientRect();
            if (rect.bottom > top) {
                anchor = {id: active.history[i]?.id, offset: rect.top - top};
                break;
            }
        }
    }
    function position() {
        if (!active || !log.clientHeight) return;
        if (contact !== active.point.id || sent !== active.last?.request_id) pinned = true;
        contact = active.point.id;
        sent = active.last?.request_id;
        if (pinned) {
            log.scrollTop = log.scrollHeight;
        } else if (anchor) {
            const i = active.history.findIndex(item => item.id === anchor.id);
            const row = log.children[i];
            if (row) log.scrollTop += row.getBoundingClientRect().top - log.getBoundingClientRect().top - anchor.offset;
        }
        remember();
    }
    log.addEventListener('scroll', remember, {passive: true});
    new MutationObserver(position).observe(log, {childList: true});
    new ResizeObserver(position).observe(log);
    new MutationObserver(() => {
        if (!active) {
            contact = anchor = sent = null;
            pinned = true;
        }
    }).observe(log.closest('#conversation'), {attributes:true, attributeFilter:['hidden']});
})();

// Keep the real directory and its controls alongside the thread on large screens.
(() => {
    const thread = document.querySelector('#conversation');
    if (!thread) return;
    const directoryPanel = document.querySelector('#directory');
    const wide = matchMedia('(min-width: 1100px) and (min-height: 601px)');
    function arrange() {
        const hide = !thread.hidden && !wide.matches;
        if (directoryPanel.hidden !== hide) directoryPanel.hidden = hide;
    }
    const observer = new MutationObserver(arrange);
    for (const element of [thread, directoryPanel]) observer.observe(element, {attributeFilter: ['hidden']});
    wide.addEventListener('change', arrange);
    arrange();
})();
