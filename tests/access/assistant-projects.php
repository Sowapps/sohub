<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

(static function () use ($f,$cloud,$actor,$org,$token,$personal,$rpc,$tool,$write,$until,$deny,$store,$client,$phone): void {
    $read = Operation::Projects;
    $act = Operation::ProjectTrial;
    $visible = fn () => array_column($rpc($token)['tools'],'name');
    $declare = fn ($name,$organization,$owner) => $f->sql('INSERT INTO assistant_project
        (consent_id,organization_id,owner_id,name,expires_at) VALUES (?,?,?,?,?) RETURNING id',
        [$cloud->delegation,$organization,$owner,$name,$until])->fetchColumn();
    $trial = fn ($id) => $f->sql('INSERT INTO assistant_project_trial (project_id,expires_at)
        VALUES (?,?) RETURNING id',[$id,$until])->fetchColumn();
    $trial($declare('Outside',$f->id('away'),$f->id('foreign')));
    $f->check(in_array($read->tool(),$visible(),true) && $rpc($token,$read)['isError'],'Another organization grants nothing');
    $admin = new \Sowapps\SoHub\Infrastructure\AssistantProjectAdmin($store);
    $deny(fn () => $admin->run(['identify',$client,$phone]));
    $identity = $admin->run(['identify',$client,$phone,$cloud->source]);
    $f->check($identity['consent']===$cloud->delegation,'Disambiguate by exact contact');
    $publish = fn ($op,...$args) => $admin->run([$op,$client,$phone,$cloud->delegation,$cloud->source,...$args]);
    $expiry = gmdate('Y-m-d\TH:i:s\Z',time()+3600);
    $project = $publish('publish','Disposable',$expiry)['project'];
    $publish('observe',$project,'1','Search','degraded',gmdate('Y-m-d\TH:i:s\Z',time()-3600));
    $listing = $tool($token,$read)['items'];
    $service = $listing[0]['services'][0];
    $f->check(count($listing)===1 && $listing[0]['name']==='Disposable' && $service['name']==='Search'
        && $service['state']==='degraded' && strtotime($service['observed_at'])<time()
        && !isset($listing[0]['trial']) && in_array($act->tool(),$visible(),true) && $rpc($token,$act)['isError'],'Dated state without action');
    $f->check($rpc($personal['access_token'],$read)['isError'], 'Other grant refused');
    $deny(fn () => $f->registry->call($f->id('phone'),$read,(object)[]));
    $other = $declare('Read only',$org,$actor);
    $target = $publish('trial',$project,$expiry)['trial'];
    $state = fn () => array_column($tool($token,$read)['items'],null,'id')[$project]['trial'];
    $declared = $state();
    $f->check($declared['revision']===0 && !$declared['enabled'] && $declared['id']===$target,'Explicit trial');
    $request = ['expected_revision'=>0]+$write('trial.on',['project_id'=>$project,'trial_id'=>$target,
        'enabled'=>true,'action'=>$declared['action']]);
    $refuse = fn ($args) => $f->check($rpc($token,$act,$args)['isError'],'No undeclared effect');
    $refuse(array_replace_recursive($request,['input'=>['project_id'=>$other]]));
    $refuse(array_replace_recursive($request,['input'=>['action'=>'service.restart']]));
    $refuse(array_replace_recursive($request,['input'=>['enabled'=>false]]));
    $refuse(['expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-60)]+$request);
    $value = fn () => $f->sql('SELECT enabled::int FROM assistant_project_trial WHERE id=?',[$target])->fetchColumn();
    $f->check($value()===0,'All refusals leave the target untouched');
    $receipt = $tool($token,$act,$request);
    $f->check($value()===1 && $state()['enabled'] && $receipt===$tool($token,$act,$request),
        'Independent read and exact receipt recovery');
    $refuse(['request_id'=>$f->id('trial.stale')]+$request);
    $restore = array_replace_recursive($request,['expected_revision'=>1,'input'=>['enabled'=>false]]);
    $refuse($restore);
    $restore['request_id'] = $f->id('trial.off');
    $tool($token,$act,$restore);
    $f->check($value()===0 && $state()['revision']===2 && !$state()['enabled'],'Original value restored');

    // Withdraw after applying the switch but before the final access check.
    // A second active grant still advertises projects.trial.
    $second = $trial($other);
    $change = array_replace_recursive($request,['request_id'=>$f->id('trial.interrupted'),
        'input'=>['project_id'=>$other,'trial_id'=>$second]]);
    $f->sql(<<<'SQL'
        CREATE FUNCTION interrupt_trial() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            UPDATE assistant_project SET revoked_at=now() WHERE id=NEW.project_id;
            RETURN NULL;
        END;
        $$
        SQL);
    $f->sql('CREATE TRIGGER interrupt AFTER UPDATE ON assistant_project_trial FOR EACH ROW EXECUTE FUNCTION interrupt_trial()');
    $refuse($change);
    $f->sql('DROP TRIGGER interrupt ON assistant_project_trial');
    $f->sql('DROP FUNCTION interrupt_trial()');
    $f->check(!$f->sql('SELECT enabled FROM assistant_project_trial WHERE id=?',[$second])->fetchColumn()
        && !$f->sql('SELECT 1 FROM assistant_trial_receipt WHERE trial_id=?',[$second])->fetchColumn(),
        'Withdrawal during the transaction rolls back both switch and receipt');
    $publish('withdraw-trial',$target);
    $refuse($request);
    $f->check(count($tool($token,$read)['items'])===2,'Revoking a switch preserves read access');
    $publish('withdraw',$project);
    $f->check(array_column($tool($token,$read)['items'],'id')===[$other],'Withdraw just one project');
    $f->sql("UPDATE assistant_project SET expires_at=now()-interval '1 minute' WHERE id=?",[$other]);
    $f->check($rpc($token,$act,$change)['isError'] && $rpc($token,$read)['isError'], 'Expired offer refused');
    $f->sql('DELETE FROM assistant_project WHERE consent_id=?',[$cloud->delegation]);
})();
