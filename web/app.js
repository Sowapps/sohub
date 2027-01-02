// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

const $ = selector => document.querySelector(selector);
const t = JSON.parse(document.body.dataset.copy);
const rights = JSON.parse(document.body.dataset.operations);
const readTimeout = Number(document.body.dataset.readTimeout);
const scope = document.body.dataset.scope;
const chats = new Map();
let view = $('nav button')?.dataset.view;
let active = null;
let dictation = null;
let generation = 0;
let next = null;
let directoryUpdate;
let blocked = false;
const draftEditor = bindDraftEditor($('#draft'));
let typing;
let retryAt = 0;
let loadingDirectory = false;
let directoryPages = 1;
let directorySnapshot;
// Reads are stamped with the suspension epoch they start in. A response that finishes after
// a suspension (or while hidden/offline) keeps its content but never counts as a live sample.
let readEpoch = 0;
const suspendedActivity = new WeakSet();
const startRead = () => document.hidden || !navigator.onLine ? -1 : readEpoch;
const lateRead = epoch => epoch !== readEpoch || document.hidden || !navigator.onLine;
function holdActivity(data) {
    if (data && typeof data === 'object') suspendedActivity.add(data);
}
let connectionStarted = 0;
let connectingOffer;
try {
    connectionStarted = Number(sessionStorage.getItem('sohub-connecting-'+scope)) || 0;
    connectingOffer = sessionStorage.getItem('sohub-offer-'+scope);
} catch {}

function connectionNotice() {
    if (!connectionStarted || view !== 'contacts' || $('#search').value) return '';
    const elapsed = Date.now() - connectionStarted;
    if (elapsed < 12000) return connectingOffer ? t.approved : t.linkWaiting;
    if (elapsed < 120000) return t.linkDelayed;
    return t.linkCheck;
}

function directoryNotice(any) {
    if (any && !connectingOffer && view === 'contacts' && !$('#search').value && connectionStarted) {
        connectionStarted = 0;
        try { sessionStorage.removeItem('sohub-connecting-'+scope); } catch {}
    }
    return connectionNotice() || (any ? '' : t.blank);
}

function element(tag, text, className = '') {
    const node = document.createElement(tag);
    node.textContent = text;
    node.className = className;
    return node;
}

function endAccess(preserve = false) {
    if (blocked) return;
    delete document.body.dataset.notice;
    recovery.close(preserve);
    // Leaving the page is not signing out.
    if (!preserve) {
        deviceList.clear();
        try { localStorage.removeItem(listStore); } catch {}
    }
    blocked = true;
    document.dispatchEvent(new Event('sohub-ended'));
    ++generation;
    attachments.clear();
    for (const chat of chats.values()) questionForget(chat);
    chats.clear();
    knownLists.clear();
    directorySnapshot = null;
    next = null;
    active = null;
    void accessEnded(t,scope);
}

function throttle(response) {
    const delay = response.headers.get('Retry-After');
    if (response.status !== 429 || !/^[1-9][0-9]?$/.test(delay) || Number(delay)>60) return;
    retryAt = Math.max(retryAt, Date.now()+Number(delay)*1000);
    throw Object.assign(new Error('rate_limited'),{status:response.status,resumeAt:retryAt});
}

let nextScreenCheck=0;
async function request(path, write, recent, timeout = readTimeout) {
    if (blocked || !navigator.onLine) throw new Error('offline');
    const headers = { 'X-SoHub-View': scope };
    if (recent) headers['X-SoHub-Recent'] = ['v1',...recent.keys()].join(',');
    if (write) headers['Content-Type'] = 'application/json';
    const started = Date.now();
    if (!write && !document.hidden && started>=nextScreenCheck && $('#allowScreens')) {
        headers['X-SoHub-Saved']='1';
        nextScreenCheck=started+4000;
    }
    const response = await fetch('/app/v1/' + path, {
        method: write ? 'POST' : 'GET', headers, body: write && JSON.stringify(write),
        cache: 'no-store', credentials: 'same-origin', redirect: 'error', signal: AbortSignal.timeout(timeout),
    });
    if (response.ok && response.headers.get('X-SoHub-Saved')==='1')
        document.dispatchEvent(new Event('sohub-screen-request'));
    const after = response.headers.get('Retry-After')?.trim() || '';
    const deadline = /^\d+$/.test(after) ? Date.now() + Number(after) * 1000 : Date.parse(after);
    const resumeAt = Number.isSafeInteger(deadline) && deadline > Date.now() ? deadline : 0;
    const failure = code => Object.assign(new Error(code), {status: response.status, resumeAt});
    if ([401, 403].includes(response.status)) {
        endAccess();
        throw failure('denied');
    }
    observeClock(response, started);
    throttle(response);
    if (response.status === 429 || response.status === 503) {
        retryAt = Math.max(retryAt, resumeAt || Date.now() + (response.status === 429 ? 30000 : 3000));
    }
    let payload;
    try { payload = await response.json(); }
    catch { throw failure('unavailable'); }
    if (!response.ok || !payload?.result) throw failure(payload?.error?.code || 'unavailable');
    if (write && payload.request_id !== write.request_id) throw failure('unavailable');
    if (recent && payload.recent) {
        const order = payload.recent, changes = payload.result.items;
        if (!Array.isArray(order) || order.length>5 || new Set(order).size!==order.length
            || !order.every(key=>/^[a-f0-9]{64}$/.test(key))) throw failure('unavailable');
        let index = 0;
        const rows = order.map(key=>recent.get(key) || changes[index++]);
        if (index!==changes.length || rows.some(item=>!item)) throw failure('unavailable');
        payload.result.items = rows;
        payload.result.recent = new Map(order.map((key,i)=>[key,rows[i]]));
    }
    return payload.result;
}

function network() {
    if (blocked) return;
    const online = navigator.onLine;
    $('#network').hidden = online;
    if (!online) {
        const updated = active ? active.updated : directoryUpdate;
        const seconds = updated ? Math.max(0, Math.floor((Date.now() - updated) / 1000)) : 0;
        const unit = seconds >= 3600 ? 'hour' : seconds >= 60 ? 'minute' : 'second';
        const elapsed = Math.floor(seconds / (unit === 'hour' ? 3600 : unit === 'minute' ? 60 : 1));
        const elapsedText = new Intl.RelativeTimeFormat(document.documentElement.lang).format(-elapsed, unit);
        const time = updated && new Date(updated).toLocaleTimeString(document.documentElement.lang);
        $('#network').textContent = updated ? t.offline + ' ' + time + ' (' + elapsedText + ')' : t.never;
    }
    // Touching it while offline asks the server again. See network.js.
    if (!online) $('#refresh').disabled = false;
    $('#more').disabled = !online;
    $('#search').disabled = !online;
    controls();
}

const previews = new WeakMap();
// A quoted message can be older than the page read so far. Read that one alone, and say missing only when it is.
const quotes = new Map();
async function quoted(chat, id, node) {
    if (!quotes.has(id)) quotes.set(id,rights.includes('messages.get') ? request('messages.get.v1?message_id='+id)
        .then(found => shortQuote({id:found.id, text:found.content?.text, form:found.content?.form, caption:found.content?.caption,
            decision:questionBoard.decision(found.content?.answers), replyTo:found.in_reply_to,
            earlier:found.contact_point_id === chat.point.id ? null : found.contact_point_id}, chat))
        .catch(error => {
            // An earlier part of the conversation cannot be read alone. Its text comes with the older messages, one touch away.
            const whole = error.message === 'not_found' && !chat.cursor;
            if (!whole) quotes.delete(id);
            return whole ? t.missingQuote : '';
        }) : Promise.resolve(''));
    node.textContent = t.olderMessage;
    const text = await quotes.get(id);
    if (text && node.isConnected && active === chat) node.textContent = text;
}
function shortQuote(item, chat = active) {
    if (!item?.text) return t.missingQuote;
    const summary = questionBoard.summary(item,chat?.history || []);
    if (summary) return summary;
    if (previews.has(item)) return previews.get(item);
    const chars = Array.from(messageView.preview(item.text).trim().replace(/\s+/gu, ' '));
    const preview = chars.slice(0, 72).join('') + (chars.length > 72 ? '…' : '');
    previews.set(item,preview);
    return preview;
}

// The first message that this one waits for. A forced message takes the earlier ones with it and passes over an uncertain one, and an uncertain one
// stops holding the others at its own deadline.
function blocker(item, chat) {
    const guide = item.timing === 'steer' || !!item.forcedAt;
    return chat.history.slice(0,chat.history.indexOf(item)).find(row=>!row.earlier && row.direction==='outgoing' && !row.observed
        && !row.answered && !row.withheldAt && !row.withdrawnAt
        && (row.state==='recorded' || (row.state==='unknown' && !guide && !(Date.parse(row.expiresAt) <= Date.now())) || (guide && row.state==='transmitted' && row.queuedAt && !row.startedAt)));
}

// Why this message is still waiting: an earlier one, a person's decision, or the state of the session.
function queuedKind(item, chat) {
    const before = blocker(item, chat);
    if (item.forcedAt && before?.state !== 'transmitted') return 'forced';
    return before ? 'behind' : item.timing === 'steer' ? 'guide' : item.timing === 'native' ? 'native' : 'true';
}

function byline(item, chat) {
    const line = element('span','','byline'), mine = item.direction !== 'incoming' || item.observed === 'local';
    line.append(element('bdi', mine ? t.you : chat.point.name));
    // A message recovered later keeps its place in the conversation, not the instant of its recovery.
    const stamp = item.placedAt || item.acceptedAt, at = stamp && new Date(stamp);
    if (at) {
        const today = at.toDateString() === new Date().toDateString();
        const time = element('time', at.toLocaleString(document.documentElement.lang, {hour:'2-digit',minute:'2-digit',
            ...(today ? {} : {day:'2-digit',month:'2-digit'})}));
        time.dateTime = stamp;
        line.append(' · ', time);
    }
    return line;
}

// A request to interrupt does not prove that the current turn took it.
// Only a client queue receipt confirms a separate follow-up.
function separateFollowUp(item) {
    return !!item.queuedAt && (item.timing === 'steer' || !!item.forcedAt);
}

