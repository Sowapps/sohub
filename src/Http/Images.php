<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http;

use Sowapps\SoHub\Application\ImageStorage;
use Sowapps\SoHub\Infrastructure\{CurrentAccess, Database, ImageStore};
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};
use Symfony\Component\Uid\Uuid;

final readonly class Images
{
    private const array HEADERS = ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(private Database $db, private IdentityProvider $identity, private string $channel,
        private ImageStorage $files) {}

    private static function uuid(?string $value): string
    {
        if (!$value || !Uuid::isValid($value) || strlen($value) !== 36 || strtolower($value) !== $value) {
            throw Fault::invalid();
        }
        return $value;
    }

    public function handle(Request $request): Response
    {
        $web = $this->channel === 'web';
        $id = $this->identity->authenticate($request, $this->channel);
        $method = $request->getRealMethod();
        if (!$id || !$this->files->enabled() || ($web && ($request->headers->get('X-SoHub-View') !== $id
            || ($method !== 'GET' && $request->headers->get('Origin') !== $request->getSchemeAndHttpHost())))) {
            return new Response('', 403, self::HEADERS);
        }
        try {
            $access = new CurrentAccess($this->db);
            $this->db->transaction(fn () => $access->admit($id));
            $image = self::uuid(basename($request->getPathInfo()));
            $store = new ImageStore($this->db, $this->files);
            if ($web && $method === 'POST' && $request->headers->get('Content-Type') === 'application/octet-stream') {
                $headers = $request->headers;
                $target = self::uuid($headers->get('X-SoHub-Target'));
                foreach (['X-SoHub-Size', 'X-SoHub-Offset'] as $name) {
                    if (!preg_match('/^[0-9]{1,8}$/D', $headers->get($name, ''))) {
                        throw Fault::invalid();
                    }
                }
                $bytes = $request->getContent();
                $offset = $this->db->transaction(fn () => $store->append($access->current($id), $image, $target,
                    $headers->get('X-SoHub-Digest', ''), (int) $headers->get('X-SoHub-Size'),
                    (int) $headers->get('X-SoHub-Offset'), $bytes));
                return new JsonResponse(['offset' => $offset], 200, self::HEADERS);
            }
            if ($method !== 'GET') {
                throw Fault::denied();
            }
            $attempt = $web ? null : self::uuid($request->headers->get('X-SoHub-Attempt'));
            $original = null;
            if ($request->headers->has('X-SoHub-Original')) {
                if ($web || count($request->headers->all('X-SoHub-Original')) !== 1) throw Fault::invalid();
                $original = self::uuid($request->headers->get('X-SoHub-Original'));
            }
            $row = $this->db->transaction(fn () => $store->authorized($access->current($id), $image, $attempt, $original));
            $secret = file_get_contents(getenv('SOHUB_AUDIT_KEY_FILE'));
            if (!$secret || strlen($secret) !== 32) {
                throw Fault::unavailable();
            }
            // A ticket issued before acknowledgement cannot become a historical read ticket.
            $purpose = $original === null ? 'sohub.image.v1' : 'sohub.image.original.v1/'.$original;
            $signature = static fn (int $until) => hash_hmac('sha256',
                "$id/$image/$attempt/$until/".$row['storage_id'], hash_hkdf('sha256', $secret, 32, $purpose));
            if (!$request->query->count()) {
                $until = time() + 120;
                return new JsonResponse(['ticket' => $until.'.'.$signature($until),
                    'type' => $row['media'], 'digest' => $row['digest']], 200, self::HEADERS);
            }
            $token = $request->query->get('ticket', '');
            if (!preg_match('/^([0-9]{10})\.([a-f0-9]{64})$/D', $token, $parts)
                || (int) $parts[1] <= time() || !hash_equals($signature((int) $parts[1]), $parts[2])) {
                throw Fault::denied();
            }
            $headers = self::HEADERS + ['Content-Type' => 'application/octet-stream'];
            if ($this->files instanceof ImageGateway) {
                return new Response('', 200, $headers + ['X-Accel-Redirect' => $this->files->internalUri($row['storage_id'])]);
            }
            return new Response($this->files->read($row['storage_id']), 200, $headers);
        } catch (Fault $error) {
            return new Response('', $error->status, self::HEADERS + ($error->retryAfter === null
                ? [] : ['Retry-After' => (string) $error->retryAfter]));
        }
    }
}
