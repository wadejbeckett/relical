<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Support;

use WHMCS\Module\Server\Relical\Billing\Blocks;
use WHMCS\Module\Server\Relical\Billing\Money;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * The addon module's settings (plan 4.2): read from tbladdonmodules (module
 * relicalbilling) with the HTML entities WHMCS adds decoded, validated, and
 * explained.
 *
 * No setting ever becomes a charge it does not state:
 * - a price that is empty or not an amount above zero with at most two
 *   decimals is "not set" (null), never 0 and never rounded; nothing is
 *   billed at it until it is set, and the slots that ran meanwhile are
 *   collected then (plan 4.2);
 * - a block size or floor outside its range stops the storage charge
 *   (storageTermsValid() false) rather than being clamped or replaced by a
 *   default that would price the storage differently;
 * - an unreadable billed size is null, so no reading is made from a guess;
 * - an unreadable client scope reaches no client, never every client;
 * - any other value outside its range takes its shipped default.
 * Every one of these is listed in problems(), keyed by the setting, in words
 * an administrator can act on.
 */
final class Settings
{
    public const MODULE = 'relicalbilling';

    /** tbladdons.module of an addon that this module provisions. */
    public const ADDON_MODULE = 'relical';

    public const BILLED_STORED = 'stored';
    public const BILLED_ARCHIVED = 'archived';

    /**
     * The admin notification types SendAdminEmail takes
     * (https://developers.whmcs.com/api-reference/sendadminemail/).
     */
    public const ALERT_TYPES = ['system', 'account', 'support'];

    /** Every setting, in the order the Configure form shows them. */
    public const KEYS = [
        'archive_addon_id',
        'archive_block_price',
        'archive_prices_other',
        'archive_block_gb',
        'archive_floor_blocks',
        'archive_billed_size',
        'recovery_fee',
        'stale_alert_days',
        'catchup_days',
        'pending_alert_hours',
        'overdue_fallback',
        'scope_client_ids',
        'billing_paused',
        'verbose_usage_log',
        'tls_pins',
        'alert_type',
    ];

    /** What applies when a setting has no stored row (plan 4.2, "Default shipped"). */
    private const DEFAULTS = [
        'archive_addon_id' => '',
        'archive_block_price' => '',
        'archive_prices_other' => '',
        'archive_block_gb' => '100',
        'archive_floor_blocks' => '1',
        'archive_billed_size' => self::BILLED_STORED,
        'recovery_fee' => '',
        'stale_alert_days' => '3',
        'catchup_days' => '40',
        'pending_alert_hours' => '24',
        'overdue_fallback' => 'on',
        'scope_client_ids' => '',
        'billing_paused' => '',
        'verbose_usage_log' => '',
        'tls_pins' => '',
        'alert_type' => 'system',
    ];

    /** [minimum, maximum] of each whole-number setting. */
    private const RANGES = [
        'archive_block_gb' => [1, 100_000],
        'archive_floor_blocks' => [0, 1_000],
        'stale_alert_days' => [1, 30],
        'catchup_days' => [32, 90],
        'pending_alert_hours' => [1, 168],
    ];

    /** The form a currency code takes in the terms (mod_relical_terms.prices). */
    public const CURRENCY_CODE = '/^[A-Z0-9]{1,10}$/D';

    private const STORAGE_STOPPED = 'no storage is billed until it is corrected.';

    /**
     * @param array<string, int|null> $otherBlockPrices
     * @param array<string, int|null> $otherRecoveryFees
     * @param list<int> $scopeClientIds
     * @param array<string, string> $tlsPins
     * @param array<string, string> $problems
     */
    private function __construct(
        private readonly ?int $archiveAddonId,
        private readonly ?int $blockPriceCents,
        private readonly array $otherBlockPrices,
        private readonly array $otherRecoveryFees,
        private readonly int $blockGb,
        private readonly int $floorBlocks,
        private readonly bool $storageTermsValid,
        private readonly ?string $billedSize,
        private readonly ?int $recoveryFeeCents,
        private readonly int $staleAlertDays,
        private readonly int $catchupDays,
        private readonly int $pendingAlertHours,
        private readonly bool $overdueFallback,
        private readonly array $scopeClientIds,
        private readonly bool $scopeValid,
        private readonly bool $billingPaused,
        private readonly bool $verboseUsageLog,
        private readonly array $tlsPins,
        private readonly string $alertType,
        private readonly array $problems,
    ) {
    }

