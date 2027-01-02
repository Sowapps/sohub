// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

let liveConnected = false;
// On resume only a fresh authorized read may restore a recent observation
// (suspendedActivity and readEpoch live in app.js, next to the reads).
let clockOffset = 0;
// Use the server clock for the sample window, even on a phone with a skewed clock.
function observeClock(response, started) {
    const date = Date.parse(response.headers.get('Date'));
    const now = Date.now();
    if (Number.isFinite(date) && now-started < 4000) {
        const offset = date-now;
        clockOffset = Math.abs(offset) > 2000 ? offset : 0;
    }
}
function locationLabel(activity) {
    return [activity.server, activity.project, activity.client].filter(Boolean).join(' · ');
}

function activityState(point) {
    const data = point.activity;
    if (!data) return 'unknown';
    const observed = Date.parse(data.observed_at) - clockOffset;
    const age = Date.now() - observed;
    const closed = point.archived_at || Date.parse(point.session_until) <= Date.now()+clockOffset;
    return closed ? 'offline' : navigator.onLine && !document.hidden && !suspendedActivity.has(data) && age >= -2000 && age < 15000
        ? data.state : 'unknown';
}

function freshActivity(point) {
    const age = Date.now()+clockOffset-Date.parse(point.activity?.observed_at);
    return !point.archived_at && navigator.onLine && !document.hidden && age>=-2000 && age<15000;
}

// A remote channel reports every ten seconds. A missing heartbeat is not a closed grant.
function workstationStatus(point) {
    if (point.archived_at || Date.parse(point.session_until) <= Date.now()+clockOffset) return '';
    const sample = point.activity;
    if (!sample) return point.awaiting_workstation ? 'activityWaiting' : '';
    if (!sample.workstation || activityState(point)!=='unknown') return '';
    if (!navigator.onLine || document.hidden || suspendedActivity.has(sample)) return 'activityUnknown';
    if (freshActivity(point)) return 'activityConnected';
    const age = Date.now()+clockOffset-Date.parse(sample.observed_at);
    return age >= 30000 ? 'workstationOffline' : 'activityUnknown';
}

function queueLabel(point,native=false) {
    // Only the explicit choice enters the client queue on a three-mode relay.
    const steering = native || (!point.capabilities?.includes('turn.native.v1')
        && point.capabilities?.includes('turn.steer.v1') && point.activity?.client?.toLowerCase() !== 'claude');
    if (workstationStatus(point)==='workstationOffline') return t.workstationHold;
    const reason = {draft:t.waitDraft, permission:t.waitPermission, paused:t.waitPaused,
        question:t.waitQuestion, error:t.waitError, working:steering ? '' : t.waitWorking, thinking:steering ? '' : t.waitWorking,
        // A fresh sample that says unknown means the relay runs but cannot read the terminal.
        unknown:!point.activity?.workstation && freshActivity(point) ? t.waitUnread : ''};
    return reason[activityState(point)] || t.recorded;
}

// Guidance does not wait for the end of the work. Name only what really holds it.
function guideLabel(point) {
    return ['draft','permission','paused','question','error','unknown'].includes(activityState(point)) && queueLabel(point) !== t.recorded
        ? queueLabel(point) : t.guidePending;
}

function forcedLabel(point) {
    const hold = guideLabel(point);
    return hold === t.guidePending ? t.forced : t.forced + ' · ' + hold;
}

function updateLabel(node, point) {
    const data = point.activity;
    const state = activityState(point);
    // Channel liveness is observable. A terminal's idle state is not.
    const key = 'activity' + state.charAt(0).toUpperCase() + state.slice(1);
    // The open chat may lose its sample before the next directory refresh.
    const location = data && node.classList.contains('sessionState')
        ? [data.server,data.project].filter(value=>value && !point.name.includes(value)) : [];
    const text = [t[workstationStatus(point) || key] || t.activityUnknown,...location].join(' · ');
    if (node.textContent !== text) node.textContent = text;
    if (node.dataset.state !== state) node.dataset.state = state;
}

