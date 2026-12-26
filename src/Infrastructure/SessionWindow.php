<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\Context;
use Sowapps\SoHub\Protocol\{Fault, Operation};

// The original phone and host device, not a mutable session name, identify
// the participants. A normal End retires the session and binding together.
// An independent withdrawal of either must never qualify as a normal End.
final class SessionWindow
{
    public const string OWNED = <<<'SQL'
        SELECT p.id AS contact, p.device_id, p.organization_id, p.name, b.instance_id,
            owner.actor_id, owner.source_id, owner.id AS issuer,
            least(s.expires_at,h.expires_at) AS deadline,
            CASE WHEN least(p.ended_at,s.expires_at,h.expires_at) <= statement_timestamp()
                THEN least(p.ended_at,s.expires_at,h.expires_at) END AS closed
        FROM host_binding b
        JOIN contact_point p ON p.id=b.target_id AND p.instance_id=b.instance_id
        JOIN device d ON d.id=p.device_id AND d.revoked_at IS NULL
        JOIN access_context h ON h.id=b.context_id AND h.revoked_at IS NULL
        JOIN contact_point hp ON hp.id=h.source_id AND hp.ended_at IS NULL AND hp.device_id=d.id
        JOIN membership hm ON hm.actor_id=h.actor_id AND hm.organization_id=h.organization_id AND hm.enabled
        JOIN membership sm ON sm.actor_id=p.actor_id AND sm.organization_id=p.organization_id AND sm.enabled
        JOIN managed_credential k ON k.context_id=h.id AND k.kind='host'
        JOIN access_context owner ON owner.id=k.issuer_id AND owner.revoked_at IS NULL
        JOIN allowed_contact ac ON ac.context_id=owner.id AND ac.contact_id=p.id
        JOIN allowed_device ad ON ad.context_id=owner.id AND ad.device_id=d.id
        JOIN managed_credential sk ON sk.issuer_id=h.id AND sk.kind='session'
        JOIN access_context s ON s.id=sk.context_id AND s.source_id=p.id AND s.actor_id=p.actor_id
        WHERE owner.channel IN ('web','phone') AND owner.represented_id IS NULL
            AND owner.delegation_id IS NULL AND owner.source_id IS NOT NULL
            AND s.revoked_at IS NOT DISTINCT FROM p.ended_at
            AND b.revoked_at IS NOT DISTINCT FROM p.ended_at
        SQL;

    private const string ELIGIBLE = 'WITH owned AS ('.self::OWNED.') '.<<<'SQL'
            , live AS (
                SELECT o.contact, o.source_id FROM owned o
                JOIN session_thread t ON t.contact_id = o.contact
                JOIN membership m ON m.actor_id = o.actor_id AND m.organization_id = o.organization_id AND m.enabled
                JOIN contact_point phone ON phone.id = o.source_id AND phone.ended_at IS NULL
                JOIN device d ON d.id = phone.device_id AND d.revoked_at IS NULL
                WHERE o.actor_id = ? AND o.organization_id = ? AND t.thread_key = ? AND o.closed IS NULL
                  AND NOT EXISTS (SELECT 1 FROM unavailable_session u WHERE u.contact_id = o.contact)
                  AND NOT EXISTS (SELECT 1 FROM person_access p WHERE p.actor_id = o.actor_id AND NOT p.usable)
            ), eligible AS (
                SELECT contact FROM live WHERE contact = ? AND (SELECT count(*) FROM live) = 1
            )
            SQL;

    public static function bound(Database $db, string $actor, string $org, string $contact, string $thread): bool
    {
        return (bool) $db->run(self::ELIGIBLE.' SELECT 1 FROM eligible',
            [$actor, $org, $thread, $contact])->fetchColumn();
    }

    // Explicit resume of an already authenticated local client. A restart is not this action.
    public static function resume(Database $db, string $actor, string $org, string $contact, string $thread): bool
    {
        $target = self::ELIGIBLE.<<<'SQL'
            , restored AS (
                DELETE FROM session_filed WHERE actor_id = ? AND organization_id = ? AND thread = ?
                    AND EXISTS (SELECT 1 FROM eligible)
            )
            SELECT 1 FROM eligible
            SQL;
        return (bool) $db->run($target, [$actor, $org, $thread, $contact, $actor, $org, $thread])->fetchColumn();
    }

