<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

final class TmuxPrompt implements GuardedPrompt
{
    public function __construct(private readonly TmuxSession $session, private readonly TmuxEditor $editor) {}

    public function ready(): bool
    {
        return $this->session->pane === $this->editor->target && $this->session->active() && $this->editor->matches();
    }

    public function submitIfIdle(SubmissionRequest $request): Submission
    {
        return $this->editor->submit($this->session, $request);
    }
}
