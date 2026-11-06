<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\ArchivesView;
use PHPUnit\Framework\TestCase;

/**
 * The administrator's archives page (design 8.2, 6.3, 6.4): what it shows
 * of `archive-list --held`, which actions it offers, and what each form
 * may send. The reviewer's attacks: a purge offered before it is due, an
 * adoption offered over content, another account reachable without the
 * "different account" switch.
 */
final class ArchivesViewTest extends TestCase
{
    private const NOW = 1793956320; // 2026-11-06T09:12:00Z
    private const HELD = 'a1b2c3d4e5f607189';
    private const TWIN = 'a0c1d2e3f4a5b6c7d';
    private const TWIN_EMPTY = 'a0c2d3e4f5a6b7c8e';
    private const GUID = '9f0a1b2c-3d4e-4f5a-8b6c-7d8e9f0a1b2c';

    /** @return list<array<string, mixed>> */
    private static function held(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-list-held.json'), true);
    }

    /** @return array<string, mixed> */
    private static function purgeDryRun(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-purge-dry-run.json'), true);
    }

    /**
     * The contract's usage document with the previous account of the held
     * archive (cust0) given a subscription: a domain without an archive
     * yet, one with an empty archive and one whose archive holds mail; and
     * a fourth account with a domain without an archive.
     *
     * @return array<string, mixed>
     */
    private static function usage(): array
    {
        $usage = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/usage.json'), true);
        $entry = static fn (string $id, string $name, string $guid, string $archive, int $messages): array => [
            'domain' => ['id' => $id, 'name' => $name, 'guid' => $guid],
            'subscription' => ['id' => '50', 'name' => 'new.example.test'],
            'account' => ['id' => '3', 'login' => 'cust0', 'type' => 'customer'],
            'archive' => ['id' => $archive, 'state' => 'active', 'archived_bytes' => $messages * 1000, 'stored_bytes' => $messages * 900, 'messages' => $messages],
        ];
        $usage['domains'][] = $entry('51', 'empty.example.test', '11111111-1111-4111-8111-111111111111', 'a1111111111111111', 0);
        $usage['domains'][] = $entry('52', 'full.example.test', '22222222-2222-4222-8222-222222222222', 'a2222222222222222', 5);
        $usage['subscriptions'][] = ['id' => '50', 'name' => 'new.example.test', 'panel_status' => 'active',
            'account' => ['id' => '3', 'login' => 'cust0', 'type' => 'customer'],
            'archived_domains' => ['new.example.test', 'empty.example.test', 'full.example.test']];
        $usage['subscriptions'][] = ['id' => '60', 'name' => 'other.example.test', 'panel_status' => 'active',
            'account' => ['id' => '9', 'login' => 'cust9', 'type' => 'customer'],
            'archived_domains' => ['other.example.test']];

        return $usage;
    }

    /** @return array<string, mixed> */
    private static function row(array $page, string $archive): array
    {
        foreach ($page['rows'] as $row) {
            if ($row['archive'] === $archive) {
                return $row;
            }
        }
        self::fail('no row for ' . $archive);
    }

    /** @param list<array<string, mixed>> $targets @return list<string> */
    private static function names(array $targets): array
    {
        return array_column($targets, 'domain');
    }

    public function testTheListShowsEachArchiveWithWhatTheCoreSaid(): void
    {
        $page = ArchivesView::build(self::held(), self::NOW);

        self::assertSame('', $page['error']);
        self::assertCount(3, $page['rows']);
        $held = self::row($page, self::HELD);
        self::assertSame('old.example.test', $held['domain']['name']);
        self::assertSame('old.example.test', $held['subscription']['name']);
        self::assertSame(['id' => '3', 'login' => 'cust0', 'type' => 'customer'], $held['account']);
        self::assertSame('held', $held['state']);
        self::assertSame('off', $held['reason']);
        self::assertSame('2025-10-20T02:00:00Z', $held['held_since']);
        self::assertSame('2026-10-20T02:00:00Z', $held['purge_due']);
        self::assertSame('1.0 GiB', $held['size']);
        self::assertSame(10422, $held['messages']);
        self::assertTrue($held['has_content']);
        self::assertSame([], $held['duplicate_of']);

        $twin = self::row($page, self::TWIN);
        self::assertSame([self::TWIN_EMPTY], $twin['duplicate_of']);
        self::assertStringContainsString(self::TWIN_EMPTY, $twin['status']);
        self::assertFalse(self::row($page, self::TWIN_EMPTY)['has_content']);
    }

