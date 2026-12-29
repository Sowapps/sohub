<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\Migrations;

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/Fixture.php';

$dsn=getenv('SOHUB_TEST_DSN');
if (!$dsn || !str_starts_with($dsn,'pgsql:')) throw new RuntimeException('Use a dedicated PostgreSQL test database.');
$db=PDO::connect($dsn,getenv('PGUSER') ?: null,getenv('PGPASSWORD') ?: null);
$schema='upgrade_'.bin2hex(random_bytes(12));
$db->exec("CREATE SCHEMA $schema");
try {
    $db->exec("SET search_path TO $schema");
    $db->beginTransaction();
    $db->exec('CREATE TABLE sohub_migration (version integer PRIMARY KEY, name text NOT NULL,
        checksum text NOT NULL, applied_at timestamptz NOT NULL DEFAULT clock_timestamp())');
    $record=$db->prepare('INSERT INTO sohub_migration VALUES (?,?,?)');
    foreach (glob(dirname(__DIR__).'/database/*.sql') as $path) {
        $version=(int)basename($path);
        if ($version>67) break;
        $sql=file_get_contents($path);
        $db->exec($sql);
        $record->execute([$version,basename($path),hash('sha256',$sql)]);
    }
    $db->commit();
    $f=new Fixture($db);
    $f->seed();
    $profile=$f->id('project');
    $f->sql("INSERT INTO launch_profile VALUES (?,?,?,'Playground','Studio','target','inspect.files.v1',1,now())",
        [$profile,$f->id('home'),$f->id('person')]);
    $f->sql('INSERT INTO launch_access VALUES (?,?)',[$f->id('phone'),$profile]);
    $f->sql("INSERT INTO launch_run (id,profile_id,context_id,host_id,definition,offer_revision,author,
        folder,server,kind,state,output) VALUES (?,?,?,?,?,'old','Sam','Playground','North','documents','completed',?)",
        [$f->id('listing'),$profile,$f->id('phone'),$f->id('host'),$f->id('definition'),'["example.md"]']);
    $migrations=new Migrations($db);
    $db->exec('CREATE TABLE launch_one_agent (id integer)');
    try {
        $migrations->apply();
        throw new RuntimeException('Expected index name conflict');
    } catch (PDOException $error) {
        $f->check($error->getCode()==='42P07','Late conflict at migration 069');
    }
    $f->check($db->query("SELECT max(version)=67 AND NOT EXISTS (
        SELECT FROM pg_attribute WHERE attrelid='launch_access'::regclass AND attname='hidden_names'
    ) FROM sohub_migration")->fetchColumn(),'The failed release also rolled back migration 068');
    $db->exec('DROP TABLE launch_one_agent');
    $migrations->apply();
    $f->check($migrations->current() && !$migrations->apply(),'Retry completed exactly once');
    $f->check($db->query("SELECT NOT a.hidden_names AND NOT a.agent_start AND NOT r.hidden_names
        AND r.agent_name IS NULL AND r.output->>0='example.md' AND r.state='completed'
        FROM launch_access a JOIN launch_run r USING (profile_id,context_id)")->fetchColumn(),
        'Previous listing retained without new grants');
    echo "Migration replay from 067, late rollback and retained listing passed.\n";
} finally {
    if ($db->inTransaction()) $db->rollBack();
    $db->exec("DROP SCHEMA $schema CASCADE");
}
