// @author Florent HAZARD <f.hazard@sowapps.com>
// Independent wire client. No shared protocol code or SDK.
import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';

const base = process.argv[2];
assert.match(base, /^http:\/\/127\.0\.0\.1:[0-9]+$/);
const key = process.env.SOHUB_FIXTURE_KEY!;
const fixture = { 'X-Fixture-Key': key };
const legacy = '2025-11-25';
const modern = '2026-07-28';
const info = { name: 'sohub-test', version: '1' };

async function rpc(method: string, params: Record<string, unknown>, version: string, session?: string, actor = 'phone') {
    const headers: Record<string, string> = {
        ...fixture, Authorization: 'Bearer test-mcp-' + actor, Accept: 'application/json, text/event-stream',
        'Content-Type': 'application/json',
    };
    if (method !== 'initialize') headers['MCP-Protocol-Version'] = version;
    if (session) headers['Mcp-Session-Id'] = session;
    if (version === modern) {
        headers['Mcp-Method'] = method;
        if (typeof params.name === 'string') headers['Mcp-Name'] = params.name;
        params = { ...params, _meta: {
            'io.modelcontextprotocol/protocolVersion': modern,
            'io.modelcontextprotocol/clientInfo': info,
            'io.modelcontextprotocol/clientCapabilities': {},
        }};
    }
    const id = method === 'notifications/initialized' ? undefined : randomUUID();
    const response = await fetch(base + '/mcp', {
        headers, method: 'POST', signal: AbortSignal.timeout(5000),
        body: JSON.stringify({ jsonrpc: '2.0', method, params, id }),
    });
    if (!id) {
        assert.equal(response.status, 202);
        assert.equal(await response.text(), '');
        return;
    }
    const wire = await response.text();
    assert.equal(response.status, 200, wire);
    const result = JSON.parse(wire);
    assert.equal(result.jsonrpc, '2.0');
    assert.equal(result.id, id);
    assert.ok(!result.error, wire);
    if (version === modern) assert.equal(result.result.resultType, 'complete');
    return { data: result.result, session: response.headers.get('Mcp-Session-Id') };
}

async function api(route: string, body?: object, actor = 'phone', expected = body ? 202 : 200) {
    const response = await fetch(base + '/api/v1/' + route, {
        method: body ? 'POST' : 'GET', signal: AbortSignal.timeout(5000),
        headers: { ...fixture, Authorization: 'Bearer test-api-' + actor, 'Content-Type': 'application/json' },
        body: body && JSON.stringify(body),
    });
    const text = await response.text();
    assert.equal(response.status, expected, text);
    return JSON.parse(text);
}

assert.equal((await fetch(base + '/mcp', {signal: AbortSignal.timeout(5000)})).status, 404);
const hello = await rpc('initialize', { protocolVersion: legacy, capabilities: {}, clientInfo: info }, legacy);
assert.equal(hello!.data.protocolVersion, legacy);
assert.ok(hello!.session);
await rpc('notifications/initialized', {}, legacy, hello!.session!);
const devices = await api('devices.list.v1');
const contacts = await api('contacts.list.v1');
assert.equal(contacts.result.items.length, 1);
const send = {
    request_id: randomUUID(), expires_at: new Date(Date.now() + 600000).toISOString().replace(/\.\d+Z$/, 'Z'),
    input: { target: { kind: 'contact_point', id: contacts.result.items[0].id },
        content: { type: 'text', version: 1, text: 'UTF-8 ✓ — phone to session' } },
};
const receipt = await api('messages.send.v1', send);
assert.equal(receipt.result.deliveries[0].state, 'recorded');
for (const version of [legacy, modern]) {
    const session = version === legacy ? hello!.session! : undefined;
    const tools = (await rpc('tools/list', {}, version, session))!.data.tools;
    assert.equal(tools.length, 7);
    for (const name of ['sohub_1_messages_reactions_v1', 'sohub_1_messages_react_v1']) {
        assert.ok(tools.some((tool: {name: string}) => tool.name === name));
    }
    for (const [name, args, expected] of [
        ['sohub_1_devices_list_v1', {}, devices],
        ['sohub_1_messages_send_v1', send, receipt],
    ] as const) {
        assert.ok(tools.some((tool: {name: string}) => tool.name === name));
        const result = (await rpc('tools/call', {name, arguments: args}, version, session))!.data;
        assert.equal(result.isError, false);
        assert.deepEqual(result.structuredContent, expected);
        assert.deepEqual(JSON.parse(result.content[0].text), expected);
    }
}

