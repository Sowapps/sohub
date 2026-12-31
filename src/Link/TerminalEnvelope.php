<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Sowapps\SoHub\Protocol\ReceptionPolicy;

/** Project one authenticated group into one native input. The caller owns rollback of every staged file. */
final readonly class TerminalEnvelope
{
    public function __construct(private TerminalReception $reception, private ?ImageTransport $images,
        private \Closure $literal, private \Closure $store) {}

    /** Null means an immutable refusal for this policy. A failed transfer can be retried before any paste. */
    public function prepare(SubmissionRequest $original): ?array
    {
        $ordered = $photos = [];
        $cue = $viaTool = $forcedText = $forcedImage = $fileCue = $legacyFile = false;
        foreach ([$original, ...$original->following] as $part) {
            foreach ($part->documents as $document) {
                if ($this->reception->open('form_file', $document->size) === 'refuse') return null;
            }
            $kind = ReceptionPolicy::kind($part->text);
            $choice = $this->reception->explain($kind, strlen($part->text), ($this->literal)($part) !== null);
            $mode = $choice['mode'];
            if ($mode === 'refuse') return null;
            if ($mode === 'reference') $cue = true;
            if ($choice['requested'] !== 'auto' && $mode !== 'reference') $forcedText = true;
            if ($mode === 'file' && $choice['requested'] === 'auto') {
                $legacyFile = true;
            } elseif ($mode === 'file') {
                $part = $part->withTextFile(($this->store)('txt', $part->text));
                $fileCue = true;
            }
            if ($part->images || $part->documents) {
                $paths = [];
                foreach ($part->images as $id) {
                    if (!$this->images || time() >= $part->deadline) throw new LinkUnavailable();
                    try {
                        [$extension, $bytes] = $this->images->image($id, $part->attempt);
                    } catch (\JsonException $error) {
                        throw new LinkUnavailable('Incomplete image response.', 0, $error);
                    }
                    $image = $this->reception->explain('image', strlen($bytes));
                    if ($image['mode'] === 'refuse') return null;
                    if ($image['mode'] === 'file') {
                        if ($image['requested'] === 'file') $forcedImage = true;
                        $photos[$id] = $paths[$id] = ($this->store)($extension, $bytes);
                    } else {
                        $viaTool = true;
                        $paths[$id] = 'Use sohub_photo with reply='.$original->message.' and image_id='.$id;
                    }
                }
                $part = $part->withPaths(array_values($paths));
            }
            $ordered[] = $part;
        }
        $request = $original->following ? $original->combined($ordered) : $ordered[0];
        if ($cue || $legacyFile || ($this->literal)($request) === null) {
            // A mixed group may be too large. Defer it for individual offers instead of changing a forced mode.
            if ($forcedText || ($viaTool && $forcedImage)) return null;
            if ($cue || $this->reception->canReference()) {
                $request = $original->withMessageCue($viaTool ? null : array_values($photos));
                if ($photos && !$forcedImage && ($this->literal)($request) === null) {
                    $request = $original->withMessageCue(null);
                }
            } else {
                $request = $request->withTextFile(($this->store)('txt', $request->text));
            }
            $cue = true;
        }
        $pointer = $cue || $fileCue ? ['read'=>false] : [];
        if ($photos && $this->reception->canReference()) $pointer['photos'] = $photos;
        return [$request, $pointer];
    }
}
