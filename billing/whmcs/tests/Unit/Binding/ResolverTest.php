<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Binding;

use Relical\Whmcs\Tests\Stubs\ActivityLog;
use Relical\Whmcs\Tests\Stubs\ServicePropertiesDouble;
use Relical\Whmcs\Tests\Support\InterleavingTransport;
use Relical\Whmcs\Tests\Support\WhmcsTables;
use WHMCS\Module\Server\Relical\Binding\BindingRefusedException;
use WHMCS\Module\Server\Relical\Binding\HeldGuard;
use WHMCS\Module\Server\Relical\Binding\Resolver;
use WHMCS\Module\Server\Relical\Client\OrderReservations;
use WHMCS\Module\Server\Relical\Support\ServiceProperties;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;

/**
 * Which domain an addon archives (plan D2.1, D2.3-D2.5, D2.7): the
 * resolution order, the ownership and mail checks against
 * subscription-get, punycode, the GUID lock, the service properties and
 * the release of a choice whose order did not go ahead.
 */
final class ResolverTest extends BindingTestCase
{
    /** @param (\Closure(string): (string|false))|false|null $toAscii */
    private function resolver(\Closure|false|null $toAscii = null): Resolver
    {
        return new Resolver($this->repo, $this->clock(), $toAscii);
    }

    private function refusal(\Closure $work): BindingRefusedException
    {
        try {
            $work();
        } catch (BindingRefusedException $refused) {
            return $refused;
        }
        self::fail('nothing was refused');
    }

    public function testAnOrderUnderWayOnTheServiceKeepsTheMainDomainFree(): void
    {
        // The client page holds shop.example.test while AddOrder runs; WHMCS's
        // auto-setup creates the new addon before the page can bind it.
        $holds = new OrderReservations($this->db, $this->repo, $this->clock());
        self::assertTrue($holds->take(self::SHOP, 301, 101));

        $refused = $this->refusal(fn () => $this->resolver()->resolve($this->client(), $this->addon(205), $this->service(), 1));
        self::assertSame(BindingRefusedException::ORDER_UNDER_WAY, $refused->reason);
        self::assertStringContainsString('client page', $refused->getMessage());
        self::assertNull($this->repo->guidHolder(self::MAIN));
        self::assertNull($this->repo->binding(205));
        self::assertSame([], $this->operations(), 'Plesk is not called');

        // An order on another service does not hold this one back.
        $other = $this->resolver()->resolve($this->client(), $this->addon(206, 102), $this->service('example.test', 102), 1);
        self::assertSame(self::MAIN, $other->domainGuid);
    }

    public function testOnceTheOrderIsDoneTheMainDomainIsTakenAgain(): void
    {
        $holds = new OrderReservations($this->db, $this->repo, $this->clock());
        self::assertTrue($holds->take(self::SHOP, 301, 101));
        $holds->release(self::SHOP);

        self::assertSame(self::MAIN, $this->resolver()->resolve($this->client(), $this->addon(205), $this->service(), 1)->domainGuid);
    }

    public function testTheFirstAddonGetsTheMainDomain(): void
    {
        $model = new \WHMCS\Service\Addon(new ServicePropertiesDouble());
        $binding = $this->resolver()->resolve($this->client(), $this->addon(201), $this->service(), 1, ServiceProperties::of($model));

        self::assertSame(
            [201, 101, 301, 1, 17, 'example.test', 17, 'example.test', self::MAIN, BindingRow::CHOSEN, Resolver::CHOSEN_BY_CREATE, self::NOW, null],
            [$binding->addonId, $binding->serviceId, $binding->clientId, $binding->serverId, $binding->subscriptionId, $binding->subscriptionName,
                $binding->domainId, $binding->domainName, $binding->domainGuid, $binding->state, $binding->chosenBy, $binding->chosenAt, $binding->boundAt]
        );
        self::assertSame(self::MAIN, $this->repo->binding(201)?->domainGuid);
        self::assertSame(201, $this->repo->guidHolder(self::MAIN));
        self::assertSame(['subscription-get'], $this->operations());
        self::assertSame('example.test', $this->fake->calls()[0]['fields']['subscription_name']);
        self::assertSame(
            [[ServiceProperties::SUBSCRIPTION_ID => '17', ServiceProperties::DOMAIN_ID => '17', ServiceProperties::DOMAIN => 'example.test']],
            $model->serviceProperties->saves
        );

        // The create is idempotent: the same addon resolves to the same binding.
        $again = $this->resolver()->resolve($this->client(), $this->addon(201), $this->service(), 1, ServiceProperties::of($model));
        self::assertSame(self::MAIN, $again->domainGuid);
        self::assertCount(1, $model->serviceProperties->saves);
    }

