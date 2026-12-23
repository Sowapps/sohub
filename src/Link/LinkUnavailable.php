<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

// A temporary communication failure conveys no evidence about a write.
final class LinkUnavailable extends \RuntimeException {}
