<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use DateTimeImmutable;
use Noiz\Relical\BackupJobRefused;
use Noiz\Relical\BackupJobRules;
use Noiz\Relical\BackupJobsView;
use Noiz\Relical\Command;
use PHPUnit\Framework\TestCase;

/**
 * Run this job and Keep as SCREENS-3 6e, 6g, 7b, 7c and 8c draw them: the
 * five Runs choices and what each saves, the Keep sentences and the hidden
 * rows, the Next runs line and the result line from the core's
 * `next-runs` (jobs/next-runs), the saved Keep and the Keeps cell.
 */
final class JobsRunsKeepTest extends TestCase
{
    private const NOW = '2026-11-12T10:20:00Z';
    private const DESTINATIONS = ['d1' => 'Backup server'];

    /** The fields as $fields open them, with $changes; null for a field the post leaves out. */
    private static function post(array $fields, array $changes = []): callable
    {
        $values = array_merge(array_column($fields, 'value', 'name'), $changes);

        return static fn (string $element): mixed => $values[$element] ?? null;
    }

    private static function blank(): array
    {
        return BackupJobsView::addFields(self::DESTINATIONS);
    }

    /** @param list<list<string>> $calls */
    private static function jobsPhp(array &$calls): callable
    {
        return static function (array $args) use (&$calls): array {
            $calls[] = $args;
            $data = ['ok' => true, 'message' => '', 'record' => ['id' => 'j1', 'name' => 'Daily backup']];

            return ['code' => 0, 'data' => $data, 'stdout' => (string) json_encode($data), 'stderr' => '', 'timed_out' => false];
        };
    }

    /** jobs.php set as root decides it: BackupJobRules::changed() on $record, its refusal under its field. */
    private static function jobsPhpSet(array $record, array &$calls): callable
    {
        return static function (array $args) use ($record, &$calls): array {
            $calls[] = $args;
            $payload = BackupJobRules::setPayload($args[3]);
            try {
                $changed = BackupJobRules::changed($record, $payload['name'], $payload['runs'], $payload['leave_out_logs'], 'admin', self::NOW);
                $data = ['ok' => true, 'message' => '', 'record' => $changed];
            } catch (BackupJobRefused $e) {
                $data = ['ok' => false, 'message' => 'Not saved.', 'errors' => $e->errors];
            }

            return ['code' => 0, 'data' => $data, 'stdout' => (string) json_encode($data), 'stderr' => '', 'timed_out' => false];
        };
    }

