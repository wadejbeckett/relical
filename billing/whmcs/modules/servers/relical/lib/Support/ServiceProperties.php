<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Support;

use WHMCS\Module\Server\Relical\Whmcs\BindingRow;

/**
 * The addon's service properties that show the administrator which Plesk
 * domain it archives (plan D2.7): "Plesk subscription id", "Plesk domain
 * id" and "Archived domain". WHMCS passes the addon as $params['model']; its
 * serviceProperties reads with get() and writes with save(), and for an
 * addon save() creates a property missing so far as a custom field
 * (https://developers.whmcs.com/provisioning-modules/service-properties/).
 * They are a view of the binding, which stays the record the module acts
 * on: only values that differ are saved.
 */
final class ServiceProperties
{
    public const SUBSCRIPTION_ID = 'Plesk subscription id';

    public const DOMAIN_ID = 'Plesk domain id';

    public const DOMAIN = 'Archived domain';

    public function __construct(private readonly \WHMCS\Service\Addon $model)
    {
    }

    /** The properties of $params['model'], or null when WHMCS passed no addon model. */
    public static function of(mixed $model): ?self
    {
        return $model instanceof \WHMCS\Service\Addon ? new self($model) : null;
    }

    /** Writes the binding's subscription id, domain id and domain name where they differ. */
    public function write(BindingRow $binding): void
    {
        $values = [
            self::SUBSCRIPTION_ID => $binding->subscriptionId === null ? '' : (string) $binding->subscriptionId,
            self::DOMAIN_ID => $binding->domainId === null ? '' : (string) $binding->domainId,
            self::DOMAIN => $binding->domainName,
        ];
        $properties = $this->model->serviceProperties;
        $changed = [];
        foreach ($values as $name => $value) {
            if ($properties->get($name) !== $value) {
                $changed[$name] = $value;
            }
        }
        if ($changed !== []) {
            $properties->save($changed);
        }
    }
}
