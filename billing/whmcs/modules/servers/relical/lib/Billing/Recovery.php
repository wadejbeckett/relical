<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace WHMCS\Module\Server\Relical\Billing;

use Illuminate\Database\Connection;
use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Result\HeldArchive;
use WHMCS\Module\Server\Relical\Api\Result\Usage;
use WHMCS\Module\Server\Relical\Support\AdminMail;
use WHMCS\Module\Server\Relical\Support\Factory;
use WHMCS\Module\Server\Relical\Support\Module;
use WHMCS\Module\Server\Relical\Support\ServerResolver;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Text\AdminText;
use WHMCS\Module\Server\Relical\Text\ClientText;
use WHMCS\Module\Server\Relical\Whmcs\AddonRow;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;
use WHMCS\Module\Server\Relical\Whmcs\CapsuleRepository;
use WHMCS\Module\Server\Relical\Whmcs\DateFormat;
use WHMCS\Module\Server\Relical\Whmcs\InvoiceApi;
use WHMCS\Module\Server\Relical\Whmcs\InvoiceItemRow;
use WHMCS\Module\Server\Relical\Whmcs\RecoveryRow;
use WHMCS\Module\Server\Relical\Whmcs\Repository;

/**
 * The recovery fee (plan D4 "The 12-month hold and the recovery fee", D2.2,
 * example 10 of D3): what a returning client pays before Plesk resumes the
 * archive it holds for the client's domain.
 *
 * - Raise: "Raise recovery fee" on a held archive or on a Pending add-on
 *   the held-archive guard stopped, only for the client whose add-on
 *   archived the domain (a binding of its GUID that was bound, not one
 *   only chosen, such as a Pending add-on of a client the domain moved
 *   to). The archive is read from Plesk's usage document of the server,
 *   matched by the domain's GUID, never taken from the form. The fee is
 *   the frozen terms' recovery fee in the client's currency (the setting,
 *   or the default fee at WHMCS's rate, rounded up to the cent), raised
 *   as one billable item of quantity 1, invoiced on WHMCS's next cron
 *   run, with the text "Email archive recovery for <domain>". It is
 *   recorded first, open, with the server record and Plesk's purge date,
 *   and only one recovery per archive is open at a time (a unique key):
 *   it is refused while another is open (raised and not paid, or paid,
 *   even after it was void, and neither used nor credited), for an
 *   archive past its purge date, for one of two archives Plesk holds for
 *   the domain, without a fee set in the client's currency, for a client
 *   outside the scope guard, and while billing is paused. A Pending
 *   add-on of the client that holds the domain's GUID is named on it.
 * - Paid: InvoicePaid on an invoice carrying the billable item's line
 *   (type Item, relid the billable item), not cancelled and of at least
 *   the fee, marks it paid, once; a line paid for less is mailed and pays
 *   nothing. The cron finds a paid line the hook missed. A Pending add-on
 *   named on it, or one of the client that holds the GUID by then, is
 *   created by the converger, whose create resumes the archive and marks
 *   the recovery used (HeldGuard); otherwise the administrator is mailed
 *   to have the client order the add-on again or to restore the mail in
 *   Plesk. A fee paid while another of the same hold is paid (used or not)
 *   is mailed to the administrator to credit, and opens nothing; so is a
 *   fee paid after Plesk let go of the archive. A credited fee (marked so
 *   on the administrator page) opens no guard and stops no other fee.
 * - Void: a recovery WHMCS will never ask the client to pay (its billable
 *   item was never raised, was set not to be invoiced before it was, or
 *   went only on cancelled invoices) stops no other being raised. One
 *   whose billable item is gone and of which no line is found is void
 *   only when no line with its text is on the client's invoices.
 *
 * The client is never mailed by the module (WHMCS sends its own invoice);
 * nothing here deletes or purges an archive, a billable item or an
 * invoice.
 */
final class Recovery
{
    /** A recovery recorded this recently may still be in its raise. */
    public const RESOLVE_AFTER_MINUTES = 30;

    private const DONT_INVOICE = 0;

    private const FORMAT = 'Y-m-d H:i:s';

