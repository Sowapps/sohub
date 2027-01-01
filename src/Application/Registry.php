<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\Fault;
use Sowapps\SoHub\Protocol\Contract;
use Sowapps\SoHub\Protocol\Operation;
use stdClass;

final readonly class Registry
{
    public function __construct(
        private Access $access,
        private Directory $directory,
        private Mailbox $mailbox,
        private Link $link,
        private Transaction $transaction,
        private AuditLog $audit,
        private Management $management,
        private Peers $peers,
        private Actions $actions,
        private DeviceReport $deviceReport,
        private ?FolderRuns $runs = null,
        private ?ReceptionSettings $reception = null,
        private ?DeviceGuides $guides = null,
        private ?Projects $projects = null,
        private ?AssistantDocuments $documents = null,
    ) {}

    public function guides(string $contextId, string $device, ?stdClass $change): array
    {
        if (!$this->guides) throw Fault::denied();
        return $this->transaction->transaction(function () use ($contextId, $device, $change) {
            $view = $this->guides->view($this->access->current($contextId), $device, $change);
            if ($change) $this->access->current($contextId);
            return $view;
        });
    }

    public function reportDevice(string $contextId, stdClass $report): void
    {
        $this->transaction->transaction(function () use ($contextId, $report) {
            $this->deviceReport->sync($this->access->current($contextId), $report);
            $this->access->current($contextId);
        });
    }

    // Only the person, on their own browser or phone, grants a dialogue between two of their sessions.
    public function dialogues(string $contextId, ?stdClass $input = null): array
    {
        return $this->transaction->transaction(function () use ($contextId, $input) {
            $caller = $this->access->current($contextId);
            if (!$caller->canChooseTiming()) {
                throw Fault::denied();
            }
            if ($input !== null) {
                Contract::dialogue($input);
            }
            $result = $this->peers->manage($caller, $input);
            // Do not return or commit a result if the context expired during the call.
            $this->access->current($contextId);
            return $result;
        });
    }

    // Called once per authenticated HTTP request, independently of any
    // transaction that may subsequently fail validation or be rolled back.
    public function admit(string $contextId, bool $poll = false): int
    {
        return $this->transaction->transaction(fn () => $this->access->admit($contextId, $poll));
    }

    public function view(string $contextId): Context
    {
        return $this->transaction->transaction(fn () => $this->access->current($contextId));
    }

    // The owner chooses on the card. Local continuation can only request
    // the previous choice, checked again when the new session registers.
    public function chooseSharing(string $contextId, string $host, string $choice, ?string $prior): void
    {
        $this->transaction->transaction(function () use ($contextId, $host, $choice, $prior) {
            $caller = $this->access->current($contextId);
            if (!$caller->source || !$caller->administrator) {
                throw Fault::denied();
            }
            $this->management->chooseSharing($caller, $host, $choice, $prior);
        });
    }

    // File, unfile or close a session of one's own. A delegate never decides this.
    public function session(string $contextId, string $contact, string $action): void
    {
        $this->transaction->transaction(function () use ($contextId, $contact, $action) {
            $this->management->session($this->access->current($contextId), $contact, $action);
        });
    }

    // Take back one's own message while no terminal has received it.
    public function withdraw(string $contextId, string $message): void
    {
        $this->transaction->transaction(function () use ($contextId, $message) {
            $this->management->withdraw($this->access->current($contextId), $message);
        });
    }

    // Hand one's own waiting message over now, with every earlier one.
    public function force(string $contextId, string $message): void
    {
        $this->transaction->transaction(function () use ($contextId, $message) {
            $this->management->force($this->access->current($contextId), $message);
        });
    }

    // The person has the last message of this conversation in front of them.
    public function opened(string $contextId, string $contact, string $message): void
    {
        $this->transaction->transaction(function () use ($contextId, $contact, $message) {
            $this->management->openedThrough($this->access->current($contextId), $contact, $message);
        });
    }

    // Provider capacity belongs to the signed-in person. No delegate or represented caller reads it.
    public function quota(string $contextId): array
    {
        return $this->transaction->transaction(function () use ($contextId) {
            $caller = $this->access->current($contextId);
            if (!$caller->canChooseTiming()) {
                throw Fault::denied();
            }
            return $this->management->quota($caller);
        });
    }

    // The way of dictating belongs to the person, on every device. No delegate changes it.
    public function dictation(string $contextId, ?bool $live = null): ?bool
    {
        return $this->transaction->transaction(function () use ($contextId, $live) {
            $caller = $this->access->current($contextId);
            if ($caller->represented || $caller->delegation) {
                throw Fault::denied();
            }
            return $this->management->dictation($caller, $live);
        });
    }

    // Personal web defaults are not grants or agent operations.
    public function timing(string $contextId, ?string $contact, ?stdClass $change): array
    {
        return $this->transaction->transaction(function () use ($contextId, $contact, $change) {
            $caller = $this->access->current($contextId);
            if (!$caller->canChooseTiming()) {
                throw Fault::denied();
            }
            if ($contact !== null) {
                $point = $this->access->target($caller, $contact);
                if (!in_array('text.receive.v1', $point['capabilities'], true)
                    || !in_array('turn.steer.v1', $point['capabilities'], true)) {
                    throw Fault::denied();
                }
            }
            $result = $this->management->timing($caller, $contact, $change);
            if ($change) {
                $this->access->current($contextId);
            }
            return $result;
        });
    }

    public function reception(string $contextId, ?string $contact, ?stdClass $change): array
    {
        if ($change && (count((array)$change) !== 3 || !in_array($change->scope ?? null, ['server','device','contact'], true)
            || !is_int($change->expected_revision ?? null) || $change->expected_revision < 0
            || $change->expected_revision > 9007199254740991 || !(($change->settings ?? null) instanceof stdClass)
            || !\Sowapps\SoHub\Protocol\ReceptionPolicy::valid((array)$change->settings))) throw Fault::invalid();
        return $this->transaction->transaction(function () use ($contextId, $contact, $change) {
            $caller = $this->access->current($contextId);
            if (!$this->reception || !$caller->canChooseTiming()) throw Fault::denied();
            if ($contact !== null) $this->access->target($caller, $contact);
            $view = $this->reception->view($caller, $contact, $change);
            if ($change) $this->access->current($contextId);
            return $view;
        });
    }

    public function visible(string $contextId): array
    {
        return $this->view($contextId)->operations;
    }

    public function call(string $contextId, Operation $operation, stdClass $input, bool $web = false): Outcome
    {
        $caller = null;
        try {
            return $this->transaction->transaction(function () use ($contextId, $operation, $input, $web, &$caller) {
                $caller = $this->access->current($contextId);
                if (!in_array($operation, $caller->operations, true)) {
                    throw Fault::denied();
                }
                Contract::input($operation, $input);
                $result = $operation->managed()
                    ? $this->management->change($caller, $operation, $input)
                    : match ($operation) {
                    Operation::Devices, Operation::Contacts => new Outcome($this->directory->page($caller, $operation, $input, $web)),
                    Operation::Poll => new Outcome($this->link->poll($caller, $input)),
                    Operation::Original => new Outcome($this->link->original($caller, $input)),
                    Operation::Dispatch => $this->link->dispatch($caller, $input),
                    Operation::Acknowledge => $this->link->acknowledge($caller, $input),
                    Operation::Send => $this->mailbox->send($caller, $input),
                    Operation::Reactions => new Outcome($this->mailbox->reactions($caller, $input)),
                    Operation::React => $this->mailbox->react($caller, $input),
                    Operation::Resolve => $this->mailbox->resolve($caller, $input),
                    Operation::History => new Outcome($this->mailbox->history($caller, $input)),
                    Operation::Message => new Outcome($this->mailbox->get($caller, $input)),
                    Operation::Document => ($this->documents ?? throw Fault::denied())->read($caller,$input),
                    Operation::Peers => new Outcome($this->peers->peers($caller, $input)),
                    Operation::PeerSend => $this->peers->send($caller, $input),
                    Operation::Projects, Operation::ProjectTrial =>
                        ($this->projects ?? throw Fault::denied())->call($caller,$operation,$input),
                    Operation::Launches, Operation::Launch, Operation::ControlRun =>
                        ($this->runs ?? throw Fault::hidden())->call($caller,$operation,$input),
                    Operation::Declare, Operation::Actions, Operation::Execute, Operation::Tasks,
                    Operation::UpdateTask, Operation::Respond => $this->actions->call($caller,$operation,$input),
                };
                Contract::output($operation, $result->payload());
                // Do not return or commit a result if the context expired during the call.
                $this->audit->record($caller, $operation, $result);
                // A successful self-removal deliberately invalidates its own web context.
                if (!in_array($operation, [Operation::RemoveDevice, Operation::Membership], true)
                    || !$result->result['disconnected']) {
                    $current = $this->access->current($contextId);
                    if ($operation===Operation::Document && !in_array($operation,$current->operations,true)) {
                        throw Fault::denied();
                    }
                    if ($operation===Operation::Projects || $operation===Operation::ProjectTrial) {
                        if (!in_array($operation,$current->operations,true)) throw Fault::denied();
                        $this->projects->confirm($current,$result);
                    }
                }
                return $result;
            });
        } catch (Fault $fault) {
            // Business refusals are recorded after rolling back any partial work.
            if ($caller && $fault->status < 500) {
                $this->transaction->transaction(fn () => $this->audit->record($caller, $operation, $fault));
            }
            throw $fault;
        }
    }
}
