<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Noiz\Relical\BackupJobRules;
use Noiz\Relical\BackupJobsView;
use Noiz\Relical\DestinationRecord;
use Noiz\Relical\NotAvailable;
use Noiz\Relical\Overview;
use PHPUnit\Framework\TestCase;

/**
 * The Overview tab (SCREENS-3.md section 1): "Set up backups in three
 * steps" with a state per step and the recover line, always on top; once a
 * job exists, the Jobs tile and the Subscriptions table (Subscription,
 * Last backup, Jobs, Restore), whose results come from the core's report
 * (`jobs`, built from state-jobs.json; contract 0.4.0 "Reading a job").
 * Every state links to the 0.3.0 page, now at index/settings.
 */
final class OverviewPageTest extends TestCase
{
    private const NOW = '2026-11-11T12:00:00Z';

    private const VIEW = __DIR__ . '/../plib/views/scripts/index/index.phtml';

    /** @return array<string, mixed> a saved job, as jobs.php returns it */
    private static function job(string $id = 'j1', string $name = 'Website backup'): array
    {
        return BackupJobRules::create($id, BackupJobRules::values([
            'name' => $name, 'sources' => ['files', 'db'], 'leave_out_logs' => true, 'destination' => 'd1', 'runs' => BackupJobRules::DEFAULT_RUNS, 'keep' => BackupJobRules::DEFAULT_KEEP,
        ], ['d1']), 'admin', self::NOW);
    }

    /** The core's report from the contract fixture. */
    private static function fixtureResults(): array
    {
        return BackupJobsView::results(0, (string) file_get_contents(__DIR__ . '/fixtures/contract/report-jobs.json'), false);
    }

    /** @param list<array<string, mixed>> $entries the report's `jobs` */
    private static function results(array $entries): array
    {
        return BackupJobsView::results(0, (string) json_encode(['jobs' => $entries]), false);
    }

    private static function utc(): DateTimeZone
    {
        return new DateTimeZone('UTC');
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }

    public static function restoreUrl(int $id): string
    {
        return '/modules/relical/index.php/restore/index?dom_id=' . $id;
    }

    // ----- the Jobs tile -----

    public function testTheJobsTileCountsTheFixturesJobAsOkWithItsLastRunToday(): void
    {
        $tile = Overview::jobsTile([self::job()], self::fixtureResults(), self::utc(), self::now());

        self::assertSame('1 OK · 0 failed', $tile['line']);
        self::assertSame([], $tile['notes']);
        self::assertSame('today 02:00', $tile['last_run']);
        self::assertSame('11 Nov 2026 02:00', $tile['last_run_full']);
        self::assertSame('', $tile['message']);
    }

    public function testTheJobsTileCountsFailedAndWarnedJobsAndTakesTheNewestRun(): void
    {
        $results = self::results([
            ['job' => 'j1', 'ok' => true, 'failed' => 0, 'last_run' => '2026-11-09T01:00:00Z', 'last_success' => '2026-11-09T01:00:00Z', 'warning' => 'the newest good backup (2026-11-09T01:00:00Z) is older than 48 hours', 'rows' => []],
            ['job' => 'j2', 'ok' => false, 'failed' => 1, 'last_run' => '2026-11-10T22:15:00Z', 'last_success' => null, 'warning' => 'no good backup yet', 'rows' => []],
            ['job' => 'j3', 'ok' => true, 'failed' => 0, 'last_run' => '2026-11-10T03:00:00Z', 'last_success' => '2026-11-10T03:00:00Z', 'warning' => '', 'rows' => []],
            ['job' => 'j4', 'ok' => false, 'failed' => 0, 'last_run' => null, 'last_success' => null, 'warning' => 'never run', 'rows' => []],
        ]);
        $records = [self::job('j1', 'A'), self::job('j2', 'B'), self::job('j3', 'C'), self::job('j4', 'D')];

        $tile = Overview::jobsTile($records, $results, self::utc(), self::now());

        self::assertSame('1 OK · 1 failed', $tile['line']);
        self::assertSame(['1 warning'], $tile['notes']);
        // SCREENS-4 V5: the list form; the hover keeps the fact form.
        self::assertSame('Tue 10 Nov 22:15', $tile['last_run']);
        self::assertSame('10 Nov 2026 22:15', $tile['last_run_full']);
    }

    public function testTheJobsTileOnlyCountsJobsThatExist(): void
    {
        // A report entry of a job whose record is gone is not counted.
        $results = self::results([
            ['job' => 'j9', 'ok' => false, 'failed' => 2, 'last_run' => '2026-11-11T01:00:00Z', 'last_success' => null, 'warning' => 'no good backup yet', 'rows' => []],
        ]);

        $tile = Overview::jobsTile([self::job()], $results, self::utc(), self::now());

        self::assertSame('0 OK · 0 failed', $tile['line']);
        self::assertSame('', $tile['last_run'], 'no run yet');
    }

    /**
     * A job whose own lock is held (it runs, or waits for a free place)
     * counts as running, not by its last result (CONTENT s-overview item 1:
     * "4 OK · 1 failed", "1 warning · 1 running · last run ...").
     */
    public function testARunningJobIsCountedAsRunningAmongTheNotes(): void
    {
        $results = self::results([
            ['job' => 'j1', 'ok' => true, 'failed' => 0, 'last_run' => '2026-11-09T01:00:00Z', 'last_success' => '2026-11-09T01:00:00Z', 'warning' => 'the newest good backup (2026-11-09T01:00:00Z) is older than 48 hours', 'rows' => []],
            ['job' => 'j2', 'ok' => false, 'failed' => 1, 'last_run' => '2026-11-10T22:15:00Z', 'last_success' => null, 'warning' => 'no good backup yet', 'rows' => []],
            ['job' => 'j3', 'ok' => true, 'failed' => 0, 'last_run' => '2026-11-11T10:00:00Z', 'last_success' => '2026-11-11T10:00:00Z', 'warning' => '', 'rows' => []],
            ['job' => 'j4', 'ok' => true, 'failed' => 0, 'last_run' => '2026-11-11T09:00:00Z', 'last_success' => '2026-11-11T09:00:00Z', 'warning' => '', 'rows' => []],
            ['job' => 'j5', 'ok' => false, 'failed' => 0, 'last_run' => null, 'last_success' => null, 'warning' => 'never run', 'rows' => []],
        ]);
        $records = [self::job('j1', 'A'), self::job('j2', 'B'), self::job('j3', 'C'), self::job('j4', 'D'), self::job('j5', 'E')];

        $tile = Overview::jobsTile($records, $results, self::utc(), self::now(), ['j3']);
        self::assertSame('1 OK · 1 failed', $tile['line'], 'j3 is running');
        self::assertSame(['1 warning', '1 running'], $tile['notes']);
        self::assertSame('today 10:00', $tile['last_run']);

        // A job before its first run that is running now is running too; a lock of a job that does not exist is not counted.
        $tile = Overview::jobsTile($records, $results, self::utc(), self::now(), ['j2', 'j5', 'j9']);
        self::assertSame('2 OK · 0 failed', $tile['line']);
        self::assertSame(['1 warning', '2 running'], $tile['notes']);

        // relical.lock is not passed: without a job lock nothing is running.
        self::assertSame(['1 warning'], Overview::jobsTile($records, $results, self::utc(), self::now(), [])['notes']);
    }