    /**
     * The settings as saved now.
     */
    public static function load(Repository $whmcs): self
    {
        return self::fromStored($whmcs->addonModuleSettings(self::MODULE), $whmcs);
    }

    /**
     * The settings from stored rows (setting => value as WHMCS stores it,
     * entities not yet decoded); a setting without a row takes its default.
     * $whmcs is read to check the archiving addon.
     *
     * @param array<string, string> $stored
     */
    public static function fromStored(array $stored, Repository $whmcs): self
    {
        $v = [];
        foreach (self::DEFAULTS as $key => $default) {
            $v[$key] = array_key_exists($key, $stored)
                ? html_entity_decode($stored[$key], ENT_QUOTES | ENT_HTML5, 'UTF-8')
                : $default;
        }
        $problems = [];

        $addonId = self::archiveAddon(trim($v['archive_addon_id']), $whmcs, $problems);

        $blockPrice = trim($v['archive_block_price']);
        $blockPriceCents = null;
        if ($blockPrice === '') {
            $problems['archive_block_price'] = 'Block price is not set: no storage is billed until it is. '
                . 'Once it is set, every month that ran without it is billed at it.';
        } else {
            $blockPriceCents = self::price($blockPrice);
            if ($blockPriceCents === null) {
                $problems['archive_block_price'] = 'Block price "' . $blockPrice . '" is not an amount above zero '
                    . 'with at most two decimals (for example 10.00); ' . self::STORAGE_STOPPED;
            }
        }

        [$otherBlock, $otherRecovery] = self::otherPrices($v['archive_prices_other'], $problems);

        $blockGb = self::whole('archive_block_gb', 'Block size', $v['archive_block_gb'], $problems, self::STORAGE_STOPPED);
        $floor = self::whole('archive_floor_blocks', 'Minimum blocks', $v['archive_floor_blocks'], $problems, self::STORAGE_STOPPED);
        $storageTermsValid = $blockGb !== null && $floor !== null;

        $billedSize = trim($v['archive_billed_size']);
        if ($billedSize !== self::BILLED_STORED && $billedSize !== self::BILLED_ARCHIVED) {
            $problems['archive_billed_size'] = 'Billed size "' . $billedSize . '" is neither "stored" nor "archived"; '
                . 'no new size is read for billing until it is corrected, and the last size read is billed.';
            $billedSize = null;
        }

        $recovery = trim($v['recovery_fee']);
        $recoveryCents = null;
        if ($recovery !== '') {
            $recoveryCents = self::price($recovery);
            if ($recoveryCents === null) {
                $problems['recovery_fee'] = 'Recovery fee "' . $recovery . '" is not an amount above zero '
                    . 'with at most two decimals (for example 1320.00); no recovery fee can be raised until it is corrected.';
            }
        }

        $stale = self::limit('stale_alert_days', 'Stale reading alert (days)', $v['stale_alert_days'], $problems);
        $catchup = self::limit('catchup_days', 'Catch-up after (days)', $v['catchup_days'], $problems);
        $pending = self::limit('pending_alert_hours', 'Pending add-on alert (hours)', $v['pending_alert_hours'], $problems);

        $overdue = self::yesNo('overdue_fallback', 'Overdue fallback', $v['overdue_fallback'], $problems);
        $paused = self::yesNo('billing_paused', 'Pause billing', $v['billing_paused'], $problems);
        $verbose = self::yesNo('verbose_usage_log', 'Detailed usage log', $v['verbose_usage_log'], $problems);

        [$scope, $scopeValid] = self::scope($v['scope_client_ids'], $problems);
        $pins = self::pins($v['tls_pins'], $problems);

        $alertType = trim($v['alert_type']);
        if (!in_array($alertType, self::ALERT_TYPES, true)) {
            $problems['alert_type'] = 'Alert type "' . $alertType . '" is not one of ' . implode(', ', self::ALERT_TYPES)
                . '; alerts are sent as "' . self::DEFAULTS['alert_type'] . '".';
            $alertType = self::DEFAULTS['alert_type'];
        }

        $ordered = [];
        foreach (self::KEYS as $key) {
            if (isset($problems[$key])) {
                $ordered[$key] = $problems[$key];
            }
        }

        return new self(
            archiveAddonId: $addonId,
            blockPriceCents: $blockPriceCents,
            otherBlockPrices: $otherBlock,
            otherRecoveryFees: $otherRecovery,
            blockGb: $blockGb ?? (int) self::DEFAULTS['archive_block_gb'],
            floorBlocks: $floor ?? (int) self::DEFAULTS['archive_floor_blocks'],
            storageTermsValid: $storageTermsValid,
            billedSize: $billedSize,
            recoveryFeeCents: $recoveryCents,
            staleAlertDays: $stale,
            catchupDays: $catchup,
            pendingAlertHours: $pending,
            overdueFallback: $overdue,
            scopeClientIds: $scope,
            scopeValid: $scopeValid,
            billingPaused: $paused,
            verboseUsageLog: $verbose,
            tlsPins: $pins,
            alertType: $alertType,
            problems: $ordered,
        );
    }

