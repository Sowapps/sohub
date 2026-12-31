<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Infrastructure\ProjectAgentLauncher;

require dirname(__DIR__).'/vendor/autoload.php';
if (posix_geteuid()===0) throw new LogicException('Run as an unprivileged user');
$root=sys_get_temp_dir().'/agent-launch-'.bin2hex(random_bytes(12));
$file=$root.'/scripts/dev/sohub-start.sh';
if (!mkdir(dirname($file),0700,true)) throw new RuntimeException();
$script=<<<'SH'
#!/bin/bash
# @author Florent HAZARD <f.hazard@sowapps.com>
test "$#" = 0 && test -z "${SOHUB_DSN:-}" && test -z "${TEST_PARENT:-}" || exit 5
printf 'started\n' >> starts
SH;
try {
    file_put_contents($file,$script);
    chmod($file,0700);
    putenv('TEST_PARENT=private');
    $launcher=new ProjectAgentLauncher('profile','north','definition',$root,hash('sha256',$script));
    if (!$launcher->matches('profile','north','definition') || $launcher->matches('profile','south','definition')
        || $launcher->matches('profile','north','replacement') || $launcher->start()!==true
        || file_get_contents($root.'/starts')!=="started\n") throw new LogicException('Fixed launcher failed');
    chmod($file,0777);
    if ($launcher->start()!==false) throw new LogicException('Writable wrapper accepted');
    chmod($file,0700);
    file_put_contents($file,$script."\nexit 3\n");
    if ($launcher->start()!==false || file_get_contents($root.'/starts')!=="started\n") throw new LogicException('Changed wrapper accepted');
    $uncertain=new ProjectAgentLauncher('profile','north','definition',$root,hash_file('sha256',$file));
    if ($uncertain->start()!==null) throw new LogicException('Uncertain start presented as a definite result');
    $contact='86227972-9731-44be-b6b6-4115f6dfbd9c';
    $instance='70ea9cee-16e6-40fb-a20a-020ea91ea420';
    foreach (["$contact $instance"=>true,"$contact invalid"=>false,"$contact $instance extra"=>false] as $line=>$valid) {
        file_put_contents($file,"#!/bin/bash\necho '$line' >&4\n");
        $start=new ProjectAgentLauncher('profile','north','definition',$root,hash_file('sha256',$file));
        $seen=$start->start();
        if ($valid ? !is_object($seen) || $seen->contact!==$contact || $seen->instance!==$instance : $seen!==true) {
            throw new LogicException('Expected only the exact address');
        }
    }
    file_put_contents($file,"#!/bin/bash\nexec sleep 30\n");
    $stuck=new ProjectAgentLauncher('profile','north','definition',$root,hash_file('sha256',$file));
    $before=hrtime(true);
    if ($stuck->start()!==null || hrtime(true)-$before>20_000_000_000) throw new LogicException('Unbounded wrapper');
    echo "Fixed launcher, argument isolation, stale wrapper and uncertain exit checked.\n";
} finally {
    if (is_file($root.'/starts')) unlink($root.'/starts');
    if (is_file($file)) unlink($file);
    rmdir(dirname($file));
    rmdir(dirname($file,2));
    rmdir($root);
}