function deliveryLabel(item, chat) {
    const fallback = t[item.state] || t.unknown;
    if (item.observed || item.direction === 'incoming') return fallback;
    const separate = separateFollowUp(item);
    const guide = (item.timing === 'steer' || item.forcedAt) && !separate;
    if (item.answered) return t.replyReceived;
    if (item.withheldAt) return t.replyWithheld;
    if (item.withdrawnAt) return t.withdrawn;
    if (!item.earlier && item.steerReason && !item.startedAt && ['recorded','transmitted'].includes(item.state)
        && freshActivity(chat.point)) {
        const reason = {queue:t.steerQueue, unsupported:t.steerUnsupported,
            editor:guideLabel(chat.point)===t.guidePending ? t.steerEditor : guideLabel(chat.point), unconfirmed:t.steerUnconfirmed}[item.steerReason];
        if (reason) return reason;
    }
    if (item.state === 'recorded' && !item.earlier) {
        const kind = queuedKind(item, chat);
        return kind === 'behind' ? t.guideBehind : kind === 'forced' ? forcedLabel(chat.point) : kind === 'guide' ? guideLabel(chat.point) : queueLabel(chat.point,kind==='native');
    }
    if (item.state !== 'transmitted') return fallback;
    if (item.startedAt) return t.clientStarted;
    if (item.retrievedAt) return t.textRetrieved;
    if (item.referencedAt) return t.referenceOnly;
    if (separate) return t.separateQueued;
    if (guide) return t.guideSent;
    if (item.queuedAt) return t.clientQueue;
    return chat.point.session_until ? t.submittedOnly : fallback;
}

function canReply(chat, item) {
    return active === chat && !item.earlier && !blocked && canWrite(chat.point)
        && item.observed !== 'local' && typeof item.text === 'string'
        && ['received','read','transmitted'].includes(item.state)
        && chat.history.some(row => row.id === item.id && row.text === item.text && row.direction === item.direction
            && row.observed === item.observed && ['received','read','transmitted'].includes(row.state));
}

function selectReply(chat, item) {
    if (!canReply(chat, item) || recovery.pending(chat)) return;
    chat.reply = item.id;
    recovery.draft(chat);
    controls();
    const field = $('#draft');
    field.focus({preventScroll:true});
    requestKeyboard(field);
}

function cancelReply() {
    if (!active) return;
    active.reply = null;
    recovery.draft(active);
    controls();
    $('#draft').focus({preventScroll:true});
}

const cancelQuote = $('#cancelReply');
cancelQuote?.addEventListener('click', cancelReply);
// Android can suppress the synthetic click immediately following a swipe.
let cancelTouch;
cancelQuote?.addEventListener('touchstart', event => {
    cancelTouch = event.touches.length === 1 ? event.touches[0] : null;
}, {passive:true});
cancelQuote?.addEventListener('touchend', event => {
    const start = cancelTouch, end = event.changedTouches[0];
    cancelTouch = null;
    if (!start || !event.cancelable || event.touches.length || start.identifier !== end.identifier
        || Math.hypot(start.clientX-end.clientX,start.clientY-end.clientY) > 10
        || !cancelQuote.contains(document.elementFromPoint(end.clientX,end.clientY))) return;
    event.preventDefault();
    cancelReply();
}, {passive:false});

// Entering a conversation leaves the keyboard closed and the draft untouched.
function focusThread() {
    // Keep an accessible reading position without activating a control.
    $('#conversation h1').focus({preventScroll:true});
}

// Only an explicit action on the editor asks for the keyboard.
function requestKeyboard(field) {
    if (document.hidden || document.activeElement !== field || field.readOnly || !navigator.userActivation?.isActive) return;
    try { navigator.virtualKeyboard?.show(); } catch { /* Native focus remains available. */ }
}
// One row owns what a thread read has to say: first load, refusal or failure.
function historyState(chat, pending) {
    const state = chat.refused ? 'refused'
        : pending ? (chat.history.length ? '' : 'loading')
        : chat.readFailed && navigator.onLine ? 'failed' : '';
    const history = $('#history');
    let row = history.querySelector(':scope > .historyState');
    if (row && row.dataset.state !== state) { row.remove(); row = null; }
    if (!state || row) return state;
    row = element('div','','historyState');
    row.dataset.state = state;
    const text = {refused:t.missing, loading:t.loading, failed:t.historyReadFailed}[state];
    const message = element('span',text);
    message.setAttribute('role','status');
    row.append(message);
    if (state !== 'loading') {
        const button = element('button',state === 'refused' ? t.backMessages : t.messageReadRetry);
        button.type = 'button';
        button.onclick = state === 'refused' ? () => navigate('contacts') : retryHistory;
        row.append(button);
    }
    history.append(row);
    return state;
}

function retryHistory() {
    if (!active || active.refused || blocked) return;
    active.readFailed = false;
    if (!active.syncing) return void syncHistory();
    // A quiet read is already on its way: show it rather than adding another.
    active.refreshingChat = true;
    controls();
}

// A refused thread keeps nothing readable. Its saved draft is neither opened nor erased.
function withdrawHistory(chat) {
    chat.refused = true;
    chat.readFailed = false;
    chat.authorized = false;
    chat.history = [];
    chat.gap = 0;
    chat.expanded = false;
    chat.cursor = chat.recent = chat.warm = chat.ongoing = chat.previousDraft = null;
    chat.updated = chat.historyScope = chat.confirmedTail = undefined;
    recovery.leave(chat);
    quotes.clear();
    $('#threadDrawer')?.close();
    $('#messageOptions')?.close();
    $('#mediaDialog')?.close();
    $('#agentActions')?.close();
}

function controls() {
    if (!active || blocked) return;
    const chat = active;
    showWork(chat);
    if ($('#sync')) $('#sync').disabled = chat.syncing && navigator.onLine;
    $('#older').hidden = !chat.cursor;
    const label = chat.gap ? t.between : t.older;
    if ($('#older').textContent !== label) $('#older').textContent = label;
    $('#older').disabled = chat.syncing || !navigator.onLine;
    $('#syncStatus').toggleAttribute('data-interrupted', chat.syncNotice === t.staleInbox);
    const update = $('#syncStatus');
    const pending = chat.syncing && chat.refreshingChat && navigator.onLine;
    update.toggleAttribute('data-loading',pending);
    const row = historyState(chat,pending);
    if (row) update.removeAttribute('data-loading');
    const notice = row ? '' : pending ? t.updatingChat : chat.syncNotice === t.staleInbox ? '' : chat.syncNotice || '';
    if (update.textContent!==notice) update.textContent=notice;
    $('#archive').hidden = !chat.point.archived_at;
    $('#archive').textContent = chat.point.archived_at ? t.archived : '';
    if (!$('form')) return;
    $('form').hidden = !canWrite(chat.point) || !!chat.refused;
    $('#quoteDraft').hidden = !chat.reply;
    const author = Array.from(chat.point.name);
    const name = author.slice(0,18).join('') + (author.length > 18 ? '…' : '');
    const quote = chat.reply ? name + ' — ' + shortQuote(chat.history.find(row => row.id === chat.reply)) : '';
    if ($('#quoteDraft span').textContent !== quote) $('#quoteDraft span').textContent = quote;
    const restoring = recovery.pending(chat);
    dictation?.sync?.(chat);
    const attached = attachments.controls(chat, restoring);
    $('#draft').disabled = false;
    // A stalled history must not prevent composing in a separate draft slot.
    // Saved content and all sends still require an authorized read.
    const waiting = restoring && ((navigator.onLine && !chat.missed && !chat.slowStart) || chat.authorized || chat.release);
    $('#draft').placeholder = waiting ? t.restoringDraft : t.placeholder;
    $('#draft').required = !attached;
    $('#draft').readOnly = Boolean(waiting);
    draftEditor?.sync();
    const send = $('#sendMessage'), hasText = !!chat.text.trim(), speaking = !!dictation?.owns(chat);
    const immediate = speaking && hasText;
    if (send.hasAttribute('data-now') !== immediate) {
        const label = immediate ? t.sendNow : t.send;
        send.toggleAttribute('data-now',immediate);
        send.setAttribute('aria-label',label);
        send.querySelector('span').textContent = label;
    }
    send.disabled = (recovery.eligible() && !chat.initialized) || !!chat.selecting || !outbox.canSubmit(chat)
        || (!hasText && (speaking || !attached));
    $('#notice').textContent = chat.refused ? '' : chat.recoveryFailed ? t.recoveryFailed
        : chat.draftUnavailable ? t.draftUnavailable : chat.notice || (chat.draftFailed ? t.draftFailed : chat.memoryOnly ? t.memoryOnly : '');
}

function historyRows(chat,result,head) {
    return result.items.filter(item => (item.contact_point_id === chat.point.id || result.history_scope)
            && !(head && (chat.sending || head.uncertain) && item.direction === 'outgoing'
                && item.contact_point_id === chat.point.id && item.original_request_id === head.intent.request_id)).reverse().map(item => ({
            unopened:item.unopened ? item.deliveries[0] : undefined,
            earlier:item.contact_point_id === chat.point.id ? null : item.contact_point_id,
            steerReason:item.steer_reason, resolution:item.resolution, reactions:item.reactions,
            queuedAt:item.queued_at, startedAt:item.started_at, withheldAt:item.withheld_at, withdrawnAt:item.withdrawn_at, forcedAt:item.forced_at, placedAt:item.placed_at, expiresAt:item.expires_at, answers:!!item.content?.answers, answered:item.answered,
            acceptedAt:item.created_at, transmittedAt:item.transmitted_at, receivedAt:item.received_at,
            referencedAt:item.referenced_at, retrievedAt:item.retrieved_at, groupReference:item.group_reference,
            recovered: item.recovered, timing: item.content?.timing, images: item.content?.images,
            recoverable:item.recoverable, messageExpiresAt:item.message_expires_at,
            documents:item.content?.documents,
            dictation:item.content?.dictation,
            operation:item.content?.operation, caption: item.content?.caption, parts: item.content?.parts, replySources: item.reply_sources,
            approval: item.content?.answers?.[0]?.id === 'decision' && item.content.answers[0].values?.[0] === 'GO',
            decision:questionBoard.decision(item.content?.answers),
            tree:item.content?.tree, actions:item.content?.actions, form: item.content?.form, questionUntil: item.question_until, answeredBy: item.answered_by,
            observed: item.observed_as, superseded:item.superseded,
            id: item.id, replyTo: item.in_reply_to, task:item.task,
            text:item.task && window.SoHubActions ? window.SoHubActions.summary(item.task) : item.content?.text ?? undefined,
            state: item.deliveries[0].state, direction: item.direction,
        }));
}

