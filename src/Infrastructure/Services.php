<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Infrastructure\Queue\PostgresQueue;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Sowapps\SoHub\Application\{ImageStorage, Registry};

final class Services
{
    public static function registry(PDO $pdo, AuditKeys $auditKeys, ImageStorage $images): Registry
    {
        $db = new Database($pdo);
        $access = new CurrentAccess($db);
        $bus = new MessageBus([new SendMessageMiddleware(new PostgresQueue($db), allowNoSenders: false)]);
        return new Registry(
            $access,
            new DirectoryQuery($db),
            $messages = new DirectMessages($db, $access, $bus, new ImageStore($db, $images)),
            new HostLink($db, $access, $bus),
            $db,
            new OrganizationAudit($db, $auditKeys),
            new ManagedAccess($db, $messages, $images),
            new AgentDialogues($db, $access),
        );
    }
}