    /** The administrator page's button that marks a paid fee credited (Admin\AdminPage::CREDIT_RECOVERY). */
    public const CREDIT = 'Mark credited';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @var \Closure(string): void */
    private readonly \Closure $activity;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock Factory::now() by default
     * @param (\Closure(string): void)|null $activity logActivity() by default
     */
    public function __construct(
        private readonly Repository $whmcs,
        private readonly TermsStore $terms,
        private readonly InvoiceApi $api,
        private readonly AdminMail $mail,
        private readonly ServerResolver $servers,
        private readonly ClientText $text,
        ?\Closure $clock = null,
        ?\Closure $activity = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Factory::now();
        $this->activity = $activity ?? static function (string $message): void {
            if (function_exists('logActivity')) {
                logActivity($message);
            }
        };
    }

    /** The recovery fee on WHMCS's own database, API, settings and clock. */
    public static function fromWhmcs(): self
    {
        $db = \WHMCS\Database\Capsule::connection();
        if (!$db instanceof Connection) {
            throw new \LogicException('WHMCS gave no database connection');
        }
        $clock = static fn (): \DateTimeImmutable => Factory::now();
        $whmcs = new CapsuleRepository($db, $clock);
        $settings = Settings::load($whmcs);

        return new self(
            $whmcs,
            new TermsStore($db, $whmcs, $clock),
            new InvoiceApi(),
            new AdminMail($settings->alertType()),
            new ServerResolver($whmcs, $settings->tlsPins()),
            new ClientText(DateFormat::fromWhmcs($whmcs)),
            $clock,
        );
    }

    // ---- raise -------------------------------------------------------------

    /**
     * "Raise recovery fee" on a held archive of server record $serverId,
     * for client $clientId, whose add-on archived its domain.
     *
     * @throws RecoveryRefusedException nothing was raised
     */
    public function raiseForArchive(int $serverId, string $archiveId, int $clientId, string $actor): RecoveryRow
    {
        $settings = $this->allowed($clientId);
        $archive = null;
        foreach ($this->usage($serverId, $settings)->heldArchives as $held) {
            if ($held->archiveId === $archiveId) {
                $archive = $held;
                break;
            }
        }
        if ($archive === null) {
            throw new RecoveryRefusedException(sprintf(
                'Plesk on server record #%d holds no archive %s now; no recovery fee was raised.',
                $serverId,
                $archiveId
            ));
        }
        $this->keptFor($archive, $clientId, null);

        return $this->raise($archive, $serverId, $clientId, $this->waitingAddon($clientId, $archive->lastDomain->guid), $actor);
    }

    /**
     * "Raise recovery fee" on a Pending add-on stopped by the held-archive
     * guard: for the archive Plesk holds for the domain chosen for it.
     *
     * @throws RecoveryRefusedException nothing was raised
     */
    public function raiseForAddon(int $addonId, string $actor): RecoveryRow
    {
        $addon = $this->whmcs->addon($addonId);
        if ($addon === null || $this->whmcs->addonProduct($addon->addonProductId)?->module !== Module::SERVER_MODULE) {
            throw new RecoveryRefusedException(sprintf('Add-on %d is not an Email Archiving add-on of %s; nothing was raised.', $addonId, Module::DISPLAY_NAME));
        }
        if ($addon->status !== 'Pending') {
            throw new RecoveryRefusedException(sprintf(
                'Add-on %d is %s: a recovery fee is raised here only for a Pending add-on; raise it on the held archive instead. Nothing was raised.',
                $addonId,
                $addon->status
            ));
        }
        $binding = $this->whmcs->binding($addonId);
        if ($binding === null || !$binding->live() || $binding->domainGuid === '') {
            throw new RecoveryRefusedException(sprintf('Add-on %d archives no domain yet: set its domain first. Nothing was raised.', $addonId));
        }
        $settings = $this->allowed($addon->clientId);
        $held = $this->usage($binding->serverId, $settings)->heldForGuid($binding->domainGuid);
        if ($held === []) {
            throw new RecoveryRefusedException(sprintf(
                'Plesk holds no archive of %s now (an archive ended moments ago is held at the next run of Relical for Plesk); no recovery fee was raised.',
                $binding->domainName
            ));
        }
        if (count($held) > 1) {
            throw new RecoveryRefusedException(sprintf(
                'Plesk holds %d archives of %s (%s): raise the fee of the one to resume on the Held archives tab. Nothing was raised.',
                count($held),
                $binding->domainName,
                implode(', ', array_map(static fn (HeldArchive $h): string => $h->archiveId, $held))
            ));
        }

        $this->keptFor($held[0], $addon->clientId, $addonId);

        return $this->raise($held[0], $binding->serverId, $addon->clientId, $addonId, $actor);
    }

