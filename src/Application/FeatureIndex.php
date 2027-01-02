<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\{AccessAdvice, Fault, Operation as Op};
use stdClass;

/** Discovery describes the current connection. It never authorizes or locates a target. */
final readonly class FeatureIndex
{
    private const array GROUPS = [
        'messages' => [Op::Send, Op::History, Op::Message],
        'inbox' => [Op::Inbox, Op::Receive],
        'agents' => [Op::Peers, Op::PeerSend],
        'interactions' => [Op::Resolve],
        'documents' => [Op::Document],
        'reactions' => [Op::Reactions, Op::React],
        'directory' => [Op::Devices, Op::Contacts],
        'projects' => [Op::Projects, Op::ProjectTrial],
        'launches' => [Op::Launches, Op::Launch, Op::ControlRun],
        'actions' => [Op::Declare, Op::Tasks, Op::UpdateTask],
        'requests' => [Op::Actions, Op::Execute, Op::Respond],
        'sessions' => [Op::Preferences, Op::Configure],
        'pairing' => [Op::PairStart, Op::PairOffer, Op::PairReview, Op::PairConfirm],
        'devices' => [Op::RemoveDevice, Op::Enroll],
        'tokens' => [Op::Tokens, Op::IssueToken, Op::WithdrawToken],
        'members' => [Op::Members, Op::Membership, Op::Role],
        'installation' => [Op::Locks, Op::SetLocks],
        'monitoring' => [Op::Observe, Op::Publish, Op::Activity, Op::Register, Op::End],
        'delivery' => [Op::Poll, Op::Original, Op::Dispatch, Op::Acknowledge],
    ];

    public function __construct(
        private Context $caller,
        private array $supported,
        private ?AssistantEvents $events = null,
    ) {}

    public function read(stdClass $input): array
    {
        $filter = $input->feature ?? null;
        if (array_diff(array_keys((array)$input), ['feature'])
            || (property_exists($input, 'feature') && !is_string($filter))) throw Fault::invalid();

        $items = [];
        foreach (self::GROUPS as $feature => $operations) {
            if ($filter !== null && $feature !== $filter) continue;
            $access = [];
            foreach ($operations as $operation) {
                $access[$operation->value] = $this->reason($operation);
            }
            // The ability to close a form alone does not permit sending one.
            if ($feature === 'interactions') {
                $access['form.send'] = $this->reason(Op::Send) ?? $this->reason(Op::Resolve);
            }
            $items[] = $this->summary($feature, $access, $filter !== null);
        }
        if ($filter === null || $filter === 'wake') {
            $items[] = $this->summary('wake', $this->wake(), $filter !== null);
        }
        // No versioned generic operation exposes these local controls to an agent.
        foreach (['terminal', 'quota', 'context'] as $name) {
            if ($filter === null || $filter === $name) {
                $items[] = $this->summary($name, ['inspect'=>'unsupported'], $filter !== null);
            }
        }
        if (!$items) throw Fault::invalid();
        return ['version'=>1, 'items'=>$items];
    }

    private function reason(Op $op): ?string
    {
        if (!in_array($op, $this->supported, true)) return 'unsupported';
        return in_array($op, $this->caller->operations, true) ? null : 'permission_required';
    }

    private function wake(): array
    {
        $reason = $this->caller->channel !== 'assistant' || !$this->caller->source
            ? 'unsupported' : ($this->events ? null : 'not_configured');
        $streams = $reason ? [] : $this->events->streams($this->caller);
        $access = [];
        foreach (['personal','peer'] as $stream) {
            $access[$stream] = in_array($stream, $streams, true) ? null : ($reason ?? 'permission_required');
        }
        return $access;
    }

    private function summary(string $feature, array $access, bool $detail): array
    {
        $missing = array_filter($access);
        $status = !$missing ? 'available' : (count($missing) === count($access) ? 'unavailable' : 'partial');
        $item = ['feature'=>$feature, 'status'=>$status];
        if ($missing) {
            $item['reason'] = reset($missing);
            if (count(array_unique($missing)) > 1) $item['reasons'] = array_values(array_unique($missing));
        }
        if ($detail) {
            foreach ($access as $key => $reason) {
                $item['access'][] = ['name'=>$key, 'allowed'=>$reason === null] + ($reason ? AccessAdvice::for($reason) : []);
            }
        }
        return $item;
    }
}
