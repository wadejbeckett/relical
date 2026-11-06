<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use LogicException;
use Noiz\Relical\Command;
use Noiz\Relical\RootArgs;
use Noiz\Relical\Settings;
use Noiz\Relical\SubscriptionSettings;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The per-subscription settings file (design 4.6, levels 2 and 3):
 * strict decoding, rev and flock, writes only as root, the client's limits
 * checked as root, and an audit line for every write.
 */
final class SubscriptionSettingsTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/contract/subscription-settings.json';

    private SettingsFakes $fakes;

    protected function setUp(): void
    {
        $this->fakes = new SettingsFakes();
    }

    protected function tearDown(): void
    {
        $this->fakes->cleanUp();
    }

    public function testTheContractFixtureRoundTrips(): void
    {
        $json = (string) file_get_contents(self::FIXTURE);
        $doc = SubscriptionSettings::decode($json, '17');

        self::assertSame(7, $doc['rev']);
        self::assertSame(['mode'], $doc['admin']['locks']);
        self::assertSame(['at' => '2026-11-05T09:12:00Z', 'by' => 'cust1'], $doc['client']['single_copy_ack']);
        $encoded = SubscriptionSettings::encode($doc);
        self::assertSame(json_decode($json, true), json_decode($encoded, true));
        self::assertSame($doc, SubscriptionSettings::decode($encoded, '17'));
        self::assertMatchesRegularExpression('/^[\x20-\x7e]*\n$/D', $encoded, 'one ASCII line');
    }

    public function testTheFixtureIsReadForItsOwnIdOnly(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SubscriptionSettings::decode((string) file_get_contents(self::FIXTURE), '18');
    }

    /** @return iterable<string, array{callable(array<string, mixed>): array<string, mixed>}> */
    public static function brokenFiles(): iterable
    {
        yield 'an unknown top-level key' => [static fn (array $d): array => $d + ['extra' => 1]];
        yield 'a missing top-level key' => [static function (array $d): array {
            unset($d['updated_by']);
            return $d;
        }];
        yield 'an unknown admin key' => [static function (array $d): array {
            $d['admin']['domains'] = [];
            return $d;
        }];
        yield 'a per-domain switch in the subscription file' => [static function (array $d): array {
            $d['client']['off'] = true;
            return $d;
        }];
        yield 'another format' => [static fn (array $d): array => ['format' => 'relical-domain-settings'] + $d];
        yield 'another version' => [static fn (array $d): array => ['version' => 2] + $d];
        yield 'rev as a string' => [static fn (array $d): array => ['rev' => '7'] + $d];
        yield 'rev as a float' => [static fn (array $d): array => ['rev' => 7.0] + $d];
        yield 'rev zero in a file' => [static fn (array $d): array => ['rev' => 0] + $d];
        yield 'an unknown mode' => [static function (array $d): array {
            $d['client']['mode'] = 'delete';
            return $d;
        }];
        yield 'an age below 30' => [static function (array $d): array {
            $d['client']['age_days'] = 29;
            return $d;
        }];
        yield 'an interval of 8 hours' => [static function (array $d): array {
            $d['admin']['interval_hours'] = 8;
            return $d;
        }];
        yield 'an unknown lock' => [static function (array $d): array {
            $d['admin']['locks'] = ['mode', 'keep_flagged'];
            return $d;
        }];
        yield 'a lock twice' => [static function (array $d): array {
            $d['admin']['locks'] = ['mode', 'mode'];
            return $d;
        }];
        yield 'locks as an object' => [static function (array $d): array {
            $d['admin']['locks'] = ['a' => 'mode'];
            return $d;
        }];
        yield 'frozen as 1' => [static function (array $d): array {
            $d['admin']['frozen'] = 1;
            return $d;
        }];
        yield 'retention keeping nothing' => [static function (array $d): array {
            $d['admin']['backup_retention'] = ['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 0];
            return $d;
        }];
        yield 'retention without last' => [static function (array $d): array {
            $d['admin']['backup_retention'] = ['daily' => 7, 'weekly' => 0, 'monthly' => 0];
            return $d;
        }];
        yield 'backup copies above 10,000' => [static function (array $d): array {
            $d['client']['backup_last'] = 10001;
            return $d;
        }];
        yield 'an acknowledgement without its login' => [static function (array $d): array {
            $d['client']['single_copy_ack'] = ['at' => '2026-11-05T09:12:00Z'];
            return $d;
        }];
        yield 'an impossible time' => [static fn (array $d): array => ['updated' => '2026-02-30T25:61:00Z'] + $d];
        yield 'an impossible day' => [static fn (array $d): array => ['updated' => '2026-02-30T09:12:00Z'] + $d];
        yield 'an impossible acknowledgement time' => [static function (array $d): array {
            $d['client']['single_copy_ack']['at'] = '2026-11-05T24:00:00Z';
            return $d;
        }];
        yield 'a time that is not UTC' => [static fn (array $d): array => ['updated' => '2026-11-05T11:12:00+02:00'] + $d];
        yield 'a name that is not a domain' => [static fn (array $d): array => ['name_at_write' => 'Example.test'] + $d];
        yield 'an id with a leading zero' => [static fn (array $d): array => ['id' => '017'] + $d];
    }

    /**
     * @dataProvider brokenFiles
     * @param callable(array<string, mixed>): array<string, mixed> $break
     */
    public function testAFileOutsideTheContractIsRefused(callable $break): void
    {
        $doc = json_decode((string) file_get_contents(self::FIXTURE), true);
        $this->expectException(InvalidArgumentException::class);
        SubscriptionSettings::decode(SettingsFakes::json($break($doc)), '17');
    }

    public function testInputThatIsNotOneObjectIsRefused(): void
    {
        foreach (['', '[]', '{"format": 1} x', 'null', '{"rev": 1e2}'] as $json) {
            try {
                SubscriptionSettings::decode($json, '17');
                self::fail('accepted: ' . $json);
            } catch (InvalidArgumentException $e) {
                self::assertDoesNotMatchRegularExpression('/[^\x20-\x7e]/', $e->getMessage());
            }
        }
    }

    public function testAMissingFileReadsAsNothingChosen(): void
    {
        $got = $this->fakes->store()->subscription('17');

        self::assertFalse($got['exists']);
        self::assertSame(0, $got['settings']['rev']);
        self::assertSame(SettingsFakes::admin(), $got['settings']['admin']);
        self::assertNull($got['settings']['client']['mode']);
        self::assertNull($got['settings']['client']['single_copy_ack']);
        self::assertFileDoesNotExist($this->fakes->subscriptionFile('17'), 'a read never writes');
    }

    public function testAReadSaysWhatIsInForce(): void
    {
        $store = $this->fakes->store();
        self::assertSame('global', $store->subscription('17')['effective']['mode']['source']);

        $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 0, 'admin' => SettingsFakes::admin(['locks' => ['interval'], 'interval_hours' => 6])])));
        $store->setClient('17', 'cust1', SubscriptionSettings::clientPayload(SettingsFakes::json(['rev' => 1, 'client' => SettingsFakes::client(['age_days' => 400, 'backup_last' => 5])])));
        $this->fakes->global = ['client_min_age_days' => '500'];
        $got = $this->fakes->store()->subscription('17');

        self::assertTrue($got['exists']);
        self::assertSame(['value' => 6, 'source' => 'admin', 'ignored' => null], $got['effective']['interval_hours']);
        self::assertSame(365, $got['effective']['age_days']['value'], 'a stored age below a newer minimum is not in force');
        self::assertStringContainsString('below the 500 days', (string) $got['effective']['age_days']['ignored']);
        self::assertSame(['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 5], $got['effective']['retention']['value']);
    }

    public function testAnAdministratorWriteRaisesTheRevAndIsAudited(): void
    {
        $store = $this->fakes->store();
        $admin = SettingsFakes::admin(['locks' => ['mode'], 'age_days' => 400]);
        $doc = $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 0, 'admin' => $admin])));

        self::assertSame(1, $doc['rev']);
        self::assertSame($admin, $doc['admin']);
        self::assertSame('example.test', $doc['name_at_write']);
        self::assertSame(['updated' => SettingsFakes::NOW, 'updated_by' => 'admin'], array_intersect_key($doc, ['updated' => 1, 'updated_by' => 1]));
        self::assertSame($doc, SubscriptionSettings::decode((string) file_get_contents($this->fakes->subscriptionFile('17')), '17'));
        self::assertSame(0600, fileperms($this->fakes->subscriptionFile('17')) & 0777);
        self::assertSame(0700, fileperms(dirname($this->fakes->subscriptionFile('17'))) & 0777);

        $second = $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 1, 'admin' => SettingsFakes::admin(['frozen' => true])])));
        self::assertSame(2, $second['rev']);

        $lines = $this->fakes->auditLines();
        self::assertCount(2, $lines);
        self::assertSame(
            ['time', 'actor', 'kind', 'subscription', 'domain', 'before', 'after', 'request', 'source_address', 'result'],
            array_keys($lines[0])
        );
        self::assertSame(SettingsFakes::NOW, $lines[0]['time']);
        self::assertSame('admin', $lines[0]['actor']);
        self::assertSame('set-admin', $lines[0]['kind']);
        self::assertSame(['id' => '17', 'name' => 'example.test'], $lines[0]['subscription']);
        self::assertNull($lines[0]['domain']);
        self::assertSame(['rev' => 0, 'admin' => SettingsFakes::admin()], $lines[0]['before']);
        self::assertSame(['rev' => 1, 'admin' => $admin], $lines[0]['after']);
        self::assertSame('ok', $lines[0]['result']);
        self::assertSame(['rev' => 1, 'admin' => $admin], $lines[1]['before']);
        self::assertTrue($lines[1]['after']['admin']['frozen']);
        self::assertSame(0600, fileperms($this->fakes->audit()) & 0777);
    }

    public function testAWriteFromAPageThatIsOutOfDateIsRefusedAndAudited(): void
    {
        $store = $this->fakes->store();
        $payload = SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 0, 'admin' => SettingsFakes::admin()]));
        $store->setAdmin('17', 'admin', $payload);
        $before = (string) file_get_contents($this->fakes->subscriptionFile('17'));

        try {
            $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 0, 'admin' => SettingsFakes::admin(['frozen' => true])])));
            self::fail('a stale rev was accepted');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('changed since', $e->getMessage());
        }
        self::assertSame($before, (string) file_get_contents($this->fakes->subscriptionFile('17')));
        $last = $this->fakes->auditLines()[1];
        self::assertStringStartsWith('refused: ', $last['result']);
        self::assertNull($last['after']);
    }

    public function testAClientWriteFromAPageThatIsOutOfDateIsRefusedAndAudited(): void
    {
        $store = $this->fakes->store();
        $store->setClient('17', 'cust1', SubscriptionSettings::clientPayload(SettingsFakes::json(['rev' => 0, 'client' => SettingsFakes::client(['interval_hours' => 12])])));
        $store->setClient('17', 'cust1', SubscriptionSettings::clientPayload(SettingsFakes::json(['rev' => 1, 'client' => SettingsFakes::client(['interval_hours' => 6])])));
        $before = (string) file_get_contents($this->fakes->subscriptionFile('17'));

        try {
            // A page built at rev 1 sends its change after the file reached rev 2.
            $store->setClient('17', 'cust1', SubscriptionSettings::clientPayload(SettingsFakes::json(['rev' => 1, 'client' => SettingsFakes::client(['backup_last' => 3])])));
            self::fail('a stale rev was accepted');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('changed since the page was opened', $e->getMessage());
        }
        self::assertSame($before, (string) file_get_contents($this->fakes->subscriptionFile('17')));
        $lines = $this->fakes->auditLines();
        self::assertCount(3, $lines);
        self::assertSame('set-client', $lines[2]['kind']);
        self::assertStringStartsWith('refused: ', $lines[2]['result']);
        self::assertSame(2, $lines[2]['before']['rev']);
        self::assertNull($lines[2]['after']);
    }

    public function testAWriteThatFailsIsAuditedAsFailed(): void
    {
        $store = $this->fakes->store(0.1);
        $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 0, 'admin' => SettingsFakes::admin()])));

        // A lock that stays busy past lockWait.
        $held = fopen($this->fakes->subscriptionFile('17') . '.lock', 'c');
        self::assertTrue(flock($held, LOCK_EX | LOCK_NB));
        try {
            $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 1, 'admin' => SettingsFakes::admin(['frozen' => true])])));
            self::fail('written while another writer held the lock');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('busy', $e->getMessage());
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }

        // A file that cannot be read.
        file_put_contents($this->fakes->subscriptionFile('17'), '{"format": "relical-subscription-settings"');
        try {
            $store->setClient('17', 'cust1', SubscriptionSettings::clientPayload(SettingsFakes::json(['rev' => 1, 'client' => SettingsFakes::client(['interval_hours' => 12])])));
            self::fail('a broken file was written over');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('cannot be read', $e->getMessage());
        }

        $lines = $this->fakes->auditLines();
        self::assertCount(3, $lines);
        self::assertSame('set-admin', $lines[1]['kind']);
        self::assertSame('failed: busy: another change to these settings is being saved; try again in a moment', $lines[1]['result']);
        self::assertNull($lines[1]['after']);
        self::assertSame('set-client', $lines[2]['kind']);
        self::assertStringStartsWith('failed: ', $lines[2]['result']);
        self::assertStringContainsString('cannot be read', $lines[2]['result']);
        self::assertNull($lines[2]['before'], 'nothing was read');
        self::assertNull($lines[2]['after']);
    }

    public function testOnlyAnAdministratorWritesTheAdministratorSection(): void
    {
        $this->expectException(InvalidArgumentException::class);
        try {
            $this->fakes->store()->setAdmin('17', 'cust1', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 0, 'admin' => SettingsFakes::admin(['locks' => []])])));
        } finally {
            self::assertFileDoesNotExist($this->fakes->subscriptionFile('17'));
            self::assertSame('refused: only an administrator changes these settings', $this->fakes->auditLines()[0]['result']);
        }
    }

    public function testASubscriptionThatIsNotLiveIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no subscription with id 99');
        $this->fakes->store()->setAdmin('99', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 0, 'admin' => SettingsFakes::admin()])));
    }

    public function testAClientWritesItsOwnSectionOnly(): void
    {
        $store = $this->fakes->store();
        $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 0, 'admin' => SettingsFakes::admin(['age_days' => 500, 'keep_flagged' => false])])));

        $doc = $store->setClient('17', 'cust1', SubscriptionSettings::clientPayload(SettingsFakes::json(['rev' => 1, 'client' => SettingsFakes::client(['interval_hours' => 12, 'backup_last' => 40])])));

        self::assertSame(2, $doc['rev']);
        self::assertSame(SettingsFakes::admin(['age_days' => 500, 'keep_flagged' => false]), $doc['admin'], 'the administrator section is untouched');
        self::assertSame(['mode' => null, 'age_days' => null, 'interval_hours' => 12, 'backup_last' => 40, 'single_copy_ack' => null], $doc['client']);
        self::assertSame('cust1', $doc['updated_by']);
        $line = $this->fakes->auditLines()[1];
        self::assertSame('set-client', $line['kind']);
        self::assertSame(['rev' => 2, 'client' => $doc['client']], $line['after']);
    }

    public function testAClientPayloadCannotNameAnAdministratorKey(): void
    {
        foreach (['locks' => [], 'frozen' => false, 'keep_flagged' => true, 'backup_retention' => null] as $key => $value) {
            try {
                SubscriptionSettings::clientPayload(SettingsFakes::json(['rev' => 0, 'client' => SettingsFakes::client([$key => $value])]));
                self::fail($key . ' accepted in a client payload');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($key, $e->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        SubscriptionSettings::clientPayload(SettingsFakes::json(['rev' => 0, 'admin' => SettingsFakes::admin()]));
    }

    public function testAnotherCustomersSubscriptionIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('you may not change the settings of subscription 18');
        $this->fakes->store()->setClient('18', 'cust1', SubscriptionSettings::clientPayload(SettingsFakes::json(['rev' => 0, 'client' => SettingsFakes::client(['interval_hours' => 12])])));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, array<string, mixed>, string}> */
    public static function refusedClientChoices(): iterable
    {
        yield 'the mode while locked' => [['locks' => ['mode']], [], ['mode' => 'copy-delete', 'age_days' => 400, 'single_copy_ack' => true], 'set by your provider'];
        yield 'the age while locked' => [['locks' => ['age']], [], ['age_days' => 400], 'set by your provider'];
        yield 'the age without mode in client_may' => [[], ['client_may' => 'interval,copies'], ['age_days' => 400], 'set by your provider'];
        yield 'the interval while locked' => [['locks' => ['interval']], [], ['interval_hours' => 12], 'set by your provider'];
        yield 'the interval when not in client_may' => [[], ['client_may' => 'mode,copies'], ['interval_hours' => 12], 'set by your provider'];
        yield 'the copies while locked' => [['locks' => ['copies']], [], ['backup_last' => 3], 'set by your provider'];
        yield 'an interval not offered' => [[], ['client_intervals' => '24,12'], ['interval_hours' => 6], 'every 24 or 12 hours'];
        yield 'an age below the minimum' => [[], ['client_min_age_days' => '180'], ['age_days' => 90], 'at least 180 days'];
        yield 'more copies than allowed' => [[], ['backup_last_max' => '20'], ['backup_last' => 21], 'at most 20'];
        yield 'copy and delete without the tick' => [[], [], ['mode' => 'copy-delete', 'age_days' => 400], 'tick'];
    }

    /**
     * @dataProvider refusedClientChoices
     * @param array<string, mixed> $admin
     * @param array<string, mixed> $global
     * @param array<string, mixed> $client
     */
    public function testTheClientsChoicesAreCheckedAsRootAgainstTheLimits(array $admin, array $global, array $client, string $message): void
    {
        $this->fakes->global = $global;
        $store = $this->fakes->store();
        $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 0, 'admin' => SettingsFakes::admin($admin)])));
        $before = (string) file_get_contents($this->fakes->subscriptionFile('17'));

        try {
            $store->setClient('17', 'cust1', SubscriptionSettings::clientPayload(SettingsFakes::json(['rev' => 1, 'client' => SettingsFakes::client($client)])));
            self::fail('accepted');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertSame($before, (string) file_get_contents($this->fakes->subscriptionFile('17')));
    }

    public function testAnUnchangedValueOutsideNewLimitsDoesNotBlockOtherChanges(): void
    {
        $store = $this->fakes->store();
        $store->setClient('17', 'cust1', SubscriptionSettings::clientPayload(SettingsFakes::json(['rev' => 0, 'client' => SettingsFakes::client(['interval_hours' => 6])])));
        // The administrator then stops offering 6 hours; resolution ignores
        // the stored 6, and the client can still change something else.
        $this->fakes->global = ['client_intervals' => '24,12'];
        $doc = $this->fakes->store()->setClient('17', 'cust1', SubscriptionSettings::clientPayload(SettingsFakes::json(['rev' => 1, 'client' => SettingsFakes::client(['interval_hours' => 6, 'backup_last' => 5])])));

        self::assertSame(6, $doc['client']['interval_hours']);
        self::assertSame(5, $doc['client']['backup_last']);
    }

    public function testTheTickIsStampedAsRootAndKeptUntilWithdrawn(): void
    {
        $store = $this->fakes->store();
        $copyDelete = SettingsFakes::client(['mode' => 'copy-delete', 'age_days' => 730, 'single_copy_ack' => true]);
        $doc = $store->setClient('17', 'cust1', SubscriptionSettings::clientPayload(SettingsFakes::json(['rev' => 0, 'client' => $copyDelete])));
        self::assertSame(['at' => SettingsFakes::NOW, 'by' => 'cust1'], $doc['client']['single_copy_ack']);

        $this->fakes->accounts['cust1b'] = '5';
        $doc = $this->fakes->store()->setClient('17', 'cust1b', SubscriptionSettings::clientPayload(SettingsFakes::json(['rev' => 1, 'client' => ['age_days' => 800] + $copyDelete])));
        self::assertSame(['at' => SettingsFakes::NOW, 'by' => 'cust1'], $doc['client']['single_copy_ack'], 'the first tick is kept');

        $doc = $store->setClient('17', 'cust1', SubscriptionSettings::clientPayload(SettingsFakes::json(['rev' => 2, 'client' => SettingsFakes::client(['mode' => 'copy'])])));
        self::assertNull($doc['client']['single_copy_ack']);
    }

    public function testWritesHappenOnlyAsRoot(): void
    {
        $this->fakes->root = false;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('only as root');
        try {
            $this->fakes->store()->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 0, 'admin' => SettingsFakes::admin()])));
        } finally {
            self::assertFileDoesNotExist($this->fakes->subscriptionFile('17'));
        }
    }

    public function testAHeldLockMakesTheWriteWaitThenRefuse(): void
    {
        $store = $this->fakes->store(0.2);
        $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 0, 'admin' => SettingsFakes::admin()])));
        $held = fopen($this->fakes->subscriptionFile('17') . '.lock', 'c');
        self::assertTrue(flock($held, LOCK_EX | LOCK_NB));

        $start = microtime(true);
        try {
            $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 1, 'admin' => SettingsFakes::admin(['frozen' => true])])));
            self::fail('written while another writer held the lock');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('busy', $e->getMessage());
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }
        self::assertGreaterThanOrEqual(0.2, microtime(true) - $start);
        self::assertSame(1, SubscriptionSettings::decode((string) file_get_contents($this->fakes->subscriptionFile('17')), '17')['rev']);

        $doc = $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 1, 'admin' => SettingsFakes::admin(['frozen' => true])])));
        self::assertSame(2, $doc['rev'], 'written once the lock is free');
    }

    public function testTheSubscriptionLockIsNeverTakenUnderADomainLock(): void
    {
        $store = $this->fakes->store();
        $this->expectException(LogicException::class);
        $store->withDomainLock(SettingsFakes::SHOP_GUID, static fn () => $store->withSubscriptionLock('17', static fn () => null));
    }

    public function testAFileThatCannotBeReadIsNeverOverwritten(): void
    {
        $store = $this->fakes->store();
        $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 0, 'admin' => SettingsFakes::admin()])));
        file_put_contents($this->fakes->subscriptionFile('17'), '{"format": "relical-subscription-settings"');

        try {
            $store->setAdmin('17', 'admin', SubscriptionSettings::adminPayload(SettingsFakes::json(['rev' => 1, 'admin' => SettingsFakes::admin()])));
            self::fail('a broken file was overwritten');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('17.json', $e->getMessage());
        }
        self::assertSame('{"format": "relical-subscription-settings"', file_get_contents($this->fakes->subscriptionFile('17')));
    }

    public function testASymlinkedFileIsRefused(): void
    {
        mkdir(dirname($this->fakes->subscriptionFile('17')), 0700, true);
        file_put_contents($this->fakes->dir . '/elsewhere', (string) file_get_contents(self::FIXTURE));
        symlink($this->fakes->dir . '/elsewhere', $this->fakes->subscriptionFile('17'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('symbolic link');
        $this->fakes->store()->subscription('17');
    }

    /** @return iterable<string, array{string}> */
    public static function refusedPayloads(): iterable
    {
        yield 'not ASCII' => ['{"rev": 0, "client": {"mode": "cöpy"}}'];
        yield 'a control character' => ["{\"rev\": 0,\n\"client\": {}}"];
        yield 'too long' => ['{"rev": 0, "client": {"mode": null' . str_repeat(' ', 4096) . '}}'];
        yield 'escaped non-ASCII' => ['{"rev": 0, "client": {"mode": "cöpy", "age_days": null, "interval_hours": null, "backup_last": null, "single_copy_ack": false}}'];
        yield 'a negative rev' => ['{"rev": -1, "client": {"mode": null, "age_days": null, "interval_hours": null, "backup_last": null, "single_copy_ack": false}}'];
        yield 'the tick as a stamp' => ['{"rev": 0, "client": {"mode": null, "age_days": null, "interval_hours": null, "backup_last": null, "single_copy_ack": {"at": "2026-11-05T09:12:00Z", "by": "cust1"}}}'];
        yield 'a missing key' => ['{"rev": 0, "client": {"mode": null, "age_days": null, "interval_hours": null, "single_copy_ack": false}}'];
        yield 'encoded' => [RootArgs::encode(['{"rev": 0, "client": {"mode": "cöpy"}}'])[0]];
    }

    /** @dataProvider refusedPayloads */
    public function testPayloadsOutsideTheContractAreRefused(string $payload): void
    {
        $this->expectException(InvalidArgumentException::class);
        SubscriptionSettings::clientPayload($payload);
    }

    public function testTheClientLimitsAreReadFromTheGlobalSettings(): void
    {
        $defaults = (new Settings(static fn (string $n, ?string $d): ?string => $d))->clientLimits();
        self::assertSame(['client_may' => ['interval', 'mode', 'copies'], 'client_intervals' => [24, 12, 6], 'client_min_age_days' => 90, 'backup_last_max' => 60], $defaults);

        $set = ['client_may' => 'domain_off,interval', 'client_intervals' => '12', 'client_min_age_days' => '365', 'backup_last_max' => '0'];
        $limits = (new Settings(static fn (string $n, ?string $d): ?string => $set[$n] ?? $d))->clientLimits();
        self::assertSame(['client_may' => ['domain_off', 'interval'], 'client_intervals' => [12], 'client_min_age_days' => 365, 'backup_last_max' => 0], $limits);

        // A stored value that cannot be read allows the client nothing.
        $bad = ['client_may' => 'interval,everything', 'client_intervals' => '7', 'client_min_age_days' => 'x', 'backup_last_max' => '-1'];
        $limits = (new Settings(static fn (string $n, ?string $d): ?string => $bad[$n] ?? $d))->clientLimits();
        self::assertSame(['client_may' => [], 'client_intervals' => [], 'client_min_age_days' => SubscriptionSettings::AGE_MAX, 'backup_last_max' => 0], $limits);
    }

    public function testTheWebProcessHasNoWritePathToTheSettingsFiles(): void
    {
        // Controllers, views and hooks run as the panel user; they reach the
        // settings only through RootScripts and subscription-settings.php.
        $root = dirname(__DIR__);
        $files = [];
        foreach (['plib/controllers', 'plib/views', 'plib/hooks', 'htdocs'] as $dir) {
            if (!is_dir($root . '/' . $dir)) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isFile()) {
                    $files[] = $file->getPathname();
                }
            }
        }
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            foreach (['SettingsStore', 'PanelAudit', 'SUBSCRIPTION_SETTINGS_DIR', 'DOMAIN_SETTINGS_DIR', 'PANEL_AUDIT', '/etc/relical/subscriptions', '/etc/relical/domains'] as $needle) {
                self::assertStringNotContainsString($needle, $source, $file);
            }
        }
    }

    public function testTheRootScriptArgumentsAreASCIIIdentifiersAndAPayload(): void
    {
        $payload = SettingsFakes::json(['rev' => 0, 'client' => SettingsFakes::client()]);
        self::assertSame(['set-client', '17', 'cust1', $payload], Command::scriptArgs('subscription-settings.php', ['set-client', '17', 'cust1', $payload]));
        self::assertSame(['get', '17'], Command::scriptArgs('subscription-settings.php', ['get', '17']));
    }
}
