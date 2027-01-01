<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\HttpFoundation\Request;

// Two agents with the same label. The consent must identify the exact contact.
$temporary = $call(Operation::Register, ['name'=>'Test peer','valid_until'=>$until,
    'sharing'=>true,'outbound'=>true,'thread_key'=>hash('sha256','temporary'),
    'instance'=>$f->id('temporary.agent')], bearer:$key);
$prior = $temporary['contact_point_id'];
$trialCallback = $callback.'2';
$trialClient = $registration->register($trialCallback,$org,$phone,$prior);
$trial = ['client_id'=>$trialClient,'redirect_uri'=>$trialCallback] + $form;
$trialUrl = '/authorize?'.http_build_query($trial);
$trialPost = fn (array $selection) => $site->handle(Request::create($trialUrl,'POST',
    $selection + ['action'=>'allow','account_view'=>$session,'organization'=>$org,'tools'=>['chat','peer']],
    ['__Host-account'=>$login],server:['HTTP_ORIGIN'=>$issuer->origin]));
$trialExchange = fn ($code) => $issuer->exchange(['client_id'=>$trialClient,'redirect_uri'=>$trialCallback,
    'grant_type'=>'authorization_code','resource'=>$resource,'code'=>$code,'code_verifier'=>$verifier]);
$pin = fn () => $registration->replacePeer($trialClient,$prior,$peer);
$deny($pin);
$ordinary = $trialExchange($issuer->authorize($login,$trial,$org,['chat']));
$waiting = $issuer->authorize($login,$trial,$org,['chat','peer'],$prior);
$call(Operation::End,['instance'=>$f->id('temporary.agent'),'contact_point_id'=>$prior],bearer:$key);
$f->check($registration->peerStatus($trialClient)===['peer_id'=>$prior,'ended'=>true], 'Explicitly retired');
$deny($pin);
$f->sql("UPDATE authorization_code SET deadline=now()-interval '1 second' WHERE digest=?", [hash('sha256',$waiting)]);
$deny(fn () => $registration->replacePeer($trialClient,$prior,$f->id('other.point')));
$deny(fn () => $registration->replacePeer($trialClient,$phone,$peer));
$pin();
$deny($pin);
$deny(fn () => $trialExchange($waiting));
$f->check($registration->peerStatus($trialClient)===['peer_id'=>$peer,'ended'=>false]
    && !in_array(Operation::Peers,$f->registry->visible($identify($ordinary['access_token'])),true),
    'The new offer preserves a personal token without adding rights');
$trialPage = $site->handle(Request::create($trialUrl,cookies:['__Host-account'=>$login]))->getContent();
$f->check(str_contains($trialPage,'name="peer_id" value="'.$peer.'"')
    && $trialPost([])->getStatusCode()===403 && $trialPost(['peer_id'=>$prior])->getStatusCode()===403,
    'No missing or stale peer form');
$freshPair = $trialPost(['peer_id'=>$peer]);
$f->check($freshPair->getStatusCode()===303, 'Browser approves the new peer');
parse_str(parse_url($freshPair->headers->get('Location'),PHP_URL_QUERY),$trialRedirect);
$selected = $trialExchange($trialRedirect['code']);
$pairedToken = $selected['access_token'];
$peerItems = $tool($pairedToken,Operation::Peers)['items'];
$f->check(count($peerItems)===1 && $peerItems[0]['peer_id']===$peer, 'One exact replacement');
$f->check($rpc($pairedToken,Operation::PeerSend,$write('other.pair',['dialogue_id'=>$dialogue,'text'=>'GO']))['isError'],
    'No access to another dialogue even with the same remote participant');
$f->check($tool($pairedToken,Operation::Peers,['dialogue_id'=>$peerItems[0]['id']])['messages']===[],
    'New consent starts with an empty private thread');
$issuer->revoke($trialClient,$selected['refresh_token']);
$issuer->revoke($trialClient,$ordinary['refresh_token']);
