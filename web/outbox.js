// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// One FIFO per conversation in the current authenticated document. No data crosses sign-out.
// Every queued send owns its reference, recipient, reply, delivery mode and attachment objects.
const outbox = (() => {
    const present = (chat,job) => !blocked && chats.get(chat.point.id) === chat && chat.queue[0] === job;
    const current = (chat,job) => present(chat,job) && canWrite(chat.point);
    const refresh = chat => { if (!blocked && active === chat) renderChat(); };
    function submit(event) {
        event.preventDefault();
        const chat = active;
        if (!chat || blocked || !canWrite(chat.point) || $('.primary').disabled || !navigator.onLine) return;
        if (new TextEncoder().encode(chat.text).length > 16384) {
            chat.notice = t.invalid;
            return controls();
        }
        const content = {type:'text', version:1, text:chat.text.trim() ? chat.text : t.image};
        if (chat.point.capabilities.includes('turn.steer.v1')
            && (chat.guide ?? timingPreferences.effective(chat))) content.timing = 'steer';
        const now = Date.now();
        const intent = {
            request_id: crypto.randomUUID(),
            expires_at: new Date(now + 15 * 60 * 1000).toISOString().replace(/\.\d+Z$/, 'Z'),
            input: {...(chat.reply ? {in_reply_to:chat.reply} : {target:{kind:'contact_point',id:chat.point.id}}),content},
        };
        const job = {intent, target:chat.point.id, files:chat.files || [], state:'localQueued'};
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
        chat.text = chat.notice = '';
        chat.files = [];
        chat.reply = null;
        recovery.draft(chat);
        chat.guide = null;
        chat.last = intent;
        $('#draft').value = '';
        $('#draft').focus({preventScroll:true});
        refresh(chat);
        void drain(chat);
    }

    function accept(chat, job, result) {
        const {input} = job.intent;
        if (!result?.id || !result.deliveries?.[0] || result.in_reply_to !== input.in_reply_to
            || (result.content && result.content.text !== input.content.text)) throw new Error('request_conflict');
        if (!present(chat,job)) return;
        chat.change = (chat.change || 0) + 1;
        const item = chat.history.find(i => i.id === result.id);
        if (!item) chat.history.push({id:result.id, direction:'outgoing', acceptedAt:result.created_at,
            text:input.content.text, images:input.content.images, replyTo:input.in_reply_to,
            timing:input.content.timing, state:result.deliveries[0].state});
        recovery.forget(job);
        attachments.sent(job);
        chat.queue.shift();
    }

    async function drain(chat) {
        const job = chat.queue[0];
        if (!job || chat.sending || chat.collecting || chat.formPending || !current(chat,job) || job.error || !navigator.onLine) return;
        if (job.damaged) return;
        if (job.held && !job.uncertain) {
            job.state = 'heldSend';
            refresh(chat);
            return;
        }
        if (job.resumeAt > Date.now()) {
            if (job.state !== 'waitingWindow') job.state = 'localQueued';
            clearTimeout(job.wake);
            job.wake = setTimeout(()=>{
                if (current(chat,job)) {
                    if (job.state==='waitingWindow') void recovery.revisit(chat);
                    else void drain(chat);
                }
            },job.resumeAt-Date.now()+10);
            refresh(chat);
            return;
        }
        chat.sending = true;
        let submitted = false;
        try {
            await job.saved;
            if (!current(chat,job)) return;
            if (!await recovery.first(chat,job)) {
                job.state = 'waitingWindow';
                job.crossWait = Math.min(5000, (job.crossWait || 250)*2);
                job.resumeAt = Date.now()+job.crossWait;
                return;
            }
            if (!current(chat,job)) return;
            if (job.uncertain) {
                // A missing acknowledgement can only trigger a read, never another POST.
                job.state = 'checkingSend';
                refresh(chat);
                const result = await request('messages.get.v1?original_request_id=' + job.intent.request_id);
                accept(chat,job,result);
            } else {
                if (Date.parse(job.intent.expires_at) <= Date.now()) {
                    job.error = t.expired;
                    return;
                }
                if (job.files.length) {
                    job.state = 'uploading';
                    refresh(chat);
                    job.intent.input.content.images = await attachments.upload(job);
                }
                if (!current(chat,job)) return;
                job.state = 'pending';
                refresh(chat);
                submitted = true;
                accept(chat,job,await request('messages.send.v1',job.intent));
            }
        } catch (error) {
            if (!present(chat,job)) return;
            const code = error.message;
            const rejected = {rate_limited:t.throttled, invalid_input:t.invalid, not_found:t.missing,
                unsupported_capability:t.missing, expired:t.expired};
            // A 429 with a bounded delay was refused before admission. Preserve
            // the request and its deadline. Never apply this to ambiguous failures.
            if (code === 'rate_limited' && error.resumeAt && !job.backedOff) {
                job.backedOff = true;
                job.resumeAt = error.resumeAt;
            }
            else if (job.uncertain) {
                job.missing = code === 'not_found';
                job.error = job.missing ? t.noProof : t.uncertain;
            }
            else if (code === 'offline') job.error = t.offlineMessage;
            else if (!submitted) job.error = t.imageFailed;
            else if (Object.hasOwn(rejected,code)) job.error = rejected[code];
            else {
                job.uncertain = true;
                if (!rights.includes('messages.get') || code === 'request_conflict') job.error = t.uncertain;
                setTimeout(()=>{if (present(chat,job) && job.uncertain) refresh(chat);},
                    Math.max(0,Date.parse(job.intent.expires_at)-Date.now()+100));
            }
        } finally {
            chat.sending = false;
            refresh(chat);
            if (active !== chat) recovery.leave(chat);
            if (!blocked && canWrite(chat.point) && chat.queue[0] && !chat.queue[0].error) void drain(chat);
        }
    }

    function discard(chat,job) {
        if (!present(chat,job) || chat.sending || (!job.damaged && !canWrite(chat.point))) return;
        recovery.forget(job);
        for (const file of job.files) URL.revokeObjectURL(file.url);
        chat.queue.shift();
        refresh(chat);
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
            bubble.append(element('p',content.text),element('small',chat.point.archived_at ? t.undelivered
                : Date.parse(job.intent.expires_at) <= Date.now() ? t.expired
                : job.saving ? t.savingHere : job.held && (job.missing || !job.uncertain) ? t.heldSend : job.error || t[job.state]));
            if (job.volatile) bubble.append(element('small',t.memoryOnly));
            if (job.held && job === chat.queue[0] && canWrite(chat.point) && (!job.uncertain || job.missing)) {
                const resume = element('button',t.resumeSending,'resumeSending');
                resume.type = 'button';
                resume.disabled = !navigator.onLine || Date.parse(job.intent.expires_at) <= Date.now();
                resume.onclick = () => {
                    if (!current(chat,job) || chat.sending || !navigator.onLine) return;
                    for (const entry of chat.queue) {
                        if (entry.damaged) break;
                        if (entry.held) entry.uncertain = entry.held = false;
                    }
                    job.missing = job.uncertain = false;
                    job.error = '';
                    void drain(chat);
                };
                const remove = element('button',t.removeSaved);
                remove.type = 'button';
                remove.onclick = () => discard(chat,job);
                bubble.append(resume,remove);
                history.append(bubble);
                continue;
            }
            if (job.error && canWrite(chat.point)) {
                const expired = Date.parse(job.intent.expires_at) <= Date.now();
                const retry = element('button',job.uncertain ? t.check : t.retrySend,'retrySend');
                retry.type = 'button';
                retry.disabled = !navigator.onLine || (job.uncertain && !rights.includes('messages.get'))
                    || (!job.uncertain && expired);
                retry.onclick = () => {
                    if (!current(chat,job) || chat.sending) return;
                    job.error = '';
                    void drain(chat);
                };
                bubble.append(retry);
                // After a negative lookup an explicit retry reuses the exact same
                // request, including its original deadline. A racing commit deduplicates.
                if (job.uncertain && job.missing && !expired) {
                    const replay = element('button',t.retrySend);
                    replay.type = 'button';
                    replay.disabled = !navigator.onLine;
                    replay.onclick = () => {
                        if (!current(chat,job) || chat.sending || !job.missing || !navigator.onLine) return;
                        job.missing = job.uncertain = false;
                        job.error = '';
                        void drain(chat);
                    };
                    bubble.append(replay);
                }
                if (job.held || !job.uncertain || expired) {
                    const cancel = element('button',job.held ? t.removeSaved : t.cancel);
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
            for (const chat of chats.values()) {
                const head = chat.queue[0];
                if (head?.uncertain && !head.missing) head.error = '';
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
    return {bind,submit,render,drain};
})();