// Tells the person whether the session waits for them or only works, and never guesses without a fresh sample.
function explainHold(point) {
    let node = $('#detailHold');
    const after = $('#detailExpiry');
    if (!node && after) {
        node = element('p','');
        node.id = 'detailHold';
        after.after(node);
    }
    if (!node) return;
    const channel = workstationStatus(point);
    let text = '';
    if (channel) {
        if (channel==='workstationOffline') text = t.workstationHold;
        if (channel==='activityUnknown') text = t.explainStale;
    } else if (point.activity) {
        const state = activityState(point);
        const working = queueLabel(point) === t.waitWorking ? t.explainWorkingQueued : t.explainWorking;
        text = {permission:t.explainPermission, question:t.explainQuestion, draft:t.explainDraft, paused:t.explainPaused,
            error:t.explainError, working, thinking:working, offline:t.explainOffline,
            unknown:freshActivity(point) ? t.explainUnread : t.explainStale}[state] || '';
    }
    node.hidden = !text;
    if (node.textContent !== text) node.textContent = text;
}

// Ignore an observation left over from an operation that has just disappeared.
function acceptWork(chat, result) {
    if (!result.ongoing) {
        // History is newest first and can include a predecessor's rows.
        const closed = result.items.find(item=>item.contact_point_id===chat.point.id
            && ['completed','cancelled','failed'].includes(item.content?.operation?.state));
        const until = closed?.created_at ?? (chat.ongoing ? chat.point.activity?.observed_at : null);
        if (until) chat.closedSample = Math.max(chat.closedSample || 0, Date.parse(until));
    }
    chat.ongoing = result.ongoing;
}

// A sample never creates an operation, a message, or a target for a progress request.
function workSummary(chat) {
    if (chat.point.archived_at) return null;
    const job = chat.ongoing;
    const state = currentWorkState(chat);
    const wait = {permission:t.activityPermission, question:t.activityQuestion,
        paused:t.activityPaused, error:t.activityError}[state];
    if (!job && wait) return {mode:'waiting', value:wait};
    const detected = {thinking:t.activityThinking, working:t.activityWorking}[state];
    if (!job) return detected ? {mode:'running', value:detected} : null;
    if (job.state === 'approved' && !job.pending && detected)
        return {mode:'running', value:detected, job};
    const waiting = job.state==='waiting' || job.state==='blocked';
    const hold = !job.pending && !(waiting && job.label) && wait;
    const stage = {approved:t.workApproved, running:t.workRunning, waiting:t.workWaiting,blocked:t.workBlocked}[job.state];
    const minutes = Math.floor((Date.now()+clockOffset-Date.parse(job.reported_at))/60000);
    const overdue = minutes>=5;
    // A client can be free while a background task is paused. Preserve the
    // authored reason even after the freshness window closes.
    const mode = !navigator.onLine ? 'offline' : waiting || hold || (overdue && wait) ? 'waiting'
        : overdue ? (detected ? 'running' : 'stale') : job.state;
    const observed = detected || (state==='idle' ? t.activityIdle : null);
    const reason = waiting ? job.label || stage : hold || (overdue ? wait || observed : job.label || stage);
    const percent = overdue ? null : job.percent;
    const notice = [overdue ? t.lastReportAge.replace('{minutes}',String(minutes)) : null,
        mode==='offline' ? t.offlineMessage : null].filter(Boolean).join(' · ');
    const obstacle = job.state==='blocked' && reason!==stage ? stage : null;
    const value = [obstacle,reason,Number.isInteger(percent) ? percent+' %' : null,notice].filter(Boolean).join(' · ');
    return {mode,value,job,overdue,reason,percent,notice};
}

// Only real messages own timeline positions. A GO can host the pending
// acknowledgement until the first authored report arrives.
function decorateReport(bubble,item) {
    if (item.observed || typeof item.text !== 'string') return;
    if (item.approval && !item.earlier) bubble.workId=item.id;
    const report=item.operation;
    if (!report) return;
    const {state,label}=workLots.stage(item);
    if (!state) return;
    bubble.classList.add('workReport');
    if (!item.earlier) bubble.workId=item.id;
    bubble.dataset.workState=report.state;
    bubble.prepend(element('strong',label,'reportStage'));
}

function placeWorkControl(indicator,job,permission) {
    // Never infer identity from a snapshot's text, timestamp or percentage.
    const id=job?.report_id || (job?.state==='approved' && job.id);
    const row=id && Array.from($('#history').children).find(node=>node.workId===id);
    if (row && indicator.parentElement!==row) row.prepend(indicator);
    else if (!row && permission) {
        if (indicator.parentElement!==$('#history')) $('#history').append(indicator);
    } else if (!row && $('#history').contains(indicator)) $('#detailState').after(indicator);
}

