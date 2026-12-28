<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\{WorkstationPrints, WorkstationRequests};

final readonly class WorkstationInbox implements WorkstationRequests
{
    private const string ACTIVE = "received_at > statement_timestamp() - interval '24 hours'";

    public function __construct(private Database $db) {}

    public function stage(WorkstationPrints $prints): ?string
    {
        return $this->db->transaction(function () use ($prints) {
            // Serialize admission only on this small, separate table. A retry never extends its lifetime.
            $this->db->run('LOCK TABLE workstation_request IN SHARE ROW EXCLUSIVE MODE');
            $this->db->run('DELETE FROM workstation_request WHERE NOT ('.self::ACTIVE.')');
            $params = array_values($prints->values);
            $prior = $this->db->run('SELECT receipt FROM workstation_request
                WHERE host_print=? AND lease_print=? AND session_print=?', $params)->fetchColumn();
            if ($prior !== false) return $prior;
            if ($this->db->run('SELECT count(*) FROM workstation_request')->fetchColumn() >= 32) return null;
            $receipt = bin2hex(random_bytes(16));
            $this->db->run('INSERT INTO workstation_request (receipt, host_print, lease_print, session_print)
                VALUES (?, ?, ?, ?)', [$receipt, ...$params]);
            return $receipt;
        });
    }

    public function find(string $receipt): ?WorkstationPrints
    {
        $row = $this->db->run('SELECT host_print AS host, lease_print AS lease, session_print AS session
            FROM workstation_request WHERE receipt=? AND '.self::ACTIVE, [$receipt])->fetch(PDO::FETCH_ASSOC);
        return $row ? new WorkstationPrints($row) : null;
    }
}