    public function testAListTheCoreCouldNotGiveIsAnError(): void
    {
        self::assertSame('the held list is not a list', ArchivesView::build(['archive' => 'x'], self::NOW)['error']);
        self::assertSame('no archive', ArchivesView::build(['error' => 'no archive'], self::NOW)['error']);
        $odd = self::held();
        $odd[0]['archive'] = '../x';
        $odd[1]['domain']['name'] = 'Not A Domain';
        $page = ArchivesView::build($odd, self::NOW);
        self::assertSame([self::TWIN_EMPTY], array_column($page['rows'], 'archive'), 'an entry outside the contract is left out');
        self::assertSame(2, $page['unreadable']);
    }

    public function testAPurgeIsOfferedOnlyWhenItIsDue(): void
    {
        $due = self::row(ArchivesView::build(self::held(), self::NOW), self::HELD);
        self::assertTrue($due['purge']['offered']);
        self::assertArrayHasKey('purge-dry-run', $due['actions']);

        $early = self::row(ArchivesView::build(self::held(), strtotime('2026-10-20T01:59:59Z')), self::HELD);
        self::assertFalse($early['purge']['offered'], 'one second before it is due');
        self::assertSame('It can be purged from 2026-10-20T02:00:00Z, when its hold period ends.', $early['purge']['why']);
        self::assertArrayNotHasKey('purge-dry-run', $early['actions']);
        self::assertTrue(self::row(ArchivesView::build(self::held(), strtotime('2026-10-20T02:00:00Z')), self::HELD)['purge']['offered'], 'from the moment it is due');

        $cases = [
            'owner-changed' => [['held_reason' => 'owner-changed'], 'changed owner'],
            'retired with mail' => [['held_reason' => 'retired'], 'never purged'],
            'client destination' => [['destination_owner' => 'client'], 'client\'s own destination'],
            'no date' => [['purge_due' => null], 'not known'],
            'a date that is not one' => [['purge_due' => 'soon'], 'not known'],
            'not held' => [['state' => 'active', 'held_reason' => null], 'Only a held archive'],
        ];
        foreach ($cases as $name => [$over, $why]) {
            $list = self::held();
            $list[0] = array_replace($list[0], $over);
            $row = self::row(ArchivesView::build($list, self::NOW), self::HELD);
            self::assertFalse($row['purge']['offered'], $name);
            self::assertStringContainsString($why, $row['purge']['why'], $name);
            self::assertArrayNotHasKey('purge-dry-run', $row['actions'], $name);
        }
        $list = self::held();
        $list[0]['held_reason'] = 'retired';
        $list[0]['has_content'] = false;
        self::assertTrue(self::row(ArchivesView::build($list, self::NOW), self::HELD)['purge']['offered'], 'a retired archive that holds nothing');

        foreach ([self::TWIN, self::TWIN_EMPTY] as $twin) {
            self::assertFalse(self::row(ArchivesView::build(self::held(), self::NOW), $twin)['purge']['offered'], 'a duplicate binding is never purged from here');
        }
        $list = self::held();
        $list[0]['duplicate_of'] = [self::TWIN];
        $shared = self::row(ArchivesView::build($list, self::NOW), self::HELD);
        self::assertFalse($shared['purge']['offered'], 'a held archive whose binding another one carries too');
        self::assertSame('Only a held archive can be purged.', $shared['purge']['why']);
        self::assertArrayNotHasKey('purge-dry-run', $shared['actions']);
    }

    public function testThePurgeGuardsOfTheDryRun(): void
    {
        $guards = ArchivesView::purgeGuards(self::purgeDryRun());
        self::assertCount(6, $guards['rows']);
        self::assertSame(['Held past its hold period', 'yes', ''], $guards['rows'][0]);
        self::assertSame(['No live domain with that name or owner account', 'no', 'live domain old.example.test (id 41) has archiving on'], $guards['rows'][5]);
        self::assertTrue($guards['live_match']);
        self::assertFalse($guards['blocked'], 'only the second tick is missing');

        $other = self::purgeDryRun();
        $other['guards'][2]['ok'] = false;
        self::assertTrue(ArchivesView::purgeGuards($other)['blocked']);
        $none = self::purgeDryRun();
        $none['guards'] = [];
        self::assertTrue(ArchivesView::purgeGuards($none)['blocked'], 'no guard printed: nothing proves the purge safe');
        $clear = self::purgeDryRun();
        $clear['guards'][5]['ok'] = true;
        self::assertFalse(ArchivesView::purgeGuards($clear)['blocked'], 'every guard passed');
        foreach (['a string' => 'no-live-name-or-account-match', 'no name' => ['ok' => true], 'a name that is not a string' => ['guard' => 5, 'ok' => true]] as $name => $odd) {
            $malformed = $clear;
            $malformed['guards'][] = $odd;
            self::assertTrue(ArchivesView::purgeGuards($malformed)['blocked'], 'a guard entry that cannot be read blocks the purge: ' . $name);
        }
        $unknown = self::purgeDryRun();
        $unknown['guards'][] = ['guard' => 'something-new', 'ok' => true];
        self::assertSame(['something-new', 'yes', ''], ArchivesView::purgeGuards($unknown)['rows'][6]);
    }