    /**
     * The addon module's Configure fields (relicalbilling_config).
     * https://developers.whmcs.com/addon-modules/configuration/
     *
     * @return array<string, array{FriendlyName: string, Type: string, Default: string, Description: string, Size?: string, Rows?: string, Options?: string}>
     */
    public static function fields(): array
    {
        $d = self::DEFAULTS;

        return [
            'archive_addon_id' => [
                'FriendlyName' => 'Email Archiving add-on ID',
                'Type' => 'text', 'Size' => '8', 'Default' => $d['archive_addon_id'],
                'Description' => 'The ID of the product add-on that sells Email Archiving; its module must be Relical for WHMCS. '
                    . 'It is the add-on the client page offers for further domains.',
            ],
            'archive_block_price' => [
                'FriendlyName' => 'Block price',
                'Type' => 'text', 'Size' => '10', 'Default' => $d['archive_block_price'],
                'Description' => 'The monthly price of one storage block in the default currency, for example 10.00 (at most two decimals). '
                    . 'Leave it empty until it is decided: no storage is billed while it is empty, and the months that ran '
                    . 'without it are billed once it is set.',
            ],
            'archive_prices_other' => [
                'FriendlyName' => 'Prices in other currencies',
                'Type' => 'textarea', 'Rows' => '3', 'Default' => $d['archive_prices_other'],
                'Description' => 'One line per currency: CODE=block price, or CODE=block price;recovery fee (for example EUR=0.50;66.00). '
                    . 'A currency or price not listed is converted from the default currency at the WHMCS exchange rate, rounded up to the cent.',
            ],
            'archive_block_gb' => [
                'FriendlyName' => 'Block size (GB)',
                'Type' => 'text', 'Size' => '8', 'Default' => $d['archive_block_gb'],
                'Description' => 'The size of one storage block in decimal gigabytes (1 GB = 1,000,000,000 bytes), 1 to 100,000. '
                    . 'Every started block is billed.',
            ],
            'archive_floor_blocks' => [
                'FriendlyName' => 'Minimum blocks',
                'Type' => 'text', 'Size' => '6', 'Default' => $d['archive_floor_blocks'],
                'Description' => 'The fewest blocks billed each month for an archive on your storage, 0 to 1,000. '
                    . 'An archive on the client\'s own storage bills no blocks.',
            ],
            'archive_billed_size' => [
                'FriendlyName' => 'Billed size',
                'Type' => 'dropdown', 'Options' => self::BILLED_STORED . ',' . self::BILLED_ARCHIVED, 'Default' => $d['archive_billed_size'],
                'Description' => 'stored: the space the archive takes on your storage; archived: the size of the mail archived.',
            ],
            'recovery_fee' => [
                'FriendlyName' => 'Recovery fee',
                'Type' => 'text', 'Size' => '10', 'Default' => $d['recovery_fee'],
                'Description' => 'The fee in the default currency for bringing back an archive that is held after its add-on ended, '
                    . 'for example 1320.00. Leave it empty until it is decided: an archive held after its add-on ended '
                    . 'is not resumed until a fee is set and paid.',
            ],
            'stale_alert_days' => [
                'FriendlyName' => 'Stale size alert (days)',
                'Type' => 'text', 'Size' => '4', 'Default' => $d['stale_alert_days'],
                'Description' => 'Alert when an archive\'s size has not been measured for this many days, 1 to 30.',
            ],
            'catchup_days' => [
                'FriendlyName' => 'Catch-up after (days)',
                'Type' => 'text', 'Size' => '4', 'Default' => $d['catchup_days'],
                'Description' => 'Storage growth that no invoice has carried for this many days is billed on the next invoice the cron creates, 32 to 90.',
            ],
            'pending_alert_hours' => [
                'FriendlyName' => 'Pending add-on alert (hours)',
                'Type' => 'text', 'Size' => '4', 'Default' => $d['pending_alert_hours'],
                'Description' => 'Alert when an Email Archiving add-on has stayed Pending for this many hours, 1 to 168.',
            ],
            'overdue_fallback' => [
                'FriendlyName' => 'Overdue fallback',
                'Type' => 'yesno', 'Default' => 'yes',
                'Description' => 'Suspend and terminate overdue Email Archiving add-ons at the WHMCS suspension and termination days '
                    . 'when WHMCS has not done so itself.',
            ],
            'scope_client_ids' => [
                'FriendlyName' => 'Only these clients',
                'Type' => 'text', 'Size' => '40', 'Default' => $d['scope_client_ids'],
                'Description' => 'Client IDs separated by commas. When set, the module bills, provisions and reconciles only these clients. '
                    . 'Leave it empty for every client.',
            ],
            'billing_paused' => [
                'FriendlyName' => 'Pause billing',
                'Type' => 'yesno', 'Default' => '',
                'Description' => 'Stop adding storage charges while ticked. Storage keeps being measured, and the months that ran '
                    . 'meanwhile are billed when it is unticked.',
            ],
            'verbose_usage_log' => [
                'FriendlyName' => 'Detailed usage log',
                'Type' => 'yesno', 'Default' => '',
                'Description' => 'Write every size read from Plesk to the module log.',
            ],
            'tls_pins' => [
                'FriendlyName' => 'Certificate pins',
                'Type' => 'textarea', 'Rows' => '3', 'Default' => $d['tls_pins'],
                'Description' => 'For a Plesk panel with a self-signed certificate: one line per host, host=SHA-256 fingerprint '
                    . '(64 hexadecimal digits, colons allowed). The certificate is still verified.',
            ],
            'alert_type' => [
                'FriendlyName' => 'Alert type',
                'Type' => 'dropdown', 'Options' => implode(',', self::ALERT_TYPES), 'Default' => $d['alert_type'],
                'Description' => 'The WHMCS admin notification type the module\'s alerts are sent as.',
            ],
        ];
    }

