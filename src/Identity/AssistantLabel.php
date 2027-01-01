<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Identity;

use Sowapps\SoHub\Infrastructure\Database;
use Sowapps\SoHub\Protocol\{Fault, FormField};
use Symfony\Component\Uid\Uuid;

/** A label belongs to one shared connection. The provider does not attest an individual author. */
final readonly class AssistantLabel
{
    public const int MAX_LENGTH = 48;

    public function __construct(private Database $db) {}

    public function rename(string $login, string $consent, string $label): void
    {
        if (!Uuid::isValid($consent)) throw Fault::hidden();
        $this->db->transaction(function () use ($login,$consent,$label) {
            $accounts = new Accounts($this->db);
            $actor = $accounts->person($login)['actor_id'];
            $this->assign($actor,$consent,$label);
            $accounts->event($actor,'assistant_renamed',$consent);
        });
    }

    // Called in the same transaction as the owner's login check or the initial consent.
    public function assign(string $actor, string $consent, string $label): void
    {
        $label = trim($label, ' ');
        if ($label !== '') FormField::line($label);
        if (mb_strlen($label)>self::MAX_LENGTH) throw Fault::invalid();
        $contact = $this->db->run(<<<'SQL'
            SELECT ch.contact_id, r.name AS provider FROM assistant_channel ch
            JOIN assistant_consent a ON a.id=ch.consent_id
            JOIN access_context c ON c.id=a.context_id AND c.source_id=ch.contact_id AND c.client_id=ch.client_id
            JOIN relying_party r ON r.id=ch.client_id AND r.enabled
            WHERE a.id=? AND c.represented_id=? AND c.revoked_at IS NULL AND c.expires_at>clock_timestamp()
                AND NOT EXISTS (SELECT FROM unavailable_session WHERE contact_id=ch.contact_id)
            FOR UPDATE OF ch FOR SHARE OF c
            SQL, [$consent,$actor])->fetch(\PDO::FETCH_ASSOC);
        if (!$contact) throw Fault::hidden();
        $this->db->run('UPDATE assistant_channel SET declared_name=?, peer_revision=gen_random_uuid() WHERE consent_id=?',
            [$label === '' ? null : $label, $consent]);
        // Keep the registered provider in the projected phone name, including after a rename.
        $name = $contact['provider'].($label === '' ? '' : ' · '.$label);
        if (!$this->db->run('UPDATE contact_point SET name=? WHERE id=? AND ended_at IS NULL',
            [$name,$contact['contact_id']])->rowCount()) throw Fault::hidden();
    }
}
