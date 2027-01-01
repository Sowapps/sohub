<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\{AgentClient, CancelChannel, Cancellation, CancelTarget, ResumeTarget, TmuxCancellation};

foreach (['AgentClient','Activity','NativePermission','CancelChannel','Cancellation','CancelTarget','ResumeTarget','ContextTarget','TmuxCancellation'] as $name) {
    require_once dirname(__DIR__).'/src/Link/'.$name.'.php';
}

(function (): void {
    $check = static function (bool $ok, string $test): void {
        if (!$ok) throw new LogicException($test);
    };
    $check(AgentClient::Codex->cancelKey() === 'Escape'
        && AgentClient::Claude->cancelKey() === 'Escape', 'Pinned terminal mappings');
    $rule = "\033[38;5;244m".str_repeat('─', 60);
    $question = $rule."\n  Submit\n  Choose one\n  \033[7m❯ 1. First\033[0m\n    2. Type something\n  Enter to select · Esc to cancel\n".$rule;
    $accept = static fn ($frame) => TmuxCancellation::dismissible(AgentClient::Claude, $frame, 2, 3);
    $check($accept($question), 'Complete native question');
    $check(!$accept(str_replace("\033[7m", "\033[0m", $question))
        && !$accept(str_replace('Choose one', 'Thinking… Esc to interrupt', $question))
        && !$accept(str_replace('Choose one', '❯ local draft', $question)), 'Reject reset style, work and draft');
    foreach (['Do you want to proceed?', '1. Yes', 'SoHub [plan]', 'Allow once', 'Permission required'] as $title) {
        $check(!$accept(str_replace('Choose one', $title, $question)), 'Approval or linked form');
    }
    foreach (['Type something','Submit',"\033[7m",'Esc to cancel'] as $required) {
        $check(!$accept(str_replace($required, '', $question)), 'Partial question');
    }
    $check(!$accept($question."\n  Local draft")
        && !TmuxCancellation::dismissible(AgentClient::Claude, $question, 2, 2)
        && !TmuxCancellation::dismissible(AgentClient::Codex, $question, 2, 3), 'History, cursor or other client');

    $channel = new class implements CancelChannel {
        public ?array $instruction = null;
        public array $receipts = [];
        public bool $lose = false;
        public bool $permitted = true;
        public function confirmAutomatic(string $delivery): bool { return $this->permitted && $delivery === 'queued'; }
        public function takeCancel(): ?array
        {
            $value = $this->instruction;
            $this->instruction = null;
            return $value;
        }
        public function reportCancel(string $ticket, string $state): void
        {
            if ($this->lose) throw new RuntimeException();
            $this->receipts[$ticket] = $state;
        }
    };
    $client = new class implements CancelTarget {
        public array $commands = [];
        public ?string $widget = null;
        public bool $live = true;
        public bool $changed = false;
        public function widget(): ?string { return $this->widget; }
        public function emptyEditor(): bool { return $this->live && $this->widget === null; }
        public function cancel(?string $widget, int $until): string
        {
            if (!$this->live || ($widget !== null && $this->changed)) return 'failed';
            // A replacement adapter maps the intent to its own API, without terminal keys.
            $this->commands[] = 'abortModal';
            return $this->widget === null ? 'sent' : 'dismissed';
        }
    };
    $action = new Cancellation($channel, $client, 'here', 'now');
    $items = [['id'=>'queued', 'contact_point_id'=>'here', 'instance'=>'now', 'expires_at'=>gmdate('c', time()+60)]];
    $press = static function ($ticket, $queue = null, $ttl = 1_000_000_000) use ($channel, $action, $items) {
        $channel->instruction = ['action'=>$ticket === 'auto' ? 'auto' : 'cancel',
            'ticket'=>$ticket === 'auto' ? null : $ticket, 'until'=>hrtime(true)+$ttl];
        return $action->beforeDelivery($queue ?? $items);
    };
    $check($press('manual', []) && $client->commands === ['abortModal']
        && $channel->receipts['manual'] === 'sent', 'Manual press on an unrecognized screen without messages');
    $check(!$action->beforeDelivery($items), 'No replay');
    $client->live = false;
    $check($press('gone') && $channel->receipts['gone'] === 'failed', 'Lost instance');
    $client->live = true;
    $check($press('late', ttl: -1) && $channel->receipts['late'] === 'failed'
        && count($client->commands) === 1, 'Expired poll');
    $client->widget = 'local';
    $check($press('decision') && $channel->receipts['decision'] === 'dismissed', 'Observed dismissal');
    $channel->lose = true;
    $check($press('lost') && !$action->beforeDelivery($items) && count($client->commands) === 3, 'Lost receipt');
    $check(!$press('auto') && count($client->commands) === 3, 'Never repeat on the same screen');
    $client->widget = null;
    $check(!$press('auto') && !$press('auto'), 'Unknown screen or plain text');
    $client->widget = 'local';
    $check(!$action->beforeDelivery($items), 'Off by default');
    $check(!$press('auto', []) && !$press('auto', [['instance'=>'other']+$items[0]])
        && !$press('auto', [['contact_point_id'=>'other']+$items[0]])
        && !$press('auto', [['expires_at'=>gmdate('c',time()-1)]+$items[0]]), 'Only a waiting message here');
    $channel->permitted = false;
    $check(!$press('auto') && count($client->commands) === 3, 'Manual race or withdrawn preference');
    $channel->permitted = true;
    $check($press('auto') && count($client->commands) === 4 && !$press('auto'), 'One automatic dismissal');
    $client->widget = null;
    $check(!$press('auto'), 'Resume on fresh poll');
    $client->widget = 'other';
    $client->changed = true;
    $check($press('auto') && count($client->commands) === 4, 'Last-moment change withholds input');
    $channel->lose = false;
    $resume = static function (Cancellation $guard, string $ticket, int $ttl = 1_000_000_000, string $action = 'resume')
        use ($channel, $items) {
        $channel->instruction = ['action'=>$action, 'ticket'=>$ticket, 'until'=>hrtime(true)+$ttl];
        return $guard->beforeDelivery($items);
    };
    $check($resume($action, 'old') && $channel->receipts['old'] === 'failed' && count($client->commands) === 4,
        'An unsupported resume cannot fall back to cancellation');
    $check(TmuxCancellation::contextUsed("›\n  0% context used",0)===0
        && TmuxCancellation::contextUsed("›\n  8% context left",0)===92
        && TmuxCancellation::contextUsed("›\n  101% context used",0)===null
        && TmuxCancellation::contextUsed("›\n  9% context left · 30% context used",0)===null
        && TmuxCancellation::contextUsed("› 42% context left",0)===null, 'Single native percentage below cursor');
    $context = new class implements CancelTarget, \Sowapps\SoHub\Link\ContextTarget {
        public int $calls=0;
        public function widget(): ?string { return null; }
        public function emptyEditor(): bool { return true; }
        public function cancel(?string $widget, int $until): string { throw new LogicException('Wrong key'); }
        public function contextSample(): ?array { return ['used'=>78,'ready'=>true]; }
        public function compactContext(int $until): string { ++$this->calls; return 'compacted'; }
    };
    $guard=new Cancellation($channel,$context,'local','run');
    $channel->instruction=['action'=>'compact','ticket'=>'compact','until'=>hrtime(true)+1_000_000_000];
    $check($guard->beforeDelivery([]) && !$guard->beforeDelivery([]) && $context->calls===1
        && $channel->receipts['compact']==='compacted','One command on a capable adapter');
    $check($resume($guard,'busy',action:'compact') && $channel->receipts['busy']==='failed' && $context->calls===1,
        'Incoming delivery precludes compaction');
    $history = new class implements CancelTarget, ResumeTarget {
        public int $calls = 0;
        public int $writes = 0;
        public function widget(): ?string { return 'native'; }
        public function emptyEditor(): bool { return false; }
        public function cancel(?string $widget, int $until): string { ++$this->writes; return 'sent'; }
        public function resumeHistory(int $until): bool
        {
            return match (++$this->calls) {
                1 => true,
                2 => false,
                default => throw new RuntimeException(),
            };
        }
    };
    $guard = new Cancellation($channel, $history, 'here', 'now');
    $check($resume($guard, 'success') && $channel->receipts['success'] === 'resumed'
        && !$guard->beforeDelivery($items), 'One resume before dispatch');
    $check($resume($guard, 'refusal') && $channel->receipts['refusal'] === 'failed'
        && $resume($guard, 'uncertain') && $channel->receipts['uncertain'] === 'unknown', 'Resume outcomes');
    $check($resume($guard, 'expired', -1) && $channel->receipts['expired'] === 'failed'
        && $resume($guard, 'malformed', action:'restore') && $history->calls === 3 && !$history->writes,
        'No stale resume and no fallback to cancellation');
    echo "Manual and automatic cancellation, history resume, refusal, alternate adapter and lost evidence passed.\n";
})();