function currentWorkState(chat) {
    return Date.parse(chat.point.activity?.observed_at) <= chat.closedSample
        ? 'unknown' : activityState(chat.point);
}

function pendingRequest(chat) {
    if (!chat || chat.point.archived_at || blocked || !navigator.onLine) return false;
    return ['permission','question'].includes(currentWorkState(chat)) || ['waiting','blocked'].includes(chat.ongoing?.state);
}

function reviewRequest(chat) {
    if (chat !== active || !pendingRequest(chat)) return;
    if ($('#sessionDetails').open) $('#sessionDetails').close();
    threadDrawer?.resolve(chat);
}

document.addEventListener('sohub-permission-notice', () => {
    if (active && currentWorkState(active)==='permission' && !document.querySelector('dialog[open]'))
        reviewRequest(active);
});

function showWork(chat) {
    const indicator = $('#operationStatus');
    const summary = workSummary(chat);
    const resolve = pendingRequest(chat);
    const permission = resolve && rights.includes('messages.list') && !summary?.job?.pending && currentWorkState(chat)==='permission';
    // A compact lot has its own detail action. Keep the existing session action as well.
    const hasLot = workLots.refresh(chat,summary);
    placeWorkControl(indicator,summary?.job,permission && !hasLot);
    const shortcut = $('#reviewRequest');
    shortcut.hidden = !resolve || (!!summary?.job && indicator.closest('#sessionDetails') && !summary.job.pending);
    shortcut.onclick = resolve ? () => reviewRequest(chat) : null;
    if (indicator.hidden !== !summary) indicator.hidden = !summary;
    const {mode, value='', job} = summary || {};
    indicator.classList.toggle('overdue',!!summary?.overdue);
    const title = job ? job.title+' · '+value : value;
    const label = indicator.querySelector('span');
    if (label.textContent !== value) label.textContent = value;
    if (indicator.title !== title) indicator.title = title;
    if (!summary) {
        indicator.onclick = null;
        return;
    }
    const disabled = !permission && (!job || job.pending || !navigator.onLine || !canWrite(chat.point) || recovery.pending(chat));
    if (indicator.disabled !== disabled) indicator.disabled = disabled;
    if (indicator.dataset.state !== mode) indicator.dataset.state = mode;
    indicator.onclick = () => {
        if (active !== chat || blocked || !workSummary(chat)) return;
        if (resolve) return reviewRequest(chat);
        if (job && chat.ongoing === job) {
            if ($('#sessionDetails').open) $('#sessionDetails').close();
            attachments.quick(chat);
        }
    };
}

// The directory advertises capabilities for this contact. A channel heartbeat
// says nothing about local terminal access or the provider's account.
function workstationChannel(point) {
    return !!(point.awaiting_workstation || point.activity?.workstation);
}

function sessionActive(point) {
    return !!point && !point.archived_at && Date.parse(point.session_until)>Date.now()+clockOffset;
}

function showConnectionFeatures(chat) {
    const panel = $('#connectionFeatures');
    if (!panel) return;
    const point = chat?.point;
    const hidden = !point?.session_until || !!point.archived_at || blocked;
    if (panel.hidden !== hidden) panel.hidden = hidden;
    // Cancellation does not require capture or recognized activity. A
    // workstation channel has no terminal at all, even if an old flag remains.
    const remote = !!point && workstationChannel(point);
    const cancelPanel = $('#cancelPanel');
    if (cancelPanel) cancelPanel.hidden = remote;
    if (panel.hidden) return;
    const channel = workstationStatus(point);
    const available = chat.authorized && navigator.onLine && sessionActive(point)
        && !['workstationOffline','activityWaiting','activityUnknown'].includes(channel);
    const write = (id, label) => {
        const node = $(id);
        if (node.textContent !== label) node.textContent = label;
    };
    const has = name => point.capabilities?.includes(name);
    const capture = $('#terminalCapture');
    if (capture) capture.hidden = remote || !has('terminal.capture.v1');
    write('#featureTerminal', remote ? t.featureUnsupported : available && has('terminal.capture.v1')
        ? t.featureAvailable : t.featureUnavailable);
    write('#featureImages', !has('image.receive.v1') ? t.featureNotOffered
        : available && canWrite(point) ? t.featureSupported : t.featureUnavailable);
    write('#featurePeers', !dialogueEndpoint(point) ? t.featureNotOffered
        : available && dialogueRights() ? t.featureByPermission : t.featureUnavailable);
}