function readMessagePage(chat,id,timeout) {
    const query = new URLSearchParams({contact_point_id:chat.point.id,sessions:'continuous',message_id:id,limit:1});
    return request('messages.list.v1?'+query,undefined,undefined,timeout);
}

async function revealMessage(chat, id, direct = false) {
    if (active !== chat || chat.seeking || blocked) return;
    if (direct && !chat.authorized) {
        // The drawer can finish before the first authorized inbox read.
        // Remember only the requested ID for this visit, never its body.
        chat.pendingJump = id;
        if (!chat.syncing) void syncHistory();
        return;
    }
    chat.seeking = true;
    const visit = chat.visit, epoch = startRead();
    const current = () => active === chat && chat.visit === visit && !blocked && !lateRead(epoch);
    try {
        const missing = () => !chat.history.some(item=>item.id===id);
        if (!direct && missing() && chat.cursor && !chat.syncing && navigator.onLine && Date.now()>=retryAt) {
            await syncHistory(true);
            if (!current() || chat.syncNotice) return;
        }
        if ((direct || missing()) && current()) {
            const page = await readMessagePage(chat,id);
            if (!current()) return;
            const source = historyRows(chat,page,chat.queue[0]).find(item=>item.id===id && item.text !== undefined);
            if (!source) {
                if (chat.pendingJump === id) chat.jumpMissing = true;
                chat.syncNotice = t.sourceMissing;
                controls();
                return;
            }
            if (chat.historyScope !== page.history_scope || !!page.archived_at !== !!chat.point.archived_at) {
                void syncHistory();
                return;
            }
            if (missing()) {
                // A jump is an exact read. Leave a visible gap rather than
                // automatically downloading an unbounded chain of cursors.
                chat.history = [source,...chat.history.slice(chat.gap || 0)];
                chat.gap = 1;
                chat.gapCursor = null;
                chat.expanded = true;
            } else {
                chat.history[chat.history.findIndex(row=>row.id === id)] = source;
            }
            renderChat();
        }
        const index = chat.history.findIndex(item=>item.id===id);
        const log = $('#history'), slot = log.querySelectorAll(':scope > article')[index];
        const row = slot?.planSlot ?? slot;
        if (!row) {
            chat.syncNotice = t.sourceMissing;
            controls();
            return;
        }
        row.focus({preventScroll:true});
        log.scrollTop += row.getBoundingClientRect().top-log.getBoundingClientRect().top
            - Math.max(0,(log.clientHeight-row.offsetHeight)/2);
        log.dispatchEvent(new Event('sohub-reveal'));
        chat.highlight?.row.classList.remove('highlight');
        row.classList.add('highlight');
        if (chat.pendingJump === id) chat.pendingJump = null;
        const highlight = chat.highlight = {id, row};
        setTimeout(()=>{
            if (chat.highlight !== highlight) return;
            highlight.row.classList.remove('highlight');
            chat.highlight = null;
        },1800);
    } catch (error) {
        if (current()) {
            if (chat.pendingJump === id && error.message === 'not_found') chat.jumpMissing = true;
            chat.syncNotice = error.message === 'not_found' ? t.sourceMissing : t.historyReadFailed;
            controls();
        }
    } finally {
        if (chat.visit === visit) chat.seeking = false;
        if (current() && direct && !chat.pendingJump && chat.point.first_unread_id === id) {
            document.dispatchEvent(new Event('sohub-unopened'));
        }
    }
}

function sessionBoundary(bubble,item,index) {
    const before = active.history[index-1]?.earlier;
    if ((before || item.earlier) && before !== item.earlier && item.acceptedAt) {
        const date = new Date(item.acceptedAt).toLocaleDateString(document.documentElement.lang);
        const label = item.earlier ? t.earlier : t.reconnected;
        bubble.prepend(element('span', label+' · '+date, 'sessionBoundary'));
    }
}

// An inbox receipt can precede the authorized text, including outside the
// recent window. Preserve the first waiting deadline across equal pages.
let retryInboxRead;
const missingBodies = (() => {
    let timer;
    const expires = item => item.messageExpiresAt === undefined ? Infinity : Date.parse(item.messageExpiresAt)-clockOffset;

    function begin(chat) {
        clearTimeout(timer);
        const previous = chat.bodyWaits;
        const waits = chat.bodyWaits = new Map();
        let next = Infinity;
        for (const item of chat.history) {
            if (item.text !== undefined || item.direction !== 'incoming' || item.earlier || chat.point.archived_at || chat.participantHidden
                || !item.id || item.recoverable !== true || !(expires(item)>Date.now())) continue;
            const until = previous?.get(item.id) ?? Date.now()+readTimeout;
            waits.set(item.id,until);
            next = Math.min(next,expires(item));
            if (until>Date.now()) next = Math.min(next,until);
            else if (retryAt>Date.now()) next = Math.min(next,retryAt);
        }
        if (next!==Infinity) timer = setTimeout(()=>{
            if (chat===active) renderChat();
        }, Math.min(next-Date.now(), 2 ** 31 - 1));
    }

    // Drop the stale evidence, including stamps reusable by the next poll.
    // Only a new authorized page may make these rows recoverable again.
    function invalidate(chat,id) {
        chat.change = (chat.change || 0)+1;
        chat.recent = null;
        for (const row of chat.history) {
            if ((!id || row.id===id) && row.direction==='incoming' && row.text===undefined) row.recoverable=false;
        }
    }

    function canRetry(chat,item) {
        return retryInboxRead && chat.authorized && !chat.participantHidden && !chat.point.archived_at
            && item.recoverable===true && !blocked && !document.hidden && navigator.onLine
            && Date.now()>=retryAt && expires(item)>Date.now() && chat.bodyWaits.get(item.id)<=Date.now();
    }

    async function retry(chat,item) {
        if (chat!==active || !chat.history.includes(item) || !canRetry(chat,item)) return;
        const visit = chat.visit, epoch = startRead(), scope = chat.historyScope;
        const until = Date.now()+readTimeout;
        const current = () => active===chat && chat.visit===visit && !blocked && !lateRead(epoch)
            && scope===chat.historyScope && chat.bodyWaits.get(item.id)===until;
        const pending = () => current() && !chat.participantHidden && !chat.point.archived_at && expires(item)>Date.now()
            && chat.history.some(row=>row.id===item.id && row.text===undefined && row.recoverable===true);
        chat.bodyWaits.set(item.id,until);
        renderChat();
        try {
            await retryInboxRead();
            const remaining = until-Date.now();
            if (remaining<=0 || !pending() || Date.now()<retryAt) return;
            const page = await readMessagePage(chat,item.id,remaining);
            if (!pending()) return;
            if (scope!==page.history_scope || page.archived_at) return invalidate(chat);
            const index = chat.history.findIndex(row=>row.id===item.id);
            const source = historyRows(chat,page).find(row=>row.id===item.id && !row.earlier && row.direction==='incoming');
            if (source) chat.history[index] = source;
            else invalidate(chat,item.id);
        } catch (error) {
            if (pending() && [403,404].includes(error.status)) invalidate(chat,item.id);
        } finally {
            if (current()) {
                chat.bodyWaits.set(item.id,0);
                renderChat();
            }
        }
    }

    function show(chat,item,body) {
        if (expires(item)<=Date.now()) body.textContent = t.messageReadExpired;
        else if (!chat.bodyWaits.has(item.id)) body.textContent = t.messageReadUnavailable;
        else if (!navigator.onLine) body.textContent = t.offlineMessage;
        else if (chat.bodyWaits.get(item.id)>Date.now()) body.textContent = t.recovering;
        else {
            body.textContent = t.messageReadFailed;
            if (!canRetry(chat,item)) return;
            const button = element('button',t.messageReadRetry,'readRetry');
            button.type = 'button';
            button.onclick = () => retry(chat,item);
            body.after(button);
        }
    }

    function refresh() {
        if (active?.bodyWaits?.size && !document.hidden) renderChat();
    }
    window.addEventListener('offline',refresh);
    window.addEventListener('online',refresh);
    document.addEventListener('visibilitychange',refresh);
    return {begin,show,invalidate};
})();

