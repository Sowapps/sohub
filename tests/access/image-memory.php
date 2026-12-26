<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\ImageStorage;
use Sowapps\SoHub\Http\Images;
use Sowapps\SoHub\Infrastructure\{ImageStore, Services};
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;

// No image directory or internal web server location. The same ticket checks must apply.
$memory = new class implements ImageStorage {
    public array $objects = [];
    public int $reads = 0;
    public bool $allowDelete = true;

    public function enabled(): bool
    {
        return true;
    }

    public function write(string $id, int $offset, string $chunk, bool $create): void
    {
        if ($create === isset($this->objects[$id])) {
            throw new LogicException('Unexpected create or resume.');
        }
        $this->objects[$id] = substr($this->objects[$id] ?? '', 0, $offset).$chunk;
    }

    public function read(string $id): string
    {
        ++$this->reads;
        return $this->objects[$id];
    }

    public function delete(string $id): bool
    {
        if (!$this->allowDelete) {
            return false;
        }
        unset($this->objects[$id]);
        return true;
    }
};
$registry = Services::registry($db, $f, $memory);
$expires = gmdate('Y-m-d\TH:i:s\Z', time() + 300);
$session = $registry->call($host['id'], Operation::Register, (object) [
    'request_id' => $f->id('memory.register'), 'expires_at' => $expires,
    'input' => (object) (['images' => true, 'instance' => $f->id('memory.run')] + $registration),
])->result;
$headers['HTTP_X_SOHUB_TARGET'] = $session['contact_point_id'];
$webImages = new Images($store, $f, 'web', $memory);
$id = $f->id('in-memory');
$url = $origin.'/app/images/'.$id;
$upload = static fn (array $changes) => $webImages->handle(Request::create($url, 'POST',
    server: $changes + $headers, content: $photo));
$f->check($upload(['HTTP_ORIGIN' => 'https://other.example'])->getStatusCode() === 403
    && !$memory->objects && !$memory->reads, 'Denied upload never reaches storage');
$f->check($upload(['HTTP_X_SOHUB_DIGEST' => str_repeat('0', 64)])->getStatusCode() === 400
    && !$memory->objects, 'Rejected bytes removed from alternate storage');
$f->check($upload([])->getStatusCode() === 200 && array_values($memory->objects) === [$photo],
    'Alternate storage received the image');
$intent['content']['images'] = [$id];
$intent['target']['id'] = $session['contact_point_id'];
$bound = $registry->call($f->id('phone'), Operation::Send, (object) [
    'request_id' => $f->id('memory.send'), 'expires_at' => $expires,
    'input' => json_decode(json_encode($intent)),
], true)->result;
$memory->reads = 0;
$token = json_decode($webImages->handle(Request::create($url, server: $phone))->getContent())->ticket;
$download = static fn (array $server, string $ticket) =>
    $webImages->handle(Request::create($url.'?ticket='.$ticket, server: $server));
$other = ['HTTP_X_SOHUB_VIEW' => $f->id('other'), 'HTTP_AUTHORIZATION' => 'Bearer test-web-other'];
$f->check($download($other, $token)->getStatusCode() === 404
    && $download($phone, $token.'0')->getStatusCode() === 403 && !$memory->reads,
    'Issuing a ticket and refusing invalid access never read the bytes');
$response = $download($phone, $token);
$f->check($response->getStatusCode() === 200 && $response->getContent() === $photo
    && !$response->headers->has('X-Accel-Redirect') && $memory->reads === 1,
    'Valid ticket returns bytes from alternate storage');
$f->sql("UPDATE message SET content = content - 'images' WHERE id = ?", [$bound['id']]);
$cleanup = new ImageStore($store, $memory);
$memory->allowDelete = false;
$cleanup->purge();
$f->check($memory->objects && $download($phone, $token)->getStatusCode() === 404 && $memory->reads === 1,
    'A failed purge cannot restore access');
$memory->allowDelete = true;
$cleanup->purge();
$f->check(!$memory->objects && !$f->sql('SELECT 1 FROM message_image WHERE id = ?', [$id])->fetchColumn(),
    'Retry removes both object and metadata');
