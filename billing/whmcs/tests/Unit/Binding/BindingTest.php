<?php

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Unit\Binding;

use Relical\Whmcs\Tests\Stubs\ActivityLog;
use Relical\Whmcs\Tests\Stubs\ServicePropertiesDouble;
use WHMCS\Module\Server\Relical\Api\ControlClient;
use WHMCS\Module\Server\Relical\Api\Exception\ControlRefusedException;
use WHMCS\Module\Server\Relical\Api\Target;
use WHMCS\Module\Server\Relical\Binding\Answer;
use WHMCS\Module\Server\Relical\Binding\Binding;
use WHMCS\Module\Server\Relical\Binding\BindingRefusedException;
use WHMCS\Module\Server\Relical\Binding\DomainLostException;
use WHMCS\Module\Server\Relical\Support\ServiceProperties;
use WHMCS\Module\Server\Relical\Whmcs\BindingRow;

/**
 * A bound domain as Plesk changes it (plan D2.8-D2.12): renames followed by
 * GUID, a GUID mismatch refused, moves within the account followed, moves
 * to another account and removals marked, and usage entries matched by
 * GUID alone.
 */
final class BindingTest extends BindingTestCase
{
    private function get(ControlClient $client, BindingRow $binding, ?ServiceProperties $properties = null): Answer
    {
        return $this->binding()->call(
            $client,
            $binding,
            static fn (Target $target) => $client->archiveGet($target, $binding->addonId),
            $properties
        );
    }

    private function lost(\Closure $work): DomainLostException
    {
        try {
            $work();
        } catch (DomainLostException $lost) {
            return $lost;
        }
        self::fail('the domain was not lost');
    }

    public function testEveryCallNamesAllFourIdsAndNames(): void
    {
        $binding = $this->saved(201, self::SHOP, 23, 'shop.example.test');
        $answer = $this->get($this->client(), $binding);
        self::assertSame(self::SHOP, $answer->status->domain->guid);
        self::assertSame($binding, $answer->binding);
        self::assertSame(
            ['subscription_id' => '17', 'subscription_name' => 'example.test', 'domain_id' => '23', 'domain_name' => 'shop.example.test'],
            array_diff_key($this->fake->calls()[0]['fields'], ['request_id' => true])
        );
        self::assertSame([], $this->differences->recorded);
    }

    public function testABindingWithoutPleskIdsIsNotCalledFor(): void
    {
        $binding = new BindingRow(201, 101, 301, 1, null, '', null, '', '', null, BindingRow::RELEASED);
        $this->expectException(BindingRefusedException::class);
        Binding::target($binding);
    }

    public function testARenameIsFollowedByGuid(): void
    {
        $binding = $this->saved(201, self::SHOP, 23, 'shop.example.test');
        $this->fake->renameDomain(self::SHOP, 'store.example.test');
        $model = new \WHMCS\Service\Addon(new ServicePropertiesDouble());

        $answer = $this->get($this->client(), $binding, ServiceProperties::of($model));
        self::assertSame(['archive-get', 'subscription-get', 'archive-get'], $this->operations());
        self::assertSame(['store.example.test', 23, self::SHOP, BindingRow::BOUND], [$answer->binding->domainName, $answer->binding->domainId, $answer->binding->domainGuid, $answer->binding->state]);
        self::assertSame('store.example.test', $this->repo->binding(201)?->domainName);
        self::assertSame('store.example.test', $this->fake->calls()[2]['fields']['domain_name']);
        self::assertSame(['subscription_id' => '17'], array_diff_key($this->fake->calls()[1]['fields'], ['request_id' => true]));
        self::assertSame(['renamed'], $this->differenceKinds());
        self::assertSame(Binding::GROUP_DOMAINS, $this->differences->recorded[0]['group']);
        self::assertSame(
            ['Relical for WHMCS: add-on 201, store.example.test: followed in Plesk: shop.example.test (23) of subscription example.test (17) is now store.example.test (23) of example.test (17)'],
            ActivityLog::messages()
        );
        self::assertSame('store.example.test', $model->serviceProperties->get(ServiceProperties::DOMAIN));
    }

