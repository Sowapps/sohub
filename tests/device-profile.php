<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\{Context, DeviceProfiles, DeviceReport};
use Sowapps\SoHub\Protocol\{Contract, DeviceProfile, Fault, Operation};

require_once dirname(__DIR__).'/vendor/autoload.php';

$storage = new class implements DeviceProfiles {
    public array $calls = [];
    public bool $revoked = false;
    public function replace(Context $caller, stdClass $report): void
    {
        if ($this->revoked) throw Fault::denied();
        $this->calls[] = [$caller->source, $report];
    }
};
$service = new DeviceReport($storage);
$viewer = static fn (?string $source = 'current', string $channel = 'phone', ?string $represented = null,
    ?string $delegation = null, array $rights = [Operation::Devices]) =>
    new Context('id','workspace','person',$represented,'client','session',$delegation,$source,$channel,$rights);
$report = ['client'=>'android','system'=>'Android 15','model'=>'Test model','web_version'=>'v1.2.0-r28',
    'apk_version'=>'v1.2.0-r27','capabilities'=>['microphone','push'],'notifications'=>'granted'];
$minimal = ['client'=>'browser','web_version'=>'v1.0.0','capabilities'=>[],'notifications'=>'unknown'];
$service->sync($viewer(), (object) $report);
$service->sync($viewer(channel:'web'), (object) $minimal);
if ($storage->calls != [['current',(object) $report],['current',(object) $minimal]]) {
    throw new RuntimeException('Each report replaces the previous one for this source only');
}
Contract::declaration(DeviceProfile::schema(), (object) ($report + [
    'synced_at'=>'2026-12-28T15:00:00Z','push_registered'=>false]));
$refuse = static function (Context $caller, array $report, int $status) use ($service): void {
    try {
        $service->sync($caller, (object) $report);
        throw new RuntimeException('Unexpected profile acceptance');
    } catch (Fault $error) {
        if ($error->status !== $status) throw $error;
    }
};
foreach ([$viewer(null), $viewer(channel:'mcp'), $viewer(represented:'another'), $viewer(delegation:'delegate'),
          $viewer(rights:[])] as $caller) {
    $refuse($caller, $report, 403);
}
foreach ([['device_id'=>'another'],['user_agent'=>'full'],['push_registered'=>true],['synced_at'=>'yesterday'],
          ['capabilities'=>['push','push']],['capabilities'=>['execute']],['notifications'=>'enabled'],
          ['apk_version'=>'1.2'],['system'=>'Android 15; browser'],['model'=>"other\nfield"],['model'=>str_repeat('a',65)],
          ['client'=>'browser'],['web_version'=>'v1.2.3-r4 ']] as $bad) {
    $refuse($viewer(), $bad + $report, 400);
}
$storage->revoked = true;
$refuse($viewer(), $report, 403);
if (count($storage->calls) !== 2) throw new RuntimeException('A refused write reached storage');
echo "Device profile port, known and unknown fields and refusals passed\n";