let quotaIdentity;
function showActivity() {
    if (!active || blocked) return;
    const stateNow = activityState(active.point);
    if (stateNow==='permission') active.permissionVisible = true;
    else if (active.permissionVisible && ['working','thinking','idle','draft','question','paused'].includes(stateNow)) {
        active.permissionVisible = false;
        touch.say(t.permissionCleared);
    }
    showWork(active);
    explainHold(active.point);
    const data = active.point.activity;
    if ($('#sessionDetails')?.open) showConnectionFeatures(active);
    const identity = JSON.stringify([active.point.id,data?.client,data?.server,workstationChannel(active.point),
        active.point.archived_at,active.point.session_until,sessionActive(active.point)]);
    if (identity !== quotaIdentity) {
        quotaIdentity = identity;
        document.dispatchEvent(new Event('sohub-quota-identity'));
    }
    const heading = $('#activity');
    const note = $('#observation');
    const channel = workstationStatus(active.point);
    heading.hidden = !data && !channel;
    note.hidden = !data;
    const summary = $('#detailState');
    const attention = $('#localAttention');
    if (!data) {
        attention.hidden = true;
        if (heading.textContent!==(t[channel] || '')) heading.textContent = t[channel] || '';
        if (summary.textContent!==heading.textContent) summary.textContent = heading.textContent;
        note.textContent = '';
        delete heading.dataset.state;
        delete summary.dataset.state;
        for (const receipt of document.querySelectorAll('#history [data-queued]:is([data-queued=true],[data-queued=native],[data-queued=guide])')) receipt.textContent = t.recorded;
        return;
    }
    updateLabel(heading, active.point);
    const state = heading.dataset.state;
    summary.dataset.state = state;
    summary.textContent = [heading.textContent,locationLabel(data)].filter(Boolean).join(' · ');
    const link = channel==='activityConnected' ? t.workstationConnected : state === 'offline' ? t.linkClosed : state === 'unknown' ? t.linkMissing : t.linkSeen;
    const guiding = ['working','thinking'].includes(state) && active.point.capabilities.includes('turn.steer.v1');
    const action = {permission:t.localPermission,draft:t.localDraft,question:t.localQuestion,
        paused:t.localPaused,error:t.localError}[state] || '';
    attention.hidden = !action || (state==='permission' && $('#operationStatus').parentElement===$('#history'));
    const review = pendingRequest(active) && ['permission','question'].includes(state);
    if (attention.dataset.action !== state || !!attention.firstElementChild !== review) {
        attention.dataset.action = state;
        attention.textContent = action;
        if (review) {
            const button = element('button',t.reviewRequest);
            button.type = 'button';
            button.onclick = () => reviewRequest(active);
            attention.append(' ',button);
        }
    }
    const readiness = state === 'idle' ? t.inputRecheck : guiding ? t.inputGuide
        : ['unknown','offline'].includes(state) ? t.inputUnknown : t.inputWait;
    for (const receipt of document.querySelectorAll('#history :is([data-queued=guide],[data-queued=forced])')) {
        const label = receipt.dataset.queued === 'forced' ? forcedLabel(active.point) : guideLabel(active.point);
        if (receipt.textContent !== label) receipt.textContent = label;
    }
    for (const receipt of document.querySelectorAll('#history :is([data-queued=true],[data-queued=native])')) {
        const label = queueLabel(active.point,receipt.dataset.queued==='native');
        if (receipt.textContent !== label) receipt.textContent = label;
    }
    const detail = [locationLabel(data), heading.textContent, link, readiness,
        t.activityTime + ' · ' + new Date(data.observed_at).toLocaleString(document.documentElement.lang),
        t.activityHelp].join('\n');
    if (note.textContent !== detail) note.textContent = detail;
}

