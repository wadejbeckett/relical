<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Client;

use Illuminate\Database\Connection;
use WHMCS\Module\Server\Relical\Billing\Blocks;
use WHMCS\Module\Server\Relical\Billing\ChargeLedger;
use WHMCS\Module\Server\Relical\Billing\Day;
use WHMCS\Module\Server\Relical\Billing\ReadingStore;
use WHMCS\Module\Server\Relical\Billing\Slot;
use WHMCS\Module\Server\Relical\Billing\SlotGrid;
use WHMCS\Module\Server\Relical\Billing\TermsStore;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Text\ClientText;
use WHMCS\Module\Server\Relical\Whmcs\AddonRow;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\DateFormat;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * The panel on a hosting service's page in the client area
 * (ClientAreaProductDetailsOutput, plan D6): one block per archiving addon
 * of the service that is Pending, Active or Suspended, with its domain, its
 * state, the space used and billed, and when it last archived; "Choose the
 * domain" for a Pending addon that waits for one, and "Archive another
 * domain" where the client page offers the addon to the logged-in user.
 *
 * It reads only WHMCS's tables and the module's own: it never calls Plesk.
 * It shows nothing for a service the logged-in client does not own, or a
 * client outside the scope guard. A Pending addon whose domain is chosen,
 * whatever keeps it Pending (payment, a held archive), shows "Awaiting
 * activation" and nothing more. Every word comes from ClientText and every
 * value is escaped.
 */