    /** @return array<string, mixed> the record of a finished dry run of the purge */
    private static function dryRunRecord(array $over = []): array
    {
        return array_replace(['id' => 'j20261106T091000Z-000001', 'kind' => 'purge-dry-run', 'subscription' => 'old.example.test', 'archive' => self::HELD, 'state' => 'done',
            'finished' => gmdate(DATE_ATOM, self::NOW - 120), 'result' => self::purgeDryRun()], $over);
    }

    public function testAPurgeNeedsItsDryRunTheTypedNameAndTheSecondTick(): void
    {
        $row = self::row(ArchivesView::build(self::held(), self::NOW), self::HELD);

        self::assertSame(['--archive', self::HELD, '--confirm', 'old.example.test', '--live-name-ok'], ArchivesView::purgeFlags($row, self::dryRunRecord(), ['confirm' => 'old.example.test', 'live_name_ok' => '1'], self::NOW));

        $refused = [
            'no second tick' => [self::dryRunRecord(), ['confirm' => 'old.example.test', 'live_name_ok' => '0'], 'second tick'],
            'the wrong name' => [self::dryRunRecord(), ['confirm' => 'old.example.tes', 'live_name_ok' => '1'], 'Type the old domain name'],
            'the name in capitals' => [self::dryRunRecord(), ['confirm' => 'OLD.EXAMPLE.TEST', 'live_name_ok' => '1'], 'Type the old domain name'],
            'no dry run' => [null, ['confirm' => 'old.example.test', 'live_name_ok' => '1'], 'dry run'],
            'a dry run of another archive' => [self::dryRunRecord(['archive' => self::TWIN]), ['confirm' => 'old.example.test', 'live_name_ok' => '1'], 'dry run'],
            'a dry run that answered for another archive' => [self::dryRunRecord(['result' => ['archive' => self::TWIN] + self::purgeDryRun()]), ['confirm' => 'old.example.test', 'live_name_ok' => '1'], 'dry run'],
            'a dry run that failed' => [self::dryRunRecord(['state' => 'failed']), ['confirm' => 'old.example.test', 'live_name_ok' => '1'], 'dry run'],
            'a removal dry run' => [self::dryRunRecord(['kind' => 'removal-dry-run']), ['confirm' => 'old.example.test', 'live_name_ok' => '1'], 'dry run'],
            'another subscription' => [self::dryRunRecord(['subscription' => 'example.test']), ['confirm' => 'old.example.test', 'live_name_ok' => '1'], 'dry run'],
        ];
        $refused['a dry run of an archive of another name'] = [self::dryRunRecord(['result' => ['last_name' => 'older.example.test'] + self::purgeDryRun()]), ['confirm' => 'old.example.test', 'live_name_ok' => '1'], 'Type the old domain name'];
        $blocked = self::purgeDryRun();
        $blocked['guards'][4]['ok'] = false;
        $refused['a guard that failed'] = [self::dryRunRecord(['result' => $blocked]), ['confirm' => 'old.example.test', 'live_name_ok' => '1'], 'guard'];
        foreach ($refused as $name => [$dryRun, $input, $message]) {
            try {
                ArchivesView::purgeFlags($row, $dryRun, $input, self::NOW);
                self::fail('accepted: ' . $name);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage(), $name);
            }
        }

        $clear = self::purgeDryRun();
        $clear['guards'][5] = ['guard' => 'no-live-name-or-account-match', 'ok' => true];
        self::assertSame(['--archive', self::HELD, '--confirm', 'old.example.test'], ArchivesView::purgeFlags($row, self::dryRunRecord(['result' => $clear]), ['confirm' => 'old.example.test', 'live_name_ok' => '1'], self::NOW), 'no second tick asked when nothing matches');

