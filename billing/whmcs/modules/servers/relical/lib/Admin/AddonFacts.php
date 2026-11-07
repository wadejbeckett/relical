<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Admin;

use Illuminate\Database\Connection;
use WHMCS\Module\Server\Relical\Billing\Blocks;
use WHMCS\Module\Server\Relical\Billing\ChargeLedger;
use WHMCS\Module\Server\Relical\Billing\Day;
use WHMCS\Module\Server\Relical\Billing\Reading;
use WHMCS\Module\Server\Relical\Billing\ReadingStore;
use WHMCS\Module\Server\Relical\Billing\Slot;
use WHMCS\Module\Server\Relical\Billing\TermsStore;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * What the administrator sees of one archiving addon (plan D6): the domain
 * and its Plesk ids, Plesk's state as "Check state" last received it, the
 * size and blocks of the day's reading, the last usage read, and the
 * charged and peak blocks of today's slot. The addon's admin tab
 * (relical_AdminServicesTabFields) shows these facts; the module page shows
 * the same facts from this class, so they are there where WHMCS does not
 * render the tab fields for an addon (plan 5.3 item 13, settled by W25).
 *
 * It only reads the module's own tables and never calls Plesk: a page view
 * costs no call and cannot be slowed by an unreachable server.
 *
 * Every value is plain text; the caller escapes it for HTML.
 */
final class AddonFacts
{
    public const DOMAIN = 'Archived domain';
    public const BINDING = 'Binding';
    public const SERVER = 'Plesk server';
    public const SUBSCRIPTION = 'Plesk subscription';
    public const PLESK_DOMAIN = 'Plesk domain';
    public const ARCHIVE = 'Archive';
    public const STATE = 'Archive state';
    public const ENABLED_BY = 'Enabled by';
    public const FROZEN_BY = 'Frozen by';
    public const MODE = 'Mode';
    public const OWNER = 'Whose storage';
    public const LAST_RUN = 'Last archive run';
    public const SIZE = 'Size';
    public const BLOCKS = 'Billable blocks';
    public const LAST_READ = 'Last usage read';
    public const SLOT = 'This slot';

    /** Every label, in the order of() gives them. */
    public const LABELS = [
        self::DOMAIN, self::BINDING, self::SERVER, self::SUBSCRIPTION, self::PLESK_DOMAIN, self::ARCHIVE,
        self::STATE, self::ENABLED_BY, self::FROZEN_BY, self::MODE, self::OWNER, self::LAST_RUN,
        self::SIZE, self::BLOCKS, self::LAST_READ, self::SLOT,
    ];

    private const NOT_CHECKED = 'not checked yet';

    private const SOURCES = [
        Reading::SOURCE_READ => 'measured',
        Reading::SOURCE_CARRIED => 'last figure carried',
        Reading::SOURCE_ASSUMED => 'assumed at creation',
    ];

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock Factory::now() when null
     */
    public function __construct(
        private readonly Repository $whmcs,
        private readonly ReadingStore $readings,
        private readonly ChargeLedger $ledger,
        private readonly TermsStore $terms,
        private readonly StateSnapshots $states,
        private readonly Settings $settings,
        private readonly \DateTimeZone $zone,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Factory::now();
    }

    /** The facts on WHMCS's own database, time zone and clock. */
    public static function fromWhmcs(): self
    {
        $db = \WHMCS\Database\Capsule::connection();
        if (!$db instanceof Connection) {
            throw new \LogicException('WHMCS gave no database connection');
        }
        $clock = static fn (): \DateTimeImmutable => Factory::now();
        $zone = Day::installationZone();
        $whmcs = new CapsuleRepository($db, $clock);

        return new self(
            $whmcs,
            new ReadingStore($db, $zone),
            new ChargeLedger($db, $zone, $clock),
            new TermsStore($db, $whmcs, $clock),
            new StateSnapshots($db),
            Settings::load($whmcs),
            $zone,
            $clock,
        );
    }

    /** The addon's row on the module page (relative to WHMCS's admin folder). */
    public static function modulePage(int $addonId): string
    {
        return 'addonmodules.php?module=relicalbilling&addon=' . $addonId . '#relical-addon-' . $addonId;
    }

    /**
     * The facts of one addon, label => plain text, always in the same order
     * with every label present.
     *
     * @return array<string, string>
     */
    public function of(int $addonId): array
    {
        $now = ($this->clock)();
        $today = Day::of($now, $this->zone);
        $binding = $this->whmcs->binding($addonId);

        return array_merge(
            $this->domain($binding),
            $this->state($addonId, $now),
            $this->storage($addonId, $today),
        );
    }

    /** @return array<string, string> */
    private function domain(?BindingRow $binding): array
    {
        if ($binding === null) {
            return [
                self::DOMAIN => 'none chosen yet',
                self::BINDING => 'none',
                self::SERVER => 'none',
                self::SUBSCRIPTION => 'none',
                self::PLESK_DOMAIN => 'none',
                self::ARCHIVE => 'none',
            ];
        }

        return [
            self::DOMAIN => $binding->domainName,
            self::BINDING => $binding->state,
            self::SERVER => 'Server record #' . $binding->serverId,
            self::SUBSCRIPTION => $binding->subscriptionId === null
                ? $binding->subscriptionName
                : sprintf('%s (id %d)', $binding->subscriptionName, $binding->subscriptionId),
            self::PLESK_DOMAIN => sprintf(
                'id %s, GUID %s',
                $binding->domainId === null ? 'not known yet' : (string) $binding->domainId,
                $binding->domainGuid === '' ? 'not known yet' : $binding->domainGuid
            ),
            self::ARCHIVE => $binding->archiveId ?? 'not created yet',
        ];
    }