function renderChat() {
    if (!active || blocked) return;
    missingBodies.begin(active);
    $('#directory').hidden = !$('#sessionDrawer')?.open;
    $('#conversation').hidden = false;
    const recipient = $('#recipient'), name = active.point.name;
    if (recipient.textContent !== name) {
        const suffix = /\s(?:Codex|Claude)$/.exec(name)?.[0];
        if (suffix) {
            const prefix = document.createElement('span');
            prefix.textContent = name.slice(0,-suffix.length);
            recipient.replaceChildren(prefix,suffix);
        } else recipient.textContent = name;
    }
    showActivity();
    $('#binding').replaceChildren(displayId(active.point.id));
    const text = active.refused ? '' : active.text;
    if ($('#draft') && $('#draft').value !== text) $('#draft').value = text;
    const history = $('#history');
    if (!$('#threadDrawer')?.open) attachments.resetPreviews();
    const visible = new Map(active.history.map(item => [item.id, item]));
    reactions.reconcile(visible);
    messageTree.reconcile(active, visible);
    const revisions = questionBoard.revisions(active), plans = new Map();
    // Removing a focused field dismisses the mobile keyboard even if focus is restored.
    const focused = document.activeElement?.closest('.questionCard')?.closest('article');
    let anchor = focused && focused.parentNode === history && focused.questionChat === active
        && !revisions.has(visible.get(focused.questionId))
        && JSON.stringify(visible.get(focused.questionId)) === focused.questionSnapshot ? focused : null;
    const older = $('#older');
    const activity = $('#operationStatus');
    const focusReport = document.activeElement === activity ? activity.closest('article')?.workId : null;
    const focusLot = document.activeElement?.closest('.lotStep');
    const lots = workLots.project(active,history), summary = workSummary(active);
    // Keep the live control when its previous article is replaced or paged out.
    if (history.contains(activity)) $('#detailState').after(activity);
    if (active.refused) {
        history.replaceChildren(older);
        controls();
        return;
    }
    history.prepend(older);
    for (const node of [...history.children]) {
        if (node !== anchor && node !== older) node.remove();
    }
    let unavailable = false;
    for (const [index,entry] of active.history.entries()) {
        const lot = lots.get(entry);
        // Keep one article per source ID for jumps, quotes and paged reading positions.
        const item = lot ? lot.reports.values().next().value : revisions.get(entry) ?? entry;
        if (plans.has(item)) {
            const slot = element('article', '');
            slot.hidden = true;
            slot.planSlot = plans.get(item);
            history.insertBefore(slot, anchor);
            continue;
        }
        // An archived envelope may have no authorized body. Preserve its
        // place in the index without fabricating a failed answer or quotation.
        if (item.text === undefined && (item.earlier || active.point.archived_at)) {
            const note = element('article',t.archiveUnavailable,'missingHistory');
            note.hidden = unavailable;
            unavailable = true;
            history.insertBefore(note,anchor);
            continue;
        }
        unavailable = false;
        if (lot) {
            const row = workLots.row(lot,summary);
            plans.set(item,row);
            sessionBoundary(row,item,index);
            if (item.operation.short==='update' && active.cursor && !item.earlier && !visible.has(item.replyTo)) {
                // The opening is older than this window. Keep the report's
                // source index for jumps while showing the group before the
                // intervening rows, until paging restores its actual slot.
                const slot = element('article',''), holder=element('div','');
                slot.hidden=true;
                slot.planSlot=row;
                history.insertBefore(slot,anchor);
                holder.append(row);
                const boundary=active.gap ? history.querySelectorAll(':scope > article')[active.gap-1] : older;
                (boundary || older).after(holder);
                continue;
            }
            history.insertBefore(row,anchor);
            continue;
        }
        if (anchor && anchor.questionId === item.id) {
            if (item !== entry) plans.set(entry, anchor);
            questionRefresh(active);
            anchor = null;
            continue;
        }
        const bubble = element('article', '', item.direction || 'outgoing');
        if (item !== entry) plans.set(entry, bubble);
        bubble.setAttribute('aria-label', t[item.direction || 'outgoing']);
        for (const replyId of item.operation ? [] : item.replySources ?? (item.replyTo ? [item.replyTo] : [])) {
            const parent = visible.get(replyId);
            const quote = element('blockquote', '');
            const jump = element('button','','jump');
            jump.type = 'button';
            const words = element('bdi', parent ? shortQuote(parent) : '');
            jump.append(element('span', t.inReplyTo + ' '),words);
            if (!parent && item.replySources) words.textContent = t.olderMessage+' · '+(item.replySources.indexOf(replyId)+1);
            else if (!parent) void quoted(active,replyId,words);
            const current = active;
            jump.onclick = () => revealMessage(current,replyId,!!item.replySources);
            quote.append(jump);
            bubble.append(quote);
        }
        const origin = item.dictation==='mixed' ? t.voiceMixed : item.dictation==='dictated' ? t.voiceOnly : '';
        bubble.append(element('p', item.text ?? t.waiting), element('small',(origin ? origin+' · ' : '')+deliveryLabel(item,active)));
        if (item.observed) {
            const label = {local:t.localInput, final:t.sessionReply, progress:t.sessionProgress}[item.observed];
            if (item.observed === 'local') bubble.className = 'outgoing';
            bubble.setAttribute('aria-label', label);
            bubble.querySelector('small').textContent = label;
        }
        if (item.recovered && !item.observed) bubble.querySelector('small').textContent = t.recovered;
        if (item.text === undefined) {
            const body = bubble.querySelector(':scope > p');
            if (item.direction==='incoming') missingBodies.show(active,item,body);
            else body.textContent = t[item.state] || t.unknown;
            bubble.querySelector('small').hidden = true;
        }
        if (!item.earlier && item.state === 'recorded' && item.direction !== 'incoming' && !item.observed) {
            bubble.querySelector('small').dataset.queued = item.steerReason && freshActivity(active.point) ? 'held' : queuedKind(item, active);
        }
        if (item.text !== undefined || (item.direction === 'incoming' && item.id)) {
            const line = byline(item, active);
            if (item.direction==='outgoing' && !item.observed && !item.withheldAt && !item.withdrawnAt
                && ['transmitted','received','read'].includes(item.state)
                && (item.startedAt || item.queuedAt || item.referencedAt || item.retrievedAt || item.receivedAt || item.state!=='transmitted')) {
                const mark = element('span',item.startedAt ? '✓✓' : '✓','receiptMark');
                mark.title = item.startedAt ? t.clientStarted : item.retrievedAt ? t.textRetrieved
                    : item.referencedAt ? t.referenceReceived : t.confirmedAt;
                mark.setAttribute('role','img');
                mark.setAttribute('aria-label',mark.title);
                line.append(' ',mark);
            }
            bubble.querySelector(':scope > small').before(line);
        }
        messageView(bubble, item, active);
        decorateReport(bubble,item);
        if (item.task && !item.earlier && window.SoHubActions?.available(active)) {
            const chat = active;
            const track = element('button',t.actionTrack,'taskLink');
            track.type = 'button';
            track.dataset.taskSource = item.id;
            track.onclick = ()=>window.SoHubActions.open(chat,item.task,track);
            bubble.querySelector('.messageBody')?.after(track);
        }
        attachments.show(bubble, item, active);
        const question = questionCard(active, item);
        if (question) {
            if (item.caption) bubble.classList.add('withCaption');
            bubble.questionChat = active;
            bubble.questionId = item.id;
            bubble.questionSnapshot = JSON.stringify(item);
            // The card comes first. Author, time and options stay on the last line, as on every message.
            const line = bubble.querySelector(':scope > .byline');
            if (line) line.before(question);
            else bubble.append(question);
        }
        reactions.decorate(bubble,item,active);
        sessionBoundary(bubble,item,index);
        history.insertBefore(bubble, anchor);
    }
    // A concurrent context page may redraw the message just reached.
    if (active.highlight) {
        const index = active.history.findIndex(row=>row.id === active.highlight.id);
        const slot = history.querySelectorAll(':scope > article')[index];
        if (slot) {
            active.highlight.row = slot.planSlot ?? slot;
            active.highlight.row.classList.add('highlight');
        }
    }
    if (active.gap) {
        const boundary = history.querySelectorAll(':scope > article')[active.gap-1];
        if (boundary) boundary.after(older);
    }
    const previous = active.point.archived_at ? active : active.previousDraft;
    if (previous && (previous.text || previous.files?.length || previous.reply)) {
        const card = element('article','','outgoing local retainedDraft');
        if (previous.text) card.append(element('p',previous.text));
        if (previous.files?.length) attachments.queued(card,previous);
        card.append(element('small',t.previousDraft));
        history.append(card);
    }
    outbox.render(active,history);
    pictures.place(active,history);
    if ($('#threadDrawer')?.open) questionRefresh(active);
    questionBoard.shortcut(active,history);
    showActivity();
    if (focusReport && activity.closest('article')?.workId === focusReport && !activity.hidden)
        activity.focus({preventScroll:true});
    if (focusLot?.isConnected) focusLot.focus({preventScroll:true});
    controls();
}

// Show the page preloaded for an unread conversation while its first read runs.
// It authorizes nothing: receipts, drafts and jumps still wait for that read.
function warmHistory(chat) {
    // A held reading position, reply or send must not move.
    if (typeof takeWarm !== 'function' || chat.sending || chat.queue.length || chat.reply
        || chat.reading || chat.expanded || chat.gap) return;
    const page = takeWarm(chat.point,chat.updated);
    if (!page || (chat.history.length && chat.historyScope !== page.result.history_scope)) return;
    const rows = historyRows(chat,page.result);
    if (!rows.length) return;
    const known = new Set(chat.history.map(item=>item.id));
    // Keep earlier rows only when they join the new page without a hole.
    const start = chat.history.findIndex(item=>item.id===rows[0].id);
    const prefix = start > 0 && start + rows.length <= 25 ? chat.history.slice(0,start) : [];
    chat.history = [...prefix,...rows];
    chat.cursor = prefix.length ? chat.cursor : page.result.next_cursor;
    chat.historyScope = page.result.history_scope;
    acceptWork(chat, page.result);
    chat.recent = page.result.recent;
    chat.confirmedTail = rows.at(-1).id;
    chat.updated = page.started;
    chat.warm = new Set(rows.filter(item=>!known.has(item.id)).map(item=>item.id));
}

// Keep the contact out of URLs. History alone never authorizes a conversation.
// One short move tells where the new screen comes from. Side by side on a large screen, nothing moves.
let listScroll = 0;
function enter(node, motion) {
    if (!node || (motion === 'arriving' && !node.hidden) || matchMedia('(min-width:1100px)').matches) return;
    node.classList.remove('arriving','returning');
    node.classList.add(motion);
    node.addEventListener('animationend', () => node.classList.remove(motion), {once:true});
}
function select(point, previous = null, firstUnread = null) {
    document.dispatchEvent(new Event('sohub-navigating'));
    pendingDestination = null;
    if (history.state?.scope !== scope || history.state?.contact !== point.id) {
        const operation = active ? 'replaceState' : 'pushState';
        history[operation]({scope,contact:point.id},'');
    }
    if (!chats.has(point.id)) {
        chats.set(point.id, { point, history: [], text: '', notice: '', sending: false, queue: [] });
    }
    if (!active) listScroll = document.scrollingElement.scrollTop;
    enter($('#conversation'), 'arriving');
    $('#treeSheet')?.close();
    recovery.leave(active);
    active = chats.get(point.id);
    active.visit = Symbol();
    active.refused = false;
    active.pendingJump = firstUnread;
    active.jumpMissing = false;
    active.seeking = false;
    active.seen = null;
    active.deferredRead = false;
    active.highlight = null;
    active.syncing = false;
    active.refreshAfterRead = false;
    active.point = point;
    active.previousScope = null;
    active.previousDraft = previous?.point?.archived_at ? previous : null;
    warmHistory(active);
    renderChat();
    network();
    // Only entry moves focus. A silent replacement keeps the composer as it is.
    if (!previous) focusThread();
    document.dispatchEvent(new Event('sohub-contact'));
    const reading = !active.sending && syncHistory(false, !!active.updated);
    void recovery.start(active);
    return reading;
}

