<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\{Document, Fault};

/** Shared byte integrity. Forms additionally enforce their own media policy. */
abstract readonly class PrivateUpload
{
    public const int LIMIT = Document::LIMIT;

    public function __construct(public string $name, public string $media, public string $digest, public int $size)
    {
        Document::metadata($name,$size);
        if (!preg_match('/^[a-f0-9]{64}$/D',$digest)) throw Fault::invalid();
    }

    public function verify(string $bytes): void
    {
        if (strlen($bytes)!==$this->size || hash('sha256',$bytes)!==$this->digest) throw Fault::invalid();
    }
}
