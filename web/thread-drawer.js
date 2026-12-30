// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Bind the literal offer to this visit. A terminal choice is never a message,
// a numbered keystroke, or a request that the outbox may replay.
const terminalPermission = (() => {
    const receipts = new WeakMap();
    const exchange = (path,input) => terminalExchange('permission',path,input);
    const uuid = value => typeof value==='string' && /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i.test(value);
    function supported(prompt) {
        const {id,text,choices}=prompt || {};
        return uuid(id) && typeof text==='string' && text.trim() && Array.isArray(choices)
            && choices.length>=2 && choices.length<=9
            && choices.every(item=>Number.isInteger(item?.id) && item.id>=1 && item.id<=9
                && typeof item.label==='string' && item.label.trim() && !/\r|\n(?!    \S)/u.test(item.label))
            && new Set(choices.map(item=>item.id)).size===choices.length
            && new Set(choices.map(item=>item.label.trim())).size===choices.length;
    }

    async function transmit(chat,receipt,choice) {
        let queued=false;
        try {
            const result=await exchange(receipt.contact,{prompt:receipt.id,choice});
            queued=true;
            if (result.state!=='pending' || !uuid(result.ticket)) return t.permissionUncertain;
            const until=Date.now()+15000;
            let delay=400;
            while (Date.now()<until) {
                await new Promise(resolve=>setTimeout(resolve,delay));
                if (active!==chat || blocked || chat.point.id!==receipt.contact || chat.visit!==receipt.visit)
                    return t.permissionUncertain;
                const {state,observation}=await exchange('result/'+result.ticket);
                if (state==='answered') return t.permissionSent;
                if (state==='failed') return t.permissionFailed;
                if (state==='unknown') {
                    if (observation==='different') return t.permissionDifferent;
                    if (observation==='identical') return t.permissionIdentical;
                    if (observation==='successor') return t.permissionSuccessor;
                }
                if (state!=='pending') return t.permissionUncertain;
                delay=Math.min(1600,delay*2);
            }
        } catch (error) {
            if (!queued && error.status===404) return t.permissionChanged;
        }
        return t.permissionUncertain;
    }

    return (chat,root,current,background,reveal,fallback) => {
        const contact=chat.point.id, visit=chat.visit;
        const here=()=>current() && chat.point.id===contact && chat.visit===visit;
        const available=()=>here() && pendingRequest(chat) && canWrite(chat.point)
            && currentWorkState(chat)==='permission' && !document.hidden;
        const status=element('output',t.loading);
        const choices=element('fieldset','');
        const submit=element('button',t.permissionSubmit);
        submit.type='button';
        choices.hidden=submit.hidden=submit.disabled=true;
        const heading=element('strong',t.permissionTitle);
        const result=element('output','','permissionResult');
        const terminal=element('button',t.terminalCapture,'permissionTerminal');
        terminal.type='button';
        terminal.hidden=result.hidden=true;
        root.replaceChildren(result,heading,choices,submit,status,terminal);
        root.hidden=background;
        const events=new AbortController();
        const pollInterval=3000;
        const text=element('pre','');
        text.hidden=true;
        heading.after(text);
        choices.setAttribute('aria-label',t.permissionTitle);
        let timer,epoch=0,offer,closed=false,covered=false,following;
        const selected=()=>choices.querySelector('input:checked');
        function suspend(message) {
            clearTimeout(timer);
            ++epoch;
            choices.disabled=submit.disabled=true;
            status.textContent=message;
        }
        function close() {
            closed=true;
            clearTimeout(timer);
            events.abort();
        }
        function canInspect() {
            return here() && chat.authorized && !blocked && !chat.point.archived_at
                && chat.point.capabilities?.includes('terminal.capture.v1') && !!$('#terminalViewer');
        }
        terminal.onclick=()=>{
            if (closed || covered || !canInspect()) return;
            const viewer=$('#terminalViewer');
            document.dispatchEvent(new CustomEvent('sohub-permission-terminal',{detail:chat}));
            if (!viewer.open) return;
            cover(true);
            viewer.addEventListener('close',()=>cover(false),{once:true,signal:events.signal});
        };
        // Keep a receipt distinct from the current offer. Poll only the read endpoint
        // after a decision, even on a lost response or a return from the terminal.
        function showReceipt(receipt) {
            suspend('');
            if (following===receipt) {
                if (receipt.settled) waitForCheck('');
                return;
            }
            following=receipt;
            result.hidden=false;
            result.textContent=t.permissionSending;
            receipt.result.then(message=>{
                receipt.settled=true;
                if (closed || !here() || following!==receipt) return;
                result.textContent=message;
                if (!covered && !document.hidden) timer=setTimeout(()=>read(),450);
            });
        }
        function present(prompt) {
            const replaced=!!offer;
            offer=prompt;
            text.textContent=prompt.text;
            choices.replaceChildren();
            for (const item of prompt.choices) {
                const label=element('label','');
                const radio=element('input','');
                radio.type='radio';
                radio.name='terminalPermission';
                radio.value=String(item.id);
                radio.autocomplete='off';
                label.append(radio,element('bdi',item.label));
                choices.append(label);
            }
            root.hidden=text.hidden=choices.hidden=submit.hidden=false;
            reveal();
            terminal.hidden=!canInspect();
            status.textContent=replaced ? t.permissionReplaced : t.permissionChoose;
        }
        function waitForCheck(message) {
            suspend(message);
            if (!document.hidden && navigator.onLine) timer=setTimeout(()=>read(),pollInterval);
        }
        function withdraw() {
            close();
            suspend(t.permissionChanged);
            offer=null;
            text.textContent='';
            choices.replaceChildren();
            root.hidden=true;
            fallback();
        }
        // Every observation belongs to one visit and epoch. Going away cancels
        // a preflight even if it completes after the phone has returned.
        async function read(choice) {
            if (closed || covered || !here()) return;
            if (following && !following.settled) return;
            terminal.hidden=!canInspect();
            if (!available()) return waitForCheck(following ? '' : t.permissionChecking);
            const attempt=++epoch;
            clearTimeout(timer);
            let prompt;
            try {
                prompt=(await exchange(contact)).prompt;
            } catch (error) {
                if (closed || attempt!==epoch || !here()) return;
                // A missing binding and a hidden refusal can both return 404.
                if ([401,403,404].includes(error?.status)) return withdraw();
                return waitForCheck(t.permissionReconnect);
            }
            if (closed || attempt!==epoch || !here()) return;
            if (!available()) return waitForCheck(following ? '' : t.permissionChecking);
            if (following && prompt===null) {
                heading.hidden=text.hidden=choices.hidden=submit.hidden=true;
                return waitForCheck('');
            }
            if (!supported(prompt)) return withdraw();
            const same=offer?.id===prompt.id;
            if (same && JSON.stringify(offer)!==JSON.stringify(prompt)) {
                close();
                suspend(t.permissionChanged);
                return;
            }
            heading.hidden=text.hidden=choices.hidden=submit.hidden=false;
            if (!same) {
                if (following && offer?.id!==following.id) {
                    following=null;
                    result.hidden=true;
                    result.textContent='';
                }
                present(prompt);
            }
            else if (choices.disabled) status.textContent=t.permissionVerified;
            const previous=receipts.get(chat);
            if (previous?.id===prompt.id) return showReceipt(previous);
            if (same && choice!==undefined && Number(selected()?.value)===choice) {
                const receipt={contact,visit,id:offer.id};
                receipts.set(chat,receipt);
                receipt.result=transmit(chat,receipt,choice);
                showReceipt(receipt);
                return;
            }
            choices.disabled=false;
            submit.disabled=!selected();
            timer=setTimeout(()=>read(),pollInterval);
        }
        choices.onchange=()=>{
            if (closed || choices.disabled) return;
            status.textContent='';
            submit.disabled=!selected();
        };
        submit.onclick=()=>{
            if (closed || submit.disabled || !selected() || !here()) return;
            const choice=Number(selected().value);
            suspend(t.permissionChecking);
            void read(choice);
        };
        function resume() {
            if (closed || covered) return;
            suspend(t.permissionChecking);
            if (here() && !document.hidden && navigator.onLine) void read();
        }
        function cover(hidden) {
            if (closed) return;
            covered=hidden;
            if (hidden) suspend(t.permissionChecking);
            else resume();
        }
        for (const [target,event] of [[document,'visibilitychange'],[document,'resume'],[window,'offline'],[window,'online']])
            target.addEventListener(event,resume,{signal:events.signal});
        document.addEventListener('freeze',()=>suspend(t.permissionChecking),{signal:events.signal});
        return {ready:read(),close,cover};
    };
})();

