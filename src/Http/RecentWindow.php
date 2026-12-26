<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http;

/** Negotiate a small transfer only after the entire page passed the ordinary access checks. */
final class RecentWindow
{
    public static function encode(array $payload, string $known): array
    {
        if (!preg_match('/^v1(?:,[a-f0-9]{64}){0,5}$/D', $known)) {
            return $payload;
        }
        $held = array_flip(explode(',', $known));
        $order = $changes = [];
        foreach ($payload['result']['items'] as $item) {
            // Includes receipts, source, answer and delivery state, not just the immutable message ID.
            $stamp = hash('sha256', json_encode($item, JSON_THROW_ON_ERROR));
            $order[] = $stamp;
            if (!isset($held[$stamp])) {
                $changes[] = $item;
            }
        }
        $payload['result']['items'] = $changes;
        $payload['recent'] = $order;
        return $payload;
    }
}
