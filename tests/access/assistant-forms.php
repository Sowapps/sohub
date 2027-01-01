<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

(static function () use ($f,$redeem,$identify,$tool,$rpc,$send,$call,$write,$phone,$expireTrial): void {
    $token=$redeem(['chat'])['access_token'];
    $actor=$f->registry->view($identify($token));
    $permit=fn ($on)=>$f->sql('UPDATE assistant_channel SET forms_allowed=?::boolean WHERE consent_id=?',
        [$on?'true':'false',$actor->delegation]);
    $ask=static function ($version) use ($write,$send,$phone) {
        $input=$send($phone,'Ready?');
        $input['content']['form']=[['id'=>'decision','kind'=>'single','required'=>true,'options'=>['GO'],
            'label'=>'Plan Dialogue · version '.$version,'plan'=>['key'=>'Dialogue','version'=>$version,
                'title'=>'Review','progress'=>'0 % → 100 %','duration'=>'10 min',
                'lots'=>[['name'=>'Check','result'=>'Receipt','duration'=>'10 min']]]]];
        return $write('proposal.'.$version,$input);
    };
    $f->check($rpc($token,Operation::Send,$ask(1))['isError'],'No form on text consent');
    $permit(true);
    $present=static function ($input) use ($token,$actor,$tool,$call) {
        $card=$tool($token,Operation::Send,$input);
        $queue=$call(Operation::Inbox,['contact_point_id'=>$actor->source])['items'];
        $entry=array_column($queue,null,'message_id')[$card['id']];
        $call(Operation::Receive,['delivery_id'=>$entry['id']],revision:$entry['revision']);
        return $card['id'];
    };
    $go=fn ($id,$n)=>['in_reply_to'=>$id,'content'=>['type'=>'text','version'=>1,
        'text'=>'Plan Dialogue · version '.$n.': "GO"','answers'=>[['id'=>'decision','values'=>['GO']]]]];
    $stale=$present($ask(1));
    $current=$present($ask(2));
    $call(Operation::Send,$go($stale,1),409);
    $decision=$go($current,2);
    $f->check($rpc($token,Operation::Send,$write('self.approve',$decision))['isError'],'No assistant approval');
    $answer=$call(Operation::Send,$decision,202);
    $call(Operation::Send,$decision,409);
    $entry=$tool($token,Operation::Inbox,['scope'=>'all'])['items'][0];
    $tool($token,Operation::Receive,['expected_revision'=>$entry['revision']]
        +$write('decision.receipt',['delivery_id'=>$entry['id']]));
    $read=$tool($token,Operation::Message,['message_id'=>$answer['id']]);
    $f->check($read['in_reply_to']===$current && $read['content']['answers']===$decision['content']['answers'],
        'One exact structured response');
    $old=$present($ask(3));
    $expireTrial($old);
    $call(Operation::Send,$go($old,3),410);
    $question=$ask(4);
    $question['input']=['in_reply_to'=>$answer['id'],'content'=>['type'=>'text','version'=>1,'text'=>'Confirm',
        'caption'=>true,'parts'=>['interaction'],'form'=>[['id'=>'name','kind'=>'text','required'=>true,'label'=>'Name']]]];
    $linked=$present($question);
    $tool($token,Operation::Resolve,$write('withdraw.question',['message_id'=>$linked,'resolution'=>'closed']));
    $latest=$present($ask(5));
    $permit(false);
    $call(Operation::Send,$go($latest,5),409);
    $f->check($rpc($token,Operation::Send,$ask(6))['isError'],'Withdrawal immediately disables new cards');
})();
