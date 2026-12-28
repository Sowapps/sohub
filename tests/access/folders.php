<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Application\{AgentDirectory, Context, FolderAgents};
use Sowapps\SoHub\Http\Web;
use Sowapps\SoHub\Infrastructure\{CurrentAccess, Database, LocalAgents};
use Sowapps\SoHub\Protocol\{Fault, Operation};
use Symfony\Component\HttpFoundation\Request;

$folder = sys_get_temp_dir().'/sohub-folders-'.bin2hex(random_bytes(6));
mkdir($folder, 0700);
putenv('SOHUB_ENROLLMENT_DIR='.$folder);
try {
    $adapter = new LocalAgents(new Database($db));
    $access = new CurrentAccess(new Database($db));
    $owner = FolderAgents::owner($access->current($f->id('phone')));
    $directory = new Web($f->registry, $f, $origin, agents: new FolderAgents($adapter));
    $snapshot = [];
    $http = static function (?string $data = null, int $status = 200, string $actor = 'phone',
        ?string $view = null, ?string $site = null) use ($f, &$directory, $origin, &$snapshot): array {
        $response = $directory->handle(Request::create($origin.'/app/agents', $data === null ? 'GET' : 'POST',
            server: ['HTTP_AUTHORIZATION' => 'Bearer test-web-'.$actor, 'HTTP_X_SOHUB_VIEW' => $f->id($view ?? $actor),
                'HTTP_ORIGIN' => $site ?? $origin, 'CONTENT_TYPE' => 'text/plain'], content: $data));
        $f->check($response->getStatusCode() === $status, "Folder agents expected $status, received ".$response->getStatusCode());
        $snapshot = json_decode($response->getContent(), true) ?? [];
        return $snapshot['items'] ?? [];
    };
    $id = hash('sha256', 'private-key');
    $item = ['owner'=>$owner, 'project'=>'Studio', 'server'=>'Atlas', 'label'=>'Lead', 'state'=>'stopped'];
    $second = hash('sha256', 'another-project');
    $inventory = [$id=>$item, $second=>['owner'=>hash('sha256', 'different-source'), 'project'=>'Another']+$item];
    $sync = static fn () => $adapter->exchange($inventory, $access);
    $f->check(!$http() && !$sync(), 'No implicit declaration or launch');
    $visible = $http();
    $f->check($snapshot['fresh'] && $snapshot['expires_in'] > 0, 'Snapshot includes the guard lifetime');
    $token = $visible[0]['id'];
    $f->check(count($visible) === 1 && $visible[0]['state'] === 'stopped' && count($visible[0]) === 5
        && !isset($visible[0]['owner']) && $token !== $id, 'Only the declared stopped agent, without private keys');
    $http(null, 403, 'other');
    $http($token, 403, view:'other');
    $http($token, 403, site:'https://elsewhere.test');
    $http(str_repeat('0', 32), 404);
    $http($token.' Studio', 400);
    $http('ADP', 400);
    $f->check(!$sync(), 'No intent after a refused selection');
    $http($token, 204);
    $http($token, 204);
    $f->check($http()[0]['state'] === 'pending' && $sync() === $id, 'One pending request');
    $http($token, 204);
    $f->check(!$sync() && !$sync(), 'No second start or replay after a lost response');
    $http($token, 404);
    $stale = $http()[0]['id'];
    $http($stale, 204);
    $path = $folder.'/agent-directory.json';
    $raw = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    file_put_contents($path, json_encode(['until'=>time()-1]+$raw, JSON_THROW_ON_ERROR));
    $visible = $http();
    $f->check(!$snapshot['fresh'] && !$snapshot['expires_in'] && count($visible) === 1
        && $visible[0]['state'] === 'unavailable', 'Stale guard retains only this owner’s unavailable row');
    $http($stale, 404);
    $f->check(!$sync(), 'A guard restart cannot replay an expired request');
    $http($stale, 404);
    $http($http()[0]['id'], 204);
    $f->sql('DELETE FROM allowed_operation WHERE context_id=? AND operation=?',
        [$f->id('phone'), Operation::Enroll->operation()]);
    $f->check(!$sync(), 'Revocation before host consumption');
    $http(null, 403);
    $grant('phone', Operation::Enroll);
    $f->check(!$sync(), 'Restoring the right never replays the intent');
    $http($http()[0]['id'], 204);
    $f->check(!$adapter->exchange([$id=>['state'=>'running']+$item], $access), 'Changed state invalidates an old request');
    $http($http()[0]['id'], 503);
    $thread = hash('sha256', 'folder-agent');
    $instance = $f->id('folder.run');
    $running = $call(Operation::Register, ['sharing'=>true, 'thread_key'=>$thread,
        'instance'=>$instance]+$registration, bearer:$key)['contact_point_id'];
    $adapter->exchange([$id=>['thread'=>$thread, 'state'=>'running']+$item], $access);
    $f->check(!isset($http()[0]['contact']), 'A terminal by itself is not a connected conversation');
    $http($http()[0]['id'], 503);
    $f->sql("INSERT INTO session_activity (contact_id, instance_id, request_id, state, client, server_name, project, observed_at)
        VALUES (?, ?, ?, 'idle', 'codex', 'Atlas', 'Studio', clock_timestamp())",
        [$running, $instance, $f->id('folder.observation')]);
    $f->check(($http()[0]['contact'] ?? null) === $running, 'The same observed and authorized existing conversation');
    $http($http()[0]['id'], 503);
    require __DIR__.'/folder-lifecycle.php';
    $grant('phone', Operation::Configure);
    $foreignRun = ['mode'=>'foreground', 'run'=>$f->id('another.run'), 'thread'=>$thread, 'state'=>'running']+$item;
    $adapter->exchange([$id=>$foreignRun], $access);
    $mismatch = $http()[0];
    $f->check($mismatch['actions'] === [], 'Same thread and name cannot substitute a different run');
    $http($mismatch['id'].' join', 503);
    $f->sql("DELETE FROM allowed_operation WHERE context_id=? AND operation='sessions.configure'", [$f->id('phone')]);
    $adapter->exchange([$id=>['thread'=>$thread, 'state'=>'running']+$item], $access);
    $twin = $call(Operation::Register, ['thread_key'=>$thread,'instance'=>$f->id('another.run')]+$registration,
        bearer:$otherHost['credential'])['contact_point_id'];
    $f->check(!isset($http()[0]['contact']), 'Ambiguous thread never opens');
    $http($http()[0]['id'], 503);
    $call(Operation::End, ['instance'=>$f->id('another.run'),'contact_point_id'=>$twin], bearer:$otherHost['credential']);
    $f->sql('DELETE FROM allowed_contact WHERE context_id=? AND contact_id=?', [$f->id('phone'),$running]);
    $f->check(!isset($http()[0]['contact']), 'Missing contact grant never opens');
    $http($http()[0]['id'], 503);
    $f->sql('INSERT INTO allowed_contact VALUES (?,?,?)', [$f->id('home'),$f->id('phone'),$running]);
    $f->sql("UPDATE session_activity SET observed_at=now()-interval '16 seconds' WHERE contact_id=?", [$running]);
    $f->check(!isset($http()[0]['contact']), 'A stale signal cannot open a conversation');
    $http($http()[0]['id'], 503);
    $call(Operation::End, ['instance'=>$instance,'contact_point_id'=>$running], bearer:$key);
    $f->check(!isset($http()[0]['contact']), 'A closed contact never opens');
    $http($http()[0]['id'], 503);
    $f->check(!$adapter->exchange([$id=>['thread'=>$thread, 'state'=>'running']+$item], $access),
        'Running agents never create a start request');
    $adapter->exchange([$id=>['state'=>'failed']+$item], $access);
    $http($http()[0]['id'], 503);
    $adapter->exchange([$id=>['state'=>'unavailable']+$item], $access);
    $http($http()[0]['id'], 503);
    $adapter->exchange([], $access);
    $f->check(!$http(), 'Removing the declaration removes the option');

    $substitute = new class implements AgentDirectory {
        public int $calls = 0;
        public function snapshot(Context $viewer): array
        {
            return ['fresh'=>true, 'expires_in'=>10, 'items'=>[['label'=>'Sample']]];
        }
        public function request(Context $viewer, string $observation, ?string $action = null): ?string
        {
            if (++$this->calls > 1) throw Fault::hidden();
            return null;
        }
    };
    $directory = new Web($f->registry, $f, $origin, agents: new FolderAgents($substitute));
    $f->check($http() === [['label'=>'Sample']], 'Substituted directory');
    $http($token, 403, 'other');
    $http($token, 204);
    $http($token, 404);
    $f->check($substitute->calls === 2, 'Refusal before and after the boundary');
} finally {
    putenv('SOHUB_ENROLLMENT_DIR');
    if (is_file($folder.'/agent-directory.json')) unlink($folder.'/agent-directory.json');
    rmdir($folder);
}
