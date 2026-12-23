<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Identity\Erasure;
use Sowapps\SoHub\Infrastructure\{Database, Migrations, Recovery};
use Sowapps\SoHub\Protocol\Json;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__).'/vendor/autoload.php';

try {
    if ($argc !== 2 || !in_array($argv[1], ['--review', '--apply'], true)) {
        throw new RuntimeException();
    }
    $policy = Json::object(stream_get_contents(STDIN, Json::MAX_BYTES + 1));
    if (count((array) $policy) !== 2 || !is_string($policy->actor_id ?? null)
        || !($policy->message_retention_days ?? null) instanceof stdClass) {
        throw new RuntimeException();
    }
    $db = new PDO(getenv('SOHUB_DSN'), getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
    (new Recovery($db))->requireReady();
    if (!(new Migrations($db))->current()) {
        throw new RuntimeException();
    }
    $apply = $argv[1] === '--apply';
    $count = (new Erasure(new Database($db)))->execute($policy->actor_id, (array) $policy->message_retention_days, $apply);
    echo ($apply ? 'Erased' : 'Eligible')." closed account. Affected messages: $count.\n";
} catch (Throwable) {
    fwrite(STDERR, "No confirmed erasure. Check closed account, organization policies and database status.\n");
    exit(1);
}