    /** The archiving addon's id (tbladdons.id), or null when not set or not a Relical addon. */
    public function archiveAddonId(): ?int
    {
        return $this->archiveAddonId;
    }

    /** The block price in the default currency, in cents, or null when not set. */
    public function blockPriceCents(): ?int
    {
        return $this->blockPriceCents;
    }

    /**
     * Block prices given for other currencies, by upper-case code: cents, or
     * null when the line gives one that cannot be read (not set). A currency
     * whose line gives no block price is absent: WHMCS's rate applies.
     *
     * @return array<string, int|null>
     */
    public function otherBlockPrices(): array
    {
        return $this->otherBlockPrices;
    }

    /**
     * Recovery fees given for other currencies, as otherBlockPrices().
     *
     * @return array<string, int|null>
     */
    public function otherRecoveryFees(): array
    {
        return $this->otherRecoveryFees;
    }

    public function blockGb(): int
    {
        return $this->blockGb;
    }

    public function blockBytes(): int
    {
        return Blocks::bytesForGb($this->blockGb);
    }

    public function floorBlocks(): int
    {
        return $this->floorBlocks;
    }

    /**
     * False when the block size or the floor is invalid: storage is then
     * priced in no currency until it is corrected.
     */
    public function storageTermsValid(): bool
    {
        return $this->storageTermsValid;
    }

