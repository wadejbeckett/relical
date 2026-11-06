<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use DateTimeZone;
use Noiz\Relical\ArchiveRead;
use Noiz\Relical\CustomerArchiveView;
use Noiz\Relical\DomainSettings;
use Noiz\Relical\EffectiveSettings;
use Noiz\Relical\RestoreRecord;
use Noiz\Relical\SubscriptionSettings;
use PHPUnit\Framework\TestCase;

final class CustomerArchiveViewTest extends TestCase
{
    /** @return array<mixed> */
    private static function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/' . $name), true);
    }

    /** @return list<array{id: string, name: string, guid: string, archive: ?string, state: string}> */
    private static function domains(): array
    {
        return ArchiveRead::subscriptionDomains(json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/usage.json'), true), '17', 'example.test');
    }

    /**
     * The one place that keeps the server's words from a customer: an
     * administrator reads them, a customer one plain sentence, except for
     * the busy sentences that are written for customers.
     */
    public function testTheServersWordsReachOnlyAnAdministrator(): void
    {
        foreach ([
            'archive-status: repository /var/lib/relical/repos/u000000-sub1 is locked',
            'the archived domains of another subscription were answered',
            'the settings could not be read',
            'exit 1',
            '',
        ] as $message) {
            self::assertSame(CustomerArchiveView::CANNOT_READ, CustomerArchiveView::safeError($message, false), $message);
            self::assertSame($message, CustomerArchiveView::safeError($message, true), $message);
        }
        foreach ([ArchiveRead::BUSY, ArchiveRead::SERVER_BUSY, RestoreRecord::READ_BUSY, RestoreRecord::READ_SERVER_BUSY] as $busy) {
            self::assertSame($busy, CustomerArchiveView::safeError($busy, false));
        }
    }

    public function testTheOverviewShowsEachArchivedDomainAndOnlyOneSentenceForAFrozenOne(): void
    {
        $statuses = ['example.test' => ['data' => self::fixture('archive-status.json'), 'error' => '']];
        $frozen = self::fixture('archive-status.json');
        $frozen['domain']['name'] = 'shop.example.test';
        $frozen['state'] = 'frozen';
        $statuses['shop.example.test'] = ['data' => $frozen, 'error' => ''];

        $o = CustomerArchiveView::overview(self::domains(), $statuses, 365, new DateTimeZone('UTC'));

        self::assertSame('Email archiving keeps a copy of every message in every mailbox of example.test and shop.example.test, including messages you delete later.', $o['intro']);
        [$active, $shop] = $o['domains'];
        self::assertTrue($active['available']);
        self::assertTrue($active['restore']);
        self::assertSame([
            ['Messages', '1532001'],
            ['Archived size', '153.7 GiB'],
            ['Oldest message', '2009-03-01'],
            ['Newest message', '2026-11-06'],
            ['Last archived', '2026-11-06 03:41'],
        ], $active['facts']);
        self::assertSame([['mbx' => '4', 'address' => 'alice@example.test', 'messages' => '40211', 'size' => '3.0 GiB', 'live' => 'yes']], $active['mailboxes']);
        self::assertSame('', $active['grace']);

        self::assertSame(['name' => 'shop.example.test', 'available' => false, 'message' => CustomerArchiveView::NOT_AVAILABLE, 'facts' => [], 'mailboxes' => [], 'grace' => '', 'restore' => false], $shop, 'frozen: one sentence and nothing else');
        $text = json_encode($o);
        foreach (['a3f9c2e17b4d5a608', 'integrity', 'al3f9c2e17b4d5', 'stored', 'confirmed'] as $internal) {
            self::assertStringNotContainsString($internal, (string) $text, 'nothing of how the archive works inside');
        }
    }

    public function testAnUnreadableStatusSaysSoPlainly(): void
    {
        $domains = self::domains();
        $domains[1]['state'] = 'active';
        $o = CustomerArchiveView::overview($domains, [
            'example.test' => ['data' => null, 'error' => 'archive-read: sftp: connection refused'],
            'shop.example.test' => ['data' => null, 'error' => ArchiveRead::BUSY],
        ], 365);

        self::assertSame(CustomerArchiveView::CANNOT_READ, $o['domains'][0]['message']);
        self::assertSame(ArchiveRead::BUSY, $o['domains'][1]['message']);
        self::assertFalse($o['domains'][0]['restore']);
        self::assertSame('', CustomerArchiveView::overview([], [], 365)['intro']);
    }

    public function testTheGraceNoticeSaysWhenAndHowMuch(): void
    {
        $status = self::fixture('archive-status-grace.json');

        self::assertSame(
            'On 7 November 2026 after 15:05, 9046 messages older than 180 days will be removed from your mailboxes. They stay in your archive.',
            CustomerArchiveView::grace($status['grace'], 180, new DateTimeZone('Europe/Berlin'))
        );
        self::assertSame('', CustomerArchiveView::grace(null, 180, new DateTimeZone('UTC')));
        $o = CustomerArchiveView::overview(
            [['id' => '30', 'name' => 'mailonly.example.test', 'guid' => '3c4d5e6f-7a8b-4c9d-8e0f-1a2b3c4d5e6f', 'archive' => 'a7b8c9d0e1f203145', 'state' => 'active']],
            ['mailonly.example.test' => ['data' => $status, 'error' => '']],
            180,
            new DateTimeZone('UTC')
        );
        self::assertStringStartsWith('On 7 November 2026 after 14:05, 9046 messages', $o['domains'][0]['grace']);
    }

    // ----- settings -----

    private static function effective(array $may = ['interval', 'mode', 'copies', 'domain_off']): EffectiveSettings
    {
        return new EffectiveSettings(['mode' => 'copy', 'age_days' => 365, 'interval_hours' => 24, 'keep_flagged' => true], self::limits($may));
    }

    /** @return array{client_may: list<string>, client_intervals: list<int>, client_min_age_days: int, backup_last_max: int} */
    private static function limits(array $may = ['interval', 'mode', 'copies', 'domain_off']): array
    {
        return ['client_may' => $may, 'client_intervals' => [6, 24, 12], 'client_min_age_days' => 90, 'backup_last_max' => 60];
    }

    public function testTheSettingsOfferOnlyWhatTheClientMayChoose(): void
    {
        $doc = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/subscription-settings.json'), true);
        $doc = SubscriptionSettings::decode((string) json_encode($doc), '17');
        $v = CustomerArchiveView::settings($doc, self::effective(), self::limits(), true, 365, []);

        self::assertTrue($v['interval']['allowed']);
        self::assertSame(['24' => 'Every 24 hours', '12' => 'Every 12 hours', '6' => 'Every 6 hours'], $v['interval']['options']);
        self::assertSame('12', $v['interval']['value'], 'the client\'s 12 hours is in force');
        self::assertFalse($v['mode']['allowed'], 'mode is locked for example.test');
        self::assertTrue($v['mode']['age_allowed'], 'the age is not locked');
        self::assertSame('copy', $v['mode']['value']);
        self::assertSame('Keep a copy and leave the mail in the mailboxes', $v['mode']['text']);
        self::assertSame(['Your choice of whether mail is removed from the mailboxes is not in force: whether mail is removed from the mailboxes is locked by your provider for this subscription.'], $v['notes']);
        self::assertTrue($v['copies']['allowed']);
        self::assertSame('40', $v['copies']['value']);
        self::assertSame('Flagged messages are never removed from the mailboxes.', $v['flagged']);
        self::assertSame('When archiving of a domain is switched off, its archive is kept for 365 days. After that it can be deleted.', $v['hold']);

        $noWeb = CustomerArchiveView::settings($doc, self::effective(), self::limits(), false, 365, []);
        self::assertFalse($noWeb['copies']['shown']);
        self::assertFalse($noWeb['copies']['allowed'], 'backup copies only with website backups');

        $nothing = CustomerArchiveView::settings(SubscriptionSettings::blank('17'), self::effective([]), self::limits([]), true, 365, []);
        self::assertFalse($nothing['interval']['allowed']);
        self::assertFalse($nothing['mode']['allowed']);
        self::assertFalse($nothing['mode']['age_allowed']);
        self::assertFalse($nothing['copies']['allowed']);
        self::assertFalse($nothing['domains_allowed']);
        self::assertSame('Every 24 hours', $nothing['interval']['text']);
        self::assertSame('Your provider\'s choice', $nothing['copies']['text']);
    }

    /** @return array<string, mixed> */
    private static function facts(): array
    {
        return [
            'id' => '17', 'name' => 'example.test', 'account' => ['id' => '5', 'login' => 'cust1'], 'webspace_suspended' => false, 'plan_item' => true,
            'domains' => [
                ['id' => '17', 'guid' => '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f', 'name' => 'example.test', 'main' => true, 'mail' => true, 'suspended' => false],
                ['id' => '23', 'guid' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d', 'name' => 'shop.example.test', 'main' => false, 'mail' => true, 'suspended' => false],
                ['id' => '24', 'guid' => '1b2c3d4e-5f6a-4b7c-8d9e-0f1a2b3c4d5e', 'name' => 'blog.example.test', 'main' => false, 'mail' => true, 'suspended' => false],
                ['id' => '25', 'guid' => '2c3d4e5f-6a7b-4c8d-9e0f-1a2b3c4d5e6f', 'name' => 'admin-on.example.test', 'main' => false, 'mail' => true, 'suspended' => false],
                ['id' => '26', 'guid' => '3d4e5f6a-7b8c-4d9e-8f0a-1b2c3d4e5f6a', 'name' => 'nomail.example.test', 'main' => false, 'mail' => false, 'suspended' => false],
                ['id' => '27', 'guid' => '4e5f6a7b-8c9d-4e0f-8a1b-2c3d4e5f6a7b', 'name' => 'moved.example.test', 'main' => false, 'mail' => true, 'suspended' => false],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function record(string $guid, array $sections, string $account = '5'): array
    {
        $r = array_replace_recursive(DomainSettings::blank($guid), $sections);
        $r['rev'] = 2;
        $r['account_id'] = $account;

        return $r;
    }

    public function testTheClientSwitchesOffOnlyWhatTheirSwitchDecides(): void
    {
        $f = self::facts();
        $records = [
            $f['domains'][0]['guid'] => ['record' => DomainSettings::blank($f['domains'][0]['guid']), 'error' => ''],                     // the plan's main domain
            $f['domains'][1]['guid'] => ['record' => self::record($f['domains'][1]['guid'], ['client' => ['off' => true]]), 'error' => ''], // switched off by the client
            $f['domains'][2]['guid'] => ['record' => DomainSettings::blank($f['domains'][2]['guid']), 'error' => ''],                     // not archived
            $f['domains'][3]['guid'] => ['record' => self::record($f['domains'][3]['guid'], ['admin' => ['archive' => 'on']]), 'error' => ''],
            $f['domains'][5]['guid'] => ['record' => self::record($f['domains'][5]['guid'], ['api' => ['archive' => 'on']], '9'), 'error' => ''], // set under another account
        ];
        $rows = CustomerArchiveView::domainRows($f, $records, SubscriptionSettings::blank('17'), self::effective());

        self::assertSame([
            ['guid' => $f['domains'][0]['guid'], 'name' => 'example.test', 'rev' => 0, 'off' => false, 'editable' => true, 'text' => 'Archived'],
            ['guid' => $f['domains'][1]['guid'], 'name' => 'shop.example.test', 'rev' => 2, 'off' => true, 'editable' => true, 'text' => 'Archiving is switched off'],
            ['guid' => $f['domains'][3]['guid'], 'name' => 'admin-on.example.test', 'rev' => 2, 'off' => false, 'editable' => false, 'text' => 'Archived. Set by your provider.'],
        ], $rows, 'the client never switches a further domain on; another account\'s switches stay the provider\'s');

        self::assertSame([], CustomerArchiveView::domainRows($f, $records, SubscriptionSettings::blank('17'), self::effective(['interval'])), 'not without domain_off');
        $locked = SubscriptionSettings::blank('17');
        $locked['admin']['locks'] = ['domain_off'];
        self::assertSame([], CustomerArchiveView::domainRows($f, $records, $locked, self::effective()), 'not while locked');
    }

    public function testTheRemovalDryRunAsTheClientReadsIt(): void
    {
        $summary = CustomerArchiveView::removalSummary(self::fixture('archive-dry-run.json'), new DateTimeZone('UTC'));

        self::assertSame(['Mail received before 6 November 2024 would be removed from the mailboxes now: 30211 messages (2.7 GiB). It stays in your archive. Nothing was removed.'], $summary['lines']);
        self::assertSame([['alice@example.test', '30211', '2.7 GiB', '77']], $summary['rows']);
        self::assertSame(['lines' => [], 'rows' => []], CustomerArchiveView::removalSummary(null));
    }
}