    /**
     * Refuses unless an add-on of the client, other than $except (the
     * Pending add-on the fee is raised on), archived the domain: its
     * binding of the GUID was bound, not only chosen. A domain moved in
     * Plesk to another client's subscription is chosen by that client's
     * add-on, but the archive Plesk holds is the mail of the client whose
     * add-on archived it.
     *
     * @throws RecoveryRefusedException
     */
    private function keptFor(HeldArchive $archive, int $clientId, ?int $except): void
    {
        $kept = [];
        foreach ($this->whmcs->bindingsForGuid($archive->lastDomain->guid) as $binding) {
            if ($binding->addonId === $except || !self::archived($binding)) {
                continue;
            }
            if ($binding->clientId === $clientId) {
                return;
            }
            $kept[$binding->clientId][] = $binding->addonId;
        }
        $whose = [];
        foreach ($kept as $client => $addons) {
            $whose[] = sprintf('client #%d (add-on %s)', $client, implode(', ', $addons));
        }
        throw new RecoveryRefusedException(sprintf(
            'No add-on of client #%d archived %s%s; a recovery fee is raised only for the client whose add-on archived it. Nothing was raised.',
            $clientId,
            $archive->lastDomain->name,
            $whose === [] ? '' : ': its archive was kept for ' . implode(' and ', $whose)
        ));
    }

    /** Whether the binding archived its domain: bound once, not only chosen. */
    private static function archived(BindingRow $binding): bool
    {
        return $binding->boundAt !== null || in_array($binding->state, [BindingRow::BOUND, BindingRow::ENDED], true);
    }

    private function raise(HeldArchive $archive, int $serverId, int $clientId, ?int $pendingAddonId, string $actor): RecoveryRow
    {
        $now = ($this->clock)();
        $domain = $archive->lastDomain->name;
        if (new \DateTimeImmutable($archive->purgeDue) <= $now) {
            throw new RecoveryRefusedException(sprintf(
                'The archive of %s was due to be purged on %s: Plesk may purge it at any time, so no recovery fee is raised for it.',
                $domain,
                (new \DateTimeImmutable($archive->purgeDue))->setTimezone($now->getTimezone())->format('Y-m-d H:i')
            ));
        }
        $currency = $this->whmcs->clientCurrency($clientId);
        if ($currency === null) {
            throw new RecoveryRefusedException(sprintf('Client #%d has no currency WHMCS knows; no recovery fee was raised.', $clientId));
        }
        $cents = $this->terms->sync($actor)->recoveryCents($currency->code);
        if ($cents === null || $cents < 1) {
            throw new RecoveryRefusedException(sprintf(
                'No recovery fee is set in %s: set "Recovery fee" (and, for another currency, "Prices in other currencies" or its WHMCS exchange rate) under the addon module\'s settings. Nothing was raised.',
                $currency->code
            ));
        }
        foreach ($this->whmcs->recoveriesForArchive($archive->archiveId) as $existing) {
            if ($existing->blocks() && $existing->paidAt === null) {
                $existing = $this->judge($existing);
            }
            if ($existing->blocks()) {
                throw new RecoveryRefusedException(self::stillOpen($existing));
            }
        }

        $id = $this->whmcs->addRecovery(
            $archive->archiveId,
            $archive->lastDomain->guid,
            $domain,
            $clientId,
            $pendingAddonId,
            $cents,
            $currency->code,
            $actor,
            $now->format(self::FORMAT),
            $serverId,
            (new \DateTimeImmutable($archive->purgeDue))->setTimezone($now->getTimezone())->format(self::FORMAT),
        );
        if ($id === null) {
            throw new RecoveryRefusedException(sprintf('Another recovery fee for the archive of %s was raised at the same time; this one was not.', $domain));
        }
        $description = $this->text->recovery($domain);
        try {
            $billableId = $this->api->addBillableItem($clientId, $description, $cents);
        } catch (\Throwable $e) {
            $row = $this->whmcs->recovery($id);
            $found = $row === null ? null : $this->findBillable($row);
            if ($found === null) {
                $this->whmcs->voidRecovery($id, 'WHMCS did not raise its billable item: ' . $e->getMessage(), ($this->clock)()->format(self::FORMAT));
                throw new RecoveryRefusedException(sprintf('WHMCS did not raise the recovery fee for %s: %s Nothing was raised.', $domain, self::sentence($e->getMessage())));
            }
            $billableId = $found;
        }
        $this->whmcs->setRecoveryBillable($id, $billableId);
        $this->log(sprintf(
            'recovery fee #%d for %s (archive %s) raised by %s for client #%d%s: %s as billable item #%d',
            $id,
            $domain,
            $archive->archiveId,
            $actor,
            $clientId,
            $pendingAddonId === null ? '' : ', add-on ' . $pendingAddonId,
            AdminText::money($cents, $currency->code),
            $billableId
        ));

        return $this->whmcs->recovery($id) ?? throw new \LogicException('recovery #' . $id . ' was not kept');
    }