    public function testASecondAddonWithoutAChoiceNeedsADomain(): void
    {
        $this->resolver()->resolve($this->client(), $this->addon(201), $this->service(), 1);
        $refused = $this->refusal(fn () => $this->resolver()->resolve($this->client(), $this->addon(202), $this->service(), 1));

        self::assertSame(BindingRefusedException::NEEDS_DOMAIN, $refused->reason);
        self::assertSame(
            'Choose which domain of example.test this add-on archives (Addons > Relical for WHMCS, or the client\'s service page)',
            $refused->getMessage()
        );
        self::assertNull($this->repo->binding(202));
        self::assertSame(201, $this->repo->guidHolder(self::MAIN));
    }

    public function testAMainDomainWithoutMailNeedsADomain(): void
    {
        $this->fake->addAccount('6', 'cust6');
        $this->fake->addSubscription('60', 'nomail.example.test', '6', self::NEW_GUID, false);
        $refused = $this->refusal(fn () => $this->resolver()->resolve($this->client(), $this->addon(201), $this->service('nomail.example.test'), 1));
        self::assertSame(BindingRefusedException::NEEDS_DOMAIN, $refused->reason);
        self::assertNull($this->repo->guidHolder(self::NEW_GUID));
    }

    public function testAChosenDomainIsTheOneCreated(): void
    {
        $this->resolver()->resolve($this->client(), $this->addon(201), $this->service(), 1);
        $chosen = $this->resolver()->choose($this->client(), $this->addon(202), $this->service(), 1, 'Shop.Example.Test', 'client');
        self::assertSame([BindingRow::CHOSEN, self::SHOP, 23, 'shop.example.test', 'client'], [$chosen->state, $chosen->domainGuid, $chosen->domainId, $chosen->domainName, $chosen->chosenBy]);
        self::assertSame(202, $this->repo->guidHolder(self::SHOP));
        self::assertContains('Relical for WHMCS: add-on 202, shop.example.test: chosen by client', ActivityLog::messages());

        $resolved = $this->resolver()->resolve($this->client(), $this->addon(202), $this->service(), 1);
        self::assertSame([self::SHOP, 23, 'client'], [$resolved->domainGuid, $resolved->domainId, $resolved->chosenBy]);
    }

    public function testAChoiceMadeBeforeIsReplacedAndItsGuidGivenUp(): void
    {
        $this->resolver()->choose($this->client(), $this->addon(202), $this->service(), 1, 'shop.example.test', 'client');
        $this->resolver()->choose($this->client(), $this->addon(202), $this->service(), 1, 'example.test', 'admin');
        self::assertNull($this->repo->guidHolder(self::SHOP));
        self::assertSame(202, $this->repo->guidHolder(self::MAIN));
    }

    public function testAChosenDomainOfAnotherSubscriptionIsRefused(): void
    {
        $refused = $this->refusal(fn () => $this->resolver()->choose($this->client(), $this->addon(202), $this->service(), 1, 'other.example.test', 'client'));
        self::assertSame(BindingRefusedException::NOT_IN_SUBSCRIPTION, $refused->reason);
        self::assertSame('other.example.test is not a domain of example.test', $refused->getMessage());
        self::assertNull($this->repo->binding(202));
        self::assertNull($this->repo->guidHolder(self::OTHER_MAIN));
        // Only the service's own subscription was asked, by the service's domain.
        self::assertSame([['subscription_name' => 'example.test']], array_map(
            static fn (array $call): array => array_diff_key($call['fields'], ['request_id' => true]),
            $this->fake->calls()
        ));
    }

    public function testAChoiceOfAnotherSubscriptionSavedBeforeIsRefusedAtCreate(): void
    {
        $this->repo->saveBinding(new BindingRow(202, 101, 301, 1, 50, 'other.example.test', 50, 'other.example.test', self::OTHER_MAIN, null, BindingRow::CHOSEN, 'client', self::NOW));
        $refused = $this->refusal(fn () => $this->resolver()->resolve($this->client(), $this->addon(202), $this->service(), 1));
        self::assertSame(BindingRefusedException::NOT_IN_SUBSCRIPTION, $refused->reason);
        self::assertSame(['subscription_name' => 'example.test'], array_diff_key($this->fake->calls()[0]['fields'], ['request_id' => true]));
    }

