<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Protocol\Operation;

(function () use ($f, $http, &$snapshot, $instance, $thread, $running, $grant, $dsn, $schema): void {
    $worker = proc_open(['python3', '-IB', 'tests/folder-hosts.py'], [['pipe','r'], ['pipe','w'], STDERR],
        $pipes, dirname(__DIR__, 2), ['SOHUB_DSN'=>$dsn, 'PGOPTIONS'=>"-c search_path=$schema"] + getenv());
    if (!is_resource($worker)) throw new RuntimeException('Missing process fixture');
    try {
        stream_set_timeout($pipes[1], 15);
        fwrite($pipes[0], json_encode(['actor'=>$f->id('person'), 'org'=>$f->id('home'),
            'source'=>$f->id('phone.point'), 'run'=>$instance, 'thread'=>$thread], JSON_THROW_ON_ERROR)."\n");
        $tick = static function (string $command = 'check') use ($pipes): array {
            fwrite($pipes[0], $command."\n");
            $line = fgets($pipes[1]) ?: throw new RuntimeException('Host check failed');
            return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        };
        [$first, $second] = $tick();
        $f->check($first[0] === 1 && $first[2] && $second === [0,0,null], 'One foreground process only');
        [$front, $back] = $http();
        $f->check($front['actions'] === [] && $back['actions'] === [], 'No management right by default');
        $http($front['id'].' join', 403);
        $http($back['id'].' background', 403);
        $grant('phone', Operation::Configure);
        [$front, $back] = $http();
        $f->check($front['actions'] === ['join'] && $back['actions'] === ['background']
            && !isset($front['run']) && !isset($front['contact']), 'Join only after checking this run');
        $http($front['id'].' join');
        $f->check($snapshot === ['contact'=>$running], 'Join the active authorized conversation');
        $f->sql("DELETE FROM allowed_operation WHERE context_id=? AND operation='messages.list'", [$f->id('phone')]);
        $http($front['id'].' join', 403);
        $f->check($http()[0]['actions'] === [], 'Removed history right hides join');
        $grant('phone', Operation::History);
        $http($front['id'].' stop', 503);
        $http($back['id'].' join', 503);
        $http($back['id'].' restart', 503);
        $http($back['id'], 503);
        $http($back['id'].' background extra', 400);
        $http($back['id'].' background', 403, 'other');
        $http($back['id'].' background', 204);
        $f->sql("DELETE FROM allowed_operation WHERE context_id=? AND operation='sessions.configure'", [$f->id('phone')]);
        $f->check($tick()[1] === $second, 'Privilege withdrawn before consumption');
        $grant('phone', Operation::Configure);
        $f->check($tick()[1] === $second, 'Regrant cannot revive an earlier intent');
        $http($back['id'].' background', 204);
        $http($back['id'].' background', 204);
        $f->check($http()[1]['actions'] === [] && $http()[1]['state'] === 'pending', 'Pending start is visible');
        [$same, $started] = $tick();
        $f->check($same === $first && $started[0] === 1 && $started[2] && $started[2] !== $first[2],
            'A second host starts its own process');
        $http($back['id'].' background', 204);
        $f->check($tick()[1] === $started, 'Lost response cannot repeat launch');
        $http($back['id'].' background', 404);
        $live = $http()[1];
        $f->check($live['state'] === 'running' && $live['actions'] === ['stop'], 'Status from a live process');
        $http($live['id'].' stop', 204);
        $tick('offline');
        [$available, $offline] = $http();
        $f->check($offline['state'] === 'unavailable' && $offline['actions'] === []
            && $available['actions'] === ['join'], 'Immediate local outage suspends only this host');
        $http($offline['id'].' stop', 503);
        $f->check($tick('online')[1] === $started, 'No delayed stop after recovery');
        $http($live['id'].' stop', 404);
        $stop = $http()[1]['id'].' stop';
        $http($stop, 204);
        $http($stop, 204);
        $f->check($tick()[1] === [1,1,null] && $tick()[1] === [1,1,null], 'One confirmed exit');
        $stopped = $http()[1];
        $f->check($stopped['state'] === 'stopped' && $stopped['actions'] === ['restart'], 'Restart now eligible');
        $http($stopped['id'].' background', 503);
        $http($stopped['id'].' restart', 204);
        $http($stopped['id'].' restart', 204);
        [$same, $again] = $tick();
        $f->check($same === $first && $again[0] === 2 && $again[1] === 1 && $again[2]
            && $again[2] !== $started[2] && $tick()[1] === $again, 'Exactly one replacement and no foreground interruption');
        $http($stop, 404);
        $http($stopped['id'].' restart', 404);
        $http($front['id'].' join');
        $f->check($snapshot === ['contact'=>$running], 'Rejoin the same foreground process');
        $f->sql("UPDATE session_activity SET observed_at=now()-interval '16 seconds' WHERE contact_id=?", [$running]);
        $http($front['id'].' join', 503);
        $f->check($http()[0]['actions'] === [], 'Stale foreground observation disables join');
        $f->sql('UPDATE session_activity SET observed_at=now() WHERE contact_id=?', [$running]);
        $f->sql("DELETE FROM allowed_operation WHERE context_id=? AND operation='sessions.configure'", [$f->id('phone')]);
    } finally {
        fclose($pipes[0]);
        fclose($pipes[1]);
        $exit = proc_close($worker);
    }
    $f->check($exit === 0, 'Fixture closed both processes');
})();
