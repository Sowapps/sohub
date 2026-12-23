// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

const $ = selector => document.querySelector(selector);
const t = JSON.parse(document.body.dataset.copy);
const rights = JSON.parse(document.body.dataset.operations);
const scope = document.body.dataset.scope;
const chats = new Map();
let view = $('nav button')?.dataset.view;
let active = null;
let generation = 0;
let next = null;
let directoryUpdate;
let blocked = false;
let typing;
let retryAt = 0;
let loadingDirectory = false;
let directoryExpanded = false;
let directorySnapshot;
let connectionStarted = 0;
try { connectionStarted = Number(sessionStorage.getItem('sohub-connecting-'+scope)) || 0; } catch {}

function connectionNotice() {
    if (!connectionStarted || view !== 'contacts' || $('#search').value) return '';
    const elapsed = Date.now() - connectionStarted;
    if (elapsed < 12000) return t.linkWaiting;
    if (elapsed < 120000) return t.linkDelayed;
    return t.linkCheck;
}

function directoryNotice(any) {
    if (any && view === 'contacts' && !$('#search').value && connectionStarted) {
        connectionStarted = 0;
        try { sessionStorage.removeItem('sohub-connecting-'+scope); } catch {}
    }
    return any ? '' : connectionNotice() || t.blank;
}

function element(tag, text, className = '') {
    const node = document.createElement(tag);
    node.textContent = text;
    node.className = className;
    return node;
}

function endAccess() {
    blocked = true;
    document.dispatchEvent(new Event('sohub-ended'));
    ++generation;
    attachments.clear();
    for (const chat of chats.values()) questionForget(chat);
    chats.clear();
    directorySnapshot = null;
    next = null;
    active = null;
    document.body.replaceChildren(element('p', t.denied, 'end'));
}

async function request(path, write) {
    if (blocked || !navigator.onLine) throw new Error('offline');
    const headers = { 'X-SoHub-View': scope };
    if (write) headers['Content-Type'] = 'application/json';
    const response = await fetch('/app/v1/' + path, {
        method: write ? 'POST' : 'GET', headers, body: write && JSON.stringify(write),
        cache: 'no-store', credentials: 'same-origin', redirect: 'error', signal: AbortSignal.timeout(5000),
    });
    if ([401, 403].includes(response.status)) {
        endAccess();
        throw new Error('denied');
    }
    if (response.status === 429 || response.status === 503) {
        const wait = Number(response.headers.get('Retry-After')) || 30;
        retryAt = Math.max(retryAt, Date.now() + wait * 1000);
    }
    const payload = await response.json();
    if (!response.ok || !payload.result) throw new Error(payload.error?.code || 'unavailable');
    if (write && payload.request_id !== write.request_id) throw new Error('unavailable');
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
    $('#refresh').disabled = !online;
    $('#more').disabled = !online;
    $('#search').disabled = !online;
    controls();
}

const previews = new WeakMap();
function shortQuote(item) {
    if (!item?.text) return t.missingQuote;
    if (previews.has(item)) return previews.get(item);
    const chars = Array.from(messageView.preview(item.text).trim().replace(/\s+/gu, ' '));
    const preview = chars.slice(0, 72).join('') + (chars.length > 72 ? '…' : '');
    previews.set(item,preview);
    return preview;
}

function canReply(chat, item) {
    return active === chat && !blocked && canWrite(chat.point) && !chat.unknown && !chat.sending && !chat.checking
        && item.direction === 'incoming' && item.observed !== 'local' && typeof item.text === 'string'
        && ['received','read','transmitted'].includes(item.state)
        && chat.history.some(row => row.id === item.id && row.text === item.text && row.direction === item.direction
            && row.observed === item.observed && ['received','read','transmitted'].includes(row.state));
}

function selectReply(chat, item) {
    if (!canReply(chat, item)) return;
    chat.reply = item.id;
    controls();
    $('#draft').focus({preventScroll:true});
}

function cancelReply() {
    if (!active || active.sending || active.unknown || active.checking) return;
    active.reply = null;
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
        || document.elementFromPoint(end.clientX,end.clientY) !== cancelQuote) return;
    event.preventDefault();
    cancelReply();
}, {passive:false});

