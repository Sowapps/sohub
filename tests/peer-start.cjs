// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const {EventEmitter} = require('node:events');
const {PassThrough} = require('node:stream');
const {handshake,waitForEditor} = require('./peers.cjs');

// No real pane, credential, service or client. A fake pipe can split a
// contact frame, end before readiness or deliver unrelated private data.
async function fixture(emit, failure) {
    const child = Object.assign(new EventEmitter(),{stdin:new PassThrough(),stdout:new PassThrough()});
    const children = [];
    const ready = handshake(child,'Beta','synthetic-private-input',children,50);
    const id = '12345678-1234-4123-a123-123456789abc';
    emit(child,id);
    if (failure) {
        await assert.rejects(ready,error=>{
            assert.match(error.message,failure);
            assert.doesNotMatch(error.message,/synthetic-private|12345678/);
            return true;
        });
    } else assert.equal(await ready,id);
    assert.equal(children.length,1);
    assert.equal(child.stdin.read().toString(),'synthetic-private-input\n','Registration is never replayed');
    const closed = children[0]();
    assert(child.stdin.writableEnded);
    child.emit('close',0);
    return closed;
}

(async()=>{
    let attempts = 0;
    await waitForEditor('%3',()=>++attempts===1 ? '%3|0|sh' : '%3|0|sleep');
    assert.equal(attempts,2);
    await assert.rejects(waitForEditor('%3',()=>'%4|0|sleep'),/changed or exited/);
    await assert.rejects(waitForEditor('%3',()=>'%3|1|sleep'),/changed or exited/);
    attempts = 0;
    await assert.rejects(waitForEditor('%3',()=>{attempts++;return '%3|0|sh';}),/did not become ready/);
    assert(attempts>0 && attempts<=20);
    assert.equal(await fixture((child,id)=>{
        child.stdout.write(id.slice(0,12));
        child.stdout.write(id.slice(12)+'\n');
    }),0);
    assert.equal(await fixture(child=>child.emit('close',255),/Beta.*unexpected exit, code 255/),255);
    await fixture(child=>child.emit('close',31),/registration binding lost/);
    await fixture(child=>child.emit('close',32),/registration throttled/);
    await fixture(child=>child.emit('close',50),/publisher socket/);
    await fixture(child=>child.stdout.write('synthetic-private-value\n'),/invalid contact frame/);
    await fixture(child=>child.stdout.write('-'.repeat(36)+'\n'),/invalid contact frame/);
    await fixture((child,id)=>child.stdout.write(id),/timeout/);
    await fixture(child=>child.emit('error',new Error('synthetic-private-value')),/launch/);
    console.log('Peer readiness, bounded failure, redaction and single registration passed.');
})();
