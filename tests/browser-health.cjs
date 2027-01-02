// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const {EventEmitter} = require('node:events');
const health = require('./access/browser-health.cjs');
const records = [];
const saved = console.error;
console.error = (_, name, counts) => records.push({name,counts});
try {
    const page = new EventEmitter();
    const first = Object.assign(new EventEmitter(), {pages:()=>[]});
    const second = Object.assign(new EventEmitter(), {pages:()=>[page]});
    const reportFirst = health(first);
    const reportSecond = health(second);
    const failure = new Error('test');
    reportFirst('unused', failure);
    first.emit('page', new EventEmitter());
    page.emit('domcontentloaded');
    page.emit('load');
    page.emit('pageerror');
    second.emit('request');
    reportSecond('current', failure);
    reportFirst('prior', failure);
    assert.deepEqual(records.map(row=>row.name), ['current']);
    const {pages,dom,loads,errors,pending} = records[0].counts;
    assert.deepEqual([pages,dom,loads,errors,pending], [1,1,1,1,1]);
    reportFirst('standalone', new Error('independent'));
    assert.equal(records[1].counts.pages,1);
} finally {
    console.error = saved;
}

async function opening() {
    const open = require('./access/browser-open.cjs');
    const {navigationMs} = require('./access/browser-policy.json');
    let ready = 0;
    const target = {waitFor:async options=>{
        assert.equal(options.state,'visible');
        assert(options.timeout>0 && options.timeout<=navigationMs);
        ready++;
    }};
    const fixture = code=>({goto:async (_,options)=>{
        assert.equal(options.timeout,navigationMs);
        assert.equal(options.waitUntil,'domcontentloaded');
        return {status:()=>code};
    }});
    await open(fixture(200),'/',target);
    await assert.rejects(open(fixture(502),'/',target),/502/);
    await assert.rejects(open(fixture(200),'/',{waitFor(){throw Error('No control');}}),/No control/);
    assert.equal(ready,1);
}
opening().catch(error=>{console.error(error);process.exitCode=1;});
