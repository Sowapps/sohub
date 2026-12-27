<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Sowapps\SoHub\Protocol\Contract;
use Sowapps\SoHub\Protocol\Json;
use Sowapps\SoHub\Protocol\Operation;
use UnexpectedValueException;

// Keep the session credential inside the adapter. Never accept a caller-selected device.
final readonly class SessionReply implements SessionPublisher
{
    private const VERSION = '2026-07-28';
    private HttpsEndpoint $endpoint;

    public function __construct(string $origin, #[\SensitiveParameter] string $credential, bool $forge = false,
        private ?string $recipient = null)
    {
        $this->endpoint = new HttpsEndpoint($origin, $credential, $forge);
    }

    public function __invoke(array $intent): void
    {
        if (!isset($intent['input']['in_reply_to']) || isset($intent['input']['target'])) {
            throw new UnexpectedValueException('Only a reply is allowed.');
        }
        $this->send($intent);
    }

    public function publish(string $id, string $expires, string $text, ?array $form=null, ?string $reply=null,
        ?bool $caption=null, array $images=[], ?\stdClass $actions=null): string
    {
        if (!$this->recipient) {
            throw new UnexpectedValueException('No receiving device.');
        }
        $content = ['type'=>'text', 'version'=>1, 'text'=>$text];
        if ($form !== null) $content['form'] = $form;
        if ($actions !== null) $content['actions'] = $actions;
        if ($caption !== null) {
            $content['caption'] = $caption;
            $content['parts'] = $images ? ['images','interaction'] : ['interaction'];
            if ($images) $content['images'] = $images;
        }
        return $this->send(['request_id' => $id, 'expires_at' => $expires,
            // The hub decides where a reply goes. For a message of this session, the right to write first is checked again.
            'input' => ($reply ? ['in_reply_to' => $reply] : ['target' => ['kind' => 'contact_point', 'id' => $this->recipient]])
                + ['content' => $content]]);
    }

    private function send(array $intent): string
    {
        return $this->call(Operation::Send, $intent)->id;
    }

    public function resolve(\stdClass $args): \stdClass
    {
        $result = $this->call(Operation::Resolve, (array) $args);
        if ($result->id !== $args->input->message_id || $result->resolution !== $args->input->resolution) {
            throw new UnexpectedValueException('Unconfirmed closure.');
        }
        return $result;
    }

    public function peers(\stdClass $args, bool $write): \stdClass
    {
        return $this->call($write ? Operation::PeerSend : Operation::Peers, (array) $args);
    }

    private function call(Operation $op, array $intent): \stdClass
    {
        $rpc = $intent['request_id'] ?? 'list';
        Contract::input($op, Json::object(json_encode((object) $intent, JSON_THROW_ON_ERROR)));
        $body = json_encode(['jsonrpc' => '2.0', 'id' => $rpc, 'method' => 'tools/call',
            'params' => ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => self::VERSION,
                'io.modelcontextprotocol/clientCapabilities' => (object) [],
            ], 'name' => $op->tool(), 'arguments' => (object) $intent]], JSON_THROW_ON_ERROR);
        $response = Json::object($this->endpoint->request('/mcp', $body, [
            'Accept: application/json, text/event-stream', 'Mcp-Protocol-Version: '.self::VERSION,
            'Mcp-Method: tools/call', 'Mcp-Name: '.$op->tool(),
        ]));
        $receipt = $response->result->structuredContent ?? null;
        if (($response->jsonrpc ?? null) !== '2.0' || ($response->id ?? null) !== $rpc
            || isset($response->error) || ($response->result->isError ?? false)
            || ($receipt->request_id ?? null) !== ($intent['request_id'] ?? null)
            || ($op === Operation::Send && ($receipt->result->in_reply_to ?? null) !== ($intent['input']['in_reply_to'] ?? null))) {
            throw new UnexpectedValueException('Unconfirmed reply.');
        }
        Contract::received($op, $receipt);
        return $receipt->result;
    }
}