    public function testADomainWithoutMailCannotBeChosen(): void
    {
        $this->fake->addDomain('17', '25', 'web.example.test', self::NEW_GUID, false);
        $refused = $this->refusal(fn () => $this->resolver()->choose($this->client(), $this->addon(202), $this->service(), 1, 'web.example.test', 'client'));
        self::assertSame(BindingRefusedException::NO_MAIL, $refused->reason);
        self::assertNull($this->repo->binding(202));
    }

    public function testADomainArchivedByAnotherAddonCannotBeChosen(): void
    {
        $this->resolver()->resolve($this->client(), $this->addon(201), $this->service(), 1);
        $refused = $this->refusal(fn () => $this->resolver()->choose($this->client(), $this->addon(202), $this->service(), 1, 'example.test', 'client'));
        self::assertSame(BindingRefusedException::TAKEN, $refused->reason);
        self::assertSame(201, $this->repo->guidHolder(self::MAIN));
        self::assertNull($this->repo->binding(202));
    }

    public function testABoundAddonCannotChooseAgain(): void
    {
        $this->saved(201, self::MAIN, 17, 'example.test');
        $refused = $this->refusal(fn () => $this->resolver()->choose($this->client(), $this->addon(201), $this->service(), 1, 'shop.example.test', 'client'));
        self::assertSame(BindingRefusedException::ALREADY_BOUND, $refused->reason);
        self::assertSame(201, $this->repo->guidHolder(self::MAIN));
        self::assertNull($this->repo->guidHolder(self::SHOP));
    }

    public function testAnAddonOfAnotherServiceIsRefused(): void
    {
        $refused = $this->refusal(fn () => $this->resolver()->choose($this->client(), $this->addon(202, 102), $this->service(), 1, 'shop.example.test', 'client'));
        self::assertSame(BindingRefusedException::OTHER_SERVICE, $refused->reason);
        $refused = $this->refusal(fn () => $this->resolver()->choose($this->client(), $this->addon(202, 101, 302), $this->service(), 1, 'shop.example.test', 'client'));
        self::assertSame(BindingRefusedException::OTHER_SERVICE, $refused->reason);
        self::assertSame([], $this->fake->calls());
    }

    public function testABindingOfAnotherServiceIsNotTakenOver(): void
    {
        // The addon was moved to another service in WHMCS after its domain was chosen.
        $this->saved(201, self::SHOP, 23, 'shop.example.test', BindingRow::CHOSEN);
        $refused = $this->refusal(fn () => $this->resolver()->resolve($this->client(), $this->addon(201, 102), $this->service('example.test', 102), 1));
        self::assertSame(BindingRefusedException::OTHER_SERVICE, $refused->reason);
        self::assertSame([], $this->fake->calls());
    }

    public function testABoundAddonResolvesToItsBindingWithoutAsking(): void
    {
        $this->saved(201, self::SHOP, 23, 'shop.example.test');
        $binding = $this->resolver()->resolve($this->client(), $this->addon(201), $this->service(), 1);
        self::assertSame([BindingRow::BOUND, self::SHOP], [$binding->state, $binding->domainGuid]);
        self::assertSame([], $this->fake->calls());
    }

    public function testAUnicodeServiceDomainIsSentInPunycode(): void
    {
        $this->fake->addAccount('6', 'cust6');
        $this->fake->addSubscription('60', 'xn--bcher-kva.example.test', '6', self::NEW_GUID);
        $toAscii = static fn (string $name): string|false => $name === 'Bücher.example.test' ? 'xn--bcher-kva.example.test' : false;

        $binding = $this->resolver($toAscii)->resolve($this->client(), $this->addon(201), $this->service('Bücher.example.test'), 1);
        self::assertSame(['xn--bcher-kva.example.test', 'xn--bcher-kva.example.test', self::NEW_GUID], [$binding->subscriptionName, $binding->domainName, $binding->domainGuid]);
        self::assertSame('xn--bcher-kva.example.test', $this->fake->calls()[0]['fields']['subscription_name']);
    }

