<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\Report;
use PHPUnit\Framework\TestCase;

final class ReportTest extends TestCase
{
    public function testUnknownCommandMeansNotAvailableYet(): void
    {
        $report = Report::fromCli(2, '', "unknown command report\nusage: relical [-config PATH] COMMAND [flags]\n");

        self::assertFalse($report['available']);
        self::assertStringContainsString('no report yet', $report['message']);
    }

    public function testTheCoresErrorIsShown(): void
    {
        $report = Report::fromCli(1, '{"error": "state.json: unexpected end of JSON input"}', '');

        self::assertFalse($report['available']);
        self::assertSame('The report could not be made: state.json: unexpected end of JSON input', $report['message']);
    }

    /** tests/fixtures/report.json is the core's own output (core/internal/job TestReportSample). */
    public function testTheCoresReportShape(): void
    {
        $report = Report::fromCli(0, (string) file_get_contents(__DIR__ . '/fixtures/report.json'), '');

        self::assertTrue($report['available']);
        self::assertSame('2026-10-29T06:00:00Z', $report['generated']);
        self::assertSame([
            ['label' => 'Subscriptions', 'value' => '3'],
            ['label' => 'Succeeded', 'value' => '4'],
            ['label' => 'Failed', 'value' => '2'],
            ['label' => 'Skipped', 'value' => '2'],
            ['label' => 'Units skipped', 'value' => '1'],
            ['label' => 'Stored', 'value' => '1.5 KiB'],
        ], $report['summary']);
        self::assertSame([
            'example.test db:example_wp: mysqldump: exit 2 (2026-10-29T01:03:00Z)',
            'bad.example.test: invalid inventory entry: databases[0].name: "phpmyadmin_old" is a server or panel database and never belongs to a subscription',
        ], $report['failures']);
        self::assertSame([
            'new.example.test was old.example.test; the old repository is kept (renamed from old.example.test: backups now go to a new repository for new.example.test; the repository for old.example.test is kept as it is and is no longer backed up, pruned or checked)',
        ], $report['renamed']);
        self::assertSame([
            'bad.example.test: invalid inventory entry: databases[0].name: "phpmyadmin_old" is a server or panel database and never belongs to a subscription',
            'mailonly.example.test: nothing to back up: the subscription has no system user (no web hosting)',
        ], $report['skipped']);
        self::assertSame(2, $report['skipped_count']);
        self::assertSame(1, $report['skipped_rows']);
        self::assertSame(2, $report['failed_count']);
        self::assertSame([
            'other.example.test files: the last backup (2026-10-26T02:00:00Z) is older than 48 hours',
            'other.example.test: the last check (2026-10-18T06:00:00Z) is older than 10 days',
        ], $report['warnings']);
        self::assertSame([], $report['unknown'], 'a 0.2.1 report has nothing the extension does not read');
        self::assertSame([], $report['archives']);
        self::assertSame([], $report['critical']);
    }

    public function testAnInventoryRowWithoutAnErrorSaysInvalid(): void
    {
        $report = Report::fromCli(0, (string) json_encode(['rows' => [['subscription' => 'bad.example.test', 'unit' => 'inventory', 'ok' => false, 'time' => '2026-10-29T06:00:00Z', 'error' => '']]]), '');

        self::assertSame(['bad.example.test: invalid inventory entry'], $report['failures']);
    }

    public function testASkippedEntryWithoutAReasonShowsItsName(): void
    {
        $report = Report::fromCli(0, (string) json_encode(['skipped' => [['name' => 'a.test', 'reason' => '']]]), '');

        self::assertSame(['a.test'], $report['skipped']);
    }

    public function testAnOlderCoresSkippedCountIsStillRead(): void
    {
        $report = Report::fromCli(0, (string) json_encode(['skipped' => 4, 'failed' => 0, 'rows' => []]), '');

        self::assertSame([], $report['skipped']);
        self::assertSame(4, $report['skipped_count']);
        self::assertSame(0, $report['skipped_rows']);
        self::assertContains(['label' => 'Skipped', 'value' => '4'], $report['summary']);
    }

    public function testMalformedSkippedEntriesAreLeftOut(): void
    {
        $report = Report::fromCli(0, (string) json_encode(['skipped' => [['name' => 'a.test', 'reason' => 'why'], ['name' => 3], 'text', ['reason' => 'no name']]]), '');

        self::assertSame(['a.test: why'], $report['skipped']);
        self::assertSame(1, $report['skipped_count']);
    }

    public function testWarningsThatAreNotTextAreSkipped(): void
    {
        $report = Report::fromCli(0, (string) json_encode(['warnings' => ['stale', 3, null, '', ['x']], 'rows' => []]), '');

        self::assertSame(['stale'], $report['warnings']);
    }

    public function testAFailedRowWithoutAnErrorSaysFailed(): void
    {
        $report = Report::fromCli(0, (string) json_encode(['rows' => [['subscription' => 'other.example.test', 'unit' => 'files', 'ok' => false, 'time' => '', 'error' => '']]]), '');

        self::assertSame(['other.example.test files: failed'], $report['failures']);
    }

    public function testGarbageIsNotAReport(): void
    {
        $report = Report::fromCli(1, 'panic: runtime error', '');

        self::assertFalse($report['available']);
        self::assertSame('The report could not be read (exit 1).', $report['message']);
        self::assertSame([], $report['archives']);
        self::assertSame([], $report['critical']);
        self::assertSame([], $report['unknown']);
        self::assertSame(0, $report['archives_unreadable']);
    }

