<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use RuntimeException;

final readonly class Health
{
    public function __construct(private PDO $pdo) {}

    /** Local supervision only. No installation, account or message identifiers. */
    public function inspect(): array
    {
        $db = new Database($this->pdo);
        return $db->transaction(function () use ($db) {
            $db->run('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            if (!(new Migrations($this->pdo))->current()) {
                throw new RuntimeException('Pending database update.');
            }
            (new Recovery($this->pdo))->requireReady();
            $counts = $db->run(<<<'SQL'
                SELECT (SELECT count(*) FROM delivery_work) AS queued,
                    (SELECT count(*) FROM pending_work p
                        WHERE NOT EXISTS (SELECT 1 FROM delivery_work w WHERE w.delivery_id = p.id)) AS missing,
                    (SELECT count(*) FROM delivery_work w
                        WHERE NOT EXISTS (SELECT 1 FROM pending_work p WHERE p.id = w.delivery_id)) AS stale,
                    count(*) FILTER (WHERE state = 'failed') AS failed,
                    count(*) FILTER (WHERE state = 'unknown') AS uncertain
                FROM delivery_status
                SQL)->fetch(PDO::FETCH_ASSOC);
            return ['schema' => 'current',
                'queue' => ($counts['missing'] || $counts['stale']) ? 'reconciliation_needed' : 'consistent',
                'deliveries' => $counts];
        });
    }
}