    public function testWithoutIntlANonAsciiNameIsRefused(): void
    {
        $refused = $this->refusal(fn () => $this->resolver(false)->resolve($this->client(), $this->addon(201), $this->service('bücher.example.test'), 1));
        self::assertSame(BindingRefusedException::NAME, $refused->reason);
        self::assertStringContainsString('intl', $refused->getMessage());
        self::assertSame([], $this->fake->calls());
        // An ASCII name needs no conversion.
        self::assertSame('example.test', $this->resolver(false)->asciiName(' Example.TEST. '));
    }

    public function testAConversionThatFailsOrIsNoHostNameIsRefused(): void
    {
        $failing = static fn (string $name): false => false;
        self::assertSame(BindingRefusedException::NAME, $this->refusal(fn () => $this->resolver($failing)->asciiName('bücher.example.test'))->reason);
        self::assertSame(BindingRefusedException::NAME, $this->refusal(fn () => $this->resolver(false)->asciiName('a b.example.test'))->reason);
        self::assertSame(BindingRefusedException::NAME, $this->refusal(fn () => $this->resolver(false)->asciiName('-x.example.test'))->reason);
        self::assertSame(BindingRefusedException::NAME, $this->refusal(fn () => $this->resolver(false)->asciiName(''))->reason);
    }

    public function testTheDefaultConverterIsIntlsWhenItIsLoaded(): void
    {
        $converter = Resolver::intlConverter();
        self::assertSame(function_exists('idn_to_ascii'), $converter !== null);
        if ($converter !== null) {
            self::assertSame('xn--bcher-kva.example.test', $converter('Bücher.example.test'));
            self::assertSame('xn--bcher-kva.example.test', $this->resolver()->asciiName('bücher.example.test'));
        } else {
            self::assertSame(BindingRefusedException::NAME, $this->refusal(fn () => $this->resolver()->asciiName('bücher.example.test'))->reason);
        }
    }

    public function testARenamedChosenDomainIsFollowedByItsGuid(): void
    {
        $this->resolver()->choose($this->client(), $this->addon(202), $this->service(), 1, 'shop.example.test', 'client');
        $this->fake->renameDomain(self::SHOP, 'store.example.test');
        $binding = $this->resolver()->resolve($this->client(), $this->addon(202), $this->service(), 1);
        self::assertSame([self::SHOP, 23, 'store.example.test', BindingRow::CHOSEN], [$binding->domainGuid, $binding->domainId, $binding->domainName, $binding->state]);
        self::assertSame('store.example.test', $this->repo->binding(202)?->domainName);
    }

    public function testAChosenDomainCreatedAgainUnderItsNameIsRefused(): void
    {
        // The chosen domain was removed and a new one made with its name: another GUID.
        $this->resolver()->choose($this->client(), $this->addon(202), $this->service(), 1, 'shop.example.test', 'client');
        $this->fake->removeDomain(self::SHOP);
        $this->fake->addDomain('17', '24', 'shop.example.test', self::NEW_GUID);
        $refused = $this->refusal(fn () => $this->resolver()->resolve($this->client(), $this->addon(202), $this->service(), 1));
        self::assertSame(BindingRefusedException::GUID_MISMATCH, $refused->reason);
        self::assertNull($this->repo->guidHolder(self::NEW_GUID));
        self::assertSame(self::SHOP, $this->repo->binding(202)?->domainGuid);
    }

    public function testAChosenDomainGoneFromTheSubscriptionIsRefused(): void
    {
        $this->resolver()->choose($this->client(), $this->addon(202), $this->service(), 1, 'shop.example.test', 'client');
        $this->fake->addSubscription('40', 'second.example.test', '5', self::SECOND_MAIN);
        $this->fake->moveDomain(self::SHOP, '40', '41');
        $refused = $this->refusal(fn () => $this->resolver()->resolve($this->client(), $this->addon(202), $this->service(), 1));
        self::assertSame(BindingRefusedException::NOT_IN_SUBSCRIPTION, $refused->reason);
    }

    public function testAServiceDomainPleskDoesNotKnowIsRefused(): void
    {
        $refused = $this->refusal(fn () => $this->resolver()->resolve($this->client(), $this->addon(201), $this->service('missing.example.test'), 1));
        self::assertSame(BindingRefusedException::NO_SUBSCRIPTION, $refused->reason);
    }