function controls() {
    if (!active || blocked) return;
    const chat = active;
    const busy = chat.sending || chat.checking;
    const canCheck = rights.includes('messages.get') && Boolean(chat.unknown);
    if ($('#sync')) $('#sync').disabled = chat.syncing || busy || !navigator.onLine;
    $('#older').hidden = !chat.cursor;
    $('#older').disabled = chat.syncing || busy || !navigator.onLine;
    $('#syncStatus').textContent = chat.syncNotice || '';
    $('#archive').hidden = !chat.point.archived_at;
    $('#archive').textContent = chat.point.archived_at ? t.archived : '';
    if (!$('form')) return;
    $('form').hidden = !canWrite(chat.point);
    $('#quoteDraft').hidden = !chat.reply;
    $('#cancelReply').disabled = Boolean(chat.unknown || busy);
    const author = Array.from(chat.point.name);
    const name = author.slice(0,18).join('') + (author.length > 18 ? '…' : '');
    const quote = chat.reply ? name + ' — ' + shortQuote(chat.history.find(row => row.id === chat.reply)) : '';
    if ($('#quoteDraft span').textContent !== quote) $('#quoteDraft span').textContent = quote;
    $('#draft').readOnly = Boolean(chat.unknown || busy);
    const attached = attachments.controls(chat, Boolean(chat.unknown || busy));
    $('#draft').required = !attached;
    $('.primary').disabled = !navigator.onLine || busy || chat.unknown || (!chat.text.trim() && !attached);
    $('#check').hidden = !canCheck;
    $('#check').disabled = busy || !navigator.onLine;
    $('#notice').textContent = chat.notice;
}

function renderChat() {
    if (!active || blocked) return;
    $('#directory').hidden = true;
    $('#conversation').hidden = false;
    $('#recipient').textContent = active.point.name;
    showActivity();
    $('#binding').replaceChildren(displayId(active.point.id));
    if ($('#draft') && $('#draft').value !== active.text) $('#draft').value = active.text;
    const history = $('#history');
    const visible = new Map(active.history.map(item => [item.id, item]));
    // Removing a focused field dismisses the mobile keyboard even if focus is restored.
    const focused = document.activeElement?.closest('.questionCard')?.closest('article');
    let anchor = focused && focused.parentNode === history && focused.questionChat === active
        && JSON.stringify(visible.get(focused.questionId)) === focused.questionSnapshot ? focused : null;
    if (anchor) {
        for (const node of [...history.children]) if (node !== anchor) node.remove();
    } else history.replaceChildren();
    for (const item of active.history) {
        if (anchor && anchor.questionId === item.id) {
            questionRefresh(active);
            anchor = null;
            continue;
        }
        const bubble = element('article', '', item.direction || 'outgoing');
        bubble.setAttribute('aria-label', t[item.direction || 'outgoing']);
        if (item.replyTo) {
            const parent = visible.get(item.replyTo);
            const quote = element('blockquote', '');
            quote.append(element('span', t.inReplyTo + ' '));
            quote.append(element('bdi', shortQuote(parent)));
            bubble.append(quote);
        }
        bubble.append(element('p', item.text ?? t.waiting), element('small', t[item.state] || t.unknown));
        if (item.observed) {
            const label = {local:t.localInput, final:t.sessionReply, progress:t.sessionProgress}[item.observed];
            if (item.observed === 'local') bubble.className = 'outgoing';
            bubble.setAttribute('aria-label', label);
            bubble.querySelector('small').textContent = label;
        }
        if (item.recovered && !item.observed) bubble.querySelector('small').textContent = t.recovered;
        if (item.text === undefined) {
            const status = active.point.archived_at ? t.undelivered : item.direction === 'incoming' && ['recorded','expired'].includes(item.state)
                ? (navigator.onLine ? (active.receiptFailed ? t.unavailable : t.recovering) : t.offlineMessage) : t[item.state] || t.unknown;
            bubble.querySelector(':scope > p').textContent = status;
            bubble.querySelector('small').hidden = true;
        }
        if (item.state === 'recorded' && item.direction !== 'incoming' && !item.observed && !item.timing) {
            bubble.querySelector('small').dataset.queued = 'true';
        }
        messageView(bubble, item, active);
        attachments.show(bubble, item, active);
        const question = questionCard(active, item);
        if (question) {
            bubble.questionChat = active;
            bubble.questionId = item.id;
            bubble.questionSnapshot = JSON.stringify(item);
            bubble.append(question);
        }
        history.insertBefore(bubble, anchor);
    }
    showActivity();
    controls();
}