    // ---- paid --------------------------------------------------------------

    /**
     * InvoicePaid: every recovery whose billable item's line is on the
     * invoice, not cancelled and of at least the fee, is marked paid, once,
     * for an invoice of a client in scope; a line of less is mailed.
     */
    public function onInvoicePaid(int $invoiceId): void
    {
        $invoice = $this->whmcs->invoice($invoiceId);
        if ($invoice === null || $invoice->status !== 'Paid' || !Settings::load($this->whmcs)->inScope($invoice->clientId)) {
            return;
        }
        $lines = $this->whmcs->invoiceItems($invoiceId);
        foreach ($lines as $line) {
            if ($line->type !== 'Item' || $line->relId < 1) {
                continue;
            }
            $recovery = $this->whmcs->recoveryForBillable($line->relId);
            if ($recovery === null) {
                continue;
            }
            if (self::pays($recovery, $line)) {
                $this->paid($recovery, $invoiceId);
            } elseif (!$line->cancelled && $line->clientId === $recovery->clientId && $recovery->paidAt === null) {
                $this->paidShort($recovery, $line);
            }
        }
        foreach ($this->whmcs->unpaidRecoveries() as $recovery) {
            if ($recovery->billableId !== null || $recovery->clientId !== $invoice->clientId) {
                continue;
            }
            // Raised without its billable item recorded (the process
            // stopped in between): found by its line's text and amount.
            foreach ($lines as $line) {
                if ($this->isLineOf($recovery, $line) && $this->whmcs->recoveryForBillable($line->relId) === null
                    && $this->whmcs->setRecoveryBillable($recovery->id, $line->relId)) {
                    $this->paid($recovery, $invoiceId);
                    break;
                }
            }
        }
    }

    /**
     * The cron: each recovery not yet paid or void is judged again, so a
     * payment the hook missed is found and one WHMCS will never ask for
     * is void.
     */
    public function settleOpen(): void
    {
        $settings = Settings::load($this->whmcs);
        foreach ($this->whmcs->unpaidRecoveries() as $recovery) {
            if (!$settings->inScope($recovery->clientId)) {
                continue;
            }
            try {
                $this->judge($recovery);
            } catch (\Throwable $e) {
                $this->log(sprintf('recovery fee #%d for %s could not be checked: %s', $recovery->id, $recovery->domainName, $e->getMessage()));
            }
        }
    }