    /** stored or archived; null when the setting cannot be read. */
    public function billedSize(): ?string
    {
        return $this->billedSize;
    }

    /** The recovery fee in the default currency, in cents, or null when not set. */
    public function recoveryFeeCents(): ?int
    {
        return $this->recoveryFeeCents;
    }

    public function staleAlertDays(): int
    {
        return $this->staleAlertDays;
    }

    public function catchupDays(): int
    {
        return $this->catchupDays;
    }

    public function pendingAlertHours(): int
    {
        return $this->pendingAlertHours;
    }

    public function overdueFallback(): bool
    {
        return $this->overdueFallback;
    }

    /**
     * The listed client ids in the order given, each once; empty for every
     * client (when scopeValid()).
     *
     * @return list<int>
     */
    public function scopeClientIds(): array
    {
        return $this->scopeClientIds;
    }

    /** False when the scope cannot be read: the module then acts for no client. */
    public function scopeValid(): bool
    {
        return $this->scopeValid;
    }

    /** Whether the hooks, the converger and the reconciliation act for this client (plan D8). */
    public function inScope(int $clientId): bool
    {
        if (!$this->scopeValid) {
            return false;
        }

        return $this->scopeClientIds === [] || in_array($clientId, $this->scopeClientIds, true);
    }

    public function billingPaused(): bool
    {
        return $this->billingPaused;
    }

    public function verboseUsageLog(): bool
    {
        return $this->verboseUsageLog;
    }

    /**
     * Pinned certificate fingerprints by lower-case host: 64 lower-case
     * hexadecimal digits without colons, as Api\Credentials takes them.
     *
     * @return array<string, string>
     */
    public function tlsPins(): array
    {
        return $this->tlsPins;
    }

    public function alertType(): string
    {
        return $this->alertType;
    }

    /**
     * What an administrator must set or correct, by setting key, in the
     * order of the form; empty when nothing is wrong.
     *
     * @return array<string, string>
     */
    public function problems(): array
    {
        return $this->problems;
    }

    /**
     * Cents for a price above zero with at most two decimals, else null.
     */
    private static function price(string $value): ?int
    {
        try {
            $cents = Money::parse($value);
        } catch (\InvalidArgumentException | \OverflowException) {
            return null;
        }

        return $cents > 0 ? $cents : null;
    }

    /**
     * @param array<string, string> $problems
     */
    private static function archiveAddon(string $value, Repository $whmcs, array &$problems): ?int
    {
        if ($value === '') {
            $problems['archive_addon_id'] = 'Email Archiving add-on ID is not set: the client page offers no add-on for further domains until it is.';

            return null;
        }
        if (preg_match('/^[1-9][0-9]{0,9}$/D', $value) !== 1 || (int) $value > 4_294_967_295) {
            $problems['archive_addon_id'] = 'Email Archiving add-on ID "' . $value . '" is not an add-on ID.';

            return null;
        }
        $addon = $whmcs->addonProduct((int) $value);
        if ($addon === null) {
            $problems['archive_addon_id'] = 'There is no product add-on with ID ' . $value . '.';

            return null;
        }
        if ($addon->module !== self::ADDON_MODULE) {
            $problems['archive_addon_id'] = 'The product add-on with ID ' . $value . ' does not use the module Relical for WHMCS; '
                . 'set its module to Relical for WHMCS, or enter the ID of the Email Archiving add-on.';

            return null;
        }

        return $addon->id;
    }