// An exact current address is necessary even if two rows look identical.
// Recheck the archive immediately before leaving it. Never migrate its queue.
async function successor(id, expected, current) {
    if (!expected || expected===id || !rights.includes('contacts.list')) return null;
    const point = await currentSession(expected, current);
    if (!point || !current()) return null;
    const confirm = await replacement(id);
    return current() && confirm === expected ? point : null;
}

async function currentSession(expected, current) {
    let cursor;
    do {
        const query = new URLSearchParams({limit:'100',sessions:'continuous'});
        if (cursor) query.set('cursor',cursor);
        const page = await request('contacts.list.v1?'+query);
        if (!current()) return null;
        const point = page.items.find(row=>row.id===expected && row.session_until && canWrite(row));
        if (point) return point;
        cursor = page.next_cursor;
    } while (cursor && current());
    return null;
}
async function replacement(id) {
    const query = new URLSearchParams({contact_point_id:id,sessions:'continuous',limit:1});
    const result = await request('messages.list.v1?'+query);
    return result.archived_at && result.successor_id;
}

// A resumed window needs one new authorized read even while its outbox is busy.
const waking = chat => chat.historyEpoch !== undefined && chat.historyEpoch !== readEpoch;
async function syncHistory(older = false, background = false, supplement = false, retrying = false) {
    const chat = active;
    if (!chat || chat.refused || !rights.includes('messages.list') || !navigator.onLine || document.hidden) return;
    const epoch = startRead();
    // Browser timeouts may also freeze. A read from before suspension
    // must not hold the current refresh or release its lock when it ends.
    if (chat.syncing && (older || chat.syncEpoch === epoch)) return older ? undefined : chat.readDone;
    // Notification routing needs the actual result of an in-flight refresh.
    // Each visit has its own completion, even if a suspended fetch ends later.
    let finishRead;
    chat.readDone = new Promise(resolve=>{ finishRead=resolve; });
    chat.syncing = true;
    chat.syncEpoch = epoch;
    const generation = chat.change || 0;
    const visit = chat.visit;
    const currentVisit = () => active === chat && chat.visit === visit && !blocked;
    const resumed = !older && waking(chat);
    const first = !older && ((!chat.updated && !chat.history.length) || resumed);
    const waiting = !older && recovery.pending(chat) && setTimeout(()=>{
        if (!currentVisit() || chat.authorized || lateRead(epoch)) return;
        chat.slowStart = true;
        controls();
    }, 750);
    // Keep the wake indicator through the four-row supplement when the
    // first row is already on screen. Ordinary background polls stay quiet.
    // After a failure or refusal, only a person's own read shows progress again.
    chat.refreshingChat = !(background && (chat.readFailed || chat.refused))
        && (first || supplement || (!background && !older));
    if (!background) {
        chat.syncNotice = t.loading;
        chat.readFailed = false;
    }
    let changed = false;
    controls();
    try {
        const query = new URLSearchParams({ contact_point_id: chat.point.id });
        query.set('sessions','continuous');
        // Unlock the editor on a single authorized row. A slow second page
        // must never hold a reply or replace a newer outgoing message.
        query.set('limit', first ? '1' : supplement ? '4' : older ? '25' : '5');
        if (older && chat.cursor) query.set('cursor', chat.cursor);
        let result = await request('messages.list.v1?' + query, undefined,
            !older || supplement ? chat.recent || new Map() : undefined);
        // A pre-sleep page can describe a closed predecessor or superseded
        // outbox. The finally block schedules a current authorized read.
        if (!currentVisit() || lateRead(epoch)) return;
        if (generation !== (chat.change || 0)) {
            // A concurrent send can invalidate the page a person requested.
            // Keep the new receipt and repeat only that read on the same visit.
            if (older && !supplement && !retrying && chat.cursor) {
                const cursor = chat.cursor;
                queueMicrotask(()=>{
                    if (currentVisit() && !lateRead(epoch) && chat.cursor===cursor && !chat.syncing)
                        void syncHistory(true,background,false,true);
                });
            }
            if (resumed) chat.refreshAfterRead = true;
            return;
        }
        // The first row can already be visible as a local bubble while
        // its acknowledgement is unresolved. Fill the remaining four
        // places even if the receipt lookup is still in flight.
        let filled = false;
        if (first && result.next_cursor && result.items.length === 1 && chat.queue.length
            && !result.archived_at && !historyRows(chat,result,chat.queue[0]).length
            && chat.historyScope === result.history_scope) {
            query.set('limit','4');
            query.set('cursor',result.next_cursor);
            const rest = await request('messages.list.v1?' + query,undefined,chat.recent || new Map());
            if (!currentVisit() || lateRead(epoch)) return;
            if (generation !== (chat.change || 0) || result.history_scope !== rest.history_scope) {
                chat.refreshAfterRead = true;
                return;
            }
            result = {...rest,items:[...result.items,...rest.items],
                recent:result.recent && rest.recent ? new Map([...result.recent,...rest.recent]) : undefined};
            filled = true;
        }
        if (!older || supplement) {
            // Keep the remaining stamps during the split read. The server
            // still decides which rows are authorized and in what order.
            const known = result.history_scope === chat.historyScope && chat.recent;
            if (first && known && result.recent && result.next_cursor && !filled) {
                const retained = [...known].filter(([key,item])=>!result.recent.has(key) && item.id!==result.items[0]?.id);
                chat.recent = new Map([...result.recent,...retained].slice(0,5));
            } else if (supplement && known && result.recent) {
                chat.recent = new Map([...known].slice(0,1).concat([...result.recent]));
            } else chat.recent = result.recent;
        }
        if (result.archived_at || (chat.point.session_until && !result.session_until)) {
            const newlyClosed = !chat.point.archived_at;
            chat.point = {...chat.point, capabilities:[], archived_at:result.archived_at || chat.point.session_until};
            if (newlyClosed) recovery.leave(chat);
            if (newlyClosed && active === chat) {
                reactions.leave();
                $('#sessionDetails')?.close();
                $('#messageOptions')?.close();
                $('#treeSheet')?.close();
                $('#mediaDialog')?.close();
                $('#agentActions')?.close();
                document.dispatchEvent(new Event('sohub-contact'));
            }
            changed = newlyClosed;
            const current = ()=>currentVisit() && !document.hidden && !lateRead(epoch)
                && !chat.queue.length && !chat.sending && !chat.draftSaving && !chat.selecting;
            if (result.successor_id && current()) {
                const live = await successor(chat.point.id,result.successor_id,current);
                if (live && current()) return select(live,chat);
            }
        } else if (result.session_until) chat.point.session_until = result.session_until;
        if (chat.point.session_until) {
            chat.point.activity = result.activity;
            if (active === chat) showActivity();
        }
        // A live update can beat the POST response or supply its lost receipt.
        const head = chat.queue[0];
        if (head?.uncertain && !chat.sending) {
            const receipt = result.items.find(item => item.direction === 'outgoing'
                && item.contact_point_id === chat.point.id && item.original_request_id === head.intent.request_id);
            if (receipt) {
                const retired = await outbox.confirm(chat,head,receipt);
                if (!currentVisit() || lateRead(epoch)) return;
                changed ||= retired;
            }
        }
        // Never keep expanded pages after an archive grant changes.
        const sameScope = chat.historyScope === result.history_scope;
        if ((!sameScope && chat.historyScope !== undefined) || (!older && !result.items.length && chat.history.length)) {
            quotes.clear();
            reactions.leave();
            $('#threadDrawer')?.close();
            $('#messageOptions')?.close();
            $('#treeSheet')?.close();
            $('#mediaDialog')?.close();
            $('#agentActions')?.close();
            if (chat.reply && chat.history.some(row=>row.id === chat.reply && row.earlier)) chat.reply = null;
        }
        if (older && !sameScope) {
            chat.history = [];
            chat.ongoing = null;
            chat.gap = 0;
            chat.cursor = null;
            chat.expanded = false;
            changed = true;
            setTimeout(()=>{ if (active === chat) void syncHistory(); },0);
            return;
        }
        if (!sameScope) {
            chat.gap = 0;
            chat.expanded = false;
            if (chat.previousDraft && chat.previousScope && result.history_scope!==chat.previousScope) {
                chat.previousDraft = null;
                changed = true;
            }
        }
        if (chat.previousDraft) chat.previousScope = result.history_scope;
        chat.historyScope = result.history_scope;
        if (!older && !supplement) acceptWork(chat, result);
        // The server has now spoken for this conversation.
        chat.warm = null;
        const rows = historyRows(chat,result,chat.queue[0]);
        // The only row may be the still-unconfirmed POST. Keep the last
        // visible messages until the outbox settles its exact receipt.
        if (!older && sameScope && result.items.length && !rows.length && chat.queue.length) return;
        let history = rows;
        let cursor = result.next_cursor;
        if (older) {
            const gap = chat.gap || 0;
            const tail = chat.history.slice(gap);
            const known = new Set(tail.map(item => item.id));
            const bridge = chat.history.slice(0,gap).findIndex(item=>rows.some(row=>row.id===item.id));
            const prefix = chat.history.slice(0,bridge === -1 ? (cursor ? gap : 0) : bridge);
            history = [...prefix,...rows.filter(item => !known.has(item.id)),...tail];
            if (bridge > 0) cursor = chat.gapCursor;
            if (bridge >= 0 || !cursor) chat.gap = 0;
            chat.expanded = !supplement || !!chat.gap;
        } else {
            chat.historyEpoch = epoch;
            chat.historyVisit = visit;
            chat.updated = Date.now();
            // Keep earlier pages only when they overlap the new, authorized page.
            const start = chat.history.findIndex(item => item.id === rows[0]?.id);
            // A local send can append to history before the next server read.
            const sameTail = chat.confirmedTail === rows.at(-1)?.id;
            chat.confirmedTail = rows.at(-1)?.id;
            const preserve = (chat.expanded && sameTail) || chat.reading || chat.reply || $('#history .questionCard:focus-within');
            const overlap = sameScope && cursor && !chat.resetWindow;
            // Keep the recent conversation already read in this tab. The
            // automatic window can roll over only at a server cursor and
            // never while the person is reading or answering an older row.
            if (overlap && start > 0 && start >= (chat.gap || 0) && (preserve || start + rows.length <= 25)) {
                const ids = new Set(rows.map(row=>row.id));
                const prefix = chat.history.slice(0,start).filter(row=>!ids.has(row.id));
                if (chat.gap && prefix.length !== start) chat.gap = 0;
                history = [...prefix,...rows];
                if (prefix.length) cursor = chat.cursor || undefined;
            } else if (overlap && preserve && start < 0 && chat.history.length && rows.length
                && !rows.some(row=>chat.history.some(old=>old.id===row.id))) {
                const keep = chat.gap || chat.history.length;
                if (!chat.gap) chat.gapCursor = chat.cursor;
                history = [...chat.history.slice(0,keep),...rows];
                chat.gap = keep;
                chat.expanded = true;
            } else {
                chat.gap = 0;
                chat.expanded = false;
            }
            if (chat.resetWindow) {
                chat.resetWindow = false;
                if (cursor) setTimeout(()=>{ if (currentVisit()) void syncHistory(true,false,false,true); },0);
            }
        }
        changed = changed || JSON.stringify(chat.history) !== JSON.stringify(history);
        if (changed) chat.history = history;
        chat.cursor = cursor;
        chat.syncNotice = '';
        chat.missed = 0;
        chat.slowStart = false;
        chat.authorized = true;
        changed ||= !!chat.refused;
        chat.refused = chat.readFailed = false;
        if (!older) chat.participantHidden = false;
        // Let the five recent rows and any interrupted send take priority on wake.
        if ((!first || filled) && !chat.queue.length && !chat.sending) void questionBoard.discover(chat);
        if (result.activity?.capture_hint && !older && !lateRead(epoch))
            document.dispatchEvent(new Event('sohub-capture-hint'));
        if (chat.pendingJump && !chat.jumpMissing && !chat.seeking) {
            const id = chat.pendingJump;
            // Until the target is actually shown, a failed jump cannot open
            // the entire gap through the already loaded latest message.
            if (id !== chat.point.first_unread_id) chat.pendingJump = null;
            queueMicrotask(()=>{ if (currentVisit() && !lateRead(epoch)) void revealMessage(chat,id,true); });
        }
        if (first && !filled && cursor && cursor === result.next_cursor && rows.length === 1
            && !(chat.point.archived_at && (result.successor_id || chat.pendingJump || chat.seeking))) {
            setTimeout(()=>{
                if (currentVisit() && (resumed || !chat.sending) && !chat.syncing && !lateRead(epoch)
                    && chat.cursor === cursor && (!chat.expanded || chat.gap) && Date.now() >= retryAt)
                    void syncHistory(true, true, true);
            },0);
        }
        if (active === chat && !lateRead(epoch) && rows.some(item => item.unopened)) {
            document.dispatchEvent(new Event('sohub-unopened'));
        }
        if (!chat.initialized && !chat.recovering && active === chat) void recovery.start(chat);
        else if (chat.initialized && active===chat) void recovery.revisit(chat);
    } catch (error) {
        // The next reads follow by themselves. Only a lasting failure is worth a word.
        if (!currentVisit() || chat.syncEpoch !== epoch) return;
        if ([403,404].includes(error.status) && !lateRead(epoch)) {
            chat.participantHidden = true;
            if (chat.bodyWaits?.size) {
                missingBodies.invalidate(chat);
                changed = true;
            }
            chat.ongoing = null;
            holdActivity(chat.point.activity);
            showActivity();
            reactions.leave();
            $('#treeSheet')?.close();
            if (typeof forgetPreview==='function') forgetPreview(chat.point.id);
        }
        // A refused read withdraws the rows that only the preload had shown.
        if (chat.warm && error.status >= 400 && error.status < 500 && error.status !== 429) {
            chat.history = chat.history.filter(item=>!chat.warm.has(item.id));
            chat.warm = chat.recent = chat.cursor = null;
            if (!chat.history.length) chat.updated = undefined;
            changed = true;
        }
        if (older && !retrying && error.status === 400 && chat.cursor) {
            chat.resetWindow = !supplement;
            chat.refreshAfterRead = true;
        }
        chat.missed = (chat.missed || 0)+1;
        if (!lateRead(epoch)) {
            chat.syncNotice = background && chat.updated ? t.staleInbox : t.historyReadFailed;
            // 403 has already ended the whole view in request().
            if (error.status === 404) {
                withdrawHistory(chat);
                changed = true;
            } else if (chat.refreshingChat) chat.readFailed = true;
        }
    } finally {
        finishRead();
        if (waiting) clearTimeout(waiting);
        if (chat.visit !== visit || chat.syncEpoch !== epoch) return;
        delete chat.readDone;
        if (chat.syncNotice === t.loading) chat.syncNotice = '';
        chat.syncing = false;
        if (active === chat) {
            if (changed) renderChat();
            else controls();
        }
        // The resume refresh was skipped while this read was pending: run it once now.
        if (chat.refreshAfterRead || epoch !== readEpoch) {
            chat.refreshAfterRead = false;
            if (currentVisit()) setTimeout(refreshVisible, 0);
        }
    }
}