    /** @return array<string, string> */
    private function state(int $addonId, \DateTimeImmutable $now): array
    {
        $last = $this->states->last($addonId, $now);
        if ($last === null) {
            return [
                self::STATE => self::NOT_CHECKED . ': press Check state',
                self::ENABLED_BY => self::NOT_CHECKED,
                self::FROZEN_BY => self::NOT_CHECKED,
                self::MODE => self::NOT_CHECKED,
                self::OWNER => self::NOT_CHECKED,
                self::LAST_RUN => self::NOT_CHECKED,
            ];
        }
        [$status, $checkedAt] = $last;
        $state = $status->state;
        if ($status->isHeld()) {
            $state .= ', archive held';
        }
        if ($status->panelStatus !== 'active') {
            $state .= ', subscription ' . $status->panelStatus . ' in Plesk';
        }

        return [
            self::STATE => sprintf('%s, checked %s', $state, $this->time($checkedAt)),
            self::ENABLED_BY => $status->enabledBy === [] ? 'nothing' : implode(', ', $status->enabledBy),
            self::FROZEN_BY => $status->frozenBy === [] ? 'nothing' : implode(', ', $status->frozenBy),
            self::MODE => $status->mode,
            self::OWNER => self::owner($status->destinationOwner),
            self::LAST_RUN => $status->lastRun === null
                ? 'none yet'
                : sprintf(
                    '%s, last success %s',
                    $this->time(new \DateTimeImmutable($status->lastRun)),
                    $status->lastSuccess === null ? 'none yet' : $this->time(new \DateTimeImmutable($status->lastSuccess))
                ),
        ];
    }

    /** @return array<string, string> */
    private function storage(int $addonId, string $today): array
    {
        $series = $this->readings->series($addonId);
        $latest = $series->through($today)->valueOn($today);
        $slot = $this->slotOf($addonId, $today);
        [$blockBytes, $floor] = $this->blockTerms($slot);

        if ($latest === null) {
            $size = 'not read yet';
            $blocks = 'none yet';
            $lastRead = 'never';
        } else {
            $size = $latest->owner() === Blocks::OWNER_CLIENT
                ? "stored on the client's own storage"
                : sprintf(
                    '%s GB on our storage, %s %s',
                    number_format($latest->billedBytes() / Blocks::BYTES_PER_GB, 1, '.', ''),
                    $latest->source() === Reading::SOURCE_ASSUMED ? 'assumed' : 'measured',
                    $this->time($latest->measuredAt())
                );
            if ($latest->owner() === Blocks::OWNER_CLIENT) {
                $blocks = "0 (the client's own storage)";
            } elseif ($blockBytes === null) {
                $blocks = 'not known: the block size is not set';
            } else {
                $blocks = sprintf(
                    '%d of %s GB',
                    $latest->billableBlocks($blockBytes, $floor),
                    self::gb($blockBytes)
                );
            }
            $lastRead = sprintf('%s (%s)', $this->time($latest->readAt()), self::SOURCES[$latest->source()] ?? $latest->source());
        }

        if ($slot === null) {
            $slotText = 'no slot stored for today yet';
        } else {
            $charged = $this->ledger->slotCharged($addonId, $slot->start()) ?? 0;
            $peak = $series->peakBlocks($slot->start(), Day::earlier($today, $slot->end()), $slot->blockBytes(), $slot->floorBlocks());
            $slotText = sprintf(
                '%s to %s: %s charged, peak %s',
                $slot->start(),
                $slot->end(),
                self::blocks($charged),
                self::blocks($peak)
            );
        }

        return [
            self::SIZE => $size,
            self::BLOCKS => $blocks,
            self::LAST_READ => $lastRead,
            self::SLOT => $slotText,
        ];
    }

    /** The stored slot that holds $today, or null. */
    private function slotOf(int $addonId, string $today): ?Slot
    {
        foreach ($this->ledger->slots($addonId) as $slot) {
            if (strcmp($slot->start(), $today) <= 0 && strcmp($today, $slot->end()) <= 0) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * The block size and floor today's blocks are counted in: the slot's own
     * terms, else the latest terms saved, else the settings as they stand;
     * [null, 0] when the settings' block size or floor cannot be read.
     *
     * @return array{0: int|null, 1: int}
     */
    private function blockTerms(?Slot $slot): array
    {
        if ($slot !== null) {
            return [$slot->blockBytes(), $slot->floorBlocks()];
        }
        $terms = $this->terms->latest();
        if ($terms !== null) {
            return [$terms->blockBytes, $terms->floorBlocks];
        }

        return $this->settings->storageTermsValid() ? [$this->settings->blockBytes(), $this->settings->floorBlocks()] : [null, 0];
    }

    private function time(\DateTimeImmutable $at): string
    {
        return $at->setTimezone($this->zone)->format('Y-m-d H:i');
    }

    private static function owner(string $owner): string
    {
        return match ($owner) {
            Blocks::OWNER_PROVIDER => 'provider (our storage)',
            Blocks::OWNER_CLIENT => "client (the client's own storage)",
            default => $owner,
        };
    }

    private static function gb(int $bytes): string
    {
        return $bytes % Blocks::BYTES_PER_GB === 0
            ? (string) intdiv($bytes, Blocks::BYTES_PER_GB)
            : number_format($bytes / Blocks::BYTES_PER_GB, 1, '.', '');
    }

    private static function blocks(int $blocks): string
    {
        return $blocks === 1 ? '1 block' : $blocks . ' blocks';
    }
}