    public function testAChoiceFollowsTheSubscriptionByIdWhenItsNameChangedInPlesk(): void
    {
        $this->resolver()->choose($this->client(), $this->addon(202), $this->service(), 1, 'shop.example.test', 'client');
        $this->fake->renameSubscription('17', 'renamed.example.test');
        $binding = $this->resolver()->resolve($this->client(), $this->addon(202), $this->service(), 1);
        self::assertSame([17, 'renamed.example.test', self::SHOP], [$binding->subscriptionId, $binding->subscriptionName, $binding->domainGuid]);
    }

    public function testAChosenDomainWhoseMailWasSwitchedOffIsRefusedAtCreate(): void
    {
        $this->resolver()->choose($this->client(), $this->addon(202), $this->service(), 1, 'shop.example.test', 'client');
        // The order is paid after the domain's mail was switched off in Plesk.
        $this->fake->setMail(self::SHOP, false);
        $refused = $this->refusal(fn () => $this->resolver()->resolve($this->client(), $this->addon(202), $this->service(), 1));
        self::assertSame(BindingRefusedException::NO_MAIL, $refused->reason);
        self::assertSame('shop.example.test has no mail service in Plesk', $refused->getMessage());
        self::assertSame(BindingRow::CHOSEN, $this->repo->binding(202)?->state);
    }

    public function testAChoiceDoesNotOverwriteABindingSwitchedOnMeanwhile(): void
    {
        // The client page chooses example.test for addon 201, which has
        // chosen shop.example.test; while the page asks Plesk, the converger
        // switches archiving on for shop.example.test and binds it.
        $chosen = $this->saved(201, self::SHOP, 23, 'shop.example.test', BindingRow::CHOSEN);
        $guard = new HeldGuard($this->repo, $this->binding(), $this->clock());
        $converger = $this->client();
        $transport = new InterleavingTransport($this->fake, 'subscription-get', static function () use ($guard, $converger, $chosen): void {
            $guard->enable($converger, $chosen);
        });

        $refused = $this->refusal(fn () => $this->resolver()->choose($this->client($transport), $this->addon(201), $this->service(), 1, 'example.test', 'client'));
        self::assertTrue($transport->ran());
        self::assertSame(BindingRefusedException::CHANGED, $refused->reason);
        self::assertSame(['subscription-get', 'archive-get', 'archive-enable'], $this->operations());
        $saved = $this->repo->binding(201);
        self::assertSame([BindingRow::BOUND, self::SHOP], [$saved?->state, $saved?->domainGuid]);
        self::assertSame(201, $this->repo->guidHolder(self::SHOP));
        self::assertNull($this->repo->guidHolder(self::MAIN));
    }

    public function testAChoiceReplacedMeanwhileIsNotOverwritten(): void
    {
        $this->resolver()->choose($this->client(), $this->addon(202), $this->service(), 1, 'shop.example.test', 'client');
        $transport = new InterleavingTransport($this->fake, 'subscription-get', function (): void {
            $this->resolver()->choose($this->client(), $this->addon(202), $this->service(), 1, 'example.test', 'admin');
        });
        $refused = $this->refusal(fn () => $this->resolver()->choose($this->client($transport), $this->addon(202), $this->service(), 1, 'shop.example.test', 'client'));
        self::assertSame(BindingRefusedException::CHANGED, $refused->reason);
        self::assertSame([self::MAIN, 'admin'], [$this->repo->binding(202)?->domainGuid, $this->repo->binding(202)?->chosenBy]);
        self::assertNull($this->repo->guidHolder(self::SHOP));
    }

    // ---- releasing a choice (D2.5) ----

    public function testACancelledOrderReleasesItsGuid(): void
    {
        $addon = $this->pendingAddon(202);
        $this->resolver()->choose($this->client(), $this->addon($addon), $this->service(), 1, 'shop.example.test', 'client');
        self::assertSame([], $this->resolver()->releaseStale());
        self::assertSame(202, $this->repo->guidHolder(self::SHOP));

        $this->db->table('tblhostingaddons')->where('id', $addon)->update(['status' => 'Cancelled']);
        self::assertSame([202], $this->resolver()->releaseStale());
        self::assertSame(BindingRow::RELEASED, $this->repo->binding(202)?->state);
        self::assertNull($this->repo->guidHolder(self::SHOP));
        self::assertContains('Relical for WHMCS: add-on 202, shop.example.test: the chosen domain is released (the add-on is Cancelled)', ActivityLog::messages());

        // Another addon may now choose it.
        $this->resolver()->choose($this->client(), $this->addon(203), $this->service(), 1, 'shop.example.test', 'client');
        self::assertSame(203, $this->repo->guidHolder(self::SHOP));
    }