    public function testWarningsArePlural(): void
    {
        $warned = ['ok' => true, 'failed' => 0, 'last_run' => '2026-11-01T01:00:00Z', 'last_success' => '2026-11-01T01:00:00Z', 'warning' => 'the newest good backup (2026-11-01T01:00:00Z) is older than 48 hours', 'rows' => []];
        $results = self::results([['job' => 'j1'] + $warned, ['job' => 'j2'] + $warned]);

        self::assertSame(['2 warnings'], Overview::jobsTile([self::job('j1'), self::job('j2', 'B')], $results, self::utc(), self::now())['notes']);
    }

    public function testTheJobsTileSaysWhyWhenTheReportCannotBeRead(): void
    {
        $tile = Overview::jobsTile([self::job()], BackupJobsView::results(-1, '', true), self::utc(), self::now());

        self::assertSame('', $tile['line']);
        self::assertSame('The results of the job runs could not be read: the report did not finish in time.', $tile['message']);
    }

    public function testTodayIsTheServersDay(): void
    {
        // 23:30 UTC on the 10th is 01:30 on the 11th in Johannesburg: today there.
        $results = self::results([['job' => 'j1', 'ok' => true, 'failed' => 0, 'last_run' => '2026-11-10T23:30:00Z', 'last_success' => '2026-11-10T23:30:00Z', 'warning' => '', 'rows' => []]]);

        $tile = Overview::jobsTile([self::job()], $results, new DateTimeZone('Africa/Johannesburg'), self::now());
        self::assertSame('today 01:30', $tile['last_run']);
        self::assertSame('11 Nov 2026 01:30', $tile['last_run_full']);

        $tile = Overview::jobsTile([self::job()], $results, self::utc(), self::now());
        self::assertSame('Tue 10 Nov 23:30', $tile['last_run']);
    }

    // ----- the Subscriptions table -----

    public function testEverySubscriptionHasARowByNameWithItsLastBackupJobsAndRestoreLink(): void
    {
        $rows = Overview::subscriptionRows(
            [['id' => 7, 'name' => 'shop.example.test'], ['id' => 3, 'name' => 'example.test']],
            [self::job()],
            self::fixtureResults(),
            [self::class, 'restoreUrl'],
            self::utc(),
            self::now()
        );

        self::assertSame([
            [
                'name' => 'example.test',
                'last_backup' => ['word' => 'OK', 'class' => 'relical-pill-ok', 'time' => 'today 02:00'],
                'jobs' => 'Website backup',
                'restore_url' => '/modules/relical/index.php/restore/index?dom_id=3',
            ],
            [
                // Covered by the whole-server job, but no run of it yet.
                'name' => 'shop.example.test',
                'last_backup' => ['word' => 'Not backed up', 'class' => 'relical-pill-off', 'time' => ''],
                'jobs' => 'Website backup',
                'restore_url' => '/modules/relical/index.php/restore/index?dom_id=7',
            ],
        ], $rows);
    }

    public function testTheNewestGoodRunOfAnyJobIsTheLastBackup(): void
    {
        $rows = static fn (string $subscription, string $unit, bool $ok, string $time): array => ['subscription' => $subscription, 'unit' => $unit, 'ok' => $ok, 'time' => $time, 'error' => $ok ? '' : 'restic backup: exit 1'];
        $results = self::results([
            // j1's newest run of example.test failed for its database: not a good run.
            ['job' => 'j1', 'ok' => false, 'failed' => 1, 'last_run' => '2026-11-11T03:00:00Z', 'last_success' => '2026-11-11T03:00:00Z', 'warning' => '', 'rows' => [
                $rows('example.test', 'db:example_wp', false, '2026-11-11T03:00:05Z'),
                $rows('example.test', 'files', true, '2026-11-11T03:00:00Z'),
                $rows('failed.example.test', 'files', false, '2026-11-11T03:01:00Z'),
            ]],
            // j2's run of example.test was good, though older.
            ['job' => 'j2', 'ok' => true, 'failed' => 0, 'last_run' => '2026-11-10T01:00:09Z', 'last_success' => '2026-11-10T01:00:09Z', 'warning' => '', 'rows' => [
                $rows('example.test', 'files', true, '2026-11-10T01:00:00Z'),
                $rows('example.test', 'db:example_wp', true, '2026-11-10T01:00:09Z'),
            ]],
        ]);

        $out = Overview::subscriptionRows(
            [['id' => 1, 'name' => 'example.test'], ['id' => 2, 'name' => 'failed.example.test']],
            [self::job('j2', 'Second'), self::job('j1', 'First')],
            $results,
            [self::class, 'restoreUrl'],
            self::utc(),
            self::now()
        );

        self::assertSame(['word' => 'OK', 'class' => 'relical-pill-ok', 'time' => 'Tue 10 Nov 01:00'], $out[0]['last_backup']);
        self::assertSame('First, Second', $out[0]['jobs'], 'the names, sorted');
        // No good run: the newest run, failed.
        self::assertSame(['word' => 'Failed', 'class' => 'relical-pill-fail', 'time' => 'today 03:01'], $out[1]['last_backup']);
    }

    /** @return array<string, mixed> a report row of example.test */
    private static function row(string $unit, bool $ok, string $time, string $subscription = 'example.test'): array
    {
        return ['subscription' => $subscription, 'unit' => $unit, 'ok' => $ok, 'time' => $time, 'error' => $ok ? '' : 'restic backup: exit 1'];
    }

    public function testTheNewerOfTwoGoodJobsIsTheLastBackupInEitherOrder(): void
    {
        // Two whole-server jobs both ran example.test cleanly: j1 yesterday, j2 today.
        $j1 = ['job' => 'j1', 'ok' => true, 'failed' => 0, 'last_run' => '2026-11-10T01:00:00Z', 'last_success' => '2026-11-10T01:00:00Z', 'warning' => '', 'rows' => [self::row('files', true, '2026-11-10T01:00:00Z')]];
        $j2 = ['job' => 'j2', 'ok' => true, 'failed' => 0, 'last_run' => '2026-11-11T01:00:00Z', 'last_success' => '2026-11-11T01:00:00Z', 'warning' => '', 'rows' => [self::row('files', true, '2026-11-11T01:00:00Z')]];
        $want = ['word' => 'OK', 'class' => 'relical-pill-ok', 'time' => 'today 01:00'];

        foreach ([[$j1, $j2], [$j2, $j1]] as $entries) {
            foreach ([[self::job('j1', 'A'), self::job('j2', 'B')], [self::job('j2', 'B'), self::job('j1', 'A')]] as $records) {
                $out = Overview::subscriptionRows([['id' => 1, 'name' => 'example.test']], $records, self::results($entries), [self::class, 'restoreUrl'], self::utc(), self::now());
                self::assertSame($want, $out[0]['last_backup'], sprintf('report order %s, record order %s', $entries[0]['job'], $records[0]['id']));
            }
        }
    }

