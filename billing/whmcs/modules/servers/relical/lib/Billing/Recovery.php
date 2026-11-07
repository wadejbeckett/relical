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
 * - Raise: "Raise recovery fee" on a held archive (for the client whose
 *   add-on archived its domain) or on a Pending add-on the held-archive
 *   guard stopped. The archive is read from Plesk's usage document of the
 *   server, matched by the domain's GUID, never taken from the form. The
 *   fee is the frozen terms' recovery fee in the client's currency (the
 *   setting, or the default fee at WHMCS's rate, rounded up to the cent),
 *   raised as one billable item of quantity 1, invoiced on WHMCS's next
 *   cron run, with the text "Email archive recovery for <domain>". It is
 *   recorded first, open, and only one recovery per archive is open at a
 *   time (a unique key): it is refused while another is open (raised and
 *   not paid, or paid and not yet used), for an archive past its purge
 *   date, without a fee set in the client's currency, for a client outside
 *   the scope guard, and while billing is paused. A Pending add-on of the
 *   client that holds the domain's GUID is named on it.
 * - Paid: InvoicePaid on an invoice carrying the billable item's line
 *   (type Item, relid the billable item) marks it paid, once; the cron
 *   finds a paid line the hook missed. A Pending add-on named on it, or
 *   one of the client that holds the GUID by then, is created by the
 *   converger, whose create resumes the archive and marks the recovery
 *   used (HeldGuard); otherwise the administrator is mailed to have the
 *   client order the add-on again or to restore the mail in Plesk. A second
 *   fee paid for one archive is mailed to the administrator to credit.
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
        $archived = false;
        foreach ($this->whmcs->bindingsForGuid($archive->lastDomain->guid) as $binding) {
            $archived = $archived || $binding->clientId === $clientId;
        }
        if (!$archived) {
            throw new RecoveryRefusedException(sprintf(
                'No add-on of client #%d archived %s; a recovery fee is raised only for the client whose add-on archived it. Nothing was raised.',
                $clientId,
                $archive->lastDomain->name
            ));
        }

        return $this->raise($archive, $clientId, $this->waitingAddon($clientId, $archive->lastDomain->guid), $actor);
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

        return $this->raise($held[0], $addon->clientId, $addonId, $actor);
    }

    private function raise(HeldArchive $archive, int $clientId, ?int $pendingAddonId, string $actor): RecoveryRow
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
     * invoice is marked paid, once, for an invoice of a client in scope.
     */
    public function onInvoicePaid(int $invoiceId): void
    {
        $invoice = $this->whmcs->invoice($invoiceId);
        if ($invoice === null || $invoice->status !== 'Paid' || !Settings::load($this->whmcs)->inScope($invoice->clientId)) {
            return;
        }
        $lines = null;
        foreach ($this->whmcs->invoiceLineRefs($invoiceId) as $ref) {
            if ($ref->type !== 'Item' || $ref->relId < 1) {
                continue;
            }
            $recovery = $this->whmcs->recoveryForBillable($ref->relId);
            if ($recovery !== null && $recovery->clientId === $invoice->clientId) {
                $this->paid($recovery, $invoiceId);
            }
        }
        foreach ($this->whmcs->unpaidRecoveries() as $recovery) {
            if ($recovery->billableId !== null || $recovery->clientId !== $invoice->clientId) {
                continue;
            }
            // Raised without its billable item recorded (the process
            // stopped in between): found by its line's text and amount.
            $lines ??= $this->whmcs->invoiceItems($invoiceId);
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
        $twice = [];
        foreach ($this->whmcs->recoveriesForArchive($recovery->archiveId) as $other) {
            if ($other->id !== $recovery->id && $other->usedAt === null && ($other->paidAt !== null || $other->blocks())) {
                $twice[] = $other;
            }
        }
        if ($twice !== []) {
            $this->mail->send(
                sprintf('Recovery fee paid twice for %s', $recovery->domainName),
                sprintf(
                    "Recovery fee #%d for %s (archive %s) was paid on invoice #%d while %s for the same archive. Credit the client one of them, or cancel the invoice of the one not paid.",
                    $recovery->id,
                    $recovery->domainName,
                    $recovery->archiveId,
                    $invoiceId,
                    implode(' and ', array_map(static fn (RecoveryRow $o): string => sprintf(
                        'recovery fee #%d is %s',
                        $o->id,
                        $o->paidAt !== null ? 'paid' . ($o->invoiceId === null ? '' : ' on invoice #' . $o->invoiceId) : 'still open'
                    ), $twice))
                )
            );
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
            if ($invoice->status === 'Paid') {
                $this->paid($recovery, $invoice->id);

                return $this->whmcs->recovery($recovery->id) ?? $recovery;
            }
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
            $this->void($recovery, sprintf('its invoice #%d was cancelled', $lines[count($lines) - 1]->invoiceId), $at);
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
        $credentials = null;
        try {
            $credentials = $this->servers->forServer($serverId)->credentials;

            return ControlClient::forServer($credentials, $settings->verboseUsageLog())->usage();
        } catch (\Throwable $e) {
            throw new RecoveryRefusedException(sprintf(
                'The held archives of server record #%d could not be read: %s Nothing was raised.',
                $serverId,
                self::sentence($credentials === null ? $e->getMessage() : $credentials->mask($e->getMessage()))
            ));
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
                ? 'paid and waits for the add-on whose create resumes the archive'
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