final class ClientPanel
{
    private const SHOWN = ['Pending', 'Active', 'Suspended'];

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @param \Closure(): \DateTimeImmutable $clock */
    public function __construct(
        private readonly Repository $whmcs,
        private readonly Settings $settings,
        private readonly ReadingStore $readings,
        private readonly ChargeLedger $ledger,
        private readonly TermsStore $terms,
        private readonly ArchiveRuns $runs,
        private readonly ClientText $text,
        private readonly \DateTimeZone $zone,
        \Closure $clock,
    ) {
        $this->clock = $clock;
    }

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
            Settings::load($whmcs),
            new ReadingStore($db, $zone),
            new ChargeLedger($db, $zone, $clock),
            new TermsStore($db, $whmcs, $clock),
            new ArchiveRuns($db),
            new ClientText(DateFormat::fromWhmcs($whmcs)),
            $zone,
            $clock,
        );
    }

    /** The panel's HTML for the service, or '' when there is nothing to show this client. */
    public function render(int $serviceId, int $clientId, UserRights $rights): string
    {
        if ($serviceId <= 0 || $clientId <= 0) {
            return '';
        }
        $service = $this->whmcs->service($serviceId);
        if ($service === null || $service->clientId !== $clientId || !$this->settings->inScope($clientId)) {
            return '';
        }
        $addons = [];
        foreach ($this->whmcs->relicalAddons([$clientId]) as $addon) {
            if ($addon->serviceId === $service->id && $addon->clientId === $clientId && in_array($addon->status, self::SHOWN, true)) {
                $addons[] = $addon;
            }
        }
        if ($addons === []) {
            return '';
        }

        $now = ($this->clock)();
        $html = '<div class="card panel panel-default relical-archiving"><div class="card-body panel-body">'
            . '<h3 class="card-title">' . self::e($this->text->title()) . '</h3>';
        foreach ($addons as $addon) {
            $html .= $this->addon($addon, $now);
        }
        if ($rights->may(UserRights::ORDERS) && Offer::for($this->whmcs, $this->settings, $this->terms, $service) !== null) {
            $html .= '<p><a class="btn btn-default btn-secondary" href="' . self::e(ClientPage::url($service->id)) . '">'
                . self::e($this->text->archiveAnother()) . '</a></p>';
        }

        return $html . '</div></div>';
    }

    private function addon(AddonRow $addon, \DateTimeImmutable $now): string
    {
        $binding = $this->whmcs->binding($addon->id);
        $live = $binding !== null && $binding->live();
        $domain = $live ? $binding->domainName : $this->text->noDomainYet();
        $lines = [];
        $button = '';
        if ($addon->status === 'Pending') {
            if ($live) {
                $status = $this->text->statusAwaitingActivation();
            } else {
                $status = $this->text->statusAwaitingDomain();
                $button = '<p><a class="btn btn-primary" href="' . self::e(ClientPage::url($addon->serviceId, $addon->id)) . '">'
                    . self::e($this->text->chooseDomain()) . '</a></p>';
            }
        } else {
            $status = $addon->status === 'Active' ? $this->text->statusActive() : $this->text->statusSuspended();
            if ($live && $binding->state !== BindingRow::CHOSEN) {
                $lines[] = $this->space($addon, Day::of($now, $this->zone));
                $last = $this->runs->last($addon->id, $now);
                $lines[] = $last === null ? $this->text->notArchivedYet() : $this->text->lastArchived(Day::of($last, $this->zone));
            }
            $lines[] = $this->text->manage();
        }

        $html = '<div class="relical-addon"><p><strong>' . self::e($domain) . '</strong> &middot; ' . self::e($status) . '</p>';
        foreach ($lines as $line) {
            $html .= '<p>' . self::e($line) . '</p>';
        }

        return $html . $button . '</div>';
    }

    /**
     * The space used today and what it is billed as: the storage period
     * (slot) that holds today is billed at its highest billable blocks so
     * far, or at what was already charged for it when that is more (plan
     * D3), so the figure is what the client is invoiced for the period and
     * never less, even after usage fell.
     */
    private function space(AddonRow $addon, string $today): string
    {
        $series = $this->readings->series($addon->id)->through($today);
        $reading = $series->valueOn($today);
        if ($reading === null) {
            return $this->text->notMeasured();
        }
        if ($reading->owner() === Blocks::OWNER_CLIENT) {
            return $this->text->ownStorage();
        }
        $slots = $this->ledger->slots($addon->id);
        $stored = $this->storedSlotHolding($slots, $today);
        if ($stored !== null) {
            $blockBytes = $stored->blockBytes();
            $blocks = max(
                $series->peakBlocks($stored->start(), $today, $blockBytes, $stored->floorBlocks()),
                $this->ledger->slotCharged($addon->id, $stored->start()) ?? 0,
            );
        } else {
            $latest = $this->terms->latest();
            if ($latest === null) {
                return $this->text->notMeasured();
            }
            $blockBytes = $latest->blockBytes;
            $start = $this->gridSlotStart($addon, $slots, $today);
            $blocks = $start === null
                ? $reading->billableBlocks($blockBytes, $latest->floorBlocks)
                : $series->peakBlocks($start, $today, $blockBytes, $latest->floorBlocks);
        }

        return $this->text->spaceUsed(
            Figures::usedGb($reading->billedBytes()),
            Figures::exactGb($blocks * $blockBytes),
        );
    }

    /**
     * The stored slot that holds today, or null when none does yet.
     *
     * @param list<Slot> $slots
     */
    private function storedSlotHolding(array $slots, string $today): ?Slot
    {
        foreach ($slots as $slot) {
            if (strcmp($slot->start(), $today) <= 0 && strcmp($today, $slot->end()) <= 0) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * The start of the slot that holds today when it is not stored yet:
     * the latest grid date of the addon's due day on or before today
     * (SlotGrid), never before the addon's registration nor inside a
     * stored slot that ended before today. Null when the addon has no due
     * date to take the grid from.
     *
     * @param list<Slot> $slots
     */
    private function gridSlotStart(AddonRow $addon, array $slots, string $today): ?string
    {
        $due = $addon->nextDueDate ?? $addon->regDate;
        if ($due === null || preg_match('/^\d{4}-\d{2}-\d{2}/', $due) !== 1 || str_starts_with($due, '0000')) {
            return null;
        }
        $grid = SlotGrid::onDueDay(SlotGrid::dueDayOf(substr($due, 0, 10)), $today, $today, null, $this->zone);
        [$year, $month] = Day::parts($today);
        $start = $grid->gridDate($year, $month);
        if (strcmp($start, $today) > 0) {
            $start = $month === 1 ? $grid->gridDate($year - 1, 12) : $grid->gridDate($year, $month - 1);
        }
        if ($addon->regDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}/', $addon->regDate) === 1 && !str_starts_with($addon->regDate, '0000')) {
            $start = Day::later($start, substr($addon->regDate, 0, 10));
        }
        foreach ($slots as $slot) {
            if (strcmp($slot->end(), $today) < 0) {
                $start = Day::later($start, Day::addDays($slot->end(), 1));
            }
        }

        return Day::earlier($start, $today);
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