    /**
     * archive_prices_other: lines CODE=block price[;recovery fee]. A part
     * left empty is not given (WHMCS's rate applies); a part that is not a
     * price, a line that cannot be read and a currency listed twice leave
     * that currency's prices not set (null), never replaced by the rate.
     *
     * @param array<string, string> $problems
     * @return array{array<string, int|null>, array<string, int|null>}
     */
    private static function otherPrices(string $value, array &$problems): array
    {
        $block = [];
        $recovery = [];
        $seen = [];
        $bad = [];
        foreach (preg_split('/\r\n|\r|\n/', $value) ?: [] as $raw) {
            $line = trim($raw);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^([A-Za-z0-9]+)\s*=\s*([^;=]*?)\s*(?:;\s*([^;=]*?)\s*)?$/D', $line, $m) !== 1) {
                if (preg_match('/^([A-Za-z0-9]+)/', $line, $c) === 1) {
                    $code = strtoupper($c[1]);
                    $block[$code] = null;
                    $recovery[$code] = null;
                    $seen[$code] = ($seen[$code] ?? 0) + 1;
                    $bad[] = '"' . $line . '" cannot be read; ' . $code . ' is not priced until it is corrected';
                } else {
                    $bad[] = '"' . $line . '" names no currency';
                }
                continue;
            }
            $code = strtoupper($m[1]);
            $seen[$code] = ($seen[$code] ?? 0) + 1;
            if (preg_match(self::CURRENCY_CODE, $code) !== 1) {
                $block[$code] = null;
                $recovery[$code] = null;
                $bad[] = '"' . $code . '" is not a currency code';
                continue;
            }
            $blockPart = $m[2];
            $recoveryPart = $m[3] ?? '';
            if ($blockPart !== '') {
                $block[$code] = self::price($blockPart);
                if ($block[$code] === null) {
                    $bad[] = $code . ' block price "' . $blockPart . '" is not an amount above zero with at most two decimals';
                }
            }
            if ($recoveryPart !== '') {
                $recovery[$code] = self::price($recoveryPart);
                if ($recovery[$code] === null) {
                    $bad[] = $code . ' recovery fee "' . $recoveryPart . '" is not an amount above zero with at most two decimals';
                }
            }
            if ($blockPart === '' && $recoveryPart === '') {
                $block[$code] = null;
                $recovery[$code] = null;
                $bad[] = '"' . $line . '" gives no price; ' . $code . ' is not priced until it is corrected';
            }
        }
        foreach ($seen as $code => $count) {
            if ($count > 1) {
                $block[$code] = null;
                $recovery[$code] = null;
                $bad[] = $code . ' is listed more than once and is not priced until it is listed once';
            }
        }
        if ($bad !== []) {
            $problems['archive_prices_other'] = 'Prices in other currencies: ' . implode('; ', array_unique($bad)) . '.';
        }

