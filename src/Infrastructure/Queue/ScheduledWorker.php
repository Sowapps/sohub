<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Infrastructure\Queue;

use Psr\Clock\ClockInterface;
use Sowapps\SoHub\Infrastructure\Database;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;

final readonly class ScheduledWorker
{
    private MessageGenerator $scheduler;
    private MessageBus $bus;

    public function __construct(Database $db, ClockInterface $clock = new Clock())
    {
        $schedule = (new Schedule())->with(RecurringMessage::every('1 minute', new Reconcile()));
        $this->scheduler = new MessageGenerator($schedule, 'delivery', $clock);
        $handlers = new HandlersLocator([Reconcile::class => [new Maintenance($db)]]);
        $this->bus = new MessageBus([new HandleMessageMiddleware($handlers)]);
    }

    public function reconcile(): void
    {
        $this->bus->dispatch(new Reconcile());
    }

    public function tick(): void
    {
        foreach ($this->scheduler->getMessages() as $message) {
            $this->bus->dispatch($message);
        }
    }
}