document.addEventListener('DOMContentLoaded', () => {
    if (typeof blocked === 'undefined') return;
    let current, retry, pending, suspended = false, nextWake = 0;
    const visible = () => !blocked && !document.hidden && navigator.onLine;
    function age() {
        if (blocked) return;
        showActivity();
        if (active && $('#threadDrawer')?.open && currentWorkState(active)==='permission')
            document.dispatchEvent(new Event('sohub-permission-sample'));
        for (const node of document.querySelectorAll('#rows .sessionState')) updateLabel(node, node.point);
    }
    function stop() {
        clearTimeout(retry);
        clearTimeout(pending);
        pending = null;
        liveConnected = false;
        current?.abort();
        current = null;
    }
    function invalidate() {
        // A continuous stream must neither postpone the first read nor flood the shared budget.
        if (pending) return;
        pending = setTimeout(() => {
            pending = null;
            if (!visible()) return;
            nextWake = performance.now() + 1000;
            document.dispatchEvent(new Event('sohub-change'));
            refreshVisible();
        }, Math.max(150, nextWake - performance.now()));
    }
    async function subscribe() {
        if (!visible() || current || !rights.includes('messages.inbox')) return;
        const controller = current = new AbortController();
        const signal = controller.signal;
        let timer = setTimeout(() => controller.abort(), 8000);
        let delay = 15000;
        try {
            const response = await fetch('/app/live', {headers:{'X-SoHub-View':scope}, signal,
                credentials:'same-origin', cache:'no-store', redirect:'error'});
            if (response.status === 204) { delay = 0; return; }
            if (!response.ok) return;
            const grant = await response.json();
            const endpoint = new URL(grant.url, location.href);
            if (endpoint.origin !== location.origin || endpoint.pathname !== '/.well-known/mercure'
                || !grant.token || !grant.topic || !Number.isFinite(grant.expires)) return;
            endpoint.search = new URLSearchParams({match:grant.topic});
            const stream = await fetch(endpoint, {signal, redirect:'error', credentials:'same-origin',
                cache:'no-store', headers:{Authorization:'Bearer ' + grant.token, Accept:'text/event-stream'}});
            if (!stream.ok || !stream.headers.get('Content-Type')?.startsWith('text/event-stream')) return;
            clearTimeout(timer);
            timer = setTimeout(() => { delay = 400; controller.abort(); }, 54000);
            const reader = stream.body.getReader();
            if (current === controller && !signal.aborted) liveConnected = true;
            const decoder = new TextDecoder();
            let buffer = '';
            while (visible() && !signal.aborted) {
                const {done, value} = await reader.read();
                if (done || signal.aborted) break;
                buffer += decoder.decode(value, {stream:true});
                if (buffer.length > 65536) return;
                const frames = buffer.split(/\r?\n\r?\n/);
                buffer = frames.pop();
                for (const frame of frames) {
                    if (/^data: *\{"changed":true\}\r?$/m.test(frame)) invalidate();
                }
            }
        } catch {
            // Periodic reads remain authoritative, including behind a buffering proxy.
        } finally {
            clearTimeout(timer);
            controller.abort();
            if (current === controller) {
                liveConnected = false;
                current = null;
                if (delay && visible()) retry = setTimeout(subscribe, delay);
            }
        }
    }
    function suspend() {
        // Only suspension opens a new epoch: on resume, another listener may already have
        // started the first valid read, which must stay valid.
        ++readEpoch;
        suspended = true;
        mark();
    }
    function mark() {
        directorySnapshot = null;
        for (const chat of chats.values()) holdActivity(chat.point?.activity);
        for (const node of document.querySelectorAll('#rows .sessionState')) holdActivity(node.point?.activity);
    }
    function resume() {
        if (!visible()) suspend();
        else if (suspended) {
            suspended = false;
            mark();
        }
        age();
        if (visible()) {
            clearTimeout(retry);
            subscribe();
        }
        else stop();
    }
    setInterval(age, 1000);
    document.addEventListener('visibilitychange', resume, true);
    window.addEventListener('online', resume, true);
    window.addEventListener('offline', resume, true);
    // A frozen or cached page may never see a hidden event before it wakes up.
    window.addEventListener('pagehide', () => { suspend(); stop(); });
    document.addEventListener('freeze', () => { suspend(); stop(); });
    document.addEventListener('resume', () => {
        resume();
        // Android can thaw a visible page without visibilitychange or focus.
        if (visible()) refreshVisible();
    });
    window.addEventListener('pageshow', event => {
        resume();
        if (event.persisted) refreshVisible();
    });
    document.addEventListener('sohub-ended', stop);
    resume();
});
