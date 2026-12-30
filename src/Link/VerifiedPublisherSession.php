<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;


/** A private diagnostic also requires a fresh check of the remote pairing. */
interface VerifiedPublisherSession extends PublisherSession
{
    /** Refuse an unavailable or revoked binding, even if the local terminal remains open. */
    public function verifyContact(): void;
}
