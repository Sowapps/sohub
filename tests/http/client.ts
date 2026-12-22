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

async function rpc(method: string, params: Record<string, unknown>, version: string, session?: string) {
    const headers: Record<string, string> = {
        ...fixture, Authorization: 'Bearer test-mcp-phone', Accept: 'application/json, text/event-stream',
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

async function api(route: string, body?: object) {
    const response = await fetch(base + '/api/v1/' + route, {
        method: body ? 'POST' : 'GET', signal: AbortSignal.timeout(5000),
        headers: { ...fixture, Authorization: 'Bearer test-api-phone', 'Content-Type': 'application/json' },
        body: body && JSON.stringify(body),
    });
    const text = await response.text();
    assert.equal(response.status, body ? 202 : 200, text);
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
    assert.equal(tools.length, 4);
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
console.log('HTTP test passed for JSON and both MCP revisions');
