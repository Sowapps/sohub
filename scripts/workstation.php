<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\{Database, Services, LocalAuditKeys, FilesystemImages, WorkstationGrant};

require dirname(__DIR__).'/vendor/autoload.php';

// Local operator action on an authenticated enrollment request. Only fingerprints on stdin.
if (PHP_SAPI!=='cli' || $argc!==2 || stream_isatty(STDIN)) exit(2);
try {
    $source = (string)getenv('SOHUB_LOCAL_PAIRING_SOURCE');
    $prints = json_decode(stream_get_contents(STDIN,1024),true,4,JSON_THROW_ON_ERROR);
    $pdo = new PDO(getenv('SOHUB_DSN'),getenv('PGUSER')?:null,getenv('PGPASSWORD')?:null);
    $db = new Database($pdo);
    $owners = $db->run("SELECT id FROM access_context WHERE source_id=? AND channel IN ('web','phone')
        AND revoked_at IS NULL AND expires_at>statement_timestamp() AND represented_id IS NULL AND delegation_id IS NULL",
        [$source])->fetchAll(PDO::FETCH_COLUMN);
    if (count($owners)!==1) throw new RuntimeException();
    $registry = Services::registry($pdo,new LocalAuditKeys(),new FilesystemImages());
    (new WorkstationGrant($db,$source))->provision($registry,$owners[0],$argv[1],$prints);
    echo "Dedicated workstation registered.\n";
} catch (Throwable) {
    fwrite(STDERR,"Workstation registration unconfirmed. Verify the source and grants before retrying.\n");
    exit(1);
}
