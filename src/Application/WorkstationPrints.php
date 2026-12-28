<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

use Sowapps\SoHub\Protocol\Fault;

final readonly class WorkstationPrints
{
    public array $values;

    public function __construct(array $values)
    {
        ksort($values);
        if (array_keys($values) !== ['host', 'lease', 'session']) throw Fault::invalid();
        foreach ($values as $value) {
            if (!is_string($value) || !preg_match('/^[0-9a-f]{64}$/D', $value)) throw Fault::invalid();
        }
        if (count(array_unique($values)) !== 3) throw Fault::invalid();
        $this->values = $values;
    }

    public function canonical(): string
    {
        return json_encode($this->values, JSON_THROW_ON_ERROR);
    }

    /** The deployment owner obtains the expected digest independently from the workstation owner. */
    public function verified(string $expected): array
    {
        if (!hash_equals(hash('sha256', $this->canonical()), $expected)) throw Fault::denied();
        return $this->values;
    }
}