// One transient view of an authorized conversation. Both entry points borrow the original card.
const threadDrawer = (() => {
    const opener = $('#openDrawer'), panel = $('#threadDrawer');
    if (!opener || !panel || !rights.includes('messages.list')) return;
    let current, timer, expiry;
    const valid = state => current === state && panel.open && state.chat === active && !blocked;
    const date = new Intl.DateTimeFormat(document.documentElement.lang, {dateStyle:'medium',timeStyle:'short'});

    function button(label, run, style) {
        const node = element('button',label,style);
        node.type = 'button';
        node.onclick = run;
        return node;
    }

    const top = element('div','','drawerHeading');
    const title = element('h2','');
    title.id = 'threadDrawerTitle';
    panel.autofocus = true;
    const close = button('',dismiss);
    close.append(touch.icon('dismiss'));
    close.setAttribute('aria-label',t.close);
    const back = button('',()=>leaveDetail(true),'drawerBack');
    back.append(touch.icon('back'));
    back.setAttribute('aria-label',t.drawerBack);
    back.hidden = true;
    top.append(back,title,close);
    const search = element('input','');
    search.type = 'search';
    search.autocomplete = 'off';
    search.maxLength = 256;
    search.placeholder = t.threadSearch;
    search.setAttribute('aria-label',t.threadSearch);
    const tabs = element('div','','drawerTabs');
    for (const section of ['interactions','media']) {
        const tab = button(section === 'media' ? t.drawerMedia : t.drawerInteractions,()=>{
            if (closing || !panel.open || !active || (current?.section === section && !search.value)) return;
            const animate = !search.value;
            search.value = '';
            select(section,0,animate);
        });
        tab.dataset.section = section;
        tabs.append(tab);
    }
    const body = element('div','','drawerBody');
    const filter = element('label',t.drawerPending,'drawerFilter');
    const pending = element('input','');
    pending.type = 'checkbox';
    pending.onchange = filterRows;
    filter.prepend(pending);
    const empty = element('p',t.drawerNoPending);
    empty.setAttribute('role','status');
    const rows = element('div','','drawerRows');
    const status = element('p','');
    status.setAttribute('role','status');
    const more = button(t.more,()=>{ if (current?.cursor) void load(current); },'drawerMore');
    const terminal = button(t.terminalOnly,()=>{
        if (!current || !valid(current) || !pendingRequest(active)) return;
        panel.close();
        $('#details').click();
    },'drawerTerminal');
    terminal.hidden = true;
    const permission = element('section','','drawerPermission');
    permission.hidden = true;
    body.append(permission,terminal,filter,rows,empty,status,more);
    // Each side can be visible during the drag. The neighboring shell uses
    // CSS placeholders only, so a tentative swipe cannot trigger a media read.
    const viewport = element('div','','drawerViewport');
    const strip = element('div','','drawerStrip');
    const sections = ['interactions','media'];
    const pages = sections.map(section=>{
        const page = element('div','','drawerPage');
        page.dataset.section = section;
        page.inert = true;
        strip.append(page);
        return page;
    });
    viewport.append(strip);
    const detail = element('div','','drawerDetail');
    const source = button(t.drawerConversation,()=>{
        if (current?.detail) jump(current,current.detail.item);
    },'drawerSource');
    detail.hidden = source.hidden = true;
    panel.append(top,search,tabs,viewport,detail,source);

    const reduced = matchMedia('(prefers-reduced-motion:reduce)');
    const history = $('#history');
    let gesture, closing, retire;
    const duration = 250;
    function position(fraction, moving = false) {
        panel.classList.toggle('drawerDrag',moving);
        panel.style.setProperty('--drawer-shade',String(1-fraction));
        panel.style.transform = 'translateX('+fraction*100+'%)';
    }
    function slide(fraction, moving = false) {
        const offset = (getComputedStyle(strip).direction === 'rtl' ? -1 : 1)*fraction*100;
        strip.classList.toggle('drawerDrag',moving);
        tabs.classList.toggle('drawerDrag',moving);
        strip.style.transform = 'translateX('+(-offset)+'%)';
        tabs.style.setProperty('--drawer-offset',offset+'%');
    }
    function discard() {
        clearTimeout(retire);
        strip.querySelector('[data-exiting]')?.remove();
    }
    function showPage(section, animate) {
        const index = sections.indexOf(section);
        discard();
        if (animate && !reduced.matches && body.parentElement && !pages[index].contains(body)) {
            // Freeze the departing view. Discard its controls with the transition.
            // Never reuse this as an authorized response.
            const leaving = body.cloneNode(true);
            leaving.dataset.exiting = '';
            leaving.inert = true;
            body.before(leaving);
            leaving.scrollTop = body.scrollTop;
            retire = setTimeout(discard,duration);
        }
        pages.forEach((page,i)=>{page.inert = i !== index;});
        if (!pages[index].contains(body)) pages[index].append(body);
        slide(index);
    }
    function open(dragging = false) {
        if (!active || blocked || panel.open || document.querySelector('dialog[open]')) return;
        stopMotion();
        title.textContent = active.point.name;
        search.value = '';
        pending.checked = false;
        position(1,true);
        panel.showModal();
        select('interactions');
        if (!dragging) {
            panel.getBoundingClientRect();
            position(0);
        }
    }
    function dismiss() {
        if (!panel.open || closing) return;
        if (reduced.matches) return panel.close();
        position(1);
        closing = setTimeout(()=>{closing = null; panel.close();},duration);
    }
    function stopMotion() {
        clearTimeout(closing);
        closing = null;
        gesture = null;
        discard();
        position(0);
        slide(0);
    }

    // Only claim a horizontal stroke after its direction is clear. Leave
    // the two system edges, vertical scrolling, text selection and links alone.
    function begin(event) {
        if (gesture) return finish(event,true);
        if (!active || blocked || closing || !event.isPrimary || event.button !== 0
            || event.clientX < 24 || event.clientX > innerWidth-24) return;
        const target = event.target;
        let area;
        if (history.contains(target)) {
            const gap = history.getBoundingClientRect().right-event.clientX;
            if (event.pointerType==='mouse' || gap < 24 || gap > 84 || document.querySelector('dialog[open]')
                || target.closest('a,button,input,textarea,select,summary,pre,table,.tableWrap,img,.questionCard,.imageRail')) return;
            area = 'open';
        } else if (panel.open && target.closest('.drawerHeading') === top && !target.closest('button')) {
            area = 'close';
        } else if (panel.open && current && !search.value.trim() && (tabs.contains(target) || body.contains(target))
            && !target.closest('a,input,select,textarea,.drawerTile,.drawerMore')) {
            area = 'switch';
        } else return;
        gesture = {area, id:event.pointerId, chat:active, x:event.clientX, y:event.clientY,
            last:event.clientX, time:event.timeStamp, velocity:0};
    }
    function move(event) {
        const g = gesture;
        if (!g || g.id !== event.pointerId) return;
        const dx = event.clientX-g.x, dy = Math.abs(event.clientY-g.y);
        if (!g.mode) {
            if (Math.max(Math.abs(dx),dy)<9) return;
            if (Math.abs(dx)<1.6*dy || (g.area==='open' && dx>0) || (g.area==='close' && dx<0)
                || active !== g.chat || blocked || document.querySelector('dialog[open]:not(#threadDrawer)')) {
                releaseGesture();
                return;
            }
            g.mode = g.area;
            g.sign = Math.sign(dx);
            if (g.mode === 'switch') {
                if (!current || search.value.trim()) return releaseGesture();
                g.from = sections.indexOf(current.section);
                g.to = g.from-g.sign*(getComputedStyle(strip).direction === 'rtl' ? -1 : 1);
                if (!pages[g.to]) {
                    if (dx<0) return releaseGesture();
                    g.mode = 'close';
                }
            }
            if (g.mode==='open') {
                open(true);
                gesture = g;
            }
            if (!panel.open) return releaseGesture();
            panel.setPointerCapture(g.id);
            g.width = (g.mode==='switch' ? strip : panel).offsetWidth;
        }
        const elapsed = event.timeStamp-g.time;
        if (elapsed>0) g.velocity = (event.clientX-g.last)*g.sign/elapsed;
        g.last = event.clientX;
        g.time = event.timeStamp;
        g.progress = Math.min(1,Math.max(0,dx*g.sign/g.width));
        if (g.mode==='switch') slide(g.from+(g.to-g.from)*g.progress,true);
        else position(g.mode==='open' ? 1-g.progress : g.progress,true);
    }
    function releaseGesture() {
        const pending = gesture?.refresh;
        gesture = null;
        // A tab change issues its own read. Resume only the unchanged view.
        if (pending) queueMicrotask(()=>{ if (pending===current) refresh(); });
    }
    function finish(event, cancel = false) {
        const g = gesture;
        if (!g || (!cancel && event.pointerId!==g.id)) return;
        releaseGesture();
        if (!g.mode || !panel.open) return;
        const speed = event.timeStamp-g.time<90 ? g.velocity : 0;
        const commit = !cancel && event.type==='pointerup' && speed>-.45
            && (g.progress>=.4 || (g.progress*g.width>=30 && speed>.5));
        if (g.mode==='switch') {
            if (commit && current && valid(current) && !search.value.trim()) select(sections[g.to],0,true);
            else slide(g.from);
        } else if ((g.mode==='open')===commit) position(0);
        else dismiss();
    }
    document.addEventListener('pointerdown',begin);
    document.addEventListener('pointermove',move);
    for (const event of ['pointerup','pointercancel']) document.addEventListener(event,e=>finish(e));
    panel.addEventListener('lostpointercapture',event=>{ if (event.target===panel) finish(event); });
    window.addEventListener('blur',event=>finish(event,true));

    function clear() {
        leaveDetail(false);
        clearTimeout(timer);
        clearTimeout(expiry);
        clearTimeout(current?.recheck);
        current?.permission?.close();
        permission.hidden=true;
        permission.replaceChildren();
        if (current) delete current.chat.drawerImages;
        current = null;
        terminal.hidden = filter.hidden = empty.hidden = true;
        rows.replaceChildren();
        status.textContent = '';
        more.hidden = true;
        more.disabled = false;
    }

    function select(section, delay = 0, animate = false) {
        showPage(section,animate);
        clear();
        body.scrollTop = 0;
        const query = search.value.trim();
        const kind = query ? 'search' : section;
        for (const tab of tabs.children) tab.setAttribute('aria-pressed',String(tab.dataset.section === kind));
        rows.classList.toggle('drawerGallery',kind === 'media');
        const state = current = {
            chat:active, section, kind, query, seen:new Set(), plans:new Set(), badges:[], failures:0
        };
        status.textContent = t.loading;
        timer = setTimeout(()=>load(state),delay);
    }

    function jump(state,item) {
        if (!valid(state)) return;
        leaveDetail(false);
        panel.close();
        void revealMessage(state.chat,item.id,true);
    }

    function showDetail(state,item,trigger) {
        if (!valid(state) || state.detail || closing) return;
        state.permission?.cover(true);
        const page = state.detail = {item,trigger,position:body.scrollTop};
        viewport.hidden = tabs.hidden = search.hidden = true;
        detail.hidden = source.hidden = back.hidden = false;
        const time = Date.parse(item.acceptedAt);
        if (Number.isFinite(time)) detail.append(element('small',date.format(time)));
        if (item.form) page.restore = questionBoard.review(state.chat,item,detail);
        if (item.text && (!page.restore || item.caption || !item.form[0].plan)) {
            detail.insertBefore(messageView.formatted(item,state.chat),detail.querySelector('.questionCard'));
        }
        const group = !item.form && messageView.actions(item.actions);
        if (group) detail.append(group);
        detail.scrollTop = 0;
        panel.focus({preventScroll:true});
    }

    function leaveDetail(restoreFocus) {
        const page = current?.detail;
        if (!page) return;
        delete current.detail;
        const decision = detail.querySelector('.questionCard')?.dataset.state;
        page.restore?.();
        detail.replaceChildren();
        detail.hidden = source.hidden = back.hidden = true;
        viewport.hidden = tabs.hidden = search.hidden = false;
        if (restoreFocus) {
            current.permission?.cover(false);
            const badge = current.badges.find(({item})=>item.id===page.item.id);
            if (badge) {
                if (decision === 'answered') badge.answered = true;
                if (decision === 'closed' || decision === 'handled') badge.item.resolution = decision;
                if (decision === 'aside') badge.item.superseded = true;
            }
            updateBadges(current);
            if (current.dirty) schedule(current);
            body.scrollTop = page.position;
            const target = page.trigger?.isConnected ? page.trigger : close;
            if (target.hidden) pending.focus();
            else target.focus({preventScroll:true});
        }
    }

    function caption(item) {
        const time = Date.parse(item.created_at);
        return Number.isFinite(time) ? date.format(time) : '';
    }

    document.addEventListener('sohub-picture-expired',event=>{
        for (const tile of rows.querySelectorAll('.savedPicture')) {
            if (tile.dataset.picture===event.detail) tile.remove();
        }
    });
    async function savedPictures(state) {
        const album = () => pictures.album(state.chat,!!state.scope && state.scope===state.chat.historyScope);
        const stored = await album();
        if (!valid(state)) return;
        for (const picture of stored) {
            if (!picture || state.seen.has(picture.id)) continue;
            state.seen.add(picture.id);
            const tile = element('div','','drawerTile savedPicture');
            tile.dataset.time = String(picture.at);
            tile.dataset.picture=picture.id;
            const open = button(t.localScreen+' · '+date.format(picture.at),async ()=>{
                if (!(await album()).includes(picture)) return tile.remove();
                if (!valid(state)) return;
                panel.close();
                document.dispatchEvent(new CustomEvent('sohub-picture',{detail:picture}));
            });
            const image = new Image();
            image.alt = '';
            image.loading = 'lazy';
            image.src = pictures.source(picture);
            open.prepend(image);
            tile.append(open);
            rows.append(tile);
        }
    }

    function messagePictures(state,item) {
        const chat = state.chat;
        if (item.contact_point_id !== chat.point.id || item.direction !== 'outgoing' || chat.point.archived_at) return;
        for (const id of item.content.images || []) {
            if (!/^[a-f0-9-]{36}$/.test(id)) continue;
            (chat.drawerImages ??= new Set()).add(id);
            const tile = element('div','','drawerTile');
            tile.dataset.time = String(Date.parse(item.created_at) || 0);
            // Share the conversation's visibility, concurrency, integrity and access checks.
            attachments.show(tile,{images:[id],direction:item.direction},chat);
            const link = button(caption(item)+' ↗',()=>jump(state,item));
            link.setAttribute('aria-label',t.drawerSource+' · '+caption(item));
            tile.append(link);
            rows.append(tile);
        }
    }

    // Keep the original order, pagination and card instances. A later page
    // can still contain an older question, even when this one has none.
    function filterRows() {
        if (current?.kind !== 'interactions') return;
        filter.hidden = !rows.childElementCount;
        let visible = false;
        for (const row of rows.children) {
            const hide = pending.checked && !row.querySelector('[data-state=drawerPending]');
            if (hide && document.activeElement === row) pending.focus();
            row.toggleAttribute('hidden',hide);
            if (!hide) visible = true;
        }
        empty.hidden = filter.hidden || visible || !permission.hidden;
    }

    function updateBadges(state) {
        clearTimeout(expiry);
        let next = Infinity;
        const now = Date.now()+clockOffset;
        for (const {item,tag,answered} of state.badges) {
            const until = Date.parse(item.question_until);
            let name = 'drawerPending';
            const resolution = item.resolution || state.chat.history.find(row=>row.id === item.id)?.resolution;
            if (item.content?.form?.[0]?.plan?.preview) name = 'planPreview';
            else if (resolution) name = resolution === 'handled' ? 'interactionHandled' : 'interactionClosed';
            else if (item.answered_by || answered) name = 'questionAnswered';
            else if (item.superseded) name = item.content.form[0].action ? 'actionAside' : 'planAside';
            else if (item.contact_point_id !== state.chat.point.id || state.chat.point.archived_at) name = 'closed';
            else if (until <= now) name = 'expired';
            else if (Number.isFinite(until)) next = Math.min(next,until);
            if (tag.dataset.state !== name) {
                tag.dataset.state = name;
                tag.textContent = t[name];
            }
        }
        filterRows();
        if (next !== Infinity) expiry = setTimeout(()=>updateBadges(state),Math.min(2147483647,next-now));
    }

    function excerpt(text,query) {
        const index = text.toLowerCase().indexOf(query.toLowerCase());
        const start = Math.max(0,index-32);
        return (start ? '…' : '')+text.slice(start,start+175)+(text.length>start+175 ? '…' : '');
    }

    async function checkPermission(state,background=false) {
        const {chat}=state;
        const reveal=()=>{
            terminal.hidden=empty.hidden=true;
            if (status.textContent===t.drawerNoInteractions) status.textContent='';
        };
        const fallback=()=>{
            if (!valid(state)) return;
            state.permission=null;
            state.retryPermission=Date.now()+3000;
            terminal.hidden=!pendingRequest(chat);
        };
        state.permission ??= terminalPermission(chat,permission,()=>valid(state) && !closing,background,reveal,fallback);
        const control=state.permission;
        await control.ready;
        if (control!==state.permission) return false;
        if (valid(state) && !permission.hidden) reveal();
        return true;
    }

    // A native request may arrive after an empty interactions page, with no
    // change to the message list. Reuse the existing activity freshness tick.
    document.addEventListener('sohub-permission-sample',()=>{
        const state=current;
        if (!state || !valid(state) || state.kind!=='interactions' || !state.first || state.permission
            || state.loading || state.detail || closing || gesture || document.hidden || !navigator.onLine
            || Date.now()<state.retryPermission || !canWrite(state.chat.point)
            || (state.chat.historyScope && state.scope!==state.chat.historyScope)) return;
        void checkPermission(state,true);
    });

    // Reuse the authorized first interactions page. Never choose between
    // multiple live requests, or interpret the visible terminal text.
    async function resolvePage(state,page) {
        if (state.kind!=='interactions' || state.cursor || state.detail || closing) return;
        const chat=state.chat;
        const resolve=state.resolve;
        delete state.resolve;
        terminal.hidden=true;
        if (page.archived_at || !pendingRequest(chat) || (chat.historyScope && page.history_scope!==chat.historyScope)) return;
        if (currentWorkState(chat)==='permission' && canWrite(chat.point)) {
            status.textContent='';
            if (await checkPermission(state) || !valid(state) || state.detail || closing
                || !pendingRequest(chat) || currentWorkState(chat)!=='permission') return;
        }
        const candidates=historyRows(chat,page).filter(item=>questionBoard.pendingChoice(chat,item));
        const job=chat.ongoing;
        const clientWaiting=['permission','question'].includes(currentWorkState(chat));
        const matches=candidates.filter(item=>item.replyTo ? job && [job.id,job.report_id].includes(item.replyTo) : clientWaiting);
        terminal.hidden=matches.length>0 || !clientWaiting;
        if (!resolve || resolve.visit!==chat.visit || matches.length!==1 || page.next_cursor) return;
        if ([job,page.ongoing].some(work=>work?.id!==resolve.job || work?.report_id!==resolve.report)) return;
        const item=matches[0];
        const row=Array.from(rows.children).find(node=>node.dataset.message===item.id);
        if (row) showDetail(state,item,row);
    }

    function result(state,item) {
        if (!item.content || state.seen.has(item.id)) return;
        state.seen.add(item.id);
        if (state.kind === 'media') return messagePictures(state,item);
        const [entry] = historyRows(state.chat,{items:[item],history_scope:state.scope});
        if (!entry) return;
        // A shortcut may already be showing this card when the list confirms its final state.
        if (state.detail?.item.id === entry.id && (entry.resolution || entry.answeredBy || entry.superseded)) {
            questionBoard.card(state.chat,entry);
        }
        const row = button('',()=>showDetail(state,entry,row),'drawerMessage');
        row.dataset.message = item.id;
        const detail = element('small',caption(item));
        if (entry.task && window.SoHubActions) {
            const task = entry.task, service = window.SoHubActions;
            const key = 'task:' + task.id;
            if (state.seen.has(key)) return;
            state.seen.add(key);
            const badge = element('span',service.label(task));
            row.append(element('strong',service.title(task)),badge);
            if (!entry.earlier && service.available(state.chat)) {
                row.dataset.taskSource = item.id;
                row.onclick = ()=>service.open(state.chat,task,row);
                if (task.state==='question') state.badges.push({item:{...item,question_until:task.expires_at},tag:badge});
            }
        } else if (state.kind === 'interactions' || item.content.form || item.content.actions) {
            const question = item.content.form?.[0];
            const actions = item.content.actions;
            if (!question && !messageView.actions(actions)) return;
            const plan = question?.plan;
            if (plan && state.kind === 'interactions') {
                // Latest first, even across pages. Keep independently answered decisions.
                const key = JSON.stringify([item.contact_point_id,plan.key]);
                if (!item.answered_by && !item.resolution && state.plans.has(key)) return;
                state.plans.add(key);
            }
            if (!rows.childElementCount && state.kind === 'interactions') {
                row.classList.add('drawerLatest');
                row.append(element('b',t.drawerLatest+' ↗'));
            }
            const label = question?.label || actions.items.map(action=>action.label).join(' · ');
            row.append(element('strong',plan ? questionBoard.title(plan) : label));
            const summary = plan ? plan.objective || plan.progress : item.content.text;
            if (summary && summary !== label) row.append(element('span',excerpt(summary,state.query)));
            if (question) {
                const tag = element('b','');
                state.badges.push({item,tag});
                detail.append(' · ',tag);
            }
        } else {
            const text = questionBoard.summary(entry,state.chat.history) || item.content.text || '';
            row.append(element('span',excerpt(text,state.query)));
        }
        row.append(detail);
        rows.append(row);
    }

    // A delivery may become readable after the drawer's first request.
    // Wait for the receipt, keep the old list visible, and do not move a
    // reader looking at an older page, an open form or a search result.
    const signature = page => JSON.stringify([page.history_scope,page.archived_at,page.items,page.next_cursor]);
    function schedule(state) {
        if (!state || !valid(state) || state.kind !== 'interactions') return;
        state.dirty = true;
        if (state.recheck || state.detail || state.loading || document.hidden || !navigator.onLine || body.scrollTop>0) return;
        state.recheck = setTimeout(()=>{
            state.recheck = null;
            if (valid(state) && !state.detail && !state.loading && !body.scrollTop && !gesture && !closing) {
                void load(state,true);
            }
        },250);
    }
    for (const event of ['sohub-local-read','sohub-other-read']) {
        document.addEventListener(event,()=>schedule(current));
    }
    body.addEventListener('scroll',()=>{ if (current?.dirty) schedule(current); });
    async function load(state, checking = false) {
        if (!valid(state) || state.loading) return;
        clearTimeout(timer);
        if (document.hidden || !navigator.onLine || Date.now() < retryAt) {
            status.textContent = navigator.onLine ? t.stillLoading : t.offlineMessage;
            if (navigator.onLine && !document.hidden) timer = setTimeout(()=>load(state,checking),retryAt-Date.now()+30);
            return;
        }
        state.loading = true;
        if (checking) state.dirty = false;
        more.disabled = true;
        if (!checking) status.textContent = t.loading;
        const params = new URLSearchParams({contact_point_id:state.chat.point.id,sessions:'continuous',limit:12});
        if (state.query) params.set('query',state.query);
        else params.set('category',state.section);
        if (!checking && state.cursor) params.set('cursor',state.cursor);
        const epoch = startRead();
        try {
            const page = await request('messages.list.v1?'+params);
            if (!valid(state)) return;
            if (lateRead(epoch)) {
                timer = setTimeout(()=>load(state,checking),100);
                return;
            }
            if (checking) {
                if (state.permission && state.scope!==page.history_scope) return select(state.section);
                if (state.detail || body.scrollTop || gesture || closing) {
                    state.dirty = true;
                    return;
                }
                if (state.first === signature(page)) {
                    state.failures = 0;
                    if (rows.childElementCount || state.cursor || !permission.hidden) status.textContent = '';
                    else status.textContent = t.drawerNoInteractions;
                    return;
                }
                const focused = rows.querySelector(':focus')?.dataset.message;
                rows.replaceChildren();
                state.seen.clear();
                state.plans.clear();
                state.badges.length = 0;
                state.cursor = null;
                state.focus = focused;
            }
            if (!state.cursor && state.kind === 'interactions') state.first = signature(page);
            if (state.cursor && state.scope !== page.history_scope) return select(state.section);
            state.scope = page.history_scope;
            if (!state.cursor && state.kind === 'media') await savedPictures(state);
            if (!valid(state)) return;
            for (const item of page.items) {
                if (item.contact_point_id === state.chat.point.id || page.history_scope) result(state,item);
            }
            if (state.kind === 'media') {
                // Timestamps cross two sources and pagination boundaries. Preserve the order of siblings.
                const tiles = Array.from(rows.children).sort((a,b)=>Number(b.dataset.time)-Number(a.dataset.time));
                tiles.forEach((tile,i)=>{
                    if (rows.children[i] !== tile) rows.insertBefore(tile,rows.children[i]);
                });
            }
            updateBadges(state);
            await resolvePage(state,page);
            if (!valid(state)) return;
            if (state.focus) {
                Array.from(rows.children).find(row=>row.dataset.message===state.focus)?.focus({preventScroll:true});
                state.focus = null;
            }
            state.failures = 0;
            state.cursor = page.next_cursor;
            more.hidden = !state.cursor;
            status.textContent = rows.childElementCount || state.cursor || !permission.hidden ? '' :
                state.query ? t.blank : state.kind === 'media' ? t.drawerNoMedia : t.drawerNoInteractions;
        } catch (error) {
            if (!valid(state)) return;
            if (error.status >= 400 && error.status < 500 && error.status !== 429) {
                if (state.cursor && error.status === 400) return select(state.section);
                clear();
                status.textContent = t.sourceMissing;
                return;
            }
            status.textContent = t.stillLoading;
            timer = setTimeout(()=>load(state,checking),Math.min(30000,1000 * 2 ** state.failures++));
        } finally {
            state.loading = false;
            if (valid(state)) {
                more.disabled = false;
                if (state.dirty) schedule(state);
            }
        }
    }

    touch.tap(opener, () => open());
    search.oninput = () => { if (panel.open && active) select(current?.section || 'interactions',220); };
    panel.onclick = event => {
        if (event.target === panel && event.clientX < panel.getBoundingClientRect().left) dismiss();
    };
    function reset() {
        stopMotion();
        panel.close();
        clear();
        title.textContent = search.value = '';
    }
    panel.addEventListener('close',()=>{ if (!panel.open) reset(); });
    for (const event of ['sohub-contact','sohub-ended','sohub-suspending']) document.addEventListener(event,reset);
    function refresh() {
        if (document.hidden && gesture) finish({type:'cancel'},true);
        if (!current || !valid(current) || document.hidden || closing || !navigator.onLine) return;
        if (current.detail) return questionRefresh(current.chat);
        // A visibility change must not destroy the live decision or its receipt.
        // Refresh the surrounding list independently of the prompt check.
        if (current.permission && current.first) return schedule(current);
        if (gesture) gesture.refresh = current;
        else select(current.section);
    }
    document.addEventListener('visibilitychange',refresh);
    window.addEventListener('online',refresh);
    return {
        resolve(chat) {
            if (chat!==active || panel.open || document.querySelector('dialog[open]')) return;
            open();
            if (current) current.resolve={job:chat.ongoing?.id,report:chat.ongoing?.report_id,visit:chat.visit};
        },
        review(chat,item) {
            if (chat !== active || panel.open) return;
            open();
            if (current) showDetail(current,item);
        }
    };
})();