    public function testTheNewestRowOfAJobsRunIsItsTimeWhateverTheRowOrder(): void
    {
        // The core sorts rows by unit, not time: db:example_wp may be
        // backed up after or before files.
        $later = ['job' => 'j1', 'ok' => true, 'failed' => 0, 'last_run' => '2026-11-11T01:30:00Z', 'last_success' => '2026-11-11T01:30:00Z', 'warning' => '', 'rows' => [
            self::row('db:example_wp', true, '2026-11-11T01:05:00Z'),
            self::row('files', true, '2026-11-11T01:30:00Z'),
        ]];
        $earlier = $later;
        $earlier['rows'] = [self::row('db:example_wp', true, '2026-11-11T01:30:00Z'), self::row('files', true, '2026-11-11T01:05:00Z')];

        foreach ([$later, $earlier] as $entry) {
            $out = Overview::subscriptionRows([['id' => 1, 'name' => 'example.test']], [self::job()], self::results([$entry]), [self::class, 'restoreUrl'], self::utc(), self::now());
            self::assertSame(['word' => 'OK', 'class' => 'relical-pill-ok', 'time' => 'today 01:30'], $out[0]['last_backup']);
        }
    }

    /** The report when state-jobs.json cannot be read (contract 0.4.0 "Reading a job"): every job has no rows and the warning. */
    private static function unreadableResults(): array
    {
        $entry = ['ok' => false, 'failed' => 0, 'last_run' => null, 'last_success' => null, 'warning' => 'the results of job runs cannot be read: state-jobs.json: unexpected end of JSON input', 'rows' => []];

        return self::results([['job' => 'j1'] + $entry, ['job' => 'j2'] + $entry]);
    }

    public function testResultsThatCannotBeReadAreNotNoRunYet(): void
    {
        $message = 'The results of the job runs could not be read: state-jobs.json: unexpected end of JSON input';
        $records = [self::job('j1', 'A'), self::job('j2', 'B')];

        self::assertSame(['available' => false, 'message' => $message, 'jobs' => []], Overview::readable(self::unreadableResults()));

        $tile = Overview::jobsTile($records, self::unreadableResults(), self::utc(), self::now());
        self::assertSame('', $tile['line']);
        self::assertSame($message, $tile['message']);

        $out = Overview::subscriptionRows([['id' => 1, 'name' => 'example.test']], $records, self::unreadableResults(), [self::class, 'restoreUrl'], self::utc(), self::now());
        self::assertSame(['word' => '', 'class' => '', 'time' => ''], $out[0]['last_backup'], 'unknown, not "Not backed up"');
        self::assertSame('A, B', $out[0]['jobs']);
    }

    public function testOtherWarningsLeaveTheResultsReadable(): void
    {
        $results = self::results([
            ['job' => 'j1', 'ok' => false, 'failed' => 0, 'last_run' => null, 'last_success' => null, 'warning' => 'never run', 'rows' => []],
        ]);

        self::assertSame($results, Overview::readable($results));
        self::assertSame(BackupJobsView::results(-1, '', true), Overview::readable(BackupJobsView::results(-1, '', true)));
    }

    public function testMoreThanTwoJobsAreCounted(): void
    {
        $out = Overview::subscriptionRows([['id' => 1, 'name' => 'example.test']], [self::job('j1', 'A'), self::job('j2', 'B'), self::job('j3', 'C')], self::results([]), [self::class, 'restoreUrl'], self::utc(), self::now());

        self::assertSame('3 jobs', $out[0]['jobs']);
    }

    public function testASubscriptionNoJobCoversIsNotBackedUp(): void
    {
        $other = self::job();
        $other['covers'] = ['kind' => 'plans', 'items' => ['Business']];

        $out = Overview::subscriptionRows([['id' => 1, 'name' => 'example.test']], [$other], self::fixtureResults(), [self::class, 'restoreUrl'], self::utc(), self::now());

        self::assertSame(['word' => 'Not backed up', 'class' => 'relical-pill-off', 'time' => ''], $out[0]['last_backup']);
        self::assertSame('', $out[0]['jobs']);
    }