function displayId(id) {
    const tag = element('span', id, 'identifier');
    tag.title = id;
    return tag;
}

function canWrite(point) {
    return !point.archived_at && rights.includes('messages.send') && point.capabilities.includes('text.receive.v1');
}

function personalDevice(item) {
    const line = element('details','','row deviceReport');
    line.point = item;
    line.append(element('summary',item.name));
    const info = item.profile;
    if (!info) {
        line.append(element('small',t.deviceNoReport));
        return line;
    }
    const list = element('dl','');
    const field = (label,value) => list.append(element('dt',label),element('dd',value || t.deviceNotReported));
    field(t.deviceModel,info.model);
    field(t.deviceSystem,info.system);
    field(t.deviceClient,t['deviceClient_'+info.client]);
    field(t.deviceApk,info.apk_version || t.deviceUnknownVersion);
    field(t.deviceWeb,info.web_version);
    field(t.deviceFeatures,info.capabilities.map(name => t['deviceFeature_'+name]).join(', ') || t.deviceNone);
    field(t.notifications,t['devicePermission_'+info.notifications]);
    field(t.devicePush,info.push_registered ? t.deviceRegistered : t.deviceUnregistered);
    field(t.deviceSynced,new Date(info.synced_at).toLocaleString(document.documentElement.lang,
        {dateStyle:'short',timeStyle:'short'}));
    line.append(list,element('small',t.deviceReportHelp));
    return line;
}

document.addEventListener('sohub-device-synced', () => {
    if (view === 'devices' && !document.hidden) void reload(directoryPages);
});

function row(item) {
    const device = view === 'devices';
    if (device && item.owner_kind === 'person' && !item.nameOnly) return personalDevice(item);
    const enabled = !device && (canWrite(item) || rights.includes('messages.list'));
    const line = element(enabled ? 'button' : 'div', '', 'row');
    if (!device) {
        const avatar = element('span', Array.from(item.name.trim())[0]?.toLocaleUpperCase() || '·', 'avatar');
        avatar.setAttribute('aria-hidden', 'true');
        avatar.dataset.state = item.availability;
        line.append(avatar);
    }
    const body = element('span', '', 'detail');
    body.append(element('strong', item.name));
    line.append(body);
    if (!device) {
        const reference = element('small','','peerReference');
        reference.hidden = true;
        body.append(reference);
        if (item.archived_at) {
            line.dataset.archived = 'true';
            body.append(element('small',t.archivedAt+' '+new Date(item.archived_at).toLocaleString(document.documentElement.lang,
                {dateStyle:'short',timeStyle:'short'})));
        } else if (item.activity || item.awaiting_workstation) {
            const status = element('small', '', 'sessionState');
            status.point = item;
            updateLabel(status, item);
            body.append(status);
        } else if (!item.preview) {
            body.append(element('small',canWrite(item) ? t.text : enabled ? t.readOnly : t.unsupported));
        }
        if (item.preview) {
            const preview = element('small',item.preview.text ? (item.preview.literal ? item.preview.text : messageView.preview(item.preview.text)).trim() : t.newMessage,'excerpt');
            preview.dir = 'auto';
            body.append(preview);
            const date = new Date(item.preview.created_at);
            const stamp = element('time',date.toLocaleString(document.documentElement.lang,
                date.toDateString() === new Date().toDateString() ? {hour:'2-digit',minute:'2-digit'} : {day:'2-digit',month:'2-digit'}));
            stamp.dateTime = item.preview.created_at;
            line.append(stamp);
        }
        recovery.badge(item,body);
        line.texts = body;
        if (item.filed && $('#search').value.trim()) body.append(element('small',t.filedMark,'filedMark'));
        if (item.unread > 0) {
            const badge = element('span', String(item.unread), 'unread');
            if (item.first_unread_id) badge.title = t.firstUnread;
            badge.setAttribute('aria-label',t.unread+' '+item.unread+(badge.title ? ' · '+badge.title : ''));
            line.append(badge);
        }
    }
    line.point = item;
    if (enabled) line.addEventListener('click', event =>
        select(line.point,null,
            event.target.closest('.unread') ? line.point.first_unread_id : null));
    return line;
}

