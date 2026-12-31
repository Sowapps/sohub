<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\PaneRender;

require_once __DIR__.'/CaptureMetrics.php';
// Model two concurrent renderers. Only the authorized frame enters the disposable database.
(function () use ($f,$db,$timed,$claim,$store,$relay,$access,$host,$take,$viewer): void {
    $total = $frames = [];
    $grid = CaptureMetrics::grid();
    CaptureMetrics::begin($db);
    try {
        for ($i=0; $i<10; ++$i) {
            $start = hrtime(true);
            $key = json_decode($timed('10')->getContent(),true,8,JSON_THROW_ON_ERROR)['ticket'];
            $offer = $claim();
            $f->check($offer?->ticket===$key && $offer->period===10,'Exactly the requested capture');
            $at = hrtime(true);
            $jobs = [new PaneRender($grid), new PaneRender($grid)];
            while ($jobs) {
                foreach ($jobs as $index=>$job) {
                    if (($frame=$job->poll())===null) continue;
                    if ($index===0) {
                        $frames[] = (hrtime(true)-$at)/1e6;
                        $store->transaction(fn()=>$relay->upload($access->current($host['id']),$key,$frame));
                        $f->check($take($viewer,$key)===$frame,'Single frame round trip');
                        $total[] = (hrtime(true)-$start)/1e6;
                    }
                    unset($jobs[$index]);
                }
            }
        }
    } finally {
        $sql = CaptureMetrics::end($db);
    }
    sort($total);
    sort($frames);
    printf("Capture n=10 workers=2 ms total_p50=%.1f total_p95=%.1f render_p50=%.1f render_p95=%.1f %s\n",
        $total[4],$total[9],$frames[4],$frames[9],$sql);
})();
