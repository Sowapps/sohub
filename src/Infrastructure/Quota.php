<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use InvalidArgumentException;
use PDO;
use stdClass;
use Symfony\Component\Uid\Uuid;

/**
 * Remaining provider capacity for one person. A reading never buys, resets or attributes usage.
 * Providers and accounts are never added together.
 */
final readonly class Quota
{
    public const array THRESHOLDS = [20, 10, 5, 1];
    // The host reads every ten minutes. Two missed readings make a value old.
    public const int FRESH = 1500;

    public function __construct(private Database $db) {}

    /**
     * Store one provider's complete reading. An older reading never replaces a newer one.
     *
     * @return list<string> identifiers of the alerts created by this reading
     */
    public function record(string $actor, stdClass $reading): array
    {
        $stamp = is_int($reading->observed ?? null) ? $reading->observed : 0;
        if (!Uuid::isValid($actor) || !in_array($reading->provider ?? null, ['claude', 'codex'], true)
            || !is_string($reading->account ?? null) || !preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._-]{0,39}$/uD', $reading->account)
            || $stamp > time() + 5 || $stamp < time() - 300
            || !is_array($reading->windows ?? null) || !$reading->windows || count($reading->windows) > 4) {
            throw new InvalidArgumentException('Invalid reading.');
        }
        $resets = $reading->resets ?? null;
        if ($resets !== null && (!is_int($resets) || $resets < 0)) {
            throw new InvalidArgumentException('Invalid resets.');
        }
        return $this->db->transaction(function () use ($actor, $reading, $stamp, $resets): array {
            $created = [];
            foreach ($reading->windows as $window) {
                $used = $window->used ?? null;
                $renews = $window->renews ?? null;
                if (!is_int($window->minutes ?? null) || (!is_int($used) && !is_float($used)) || $used < 0 || $used > 100
                    || ($renews !== null && (!is_int($renews) || $renews < $stamp - 3600))) {
                    throw new InvalidArgumentException('Invalid window.');
                }
                $key = [$actor, $reading->provider, $reading->account, $window->minutes];
                $stored = $this->db->run(<<<'SQL'
                    INSERT INTO quota_reading (actor_id, provider, account, window_minutes, used, renews_at, resets_available, observed_at)
                    VALUES (?, ?, ?, ?, ?, to_timestamp(?), ?, to_timestamp(?))
                    ON CONFLICT (actor_id, provider, account, window_minutes) DO UPDATE SET used = excluded.used,
                        renews_at = excluded.renews_at, resets_available = excluded.resets_available, observed_at = excluded.observed_at
                    WHERE quota_reading.observed_at < excluded.observed_at
                    SQL, [...$key, $used, $renews, $resets, $stamp])->rowCount();
                $crossed = array_values(array_filter(self::THRESHOLDS, static fn (int $limit) => 100 - $used <= $limit));
                if (!$stored || !$crossed || $renews === null) {
                    continue;
                }
                // Only the lowest threshold is announced. Higher ones are recorded as passed.
                $lowest = min($crossed);
                foreach ($crossed as $limit) {
                    $id = (string) Uuid::v7();
                    // Providers move the renewal by a few seconds. Two hours apart is another period.
                    $new = $this->db->run(<<<'SQL'
                        INSERT INTO quota_alert (id, actor_id, provider, account, window_minutes, period, threshold)
                        SELECT ?, ?, ?, ?, ?, to_timestamp(?), ? WHERE NOT EXISTS (
                            SELECT 1 FROM quota_alert WHERE actor_id = ? AND provider = ? AND account = ? AND window_minutes = ?
                                AND threshold = ? AND abs(extract(epoch FROM period) - ?) < 7200)
                        ON CONFLICT DO NOTHING
                        SQL, [$id, ...$key, $renews, $limit, ...$key, $limit, $renews])->rowCount();
                    if ($new && $limit === $lowest) {
                        $created[] = $id;
                    }
                }
            }
            return $created;
        });
    }

    /** @return list<array<string,mixed>> */
    public function view(string $actor): array
    {
        $rows = $this->db->run(<<<'SQL'
            SELECT provider, account, window_minutes AS minutes, (100 - used)::float AS remaining,
                extract(epoch FROM renews_at)::bigint AS renews, resets_available AS resets,
                extract(epoch FROM observed_at)::bigint AS observed,
                (SELECT min(a.threshold) FROM quota_alert a WHERE a.actor_id = q.actor_id AND a.provider = q.provider
                    AND a.account = q.account AND a.window_minutes = q.window_minutes
                    AND abs(extract(epoch FROM a.period - q.renews_at)) < 7200) AS threshold
            FROM quota_reading q WHERE actor_id = ? ORDER BY provider, account, window_minutes
            SQL, [$actor])->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static function (array $row): array {
            // A renewed or old window has no known remaining value. It is never zero by default.
            $known = time() - $row['observed'] <= self::FRESH && ($row['renews'] === null || $row['renews'] > time());
            return ['known' => $known] + $row;
        }, $rows);
    }
}