    /**
     * SCREENS-4 8a third row (S4-E5b): the Jobs column names only the jobs
     * whose list holds the subscription now, from jobs.php list's members,
     * and Last backup reads only those jobs; a job of the whole server with
     * no Except still names every subscription, list or none.
     */
    public function testTheJobsColumnAndLastBackupFollowTheJobsLists(): void
    {
        $switched = self::job('j2', 'Switched on backup');
        $switched['covers'] = ['kind' => 'switched_on', 'items' => []];
        $plans = self::job('j3', 'Plan backup');
        $plans['covers'] = ['kind' => 'plans', 'items' => ['7d1e0000-0000-4000-8000-000000000001']];
        $members = ['error' => '', 'jobs' => [
            'j1' => ['count' => 0, 'subscriptions' => [], 'left' => []],
            'j2' => ['count' => 1, 'subscriptions' => [['guid' => '6f1c2d3e-0000-4000-8000-000000000001', 'name' => 'example.test', 'locked' => false, 'missed' => null]], 'left' => [['name' => 'other.example.test', 'time' => '2026-11-10T01:00:00Z']]],
            'j3' => null,
        ]];
        $results = self::results([
            ['job' => 'j1', 'ok' => false, 'failed' => 1, 'last_run' => '2026-11-11T03:01:00Z', 'last_success' => null, 'warning' => '', 'rows' => [self::row('files', false, '2026-11-11T03:01:00Z'), self::row('files', true, '2026-11-11T03:01:00Z', 'other.example.test')]],
            ['job' => 'j2', 'ok' => true, 'failed' => 0, 'last_run' => '2026-11-11T02:00:00Z', 'last_success' => '2026-11-11T02:00:00Z', 'warning' => '', 'rows' => [self::row('files', true, '2026-11-11T02:00:00Z')]],
        ]);
        $subscriptions = [['id' => 1, 'name' => 'example.test'], ['id' => 2, 'name' => 'other.example.test']];

        $out = Overview::subscriptionRows($subscriptions, [self::job(), $switched, $plans], $results, [self::class, 'restoreUrl'], self::utc(), self::now(), $members);

        // example.test: held by the switched-on job and, as every subscription, by the whole server's job.
        self::assertSame('Switched on backup, Website backup', $out[0]['jobs']);
        self::assertSame(['word' => 'OK', 'class' => 'relical-pill-ok', 'time' => 'today 02:00'], $out[0]['last_backup']);
        // other.example.test left the switched-on job: named only under the whole server's job.
        self::assertSame('Website backup', $out[1]['jobs']);
        self::assertSame(['word' => 'OK', 'class' => 'relical-pill-ok', 'time' => 'today 03:01'], $out[1]['last_backup']);

        // Held only by a switched-on job: named under it, its Last backup that job's.
        $only = Overview::subscriptionRows([['id' => 1, 'name' => 'example.test']], [$switched], $results, [self::class, 'restoreUrl'], self::utc(), self::now(), $members);
        self::assertSame('Switched on backup', $only[0]['jobs']);
        self::assertSame(['word' => 'OK', 'class' => 'relical-pill-ok', 'time' => 'today 02:00'], $only[0]['last_backup']);
        // A job that is off keeps S4-V1b's ", off".
        $switched['enabled'] = false;
        self::assertSame('Switched on backup, off', Overview::subscriptionRows([['id' => 1, 'name' => 'example.test']], [$switched], $results, [self::class, 'restoreUrl'], self::utc(), self::now(), $members)[0]['jobs']);
        // A job without a list yet (j3) holds no subscription; nor does a list that names it not.
        $none = Overview::subscriptionRows([['id' => 2, 'name' => 'other.example.test']], [$plans], $results, [self::class, 'restoreUrl'], self::utc(), self::now(), $members);
        self::assertSame(['', 'Not backed up'], [$none[0]['jobs'], $none[0]['last_backup']['word']]);
        // A whole-server job with an Except follows its list.
        $except = self::job('j1');
        $except['except'] = ['6f1c2d3e-0000-4000-8000-000000000002'];
        self::assertSame('', Overview::subscriptionRows([['id' => 2, 'name' => 'other.example.test']], [$except], $results, [self::class, 'restoreUrl'], self::utc(), self::now(), $members)[0]['jobs']);
        // Without the members (an answer that has none) a whole-server job still names every subscription.
        self::assertSame('Website backup', Overview::subscriptionRows([['id' => 2, 'name' => 'other.example.test']], [self::job()], $results, [self::class, 'restoreUrl'], self::utc(), self::now(), ['error' => 'x', 'jobs' => ['j1' => null]])[0]['jobs']);
    }

    public function testWithoutAReportTheLastBackupIsUnknown(): void
    {
        $out = Overview::subscriptionRows([['id' => 3, 'name' => 'example.test']], [self::job()], BackupJobsView::results(1, 'not json', false), [self::class, 'restoreUrl'], self::utc(), self::now());

        self::assertSame(['word' => '', 'class' => '', 'time' => ''], $out[0]['last_backup']);
        self::assertSame('Website backup', $out[0]['jobs']);
    }

    // ----- the page -----

