// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Uses the settings dialog and its text-only controls from manage.js.
function deviceGuides(device) {
    const root = node('div', '', 'deviceGuides');
    const destination = node('strong');
    const help = node('p', '', 'meta');
    const status = node('div');
    status.setAttribute('role','status');
    const body = node('div');
    root.append(destination, help, status, body);
    panel(t.deviceGuides, [root]);
    const endpoint = '/app/guides?device_id=' + encodeURIComponent(device.id);
    const language = document.documentElement.lang === 'fr' ? 'fr' : 'en';
    const versioned = (label, version) => label.replace('%d', version);
    let sending = false;

    function summaryText(item) {
        const labels = [];
        if (item.active_version) labels.push(versioned(t.guidesActive, item.active_version));
        if (item.active_version !== item.version) {
            const decision = item.decision_version === item.version && item.decision;
            const label = {recommend:t.guidesRecommended, decline:t.guidesDeclined, withdraw:t.guidesWithdrawn}[decision];
            labels.push(versioned(label || t.guidesAvailable, item.version));
        }
        return labels.join(' · ');
    }

    function moduleRow(item) {
        const row = node('details');
        const summary = node('summary', t['guides_'+item.module]);
        summary.append(node('small', summaryText(item)));
        row.append(summary);
        if (item.active_text) row.append(node('article', 'v'+item.active_version+' · '+item.active_text[language]));
        row.append(node('article', 'v'+item.version+' · '+item.text[language]));
        const actions = node('div', '', 'actions');
        for (const decision of item.actions) {
            const label = versioned(t['guides_'+decision], decision==='withdraw' ? item.active_version : item.version);
            const control = button(label, () => refresh(item, decision));
            if (decision === 'adopt') control.className = 'primary';
            actions.append(control);
        }
        row.append(actions);
        return row;
    }

    function confirmed(items, previous, decision) {
        const current = items.find(row => row.module === previous.module);
        const active = decision === 'withdraw' ? null : decision === 'adopt' ? previous.version : previous.active_version;
        return current?.revision === previous.revision+1 && current.decision === decision
            && current.decision_version === previous.version && current.active_version === active;
    }

    async function refresh(item, decision) {
        if (sending) return;
        sending = true;
        for (const control of body.querySelectorAll('button')) control.disabled = true;
        status.textContent = decision ? t.receptionSaving : t.settingsLoading;
        let problem = decision ? t.guidesUnknown : t.guidesUnavailable;
        try {
            const response = await fetch(endpoint, {
                method:decision ? 'POST' : 'GET', cache:'no-store', redirect:'error', signal:AbortSignal.timeout(6000),
                headers:{'X-SoHub-View':scope, 'Content-Type':'application/json'},
                body:decision ? JSON.stringify({module:item.module, decision, version:item.version, expected_revision:item.revision}) : undefined
            });
            if (!root.isConnected) return;
            if (response.status === 401) return disconnect();
            if (response.status === 409) problem = t.guidesChanged;
            if ([403,404].includes(response.status)) problem = t.guidesUnavailable;
            if (!response.ok) throw new Error();
            const view = await response.json();
            if (!root.isConnected) return;
            if (view.device_id !== device.id || typeof view.current !== 'boolean'
                || (decision && !confirmed(view.items, item, decision))) throw new Error();
            destination.textContent = device.name+' · #'+device.id.slice(-8)+(view.current ? ' · '+t.thisDevice : '');
            help.textContent = view.current ? t.guidesCurrent : t.guidesOther;
            body.replaceChildren();
            status.textContent = decision ? t['guides_'+item.module]+' · '+t.saved : '';
            for (const entry of view.items) {
                const row = moduleRow(entry);
                body.append(row);
                if (entry.module === item?.module) {
                    row.open = true;
                    row.querySelector('summary').focus();
                }
            }
        } catch {
            if (!root.isConnected) return;
            status.textContent = problem;
            const check = button(t.guidesCheck, () => refresh(item));
            body.replaceChildren(check);
            check.focus();
        } finally {
            sending = false;
        }
    }

    destination.textContent = device.name+' · #'+device.id.slice(-8);
    void refresh();
}
