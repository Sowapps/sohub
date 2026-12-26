// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// One transient view of an authorized conversation. Only the original message may accept an answer.
(() => {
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
    const close = button('×',()=>panel.close());
    close.setAttribute('aria-label',t.close);
    top.append(title,close);
    const search = element('input','');
    search.type = 'search';
    search.autocomplete = 'off';
    search.maxLength = 256;
    search.placeholder = t.threadSearch;
    search.setAttribute('aria-label',t.threadSearch);
    const tabs = element('div','','drawerTabs');
    for (const section of ['interactions','media']) {
        const tab = button(section === 'media' ? t.drawerMedia : t.drawerInteractions,()=>{
            if (!current || (current.section === section && !search.value)) return;
            search.value = '';
            select(section);
        });
        tab.dataset.section = section;
        tabs.append(tab);
    }
    const body = element('div','','drawerBody');
    const rows = element('div','','drawerRows');
    const status = element('p','');
    status.setAttribute('role','status');
    const more = button(t.more,()=>{ if (current?.cursor) void load(current); },'drawerMore');
    body.append(rows,status,more);
    panel.append(top,search,tabs,body);

    function clear() {
        clearTimeout(timer);
        clearTimeout(expiry);
        if (current) delete current.chat.drawerImages;
        current = null;
        rows.replaceChildren();
        status.textContent = '';
        more.hidden = true;
        more.disabled = false;
    }

    function select(section, delay = 0) {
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
        panel.close();
        void revealMessage(state.chat,item.id,true);
    }

    function caption(item) {
        const time = Date.parse(item.created_at);
        return Number.isFinite(time) ? date.format(time) : '';
    }

    function savedPictures(state) {
        // The authorized thread already placed this device's figures. Reuse
        // only those figures, without a new ticket or a request for a capture.
        for (const figure of [...$('#history').querySelectorAll(':scope > .screenShot')].reverse()) {
            const picture = figure.item;
            if (!picture || state.seen.has(picture.id)) continue;
            state.seen.add(picture.id);
            const tile = element('div','','drawerTile savedPicture');
            const open = button(t.localScreen+' · '+date.format(picture.at),()=>{
                if (!valid(state)) return;
                const source = document.getElementById('picture-'+picture.id);
                if (source?.item !== picture) return tile.remove();
                panel.close();
                source.querySelector('button').click();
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
            // Share the conversation's visibility, concurrency, integrity and access checks.
            attachments.show(tile,{images:[id],direction:item.direction},chat);
            const link = button(caption(item)+' ↗',()=>jump(state,item));
            link.setAttribute('aria-label',t.drawerSource+' · '+caption(item));
            tile.append(link);
            rows.append(tile);
        }
    }

    function updateBadges(state) {
        clearTimeout(expiry);
        let next = Infinity;
        const now = Date.now()+clockOffset;
        for (const {item,tag} of state.badges) {
            const until = Date.parse(item.question_until);
            let name = 'drawerPending';
            if (item.answered_by) name = 'questionAnswered';
            else if (item.contact_point_id !== state.chat.point.id || state.chat.point.archived_at) name = 'closed';
            else if (until <= now) name = 'expired';
            else if (Number.isFinite(until)) next = Math.min(next,until);
            if (tag.dataset.state !== name) {
                tag.dataset.state = name;
                tag.textContent = t[name];
            }
        }
        if (next !== Infinity) expiry = setTimeout(()=>updateBadges(state),Math.min(2147483647,next-now));
    }

    function excerpt(text,query) {
        const index = text.toLowerCase().indexOf(query.toLowerCase());
        const start = Math.max(0,index-32);
        return (start ? '…' : '')+text.slice(start,start+175)+(text.length>start+175 ? '…' : '');
    }

    function result(state,item) {
        if (!item.content || state.seen.has(item.id)) return;
        state.seen.add(item.id);
        if (state.kind === 'media') return messagePictures(state,item);
        const row = button('',()=>jump(state,item),'drawerMessage');
        const detail = element('small',caption(item));
        if (state.kind === 'interactions') {
            const question = item.content.form?.[0];
            if (!question) return;
            const plan = question.plan;
            if (plan) {
                // Latest first, even across pages. Keep independently answered decisions.
                const key = JSON.stringify([item.contact_point_id,plan.key]);
                if (!item.answered_by && state.plans.has(key)) return;
                state.plans.add(key);
            }
            if (!rows.childElementCount) {
                row.classList.add('drawerLatest');
                row.append(element('b',t.drawerLatest+' ↗'));
            }
            row.append(element('strong',plan ? plan.key+' · '+plan.title : question.label));
            const summary = plan ? plan.objective || plan.progress : item.content.text;
            if (summary && summary !== question.label) row.append(element('span',excerpt(summary,'')));
            const tag = element('b','');
            state.badges.push({item,tag});
            detail.append(' · ',tag);
        } else {
            row.append(element('span',excerpt(item.content.text || '',state.query)));
        }
        row.append(detail);
        rows.append(row);
    }

    async function load(state) {
        if (!valid(state) || state.loading) return;
        clearTimeout(timer);
        if (document.hidden || !navigator.onLine || Date.now() < retryAt) {
            status.textContent = navigator.onLine ? t.stillLoading : t.offlineMessage;
            if (navigator.onLine && !document.hidden) timer = setTimeout(()=>load(state),retryAt-Date.now()+30);
            return;
        }
        state.loading = true;
        more.disabled = true;
        status.textContent = t.loading;
        const params = new URLSearchParams({contact_point_id:state.chat.point.id,sessions:'continuous',limit:12});
        if (state.query) params.set('query',state.query);
        else params.set('category',state.section);
        if (state.cursor) params.set('cursor',state.cursor);
        const epoch = startRead();
        try {
            const page = await request('messages.list.v1?'+params);
            if (!valid(state)) return;
            if (lateRead(epoch)) {
                timer = setTimeout(()=>load(state),100);
                return;
            }
            if (state.cursor && state.scope !== page.history_scope) return select(state.section);
            state.scope = page.history_scope;
            if (!state.cursor && state.kind === 'media' && state.scope === state.chat.historyScope) savedPictures(state);
            for (const item of page.items) {
                if (item.contact_point_id === state.chat.point.id || page.history_scope) result(state,item);
            }
            updateBadges(state);
            state.failures = 0;
            state.cursor = page.next_cursor;
            more.hidden = !state.cursor;
            status.textContent = rows.childElementCount || state.cursor ? '' :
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
            timer = setTimeout(()=>load(state),Math.min(30000,1000 * 2 ** state.failures++));
        } finally {
            state.loading = false;
            if (valid(state)) more.disabled = false;
        }
    }

    opener.onclick = () => {
        if (!active || blocked || panel.open) return;
        title.textContent = active.point.name;
        search.value = '';
        panel.showModal();
        select('interactions');
    };
    search.oninput = () => { if (panel.open && active) select(current?.section || 'interactions',220); };
    panel.onclick = event => {
        if (event.target === panel && event.clientX < panel.getBoundingClientRect().left) panel.close();
    };
    function reset() {
        panel.close();
        clear();
        title.textContent = search.value = '';
    }
    panel.addEventListener('close',()=>{ if (!panel.open) reset(); });
    for (const event of ['sohub-contact','sohub-ended','sohub-suspending']) document.addEventListener(event,reset);
    function refresh() {
        if (current && valid(current) && !document.hidden && navigator.onLine) select(current.section);
    }
    document.addEventListener('visibilitychange',refresh);
    window.addEventListener('online',refresh);
})();
