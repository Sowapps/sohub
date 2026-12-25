<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** The hub refused a write prepared from an older state. It has no effect: read again. */
final class LinkOutdated extends \RuntimeException {}
