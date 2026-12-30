<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\{Context, DeviceGuides, GuideChoices, SowappsGuides};
use Sowapps\SoHub\Protocol\{Fault, Operation};

require_once dirname(__DIR__).'/vendor/autoload.php';

$store = new class implements GuideChoices {
    public array $rows = [];
    public int $opens = 0;
    public function open(Context $caller, string $device): array
    {
        ++$this->opens;
        if (!in_array($device, ['phone','laptop'], true)) throw Fault::hidden();
        return ['current'=>$caller->source === $device, 'choices'=>$this->rows[$device] ?? []];
    }
    public function save(string $device, string $module, int $previous, string $decision, int $version, ?int $active): void
    {
        $this->rows[$device][$module] = compact('version','decision') + ['active_version'=>$active,'revision'=>$previous+1];
    }
};
$service = new DeviceGuides($store);
$caller = static fn (?string $source='phone', string $channel='phone', ?string $represented=null,
    ?string $delegation=null, array $rights=[Operation::Devices]) =>
    new Context('id','workspace','person',$represented,'client','session',$delegation,$source,$channel,$rights);
$read = static fn (Context $who, string $device='phone', ?stdClass $change=null) =>
    array_column($service->view($who, $device, $change)['items'], null, 'module');
$change = static fn (string $decision, int $revision=0, int $version=2, string $module='plans') =>
    (object)['module'=>$module,'decision'=>$decision,'version'=>$version,'expected_revision'=>$revision];
$reject = static function (int $status, Closure $test) use ($store): void {
    $rows = $store->rows;
    try {
        $test();
        throw new RuntimeException("Expected $status");
    } catch (Fault $error) {
        if ($error->status !== $status || $rows !== $store->rows) throw $error;
    }
};
foreach ([$caller(null),$caller(channel:'assistant'),$caller(represented:'other'),$caller(delegation:'token'),
    $caller(rights:[])] as $context) {
    $reject(403, fn ()=>$read($context));
}
if ($store->opens) throw new RuntimeException('Scope must be checked before opening a device.');
$phone = $caller();
$laptop = $caller('laptop','web');
$reject(404, fn ()=>$read($phone, 'foreign'));
$reject(400, fn ()=>$read($phone, 'phone', $change('run')));
$reject(400, fn ()=>$read($phone, 'phone', $change('adopt', module:'unknown')));
$reject(403, fn ()=>$read($phone, 'phone', $change('recommend')));
$reject(403, fn ()=>$read($laptop, 'phone', $change('adopt')));
$reject(409, fn ()=>$read($phone, 'phone', $change('adopt', version:1)));
$offer = $read($laptop, 'phone', $change('recommend'));
if ($offer['plans']['active_version'] || $offer['plans']['actions'] || $offer['plans']['revision'] !== 1) {
    throw new RuntimeException('Recommendation is separate from adoption.');
}
$reject(409, fn ()=>$read($phone, 'phone', $change('adopt')));
$read($phone, 'phone', $change('decline', 1));
$reject(409, fn ()=>$read($laptop, 'phone', $change('recommend', 2)));
$accepted = $read($phone, 'phone', $change('adopt', 2));
if (array_filter(array_column($accepted, 'active_version', 'module')) !== ['plans'=>2]
    || $read($laptop, 'laptop')['plans']['active_version'] || $accepted['night']['revision'] !== 0) {
    throw new RuntimeException('Plan format is independent of night commands and of the other device.');
}
$read($phone, 'phone', $change('withdraw', 3));
$reject(409, fn ()=>$read($phone, 'phone', $change('adopt')));
if ($read($phone)['plans']['active_version'] !== null) throw new RuntimeException('Withdrawal must persist.');

// Previous catalog and a newly recommended edition.
$store->rows['phone']['plans'] = ['version'=>1,'revision'=>7,'active_version'=>1,'decision'=>'adopt'];
$read($laptop, 'phone', $change('recommend', 7));
$declined = $read($phone, 'phone', $change('decline', 8))['plans'];
if ($declined['active_version'] !== 1 || $declined['active_text'] !== SowappsGuides::selected(['plans'=>1])[0]['text']
    || $declined['active_text'] === $declined['text'] || SowappsGuides::selected(['plans'=>999])) {
    throw new RuntimeException('A declined update must preserve the exact selected edition.');
}
$updated = $read($phone, 'phone', $change('adopt', 9));
if ($updated['plans']['active_version'] !== 2) throw new RuntimeException('Explicit update missing.');
echo "Device guides, recipient decisions, updates and refusals passed\n";
