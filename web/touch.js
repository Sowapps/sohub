// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Gestures shared by the whole app. Every gesture has the same action in a menu, so none is required.
const touch = (() => {
    const icons = {
        file:'M4 5h16v4H4zM6 9v10h12V9M10 13h4', close:'M12 3v9M6.5 7a8 8 0 1 0 11 0', open:'M7 4l12 8-12 8z',
        copy:'M8 5H5v16h14V5h-3M8 3h8v4H8zM9 12h6m-6 4h4', save:'M12 4v11m-5-5 5 5 5-5M5 20h14',
        share:'M12 15V4m-5 5 5-5 5 5M5 14v6h14v-6', remove:'M5 7h14M9 7V4h6v3M7 7l1 13h8l1-13', manage:'M4 7h9m4 0h3M4 17h3m4 0h9M13 7a2 2 0 1 0 4 0 2 2 0 1 0-4 0M7 17a2 2 0 1 0 4 0 2 2 0 1 0-4 0',
        select:'M9 4H7m10 0h-2m-3 0v16M9 20H7m10 0h-2', zoom:'M10 4a6 6 0 1 1 0 12 6 6 0 1 1 0-12M15 15l6 6M10 7v6M7 10h6',
        again:'M20 5v6h-6M20 11a8 8 0 1 0-2 7', dismiss:'M6 6l12 12M18 6 6 18',
    };
    const make = (tag, className = '', text = '') => {
        const node = document.createElement(tag);
        node.className = className;
        node.textContent = text;
        return node;
    };
    function icon(name) {
        const svg = document.createElementNS('http://www.w3.org/2000/svg','svg');
        svg.setAttribute('viewBox','0 0 24 24');
        svg.setAttribute('aria-hidden','true');
        const path = document.createElementNS(svg.namespaceURI,'path');
        path.setAttribute('d',icons[name]);
        svg.append(path);
        return svg;
    }

    // One short confirmation above everything, dialogs included.
    const toast = make('div','toast');
    toast.setAttribute('role','status');
    if ('popover' in toast) toast.popover = 'manual';
    let fading;
    function say(text) {
        clearTimeout(fading);
        if (!toast.isConnected) document.body.append(toast);
        toast.hidden = false;
        if (toast.popover) { if (toast.matches(':popover-open')) toast.hidePopover(); toast.showPopover(); }
        toast.textContent = text;
        fading = setTimeout(() => { if (toast.popover) toast.hidePopover(); toast.hidden = true; },2200);
    }

    function fillSheet(dialog, ...content) {
        dialog.replaceChildren(make('div','handle'), ...content);
    }

    // Only the sticky grip owns vertical motion. The contents keep their native
    // scrolling, text selection and controls, even in a menu above another dialog.
    document.addEventListener('pointerdown', event => {
        const handle = event.target.closest?.('dialog[open] > .handle');
        if (!handle?.offsetHeight || !event.isPrimary || event.button !== 0
            || event.clientX < 24 || event.clientX > innerWidth-24 || window.visualViewport?.scale > 1) return;
        const panel = handle.parentElement;
        const {pointerId,clientX:x,clientY:y} = event;
        const controls = new AbortController(), options = {signal:controls.signal};
        let moving = false;
        function finish(close) {
            controls.abort();
            if (panel.hasPointerCapture(pointerId)) panel.releasePointerCapture(pointerId);
            panel.classList.remove('trackingSheet');
            panel.style.transform = '';
            if (close && panel.open) {
                panel.classList.add('pulledSheet');
                panel.close();
                panel.addEventListener('beforetoggle', () => panel.classList.remove('pulledSheet'), {once:true});
            }
        }
        const cancel = () => finish(false);
        // The menu can redraw its contents while a message is loading.
        panel.setPointerCapture(pointerId);
        panel.addEventListener('pointermove', move => {
            if (move.pointerId !== pointerId) return;
            const dy = move.clientY-y, dx = Math.abs(move.clientX-x);
            if (!moving) {
                if (Math.max(dx, Math.abs(dy)) < 6) return;
                if (dy <= dx) return cancel();
                moving = true;
                panel.classList.add('trackingSheet');
            }
            panel.style.transform = 'translateY('+Math.max(0,dy)+'px)';
        },options);
        panel.addEventListener('pointerup', up => {
            if (up.pointerId === pointerId) finish(moving && up.clientY-y > 80);
        },options);
        for (const name of ['pointercancel','lostpointercapture']) panel.addEventListener(name,cancel,options);
        // A second finger, Back or a new dialog cancels the gesture.
        document.addEventListener('pointerdown',cancel,{...options,capture:true});
        document.addEventListener('beforetoggle', e => {
            if (e.target instanceof HTMLDialogElement) cancel();
        },{...options,capture:true});
        window.addEventListener('blur',cancel,options);
        window.addEventListener('resize',cancel,options);
    });

    const sheet = make('dialog','itemMenu');
    sheet.id = 'itemMenu';
    sheet.addEventListener('click', event => {
        if (event.target !== sheet) return;
        const box = sheet.getBoundingClientRect();
        if (event.clientX<box.left || event.clientX>box.right || event.clientY<box.top || event.clientY>box.bottom) sheet.close();
    });
    for (const event of ['sohub-ended','sohub-suspending']) document.addEventListener(event,() => sheet.close());
    function menu(title, entries, help = '', picture = '') {
        if (!entries.length) return false;
        sheet.dataset.picture = picture;
        const head = make('h2','',title);
        head.id = 'itemMenuTitle';
        head.tabIndex = -1;
        sheet.setAttribute('aria-labelledby',head.id);
        fillSheet(sheet,head);
        if (help) sheet.append(make('p','',help));
        for (const entry of entries) {
            const button = make('button',entry.danger ? 'danger' : '');
            button.type = 'button';
            button.append(icon(entry.icon),make('span','',entry.label));
            button.addEventListener('click', () => { sheet.close(); void entry.run?.(); });
            sheet.append(button);
        }
        if (!sheet.isConnected) document.body.append(sheet);
        if (!sheet.open) sheet.showModal();
        head.focus({preventScroll:true});
        return true;
    }

    // Resolved once no finger rests on a list, at most ten seconds later: a lost touch must not freeze a list.
    let down = 0;
    const waiting = new Set();
    const lift = () => { down = 0; for (const go of waiting) go(); waiting.clear(); };
    const still = () => down && performance.now()-down < 10000 ? new Promise(resolve => { waiting.add(resolve); setTimeout(resolve,10000); }) : Promise.resolve();
    document.addEventListener('touchstart', event => { if (event.target.closest?.('#rows')) down = performance.now(); },{capture:true,passive:true});
    for (const name of ['touchend','touchcancel']) window.addEventListener(name,event => { if (!event.touches.length) setTimeout(lift,0); },{capture:true,passive:true});

    // Long press, right click or the menu key. The touch that opened the menu never activates the item itself.
    let held = false;
    function hold(area, selector, open) {
        let timer, x, y;
        const stop = () => clearTimeout(timer);
        const show = node => { stop(); held = open(node) === true; if (held) navigator.vibrate?.(12); };
        area.addEventListener('contextmenu', event => {
            const node = event.target.closest(selector);
            if (!node || !area.contains(node)) return;
            event.preventDefault();
            event.stopPropagation();
            if (!held) show(node);
            if (event.pointerType !== 'touch') held = false;
        });
        area.addEventListener('pointerdown', event => {
            stop();
            held = false;
            const node = event.target.closest(selector);
            if (!node || !event.isPrimary || event.pointerType !== 'touch') return;
            x = event.clientX; y = event.clientY;
            timer = setTimeout(() => show(node),500);
        });
        area.addEventListener('pointermove', event => { if (Math.hypot(event.clientX-x,event.clientY-y) > 8) stop(); });
        for (const name of ['pointerup','pointercancel','scroll']) area.addEventListener(name,stop,{passive:true});
        area.addEventListener('touchend', event => {
            if (held && event.cancelable) event.preventDefault();
            held = false;
        },{passive:false});
    }

    function depart(node, back, side) {
        const quick = matchMedia('(prefers-reduced-motion:reduce)').matches ? 0 : 170;
        node.classList.remove('sliding');
        node.classList.add('leaving');
        node.style.height = node.offsetHeight+'px';
        node.style.translate = side*105+'%';
        setTimeout(() => {
            for (const item of [node,back]) if (item) { item.style.height = item.style.paddingBlock = '0px'; item.style.opacity = '0'; }
        },quick);
        setTimeout(() => { back?.remove(); node.remove(); },quick*2);
    }

    // Horizontal move on a row. The action runs only when the finger leaves far enough.
    function swipe(area, selector, sides) {
        let row, under, x, y, dx, moving = false, choice, width;
        function clear(instant = false) {
            const old = row, back = under;
            row = under = null;
            moving = false;
            if (!old) return;
            old.classList.toggle('sliding',false);
            old.style.translate = '';
            if (instant || matchMedia('(prefers-reduced-motion:reduce)').matches) back?.remove();
            else setTimeout(() => back?.remove(),180);
        }
        area.addEventListener('pointerdown', event => {
            clear(true);
            const node = event.target.closest(selector);
            if (!node || !event.isPrimary || event.pointerType !== 'touch') return;
            row = node; x = event.clientX; y = event.clientY; dx = 0; choice = null;
            width = row.offsetWidth;
        });
        area.addEventListener('pointermove', event => {
            if (!row || !event.isPrimary) return;
            dx = event.clientX-x;
            const dy = Math.abs(event.clientY-y);
            if (!moving) {
                if (dy > 10 && dy > Math.abs(dx)) return clear(true);
                if (Math.abs(dx) < 14 || Math.abs(dx) < 1.6*dy) return;
                if (held) return clear(true);
                moving = true;
                row.setPointerCapture(event.pointerId);
                row.classList.add('sliding');
            }
            const next = sides(row,dx < 0 ? 'left' : 'right');
            if (!next) { choice = null; under?.remove(); under = null; row.style.translate = dx/6+'px'; return; }
            if (!under || choice?.label !== next.label) {
                under?.remove();
                under = make('div','swipeUnder '+(dx < 0 ? 'left' : 'right')+(next.danger ? ' danger' : ''));
                under.append(icon(next.icon),make('span','',next.label));
                under.style.top = row.offsetTop+'px';
                under.style.height = row.offsetHeight+'px';
                row.before(under);
            }
            choice = next;
            under.classList.toggle('ready',Math.abs(dx) >= Math.min(120,width*.32));
            row.style.translate = Math.max(-width*.6,Math.min(width*.6,dx))+'px';
        });
        area.addEventListener('pointerup', () => {
            const run = moving && row?.isConnected && under?.classList.contains('ready') && choice?.run;
            if (moving) held = true;
            if (run && choice.leaves) {
                // The row goes all the way, then its place closes. The action starts at once.
                const gone = row, back = under;
                row = under = null;
                moving = false;
                navigator.vibrate?.(12);
                depart(gone,back,dx < 0 ? -1 : 1);
                void run();
                return;
            }
            clear();
            if (run) { navigator.vibrate?.(12); void run(); }
        });
        area.addEventListener('pointercancel',() => clear());
        // A move never opens the conversation under the finger.
        area.addEventListener('click', event => {
            if (!held) return;
            held = false;
            event.preventDefault();
            event.stopImmediatePropagation();
        },true);
    }

    // Pull the top of a list. The circle fills with the move, then turns until the list has answered.
    function pull(area, anchor, atTop, reload) {
        const ring = make('div','pull');
        ring.setAttribute('aria-hidden','true');
        ring.innerHTML = '<svg viewBox="0 0 36 36"><circle cx="18" cy="18" r="15.5"/><circle cx="18" cy="18" r="15.5" pathLength="100"/></svg>';
        anchor.before(ring);
        let x, y, distance = 0, busy = false;
        const set = value => {
            distance = value;
            ring.style.height = value+'px';
            ring.style.setProperty('--turn',Math.min(100,value/64*100));
        };
        const move = event => {
            if (y == null || busy) return;
            const down = event.touches[0].clientY-y;
            if (!distance && (down < 8 || Math.abs(event.touches[0].clientX-x) > down || !atTop())) { if (down < -8) y = null; return; }
            set(Math.max(0,Math.min(76,(down-8)*.5)));
        };
        const end = async event => {
            y = null;
            if (busy || !distance) return;
            if (event.type === 'touchcancel' || distance < 64) return set(0);
            busy = true;
            ring.classList.add('turning');
            set(56);
            try { await Promise.all([reload(),new Promise(resolve => setTimeout(resolve,450))]); }
            finally { busy = false; ring.classList.remove('turning'); set(0); }
        };
        area.addEventListener('touchstart', event => {
            y = !busy && event.touches.length === 1 && atTop() ? event.touches[0].clientY : null;
            x = event.touches[0].clientX;
            if (y == null) return;
            // The list can be redrawn under the finger. A removed row still gets the rest of its touch, and nobody else does.
            const node = event.target, once = {once:true,passive:true};
            const stop = last => { node.removeEventListener('touchmove',move); void end(last); };
            node.addEventListener('touchmove',move,{passive:true});
            node.addEventListener('touchend',stop,once);
            node.addEventListener('touchcancel',stop,once);
        },{passive:true});
    }

    async function copy(text) {
        try { await navigator.clipboard.writeText(text); }
        catch { return false; }
        say(t.copied);
        return true;
    }

    document.addEventListener('DOMContentLoaded', () => {
        const rows = document.querySelector('#rows'), list = document.querySelector('#directory');
        if (!rows || !list) return;
        const device = point => [
            {icon:'copy',label:t.copyId,run:() => copy(point.id)},
            ...(document.querySelector('.profile') ? [{icon:'manage',label:t.manageAccess,run:() => { location.href = '/app/access'; }}] : []),
        ];
        const entries = node => !node.point ? [] : view === 'devices' ? device(node.point) : sessions.entries(node.point);
        hold(rows,'.row',node => menu(node.point?.name || '',entries(node)));
        swipe(rows,'button.row',(node,side) => view === 'contacts' && !blocked && node.point
            ? sessions.entries(node.point).find(entry => entry.side === side) : null);
        pull(list.closest('.shell'),rows,() => !blocked && !list.hidden && !document.querySelector('dialog[open]')
            && !document.scrollingElement.scrollTop && !list.scrollTop,() => load());
        const chat = document.querySelector('#conversation');
        if (chat) hold(chat,'.imageRail button:first-child, #history .imageRail button',node => attachments.options(node));
    });
    return {say,menu,fillSheet,hold,icon,copy,still,held:() => !!down};
})();
