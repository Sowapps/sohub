<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

// Same sender, recipient and bytes. Only the intended use differs.
$documentHeaders = ['HTTP_X_SOHUB_DOCUMENT'=>'1','HTTP_X_SOHUB_MEDIA'=>'application/octet-stream'] + $headers;
$documentSend = fn (string $target, array $documents, array $extra=[]) => [
    'target'=>['kind'=>'contact_point','id'=>$target],
    'content'=>$text('Review these documents') + ['documents'=>$documents] + $extra,
];
$formAsDocument = ['id'=>$id,'name'=>rawurldecode($headers['HTTP_X_SOHUB_NAME']),'size'=>strlen($bytes)];
$call(Operation::Send,$documentSend($room,[$formAsDocument]),404);
$chatOnly = $f->id('chat.only');
$browser('files/'.$chatOnly,'POST',200,$bytes,$documentHeaders);
$call(Operation::Send,$answers($chatOnly),404);
$browser('files/'.$chatOnly,'DELETE',204);
$call(Operation::Send,$documentSend($room,[['id'=>$chatOnly]+$formAsDocument]),404);

// Start an independent stream so that the old relay must stop exactly at the document.
$documentInstance = $f->id('document.instance');
$documentSession = $call(Operation::Register,['instance'=>$documentInstance,'sharing'=>true,
    'outbound'=>true,'images'=>true]+$registration,bearer:$key);
$recipient = $documentSession['contact_point_id'];
$credential = $documentSession['credential'];
$opaque = "Header\0\xff\n".str_repeat('document ',256)."End\n";
$document = ['id'=>$f->id('chat.document'),'name'=>'État du projet.md','size'=>strlen($opaque)];
$path = 'files/'.$document['id'];
$upload = ['HTTP_X_SOHUB_TARGET'=>$recipient,'HTTP_X_SOHUB_NAME'=>rawurlencode($document['name']),
    'HTTP_X_SOHUB_SIZE'=>$document['size'],'HTTP_X_SOHUB_DIGEST'=>hash('sha256',$opaque)] + $documentHeaders;
foreach (['..','../note','folder\file',"x\n.txt","name\u{202e}.txt",str_repeat('é',101)] as $badName) {
    $browser($path,'POST',400,$opaque,['HTTP_X_SOHUB_NAME'=>rawurlencode($badName)]+$upload);
}
foreach ([0,8388609] as $badSize) {
    $browser($path,'POST',400,$opaque,['HTTP_X_SOHUB_SIZE'=>$badSize]+$upload);
}
$browser($path,'POST',400,$opaque,array_diff_key($upload,['HTTP_X_SOHUB_DOCUMENT'=>1]));
$browser($path,'POST',400,$opaque,['HTTP_X_SOHUB_DIGEST'=>str_repeat('0',64)]+$upload);
$browser($path,'POST',200,substr($opaque,0,9),$upload);
$call(Operation::Send,$documentSend($recipient,[$document]),404);
$browser($path,'POST',200,substr($opaque,9),['HTTP_X_SOHUB_OFFSET'=>9]+$upload);
$f->check($browser($path,'GET',200)===$opaque,'Opaque bytes survive upload and resume');
$browser($path,'GET',404,who:'other');
$f->check($readFile($document['id'],$credential)->getStatusCode()===404,'No session access before sending');
$call(Operation::Send,$documentSend($room,[$document]),404);
foreach ([['name'=>'changed.md'],['size'=>1]] as $changedMetadata) {
    $call(Operation::Send,$documentSend($recipient,[$changedMetadata+$document]),404);
}
foreach ([['name'=>'..'],['size'=>0],['size'=>8388609],['path'=>'unknown']] as $invalidMetadata) {
    $call(Operation::Send,$documentSend($recipient,[$invalidMetadata+$document]),400);
}
$call(Operation::Send,$documentSend($recipient,[$document,$document]),400);
$call(Operation::Send,$documentSend($recipient,[$document],['images'=>[$document['id']]]),400);

// Only reference binding is needed for images. Their byte transport has its own fixture.
$photos = [];
foreach (range(1,3) as $index) {
    $photo = $photos[] = $f->id('document.image.'.$index);
    $f->sql('INSERT INTO message_image
        (id,organization_id,source_id,target_id,instance_id,storage_id,size_bytes,digest,received,media)
        VALUES (?,?,?,?,?,gen_random_uuid(),1,?,1,?)',
        [$photo,$f->id('home'),$phonePoint,$recipient,$documentInstance,hash('sha256','x'),'image/png']);
}
$missingPhoto = $f->id('document.missing.image');
$call(Operation::Send,$documentSend($recipient,[$document],['images'=>[...$photos,$missingPhoto]]),400);
$call(Operation::Send,$documentSend($recipient,[$document],['images'=>[$missingPhoto]]),404);
$f->check(!$f->sql('SELECT reference_id FROM form_file WHERE id=?',[$document['id']])->fetchColumn(),
    'An invalid image rolls back the document binding');