// Simulate the host and agent at the wire boundary. No terminal is attached.
const pending = (await api('deliveries.poll.v1', undefined, 'host')).result.items;
assert.equal(pending.length, 1);
assert.equal(pending[0].content, undefined);
assert.equal(pending[0].id, receipt.result.deliveries[0].id);
const attempt = {
    request_id: randomUUID(), expected_revision: pending[0].revision,
    expires_at: new Date(Date.now() + 60000).toISOString().replace(/\.\d+Z$/, 'Z'),
    input: { delivery_id: pending[0].id, instance: pending[0].instance },
};
const envelope = (await api('deliveries.dispatch.v1', attempt, 'host')).result;
assert.equal(envelope.message_id, receipt.result.id);
assert.deepEqual(envelope.content, send.input.content);
assert.equal(envelope.channel, 'phone');
const replay = (await api('deliveries.dispatch.v1', attempt, 'host', 200)).result;
assert.equal(replay.content, undefined);
assert.equal(replay.attempt_id, envelope.attempt_id);
await api('deliveries.ack.v1', {
    request_id: randomUUID(), expected_revision: envelope.revision, expires_at: attempt.expires_at,
    input: { delivery_id: pending[0].id, attempt_id: envelope.attempt_id, evidence: 'transmitted' },
}, 'host', 200);
const reply = (await rpc('tools/call', {
    name: 'sohub_1_messages_send_v1',
    arguments: {
        request_id: randomUUID(), expires_at: send.expires_at,
        input: { in_reply_to: envelope.message_id, content: { type: 'text', version: 1, text: 'Ready.' } },
    },
}, modern, undefined, 'agent'))!.data.structuredContent.result;
assert.equal(reply.conversation_id, receipt.result.conversation_id);
assert.equal(reply.in_reply_to, receipt.result.id);
const conversation = (await api('messages.list.v1?conversation_id=' + reply.conversation_id)).result.items;
assert.equal(conversation[0].id, reply.id);
assert.equal(conversation[0].content, undefined);
assert.equal(conversation[1].deliveries[0].state, 'received');
// The phone driver is a separate simulated transport, never a browser credential.
const inbound = (await api('deliveries.poll.v1', undefined, 'mobile-link')).result.items;
assert.equal(inbound.length, 1);
assert.equal(inbound[0].id, reply.deliveries[0].id);
assert.equal((await api('deliveries.poll.v1', undefined, 'host')).result.items.length, 0);
const response = (await api('deliveries.dispatch.v1', {
    request_id: randomUUID(), expected_revision: inbound[0].revision,
    expires_at: attempt.expires_at, input: { delivery_id: inbound[0].id, instance: inbound[0].instance },
}, 'mobile-link')).result;
assert.equal(response.message_id, reply.id);
assert.equal(response.channel, 'mcp');
await api('deliveries.ack.v1', {
    request_id: randomUUID(), expected_revision: response.revision, expires_at: attempt.expires_at,
    input: { delivery_id: response.id, attempt_id: response.attempt_id, evidence: 'transmitted' },
}, 'mobile-link', 200);
const browser = { ...fixture, Authorization: 'Bearer test-web-phone' };
const shell = await fetch(base + '/app/', { headers: browser, signal: AbortSignal.timeout(5000) });
assert.equal(shell.status, 200);
const view = (await shell.text()).match(/data-scope="([a-f0-9-]+)"/);
assert.ok(view);
const history = await fetch(base + '/app/v1/messages.list.v1?contact_point_id=' + contacts.result.items[0].id, {
    headers: { ...browser, 'X-SoHub-View': view[1] }, signal: AbortSignal.timeout(5000),
});
assert.equal(history.status, 200);
const visible = (await history.json()).result.items;
assert.equal(visible.length, 2);
assert.equal(visible[0].direction, 'incoming');
assert.equal(visible[0].content.text, 'Ready.');
assert.equal(visible[0].deliveries[0].state, 'transmitted');
assert.equal(visible[0].in_reply_to, visible[1].id);
const recent = async (stamps: string[], viewId = view[1]) =>
    fetch(history.url+'&limit=5', {headers:{...browser,'X-SoHub-View':viewId,'X-SoHub-Recent':['v1',...stamps].join(',')}});
const firstWindow = await (await recent([])).json();
assert.deepEqual(firstWindow.result.items,visible);
assert.equal(firstWindow.recent.length,2);
const unchanged = await (await recent(firstWindow.recent)).json();
assert.deepEqual(unchanged.result.items,[]);
assert.deepEqual(unchanged.recent,firstWindow.recent);
assert.deepEqual((await (await recent([firstWindow.recent[1]])).json()).result.items,[visible[0]]);
assert.equal((await recent(firstWindow.recent,randomUUID())).status,403);
assert.deepEqual((await (await recent(['invalid'])).json()).result.items,visible);
console.log('HTTP passed for JSON, both MCP revisions, two simulated drivers and web reply.');
