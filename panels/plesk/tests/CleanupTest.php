<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use DateTimeZone;
use InvalidArgumentException;
use Noiz\Relical\AdminSubscriptionView;
use Noiz\Relical\Cleanup;
use Noiz\Relical\DomainSettings;
use Noiz\Relical\EffectiveSettings;
use Noiz\Relical\Report;
use Noiz\Relical\Settings;
use Noiz\Relical\SubscriptionSettings;
use PHPUnit\Framework\TestCase;

/**
 * The administrator's clean-up by date (design 5.4, 8.2): a dry run
 * before a date or older than N days, optionally of one mailbox, then the
 * run of that dry run's plan once the domain name is typed.
 */
final class CleanupTest extends TestCase
{
    private const NOW = 1793956320; // 2026-11-06T09:12:00Z
    private const GUID = '6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f';
    private const ARCHIVE = 'a3f9c2e17b4d5a608';
    private const PLAN = 'p7c2e91a0b3d4f5e6';

    /** @return array<string, mixed> */
    private static function status(array $over = []): array
    {
        return array_replace(json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-status.json'), true), $over);
    }

    /** @return array<string, mixed> the subscription page's row of example.test */
    private static function row(array $status): array
    {
        $settings = new Settings(static fn (string $key, ?string $default): ?string => $default);
        $facts = [
            'id' => '17', 'name' => 'example.test', 'account' => ['id' => '5', 'login' => 'cust1'], 'webspace_suspended' => false, 'plan_item' => true,
            'domains' => [['id' => '17', 'guid' => self::GUID, 'name' => 'example.test', 'main' => true, 'mail' => true, 'suspended' => false]],
            'notes' => [],
        ];
        $page = AdminSubscriptionView::build($facts, SubscriptionSettings::blank('17'), [self::GUID => ['record' => DomainSettings::blank(self::GUID), 'error' => '']],
            EffectiveSettings::fromSettings($settings), $settings->clientLimits(), ['example.test' => ['data' => $status, 'error' => '']], Report::fromCli(1, '', ''));

        return $page['domains'][0];
    }

    private static function utc(): DateTimeZone
    {
        return new DateTimeZone('UTC');
    }

    public function testACleanUpIsOfferedForAnActiveArchive(): void
    {
        self::assertTrue(Cleanup::offered(self::row(self::status())));
        self::assertFalse(Cleanup::offered(self::row(self::status(['state' => 'frozen']))), 'a frozen archive removes nothing');
        self::assertFalse(Cleanup::offered(self::row(self::status(['state' => 'held']))));
    }

    public function testTheDryRunTakesADateOrAnAge(): void
    {
        $row = self::row(self::status());
        $status = self::status();

        self::assertSame(['--domain', 'example.test', '--before', '1730851200'], Cleanup::dryRunFlags($row, $status, ['when' => 'date', 'date' => '2024-11-06'], self::NOW, self::utc()));
        self::assertSame(['--domain', 'example.test', '--before', (string) (self::NOW - 365 * 86400)], Cleanup::dryRunFlags($row, $status, ['when' => 'days', 'days' => '365'], self::NOW, self::utc()));
        self::assertSame(['--domain', 'example.test', '--mailbox', 'alice', '--before', '1730851200'], Cleanup::dryRunFlags($row, $status, ['when' => 'date', 'date' => '2024-11-06', 'mailbox' => 'alice'], self::NOW, self::utc()));
        self::assertSame(['--domain', 'example.test', '--before', (string) (self::NOW - 86400)], Cleanup::dryRunFlags($row, $status, ['when' => 'days', 'days' => '1'], self::NOW, self::utc()), 'one day is the least');
        self::assertSame(['alice' => 'alice@example.test'], Cleanup::mailboxOptions($status, 'example.test'));

        $refused = [
            'today' => [['when' => 'date', 'date' => '2026-11-06'], 'at least one day in the past'],
            'yesterday after midnight' => [['when' => 'date', 'date' => '2026-11-06'], 'at least one day'],
            'a future date' => [['when' => 'date', 'date' => '2027-01-01'], 'at least one day in the past'],
            'no date' => [['when' => 'date', 'date' => ''], 'YYYY-MM-DD'],
            'a date that is not one' => [['when' => 'date', 'date' => '2024-02-30'], 'YYYY-MM-DD'],
            'no days' => [['when' => 'days', 'days' => ''], 'number of days'],
            'zero days' => [['when' => 'days', 'days' => '0'], 'number of days'],
            'days with a sign' => [['when' => 'days', 'days' => '-5'], 'number of days'],
            'too many days' => [['when' => 'days', 'days' => '36501'], 'number of days'],
            'nothing chosen' => [['date' => '2024-11-06'], 'Choose'],
            'a mailbox the archive does not have' => [['when' => 'days', 'days' => '30', 'mailbox' => 'bob'], 'Choose one of the mailboxes'],
            'a mailbox as a login' => [['when' => 'days', 'days' => '30', 'mailbox' => 'alice@example.test'], 'Choose one of the mailboxes'],
        ];
        foreach ($refused as $name => [$input, $message]) {
            try {
                Cleanup::dryRunFlags($row, $status, $input, self::NOW, self::utc());
                self::fail('accepted: ' . $name);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage(), $name);
            }
        }

        $this->expectException(InvalidArgumentException::class);
        Cleanup::dryRunFlags(self::row(self::status(['state' => 'frozen'])), $status, ['when' => 'days', 'days' => '30'], self::NOW, self::utc());
    }

