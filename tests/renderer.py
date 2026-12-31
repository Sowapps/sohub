#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Render failures must neither block a relay pass nor require restarting the relay."""
import subprocess
import tempfile
from pathlib import Path
import shutil
from concurrent.futures import ThreadPoolExecutor

with tempfile.TemporaryDirectory() as root:
    work = Path(root)
    (work/'src/Link').mkdir(parents=True)
    (work/'scripts').mkdir()
    shutil.copy('src/Protocol/CaptureClaim.php',work)
    for name in ('CaptureAvailability', 'PaneImage', 'PaneRender', 'RenderBudget'):
        shutil.copy(f'src/Link/{name}.php', work/'src/Link')
    (work/'scripts/snapshot.py').write_text('''# @author Florent HAZARD <f.hazard@sowapps.com>
import time, pathlib, sys
if pathlib.Path('slow').exists(): time.sleep(8)
if pathlib.Path('fail').exists(): sys.exit(1)
if pathlib.Path('diagnostic').exists():
    with open('starts', 'a') as log: log.write('1')
    time.sleep(2.2)
''' + Path('scripts/snapshot.py').read_text())
    subprocess.run(['php','-d','zend.assertions=1','-d','assert.exception=1'], cwd=work,check=True,input=r'''<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
require 'src/Link/PaneRender.php';
require 'src/Link/RenderBudget.php';
require 'CaptureClaim.php';
use Sowapps\SoHub\Protocol\CaptureClaim;
require 'src/Link/CaptureAvailability.php';
$id='00000000-0000-4000-8000-000000000001';
$wire = fn(string $value) => 'SoHub-Capture-Window: '.$value;
$window = $wire($id.'/10/24500');
$ten = CaptureClaim::fromHeaders($id,[$window]);
assert($ten->window()===$id.'/10/24500');
assert(!CaptureClaim::fromHeaders($id,[$window,$window]));
foreach ([$id.'/3/20000',$id.'/60/30001',$id.'/1/-1',$id.'/1/5x',str_repeat('b',36).'/1/1'] as $bad) {
    assert(!CaptureClaim::fromHeaders($id,[$wire($bad)]));
}
$budget=new Sowapps\SoHub\Link\RenderBudget();
foreach (['auto/'.$id,$id] as $legacy) {
    $old=CaptureClaim::fromHeaders($legacy,[]);
    assert($budget->allowance($old,0)===2000 && $old->window()===null);
}
assert($budget->allowance($ten,0)===5000);
assert($budget->allowance($ten,16000)===1500);
$budget->timedOut(1500);
assert($budget->allowance($ten,17500)===0 && $budget->allowance($ten,0)===5000);
$budget->timedOut(5000);
assert($budget->allowance($ten,0)===8000);
for ($i=0;$i<30;++$i) $budget->completed(100);
assert($budget->allowance($ten,0)===2500);
foreach ([1=>750,2=>1000,5=>2500,10=>5000,20=>8000,30=>8000,60=>8000] as $period=>$ms) {
    assert($budget->allowance(new CaptureClaim($id,$period,30000),0)===$ms);
}
echo "Timing extension, compatibility, bounded feedback and expiry passed.\n";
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
$cap->request(new CaptureClaim('lost'),"8\nBroken",8,hrtime(true));
assert($run(8)===null && !$cap->available());
unlink('fail');
assert($run(10)===null && $cap->available());
$cap->request(new CaptureClaim('late',10,7500),"8\nLate",11,hrtime(true)-1_000_000_000);
assert(!$cap->rendering() && $cap->available());
$cap->request(new CaptureClaim('fresh',10,29999),"80\n".str_repeat("New frame!\n",70),11,hrtime(true));
$cap->request(new CaptureClaim('overlap'),"8\nOld",11,hrtime(true));
[$id,$png]=$run(11);
assert($id==='fresh' && str_starts_with($png,"\x89PNG") && strlen($png)>8192);
assert($run(12)===null && count($events)===4);
// Overlap two independent relays without extending their legacy ticket budget.
$peer=new Sowapps\SoHub\Link\CaptureAvailability(static function(){});
do {
    $peer->refreshCaptureAvailability(12);
    usleep(5000);
} while ($peer->rendering());
assert($peer->available());
$frames=[];
$relays=['first'=>$cap,'second'=>$peer];
foreach ($relays as $key=>$relay) {
    $relay->request(new CaptureClaim($key),"80\n".str_repeat("$key\n",24),13,hrtime(true));
    assert($relay->rendering());
}
do {
    foreach ($relays as $key=>$relay) {
        if ($relay->rendering()) $frames[$key]=$relay->refreshCaptureAvailability(13);
    }
    usleep(5000);
} while ($cap->rendering() || $peer->rendering());
foreach ($relays as $key=>$relay) {
    assert($frames[$key][0]===$key && str_starts_with($frames[$key][1],"\x89PNG"));
}
assert($frames['first'][1]!==$frames['second'][1]);
echo "Renderer timeout, backoff, single incident and fresh PNG passed.\n";
''', text=True, timeout=12)

    # Concurrent diagnostics on separate panes. Stall startup past the ticket
    # budget and withdraw access to one pane during its single render.
    (work/'diagnostic').touch()
    (work/'diagnostic.php').write_text(r'''<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
namespace Sowapps\SoHub\Link;
require 'src/Link/PaneImage.php';
require 'src/Link/PaneRender.php';
final class NativeTranscript
{
    public int $checks = 0;
    public readonly self $editor;
    public function __construct(private bool $withdraw) { $this->editor = $this; }
    public function verify(): void { ++$this->checks; }
    public function readable(): bool { return !$this->withdraw || $this->checks < 2; }
    public function liveFrame(&$columns): array
    {
        $columns = 180;
        return [str_repeat(str_repeat("Screen ",25)."\n",55)];
    }
}
$withdraw = $argv[1] === 'withdraw';
$log = new NativeTranscript($withdraw);
$png = PaneImage::snapshot($log);
assert($log->checks === 2);
assert($withdraw ? $png === null : str_starts_with($png,"\x89PNG"));
''')

    def diagnostic(action):
        subprocess.run(['php','-d','zend.assertions=1','-d','assert.exception=1','diagnostic.php',action],
                       cwd=work,check=True,timeout=10)

    with ThreadPoolExecutor(max_workers=2) as workers:
        list(workers.map(diagnostic, ['keep','withdraw']))
    assert (work/'starts').read_text() == '11'
    print('Concurrent local diagnostics, delayed startup, access withdrawal and single render passed.')
