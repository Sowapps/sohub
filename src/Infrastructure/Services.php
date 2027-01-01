<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Infrastructure\Queue\PostgresQueue;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Sowapps\SoHub\Application\{Actions, DeviceGuides, DeviceReport, ImageStorage, Registry};

final class Services
{
    public static function mailbox(Database $db, ImageStorage $images): DirectMessages
    {
        $bus = new MessageBus([new SendMessageMiddleware(new PostgresQueue($db), allowNoSenders: false)]);
        return new DirectMessages($db, new CurrentAccess($db), $bus, new ImageStore($db, $images));
    }

    public static function registry(PDO $pdo, AuditKeys $auditKeys, ImageStorage $images): Registry
    {
        $db = new Database($pdo);
        $access = new CurrentAccess($db);
        $bus = new MessageBus([new SendMessageMiddleware(new PostgresQueue($db), allowNoSenders: false)]);
        return new Registry(
            $access,
            new DirectoryQuery($db),
            $messages = self::mailbox($db, $images),
            new HostLink($db, $access, $bus, $reception = new ReceptionChoices($db)),
            $db,
            new OrganizationAudit($db, $auditKeys),
            new ManagedAccess($db, $messages, $images),
            new AgentDialogues($db, $access),
            new Actions(new AgentActions($db,$access),$messages),
            new DeviceReport(new PersonalDevices($db)),
            new \Sowapps\SoHub\Application\FolderRuns(new RunJournal($db)),
            $reception,
            new DeviceGuides(new PersonalGuides($db)),
            new \Sowapps\SoHub\Application\Projects(new ProjectOffers($db)),
            new \Sowapps\SoHub\Application\AssistantDocuments(new FormFiles($db,$images)),
        );
    }
}