    /**
     * A cli.php that records each call and answers as `relical next-runs`
     * would: three slots and, with --keep, kept and oldest_hours.
     *
     * @param list<string> $slotsLocal
     */
    private static function cli(array &$calls, array $slotsLocal, ?int $kept = null, ?int $oldest = null, int $code = 0): callable
    {
        return static function (array $args) use (&$calls, $slotsLocal, $kept, $oldest, $code): array {
            $calls[] = $args;
            if ($code !== 0) {
                return ['code' => $code, 'data' => ['error' => 'refused: next-runs --runs: runs: every is not one of the forms'], 'stdout' => '', 'stderr' => '', 'timed_out' => false];
            }
            $keep = in_array('--keep', $args, true);
            $data = [
                'slots' => array_map(static fn (string $s): string => (new DateTimeImmutable($s))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'), $slotsLocal),
                'slots_local' => $slotsLocal,
                'kept' => $keep ? $kept : null,
                'oldest_hours' => $keep ? $oldest : null,
            ];

            return ['code' => 0, 'data' => $data, 'stdout' => (string) json_encode($data), 'stderr' => '', 'timed_out' => false];
        };
    }

    private static function record(array $runs, array $keep, bool $everything = false): array
    {
        return BackupJobRules::create('j1', BackupJobRules::values([
            'name' => 'Daily backup', 'sources' => ['files', 'db'], 'leave_out_logs' => true, 'destination' => 'd1',
            'runs' => $runs, 'keep' => $keep + ['everything' => $everything],
        ], ['d1']), 'admin', self::NOW);
    }

    private static function runs(string $every, array $fields = []): array
    {
        return BackupJobRules::runs($fields + ['every' => $every, 'hours' => 0, 'minute' => 0, 'at' => '', 'weekday' => '', 'month_day' => '']);
    }

    private static function keep(int $hourly, int $daily, int $weekly, int $monthly, int $yearly, int $last): array
    {
        return ['hourly' => $hourly, 'daily' => $daily, 'weekly' => $weekly, 'monthly' => $monthly, 'yearly' => $yearly, 'last' => $last];
    }

    // ----- (2) Runs -----

    public function testTheRunsSelectOffersTheFiveChoicesInTheDrawingsOrder(): void
    {
        $fields = array_column(self::blank(), null, 'name');
        self::assertSame(['daily' => 'Daily', 'hours' => 'Hourly', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'none' => 'Only when I press Run now'], $fields['job_runs_every']['options']);
        self::assertSame('daily', $fields['job_runs_every']['value']);
        self::assertSame(['1', '2', '3', '4', '6', '8', '12'], array_map('strval', array_keys($fields['job_runs_hours']['options'])));
        self::assertSame('6', $fields['job_runs_hours']['value']);
        self::assertSame(['0' => '00', '15' => '15', '30' => '30', '45' => '45'], $fields['job_runs_minute']['options']);
        self::assertSame('select', $fields['job_runs_minute']['type']);
        self::assertSame(['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'], array_keys($fields['job_runs_weekday']['options']));
        self::assertSame('Sunday', $fields['job_runs_weekday']['options']['sunday']);
        self::assertSame('sunday', $fields['job_runs_weekday']['value']);
        self::assertSame('the last day', $fields['job_runs_month_day']['options']['last']);
        self::assertSame('1', $fields['job_runs_month_day']['value']);
        self::assertCount(29, $fields['job_runs_month_day']['options']);
        self::assertSame(array_map(static fn (int $h): string => sprintf('%02d', $h), range(0, 23)), array_map('strval', array_keys($fields['job_runs_at_hour']['options'])));
        self::assertSame('01', $fields['job_runs_at_hour']['value']);
        self::assertSame(['00' => '00', '15' => '15', '30' => '30', '45' => '45'], $fields['job_runs_at_minute']['options']);
        self::assertSame('00', $fields['job_runs_at_minute']['value']);
        self::assertArrayNotHasKey('job_runs_at', $fields);
        // The words before each field (6e).
        self::assertSame(['every', 'hours at minute', 'on', 'on day', 'at', ':'], [
            $fields['job_runs_hours']['label'], $fields['job_runs_minute']['label'], $fields['job_runs_weekday']['label'],
            $fields['job_runs_month_day']['label'], $fields['job_runs_at_hour']['label'], $fields['job_runs_at_minute']['label'],
        ]);
    }

    public function testEachChoiceSavesTheCoresRuns(): void
    {
        foreach ([
            [['job_runs_every' => 'daily', 'job_runs_at_hour' => '03', 'job_runs_at_minute' => '30'], self::runs('daily', ['at' => '03:30'])],
            [['job_runs_every' => 'hours', 'job_runs_hours' => '4', 'job_runs_minute' => '45'], self::runs('hours', ['hours' => 4, 'minute' => 45])],
            [['job_runs_every' => 'weekly'], self::runs('weekly', ['at' => '01:00', 'weekday' => 'sunday'])],
            [['job_runs_every' => 'monthly', 'job_runs_month_day' => '28'], self::runs('monthly', ['at' => '01:00', 'month_day' => '28'])],
            [['job_runs_every' => 'monthly', 'job_runs_month_day' => 'last', 'job_runs_at_hour' => '23', 'job_runs_at_minute' => '45'], self::runs('monthly', ['at' => '23:45', 'month_day' => 'last'])],
        ] as [$changes, $want]) {
            $calls = [];
            $outcome = BackupJobsView::saveNew(self::post(self::blank(), $changes), ['d1'], 'admin', self::jobsPhp($calls));
            self::assertTrue($outcome['stored'], json_encode($changes) . ' ' . json_encode($outcome));
            self::assertSame($want, BackupJobRules::addPayload($calls[0][2])['runs'], (string) json_encode($changes));
        }
    }

    public function testOnlyWhenIPressRunNowOnAddAJobSavesRunsNullWithNoRunsSince(): void
    {
        $calls = [];
        $outcome = BackupJobsView::saveNew(self::post(self::blank(), ['job_runs_every' => 'none']), ['d1'], 'admin', self::jobsPhp($calls));
        self::assertTrue($outcome['stored']);
        $payload = BackupJobRules::addPayload($calls[0][2]);
        self::assertNull($payload['runs']);
        $stored = BackupJobRules::create('j9', BackupJobRules::values($payload, ['d1']), 'admin', self::NOW);
        self::assertNull($stored['runs']);
        self::assertNull($stored['runs_since']);
        self::assertArrayNotHasKey('runs_since', json_decode(BackupJobRules::encode($stored), true), 'the record holds no runs_since');
    }

    public function testASavedMinuteNotOnAQuarterHourIsOneMoreOptionAndSavesUnchanged(): void
    {
        $record = self::record(self::runs('hours', ['hours' => 2, 'minute' => 7]), BackupJobRules::DEFAULT_KEEP);
        $fields = array_column(BackupJobsView::jobFields($record), null, 'name');
        self::assertSame(['0' => '00', '7' => '07', '15' => '15', '30' => '30', '45' => '45'], $fields['job_runs_minute']['options']);
        self::assertSame('7', $fields['job_runs_minute']['value']);

        $daily = self::record(self::runs('daily', ['at' => '02:10']), BackupJobRules::DEFAULT_KEEP);
        $fields = array_column(BackupJobsView::jobFields($daily), null, 'name');
        self::assertSame(['00' => '00', '10' => '10', '15' => '15', '30' => '30', '45' => '45'], $fields['job_runs_at_minute']['options']);
        self::assertSame(['02', '10'], [$fields['job_runs_at_hour']['value'], $fields['job_runs_at_minute']['value']]);

        foreach ([[$record, BackupJobsView::jobFields($record)], [$daily, BackupJobsView::jobFields($daily)]] as [$saved, $jobFields]) {
            $calls = [];
            $outcome = BackupJobsView::saveJob(self::post($jobFields), $saved, 'admin', self::jobsPhp($calls));
            self::assertTrue($outcome['stored']);
            self::assertSame($saved['runs'], BackupJobRules::setPayload($calls[0][3])['runs']);
        }

        // A posted minute that is no quarter hour is added too, so a refused post shows it as typed.
        $posted = array_column(BackupJobsView::withPostedMinutes(self::blank(), ['job_runs_minute' => '7', 'job_runs_at_minute' => '59']), null, 'name');
        self::assertSame('07', $posted['job_runs_minute']['options']['7']);
        self::assertSame('59', $posted['job_runs_at_minute']['options']['59']);
        $none = array_column(BackupJobsView::withPostedMinutes(self::blank(), ['job_runs_minute' => '60', 'job_runs_at_minute' => 'x']), null, 'name');
        self::assertSame(['0', '15', '30', '45'], array_map('strval', array_keys($none['job_runs_minute']['options'])));
        self::assertSame(['00', '15', '30', '45'], array_map('strval', array_keys($none['job_runs_at_minute']['options'])));
    }

    /** Switching the choice keeps each field's value: the fields a choice does not use keep theirs. */
    public function testEachFieldKeepsItsValueAcrossChoices(): void
    {
        $weekly = self::record(self::runs('weekly', ['at' => '03:15', 'weekday' => 'friday']), BackupJobRules::DEFAULT_KEEP);
        $fields = array_column(BackupJobsView::jobFields($weekly), 'value', 'name');
        self::assertSame(['weekly', '6', '0', 'friday', '1', '03', '15'], [
            $fields['job_runs_every'], $fields['job_runs_hours'], $fields['job_runs_minute'], $fields['job_runs_weekday'],
            $fields['job_runs_month_day'], $fields['job_runs_at_hour'], $fields['job_runs_at_minute'],
        ]);
        self::assertSame(BackupJobsView::RUNS_SHOWS, BackupJobsView::runsScript()['shows']);
        self::assertSame(['job_runs_at_hour', 'job_runs_at_minute'], BackupJobsView::RUNS_SHOWS['daily']);
        self::assertSame(['job_runs_hours', 'job_runs_minute'], BackupJobsView::RUNS_SHOWS['hours']);
        self::assertSame([], BackupJobsView::RUNS_SHOWS['none']);
    }

    public function testASavedJobMayBeChangedToRunNowOnly(): void
    {
        $record = self::record(BackupJobRules::DEFAULT_RUNS, BackupJobRules::DEFAULT_KEEP);
        $fields = array_column(BackupJobsView::jobFields($record), null, 'name');
        self::assertSame('Only when I press Run now', $fields['job_runs_every']['options']['none']);
        $calls = [];
        $outcome = BackupJobsView::saveJob(self::post(BackupJobsView::jobFields($record), ['job_runs_every' => 'none']), $record, 'admin', self::jobsPhpSet($record, $calls));
        self::assertTrue($outcome['stored']);
        self::assertNull(BackupJobRules::setPayload($calls[0][3])['runs']);
    }

    /** A job saved without Runs (release 1) opens on "Only when I press Run now", on its page and in Duplicate. */
    public function testAJobWithoutRunsOpensOnRunNowOnly(): void
    {
        $record = self::record(BackupJobRules::DEFAULT_RUNS, BackupJobRules::DEFAULT_KEEP);
        $record['runs'] = null;
        self::assertSame('none', array_column(BackupJobsView::jobFields($record), 'value', 'name')['job_runs_every']);
        self::assertSame('none', array_column(BackupJobsView::addFields(self::DESTINATIONS, $record), 'value', 'name')['job_runs_every']);
    }

    public function testATimeOrMinuteNoSelectOffersIsRefusedUnderItsSelect(): void
    {
        foreach ([
            [['job_runs_every' => 'daily', 'job_runs_at_hour' => '24'], ['job_runs_at_hour' => 'Use a time from 00:00 to 23:59, as HH:MM.']],
            [['job_runs_every' => 'weekly', 'job_runs_at_minute' => '60'], ['job_runs_at_hour' => 'Use a time from 00:00 to 23:59, as HH:MM.']],
            [['job_runs_every' => 'hours', 'job_runs_minute' => '60'], ['job_runs_minute' => 'Use a minute from 0 to 59.']],
            [['job_runs_every' => 'yearly'], ['job_runs_every' => 'Runs every must be one of hours, daily, weekly, monthly.']],
        ] as [$changes, $want]) {
            $calls = [];
            $outcome = BackupJobsView::saveNew(self::post(self::blank(), $changes), ['d1'], 'admin', self::jobsPhp($calls));
            self::assertFalse($outcome['stored']);
            self::assertSame($want, array_intersect_key($outcome['errors'], $want), (string) json_encode($changes));
            self::assertSame([], $calls);
        }
    }

    // ----- (3) J5 -----

    public function testARefusedJ5SaveStandsUnderTheRunsSelectAndStoresNothing(): void
    {
        $record = self::record(BackupJobRules::DEFAULT_RUNS, BackupJobRules::DEFAULT_KEEP);
        $calls = [];
        $outcome = BackupJobsView::saveJob(self::post(BackupJobsView::jobFields($record), ['job_runs_every' => 'hours']), $record, 'admin', self::jobsPhpSet($record, $calls));
        self::assertFalse($outcome['stored']);
        self::assertSame(['job_runs_every' => BackupJobRules::HOURLY_NOT_KEPT], $outcome['errors']);
        self::assertSame(['job_runs_every' => BackupJobRules::HOURLY_NOT_KEPT], BackupJobsView::errorElements(['runs' => BackupJobRules::HOURLY_NOT_KEPT], []));
        self::assertCount(1, $calls);

        // Weekly is stored (7c).
        $calls = [];
        self::assertTrue(BackupJobsView::saveJob(self::post(BackupJobsView::jobFields($record), ['job_runs_every' => 'weekly']), $record, 'admin', self::jobsPhpSet($record, $calls))['stored']);

        // The page's script gets the saved every, Keep every backup and the hours count for its hint.
        $config = BackupJobsView::jobScript($record);
        self::assertSame(['every' => 'daily', 'everything' => false, 'hourly' => 0, 'message' => BackupJobRules::HOURLY_NOT_KEPT], $config['j5']);
    }

    // ----- (4) hidden rows -----

    public function testAnUnpostedHoursYearsOrNewestCountReadsZero(): void
    {
        $fields = self::blank();
        $values = array_column($fields, 'value', 'name');
        unset($values['job_keep_hourly'], $values['job_keep_yearly'], $values['job_keep_last']);
        $value = static fn (string $element): mixed => $values[$element] ?? null;
        $posted = BackupJobsView::posted($value, BackupJobRules::DEFAULT_RUNS, false);
        self::assertSame(['hourly' => 0, 'daily' => '14', 'weekly' => '8', 'monthly' => '12', 'yearly' => 0, 'last' => 0, 'everything' => false], $posted['keep']);
        self::assertSame([], BackupJobRules::errors($posted, ['d1']));

        // Years are sent between months and newest, as the record takes them.
        $calls = [];
        self::assertTrue(BackupJobsView::saveNew(self::post($fields, ['job_keep_yearly' => '2']), ['d1'], 'admin', self::jobsPhp($calls))['stored']);
        self::assertSame(['hourly', 'daily', 'weekly', 'monthly', 'yearly', 'last', 'everything'], array_keys(json_decode($calls[0][2], true)['keep']));
        self::assertSame(2, BackupJobRules::values(BackupJobRules::addPayload($calls[0][2]), ['d1'])['keep']['yearly']);

        // Only those three: an unposted days, weeks or months box is
        // refused, never read as 0 (which would keep fewer backups).
        foreach (['job_keep_daily', 'job_keep_weekly', 'job_keep_monthly'] as $element) {
            $values = array_column($fields, 'value', 'name');
            unset($values[$element]);
            $value = static fn (string $name): mixed => $values[$name] ?? null;
            $calls = [];
            $outcome = BackupJobsView::saveNew($value, ['d1'], 'admin', self::jobsPhp($calls));
            self::assertFalse($outcome['stored'], $element);
            self::assertSame('Use a whole number from 0 to 999.', $outcome['errors'][$element] ?? null, $element);
            self::assertSame([], $calls, $element);
        }
    }

    public function testAPostedEmptyBoxIsRefused(): void
    {
        foreach (['job_keep_hourly', 'job_keep_daily', 'job_keep_yearly', 'job_keep_last'] as $element) {
            $calls = [];
            $outcome = BackupJobsView::saveNew(self::post(self::blank(), [$element => '']), ['d1'], 'admin', self::jobsPhp($calls));
            self::assertFalse($outcome['stored'], $element);
            self::assertSame('Use a whole number from 0 to 999.', $outcome['errors'][$element] ?? null, $element);
            self::assertSame([], $calls);
        }
    }

    /**
     * Keep every backup greys the six boxes, so a post leaves them out and
     * Plesk's form reads them as empty: a refused Save (an empty name)
     * comes back with each left-out box at the value the page opened with,
     * so choosing "Keep these" again shows the usual counts. A box the
     * post carries keeps what was posted; with "Keep these" nothing is
     * refilled (a left-out box is refused under itself).
     */
    public function testKeepEveryBackupComesBackWithTheOpeningCounts(): void
    {
        $fields = self::blank();
        $post = array_column($fields, 'value', 'name');
        $post['job_keep_mode'] = 'everything';
        $post['job_name'] = '';
        foreach (BackupJobsView::KEEP_ELEMENTS as $element) {
            unset($post[$element]);
        }
        $post['job_keep_weekly'] = '5';
        self::assertSame(
            ['job_keep_hourly' => '0', 'job_keep_daily' => '14', 'job_keep_monthly' => '12', 'job_keep_yearly' => '0', 'job_keep_last' => '0'],
            BackupJobsView::unpostedKeep($fields, $post)
        );

        $from = self::record(BackupJobRules::DEFAULT_RUNS, self::keep(24, 7, 0, 0, 2, 3));
        $fields = BackupJobsView::addFields(self::DESTINATIONS, $from);
        $post = ['job_keep_mode' => 'everything'];
        self::assertSame(
            ['job_keep_hourly' => '24', 'job_keep_daily' => '7', 'job_keep_weekly' => '0', 'job_keep_monthly' => '0', 'job_keep_yearly' => '2', 'job_keep_last' => '3'],
            BackupJobsView::unpostedKeep($fields, $post)
        );

        self::assertSame([], BackupJobsView::unpostedKeep($fields, ['job_keep_mode' => 'table']));
        self::assertSame([], BackupJobsView::unpostedKeep($fields, []));
        self::assertSame([], BackupJobsView::unpostedKeep(BackupJobsView::jobFields($from), ['job_keep_mode' => 'everything']), "a saved job's page has no Keep boxes");
    }

    public function testKeepEveryBackupStoresEveryCountZeroWhateverIsPosted(): void
    {
        $calls = [];
        $outcome = BackupJobsView::saveNew(self::post(self::blank(), ['job_keep_mode' => 'everything', 'job_keep_daily' => 'x', 'job_keep_yearly' => '', 'job_keep_last' => null]), ['d1'], 'admin', self::jobsPhp($calls));
        self::assertTrue($outcome['stored']);
        self::assertSame(['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0, 'last' => 0, 'everything' => true], BackupJobRules::addPayload($calls[0][2])['keep']);
    }

    // ----- (5) next-runs -----

    public function testNextRunsAsksTheCoreWithExactlyItsArgumentsBuiltFromThePost(): void
    {
        $calls = [];
        $cli = self::cli($calls, ['2026-11-13T01:00:00+00:00', '2026-11-14T01:00:00+00:00', '2026-11-15T01:00:00+00:00'], 29, 7608);
        $reply = BackupJobsView::nextRuns(true, self::post(self::blank(), ['seq' => '4']), static fn (string $id): ?array => null, $cli, new DateTimeImmutable(self::NOW));

        $want = [
            'next-runs',
            '--runs', '{"every":"daily","hours":0,"minute":0,"at":"01:00","weekday":"","month_day":""}',
            '--keep', '{"hourly":0,"daily":14,"weekly":8,"monthly":12,"yearly":0,"last":0,"everything":false}',
        ];
        self::assertSame([$want], $calls);
        self::assertSame($want, Command::scriptArgs('cli.php', $want), 'cli.php takes them');
        self::assertSame([
            'ok' => true, 'seq' => 4,
            'slots' => ['Fri 13 Nov 01:00', 'Sat 14 Nov 01:00', 'Sun 15 Nov 01:00'],
            'kept' => 29, 'oldest_hours' => 7608,
            'next_runs' => 'Next runs: Fri 13 Nov 01:00 · Sat 14 Nov 01:00 · Sun 15 Nov 01:00.',
            'never' => false,
            'result' => 'After a year of daily runs this keeps 29 backups; the oldest is about 10 months old. The newest backup always stays.',
        ], $reply);
    }

    public function testNextRunsWithoutAValidTokenRunsNothing(): void
    {
        $calls = [];
        $reply = BackupJobsView::nextRuns(false, self::post(self::blank(), ['seq' => '2']), static function (string $id): ?array {
            throw new \LogicException('nothing is read');
        }, self::cli($calls, []), new DateTimeImmutable(self::NOW));
        self::assertSame([], $calls);
        self::assertFalse($reply['ok']);
        self::assertSame(2, $reply['seq']);
    }

    /** On a saved job's page the Keep is the saved one, read through jobs.php get, and the call is the same as on Add a job. */
    public function testNextRunsOnASavedJobsPageSendsTheSavedKeep(): void
    {
        $record = self::record(BackupJobRules::DEFAULT_RUNS, self::keep(0, 7, 0, 0, 0, 0));
        $calls = [];
        $read = [];
        $cli = self::cli($calls, ['2026-11-13T01:00:00+00:00', '2026-11-14T01:00:00+00:00', '2026-11-15T01:00:00+00:00'], 7, 144);
        $post = self::post(BackupJobsView::jobFields($record), ['job_id' => 'j1', 'seq' => '1', 'job_keep_daily' => '999']);
        $reply = BackupJobsView::nextRuns(true, $post, static function (string $id) use ($record, &$read): ?array {
            $read[] = $id;
            return $record;
        }, $cli, new DateTimeImmutable(self::NOW));
        self::assertSame(['j1'], $read);
        self::assertSame('--keep', $calls[0][3]);
        self::assertSame('{"hourly":0,"daily":7,"weekly":0,"monthly":0,"yearly":0,"last":0,"everything":false}', $calls[0][4]);
        self::assertSame('After a year of daily runs this keeps 7 backups; the oldest is 6 days old. The newest backup always stays.', $reply['result']);

        // (8) The year ends at the first slot after now on both pages: the same call as on Add a job.
        $addCalls = [];
        BackupJobsView::nextRuns(true, self::post(self::blank(), ['job_keep_daily' => '7', 'job_keep_weekly' => '0', 'job_keep_monthly' => '0']), static fn (string $id): ?array => null, self::cli($addCalls, ['2026-11-13T01:00:00+00:00', '2026-11-14T01:00:00+00:00', '2026-11-15T01:00:00+00:00'], 7, 144), new DateTimeImmutable(self::NOW));
        self::assertSame($addCalls, $calls);

        // A job that cannot be read gives the failure lines and runs nothing.
        $none = [];
        $reply = BackupJobsView::nextRuns(true, $post, static fn (string $id): ?array => null, self::cli($none, []), new DateTimeImmutable(self::NOW));
        self::assertSame([], $none);
        self::assertFalse($reply['ok']);
    }

    public function testTheSlotsAreWordedInTheListForm(): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $calls = [];
        $hourly = self::cli($calls, ['2026-11-12T12:00:00+00:00', '2026-11-12T18:00:00+00:00', '2026-11-13T00:00:00+00:00']);
        $reply = BackupJobsView::nextRuns(true, self::post(self::blank(), ['job_runs_every' => 'hours', 'job_keep_mode' => 'everything']), static fn (string $id): ?array => null, $hourly, $now);
        self::assertSame(['today 12:00', 'today 18:00', 'Fri 13 Nov 00:00'], $reply['slots']);
        self::assertSame('Next runs: today 12:00 · today 18:00 · Fri 13 Nov 00:00.', $reply['next_runs']);
        self::assertSame(['next-runs', '--runs', '{"every":"hours","hours":6,"minute":0,"at":"","weekday":"","month_day":""}'], $calls[0], 'Keep every backup sends no Keep');

        $monthly = self::cli($calls, ['2026-12-01T01:00:00+00:00', '2027-01-01T01:00:00+00:00', '2027-02-01T01:00:00+00:00'], 12, 8016);
        self::assertSame('Next runs: Tue 1 Dec 01:00 · Fri 1 Jan 2027 01:00 · Mon 1 Feb 2027 01:00.', BackupJobsView::nextRuns(true, self::post(self::blank(), ['job_runs_every' => 'monthly']), static fn (string $id): ?array => null, $monthly, $now)['next_runs']);

        // Each slot is read with the offset of its own slots_local, never in PHP's zone.
        $zone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            self::assertSame('Fri 13 Nov 01:00', BackupJobsView::listTime(new DateTimeImmutable('2026-11-13T01:00:00+01:00'), $now));
            // 00:30 at +01:00 on the 13th is 23:30 on the 12th in UTC: the
            // wall time and "today" are worked out in the slot's offset.
            self::assertSame('Fri 13 Nov 00:30', BackupJobsView::listTime(new DateTimeImmutable('2026-11-13T00:30:00+01:00'), new DateTimeImmutable('2026-11-12T22:50:00Z')));
            self::assertSame('today 00:30', BackupJobsView::listTime(new DateTimeImmutable('2026-11-13T00:30:00+01:00'), new DateTimeImmutable('2026-11-12T23:10:00Z')));
            self::assertSame('Fri 1 Jan 2027 01:00', BackupJobsView::listTime(new DateTimeImmutable('2027-01-01T01:00:00+00:00'), $now));
            $calls = [];
            $berlin = self::cli($calls, ['2026-11-13T01:00:00+01:00', '2026-11-14T01:00:00+01:00', '2026-11-15T01:00:00+01:00'], 29, 7608);
            self::assertSame(['Fri 13 Nov 01:00', 'Sat 14 Nov 01:00', 'Sun 15 Nov 01:00'], BackupJobsView::nextRuns(true, self::post(self::blank()), static fn (string $id): ?array => null, $berlin, $now)['slots']);
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function testAFailedCallGivesBothFailureLines(): void
    {
        $calls = [];
        $reply = BackupJobsView::nextRuns(true, self::post(self::blank(), ['seq' => '9']), static fn (string $id): ?array => null, self::cli($calls, [], null, null, 2), new DateTimeImmutable(self::NOW));
        self::assertFalse($reply['ok']);
        self::assertSame(9, $reply['seq']);
        self::assertSame('Next runs could not be worked out: next-runs --runs: runs: every is not one of the forms. The job still runs at the times chosen above.', $reply['next_runs']);
        self::assertSame('The number of backups kept could not be worked out now. The newest backup always stays.', $reply['result']);

        $timedOut = static fn (array $args): array => ['code' => -1, 'data' => null, 'stdout' => '', 'stderr' => '', 'timed_out' => true];
        $reply = BackupJobsView::forecast(self::post(self::blank()), null, $timedOut, new DateTimeImmutable(self::NOW));
        self::assertSame('Next runs could not be worked out: the server did not finish in time. The job still runs at the times chosen above.', $reply['next_runs']);
    }

    /**
     * An answer of next-runs that is not three ISO slots and, with --keep,
     * a whole kept of at least 1 and a whole oldest_hours of at least 0 is
     * never put into a line: both lines say it could not be worked out.
     *
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function malformedAnswers(): array
    {
        $slots = ['2026-11-13T01:00:00+00:00', '2026-11-14T01:00:00+00:00', '2026-11-15T01:00:00+00:00'];
        $good = ['slots_local' => $slots, 'kept' => 29, 'oldest_hours' => 7608];

        return [
            'kept missing' => [array_diff_key($good, ['kept' => true])],
            'kept a string' => [['kept' => '29'] + $good],
            'kept 0' => [['kept' => 0] + $good],
            'kept a float' => [['kept' => 29.0] + $good],
            'oldest_hours missing' => [array_diff_key($good, ['oldest_hours' => true])],
            'oldest_hours negative' => [['oldest_hours' => -5] + $good],
            'oldest_hours null' => [['oldest_hours' => null] + $good],
            'two slots' => [['slots_local' => array_slice($slots, 0, 2)] + $good],
            'four slots' => [['slots_local' => array_merge($slots, ['2026-11-16T01:00:00+00:00'])] + $good],
            'no slots' => [array_diff_key($good, ['slots_local' => true])],
            'slots keyed' => [['slots_local' => ['a' => $slots[0], 'b' => $slots[1], 'c' => $slots[2]]] + $good],
            'a slot not ISO' => [['slots_local' => [$slots[0], 'Sat 14 Nov 01:00', $slots[2]]] + $good],
            'a slot without its offset' => [['slots_local' => [$slots[0], '2026-11-14T01:00:00', $slots[2]]] + $good],
            'a slot not a string' => [['slots_local' => [$slots[0], 1763082000, $slots[2]]] + $good],
            'not an object' => [[]],
        ];
    }

    /** @dataProvider malformedAnswers */
    public function testAMalformedAnswerNeverGivesALine(array $data): void
    {
        $cli = static fn (array $args): array => ['code' => 0, 'data' => $data === [] ? null : $data, 'stdout' => (string) json_encode($data), 'stderr' => '', 'timed_out' => false];
        $reply = BackupJobsView::nextRuns(true, self::post(self::blank(), ['seq' => '3']), static fn (string $id): ?array => null, $cli, new DateTimeImmutable(self::NOW));
        self::assertSame([
            'ok' => false, 'seq' => 3,
            'message' => 'the answer of next-runs could not be read',
            'next_runs' => 'Next runs could not be worked out: the answer of next-runs could not be read. The job still runs at the times chosen above.',
            'never' => false,
            'result' => BackupJobsView::RESULT_FAILED,
        ], $reply);

        $forecast = BackupJobsView::forecast(self::post(self::blank()), null, $cli, new DateTimeImmutable(self::NOW));
        self::assertFalse($forecast['ok']);
        self::assertSame([], $forecast['slots']);
        self::assertNull($forecast['kept']);
        self::assertNull($forecast['oldest_hours']);
        self::assertSame(BackupJobsView::RESULT_FAILED, $forecast['result']);
    }

    /** Without --keep (Keep every backup) kept and oldest_hours are not read, and the three slots still must be right. */
    public function testWithoutKeepOnlyTheSlotsAreRead(): void
    {
        $slots = ['2026-11-13T01:00:00+00:00', '2026-11-14T01:00:00+00:00', '2026-11-15T01:00:00+00:00'];
        $everything = self::post(self::blank(), ['job_keep_mode' => 'everything']);
        $cli = static fn (array $data): callable => static fn (array $args): array => ['code' => 0, 'data' => $data, 'stdout' => (string) json_encode($data), 'stderr' => '', 'timed_out' => false];

        $reply = BackupJobsView::forecast($everything, null, $cli(['slots_local' => $slots, 'kept' => 'x', 'oldest_hours' => -1]), new DateTimeImmutable(self::NOW));
        self::assertTrue($reply['ok']);
        self::assertNull($reply['kept']);
        self::assertNull($reply['oldest_hours']);
        self::assertSame('Next runs: Fri 13 Nov 01:00 · Sat 14 Nov 01:00 · Sun 15 Nov 01:00.', $reply['next_runs']);

        $reply = BackupJobsView::forecast($everything, null, $cli(['slots_local' => array_slice($slots, 0, 2)]), new DateTimeImmutable(self::NOW));
        self::assertFalse($reply['ok']);
        self::assertSame('Next runs could not be worked out: the answer of next-runs could not be read. The job still runs at the times chosen above.', $reply['next_runs']);
    }

    public function testRunNowOnlyHidesNextRunsAndAsksNothing(): void
    {
        $calls = [];
        $reply = BackupJobsView::nextRuns(true, self::post(self::blank(), ['job_runs_every' => 'none']), static fn (string $id): ?array => null, self::cli($calls, []), new DateTimeImmutable(self::NOW));
        self::assertSame([], $calls);
        self::assertTrue($reply['ok']);
        self::assertTrue($reply['never']);
        self::assertSame('', $reply['next_runs']);
        self::assertSame('The newest backup always stays.', $reply['result']);
    }

    // ----- (6) the result line -----

    /** @return iterable<string, array{array<string, mixed>, array<string, int>, int, int, string}> */
    public static function workedExamples(): iterable
    {
        $daily = ['every' => 'daily', 'at' => '01:00'];
        $six = ['every' => 'hours', 'hours' => 6, 'minute' => 0];
        $one = ['every' => 'hours', 'hours' => 1, 'minute' => 0];
        $tail = ' The newest backup always stays.';
        yield 'daily 14/8/12' => [$daily, [0, 14, 8, 12, 0, 0], 29, 7608, 'After a year of daily runs this keeps 29 backups; the oldest is about 10 months old.' . $tail];
        yield 'daily 14/8' => [$daily, [0, 14, 8, 0, 0, 0], 19, 1128, 'After a year of daily runs this keeps 19 backups; the oldest is 47 days old.' . $tail];
        yield 'daily 7' => [$daily, [0, 7, 0, 0, 0, 0], 7, 144, 'After a year of daily runs this keeps 7 backups; the oldest is 6 days old.' . $tail];
        yield 'daily years 3' => [$daily, [0, 0, 0, 0, 3, 0], 3, 8736, 'After a year of daily runs this keeps 3 backups; the oldest is about a year old.' . $tail];
        yield 'daily years 1' => [$daily, [0, 0, 0, 0, 1, 0], 1, 0, 'After a year of daily runs this keeps 1 backup: the newest.'];
        yield 'every 6 hours 24/14/8/12' => [$six, [24, 14, 8, 12, 0, 0], 46, 7578, 'After a year of runs every 6 hours this keeps 46 backups; the oldest is about 10 months old.' . $tail];
        yield 'every 6 hours 14/8/12' => [$six, [0, 14, 8, 12, 0, 0], 29, 7578, 'After a year of runs every 6 hours this keeps 29 backups; the oldest is about 10 months old. The newest backup always stays. Of each day only its last backup is kept.'];
        yield 'hourly 24/7' => [$one, [24, 7, 0, 0, 0, 0], 29, 132, 'After a year of hourly runs this keeps 29 backups; the oldest is 5 days old.' . $tail];
        yield 'hourly 24' => [$one, [24, 0, 0, 0, 0, 0], 24, 23, 'After a year of hourly runs this keeps 24 backups; the oldest is 23 hours old.' . $tail];
        yield 'weekly' => [['every' => 'weekly', 'at' => '01:00', 'weekday' => 'sunday'], [0, 14, 8, 12, 0, 0], 22, 7728, 'After a year of weekly runs this keeps 22 backups; the oldest is about 11 months old.' . $tail];
        yield 'monthly' => [['every' => 'monthly', 'at' => '01:00', 'month_day' => '1'], [0, 14, 8, 12, 0, 0], 12, 8016, 'After a year of monthly runs this keeps 12 backups; the oldest is about 11 months old.' . $tail];
        yield 'daily newest 10' => [$daily, [0, 0, 0, 0, 0, 10], 10, 216, 'After a year of daily runs this keeps 10 backups; the oldest is 9 days old.' . $tail];
    }

    /**
     * @dataProvider workedExamples
     * @param array<string, mixed> $runs
     * @param list<int>            $counts
     */
    public function testTheTwelveWorkedExamples(array $runs, array $counts, int $kept, int $oldest, string $line): void
    {
        $keep = array_combine(BackupJobRules::KEEP_KEYS, $counts) + ['everything' => false];
        $runs = self::runs((string) $runs['every'], $runs);
        self::assertSame($line, BackupJobsView::resultLine($keep, $runs, $kept, $oldest));

        // The same line through the page's call, from the numbers the core gives.
        $calls = [];
        $cli = self::cli($calls, ['2026-11-13T01:00:00+00:00', '2026-11-14T01:00:00+00:00', '2026-11-15T01:00:00+00:00'], $kept, $oldest);
        $fields = BackupJobsView::jobFields(self::record($runs, $keep));
        $post = self::post($fields, ['job_keep_mode' => 'table'] + array_combine(array_values(BackupJobsView::KEEP_ELEMENTS), array_map('strval', $counts)));
        self::assertSame($line, BackupJobsView::forecast($post, null, $cli, new DateTimeImmutable(self::NOW))['result']);
        self::assertSame(json_encode(array_combine(BackupJobRules::KEEP_KEYS, $counts) + ['everything' => false]), $calls[0][4]);
    }

    public function testEveryCaseOfTheResultTable(): void
    {
        $daily = BackupJobRules::DEFAULT_RUNS;
        $keep = BackupJobRules::DEFAULT_KEEP + ['everything' => false];
        self::assertSame('The newest backup always stays.', BackupJobsView::resultLine($keep, null, null, null));
        self::assertSame('Nothing is ever removed. Every backup stays, so anything deleted later can still be restored. Space used grows with every run.', BackupJobsView::resultLine(['everything' => true] + $keep, $daily, null, null));
        self::assertSame('Keep at least one backup: set one line above 0.', BackupJobsView::resultLine(array_fill_keys(BackupJobRules::KEEP_KEYS, 0) + ['everything' => false], $daily, null, null));
        self::assertSame('Use a whole number from 0 to 999 in each line.', BackupJobsView::resultLine(['daily' => null] + $keep, $daily, null, null));
        self::assertSame('The number of backups kept could not be worked out now. The newest backup always stays.', BackupJobsView::resultLine($keep, $daily, null, null));
        // One kept, hourly with no hours line and a days line: the day sentence follows.
        self::assertSame('After a year of runs every 2 hours this keeps 1 backup: the newest. Of each day only its last backup is kept.', BackupJobsView::resultLine(self::keep(0, 1, 0, 0, 0, 0) + ['everything' => false], self::runs('hours', ['hours' => 2]), 1, 0));
        // Hourly with no hours line and no days line: no day sentence, since no day is thinned.
        self::assertSame('After a year of runs every 6 hours this keeps 20 backups; the oldest is about 10 months old. The newest backup always stays.', BackupJobsView::resultLine(self::keep(0, 0, 8, 12, 0, 0) + ['everything' => false], self::runs('hours', ['hours' => 6]), 20, 7578));

        // {runs} and {age} by their rules.
        self::assertSame('runs every 12 hours', BackupJobsView::runsWords(self::runs('hours', ['hours' => 12])));
        self::assertSame(['1 hour old', '47 hours old', '2 days old', '60 days old', 'about 2 months old', 'about 11 months old', 'about a year old'], array_map(
            [BackupJobsView::class, 'age'],
            [1, 47, 48, 60 * 24 + 23, 61 * 24, 350 * 24 - 1, 365 * 24 - 24 * 15]
        ));

        // Through the page: a bad box, every count 0, and neither radio ask the core nothing about a Keep.
        foreach ([
            [['job_keep_daily' => 'x'], 'Use a whole number from 0 to 999 in each line.'],
            [['job_keep_daily' => '0', 'job_keep_weekly' => '0', 'job_keep_monthly' => '0'], 'Keep at least one backup: set one line above 0.'],
        ] as [$changes, $line]) {
            $calls = [];
            $out = BackupJobsView::forecast(self::post(self::blank(), $changes), null, self::cli($calls, ['2026-11-13T01:00:00+00:00', '2026-11-14T01:00:00+00:00', '2026-11-15T01:00:00+00:00'], 1, 0), new DateTimeImmutable(self::NOW));
            self::assertSame($line, $out['result']);
            self::assertNotContains('--keep', $calls[0]);
            self::assertSame('Next runs: Fri 13 Nov 01:00 · Sat 14 Nov 01:00 · Sun 15 Nov 01:00.', $out['next_runs']);
        }
    }

    // ----- (7) keepShort and the saved Keep -----

    public function testTheKeepsCellAndTheSavedKeepUseWords(): void
    {
        self::assertSame('14 days · 8 weeks · 12 months', BackupJobsView::keepShort(BackupJobRules::DEFAULT_KEEP));
        self::assertSame('24 hours · 7 days', BackupJobsView::keepShort(self::keep(24, 7, 0, 0, 0, 0)));
        self::assertSame('1 year', BackupJobsView::keepShort(self::keep(0, 0, 0, 0, 1, 0)));
        self::assertSame('newest 10', BackupJobsView::keepShort(self::keep(0, 0, 0, 0, 0, 10)));
        self::assertSame('1 hour · 1 day · 1 week · 1 month · 2 years · newest 1', BackupJobsView::keepShort(self::keep(1, 1, 1, 1, 2, 1)));
        // A Keep written before years reads them as 0.
        self::assertSame('24 hours · 7 days', BackupJobsView::keepShort(['hourly' => 24, 'daily' => 7, 'weekly' => 0, 'monthly' => 0, 'last' => 0]));

        self::assertSame(['One backup a day for the last 14 days', 'One backup a week for the last 8 weeks', 'One backup a month for the last 12 months'], BackupJobsView::keepLong(BackupJobRules::DEFAULT_KEEP + ['everything' => false]));
        self::assertSame(['One backup an hour for the last 24 hours', 'One backup a day for the last 1 day', 'One backup a year for the last 2 years', 'Always keep the newest 10 backups, whatever their age'], BackupJobsView::keepLong(self::keep(24, 1, 0, 0, 2, 10) + ['everything' => false]));
        self::assertSame(['Keep every backup'], BackupJobsView::keepLong(array_fill_keys(BackupJobRules::KEEP_KEYS, 0) + ['everything' => true]));
        $saved = BackupJobsView::savedKeep(self::record(BackupJobRules::DEFAULT_RUNS, self::keep(24, 7, 0, 0, 0, 0)));
        self::assertSame(['label' => 'Keep', 'lines' => ['One backup an hour for the last 24 hours', 'One backup a day for the last 7 days']], $saved);
    }

    // ----- (9) Keep refusals -----

    public function testEachKeepRefusalStandsUnderItsRow(): void
    {
        $zero = array_fill_keys(array_values(BackupJobsView::KEEP_ELEMENTS), '0');
        $calls = [];
        $outcome = BackupJobsView::saveNew(self::post(self::blank(), $zero), ['d1'], 'admin', self::jobsPhp($calls));
        self::assertSame(['job_keep_yearly' => 'Keep at least one backup: set one line above 0.'], array_intersect_key($outcome['errors'], $zero));

        foreach (BackupJobsView::KEEP_ELEMENTS as $element) {
            foreach (['1000', '-1', '1.5', 'x'] as $bad) {
                $calls = [];
                $outcome = BackupJobsView::saveNew(self::post(self::blank(), [$element => $bad]), ['d1'], 'admin', self::jobsPhp($calls));
                self::assertSame([$element => 'Use a whole number from 0 to 999.'], array_intersect_key($outcome['errors'], $zero), $element . ' ' . $bad);
                self::assertSame([], $calls);
            }
        }
    }

    // ----- the Keep sentences -----

    public function testTheKeepRowsAreTheSixSentencesWithTheirDefaults(): void
    {
        $fields = array_column(self::blank(), null, 'name');
        self::assertSame(['job_keep_hourly', 'job_keep_daily', 'job_keep_weekly', 'job_keep_monthly', 'job_keep_yearly', 'job_keep_last'], array_values(BackupJobsView::KEEP_ELEMENTS));
        $want = [
            'job_keep_hourly' => ['One backup an hour for the last', '0'],
            'job_keep_daily' => ['One backup a day for the last', '14'],
            'job_keep_weekly' => ['One backup a week for the last', '8'],
            'job_keep_monthly' => ['One backup a month for the last', '12'],
            'job_keep_yearly' => ['One backup a year for the last', '0'],
            'job_keep_last' => ['Always keep the newest', '0'],
        ];
        foreach ($want as $element => [$label, $value]) {
            self::assertSame([$label, $value], [$fields[$element]['label'], $fields[$element]['value']], $element);
        }
        self::assertSame(['hourly' => 'hours', 'daily' => 'days', 'weekly' => 'weeks', 'monthly' => 'months', 'yearly' => 'years', 'last' => 'backups, whatever their age'], BackupJobsView::KEEP_UNITS);
        self::assertSame(['table' => 'Keep these, and remove older backups:', 'everything' => 'Keep every backup'], $fields['job_keep_mode']['options']);
        self::assertSame('Days, weeks, months and years without a backup are not counted. A backup that any line keeps stays.', BackupJobsView::KEEP_HELP);
        self::assertSame('Choose one: Keep these, and remove older backups, or Keep every backup.', BackupJobsView::KEEP_MODE_NONE);

        // Duplicate of demo-2's j1 shape opens with its hours row and its days.
        $j1 = self::record(self::runs('hours', ['hours' => 1, 'minute' => 0]), self::keep(24, 7, 0, 0, 0, 0));
        $dup = array_column(BackupJobsView::addFields(self::DESTINATIONS, $j1), 'value', 'name');
        self::assertSame(['24', '7', '0', '0', '0', '0'], array_map(static fn (string $e): string => $dup[$e], array_values(BackupJobsView::KEEP_ELEMENTS)));
    }

    public function testTheZoneLineNamesTheServersZone(): void
    {
        self::assertSame('Time zone: UTC, the server\'s.', BackupJobsView::runsZone('Server time: UTC'));
        self::assertSame('Time zone: SAST (UTC+2), the server\'s.', BackupJobsView::runsZone('Server time: SAST (UTC+2)'));
    }
}
