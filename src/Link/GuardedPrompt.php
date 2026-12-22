<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

interface GuardedPrompt
{
    /**
     * Only the owner of the input buffer can implement this operation.
     * Check instance, current authorization, deadline, idle state and empty
     * input atomically with literal submission. A permission prompt is busy.
     * Preserve origin out of band. Never execute commands or control keys.
     */
    public function submitIfIdle(SubmissionRequest $request): Submission;
}
