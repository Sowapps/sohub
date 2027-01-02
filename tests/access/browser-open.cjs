// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const {navigationMs} = require('./browser-policy.json');

// An authenticated cold entry includes scripts and the first usable control.
// Bound the two together, without relaxing any later interaction or API timeout.
module.exports = async function openScreen(page, url, target) {
    const start = performance.now();
    const response = await page.goto(url, {waitUntil:'domcontentloaded',timeout:navigationMs});
    if (response && response.status() >= 400) {
        throw new Error('Screen navigation refused with HTTP '+response.status());
    }
    const dom = Math.ceil(performance.now()-start);
    if (dom >= navigationMs) throw new Error('No time left for the initial control');
    try {
        await target.waitFor({state:'visible', timeout:navigationMs-dom});
    } finally {
        console.log('Initial screen timing', {domMs:dom, totalMs:Math.ceil(performance.now()-start)});
    }
};