// Borrow the live directory, including its search and archive state. Never copy
// rows into a second cache that could outlive a permission change.
(() => {
    const log = $('#history'), list = $('#directory');
    if (!log || !list || !rights.includes('messages.list')) return;
    const panel = document.createElement('dialog');
    panel.id = 'sessionDrawer';
    panel.autofocus = true;
    panel.setAttribute('aria-labelledby','title');
    panel.setAttribute('closedby','any');
    const close = element('button','');
    close.type = 'button';
    close.setAttribute('aria-label',t.close);
    close.append(touch.icon('dismiss'));
    const home = list.parentElement, next = list.nextSibling;
    home.append(panel);

    let drag;
    function restore() {
        drag = null;
        if (!panel.contains(list)) return;
        close.remove();
        list.hidden = !!active;
        home.insertBefore(list,next);
        panel.style.transform = '';
        panel.classList.remove('drawerDrag');
    }
    function dismiss() {
        panel.close();
        restore();
    }
    close.onclick = dismiss;
    panel.addEventListener('close',() => { if (!panel.open) restore(); });
    for (const name of ['sohub-ended','sohub-suspending','sohub-navigating']) {
        document.addEventListener(name,dismiss);
    }

    function begin(event) {
        if (drag) return dismiss();
        if (!active || blocked || view !== 'contacts' || event.button || !event.isPrimary
            || event.pointerType !== 'touch' || !log.contains(event.target) || !touch.sessionEdge(event)
            || document.querySelector('dialog[open]')) return;
        drag = {id:event.pointerId, x:event.clientX, y:event.clientY, chat:active};
    }
    function move(event) {
        if (!drag || drag.id !== event.pointerId) return;
        const dx = event.clientX-drag.x, dy = Math.abs(event.clientY-drag.y);
        if (blocked || active !== drag.chat || document.querySelector('dialog[open]:not(#sessionDrawer)')) return dismiss();
        if (!panel.open) {
            if (Math.max(Math.abs(dx),dy)<9) return;
            if (dx<1.6*dy) return dismiss();
            // Keep the initiating element’s implicit touch capture through the modal transition.
            panel.classList.add('drawerDrag');
            panel.append(list);
            list.querySelector('.heading').append(close);
            list.hidden = false;
            panel.showModal();
        }
        panel.style.transform = 'translateX('+Math.min(0,dx-panel.offsetWidth)+'px)';
    }
    function finish(event) {
        if (!drag || drag.id !== event.pointerId) return;
        if (event.type !== 'pointerup' || !panel.open || event.clientX-drag.x < 64) return dismiss();
        drag = null;
        panel.classList.remove('drawerDrag');
        panel.style.transform = '';
        void load(false,true,directoryPages);
    }
    document.addEventListener('pointerdown',begin,true);
    document.addEventListener('pointermove',move,true);
    for (const name of ['pointerup','pointercancel']) {
        document.addEventListener(name,finish,true);
    }
})();
