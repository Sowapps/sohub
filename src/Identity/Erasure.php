<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Identity;

use PDO;
use RuntimeException;
use Sowapps\SoHub\Infrastructure\Database;
use Symfony\Component\Uid\Uuid;

/** Private installation console only. No account, API or agent tool can trigger this. */
final readonly class Erasure
{
    public function __construct(private Database $db) {}

    /** @param array<string,int> $retention Explicit minimum message age in days for every membership. */
    public function execute(string $actor, array $retention, bool $apply): int
    {
        if (!Uuid::isValid($actor) || !$retention) {
            throw new RuntimeException('An explicit scope is required.');
        }
        return $this->db->transaction(function () use ($actor, $retention, $apply) {
            $this->db->run('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
            $email = $this->db->run('SELECT email FROM account JOIN person_access USING (actor_id)
                WHERE actor_id = ? AND NOT usable FOR UPDATE', [$actor])->fetchColumn();
            if (!$email) {
                throw new RuntimeException('Close the selected account first.');
            }
            $orgs = $this->db->run('SELECT organization_id FROM membership WHERE actor_id = ? FOR UPDATE',
                [$actor])->fetchAll(PDO::FETCH_COLUMN);
            if (count($orgs) !== count($retention)) {
                throw new RuntimeException('Review all organizations.');
            }
            $count = 0;
            foreach ($orgs as $org) {
                $days = $retention[$org] ?? null;
                if (!is_int($days) || $days < 0) {
                    throw new RuntimeException('Incomplete retention policy.');
                }
                $row = $this->db->run(<<<'SQL'
                    SELECT count(*) AS total, bool_or(created_at > now() - make_interval(days => ?)) AS held
                    FROM message WHERE organization_id = ? AND (actor_id = ? OR represented_id = ?)
                    SQL, [$days, $org, $actor, $actor])->fetch(PDO::FETCH_ASSOC);
                if ($row['held']) {
                    throw new RuntimeException('Retention period has not elapsed.');
                }
                $count += (int) $row['total'];
            }
            if ($apply) {
                $this->erase($actor, $email);
            }
            return $count;
        });
    }

    private function erase(string $actor, string $email): void
    {
        // Keep only disabled pseudonymous identifiers where integrity and shared history require them.
        $one = fn (string $sql) => $this->db->run($sql, [$actor]);
        $one('DELETE FROM organization_administrator WHERE actor_id = ?');
        $one('UPDATE membership SET enabled = false, revision = revision + 1 WHERE actor_id = ?');
        $one('UPDATE person_access SET super_administrator = false WHERE actor_id = ?');
        $this->db->run(<<<'SQL'
            CREATE TEMP TABLE erasure_context ON COMMIT DROP AS
            WITH RECURSIVE owned(id) AS (
                SELECT id FROM access_context WHERE actor_id = ? OR represented_id = ?
                UNION SELECT k.context_id FROM managed_credential k JOIN owned o ON o.id = k.issuer_id
            ) SELECT id FROM owned
            SQL, [$actor, $actor]);
        $affected = 'SELECT id FROM erasure_context';
        $this->db->run("UPDATE access_context SET revoked_at = now() WHERE revoked_at IS NULL AND id IN ($affected)");
        $this->db->run("UPDATE managed_credential SET label = '…', fingerprint = gen_random_uuid()::text
            WHERE context_id IN ($affected)");
        foreach (['management_receipt', 'list_cursor', 'web_push', 'push_replacement', 'mcp_session'] as $table) {
            $this->db->run("DELETE FROM $table WHERE context_id IN ($affected)");
        }
        $this->db->run("DELETE FROM device_challenge WHERE actor_id = ? OR represented_id = ? OR context_id IN ($affected)",
            [$actor, $actor]);
        $one("UPDATE device SET name = '…', revoked_at = coalesce(revoked_at, now()) WHERE owner_id = ?");
        $one("UPDATE contact_point SET name = '…', ended_at = coalesce(ended_at, now())
            WHERE actor_id = ? OR id IN (SELECT source_id FROM access_context a JOIN managed_credential k
                ON a.id = k.context_id WHERE k.kind IN ('host','session') AND a.id IN ($affected))");
        $one('DELETE FROM audit_identity WHERE actor_id = ?');

        // Preserve the receipt and reply graph. No original text can be queued again.
        $this->db->run(<<<'SQL'
            UPDATE message SET content = '{"type":"text","version":1,"text":"…"}', revision = revision + 1
            WHERE actor_id = ? OR represented_id = ?
            SQL, [$actor, $actor]);
        $this->db->run(<<<'SQL'
            UPDATE delivery d SET state = CASE WHEN EXISTS (
                SELECT 1 FROM delivery_attempt a WHERE a.delivery_id = d.id AND a.outcome IS DISTINCT FROM 'deferred'
            ) THEN 'unknown' ELSE 'rejected' END, revision = d.revision + 1, changed_at = now()
            FROM message m WHERE d.message_id = m.id AND d.state = 'recorded'
                AND (m.actor_id = ? OR m.represented_id = ?)
            SQL, [$actor, $actor]);
        $this->db->run('DELETE FROM delivery_work w USING delivery d, message m
            WHERE w.delivery_id = d.id AND d.message_id = m.id AND (m.actor_id = ? OR m.represented_id = ?)',
            [$actor, $actor]);

        $logins = 'SELECT id FROM login_session WHERE actor_id = ?';
        $one("DELETE FROM app_token WHERE grant_id IN (SELECT id FROM app_grant WHERE login_id IN ($logins))");
        foreach (['web_login', 'authorization_code', 'app_grant'] as $table) {
            $one("DELETE FROM $table WHERE login_id IN ($logins)");
        }
        // Remove the registered channel before its consent and peer history.
        // Retire its dedicated client so it cannot fall back to directory consent.
        $one('UPDATE relying_party SET enabled=false WHERE id IN
            (SELECT client_id FROM assistant_registration WHERE owner_id=?)');
        $one('UPDATE contact_point SET ended_at=coalesce(ended_at,now()) WHERE id IN
            (SELECT contact_id FROM assistant_channel JOIN assistant_registration USING(client_id) WHERE owner_id=?)');
        $one('DELETE FROM assistant_channel ch USING assistant_registration r
            WHERE ch.client_id=r.client_id AND r.owner_id=?');
        $one('DELETE FROM assistant_registration WHERE owner_id=?');
        $this->db->run("DELETE FROM assistant_consent WHERE owner_id IN ($affected) OR context_id IN ($affected)");
        foreach (['password_recovery', 'app_permission', 'login_session', 'login_event', 'message_timing', 'quota_reading', 'quota_alert', 'session_filed'] as $table) {
            $one("DELETE FROM $table WHERE actor_id = ?");
        }
        $this->db->run('DELETE FROM login_event WHERE reference = ?', [$actor]);
        $this->db->run('DELETE FROM invitation WHERE email = ? OR issued_by = ?', [$email, $actor]);
        $this->db->run('DELETE FROM sign_in_attempt WHERE bucket = ?', [hash('sha256', 'account:'.$email)]);
        $one('DELETE FROM account WHERE actor_id = ?');
        (new Accounts($this->db))->event(null, 'closed_account_erased');
    }
}