function select(point) {
    if (!chats.has(point.id)) {
        chats.set(point.id, { point, history: [], text: '', notice: '', sending: false, checking: false, unknown: false });
    }
    active = chats.get(point.id);
    active.point = point;
    renderChat();
    network();
    $('#recipient').focus();
    document.dispatchEvent(new Event('sohub-contact'));
    if (!active.sending && !active.checking) syncHistory();
}

async function syncHistory(older = false, background = false) {
    const chat = active;
    if (!chat || !rights.includes('messages.list') || chat.syncing || !navigator.onLine) return;
    chat.syncing = true;
    const generation = chat.change || 0;
    if (!background) chat.syncNotice = t.loading;
    let changed = false;
    controls();
    try {
        const query = new URLSearchParams({ contact_point_id: chat.point.id });
        query.set('sessions','retained');
        if (older && chat.cursor) query.set('cursor', chat.cursor);
        const result = await request('messages.list.v1?' + query);
        if (generation !== (chat.change || 0)) return;
        if (result.archived_at || (chat.point.session_until && !result.session_until)) {
            const newlyClosed = !chat.point.archived_at;
            chat.point = {...chat.point, capabilities:[], archived_at:result.archived_at || chat.point.session_until};
            if (newlyClosed && active === chat) {
                $('#sessionDetails')?.close();
                $('#messageOptions')?.close();
                $('#mediaDialog')?.close();
                document.dispatchEvent(new Event('sohub-contact'));
            }
            changed = newlyClosed;
        } else if (result.session_until) chat.point.session_until = result.session_until;
        if (chat.point.session_until) {
            chat.point.activity = result.activity;
            if (active === chat) showActivity();
        }
        const rows = result.items.filter(item => item.contact_point_id === chat.point.id).reverse().map(item => ({
            recovered: item.recovered, timing: item.content?.timing, images: item.content?.images,
            form: item.content?.form, questionUntil: item.question_until, answeredBy: item.answered_by,
            observed: item.observed_as,
            id: item.id, replyTo: item.in_reply_to, text: item.content?.text, state: item.deliveries[0].state, direction: item.direction,
        }));
        let history = rows;
        let cursor = result.next_cursor;
        if (older) {
            const known = new Set(chat.history.map(item => item.id));
            history = [...rows.filter(item => !known.has(item.id)), ...chat.history];
            chat.expanded = true;
        } else {
            chat.updated = Date.now();
            // Keep earlier pages only when they overlap the new, authorized page.
            const start = chat.history.findIndex(item => item.id === rows[0]?.id);
            if (chat.expanded && cursor && start > 0) {
                history = [...chat.history.slice(0, start), ...rows];
                cursor = chat.cursor;
            } else {
                chat.expanded = false;
            }
        }
        changed = changed || JSON.stringify(chat.history) !== JSON.stringify(history);
        if (changed) chat.history = history;
        chat.cursor = cursor;
        chat.syncNotice = '';
    } catch {
        chat.syncNotice = t.unavailable;
    } finally {
        if (chat.syncNotice === t.loading) chat.syncNotice = '';
        chat.syncing = false;
        if (active === chat) {
            if (changed) renderChat();
            else controls();
        }
    }
}

function displayId(id) {
    const tag = element('span', '#' + id.slice(-8), 'identifier');
    tag.title = id;
    return tag;
}

function canWrite(point) {
    return !point.archived_at && rights.includes('messages.send') && point.capabilities.includes('text.receive.v1');
}

function row(item) {
    const device = view === 'devices';
    const enabled = !device && (canWrite(item) || rights.includes('messages.list'));
    const line = element(enabled ? 'button' : 'div', '', 'row');
    if (!device) {
        const dot = element('span', '', 'dot');
        dot.setAttribute('aria-hidden', 'true');
        dot.dataset.state = item.availability;
        line.append(dot);
    }
    const body = element('span', '', 'detail');
    body.append(element('strong', item.name));
    line.append(body);
    if (!device) {
        if (item.activity) {
            body.append(element('small', locationLabel(item.activity)));
            const status = element('small', '', 'sessionState');
            status.point = item;
            updateLabel(status, item);
            body.append(status);
        }
        const date = item.archived_at || item.session_until;
        if (date) {
            const label = item.archived_at ? t.archivedAt : t.sessionUntil;
            body.append(element('small', label + ' ' + new Date(date).toLocaleString(document.documentElement.lang,
                {dateStyle:'short',timeStyle:'short'})));
            if (item.archived_at) line.dataset.archived = 'true';
        } else {
            body.append(element('small', canWrite(item) ? t.text : enabled ? t.readOnly : t.unsupported));
            line.append(displayId(item.id));
        }
    }
    if (enabled) line.addEventListener('click', () => select(item));
    return line;
}

