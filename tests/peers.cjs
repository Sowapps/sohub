// @author Florent HAZARD <f.hazard@sowapps.com>
'use strict';
const assert = require('node:assert/strict');
const {spawn, execFileSync} = require('node:child_process');
const {randomUUID} = require('node:crypto');
const {mkdirSync, readFileSync} = require('node:fs');
const {createConnection} = require('node:net');
const e = process.env;
const uuid = /^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/;

function relay(contact, ledger=e.TEST_LEDGER) {
    if (typeof contact!=='string' || !uuid.test(contact)) throw new Error('Invalid peer contact');
    const request = args => new Promise((resolve,reject) => {
        const upstream = createConnection(ledger+'/'+contact+'.sock');
        let output = '';
        upstream.setEncoding('utf8').setTimeout(10000,()=>upstream.destroy(new Error('Peer relay timeout')));
        upstream.on('error',reject).on('data',chunk=>output+=chunk).on('end',()=>resolve(output));
        const peer = args.input ? 'send' : 'list';
        upstream.on('connect',()=>upstream.write(JSON.stringify({contact,peer,arguments:args})+'\n'));
    });
    return async (args={}) => {
        let raw = await request(args);
        // A live relay can defer admission. Retry a read once after its
        // stated delay. Never retry a write, an ambiguous result or a refusal.
        const delay = /^wait ([1-9]|[1-5][0-9]|60)\n$/.exec(raw);
        if (delay && !args.input) {
            console.log('Peer read deferred for',Number(delay[1]),'seconds');
            await new Promise(resolve=>setTimeout(resolve,Number(delay[1])*1000));
            raw = await request(args);
        }
        return raw==='stop\n' ? 'stop' : JSON.parse(raw);
    };
}

// The binding includes pane_current_command. The new-window receipt can
// precede exec. Poll only that local observation, never the registration.
async function waitForEditor(pane, observe) {
    if (!/^%[0-9]+$/.test(pane)) throw new Error('Invalid fixture pane');
    const until = performance.now()+2000;
    for (let attempt=0;attempt<20 && performance.now()<until;attempt++) {
        const [id,dead,command] = observe().split('|');
        if (id!==pane || dead!=='0') throw new Error('Fixture pane changed or exited');
        if (command==='sleep') return;
        await new Promise(resolve=>setTimeout(resolve,25));
    }
    throw new Error('Fixture editor did not become ready');
}

// Keep this vocabulary aligned with tests/peer.php. Child output is private.
function diagnostic(code) {
    return ({
        0:'clean exit', 2:'invalid invocation', 10:'bootstrap', 20:'pane binding', 30:'registration',
        31:'registration binding lost', 32:'registration throttled', 33:'registration unavailable',
        40:'reply setup', 50:'publisher socket', 60:'relay loop', 70:'session close',
    })[code] || 'unexpected exit';
}

async function handshake(child,name,token,children,timeout=15000) {
    const closed = new Promise(resolve=>child.once('close',code=>resolve(code)));
    // A failed launch can close stdin before the write. The exit status is
    // more informative than EPIPE and must still reach the test.
    child.stdin.on('error',()=>{});
    children.push(async ()=>{
        child.stdin.end();
        const stop = setTimeout(()=>child.kill('SIGKILL'),10000);
        try { return await closed; } finally { clearTimeout(stop); }
    });
    let timer;
    try {
        return await new Promise((resolve,reject)=>{
            const fail = reason => reject(new Error(name+' peer startup failed ('+reason+')'));
            timer = setTimeout(()=>fail('timeout'),timeout);
            child.once('error',()=>fail('launch'));
            child.stdout.once('error',()=>fail('contact pipe'));
            child.once('close',code=>fail(diagnostic(code)+', code '+code));
            let line = '';
            child.stdout.setEncoding('utf8').on('data',chunk=>{
                if (line===null) return;
                line+=chunk;
                if (line.length<37 && !line.includes('\n')) return;
                const id = line.slice(0,-1);
                if (line.length===37 && line.endsWith('\n') && uuid.test(id)) resolve(id);
                else fail('invalid contact frame');
                line = null;
            });
            child.stdin.write(token+'\n');
        });
    } finally { clearTimeout(timer); }
}

