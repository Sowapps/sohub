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

    // Only ordinary message URLs can request a browser handoff. Keep internal
    // navigation, sign-in, signed downloads and structured actions untouched.
    function browserChoice(link) {
        const url = new URL(link.href);
        if (url.hostname.replace(/\.$/,'')===location.hostname.replace(/\.$/,'') || url.href.length>2048
            || link.hasAttribute('download') || /^(localhost|127\.|\[::1\]|accounts?\.|login\.|auth\.|sso\.)/i.test(url.hostname)) return;
        try {
            const path = decodeURIComponent(url.pathname);
            if (controls.test(path.replaceAll(' ','')) || /^\/(app|api|mcp)(\/|$)/i.test(path)
                || /\/(oauth2?|auth|authorize|sso|login|sign-?in|callback|invite|recover|password|token|sessions?|downloads?)([./_-]|$)/i.test(path)
                || /\.(apk|zip|exe|dmg|msi|tar|gz)$/i.test(path)) return;
            if (url.hash && !/^#[\w.-]+$/.test(url.hash)) return;
            for (const key of url.searchParams.keys()) {
                if (/token|secret|passw|credential|auth|sign|key|session|sso|redirect|^(sig|code|state|ticket|expires|nonce|phone)$/i.test(key)) return;
            }
        } catch { return; }
        function open(event) {
            if (!event.isTrusted || event.defaultPrevented || event.button!==0 || event.metaKey || event.ctrlKey
                || event.shiftKey || event.altKey || link.href!==url.href || link.hasAttribute('download')) return;
            if (!document.documentElement.hasAttribute('data-browser-links')) return;
            try {
                if (phone.openBrowser?.(url.href)===true) return event.preventDefault();
            } catch { /* The original web destination remains usable. */ }
            touch.say(t.browserFallback);
        }
        link.addEventListener('click',open);
    }

    // Buttons are structured data, never directives parsed out of Markdown.
    // Reject the whole group on a bad item. The author's text remains readable.
    function actions(data) {
        const {layout,items} = data || {};
        if (!['inline','icon','full','row','stack','card'].includes(layout)
            || !Array.isArray(items) || !items.length || items.length > (['row','stack'].includes(layout) ? 6 : 1)) return null;
        const line = (s,max) => typeof s === 'string' && s.trim() && Array.from(s).length <= max
            && !/[\p{Cc}\p{Cf}\u2028\u2029]/u.test(s);
        const group = element('div','','messageActions');
        group.dataset.layout = layout;
        for (const item of items) {
            const {url,kind,label,icon,detail} = item || {};
            if (!['open','download'].includes(kind) || !line(label,80) || !line(url,2048)
                || !/^https:\/\/[^/\s?#]/i.test(url) || /\s/.test(url) || /^https:\/\/[^/?#]*@/i.test(url)
                || (detail !== undefined && !line(detail,140))
                || (icon !== undefined && icon !== (kind === 'download' ? 'download' : 'link'))) return null;
            const link = anchor(url,'');
            if (!link) return null;
            const download = kind === 'download';
            if (download) link.download = '';
            if (icon || download || layout === 'icon') {
                link.append(touch.icon(download ? 'download' : 'link'));
            }
            if (layout === 'icon') {
                link.setAttribute('aria-label',label + (download ? ' · '+link.host : ''));
                link.title = label+' · '+link.href;
            } else {
                const caption = element('span',label);
                if (detail) caption.append(element('small',detail));
                if (download || layout === 'card') caption.append(element('small',link.host));
                link.append(caption);
            }
            group.append(link);
            if (layout === 'icon' && download) group.append(element('small',link.host));
        }
        return group;
    }

    // A Codex presentation is display data only. Keep the payload out of links, controls and attributes.
    function presentation(frame) {
        const prefix = '\ue200genui\ue202';
        if (!frame.startsWith(prefix)) return frame;
        try {
            const data = JSON.parse(frame.slice(prefix.length,-1));
            if (data && typeof data === 'object' && !Array.isArray(data)) {
                const id = data.display_automation?.automation_id;
                const automation = typeof id === 'string' && id.startsWith('Automation_');
                return element('span',automation ? t.codexAutomation : t.codexPresentation,'clientPreview');
            }
        } catch { /* Leave malformed examples literal. */ }
        return frame;
    }

    // A delimiter stack lets an emphasized span contain links and code.
    // Unclosed delimiters stay literal. Never feed message text to an HTML parser.
    function inline(node, value, plain = false, links = true, file = null) {
        const bare = /\ue200genui\ue202[^\ue200\ue201]*\ue201|https?:\/\/[^\s<>"'`\ue200]+/ig;
        const tokens = /\\([\\`*_[\]|])|(`+)|\ue200genui\ue202[^\ue200\ue201]*\ue201|\[([^\]\n]{1,512})\]\((https?:\/\/(?:[^\s<>"()]|\([^\s<>"()]*\))+|(?:\.\/)?[\p{L}\p{N}_-][\p{L}\p{N}_.\/-]{0,508}\.(?:txt|md))\)|https?:\/\/[^\s<>"'`\ue200]+|\*{1,3}|_{1,3}/igu;
        const stack = [];
        let offset = 0;
        function close(matched) {
            const {parent,marker} = stack.pop();
            if (matched) parent.append(node);
            else parent.append(marker,...Array.from(node.childNodes));
            node = parent;
        }
        // Match a whole backtick run to the next equally long run. Index
        // once so embedded ticks and presentation examples stay literal.
        const ends = new Map(), next = new Map();
        if (!plain && value.includes('`')) {
            for (const run of Array.from(value.matchAll(/`+/g)).reverse()) {
                const width = run[0].length;
                if (next.has(width)) ends.set(run.index,next.get(width));
                next.set(width,run.index);
            }
        }
        const pattern = plain ? bare : tokens;
        for (let match; (match=pattern.exec(value));) {
            const [text, escaped, code, label, href] = match;
            if (match.index > offset) node.append(value.slice(offset,match.index));
            offset = match.index+text.length;
            if (text.startsWith('\ue200')) node.append(plain ? text : presentation(text));
            else if (escaped) node.append(escaped);
            else if (code && ends.has(match.index)) {
                const end = ends.get(match.index);
                node.append(element('code',value.slice(offset,end)));
                offset = pattern.lastIndex = end+code.length;
            } else if (code) node.append(code);
            else if (label) {
                const link = links && anchor(href,'');
                if (link) {
                    inline(link,label,false,false);
                    node.append(link);
                } else node.append(links && file && value[match.index-1]!=='!' && file(href,label) || text);
            } else if (text.startsWith('*') || text.startsWith('_')) {
                const before = value[match.index-1] || '', after = value[offset] || '';
                if (text[0]==='_' && /[\p{L}\d]/u.test(before) && /[\p{L}\d]/u.test(after)) {
                    node.append(text);
                    continue;
                }
                let rest = text;
                while (rest && stack.length && !/\s/.test(before) && rest.startsWith(stack.at(-1).marker)) {
                    rest = rest.slice(stack.at(-1).marker.length);
                    close(true);
                }
                while (rest && stack.length<8 && after && !/\s/.test(after)) {
                    const marker = rest.slice(0,2);
                    stack.push({parent:node,marker});
                    node = element(marker.length===2?'strong':'em','');
                    rest = rest.slice(marker.length);
                }
                if (rest) node.append(rest);
            } else {
                let url = text;
                if (stack.length && text.endsWith(stack.at(-1).marker)) {
                    url = text.slice(0,-stack.at(-1).marker.length);
                }
                const suffix = text.slice(url.length);
                const display = url;
                url = url.replace(/[.,!?;:…\]}»]+$/u,'');
                let extra = (url.match(/\)/g)?.length || 0) - (url.match(/\(/g)?.length || 0);
                while (extra-- > 0 && url.endsWith(')')) url = url.slice(0,-1);
                node.append((links && anchor(url,url)) || url,display.slice(url.length));
                if (suffix) close(true);
            }
        }
        if (offset<value.length) node.append(value.slice(offset));
        while (stack.length) close(false);
    }

    function cells(row) {
        const values = [''];
        for (const part of row.trim().replace(/^\||\|$/g,'').match(/\\\||`[^`]*`|[^]/g) || []) {
            if (part==='|') values.push('');
            else values[values.length-1]+=part;
        }
        return values.map(value=>value.trim());
    }
    const languages = new Map([
        ['js','JavaScript'],['javascript','JavaScript'],['ts','TypeScript'],['typescript','TypeScript'],
        ['py','Python'],['python','Python'],['sh','Shell'],['bash','Bash'],['shell','Shell'],
        ['html','HTML'],['css','CSS'],['php','PHP'],['json','JSON'],['sql','SQL'],['yaml','YAML'],
        ['yml','YAML'],['md','Markdown'],['markdown','Markdown'],['cpp','C++'],['cs','C#']
    ]);

    function codeBlock(body, info, text) {
        const block = element('pre','');
        block.append(element('code',text));
        // Excerpts and formatted copies need only the original lines.
        if (!body.classList.contains('messageBody')) return block;
        const tag = /^\s*([a-z0-9][a-z0-9_+#.-]{0,31})(?=\s|$)/i.exec(info)?.[1];
        const language = tag ? languages.get(tag.toLowerCase()) || tag : t.codeBlock;
        block.tabIndex = 0;
        block.setAttribute('aria-label',language);
        const wrap = element('div','','codeBlock');
        const heading = element('div','','codeHeading');
        const copy = element('button',t.copyCode,'copyBlock');
        copy.type = 'button';
        copy.setAttribute('aria-label',t.copyBlock);
        let reset;
        copy.onclick = async event=>{
            event.stopPropagation();
            const copied = await touch.copy(text);
            if (!block.isConnected) return;
            clearTimeout(reset);
            copy.textContent = copied ? t.copied : t.copyCode;
            if (copied) {
                reset = setTimeout(()=>{copy.textContent=t.copyCode},2200);
                return;
            }
            block.focus({preventScroll:true});
            const selection = getSelection();
            const range = document.createRange();
            range.selectNodeContents(block);
            selection.removeAllRanges();
            selection.addRange(range);
            touch.say(t.copySelection);
        };
        heading.append(element('strong',language),copy);
        wrap.append(heading,block);
        return wrap;
    }

    function render(body, text, source, file = null) {
        body.replaceChildren();
        body.classList.toggle('source', source);
        // A complete serialized example is data, including any client
        // markers inside its strings. No Markdown or presentation conversion.
        if (!source && /^\s*[[{"]/.test(text)) {
            try {
                JSON.parse(text);
                body.append(element('p',text));
                return;
            } catch { /* Markdown may also start with a bracket or quote. */ }
        }
        if (source) {
            const p = element('p','');
            inline(p, text, true);
            body.append(p);
            return;
        }
        const lines = text.replace(/\r\n?/g,'\n').split('\n');
        let paragraph = [];
        const lists = [];
        function flush() {
            if (paragraph.length) {
                const p = element('p','');
                inline(p, paragraph.join('\n'),false,true,file);
                body.append(p);
                paragraph = [];
            }
        }
        for (let i=0; i<lines.length; i++) {
            const line = lines[i];
            const title = /^(#{1,6})\s+(.+)$/.exec(line);
            const bullet = /^(\s*)(?:[-*+]|(\d{1,6})[.)])\s+(.+)$/.exec(line);
            if (!bullet) lists.length=0;
            const fence = /^\s*(`{3,}|~{3,})(.*)$/.exec(line);
            if (fence && !(fence[1][0]==='`' && fence[2].includes('`'))) {
                flush();
                const start = ++i;
                const end = new RegExp('^\\s*'+fence[1][0]+'{'+fence[1].length+',}\\s*$');
                while (i<lines.length && !end.test(lines[i])) i++;
                body.append(codeBlock(body,fence[2],lines.slice(start,i).join('\n')));
            } else if (/^\s*(?:-{3,}|\*{3,}|_{3,})\s*$/.test(line)) {
                flush();
                body.append(element('hr',''));
            } else if (line.includes('|') && lines[i+1]?.includes('|') &&
                cells(line).length === cells(lines[i+1]).length &&
                cells(lines[i+1]).every(s=>/^:?-+:?$/.test(s))) {
                flush();
                const wrap = element('div','','tableWrap');
                wrap.tabIndex = 0;
                const table = element('table','');
                const align = cells(lines[i+1]).map(s=>s.endsWith(':')?(s.startsWith(':')?'center':'right'):'left');
                function row(values, type) {
                    const tr = table.insertRow();
                    for (const value of values) {
                        const cell = element(type,'');
                        if (type==='th') cell.scope='col';
                        cell.style.textAlign=align[tr.cells.length] || 'left';
                        inline(cell,value,false,true,file);
                        tr.append(cell);
                    }
                }
                row(cells(line),'th');
                i++;
                while (lines[i+1]?.includes('|')) row(cells(lines[++i]),'td');
                if (align.length===2 && align.every(value=>value==='left')
                    && Array.from(table.rows).every(row=>row.cells.length===2)) {
                    table.classList.add('reportRows');
                }
                wrap.append(table);
                body.append(wrap);
            } else if (title || /^> /.test(line)) {
                flush();
                const part = element(title ? 'h3' : 'blockquote','');
                if (title) part.dataset.level=String(title[1].length);
                inline(part,title ? title[2] : line.slice(2),false,true,file);
                body.append(part);
            } else if (bullet) {
                flush();
                const tag = bullet[2] ? 'ol' : 'ul';
                const indent = Math.min(12,bullet[1].length);
                while (lists.length && lists.at(-1).indent > indent) lists.pop();
                if (lists.at(-1)?.indent === indent && lists.at(-1).list.localName !== tag) lists.pop();
                if (lists.at(-1)?.indent !== indent) {
                    const list = element(tag,'');
                    if (bullet[2]) list.start = Number(bullet[2]);
                    (lists.at(-1)?.list.lastElementChild || body).append(list);
                    lists.push({indent,list});
                }
                const li = element('li','');
                inline(li,bullet[3],false,true,file);
                lists.at(-1).list.append(li);
            } else if (!line.trim()) flush();
            else paragraph.push(line);
        }
        flush();
        if (body.classList.contains('messageBody')) body.querySelectorAll('a').forEach(browserChoice);
    }

    function renderItem(body, item, chat, source) {
        if (item.task) {
            body.replaceChildren(element('p',item.text));
            return;
        }
        const label = !source && item.decision && questionBoard.summary(item,chat.history);
        if (!label) return render(body,item.text,source,
            typeof sharedText==='function' && !item.earlier && body.classList.contains('messageBody') &&
            !body.classList.contains('selectable') ? (href,name)=>sharedText(chat,item,href,name) : null);
        // A plan title is plain text, even when it contains Markdown delimiters.
        body.classList.remove('source');
        body.replaceChildren(element('p',label));
    }

    let pending;
    function show(item, chat, bubble, body, point, refresh = false) {
        const dialog = $('#messageOptions');
        if (active !== chat || dialog.open !== refresh || !bubble.isConnected) return;
        const details = refresh && dialog.querySelector('dl');
        const loading = typeof item.text !== 'string';
        pending = loading ? {chat,id:item.id,status:body.textContent} : null;
        dialog.onclose = () => { if (!dialog.open) pending = null; };
        const heading = element('div','','messageTitle');
        const date = stamp => new Date(stamp).toLocaleString(document.documentElement.lang,
            {year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',second:'2-digit'});
        const time = element('time',item.acceptedAt ? date(item.acceptedAt) : t.message);
        if (item.acceptedAt) time.dateTime = item.acceptedAt;
        heading.append(time);
        const close = element('button','');
        close.append(touch.icon('dismiss'));
        close.type = 'button';
        close.setAttribute('aria-label',t.close);
        close.onclick = () => dialog.close();
        heading.append(close);
        touch.fillSheet(dialog,heading);
        const action = (label, run, icon = 'source') => {
            const button = element('button',label);
            button.type = 'button';
            button.prepend(touch.icon(icon));
            button.onclick = run;
            dialog.append(button);
        };
        if (details) information();
        else {
            if (bubble.lotGroup) {
                const text = element('div','','messageBody');
                renderItem(text,item,chat,raw.get(chat).has(item.id));
                workLots.details(dialog,bubble,item,chat,text);
            }
            if (loading) dialog.append(element('p',pending.status,'holdReason'));
            else contentActions(item,chat,dialog,heading,action,bubble);
            if (!loading && reactions.available(chat,item)) action(t.react,()=>{
                dialog.close();
                reactions.open(chat,item);
            },'react');
            action(t.messageInfo,information,'info');
        }
        dialog.style.left = dialog.style.top = '';
        if (!refresh) dialog.showModal();
        else close.focus({preventScroll:true});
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

        function information() {
            const info = element('dl','');
            const add = (name,value) => info.append(element('dt',name),element('dd',value));
            const incoming = item.direction === 'incoming' && item.observed !== 'local';
            add(t.fromLabel,incoming ? chat.point.name : t.outgoing);
            add(t.toLabel,incoming ? t.outgoing : chat.point.name);
            if (item.acceptedAt) add(t.registeredAt,date(item.acceptedAt));
            if (item.transmittedAt) add(t.submittedAt,date(item.transmittedAt));
            if (item.queuedAt) add(t.clientQueue,date(item.queuedAt));
            if (item.referencedAt) add(t.referenceReceived,date(item.referencedAt));
            if (item.retrievedAt) add(t.textRetrieved,date(item.retrievedAt));
            if (item.startedAt) add(t.clientStarted,date(item.startedAt));
            if (item.withheldAt) add(t.replyWithheld,date(item.withheldAt));
            if (item.forcedAt) add(t.forced,date(item.forcedAt));
            if (item.withdrawnAt) add(t.withdrawn,date(item.withdrawnAt));
            if (item.receivedAt) add(t.confirmedAt,date(item.receivedAt));
            add(t.deliveryState,loading ? body.textContent : deliveryLabel(item, chat));
            if (!incoming && !item.observed && !item.withdrawnAt && !item.withheldAt) {
                if (separateFollowUp(item)) add(t.guide,t.separateExplanation);
                else if (item.state==='recorded' && (item.timing==='steer' || item.forcedAt)
                    && chat.point.activity?.client?.toLowerCase()==='codex') add(t.guide,t.interruptionPending);
            }
            if (!incoming && !item.observed && item.referencedAt && !item.retrievedAt) {
                const current = !item.earlier && !item.withdrawnAt && !chat.point.archived_at
                    && Date.parse(chat.point.session_until) > Date.now()+clockOffset && canWrite(chat.point);
                const help = item.groupReference ? t.groupRecoveryHelp : t.textRecoveryHelp;
                add(t.textRecovery,current ? help : t.textUnconfirmed);
            }
            add(t.messageId,item.id);
            if (item.groupReference) add(t.groupReference,item.groupReference);
            touch.fillSheet(dialog,heading,info);
            const copyReference = (label,id) => action(label,async()=>{
                try { await navigator.clipboard.writeText(id); dialog.close(); touch.say(t.copied); }
                catch {
                    const field = element('textarea','');
                    field.value = id;
                    field.readOnly = true;
                    field.setAttribute('aria-label',label);
                    touch.fillSheet(dialog,heading,field);
                    field.select();
                }
            },'copy');
            copyReference(t.copyId,item.id);
            if (item.groupReference) copyReference(t.copyGroupReference,item.groupReference);
            if (dialog.style.top) dialog.style.top = Math.max(8,Math.min(parseFloat(dialog.style.top),innerHeight-dialog.offsetHeight-8))+'px';
            close.focus({preventScroll:true});
        }
    }

    function contentActions(item, chat, dialog, heading, action, bubble) {
        const choices = raw.get(chat);
        // What holds the message, and how to pass over it, come before everything else.
        if (sessions.canForce(item) && rights.includes('messages.send')) {
            const earlier = chat.history.slice(0, chat.history.indexOf(item)).filter(sessions.canForce), before = earlier.length;
            const reasons = [deliveryLabel(item, chat)];
            // Behind another one: also name what holds the first.
            const first = !item.forcedAt && blocker(item, chat);
            if (first) reasons.push(deliveryLabel(first, chat));
            for (const reason of reasons) dialog.append(element('p', reason, 'holdReason'));
            if (!item.forcedAt && chat.point.capabilities.includes('turn.steer.v1')) {
                action(t.forceMessage, async () => {
                    const result = await sessions.force(chat,item);
                    if (result === true) { if (dialog.open) dialog.close(); }
                    else if (dialog.open) touch.fillSheet(dialog,heading,element('p',result));
                },'force');
                if (before) dialog.lastElementChild.append(element('small', before === 1 ? t.forceOne : t.forceMany.replace('%d',before)));
                dialog.lastElementChild.classList.add('force');
            }
        }
        if (canReply(chat,item)) action(t.reply, () => {
            dialog.close();
            selectReply(chat,item);
        },'reply');
        action(choices.has(item.id) ? t.showMarkdown : t.showSource, () => {
            if (choices.has(item.id)) choices.delete(item.id);
            else choices.add(item.id);
            if (bubble.lotGroup) return view.report(item,chat,bubble,true);
            dialog.close();
            const row = $('#history').querySelectorAll(':scope > article')[active.history.findIndex(other => other.id === item.id)];
            const target = (row?.planSlot ?? row)?.querySelector('.messageBody');
            if (target) {
                renderItem(target,item,chat,choices.has(item.id));
                const shown = row.planSlot ?? row;
                shown.focus({preventScroll:true});
                shown.scrollIntoView({block:'nearest'});
            }
        });
        async function copy(source) {
            const formatted = element('div','');
            renderItem(formatted,item,chat,false);
            const value = source ? item.text : [...formatted.children].map(node =>
                node.querySelector('table') ? [...node.querySelectorAll('tr')].map(tr =>
                    [...tr.cells].map(cell=>cell.textContent).join('\t')).join('\n') :
                node.matches('ol,ul') ? [...node.children].map(li=>li.textContent).join('\n') :
                node.textContent).join('\n');
            try {
                await navigator.clipboard.writeText(value);
                if (dialog.open) dialog.close();
                touch.say(t.copied);
            } catch {
                if (!dialog.open || active !== chat) return;
                const area = element('textarea','');
                area.readOnly = true;
                area.value = value;
                area.setAttribute('aria-label',t.copyHint);
                touch.fillSheet(dialog,heading,element('p',t.copyHint),area);
                area.focus();
                area.select();
            }
        }
        if (outbox.repeatable(chat,item)) action(t.resendMessage,async()=>{
            dialog.close();
            await outbox.repeat(chat,item);
        },'again');
        if (sessions.waiting(item) && rights.includes('messages.send')) action(t.withdrawMessage,async()=>{
            const result = await sessions.withdraw(chat,item);
            if (result === true) { if (dialog.open) dialog.close(); }
            else if (dialog.open) touch.fillSheet(dialog,heading,element('p',result));
        },'withdraw');
        action(t.copyText, () => copy(false),'copy');
        action(t.selectText, () => {
            const text = element('div','','messageBody selectable');
            renderItem(text,item,chat,false);
            text.tabIndex = 0;
            touch.fillSheet(dialog,heading,element('p',t.selectHint),text);
            action(t.copyText, () => copy(false),'copy');
            if (dialog.style.top) dialog.style.top = '8px';
            text.focus({preventScroll:true});
        },'select');
        action(t.copySource, () => copy(true));
    }

    const view = (bubble,item,chat) => {
        const loaded = typeof item.text === 'string';
        if (!item.id || (!loaded && item.direction !== 'incoming')) return;
        let body = bubble.querySelector(':scope > p');
        if (loaded) {
            if (!raw.has(chat)) raw.set(chat,new Set());
            const content = element('div','','messageBody');
            renderItem(content,item,chat,raw.get(chat).has(item.id));
            body.replaceWith(content);
            body = content;
            const group = item.actions && !item.form && actions(item.actions);
            if (group) body.after(group);
            if (item.tree && !item.form && !item.actions) {
                const tree = messageTree.view(chat,item);
                if (tree) body.after(tree);
            }
        } else bubble.classList.add('pendingMessage');
        // The authorized history redraw supplies the body. Keep the same modal
        // and subview, even when other messages arrive in the same batch.
        const previous = pending;
        if (previous?.chat === chat && previous.id === item.id && (loaded || previous.status !== body.textContent)) {
            queueMicrotask(() => {
                if (pending === previous && !$('#messageOptions textarea')) show(item,chat,bubble,body,null,true);
            });
        }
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
            if (event.target.closest('a,button,pre,.questionCard')) return;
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
            if (!event.isPrimary || event.pointerType === 'mouse' || event.target.closest('a,button,pre,.questionCard')) return;
            x=event.clientX; y=event.clientY;
            if (event.pointerType === 'touch' && event.clientX >= 24 && event.clientX <= innerWidth-24
                && !touch.sessionEdge(event) && canReply(chat,item)
                && !event.target.closest('table,.tableWrap,img')) swipe = event.pointerId;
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
                // A compatibility click on the message must not reclaim focus.
                held=true;
                selectReply(chat,item);
            }
        });
        for (const name of ['pointercancel','lostpointercapture']) bubble.addEventListener(name,()=>{stop(); reset()});
        bubble.addEventListener('touchend', e=>{
            if(held && e.cancelable)e.preventDefault();
            held=false;
        },{passive:false});
    };
    view.actions = actions;
    view.report = (item,chat,bubble,refresh=false) => {
        if (!raw.has(chat)) raw.set(chat,new Set());
        show(item,chat,bubble,bubble,null,refresh);
    };
    view.formatted = (item,chat) => {
        const body = element('div','','messageBody');
        renderItem(body,item,chat,false);
        return body;
    };
    // A provisional read may show formatting but may not grant any action.
    view.linkable = url => !/[<>"()]/.test(url) && !!anchor(url,'');
    view.passive = (text,literal=false,markLinks=false) => {
        const node = element('div','');
        if (literal) node.append(element('p',text));
        else render(node,text,false);
        for (const link of node.querySelectorAll('a')) {
            if (!markLinks) link.replaceWith(...link.childNodes);
            else {
                const label = element('span','','draftLink');
                label.append(...link.childNodes);
                link.replaceWith(label);
            }
        }
        node.classList.add('messageBody');
        return node;
    };
    view.preview = text => {
        const node = view.passive(text);
        for (const child of node.querySelectorAll('p,h3,li,th,td,pre,br,blockquote,hr')) child.after(' ');
        return node.textContent;
    };
    return view;
})();