        return [$block, $recovery];
    }

    /**
     * A whole number within its range, else null (listed with $consequence).
     *
     * @param array<string, string> $problems
     */
    private static function whole(string $key, string $name, string $value, array &$problems, string $consequence): ?int
    {
        [$min, $max] = self::RANGES[$key];
        $value = trim($value);
        if (preg_match('/^[0-9]{1,9}$/D', $value) === 1 && (int) $value >= $min && (int) $value <= $max) {
            return (int) $value;
        }
        $problems[$key] = $name . ' "' . $value . '" is not a whole number from '
            . number_format($min) . ' to ' . number_format($max) . '; ' . $consequence;

        return null;
    }

    /**
     * A whole-number limit; out of range or unreadable, its default applies.
     *
     * @param array<string, string> $problems
     */
    private static function limit(string $key, string $name, string $value, array &$problems): int
    {
        $default = (int) self::DEFAULTS[$key];

        return self::whole($key, $name, $value, $problems, 'the default of ' . $default . ' applies until it is corrected.') ?? $default;
    }

    /**
     * WHMCS stores a ticked yesno field as "on" and an unticked one as "".
     *
     * @param array<string, string> $problems
     */
    private static function yesNo(string $key, string $name, string $value, array &$problems): bool
    {
        $v = strtolower(trim($value));
        if (in_array($v, ['on', 'yes', '1', 'true'], true)) {
            return true;
        }
        if (in_array($v, ['', 'off', 'no', '0', 'false'], true)) {
            return false;
        }
        $default = self::DEFAULTS[$key] === 'on';
        $problems[$key] = $name . ' "' . $value . '" is neither ticked nor unticked; it is taken as '
            . ($default ? 'ticked' : 'unticked') . ' until it is saved again.';

        return $default;
    }

    /**
     * @param array<string, string> $problems
     * @return array{list<int>, bool}
     */
    private static function scope(string $value, array &$problems): array
    {
        $value = trim($value);
        if ($value === '') {
            return [[], true];
        }
        $ids = [];
        $bad = [];
        $parts = preg_split('/[\s,;]+/', $value) ?: [];
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            if (preg_match('/^[1-9][0-9]{0,9}$/D', $part) !== 1) {
                $bad[] = '"' . $part . '"';
                continue;
            }
            $id = (int) $part;
            if (!in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        if ($bad !== [] || $ids === []) {
            $problems['scope_client_ids'] = 'Only these clients "' . $value . '" holds '
                . ($bad !== [] ? implode(', ', $bad) . ', which ' . (count($bad) > 1 ? 'are not client IDs' : 'is not a client ID') : 'no client ID')
                . '; the module acts for no client until it is corrected or emptied.';

            return [[], false];
        }

        return [$ids, true];
    }

    /**
     * tls_pins: lines host=SHA-256 fingerprint. A line that cannot be read
     * pins nothing; a host given two different pins is not pinned (its
     * certificate must then pass ordinary verification).
     *
     * @param array<string, string> $problems
     * @return array<string, string>
     */
    private static function pins(string $value, array &$problems): array
    {
        $pins = [];
        $conflicting = [];
        $bad = [];
        foreach (preg_split('/\r\n|\r|\n/', $value) ?: [] as $raw) {
            $line = trim($raw);
            if ($line === '') {
                continue;
            }
            $parts = explode('=', $line, 2);
            if (count($parts) !== 2) {
                $bad[] = '"' . $line . '" is not host=fingerprint';
                continue;
            }
            $host = strtolower(trim($parts[0]));
            $pin = strtolower(str_replace(':', '', trim($parts[1])));
            $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
            if (!$isIp && (strlen($host) > 253
                || preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D', $host) !== 1)) {
                $bad[] = '"' . trim($parts[0]) . '" is not a host name or IP address';
                continue;
            }
            if (preg_match('/^[0-9a-f]{64}$/D', $pin) !== 1) {
                $bad[] = 'the pin of ' . $host . ' is not a SHA-256 fingerprint of 64 hexadecimal digits';
                continue;
            }
            if (isset($pins[$host]) && $pins[$host] !== $pin) {
                $conflicting[$host] = true;
            }
            $pins[$host] = $pin;
        }
        foreach (array_keys($conflicting) as $host) {
            unset($pins[$host]);
            $bad[] = $host . ' has two different pins and is not pinned';
        }
        if ($bad !== []) {
            $problems['tls_pins'] = 'Certificate pins: ' . implode('; ', $bad) . '.';
        }

        return $pins;
    }
}