    /**
     * Marks the recovery paid on the invoice and hands what it opens on:
     * the Pending add-on waiting for it to the converger, else a mail.
     */
    private function paid(RecoveryRow $recovery, int $invoiceId): void
    {
        $at = ($this->clock)()->format(self::FORMAT);
        if (!$this->whmcs->markRecoveryPaid($recovery->id, $invoiceId, $at)) {
            return;
        }
        $this->log(sprintf('recovery fee #%d for %s paid on invoice #%d', $recovery->id, $recovery->domainName, $invoiceId));
        $recovery = $this->whmcs->recovery($recovery->id) ?? $recovery;
        if ($recovery->voidedAt !== null) {
            // Void (its invoice cancelled, say) and then paid all the same:
            // it holds the archive's key again, so nothing more is raised.
            $this->whmcs->reopenRecovery($recovery->id);
        }
        // Every other fee of the archive paid in the same hold (used or
        // not: one used after this fee was raised resumed the archive this
        // fee was raised to resume), and every one still open.
        $twice = [];
        $paidTwice = false;
        foreach ($this->whmcs->recoveriesForArchive($recovery->archiveId) as $other) {
            if ($other->id === $recovery->id || $other->creditedAt !== null) {
                continue;
            }
            if ($other->paidAt !== null) {
                if ($other->usedAt === null || self::notBefore($other->usedAt, $recovery->raisedAt)) {
                    $twice[] = $other;
                    $paidTwice = true;
                }
            } elseif ($other->blocks()) {
                $twice[] = $other;
            }
        }
        if ($twice !== []) {
            $this->mail->send(
                sprintf('Recovery fee paid twice for %s', $recovery->domainName),
                sprintf(
                    "Recovery fee #%d for %s (archive %s) was paid on invoice #%d while %s for the same archive. Credit the client one of the fees paid and press \"%s\" on it under Addons > %s > Held archives, or cancel the invoice of the one not paid.",
                    $recovery->id,
                    $recovery->domainName,
                    $recovery->archiveId,
                    $invoiceId,
                    implode(' and ', array_map(static fn (RecoveryRow $o): string => sprintf(
                        'recovery fee #%d is %s',
                        $o->id,
                        $o->paidAt !== null
                            ? 'paid' . ($o->invoiceId === null ? '' : ' on invoice #' . $o->invoiceId) . ($o->usedAt === null ? '' : ' and used')
                            : 'still open'
                    ), $twice)),
                    self::CREDIT,
                    Module::DISPLAY_NAME
                )
            );
        }
        if ($paidTwice) {
            // Another fee paid for this hold resumes (or resumed) the
            // archive: this one opens nothing until it is credited.
            $this->log(sprintf('recovery fee #%d for %s was paid while another for the same hold is paid: it waits to be credited', $recovery->id, $recovery->domainName));

            return;
        }
        if ($this->archiveGone($recovery, $invoiceId)) {
            return;
        }

        $named = $recovery->pendingAddonId === null ? null : $this->whmcs->addon($recovery->pendingAddonId);
        if ($named !== null && $named->status === 'Pending') {
            $this->log(sprintf('add-on %d waits for recovery fee #%d: the cron creates it and resumes the archive of %s', $named->id, $recovery->id, $recovery->domainName));

            return;
        }
        $waiting = $this->waitingAddon($recovery->clientId, $recovery->domainGuid);
        if ($waiting !== null && $this->whmcs->attachRecoveryAddon($recovery->id, $recovery->pendingAddonId, $waiting)) {
            $this->log(sprintf('add-on %d waits for recovery fee #%d: the cron creates it and resumes the archive of %s', $waiting, $recovery->id, $recovery->domainName));

            return;
        }
        $this->mail->send(
            sprintf('Recovery paid for %s', $recovery->domainName),
            sprintf(
                "Recovery paid for %s: order its Email archiving add-on (it resumes the held archive), or restore the mail in Plesk.\n\n"
                . "Recovery fee #%d, %s, paid on invoice #%d by client #%d; archive %s.",
                $recovery->domainName,
                $recovery->id,
                AdminText::money($recovery->amountCents, $recovery->currencyCode),
                $invoiceId,
                $recovery->clientId,
                $recovery->archiveId
            )
        );
    }

