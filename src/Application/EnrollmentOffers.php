<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

interface EnrollmentOffers
{
    public function pendingOffers(Context $viewer): array;
    public function acceptOffer(Context $viewer, string $id, ?string $sharing): void;
}