// What a row draws. The time of the last observation and the state change without a new row.
// The day counts: a time alone means today.
const today = () => new Date().toDateString();
const drawn = item => JSON.stringify({day: today(), ...item, activity: item.activity && {...item.activity, observed_at: 0, state: 0}});
function section(item) {
    const rows = $('#rows'), archives = $('#archives');
    if (view === 'devices') {
        const kind = item.session_access ? 'session' : item.owner_kind;
        const id = 'devices-' + kind;
        let group = document.getElementById(id);
        if (!group) {
            group = element('section', '');
            group.id = id;
            const organization = document.querySelector('header .workspace')?.textContent.trim();
            const network = organization ? t.networkDevices.replace('{name}',()=>organization) : t.sharedDevices;
            group.append(element('h2', {person:t.person,organization:network,session:t.sessionLinks}[kind]));
            if (kind==='session') group.append(element('small',t.sessionLinksHelp));
            if (kind==='person') rows.prepend(group);
            else rows.insertBefore(group,kind==='organization' ? $('#devices-session') : null);
        }
        return group;
    }
    if (!item.archived_at) return rows;
    if (archives) return archives;
    const group = element('section', '');
    group.id = 'archives';
    group.append(element('h2', t.historyTitle));
    rows.append(group);
    return group;
}
// Only what changed is drawn. A row that stays keeps its place, its focus and its touch, so nothing flickers.
function fill(items, append = false) {
    const former = new Map(append ? [] : [...document.querySelectorAll('#rows .row:not(.leaving)')].map(node => [node.point.id, node]));
    const groups = new Map();
    for (const item of items) {
        let node = former.get(item.id);
        former.delete(item.id);
        if (node?.drawn === drawn(item)) {
            node.point = item;
            const label = node.querySelector('.sessionState');
            if (label) { label.point = item; updateLabel(label, item); }
            if (node.texts) recovery.badge(item, node.texts);
        } else {
            const expanded = node?.open;
            node?.remove();
            node = row(item);
            if (expanded && node.matches('details')) node.open = true;
            node.drawn = drawn(item);
        }
        const group = section(item);
        if (!groups.has(group)) groups.set(group, []);
        groups.get(group).push(node);
    }
    for (const node of former.values()) node.remove();
    for (const [group, nodes] of groups) {
        const place = node => node && !node.matches('.row') ? place(node.nextElementSibling) : node;
        let at = append ? null : place(group.firstElementChild);
        for (const node of nodes) {
            if (node === at) at = place(at.nextElementSibling);
            else group.insertBefore(node, at || (group.id === 'rows' ? $('#archives') : null));
        }
    }
    for (const group of document.querySelectorAll('#rows section')) if (!group.querySelector('.row')) group.remove();
}
// What a list shows: its page, its filter and its search. Two different lists never share a row.
const listed = () => JSON.stringify([view, view === 'contacts' ? sessions.filed() : null, $('#search').value]);
const knownLists = new Map();
// The device snapshot belongs to this tab and authenticated view. Persist only
// the display names and grouping keys. Profiles and guide choices stay in memory.
const deviceList = (() => {
    const key = 'sohub.devices.v1';
    const name = JSON.stringify(['devices',null,'']);
    let latest;
    function clear() {
        latest = undefined;
        try { sessionStorage.removeItem(key); } catch { /* Storage is optional. */ }
    }
    try {
        const entry = JSON.parse(sessionStorage.getItem(key));
        if (entry?.scope===scope && rights.includes('devices.list') && Array.isArray(entry.items)
            && entry.items.every(item=>typeof item?.id==='string' && typeof item.name==='string'
                && ['organization','person'].includes(item.owner_kind))) {
            latest = {updated:entry.updated,items:entry.items.map(item=>({...item,nameOnly:true}))};
        }
        else clear();
    } catch { clear(); }
    return {
        clear,
        read: list => list===name ? latest : undefined,
        update(list, items) {
            if (list!==name) return;
            const updated = Date.now();
            latest = {items,updated};
            try {
                const rows = items.slice(0,25).map(({id,name,owner_kind,session_access})=>({id,name,owner_kind,session_access}));
                sessionStorage.setItem(key,JSON.stringify({scope,items:rows,updated}));
            } catch {
                try { sessionStorage.removeItem(key); } catch { /* Memory only. */ }
            }
        },
    };
})();
// The first list comes back at once when the app opens. It stays on this device, for this sign-in only.
const listStore = 'sohub.list.v1';
const firstConversations = JSON.stringify(['contacts',false,'']);
function remember(name, items) {
    if (name !== firstConversations) return;
    try {
        const value = JSON.stringify([scope,name,items.slice(0,25)]);
        if (value !== localStorage.getItem(listStore)) localStorage.setItem(listStore,value);
    } catch { /* The list is read again. */ }
}
try {
    const [owner, name, items] = JSON.parse(localStorage.getItem(listStore)) || [];
    if (owner === scope && name === firstConversations && Array.isArray(items) && items.length <= 25
        && items.every(item=>item && typeof item.id==='string' && typeof item.name==='string')) {
        for (const item of items) holdActivity(item.activity);
        knownLists.set(name, {items});
    } else localStorage.removeItem(listStore);
} catch { /* Unreadable: the list is read again. */ }
let shownList = null, reading = null;
// Another list is on screen at once: its last known rows, or an empty place that says it is loading. Never the former one.
function directoryBusy(busy) {
    loadingDirectory = busy;
    const directory = $('#directory');
    directory.setAttribute('aria-busy',String(busy));
    directory.toggleAttribute('data-first-read',busy && !$('#rows').childElementCount);
}
function present() {
    const name = listed();
    if (shownList === name) return;
    // Even an offline destination supersedes an unfinished read.
    ++generation;
    reading = null;
    directoryBusy(false);
    shownList = name;
    directorySnapshot = null;
    directoryPages = 1;
    next = null;
    $('#more').hidden = true;
    $('#rows').replaceChildren();
    const known = deviceList.read(name) || knownLists.get(name);
    if (known) {
        fill(known.items);
        directoryUpdate = known.updated || null;
        if (!navigator.onLine) network();
    }
    sessions.places(view === 'contacts', false);
    $('#feedback').textContent = known ? directoryNotice(known.items.some(item => !item.archived_at)) : connectionNotice() || t.loading;
}
// One read at a time for the same list. A touch, a pull or the regular refresh joins the one already running.
function load(append = false, background = false, pages = 1) {
    if (blocked || !view) return Promise.resolve();
    // Every fresh read already uses the latest search. An older debounce must
    // not replace a page appended or refreshed in the meantime.
    clearTimeout(typing);
    present();
    if (!navigator.onLine) {
        if (!$('#rows').childElementCount) $('#feedback').textContent = t.never;
        return Promise.resolve();
    }
    const name = listed();
    if (!append && reading?.name === name) return reading.work;
    const work = readList(append, background, name, pages).finally(() => { if (reading?.work === work) reading = null; });
    if (!append) reading = {name, work};
    return work;
}
// After a change made here, a read that began before it would bring the former list back.
function reload(pages = 1, keepRows = false) {
    reading = null;
    if (!keepRows) knownLists.clear();
    return load(false, true, pages);
}
async function readList(append, background, name, pages) {
    const revision = ++generation;
    const params = new URLSearchParams({ query: $('#search').value, limit: '25' });
    if (view === 'contacts' && rights.includes('messages.list')) {
        params.set('sessions','continuous');
        sessions.filter(params);
    }
    if (append && next) params.set('cursor', next);
    directoryBusy(true);
    const epoch = startRead();
    if (!$('#rows').childElementCount) $('#feedback').textContent = connectionNotice() || t.loading;
    try {
        const page = await request(view + '.list.v1?' + params);
        // A receipt in a second window can affect any loaded page. Refresh
        // only those pages and replace their rows together, preserving focus.
        let loaded = 1;
        while (loaded < pages && page.next_cursor) {
            if (revision !== generation || name !== listed() || lateRead(epoch)) return;
            params.set('cursor', page.next_cursor);
            const following = await request(view + '.list.v1?' + params);
            page.items.push(...following.items);
            page.next_cursor = following.next_cursor;
            loaded++;
        }
        // Nothing moves under a finger. The new rows wait until it leaves.
        await touch.still();
        if (revision !== generation || name !== listed()) return;
        const late = lateRead(epoch);
        // A pre-suspension page must not change the visible device set independently of its cache.
        if (late && view==='devices') return;
        if (view==='devices') {
            const previous = append ? [...document.querySelectorAll('#rows .row')].map(node=>node.point) : [];
            deviceList.update(name,previous.concat(page.items));
        } else if (!append && !late) {
            knownLists.delete(name);
            knownLists.set(name,{items:page.items,updated:Date.now()});
            if (knownLists.size > 8) knownLists.delete(knownLists.keys().next().value);
        }
        if (late) for (const item of page.items) holdActivity(item.activity);
        else if (view==='contacts' && typeof primeDirectory==='function') primeDirectory(page.items,epoch);
        const visible = page.items.some(item => !item.archived_at) || (!connectionStarted && page.items.length);
        const focusedId = background && !append && $('#rows').contains(document.activeElement)
            ? document.activeElement.closest('.row')?.point?.id : null;
        if (!append) {
            if (!late) {
                directoryUpdate = Date.now();
                if (view === 'contacts') updateCapabilities(active,page.items);
            }
            const snapshot = JSON.stringify([view, today(), page.items]);
            if (!late && background && snapshot === directorySnapshot) {
                next = page.next_cursor;
                $('#more').hidden = !next;
                sessions.places(view === 'contacts', !!next);
                $('#feedback').textContent = directoryNotice(visible);
                return;
            }
            // A pre-sleep response must not become the reference for later reads.
            directorySnapshot = late ? null : snapshot;
            directoryPages = loaded;
        } else {
            directoryPages++;
            directorySnapshot = null;
        }
        fill(page.items, append);
        if (!append && !late) remember(name, page.items);
        if (view === 'contacts') document.dispatchEvent(new Event('sohub-rows'));
        if (focusedId) {
            const target = [...document.querySelectorAll('#rows .row')].find(row=>row.point.id===focusedId);
            (target?.querySelector('summary') || target)?.focus({preventScroll:true});
        }
        next = page.next_cursor;
        $('#more').hidden = !next;
        sessions.places(view === 'contacts', !!next);
        $('#feedback').textContent = directoryNotice(append? $('#rows').childElementCount : visible);
    } catch {
        if (revision !== generation) return;
        $('#feedback').textContent = t.listFailed;
    } finally {
        if (revision === generation) {
            directoryBusy(false);
            if (epoch !== readEpoch) setTimeout(refreshVisible, 0);
        }
    }
}

