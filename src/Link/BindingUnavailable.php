<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

// Separate from LinkUnavailable. A missing local proof never authorizes a transport retry.
final class BindingUnavailable extends \RuntimeException {}
