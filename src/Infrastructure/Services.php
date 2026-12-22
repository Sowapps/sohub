<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use PDO;
use Sowapps\SoHub\Application\Registry;

final class Services
{
    public static function registry(PDO $pdo): Registry
    {
        $db = new Database($pdo);
        $access = new CurrentAccess($db);
        return new Registry($access, new DirectoryQuery($db), new DirectMessages($db, $access), new HostLink($db, $access), $db);
    }
}
