<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\ChatDocument;
use Sowapps\SoHub\Infrastructure\{FilesystemImages,FormFiles};
use Sowapps\SoHub\Protocol\{DocumentPage,Operation};

(static function () use ($f,$redeem,$identify,$tool,$rpc,$send,$call,$write,$store,$deny,$issuer,$client,$changeContent): void {
    $dir = sys_get_temp_dir().'/sohub-document-'.bin2hex(random_bytes(12));
    $before = getenv('SOHUB_IMAGE_DIR');
    mkdir($dir,0700);
    putenv('SOHUB_IMAGE_DIR='.$dir);
    try {
        $token = $redeem(['chat'])['access_token'];
        $assistant = $f->registry->view($identify($token));
        $checkContact = static function (bool $on) use ($call,$assistant,$f) {
            $contacts = $call(Operation::Contacts,['contact_point_id'=>$assistant->source,'sessions'=>'continuous']);
            $point = $contacts['items'][0];
            $f->check($point['id']===$assistant->source && in_array('text.receive.v1',$point['capabilities'],true)
                && in_array('documents.receive.v1',$point['capabilities'],true)===$on,
                'Web contact keeps text and advertises documents only while allowed');
        };
        $checkContact(false);
        $set = static function (bool $on) use ($changeContent,$f,$assistant,$checkContact) {
            $revision = $f->sql('SELECT content_revision FROM assistant_channel WHERE consent_id=?',
                [$assistant->delegation])->fetchColumn();
            $f->check($changeContent($on?'enable-documents':'disable-documents',$revision,$assistant->delegation)===303,
                'Owner changes document consent');
            $checkContact($on);
        };
        $sender = $f->registry->view($f->id('phone'));
        $files = new FormFiles($store,new FilesystemImages());
        $id = $f->id('assistant.document');
        $bytes = str_repeat("\0",DocumentPage::BYTES).'opaque';
        $file = new ChatDocument('test.bin',hash('sha256',$bytes),strlen($bytes));
        $upload = fn ($start,$part) => $store->transaction(fn () =>
            $files->append($sender,$id,$assistant->source,$file,$start,$part));
        $deny(fn () => $upload(0,$bytes));
        $set(true);
        $upload(0,$bytes[0]);
        $set(false);
        $deny(fn () => $upload(1,substr($bytes,1)));
        $set(true);
        $upload(1,substr($bytes,1));
        $input = $send($assistant->source,'Opaque attachment');
        $input['content']['documents'] = [['id'=>$id,'name'=>$file->name,'size'=>$file->size]];
        $message = $call(Operation::Send,$input,202)['id'];
        $op = Operation::Document;
        $params = ['message_id'=>$message,'file_id'=>$id];
        $refused = fn ($args) => $f->check($rpc($token,$op,$args)['isError'],'No document disclosure');
        $refused($params);
        $pending = $tool($token,Operation::Inbox,['scope'=>'all'])['items'][0];
        $tool($token,Operation::Receive,['expected_revision'=>$pending['revision']]
            + $write('document.receipt',['delivery_id'=>$pending['id']]));
        $refused(['message_id'=>$id]+$params);
        $refused(['file_id'=>$message]+$params);
        $first = $tool($token,$op,$params);
        $next = $params+['offset'=>$first['next_offset']];
        $refused($next);
        $refused($next+['sha256'=>hash('sha256','wrong')]);
        $next['sha256'] = $first['sha256'];
        $last = $tool($token,$op,$next);
        $f->check(!isset($last['next_offset']) && $last['size']===strlen($bytes)
            && $first['sha256']===$file->digest && base64_decode($first['data_base64'],true)
                .base64_decode($last['data_base64'],true)===$bytes,'Opaque document recovered across two pages');
        $set(false);
        $rpc($token,$op,$next,400);
        $f->check($tool($token,Operation::Message,['message_id'=>$message])['content']['text']==='Opaque attachment',
            'Text remains readable without document access');
        $issuer->revoke($client,$token);
    } finally {
        putenv($before===false?'SOHUB_IMAGE_DIR':'SOHUB_IMAGE_DIR='.$before);
        foreach (glob($dir.'/*') as $path) unlink($path);
        rmdir($dir);
    }
})();