    // ---- judging an unpaid recovery ------------------------------------

    /**
     * An unpaid recovery as WHMCS now has it: paid when a line of its
     * billable item is on a Paid invoice, void when WHMCS will never ask
     * for it, else unchanged. The recovery as it then is.
     */
    private function judge(RecoveryRow $recovery): RecoveryRow
    {
        $now = ($this->clock)();
        $at = $now->format(self::FORMAT);
        if ($recovery->billableId === null) {
            if (new \DateTimeImmutable($recovery->raisedAt) > $now->modify('-' . self::RESOLVE_AFTER_MINUTES . ' minutes')) {
                // Still being raised, perhaps: left alone.
                return $recovery;
            }
            $found = $this->findBillable($recovery);
            if ($found === null) {
                $this->void($recovery, 'its billable item was never raised in WHMCS', $at);

                return $this->whmcs->recovery($recovery->id) ?? $recovery;
            }
            $this->whmcs->setRecoveryBillable($recovery->id, $found);
            $recovery = $this->whmcs->recovery($recovery->id) ?? $recovery;
        }
        $billableId = (int) $recovery->billableId;
        $lines = $this->whmcs->billableInvoiceItems($billableId);
        $invoices = $this->whmcs->invoices(array_values(array_unique(array_map(static fn (InvoiceItemRow $l): int => $l->invoiceId, $lines))));
        $live = [];
        foreach ($lines as $line) {
            if ($line->clientId !== $recovery->clientId) {
                continue;
            }
            $invoice = $invoices[$line->invoiceId] ?? null;
            if ($invoice === null || $line->cancelled || $invoice->status === 'Cancelled') {
                continue;
            }
            if ($invoice->status === 'Paid' && self::pays($recovery, $line)) {
                $this->paid($recovery, $invoice->id);

                return $this->whmcs->recovery($recovery->id) ?? $recovery;
            }
            // Unpaid, or paid for less than the fee: still asked for.
            $live[] = $line;
        }
        if ($live !== []) {
            return $recovery;
        }
        $billable = $this->whmcs->billableItem($billableId);
        $again = $billable !== null && $billable->invoiceCount === 0 && $billable->invoiceAction !== self::DONT_INVOICE;
        if ($again) {
            // Not invoiced yet, or its line went with an invoice that was
            // deleted or cancelled and WHMCS will invoice the item again:
            // still asked for.
            return $recovery;
        }
        if ($lines !== []) {
            $last = $lines[count($lines) - 1];
            $this->void($recovery, sprintf(
                ($invoices[$last->invoiceId] ?? null)?->status === 'Cancelled' || !$last->cancelled ? 'its invoice #%d was cancelled' : 'its line on invoice #%d was cancelled',
                $last->invoiceId
            ), $at);
        } elseif ($billable !== null && $billable->invoiceCount === 0) {
            $this->void($recovery, sprintf('its billable item #%d is set not to be invoiced', $billableId), $at);
        } else {
            // Deleted, or counted as invoiced, with no line of it found by
            // its id: a line with its text that is still asked for (or
            // paid) is followed; without one it is void.
            foreach ($this->whmcs->clientItemsByDescription($recovery->clientId, $this->text->recovery($recovery->domainName)) as $line) {
                $invoice = $this->whmcs->invoice($line->invoiceId);
                if ($invoice === null || $line->cancelled || $invoice->status === 'Cancelled' || $line->amountCents !== $recovery->amountCents) {
                    continue;
                }
                if ($invoice->status === 'Paid') {
                    $this->paid($recovery, $invoice->id);
                }

                return $this->whmcs->recovery($recovery->id) ?? $recovery;
            }
            $this->void($recovery, $billable === null
                ? sprintf('its billable item #%d was deleted in WHMCS and no invoice line of it was found', $billableId)
                : sprintf('billable item #%d counts as invoiced but no invoice line of it was found', $billableId), $at);
        }

        return $this->whmcs->recovery($recovery->id) ?? $recovery;
    }