// A separate private pane and relay for each simulated editor. Neither session
// credential passes through this test driver. The host token goes only to stdin.
async function startPeer(name, token, children) {
    const ledger = e.TEST_LEDGER+'/'+name;
    mkdirSync(ledger, {mode:0o700});
    const mux = (...args)=>{
        try {
            return execFileSync('tmux',['-S',e.TEST_SOCKET,...args],{
                encoding:'utf8',timeout:1000,stdio:['ignore','pipe','ignore'],
            }).trim();
        } catch { throw new Error(name+' fixture pane unavailable'); }
    };
    const pane = mux('new-window','-d','-P','-F','#{pane_id}','-n',name,'sleep','180');
    await waitForEditor(pane,()=>mux('display-message','-p','-t',pane,'#{pane_id}|#{pane_dead}|#{pane_current_command}'));
    const env = Object.fromEntries(['PATH','PHPRC','PHP_INI_SCAN_DIR','LD_LIBRARY_PATH'].map(k=>[k,e[k]]));
    const child = spawn('php', ['-d','display_errors=0','-d','log_errors=0','-d','openssl.cafile='+e.TEST_CERT,'tests/peer.php',
        e.PORT,e.TEST_SOCKET,pane,ledger,name], {env, stdio:['pipe','pipe','ignore']});
    const id = await handshake(child,name,token,children);
    return {id,call:relay(id,ledger)};
}

