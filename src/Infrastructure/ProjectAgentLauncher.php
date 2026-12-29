<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure;

use Sowapps\SoHub\Application\AgentLauncher;

/** Only the local installation supplies a project and a reviewed, no-argument wrapper. */
final readonly class ProjectAgentLauncher implements AgentLauncher
{
    public function __construct(private string $profile, private string $host, private string $definition,
        private string $root, private string $digest) {}

    public function matches(string $profile, string $host, string $definition): bool
    {
        return [$this->profile,$this->host,$this->definition]===[$profile,$host,$definition];
    }

    public function start(): ?bool
    {
        $uid=posix_geteuid();
        $owner=posix_getpwuid($uid);
        if (!$uid || !$owner || !$this->root || $this->root==='/' || !preg_match('/^[a-f0-9]{64}$/D',$this->digest)) return false;
        $file=$this->root.'/scripts/dev/sohub-start.sh';
        clearstatcache(true);
        foreach ([$this->root,dirname($file,2),dirname($file),$file] as $path) {
            if (realpath($path)!==$path || fileowner($path)!==$uid || (fileperms($path)&0022)!==0) return false;
        }
        if (!is_file($file) || !is_readable($file) || !is_executable($file) || !($stream=@fopen($file,'rb'))) return false;
        try {
            $stat=fstat($stream);
            if (!$stat || $stat['nlink']!==1 || $stat['size']<1 || $stat['size']>262144) return false;
            $script=stream_get_contents($stream,262145);
            if (!$script || !hash_equals($this->digest,hash('sha256',$script))) return false;
            // Execute exactly the checked bytes. Do not pass database settings, stdin or request data.
            $source=fopen('php://temp','w+b');
            if (!$source || fwrite($source,$script)!==strlen($script) || !rewind($source)) return false;
            $process=@proc_open(['/bin/bash','--noprofile','--norc','/proc/self/fd/3'],
                [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w'],3=>$source],
                $pipes,$this->root,['HOME'=>$owner['dir'],'PATH'=>'/usr/local/bin:/usr/bin:/bin']);
            fclose($source);
            if (!$process) return false;
            // The approved wrapper returns after starting the agent. A missing
            // acknowledgement cannot authorize another start on any host.
            $deadline=hrtime(true)+10_000_000_000;
            do {
                $state=proc_get_status($process);
                if (!$state['running']) {
                    proc_close($process);
                    return $state['exitcode']===0 ? true : null;
                }
                usleep(50000);
            } while (hrtime(true)<$deadline);
            proc_terminate($process,9);
            proc_close($process);
            return null;
        } finally {
            fclose($stream);
        }
    }
}