    private function void(RecoveryRow $recovery, string $reason, string $at): void
    {
        if ($this->whmcs->voidRecovery($recovery->id, $reason, $at)) {
            $this->log(sprintf('recovery fee #%d for %s is void: %s; another can be raised for the archive', $recovery->id, $recovery->domainName, $reason));
        }
    }

    /**
     * The billable item of the client with the recovery's text and amount
     * that no other recovery holds: the one WHMCS raised for it when its id
     * was not recorded.
     */
    private function findBillable(RecoveryRow $recovery): ?int
    {
        $text = $this->text->recovery($recovery->domainName);
        foreach ($this->whmcs->billableItemsForClient($recovery->clientId) as $item) {
            if ($item->description === $text && $item->amountCents === $recovery->amountCents
                && $this->whmcs->recoveryForBillable($item->id) === null) {
                return $item->id;
            }
        }

        return null;
    }

    /** Whether a line of the fee pays it: not cancelled, the fee's client, and at least the fee. */
    private static function pays(RecoveryRow $recovery, InvoiceItemRow $line): bool
    {
        return !$line->cancelled && $line->clientId === $recovery->clientId && $line->amountCents >= $recovery->amountCents;
    }

    /** A paid line of the fee for less than the fee: it pays nothing, and the administrator is told. */
    private function paidShort(RecoveryRow $recovery, InvoiceItemRow $line): void
    {
        $this->log(sprintf('recovery fee #%d for %s: its line on invoice #%d was paid for %s, less than the fee; it is not counted as paid', $recovery->id, $recovery->domainName, $line->invoiceId, AdminText::money($line->amountCents, $recovery->currencyCode)));
        $this->mail->send(
            sprintf('Recovery fee paid short for %s', $recovery->domainName),
            sprintf(
                "The line of recovery fee #%d for %s on invoice #%d was paid for %s, less than the fee of %s, so the fee is not counted as paid and the held archive is not resumed. The fee stays open until a line of the whole fee is paid: correct the line to the fee and have the client pay the rest, or credit the client what was paid.",
                $recovery->id,
                $recovery->domainName,
                $line->invoiceId,
                AdminText::money($line->amountCents, $recovery->currencyCode),
                AdminText::money($recovery->amountCents, $recovery->currencyCode)
            )
        );
    }

    /**
     * Whether Plesk no longer holds the archive of a fee just paid (purged,
     * or restored by other means): the administrator is then mailed to
     * credit it, and no add-on waits for it. False when Plesk cannot be
     * read: the held-archive guard checks the archive again at the create.
     */
    private function archiveGone(RecoveryRow $recovery, int $invoiceId): bool
    {
        if ($recovery->serverId === null) {
            return false;
        }
        try {
            $held = $this->readUsage($recovery->serverId, Settings::load($this->whmcs))->heldArchives;
        } catch (\Throwable $e) {
            $this->log(sprintf('recovery fee #%d for %s: the held archives of server record #%d could not be read (%s); the create checks the archive again', $recovery->id, $recovery->domainName, $recovery->serverId, $e->getMessage()));

            return false;
        }
        foreach ($held as $archive) {
            if ($archive->archiveId === $recovery->archiveId) {
                return false;
            }
        }
        $waiting = $recovery->pendingAddonId;
        if ($waiting !== null) {
            $this->whmcs->attachRecoveryAddon($recovery->id, $waiting, null);
        }
        $this->log(sprintf('recovery fee #%d for %s was paid after Plesk let go of archive %s: it waits to be credited', $recovery->id, $recovery->domainName, $recovery->archiveId));
        $this->mail->send(
            sprintf('Recovery paid for %s, whose archive Plesk no longer holds', $recovery->domainName),
            sprintf(
                "Recovery fee #%d for %s, %s, was paid on invoice #%d by client #%d, but Plesk on server record #%d no longer holds archive %s (purged, or restored by other means, since the fee was raised): nothing can be resumed with it, so credit the client the fee and press \"%s\" on it under Addons > %s > Held archives.%s",
                $recovery->id,
                $recovery->domainName,
                AdminText::money($recovery->amountCents, $recovery->currencyCode),
                $invoiceId,
                $recovery->clientId,
                $recovery->serverId,
                $recovery->archiveId,
                self::CREDIT,
                Module::DISPLAY_NAME,
                $waiting === null ? '' : sprintf(' Add-on %d no longer waits for it: it is created with a new archive like any other order.', $waiting)
            )
        );

        return true;
    }

