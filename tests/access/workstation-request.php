<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\{WorkstationPrints, WorkstationRequests};
use Sowapps\SoHub\Http\WorkstationIntake;
use Sowapps\SoHub\Protocol\Fault;
use Symfony\Component\HttpFoundation\Request;

$body = (new WorkstationPrints($prints))->canonical();
$digest = hash('sha256', $body);
$uri = 'https://sohub.forge.sowapps.com'.WorkstationIntake::PATH;
$submit = static fn ($data, $headers=[], $path=null, $method='POST') => Request::create($path ?? $uri, $method,
    server:$headers+['CONTENT_TYPE'=>'application/json'], content:$data);
$trial = new class implements WorkstationRequests {
    public int $calls = 0;
    public function stage(WorkstationPrints $prints): ?string { ++$this->calls; return str_repeat('1',32); }
    public function find(string $receipt): ?WorkstationPrints { return null; }
};
$testRoute = new WorkstationIntake($trial,true);
$disabled = new WorkstationIntake($trial,false);
$f->check($disabled->handle($submit($body))->getStatusCode()===404, 'Forge edge must be configured');
foreach ([
    $submit($body,[],str_replace('https:', 'http:', $uri)),
    $submit($body,[],str_replace('sohub.', 'other.', $uri)),
    $submit($body,[],$uri.'?actor=owner'),
    $submit($body,[],null,'GET'),
    $submit($body,['HTTP_ORIGIN'=>'https://example.test']),
    $submit($body,['HTTP_COOKIE'=>'session=any']),
    $submit($body,['HTTP_AUTHORIZATION'=>'Basic dGVzdDprZXk=']),
    $submit($body,['HTTP_X_SOHUB_AUTHORIZATION'=>'Bearer '.$keys['lease']]),
    $submit($body,['CONTENT_TYPE'=>'text/plain']),
    $submit($body.str_repeat(' ',500)),
    $submit('{"host":"'.$prints['host'].'",'.substr($body,1)),
    $submit(str_replace($prints['host'],$prints['lease'],$body)),
    $submit(str_replace($prints['host'],$keys['host'],$body)),
    $submit(json_encode($prints+['owner'=>'admin'])),
    $submit('{')
] as $bad) {
    $denied = $testRoute->handle($bad);
    $f->check(in_array($denied->getStatusCode(),[400,404],true) && $denied->getContent()==='', 'Malformed request refused');
}
$f->check($trial->calls===0 && $testRoute->handle($submit($body))->getStatusCode()===202 && $trial->calls===1,
    'Only validated fingerprints can reach the substituted port');
$counts = static fn() => $f->sql('SELECT (SELECT count(*) FROM access_context),
    (SELECT count(*) FROM managed_credential), (SELECT count(*) FROM workstation_lease)')->fetch(PDO::FETCH_NUM);
$before = $counts();
$response = $intake->handle($submit($body));
$receipt = json_decode($response->getContent(),true,flags:JSON_THROW_ON_ERROR)['receipt'];
$f->check($response->getStatusCode()===202 && preg_match('/^[0-9a-f]{32}$/D',$receipt)
    && $response->getContent()===json_encode(['receipt'=>$receipt]) && $response->headers->hasCacheControlDirective('no-store'),
    'Response contains one public receipt');
$f->sql("UPDATE workstation_request SET received_at=now()-interval '1 hour' WHERE receipt=?",[$receipt]);
$f->check($intake->handle($submit($body))->getContent()===$response->getContent()
    && $f->sql("SELECT count(*) FROM workstation_request WHERE received_at < now()-interval '59 minutes'")->fetchColumn()===1,
    'Retry preserves receipt and expiry');
$f->check($inbox->find(str_repeat('0',32))===null,'Unknown receipt');
try {
    $inbox->find($receipt)->verified(str_repeat('a',64));
    throw new RuntimeException('Independent digest mismatch accepted');
} catch (Fault $error) {
    $f->check($error->status===403, 'Mismatched digest denied');
}
for ($i=1; $i<=32; ++$i) {
    $different = str_replace($prints['host'],hash('sha256',(string)$i),$body);
    $f->check($intake->handle($submit($different))->getStatusCode()===($i===32?429:202),'Bounded staging');
}
$f->check($intake->handle($submit($body))->getContent()===$response->getContent(),'Full inbox still accepts a retry');
$f->sql("UPDATE workstation_request SET received_at=now()-interval '25 hours' WHERE receipt=?",[$receipt]);
$f->check($inbox->find($receipt)===null,'Expired requests cannot be verified');
$fresh = $intake->handle($submit($body));
$f->check($fresh->getStatusCode()===202 && $fresh->getContent()!==$response->getContent()
    && $before===$counts(), 'Reclaimed an expired slot without issuing any grant');
$receipt = json_decode($fresh->getContent(),true,flags:JSON_THROW_ON_ERROR)['receipt'];

// Use the local command in this test's schema, including the independent review check before provisioning.
$schema = $f->sql('SELECT current_schema()')->fetchColumn();
$f->check(preg_match('/^test_[0-9a-f]{24}$/D', $schema)===1,'Dedicated test schema');
$run = static function (array $args, array $input, int $status) use ($f,$schema,$viewer): string {
    $env = ['PGOPTIONS'=>'-c search_path='.$schema, 'SOHUB_DSN'=>getenv('SOHUB_TEST_DSN'),
        'SOHUB_LOCAL_PAIRING_SOURCE'=>$viewer->source, 'SOHUB_AUDIT_KEY_FILE'=>''];
    $proc = proc_open([PHP_BINARY, 'scripts/workstation.php', ...$args],
        [['pipe','r'],['pipe','w'],['pipe','w']], $pipes, null, $env+getenv());
    fwrite($pipes[0],json_encode($input));
    fclose($pipes[0]);
    $result = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $f->check(proc_close($proc)===$status && ($status===0 ? $error==='' : $result===''),
        'Unexpected local enrollment result for '.$args[0]);
    return $result;
};
$unverified = json_decode($run(['--inspect',$receipt],[],0),true,flags:JSON_THROW_ON_ERROR);
$f->check($unverified===['receipt'=>$receipt,'unverified'=>(new WorkstationPrints($prints))->values],
    'Inspect only this receipt without a verification digest');
$verified = ['--verified-request','Workstation Claude'];
$run(['--inspect',str_repeat('0',32)],[],1);
$run($verified,$unverified,1);
$run($verified,['receipt'=>$receipt,'sha256'=>str_repeat('a',64)],1);
$f->check($before===$counts(), 'No grant from inspection or unverified submission');
// The test registry owns the fixture's audit chain. Use it for the successful grant.
$lease->provision($f->registry,$viewer->id,'Workstation Claude',$inbox->find($receipt)->verified($digest));
echo "Public workstation intake, refusal, expiry, isolation and local review passed.\n";
