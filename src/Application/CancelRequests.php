<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

/** A transient capability separate from chat, delivery and approval. */
interface CancelRequests
{
    /** A cancel ticket, resume/<ticket>, compact/<ticket>, an automatic check, or no action on this poll. */
    public function poll(string $context, string $contact, string $instance, string $link,
        string $client, bool $automatic, bool $drafts = false, bool $resume = false,
        ?int $contextUsed = null, bool $compact = false): ?string;

    public function inspect(string $context, string $contact): array;
    public function preferences(string $context, string $contact): array;
    public function configure(string $context, string $contact, string $live, bool $automatic): array;
    public function request(string $context, string $contact, string $live, string $action = 'cancel'): string;
    public function result(string $context, string $ticket): string;
    public function confirmAutomatic(string $context, string $delivery, string $link): void;
    public function report(string $context, string $ticket, string $link, string $state): void;
}
