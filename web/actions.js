// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Discovery and tracking share the current conversation. No action enters the chat outbox.
window.SoHubActions = (() => {
    const panel = document.querySelector('#agentActions');
    if (!panel) return;
    const available = chat => !!chat && rights.includes('actions.list') && canWrite(chat.point)
        && Date.parse(chat.point.session_until) > Date.now() + clockOffset;
    const pending = new WeakMap();
    // Keep only presentation and selection keys for this view of the binding.
    // A cached button is never a definition, form, task or authorization.
    const offers = new WeakMap();
    const discoveryInterval = 15000;
    const discover = (contact,filter={}) => request('actions.list.v1?' + new URLSearchParams({contact_point_id:contact,...filter}));
    function bindingOffer(chat) {
        const offer = offers.get(chat);
        if (offer && available(chat) && active===chat && !blocked && !lateRead(offer.epoch)
            && offer.id===chat.point.id && offer.instance===chat.point.instance_id) return offer;
    }
    function snapshot(chat) {
        const offer = bindingOffer(chat);
        if (offer && Date.now()<offer.until) return offer.entries;
    }
    function shortcut(action) {
        if (!action || typeof action.id!=='string' || !action.id
            || !Number.isSafeInteger(action.version) || action.version<1
            || !Number.isSafeInteger(action.revision) || action.revision<1
            || typeof action.title!=='string' || !action.title.trim() || Array.from(action.title).length>80
            || typeof action.description!=='string' || !action.description.trim()
            || typeof action.key!=='string' || !/^[a-z][a-z0-9_-]{0,31}$/.test(action.key)
            || (action.icon!==undefined && !messageTree.hasIcon(action.icon))
            || (action.display!==undefined && !['icon','icon_text'].includes(action.display))
            || (action.display==='icon' && !action.icon)) return null;
        const {id,version,revision,title,icon='checklist',display='icon_text'} = action;
        return {id,version,revision,title,icon,display};
    }
    function menu(chat,refresh=false) {
        if (!available(chat) || active!==chat || blocked || document.hidden || !navigator.onLine) {
            offers.delete(chat);
            return Promise.resolve(null);
        }
        const previous = bindingOffer(chat);
        const id = chat.point.id, visit = chat.visit, epoch = startRead();
        if (previous?.visit===visit) {
            if (previous.loading) return previous.result;
            // Throttle automatic discovery independently of the visible snapshot.
            if (Date.now()<previous.resumeAt || (!refresh && Date.now()<previous.nextRead)) {
                return Promise.resolve(snapshot(chat));
            }
        }
        const offer = {id,visit,instance:chat.point.instance_id,epoch,loading:true,entries:snapshot(chat),until:previous?.until || 0};
        offers.set(chat,offer);
        offer.result = discover(id).then(page=>{
            if (bindingOffer(chat)!==offer || chat.visit!==visit) return null;
            const actions = page.actions.map(shortcut).filter(Boolean);
            const history = !!page.items?.length || pending.has(chat);
            offer.until = Date.now()+discoveryInterval;
            offer.entries = actions.length || history ? {actions,history} : null;
            return offer.entries;
        }).catch(error=>{
            if (bindingOffer(chat)!==offer || chat.visit!==visit) return null;
            offer.resumeAt = error.resumeAt || 0;
            // Keep presentation only until its original deadline. Selection
            // always fetches the current declaration before showing a task.
            if (refused(error)) offer.entries=null;
            else if (!snapshot(chat) && pending.has(chat)) {
                offer.entries = {actions:[],history:true};
                offer.until = Date.now()+discoveryInterval;
            }
            // Undefined means discovery failed. Null means an empty catalogue.
            return snapshot(chat) || undefined;
        }).finally(()=>{
            offer.nextRead = Date.now()+discoveryInterval;
            offer.loading=false;
        });
        return offer.result;
    }
    const refused=error=>[401,403,404,410].includes(error.status);
    let current, timer, fields, sharing;
    const refreshVisibleTask = () => current?.refresh?.();
    document.addEventListener('visibilitychange',refreshVisibleTask);
    window.addEventListener('online',refreshVisibleTask);
    window.addEventListener('focus',refreshVisibleTask);
    function cleanup() {
        clearTimeout(timer);
        sharing?.destroy();
        sharing = null;
        fields?.destroy();
        fields = null;
    }
    function dismiss() {
        if (panel.open) return;
        if (current?.restoreParent?.()) return;
        cleanup();
        current = null;
        panel.oncancel = null;
        panel.replaceChildren();
    }
    panel.addEventListener('close',dismiss);
    document.addEventListener('sohub-ended',()=>panel.close());

    function button(label, run, style='taskControl') {
        const node = element('button',label,style);
        node.type = 'button';
        node.onclick = run;
        return node;
    }

    const title = entry => entry.title + ' · v' + entry.version;
    const label = task => ({
        recorded:t.taskRecorded, running:t.taskRunning, question:t.taskQuestion, answered:t.taskAnswered,
        cancel_requested:t.taskCancelling, cancelled:t.taskCancelled, completed:t.taskCompleted,
        failed:t.taskFailed, expired:t.taskExpired, superseded:t.taskSuperseded, unknown:t.taskUnknown,
    })[task.state] ?? t.taskUnknown;
    const summary = task => title(task) + '\n' + label(task);

    function open(chat, notice, caller, direct) {
        if (active !== chat || !available(chat) || blocked) return;
        const contact = chat.point.id;
        const state = current = {};
        let epoch = 0, busy = false;
        const valid = n => !blocked && current === state && panel.open && epoch === n && active === chat
            && chat.visit === visit && chat.point.id === contact && available(chat);
        const date = new Intl.DateTimeFormat(document.documentElement.lang,{dateStyle:'medium',timeStyle:'short'});
        const status = task => date.format(new Date(task.created_at)) + ' · ' + label(task);
        const heading = element('div','','actionHeading');
        const name = element('div','');
        name.append(element('h2',t.agentActions),element('small',chat.point.name));
        const close = button('',()=>panel.close(),'');
        close.append(touch.icon('dismiss'));
        close.setAttribute('aria-label',t.close);
        // Keep only navigation anchors. Read action definitions and task values
        // again on Back so a withdrawn result can never be restored from a cache.
        const outside = caller?.closest('.drawerBody,#history');
        const position = outside?.scrollTop;
        const source = caller?.dataset.taskSource;
        let origin, listing, pages = 0;
        const visit = chat.visit;
        function restoreSource() {
            if (chat.visit!==visit || !outside?.isConnected) return;
        // Both the chat and the drawer can redraw while tracking is open.
        const target = source && outside?.querySelector('[data-task-source="'+CSS.escape(source)+'"]');
        if (target && active===chat && chat.point.id===contact && available(chat) && !blocked) {
            target.focus({preventScroll:true});
            outside.scrollTop = position;
        }
        }
        function previous() {
            if (busy) return;
            if (notice || (direct && !origin)) {
                panel.close();
                restoreSource();
                return;
            }
            if (!origin) return list(null,listing);
            const saved = origin;
            origin = null;
            select(saved.action,saved);
        }
        const back = button('',previous,'');
        back.append(touch.icon('back'));
        back.setAttribute('aria-label',t.drawerBack);
        heading.append(back,name,close);
        const note = element('p','');
        note.setAttribute('role','status');
        const content = element('div','');
        touch.fillSheet(panel,heading,note,content);

        function reset(detail=true) {
            cleanup();
            state.refresh=null;
            content.replaceChildren();
            back.hidden = !detail;
            back.disabled = busy = false;
            note.textContent = '';
            panel.scrollTop = 0;
            return ++epoch;
        }

        function read(filter={}) {
            return discover(contact,filter);
        }

        function failure(retry, text=t.actionReadFailed) {
            reset();
            note.textContent = text;
            content.append(button(t.refresh,retry));
        }

        function row(entry, subtitle, choose) {
            const node = button('',()=>{
                listing = {id:entry.id,top:panel.scrollTop,pages};
                choose();
            },'row');
            node.dataset.entry = entry.id;
            node.append(element('strong',title(entry)),element('small',subtitle));
            return node;
        }

        async function list(cursor, restore) {
            if (!cursor) {
                pages = 0;
                origin = listing = null;
            }
            const n = cursor ? ++epoch : reset(false);
            note.textContent = t.loading;
            try {
                const page = await read(cursor ? {cursor} : {});
                if (!valid(n)) return;
                note.textContent = '';
                if (!cursor) {
                    const missing = pending.get(chat);
                    if (missing) {
                        note.textContent = t.actionLost;
                        content.append(button(t.actionCheck,()=>verify(missing)));
                    }
                    if (page.actions.length) content.append(element('h3',t.actionChoices));
                    if (!page.actions.length && !page.items.length && !missing) content.append(element('p',t.actionNone));
                    for (const action of page.actions) {
                        content.append(row(action,action.description,()=>select(action)));
                    }
                    if (page.items.length) content.append(element('h3',t.actionHistory));
                }
                for (const task of page.items) {
                    content.append(row(task,status(task),()=>track(task.id)));
                }
                pages++;
                if (page.next_cursor && pages < restore?.pages) return list(page.next_cursor,restore);
                if (page.next_cursor) {
                    const more = button(t.more,()=>{ more.remove(); list(page.next_cursor); });
                    content.append(more);
                }
                if (!cursor || restore) content.append(button(t.refresh,()=>list()));
                if (restore) {
                    const target = Array.from(content.querySelectorAll('[data-entry]')).find(row=>row.dataset.entry===restore.id);
                    if (target) {
                        target.focus({preventScroll:true});
                        panel.scrollTop = restore.top;
                    }
                }
            } catch {
                if (valid(n)) failure(()=>list());
            }
        }

        function displayPreview(task, preview, target=content) {
            if (task.state!=='completed' || !preview || preview.task_id!==task.id || !preview.message_id
                || !Number.isFinite(Date.parse(preview.created_at))) return false;
            const card = questionBoard.preview(preview.form);
            if (!card) return false;
            target.append(element('small',t.taskPreview+' · '+date.format(new Date(preview.created_at))),card);
            return true;
        }

        function project(action,last,result,projection) {
            const source = result?.preview_task ?? last;
            if (source.action_id!==action.id || source.version!==action.version || !source.id
                || (source!==last && (source.id===last.id || last.state==='completed'))) return false;
            return displayPreview(source,result?.preview,projection);
        }

        function latestStatus(task) {
            return status(task)+(task.state==='recorded'?' · '+t.taskAwaitingClaim:'');
        }

        function unavailable() {
            offers.delete(chat);
            controls();
            failure(()=>list(),t.actionRefused);
        }

        async function select(item, restore) {
            const n = reset();
            note.textContent = t.loading;
            try {
                const result = await read({action_id:item.id});
                if (!valid(n)) return;
                const action = result.actions[0];
                // Executing consumes the selected revision. Back reads the current
                // revision of that version, without replaying the old selection.
                if (!shortcut(action) || action.id !== item.id || action.version !== item.version
                    || action.title !== item.title
                    || (restore ? action.revision < item.revision : action.revision !== item.revision)) {
                    return unavailable();
                }
                note.textContent = '';
                content.append(element('h3',title(action)),element('p',action.description));
                const last=result.items?.[0];
                const projection=element('div','');
                let update = false, details;
                if (last?.action_id===action.id && last.version===action.version && last.id) {
                    const prior=button('',()=>{
                        origin={action,top:panel.scrollTop};
                        track(last.id);
                    },'row taskLatest');
                    details=element('small',latestStatus(last));
                    prior.append(element('strong',t.taskLatest),details);
                    content.append(prior);
                    update = project(action,last,result,projection);
                    projection.hidden=!update;
                    content.append(projection);
                }
                const submit=editor(action,false,update);
                if (details) watchPreview(n,action,last,details,projection,submit);
                if (restore) {
                    content.querySelector('.taskLatest')?.focus({preventScroll:true});
                    panel.scrollTop = restore.top;
                }
            } catch (error) {
                if (!valid(n)) return;
                if (refused(error)) return unavailable();
                failure(()=>select(item,restore));
            }
        }

        // Only refresh the projection. Refreshing the editor would lose the
        // current selection and could overwrite edits made during the read.
        function watchPreview(n,action,last,details,projection,submit) {
            let checking=false;
            function replace(result) {
                projection.replaceChildren();
                projection.hidden=!project(action,last,result,projection);
                submit.textContent=projection.hidden?t.actionRequest:t.actionUpdate;
            }
            async function check() {
                if (!valid(n) || busy || checking) return;
                clearTimeout(timer);
                checking=true;
                try {
                    const result=await read({action_id:action.id});
                    if (!valid(n) || busy) return;
                    const fresh=result.actions[0], task=result.items?.[0];
                    if (fresh?.id!==action.id || fresh.version!==action.version
                        || fresh.revision!==action.revision || task?.id!==last.id
                        || task.action_id!==action.id || task.version!==action.version) {
                        return unavailable();
                    }
                    last=task;
                    details.textContent=latestStatus(last);
                    if (note.textContent===t.taskRetry) note.textContent='';
                    replace(result);
                } catch (error) {
                    if (!valid(n) || busy) return;
                    if (refused(error)) return unavailable();
                    note.textContent=t.taskRetry;
                    replace(null);
                } finally {
                    checking=false;
                    if (valid(n) && !busy) timer=setTimeout(check,30000);
                }
            }
            state.refresh=check;
            timer=setTimeout(check,30000);
        }

        const draftKey = (entry,answering) => entry.id+'?'+new URLSearchParams({
            kind:answering?'task':'action',contact,revision:entry.revision
        });
        function editor(entry, answering, update=false) {
            const card = element('div','','questionCard');
            card.dataset.state = 'open';
            const send = button(answering ? t.questionSend : update ? t.actionUpdate : t.actionRequest,()=>{
                if (busy || (fields && !fields.validate())) return;
                const values = fields?.payload();
                if (fields && !values?.answers?.length) {
                    note.textContent = t.questionNone;
                    return;
                }
                if (values) {
                    const bytes = new TextEncoder().encode(values.text).length;
                    if (bytes > 8192) {
                        note.textContent = t.questionTooLong.replace('%s',bytes).replace('%s',8192);
                        return;
                    }
                }
                submit(entry,answering,values ? {answers:values.answers} : {});
            },'questionSend');
            if (entry.form) {
                const key=draftKey(entry,answering);
                const notice=element('small','','questionDraft');
                notice.hidden=true;
                notice.setAttribute('role','status');
                const update = ()=>{
                    send.hidden = !fields.ready();
                    sharing?.update();
                };
                const onChange = ()=>{
                    update();
                    window.SoHubDrafts.save(key,fields.snapshot());
                };
                fields = window.SoHubForms.mount(card,{schema:entry.form,chat,messageId:entry.id,onChange});
                card.append(send,notice);
                sharing = window.SoHubContinuations?.offer(card,key,fields,update);
                send.hidden=!fields.ready();
                const form=fields;
                window.SoHubDrafts.load(key,notice).then(draft=>{
                    if (draft && !busy && form===fields && form.restore(draft)) update();
                });
            } else if (answering) {
                throw new Error('Missing question');
            }
            if (!entry.form) card.append(send);
            content.append(card);
            return send;
        }

        function show(task,receipt=false) {
            const n = reset();
            const value = element('small',status(task),'actionState');
            value.dataset.state = task.state;
            value.setAttribute('role','status');
            content.append(element('h3',title(task)),value);
            if (task.state==='recorded') content.append(element('p',t.taskAwaitingClaim));
            const projected = displayPreview(task,task.preview);
            const texts=[[t.taskInput,task.input_text],[t.taskResponse,task.answer_text],
                [null,task.detail],[t.taskResult,projected ? null : task.result]];
            for (const [heading,text] of texts) {
                if (!text) continue;
                if (heading) content.append(element('h3',heading));
                content.append(element('p',text,heading===t.taskResult ? 'taskResult' : ''));
            }
            const open = ['recorded','running','answered','cancel_requested','question'].includes(task.state);
            if (task.state === 'question') editor(task,true);
            if (open && task.state !== 'question') content.append(button(t.refresh,()=>track(task.id,task)));
            if (open && task.cancellable && task.state !== 'cancel_requested') {
                content.append(button(t.actionCancel,()=>submit(task,true,{cancel:true})));
            }
            observe(task,n,open,receipt);
        }

        function observe(task,n,open,receipt) {
            // A second screen can answer while this editor has focus. Compare
            // the authoritative revision before replacing any control.
            let checking=false;
            const schedule=()=>{
                if (valid(n)) timer=setTimeout(check,open ? 5000 : 30000);
            };
            async function check() {
                if (current!==state || !panel.open || epoch!==n || busy || checking) return;
                clearTimeout(timer);
                if (!valid(n)) return panel.close();
                const stamp=startRead();
                if (lateRead(stamp) || Date.now()<retryAt) return schedule();
                checking=true;
                try {
                    const fresh=await getTask(task.id);
                    if (!valid(n) || lateRead(stamp)) return;
                    if (fresh.revision<task.revision) throw Error('Stale task');
                    if (!receipt && fresh.revision===task.revision && fresh.state===task.state && fresh.preview?.message_id===task.preview?.message_id) {
                        if (note.textContent===t.taskRetry) note.textContent='';
                        return;
                    }
                    if (task.state==='question') window.SoHubDrafts.clear(draftKey(task,true));
                    show(fresh);
                } catch (error) {
                    if (!valid(n) || lateRead(stamp)) return;
                    if (refused(error)) {
                        if (task.state==='question') window.SoHubDrafts.clear(draftKey(task,true));
                        failure(()=>track(task.id),t.taskUnavailable);
                    }
                    else note.textContent=t.taskRetry;
                } finally {
                    checking=false;
                    schedule();
                }
            }
            state.refresh=check;
            if (receipt) void check();
            else schedule();
        }

        async function getTask(id) {
            const result=await read({task_id:id});
            const task=result.items[0];
            if (task?.id!==id) throw new Error('Task mismatch');
            if (task.state==='completed' && result.preview?.task_id===id) task.preview = result.preview;
            return task;
        }
        async function track(id, displayed) {
            clearTimeout(timer);
            const n = displayed ? ++epoch : reset();
            if (!displayed) note.textContent = t.loading;
            try {
                const task=await getTask(id);
                if (!valid(n)) return;
                show(task);
            } catch (error) {
                if (!valid(n)) return;
                if (refused(error)) return failure(()=>track(id),t.taskUnavailable);
                failure(()=>track(id,displayed));
                const last = displayed || (notice?.id===id && notice);
                if (last) {
                    content.prepend(element('p',summary(last)));
                }
            }
        }

        async function verify(id) {
            const n = reset();
            note.textContent = t.loading;
            try {
                const result = await read({original_request_id:id});
                if (!valid(n)) return;
                show(result.items[0]);
                if (pending.get(chat) === id) pending.delete(chat);
            } catch {
                if (valid(n)) failure(()=>verify(id),t.actionLost);
            }
        }

        async function submit(entry, respond, values) {
            if (busy || !valid(epoch)) return;
            if (!respond) origin = {action:entry,top:panel.scrollTop};
            const n = ++epoch;
            clearTimeout(timer);
            busy = back.disabled = true;
            fields?.setDisabled(true);
            for (const control of content.querySelectorAll('button')) control.disabled = true;
            const intent = {
                request_id:crypto.randomUUID(),expected_revision:entry.revision,
                expires_at:new Date(Date.now()+clockOffset+23*3600000).toISOString().replace(/\.\d+Z$/,'Z'),
                input:{contact_point_id:contact,...(respond ? {task_id:entry.id} : {action_id:entry.id,version:entry.version}),...values},
            };
            note.textContent = t.loading;
            pending.set(chat,intent.request_id);
            offers.delete(chat);
            try {
                const task = await request(respond ? 'tasks.respond.v1' : 'actions.execute.v1',intent);
                if (!task.id || task.version !== entry.version || (respond ? task.id : task.action_id) !== entry.id) {
                    throw new Error('Task mismatch');
                }
                if (pending.get(chat) === intent.request_id) pending.delete(chat);
                window.SoHubDrafts.clear(draftKey(entry,respond));
                if (!valid(n)) return;
                show(task,true);
                void syncHistory();
            } catch (error) {
                if ([400,403,404,409,410,413].includes(error.status)) {
                    if (pending.get(chat) === intent.request_id) pending.delete(chat);
                    if (valid(n)) {
                        if (respond && error.status===409) {
                            window.SoHubDrafts.clear(draftKey(entry,true));
                            return track(entry.id);
                        }
                        failure(()=>list(),refused(error)?t.taskUnavailable:t.actionRefused);
                    }
                } else if (valid(n)) {
                    reset();
                    note.textContent = t.actionLost;
                    content.append(button(t.actionCheck,()=>verify(intent.request_id)));
                }
            } finally {
                if (active===chat && chat.visit===visit) void menu(chat,true);
            }
        }

        panel.oncancel = event => {
            if (!back.hidden && !busy) {
                if (event.cancelable) {
                    event.preventDefault();
                    previous();
                } else if (notice) {
                    state.restoreParent = restoreSource;
                } else {
                    // Chromium can enforce a native close on repeated Back.
                    // Restore only the parent of this exact authorized visit.
                    state.restoreParent = () => {
                        delete state.restoreParent;
                        if (blocked || active!==chat || chat.visit!==visit || chat.point.id!==contact
                            || !available(chat) || !panel.isConnected) return false;
                        panel.showModal();
                        previous();
                        return true;
                    };
                }
            }
        };
        back.hidden = true;
        panel.showModal();
        if (notice) track(notice.id);
        else if (direct && pending.has(chat)) {
            const missing=pending.get(chat);
            reset();
            note.textContent=t.actionLost;
            content.append(button(t.actionCheck,()=>verify(missing)));
        }
        else if (direct) select(direct);
        else list();
    }

    return {available,menu,snapshot,open,summary,label,title};
})();
