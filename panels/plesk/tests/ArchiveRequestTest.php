<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use DateTimeZone;
use InvalidArgumentException;
use Noiz\Relical\ArchiveRequest;
use Noiz\Relical\Command;
use Noiz\Relical\DomainSettings;
use Noiz\Relical\EffectiveSettings;
use Noiz\Relical\SubscriptionSettings;
use PHPUnit\Framework\TestCase;

final class ArchiveRequestTest extends TestCase
{
    private const ID = '20261106091200-4f2a9c1e0b3d5a7c9e1f2a4b';
    private const SENT = 'd588773410aced6ade0d0000d23dd890';
    private const RUN = 'r20261106T030500Z-3fa8c2';

    /** @return array<mixed> */
    private static function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/' . $name), true);
    }

    /** @return list<array{id: string, name: string, guid: string, archive: ?string, state: string}> */
    private static function domains(string $state = 'active'): array
    {
        return [
            ['id' => '17', 'name' => 'example.test', 'guid' => '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f', 'archive' => 'a3f9c2e17b4d5a608', 'state' => $state],
            ['id' => '23', 'name' => 'shop.example.test', 'guid' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d', 'archive' => 'a5d07c3e9b1f24861', 'state' => 'frozen'],
        ];
    }

    /** @return array<string, array{domain: string, mailbox: string}> */
    private static function mailboxes(): array
    {
        return [
            'alice@example.test' => ['domain' => 'example.test', 'mailbox' => 'alice'],
            'bob@example.test' => ['domain' => 'example.test', 'mailbox' => 'bob'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return list<string>
     */
    private static function restore(array $input, bool $admin = false, ?array $status = null, ?array $domains = null): array
    {
        return ArchiveRequest::restore(
            'example.test',
            $input + ['domain' => 'example.test', 'mbx' => '4', 'into' => 'bob@example.test', 'what' => 'all'],
            $domains ?? self::domains(),
            $status ?? self::fixture('archive-status.json'),
            self::fixture('archive-points.json'),
            self::mailboxes(),
            $admin,
            self::ID,
            new DateTimeZone('UTC')
        );
    }

    public function testTheFormBecomesIdentifiersOnly(): void
    {
        self::assertSame(
            ['archive-restore', '--subscription', 'example.test', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--folder-guid', self::SENT, '--request', self::ID],
            self::restore(['what' => 'folder', 'folder' => self::SENT])
        );
        self::assertSame(
            ['archive-restore', '--subscription', 'example.test', '--domain', 'example.test', '--from', '4', '--into', 'alice@example.test', '--as-at', self::RUN, '--since', '1790812800', '--before', '1793404800', '--request', self::ID],
            self::restore(['what' => 'run', 'run' => self::RUN, 'into' => 'alice@example.test', 'since' => '2026-10-01', 'before' => '2026-10-31'])
        );
        self::assertSame(
            ['archive-restore', '--subscription', 'example.test', '--domain', 'example.test', '--from', '4', '--into', 'bob@example.test', '--request', self::ID],
            self::restore(['folder' => self::SENT, 'run' => self::RUN]),
            'the folder and run of another choice are not sent'
        );
    }

    public function testOnlyAnAdministratorCanIgnoreTheQuota(): void
    {
        self::assertNotContains('--ignore-quota', self::restore(['ignore_quota' => '1']));
        self::assertSame('--ignore-quota', self::restore(['ignore_quota' => '1'], true)[11] ?? null);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refusedForms(): iterable
    {
        yield 'a domain that is not archived' => [['domain' => 'other.example.test'], 'Choose one of the archived domains in the list.'];
        yield 'a frozen archive' => [['domain' => 'shop.example.test'], 'The email archive of shop.example.test is not available at the moment.'];
        yield 'a mailbox the archive does not have' => [['mbx' => '5'], 'Choose one of the archived mailboxes in the list.'];
        yield 'a mailbox by its login' => [['mbx' => 'alice'], 'Choose one of the archived mailboxes in the list.'];
        yield 'a folder by its name' => [['what' => 'folder', 'folder' => 'INBOX.Sent'], 'Choose one of the archived folders in the list.'];
        yield 'a folder GUID the mailbox does not have' => [['what' => 'folder', 'folder' => str_repeat('0', 32)], 'Choose one of the archived folders in the list.'];
        yield 'a run the mailbox does not have' => [['what' => 'run', 'run' => 'r20261105T030500Z-000000'], 'Choose one of the dates in the list.'];
        yield 'an unknown choice' => [['what' => 'everything'], 'Choose what to restore.'];
        yield 'a target outside the subscription' => [['into' => 'carol@other.example.test'], 'Choose one of the mailboxes of this subscription to restore into.'];
        yield 'a date that is not a date' => [['since' => '2026-02-30'], 'Write the date received from as YYYY-MM-DD, for example 2026-01-31.'];
        yield 'a date in another form' => [['before' => '31.10.2026'], 'Write the date received before as YYYY-MM-DD, for example 2026-01-31.'];
        yield 'dates the wrong way round' => [['since' => '2026-10-31', 'before' => '2026-10-01'], 'The first date must be before the second.'];
    }

    /**
     * @dataProvider refusedForms
     * @param array<string, mixed> $input
     */
    public function testRefusedForms(array $input, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        self::restore($input);
    }

    public function testTheStatusMustBeTheChosenDomainsAndActive(): void
    {
        $status = self::fixture('archive-status.json');
        foreach ([
            ['state' => 'frozen'],
            ['domain' => ['id' => '23', 'name' => 'shop.example.test', 'guid' => 'x']],
            ['subscription' => ['id' => '30', 'name' => 'mailonly.example.test']],
        ] as $change) {
            try {
                self::restore([], false, array_replace($status, $change));
                self::fail('accepted ' . json_encode($change));
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testTheChoicesComeFromTheCore(): void
    {
        $status = self::fixture('archive-status-grace.json');
        $status['mailboxes'][4]['live'] = false;
        self::assertSame([
            '3' => 'carol@mailonly.example.test',
            '4' => 'dave@mailonly.example.test',
            '5' => 'erin@mailonly.example.test (no longer in the panel)',
            '1' => 'info@mailonly.example.test',
            '2' => 'sales@mailonly.example.test',
        ], ArchiveRequest::mailboxOptions($status), 'by address');
        self::assertSame([
            'c1a2b3c4d5e6f708192a3b4c5d6e7f80' => 'INBOX (35210 messages)',
            self::SENT => 'Sent (912 messages)',
            'e3b1c5d7f9a20416b8d0e2f4a6c8e0b2' => 'Work (1497 messages)',
        ], ArchiveRequest::folderOptions(self::fixture('archive-points.json')));
        self::assertSame([self::RUN => '2026-11-06 04:41'], ArchiveRequest::runOptions(self::fixture('archive-points.json'), new DateTimeZone('Europe/Berlin')));

        $points = ['folders' => [['guid' => '../x', 'names' => ['a']], ['guid' => str_repeat('a', 32), 'names' => ['INBOX.Projekte.Übersicht', 'INBOX.Old']]],
            'runs' => [['run' => 'r20261105T030500Z-aaaaaa', 'time' => '2026-11-05T03:41:00Z'], ['run' => 'x', 'time' => '2026-11-06T03:00:00Z'], ['run' => self::RUN, 'time' => '2026-11-06T03:41:12Z']]];
        self::assertSame([str_repeat('a', 32) => 'Projekte.Übersicht / Old'], ArchiveRequest::folderOptions($points));
        self::assertSame([self::RUN, 'r20261105T030500Z-aaaaaa'], array_keys(ArchiveRequest::runOptions($points)), 'newest first');
    }

    public function testTheTargetOfferedFirstIsTheSourceMailbox(): void
    {
        $status = self::fixture('archive-status.json');
        self::assertSame('alice@example.test', ArchiveRequest::defaultInto($status, '4', self::mailboxes()));
        self::assertSame('alice@example.test', ArchiveRequest::defaultInto($status, '9', self::mailboxes()), 'else the first');
        self::assertSame('bob@example.test', ArchiveRequest::defaultInto($status, '4', ['bob@example.test' => ['domain' => 'example.test', 'mailbox' => 'bob']]), 'a deleted source');
    }

    public function testRootChecksBothDomainsAgainstThePanel(): void
    {
        $run = Command::archiveRestoreRun(self::restore([]), false);
        $panel = ['example.test' => 'example.test', 'shop.example.test' => 'example.test', 'other.example.test' => 'other.example.test'];
        $subscriptionOf = static fn (string $name): ?string => $panel[$name] ?? null;

        ArchiveRequest::rootCheck($run, $subscriptionOf);
        foreach ([
            ['domain' => 'other.example.test'],
            ['into' => 'carol@other.example.test'],
            ['into' => 'carol@gone.example.test'],
        ] as $change) {
            try {
                ArchiveRequest::rootCheck(array_replace($run, $change), $subscriptionOf);
                self::fail('accepted ' . json_encode($change));
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('is not a domain of subscription example.test', $e->getMessage());
            }
        }
    }

    /**
     * Frozen means frozen (plan 5.9 item 8): restore-run.php refuses an
     * archive restore as root, for customers and administrators and for
     * --check too, while the extension's own resolution says the
     * subscription is frozen (SettingsStore::frozen()), even before the
     * next archive run brings the core's recorded state up to date.
     */
    public function testRootRefusesARestoreWhileTheSubscriptionIsFrozen(): void
    {
        $run = Command::archiveRestoreRun(self::restore([]), false);
        $ids = ['example.test' => '17'];
        $idOf = static fn (string $name): ?string => $ids[$name] ?? null;
        $asked = [];
        $frozen = static function (string $id) use (&$asked): bool {
            $asked[] = $id;

            return $id === '17';
        };
        $open = static fn (string $id): bool => false;

        ArchiveRequest::frozenCheck($run, $idOf, $open);
        try {
            ArchiveRequest::frozenCheck($run, $idOf, $frozen);
            self::fail('a frozen subscription was restored from');
        } catch (InvalidArgumentException $e) {
            self::assertSame(ArchiveRequest::FROZEN, $e->getMessage());
        }
        self::assertSame(['17'], $asked, 'asked by the subscription\'s id');

        $admin = Command::archiveRestoreRun(self::restore([]), true);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(ArchiveRequest::FROZEN);
        ArchiveRequest::frozenCheck($admin, $idOf, $frozen);
    }

    public function testRootRefusesARestoreForASubscriptionPleskDoesNotKnow(): void
    {
        $run = Command::archiveRestoreRun(self::restore([]), false);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('example.test is not a subscription in Plesk now');
        ArchiveRequest::frozenCheck($run, static fn (string $name): ?string => null, static fn (string $id): bool => false);
    }

    /**
     * The restore form is built only for an archive the core itself lists
     * as active now: the usage document can lag behind a freeze.
     */
    public function testTheRestoreFormNeedsTheCoresOwnActiveState(): void
    {
        $status = self::fixture('archive-status.json');
        $reads = [];
        $read = static function (string $name) use (&$reads, &$status): array {
            $reads[] = $name;

            return $status;
        };

        self::assertSame($status, ArchiveRequest::restoreStatus(self::domains(), 'example.test', '4', $read));
        self::assertSame(['example.test'], $reads);

        $status['state'] = 'frozen';
        try {
            ArchiveRequest::restoreStatus(self::domains(), 'example.test', '4', $read);
            self::fail('a form for an archive the core lists frozen');
        } catch (InvalidArgumentException $e) {
            self::assertSame('The email archive of example.test is not available at the moment.', $e->getMessage());
        }
        unset($status['state']);
        try {
            ArchiveRequest::restoreStatus(self::domains(), 'example.test', '4', $read);
            self::fail('a form for an archive without a state');
        } catch (InvalidArgumentException $e) {
            self::assertSame('The email archive of example.test is not available at the moment.', $e->getMessage());
        }

        $status = self::fixture('archive-status.json');
        $reads = [];
        foreach ([['shop.example.test', '4'], ['other.example.test', '4']] as [$domain, $mbx]) {
            try {
                ArchiveRequest::restoreStatus(self::domains(), $domain, $mbx, $read);
                self::fail('accepted ' . $domain);
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        self::assertSame([], $reads, 'nothing is read for a domain the usage document does not list active');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Choose one of the archived mailboxes in the list.');
        ArchiveRequest::restoreStatus(self::domains(), 'example.test', '99', $read);
    }

    // ----- the client's settings -----

    /** @return array{client_may: list<string>, client_intervals: list<int>, client_min_age_days: int, backup_last_max: int} */
    private static function limits(array $may = ['interval', 'mode', 'copies', 'domain_off']): array
    {
        return ['client_may' => $may, 'client_intervals' => [24, 12, 6], 'client_min_age_days' => 90, 'backup_last_max' => 60];
    }

    private static function effective(array $may = ['interval', 'mode', 'copies', 'domain_off']): EffectiveSettings
    {
        return new EffectiveSettings(['mode' => 'copy', 'age_days' => 365, 'interval_hours' => 24, 'keep_flagged' => true], self::limits($may));
    }

    /** @return array<string, mixed> */
    private static function doc(array $locks = [], array $client = []): array
    {
        $doc = SubscriptionSettings::blank('17');
        $doc['rev'] = 3;
        $doc['admin']['locks'] = $locks;
        $doc['client'] = array_replace($doc['client'], $client);

        return $doc;
    }

    public function testTheClientsChoicesBecomeTheClientSection(): void
    {
        $out = ArchiveRequest::clientSettings(self::doc(), ['interval_hours' => '12', 'mode' => 'copy-delete', 'age_days' => '730', 'single_copy_ack' => '1', 'backup_last' => '40'], self::effective(), self::limits(), true);

        self::assertSame([], $out['errors']);
        self::assertSame(['rev' => 3, 'client' => ['mode' => 'copy-delete', 'age_days' => 730, 'interval_hours' => 12, 'backup_last' => 40, 'single_copy_ack' => true]], $out['payload']);
        self::assertSame($out['payload'], SubscriptionSettings::clientPayload((string) json_encode($out['payload'])), 'as the root script reads it');
    }

    public function testWhatIsInForceStaysNotChosen(): void
    {
        $out = ArchiveRequest::clientSettings(self::doc(), ['interval_hours' => '24', 'mode' => 'copy', 'backup_last' => ''], self::effective(), self::limits(), true);

        self::assertSame(['mode' => null, 'age_days' => null, 'interval_hours' => null, 'backup_last' => null, 'single_copy_ack' => false], $out['payload']['client']);
    }

    public function testCopyAndDeleteNeedsTheTickAndAnAgeWithinTheLimits(): void
    {
        $out = ArchiveRequest::clientSettings(self::doc(), ['interval_hours' => '24', 'mode' => 'copy-delete', 'age_days' => '30'], self::effective(), self::limits(), false);

        self::assertNull($out['payload']);
        self::assertSame(['single_copy_ack', 'age_days'], array_keys($out['errors']));
        self::assertSame('Mail can be removed when it is 90 to 3650 days old.', $out['errors']['age_days']);
        self::assertArrayHasKey('age_days', ArchiveRequest::clientSettings(self::doc(), ['interval_hours' => '24', 'mode' => 'copy-delete', 'age_days' => '3651', 'single_copy_ack' => '1'], self::effective(), self::limits(), false)['errors']);
    }

    public function testAChoiceTheClientMayNotMakeKeepsItsStoredValue(): void
    {
        $doc = self::doc(['mode', 'interval'], ['mode' => 'copy-delete', 'interval_hours' => 6, 'single_copy_ack' => ['at' => '2026-11-05T09:12:00Z', 'by' => 'cust1']]);
        $out = ArchiveRequest::clientSettings($doc, ['interval_hours' => '24', 'mode' => 'copy', 'age_days' => '100', 'backup_last' => '5'], self::effective(), self::limits(), false);

        self::assertSame([], $out['errors']);
        self::assertSame(['mode' => 'copy-delete', 'age_days' => null, 'interval_hours' => 6, 'backup_last' => null, 'single_copy_ack' => true], $out['payload']['client'], 'locked mode and interval, and no copies without website backups');

        $ageOnly = ArchiveRequest::clientSettings(self::doc(['mode']), ['interval_hours' => '24', 'age_days' => '200'], self::effective(), self::limits(), false);
        self::assertSame([], $ageOnly['errors']);
        self::assertNull($ageOnly['payload']['client']['age_days'], 'the age counts only with copy and delete in force');
    }

    public function testBadValuesAreFieldErrors(): void
    {
        $out = ArchiveRequest::clientSettings(self::doc(), ['interval_hours' => '8', 'mode' => 'move', 'backup_last' => '61'], self::effective(), self::limits(), true);

        self::assertSame(['interval_hours', 'mode', 'backup_last'], array_keys($out['errors']));
    }

    public function testOnlyChangedEditableDomainsAreWritten(): void
    {
        $rows = [
            ['guid' => '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f', 'name' => 'example.test', 'rev' => 0, 'off' => false, 'editable' => true, 'text' => ''],
            ['guid' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d', 'name' => 'shop.example.test', 'rev' => 3, 'off' => true, 'editable' => true, 'text' => ''],
            ['guid' => '3c4d5e6f-7a8b-4c9d-8e0f-1a2b3c4d5e6f', 'name' => 'mail.example.test', 'rev' => 1, 'off' => false, 'editable' => false, 'text' => ''],
        ];
        $changes = ArchiveRequest::domainChanges($rows, ['off_0' => '1', 'off_1' => '1', 'off_2' => '1']);

        self::assertSame([['guid' => '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f', 'name' => 'example.test', 'off' => true, 'payload' => '{"rev":0,"client":{"off":true}}']], $changes);
        self::assertSame(['rev' => 0, 'client' => ['off' => true]], DomainSettings::clientPayload($changes[0]['payload']));
        self::assertSame('{"rev":3,"client":{"off":false}}', ArchiveRequest::domainChanges($rows, [])[0]['payload'] ?? null, 'unticked switches archiving on again');
    }
}
