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
    ) {}

    // Called once per authenticated HTTP request, independently of any
    // transaction that may subsequently fail validation or be rolled back.
    public function admit(string $contextId, bool $poll = false): int
    {
        return $this->transaction->patient(fn () => $this->transaction->transaction(
            fn () => $this->access->admit($contextId, $poll)), 3, 2.5);
    }

    public function view(string $contextId): Context
    {
        return $this->transaction->transaction(fn () => $this->access->current($contextId));
    }

    // The approval card names a sharing mode before the session exists. Only the
    // person who has just approved this exact host can record it.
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

    public function visible(string $contextId): array
    {
        return $this->view($contextId)->operations;
    }

    public function call(string $contextId, Operation $operation, stdClass $input, bool $web = false): Outcome
    {
        $caller = null;
        try {
            // Keep the caller by reference: a refusal below is recorded under its name. An arrow function would lose it.
            $work = function () use ($contextId, $operation, $input, $web, &$caller) {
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
                    Operation::Dispatch => $this->link->dispatch($caller, $input),
                    Operation::Acknowledge => $this->link->acknowledge($caller, $input),
                    Operation::Send => $this->mailbox->send($caller, $input),
                    Operation::History => new Outcome($this->mailbox->history($caller, $input)),
                    Operation::Message => new Outcome($this->mailbox->get($caller, $input)),
                };
                Contract::output($operation, $result->payload());
                // Do not return or commit a result if the context expired during the call.
                $this->audit->record($caller, $operation, $result);
                // A successful self-removal deliberately invalidates its own web context.
                if (!in_array($operation, [Operation::RemoveDevice, Operation::Membership], true)
                    || !$result->result['disconnected']) {
                    $this->access->current($contextId);
                }
                return $result;
            };
            // A slow disk can hold the audit journal for a moment. Nothing of a refused attempt remains, so try again
            // instead of showing an interruption. The browser gives up after five seconds.
            return $this->transaction->patient(fn () => $this->transaction->transaction($work), 3, 2.5);
        } catch (Fault $fault) {
            // Business refusals are recorded after rolling back any partial work.
            if ($caller && $fault->status < 500) {
                $this->transaction->transaction(fn () => $this->audit->record($caller, $operation, $fault));
            }
            throw $fault;
        }
    }
}
