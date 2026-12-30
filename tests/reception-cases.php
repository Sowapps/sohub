<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\ReceptionPolicy;

require_once __DIR__.'/../vendor/autoload.php';

// Export real defaults and decisions instead of hand-maintaining a second table of expected values.
$defaults = ReceptionPolicy::defaults();
$cases = [];
foreach (ReceptionPolicy::KINDS as $kind) {
    $supported = $kind === 'form_file' ? ['file','inline','reference'] : ['inline','file','reference'];
    foreach (ReceptionPolicy::MODES as $mode) {
        foreach ([0,32,33] as $bytes) {
            $base = $kind === 'code' ? 'text' : $kind;
            $settings = [$base.'_limit'=>32,$base=>$mode,$base.'_large'=>'reference'] + $defaults;
            $cases[] = [$settings,ReceptionPolicy::explain($settings,$kind,$bytes,$supported)];
        }
    }
}
$classifications = [];
foreach (["~~~php\na();\n~~~", "~~~\na\n~~~\nwords\n~~~\nb\n~~~", "\n```\r\ncode\r\n``` ", "~~~"] as $sample) {
    $classifications[$sample] = ReceptionPolicy::kind($sample);
}
echo json_encode(compact('cases','defaults','classifications'), JSON_THROW_ON_ERROR);