    public function testARenamedSubscriptionIsFollowed(): void
    {
        $binding = $this->saved(201, self::MAIN, 17, 'example.test');
        $this->fake->renameSubscription('17', 'renamed.example.test');
        $answer = $this->get($this->client(), $binding);
        self::assertSame(['renamed.example.test', 'renamed.example.test'], [$answer->binding->subscriptionName, $answer->binding->domainName]);
    }

    public function testAnotherGuidAtTheStoredIdIsRefused(): void
    {
        // Plesk shows another domain (another GUID) under the stored domain id: never bound by name or id.
        $binding = $this->saved(201, self::SHOP, 23, 'shop.example.test');
        $this->fake->removeDomain(self::SHOP);
        $this->fake->addDomain('17', '23', 'store.example.test', self::NEW_GUID);
        try {
            $this->get($this->client(), $binding);
            self::fail('a domain with another GUID was followed');
        } catch (BindingRefusedException $refused) {
            self::assertSame(BindingRefusedException::GUID_MISMATCH, $refused->reason);
        }
        self::assertSame(['archive-get', 'subscription-get'], $this->operations());
        self::assertEquals($binding, $this->repo->binding(201));
        self::assertSame(['guid-mismatch'], $this->differenceKinds());
        self::assertNull($this->repo->guidHolder(self::NEW_GUID));
    }

    public function testAnAnswerAboutAnotherGuidIsRefused(): void
    {
        $binding = $this->saved(201, self::SHOP, 23, 'shop.example.test');
        $this->fake->removeDomain(self::SHOP);
        $this->fake->addDomain('17', '23', 'shop.example.test', self::NEW_GUID);
        try {
            $this->get($this->client(), $binding);
            self::fail('an answer about another GUID was taken');
        } catch (BindingRefusedException $refused) {
            self::assertSame(BindingRefusedException::GUID_MISMATCH, $refused->reason);
        }
        self::assertSame(['guid-mismatch'], $this->differenceKinds());
        self::assertSame('shop.example.test', $this->repo->binding(201)?->domainName);
    }

    public function testAMoveWithinTheAccountIsFollowedAndListed(): void
    {
        $binding = $this->saved(201, self::SHOP, 23, 'shop.example.test');
        $this->fake->addSubscription('40', 'second.example.test', '5', self::SECOND_MAIN);
        $this->fake->moveDomain(self::SHOP, '40');

        $answer = $this->get($this->client(), $binding);
        self::assertNotNull($answer->status->movedFrom);
        self::assertSame([40, 'second.example.test', 23, BindingRow::BOUND], [$answer->binding->subscriptionId, $answer->binding->subscriptionName, $answer->binding->domainId, $answer->binding->state]);
        self::assertSame(40, $this->repo->binding(201)?->subscriptionId);
        self::assertSame(['moved'], $this->differenceKinds());
        self::assertSame(201, $this->repo->guidHolder(self::SHOP));

        // The next call names the new subscription and needs no following.
        $this->get($this->client(), $answer->binding);
        self::assertSame('40', $this->fake->calls()[1]['fields']['subscription_id']);
        self::assertSame(['moved'], $this->differenceKinds());
    }

    public function testAMoveToAnotherAccountMarksTheBindingMovedAway(): void
    {
        $binding = $this->saved(201, self::SHOP, 23, 'shop.example.test');
        $this->fake->moveDomain(self::SHOP, '50');

        $lost = $this->lost(fn () => $this->get($this->client(), $binding));
        self::assertSame(ControlRefusedException::MOVED, $lost->errorCode);
        self::assertSame(BindingRow::MOVED_AWAY, $lost->binding->state);
        self::assertSame(BindingRow::MOVED_AWAY, $this->repo->binding(201)?->state);
        // The binding keeps its GUID and its addon stays billed until a person decides.
        self::assertSame(201, $this->repo->guidHolder(self::SHOP));
        self::assertSame(17, $this->repo->binding(201)?->subscriptionId);
        self::assertSame([BindingRow::MOVED_AWAY], $this->differenceKinds());
        self::assertSame(['archive-get'], $this->operations());
    }

