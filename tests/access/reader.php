<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;
require dirname(__DIR__,2).'/vendor/autoload.php';
require dirname(__DIR__).'/Fixture.php';

// Explain only synthetic read statements and report aggregate costs.
final class ReadPlan extends PDOStatement
{
    public static Operation $operation;
    protected function __construct(private PDO $db) {}
    public function execute(?array $params=null): bool
    {
        if (str_starts_with(ltrim($this->queryString),'WITH family AS')) {
            echo 'Planning ',self::$operation->value,"\n";
            $explain=$this->db->prepare('EXPLAIN (ANALYZE, BUFFERS, MEMORY, FORMAT JSON) '.$this->queryString);
            $explain->execute($params);
            $plan=json_decode($explain->fetchColumn(),true,flags:JSON_THROW_ON_ERROR)[0];
            printf("%s cost %.0f plan %.1f ms %d KiB execute %.1f ms shared %d temp %d JIT %.1f ms\n",
                self::$operation->value,$plan['Plan']['Total Cost'],$plan['Planning Time'],
                $plan['Planning']['Memory Used'] ?? 0,$plan['Execution Time'],$plan['Plan']['Shared Hit Blocks'],
                $plan['Plan']['Temp Written Blocks'],$plan['JIT']['Timing']['Total'] ?? 0);
        }
        return parent::execute($params);
    }
}

[, $schema,$owner,$contact,$old,$name,$expected]=$argv;
$expected=explode(',',$expected);
if (!preg_match('/^test_[0-9a-f]{24}$/D',$schema)) throw new RuntimeException('Invalid fixture schema');
$db=PDO::connect(getenv('SOHUB_TEST_DSN'),getenv('PGUSER') ?: null,getenv('PGPASSWORD') ?: null);
$db->exec("SET search_path TO $schema");
$f=new Fixture($db);
$explain=getenv('SOHUB_EXPLAIN')==='1';
if ($explain && $name==='first') $db->setAttribute(PDO::ATTR_STATEMENT_CLASS,[ReadPlan::class,[$db]]);
$runs=$explain ? 1 : 50;
$segments=[$contact,$old];
sort($segments);
$times=[];
for ($i=0;$i<$runs;++$i) {
    $start=hrtime(true);
    foreach ([[Operation::Contacts,['sessions'=>'continuous','limit'=>25]],
              [Operation::History,['sessions'=>'continuous','contact_point_id'=>$contact,'limit'=>5]],
              [Operation::Inbox,['scope'=>'all']]] as [$operation,$input]) {
        ReadPlan::$operation=$operation;
        $result=$f->registry->call($owner,$operation,(object)$input,true)->result;
        if ($operation===Operation::Contacts) {
            $ids=array_column($result['items'],'id');
            $f->check(in_array($contact,$ids,true) && !in_array($old,$ids,true),'Only the active contact');
        } elseif ($operation===Operation::History) {
            $f->check(array_column($result['items'],'id')===$expected && $result['history_scope']===hash('sha256',implode(',',$segments)),
                'Five recent rows across both authorized addresses');
        }
    }
    $times[]=(hrtime(true)-$start)/1e6;
}
sort($times);
printf("%s reader %d opens median %.1f ms max %.1f ms\n",$name,$runs,$times[intdiv($runs,2)],max($times));
