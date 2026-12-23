<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

interface GuardedPrompt
{
    /**
     * Recheck the authorized instance, deadline, permitted turn and empty editor.
     * A permission prompt is busy. Keep origin out of band. A possible effect
     * without proof is unknown, including a race with a local keystroke.
     */
    public function submitIfIdle(SubmissionRequest $request): Submission;
}