    public function testARemovedDomainMarksTheBindingNotFound(): void
    {
        $binding = $this->saved(201, self::SHOP, 23, 'shop.example.test');
        $this->fake->removeDomain(self::SHOP);

        $lost = $this->lost(fn () => $this->get($this->client(), $binding));
        self::assertSame(ControlRefusedException::NOT_FOUND, $lost->errorCode);
        self::assertSame(BindingRow::NOT_FOUND, $this->repo->binding(201)?->state);
        self::assertSame(201, $this->repo->guidHolder(self::SHOP));
        self::assertSame(['archive-get', 'subscription-get'], $this->operations());
        self::assertSame([BindingRow::NOT_FOUND], $this->differenceKinds());
    }

    public function testARemovedSubscriptionMarksTheBindingNotFound(): void
    {
        $binding = $this->saved(201, self::MAIN, 17, 'example.test');
        $this->fake->removeSubscription('17');
        $lost = $this->lost(fn () => $this->get($this->client(), $binding));
        self::assertSame(BindingRow::NOT_FOUND, $lost->binding->state);
    }

    public function testADomainMovedWithANewIdAndGuidIsNotFollowed(): void
    {
        $binding = $this->saved(201, self::SHOP, 23, 'shop.example.test');
        $this->fake->addSubscription('40', 'second.example.test', '5', self::SECOND_MAIN);
        $this->fake->moveDomain(self::SHOP, '40', '44', self::NEW_GUID);
        $lost = $this->lost(fn () => $this->get($this->client(), $binding));
        self::assertSame(BindingRow::NOT_FOUND, $lost->binding->state);
        self::assertNull($this->repo->guidHolder(self::NEW_GUID));
    }

    public function testAChangedDomainIdWithTheSameGuidIsFollowed(): void
    {
        $binding = $this->saved(201, self::SHOP, 23, 'shop.example.test');
        $this->fake->moveDomain(self::SHOP, '17', '44');
        $answer = $this->get($this->client(), $binding);
        self::assertSame([44, self::SHOP], [$answer->binding->domainId, $answer->binding->domainGuid]);
        self::assertSame(['archive-get', 'subscription-get', 'archive-get'], $this->operations());
        self::assertSame('44', $this->fake->calls()[2]['fields']['domain_id']);
        self::assertSame([], $this->differenceKinds());
        self::assertCount(1, ActivityLog::messages());
    }

    public function testADomainFoundAgainIsBoundAgain(): void
    {
        $binding = $this->saved(201, self::SHOP, 23, 'shop.example.test', BindingRow::MOVED_AWAY);
        $answer = $this->get($this->client(), $binding);
        self::assertSame(BindingRow::BOUND, $answer->binding->state);
        self::assertSame(['found-again'], $this->differenceKinds());
    }

    public function testOtherRefusalsArePassedOn(): void
    {
        $binding = $this->saved(201, self::SHOP, 23, 'shop.example.test');
        $this->fake->failNext('internal');
        $this->expectException(ControlRefusedException::class);
        $this->get($this->client(), $binding);
    }

    // ---- matching usage entries (D2.12) ----

