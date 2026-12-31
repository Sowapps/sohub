<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\CaptureAvailability;
use Symfony\Component\Uid\Uuid;

// Use the substitute ports of permission.php. Drive the real local renderer in
// the same loop. No content leaves this fixture and there is no live endpoint.
(function () use ($relay,$channel,$target,$check,&$events): void {
    $cap = new CaptureAvailability(static function (): void {});
    $seconds = static fn () => intdiv(hrtime(true),1_000_000_000);
    $until = hrtime(true)+3_000_000_000;
    do {
        $cap->refreshCaptureAvailability($seconds());
        usleep(5_000);
    } while (!$cap->available() && hrtime(true) < $until);
    $check($cap->available(),'Renderer probe completed');
    $channel->lost = false;
    $channel->decision = null;
    $target->state = 'answered';
    $target->changed = false;
    $relay->beforeDelivery();
    $old = end($channel->polls)['id'];
    $polls = count($channel->polls);
    $attempts = $target->attempts;
    $before = count($events);
    $channel->decision = ['ticket'=>(string) Uuid::v4(),'prompt'=>$old,'choice'=>1];
    $target->delayed = true;
    $start = hrtime(true);
    $cap->request(new Sowapps\SoHub\Protocol\CaptureClaim('frame',1,29000),
        "80\n".str_repeat("Sample grid!\n",70),$seconds(),hrtime(true));
    $steps = [];
    do {
        $at = hrtime(true);
        $check(!$relay->beforeDelivery(),'No action on inconclusive read');
        $frame = $cap->refreshCaptureAvailability($seconds());
        $steps[] = (hrtime(true)-$at)/1e6;
    } while (!$frame && $cap->rendering() && hrtime(true)-$start<2_000_000_000);
    $elapsed = (hrtime(true)-$start)/1e6;
    $check($frame && $frame[0]==='frame' && str_starts_with($frame[1],"\x89PNG") && $elapsed<2000,
        'Live render finishes within its lease while observations are slow');
    $check(count($channel->polls)===$polls && $target->attempts===$attempts &&
        count($events)===$before+1 && end($events)[1]==='observation_lost',
        'No implicit withdrawal, blind claim, extension or unbounded trace');
    $target->delayed = false;
    $check($relay->beforeDelivery() && end($channel->polls)['id']===$old &&
        $target->attempts===[...$attempts,1], 'A fresh identical fingerprint recovers the pending choice once');
    $channel->decision = null;
    $relay->beforeDelivery();
    $channel->decision = ['ticket'=>(string) Uuid::v4(),'prompt'=>end($channel->polls)['id'],'choice'=>1];
    $target->delayed = true;
    $relay->beforeDelivery();
    $target->delayed = false;
    $target->visible['fingerprint'] = 'another-turn';
    $check(!$relay->beforeDelivery() && $target->attempts===[...$attempts,1],
        'A replacement during a slow read cannot receive the pending choice');
    printf("Capture under delayed reads: %d samples, max cycle %.1f ms, frame %.1f ms.\n",
        count($steps),max($steps),$elapsed);
})();
