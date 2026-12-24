// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Parse only supported text constructs. No HTML parser, external media or executable markup.
const messageView = (() => {
    const raw = new WeakMap();
    const controls = /[\u0000-\u0020\u007f-\u009f\u202a-\u202e\u2066-\u2069\\]/u;
    function anchor(url, label) {
        try {
            const target = new URL(url);
            if (!/^https?:\/\//i.test(url) || controls.test(url) || target.username || target.password) return null;
            const a = element('a', label);
            a.href = target.href;
            a.title = target.href;
            a.target = '_blank';
            a.rel = 'noopener noreferrer';
            return a;
        } catch { return null; }
    }

    function inline(node, value, plain = false) {
        const bare = /https?:\/\/[^\s<>"'`]+/ig;
        const tokens = /\[([^\]\n]{1,512})\]\((https?:\/\/[^\s<>"()]+)\)|`([^`\n]+)`|\*\*([^*\n]+)\*\*|\*([^*\n]+)\*|https?:\/\/[^\s<>"'`]+/ig;
        let offset = 0;
        for (const match of value.matchAll(plain ? bare : tokens)) {
            const [text, label, href, code, strong, emphasis] = match;
            node.append(value.slice(offset, match.index));
            if (label) node.append(anchor(href, label) || text);
            else if (code) node.append(element('code', code));
            else if (strong) node.append(element('strong', strong));
            else if (emphasis) node.append(element('em', emphasis));
            else {
                let url = text.replace(/[.,!?;:…\]}»]+$/u, '');
                let extra = (url.match(/\)/g)?.length || 0) - (url.match(/\(/g)?.length || 0);
                while (extra-- > 0 && url.endsWith(')')) url = url.slice(0, -1);
                node.append(anchor(url, url) || url, text.slice(url.length));
            }
            offset = match.index + text.length;
        }
        node.append(value.slice(offset));
    }

    function cells(row) {
        return row.trim().replace(/^\||\|$/g, '').split('|').map(value => value.trim());
    }
    function render(body, text, source) {
        body.replaceChildren();
        body.classList.toggle('source', source);
        if (source) {
            const p = element('p','');
            inline(p, text, true);
            body.append(p);
            return;
        }
        const lines = text.replace(/\r\n?/g,'\n').split('\n');
        let paragraph = [], list;
        function flush() {
            if (paragraph.length) {
                const p = element('p','');
                inline(p, paragraph.join('\n'));
                body.append(p);
                paragraph = [];
            }
        }
        for (let i=0; i<lines.length; i++) {
            const line = lines[i];
            const title = /^(#{1,6})\s+(.+)$/.exec(line);
            const bullet = /^\s*(?:[-*+]|(\d{1,6})[.)])\s+(.+)$/.exec(line);
            if (!bullet) list = null;
            if (/^\s*```/.test(line)) {
                flush();
                const block = element('pre','');
                const start = ++i;
                while (i<lines.length && !/^\s*```\s*$/.test(lines[i])) i++;
                block.append(element('code', lines.slice(start,i).join('\n')));
                block.tabIndex = 0;
                body.append(block);
            } else if (line.includes('|') && lines[i+1]?.includes('|') &&
                cells(line).length === cells(lines[i+1]).length &&
                cells(lines[i+1]).every(s=>/^:?-+:?$/.test(s))) {
                flush();
                const wrap = element('div','','tableWrap');
                wrap.tabIndex = 0;
                const table = element('table','');
                function row(values, type) {
                    const tr = table.insertRow();
                    for (const value of values) {
                        const cell = element(type,'');
                        inline(cell,value);
                        tr.append(cell);
                    }
                }
                row(cells(line),'th');
                i++;
                while (lines[i+1]?.includes('|')) row(cells(lines[++i]),'td');
                wrap.append(table);
                body.append(wrap);
            } else if (title || /^> /.test(line)) {
                flush();
                const part = element(title ? 'h3' : 'blockquote','');
                inline(part,title ? title[2] : line.slice(2));
                body.append(part);
            } else if (bullet) {
                flush();
                const tag = bullet[1] ? 'ol' : 'ul';
                if (list?.localName !== tag) {
                    list = element(tag,'');
                    if (bullet[1]) list.start = Number(bullet[1]);
                    body.append(list);
                }
                const li = element('li','');
                inline(li,bullet[2]);
                list.append(li);
            } else if (!line.trim()) flush();
            else paragraph.push(line);
        }
        flush();
    }

    function show(item, chat, bubble, body, point) {
        const dialog = $('#messageOptions');
        if (active !== chat || dialog.open || !bubble.isConnected) return;
        const choices = raw.get(chat);
        const heading = element('div','','messageTitle');
        const date = stamp => new Date(stamp).toLocaleString(document.documentElement.lang,
            {year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',second:'2-digit'});
        const time = element('time',item.acceptedAt ? date(item.acceptedAt) : t.message);
        if (item.acceptedAt) time.dateTime = item.acceptedAt;
        heading.append(time);
        const close = element('button','×');
        close.type = 'button';
        close.setAttribute('aria-label',t.close);
        close.onclick = () => dialog.close();
        heading.append(close);
        dialog.replaceChildren(heading);
        const icons = {
            info:'M12 3a9 9 0 1 1 0 18 9 9 0 1 1 0-18M12 11v6M12 7v1',
            reply:'M9 5l-6 6 6 6M3 11h11a6 6 0 0 1 6 6v2',
            source:'m8 6-6 6 6 6m8-12 6 6-6 6M14 4l-4 16',
            copy:'M8 5H5v16h14V5h-3M8 3h8v4H8zM9 12h6m-6 4h4',
        };
        const action = (label, run, icon = 'source') => {
            const button = element('button',label);
            button.type = 'button';
            const svg = document.createElementNS('http://www.w3.org/2000/svg','svg');
            svg.setAttribute('viewBox','0 0 24 24');
            svg.setAttribute('aria-hidden','true');
            const path = document.createElementNS(svg.namespaceURI,'path');
            path.setAttribute('d',icons[icon]);
            svg.append(path);
            button.prepend(svg);
            button.onclick = run;
            dialog.append(button);
        };
        if (canReply(chat,item)) action(t.reply, () => {
            dialog.close();
            selectReply(chat,item);
        },'reply');
        action(choices.has(item.id) ? t.showMarkdown : t.showSource, () => {
            if (choices.has(item.id)) choices.delete(item.id);
            else choices.add(item.id);
            dialog.close();
            const row = $('#history').querySelectorAll(':scope > article')[active.history.findIndex(other => other.id === item.id)];
            const target = row?.querySelector('.messageBody');
            if (target) {
                render(target,item.text,choices.has(item.id));
                row.focus({preventScroll:true});
                row.scrollIntoView({block:'nearest'});
            }
        });
        async function copy(source) {
            const formatted = element('div','');
            render(formatted,item.text,false);
            const value = source ? item.text : [...formatted.children].map(node =>
                node.querySelector('table') ? [...node.querySelectorAll('tr')].map(tr =>
                    [...tr.cells].map(cell=>cell.textContent).join('\t')).join('\n') :
                node.matches('ol,ul') ? [...node.children].map(li=>li.textContent).join('\n') :
                node.textContent).join('\n');
            try {
                await navigator.clipboard.writeText(value);
                if (dialog.open) dialog.close();
            } catch {
                if (!dialog.open || active !== chat) return;
                const area = element('textarea','');
                area.readOnly = true;
                area.value = value;
                area.setAttribute('aria-label',t.copyHint);
                dialog.replaceChildren(heading,element('p',t.copyHint),area);
                area.focus();
                area.select();
            }
        }
        action(t.copyText, () => copy(false),'copy');
        action(t.copySource, () => copy(true));
        action(t.messageInfo,()=>{
            const info = element('dl','');
            const add = (name,value) => info.append(element('dt',name),element('dd',value));
            const incoming = item.direction === 'incoming' && item.observed !== 'local';
            add(t.fromLabel,incoming ? chat.point.name : t.outgoing);
            add(t.toLabel,incoming ? t.outgoing : chat.point.name);
            if (item.acceptedAt) add(t.registeredAt,date(item.acceptedAt));
            if (item.transmittedAt) add(t.submittedAt,date(item.transmittedAt));
            if (item.queuedAt) add(t.clientQueue,date(item.queuedAt));
            if (item.startedAt) add(t.clientStarted,date(item.startedAt));
            if (item.withheldAt) add(t.replyWithheld,date(item.withheldAt));
            if (item.receivedAt) add(t.confirmedAt,date(item.receivedAt));
            add(t.deliveryState,deliveryLabel(item, chat));
            add(t.messageId,item.id);
            dialog.replaceChildren(heading,info);
            action(t.copyId,async()=>{
                try { await navigator.clipboard.writeText(item.id); dialog.close(); }
                catch {
                    const field = element('textarea','');
                    field.value = item.id;
                    field.readOnly = true;
                    field.setAttribute('aria-label',t.copyId);
                    dialog.replaceChildren(heading,field);
                    field.select();
                }
            },'copy');
            if (dialog.style.top) dialog.style.top = Math.max(8,Math.min(parseFloat(dialog.style.top),innerHeight-dialog.offsetHeight-8))+'px';
            close.focus({preventScroll:true});
        },'info');
        dialog.style.left = dialog.style.top = '';
        dialog.showModal();
        dialog.onclick = event => {
            if (event.target !== dialog) return;
            const r = dialog.getBoundingClientRect();
            if (event.clientX<r.left || event.clientX>r.right || event.clientY<r.top || event.clientY>r.bottom) dialog.close();
        };
        if (matchMedia('(min-width:860px)').matches) {
            const rect = body.getBoundingClientRect();
            const x = point?.x ?? rect.left, y = point?.y ?? rect.bottom;
            dialog.style.left = Math.max(8,Math.min(innerWidth-dialog.offsetWidth-8,x))+'px';
            dialog.style.top = Math.max(8,Math.min(innerHeight-dialog.offsetHeight-8,y))+'px';
        }
    }

    const view = (bubble,item,chat) => {
        if (typeof item.text !== 'string' || !item.id) return;
        if (!raw.has(chat)) raw.set(chat,new Set());
        const body = element('div','','messageBody');
        render(body,item.text,raw.get(chat).has(item.id));
        bubble.querySelector(':scope > p').replaceWith(body);
        bubble.tabIndex = 0;
        bubble.setAttribute('aria-haspopup','dialog');
        const more = element('button','⋯','bubbleOptions');
        more.type = 'button';
        more.setAttribute('aria-label', t.messageOptions);
        more.setAttribute('aria-haspopup','dialog');
        more.onclick = event => show(item,chat,bubble,body,event);
        bubble.append(more);
        let timer, held = false, x, y, swipe = null;
        function reset() {
            swipe = null;
            bubble.classList.remove('replyReady');
            bubble.style.removeProperty('--drag');
        }
        const stop = () => clearTimeout(timer);
        bubble.addEventListener('contextmenu', event => {
            if (event.target.closest('a,button,.questionCard')) return;
            reset();
            event.preventDefault();
            stop();
            if (event.pointerType === 'touch') held=true;
            show(item,chat,bubble,body,event);
        });
        bubble.addEventListener('keydown', event => {
            if (event.target !== bubble) return;
            if (event.key === 'Enter' || event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10')) {
                event.preventDefault();
                show(item,chat,bubble,body);
            }
        });
        bubble.addEventListener('pointerdown', event => {
            stop();
            reset();
            held=false;
            if (!event.isPrimary || event.pointerType === 'mouse' || event.target.closest('a,button,.questionCard')) return;
            x=event.clientX; y=event.clientY;
            if (event.pointerType === 'touch' && canReply(chat,item)
                && !event.target.closest('pre,table,.tableWrap,img')) swipe = event.pointerId;
            timer = setTimeout(()=>{reset(); held=true; show(item,chat,bubble,body);},500);
        });
        bubble.addEventListener('pointermove', e=>{
            const dx=e.clientX-x, dy=Math.abs(e.clientY-y);
            if (Math.hypot(dx,dy)<=8) return;
            stop();
            if (e.pointerId !== swipe) return;
            if (dx <= 2*dy) return reset();
            bubble.style.setProperty('--drag', Math.min(20,dx/3)+'px');
            bubble.classList.toggle('replyReady',dx>=60);
        });
        bubble.addEventListener('pointerup', e=>{
            stop();
            const answer = e.pointerId === swipe && bubble.classList.contains('replyReady')
                && e.clientX-x>=60 && e.clientX-x>2*Math.abs(e.clientY-y);
            reset();
            if (answer && !$('#messageOptions').open) {
                selectReply(chat,item);
            }
        });
        for (const name of ['pointercancel','lostpointercapture']) bubble.addEventListener(name,()=>{stop(); reset()});
        bubble.addEventListener('touchend', e=>{
            if(held && e.cancelable)e.preventDefault();
            held=false;
        },{passive:false});
    };
    view.preview = text => {
        const node = element('div','');
        render(node,text,false);
        for (const child of node.querySelectorAll('p,h3,li,th,td,pre,br')) child.after(' ');
        return node.textContent;
    };
    return view;
})();
