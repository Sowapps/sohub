// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// One FIFO per conversation in the current authenticated document. No data crosses sign-out.
// Every queued send owns its reference, recipient, reply, delivery mode and attachment objects.
const outbox = (() => {
    const present = (chat,job) => !blocked && chats.get(chat.point.id) === chat && chat.queue[0] === job;
    const current = (chat,job) => present(chat,job) && canWrite(chat.point);
    const refresh = chat => { if (!blocked && active === chat) renderChat(); };
    // A receipt can commit while a send is waiting for its own answer.
    // Read the authorized history when the write releases the thread.
    function finishSend(chat) {
        chat.sending = false;
        if (!chat.refreshAfterSend) return;
        chat.refreshAfterSend = false;
        if (blocked || active !== chat) return;
        if (chat.syncing) chat.refreshAfterRead = true;
        else void syncHistory(false,true);
    }
    // The progress command is an ordinary, ordered reply, independent of the draft.
    function askProgress(chat,id) {
        if (blocked || active!==chat || !canWrite(chat.point) || recovery.pending(chat)
            || chat.ongoing?.id!==id || chat.ongoing.pending || chat.point.archived_at || !navigator.onLine) return;
        if (chat.queue.some(job=>job.intent?.input.in_reply_to===id && job.intent.input.content.text===t.progressRequest)) return;
        enqueue(chat,t.progressRequest,id,'queue',[]);
        refresh(chat);
        void drain(chat);
    }
    // Only a conversation already opened with a writable, recoverable draft
    // can accept new Android photos without a network connection.
    const canSubmit = chat => navigator.onLine || Boolean(/Android/i.test(navigator.userAgent)
        && chat.initialized && chat.authorized && chat.release && !chat.memoryOnly
        && chat.files?.length && attachments.supported(chat.point,chat.files));
    function submit(event) {
        event.preventDefault();
        const chat = active;
        if (!chat || blocked || !canWrite(chat.point) || $('#sendMessage').disabled || !canSubmit(chat)) return;
        if (new TextEncoder().encode(chat.text).length > 16384) {
            chat.notice = t.invalid;
            return controls();
        }
        const mode=chat.guide ?? timingPreferences.effective(chat);
        if (mode==='native' && !timingPreferences.native(chat)) {
            chat.notice=t.nativeUnavailable;
            return controls();
        }
        if (!attachments.supported(chat.point,chat.files || [])) {
            chat.notice=t.documentUnsupported;
            return controls();
        }
        const fallback = chat.files?.some(item=>item.document) ? t.document : t.image;
        enqueue(chat, chat.text.trim() ? chat.text : fallback, chat.reply, mode, chat.files || [],dictation?.origin?.(chat));
        dictation?.sent(chat);
        chat.text = chat.notice = '';
        chat.files = [];
        chat.reply = null;
        recovery.draft(chat);
        chat.guide = null;
        $('#draft').value = '';
        $('#draft').focus({preventScroll:true});
        refresh(chat);
        void drain(chat);
    }

    // Only a message that certainly never reached the session. An uncertain one could arrive twice.
    // One copy only: preparing, waiting here, or already in the history. Pictures alone share one text, so it proves nothing.
    const again = new Set();
    const copied = (chat,item) => again.has(item.id) || (!item.images?.length && !item.documents?.length && (chat.queue.some(job => job.intent?.input.content.text === item.text)
        || chat.history.slice(chat.history.findIndex(row => row.id === item.id)+1).some(row => row.direction === 'outgoing' && !row.observed && row.text === item.text)));
    const repeatable = (chat,item) => active === chat && !blocked && canWrite(chat.point) && rights.includes('messages.send') && item.direction === 'outgoing'
        && !item.observed && !item.answered && typeof item.text === 'string' && ['failed','expired'].includes(item.state) && !copied(chat,item);
    async function repeat(chat,item) {
        if (!repeatable(chat,item)) return;
        again.add(item.id);
        touch.say(t.resending);
        let files;
        try { files = await attachments.again(chat,item); }
        catch { again.delete(item.id); return touch.say(item.documents?.length ? t.missing : t.imageUnavailable); }
        if (active !== chat || blocked || !canWrite(chat.point)) { again.delete(item.id); return; }
        const known = chat.history.some(row => row.id === item.replyTo && !row.earlier);
        enqueue(chat, item.text, known ? item.replyTo : null, item.timing ?? 'queue', files,item.dictation);
        // The copy itself now prevents a second one, unless it holds pictures.
        if (!item.images?.length && !item.documents?.length) again.delete(item.id);
        refresh(chat);
        $('#history').scrollTop = $('#history').scrollHeight;
        void drain(chat);
    }

    function enqueue(chat, text, reply, mode, files, origin) {
        const content = {type:'text', version:1, text};
        transmission.bindFiles(content,files);
        if (origin) content.dictation = origin;
        if (mode!=='queue') content.timing = mode;
        const now = Date.now();
        const intent = {
            request_id: crypto.randomUUID(),
            expires_at: new Date(now + 15 * 60 * 1000).toISOString().replace(/\.\d+Z$/, 'Z'),
            input: {...(reply ? {in_reply_to:reply} : {target:{kind:'contact_point',id:chat.point.id}}),content},
        };
        const job = {intent, target:chat.point.id, files, state:'localQueued'};
        chat.queue.push(job);
        job.saving = true;
        job.saved = (async ()=>{
            if (!chat.memoryOnly && !blocked) {
                try { await recovery.save(chat,job); }
                catch { job.volatile = true; }
            }
            job.volatile ||= !job.slot;
            job.saving = false;
            refresh(chat);
        })();
        chat.last = intent;
    }

    async function accept(chat, job, result, fromHistory = false) {
        const {input} = job.intent;
        transmission.verify(job,result);
        if (!present(chat,job)) return;
        if (!await recovery.forget(job)) throw new Error('unavailable');
        if (!present(chat,job)) return;
        chat.change = (chat.change || 0) + 1;
        const item = chat.history.find(i => i.id === result.id);
        // A paginated read places its own row at the original position.
        if (!item && !fromHistory) chat.history.push({id:result.id, direction:'outgoing', acceptedAt:result.created_at,
            text:input.content.text, images:input.content.images, documents:input.content.documents, replyTo:input.in_reply_to,
            timing:input.content.timing, dictation:input.content.dictation, state:result.deliveries[0].state});
        attachments.sent(job);
        chat.queue.shift();
    }

    // A history row can settle a lost response. Apply the same content
    // checks and durable retirement as the direct request lookup.
    async function confirm(chat,job,receipt) {
        if (chat.sending || chat.collecting || !present(chat,job) || !job.uncertain) return false;
        chat.sending = true;
        try {
            await accept(chat,job,receipt,true);
            return !present(chat,job);
        } catch {
            // A mismatch or failed local deletion still needs a lookup.
            return false;
        } finally {
            finishSend(chat);
            if (active !== chat) recovery.leave(chat);
            if (!blocked && chat.queue.length) queueMicrotask(()=>drain(chat));
        }
    }

    const expired = job => Date.parse(job.intent.expires_at) <= Date.now();
    const delays = [1,2,5,10,30,60];
    let onlineEpoch = 0;
    function defer(job,error,epoch) {
        const step = Math.min(job.attempt || 0,delays.length-1);
        const delay = Math.round(delays[step] * (900 + Math.random()*200));
        job.attempt = step+1;
        job.serverAt = error.resumeAt || 0;
        job.resumeAt = Math.max(job.serverAt,Date.now() + (epoch===onlineEpoch ? delay : 0));
        job.state = 'retryScheduled';
    }
    function guard(chat,job) {
        const point = chat.point;
        if (expired(job)) throw new Error('expired');
        if (!current(chat,job) || job.target !== point.id
            || (point.session_until && Date.parse(point.session_until)<=Date.now())
            || !attachments.supported(point,job.files)
            || (job.intent.input.content.timing && !point.capabilities.includes('turn.steer.v1'))) {
            throw new Error('unsupported_capability');
        }
        if (!navigator.onLine) throw new Error('offline');
    }
    async function drain(chat) {
        const job = chat.queue[0];
        if (!job || chat.sending || chat.collecting || chat.formPending || !current(chat,job)
            || job.damaged || job.stop || expired(job) || !navigator.onLine) return;
        clearTimeout(job.wake);
        if (job.resumeAt > Date.now()) {
            if (job.state !== 'waitingWindow') job.state = 'retryScheduled';
            const wake = Math.min(job.resumeAt,Date.parse(job.intent.expires_at));
            job.wake = setTimeout(()=>{
                if (!current(chat,job)) return;
                if (job.state==='waitingWindow') void recovery.revisit(chat);
                else void drain(chat);
            },wake-Date.now()+10);
            refresh(chat);
            return;
        }
        chat.sending = true;
        const epoch = onlineEpoch;
        let submitted = false;
        try {
            await job.saved;
            if (!current(chat,job)) return;
            if (job.background) {
                job.state = 'backgroundSend';
                refresh(chat);
                const retired = await recovery.reconcile(job);
                if (!retired || !current(chat,job)) return;
                transmission.bindFiles(job.intent.input.content,job.files);
                job.uncertain = true;
                const receipt = await request('messages.get.v1?original_request_id='+job.intent.request_id);
                await accept(chat,job,receipt);
                return;
            }
            if (!await recovery.first(chat,job)) {
                job.state = 'waitingWindow';
                job.crossWait = Math.min(5000, (job.crossWait || 250)*2);
                job.resumeAt = Date.now()+job.crossWait;
                return;
            }
            if (!current(chat,job)) return;
            if (job.uncertain) {
                // A failed lookup is not evidence that the write was lost.
                // Only an explicit absence permits the original idempotent POST.
                job.state = 'checkingSend';
                refresh(chat);
                try {
                    const result = await request('messages.get.v1?original_request_id=' + job.intent.request_id);
                    await accept(chat,job,result);
                    return;
                } catch (error) {
                    if (error.status !== 404 || error.message !== 'not_found') throw error;
                    job.uncertain = false;
                }
            }
            guard(chat,job);
            if (job.files.length) {
                job.state = 'uploading';
                refresh(chat);
                await attachments.upload(job,()=>guard(chat,job));
            }
            guard(chat,job);
            job.state = 'pending';
            refresh(chat);
            submitted = true;
            await accept(chat,job,await request('messages.send.v1',job.intent));
        } catch (error) {
            if (!present(chat,job)) return;
            const code = error.message;
            const rejected = {invalid_input:'invalid',not_found:'missing',unsupported_capability:'missing',
                expired:'expired',request_conflict:'uncertain'};
            const refused = error.status===429 || code==='rate_limited';
            const transient = refused || error.status===408 || error.status===425 || error.status>=500;
            const definite = !transient && (Object.hasOwn(rejected,code) || (error.status>=400 && error.status<500));
            if (expired(job)) job.stop = 'expired';
            else if (definite) {
                if (job.uncertain) job.stop = 'uncertain';
                else if (Object.hasOwn(rejected,code)) job.stop = rejected[code];
                else if ([401,403,404].includes(error.status)) job.stop = 'missing';
                else job.stop = submitted ? 'invalid' : 'imageFailed';
            } else {
                if (submitted && !refused) job.uncertain = true;
                if (job.uncertain && !rights.includes('messages.get')) job.stop = 'uncertain';
                else defer(job,error,epoch);
            }
            try { if (!job.background) await recovery.checkpoint(job); }
            catch {
                // A stale saved copy must not forget a refusal or a server wait.
                await recovery.forget(job);
                job.volatile = true;
            }
        } finally {
            finishSend(chat);
            refresh(chat);
            if (active !== chat) recovery.leave(chat);
            if (!blocked && chat.queue.length) void drain(chat);
        }
    }

    async function discard(chat,job) {
        if (!present(chat,job) || chat.sending || (!job.damaged && !canWrite(chat.point))) return;
        if (job.uncertain && !expired(job) && !job.stop) return;
        // A disappearing bubble is a promise that a reload cannot send it.
        chat.sending = true;
        const removed = job.background
            ? await transmission.lock(scope,job.target,()=>recovery.forget(job))
            : await recovery.forget(job);
        if (!removed && !job.damaged) {
            job.stop = 'heldSend';
            await recovery.checkpoint(job).catch(()=>{});
        }
        finishSend(chat);
        if (!present(chat,job)) return;
        if (removed) {
            for (const file of job.files) URL.revokeObjectURL(file.url);
            chat.queue.shift();
        }
        refresh(chat);
        if (active !== chat) recovery.leave(chat);
        void drain(chat);
    }

    function render(chat, history) {
        for (const job of chat.queue) {
            const bubble = element('article','','outgoing local');
            if (job.damaged) {
                bubble.append(element('p',t.damagedSend));
                if (job === chat.queue[0]) {
                    const remove = element('button',t.removeSaved);
                    remove.type = 'button';
                    remove.onclick = () => discard(chat,job);
                    bubble.append(remove);
                }
                history.append(bubble);
                continue;
            }
            const {content,in_reply_to} = job.intent.input;
            if (in_reply_to) bubble.append(element('blockquote',shortQuote(chat.history.find(row=>row.id===in_reply_to))));
            attachments.queued(bubble,job);
            const first = job === chat.queue[0];
            const delayed = job.state==='retryScheduled';
            const offlinePhoto = !navigator.onLine && job.files.length && job.slot && !job.uncertain;
            const status = chat.point.archived_at ? t.undelivered : expired(job) ? t.expired
                : job.saving ? t.savingHere : job.stop ? t[job.stop]
                : offlinePhoto ? t.localQueued+' · '+t.offlineMessage
                : first && !navigator.onLine ? t.retryOnline
                // It may already have arrived: what comes next is a check, not another send.
                : delayed ? (job.uncertain ? t.unknown+' · '+t.checkAgain : t.retryScheduled)+' · '
                    +new Date(job.resumeAt).toLocaleTimeString(document.documentElement.lang)
                : t[job.state];
            const caption = offlinePhoto && content.text===t.image ? t.image+' · '+job.files.length : content.text;
            const origin = content.dictation==='mixed' ? t.voiceMixed : content.dictation==='dictated' ? t.voiceOnly : '';
            bubble.append(element('p',caption),element('small',(origin ? origin+' · ' : '')+status));
            if (job.volatile) bubble.append(element('small',t.memoryOnly));
            if (first && !chat.sending && canWrite(chat.point) && (delayed || job.stop || expired(job))) {
                if (!expired(job) && (job.stop ? ['invalid','imageFailed'].includes(job.stop) : delayed)) {
                    const retry = element('button',t.retrySend,'retrySend');
                    retry.type = 'button';
                    retry.disabled = !navigator.onLine || job.serverAt>Date.now();
                    retry.onclick = async () => {
                        if (!current(chat,job) || chat.sending || !navigator.onLine || job.serverAt>Date.now()) return;
                        job.stop = null;
                        job.resumeAt = 0;
                        if (job.background) await transmission.lock(scope,job.target,()=>recovery.checkpoint(job));
                        void drain(chat);
                    };
                    bubble.append(retry);
                }
                if (!job.uncertain || expired(job) || job.stop) {
                    const cancel = element('button',job.uncertain || job.stop==='uncertain' ? t.removeSaved : t.cancel);
                    cancel.type = 'button';
                    cancel.onclick = () => discard(chat,job);
                    bubble.append(cancel);
                }
            }
            history.append(bubble);
        }
    }

    // Navigation can interrupt deferred scripts before app.js creates its state.
    function bind() {
        window.addEventListener('online', () => {
            ++onlineEpoch;
            for (const chat of chats.values()) {
                const head = chat.queue[0];
                if (head?.state==='retryScheduled') head.resumeAt = head.serverAt || 0;
                if (head) { refresh(chat); void drain(chat); }
            }
        });
        window.addEventListener('offline',()=>{ if (active?.queue.length) refresh(active); });
        window.addEventListener('beforeunload',event=>{
            if (!blocked && [...chats.values()].some(chat=>chat.draftSaving || chat.draftFailed || chat.queue.some(job=>!job.slot))) {
                event.preventDefault();
                event.returnValue = true;
            }
        });
    }
    return {bind,canSubmit,submit,askProgress,render,drain,repeatable,repeat,confirm};
})();