async function load(append = false, background = false) {
    if (blocked || !view || !navigator.onLine) return;
    const revision = ++generation;
    const params = new URLSearchParams({ query: $('#search').value, limit: '25' });
    if (view === 'contacts' && rights.includes('messages.list')) params.set('sessions','retained');
    if (append && next) params.set('cursor', next);
    loadingDirectory = true;
    if (!background) {
        $('#more').hidden = true;
        $('#feedback').textContent = connectionNotice() || t.loading;
    }
    try {
        const page = await request(view + '.list.v1?' + params);
        if (revision !== generation) return;
        const visible = page.items.some(item => !item.archived_at) || (!connectionStarted && page.items.length);
        if (!append) {
            directoryUpdate = Date.now();
            const snapshot = JSON.stringify([view, page.items]);
            if (background && snapshot === directorySnapshot) {
                next = page.next_cursor;
                $('#more').hidden = !next;
                $('#feedback').textContent = directoryNotice(visible);
                return;
            }
            directorySnapshot = snapshot;
            directoryExpanded = false;
            $('#rows').replaceChildren();
        } else {
            directoryExpanded = true;
        }
        for (const item of page.items) {
            let group = $('#rows');
            if (view === 'devices') {
                const kind = item.owner_kind;
                group = document.getElementById('devices-' + kind);
                if (!group) {
                    group = element('section', '');
                    group.id = 'devices-' + kind;
                    group.append(element('h2', t[kind]));
                    if (kind === 'person') $('#rows').prepend(group);
                    else $('#rows').append(group);
                }
            }
            group.append(row(item));
        }
        next = page.next_cursor;
        $('#more').hidden = !next;
        $('#feedback').textContent = directoryNotice(append ? $('#rows').childElementCount : visible);
    } catch {
        if (revision !== generation) return;
        $('#feedback').textContent = t.unavailable;
    } finally {
        if (revision === generation) loadingDirectory = false;
    }
}

function directory(name) {
    if (!name || blocked) return;
    const change = view !== name;
    if (change && !navigator.onLine) return;
    $('#messageOptions')?.close();
    active = null;
    view = name;
    if ($('#conversation')) $('#conversation').hidden = true;
    $('#directory').hidden = false;
    for (const button of document.querySelectorAll('nav button')) {
        if (button.dataset.view === view) button.setAttribute('aria-current', 'page');
        else button.removeAttribute('aria-current');
    }
    $('#title').textContent = view === 'contacts' ? t.messages : t.devices;
    if (change) {
        directoryUpdate = null;
        directorySnapshot = null;
        $('#search').value = '';
        $('#rows').replaceChildren();
    }
    network();
    load();
}

function confirmReceipt(chat, intent, result) {
    if (!result.id || !result.deliveries?.[0]) throw new Error('unavailable');
    if (result.in_reply_to !== intent.input.in_reply_to) throw new Error('request_conflict');
    if (result.content && (result.content.text !== intent.input.content.text
        || result.content.timing !== intent.input.content.timing
        || JSON.stringify(result.content.images) !== JSON.stringify(intent.input.content.images))) throw new Error('request_conflict');
    chat.change = (chat.change || 0) + 1;
    const state = result.deliveries[0].state;
    const item = chat.history.find(entry => entry.id === result.id);
    if (item) item.state = state;
    else chat.history.push({ id: result.id, text: intent.input.content.text, images: intent.input.content.images,
        replyTo: intent.input.in_reply_to, timing: intent.input.content.timing, state });
    attachments.sent(chat);
    if (chat.unknown || chat.sending) {
        chat.text = '';
        chat.reply = null;
    }
    chat.last = intent;
    chat.unknown = false;
    chat.notice = '';
}

