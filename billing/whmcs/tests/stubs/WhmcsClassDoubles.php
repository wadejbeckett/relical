<?php

/**
 * Doubles of the WHMCS classes the modules receive. WHMCS's own classes are
 * encoded and absent from the tests, so these declare only what
 * developers.whmcs.com shows of them, nothing more; a member a page does not
 * show is left out, so code that relies on one fails here first. Never shipped.
 *
 * https://developers.whmcs.com/provisioning-modules/service-properties/
 * "an object that represents the target service or addon is passed to all
 * module function invocations" as $params['model']; its serviceProperties
 * reads a property with get('Name') and writes with save(['Name' => value]),
 * and for an addon a property that does not exist yet is created as a custom
 * field on save().
 */

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Stubs {
    /**
     * $params['model']->serviceProperties: get() and save() as the Service
     * Properties page shows them.
     */
    final class ServicePropertiesDouble
    {
        /** @var list<array<string, string>> every save() in order */
        public array $saves = [];

        /** @param array<string, string> $values */
        public function __construct(private array $values = [])
        {
        }

        public function get(string $name): ?string
        {
            return $this->values[$name] ?? null;
        }

        /** @param array<string, string> $values */
        public function save(array $values): void
        {
            $this->saves[] = $values;
            $this->values = array_replace($this->values, $values);
        }
    }
}

namespace WHMCS\Service {
    use Relical\Whmcs\Tests\Stubs\ServicePropertiesDouble;

    /** The model passed for a hosting service (Service Properties page). */
    class Service
    {
        public ServicePropertiesDouble $serviceProperties;

        public function __construct(?ServicePropertiesDouble $properties = null)
        {
            $this->serviceProperties = $properties ?? new ServicePropertiesDouble();
        }
    }

    /** The model passed for a product addon (Service Properties page). */
    class Addon
    {
        public ServicePropertiesDouble $serviceProperties;

        public function __construct(?ServicePropertiesDouble $properties = null)
        {
            $this->serviceProperties = $properties ?? new ServicePropertiesDouble();
        }
    }
}
