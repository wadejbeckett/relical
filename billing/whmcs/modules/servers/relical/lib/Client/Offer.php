<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Client;

use WHMCS\Module\Server\Relical\Billing\TermsStore;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Text\ClientText;
use WHMCS\Module\Server\Relical\Whmcs\AddonProductRow;
use WHMCS\Module\Server\Relical\Whmcs\CurrencyRow;
use WHMCS\Module\Server\Relical\Whmcs\Repository;
use WHMCS\Module\Server\Relical\Whmcs\ServiceRow;

/**
 * What the client page offers on a hosting service (plan D2.3): the addon
 * of the setting archive_addon_id and nothing else, only on an Active
 * service and where it applies to the service's product, at its WHMCS price in the client's currency
 * and the storage price of the latest terms in that currency. When any of
 * these is missing nothing is offered, so no client orders at a price the
 * page could not show.
 */
final class Offer
{
    /** The order in which WHMCS takes an addon's cycle when the parent's is not in its pricing: the shortest first. */
    /** The only status of a hosting service an addon is offered on, as in WHMCS's own client area. */
    private const ACTIVE = 'Active';

    private const CYCLES = ['Monthly', 'Quarterly', 'Semi-Annually', 'Annually', 'Biennially', 'Triennially'];

    private function __construct(
        public readonly AddonProductRow $product,
        public readonly CurrencyRow $currency,
        public readonly string $cycle,
        public readonly int $recurringCents,
        public readonly ?int $setupCents,
        public readonly int $blockCents,
        public readonly int $blockBytes,
        public readonly int $floorBlocks,
    ) {
    }

    /** The offer on the service, or null when there is none. */
    public static function for(Repository $whmcs, Settings $settings, TermsStore $terms, ServiceRow $service): ?self
    {
        if ($service->status !== self::ACTIVE) {
            return null;
        }
        $productId = $settings->archiveAddonId();
        $product = $productId === null ? null : $whmcs->addonProduct($productId);
        if ($product === null || $product->module !== Settings::ADDON_MODULE || $product->retired) {
            return null;
        }
        if (!self::applies($product, $service->productId)) {
            return null;
        }
        $currency = $whmcs->clientCurrency($service->clientId);
        if ($currency === null) {
            return null;
        }
        $cycles = in_array($service->billingCycle, self::CYCLES, true)
            ? array_merge([$service->billingCycle], self::CYCLES)
            : self::CYCLES;
        $cycle = null;
        $recurring = null;
        foreach ($cycles as $candidate) {
            $recurring = $whmcs->addonPriceCents($product->id, $currency->id, $candidate);
            if ($recurring !== null) {
                $cycle = $candidate;
                break;
            }
        }
        if ($cycle === null || $recurring === null) {
            return null;
        }
        $latest = $terms->latest();
        $block = $latest?->blockCents($currency->code);
        if ($latest === null || $block === null || $block <= 0) {
            return null;
        }
        $setup = $whmcs->addonSetupFeeCents($product->id, $currency->id, $cycle);

        return new self(
            $product,
            $currency,
            $cycle,
            $recurring,
            $setup !== null && $setup > 0 ? $setup : null,
            $block,
            $latest->blockBytes,
            $latest->floorBlocks,
        );
    }

    /**
     * Whether the addon may be ordered on a service of the product: its
     * product list (tbladdons.packages, ids separated by commas) names it.
     */
    public static function applies(AddonProductRow $product, int $productId): bool
    {
        foreach (explode(',', $product->packages) as $listed) {
            $listed = trim($listed);
            if ($listed !== '' && ctype_digit($listed) && (int) $listed === $productId) {
                return true;
            }
        }

        return false;
    }

    /** The price as the client reads it before ordering. */
    public function text(ClientText $text): string
    {
        return $text->price(
            Figures::money($this->recurringCents, $this->currency),
            $this->cycle,
            $this->setupCents === null ? null : Figures::money($this->setupCents, $this->currency),
            Figures::money($this->blockCents, $this->currency),
            Figures::exactGb($this->blockBytes),
            $this->floorBlocks > 0 ? Figures::exactGb($this->floorBlocks * $this->blockBytes) : null,
        );
    }
}