    public function testUsageEntriesAreMatchedByGuidAndFillTheArchiveId(): void
    {
        $client = $this->client();
        $binding = $this->saved(201, self::SHOP, 23, 'shop.example.test');
        $client->archiveEnable(Binding::target($binding), 201);
        $this->fake->coreRun('2026-11-06T14:00:00Z');
        $usage = $client->usage();

        $matched = $this->binding()->matchUsage($usage, 1, $this->repo->liveBindings());
        self::assertSame([201], array_keys($matched));
        self::assertSame(self::SHOP, $matched[201]->domain->guid);
        $archiveId = $matched[201]->archiveId;
        self::assertNotNull($archiveId);
        self::assertSame($archiveId, $this->repo->binding(201)?->archiveId);
        self::assertSame([], $this->differenceKinds());
        self::assertSame([], ActivityLog::messages());
    }

    public function testAChangedDomainIdInTheUsageDocumentIsFollowed(): void
    {
        $client = $this->client();
        $binding = $this->saved(201, self::SHOP, 23, 'shop.example.test');
        $client->archiveEnable(Binding::target($binding), 201);
        $this->fake->coreRun('2026-11-06T14:00:00Z');
        $this->fake->moveDomain(self::SHOP, '17', '44');
        $this->fake->renameDomain(self::SHOP, 'store.example.test');
        $this->fake->coreRun('2026-11-06T15:00:00Z');

        $matched = $this->binding()->matchUsage($client->usage(), 1, $this->repo->liveBindings());
        self::assertSame([201], array_keys($matched));
        $saved = $this->repo->binding(201);
        self::assertSame([44, 'store.example.test', 17, self::SHOP], [$saved?->domainId, $saved?->domainName, $saved?->subscriptionId, $saved?->domainGuid]);
        self::assertSame(['renamed'], $this->differenceKinds());
        self::assertSame(
            ['Relical for WHMCS: add-on 201, store.example.test: domain id 23 is now 44; renamed from shop.example.test to store.example.test'],
            ActivityLog::messages()
        );
    }

    public function testAnEntryUnderAnotherSubscriptionIsListedNotFollowed(): void
    {
        $client = $this->client();
        $binding = $this->saved(201, self::SHOP, 23, 'shop.example.test');
        $client->archiveEnable(Binding::target($binding), 201);
        $this->fake->addSubscription('40', 'second.example.test', '5', self::SECOND_MAIN);
        $this->fake->moveDomain(self::SHOP, '40');
        $this->fake->coreRun('2026-11-06T14:00:00Z');

        $matched = $this->binding()->matchUsage($client->usage(), 1, $this->repo->liveBindings());
        self::assertSame([201], array_keys($matched));
        self::assertSame(17, $this->repo->binding(201)?->subscriptionId);
        self::assertSame(['moved'], $this->differenceKinds());
    }

    public function testAGuidBoundOnAnotherServerIsListed(): void
    {
        $client = $this->client();
        $binding = $this->saved(201, self::SHOP, 23, 'shop.example.test', BindingRow::BOUND, 2);
        $client->archiveEnable(Binding::target($binding), 201);
        $this->fake->coreRun('2026-11-06T14:00:00Z');

        $matched = $this->binding()->matchUsage($client->usage(), 1, $this->repo->liveBindings());
        self::assertSame([], $matched);
        self::assertSame(['other-server'], $this->differenceKinds());
        self::assertNull($this->repo->binding(201)?->archiveId);
    }

    public function testANameAloneNeverMatches(): void
    {
        // An old binding of shop.example.test with another GUID: the entry of today's shop.example.test is not its.
        $client = $this->client();
        $current = $this->saved(201, self::SHOP, 23, 'shop.example.test');
        $client->archiveEnable(Binding::target($current), 201);
        $this->fake->coreRun('2026-11-06T14:00:00Z');
        $this->repo->saveBinding($current->with(['state' => BindingRow::ENDED]));
        $old = $this->saved(202, self::NEW_GUID, 23, 'shop.example.test');

        $matched = $this->binding()->matchUsage($client->usage(), 1, [$old]);
        self::assertSame([], $matched);
        self::assertNull($this->repo->binding(202)?->archiveId);
    }
}
