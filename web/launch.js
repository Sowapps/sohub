// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// The first screen of the installed application: the sign alone, then a thin line when the start is long enough to notice.
// The line counts what is really loaded: the scripts of the page, then its first list.
(() => {
    const cover = document.querySelector('#launch'), line = cover.querySelector('i');
    let seen = true;
    try { seen = !!sessionStorage.getItem('sohub.launched'); sessionStorage.setItem('sohub.launched','1'); } catch {}
    if (seen || !matchMedia('(display-mode:standalone),(display-mode:fullscreen)').matches) return cover.remove();
    cover.classList.add('on');
    const total = document.querySelectorAll('script[defer]').length+1, start = performance.now();
    let loaded = 0;
    const count = event => { if (event.target.matches?.('script[defer]')) line.style.transform = 'scaleX('+(++loaded/total)+')'; };
    document.addEventListener('load',count,true);
    const watch = () => {
        // Six seconds at most: the page then says itself what is missing.
        if (!document.querySelector('#rows .row, #access, #conversation:not([hidden])') && performance.now()-start < 6000) return requestAnimationFrame(watch);
        document.removeEventListener('load',count,true);
        line.style.transform = 'scaleX(1)';
        cover.classList.add('done');
        setTimeout(() => cover.remove(),200);
    };
    requestAnimationFrame(watch);
})();
