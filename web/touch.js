// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Gestures shared by the whole app. Every gesture has the same action in a menu, so none is required.
const touch = (() => {
    const make = (tag, className = '', text = '') => {
        const node = document.createElement(tag);
        node.className = className;
        node.textContent = text;
        return node;
    };
    const glyph = name => document.querySelector('#chatIcons').content.querySelector('[data-uses~="'+CSS.escape(name)+'"]');
    const path = name => glyph(name).querySelector('path').getAttribute('d');
    function icon(name) {
        const copy = glyph(name).cloneNode(true);
        copy.removeAttribute('id');
        copy.removeAttribute('data-uses');
        return copy;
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

    function footer(dialog) {
        if (!dialog.open || dialog.querySelector(':scope > .sheetClose')) return;
        const close = make('button','sheetClose',t.close);
        close.type = 'button';
        close.onclick = () => dialog.close();
        dialog.append(close);
    }

    // These two sheets retain their body across opens.
    document.addEventListener('beforetoggle', event => {
        if (event.newState === 'open' && event.target.matches('#sessionDetails,#reactionPanel')) {
            queueMicrotask(() => footer(event.target));
        }
    },true);

    function fillSheet(dialog, ...content) {
        const title = content[0];
        if (title?.matches?.('h2,.messageTitle,.actionHeading,.draftHeading')) {
            // Opening an action list must not select its first action or its Back button.
            const heading = title.querySelector('h2,time,strong') || title;
            heading.tabIndex = -1;
            heading.autofocus = true;
        }
        dialog.replaceChildren(make('div','handle'), ...content);
        // Callers finish populating their action lists in the same turn.
        if (dialog.id !== 'mediaDialog') queueMicrotask(() => footer(dialog));
    }

    // The title and grip share the same pull. Check the original target so icons
    // inside buttons keep their taps. Body scrolling and horizontal drawers stay native.
    document.addEventListener('pointerdown', event => {
        const bar = event.target.closest?.('dialog[open] > *');
        if (!bar || !event.isPrimary || event.button !== 0
            || event.target.closest('button,a,input,select,textarea,[role=button],[contenteditable]')
            || getComputedStyle(bar).getPropertyValue('--sheet-pull').trim() !== '1'
            || event.clientX < 24 || event.clientX > innerWidth-24 || window.visualViewport?.scale > 1.01) return;
        const panel = bar.parentElement;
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
        // Chrome can settle its toolbar or keyboard during a vertical pull.
        const width = innerWidth;
        window.addEventListener('resize',() => { if (innerWidth !== width) cancel(); },options);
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
    // A second finger can land and lift outside the original control. Invalidate
    // its tap in capture phase, even when the target stops propagation.
    let touchSequence = 0;
    const interruptTap = () => { touchSequence++; };
    document.addEventListener('visibilitychange', interruptTap);
    window.addEventListener('blur', interruptTap);
    document.addEventListener('touchstart', event => {
        interruptTap();
        if (event.target.closest?.('#rows')) down = performance.now();
    }, {capture:true,passive:true});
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
    // Android may omit the synthetic click immediately after scrolling. Consume
    // a completed stationary tap once. Keyboard and mouse retain native clicks.
    function tap(button, activate) {
        let hit;
        const moved = at => !at || at.identifier !== hit.start.identifier ||
            Math.hypot(at.clientX - hit.start.clientX, at.clientY - hit.start.clientY) > 10;
        button.addEventListener('click', activate);
        button.addEventListener('touchstart', event => {
            hit = event.touches.length === 1 && active && !button.disabled
                ? {start:event.touches[0], chat:active, visit:active.visit, sequence:touchSequence} : null;
        }, {passive:true});
        button.addEventListener('touchmove', event => {
            if (hit && (event.touches.length !== 1 || moved(event.touches[0]))) hit.moved = true;
        }, {passive:true});
        for (const name of ['pointercancel','contextmenu','touchcancel']) {
            button.addEventListener(name, () => { hit = null; });
        }
        button.addEventListener('touchend', event => {
            const end = event.changedTouches[0];
            const valid = hit && hit.sequence === touchSequence && !hit.moved && !event.touches.length && !moved(end)
                && active === hit.chat && active.visit === hit.visit
                && !document.hidden && !button.disabled && button.isConnected
                && button.contains(document.elementFromPoint(end.clientX,end.clientY));
            hit = null;
            if (!event.cancelable || event.defaultPrevented) return;
            event.preventDefault();
            if (valid) activate();
        }, {passive:false});
    }

    function sessionEdge(event) {
        const gap = event.clientX - document.querySelector('#history').getBoundingClientRect().left;
        return view === 'contacts' && innerWidth < 860 && event.clientX >= 24 && gap >= 24 && gap <= 56
            && !(window.visualViewport?.scale > 1.01)
            && !event.target.closest('a,button,input,textarea,select,summary,pre,table,.tableWrap,img,.questionCard,.imageRail');
    }
    return {sessionEdge,say,menu,fillSheet,hold,tap,icon,path,copy,still,held:() => !!down};
})();