    /** The contract's report (docs/contract/0.3.0.md 4.4): what the 0.3.0 core prints. */
    private static function contractReport(): array
    {
        return Report::fromCli(0, (string) file_get_contents(__DIR__ . '/fixtures/contract/report.json'), '');
    }

    public function testTheContractReportIsReadWhole(): void
    {
        $report = self::contractReport();

        self::assertTrue($report['available']);
        self::assertSame([], $report['unknown'], 'every key of the contract report is read');
        self::assertSame(0, $report['archives_unreadable']);
        self::assertSame([
            'example.test: integrity alarm al3f9c2e17b4d5 raised 2026-11-06T04:00:00Z: 3 contents failed read-back',
            'twin.example.test: archives a0c1d2e3f4a5b6c7d and a0c2d3e4f5a6b7c8e carry the same binding',
        ], $report['critical']);
        self::assertSame(
            ['example.test', 'shop.example.test', 'mailonly.example.test', 'twin.example.test', 'old.example.test', 'old.example.test'],
            array_column($report['archives'], 'domain'),
        );
        self::assertSame(['active', 'frozen', 'active', 'blocked', 'active', 'held'], array_column($report['archives'], 'state'));
        self::assertSame([
            'domain' => 'example.test', 'subscription' => 'example.test', 'archive' => 'a3f9c2e17b4d5a608', 'state' => 'active', 'ok' => true,
            'last_run' => '2026-11-06T03:41:12Z', 'last_success' => '2026-11-06T03:41:12Z', 'messages' => 1532001, 'stored_bytes' => 141733920768,
            'behind_bytes' => 99213004800, 'removed_24h' => 0, 'warning' => '', 'error' => '',
        ], $report['archives'][0]);
        $twin = $report['archives'][3];
        self::assertNull($twin['archive']);
        self::assertFalse($twin['ok']);
        self::assertNull($twin['last_run']);
        self::assertSame('archives a0c1d2e3f4a5b6c7d and a0c2d3e4f5a6b7c8e carry the same binding; nothing is archived until an administrator resolves it', $twin['error']);
        self::assertSame('held since 2025-10-20T02:00:00Z (off); purge due since 2026-10-20T02:00:00Z', $report['archives'][5]['warning']);
    }

    public function testTheContractJobsReportHasNoUnknownParts(): void
    {
        // docs/contract/0.4.0.md "Reading a job": a server with a job reports `jobs`,
        // which this extension reads, so the main page does not ask for an update;
        // slice 2 adds each job's on or off and next run inside its entry, never at the top.
        foreach (['report-jobs.json', 'report-jobs-runs.json'] as $fixture) {
            $report = Report::fromCli(0, (string) file_get_contents(__DIR__ . '/fixtures/contract/' . $fixture), '');

            self::assertTrue($report['available'], $fixture);
            self::assertSame([], $report['unknown'], $fixture . ': every key of the contract jobs report is read');
            self::assertSame([], $report['failures'], $fixture);
        }
    }

    public function testArchivesAreNotBackupFailures(): void
    {
        $report = self::contractReport();

        // The blocked archive of twin.example.test is not ok, but it is not a backup row.
        self::assertSame([
            'broken.example.test: left out of the backup: Plesk could not report its plan items (the panel did not answer)',
        ], $report['failures']);
        self::assertSame(1, $report['failed_count']);
        self::assertContains(['label' => 'Succeeded', 'value' => '6'], $report['summary']);
    }

    public function testUnknownKeysAreNamedNotDropped(): void
    {
        $report = Report::fromCli(0, (string) json_encode([
            'rows' => [],
            'quarantine' => ['x'],
            'archives' => [['domain' => 'a.test', 'subscription' => 'a.test', 'state' => 'active', 'ok' => true, 'pending' => 3, 'mood' => 'fine']],
        ]), '');

        self::assertSame(['quarantine', 'archives[].mood', 'archives[].pending'], $report['unknown']);
        self::assertCount(1, $report['archives'], 'an entry with an unknown key is still shown');
    }

    public function testAnArchiveEntryThatCannotBeReadIsCounted(): void
    {
        $report = Report::fromCli(0, (string) json_encode(['archives' => [
            ['domain' => 'a.test', 'subscription' => 'a.test', 'state' => 'active', 'ok' => true],
            ['domain' => 'b.test', 'state' => 'active', 'ok' => true],
            ['domain' => 'c.test', 'subscription' => 'c.test', 'state' => 'active', 'ok' => 'yes'],
            ['domain' => '', 'subscription' => 'd.test', 'state' => 'active', 'ok' => true],
            'e.test',
        ]]), '');

        self::assertSame(['a.test'], array_column($report['archives'], 'domain'));
        self::assertSame(4, $report['archives_unreadable']);
        $a = $report['archives'][0];
        self::assertNull($a['archive']);
        self::assertNull($a['messages']);
        self::assertNull($a['behind_bytes']);
        self::assertSame('', $a['error']);
    }

    public function testArchivesThatAreNotAListAreUnreadable(): void
    {
        $report = Report::fromCli(0, '{"archives": {"a": 1}, "critical": "repository of a.test was replaced"}', '');

        self::assertSame([], $report['archives']);
        self::assertSame(1, $report['archives_unreadable']);
        self::assertSame(['repository of a.test was replaced'], $report['critical'], 'a critical text is never lost');
    }

    public function testCriticalEntriesThatAreNotTextAreStillShown(): void
    {
        $report = Report::fromCli(0, (string) json_encode(['critical' => ['lost mail in a.test', '', null, ['alarm' => 'x'], 7]]), '');

        self::assertSame(['lost mail in a.test', '{"alarm":"x"}', '7'], $report['critical']);
    }
}
