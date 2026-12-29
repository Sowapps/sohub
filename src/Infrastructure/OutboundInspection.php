<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use Sowapps\SoHub\Application\{BoundFolderReader, FolderReader, HiddenFolderReader, InspectionInterrupted};

/** The authenticated host connects to the hub. Only the hub sees the journal. */
final class OutboundInspection implements BoundFolderReader, HiddenFolderReader
{
    private const string CONTRACT='inspect.files.v1';
    private bool $used=false;

    /** @param array{string,string,string} $scope Locally selected profile, host and definition. */
    public function __construct(private readonly mixed $stream, private readonly array $scope) {}

    public function matches(string $profile, string $host, string $definition): bool
    {
        return $this->scope===[$profile,$host,$definition];
    }

    private static function binding(array $scope): array
    {
        if (array_keys($scope)!==[0,1,2]) throw new InspectionInterrupted();
        foreach ($scope as $id) {
            if (!is_string($id) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$id)) {
                throw new InspectionInterrupted();
            }
        }
        return [self::CONTRACT,...$scope];
    }

    /** One read at the host. The local adapter owns the root. */
    public static function serve(mixed $stream, array $scope, FolderReader $reader): void
    {
        $channel=new InspectionStream($stream);
        $binding=self::binding($scope);
        $channel->send($binding);
        $request=$channel->receive();
        $hidden=count($request)===5 && $request[4]===true;
        if ((!$hidden && count($request)!==4) || $request[0]!==$binding || !is_string($request[1])
            || !preg_match('/^[a-f0-9]{32}$/D',$request[1]) || !in_array($request[2],['documents','images'],true)
            || !is_bool($request[3])) throw new InspectionInterrupted();
        try {
            if ($hidden && !$reader instanceof HiddenFolderReader) throw new \RuntimeException('Hidden names unavailable');
            $lines=$hidden ? $reader->inspectHidden($request[2],$request[3]) : $reader->inspect($request[2],$request[3]);
        } catch (\RuntimeException) {
            $lines=null;
        }
        $channel->send([$request[1],$lines]);
    }

    public function inspect(string $kind, bool $includeCount): array
    {
        return $this->names($kind,$includeCount,false);
    }

    public function inspectHidden(string $kind, bool $includeCount): array
    {
        return $this->names($kind,$includeCount,true);
    }

    private function names(string $kind, bool $includeCount, bool $hidden): array
    {
        if ($this->used) throw new InspectionInterrupted();
        $this->used=true;
        $channel=new InspectionStream($this->stream);
        $binding=self::binding($this->scope);
        if ($channel->receive()!==$binding) throw new InspectionInterrupted();
        $nonce=bin2hex(random_bytes(16));
        $request=[$binding,$nonce,$kind,$includeCount];
        if ($hidden) $request[]=true;
        $channel->send($request);
        $reply=$channel->receive();
        if (count($reply)!==2 || $reply[0]!==$nonce) throw new InspectionInterrupted();
        $lines=$reply[1];
        if ($lines===null) throw new \RuntimeException('Folder unavailable');
        if (!is_array($lines)) throw new InspectionInterrupted();
        if ($includeCount && array_shift($lines)!=='Files: '.count($lines)) throw new InspectionInterrupted();
        if (count($lines)>1000) throw new InspectionInterrupted();
        $previous='';
        foreach ($lines as $name) {
            if (!is_string($name) || !FolderInspection::accepts($name,$kind,$hidden) || strcmp($previous,$name)>=0) {
                throw new InspectionInterrupted();
            }
            $previous=$name;
        }
        return $reply[1];
    }
}
