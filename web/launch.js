// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// The first screen of the installed application: the sign alone, then a thin line when the start is long enough to notice.
// The line counts what is really loaded: the scripts of the page, then its first list.
(() => {
    const cover = document.querySelector('#launch'), line = cover.querySelector('i');
    // This parser-blocking script runs before the directory exists. A hint
    // may hide the list, but only the authenticated app can reveal a thread.
    const body = document.body.dataset;
    const params = new URLSearchParams(location.hash.slice(1));
    if (params.has('contact') && params.get('view') === body.scope ||
        !location.hash && history.state?.notice && history.state.scope === body.scope) body.notice = 'loading';
    // A release published while the page loads refuses the files of the former one. One reload gets the whole new set.
    // Only a confirmed other release reloads: a lost network or an ended sign-in does not.
    let checked = false;
    document.addEventListener('error',async event => {
        if (checked || !event.target.matches?.('script[defer]')) return;
        checked = true;
        try {
            const {scope,version} = document.body.dataset;
            const response = await fetch('/app/', {headers: {'X-SoHub-View': scope, 'X-SoHub-Check': '1'},
                cache: 'no-store', redirect: 'error'});
            const next = response.headers.get('X-SoHub-Version');
            if (response.status !== 204 || !next || next === version || sessionStorage.getItem('sohub.reloaded') === next) return;
            sessionStorage.setItem('sohub.reloaded',next);
            location.reload();
        } catch { /* The page stays as it is. */ }
    },true);
    let seen = true;
    try { seen = !!sessionStorage.getItem('sohub.launched'); sessionStorage.setItem('sohub.launched','1'); } catch {}
    if (seen || !matchMedia('(display-mode:standalone),(display-mode:fullscreen)').matches) return cover.remove();
    cover.classList.add('on');
    const total = document.querySelectorAll('script[defer]').length+1, start = performance.now();
    let loaded = 0;
    const count = event => { if (event.target.matches?.('script[defer]')) line.style.transform = 'scaleX('+(++loaded/total)+')'; };
    document.addEventListener('load',count,true);
    // An empty list draws no row. Its answer, with a moment to draw it, is enough.
    const answered = () => performance.getEntriesByType('resource').some(entry =>
        /\/app\/v1\/(contacts|devices)\.list\.v1\?/.test(entry.name) && entry.responseEnd > 0 && performance.now()-entry.responseEnd > 150);
    const ready = () => document.querySelector('#access') ? 'access'
        : body.notice ? body.notice==='missing' || performance.now()-start >= 6000 ? 'notice' : null
        : document.querySelector('#conversation:not([hidden])') ? 'conversation'
        : document.querySelector('#rows .row') ? 'rows'
        : answered() ? 'empty'
        // Six seconds at most: the page then says itself what is missing.
        : performance.now()-start < 6000 ? null : 'limit';
    // Times in milliseconds since the navigation began, and counts. No address and no content.
    // Read with performance.getEntriesByName('sohub-launch')[0].detail
    const record = state => {
        try {
            const navigation = performance.getEntriesByType('navigation')[0];
            const paint = performance.getEntriesByName('first-contentful-paint')[0];
            const files = performance.getEntriesByType('resource').filter(entry => /\/app\/[a-z-]+\.(js|css)\?v=/.test(entry.name));
            const end = performance.now();
            performance.measure('sohub-launch',{start: 0, end, detail: {state,
                response: Math.round(navigation?.responseStart ?? -1),
                server: Math.round(navigation?.serverTiming?.find(item => item.name === 'app')?.duration ?? -1),
                cover: Math.round(start),
                paint: Math.round(paint?.startTime ?? -1),
                ready: Math.round(end),
                files: files.length,
                // A file taken from the device cache transfers nothing.
                downloaded: files.filter(entry => entry.transferSize > 0).length}});
        } catch { /* A measure never holds the first screen. */ }
    };
    const watch = () => {
        const state = ready();
        if (!state) return requestAnimationFrame(watch);
        record(state);
        document.removeEventListener('load',count,true);
        line.style.transform = 'scaleX(1)';
        cover.classList.add('done');
        setTimeout(() => cover.remove(),200);
    };
    requestAnimationFrame(watch);
})();
