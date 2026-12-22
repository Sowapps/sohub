<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure\Queue;

use Sowapps\SoHub\Infrastructure\Database;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;

final readonly class PostgresQueue implements SenderInterface, SendersLocatorInterface
{
    public function __construct(private Database $db) {}

    public function getSenders(Envelope $envelope): iterable
    {
        if ($envelope->getMessage() instanceof Deliver) {
            yield 'postgres' => $this;
        }
    }

    public function send(Envelope $envelope): Envelope
    {
        $message = $envelope->getMessage();
        if (!$message instanceof Deliver) {
            throw new \LogicException('Expected a delivery reference.');
        }
        // No serialized PHP, content or credential crosses this boundary.
        // The same PDO transaction also writes the message and audit record.
        $this->db->run(<<<'SQL'
            INSERT INTO delivery_work (delivery_id)
            SELECT id FROM pending_work WHERE id = ?
            ON CONFLICT DO NOTHING
            SQL, [$message->deliveryId]);
        return $envelope;
    }
}