$beforeDocument = $call(Operation::Send,['target'=>['kind'=>'contact_point','id'=>$recipient],
    'content'=>$text('First in the stream')],202);
$mixed = $documentSend($recipient,[$document],['images'=>$photos]);
$requestId = $f->id('chat.document.request');
$sentDocument = $call(Operation::Send,$mixed,202,request:$requestId);
$f->check($call(Operation::Send,$mixed,200,request:$requestId)===$sentDocument,'Replay returns the original receipt');
$changedIntent = $mixed;
$changedIntent['content']['documents'][0]['name']='other.md';
$call(Operation::Send,$changedIntent,409,request:$requestId);
$call(Operation::Send,$mixed,404);
$browser($path,'DELETE',403);

$reserveDocument = fn (array $sent, array $options=[], int $status=202) => $effect(Operation::Dispatch,
    ['delivery_id'=>$sent['deliveries'][0]['id'],'instance'=>$documentInstance,'batch_limit'=>5]+$options,
    $sent['deliveries'][0]['revision'],$key,$status);
$transmit = fn (array $attempt) => $effect(Operation::Acknowledge, ['delivery_id'=>$attempt['id'],
    'attempt_id'=>$attempt['attempt_id'],'evidence'=>'transmitted'],$attempt['revision'],$key);
$oldBatch = $reserveDocument($beforeDocument);
$f->check(!isset($oldBatch['following']),'An old relay cannot consume a document behind plain text');
$transmit($oldBatch);
$offerById = array_column($call(Operation::Poll,[],bearer:$key)['items'],null,'id');
$f->check($offerById[$sentDocument['deliveries'][0]['id']]['documents']===true,'Relay can discover support');
$reserveDocument($sentDocument,[],409);
$claimedDocument = $reserveDocument($sentDocument,['documents'=>true]);
$f->check($claimedDocument['message_id']===$sentDocument['id'] && $claimedDocument['content']['documents']==[$document]
    && $claimedDocument['content']['images']===$photos,'Upgraded relay receives all four references in order');
$transmit($claimedDocument);

$parentHeaders = ['HTTP_X_SOHUB_ANSWER'=>$sentDocument['id']];
$download = fn (array $fields=[]) => $readFile($document['id'],$credential,$fields+$parentHeaders);
$full = $download();
$f->check($full->getStatusCode()===200 && $full->getContent()===$opaque
    && $full->headers->get('X-SoHub-Answer')===$sentDocument['id']
    && $full->headers->get('X-SoHub-Name')===$upload['HTTP_X_SOHUB_NAME']
    && $full->headers->get('X-SoHub-Size')===(string)$document['size']
    && $full->headers->get('X-SoHub-Digest')===$upload['HTTP_X_SOHUB_DIGEST']
    && $full->headers->get('Content-Type')==='application/octet-stream'
    && str_starts_with($full->headers->get('Content-Disposition'),'attachment;')
    && $full->headers->get('X-Content-Type-Options')==='nosniff','Original recipient reads exact inert bytes');
$remaining = ['HTTP_X_SOHUB_OFFSET'=>'9','HTTP_X_SOHUB_DIGEST'=>$upload['HTTP_X_SOHUB_DIGEST']];
$f->check($readFile($document['id'],$credential)->getStatusCode()===404
    && $readFile($document['id'],$credential,$remaining)->getStatusCode()===404,
    'A document UUID alone never authorizes a session read or resume');
$f->check($download($remaining)->getContent()===substr($opaque,9)
    && $download(['HTTP_X_SOHUB_ANSWER'=>$beforeDocument['id']]+$remaining)->getStatusCode()===404
    && $download(['HTTP_X_SOHUB_DIGEST'=>str_repeat('0',64)]+$remaining)->getStatusCode()===400
    && $readFile($document['id'],$enabled['credential'],$parentHeaders)->getStatusCode()===404,
    'Read and resume require the exact original message, recipient and digest');
$f->sql('DELETE FROM allowed_contact WHERE context_id=? AND contact_id=?',[$f->id('phone'),$recipient]);
$f->check($download()->getStatusCode()===404 && $download($remaining)->getStatusCode()===404,
    'Withdrawing sender access stops full and resumed reads');
$f->sql('INSERT INTO allowed_contact VALUES (?,?,?)',[$f->id('home'),$f->id('phone'),$recipient]);
$f->check($download()->getStatusCode()===200,'Original grant restored');
$f->sql('UPDATE form_file SET expires_at=now() WHERE id=?',[$document['id']]);
$f->check($download()->getStatusCode()===404,'Expired chat document is unavailable');
$browser($path,'GET',404);
