<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

// Compatibility for standalone drivers using the previous session name.
class_alias(HostSession::class, __NAMESPACE__.'\\TmuxSession');
