<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Identity;

enum PasswordStep
{
    case Required;
    case Invalid;
}