    public function testTheDryRunMustAnswerForThisArchive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Cleanup::dryRunFlags(self::row(self::status()), self::status(['archive' => 'a0000000000000001']), ['when' => 'days', 'days' => '30'], self::NOW, self::utc());
    }

    /** @return array<string, mixed> */
    private static function dryRun(array $over = [], array $result = []): array
    {
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-cleanup-dry-run.json'), true);

        return array_replace([
            'id' => 'j20261106T090000Z-000001', 'kind' => 'cleanup-dry-run', 'subscription' => 'example.test', 'domain' => 'example.test',
            'args' => ['archive-cleanup', '--domain', 'example.test', '--before', '1730851200', '--dry-run'], 'state' => 'done',
            'result' => array_replace($fixture, $result),
        ], $over);
    }

    public function testTheRunNeedsItsOwnDryRunAndTheTypedDomain(): void
    {
        $row = self::row(self::status());
        // The fixture's plan expires on 2026-11-07T11:00:00Z.
        self::assertSame(['--domain', 'example.test', '--plan', self::PLAN, '--confirm', 'example.test'], Cleanup::runFlags($row, self::dryRun(), 'example.test', self::NOW));
        self::assertSame(['--domain', 'example.test', '--mailbox', 'alice', '--plan', self::PLAN, '--confirm', 'example.test'],
            Cleanup::runFlags($row, self::dryRun(['args' => ['archive-cleanup', '--domain', 'example.test', '--mailbox', 'alice', '--before', '1730851200', '--dry-run']]), 'example.test', self::NOW), 'the mailbox of the dry run');

        $refused = [
            'not typed' => [self::dryRun(), '', 'Type the domain name'],
            'typed wrong' => [self::dryRun(), 'example.tes', 'Type the domain name'],
            'typed with a blank' => [self::dryRun(), 'example.test ', 'Type the domain name'],
            'no dry run' => [null, 'example.test', 'dry run'],
            'a dry run still running' => [self::dryRun(['state' => 'running']), 'example.test', 'dry run'],
            'a removal dry run' => [self::dryRun(['kind' => 'removal-dry-run']), 'example.test', 'dry run'],
            'a dry run of another domain' => [self::dryRun(['domain' => 'shop.example.test']), 'example.test', 'dry run'],
            'a dry run of another subscription' => [self::dryRun(['subscription' => 'other.example.test']), 'example.test', 'dry run'],
            'a plan of another domain' => [self::dryRun([], ['domain' => 'shop.example.test']), 'example.test', 'dry run'],
            'no plan' => [self::dryRun([], ['plan' => '../p']), 'example.test', 'dry run'],
            'an expired plan' => [self::dryRun([], ['expires' => '2026-11-06T09:00:00Z']), 'example.test', 'expired'],
            'a plan without its expiry' => [self::dryRun([], ['expires' => 'tomorrow']), 'example.test', 'expired'],
        ];
        foreach ($refused as $name => [$dryRun, $typed, $message]) {
            try {
                Cleanup::runFlags($row, $dryRun, $typed, self::NOW);
                self::fail('accepted: ' . $name);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage(), $name);
            }
        }
    }

    public function testTheSummaries(): void
    {
        $dry = Cleanup::summary('cleanup-dry-run', self::dryRun()['result']);
        self::assertStringContainsString('30211 messages (2.7 GiB)', $dry['lines'][0]);
        self::assertStringContainsString('2026-11-07T11:00:00Z', $dry['lines'][1]);
        self::assertSame([['alice@example.test', '30211', '2.7 GiB', '12', '880.0 KiB', '77', '1', '0']], $dry['table']['rows']);
        self::assertCount(2, $dry['lines'], 'a dry run without warnings has no line about them');

        $run = Cleanup::summary('cleanup', json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-cleanup.json'), true));
        self::assertContains('Clean-up: 30223 of 30223 planned messages (2.7 GiB) removed from the mailboxes.', $run['lines']);
        self::assertSame([], array_values(array_filter($run['lines'], static fn (string $l): bool => str_starts_with($l, 'alice@'))), 'a mailbox with nothing left has no line');
        self::assertNull(Cleanup::summary('archive', []));
    }

    public function testTheSummariesSayWhatWasLeftOut(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-cleanup-dry-run.json'), true);
        $mailboxes = $fixture['mailboxes'];
        $mailboxes[0]['skipped_folders'] = 1;
        $warnings = [
            'mailbox alice@example.test, folder "Copy": Dovecot lists folder GUID 0123456789abcdef0123456789abcdef 2 times; skipped, nothing of it was planned',
            'mailbox bob@example.test: its INBOX has GUID 0123456789abcdef0123456789abcdef, as another mailbox\'s (a Maildir copied with Dovecot\'s files); skipped, nothing of it was planned',
        ];
        $dry = Cleanup::summary('cleanup-dry-run', self::dryRun([], ['mailboxes' => $mailboxes, 'warnings' => $warnings])['result']);
        self::assertSame('Skipped folders', end($dry['table']['head']));
        self::assertSame('1', end($dry['table']['rows'][0]));
        foreach ($warnings as $w) {
            self::assertContains('Not in the plan, so not cleaned up: ' . $w . '.', $dry['lines']);
        }

        $result = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/cli/archive-cleanup.json'), true);
        $result[0]['ok'] = false;
        $result[0]['archive']['removal']['removed'] = 30222;
        $result[0]['archive']['removal']['mailboxes'] = [
            ['login' => 'alice@example.test', 'planned' => 30222, 'removed' => 30222, 'skipped' => 0],
            ['login' => 'bob@example.test', 'planned' => 1, 'removed' => 0, 'skipped' => 1, 'reason' => 'the read-back of snapshot 2e4f6a8c: restic restore failed (1 in a row); nothing of it is removed this run'],
        ];
        $run = Cleanup::summary('cleanup', $result);
        self::assertContains('bob@example.test: 0 of 1 planned messages removed, 1 left: the read-back of snapshot 2e4f6a8c: restic restore failed (1 in a row); nothing of it is removed this run.', $run['lines']);
        self::assertSame([], array_values(array_filter($run['lines'], static fn (string $l): bool => str_starts_with($l, 'alice@'))), 'a mailbox with nothing left has no line');
    }
}
