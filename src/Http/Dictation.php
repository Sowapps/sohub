<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http;

use Sowapps\SoHub\Application\Registry;
use Sowapps\SoHub\Protocol\{Fault, Operation};
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};

/** Hands a short recording to the local service and returns its text. Neither is kept. Buffers of the way stay in memory, see compose.forge.yaml. */
final readonly class Dictation
{
    // One minute of 16 kHz, 16-bit, single channel sound.
    private const int LIMIT = 1_984_000;
    private const array HEADERS = ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'];

    public function __construct(private Registry $registry, private IdentityProvider $identity) {}

    public function handle(Request $request): Response
    {
        $id = $this->identity->authenticate($request, 'web');
        if (!$id || $request->headers->get('X-SoHub-View') !== $id) {
            return new Response('', $id ? 403 : 401, self::HEADERS);
        }
        $origin = getenv('SOHUB_SPEECH_URL') ?: 'http://speech:8080';
        try {
            $viewer = $this->registry->view($id);
            if ($request->getPathInfo() === '/app/dictation/live') {
                return $this->live($request, $id);
            }
            if (!in_array(Operation::Send, $viewer->operations, true)) {
                throw Fault::denied();
            }
            if ($request->getRealMethod() === 'GET') {
                return new Response('', self::call($origin.'/ready') === null ? 404 : 204,
                    self::HEADERS + ['X-SoHub-Live' => self::offered() && ($this->registry->dictation($id) ?? true) ? '1' : '0']);
            }
            $this->registry->admit($id);
            $sound = $request->getContent();
            if ($request->headers->get('Content-Type') !== 'audio/l16' || $sound === '' || strlen($sound) > self::LIMIT || strlen($sound) % 2) {
                throw Fault::invalid();
            }
            $text = json_decode(self::call($origin.'/text', $sound) ?? throw Fault::unavailable(), true)['text'] ?? null;
            if (!is_string($text)) {
                throw Fault::unavailable();
            }
            return new JsonResponse(['text' => $text], 200, self::HEADERS);
        } catch (Fault $error) {
            return new Response('', $error->status, self::HEADERS + ($error->retryAfter === null ? [] : ['Retry-After' => (string) $error->retryAfter]));
        }
    }

    // The installation decides whether words can appear while speaking. Then each person chooses.
    private static function offered(): bool
    {
        return getenv('SOHUB_DICTATION_LIVE') !== '0';
    }

    private function live(Request $request, string $id): Response
    {
        if (!self::offered()) {
            return new Response('', 404, self::HEADERS);
        }
        $choice = null;
        if ($request->getRealMethod() === 'POST') {
            $this->registry->admit($id);
            $choice = match ($request->getContent()) {
                '1' => true,
                '0' => false,
                default => throw Fault::invalid(),
            };
        } elseif ($request->getRealMethod() !== 'GET') {
            return new Response('', 405, self::HEADERS);
        }
        return new JsonResponse(['live' => $this->registry->dictation($id, $choice) ?? true], 200, self::HEADERS);
    }

    private static function call(string $url, ?string $sound = null): ?string
    {
        $options = ['timeout' => $sound === null ? 2 : 25, 'ignore_errors' => true, 'follow_location' => 0];
        if ($sound !== null) {
            $options += ['method' => 'POST', 'content' => $sound, 'header' => 'Content-Type: application/octet-stream'];
        }
        $answer = @file_get_contents($url, false, stream_context_create(['http' => $options]));
        $status = (string) (http_get_last_response_headers()[0] ?? '');
        return $answer !== false && preg_match('~^HTTP/\S+ 20[04]~', $status) ? $answer : null;
    }
}
