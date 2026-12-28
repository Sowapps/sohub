// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

const attachments = (() => {
    const formats = ['image/jpeg', 'image/png', 'image/webp'];
    const cache = new Map();
    const dialog = document.querySelector('#mediaDialog');
    let shown = '';
    const allowed = chat => chat.point.capabilities.includes('image.receive.v1');
    const steerable = chat => chat.point.capabilities.includes('turn.steer.v1');
    const editable = chat => chat && chat === active && !blocked && canWrite(chat.point) && !recovery.pending(chat);
    const digest = async file => Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', await file.arrayBuffer())),
        byte => byte.toString(16).padStart(2, '0')).join('');

    function button(label, action, icon) {
        const node = element('button', label);
        node.type = 'button';
        node.onclick = action;
        if (icon) {
            const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            svg.setAttribute('viewBox', '0 0 24 24');
            svg.setAttribute('aria-hidden', 'true');
            const path = document.createElementNS(svg.namespaceURI, 'path');
            path.setAttribute('d',icon);
            svg.append(path);
            node.prepend(svg);
        }
        return node;
    }

    function open(...items) {
        items.push(button(t.close, () => dialog.close()));
        if (items[0] instanceof HTMLImageElement) dialog.replaceChildren(...items);
        else touch.fillSheet(dialog,...items);
        if (!dialog.open) dialog.showModal();
    }

    function preview(file) {
        const image = new Image();
        image.alt = t.image;
        image.src = file.url;
        open(image);
    }

    function notice(chat, message) {
        if (editable(chat)) {
            chat.notice = message;
            controls();
        }
    }

    // Preserve screenshot text, transparency and animations. Only recompress large
    // JPEGs, at native dimensions, when the measured transfer saving is substantial.
    async function prepare(file) {
        if (file.type !== 'image/jpeg' || file.size < 1048576) return file;
        try {
            const image = await createImageBitmap(file);
            try {
                const canvas = new OffscreenCanvas(image.width,image.height);
                canvas.getContext('2d').drawImage(image,0,0);
                const candidate = await canvas.convertToBlob({type:'image/jpeg',quality:0.92});
                if (candidate.type === file.type && candidate.size > 0 && candidate.size <= file.size * 0.8) return candidate;
            } finally { image.close(); }
        } catch { /* Unsupported codec or memory pressure. Keep the original file. */ }
        return file;
    }

    // Bound the number of decoded photos alive during camera bursts.
    let preparation = Promise.resolve();
    function schedule(file) {
        const ready = preparation.then(()=>prepare(file));
        preparation = ready.then(()=>{});
        return ready;
    }
    // A selected file still being decoded belongs to this draft. Keep typing
    // enabled, but never let a quick send transfer it to the next draft.
    async function selecting(chat, read) {
        if (!editable(chat)) return;
        chat.selecting = (chat.selecting || 0) + 1;
        controls();
        try { return await read(); }
        finally {
            --chat.selecting;
            if (editable(chat)) controls();
        }
    }
    function add(chat,files) {
        return selecting(chat,()=>decode(chat,files));
    }
    // Gives back the files that really joined the draft.
    async function decode(chat, files) {
        const joined = [];
        if (!editable(chat)) return;
        if (!allowed(chat)) return notice(chat,t.noImages);
        chat.files ??= [];
        if (chat.files.length + files.length > 4) return notice(chat,t.imageLimit);
        for (const file of files) {
            if (!formats.includes(file.type) || !file.size || file.size > 8388608) {
                notice(chat,t.imageLimit);
                return joined;
            }
            const url = URL.createObjectURL(file);
            const image = new Image();
            image.src = url;
            try {
                await image.decode();
                if (image.naturalWidth * image.naturalHeight > 20000000 || !editable(chat) || chat.files.length >= 4) {
                    throw new Error();
                }
            } catch {
                URL.revokeObjectURL(url);
                notice(chat,t.imageLimit);
                return joined;
            }
            const item = {id:crypto.randomUUID(), file, url};
            chat.files.push(item);
            recovery.draft(chat);
            item.ready = schedule(file);
            notice(chat,'');
            $('#imageRail').lastChild?.scrollIntoView({block:'nearest',inline:'end'});
            joined.push(file);
        }
        return joined;
    }

    async function paste(chat) {
        try {
            for (const item of await navigator.clipboard.read()) {
                const type = item.types.find(value => formats.includes(value));
                if (type) return await add(chat,[await item.getType(type)]);
            }
        } catch { /* Clipboard permission is optional. */ }
        notice(chat,t.clipboardUnavailable);
    }

    function pick(chat,id) {
        if (dialog.open) dialog.close();
        const input = $(id);
        input.value = '';
        input.onchange = () => add(chat,[...input.files]);
        input.click();
    }

    function guidanceSwitch(chat) {
        const preference = $('#interrupt');
        const toggle = button(t.guideNext,()=>{
            if (!editable(chat) || !steerable(chat)) return;
            const next = timingPreferences.cycle(chat, chat.guide ?? timingPreferences.effective(chat));
            chat.guide = next === timingPreferences.effective(chat) ? null : next;
            controls();
            refresh();
        });
        toggle.className = 'modeSwitch';
        toggle.setAttribute('role','switch');
        toggle.setAttribute('aria-description',t.guideHint);
        toggle.prepend(preference.querySelector('svg').cloneNode(true));
        toggle.append(element('i',''));
        function refresh() {
            toggle.disabled = !editable(chat) || !steerable(chat);
            const mode = chat.guide ?? timingPreferences.effective(chat);
            if (timingPreferences.native(chat) || mode==='native') {
                toggle.removeAttribute('role');
                toggle.removeAttribute('aria-checked');
                toggle.textContent=timingPreferences.nextLabel(mode);
            } else {
                if (!toggle.hasAttribute('role')) {
                    toggle.setAttribute('role','switch');
                    toggle.replaceChildren(preference.querySelector('svg').cloneNode(true),t.guideNext,element('i',''));
                }
                toggle.setAttribute('aria-checked',String(mode==='steer'));
            }
        }
        // The account or conversation default may arrive while the menu is open.
        const changes = new MutationObserver(refresh);
        changes.observe(preference,{attributeFilter:['data-mode','role','hidden']});
        dialog.addEventListener('close',()=>changes.disconnect(),{once:true});
        refresh();
        return toggle;
    }

    function choose(chat, timingOnly = false) {
        const items = [];
        if (!timingOnly && allowed(chat) && !(chat.files?.length >= 4)) items.push(
            button(t.gallery,()=>pick(chat,'#gallery'),'M3 4h18v16H3zM3 17l5-5 4 4 4-6 5 7M8 8h1'),
            button(t.camera,()=>pick(chat,'#camera'),'M3 6h5l2-3h4l2 3h5v14H3zM16 13a4 4 0 1 1-8 0 4 4 0 1 1 8 0'),
        );
        if (items.length && navigator.clipboard?.read) items.push(button(t.pasteImage,()=>{
            dialog.close();
            selecting(chat,()=>paste(chat));
        },'M8 5H5v16h14V5h-3M8 3h8v4H8zM9 12h6m-6 4h4'));
        if (items.length) items.push(element('p',t.imageLimit));
        if (steerable(chat)) items.push(guidanceSwitch(chat));
        if (!timingOnly && window.SoHubActions?.available(chat)) {
            const entry = button('',()=>{
                dialog.close();
                window.SoHubActions.open(chat);
            },'M8 5h13M8 12h13M8 19h13M2 4l1 2 3-4M2 11l1 2 3-4M2 18l1 2 3-4');
            entry.hidden = true;
            const only = !items.length;
            items.push(entry);
            window.SoHubActions.menu(chat,true).then(key=>{
                if (active!==chat || !dialog.open || !dialog.contains(entry)) return;
                if (!key) {
                    if (only) {
                        dialog.close();
                        if (!allowed(chat) && !steerable(chat)) $('#attach').hidden=true;
                    }
                    return;
                }
                entry.append(t[key]);
                entry.hidden=false;
            });
        }
        open(...items);
    }

    document.querySelector('#draft')?.addEventListener('paste',event=>{
        const files = Array.from(event.clipboardData?.files || []);
        if (files.length) {
            event.preventDefault();
            add(active,files);
        }
    });

    function sync(chat,busy) {
        const plus = $('#attach');
        const onlyActions = !steerable(chat) && (!allowed(chat) || chat.files?.length >= 4);
        const actions = window.SoHubActions;
        if (!onlyActions) plus.hidden = false;
        else if (!actions?.available(chat)) plus.hidden = true;
        else {
            if (plus.chat!==chat) plus.hidden = true;
            actions.menu(chat).then(key=>{
                if (active===chat && !steerable(chat) && (!allowed(chat) || chat.files?.length>=4)) plus.hidden=!key;
            });
        }
        plus.chat = chat;
        plus.disabled = busy;
        const timing = $('#timing');
        if (!steerable(chat)) chat.guide = null;
        timingPreferences.update();
        timing.hidden = chat.guide == null;
        timing.disabled = busy;
        timing.textContent = timingPreferences.nextLabel(chat.guide)+' ⌄';
        timing.onclick = () => choose(chat, true);
        plus.onclick = () => choose(chat);
        const tools = $('#shortcuts');
        tools.hidden = !allowed(chat) || chat.files?.length >= 4;
        if (!tools.children.length) {
            tools.append(button(t.galleryShort,()=>pick(active,'#gallery'),'M3 4h18v16H3zM3 17l5-5 4 4 4-6 5 7M8 8h1'),
                button(t.cameraShort,()=>pick(active,'#camera'),'M3 6h5l2-3h4l2 3h5v14H3zM16 13a4 4 0 1 1-8 0 4 4 0 1 1 8 0'));
        }
        for (const button of tools.children) button.disabled = busy;
        const rail = $('#imageRail');
        const files = chat.files || [];
        const key = [chat.point.id,busy,...files.map(file=>file.id)].join('/');
        if (shown !== key) {
            shown = key;
            rail.hidden = !files.length;
            rail.replaceChildren();
            files.forEach((file,index)=>{
                const tile = element('div','');
                const view = button('',()=>preview(file));
                const img = new Image();
                img.src = file.url;
                img.alt = t.image+' '+(index+1);
                view.append(img);
                const drop = ()=>{
                    const place = chat.files.indexOf(file);
                    if (!editable(chat) || place < 0) return;
                    chat.files.splice(place,1);
                    recovery.draft(chat);
                    URL.revokeObjectURL(file.url);
                    notice(chat,'');
                };
                view.picture = {source:async()=>file,drop};
                const remove = button('×',drop);
                remove.disabled = busy;
                remove.setAttribute('aria-label',t.removeImage+' '+(index+1));
                tile.append(view,remove);
                rail.append(tile);
            });
        }
        return files.length > 0;
    }

    async function exchange(id,options = {},suffix = '') {
        if (blocked) throw new Error();
        const response = await fetch('/app/images/'+id+suffix, {
            ...options, headers:{'X-SoHub-View':scope,...options.headers}, credentials:'same-origin',
            cache:'no-store',redirect:'error',signal:AbortSignal.timeout(20000),
        });
        throttle(response);
        if (!response.ok || blocked) {
            const after = response.headers.get('Retry-After')?.trim() || '';
            const deadline = /^\d+$/.test(after) ? Date.now()+Number(after)*1000 : Date.parse(after);
            const resumeAt = Number.isSafeInteger(deadline) && deadline>Date.now() ? deadline : 0;
            throw Object.assign(new Error('imageFailed'),{status:response.status,resumeAt});
        }
        return response;
    }

    async function upload(job,guard) {
        for (const item of job.files) {
            if (item.uploaded) continue;
            const id = item.id;
            const file = await item.ready;
            if (blocked) throw new Error();
            item.hash ??= await digest(file);
            // Probe a committed prefix on retry, including when a reservation has expired.
            let offset = 0;
            while (offset < file.size) {
                guard();
                const response = await exchange(id, {method:'POST', headers:{
                    'Content-Type':'application/octet-stream','X-SoHub-Target':job.target,
                    'X-SoHub-Digest':item.hash,'X-SoHub-Size':String(file.size),'X-SoHub-Offset':String(offset),
                },body:file.slice(offset,offset+1048576)});
                const next = (await response.json()).offset;
                if (!Number.isInteger(next) || next <= offset || next > file.size) throw new Error();
                offset = next;
            }
            item.uploaded = true;
        }
        return job.files.map(item=>item.id);
    }

    function retain(id, item) {
        if (cache.has(id)) URL.revokeObjectURL(cache.get(id).url);
        cache.set(id,item);
        if (cache.size > 8) {
            const oldest = cache.keys().next().value;
            URL.revokeObjectURL(cache.get(oldest).url);
            cache.delete(oldest);
        }
    }

    // A second document has no blob URLs. Fetch just the visible, authorized
    // media. Limit concurrent downloads and share a request with an explicit tap.
    const flights = new Map(), failed = new Map(), visible = new Set();
    function load(chat,id) {
        if (cache.has(id)) return Promise.resolve(cache.get(id));
        if (flights.has(id)) return flights.get(id);
        const transfer = (async ()=>{
            const meta = await (await exchange(id)).json();
            if (blocked || active!==chat || !formats.includes(meta.type)
                || !/^\d{10}\.[a-f0-9]{64}$/.test(meta.ticket)) throw new Error();
            const data = await (await exchange(id,{},'?ticket='+meta.ticket)).blob();
            if (data.size > 8388608 || await digest(data) !== meta.digest || chat!==active || blocked
                || !(chat.history.some(item=>item.images?.includes(id)) || chat.drawerImages?.has(id))) throw new Error();
            retain(id,{url:URL.createObjectURL(data.slice(0,data.size,meta.type))});
            return cache.get(id);
        })().finally(()=>flights.delete(id));
        flights.set(id,transfer);
        return transfer;
    }

    async function inspect(chat,id) {
        try {
            const file = await load(chat,id);
            if (chat===active && !blocked) preview(file);
        } catch {
            if (chat===active && !blocked) open(element('p',t.imageUnavailable));
        }
    }

    function paint(view,file) {
        const img = new Image();
        img.src = file.url;
        img.alt = view.textContent;
        view.replaceChildren(img);
    }
    const observer = typeof IntersectionObserver==='function' && new IntersectionObserver(entries=>{
        for (const {target,isIntersecting} of entries) {
            if (isIntersecting && target.isConnected) visible.add(target);
            else visible.delete(target);
        }
        drainPreviews();
    });
    let retryPreview;
    function drainPreviews() {
        clearTimeout(retryPreview);
        if (blocked || document.hidden || !navigator.onLine) return;
        if (Date.now()<retryAt && visible.size) {
            retryPreview = setTimeout(drainPreviews,retryAt-Date.now()+30);
            return;
        }
        for (const view of visible) {
            if (flights.size>=2) break;
            visible.delete(view);
            const {chat,id} = view.media;
            if (!view.isConnected || chat!==active || failed.get(id)>Date.now()) continue;
            observer.unobserve(view);
            load(chat,id).then(file=>{
                if (view.isConnected && active===chat && !blocked) paint(view,file);
            }).catch(()=>{
                if (active===chat && !blocked) {
                    if (retryAt>Date.now() && view.isConnected && !view.retried) {
                        view.retried=true;
                        visible.add(view);
                        return;
                    }
                    if (failed.size>=32) failed.delete(failed.keys().next().value);
                    failed.set(id,Date.now()+30000);
                }
            }).finally(drainPreviews);
        }
    }
    function resetPreviews() {
        clearTimeout(retryPreview);
        if (observer) observer.disconnect();
        visible.clear();
    }
    document.addEventListener('visibilitychange',drainPreviews);
    window.addEventListener('online',drainPreviews);

    function show(bubble,item,chat) {
        if (!item.images?.length) return;
        const row = element('div','','imageRail');
        item.images.forEach((id,index)=>{
            const title = t.image+' '+(index+1);
            const view = button(title,()=>inspect(chat,id));
            view.picture = {source:() => load(chat,id)};
            if (cache.has(id)) paint(view,cache.get(id));
            else if (observer && (item.direction==='outgoing' || item.parts?.includes('images')) && !item.earlier && !chat.point.archived_at
                && /^[a-f0-9-]{36}$/.test(id)) {
                view.media = {chat,id};
                observer.observe(view);
            }
            row.append(view);
        });
        if (item.parts && bubble.querySelector('.messageBody')) bubble.querySelector('.messageBody').after(row);
        else bubble.prepend(row);
    }

    function queued(bubble,job) {
        if (!job.files.length) return;
        const row = element('div','','imageRail');
        job.files.forEach((file,index)=>{
            const view = button('',()=>preview(file));
            const img = new Image();
            img.src = file.url;
            img.alt = t.image+' '+(index+1);
            view.append(img);
            row.append(view);
        });
        bubble.prepend(row);
    }

    // Fresh copies for a message sent again. The first ones belong to the first message.
    async function again(chat,item) {
        const files = [];
        for (const id of item.images || []) {
            const file = await (await fetch((await load(chat,id)).url)).blob();
            const copy = {id:crypto.randomUUID(),file,url:URL.createObjectURL(file)};
            copy.ready = Promise.resolve(file);
            files.push(copy);
        }
        return files;
    }

    // Long press on a picture, sent or about to be.
    function options(node) {
        const {source,drop} = node.picture || {};
        if (!source || blocked) return false;
        const named = async () => {
            const blob = await (await fetch((await source()).url)).blob();
            return new File([blob],'image.'+(blob.type.split('/')[1] || 'png').replace('jpeg','jpg'),{type:blob.type});
        };
        const attempt = run => async () => {
            try { await run(await named()); }
            catch (error) { if (error.name !== 'AbortError') touch.say(t.imageUnavailable); }
        };
        return touch.menu(t.image,[
            {icon:'save',label:t.saveImage,run:attempt(save)},
            ...(navigator.canShare?.({files:[new File([''],'image.png',{type:'image/png'})]})
                ? [{icon:'share',label:t.shareImage,run:attempt(file => navigator.share({files:[file]}))}] : []),
            ...(drop ? [{icon:'remove',danger:true,label:t.removeImage,run:drop}] : []),
        ]);
    }
    function save(file) {
        const link = document.createElement('a'), url = URL.createObjectURL(file);
        link.href = url;
        link.download = file.name;
        link.click();
        setTimeout(() => URL.revokeObjectURL(url),30000);
    }

    function sent(job) {
        for (const item of job.files) retain(item.id,{url:item.url});
        job.files = [];
    }
    function clear() {
        for (const chat of chats.values()) {
            for (const item of chat.files || []) URL.revokeObjectURL(item.url);
            for (const job of chat.queue) for (const item of job.files) URL.revokeObjectURL(item.url);
            chat.queue.length = 0;
        }
        for (const item of cache.values()) URL.revokeObjectURL(item.url);
        resetPreviews();
        failed.clear();
        cache.clear();
        dialog?.close();
    }
    return {add, controls:sync, upload, sent, again, options, save, show, resetPreviews, queued, clear, schedule};
})();