async function exchange(phone, token) {
    const children = [];
    let failure;
    const counts = () => execFileSync('psql',['-XAtq','-v','ON_ERROR_STOP=1','-c',
        'SELECT (SELECT count(*) FROM message), (SELECT count(*) FROM delivery), '+
        '(SELECT count(*) FROM agent_dialogue_message)'],{encoding:'utf8'}).trim().split('|').map(Number);
    try {
        const first = await phone.evaluate(()=>active.point.id);
        const a = relay(first);
        const {id:second,call:b} = await startPeer('Beta',token,children);
        const {id:third,call:c} = await startPeer('Gamma',token,children);
        assert.equal(new Set([first,second,third]).size,3);
        const empty = {items:[],messages:[]};
        assert.deepEqual(await Promise.all([a(),b(),c()]), [empty,empty,empty]);
        const [messages, deliveries, privateRows] = counts();

        await phone.locator('#details').click();
        await phone.locator('#openPeers').click();
        await phone.locator('#peerChoice').selectOption(second);
        await phone.locator('#allowPeer').click();
        const pair = phone.locator('#peerList .peerShow');
        await pair.waitFor();
        assert.equal(await phone.locator('.peerRevoke').count(),1);
        await pair.click();
        await phone.locator('#peerThread').waitFor();
        const [left,right] = await Promise.all([a(),b()]);
        const id = left.items[0].id;
        assert.deepEqual(left, {items:[{id,peer_id:second,name:'Beta'}],messages:[]});
        assert.deepEqual(right, {items:[{id,peer_id:first,name:'Temporary agent'}],messages:[]});
        const read = {dialogue_id:id};
        const send = (text, parent) => ({request_id:randomUUID(),
            expires_at:new Date(Date.now()+120000).toISOString().slice(0,19)+'Z',
            input:{...read,text,in_reply_to:parent}});
        const question = send('Private question: is the fixture ready?');
        const receipt = await a(question);
        assert.deepEqual(await a(question),receipt);
        assert.deepEqual(await c(),empty);
        assert.equal(await c(read),'stop');
        assert.equal(await c(send('Intrusion',receipt.id)),'stop');

        // Reading never replies. Only a separate, explicit write can supply the answer.
        const notice = await b({notices:true});
        assert.equal(notice.items[0].notice_id, receipt.id);
        assert.equal(notice.items[0].peer_id, first);
        assert.deepEqual(notice.messages, []);
        const seen = (await b(read)).messages;
        assert.equal(seen.length,1);
        assert.equal(seen[0].id,receipt.id);
        assert.equal(seen[0].source_id,first);
        assert.equal(seen[0].text,question.input.text);
        assert.equal(seen[0].in_reply_to,undefined);
        assert.deepEqual((await b(read)).messages,seen);
        assert.deepEqual(counts(),[messages,deliveries,privateRows+1]);
        const answer = send('Private answer: fixture ready.',seen[0].id);
        const reply = await b(answer);
        const history = (await a(read)).messages;
        assert.equal(history.length,2);
        // Only the author sees when the recipient first requested this message.
        const {requested_at,...original} = history[0];
        assert.deepEqual([original],seen);
        assert.match(requested_at,/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/);
        assert(Date.parse(original.created_at)<=Date.parse(requested_at));
        assert(Date.parse(requested_at)<=Date.parse(history[1].created_at));
        assert(!('requested_at' in history[1]));
        assert.deepEqual((await a(read)).messages,history);
        assert.equal(history[1].id,reply.id);
        assert.equal(history[1].source_id,second);
        assert.equal(history[1].text,answer.input.text);
        assert.equal(history[1].in_reply_to,receipt.id);

        // Wait for the real terminal client, connected only to the loopback model.
        const signal = '[SoHub peer notice] Agent '+second+'. Information only.';
        const until = Date.now()+28000;
        while (!readFileSync(e.TEST_LOG,'utf8').includes(signal) && Date.now()<until)
            await new Promise(resolve=>setTimeout(resolve,200));
        const recorded = readFileSync(e.TEST_LOG,'utf8');
        assert(recorded.includes(signal), 'Waiting agent was not notified');
        assert(recorded.includes('dialogue_id='+id+' (message '+reply.id+').'));
        assert.deepEqual(counts(),[messages,deliveries,privateRows+2]);

        // Reopening the sheet requests the latest exchange immediately.
        await phone.locator('#leaveThread').click();
        await phone.locator('#leavePeers').click();
        await phone.locator('#closeDetails').click();
        await phone.locator('#details').click();
        await phone.locator('#openPeers').click();
        await pair.click();
        const bubbles = phone.locator('#peerThread .peerMessage p');
        await bubbles.nth(1).waitFor();
        assert.deepEqual(await bubbles.allTextContents(),[question.input.text,answer.input.text]);
        await phone.locator('#leaveThread').click();
        await phone.locator('.peerRevoke').click();
        await phone.locator('.itemMenu[open] button.danger').last().click();
        await phone.locator('.peerDialogue').waitFor({state:'detached'});
        assert.deepEqual(await Promise.all([a(),b(),c()]),[empty,empty,empty]);
        assert.equal(await b(read),'stop');
        assert.equal(await b(send('Too late',receipt.id)),'stop');
        assert.deepEqual(counts(),[messages,deliveries,privateRows+2]);
        const log = readFileSync(e.TEST_LOG,'utf8');
        for (const text of [question.input.text,answer.input.text]) {
            assert(!log.includes(text));
            assert.equal(await phone.locator('#history').getByText(text).count(),0);
        }
        await phone.locator('#leavePeers').click();
        await phone.locator('#closeDetails').click();
        console.log('Private MCP exchange, exact retry, linked reply, excluded third session, withdrawal and no echo passed');
    } catch (error) {
        failure = error;
        throw error;
    } finally {
        const codes = await Promise.all(children.map(close=>close()));
        if (codes.some(code=>code!==0)) {
            const cleanup = new Error('Peer relay close statuses: '+codes.map(code=>diagnostic(code)+' ('+code+')').join(', '));
            if (failure) throw new AggregateError([failure,cleanup],'Peer exchange and cleanup both failed');
            throw cleanup;
        }
    }
}

module.exports = {relay,exchange,waitForEditor,handshake};