    public function testAFraudOrDeletedAddonReleasesItsGuid(): void
    {
        $fraud = $this->pendingAddon(202, 'Fraud');
        $this->saved($fraud, self::SHOP, 23, 'shop.example.test', BindingRow::CHOSEN);
        $this->saved(209, self::MAIN, 17, 'example.test', BindingRow::CHOSEN);
        self::assertSame([202, 209], $this->resolver()->releaseStale());
        self::assertNull($this->repo->guidHolder(self::SHOP));
        self::assertNull($this->repo->guidHolder(self::MAIN));
    }

    public function testAnOrderUnpaidPastItsDueDateAndSuspendDaysIsReleased(): void
    {
        WhmcsTables::insert($this->db, 'tblconfiguration', ['setting' => Resolver::SUSPEND_DAYS_SETTING, 'value' => '20']);
        $late = $this->pendingAddon(202);
        $this->orderInvoice($late, '2026-10-16', 'Unpaid');
        $due = $this->pendingAddon(203);
        $this->orderInvoice($due, '2026-10-17', 'Unpaid');
        $paid = $this->pendingAddon(204);
        $this->orderInvoice($paid, '2026-10-01', 'Paid');
        $active = $this->pendingAddon(205, 'Active');
        $this->orderInvoice($active, '2026-10-01', 'Unpaid');
        $this->saved($late, self::SHOP, 23, 'shop.example.test', BindingRow::CHOSEN);
        $this->saved($due, self::MAIN, 17, 'example.test', BindingRow::CHOSEN);
        $this->saved($paid, self::NEW_GUID, 24, 'paid.example.test', BindingRow::CHOSEN);
        $this->saved($active, self::SECOND_MAIN, 26, 'active.example.test', BindingRow::CHOSEN);

        // 6 November is the 21st day after 16 October, the 20th after 17 October.
        self::assertSame([202], $this->resolver()->releaseStale());
        self::assertSame([203, 204, 205], array_map(static fn (BindingRow $b): int => $b->addonId, $this->repo->liveBindings()));
    }

    public function testWithoutSuspendDaysTheDueDateAloneCounts(): void
    {
        $late = $this->pendingAddon(202);
        $this->orderInvoice($late, '2026-11-05', 'Unpaid');
        $this->saved($late, self::SHOP, 23, 'shop.example.test', BindingRow::CHOSEN);
        self::assertSame([202], $this->resolver()->releaseStale());
    }

    public function testOnlyAChoiceIsReleased(): void
    {
        $this->saved(201, self::MAIN, 17, 'example.test');
        self::assertFalse($this->resolver()->release(201, 'the order failed'));
        self::assertSame(BindingRow::BOUND, $this->repo->binding(201)?->state);
        self::assertSame([], $this->resolver()->releaseStale());
        self::assertSame(201, $this->repo->guidHolder(self::MAIN));
        self::assertFalse($this->resolver()->release(299, 'the order failed'));

        $this->saved(202, self::SHOP, 23, 'shop.example.test', BindingRow::CHOSEN);
        self::assertTrue($this->resolver()->release(202, 'the order failed'));
        self::assertNull($this->repo->guidHolder(self::SHOP));
    }

    private function pendingAddon(int $id, string $status = 'Pending'): int
    {
        return WhmcsTables::insert($this->db, 'tblhostingaddons', [
            'id' => $id, 'hostingid' => 101, 'addonid' => 7, 'userid' => 301, 'qty' => 1, 'recurring' => '85.00',
            'billingcycle' => 'Monthly', 'status' => $status, 'regdate' => '2026-10-01', 'paymentmethod' => 'banktransfer',
        ]);
    }

    private function orderInvoice(int $addonId, string $dueDate, string $status): void
    {
        $invoice = WhmcsTables::insert($this->db, 'tblinvoices', [
            'userid' => 301, 'date' => '2026-10-01', 'duedate' => $dueDate, 'subtotal' => '85.00', 'total' => '85.00',
            'status' => $status, 'paymentmethod' => 'banktransfer',
        ]);
        WhmcsTables::insert($this->db, 'tblinvoiceitems', [
            'invoiceid' => $invoice, 'userid' => 301, 'type' => 'Addon', 'relid' => $addonId, 'description' => 'Email archiving',
            'amount' => '85.00', 'duedate' => $dueDate, 'paymentmethod' => 'banktransfer',
        ]);
    }
}