        $early = self::row(ArchivesView::build(self::held(), strtotime('2026-10-01T00:00:00Z')), self::HELD);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('It can be purged from 2026-10-20T02:00:00Z');
        ArchivesView::purgeFlags($early, self::dryRunRecord(), ['confirm' => 'old.example.test', 'live_name_ok' => '1'], self::NOW);
    }

    public function testAdoptionIsOfferedOnlyIntoEmptyOrMissingArchivesOfThePreviousAccount(): void
    {
        $page = ArchivesView::build(self::held(), self::NOW);
        $row = self::row($page, self::HELD);
        self::assertArrayHasKey('adopt', $row['actions']);

        $same = ArchivesView::adoptTargets($page, $row, self::usage(), null, false);
        self::assertSame(['empty.example.test', 'new.example.test'], self::names($same));
        self::assertSame(['empty', 'missing'], array_column($same, 'kind'));
        self::assertSame([true, true], array_column($same, 'same_account'));
        self::assertSame('new.example.test', $same[0]['subscription']);
        self::assertSame(['id' => '3', 'login' => 'cust0'], $same[0]['account']);

        $all = ArchivesView::adoptTargets($page, $row, self::usage(), null, true);
        self::assertSame(['empty.example.test', 'new.example.test', 'other.example.test'], self::names($all), 'other accounts only behind the switch');
        self::assertFalse($all[2]['same_account']);
        foreach (['full.example.test', 'example.test', 'shop.example.test', 'mailonly.example.test', 'old.example.test', 'twin.example.test'] as $content) {
            self::assertNotContains($content, self::names($all), $content . ': an archive that holds mail, or a duplicated binding, is never offered');
        }

        $none = ArchivesView::adoptTargets($page, $row, null, null, true);
        self::assertSame([], $none, 'without the usage document nothing is offered');
    }

    public function testAnAdoptionIntoAnotherAccountNeedsTheSwitchAndThePreviousLogin(): void
    {
        $page = ArchivesView::build(self::held(), self::NOW);
        $row = self::row($page, self::HELD);
        $all = ArchivesView::adoptTargets($page, $row, self::usage(), null, true);

        self::assertSame(['subscription' => 'new.example.test', 'flags' => ['--archive', self::HELD, '--domain', 'new.example.test', '--confirm', 'new.example.test']],
            ArchivesView::adoptFlags($row, $all, ['domain' => 'new.example.test', 'confirm' => 'new.example.test']));
        self::assertSame(['subscription' => 'other.example.test', 'flags' => ['--archive', self::HELD, '--domain', 'other.example.test', '--confirm', 'other.example.test', '--other-account-ok', '--confirm-account', 'cust0']],
            ArchivesView::adoptFlags($row, $all, ['domain' => 'other.example.test', 'confirm' => 'other.example.test', 'other_account' => '1', 'confirm_account' => 'cust0']));

        $same = ArchivesView::adoptTargets($page, $row, self::usage(), null, false);
        $refused = [
            'another account from the list without the switch' => [$same, ['domain' => 'other.example.test', 'confirm' => 'other.example.test', 'other_account' => '1', 'confirm_account' => 'cust0'], 'Choose one of the domains in the list'],
            'the switch off' => [$all, ['domain' => 'other.example.test', 'confirm' => 'other.example.test', 'confirm_account' => 'cust0'], 'different account'],
            'no login typed' => [$all, ['domain' => 'other.example.test', 'confirm' => 'other.example.test', 'other_account' => '1'], 'previous account'],
            'the new account\'s login' => [$all, ['domain' => 'other.example.test', 'confirm' => 'other.example.test', 'other_account' => '1', 'confirm_account' => 'cust9'], 'previous account'],
            'the domain not typed' => [$all, ['domain' => 'new.example.test', 'confirm' => ''], 'Type the domain name'],
            'another domain typed' => [$all, ['domain' => 'new.example.test', 'confirm' => 'empty.example.test'], 'Type the domain name'],
            'a domain with mail' => [$all, ['domain' => 'full.example.test', 'confirm' => 'full.example.test'], 'Choose one of the domains in the list'],
        ];
        foreach ($refused as $name => [$targets, $input, $message]) {
            try {
                ArchivesView::adoptFlags($row, $targets, $input);
                self::fail('accepted: ' . $name);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage(), $name);
            }
        }
    }

    public function testAnArchiveHeldBecauseItsOwnerChangedIsOfferedForItsOwnDomain(): void
    {
        $list = self::held();
        $list[0]['held_reason'] = 'owner-changed';
        $page = ArchivesView::build($list, self::NOW);
        $row = self::row($page, self::HELD);
        self::assertArrayHasKey('adopt', $row['actions']);
        $own = ['name' => 'old.example.test', 'guid' => self::GUID, 'subscription' => 'old.example.test', 'account' => ['id' => '12', 'login' => 'newcust']];

        self::assertSame([], ArchivesView::adoptTargets($page, $row, self::usage(), $own, false), 'its own domain is another account\'s: only behind the switch');

        $targets = ArchivesView::adoptTargets($page, $row, self::usage(), $own, true);
        self::assertSame(['old.example.test'], self::names($targets), 'its own domain and nothing else, whatever the usage document lists');
        self::assertSame('own', $targets[0]['kind']);
        self::assertFalse($targets[0]['same_account'], 'its own domain, under the new account');
        self::assertSame(['id' => '12', 'login' => 'newcust'], $targets[0]['account']);
        self::assertStringContainsString('previous account cust0, new account newcust', $targets[0]['label']);

        self::assertSame(['subscription' => 'old.example.test', 'flags' => ['--archive', self::HELD, '--domain', 'old.example.test', '--confirm', 'old.example.test', '--other-account-ok', '--confirm-account', 'cust0']],
            ArchivesView::adoptFlags($row, $targets, ['domain' => 'old.example.test', 'confirm' => 'old.example.test', 'other_account' => '1', 'confirm_account' => 'cust0']));
        foreach ([
            'the switch off' => [['domain' => 'old.example.test', 'confirm' => 'old.example.test'], 'different account'],
            'the new account\'s login' => [['domain' => 'old.example.test', 'confirm' => 'old.example.test', 'other_account' => '1', 'confirm_account' => 'newcust'], 'previous account'],
        ] as $name => [$input, $message]) {
            try {
                ArchivesView::adoptFlags($row, $targets, $input);
                self::fail('accepted: ' . $name);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage(), $name);
            }
        }

        $sameAccount = ArchivesView::adoptTargets($page, $row, self::usage(), ['account' => ['id' => '3', 'login' => 'cust0']] + $own, false);
        self::assertSame(['own'], array_column($sameAccount, 'kind'), 'under the previous account it needs no switch');
        self::assertTrue($sameAccount[0]['same_account']);

        $other = ArchivesView::adoptTargets($page, $row, self::usage(), ['guid' => '00000000-0000-4000-8000-000000000000'] + $own, true);
        self::assertSame([], $other, 'a domain of that name with another GUID is not its own');
        $offOwn = ArchivesView::adoptTargets(ArchivesView::build(self::held(), self::NOW), self::row(ArchivesView::build(self::held(), self::NOW), self::HELD), self::usage(), $own, true);
        self::assertNotContains('own', array_column($offOwn, 'kind'), 'only an archive held because its owner changed');
    }

    public function testARetiredArchiveIsNeverAdopted(): void
    {
        $list = self::held();
        $list[0]['held_reason'] = 'retired';
        $page = ArchivesView::build($list, self::NOW);
        $row = self::row($page, self::HELD);
        self::assertArrayNotHasKey('adopt', $row['actions']);
        self::assertSame([], ArchivesView::adoptTargets($page, $row, self::usage(), null, true));
    }

    /**
     * A live archived domain with no archive in the usage document whose
     * binding a held archive carries (its archiving was switched on again
     * and resumes on that archive at its next run) is no target: its
     * archive holds mail.
     */
    public function testALiveDomainWhoseBindingAHeldArchiveCarriesIsNoTarget(): void
    {
        $resumed = '77777777-7777-4777-8777-777777777777';
        $carrier = ['archive' => 'a7777777777777777', 'domain' => ['id' => '70', 'name' => 'resumed.example.test', 'guid' => $resumed],
            'subscription' => ['id' => '50', 'name' => 'new.example.test'], 'account' => ['id' => '3', 'login' => 'cust0', 'type' => 'customer'],
            'state' => 'held', 'held_reason' => 'off', 'held_since' => '2026-11-01T02:00:00Z', 'purge_due' => '2027-11-01T02:00:00Z',
            'destination_owner' => 'provider', 'stored_bytes' => 4096, 'messages' => 12, 'removed_ever' => 0, 'has_content' => true, 'duplicate_of' => []];
        $usage = self::usage();
        $usage['subscriptions'][count($usage['subscriptions']) - 2]['archived_domains'][] = 'resumed.example.test';
        $usage['subscriptions'][count($usage['subscriptions']) - 2]['archived_domains'][] = 'renamed.example.test';
        $list = self::held();
        $list[] = $carrier;
        $page = ArchivesView::build($list, self::NOW);
        $row = self::row($page, self::HELD);
        $guids = static fn (array $known): \Closure => static fn (string $name): ?string => $known[$name] ?? null;

        $byGuid = ArchivesView::adoptTargets($page, $row, $usage, null, false, $guids(['resumed.example.test' => strtoupper($resumed), 'renamed.example.test' => '88888888-8888-4888-8888-888888888888', 'new.example.test' => '99999999-9999-4999-8999-999999999999']));
        self::assertSame(['empty.example.test', 'new.example.test', 'renamed.example.test'], self::names($byGuid), 'the held archive carries its GUID');

        $renamed = ArchivesView::adoptTargets($page, $row, $usage, null, false, $guids(['renamed.example.test' => $resumed, 'resumed.example.test' => '88888888-8888-4888-8888-888888888888']));
        self::assertNotContains('renamed.example.test', self::names($renamed), 'the GUID decides, not the name');
        self::assertContains('resumed.example.test', self::names($renamed), 'a new domain of that name has another GUID');

        $unknown = ArchivesView::adoptTargets($page, $row, $usage, null, false, $guids([]));
        self::assertNotContains('resumed.example.test', self::names($unknown), 'the GUID could not be read: the name of a held archive that holds mail is left out');
        self::assertContains('renamed.example.test', self::names($unknown));
        self::assertSame(self::names($unknown), self::names(ArchivesView::adoptTargets($page, $row, $usage, null, false)), 'without Plesk every GUID is unknown');

        $list[count($list) - 1]['has_content'] = false;
        $list[count($list) - 1]['messages'] = 0;
        $emptyPage = ArchivesView::build($list, self::NOW);
        self::assertContains('resumed.example.test', self::names(ArchivesView::adoptTargets($emptyPage, self::row($emptyPage, self::HELD), $usage, null, false, $guids([]))), 'a held archive that holds nothing');
        self::assertNotContains('resumed.example.test', self::names(ArchivesView::adoptTargets($emptyPage, self::row($emptyPage, self::HELD), $usage, null, false, $guids(['resumed.example.test' => $resumed]))), 'its binding is still the held archive\'s');
    }

    public function testATargetWithAnyMailArchivedOrStoredIsNotEmpty(): void
    {
        $page = ArchivesView::build(self::held(), self::NOW);
        $row = self::row($page, self::HELD);
        foreach (['messages', 'archived_bytes', 'stored_bytes'] as $key) {
            $usage = self::usage();
            $at = count($usage['domains']) - 2;
            self::assertSame('empty.example.test', $usage['domains'][$at]['domain']['name']);
            $usage['domains'][$at]['archive'][$key] = 1;
            self::assertNotContains('empty.example.test', self::names(ArchivesView::adoptTargets($page, $row, $usage, null, false)), $key . ' alone');
            unset($usage['domains'][$at]['archive'][$key]);
            self::assertNotContains('empty.example.test', self::names(ArchivesView::adoptTargets($page, $row, $usage, null, false)), $key . ' not given');
        }
    }

    public function testADuplicateBindingOffersKeepThisOne(): void
    {
        $page = ArchivesView::build(self::held(), self::NOW);
        foreach ([self::TWIN, self::TWIN_EMPTY] as $archive) {
            $row = self::row($page, $archive);
            self::assertArrayHasKey('adopt', $row['actions']);
            $targets = ArchivesView::adoptTargets($page, $row, self::usage(), null, true);
            self::assertCount(1, $targets);
            self::assertSame('keep', $targets[0]['kind']);
            self::assertSame('twin.example.test', $targets[0]['domain']);
            self::assertStringStartsWith('Keep this one', $targets[0]['label']);
            self::assertSame(['subscription' => 'twin.example.test', 'flags' => ['--archive', $archive, '--domain', 'twin.example.test', '--confirm', 'twin.example.test']],
                ArchivesView::adoptFlags($row, $targets, ['domain' => 'twin.example.test', 'confirm' => 'twin.example.test']));
        }
        self::assertArrayNotHasKey('restore-into', self::row($page, self::TWIN)['actions'], 'the core opens neither archive of a duplicated binding');
        self::assertArrayNotHasKey('restore-into', self::row($page, self::TWIN_EMPTY)['actions'], 'nothing to restore');
    }

    public function testARestoreIntoAMailboxIsOfferedOnlyForAHeldArchive(): void
    {
        foreach (['off', 'owner-changed', 'retired'] as $reason) {
            $list = self::held();
            $list[0]['held_reason'] = $reason;
            self::assertArrayHasKey('restore-into', self::row(ArchivesView::build($list, self::NOW), self::HELD)['actions'], $reason);
        }
        foreach (['frozen', 'active'] as $state) {
            $list = self::held();
            $list[0] = array_replace($list[0], ['state' => $state, 'held_reason' => null, 'held_since' => null, 'purge_due' => null, 'duplicate_of' => [self::TWIN]]);
            $row = self::row(ArchivesView::build($list, self::NOW), self::HELD);
            self::assertTrue($row['has_content']);
            self::assertArrayNotHasKey('restore-into', $row['actions'], $state . ' with a duplicated binding: the core refuses it');
            self::assertSame([], ArchivesView::restoreTargets($row, self::usage(), true), $state);
            self::assertArrayHasKey('adopt', $row['actions'], $state . ': "keep this one" is still offered');
        }
    }

    public function testAPurgeNeedsARecentDryRun(): void
    {
        $row = self::row(ArchivesView::build(self::held(), self::NOW), self::HELD);
        $input = ['confirm' => 'old.example.test', 'live_name_ok' => '1'];
        $flags = ['--archive', self::HELD, '--confirm', 'old.example.test', '--live-name-ok'];
        self::assertSame($flags, ArchivesView::purgeFlags($row, self::dryRunRecord(['finished' => gmdate(DATE_ATOM, self::NOW - ArchivesView::DRY_RUN_MAX_AGE)]), $input, self::NOW), 'a dry run of exactly an hour ago');
        self::assertSame($flags, ArchivesView::purgeFlags($row, self::dryRunRecord(['finished' => gmdate(DATE_ATOM, self::NOW)]), $input, self::NOW), 'a dry run that has just finished');
        self::assertSame(3600, ArchivesView::DRY_RUN_MAX_AGE);
        self::assertTrue(ArchivesView::dryRunRecent(self::dryRunRecord(), self::NOW));

        foreach ([
            'one second too old' => gmdate(DATE_ATOM, self::NOW - ArchivesView::DRY_RUN_MAX_AGE - 1),
            'weeks old' => gmdate(DATE_ATOM, self::NOW - 21 * 86400),
            'finished later than now' => gmdate(DATE_ATOM, self::NOW + 1),
            'no time' => '',
            'not a time' => 'yesterday',
            'not a string' => self::NOW,
        ] as $name => $finished) {
            self::assertFalse(ArchivesView::dryRunRecent(self::dryRunRecord(['finished' => $finished]), self::NOW), $name);
            try {
                ArchivesView::purgeFlags($row, self::dryRunRecord(['finished' => $finished]), $input, self::NOW);
                self::fail('accepted: ' . $name);
            } catch (InvalidArgumentException $e) {
                self::assertSame('The dry run of this purge finished more than an hour ago, or when is not known: start the dry run again.', $e->getMessage(), $name);
            }
        }
        $unset = self::dryRunRecord();
        unset($unset['finished']);
        self::assertFalse(ArchivesView::dryRunRecent($unset, self::NOW), 'no finished time');
    }

    public function testARestoreIntoAMailboxDefaultsToThePreviousAccount(): void
    {
        $row = self::row(ArchivesView::build(self::held(), self::NOW), self::HELD);
        self::assertArrayHasKey('restore-into', $row['actions']);

        self::assertSame(['new.example.test'], array_column(ArchivesView::restoreTargets($row, self::usage(), false), 'subscription'));
        $all = ArchivesView::restoreTargets($row, self::usage(), true);
        self::assertSame('new.example.test', $all[0]['subscription'], 'the previous account first');
        self::assertContains('other.example.test', array_column($all, 'subscription'));
        self::assertContains('example.test', array_column($all, 'subscription'));
        self::assertSame([], ArchivesView::restoreTargets($row, null, true));

        $status = ['archive' => self::HELD, 'mailboxes' => [['mbx' => 4, 'logins' => ['alice@old.example.test'], 'live' => false]]];
        $bob = ['bob@new.example.test' => ['domain' => 'new.example.test', 'mailbox' => 'bob']];
        $same = ArchivesView::restoreTargets($row, self::usage(), false);
        self::assertSame(['subscription' => 'new.example.test', 'flags' => ['--archive', self::HELD, '--from', '4', '--into', 'bob@new.example.test']],
            ArchivesView::restoreFlags($row, $status, $same, $bob, ['subscription' => 'new.example.test', 'mbx' => '4', 'into' => 'bob@new.example.test']));
        self::assertSame(['subscription' => 'new.example.test', 'flags' => ['--archive', self::HELD, '--from', '4', '--into', 'bob@new.example.test', '--ignore-quota']],
            ArchivesView::restoreFlags($row, $status, $same, $bob, ['subscription' => 'new.example.test', 'mbx' => '4', 'into' => 'bob@new.example.test', 'ignore_quota' => '1']));

        $carol = ['carol@other.example.test' => ['domain' => 'other.example.test', 'mailbox' => 'carol']];
        self::assertSame(['subscription' => 'other.example.test', 'flags' => ['--archive', self::HELD, '--from', '4', '--into', 'carol@other.example.test', '--other-account-ok', '--confirm-account', 'cust0']],
            ArchivesView::restoreFlags($row, $status, $all, $carol, ['subscription' => 'other.example.test', 'mbx' => '4', 'into' => 'carol@other.example.test', 'other_account' => '1', 'confirm_account' => 'cust0']));

        $refused = [
            'another account without the switch' => [$same, $carol, ['subscription' => 'other.example.test', 'mbx' => '4', 'into' => 'carol@other.example.test', 'other_account' => '1', 'confirm_account' => 'cust0'], 'Choose one of the subscriptions'],
            'the switch off' => [$all, $carol, ['subscription' => 'other.example.test', 'mbx' => '4', 'into' => 'carol@other.example.test', 'confirm_account' => 'cust0'], 'different account'],
            'the wrong login' => [$all, $carol, ['subscription' => 'other.example.test', 'mbx' => '4', 'into' => 'carol@other.example.test', 'other_account' => '1', 'confirm_account' => 'Cust0'], 'previous account'],
            'a mailbox of another subscription' => [$same, $bob, ['subscription' => 'new.example.test', 'mbx' => '4', 'into' => 'carol@other.example.test'], 'Choose one of the mailboxes'],
            'a mailbox the archive does not have' => [$same, $bob, ['subscription' => 'new.example.test', 'mbx' => '5', 'into' => 'bob@new.example.test'], 'Choose one of the archived mailboxes'],
        ];
        foreach ($refused as $name => [$targets, $mailboxes, $input, $message]) {
            try {
                ArchivesView::restoreFlags($row, $status, $targets, $mailboxes, $input);
                self::fail('accepted: ' . $name);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage(), $name);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        ArchivesView::restoreFlags($row, ['archive' => self::TWIN] + $status, $same, $bob, ['subscription' => 'new.example.test', 'mbx' => '4', 'into' => 'bob@new.example.test']);
    }

    public function testTheBoundDomainsAreNoTargets(): void
    {
        $list = self::held();
        $list[] = ['archive' => 'a5555555555555555', 'domain' => ['id' => '50', 'name' => 'new.example.test', 'guid' => '55555555-5555-4555-8555-555555555555'],
            'subscription' => ['id' => '50', 'name' => 'new.example.test'], 'account' => ['id' => '4', 'login' => 'cust5', 'type' => 'customer'],
            'state' => 'held', 'held_reason' => 'owner-changed', 'held_since' => '2026-11-01T02:00:00Z', 'purge_due' => '2027-11-01T02:00:00Z',
            'destination_owner' => 'provider', 'stored_bytes' => 1, 'messages' => 1, 'removed_ever' => 0, 'has_content' => true, 'duplicate_of' => []];
        $page = ArchivesView::build($list, self::NOW);
        $targets = ArchivesView::adoptTargets($page, self::row($page, self::HELD), self::usage(), null, false);
        self::assertSame(['empty.example.test'], self::names($targets), 'a live domain whose archive is held because its owner changed has an archive');
    }

    public function testTheJobSummaries(): void
    {
        $purge = ArchivesView::jobSummary('purge-dry-run', self::purgeDryRun());
        self::assertStringContainsString('old.example.test', $purge['lines'][0]);
        self::assertStringContainsString('would not be purged', $purge['lines'][1]);
        self::assertSame(['Held past its hold period', 'yes', ''], $purge['table']['rows'][0]);

        $restore = ArchivesView::jobSummary('restore-into', json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-restore.json'), true));
        self::assertSame(['912 messages (77.5 MiB) were restored into bob@example.test, in the folder INBOX.Restored archive of alice 2026-11-06 4f2a9c1e.'], $restore['lines']);
        $partial = ArchivesView::jobSummary('restore-into', json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-restore-partial.json'), true));
        self::assertSame('3 messages were not restored; the answer below names each one.', $partial['lines'][1]);

        self::assertStringContainsString('adopted', ArchivesView::jobSummary('adopt', [])['lines'][0]);
        self::assertStringContainsString('purged', ArchivesView::jobSummary('purge', [])['lines'][0]);
        self::assertNull(ArchivesView::jobSummary('archive', []), 'not a kind of this page');
    }
}