    /** @param array<string, mixed> $vars */
    private static function render(array $vars): string
    {
        $view = new class ($vars) {
            /** @param array<string, mixed> $vars */
            public function __construct(array $vars)
            {
                foreach ($vars as $name => $value) {
                    $this->{$name} = $value;
                }
            }

            /** pm_View_Helper_RenderTabs: the tab titles, as the test sees them. */
            public function renderTabs(array $tabs): string
            {
                return '<div class="tabs">' . implode(' ', array_map(static fn (array $tab): string => $tab['title'] . ($tab['active'] ? '*' : ''), $tabs)) . '</div>';
            }
        };
        $file = self::VIEW;
        $render = function () use ($file): void {
            include $file;
        };
        ob_start();
        try {
            \Closure::bind($render, $view, null)();
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /** @return array<string, mixed> a destination record, as destinations.php list returns it */
    private static function destination(string $id = 'd1', string $name = 'Backup host', ?array $test = ['time' => '2026-11-11T09:00:00Z', 'ok' => true, 'message' => 'Connected.']): array
    {
        $record = DestinationRecord::create($id, ['name' => $name] + DestinationFakes::VALUES, ['time' => '2026-11-11T09:00:00Z', 'ok' => true, 'message' => 'Connected.'], 'admin', self::NOW);
        $record['last_test'] = $test;

        return $record;
    }

    /** @return array<string, mixed> what IndexController::indexAction hands the view */
    private static function vars(array $set = []): array
    {
        return $set + [
            'tabs' => \Noiz\Relical\Tabs::admin('overview', static fn (string $controller, string $action): string => '/' . $controller . '/' . $action),
            'zone' => 'Server time: UTC',
            'error' => '',
            'destinationsError' => '',
            'steps' => Overview::setupSteps([self::destination()], [self::job()], self::utc()),
            'hasJobs' => true,
            'destinationAddUrl' => '/modules/relical/index.php/index/destination-add',
            'jobAddUrl' => '/modules/relical/index.php/jobs/add',
            'jobsUrl' => '/modules/relical/index.php/jobs/index',
            'settingsUrl' => '/modules/relical/index.php/index/settings',
            'tile' => Overview::jobsTile([self::job()], self::fixtureResults(), self::utc(), self::now()),
            'rows' => Overview::subscriptionRows([['id' => 3, 'name' => 'example.test']], [self::job()], self::fixtureResults(), [self::class, 'restoreUrl'], self::utc(), self::now()),
            'subscriptionsError' => '',
            'resultsMessage' => '',
            'runAllUrl' => '/modules/relical/index.php/jobs/run-all',
            'tokenForm' => PageMarkup::pleskForm(''),
        ];
    }

    /** What the page shows while no job exists: the block, the recover line and the 0.3.0 link. */
    private static function noJob(array $destinations, array $jobs = []): array
    {
        return self::vars(['steps' => Overview::setupSteps($destinations, $jobs, self::utc()), 'hasJobs' => $jobs !== [], 'tile' => null, 'rows' => []]);
    }

    /** One step's row as the page draws it. */
    private static function stepRow(string $html, string $id): string
    {
        self::assertSame(1, preg_match('#<div class="relical-step" id="' . $id . '">(.*?)\n</div>#s', $html, $m), $id . ' is drawn');

        return $m[1];
    }

    /** Every word of the set-up block, letter for letter as SCREENS-3.md 1b and "Words for states" give them. */
    public function testTheSetUpWordsAreTheSheets(): void
    {
        self::assertSame('Set up backups in three steps', Overview::SETUP_HEADING);
        self::assertSame(['Destinations', 'Jobs', 'Recovery'], [Overview::STEP_DESTINATIONS, Overview::STEP_JOBS, Overview::STEP_RECOVERY]);
        self::assertSame('Where backups are stored: another server, a storage service or a disk you mounted.', Overview::STEP_DESTINATIONS_TEXT);
        self::assertSame('What is backed up and when. A new job opens with the usual settings: every subscription, every night, with one backup a day kept for 14 days, one a week for 8 weeks and one a month for 12 months.', Overview::STEP_JOBS_TEXT);
        // SCREENS-4 X11: the three numbers are the Keep a new job opens with.
        preg_match_all('/[0-9]+/', Overview::STEP_JOBS_TEXT, $m);
        self::assertSame([BackupJobRules::DEFAULT_KEEP['daily'], BackupJobRules::DEFAULT_KEEP['weekly'], BackupJobRules::DEFAULT_KEEP['monthly']], array_map('intval', $m[0]));
        self::assertSame(0, BackupJobRules::DEFAULT_KEEP['hourly'] + BackupJobRules::DEFAULT_KEEP['yearly'] + BackupJobRules::DEFAULT_KEEP['last'], 'no other line of Keep for the sentence to name');
        self::assertSame('A key you keep off this server, so that a lost server can be rebuilt on a new one.', Overview::STEP_RECOVERY_TEXT);
        self::assertSame(['Add a destination', 'Add a job', 'Set up recovery'], [Overview::ADD_DESTINATION, Overview::ADD_JOB, Overview::SET_UP_RECOVERY]);
        self::assertSame('Add a destination first', Overview::ADD_DESTINATION_FIRST);
        self::assertSame(['Done', 'Not done'], [Overview::DONE, Overview::NOT_DONE]);
        self::assertSame('Is this a new server that replaces a lost one?', Overview::RECOVER_QUESTION);
        self::assertSame('Recover a lost server', Overview::RECOVER_LOST);
        self::assertSame('Not available yet', NotAvailable::NOTE);
    }

    public function testSetupStepsWithNothingSetUp(): void
    {
        $steps = Overview::setupSteps([], [], self::utc());

        self::assertSame(['relical-step-destinations', 'relical-step-jobs', 'relical-step-recovery'], array_column($steps, 'id'));
        self::assertSame([1, 2, 3], array_column($steps, 'number'));
        self::assertSame(['Destinations', 'Jobs', 'Recovery'], array_column($steps, 'name'));
        self::assertSame(['Add a destination', 'Add a job', 'Set up recovery'], array_column($steps, 'button'));
        self::assertSame(['relical-step-add-destination', 'relical-step-add-job', 'relical-step-recovery-button'], array_column($steps, 'button_id'));
        self::assertSame(['destination-add', '', ''], array_column($steps, 'link'), 'a disabled button leads nowhere');
        self::assertSame(['primary', 'disabled', 'disabled'], array_column($steps, 'state'));
        // Step 3's pill says "Not available yet"; its button has no second note (SCREENS-4 V11).
        self::assertSame(['', 'Add a destination first', ''], array_column($steps, 'note'));
        self::assertSame(['Not done', 'Not done', 'Not available yet'], array_column($steps, 'pill'));
        self::assertSame(['relical-pill-off', 'relical-pill-off', 'relical-pill-off'], array_column($steps, 'pill_class'));
        self::assertSame(['', '', ''], array_column($steps, 'done'));
        self::assertSame(['relical-step-destinations-done', 'relical-step-jobs-done', ''], array_column($steps, 'done_id'));
    }

    public function testSetupStepsWithADestinationAndAJob(): void
    {
        $steps = Overview::setupSteps([self::destination()], [self::job()], self::utc());

        self::assertSame(['plain', 'plain', 'disabled'], array_column($steps, 'state'));
        self::assertSame(['', '', ''], array_column($steps, 'note'));
        self::assertSame(['Done', 'Done', 'Not available yet'], array_column($steps, 'pill'));
        self::assertSame(['relical-pill-ok', 'relical-pill-ok', 'relical-pill-off'], array_column($steps, 'pill_class'));
        self::assertSame(['Backup host, test OK 11 Nov 2026 09:00', 'Website backup', ''], array_column($steps, 'done'));
    }

    public function testSetupStepsDoneLines(): void
    {
        $zone = new DateTimeZone('Africa/Johannesburg');
        $failed = self::destination('d1', 'Backup host', ['time' => '2026-11-11T09:00:00Z', 'ok' => false, 'message' => 'The test failed.']);

        self::assertSame('Backup host, test OK 11 Nov 2026 11:00', Overview::setupSteps([self::destination()], [], $zone)[0]['done'], 'the server\'s time');
        self::assertSame('Backup host, test failed 11 Nov 2026 09:00', Overview::setupSteps([$failed], [], self::utc())[0]['done']);
        self::assertSame('Backup host', Overview::setupSteps([self::destination('d1', 'Backup host', null)], [], self::utc())[0]['done'], 'no last test: the name alone');
        self::assertSame('2 destinations', Overview::setupSteps([self::destination(), self::destination('d2', 'Second host')], [], self::utc())[0]['done']);
        self::assertSame('2 jobs', Overview::setupSteps([self::destination()], [self::job('j1', 'A'), self::job('j2', 'B')], self::utc())[1]['done']);
        self::assertSame('Done', Overview::setupSteps([self::destination(), self::destination('d2', 'Second host')], [], self::utc())[0]['pill']);
    }

    /** A job whose destination record is gone: step 2 is done, its button still waits for a destination. */
    public function testSetupStepsWithAJobAndNoDestination(): void
    {
        $steps = Overview::setupSteps([], [self::job()], self::utc());

        self::assertSame(['Not done', 'Done'], [$steps[0]['pill'], $steps[1]['pill']]);
        self::assertSame(['primary', 'disabled'], [$steps[0]['state'], $steps[1]['state']]);
        self::assertSame('Add a destination first', $steps[1]['note']);
    }

    public function testNothingSetUpShowsTheThreeStepsAndTheRecoverLine(): void
    {
        $html = self::render(self::noJob([]));

        self::assertStringContainsString('<div class="tabs">Overview* Destinations Jobs Recovery Settings Log</div>', $html);
        self::assertStringContainsString('Server time: UTC', $html);
        self::assertMatchesRegularExpression('#<div id="relical-setup">\s*<h3>Set up backups in three steps</h3>\s*<div class="relical-step" id="relical-step-destinations">#', $html);
        self::assertLessThan(strpos($html, 'id="relical-step-jobs"'), strpos($html, 'id="relical-step-destinations"'));
        self::assertLessThan(strpos($html, 'id="relical-step-recovery"'), strpos($html, 'id="relical-step-jobs"'));

        $one = self::stepRow($html, 'relical-step-destinations');
        self::assertStringContainsString('<span class="relical-step-number">1</span>', $one);
        self::assertStringContainsString('<div class="relical-step-name">Destinations</div>', $one);
        self::assertStringContainsString('<div class="relical-step-text">Where backups are stored: another server, a storage service or a disk you mounted.</div>', $one);
        self::assertStringContainsString('<a href="/modules/relical/index.php/index/destination-add" class="btn action" id="relical-step-add-destination">Add a destination</a>', $one);
        self::assertStringContainsString('<span class="relical-pill relical-pill-off">Not done</span>', $one);
        self::assertStringNotContainsString('relical-step-destinations-done', $one);

        $two = self::stepRow($html, 'relical-step-jobs');
        self::assertStringContainsString('<span class="relical-step-number">2</span>', $two);
        self::assertStringContainsString('<div class="relical-step-text">What is backed up and when. A new job opens with the usual settings: every subscription, every night, with one backup a day kept for 14 days, one a week for 8 weeks and one a month for 12 months.</div>', $two);
        // Overview's step 2 keeps its note (SCREENS-4 X15), 12 px after the button (X12).
        self::assertStringContainsString('<span class="relical-greyed"><span class="relical-button" aria-disabled="true" id="relical-step-add-job">Add a job</span> <span class="relical-not-available">Add a destination first</span></span>', $two);
        self::assertStringNotContainsString('<a ', $two, 'a disabled button links nowhere');
        self::assertStringContainsString('<span class="relical-pill relical-pill-off">Not done</span>', $two);

        $three = self::stepRow($html, 'relical-step-recovery');
        self::assertStringContainsString('<span class="relical-step-number">3</span>', $three);
        self::assertStringContainsString('<div class="relical-step-name">Recovery</div>', $three);
        self::assertStringContainsString('<div class="relical-step-text">A key you keep off this server, so that a lost server can be rebuilt on a new one.</div>', $three);
        self::assertStringContainsString('<div class="relical-step-action"><span class="relical-button" aria-disabled="true" id="relical-step-recovery-button">Set up recovery</span></div>', $three);
        self::assertStringNotContainsString('relical-not-available', $three, 'the pill says it once');
        self::assertStringContainsString('<span class="relical-pill relical-pill-off">Not available yet</span>', $three);

        self::assertMatchesRegularExpression('#<hr class="relical-rule">\s*<p id="relical-recover-lost">Is this a new server that replaces a lost one\? <span class="relical-greyed"><span class="relical-button" aria-disabled="true" id="relical-recover-lost-button">Recover a lost server</span> <span class="relical-not-available">Not available yet</span></span></p>\s*</div>#', $html);
        self::assertLessThan(strpos($html, 'id="relical-recover-lost"'), strpos($html, 'id="relical-step-recovery"'));

        self::assertStringNotContainsString('class="relical-tile', $html, 'no tiles');
        self::assertStringNotContainsString('Subscriptions</h3>', $html, 'no subscription list');
        self::assertStringNotContainsString('Run all jobs now', $html, 'no toolbar: nothing to run');
        self::assertStringNotContainsString('class="relical-toolbar"', $html);
        self::assertStringNotContainsString('<form', $html);
        self::assertStringNotContainsString('Add a destination, then a job.', $html);
        self::assertStringContainsString('<a href="/modules/relical/index.php/index/settings">' . Overview::SETTINGS_LINK . '</a>', $html);
        self::assertLessThan(strpos($html, Overview::SETTINGS_LINK), strpos($html, 'id="relical-recover-lost"'));
        self::assertStringContainsString('.relical-not-available', $html, 'the shared style is included');
        self::assertSame([], PageMarkup::duplicateIds($html));
        self::assertSame(0, preg_match('#<(a|span|button)[^>]*class="relical-button[^"]*"[^>]*>\s*</\1>#', $html), 'no button without text');
    }

    public function testOneDestinationAndNoJob(): void
    {
        $html = self::render(self::noJob([self::destination()]));

        $one = self::stepRow($html, 'relical-step-destinations');
        self::assertStringContainsString('<a href="/modules/relical/index.php/index/destination-add" class="relical-button" id="relical-step-add-destination">Add a destination</a>', $one, 'a plain button once done');
        self::assertStringContainsString('<span class="relical-pill relical-pill-ok">Done</span>', $one);
        self::assertStringContainsString('<div class="relical-muted" id="relical-step-destinations-done">Backup host, test OK 11 Nov 2026 09:00</div>', $one);

        $two = self::stepRow($html, 'relical-step-jobs');
        self::assertStringContainsString('<a href="/modules/relical/index.php/jobs/add" class="btn action" id="relical-step-add-job">Add a job</a>', $two);
        self::assertStringContainsString('<span class="relical-pill relical-pill-off">Not done</span>', $two);
        self::assertStringNotContainsString('relical-step-jobs-done', $two);
        self::assertStringNotContainsString('Add a destination first', $html);

        self::assertStringContainsString('id="relical-recover-lost"', $html);
        self::assertStringNotContainsString('class="relical-tile', $html);
        self::assertStringNotContainsString('class="relical-toolbar"', $html);
        self::assertStringNotContainsString('Subscriptions</h3>', $html);
        self::assertStringContainsString(Overview::SETTINGS_LINK, $html);
        self::assertSame([], PageMarkup::duplicateIds($html));
    }

    public function testADestinationWhoseLastTestFailed(): void
    {
        $failed = self::destination('d1', 'Backup host', ['time' => '2026-11-11T09:00:00Z', 'ok' => false, 'message' => 'The test failed.']);
        $html = self::render(self::noJob([$failed]));

        self::assertStringContainsString('<div class="relical-muted" id="relical-step-destinations-done">Backup host, test failed 11 Nov 2026 09:00</div>', $html);
        self::assertStringContainsString('<span class="relical-pill relical-pill-ok">Done</span>', self::stepRow($html, 'relical-step-destinations'));
    }

    public function testTwoDestinations(): void
    {
        $html = self::render(self::noJob([self::destination(), self::destination('d2', 'Second host')]));

        self::assertStringContainsString('<div class="relical-muted" id="relical-step-destinations-done">2 destinations</div>', $html);
    }

    public function testADestinationNameIsEscaped(): void
    {
        $html = self::render(self::noJob([self::destination('d1', 'Host & <b>one</b>')]));

        self::assertStringContainsString('Host &amp; &lt;b&gt;one&lt;/b&gt;, test OK', $html);
        self::assertStringNotContainsString('<b>one</b>', $html);
    }

    /** SCREENS-3.md 1c: both steps done, then the tile, the toolbar, the table and the link as built. */
    public function testADestinationAndAJob(): void
    {
        $html = self::render(self::vars());

        $one = self::stepRow($html, 'relical-step-destinations');
        $two = self::stepRow($html, 'relical-step-jobs');
        self::assertStringContainsString('<span class="relical-pill relical-pill-ok">Done</span>', $one);
        self::assertStringContainsString('<span class="relical-pill relical-pill-ok">Done</span>', $two);
        self::assertStringContainsString('<a href="/modules/relical/index.php/jobs/add" class="relical-button" id="relical-step-add-job">Add a job</a>', $two);
        self::assertStringContainsString('<div class="relical-muted" id="relical-step-jobs-done">Website backup</div>', $two);
        self::assertStringContainsString('<span class="relical-pill relical-pill-off">Not available yet</span>', self::stepRow($html, 'relical-step-recovery'));

        $setup = strpos($html, 'id="relical-setup"');
        $recover = strpos($html, 'id="relical-recover-lost"');
        $tile = strpos($html, 'class="relical-tile"');
        $toolbar = strpos($html, 'class="relical-toolbar"');
        $table = strpos($html, 'Subscriptions</h3>');
        $link = strpos($html, Overview::SETTINGS_LINK);
        foreach ([$setup, $recover, $tile, $toolbar, $table, $link] as $at) {
            self::assertIsInt($at);
        }
        self::assertTrue($setup < $recover && $recover < $tile && $tile < $toolbar && $toolbar < $table && $table < $link, 'block, recover line, tile, toolbar, table, link');
        self::assertSame([], PageMarkup::duplicateIds($html));
        self::assertSame([], PageMarkup::scriptsBeforeForm($html));
        self::assertSame(1, substr_count($html, '<form'), 'one form, the toolbar\'s');
    }

    public function testTwoJobsAreCounted(): void
    {
        $steps = Overview::setupSteps([self::destination()], [self::job('j1', 'A'), self::job('j2', 'B')], self::utc());
        $html = self::render(self::vars(['steps' => $steps]));

        self::assertStringContainsString('<div class="relical-muted" id="relical-step-jobs-done">2 jobs</div>', $html);
    }

    /** SCREENS-3.md 1b, last bullet: the destinations cannot be read, so the error stands where the block stood. */
    public function testADestinationsReadErrorReplacesOnlyTheBlock(): void
    {
        $html = self::render(self::vars(['steps' => [], 'destinationsError' => 'The destinations could not be read: busy']));

        self::assertStringContainsString('<p class="relical-error">The destinations could not be read: busy</p>', $html);
        self::assertStringNotContainsString('id="relical-setup"', $html);
        self::assertStringNotContainsString('class="relical-step', $html);
        self::assertStringNotContainsString('id="relical-recover-lost"', $html);
        self::assertStringContainsString('class="relical-tile"', $html);
        self::assertStringContainsString('id="relical-run-all-form"', $html);
        self::assertStringContainsString('Subscriptions</h3>', $html);
        self::assertStringContainsString(Overview::SETTINGS_LINK, $html);
        self::assertLessThan(strpos($html, 'class="relical-tile"'), strpos($html, 'The destinations could not be read'));

        $html = self::render(self::vars(['steps' => [], 'destinationsError' => 'The destinations could not be read: busy', 'hasJobs' => false, 'tile' => null, 'rows' => []]));
        self::assertStringContainsString('<p class="relical-error">The destinations could not be read: busy</p>', $html);
        self::assertStringNotContainsString('class="relical-tile', $html);
        self::assertStringContainsString(Overview::SETTINGS_LINK, $html);
    }

    /** The owner, 12 November 2026: no page says "Relical is installed", and the old two-step line is gone. */
    public function testNoPageSaysRelicalIsInstalled(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../plib', \FilesystemIterator::SKIP_DOTS));
        $found = [];
        foreach ($files as $file) {
            if (preg_match('/\.(php|phtml)$/', (string) $file) === 1) {
                $source = (string) file_get_contents((string) $file);
                if (str_contains($source, 'Relical is installed') || str_contains($source, 'Add a destination, then a job.')) {
                    $found[] = (string) $file;
                }
            }
        }
        self::assertSame([], $found);
        self::assertFalse(defined(Overview::class . '::NOTHING_SET_UP'));
    }

    public function testNormalShowsTheJobsTileAndTheSubscriptionsTable(): void
    {
        $html = self::render(self::vars());

        self::assertMatchesRegularExpression('#<div class="relical-tile">\s*<div class="relical-tile-title"><a href="/modules/relical/index.php/jobs/index">Jobs</a></div>\s*<div class="relical-tile-value">1 OK · 0 failed</div>\s*<div class="relical-tile-note">last run <span title="11 Nov 2026 02:00">today 02:00</span></div>#', $html);
        self::assertStringContainsString('Subscriptions</h3>', $html);
        self::assertMatchesRegularExpression('#<tr><th>Subscription</th><th>Last backup</th><th>Jobs</th><th></th></tr>#', $html);
        self::assertMatchesRegularExpression('#<div class="relical-list">\s*<table id="relical-subscriptions-table" class="relical-table">#', $html);
        self::assertMatchesRegularExpression('#<td class="relical-nowrap">example.test</td>\s*<td><span class="relical-nowrap"><span class="relical-pill relical-pill-ok">OK</span> today 02:00</span></td>\s*<td class="relical-nowrap">Website backup</td>\s*<td><a href="/modules/relical/index.php/restore/index\?dom_id=3">Restore</a></td>#', $html);
        self::assertStringContainsString('1 item total', $html);
        self::assertStringContainsString('<a href="/modules/relical/index.php/index/settings">' . Overview::SETTINGS_LINK . '</a>', $html);
    }

    /**
     * The toolbar (CONTENT s-overview item 3, Normal only): Run all jobs
     * now, primary, its own form posting the forgery token to jobs/run-all,
     * its text in the markup; Held list is not built in this slice. It
     * stands after the Jobs tile and before the Subscriptions heading.
     */
    public function testNormalHasRunAllJobsNowPostingPlesksToken(): void
    {
        $html = self::render(self::vars());

        self::assertSame(1, preg_match('#<div class="relical-toolbar">\s*<form method="post" action="/modules/relical/index.php/jobs/run-all" id="relical-run-all-form" class="relical-run-now">\s*<input type="hidden" name="forgery_protection_token" value="' . PageMarkup::TOKEN . '">\s*<input type="hidden" name="return" value="overview">\s*<button type="submit" class="btn action" id="relical-run-all">Run all jobs now</button>\s*</form>\s*</div>#', $html));
        self::assertSame(1, substr_count($html, 'name="return"'), 'one return field, inside the form (SCREENS-3.md 8a)');
        self::assertSame(1, substr_count($html, 'Run all jobs now'));
        self::assertStringNotContainsString('Held list', $html);
        self::assertLessThan(strpos($html, 'id="relical-run-all-form"'), strpos($html, 'class="relical-tile"'));
        self::assertLessThan(strpos($html, 'Subscriptions</h3>'), strpos($html, 'id="relical-run-all-form"'));

        // The page draws no Plesk form: the form that gives the token is only read.
        self::assertStringNotContainsString('btn-send', $html);
        self::assertStringNotContainsString('id="plesk-form"', $html);
        self::assertSame([], PageMarkup::duplicateIds($html));
        self::assertSame([], PageMarkup::scriptsBeforeForm($html));
        self::assertSame(1, substr_count($html, '<form'), 'one form, the toolbar\'s');
    }

    /** Where Plesk's form gave no token, the page's script fills it from the page, after the toolbar. */
    public function testRunAllJobsNowTakesThePagesTokenWhereTheFormHadNone(): void
    {
        $html = self::render(self::vars(['tokenForm' => '<form></form>']));

        self::assertStringContainsString('<input type="hidden" name="forgery_protection_token" value="">', $html);
        $script = PageMarkup::script($html, 'relical-run-all-form');
        self::assertStringContainsString('document.querySelector(\'meta[name="forgery_protection_token"]\')', $script);
        self::assertStringContainsString("document.querySelectorAll('#relical-run-all-form input[name=\"forgery_protection_token\"]')", $script);
    }

    /** With two jobs, one off: the tile counts each and notes the off one, the Subscriptions row names both, the off one with ", off" (SCREENS-4 8a); the toolbar is there. */
    public function testNormalWithTwoJobs(): void
    {
        $records = [self::job('j1', 'Hourly sites'), BackupJobRules::switched(self::job('j2', 'Site archive'), false, 'admin', self::NOW)];
        $results = self::results([
            ['job' => 'j1', 'ok' => true, 'failed' => 0, 'last_run' => '2026-11-11T11:00:00Z', 'last_success' => '2026-11-11T11:00:00Z', 'warning' => '', 'rows' => [self::row('files', true, '2026-11-11T11:00:00Z')]],
            ['job' => 'j2', 'ok' => false, 'failed' => 1, 'last_run' => '2026-11-11T01:00:00Z', 'last_success' => null, 'warning' => 'no good backup yet', 'rows' => [self::row('files', false, '2026-11-11T01:00:00Z')]],
        ]);
        $html = self::render(self::vars([
            'tile' => Overview::jobsTile($records, $results, self::utc(), self::now(), ['j1']),
            'rows' => Overview::subscriptionRows([['id' => 3, 'name' => 'example.test']], $records, $results, [self::class, 'restoreUrl'], self::utc(), self::now()),
        ]));

        self::assertStringContainsString('<div class="relical-tile-value">0 OK · 1 failed</div>', $html);
        self::assertStringContainsString('<div class="relical-tile-note">1 running · 1 off · last run <span title="11 Nov 2026 11:00">today 11:00</span></div>', $html);
        self::assertMatchesRegularExpression('#<td class="relical-nowrap">example.test</td>\s*<td><span class="relical-nowrap"><span class="relical-pill relical-pill-ok">OK</span> today 11:00</span></td>\s*<td class="relical-nowrap">Hourly sites, Site archive, off</td>#', $html, 'the off job still covers the subscription, named as off');
        self::assertStringContainsString('id="relical-run-all"', $html);
        self::assertSame([], PageMarkup::duplicateIds($html));
    }

    public function testNormalWithNoRunYetAndWarnings(): void
    {
        $results = self::results([
            ['job' => 'j1', 'ok' => true, 'failed' => 0, 'last_run' => '2026-11-01T01:00:00Z', 'last_success' => '2026-11-01T01:00:00Z', 'warning' => 'older', 'rows' => []],
        ]);
        $html = self::render(self::vars(['tile' => Overview::jobsTile([self::job()], $results, self::utc(), self::now())]));
        self::assertStringContainsString('<div class="relical-tile-note">1 warning · last run <span title="1 Nov 2026 01:00">Sun 1 Nov 01:00</span></div>', $html);

        $html = self::render(self::vars(['tile' => Overview::jobsTile([self::job()], self::results([]), self::utc(), self::now())]));
        self::assertStringContainsString('<div class="relical-tile-note">no run yet</div>', $html);
    }

    public function testNormalSaysWhatCouldNotBeRead(): void
    {
        $html = self::render(self::vars([
            'tile' => Overview::jobsTile([self::job()], BackupJobsView::results(-1, '', true), self::utc(), self::now()),
            'resultsMessage' => 'The results of the job runs could not be read: the report did not finish in time.',
            'subscriptionsError' => 'The subscriptions could not be read: Plesk is busy',
            'rows' => [],
        ]));

        self::assertStringContainsString('<div class="relical-tile-value relical-muted">The results of the job runs could not be read: the report did not finish in time.</div>', $html);
        self::assertStringContainsString('<p class="relical-error">The subscriptions could not be read: Plesk is busy</p>', $html);
        self::assertStringContainsString(Overview::SETTINGS_LINK, $html);
    }

    public function testAJobsReadErrorStillLinksTheSettingsPage(): void
    {
        $html = self::render(self::vars(['error' => 'The jobs could not be read: busy', 'steps' => [], 'hasJobs' => false, 'tile' => null, 'rows' => []]));

        self::assertStringContainsString('<p class="relical-error">The jobs could not be read: busy</p>', $html);
        self::assertStringNotContainsString('id="relical-setup"', $html);
        self::assertStringNotContainsString('id="relical-recover-lost"', $html);
        self::assertStringNotContainsString('class="relical-tile', $html);
        self::assertStringNotContainsString('Run all jobs now', $html);
        self::assertStringContainsString('<a href="/modules/relical/index.php/index/settings">' . Overview::SETTINGS_LINK . '</a>', $html);
    }

    public function testThePageEscapesNames(): void
    {
        // A job name holds no "<" or ">" (BackupJobRules); the page escapes it all the same.
        $job = array_replace(self::job('j1', 'Sites & more'), ['name' => 'Sites & <b>more</b>']);
        $rows = Overview::subscriptionRows([['id' => 3, 'name' => 'example.test']], [$job], self::fixtureResults(), [self::class, 'restoreUrl'], self::utc(), self::now());
        $html = self::render(self::vars(['rows' => $rows]));

        self::assertStringContainsString('Sites &amp; &lt;b&gt;more&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<b>more</b>', $html);
    }

    public function testTheOverviewNamesNoProviderOrBillingSystem(): void
    {
        $text = (string) file_get_contents(self::VIEW) . implode("\n", [Overview::SETTINGS_LINK, Overview::SETUP_HEADING, Overview::STEP_DESTINATIONS_TEXT, Overview::STEP_JOBS_TEXT, Overview::STEP_RECOVERY_TEXT, Overview::RECOVER_QUESTION, Overview::RECOVER_LOST]);

        foreach (['Storage Box', 'Hetzner', 'WHMCS', 'billing'] as $name) {
            self::assertStringNotContainsStringIgnoringCase($name, $text);
        }
    }
}
