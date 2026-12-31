<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Sowapps\SoHub\Protocol\Contract;
use Sowapps\SoHub\Protocol\Document;
use Sowapps\SoHub\Protocol\Json;
use Sowapps\SoHub\Protocol\Operation;
use UnexpectedValueException;

// Keep the session credential inside the adapter. Never accept a caller-selected device.
final readonly class SessionReply implements SessionPublisher, FormFileReader, DocumentReader, TaskPublisher, ReactionPublisher, SavedCaptureReader, TreePublisher
{
    private const VERSION = '2026-07-28';
    private HttpsEndpoint $endpoint;
    private ?HttpsEndpoint $files;

    public function __construct(string $origin, #[\SensitiveParameter] string $credential, bool $forge = false,
        private ?string $recipient = null, ?string $apiOrigin = null)
    {
        $this->endpoint = new HttpsEndpoint($origin, $credential, $forge);
        $this->files = $apiOrigin ? new HttpsEndpoint($apiOrigin, $credential, $forge) : null;
    }

    public function savedCapture(string $request, ?string $image): array
    {
        Contract::declaration(['type'=>'string','format'=>'uuid'], $request);
        if ($image !== null) Contract::declaration(['type'=>'string','format'=>'uuid'], $image);
        if (!$this->files) throw new UnexpectedValueException('Capture service unavailable.');
        $path = '/api/v1/saved-captures/'.$request;
        $data = $image === null ? '{}' : json_encode(['image_id'=>$image], JSON_THROW_ON_ERROR);
        $answer = Json::object($this->files->request($path, $data, ['Accept: application/json']));
        if ($answer->status === 'pending') return ['status'=>'pending'];
        if ($answer->status !== 'ready') throw new UnexpectedValueException('Capture refused.');
        if ($image === null) return ['status'=>'ready','items'=>$answer->items];
        $png = $this->files->request($path, null, ['Accept: application/octet-stream'], binary: true);
        if (strlen($png)>1048576 || !str_starts_with($png,"\x89PNG\r\n\x1a\n")) {
            throw new UnexpectedValueException('Invalid capture.');
        }
        return ['status'=>'ready','data'=>base64_encode($png)];
    }

    public function formFile(string $id): array
    {
        return $this->download($id, null);
    }

    public function document(string $id, string $message): array
    {
        Contract::declaration(['type'=>'string','format'=>'uuid'], $message);
        return $this->download($id, $message);
    }

    private function download(string $id, ?string $message): array
    {
        Contract::declaration(['type'=>'string','format'=>'uuid'], $id);
        if (!$this->files) throw new UnexpectedValueException('File service unavailable.');
        $bytes = '';
        $original = null;
        // Resume one short body. No unverified prefix crosses the reader boundary.
        for ($read = 0; $read < 2; $read++) {
            $offset = strlen($bytes);
            $request = ['Accept: application/octet-stream'];
            if ($message !== null) $request[] = 'X-SoHub-Answer: '.$message;
            if ($original) {
                $request[] = 'X-SoHub-Offset: '.$offset;
                $request[] = 'X-SoHub-Digest: '.$original['digest'];
            }
            $chunk = $this->files->request('/api/v1/form-files/'.$id, null, $request,
                binary: true, responseHeaders: $headers);
            $meta = self::attachment($headers, strlen($chunk), $offset, $message);
            $original ??= $meta;
            if ($meta !== $original) break;
            $bytes .= $chunk;
            if (strlen($bytes) === $meta['size']) {
                if (!hash_equals(hash('sha256', $bytes), $meta['digest'])) break;
                unset($meta['size']);
                return $meta + ['bytes'=>$bytes];
            }
        }
        throw new UnexpectedValueException('Incomplete attachment.');
    }

    /** Validate response metadata before a single byte is exposed to the local reader. */
    private static function attachment(array $headers, int $length, int $offset, ?string $message = null): array
    {
        $read = static function (string $key) use ($headers): string {
            $found = preg_grep('/^'.$key.':/i', $headers);
            if (count($found) !== 1) throw new UnexpectedValueException('Missing or repeated attachment header.');
            return trim(substr(reset($found), strlen($key)+1));
        };
        $encoded = $read('X-SoHub-Name');
        $name = rawurldecode($encoded);
        $media = $read('X-SoHub-Media');
        $digest = $read('X-SoHub-Digest');
        $size = $length;
        if ($offset || preg_grep('/^X-SoHub-(Size|Offset):/i', $headers)) {
            $total = $read('X-SoHub-Size');
            if (!preg_match('/^[1-9][0-9]{0,6}$/D', $total) || $read('X-SoHub-Offset') !== (string)$offset) {
                throw new UnexpectedValueException('Invalid attachment position.');
            }
            $size = (int)$total;
        }
        if ($message !== null) {
            Document::metadata($name, $size);
            if ($read('X-SoHub-Answer') !== $message || $media !== 'application/octet-stream') {
                throw new UnexpectedValueException('Invalid document binding.');
            }
        } elseif (!in_array($media, ['image/jpeg','image/png','image/webp','text/plain','application/pdf'], true)
            || strlen($name) > 1024 || !preg_match('/\S/u', $name)
            || preg_match('~[\p{C}\p{Zl}\p{Zp}/\\\\]~u', $name) || in_array($name, ['.','..'], true)) {
            throw new UnexpectedValueException('Invalid form attachment.');
        }
        if (!preg_match('~^HTTP/1\.[01] 200(?: |$)~D', $headers[0] ?? '')
            || strtolower($read('Content-Type')) !== 'application/octet-stream'
            || rawurlencode($name) !== $encoded
            || !$length || $size > 8388608 || $offset + $length > $size || !preg_match('/^[a-f0-9]{64}$/D', $digest)
            || (preg_grep('/^Content-Length:/i', $headers) && $read('Content-Length') !== (string)($size - $offset))) {
            throw new UnexpectedValueException('Invalid attachment.');
        }
        return compact('name', 'media', 'digest', 'size');
    }

    public function __invoke(array $intent): void
    {
        if (!isset($intent['input']['in_reply_to']) || isset($intent['input']['target'])) {
            throw new UnexpectedValueException('Only a reply is allowed.');
        }
        $this->send($intent);
    }

    public function publishTree(string $id, string $expires, string $text, \stdClass $tree, ?string $reply): string
    {
        return $this->publish($id, $expires, $text, reply:$reply, tree:$tree);
    }

    public function publish(string $id, string $expires, string $text, ?array $form=null, ?string $reply=null,
        ?bool $caption=null, array $images=[], ?\stdClass $actions=null, ?\stdClass $operation=null,
        ?\stdClass $tree=null): string
    {
        if (!$this->recipient) {
            throw new UnexpectedValueException('No receiving device.');
        }
        $content = ['type'=>'text', 'version'=>1, 'text'=>$text];
        if ($form !== null) $content['form'] = $form;
        if ($actions !== null) $content['actions'] = $actions;
        if ($operation !== null) $content['operation'] = $operation;
        if ($tree !== null) $content['tree'] = $tree;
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
        $params = (array) $args;
        if (!$write && isset($args->dialogue_id)) $params['receipts'] = true;
        return $this->call($write ? Operation::PeerSend : Operation::Peers, $params);
    }

    public function reactions(\stdClass $args, bool $write): \stdClass
    {
        $result = $this->call($write ? Operation::React : Operation::Reactions, (array) $args);
        $input = $write ? $args->input : $args;
        if ($result->id !== $input->message_id) throw new UnexpectedValueException('Unexpected message.');
        if ($write) {
            $mine = array_values(array_filter($result->reactions, static fn($item) => $item->mine));
            if (count($mine) !== 1) throw new UnexpectedValueException('Missing reaction.');
            if (isset($result->superseded)) {
                if ($mine[0]->revision <= $args->expected_revision+1) {
                    throw new UnexpectedValueException('Expected a later reaction.');
                }
            } elseif ($mine[0]->revision !== $args->expected_revision+1
                || $mine[0]->emojis !== $input->emojis || ($mine[0]->comment ?? null) !== ($input->comment ?? null)) {
                throw new UnexpectedValueException('Unconfirmed reaction.');
            }
        }
        return $result;
    }

    public function task(string $kind, \stdClass $args): \stdClass
    {
        return $this->call(match ($kind) {
            'declare' => Operation::Declare, 'tasks' => Operation::Tasks, 'task-update' => Operation::UpdateTask,
            default => throw new UnexpectedValueException('Unsupported task operation.'),
        }, (array) $args);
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