    // One conversation is one row, also when a lost connection was approved again as another host device.
    // Rebuild the projection under the current viewer on every page. An
    // ambiguous live pair cannot absorb either session or its archives.
    public static function continuous(): string
    {
        return 'WITH owned AS MATERIALIZED ('.self::OWNED."\n".<<<'SQL'
            AND owner.actor_id=:actor AND owner.source_id=:source AND p.organization_id=:organization
            )
            SELECT o.*, CASE WHEN count(*) FILTER (WHERE o.closed IS NULL) OVER family > 1
                THEN o.contact ELSE first_value(o.contact) OVER newest END AS head
            FROM owned o
            JOIN allowed_contact g ON g.contact_id=o.contact AND g.context_id=:context
            JOIN allowed_device d ON d.device_id=o.device_id AND d.context_id=g.context_id
            JOIN contact_point peer ON peer.id=o.contact
            LEFT JOIN session_thread t ON t.contact_id=o.contact
            WHERE NOT EXISTS (SELECT 1 FROM person_access WHERE actor_id=peer.actor_id AND NOT usable)
            WINDOW family AS (PARTITION BY coalesce(t.thread_key,o.contact::text)),
                newest AS (family ORDER BY o.closed DESC NULLS FIRST, o.contact DESC)
            SQL;
    }

    // A natural login timeout can be followed by a fresh owner view on the same browser.
    // No implicit consent survives logout or a change of device, client, actor or scope.
    public static function viewer(Database $db, string $issuer, string $contact): string
    {
        $id = $db->run(<<<'SQL'
            SELECT fresh.id FROM access_context old
            JOIN access_context fresh ON fresh.source_id=old.source_id AND fresh.actor_id=old.actor_id
                AND fresh.organization_id=old.organization_id AND fresh.client_id=old.client_id
                AND fresh.channel=old.channel AND fresh.represented_id IS NULL AND fresh.delegation_id IS NULL
            JOIN allowed_contact g ON g.context_id=fresh.id AND g.contact_id=?
            WHERE old.id=? AND old.revoked_at IS NULL AND fresh.revoked_at IS NULL
              AND fresh.expires_at>statement_timestamp() AND (fresh.id=old.id OR
                (old.expires_at<=statement_timestamp() AND EXISTS (
                    SELECT 1 FROM web_login w JOIN web_login original ON original.device_hash=w.device_hash
                    JOIN login_session s ON s.id=w.login_id AND s.revoked_at IS NULL AND s.deadline>statement_timestamp()
                    WHERE w.context_id=fresh.id AND original.context_id=old.id)))
            ORDER BY fresh.expires_at DESC LIMIT 1 FOR SHARE OF old, fresh, g
            SQL, [$contact,$issuer])->fetchColumn();
        return $id ?: throw Fault::denied();
    }

    public static function requested(Context $caller, \stdClass $filter): bool
    {
        if (!isset($filter->sessions)) {
            return false;
        }
        if (!$caller->source || $caller->represented || $caller->delegation
            || !in_array($caller->channel, ['web','phone'], true)
            || !in_array(Operation::History, $caller->operations, true)) {
            throw Fault::denied();
        }
        return true;
    }

    public static function renewal(Database $db, string $actor, string $org, string $name, string $contact,
        string $instance, bool $checkOnly = false): array
    {
        $row = $db->run('WITH owned AS ('.self::OWNED.') '.<<<'SQL'
            SELECT o.contact, o.source_id, o.device_id, o.closed FROM owned o
            JOIN contact_point phone ON phone.id=o.source_id AND phone.ended_at IS NULL
            JOIN device mobile ON mobile.id=phone.device_id AND mobile.revoked_at IS NULL
            WHERE o.actor_id=? AND o.organization_id=? AND o.name=? AND o.contact=? AND o.instance_id=?
            SQL, [$actor,$org,$name,$contact,$instance])->fetch(PDO::FETCH_ASSOC);
        if (!$row || (!$checkOnly && !$row['closed'])) {
            throw Fault::denied();
        }
        unset($row['closed']);
        return $row;
    }

    /**
     * End the connections of this conversation whose relay stopped without closing them. Otherwise the new
     * offer would stand beside a session that nobody serves. A relay that still reports is never touched.
     *
     * @return bool whether a reporting connection of the same conversation remains
     */
    public static function abandoned(Database $db, string $actor, string $org, string $name, string $thread): bool
    {
        $live = 'WITH owned AS ('.self::OWNED.') SELECT o.contact, a.observed_at FROM owned o
            JOIN session_thread t ON t.contact_id=o.contact
            JOIN session_activity a ON a.contact_id=o.contact AND a.instance_id=o.instance_id
            WHERE o.closed IS NULL AND o.actor_id=? AND o.organization_id=? AND o.name=? AND t.thread_key=?';
        $scope = [$actor, $org, $name, $thread];
        // It ended when it was last seen. A connection closed later stays the one to continue.
        $db->run("UPDATE contact_point p SET ended_at = lost.observed_at FROM ($live
            AND a.observed_at < clock_timestamp() - interval '60 seconds') lost WHERE p.id = lost.contact AND p.ended_at IS NULL", $scope);
        return (bool) $db->run($live.' LIMIT 1', $scope)->fetchColumn();
    }

    /**
     * A session that reports ends the earlier connections of its own conversation that fell silent. The phone
     * then shows one row with the whole history, without asking anything of the person.
     */
    public static function succeeded(Database $db, string $contact): void
    {
        // Every report comes here. The full check runs only when an earlier connection is open and silent.
        if (!$db->run(<<<'SQL'
            SELECT 1 FROM session_thread t JOIN session_thread same ON same.thread_key = t.thread_key AND same.contact_id < t.contact_id
            JOIN contact_point p ON p.id = same.contact_id AND p.ended_at IS NULL
            JOIN host_binding b ON b.target_id = p.id AND b.instance_id = p.instance_id AND b.revoked_at IS NULL
            JOIN access_context h ON h.id = b.context_id AND h.expires_at > clock_timestamp()
            JOIN session_activity a ON a.contact_id = p.id AND a.observed_at < clock_timestamp() - interval '2 minutes'
            WHERE t.contact_id = ? LIMIT 1
            SQL, [$contact])->fetchColumn()) {
            return;
        }
        $db->run('WITH owned AS ('.self::OWNED.') '.<<<'SQL'
            UPDATE contact_point p SET ended_at = a.observed_at
            FROM owned mine JOIN session_thread t ON t.contact_id = mine.contact
            JOIN session_thread same ON same.thread_key = t.thread_key AND same.contact_id < mine.contact
            JOIN owned o ON o.contact = same.contact_id AND o.closed IS NULL AND o.actor_id = mine.actor_id
                AND o.source_id = mine.source_id AND o.organization_id = mine.organization_id
            JOIN session_activity a ON a.contact_id = o.contact AND a.instance_id = o.instance_id
                AND a.observed_at < clock_timestamp() - interval '2 minutes'
            WHERE mine.contact = ? AND p.id = o.contact AND p.ended_at IS NULL
            SQL, [$contact]);
    }

    /**
     * The closed connection that a new offer of the same conversation continues. A live one, another
     * name or an unknown thread gives nothing, and the offer then stands on its own.
     *
     * @return array{string,string}|null contact and instance
     */
    public static function previous(Database $db, string $actor, string $org, string $name, string $thread): ?array
    {
        $rows = $db->run('WITH owned AS ('.self::OWNED.') '.<<<'SQL'
            SELECT o.contact, o.instance_id, o.closed FROM owned o JOIN session_thread t ON t.contact_id=o.contact
            WHERE o.actor_id=? AND o.organization_id=? AND o.name=? AND t.thread_key=?
            ORDER BY o.closed DESC NULLS FIRST, o.contact DESC LIMIT 1
            SQL, [$actor, $org, $name, $thread])->fetchAll(PDO::FETCH_ASSOC);
        return $rows && $rows[0]['closed'] !== null ? [$rows[0]['contact'], $rows[0]['instance_id']] : null;
    }

    public static function describe(Database $db, Context $caller, string $contact): array
    {
        $row = $db->run('WITH owned AS ('.self::OWNED.') '.<<<'SQL'
            SELECT to_char(deadline, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS session_until,
                to_char(closed, 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS archived_at
            FROM owned o JOIN allowed_contact g ON g.contact_id=o.contact
            WHERE g.context_id=? AND o.organization_id=? AND o.actor_id=? AND o.source_id=? AND o.contact=?
            SQL, [$caller->id, $caller->organization, $caller->actor, $caller->source, $contact])->fetch(PDO::FETCH_ASSOC);
        return $row ? array_filter($row) + SessionActivity::describe($db,$contact,isset($row['archived_at'])) : [];
    }

    // Only during a fresh sign-in on the same device. The previously approved
    // pairing can survive a login timeout, never a revoked login or device.
    public static function restore(Database $db, string $previous, string $current): void
    {
        $db->run('WITH owned AS ('.self::OWNED.'), matched AS ('.<<<'SQL'
            SELECT o.* FROM owned o
            JOIN access_context before_login ON before_login.id=? AND before_login.revoked_at IS NULL
            JOIN allowed_contact prior ON prior.context_id=before_login.id AND prior.contact_id=o.contact
            JOIN allowed_device device ON device.context_id=before_login.id AND device.device_id=o.device_id
            JOIN access_context fresh ON fresh.id=? AND fresh.revoked_at IS NULL
            WHERE fresh.source_id=o.source_id AND fresh.actor_id=o.actor_id AND fresh.organization_id=o.organization_id
                AND before_login.source_id=fresh.source_id AND before_login.actor_id=fresh.actor_id
                AND before_login.client_id=fresh.client_id AND before_login.organization_id=fresh.organization_id
        ), devices AS (
            INSERT INTO allowed_device SELECT DISTINCT organization_id, ?::uuid, device_id FROM matched
            ON CONFLICT DO NOTHING
        )
        INSERT INTO allowed_contact SELECT organization_id, ?::uuid, contact FROM matched ON CONFLICT DO NOTHING
        SQL, [$previous,$current,$current,$current]);
    }
}
