<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\Fault;

/** Independent of the transport, storage path and any client-provided extension. */
final readonly class FormAttachment
{
    public const int LIMIT = 8388608;
    public const array TYPES = ['image/jpeg','image/webp','image/png','text/plain','application/pdf'];

    public function __construct(public string $name, public string $media, public string $digest, public int $size)
    {
        if (!in_array($media,self::TYPES,true) || $size<1 || $size>self::LIMIT || !preg_match('/^[a-f0-9]{64}$/D',$digest)
            || trim($name)==='' || strlen($name)>200 || !mb_check_encoding($name,'UTF-8')
            || preg_match('~[\\\\/\p{C}]~u',$name) || in_array($name,['.','..'],true)) throw Fault::invalid();
    }

    public function verify(string $bytes): void
    {
        if (strlen($bytes)!==$this->size || hash('sha256',$bytes)!==$this->digest) throw Fault::invalid();
        if ($this->media==='text/plain') {
            if (!mb_check_encoding($bytes,'UTF-8') || str_contains($bytes,"\0")) throw Fault::invalid();
        } elseif ($this->media==='application/pdf') {
            // Opaque download only. Never embed a PDF in the authenticated origin.
            if (!preg_match('/^%PDF-[12]\.\d\b/',$bytes) || !str_ends_with(rtrim($bytes),'%%EOF')) throw Fault::invalid();
        } else {
            $info = @getimagesizefromstring($bytes);
            if (!$info || $info['mime']!==$this->media || $info[0]*$info[1]>20000000
                || (function_exists('imagecreatefromstring') && !@imagecreatefromstring($bytes))) throw Fault::invalid();
        }
    }

    public static function references(array $form, array $answers): array
    {
        $fields = [];
        foreach ($form as $q) if ($q->kind==='file') $fields[$q->id]=true;
        $ids = [];
        foreach ($answers as $a) if (isset($fields[$a->id])) {
            foreach ($a->values as $id) {
                if (isset($ids[$id])) throw Fault::invalid();
                $ids[$id]=true;
            }
        }
        ksort($ids);
        return array_keys($ids);
    }
}
