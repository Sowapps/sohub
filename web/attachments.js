// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

const attachments = (() => {
    const formats = ['image/jpeg', 'image/png', 'image/webp'];
    const cache = new Map();
    const dialog = document.querySelector('#mediaDialog');
    let shown = '';
    const allowed = chat => chat.point.capabilities.includes('image.receive.v1');
    const documentsAllowed = point => point.capabilities.includes('send.device.v1');
    const supported = (point,files) => files.every(file=>file.document
        ? documentsAllowed(point) : point.capabilities.includes('image.receive.v1'));
    const steerable = chat => chat.point.capabilities.includes('turn.steer.v1');
    const editable = chat => chat && chat === active && !blocked && canWrite(chat.point) && !recovery.pending(chat);
    const digest = transmission.digest;

    function button(label, action, icon) {
        const node = element('button', label);
        node.type = 'button';
        node.onclick = action;
        if (icon) node.prepend(touch.icon(icon));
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
    function validDocumentName(name) {
        return typeof name==='string' && !!name.trim() && name!=='.' && name!=='..'
            && !/[\\/\p{C}\p{Zl}\p{Zp}]/u.test(name) && new TextEncoder().encode(name).length<=200;
    }

    function addDocuments(chat,files) {
        return selecting(chat,()=>{
            if (!documentsAllowed(chat.point)) { notice(chat,t.documentUnsupported); return []; }
            chat.files ??= [];
            if (chat.files.length + files.length > 4 || files.some(file=>!file.size || file.size>8388608)) {
                notice(chat,t.attachmentLimit);
                return [];
            }
            if (files.some(({name})=>!validDocumentName(name))) {
                notice(chat,t.documentName);
                return [];
            }
            for (const file of files) {
                const id = crypto.randomUUID();
                chat.files.push({id,file,ready:Promise.resolve(file),document:{id,name:file.name,size:file.size}});
            }
            recovery.draft(chat);
            notice(chat,'');
            $('#imageRail').lastChild?.scrollIntoView({block:'nearest',inline:'end'});
            return files;
        });
    }

    function tileFor({name,size}) {
        const tile = element('span','','documentTile');
        const label = element('b',name);
        label.dir='auto';
        const bytes = new Intl.NumberFormat(document.documentElement.lang,{style:'unit',unit:'byte'}).format(size);
        tile.append(touch.icon('document'),label,element('small',bytes));
        return tile;
    }

    function documentItem(file) {
        const id = crypto.randomUUID();
        return {id,file,ready:Promise.resolve(file),document:{id,name:file.name,size:file.size}};
    }
    // Decode without touching the draft. A shared selection commits atomically.
    async function picture(file) {
        if (!formats.includes(file.type) || !file.size || file.size>8388608) throw new Error('format');
        const url = URL.createObjectURL(file);
        try {
            const image = new Image();
            image.src = url;
            await image.decode();
            if (image.naturalWidth * image.naturalHeight > 20000000) throw new Error('resolution');
            return {id:crypto.randomUUID(),file,url};
        } catch (error) {
            URL.revokeObjectURL(url);
            throw error;
        }
    }
    // Gives back the files that really joined the draft.
    async function decode(chat, files) {
        const joined = [];
        if (!editable(chat)) return;
        if (!allowed(chat)) return notice(chat,t.noImages);
        chat.files ??= [];
        if (chat.files.length + files.length > 4) return notice(chat,t.imageLimit);
        for (const file of files) {
            let item;
            try {
                item = await picture(file);
                if (!editable(chat) || chat.files.length >= 4) throw new Error();
            } catch {
                if (item) URL.revokeObjectURL(item.url);
                notice(chat,t.imageLimit);
                return joined;
            }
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
        input.onchange = () => (id==='#documents' ? addDocuments : add)(chat,[...input.files]);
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

    function shortcuts(chat, items) {
        const actions = window.SoHubActions;
        if (!actions?.available(chat)) return;
        const snapshot = actions.snapshot(chat);
        const only = !items.length;
        const visit = chat.visit;
        const buttons = [];
        let group;
        function add(target,label,entry) {
            const compact = entry?.display==='icon';
            const item = button(compact ? '' : label,()=>{
                dialog.close();
                if (active===chat && chat.visit===visit) actions.open(chat,null,null,entry);
            });
            item.prepend(messageTree.drawing(entry?.icon ?? 'checklist'));
            item.className='agentShortcut';
            item.setAttribute('aria-label',label);
            if (compact) {
                item.title=label;
                if (!group) {
                    group=element('div','','agentIcons');
                    target.push(group);
                }
                group.append(item);
            } else {
                group=null;
                target.push(item);
            }
            buttons.push({item,entry});
        }
        function choices(offer) {
            const nodes=[];
            for (const entry of offer?.actions || []) add(nodes,entry.title,entry);
            if (offer?.history) add(nodes,t.taskHistory);
            return nodes;
        }
        const loading = snapshot ? null : element('p',t.loading,'pendingMedia');
        items.push(...(loading ? [loading] : choices(snapshot)));
        // Never replace a visible target under the finger. Withdraw stale
        // controls now and present new choices together on the next opening.
        actions.menu(chat,true).then(async result=>{
            await touch.still();
            if (active!==chat || visit!==chat.visit) return;
            const fresh = actions.snapshot(chat);
            if (only) $('#attach').hidden=!fresh;
            if (!dialog.open) return;
            if (loading) {
                if (!dialog.contains(loading)) return;
                if (fresh) loading.replaceWith(...choices(fresh));
                else if (result===undefined) {
                    loading.classList.remove('pendingMedia');
                    loading.textContent=t.actionReadFailed;
                } else if (only) dialog.close();
                else loading.remove();
                return;
            }
            if (!buttons.length || !dialog.contains(buttons[0].item)) return;
            for (const {item,entry} of buttons) {
                const keep = entry ? fresh?.actions.some(a=>a.id===entry.id && a.version===entry.version
                    && a.revision===entry.revision) : fresh?.history;
                if (!keep) item.remove();
            }
            if (only && !buttons.some(({item})=>item.isConnected)) dialog.close();
        });
    }

    function choose(chat, timingOnly = false) {
        const items = [];
        const work=chat.ongoing;
        if (!timingOnly && work && !work.pending && editable(chat)) {
            const ask=button(t.askProgress,()=>{
                dialog.close();
                outbox.askProgress(chat,work.id);
            },'again');
            ask.disabled=!navigator.onLine;
            items.push(ask);
        }
        const count=items.length;
        if (!timingOnly && allowed(chat) && !(chat.files?.length >= 4)) items.push(
            button(t.gallery,()=>pick(chat,'#gallery'),'gallery'),
            button(t.camera,()=>pick(chat,'#camera'),'camera'),
        );
        if (items.length>count && navigator.clipboard?.read) items.push(button(t.pasteImage,()=>{
            dialog.close();
            selecting(chat,()=>paste(chat));
        },'paste'));
        const offer = !timingOnly && documentsAllowed(chat.point) && !(chat.files?.length >= 4);
        if (offer) items.push(button(t.document,()=>pick(chat,'#documents'),'document'));
        if (items.length>count) items.push(element('p',offer ? t.attachmentLimit : t.imageLimit));
        if (steerable(chat)) items.push(guidanceSwitch(chat));
        if (!timingOnly) shortcuts(chat,items);
        if (items.length) open(...items);
    }

    bindDraftKeyboard(document.querySelector('#draft'),files=>add(active,files),()=>notice(active,t.imageLimit));

    function sync(chat,busy) {
        const plus = $('#attach');
        const onlyActions = () => (!chat.ongoing || chat.ongoing.pending)
            && !steerable(chat) && ((!allowed(chat) && !documentsAllowed(chat.point)) || chat.files?.length >= 4);
        const actions = window.SoHubActions;
        plus.hidden = onlyActions() && !actions?.snapshot(chat);
        actions?.menu(chat).then(()=>{
            if (active===chat && onlyActions()) plus.hidden=!actions.snapshot(chat);
        });
        plus.disabled = busy;
        const timing = $('#timing');
        if (!steerable(chat)) chat.guide = null;
        timingPreferences.update();
        timing.hidden = chat.guide == null;
        timing.disabled = busy;
        const nextLabel = timingPreferences.nextLabel(chat.guide);
        if (timing.textContent !== nextLabel) timing.replaceChildren(nextLabel,touch.icon('details'));
        timing.onclick = () => choose(chat, true);
        plus.onclick = () => choose(chat);
        const tools = $('#shortcuts');
        tools.hidden = !allowed(chat) || chat.files?.length >= 4;
        if (!tools.children.length) {
            for (const [icon,label] of [['gallery',t.galleryShort],['camera',t.cameraShort]]) {
                const shortcut = button('',()=>pick(active,'#'+icon),icon);
                shortcut.setAttribute('aria-label',label);
                shortcut.title = label;
                tools.append(shortcut);
            }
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
                const view = file.document ? tileFor(file.document) : button('',()=>preview(file));
                if (file.document) tile.className='draftDocument';
                if (!file.document) {
                    const img = new Image();
                    img.src = file.url;
                    img.alt = t.image+' '+(index+1);
                    view.append(img);
                }
                const drop = ()=>{
                    const place = chat.files.indexOf(file);
                    if (!editable(chat) || place < 0) return;
                    chat.files.splice(place,1);
                    recovery.draft(chat);
                    URL.revokeObjectURL(file.url);
                    notice(chat,'');
                };
                if (!file.document) view.picture = {source:async()=>file,drop};
                const remove = button('',drop,'dismiss');
                remove.disabled = busy;
                remove.setAttribute('aria-label',file.document ? t.removeDocument+' '+file.document.name : t.removeImage+' '+(index+1));
                tile.append(view,remove);
                rail.append(tile);
            });
        }
        return files.length > 0;
    }

    async function exchange(id,options = {},suffix = '',opaque = false) {
        if (blocked) throw new Error();
        const response = await fetch('/app/'+(opaque ? 'form-files/' : 'images/')+id+suffix, {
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

    const upload = (job,guard) => transmission.upload(job,guard,exchange);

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
        if (cache.has(id)) return preview(cache.get(id));
        const pending = element('p',t.loading,'pendingMedia');
        pending.setAttribute('role','status');
        open(pending);
        const visit = chat.visit;
        // A dismissed or replaced sheet must stay closed when a transfer settles.
        const current = () => dialog.open && dialog.contains(pending) && active===chat
            && chat.visit===visit && !blocked;
        try {
            const file = await load(chat,id);
            if (current()) preview(file);
        } catch {
            if (current()) open(element('p',t.imageUnavailable));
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
        if (!item.images?.length && !item.documents?.length) return;
        const row = element('div','','imageRail');
        for (const file of item.documents || []) row.append(tileFor(file));
        item.images?.forEach((id,index)=>{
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
            if (file.document) return row.append(tileFor(file.document));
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
        for (const doc of item.documents || []) {
            const response = await exchange(doc.id,{},'',true);
            const file = await response.blob();
            if (file.size!==doc.size || await digest(file)!==response.headers.get('X-SoHub-Digest')) throw new Error();
            const id = crypto.randomUUID();
            files.push({id,file,ready:Promise.resolve(file),document:{...doc,id}});
        }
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
        for (const item of job.files) if (!item.document) retain(item.id,{url:item.url});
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
    return {add, picture, documentItem, addDocuments, supported, validDocumentName, quick:choose, controls:sync, upload, sent, again, options, save, show, resetPreviews, queued, clear, schedule};
})();
