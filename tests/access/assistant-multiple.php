<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

$grant('phone',Operation::Configure);
$manage = fn (?array $change=null) => $f->registry->dialogues($f->id('phone'),
    $change===null ? null : (object)$change);
$approval = function ($source,$target) use ($manage) {
    $options = array_column($manage()['assistants'],'revision','id');
    return ['action'=>'allow_assistant','first'=>$source,'second'=>$target,'revision'=>$options[$source]];
};
$choice = $approval($context->source,$peer);
$deny(fn ()=>$manage(['action'=>'allow','first'=>$context->source,'second'=>$peer]));
$deny(fn ()=>$manage(['second'=>$f->id('other.point')]+$choice));
$granted = $manage($choice)['items'];
$f->check(count($granted)===1 && $granted[0]['first']===$context->source
    && $granted[0]['second']===$peer && in_array(Operation::PeerSend,$f->registry->view($id)->operations,true),
    'Phone authorizes one exact pair without replacing the personal token');
$manage(['action'=>'revoke','dialogue_id'=>$granted[0]['id']]);
$deny(fn ()=>$manage($choice));
$f->check(!in_array(Operation::Peers,$f->registry->view($id)->operations,true)
    && $f->registry->view($id)->source===$context->source,'Old screen cannot undo withdrawal');
