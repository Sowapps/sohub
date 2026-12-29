#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Render failures must neither block a relay pass nor require restarting the relay."""
import subprocess
import tempfile
from pathlib import Path
import shutil

with tempfile.TemporaryDirectory() as root:
    work = Path(root)
    (work/'src/Link').mkdir(parents=True)
    (work/'scripts').mkdir()
    for name in ('CaptureAvailability', 'PaneRender'):
        shutil.copy(f'src/Link/{name}.php', work/'src/Link')
    (work/'scripts/snapshot.py').write_text('''# @author Florent HAZARD <f.hazard@sowapps.com>
import time, pathlib, sys
if pathlib.Path('slow').exists(): time.sleep(8)
if pathlib.Path('fail').exists(): sys.exit(1)
''' + Path('scripts/snapshot.py').read_text())
    subprocess.run(['php','-d','zend.assertions=1','-d','assert.exception=1'], cwd=work,check=True,input=r'''<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
require 'src/Link/PaneRender.php';
require 'src/Link/CaptureAvailability.php';
$events=[];
$cap=new Sowapps\SoHub\Link\CaptureAvailability(function($why,$wait)use(&$events){$events[]=[$why,$wait];});
$run=function($time)use($cap){
    $passes=0;
    do {
        $start=hrtime(true);
        $result=$cap->refreshCaptureAvailability($time);
        assert(hrtime(true)-$start<500_000_000);
        assert(++$passes<700);
        usleep(5000);
    } while($cap->rendering());
    return $result;
};
$late=new Sowapps\SoHub\Link\PaneRender(null);
$old=new Sowapps\SoHub\Link\PaneRender("8\nLate");
$old->poll();
usleep(300000);
touch('slow');
assert($run(0)===null && !$cap->available());
try { $late->poll(); assert(false); }
catch (RuntimeException $error) { assert($error->getMessage()==='timeout'); }
unset($late);
try { $old->poll(); assert(false); }
catch (RuntimeException $error) { assert($error->getMessage()==='timeout'); }
unset($old);
unlink('slow');
assert($events===[['timeout',2]]);
touch('fail');
$run(2);
unlink('fail');
$run(6);
assert(!$cap->available() && count($events)===1);
$run(7);
assert($cap->available() && $events[1]===['ready',0]);
touch('fail');
$cap->request('lost',"8\nBroken",8);
assert($run(8)===null && !$cap->available());
unlink('fail');
assert($run(10)===null && $cap->available());
$cap->request('fresh',"80\n".str_repeat("New frame!\n",70),11);
$cap->request('overlap',"8\nOld",11);
[$id,$png]=$run(11);
assert($id==='fresh' && str_starts_with($png,"\x89PNG") && strlen($png)>8192);
assert($run(12)===null && count($events)===4);
echo "Renderer timeout, backoff, single incident and fresh PNG passed.\n";
''', text=True, timeout=12)
