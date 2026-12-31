<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

final readonly class ChatDocument extends PrivateUpload
{
    public const string MEDIA = 'application/octet-stream';

    public function __construct(string $name, string $digest, int $size)
    {
        parent::__construct($name,self::MEDIA,$digest,$size);
    }
}