async function submit(event) {
    event.preventDefault();
    if (!active || !canWrite(active.point) || $('.primary').disabled || !navigator.onLine) return;
    const chat = active;
    if (new TextEncoder().encode(chat.text).length > 16384) {
        chat.notice = t.invalid;
        return controls();
    }
    const intent = {
        request_id: crypto.randomUUID(),
        expires_at: new Date(Date.now() + 15 * 60 * 1000).toISOString().replace(/\.\d+Z$/, 'Z'),
        input: {
            ...(chat.reply ? {in_reply_to:chat.reply} : {target:{kind:'contact_point', id:chat.point.id}}),
            content: { type: 'text', version: 1, text: chat.text.trim() ? chat.text : t.image },
        },
    };
    if (chat.guide) intent.input.content.timing = 'steer';
    chat.sending = true;
    chat.notice = t.pending;
    controls();
    try {
        if (chat.files?.length) {
            try {
                intent.input.content.images = await attachments.upload(chat);
            } catch {
                chat.notice = t.imageFailed;
                return;
            }
        }
        confirmReceipt(chat, intent, await request('messages.send.v1', intent));
    } catch (error) {
        if (error.message === 'rate_limited') chat.notice = t.throttled;
        else if (error.message === 'invalid_input') chat.notice = t.invalid;
        else if (['not_found', 'unsupported_capability'].includes(error.message)) chat.notice = t.missing;
        else if (error.message === 'expired') chat.notice = t.expired;
        else {
            chat.unknown = intent;
            chat.notice = error.message === 'request_conflict' ? t.conflict : t.uncertain;
        }
    } finally {
        chat.sending = false;
        if (chat === active) renderChat();
    }
}

async function checkStatus() {
    const chat = active;
    const intent = chat.unknown || chat.last;
    if (!intent || chat.checking || !navigator.onLine) return;
    chat.checking = true;
    controls();
    try {
        const result = await request('messages.get.v1?original_request_id=' + intent.request_id);
        confirmReceipt(chat, intent, result);
    } catch (error) {
        chat.notice = error.message === 'not_found' ? t.noProof : t.uncertain;
    } finally {
        chat.checking = false;
        if (active === chat) renderChat();
    }
}

for (const button of document.querySelectorAll('nav button')) {
    button.addEventListener('click', () => directory(button.dataset.view));
}
$('#refresh').addEventListener('click', () => load());
$('#more').addEventListener('click', () => load(true));
$('#search').addEventListener('input', () => {
    clearTimeout(typing);
    directorySnapshot = null;
    loadingDirectory = false;
    ++generation;
    $('#rows').replaceChildren();
    $('#more').hidden = true;
    typing = setTimeout(() => load(), 200);
});
$('#back')?.addEventListener('click', () => {
    directory('contacts');
    $('#title').focus();
});
$('#draft')?.addEventListener('input', event => {
    active.text = event.target.value;
    controls();
});
$('form')?.addEventListener('submit', submit);
$('#sync')?.addEventListener('click', () => {
    document.dispatchEvent(new Event('sohub-contact'));
    syncHistory();
});
$('#older')?.addEventListener('click', () => syncHistory(true));
$('#check')?.addEventListener('click', checkStatus);
window.setInterval(() => {
    if (!navigator.onLine && !document.hidden) network();
}, 10000);
window.addEventListener('offline', network);
// Read-only fallback until the installation supplies real-time change signals.
async function refreshCapabilities(chat) {
    if (chat.point.archived_at || !rights.includes('contacts.list') || chat.point.capabilities.includes('image.receive.v1')
        || !chat.point.capabilities.includes('sync.session.v1') || Date.now() < (chat.nextProbe || 0)) return;
    chat.nextProbe = Date.now() + 15000;
    try {
        const page = await request('contacts.list.v1?' + new URLSearchParams({query: chat.point.name, limit:'25'}));
        const point = page.items.find(item => item.id === chat.point.id);
        if (!point || active !== chat || blocked || !point.capabilities.includes('image.receive.v1')) return;
        chat.point = {...chat.point, capabilities: point.capabilities};
        controls();
    } catch {
        // Keep the existing selection and draft while the catalogue is unavailable.
    }
}

function refreshVisible() {
    if (blocked || document.hidden || !navigator.onLine || Date.now() < retryAt) return;
    if (active) {
        if (!active.sending && !active.checking) {
            refreshCapabilities(active);
            syncHistory(false, true);
        }
    }
    if ((!active || !$('#directory').hidden) && !loadingDirectory && !directoryExpanded
        && document.activeElement !== $('#search') && !$('#rows').contains(document.activeElement)) {
        load(false, true);
    }
}
window.setInterval(refreshVisible, 5000);
document.addEventListener('visibilitychange', refreshVisible);
window.addEventListener('online', () => {
    network();
    refreshVisible();
});
window.addEventListener('pageshow', event => {
    if (event.persisted) location.reload();
});
if (view) {
    directory(view);
    network();
} else endAccess();
