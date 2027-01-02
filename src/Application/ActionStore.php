<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

// All reads and writes participate in the registry's current transaction.
interface ActionStore
{
    /** Resolve the exact, live owner and session. Serialize changes on that binding. */
    public function binding(Context $caller, string $contact, bool $agent, bool $write): array;

    public function guideVersions(array $binding, array $modules): array;
    public function authoredWork(Context $caller, array $binding): ?array;

    public function receipt(string $sender, string $request, string $intent): ?array;
    public function remember(string $sender, string $request, string $intent, array $receipt): void;
    public function taskId(string $source, string $request): string;

    public function declarations(array $binding, ?string $id = null, ?string $key = null): array;
    public function saveDeclaration(array $binding, array $action): void;

    /** With an action, return only the newest matching task for that declaration's ID and version. */
    public function tasks(array $binding, ?string $id = null, ?string $cursor = null,
        ?array $action = null, bool $completed = false): array;
    /** Latest delivered plan preview bound to a task notice in this session. */
    public function previewMessage(array $binding, string $task): ?string;

    public function saveTask(array $binding, array $task): void;
    public function notice(string $message, string $task, string $state): void;

    public function files(Context $caller, array $binding, array $fields, array $answers, string $task): void;
}
