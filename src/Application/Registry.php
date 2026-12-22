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
    ) {}

    // Called once per authenticated HTTP request, independently of any
    // transaction that may subsequently fail validation or be rolled back.
    public function admit(string $contextId): void
    {
        $this->transaction->transaction(fn () => $this->access->admit($contextId));
    }

    public function visible(string $contextId): array
    {
        return $this->transaction->transaction(fn () => $this->access->current($contextId)->operations);
    }

    public function call(string $contextId, Operation $operation, stdClass $input): Outcome
    {
        return $this->transaction->transaction(function () use ($contextId, $operation, $input) {
            $caller = $this->access->current($contextId);
            if (!in_array($operation, $caller->operations, true)) {
                throw Fault::denied();
            }
            Contract::input($operation, $input);
            $result = match ($operation) {
                Operation::Devices, Operation::Contacts => new Outcome($this->directory->page($caller, $operation, $input)),
                Operation::Poll => new Outcome($this->link->poll($caller, $input)),
                Operation::Dispatch => $this->link->dispatch($caller, $input),
                Operation::Acknowledge => $this->link->acknowledge($caller, $input),
                Operation::Send => $this->mailbox->send($caller, $input),
                Operation::History => new Outcome($this->mailbox->history($caller, $input)),
                Operation::Message => new Outcome($this->mailbox->get($caller, $input)),
            };
            Contract::output($operation, $result->payload());
            // Do not return or commit a result if the context expired during the call.
            $this->access->current($contextId);
            return $result;
        });
    }
}
