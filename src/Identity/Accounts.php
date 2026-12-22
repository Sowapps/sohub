<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Identity;

use PDO;
use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\Uid\Uuid;

final readonly class Accounts
{
    public function __construct(private Database $db) {}

    public function event(?string $actor, string $event, ?string $reference = null): void
    {
        $this->db->run('INSERT INTO login_event (actor_id, event, reference) VALUES (?, ?, ?)', [$actor, $event, $reference]);
    }

    private function password(#[\SensitiveParameter] string $password): string
    {
        if (strlen($password) < 15 || strlen($password) > 1024) {
            throw Fault::invalid();
        }
        return password_hash($password, PASSWORD_ARGON2ID);
    }

    public function invite(?string $login, string $organization, string $name, string $email): string
    {
        $email = strtolower(trim($email));
        $name = trim($name);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $name === '' || strlen($name) > 100 || !trim($organization)) {
            throw Fault::invalid();
        }
        return $this->db->transaction(function () use ($login, $organization, $name, $email) {
            $actor = null;
            if ($login === null) {
                if ($this->db->run('SELECT 1 FROM installation')->fetchColumn()) {
                    throw Fault::denied();
                }
            } else {
                $actor = $this->admin($login);
                $this->canInvite($actor, $organization);
            }
            $secret = bin2hex(random_bytes(32));
            $this->db->run("INSERT INTO invitation VALUES (?, ?, ?, ?, ?, ?, now() + interval '1 day')",
                [hash('sha256', $secret), $actor, $actor ? $organization : null, $name, $email, $actor ? null : $organization]);
            $this->event($actor, 'invited');
            return $secret;
        });
    }

    private function canInvite(string $actor, string $org): void
    {
        if (!Uuid::isValid($org) || !$this->db->run('SELECT 1 FROM installation i, organization_administrator a
            JOIN person_access p ON p.actor_id = a.actor_id JOIN membership m ON m.organization_id = a.organization_id AND m.actor_id = a.actor_id
            WHERE NOT i.registration_closed AND a.organization_id = ? AND a.actor_id = ?
            AND p.usable AND p.super_administrator AND m.enabled FOR SHARE', [$org, $actor])->fetchColumn()) {
            throw Fault::denied();
        }
    }

    public function accept(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $password): string
    {
        return $this->db->transaction(function () use ($code, $password) {
            $row = $this->db->run('DELETE FROM invitation WHERE digest = ? AND deadline > clock_timestamp() RETURNING *',
                [hash('sha256', $code)])->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw Fault::denied();
            }
            $initial = !$row['issued_by'];
            $org = $row['organization_id'];
            if ($initial) {
                $this->db->run("SELECT pg_advisory_xact_lock(hashtextextended('sohub:bootstrap:' || current_schema(), 0))");
                if ($this->db->run('SELECT 1 FROM installation')->fetchColumn()) {
                    throw Fault::denied();
                }
                $this->db->insert('INSERT INTO installation (id, registration_closed, device_addition_closed)
                    VALUES (:id, false, false)', []);
                $org = $this->db->insert('INSERT INTO organization (id) VALUES (:id)', []);
                $this->db->run('INSERT INTO organization_name VALUES (?, ?)', [$org, $row['first_organization']]);
                $this->db->run('DELETE FROM invitation WHERE issued_by IS NULL');
            } else {
                $this->canInvite($row['issued_by'], $org);
            }
            $actor = (string) Uuid::v7();
            $this->db->run('INSERT INTO person_access VALUES (?, true, ?)', [$actor, (int) $initial]);
            $this->db->run('INSERT INTO membership (organization_id, actor_id) VALUES (?, ?)', [$org, $actor]);
            if ($initial) {
                $this->db->run('INSERT INTO organization_administrator VALUES (?, ?)', [$org, $actor]);
            }
            $this->db->run('INSERT INTO account VALUES (?, ?, ?, ?)',
                [$actor, $row['email'], $row['name'], $this->password($password)]);
            $this->db->run("INSERT INTO app_permission SELECT ?, id FROM relying_party WHERE enabled AND kind = 'hub'", [$actor]);
            $this->event($actor, $initial ? 'initialized' : 'joined', $org);
            return $actor;
        });
    }

    public function signIn(string $email, #[\SensitiveParameter] string $password, string $address,
        #[\SensitiveParameter] string $previous = ''): ?string
    {
        $email = strtolower(trim($email));
        return $this->db->transaction(function () use ($email, $password, $address, $previous) {
            foreach (['address:'.$address => 40, 'account:'.$email => 8] as $bucket => $limit) {
                $used = $this->db->run("INSERT INTO sign_in_attempt AS t VALUES (?, 1, now() + interval '5 minutes')
                    ON CONFLICT (bucket) DO UPDATE SET attempts = CASE WHEN t.until_at <= now() THEN 1 ELSE t.attempts + 1 END,
                    until_at = CASE WHEN t.until_at <= now() THEN excluded.until_at ELSE t.until_at END RETURNING attempts",
                    [hash('sha256', $bucket)])->fetchColumn();
                if ($used > $limit) {
                    return null;
                }
            }
            $row = $this->db->run('SELECT actor_id, password_hash FROM account JOIN person_access USING (actor_id)
                WHERE email = ? AND usable FOR SHARE', [$email])->fetch(PDO::FETCH_ASSOC);
            $verified = $row ? password_verify($password, $row['password_hash']) : (bool) $this->password(str_repeat('x', 32));
            if (!$row || !$verified) {
                $this->event($row['actor_id'] ?? null, 'sign_in_failed');
                return null;
            }
            $this->db->run('DELETE FROM sign_in_attempt WHERE bucket = ?', [hash('sha256', 'account:'.$email)]);
            $secret = bin2hex(random_bytes(32));
            $session = $this->db->insert("INSERT INTO login_session (id, digest, actor_id, deadline)
                VALUES (:id, :digest, :actor, now() + interval '12 hours')",
                ['actor' => $row['actor_id'], 'digest' => hash('sha256', $secret)]);
            if ($previous !== '') {
                $old = $this->db->run('UPDATE login_session SET revoked_at = now()
                    WHERE digest = ? AND actor_id <> ? AND revoked_at IS NULL RETURNING actor_id, id',
                    [hash('sha256', $previous), $row['actor_id']])->fetch(PDO::FETCH_ASSOC);
                if ($old) {
                    $this->event($old['actor_id'], 'account_switched', $old['id']);
                }
            }
            $this->event($row['actor_id'], 'signed_in', $session);
            return $secret;
        });
    }

    public function person(#[\SensitiveParameter] string $login): array
    {
        return $this->db->run('SELECT a.actor_id, a.name, a.email, p.super_administrator, s.id, s.deadline
            FROM login_session s JOIN account a USING (actor_id) JOIN person_access p USING (actor_id)
            WHERE s.digest = ? AND s.revoked_at IS NULL AND s.deadline > clock_timestamp() AND p.usable FOR SHARE',
            [hash('sha256', $login)])->fetch(PDO::FETCH_ASSOC) ?: throw Fault::denied();
    }

    public function admin(string $login): string
    {
        $user = $this->person($login);
        return $user['super_administrator'] ? $user['actor_id'] : throw Fault::denied();
    }

    public function logout(string $login, ?string $id = null): void
    {
        $this->db->within(function () use ($login, $id) {
            $actor = $this->person($login)['actor_id'];
            $this->db->run('UPDATE login_session SET revoked_at = now() WHERE actor_id = ? AND revoked_at IS NULL
                AND id = coalesce(?::uuid, id)', [$actor, $id]);
            $this->event($actor, 'sign_out', $id);
        });
    }

    // The local installation console is the only issuer of these links.
    public function recoveryLink(string $email): string
    {
        return $this->db->transaction(function () use ($email) {
            $actor = $this->db->run('SELECT actor_id FROM account JOIN person_access USING (actor_id)
                WHERE email = ? AND usable AND super_administrator FOR UPDATE',
                [strtolower(trim($email))])->fetchColumn() ?: throw Fault::denied();
            $secret = bin2hex(random_bytes(32));
            $this->db->run("INSERT INTO password_recovery VALUES (?, ?, now() + interval '10 minutes')
                ON CONFLICT (actor_id) DO UPDATE SET digest = excluded.digest, deadline = excluded.deadline",
                [$actor, hash('sha256', $secret)]);
            $this->event($actor, 'recovery_requested');
            return $secret;
        });
    }

    public function recover(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $password): void
    {
        $this->db->transaction(function () use ($code, $password) {
            $actor = $this->db->run('DELETE FROM password_recovery WHERE digest = ? AND deadline > clock_timestamp()
                RETURNING actor_id', [hash('sha256', $code)])->fetchColumn() ?: throw Fault::denied();
            $row = $this->db->run('SELECT email FROM account JOIN person_access USING (actor_id)
                WHERE actor_id = ? AND usable AND super_administrator FOR UPDATE', [$actor])->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw Fault::denied();
            }
            $this->db->run('UPDATE account SET password_hash = ? WHERE actor_id = ?', [$this->password($password), $actor]);
            $this->db->run('UPDATE login_session SET revoked_at = now() WHERE actor_id = ? AND revoked_at IS NULL', [$actor]);
            $this->db->run('DELETE FROM sign_in_attempt WHERE bucket = ?', [hash('sha256', 'account:'.$row['email'])]);
            $this->event($actor, 'password_recovered');
        });
    }

    public function changePassword(string $login, string $old, #[\SensitiveParameter] string $password): void
    {
        $this->db->transaction(function () use ($login, $old, $password) {
            $actor = $this->person($login)['actor_id'];
            if (!password_verify($old, $this->db->run('SELECT password_hash FROM account WHERE actor_id = ? FOR UPDATE',
                [$actor])->fetchColumn())) {
                throw Fault::denied();
            }
            $this->db->run('UPDATE account SET password_hash = ? WHERE actor_id = ?', [$this->password($password), $actor]);
            $this->db->run('DELETE FROM password_recovery WHERE actor_id = ?', [$actor]);
            $this->event($actor, 'password_changed');
            $this->logout($login);
        });
    }
}