function directory(name) {
    document.dispatchEvent(new Event('sohub-navigating'));
    if (!name || blocked) return;
    pendingDestination = null;
    const change = view !== name;
    if (active) reactions.leave();
    $('#messageOptions')?.close();
    $('#treeSheet')?.close();
    recovery.leave(active);
    $('#threadDrawer')?.close();
    $('#agentActions')?.close();
    active = null;
    document.dispatchEvent(new Event('sohub-left-contact'));
    view = name;
    if ($('#conversation') && !$('#conversation').hidden) {
        $('#conversation').hidden = true;
        enter($('#directory'), 'returning');
    }
    $('#directory').hidden = false;
    $('#directory').dataset.view = view;
    if (!change) document.scrollingElement.scrollTop = listScroll;
    for (const button of document.querySelectorAll('nav button')) {
        if (button.dataset.view === view) button.setAttribute('aria-current', 'page');
        else button.removeAttribute('aria-current');
    }
    $('#title').textContent = view === 'contacts' ? t.messages : t.devices;
    if (change) {
        directoryUpdate = null;
        directorySnapshot = null;
        $('#search').value = '';
    }
    network();
    // Returning to known rows is immediate, even when revalidation is slow.
    load(false, !change && !!directoryUpdate && !!$('#rows').childElementCount, change ? 1 : directoryPages);
}

function navigate(name) {
    if (blocked) return;
    if (document.body.dataset.notice) {
        delete document.body.dataset.notice;
        history.replaceState({scope,view:name},'');
        directory(name);
        return;
    }
    if (active && name === 'contacts' && history.state?.contact) {
        history.back();
        return;
    }
    if (name !== view || active) {
        const operation = active || view !== 'contacts' ? 'replaceState' : 'pushState';
        history[operation]({scope,view:name},'');
    }
    directory(name);
}
let restoring, pendingDestination;
$('#noticeReturn')?.addEventListener('click', () => navigate(view));
$('#noticeRetry')?.addEventListener('click', () => {
    delete document.body.dataset.notice;
    void restoreThread(history.state);
});
// A tap identifies one exact contact in the current authenticated view. Drop
// the launch hint once the directory has revalidated it, including on resume.
function openNotification(destination) {
    if (blocked || !destination?.contact || destination.view!==scope ||
        !rights.includes('contacts.list') || !rights.includes('messages.list')) return;
    const contact = destination.contact;
    const valid=id=>typeof id==='string' && /^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/.test(id);
    if (!valid(contact)) return;
    const replace = active || history.state?.contact;
    const reset = view!=='contacts' || $('#search').value;
    $('#search').value = '';
    for (const dialog of document.querySelectorAll('dialog[open]')) dialog.close();
    delete document.body.dataset.notice;
    if (reset || active && active.point.id!==contact) directory('contacts');
    restoring = null;
    const state = {scope,contact,notice:destination.permission===true ? 'permission' : 'message'};
    if (state.notice==='message' && valid(destination.message)) state.message=destination.message;
    history[replace ? 'replaceState' : 'pushState'](state,'',location.pathname);
    void restoreThread(state);
    return true;
}
async function restoreThread(state) {
    if (!state?.contact || state.scope !== scope || blocked || $('#search').value
        || active && (!state.notice || active.point.id!==state.contact)) return;
    if (state.notice) {
        if (!rights.includes('contacts.list') || !rights.includes('messages.list')) {
            delete document.body.dataset.notice;
            history.replaceState({scope,view},'');
            return;
        }
        // A quiet retry leaves the failure and its Retry in place.
        if (document.body.dataset.notice !== 'failed') {
            document.body.dataset.notice = 'loading';
            $('#noticeStatus').textContent = t.loading;
        }
    }
    if (view!=='contacts') {
        if (state.notice && !navigator.onLine) pendingDestination = state.contact;
        if (!state.notice || !navigator.onLine) return;
        directory('contacts');
    }
    pendingDestination = state.contact;
    if (!navigator.onLine || document.hidden || Date.now() < retryAt) return;
    // Notification lookup can be frozen before a conversation is selected.
    // Only the current read can choose a destination or clear its retry.
    const epoch = startRead();
    if (restoring?.contact === state.contact && restoring.epoch === epoch) return;
    const owner = restoring = {contact:state.contact,epoch};
    const previous = active;
    const current = ()=>restoring === owner && !lateRead(epoch) && active===previous && !blocked
        && pendingDestination===state.contact && history.state?.contact===state.contact
        && view==='contacts' && !$('#search').value;
    try {
        const query = new URLSearchParams({sessions:'continuous',contact_point_id:state.contact,limit:'1'});
        const page = await request('contacts.list.v1?'+query);
        if (!current()) return;
        const point = page.items.find(item=>item.id===state.contact);
        if (point && !state.notice) return select(point);
        if (point && !point.archived_at) {
            pendingDestination = null;
            delete document.body.dataset.notice;
            history.replaceState({scope,contact:point.id},'');
            let reading;
            if (!active) reading = select(point,null,state.message);
            else {
                // Only focus once the notification overlay has released the thread.
                focusThread();
                active.point = point;
                if (state.message) active.pendingJump=state.message;
                controls();
                showActivity();
                reading = syncHistory(false,true);
            }
            if (state.notice==='permission' && active?.point.id===point.id) {
                // The drawer compares its page with the last work report.
                // A cold launch does not know that report until the first read.
                const visit = active.visit;
                if (reading) await reading;
                if (restoring===owner && active?.visit===visit && active?.point.id===point.id && !lateRead(epoch)
                    && activityState(active.point)==='permission')
                    document.dispatchEvent(new Event('sohub-permission-notice'));
            }
            return;
        }
        if (!state.notice && rights.includes('messages.list') && current()) {
            const target = await replacement(state.contact);
            if (!current()) return;
            const live = await successor(state.contact,target,current);
            if (!current()) return;
            if (live) {
                history.replaceState({scope,contact:live.id},'');
                return select(live);
            }
        }
        pendingDestination = null;
        history.replaceState({scope,view},'');
        if (active) directory(view);
        if (state.notice) {
            document.body.dataset.notice = 'missing';
            $('#noticeStatus').textContent = t.missing;
        }
    } catch {
        // The next visible refresh retries only this exact pending destination.
        if (state.notice && current()) {
            document.body.dataset.notice = 'failed';
            $('#noticeStatus').textContent = t.historyReadFailed;
        }
    }
    finally { if (restoring === owner) restoring = null; }
}
window.addEventListener('popstate',event=>{
    if (blocked) return;
    // Let the fragment handler check the exact view before leaving this chat.
    if (location.hash && new URLSearchParams(location.hash.slice(1)).has('contact')) return;
    const state = event.state?.scope === scope ? event.state : null;
    delete document.body.dataset.notice;
    directory(state?.view === 'devices' ? 'devices' : 'contacts');
    $('#title').focus({preventScroll:true});
    void restoreThread(state);
});
for (const button of document.querySelectorAll('nav button')) {
    button.addEventListener('click', () => navigate(button.dataset.view));
}
$('#refresh').addEventListener('click', () => load());
$('#more').addEventListener('click', () => load(true));
$('#search').addEventListener('input', () => {
    if (!active && history.state?.contact) history.replaceState({scope,view},'');
    pendingDestination = null;
    clearTimeout(typing);
    directorySnapshot = null;
    directoryBusy(false);
    ++generation;
    reading = null;
    present();
    typing = setTimeout(() => load(), 200);
});
$('#back')?.addEventListener('click', () => {
    navigate('contacts');
});
$('#draft')?.addEventListener('input', event => {
    if (!active || blocked) return;
    dictation?.edited?.();
    active.text = event.target.value;
    recovery.draft(active);
    controls();
});
outbox.bind();
$('form')?.addEventListener('submit', outbox.submit);
$('#sync')?.addEventListener('click', () => {
    document.dispatchEvent(new Event('sohub-contact'));
    syncHistory();
});
$('#older')?.addEventListener('click', () => syncHistory(true));

window.setInterval(() => {
    if (!navigator.onLine && !document.hidden) network();
}, 10000);
window.addEventListener('offline', network);
// A directory read can also withdraw individual features without closing
// the conversation. Never infer withdrawal from an incomplete search page.
function updateCapabilities(chat,items) {
    if (!chat || chat !== active || blocked || chat.point.archived_at) return;
    const point = items.find(item=>item.id===chat.point.id);
    if (!point || point.archived_at || !Array.isArray(point.capabilities)) return;
    chat.nextProbe = Date.now()+15000;
    if (JSON.stringify(chat.point.capabilities)===JSON.stringify(point.capabilities)) return;
    chat.point = {...chat.point,capabilities:point.capabilities};
    controls();
    if ($('#sessionDetails')?.open) showConnectionFeatures(chat);
}

async function refreshCapabilities(chat) {
    if (chat.point.archived_at || !rights.includes('contacts.list') || !navigator.onLine
        || !chat.point.capabilities.includes('sync.session.v1') || Date.now() < (chat.nextProbe || 0)) return;
    chat.nextProbe = Date.now() + 15000;
    const id = chat.point.id, probe = chat.nextProbe;
    try {
        const query = new URLSearchParams({query: chat.point.name, limit:'25'});
        if (rights.includes('messages.list')) query.set('sessions','continuous');
        const page = await request('contacts.list.v1?' + query);
        if (chat.point.id === id && chat.nextProbe === probe) updateCapabilities(chat,page.items);
    } catch {
        // Keep the existing selection and draft while the catalogue is unavailable.
    }
}

function refreshVisible() {
    if (blocked || document.hidden || !navigator.onLine || Date.now() < retryAt) return;
    if (pendingDestination && history.state?.contact === pendingDestination) void restoreThread(history.state);
    if (active) {
        if (!active.sending) refreshCapabilities(active);
        if (!active.sending || waking(active)) syncHistory(false, true);
    }
    // Keep an existing first page current during a chat. Bound background traffic
    // independently of typing, message polling and the stream's event rate.
    const refreshDirectory = !active || !$('#directory').hidden || (directorySnapshot
        && Date.now() - (directoryUpdate || 0) >= 5000 && !$('#search').value);
    if (refreshDirectory && !loadingDirectory && directoryPages === 1
        && document.activeElement !== $('#search')) {
        load(false, true);
    }
}
window.setInterval(refreshVisible, 5000);
window.addEventListener('focus', () => {
    if (Date.now() - (active?.updated || directoryUpdate || 0) > 1000) refreshVisible();
});
document.addEventListener('visibilitychange', refreshVisible);
window.addEventListener('online', () => {
    network();
    refreshVisible();
});
window.addEventListener('pageshow', event => {
    if (event.persisted) location.reload();
});
if (view) {
    if (history.state?.scope !== scope) history.replaceState({scope,view},'');
    directory(history.state?.view === 'devices' ? 'devices' : view);
    if (!location.hash) void restoreThread(history.state);
    network();
} else endAccess();
