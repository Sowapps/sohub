<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Sowapps\SoHub\Protocol\Contract;
use Sowapps\SoHub\Protocol\Json;
use Sowapps\SoHub\Protocol\Operation;
use UnexpectedValueException;

// The session credential can only reply to an existing delivery through MCP.
final readonly class SessionReply
{
    private const VERSION = '2026-07-28';
    private HttpsEndpoint $endpoint;

    public function __construct(string $origin, #[\SensitiveParameter] string $credential, bool $forge = false)
    {
        $this->endpoint = new HttpsEndpoint($origin, $credential, $forge);
    }

    public function __invoke(array $intent): void
    {
        $op = Operation::Send;
        Contract::input($op, Json::object(json_encode($intent, JSON_THROW_ON_ERROR)));
        if (!isset($intent['input']['in_reply_to']) || isset($intent['input']['target'])) {
            throw new UnexpectedValueException('Only a reply is allowed.');
        }
        $body = json_encode(['jsonrpc' => '2.0', 'id' => $intent['request_id'], 'method' => 'tools/call',
            'params' => ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => self::VERSION,
                'io.modelcontextprotocol/clientCapabilities' => (object) [],
            ], 'name' => $op->tool(), 'arguments' => $intent]], JSON_THROW_ON_ERROR);
        $response = Json::object($this->endpoint->request('/mcp', $body, [
            'Accept: application/json, text/event-stream', 'Mcp-Protocol-Version: '.self::VERSION,
            'Mcp-Method: tools/call', 'Mcp-Name: '.$op->tool(),
        ]));
        $receipt = $response->result->structuredContent ?? null;
        if (($response->jsonrpc ?? null) !== '2.0' || ($response->id ?? null) !== $intent['request_id']
            || isset($response->error) || ($response->result->isError ?? false)
            || ($receipt->request_id ?? null) !== $intent['request_id']
            || ($receipt->result->in_reply_to ?? null) !== $intent['input']['in_reply_to']) {
            throw new UnexpectedValueException('Unconfirmed reply.');
        }
        Contract::received($op, $receipt);
    }
}