    /** Whether time $at is not before time $since (both in WHMCS's time zone). */
    private static function notBefore(string $at, string $since): bool
    {
        return (new \DateTimeImmutable($at))->getTimestamp() >= (new \DateTimeImmutable($since))->getTimestamp();
    }

    private function isLineOf(RecoveryRow $recovery, InvoiceItemRow $line): bool
    {
        return $line->type === 'Item' && $line->relId > 0 && !$line->cancelled
            && $line->clientId === $recovery->clientId
            && $line->amountCents === $recovery->amountCents
            && $line->description === $this->text->recovery($recovery->domainName);
    }

    // ---- helpers -------------------------------------------------------

    /** The settings, when a fee may be raised for the client now. */
    private function allowed(int $clientId): Settings
    {
        $settings = Settings::load($this->whmcs);
        if (!$settings->scopeValid() || !$settings->inScope($clientId)) {
            throw new RecoveryRefusedException(sprintf('%s is limited to test clients, and client #%d is not one; nothing was raised.', Module::DISPLAY_NAME, $clientId));
        }
        if ($settings->billingPaused()) {
            throw new RecoveryRefusedException('Billing is paused: no recovery fee is raised until "Pause billing" is switched off. Nothing was raised.');
        }

        return $settings;
    }

    private function usage(int $serverId, Settings $settings): Usage
    {
        try {
            return $this->readUsage($serverId, $settings);
        } catch (\Throwable $e) {
            throw new RecoveryRefusedException(sprintf(
                'The held archives of server record #%d could not be read: %s Nothing was raised.',
                $serverId,
                self::sentence($e->getMessage())
            ));
        }
    }

    /** Plesk's usage document of the server record; a failure's message has the key masked. */
    private function readUsage(int $serverId, Settings $settings): Usage
    {
        $credentials = null;
        try {
            $credentials = $this->servers->forServer($serverId)->credentials;

            return ControlClient::forServer($credentials, $settings->verboseUsageLog())->usage();
        } catch (\Throwable $e) {
            throw new \RuntimeException($credentials === null ? $e->getMessage() : $credentials->mask($e->getMessage()), 0, $e);
        }
    }

    /**
     * The Pending add-on of the client whose live binding holds the GUID
     * (the GUID lock allows one): the add-on the held-archive guard stopped.
     */
    private function waitingAddon(int $clientId, string $guid): ?int
    {
        foreach ($this->whmcs->bindingsForGuid($guid) as $binding) {
            if (!$binding->live() || $binding->clientId !== $clientId) {
                continue;
            }
            $addon = $this->whmcs->addon($binding->addonId);
            if ($addon instanceof AddonRow && $addon->status === 'Pending' && $addon->clientId === $clientId) {
                return $addon->id;
            }
        }

        return null;
    }

    private static function stillOpen(RecoveryRow $open): string
    {
        return sprintf(
            'Recovery fee #%d for %s (%s, raised %s by %s) is %s; a second is not raised while it is.',
            $open->id,
            $open->domainName,
            AdminText::money($open->amountCents, $open->currencyCode),
            $open->raisedAt,
            $open->raisedBy,
            $open->paidAt !== null
                ? sprintf('paid and waits for the add-on whose create resumes the archive (credited to the client instead? press "%s" on it under the Held archives tab first)', self::CREDIT)
                : ($open->billableId === null ? 'still being raised' : 'not paid yet (billable item #' . $open->billableId . ')')
        );
    }

    private static function sentence(string $text): string
    {
        $text = rtrim($text);

        return $text === '' || str_ends_with($text, '.') ? $text : $text . '.';
    }

    private function log(string $message): void
    {
        try {
            ($this->activity)(Module::DISPLAY_NAME . ': ' . $message);
        } catch (\Throwable) {
            // The log is a convenience; it never stops the fee.
        }
    }
}
