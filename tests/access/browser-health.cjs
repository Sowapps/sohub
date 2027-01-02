// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';

// Log timings only. Script errors, incomplete navigation and an assertion
// after a finished load are different observations, never grounds for retry.
module.exports = context => {
    const started = Date.now();
    const counts = {pages:0, dom:0, loads:0, errors:0, pending:0, failed:0, slowestMs:0};
    context.on('page', page => {
        counts.pages++;
        page.on('domcontentloaded', () => counts.dom++);
        page.on('load', () => counts.loads++);
        page.on('pageerror', () => counts.errors++);
    });
    context.on('request', () => counts.pending++);
    context.on('requestfailed', () => { counts.pending--; counts.failed++; });
    context.on('requestfinished', request => {
        counts.pending--;
        counts.slowestMs = Math.max(counts.slowestMs, Math.round(request.timing().responseEnd));
    });
    return name => console.error('Browser observation', name, {...counts, elapsedMs:Date.now()-started});
};
