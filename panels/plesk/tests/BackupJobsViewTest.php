<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use DateTimeZone;
use Noiz\Relical\BackupJobRules;
use Noiz\Relical\BackupJobsView;
use Noiz\Relical\Tabs;
use PHPUnit\Framework\TestCase;

/**
 * The Jobs tab, Add job and the page of one job rendered with what
 * JobsController hands them, in CONTENT's words (s-jobs with its empty
 * state, s-job-add, "The page of one job"), what they read from the
 * report and running.php, and what their forms send to jobs.php (a
 * recording jobs.php stands in for root).
 */
final class BackupJobsViewTest extends TestCase
{
    private const VIEWS = __DIR__ . '/../plib/views/scripts/jobs/';
    private const FIXTURES = __DIR__ . '/fixtures/contract/';
    private const NOW = '2026-11-11T09:00:00Z';
    private const DESTINATIONS = ['d1' => 'Backup server'];

    /** @param array<string, mixed> $vars */
    private static function render(string $file, array $vars): string
    {
        $view = new class ($vars) {
            /** @param array<string, mixed> $vars */
            public function __construct(private array $vars)
            {
            }

            public function __get(string $name): mixed
            {
                return $this->vars[$name];
            }

            public function __isset(string $name): bool
            {
                return isset($this->vars[$name]);
            }

            public function renderTabs(array $tabs): string
            {
                return '<ul class="tabs">' . implode('', array_map(
                    static fn (array $t): string => sprintf('<li%s><a href="%s">%s</a></li>', $t['active'] ? ' class="active"' : '', $t['link'], $t['title']),
                    $tabs
                )) . '</ul>';
            }
        };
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

    public static function url(string $controller, string $action): string
    {
        return '/modules/relical/index.php/' . $controller . '/' . $action;
    }

    public static function jobUrl(string $id): string
    {
        return '/jobs/edit?id=' . $id;
    }

    /** A screen string as the views escape it. */
    private static function escaped(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function zone(): DateTimeZone
    {
        return new DateTimeZone('Africa/Johannesburg');
    }

    /** @return array<string, mixed> a saved job, as jobs.php returns it */
    private static function job(string $name = 'Website backup', array $keep = BackupJobRules::DEFAULT_KEEP, array $sources = ['files', 'db'], bool $leaveOutLogs = true, array $runs = BackupJobRules::DEFAULT_RUNS): array
    {
        return BackupJobRules::create('j1', BackupJobRules::values([
            'name' => $name, 'sources' => $sources, 'leave_out_logs' => $leaveOutLogs, 'destination' => 'd1', 'runs' => $runs, 'keep' => $keep,
        ], ['d1']), 'admin', self::NOW);
    }

    /** A whole-subscription job, as slice 3 saves one. */
    private static function wholeJob(string $name = 'Daily backup'): array
    {
        return BackupJobRules::create('j1', BackupJobRules::values([
            'name' => $name, 'whole_subscription' => true, 'sources' => BackupJobRules::BUILT_SOURCES, 'leave_out_logs' => true,
            'destination' => 'd1', 'runs' => BackupJobRules::DEFAULT_RUNS, 'keep' => BackupJobRules::DEFAULT_KEEP,
        ], ['d1']), 'admin', self::NOW);
    }

    /** A record as jobs.php writes and reads it, checked by BackupJobRules. */
    private static function record(array $record): array
    {
        return BackupJobRules::decode(BackupJobRules::encode($record), (string) $record['id']);
    }

    /**
     * The records of the contract's config-jobs-runs.json (S2-E4): Hourly
     * sites (every hour at minute 15), Weekly sites (off) and Site archive
     * (daily at 01:00, Keep everything).
     *
     * @return list<array<string, mixed>>
     */
    private static function fixtureRecords(): array
    {
        $config = json_decode((string) file_get_contents(self::FIXTURES . 'config-jobs-runs.json'), true);
        $records = [];
        foreach ($config['jobs'] as $job) {
            $records[] = self::record(['rev' => 2] + $job + [
                'turned_off' => $job['enabled'] ? null : '2026-11-10T12:30:00Z',
                'created' => '2026-11-01T00:00:00Z', 'changed' => '2026-11-01T00:00:00Z', 'changed_by' => 'admin',
            ]);
        }

        return $records;
    }

    /** A job slice 1 saved: the contract's config-jobs.json, Runs null, no runs_since, no turned_off. */
    private static function sliceOneRecord(): array
    {
        $config = json_decode((string) file_get_contents(self::FIXTURES . 'config-jobs.json'), true);
        $job = $config['jobs'][0];
        unset($job['runs_since']);
        $record = ['id' => $job['id'], 'rev' => 1] + $job + ['created' => self::NOW, 'changed' => self::NOW, 'changed_by' => 'admin'];
        $file = json_decode(BackupJobRules::encode($record + ['turned_off' => null]), true);
        unset($file['turned_off']);

        return BackupJobRules::decode((string) json_encode($file), 'j1');
    }

    /** The core's report from the contract fixture (contract 0.4.0 "Reading a job"). */
    private static function fixtureResults(): array
    {
        return BackupJobsView::results(0, (string) file_get_contents(self::FIXTURES . 'report-jobs.json'), false);
    }

    /** The core's report of config-jobs-runs.json (S2-C7's golden). */
    private static function runsResults(): array
    {
        return BackupJobsView::results(0, (string) file_get_contents(self::FIXTURES . 'report-jobs-runs.json'), false);
    }

    private static function locks(bool $running = false, array $jobs = []): array
    {
        return BackupJobsView::locks($jobs === [] ? ['running' => $running] : ['running' => $running, 'jobs' => $jobs], '');
    }

    /** @param list<array<string, mixed>> $rows */
    private static function index(array $rows, string $error = '', string $resultsMessage = ''): string
    {
        return self::render(self::VIEWS . 'index.phtml', [
            'tabs' => Tabs::admin('jobs', [self::class, 'url']),
            'zone' => 'Server time: SAST (UTC+2)',
            'addUrl' => '/jobs/add',
            'destinationAddUrl' => '/index/destination-add',
            'rows' => $rows,
            'error' => $error,
            'resultsMessage' => $resultsMessage,
        ]);
    }

    /** The form as pm_Form_Simple would draw its elements, enough for the page to name them. */
    private static function form(array $fields, array $errors = []): string
    {
        $html = '';
        foreach ($fields as $field) {
            if ($field['type'] === 'hidden') {
                $html .= sprintf('<input type="hidden" name="%s" value="%s" id="%1$s">', $field['name'], htmlspecialchars((string) $field['value']));
                continue;
            }
            // Zend's `disable` names the values a form shows but does not offer.
            $disabled = static fn (string $value): string => in_array($value, (array) ($field['attributes']['disable'] ?? []), true) ? ' disabled' : '';
            $html .= sprintf('<div class="form-row"><label for="%s">%s%s</label>', $field['name'], $field['label'], $field['required'] ? ' *' : '');
            if ($field['type'] === 'select') {
                $html .= '<select name="' . $field['name'] . '">';
                foreach ($field['options'] as $value => $label) {
                    $html .= sprintf('<option value="%s"%s%s>%s</option>', $value, (string) $value === $field['value'] ? ' selected' : '', $disabled((string) $value), $label);
                }
                $html .= '</select>';
            } elseif ($field['type'] === 'multiCheckbox') {
                foreach ($field['options'] as $value => $label) {
                    $html .= sprintf('<label><input type="checkbox" name="%s[]" value="%s"%s%s>%s</label>', $field['name'], $value, in_array($value, $field['value'], true) ? ' checked' : '', $disabled((string) $value), $label);
                }
            } elseif ($field['type'] === 'radio') {
                foreach ($field['options'] as $value => $label) {
                    $html .= sprintf('<label><input type="radio" name="%s" value="%s"%s%s>%s</label><br>', $field['name'], $value, (string) $value === $field['value'] ? ' checked' : '', $disabled((string) $value), $label);
                }
            } elseif ($field['type'] === 'checkbox') {
                $html .= sprintf('<input type="checkbox" name="%s" value="1"%s>', $field['name'], $field['value'] === '1' ? ' checked' : '');
            } else {
                $html .= sprintf('<input name="%s" value="%s"%s>', $field['name'], htmlspecialchars((string) $field['value']), isset($field['attributes']['placeholder']) ? ' placeholder="' . $field['attributes']['placeholder'] . '"' : '');
            }
            if ($field['description'] !== '') {
                $html .= '<span class="hint">' . $field['description'] . '</span>';
            }
            if (isset($errors[$field['name']])) {
                $html .= '<ul class="errors"><li>' . $errors[$field['name']] . '</li></ul>';
            }
            $html .= '</div>';
        }

        return PageMarkup::pleskForm($html);
    }

    /** The value of each element as the form opens. */
    private static function values(array $fields): callable
    {
        $values = array_column($fields, 'value', 'name');

        return static fn (string $element): mixed => $values[$element] ?? null;
    }

    private static function add(array $destinations = self::DESTINATIONS, array $errors = [], ?int $count = 334, ?array $from = null, array $names = []): string
    {
        $fields = BackupJobsView::addFields($destinations, $from, $names);

        return self::render(self::VIEWS . 'add.phtml', [
            'zone' => 'Server time: SAST (UTC+2)',
            'error' => '',
            'filledFrom' => $from === null ? '' : BackupJobsView::filledFrom((string) $from['name']),
            'plainRows' => BackupJobsView::plainRows(),
            'subscriptions' => BackupJobsView::subscriptionCount($count),
            'subscriptionsHelp' => BackupJobsView::subscriptionsHelp($count),
            'hasDestination' => $destinations !== [],
            'destinationAddUrl' => '/index/destination-add',
            'g13' => BackupJobsView::g13Of(self::values($fields)),
            'form' => self::form($fields, $errors),
            'backUrl' => '/jobs/index',
        ]);
    }

    private static function edit(array $record, array $results, array $locks): string
    {
        $facts = BackupJobsView::facts($record, $results, $locks, self::zone());

        return self::render(self::VIEWS . 'edit.phtml', [
            'hasLogsTick' => in_array('leave_out_logs', BackupJobRules::changeable($record), true),
            'zone' => 'Server time: SAST (UTC+2)',
            'facts' => $facts,
            'resultsMessage' => $results['message'],
            'savedRows' => BackupJobsView::savedRows($record, self::DESTINATIONS, 334),
            'savedKeep' => BackupJobsView::savedKeep($record),
            'form' => self::form(BackupJobsView::jobFields($record)),
            'runUrl' => '/modules/relical/index.php/jobs/run',
            'enabled' => $record['enabled'] === true,
            'switchUrl' => '/modules/relical/index.php/jobs/' . ($record['enabled'] === true ? 'turn-off' : 'turn-on'),
            'duplicateUrl' => '/modules/relical/index.php/jobs/add?from=' . $record['id'],
            'jobId' => (string) $record['id'],
            'rev' => (int) $record['rev'],
            'logUrl' => '/index/log',
            'refreshSeconds' => $facts['refresh_seconds'],
            'refreshUrl' => '/jobs/edit?id=' . $record['id'],
        ]);
    }

    /**
     * A jobs.php that records each call and answers as root would, for the
     * saves and switches BackupJobsView decides.
     *
     * @param list<list<string>> $calls the arguments of each call, added to
     */
    private static function jobsPhp(array &$calls, ?array $answer = null, int $code = 0): callable
    {
        return static function (array $args) use (&$calls, $answer, $code): array {
            $calls[] = $args;
            $data = $answer ?? ['ok' => true, 'message' => '', 'record' => ['name' => 'Site archive']];

            return ['code' => $code, 'data' => $data, 'stdout' => (string) json_encode($data), 'stderr' => '', 'timed_out' => false];
        };
    }

    /** What Add job posts: its fields as they open, with $changes. */
    private static function post(array $fields, array $changes): callable
    {
        $values = array_merge(array_column($fields, 'value', 'name'), $changes);

        return static fn (string $element): mixed => $values[$element] ?? null;
    }

    /** jobs.php add's payload as root reads it. */
    private static function sentPayload(array $call): array
    {
        self::assertSame('add', $call[0]);
        self::assertSame('admin', $call[1]);

        return BackupJobRules::addPayload($call[2]);
    }

    // ----- s-jobs -----

    public function testTheJobsTabListsTheJobInContentsColumns(): void
    {
        $rows = BackupJobsView::rows([self::job()], self::DESTINATIONS, self::fixtureResults(), self::locks(), [self::class, 'jobUrl'], self::zone());
        $html = self::index($rows);

        self::assertStringContainsString('<li class="active"><a href="/modules/relical/index.php/jobs/index">Jobs</a></li>', $html);
        self::assertStringContainsString('<a class="relical-button relical-primary" href="/jobs/add">Add a job</a>', $html);
        self::assertStringContainsString('<th>Name</th><th>Backs up</th><th>Subscriptions</th><th>Destination</th><th>Runs</th><th>Keep</th><th>Last run</th><th>Status</th>', $html);
        self::assertMatchesRegularExpression(
            '#<td><a href="/jobs/edit\?id=j1">Website backup</a></td>\s*<td>Website files, Databases</td>\s*<td>The whole server</td>\s*<td>Backup server</td>\s*<td>Daily at 01:00</td>\s*<td>14d · 8w · 12m</td>\s*'
            . '<td><span class="relical-pill relical-pill-ok">OK</span> 11 Nov 2026 04:00</td>\s*<td><span class="relical-pill relical-pill-ok">On</span></td>#u',
            $html
        );
        self::assertStringContainsString('1 item total', $html);
        self::assertStringContainsString('Server time: SAST (UTC+2)', $html);
        // No Type, no Backup type column, no actions column, no grouping (D045).
        self::assertStringNotContainsString('Backup type', $html);
        self::assertStringNotContainsString('Rebuilds server', $html);
    }

    /**
     * Several jobs (S2-E4's records) against the core's golden report
     * (S2-C7): sorted by name, Runs in words, Keep "Everything" for Keep
     * everything, Status On with the next run as the core wrote its wall
     * time (its zone is UTC+1, the panel's PHP zone UTC+2: 12:15 stays
     * 12:15), or Off.
     */
    public function testTheJobsListShowsEachJobsRunsKeepAndOnWithItsNextRunFromTheReport(): void
    {
        $rows = BackupJobsView::rows(self::fixtureRecords(), ['d1' => 'Backup server'], self::runsResults(), self::locks(), [self::class, 'jobUrl'], self::zone(), 1);

        self::assertSame(['Hourly sites', 'Site archive', 'Weekly sites'], array_column($rows, 'name'));
        self::assertSame(['Every hour at minute 15', 'Daily at 01:00', 'Weekly on Sunday at 03:00'], array_column($rows, 'runs'));
        self::assertSame(['24h · 7d', 'Everything', '14d · 8w · 12m'], array_column($rows, 'keep'));
        self::assertSame([
            ['word' => 'On', 'class' => 'relical-pill-ok', 'next' => '12 Nov 2026 12:15'],
            ['word' => 'On', 'class' => 'relical-pill-ok', 'next' => '12 Nov 2026 01:00'],
            ['word' => 'Off', 'class' => 'relical-pill-off', 'next' => ''],
        ], array_column($rows, 'status'));

        $html = self::index($rows);
        self::assertMatchesRegularExpression(
            '#<td><a href="/jobs/edit\?id=j1">Hourly sites</a></td>\s*<td>Website files, Databases</td>\s*<td>The whole server \(1\)</td>\s*<td>Backup server</td>\s*<td>Every hour at minute 15</td>\s*<td>24h · 7d</td>\s*'
            . '<td>&ndash;</td>\s*<td><span class="relical-pill relical-pill-ok">On</span><br><span class="relical-muted">next 12 Nov 2026 12:15</span></td>#u',
            $html
        );
        self::assertMatchesRegularExpression('#<td>Daily at 01:00</td>\s*<td>Everything</td>\s*<td>&ndash;</td>\s*<td><span class="relical-pill relical-pill-ok">On</span><br><span class="relical-muted">next 12 Nov 2026 01:00</span></td>#u', $html);
        self::assertMatchesRegularExpression('#<td>Weekly on Sunday at 03:00</td>\s*<td>14d · 8w · 12m</td>\s*<td>&ndash;</td>\s*<td><span class="relical-pill relical-pill-off">Off</span></td>#u', $html);
        self::assertStringContainsString('3 items total', $html);
        self::assertSame([], PageMarkup::duplicateIds($html));
    }

    public function testRunsReadAsOneLineForEachForm(): void
    {
        $runs = static fn (array $r): string => BackupJobsView::runsText(BackupJobRules::runs($r + ['hours' => 0, 'minute' => 0, 'at' => '', 'weekday' => '', 'month_day' => '']));

        self::assertSame('Daily at 01:00', $runs(['every' => 'daily', 'at' => '01:00']));
        self::assertSame('Every 2 hours at minute 15', $runs(['every' => 'hours', 'hours' => 2, 'minute' => 15]));
        self::assertSame('Every hour at minute 0', $runs(['every' => 'hours', 'hours' => 1, 'minute' => 0]));
        self::assertSame('Weekly on Sunday at 03:00', $runs(['every' => 'weekly', 'weekday' => 'sunday', 'at' => '03:00']));
        self::assertSame('Monthly on day 1 at 01:00', $runs(['every' => 'monthly', 'month_day' => '1', 'at' => '01:00']));
        self::assertSame('Monthly on the last day at 23:30', $runs(['every' => 'monthly', 'month_day' => 'last', 'at' => '23:30']));
        self::assertSame('When you press Run now', BackupJobsView::runsText(null));
    }

    /** A job slice 1 saved without Runs: "When you press Run now" and On, with no next run. */
    public function testAJobSavedWithoutRunsReadsRunNowAndOnWithoutANextTime(): void
    {
        $record = self::sliceOneRecord();
        self::assertNull($record['runs']);
        $rows = BackupJobsView::rows([$record], self::DESTINATIONS, self::fixtureResults(), self::locks(), [self::class, 'jobUrl'], self::zone());

        self::assertSame('When you press Run now', $rows[0]['runs']);
        self::assertSame(['word' => 'On', 'class' => 'relical-pill-ok', 'next' => ''], $rows[0]['status']);
    }

    /** The next run is the wall time the core wrote, in its zone; anything else is no next run. */
    public function testTheNextRunKeepsTheCoresWallTime(): void
    {
        self::assertSame('12 Nov 2026 12:15', BackupJobsView::nextRun('2026-11-12T12:15:00+01:00'));
        self::assertSame('12 Nov 2026 01:00', BackupJobsView::nextRun('2026-11-12T01:00:00-05:00'));
        self::assertSame('', BackupJobsView::nextRun(null));
        self::assertSame('', BackupJobsView::nextRun('tomorrow'));
        self::assertSame('', BackupJobsView::nextRun('2026-11-12 12:15'));
        $results = self::runsResults();
        self::assertSame('2026-11-12T12:15:00+01:00', $results['jobs']['j1']['next_run_local']);
        self::assertTrue($results['jobs']['j1']['enabled']);
        self::assertFalse($results['jobs']['j2']['enabled']);
        self::assertNull($results['jobs']['j2']['next_run_local']);
    }

    public function testNothingSetUpShowsTheLineWithItsLinkInPlaceOfTheList(): void
    {
        $html = self::index([]);

        self::assertStringContainsString('Add a job</a>', $html);
        self::assertStringContainsString('<p>No jobs yet. <a href="/index/destination-add">Add a destination</a> first, then add a job.</p>', $html);
        self::assertStringNotContainsString('<table', $html);
        self::assertStringNotContainsString('items total', $html);
        // Start from is not built, so the line does not offer starting points.
        self::assertStringNotContainsString('Website backup', $html);
    }

    public function testJobsThatCannotBeReadSayWhy(): void
    {
        $html = self::index([], 'The jobs could not be read: jobs: the job record j1.json cannot be read');

        self::assertStringContainsString('<p class="relical-error">The jobs could not be read: jobs: the job record j1.json cannot be read</p>', $html);
        self::assertStringNotContainsString('No jobs yet', $html);
    }

    /**
     * A job's run no longer takes relical.lock (contract 0.4.0 "The
     * repository lock"), and a run that waits for a free place holds its
     * job lock ("Jobs at once"): Running is the job's own lock alone.
     */
    public function testLastRunIsRunningOnlyWhileTheJobsOwnLockIsHeld(): void
    {
        $own = BackupJobsView::rows([self::job()], self::DESTINATIONS, self::fixtureResults(), self::locks(true, ['j1']), [self::class, 'jobUrl'], self::zone());
        self::assertSame(['word' => 'Running', 'class' => 'relical-pill-info', 'time' => '', 'reason' => ''], $own[0]['last_run']);
        self::assertStringContainsString('<span class="relical-pill relical-pill-info">Running</span>', self::index($own));

        $jobLockOnly = BackupJobsView::rows([self::job()], self::DESTINATIONS, self::fixtureResults(), self::locks(false, ['j1']), [self::class, 'jobUrl'], self::zone());
        self::assertSame(['word' => 'Running', 'class' => 'relical-pill-info', 'time' => '', 'reason' => ''], $jobLockOnly[0]['last_run']);

        // relical.lock alone (the nightly 0.3.0 run) is not this job's run.
        foreach ([[], ['j2']] as $jobs) {
            $other = BackupJobsView::rows([self::job()], self::DESTINATIONS, self::fixtureResults(), self::locks(true, $jobs), [self::class, 'jobUrl'], self::zone());
            self::assertSame('OK', $other[0]['last_run']['word']);
            self::assertStringNotContainsString('Running', self::index($other));
        }

        $free = BackupJobsView::rows([self::job()], self::DESTINATIONS, self::fixtureResults(), self::locks(false, []), [self::class, 'jobUrl'], self::zone());
        self::assertSame('OK', $free[0]['last_run']['word']);
        // Another job's lock is not this job's run.
        $otherJob = BackupJobsView::rows([self::job()], self::DESTINATIONS, self::fixtureResults(), self::locks(false, ['j2']), [self::class, 'jobUrl'], self::zone());
        self::assertSame('OK', $otherJob[0]['last_run']['word']);
    }

    public function testLastRunBeforeTheFirstRunAfterAFailureAndWithAWarning(): void
    {
        $report = static fn (array $job): array => BackupJobsView::results(0, (string) json_encode(['jobs' => [['job' => 'j1', 'name' => 'Website backup', 'subscriptions' => 1] + $job]]), false);
        $row = static fn (array $results): array => BackupJobsView::rows([self::job()], self::DESTINATIONS, $results, self::locks(), [self::class, 'jobUrl'], self::zone())[0]['last_run'];

        self::assertSame(['word' => '', 'class' => '', 'time' => '', 'reason' => ''], $row($report(['ok' => false, 'failed' => 0, 'last_run' => null, 'last_success' => null, 'rows' => [], 'warning' => 'never run'])));
        self::assertSame(
            ['word' => 'Failed', 'class' => 'relical-pill-fail', 'time' => '11 Nov 2026 04:00', 'reason' => 'example.test db:example_wp: mysqldump: access denied'],
            $row($report(['ok' => false, 'failed' => 1, 'last_run' => '2026-11-11T02:00:04Z', 'last_success' => null, 'warning' => 'no good backup yet', 'rows' => [
                ['subscription' => 'example.test', 'unit' => 'db:example_wp', 'ok' => false, 'time' => '2026-11-11T02:00:04Z', 'error' => 'mysqldump: access denied'],
            ]]))
        );
        self::assertSame(
            ['word' => 'Warning', 'class' => 'relical-pill-warn', 'time' => '11 Nov 2026 04:00', 'reason' => 'the newest good backup (2026-11-08T02:00:04Z) is older than 48 hours'],
            $row($report(['ok' => true, 'failed' => 0, 'last_run' => '2026-11-11T02:00:04Z', 'last_success' => '2026-11-08T02:00:04Z', 'rows' => [], 'warning' => 'the newest good backup (2026-11-08T02:00:04Z) is older than 48 hours']))
        );

        $unreadable = BackupJobsView::results(1, '', false);
        self::assertFalse($unreadable['available']);
        self::assertSame('The results of the job runs could not be read (exit 1).', $row($unreadable)['reason']);
        self::assertSame('The results of the job runs could not be read: the report did not finish in time.', BackupJobsView::results(-1, '', true)['message']);
        self::assertSame('The results of the job runs could not be read: config: no destination', BackupJobsView::results(1, '{"error":"config: no destination"}', false)['message']);
    }

    public function testTheKeepColumnNamesTheTiersThatAreSetOrEverything(): void
    {
        self::assertSame('14d · 8w · 12m', BackupJobsView::keepShort(BackupJobRules::DEFAULT_KEEP));
        self::assertSame('12h · 7d · 4w', BackupJobsView::keepShort(['hourly' => 12, 'daily' => 7, 'weekly' => 4, 'monthly' => 0, 'last' => 0]));
        self::assertSame('4w · 3m', BackupJobsView::keepShort(['hourly' => 0, 'daily' => 0, 'weekly' => 4, 'monthly' => 3, 'last' => 0]));
        self::assertSame('10 last', BackupJobsView::keepShort(['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 10]));
        self::assertSame('Hourly 0 · Daily 14 · Weekly 8 · Monthly 12 · Last 0', BackupJobsView::keepLong(BackupJobRules::DEFAULT_KEEP + ['everything' => false]));
        self::assertSame('Everything', BackupJobsView::keepColumn(['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 0, 'everything' => true]));
        self::assertSame('14d · 8w · 12m', BackupJobsView::keepColumn(BackupJobRules::DEFAULT_KEEP + ['everything' => false]));
    }

    public function testTheListIsSortedByName(): void
    {
        $b = ['id' => 'j2', 'name' => 'b nightly'] + self::job();
        $a = ['id' => 'j1', 'name' => 'A weekly'] + self::job();
        $rows = BackupJobsView::rows([$b, $a], self::DESTINATIONS, self::fixtureResults(), self::locks(), [self::class, 'jobUrl'], self::zone());

        self::assertSame(['A weekly', 'b nightly'], array_column($rows, 'name'));
    }

    // ----- s-job-add -----

    /**
     * SCREENS-3 6a: the lead line, then Name, Back up, Subscriptions, Run
     * this job, Backup type, Keep, Destination and More options, in that
     * order, with 6b to 6j's words. The ticks and the Subscriptions radios
     * are Plesk's own fields, shown in the HTML as it arrives; a part or a
     * choice this version does not build is shown disabled with
     * "(not yet available)" after its label.
     */
    public function testAddAJobShowsTheRowsOfScreensSixInOrder(): void
    {
        $html = self::add();

        self::assertStringContainsString('<p class="relical-muted" id="relical-job-lead">The usual settings are already chosen. Check the destination, then save.</p>', $html);
        $order = [
            'id="relical-job-lead"',
            '<label for="job_name">Name *</label>',
            '<label for="job_back_up">Back up *</label>',
            '>The whole subscription</label>',
            '>Only these parts:</label>',
            '<input type="checkbox" name="job_sources[]" value="panel-config" disabled>Plesk configuration (not yet available)',
            '<input type="checkbox" name="job_sources[]" value="mail" checked>Mail',
            '<input type="checkbox" name="job_sources[]" value="files" checked>Website files',
            '<input type="checkbox" name="job_sources[]" value="db" checked>Databases',
            '<input type="radio" name="job_covers" value="server" checked>The whole server',
            '<input type="radio" name="job_covers" value="switched_on" disabled>Subscriptions that have Relical switched on (not yet available)',
            '<input type="radio" name="job_covers" value="plans" disabled>Subscriptions on these service plans (not yet available)',
            '<input type="radio" name="job_covers" value="clients" disabled>Subscriptions of these customers or resellers (not yet available)',
            '<input type="radio" name="job_covers" value="subscriptions" disabled>Only these subscriptions (not yet available)',
            '<label for="job_destination">Destination *</label>',
            'id="relical-job-subscriptions"',
            'id="relical-job-type"',
            'id="relical-job-keep"',
            'id="relical-job-more"',
        ];
        $at = -1;
        foreach ($order as $part) {
            $next = strpos($html, $part);
            self::assertNotFalse($next, $part);
            self::assertGreaterThan($at, $next, $part . ' follows');
            $at = $next;
        }
        // The rows of the page itself stand in 6a's order (FORM_ORDER).
        self::assertSame(
            ['job_name', 'job_back_up', '#relical-job-subscriptions', '#relical-job-runs', '#relical-job-type', '#relical-job-keep', 'job_destination', '#relical-job-more'],
            PageMarkup::config($html, 'relical-job')['order']
        );
        self::assertStringNotContainsString('placeholder=', $html, 'the name field opens filled, with no placeholder');
        // 6c: the whole subscription chosen, its two helper lines, the ticks' helper.
        self::assertStringContainsString('<input type="radio" name="job_back_up" value="whole" checked>The whole subscription', $html);
        self::assertStringContainsString('<input type="radio" name="job_back_up" value="parts">Only these parts:', $html);
        self::assertStringContainsString('<span class="relical-hint">Website files, databases, mail and Plesk configuration of each subscription.</span>', $html);
        self::assertStringContainsString('<span class="relical-hint">Plesk configuration is not available yet; until it is, the job backs up the other three.</span>', $html);
        self::assertStringContainsString(self::escaped(BackupJobsView::PARTS_HELP), $html);
        self::assertStringContainsString('MySQL and MariaDB databases on this server; PostgreSQL and remote databases are skipped and listed on Overview', $html);
        // 6d: the count, Show them, the helpers and the Except line.
        self::assertStringContainsString('<span class="relical-count" id="relical-job-count">334 subscriptions</span>', $html);
        self::assertStringContainsString('id="relical-job-show-them">Show them (not yet available)</span>', $html);
        self::assertStringContainsString('<span class="relical-hint">Every subscription. New ones are included as they are created.</span>', $html);
        self::assertStringContainsString('<span class="relical-hint">Switched on by their service plan or an add-on plan, for example from your billing system.</span>', $html);
        self::assertStringContainsString('id="relical-job-choose-plans">Choose service plans</span>', $html);
        self::assertStringContainsString('id="relical-job-choose-clients">Choose</span>', $html);
        self::assertStringContainsString('id="relical-job-choose-subscriptions">Choose subscriptions</span>', $html);
        self::assertStringContainsString('<span class="relical-not-available">Except</span>', $html);
        self::assertStringContainsString('<span class="relical-hint">Left out of this job although the choice above includes them.</span>', $html);
        // 6i: More options with the live Log files tick and the four greyed rows.
        self::assertStringContainsString('<input type="checkbox" name="job_leave_out_logs" value="1" checked>', $html);
        foreach ([
            'More options: leave out log files and folders, warnings, what customers may restore',
            '<span class="relical-label">Leave out</span>',
            'Files and folders (not yet available)',
            'Warn me (not yet available)',
            'when the newest good backup is older than',
            'Mail warnings to (not yet available)',
            'Customers (not yet available)',
            self::escaped(BackupJobsView::CUSTOMERS_TICK),
        ] as $part) {
            self::assertStringContainsString($part, $html, $part);
        }
        // The one destination is chosen; with two, "Choose a destination" is.
        self::assertStringContainsString('<option value="">Choose a destination</option><option value="d1" selected>Backup server</option>', $html);
        self::assertStringContainsString('<option value="" selected>Choose a destination</option>', self::add(['d1' => 'Backup server', 'd2' => 'Second server']));
        // The Keep table's defaults (decisions 040, 041) and its helper.
        foreach (['job_keep_hourly' => '0', 'job_keep_daily' => '14', 'job_keep_weekly' => '8', 'job_keep_monthly' => '12', 'job_keep_last' => '0'] as $name => $value) {
            self::assertStringContainsString(sprintf('<input name="%s" value="%s">', $name, $value), $html);
        }
        self::assertStringContainsString('Last keeps the newest backups, whatever their age', $html);
        self::assertSame([], PageMarkup::duplicateIds($html));
        self::assertSame(1, substr_count($html, 'id="btn-send"'), 'one Plesk form');
    }

    /** SCREENS-3 6b: the name opens on the first free "Daily backup". */
    public function testTheNameOpensOnTheFirstFreeDailyBackup(): void
    {
        self::assertSame('Daily backup', BackupJobsView::defaultName([]));
        self::assertSame('Daily backup', BackupJobsView::defaultName(['Website backup']));
        self::assertSame('Daily backup 2', BackupJobsView::defaultName(['Daily backup']));
        self::assertSame('Daily backup 2', BackupJobsView::defaultName([' daily backup ']), 'a name is taken whatever its case or spacing');
        self::assertSame('Daily backup 3', BackupJobsView::defaultName(['Daily backup', 'Daily backup 2']));
        self::assertSame('Daily backup 2', BackupJobsView::defaultName(['Daily backup', 'Daily backup 3']), 'the lowest free number');

        self::assertStringContainsString('<input name="job_name" value="Daily backup">', self::add());
        self::assertStringContainsString('<input name="job_name" value="Daily backup 2">', self::add(self::DESTINATIONS, [], 334, null, ['Daily backup']));
    }

    /**
     * SCREENS-3 6h: with no destination there is no select, but the line
     * and the link to Add a destination, in the Destination row's place.
     */
    public function testWithNoDestinationTheRowIsTheLineAndItsLink(): void
    {
        $html = self::add([]);

        self::assertStringNotContainsString('name="job_destination"', $html);
        self::assertStringContainsString('<span class="relical-label">Destination *</span><div><span>You have no destination yet.</span> <a href="/index/destination-add">Add a destination</a></div>', $html);
        self::assertSame('relical-job-destination-none', PageMarkup::config($html, 'relical-job')['destinationNone']);
        self::assertMatchesRegularExpression(
            "/if \\(!node && part === cfg\\.names\\.destination\\) \\{ node = document\\.getElementById\\(cfg\\.destinationNone\\); \\}/",
            PageMarkup::script($html, 'relical-job'),
            'the line stands where the select would'
        );
    }

    /**
     * CONTENT s-job-add item 8: one select, Every N hours · Daily · Weekly
     * · Monthly, Daily chosen, and the fields each needs: every [1, 2, 3, 4,
     * 6, 8, 12] hours at minute [0]; at [01:00]; on [Monday] at [01:00]; on
     * day [1 to 28, Last] at [01:00]; the grey line of U3 under it.
     */
    public function testRunsIsOneRowWithItsSelectItsFieldsAndItsLine(): void
    {
        $html = self::add();

        self::assertStringContainsString('<select name="job_runs_every"><option value="hours">Every N hours</option><option value="daily" selected>Daily</option><option value="weekly">Weekly</option><option value="monthly">Monthly</option></select>', $html);
        self::assertStringContainsString('<select name="job_runs_hours"><option value="1">1</option><option value="2" selected>2</option><option value="3">3</option><option value="4">4</option><option value="6">6</option><option value="8">8</option><option value="12">12</option></select>', $html);
        self::assertStringContainsString('<input name="job_runs_minute" value="0">', $html);
        self::assertStringContainsString('<select name="job_runs_weekday"><option value="monday" selected>Monday</option><option value="tuesday">Tuesday</option>', $html);
        self::assertStringContainsString('<option value="sunday">Sunday</option></select>', $html);
        self::assertStringContainsString('<select name="job_runs_month_day"><option value="1" selected>1</option>', $html);
        self::assertStringContainsString('<option value="28">28</option><option value="last">Last</option></select>', $html);
        self::assertStringContainsString('<input name="job_runs_at" value="01:00">', $html);
        self::assertSame(1, preg_match('#<div class="relical-dest-rows relical-job-plain" id="relical-job-runs">\s*<div class="relical-row"><span class="relical-label">Runs</span><div><div class="relical-runs" id="relical-runs-fields"></div>'
            . '<span class="relical-hint">A run stores what it finds. Something added and deleted again between two runs is not stored.</span></div></div>#', $html));
        self::assertStringNotContainsString('When you press Run now', $html, 'Add job offers no Run now only');

        // The script puts the fields in the row and shows those of the chosen form.
        $config = PageMarkup::config($html, 'relical-runs');
        self::assertSame(['job_runs_every', 'job_runs_hours', 'job_runs_minute', 'job_runs_weekday', 'job_runs_month_day', 'job_runs_at'], $config['fields']);
        self::assertSame(['job_runs_hours', 'job_runs_minute'], $config['shows']['hours']);
        self::assertSame(['job_runs_at'], $config['shows']['daily']);
        self::assertSame(['job_runs_weekday', 'job_runs_at'], $config['shows']['weekly']);
        self::assertSame(['job_runs_month_day', 'job_runs_at'], $config['shows']['monthly']);
        $script = PageMarkup::script($html, 'relical-runs');
        self::assertMatchesRegularExpression('/cfg\.fields\.forEach\(function \(name\) \{ var row = rowOf\(name\); if \(row\) \{ rows\[name\] = row; if \(fields\) \{ fields\.appendChild\(row\); \} \} \}\);/', $script, 'each field goes into the Runs row');
        self::assertMatchesRegularExpression("/var shown = \\(every && cfg\\.shows\\[every\\.value\\]\\) \\|\\| \\[\\];.*?rows\\[name\\]\\.style\\.display = shown\\.indexOf\\(name\\) < 0 \\? 'none' : '';.*?every\\.addEventListener\\('change', showRuns\\);.*?showRuns\\(\\);/", $script, 'only the chosen form\'s fields show');
    }

    /**
     * CONTENT s-job-add item 9: the radios Keep table (chosen on a blank
     * job) with its one row of five fields and its helper, and Keep
     * everything (archive) with its grey line, both in the HTML as it
     * arrives.
     */
    public function testKeepIsTwoRadiosWithTheTableAndKeepEverythingsLine(): void
    {
        $html = self::add();

        self::assertStringContainsString('<label><input type="radio" name="job_keep_mode" value="table" checked>Keep table</label><br>', $html);
        self::assertStringContainsString('<label><input type="radio" name="job_keep_mode" value="everything">Keep everything (archive)</label><br>', $html);
        self::assertStringContainsString('<div class="relical-sub-option" id="relical-keep-everything"><span class="relical-hint">Nothing is thinned out: every restore point stays, so anything deleted later can still be restored. Storage grows with every run.</span></div>', $html);
        self::assertSame(1, substr_count($html, 'Storage grows with every run.'));

        $script = PageMarkup::script($html, 'relical-job');
        self::assertMatchesRegularExpression('/if \(choice && modeRow\) \{ choice\.appendChild\(modeRow\); \} if \(table && tableRadio\) \{ under\(table, tableRadio\); \} if \(everything && everythingRadio\) \{ under\(everything, everythingRadio\); \}/', $script, 'the radios in the Keep row, the table under Keep table, the line under Keep everything');
        self::assertMatchesRegularExpression("/table\\.style\\.display = everythingRadio && everythingRadio\\.checked \\? 'none' : '';.*?everything\\.style\\.display = everythingRadio && everythingRadio\\.checked \\? '' : 'none';/", $script, 'the table shows only while it is chosen');
    }

    /** SCREENS-3 6f: Backup type is read only, with its helper; 6d: the count. */
    public function testAddAJobShowsBackupTypeAsPlainTextAndCountsTheSubscriptions(): void
    {
        $html = self::add();

        self::assertStringContainsString('<span class="relical-label">Backup type</span><div><span>Incremental</span><span class="relical-hint">Each run stores only what changed; every backup restores on its own.</span></div>', $html);
        self::assertStringContainsString('<span class="relical-count" id="relical-job-count">334 subscriptions</span>', $html);
        self::assertSame('1 subscription', BackupJobsView::subscriptionCount(1));

        // Plesk cannot count: no count, and the helper says the job still takes every subscription.
        $unknown = self::add(self::DESTINATIONS, [], null);
        self::assertStringContainsString('<span class="relical-count" id="relical-job-count"></span>', $unknown);
        self::assertStringContainsString('Every subscription. New ones are included as they are created. The number of subscriptions could not be read now; the job still takes every subscription.', $unknown);
    }

    public function testAddJobLeavesOffEveryFieldThatIsNotBuilt(): void
    {
        $html = self::add();

        foreach (['Start from', 'Blank job', 'Server settings', 'Extra folders', 'Mail failures to', 'plan item', 'Storage Box', 'Type</label>', 'Filled from'] as $absent) {
            self::assertStringNotContainsString($absent, $html, $absent);
        }
        // What is not built is shown greyed, never left off and never as working.
        foreach (['Plesk configuration (not yet available)', 'Only these subscriptions (not yet available)', 'Except'] as $greyed) {
            self::assertStringContainsString($greyed, $html, $greyed);
        }
    }

    /** G13 (CONTENT item 9) follows Runs, word for word. */
    public function testTheG13LineFollowsRunsAndTheKeepTable(): void
    {
        $runs = static fn (string $every, int $hours = 0): array => ['every' => $every, 'hours' => $hours];
        $keep = static fn (int $h, int $d, int $w = 8): array => ['hourly' => $h, 'daily' => $d, 'weekly' => $w, 'monthly' => 12, 'last' => 0];

        self::assertSame('With Runs daily, Hourly keeps that many of the newest copies.', BackupJobsView::g13Line($keep(24, 7), $runs('daily')));
        self::assertSame('With Runs weekly, Hourly and Daily each keep that many of the newest copies.', BackupJobsView::g13Line($keep(0, 7), $runs('weekly')));
        self::assertSame('With Runs monthly, Hourly, Daily and Weekly each keep that many of the newest copies.', BackupJobsView::g13Line($keep(0, 0, 4), $runs('monthly')));
        self::assertSame('Hourly is 0, so of each day only its last copy is kept.', BackupJobsView::g13Line($keep(0, 14), $runs('hours', 2)));
        self::assertSame('With Runs every 2 hours, Hourly keeps that many of the newest copies.', BackupJobsView::g13Line($keep(12, 7), $runs('hours', 2)));
        // No tier finer than Runs above 0: no line.
        self::assertSame('', BackupJobsView::g13Line(BackupJobRules::DEFAULT_KEEP, BackupJobRules::DEFAULT_RUNS));
        self::assertSame('', BackupJobsView::g13Line($keep(0, 0, 0), $runs('weekly')));
        self::assertSame('', BackupJobsView::g13Line($keep(24, 7), $runs('hours', 1)));
        // Keep everything: no line.
        self::assertSame('', BackupJobsView::g13Line(['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 0, 'everything' => true], $runs('hours', 2)));
        // Run now only (a job slice 1 saved): many runs a day, as every N hours.
        self::assertSame('Hourly is 0, so of each day only its last copy is kept.', BackupJobsView::g13Line(BackupJobRules::DEFAULT_KEEP, null));
        self::assertSame('Hourly is 0, so of each day only its last copy is kept.', BackupJobsView::g13Line(['hourly' => '0', 'daily' => '3', 'weekly' => '', 'monthly' => '', 'last' => ''], $runs('hours', 6)));

        // The line for the form's values is in the HTML as it arrives (the blank job: none, hidden).
        self::assertStringContainsString('<span class="relical-hint" id="relical-g13" hidden></span>', self::add());
        $hourly = BackupJobsView::addFields(self::DESTINATIONS, self::fixtureRecords()[0]);
        self::assertSame('With Runs every 2 hours, Hourly keeps that many of the newest copies.', BackupJobsView::g13Of(self::post($hourly, ['job_runs_hours' => '2'])));
        self::assertSame('', BackupJobsView::g13Of(self::values($hourly)), 'every hour: no tier finer than Runs');
        $config = PageMarkup::config(self::add(), 'relical-job');
        self::assertSame(BackupJobsView::G13, $config['g13']['lines'], 'the page script keeps the line true as Runs and the counts change');
        self::assertSame('Hourly is 0, so of each day only its last copy is kept.', $config['g13']['hours_zero']);
        self::assertSame(BackupJobsView::G13_FINER, $config['g13']['finer']);
        self::assertArrayNotHasKey('group', $config, 'the group line "For each covered subscription:" is gone');
        self::assertSame('job_keep_hourly', $config['names']['hourly']);
    }

    /** Add job always shows its form: any number of jobs may be saved. */
    public function testAddJobShowsItsFormBesideSavedJobs(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/controllers/JobsController.php');

        self::assertStringContainsString('<form', self::add());
        self::assertStringNotContainsString('oneJob', $source);
        self::assertStringNotContainsString('oneJob', (string) file_get_contents(self::VIEWS . 'add.phtml'));
    }

    public function testEachRefusalStandsUnderItsField(): void
    {
        $calls = [];
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        $outcome = BackupJobsView::saveNew(self::post($fields, [
            'job_name' => '  ', 'job_back_up' => 'parts', 'job_sources' => null, 'job_destination' => '',
            'job_keep_hourly' => '0', 'job_keep_daily' => '0', 'job_keep_weekly' => '0', 'job_keep_monthly' => '0', 'job_keep_last' => '0',
        ]), ['d1'], 'admin', self::jobsPhp($calls));
        self::assertSame([], $calls, 'nothing is sent');
        self::assertFalse($outcome['stored']);
        $errors = $outcome['errors'];
        self::assertSame([
            'job_name' => 'Give the job a name.',
            'job_sources' => 'Tick at least one part.',
            'job_destination' => 'Choose a destination.',
            'job_keep_last' => 'Keep at least one backup: set one line above 0.',
        ], $errors);

        $html = self::add(self::DESTINATIONS, $errors);
        foreach ($errors as $element => $message) {
            self::assertMatchesRegularExpression('#name="' . $element . '(\[\])?"[^<]*>(?:(?!<div class="form-row">).)*<ul class="errors"><li>' . preg_quote($message, '#') . '</li></ul>#s', $html, $element);
        }

        $keep = ['hourly' => '0', 'daily' => 'x', 'weekly' => '8', 'monthly' => '1000', 'last' => '0'];
        self::assertSame(
            ['job_keep_daily' => 'Use a whole number from 0 to 999.', 'job_keep_monthly' => 'Use a whole number from 0 to 999.'],
            BackupJobsView::errorElements(BackupJobRules::errors(['name' => 'a', 'whole_subscription' => false, 'sources' => ['db'], 'leave_out_logs' => true, 'destination' => 'd1', 'keep' => $keep], ['d1']), $keep)
        );
        self::assertSame(['job_name' => 'Use at most 100 characters, without control characters, "<" or ">".'], BackupJobsView::errorElements(['name' => BackupJobRules::NAME_BAD], []));
    }

    /**
     * Zend never answers a refusal in its own words: a required field gets
     * no NotEmpty validator and a choice no InArray, so the message under
     * each field is GENERIC-JOB 2.6's or BackupJobsView's; and the
     * controller sends nothing of its own: the save is BackupJobsView's.
     */
    public function testTheControllerLeavesEveryRefusalAndEveryPayloadToTheView(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/controllers/JobsController.php');

        self::assertSame(1, substr_count($source, "\$options['autoInsertNotEmptyValidator'] = false;"));
        self::assertStringContainsString("\$options['registerInArrayValidator'] = false;", $source);
        self::assertStringContainsString("BackupJobsView::saveNew([\$form, 'getValue'], array_keys(\$destinations), \$this->actor(), \$this->jobsPhp())", $source);
        self::assertStringContainsString("BackupJobsView::saveJob(BackupJobsView::postedOnly([\$form, 'getValue'], \$post), \$record, \$this->actor(), \$this->jobsPhp())", $source);
        self::assertSame(1, substr_count($source, "RootScripts::run('jobs.php', \$args, self::SCRIPT_TIMEOUT)"), 'jobs.php changes a job only through the view\'s saves and switches');
        foreach (["'add', ", "'set', ", "'turn-off'", "'turn-on'"] as $operation) {
            self::assertStringNotContainsString("RootScripts::run('jobs.php', [" . $operation, $source, $operation);
        }
        self::assertStringNotContainsString('json_encode', $source, 'no payload is made in the controller');
    }

    public function testThePostedFormBecomesJobsPhpsPayload(): void
    {
        $values = ['job_name' => 'Nightly sites', 'job_back_up' => 'parts', 'job_sources' => ['db', 'files', 'mail'], 'job_leave_out_logs' => '0', 'job_destination' => 'd1',
            'job_keep_hourly' => ' 0', 'job_keep_daily' => '14', 'job_keep_weekly' => '8', 'job_keep_monthly' => '12', 'job_keep_last' => '2'];
        $posted = BackupJobsView::posted(static fn (string $element): mixed => $values[$element] ?? null, BackupJobRules::DEFAULT_RUNS, false);

        self::assertSame(['name' => 'Nightly sites', 'whole_subscription' => false, 'sources' => ['db', 'files', 'mail'], 'leave_out_logs' => false, 'destination' => 'd1',
            'runs' => BackupJobRules::DEFAULT_RUNS,
            'keep' => ['hourly' => '0', 'daily' => '14', 'weekly' => '8', 'monthly' => '12', 'last' => '2', 'everything' => false]], $posted, 'the ticks as posted');
        $payload = BackupJobsView::addPayload($posted);
        // The form sends no years line yet (S3-E6b puts it on the page);
        // jobs.php reads a Keep without one as a years line of 0.
        $read = $posted;
        $read['keep'] = ['hourly' => '0', 'daily' => '14', 'weekly' => '8', 'monthly' => '12', 'yearly' => 0, 'last' => '2', 'everything' => false];
        self::assertSame($read, BackupJobRules::addPayload($payload), 'jobs.php reads it as sent');
        self::assertSame(['files', 'db', 'mail'], BackupJobRules::values($posted, ['d1'])['sources'], 'the rules put the parts in run order');
        self::assertSame(['rev' => 3, 'name' => 'Bäckerei', 'runs' => BackupJobRules::DEFAULT_RUNS, 'leave_out_logs' => true], BackupJobRules::setPayload(BackupJobsView::setPayload(3, 'Bäckerei', BackupJobRules::DEFAULT_RUNS, true)));
        self::assertSame(['rev' => 3, 'name' => 'Bäckerei', 'runs' => null, 'leave_out_logs' => false], BackupJobRules::setPayload(BackupJobsView::setPayload(3, 'Bäckerei', null, false)), 'a job slice 1 saved keeps no Runs');
        self::assertMatchesRegularExpression('/^[\x20-\x7e]+$/D', BackupJobsView::setPayload(3, 'Bäckerei', null, true), 'printable ASCII, as mod_wrapper carries it');
        self::assertSame('Job Nightly sites saved', BackupJobsView::saved('Nightly sites'));
    }

    /** Each form of Runs as Add job posts it, and what jobs.php add receives. */
    public function testEachFormOfRunsIsSentAsTheCoreTakesIt(): void
    {
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        $base = ['job_name' => 'Shops', 'job_sources' => ['files']];
        foreach ([
            [['job_runs_every' => 'hours', 'job_runs_hours' => '2', 'job_runs_minute' => '15'], ['every' => 'hours', 'hours' => 2, 'minute' => 15, 'at' => '', 'weekday' => '', 'month_day' => '']],
            [['job_runs_every' => 'daily', 'job_runs_at' => '1:30'], ['every' => 'daily', 'hours' => 0, 'minute' => 0, 'at' => '01:30', 'weekday' => '', 'month_day' => '']],
            [['job_runs_every' => 'weekly', 'job_runs_weekday' => 'sunday', 'job_runs_at' => '03:00'], ['every' => 'weekly', 'hours' => 0, 'minute' => 0, 'at' => '03:00', 'weekday' => 'sunday', 'month_day' => '']],
            [['job_runs_every' => 'monthly', 'job_runs_month_day' => 'last', 'job_runs_at' => '23:59'], ['every' => 'monthly', 'hours' => 0, 'minute' => 0, 'at' => '23:59', 'weekday' => '', 'month_day' => 'last']],
        ] as [$changes, $runs]) {
            $calls = [];
            $outcome = BackupJobsView::saveNew(self::post($fields, $base + $changes), ['d1'], 'admin', self::jobsPhp($calls));
            self::assertTrue($outcome['stored'], json_encode($changes));
            self::assertCount(1, $calls);
            self::assertSame($runs, self::sentPayload($calls[0])['runs'], $changes['job_runs_every']);
        }
        // The blank job as it opens: daily at 01:00.
        $calls = [];
        BackupJobsView::saveNew(self::post($fields, $base), ['d1'], 'admin', self::jobsPhp($calls));
        self::assertSame(BackupJobRules::DEFAULT_RUNS, self::sentPayload($calls[0])['runs']);
    }

    public function testARunsTheCoreCannotTakeIsRefusedUnderItsFieldAndNothingIsSent(): void
    {
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        $base = ['job_name' => 'Shops', 'job_sources' => ['files']];
        foreach ([
            [['job_runs_every' => 'hours', 'job_runs_minute' => '60'], ['job_runs_minute' => 'Use a minute from 0 to 59.']],
            [['job_runs_every' => 'hours', 'job_runs_minute' => 'x'], ['job_runs_minute' => 'Use a minute from 0 to 59.']],
            [['job_runs_every' => 'daily', 'job_runs_at' => '24:00'], ['job_runs_at' => 'Use a time from 00:00 to 23:59, as HH:MM.']],
            [['job_runs_every' => 'weekly', 'job_runs_at' => ''], ['job_runs_at' => 'Use a time from 00:00 to 23:59, as HH:MM.']],
            [['job_runs_every' => 'hours', 'job_runs_hours' => '5'], ['job_runs_every' => 'Runs hours is not a value the form offers.']],
            [['job_runs_every' => 'monthly', 'job_runs_month_day' => '31'], ['job_runs_every' => 'Runs month_day is not a value the form offers.']],
            [['job_runs_every' => 'none'], ['job_runs_every' => 'Runs every must be one of hours, daily, weekly, monthly.']],
            [['job_runs_every' => null], ['job_runs_every' => 'Runs every must be one of hours, daily, weekly, monthly.']],
        ] as [$changes, $errors]) {
            $calls = [];
            $outcome = BackupJobsView::saveNew(self::post($fields, $base + $changes), ['d1'], 'admin', self::jobsPhp($calls));
            self::assertSame([], $calls, json_encode($changes));
            self::assertSame(['stored' => false, 'errors' => $errors, 'level' => '', 'message' => '', 'id' => '', 'name' => ''], $outcome);
        }
    }

    /**
     * SAFETY (critic finding 12): Keep everything is sent only when its
     * radio is chosen, and then with every count 0, so a job that keeps
     * everything is never thinned by its own forget; the Keep table is
     * sent with everything false and its counts; a post that chose neither
     * radio is refused and nothing is saved, never taken as a table.
     */
    public function testKeepEverythingIsSentExactlyAsItsRadioChooses(): void
    {
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        $base = ['job_name' => 'Site archive', 'job_sources' => ['files', 'db']];

        $calls = [];
        $outcome = BackupJobsView::saveNew(self::post($fields, $base + ['job_keep_mode' => 'everything']), ['d1'], 'admin', self::jobsPhp($calls));
        self::assertTrue($outcome['stored']);
        self::assertSame('Job Site archive saved', $outcome['message']);
        self::assertSame(['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0, 'last' => 0, 'everything' => true], self::sentPayload($calls[0])['keep']);
        $stored = BackupJobRules::values(self::sentPayload($calls[0]), ['d1'])['keep'];
        self::assertSame(['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0, 'last' => 0, 'everything' => true], $stored, 'stored as Keep everything');

        // Keep everything with the hidden table at 0 is no refusal: the counts are not read.
        $calls = [];
        $zero = ['job_keep_hourly' => '0', 'job_keep_daily' => '0', 'job_keep_weekly' => '0', 'job_keep_monthly' => '0', 'job_keep_last' => '0'];
        self::assertTrue(BackupJobsView::saveNew(self::post($fields, $base + $zero + ['job_keep_mode' => 'everything']), ['d1'], 'admin', self::jobsPhp($calls))['stored']);
        self::assertTrue(self::sentPayload($calls[0])['keep']['everything']);

        $calls = [];
        self::assertTrue(BackupJobsView::saveNew(self::post($fields, $base + ['job_keep_mode' => 'table', 'job_keep_hourly' => '24']), ['d1'], 'admin', self::jobsPhp($calls))['stored']);
        self::assertSame(['hourly' => '24', 'daily' => '14', 'weekly' => '8', 'monthly' => '12', 'yearly' => 0, 'last' => '0', 'everything' => false], self::sentPayload($calls[0])['keep'], 'the form sends no years line yet: it reads as 0');

        foreach ([null, '', 'archive', ['everything']] as $mode) {
            $calls = [];
            $outcome = BackupJobsView::saveNew(self::post($fields, $base + ['job_keep_mode' => $mode]), ['d1'], 'admin', self::jobsPhp($calls));
            self::assertSame([], $calls, 'no Keep choice: nothing is sent, ' . json_encode($mode));
            self::assertSame(['stored' => false, 'errors' => ['job_keep_mode' => 'Choose Keep table or Keep everything (archive).'], 'level' => '', 'message' => '', 'id' => '', 'name' => ''], $outcome);
        }
    }

    /** jobs.php's answer: stored, refused under fields, or refused as a whole. */
    public function testJobsPhpsAnswerToAddIsShownUnderItsFields(): void
    {
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        $post = self::post($fields, ['job_name' => 'Shops', 'job_sources' => ['files']]);

        $calls = [];
        self::assertSame(
            ['stored' => false, 'errors' => ['job_destination' => 'Choose a destination.'], 'level' => '', 'message' => '', 'id' => '', 'name' => ''],
            BackupJobsView::saveNew($post, ['d1'], 'admin', self::jobsPhp($calls, ['ok' => false, 'message' => 'Choose a destination.', 'errors' => ['destination' => 'Choose a destination.']]))
        );
        $outcome = BackupJobsView::saveNew($post, ['d1'], 'admin', self::jobsPhp($calls, ['error' => 'refused: runs at is not a value the form offers'], 2));
        self::assertSame(['stored' => false, 'errors' => ['job_name' => 'Runs at is not a value the form offers.'], 'level' => 'error', 'message' => 'Runs at is not a value the form offers.', 'id' => '', 'name' => ''], $outcome);
    }

    /**
     * The rows that are no fields of Plesk's form are placed by a script,
     * which must run once the form's markup exists: it stands after the
     * form. It places them in CONTENT's order (s-job-add items 2 to 9 as
     * far as this version builds them).
     */
    public function testAddJobsScriptStandsAfterTheFormAndPlacesTheRowsInContentsOrder(): void
    {
        $html = self::add();

        self::assertSame([], PageMarkup::scriptsBeforeForm($html));
        $config = PageMarkup::config($html, 'relical-job');
        self::assertSame(
            ['job_name', 'job_back_up', '#relical-job-subscriptions', '#relical-job-runs', '#relical-job-type', '#relical-job-keep', 'job_destination', '#relical-job-more'],
            $config['order']
        );
        foreach ($config['order'] as $part) {
            if ($part[0] === '#') {
                self::assertStringContainsString('id="' . substr($part, 1) . '"', $html, $part);
            } else {
                self::assertMatchesRegularExpression('/name="' . $part . '(\[\])?"/', $html, $part);
            }
        }
        $formEnd = (int) strrpos($html, '</form>');
        foreach (['id="relical-job-subscriptions"', 'id="relical-job-type"', 'id="relical-job-keep"', 'id="relical-job-runs"', 'id="relical-job-more"'] as $part) {
            self::assertGreaterThan($formEnd, (int) strpos($html, $part), $part . ' follows the form');
        }
        // Leave out log files stands in More options, in the Leave out row.
        self::assertSame('job_leave_out_logs', $config['names']['leave_out_logs']);
        self::assertSame(['button' => 'relical-job-more', 'box' => 'relical-job-more-box', 'logs' => 'relical-job-logs'], $config['more']);
        self::assertStringContainsString('<div id="relical-job-logs"></div>', $html);
        self::assertSame([], PageMarkup::duplicateIds($html));
        self::assertSame(1, substr_count($html, 'id="btn-send"'), 'one Plesk form');
    }

    /**
     * A browser runs each page script as it reaches it, so every row the
     * order list names by id must stand before the script that reads the
     * list, or the row stays below the form. And the rows that take in
     * Plesk's own fields (the Runs fields, the Keep radios and counts)
     * must end up inside the form, or Plesk's submit leaves those fields
     * out and Save is refused: on Add job, blank and after Duplicate, and
     * on the page of one job.
     */
    public function testEveryRowTheOrderListNamesStandsBeforeItsScriptAndItsFieldsStayInTheForm(): void
    {
        $pages = [
            'Add job' => [self::add(), 'relical-job', ['relical-runs-fields', 'relical-keep-fields', 'relical-keep-choice']],
            'Add job after Duplicate' => [self::add(self::DESTINATIONS, [], 334, self::fixtureRecords()[2]), 'relical-job', ['relical-runs-fields', 'relical-keep-fields', 'relical-keep-choice']],
            'the page of one job' => [self::edit(self::job(), self::runsResults(), self::locks()), 'relical-job', ['relical-runs-fields']],
        ];
        foreach ($pages as $page => [$html, $box, $receivers]) {
            self::assertNotSame([], PageMarkup::config($html, $box)['order'] ?? [], $page);
            self::assertSame([], PageMarkup::orderedIdsAfterScript($html, $box), $page . ': rows the script cannot find');
            self::assertSame([], PageMarkup::receiversOutsideForm($html, $box, $receivers), $page . ': fields left outside the form');
        }
        // The checks themselves: a row that follows the script, and a place for fields outside every ordered row, are caught.
        $late = '<form></form><div id="b" data-config="' . htmlspecialchars('{"order":["x","#r1","#r2"]}', ENT_QUOTES) . '"><div id="r1"><div id="f1"></div></div></div><script>document.getElementById(\'b\');</script><div id="r2"></div><div id="f2"></div>';
        self::assertSame(['#r2'], PageMarkup::orderedIdsAfterScript($late, 'b'));
        self::assertSame(['f2'], PageMarkup::receiversOutsideForm($late, 'b', ['f1', 'f2']));
    }

    /**
     * What the page script does with its lists: it walks the order list and
     * puts each row after the one before it, moves the five Keep counts
     * into the Keep row, puts Leave out log files under Website files and
     * shows it only while Website files is ticked. The lists alone prove
     * nothing if the script stops reading them.
     */
    public function testAddJobsScriptMovesTheRowsTheKeepCountsAndLeaveOutLogFiles(): void
    {
        $script = PageMarkup::script(self::add(), 'relical-job');

        self::assertMatchesRegularExpression(
            '/var previous = null; cfg\.order\.forEach\(function \(part\) \{ var node = .*? if \(!node\) \{ return; \} '
            . 'if \(previous && previous\.parentNode\) \{ previous\.parentNode\.insertBefore\(node, previous\.nextSibling\); \} previous = node; \}\);/',
            $script,
            'each row of the order list goes after the one before it'
        );
        self::assertMatchesRegularExpression(
            "/var keep = document\\.getElementById\\('relical-keep-fields'\\);.*?"
            . 'cfg\\.keep\\.forEach\\(function \\(name\\) \\{ var row = rowOf\\(name\\); if \\(row\\) \\{ keep\\.appendChild\\(row\\); \\} \\}\\);/',
            $script,
            'the five Keep counts go into the Keep row'
        );
        self::assertMatchesRegularExpression(
            "/var logs = document\\.getElementById\\(cfg\\.more\\.logs\\); var logsRow = rowOf\\(cfg\\.names\\.leave_out_logs\\); "
            . 'if \\(logs && logsRow\\) \\{ logs\\.appendChild\\(logsRow\\); \\}/',
            $script,
            'Leave out log files goes into More options'
        );
        self::assertMatchesRegularExpression(
            "/var on = \\(wholeRadio && wholeRadio\\.checked\\) \\|\\| \\(files && files\\.checked\\); logsRow\\.style\\.display = on \\? '' : 'none';.*?"
            . "files\\.addEventListener\\('change', showLogs\\);.*?showLogs\\(\\);/",
            $script,
            'it shows only while Website files is part of the job'
        );
        self::assertMatchesRegularExpression(
            "/if \\(cfg\\.backUp\\.built\\.indexOf\\(tick\\.value\\) < 0\\) \\{ return; \\} tick\\.disabled = !parts;/",
            $script,
            'the ticks are greyed unless "Only these parts:" is chosen'
        );
        self::assertMatchesRegularExpression(
            "/if \\(partsBox && partsRadio\\) \\{ under\\(partsBox, partsRadio\\); if \\(sourcesRow\\) \\{ partsBox\\.insertBefore\\(sourcesRow, partsBox\\.firstChild\\); \\} \\}/",
            $script,
            'the ticks stand under "Only these parts:"'
        );
        self::assertMatchesRegularExpression(
            "/if \\(coversRow && coversChoice\\) \\{ coversChoice\\.appendChild\\(coversRow\\); \\}/",
            $script,
            'the Subscriptions radios stand in their row'
        );
        self::assertMatchesRegularExpression(
            "/\\['runs_every', 'runs_hours'\\]\\.forEach\\(function \\(key\\) \\{ var input = field\\(key\\); if \\(input\\) \\{ input\\.addEventListener\\('change', showG13\\); \\} \\}\\);/",
            $script,
            'the G13 line follows Runs'
        );
    }

    /**
     * CONTENT s-job-add item 9: one row of five small number fields, each
     * with its name before it, the helper under it and the G13 line. The
     * five stay Plesk's fields, so their names and refusals are as built.
     */
    public function testTheKeepTableIsOneRow(): void
    {
        $html = self::add();
        $config = PageMarkup::config($html, 'relical-job');

        self::assertSame(['job_keep_hourly', 'job_keep_daily', 'job_keep_weekly', 'job_keep_monthly', 'job_keep_last'], $config['keep']);
        self::assertSame(1, preg_match('#<div class="relical-dest-rows relical-job-plain" id="relical-job-keep">(.*?)<div class="relical-sub-option" id="relical-keep-everything">#s', $html, $m));
        self::assertMatchesRegularExpression(
            '#^\s*<div class="relical-row"><span class="relical-label">Keep</span><div><div id="relical-keep-choice"></div>\s*'
            . '<div class="relical-sub-option" id="relical-keep-table"><div class="relical-keep" id="relical-keep-fields"></div>'
            . '<span class="relical-hint">Last keeps the newest backups, whatever their age</span>'
            . '<span class="relical-hint" id="relical-g13" hidden></span></div>\s*$#',
            $m[1]
        );
        self::assertStringNotContainsString('<span>Keep table</span>', $html, 'Keep is no plain row');
        self::assertSame(1, substr_count($html, 'Last keeps the newest backups, whatever their age'), 'the helper is the row\'s, not the Last field\'s');
        foreach (BackupJobsView::KEEP_ELEMENTS as $name) {
            self::assertSame(1, substr_count($html, 'name="' . $name . '"'), $name);
        }
    }

    // ----- Duplicate -----

    /**
     * Duplicate opens Add job filled from the job (Runs and Keep included)
     * with Name "Copy of (name)" and the grey line under the title.
     */
    public function testDuplicateFillsAddJobFromTheJob(): void
    {
        [$hourly, $weekly, $archive] = self::fixtureRecords();
        $values = self::values(BackupJobsView::addFields(self::DESTINATIONS, $hourly));
        self::assertSame('Copy of Hourly sites', $values('job_name'));
        self::assertSame(['files', 'db'], $values('job_sources'));
        self::assertSame('1', $values('job_leave_out_logs'));
        self::assertSame('d1', $values('job_destination'));
        self::assertSame(['hours', '1', '15'], [$values('job_runs_every'), $values('job_runs_hours'), $values('job_runs_minute')]);
        self::assertSame('table', $values('job_keep_mode'));
        self::assertSame(['24', '7', '0', '0', '0'], array_map($values, array_values(BackupJobsView::KEEP_ELEMENTS)));

        $values = self::values(BackupJobsView::addFields(self::DESTINATIONS, $weekly));
        self::assertSame(['weekly', 'sunday', '03:00'], [$values('job_runs_every'), $values('job_runs_weekday'), $values('job_runs_at')]);

        $html = self::add(['d1' => 'Backup server', 'd2' => 'Second server'], [], 334, $archive);
        self::assertStringContainsString('<p class="relical-muted" id="relical-filled-from">Filled from the job Site archive. Saved, the new job backs up again on its own; it does not copy what Site archive has already stored.</p>', $html);
        self::assertStringContainsString('<input name="job_name" value="Copy of Site archive"', $html);
        self::assertStringContainsString('<option value="d1" selected>Backup server</option>', $html, 'the job\'s destination, not "Choose a destination"');
        self::assertStringContainsString('<option value="daily" selected>Daily</option>', $html);
        self::assertStringContainsString('<input name="job_runs_at" value="01:00">', $html);
        self::assertLessThan(strpos($html, 'id="plesk-form"'), strpos($html, 'id="relical-filled-from"'), 'under the title, above the form');
        self::assertSame([], PageMarkup::duplicateIds($html));
        self::assertSame([], PageMarkup::scriptsBeforeForm($html));
        self::assertStringNotContainsString('Choosing a starting point', $html, 'Start from waits for slice 4');
    }

    /**
     * SAFETY (critic finding 12): Duplicate of a job that keeps everything
     * opens with Keep everything chosen, and its Save sends everything true.
     */
    public function testDuplicateOfAKeepEverythingJobKeepsEverything(): void
    {
        $archive = self::fixtureRecords()[2];
        self::assertTrue($archive['keep']['everything']);
        $fields = BackupJobsView::addFields(self::DESTINATIONS, $archive);
        $html = self::add(self::DESTINATIONS, [], 334, $archive);

        self::assertStringContainsString('<label><input type="radio" name="job_keep_mode" value="everything" checked>Keep everything (archive)</label>', $html);
        self::assertStringContainsString('<label><input type="radio" name="job_keep_mode" value="table">Keep table</label>', $html);
        // Its table shows the blank job's counts, should Keep table be chosen.
        self::assertSame(['0', '14', '8', '12', '0'], array_map(self::values($fields), array_values(BackupJobsView::KEEP_ELEMENTS)));

        $calls = [];
        $outcome = BackupJobsView::saveNew(self::post($fields, []), ['d1'], 'admin', self::jobsPhp($calls));
        self::assertTrue($outcome['stored']);
        $sent = self::sentPayload($calls[0]);
        self::assertSame('Copy of Site archive', $sent['name']);
        self::assertSame(['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0, 'last' => 0, 'everything' => true], $sent['keep']);
        self::assertSame($archive['runs'], $sent['runs']);
        self::assertSame($archive['sources'], $sent['sources']);
        self::assertSame('d1', $sent['destination']);
    }

    public function testDuplicatesNameIsCutToTheLongestNameAJobTakes(): void
    {
        $long = str_repeat('é', 100);
        self::assertSame('Copy of ' . str_repeat('é', 92), BackupJobsView::duplicateName($long));
        self::assertSame(100, mb_strlen(BackupJobsView::duplicateName($long)));
        self::assertSame('Copy of a', BackupJobsView::duplicateName('a'));
        self::assertSame('Copy of', BackupJobsView::duplicateName(str_repeat(' ', 92) . 'x'), 'no space left at the end');
    }

    /** A job slice 1 saved without Runs is copied with the blank job's Runs: Add job has no Run now only. */
    public function testDuplicateOfAJobSavedWithoutRunsGetsTheBlankJobsRuns(): void
    {
        $values = self::values(BackupJobsView::addFields(self::DESTINATIONS, self::sliceOneRecord()));
        self::assertSame(['daily', '01:00'], [$values('job_runs_every'), $values('job_runs_at')]);
        self::assertSame('Copy of Website backup', $values('job_name'));
    }

    /**
     * What only a browser shows (Chromium on Plesk Obsidian 18.0.81): Plesk
     * styles a form row's name and value through three classes and gives
     * every div of a tick group display: block. A rule of ours with two
     * classes, or the hidden attribute alone, loses to them: the Keep
     * counts stand as five lines, and Leave out log files shows while
     * Website files is unticked. So both boxes are styled by id.
     */
    public function testTheKeepCountsAndLeaveOutLogFilesAreStyledByIdSoPlesksRulesDoNotWin(): void
    {
        $html = self::add();

        self::assertMatchesRegularExpression(
            '/#relical-keep-fields \.form-row > \*, #relical-job-logs \.form-row > \* \{[^}]*width: auto;[^}]*float: none;[^}]*margin: 0;[^}]*\}/',
            $html,
            'the name and the value of a Keep count take their own width, so the five stand in one row'
        );
        self::assertStringContainsString('#relical-job-logs[hidden] { display: none; }', $html, 'hidden stays hidden inside a tick group');
        self::assertDoesNotMatchRegularExpression(
            '/(?<![#\w-])\.relical-keep \.form-row > \*/',
            $html,
            'no class rule is left to lose to Plesk\'s'
        );
        self::assertStringContainsString('.relical-dest-rows .relical-label { width: 216px;', $html, 'plain rows start where the fields start');
    }

    /**
     * The same holds for the Runs row, and for the Keep counts now that
     * they stand inside Keep table, a div of the Keep radio group: the row
     * boxes are flex by id, and only Leave out log files (a tick with its
     * name after it) turns its row round. A class rule that turned every
     * sub-option's row round put each Keep count's field before its name.
     */
    public function testTheRunsRowAndTheKeepCountsStandAsOneRowStyledById(): void
    {
        $html = self::add();
        self::assertSame(3, preg_match_all('#<style type="text/css">(.*?)</style>#s', $html, $m), 'the Destinations tab\'s styles, the shared "Not available yet" ones and the Jobs tab\'s');
        $css = (string) preg_replace('#/\*.*?\*/#s', '', implode("\n", $m[1]));
        $rules = [];
        foreach (explode('}', $css) as $rule) {
            if (str_contains($rule, '{')) {
                [$selectors, $body] = explode('{', $rule, 2);
                foreach (explode(',', $selectors) as $selector) {
                    $rules[] = [trim($selector), $body];
                }
            }
        }

        $body = static function (string $selector) use ($rules): string {
            $found = '';
            foreach ($rules as [$name, $text]) {
                if ($name === $selector) {
                    $found .= $text;
                }
            }
            return $found;
        };
        self::assertStringContainsString('display: flex', $body('#relical-runs-fields'), 'the Runs fields stand in one row');
        self::assertStringContainsString('display: flex', $body('#relical-keep-fields'), 'the five Keep counts stand in one row inside the tick group');
        foreach (['#relical-runs-fields .form-row > *', '#relical-keep-fields .form-row > *'] as $selector) {
            self::assertMatchesRegularExpression('/width: auto;.*float: none;.*margin: 0;/s', $body($selector), $selector);
        }
        foreach (['#relical-runs-fields .form-row', '#relical-keep-fields .form-row'] as $selector) {
            self::assertStringContainsString('display: flex', $body($selector), $selector);
        }
        self::assertStringContainsString('flex-direction: row-reverse', $body('#relical-job-logs .form-row'), 'Leave out log files keeps its tick before its name');

        foreach ($rules as [$selector, $text]) {
            if (str_contains($text, 'row-reverse')) {
                self::assertStringStartsWith('#relical-job-logs ', $selector, 'no row-reverse reaches the Keep counts or Runs');
            }
            self::assertDoesNotMatchRegularExpression('/(?<![#\w-])\.relical-(runs|keep|sub-option)\b/', $selector, 'no class rule is left to lose to Plesk\'s: ' . $selector);
        }
    }

    /**
     * The CSS of a page: each selector with its body, comments left out.
     *
     * @return list<array{string, string}>
     */
    private static function cssRules(string $html): array
    {
        preg_match_all('#<style type="text/css">(.*?)</style>#s', $html, $m);
        $css = (string) preg_replace('#/\*.*?\*/#s', '', implode("\n", $m[1]));
        $rules = [];
        foreach (explode('}', $css) as $rule) {
            if (str_contains($rule, '{')) {
                [$selectors, $body] = explode('{', $rule, 2);
                foreach (explode(',', $selectors) as $selector) {
                    $rules[] = [trim($selector), $body];
                }
            }
        }

        return $rules;
    }

    /** @param list<array{string, string}> $rules */
    private static function cssBody(array $rules, string $selector): string
    {
        $found = '';
        foreach ($rules as [$name, $text]) {
            if ($name === $selector) {
                $found .= $text;
            }
        }

        return $found;
    }

    /**
     * Measured in Chromium on Plesk Obsidian 18.0.81 (12 November 2026):
     * a rule that hid the name of every form row inside #relical-keep-choice
     * also hid the names of the five Keep counts, which stand there once
     * Keep table is moved in; "Keep table" stood under the counts, because
     * the table went right after the radio input, before the box that holds
     * the radio's label; and the Keep value stood 216 px too far right,
     * because the mode row's field-value kept Plesk's left margin inside
     * our row. Now only the mode row's own name is hidden, its field-value
     * has no margin, padding, width or float, and each sub-option box goes
     * at the end of its radio's indent-box (radio, label, then the box).
     */
    public function testTheKeepRowHidesOnlyTheModeRowsNameAndPutsEachBoxUnderItsRadiosLabel(): void
    {
        foreach (['Add job' => self::add(), 'Add job after Duplicate' => self::add(self::DESTINATIONS, [], 334, self::fixtureRecords()[2])] as $page => $html) {
            $rules = self::cssRules($html);
            self::assertStringContainsString('display: none', self::cssBody($rules, '#relical-keep-choice > .form-row > .field-name'), $page);
            $value = self::cssBody($rules, '#relical-keep-choice > .form-row > .field-value');
            foreach (['margin: 0;', 'padding: 0;', 'width: auto;', 'float: none;'] as $declaration) {
                self::assertStringContainsString($declaration, $value, $page . ': the mode row\'s field-value ' . $declaration);
            }
            foreach ($rules as [$selector]) {
                self::assertDoesNotMatchRegularExpression('/#relical-keep-choice\s+(?!>)/', $selector, $page . ': no rule reaches every row inside the Keep row: ' . $selector);
            }

            $script = PageMarkup::script($html, 'relical-job');
            self::assertMatchesRegularExpression(
                "/function under\\(node, radio\\) \\{ var box = radio\\.closest \\? radio\\.closest\\('\\.indent-box'\\) : null; if \\(box\\) \\{ box\\.appendChild\\(node\\); \\} \\}/",
                $script,
                $page . ': a box goes at the end of its radio\'s indent-box, after the label\'s box'
            );
            self::assertMatchesRegularExpression(
                '/if \\(choice && modeRow\\) \\{ choice\\.appendChild\\(modeRow\\); \\} if \\(table && tableRadio\\) \\{ under\\(table, tableRadio\\); \\} if \\(everything && everythingRadio\\) \\{ under\\(everything, everythingRadio\\); \\}/',
                $script,
                $page
            );
            self::assertStringNotContainsString('after(table, tableRadio)', $script, $page . ': not after the radio input, before its label');
            self::assertStringNotContainsString('after(everything, everythingRadio)', $script, $page);
        }
    }

    /**
     * Measured in the same browser: the Runs select started 6 px right of
     * the value column, because the name box of a field whose label is
     * hidden (How often, Hours between runs) is empty but still a flex
     * item, and the row's gap stood before the select. Both name boxes are
     * taken out of the flow by their rows' ids (Plesk gives a row the id
     * <element>-form-row); their labels stay for screen readers.
     */
    public function testTheRunsRowsEmptyNameBoxesAreOutOfTheFlow(): void
    {
        foreach (['Add job' => self::add(), 'the page of one job' => self::edit(self::job(), self::runsResults(), self::locks())] as $page => $html) {
            $rules = self::cssRules($html);
            foreach (['job_runs_every', 'job_runs_hours'] as $name) {
                $body = self::cssBody($rules, '#' . $name . '-form-row > .field-name');
                self::assertStringContainsString('position: absolute;', $body, $page . ' ' . $name);
                self::assertStringContainsString('width: 1px;', $body, $page . ' ' . $name);
            }
            $at = array_search('#job_runs_every-form-row > .field-name', array_column($rules, 0), true);
            $general = array_search('#relical-runs-fields .form-row > *', array_column($rules, 0), true);
            self::assertIsInt($at, $page);
            self::assertIsInt($general, $page);
            self::assertGreaterThan($general, $at, $page . ': it follows the rule of every Runs field it overrides');
        }
    }

    // ----- the page of one job -----

    public function testTheJobPageShowsItsFactsTheToolbarAndTheSavedJobAsText(): void
    {
        $html = self::edit(self::job(), self::fixtureResults(), self::locks());

        self::assertMatchesRegularExpression('#<td>Status</td>\s*<td><span class="relical-pill relical-pill-ok">OK</span> last run 11 Nov 2026 04:00 &middot; <a href="/index/log">Log</a></td>#', $html);
        self::assertMatchesRegularExpression('#<td>Newest good backup</td><td>11 Nov 2026 04:00</td>#', $html);
        // report-jobs.json gives j1 no next run.
        self::assertMatchesRegularExpression('#<td>Next run</td><td>—</td>#', $html);
        self::assertStringContainsString('<button type="submit" class="relical-button" id="relical-run-now">Run now</button>', $html);
        self::assertStringNotContainsString('http-equiv="refresh"', $html);

        // Name, Runs and Leave out log files are fields; Back up,
        // Subscriptions, Backup type, Keep and Destination are text, each
        // its own row (SCREENS-3 7b).
        preg_match_all('/<input name="([^"]+)"/', $html, $m);
        self::assertSame(['job_name', 'job_runs_minute', 'job_runs_at'], $m[1]);
        self::assertStringContainsString('<select name="job_runs_every"><option value="hours">Every N hours</option><option value="daily" selected>Daily</option>', $html);
        foreach ([
            ['relical-job-saved', 'Back up', 'Only these parts: Website files, Databases'],
            ['relical-job-saved-subscriptions', 'Subscriptions', 'The whole server'],
            ['relical-job-type', 'Backup type', 'Incremental'],
            ['relical-job-saved-destination', 'Destination', 'Backup server'],
        ] as [$id, $label, $value]) {
            self::assertStringContainsString(sprintf('id="%s">' . "\n", $id), $html, $id);
            self::assertStringContainsString(sprintf('<span class="relical-label">%s</span><div><span>%s</span>', $label, $value), $html, $label);
        }
        self::assertStringContainsString('<span class="relical-label">Keep</span><div><span>Hourly 0 · Daily 14 · Weekly 8 · Monthly 12 · Last 0</span>', $html);
        self::assertStringContainsString('<span class="relical-hint">334 subscriptions</span>', $html);
        self::assertStringContainsString('A run stores what it finds. Something added and deleted again between two runs is not stored.', $html);
        // The line that says what cannot be changed yet, under Name.
        self::assertStringContainsString('<p class="relical-muted" id="relical-job-fixed">' . self::escaped(BackupJobsView::FIXED_LINE) . '</p>', $html);
        // Delete is shown disabled with its grey note (7a).
        self::assertStringContainsString('<span class="relical-button" aria-disabled="true" id="relical-job-delete">Delete</span> <span class="relical-not-available">Not available yet</span>', $html);
        // Leave out log files is the live tick of More options, not a text row.
        self::assertStringContainsString('<input type="checkbox" name="job_leave_out_logs" value="1" checked>', $html);
        self::assertStringNotContainsString('<span class="relical-label">Leave out log files</span>', $html);
        self::assertStringNotContainsString('job_keep_mode', $html, 'Keep is no field of a saved job');
        foreach (['Check now', 'What it covers', 'When you save', 'When you press Run now', 'Save and run now'] as $absent) {
            self::assertStringNotContainsString($absent, $html, $absent);
        }
        self::assertSame([], PageMarkup::duplicateIds($html));
    }

    /**
     * SCREENS-3 7b: a whole-subscription job shows "The whole subscription"
     * with 6c's two helper lines; a job of release 1 to 3 shows its parts.
     */
    public function testTheJobPageSaysWhetherItBacksUpTheWholeSubscription(): void
    {
        $whole = self::edit(self::wholeJob(), self::fixtureResults(), self::locks());
        self::assertStringContainsString('<span class="relical-label">Back up</span><div><span>The whole subscription</span>'
            . '<span class="relical-hint">Website files, databases, mail and Plesk configuration of each subscription.</span>'
            . '<span class="relical-hint">Plesk configuration is not available yet; until it is, the job backs up the other three.</span>', $whole);
        self::assertSame('The whole subscription', BackupJobsView::backUpText(self::wholeJob()));

        // A record of releases 1 to 3 opens with its parts and no helper lines.
        self::assertSame('Only these parts: Website files, Databases', BackupJobsView::backUpText(self::job()));
        self::assertSame('Only these parts: Mail', BackupJobsView::backUpText(self::job('Mail only', BackupJobRules::DEFAULT_KEEP, ['mail'])));
        $parts = self::edit(self::job(), self::fixtureResults(), self::locks());
        self::assertStringNotContainsString('Website files, databases, mail and Plesk configuration of each subscription.', $parts);
    }

    /** CONTENT: Run now · Turn off · Duplicate, in that order, each a control with its own text in its markup. */
    public function testTheToolbarIsRunNowTurnOffAndDuplicate(): void
    {
        $html = self::edit(self::fixtureRecords()[0], self::runsResults(), self::locks());

        self::assertSame(1, preg_match(
            '#<form method="post" action="/modules/relical/index.php/jobs/turn-off" id="relical-switch-form" class="relical-run-now">\s*'
            . '<input type="hidden" name="forgery_protection_token" value="' . PageMarkup::TOKEN . '">\s*'
            . '<input type="hidden" name="job_id" value="j1">\s*'
            . '<input type="hidden" name="job_rev" value="2">\s*'
            . '<button type="submit" class="relical-button" id="relical-turn-off">Turn off</button>\s*</form>#',
            $html
        ));
        self::assertStringContainsString('<a class="relical-button" id="relical-duplicate" href="/modules/relical/index.php/jobs/add?from=j1">Duplicate</a>', $html);
        $at = -1;
        foreach (['>Run now</button>', '>Turn off</button>', '>Duplicate</a>'] as $part) {
            self::assertGreaterThan($at, $at = (int) strpos($html, $part), $part);
        }
        self::assertStringNotContainsString('Turn on', $html);
        self::assertMatchesRegularExpression('#<td>Status</td>\s*<td>&ndash; &middot; <a href="/index/log">Log</a></td>#', $html, 'on, never run');
        self::assertMatchesRegularExpression('#<td>Next run</td><td>12 Nov 2026 12:15</td>#', $html, 'the report\'s wall time');
    }

    /** An off job: Status Off with when it was turned off, Next run "—", Turn on in place of Turn off; Run now stays. */
    public function testTheJobPageOfAnOffJob(): void
    {
        $weekly = self::fixtureRecords()[1];
        self::assertFalse($weekly['enabled']);
        $html = self::edit($weekly, self::runsResults(), self::locks());

        self::assertMatchesRegularExpression('#<td>Status</td>\s*<td><span class="relical-pill relical-pill-off">Off</span> Turned off 10 Nov 2026 14:30 &middot; <a href="/index/log">Log</a></td>#', $html);
        self::assertMatchesRegularExpression('#<td>Next run</td><td>—</td>#', $html);
        self::assertStringContainsString('action="/modules/relical/index.php/jobs/turn-on" id="relical-switch-form"', $html);
        self::assertStringContainsString('<button type="submit" class="relical-button" id="relical-turn-on">Turn on</button>', $html);
        self::assertStringNotContainsString('Turn off', $html);
        self::assertStringContainsString('id="relical-run-now">Run now</button>', $html);
        self::assertStringContainsString('<select name="job_runs_every"><option value="hours">Every N hours</option><option value="daily">Daily</option><option value="weekly" selected>Weekly</option>', $html);

        // Its own run still shows Running.
        self::assertStringContainsString('<span class="relical-pill relical-pill-info">Running</span>', self::edit($weekly, self::runsResults(), self::locks(false, ['j2'])));
    }

    /** A job that keeps everything shows it as text with its grey line. */
    public function testTheJobPageOfAKeepEverythingJob(): void
    {
        $html = self::edit(self::fixtureRecords()[2], self::runsResults(), self::locks());

        self::assertStringContainsString('<span class="relical-label">Keep</span><div><span>Keep everything (archive)</span><span class="relical-hint">Nothing is thinned out: every restore point stays, so anything deleted later can still be restored. Storage grows with every run.</span>', $html);
        self::assertMatchesRegularExpression('#<td>Next run</td><td>12 Nov 2026 01:00</td>#', $html);
    }

    /** A job slice 1 saved without Runs: one more choice in the Runs select, chosen; Next run "—". */
    public function testTheJobPageOfAJobSavedWithoutRuns(): void
    {
        $html = self::edit(self::sliceOneRecord(), self::fixtureResults(), self::locks());

        self::assertStringContainsString('<select name="job_runs_every"><option value="none" selected>When you press Run now</option><option value="hours">Every N hours</option><option value="daily">Daily</option>', $html);
        self::assertMatchesRegularExpression('#<td>Next run</td><td>—</td>#', $html);
        self::assertStringContainsString('<span class="relical-label">Keep</span><div><span>Hourly 0 · Daily 14 · Weekly 8 · Monthly 12 · Last 0</span><span class="relical-hint">Hourly is 0, so of each day only its last copy is kept.</span>', $html);
        self::assertSame([], PageMarkup::duplicateIds($html));
        self::assertSame('none', self::values(BackupJobsView::jobFields(self::sliceOneRecord()))('job_runs_every'));
        self::assertStringNotContainsString('When you press Run now', self::edit(self::job(), self::fixtureResults(), self::locks()), 'only for a job saved without Runs');
    }

    /**
     * The job page carries one Plesk form, its own; Run now and Turn off
     * (Turn on) are controls of their own, with their own ids and their
     * words in the markup, posting the job and Plesk's forgery token as a
     * Plesk form would. CONTENT: the facts, then the toolbar, then the
     * form: Name, the saved values, Runs, Keep.
     */
    public function testTheJobPageHasOnePleskFormAndItsControlsOfTheirOwn(): void
    {
        foreach ([self::job(), self::fixtureRecords()[1], self::sliceOneRecord()] as $record) {
            $html = self::edit($record, self::runsResults(), self::locks());

            self::assertSame([], PageMarkup::duplicateIds($html));
            self::assertSame(1, substr_count($html, 'id="btn-send"'));
            self::assertSame(3, preg_match_all('#<form\b#', $html), 'one Plesk form, Run now and Turn off or Turn on');
            self::assertSame(1, preg_match(
                '#<form method="post" action="/modules/relical/index.php/jobs/run" id="relical-run-now-form" class="relical-run-now">\s*'
                . '<input type="hidden" name="forgery_protection_token" value="' . PageMarkup::TOKEN . '">\s*'
                . '<input type="hidden" name="job_id" value="' . $record['id'] . '">\s*'
                . '<button type="submit" class="relical-button" id="relical-run-now">Run now</button>\s*</form>#',
                $html
            ));
            self::assertLessThan(strpos($html, 'id="relical-run-now-form"'), strpos($html, '<td>Next run</td>'), 'the facts, then the toolbar');
            self::assertLessThan(strpos($html, 'id="plesk-form"'), strpos($html, 'id="relical-duplicate"'), 'the toolbar, then the form');
            self::assertSame([], PageMarkup::scriptsBeforeForm($html));
            $at = (int) strpos($html, '</form>', (int) strpos($html, 'id="plesk-form"'));
            foreach (['id="relical-job-fixed"', 'id="relical-job-saved"', 'id="relical-job-saved-subscriptions"', 'id="relical-job-runs"', 'id="relical-job-saved-keep"', 'id="relical-job-more"'] as $part) {
                self::assertGreaterThan($at, $at = (int) strpos($html, $part), $part . ' follows');
            }
        }
        $html = self::edit(self::job(), self::fixtureResults(), self::locks());
        self::assertSame(
            ['job_name', '#relical-job-fixed', '#relical-job-saved', '#relical-job-saved-subscriptions', '#relical-job-runs', '#relical-job-type', '#relical-job-saved-keep', '#relical-job-saved-destination', '#relical-job-more'],
            PageMarkup::config($html, 'relical-job')['order']
        );
        $script = (string) preg_replace('/\s+/', ' ', (string) preg_replace('#^\s*//.*$#m', '', substr($html, (int) strrpos($html, '<script'))));
        self::assertMatchesRegularExpression('/var previous = null; cfg\.order\.forEach\(function \(part\) \{ var node = .*? previous = node; \}\);/', $script, 'Name, the saved values, Runs, Keep');
        self::assertMatchesRegularExpression("/document\\.querySelectorAll\\('\\.relical-toolbar input\\[name=\"forgery_protection_token\"\\]'\\);/", $script, 'every toolbar form gets the token');
    }

    public function testRunNowTakesPlesksTokenFromTheJobsForm(): void
    {
        self::assertSame(PageMarkup::TOKEN, BackupJobsView::formToken(PageMarkup::pleskForm('')));
        self::assertSame('ab12', BackupJobsView::formToken('<input value="ab12" type="hidden" name="forgery_protection_token">'));
        self::assertSame('', BackupJobsView::formToken('<form></form>'));
        self::assertSame('', BackupJobsView::formToken('<input type="hidden" name="forgery_protection_token" value="a&quot;b">'), 'a token is hex digits only');
    }

    public function testTheJobPageWithDatabasesOnlyHasNoLogFilesTick(): void
    {
        $record = self::job('Databases', BackupJobRules::DEFAULT_KEEP, ['db']);
        $html = self::edit($record, self::fixtureResults(), self::locks());

        self::assertStringContainsString('<span class="relical-label">Back up</span><div><span>Only these parts: Databases</span>', $html);
        self::assertStringNotContainsString('name="job_leave_out_logs"', $html, 'no tick for a job without Website files');
        self::assertStringContainsString('<span class="relical-label">Leave out</span>', $html, 'the row stays, with the parts that are not built');
        // Its save keeps the saved value, whatever is posted.
        $calls = [];
        BackupJobsView::saveJob(self::post(BackupJobsView::jobFields($record), ['job_leave_out_logs' => '1']), $record, 'admin', self::jobsPhp($calls));
        self::assertSame($record['leave_out_logs'], BackupJobRules::setPayload($calls[0][3])['leave_out_logs']);
    }

    /** SCREENS-3 7b: the tick shows the saved value and its post changes it. */
    public function testTheJobPageShowsLeaveOutLogFilesAsATick(): void
    {
        $off = self::edit(self::job('Website backup', BackupJobRules::DEFAULT_KEEP, ['files', 'db'], false), self::fixtureResults(), self::locks());
        self::assertStringContainsString('<input type="checkbox" name="job_leave_out_logs" value="1">', $off);
        self::assertStringNotContainsString('<input type="checkbox" name="job_leave_out_logs" value="1" checked>', $off);

        $record = self::job('Website backup', BackupJobRules::DEFAULT_KEEP, ['files', 'db'], true);
        self::assertStringContainsString('<input type="checkbox" name="job_leave_out_logs" value="1" checked>', self::edit($record, self::fixtureResults(), self::locks()));

        $calls = [];
        BackupJobsView::saveJob(self::post(BackupJobsView::jobFields($record), ['job_leave_out_logs' => '0']), $record, 'admin', self::jobsPhp($calls));
        self::assertFalse(BackupJobRules::setPayload($calls[0][3])['leave_out_logs'], 'the tick taken off is sent off');
        $calls = [];
        BackupJobsView::saveJob(self::post(BackupJobsView::jobFields($record), ['job_leave_out_logs' => null]), $record, 'admin', self::jobsPhp($calls));
        self::assertTrue(BackupJobRules::setPayload($calls[0][3])['leave_out_logs'], 'a post without the field keeps the saved value');

        // Plesk's form gives an unposted tick as its unticked value "0"; the
        // page reads only what the post carries, so a post without the
        // field (the lab's set_runs) still keeps the saved value (7b).
        $zend = static fn (string $element): mixed => $element === 'job_leave_out_logs' ? '0' : self::post(BackupJobsView::jobFields($record), [])($element);
        $posted = array_column(BackupJobsView::jobFields($record), 'value', 'name');
        unset($posted['job_leave_out_logs']);
        $calls = [];
        BackupJobsView::saveJob(BackupJobsView::postedOnly($zend, $posted), $record, 'admin', self::jobsPhp($calls));
        self::assertTrue(BackupJobRules::setPayload($calls[0][3])['leave_out_logs']);
        $calls = [];
        BackupJobsView::saveJob(BackupJobsView::postedOnly($zend, $posted + ['job_leave_out_logs' => '0']), $record, 'admin', self::jobsPhp($calls));
        self::assertFalse(BackupJobRules::setPayload($calls[0][3])['leave_out_logs'], 'the posted "0" of the unticked tick');
        self::assertSame('0', BackupJobsView::postedOnly($zend, ['job_leave_out_logs' => '0'])('job_leave_out_logs'));
        self::assertNull(BackupJobsView::postedOnly($zend, [])('job_leave_out_logs'));
        self::assertSame(['files'], BackupJobsView::postedOnly(static fn (string $e): mixed => ['files'], ['job_sources' => ['files']])('job_sources'), 'a list is posted under its name without []');
    }

    /** Save on the job page sends the name and Runs from the page's revision. */
    public function testTheJobPagesSaveSendsTheNameAndRuns(): void
    {
        $hourly = self::fixtureRecords()[0];
        $fields = BackupJobsView::jobFields($hourly);

        $calls = [];
        $outcome = BackupJobsView::saveJob(self::post($fields, ['job_name' => 'Shops hourly', 'job_runs_every' => 'hours', 'job_runs_hours' => '3', 'job_runs_minute' => '5']), $hourly, 'admin', self::jobsPhp($calls, ['ok' => true, 'message' => '', 'record' => ['name' => 'Shops hourly']]));
        self::assertSame(['stored' => true, 'errors' => [], 'level' => 'info', 'message' => 'Job Shops hourly saved', 'id' => '', 'name' => 'Shops hourly'], $outcome);
        self::assertSame('set', $calls[0][0]);
        self::assertSame(['j1', 'admin'], [$calls[0][1], $calls[0][2]]);
        self::assertSame(['rev' => 2, 'name' => 'Shops hourly', 'runs' => ['every' => 'hours', 'hours' => 3, 'minute' => 5, 'at' => '', 'weekday' => '', 'month_day' => ''], 'leave_out_logs' => $hourly['leave_out_logs']], BackupJobRules::setPayload($calls[0][3]), 'the saved Leave out log files, while the page has no tick for it');
        $calls = [];
        $logsKept = array_replace($hourly, ['leave_out_logs' => !$hourly['leave_out_logs']]);
        BackupJobsView::saveJob(self::post(BackupJobsView::jobFields($logsKept), []), $logsKept, 'admin', self::jobsPhp($calls));
        self::assertSame(!$hourly['leave_out_logs'], BackupJobRules::setPayload($calls[0][3])['leave_out_logs']);

        // A job slice 1 saved keeps Run now only, or takes Runs.
        $slice1 = self::sliceOneRecord();
        $calls = [];
        BackupJobsView::saveJob(self::post(BackupJobsView::jobFields($slice1), []), $slice1, 'admin', self::jobsPhp($calls));
        self::assertNull(BackupJobRules::setPayload($calls[0][3])['runs']);
        $calls = [];
        BackupJobsView::saveJob(self::post(BackupJobsView::jobFields($slice1), ['job_runs_every' => 'daily']), $slice1, 'admin', self::jobsPhp($calls));
        self::assertSame(BackupJobRules::DEFAULT_RUNS, BackupJobRules::setPayload($calls[0][3])['runs']);

        // A job with Runs cannot be set back to Run now only, and a bad time is refused under its field.
        $calls = [];
        self::assertSame(['job_runs_every' => 'Runs every must be one of hours, daily, weekly, monthly.'], BackupJobsView::saveJob(self::post($fields, ['job_runs_every' => 'none']), $hourly, 'admin', self::jobsPhp($calls))['errors']);
        self::assertSame(['job_runs_minute' => 'Use a minute from 0 to 59.'], BackupJobsView::saveJob(self::post($fields, ['job_runs_minute' => '75']), $hourly, 'admin', self::jobsPhp($calls))['errors']);
        self::assertSame([], $calls);
    }

    // ----- Back up: what the form posts -----

    /**
     * SAFETY: what Add a job posts decides which parts every new job backs
     * up, Mail included (SCREENS-3 6c; rule 22). "The whole subscription"
     * sends whole_subscription true and every part this version builds;
     * "Only these parts:" sends the ticks. A post with no Back up reads as
     * parts when a tick is posted, else as the whole subscription.
     */
    public function testBackUpDecidesWholeSubscriptionAndTheParts(): void
    {
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        $base = ['job_name' => 'Daily backup'];

        $calls = [];
        self::assertTrue(BackupJobsView::saveNew(self::post($fields, $base), ['d1'], 'admin', self::jobsPhp($calls))['stored'], 'the blank form: the whole subscription');
        $sent = self::sentPayload($calls[0]);
        self::assertTrue($sent['whole_subscription']);
        self::assertSame(['files', 'db', 'mail'], $sent['sources']);
        self::assertSame(['files', 'db', 'mail'], BackupJobRules::BUILT_SOURCES);

        // The ticks are greyed with the whole subscription, so whatever
        // they hold the parts sent are the built ones.
        $calls = [];
        BackupJobsView::saveNew(self::post($fields, $base + ['job_back_up' => 'whole', 'job_sources' => ['db']]), ['d1'], 'admin', self::jobsPhp($calls));
        self::assertSame(['files', 'db', 'mail'], self::sentPayload($calls[0])['sources']);

        $calls = [];
        BackupJobsView::saveNew(self::post($fields, $base + ['job_back_up' => 'parts', 'job_sources' => ['files', 'db']]), ['d1'], 'admin', self::jobsPhp($calls));
        $sent = self::sentPayload($calls[0]);
        self::assertFalse($sent['whole_subscription']);
        self::assertSame(['files', 'db'], $sent['sources']);

        // A post with no Back up (the lab's helpers): parts with a tick, else whole.
        $calls = [];
        BackupJobsView::saveNew(self::post($fields, $base + ['job_back_up' => null, 'job_sources' => ['mail']]), ['d1'], 'admin', self::jobsPhp($calls));
        $sent = self::sentPayload($calls[0]);
        self::assertFalse($sent['whole_subscription']);
        self::assertSame(['mail'], $sent['sources']);

        $calls = [];
        BackupJobsView::saveNew(self::post($fields, $base + ['job_back_up' => null, 'job_sources' => null]), ['d1'], 'admin', self::jobsPhp($calls));
        self::assertTrue(self::sentPayload($calls[0])['whole_subscription']);
        self::assertSame(['files', 'db', 'mail'], self::sentPayload($calls[0])['sources']);
    }

    /**
     * SAFETY: a value no screen offers refuses the whole save, so a job is
     * never stored smaller than it was asked for (SCREENS-3, "Not
     * available yet": a greyed control is never posted).
     */
    public function testAValueNoScreenOffersRefusesTheWholeSaveAndStoresNothing(): void
    {
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        $base = ['job_name' => 'Daily backup'];

        foreach ([
            [['job_back_up' => 'everything'], 'Back up must be the whole subscription or only these parts.'],
            [['job_back_up' => 'Whole'], 'Back up must be the whole subscription or only these parts.'],
            [['job_covers' => 'plans'], 'Subscriptions must be the whole server.'],
            [['job_covers' => 'switched_on'], 'Subscriptions must be the whole server.'],
            [['job_back_up' => 'parts', 'job_sources' => ['files', 'panel-config']], 'The data source panel-config is not built in this version.'],
            [['job_back_up' => 'parts', 'job_sources' => ['server-settings']], 'The data source server-settings is not built in this version.'],
            [['job_back_up' => 'parts', 'job_sources' => ['files', 'nonsense']], 'Sources entry must be one of files, db, mail, panel-config, server-settings, extra-folders.'],
            // The whole subscription does not hide a part no screen offers.
            [['job_back_up' => 'whole', 'job_sources' => ['mail', 'files', 'db', 'panel-config']], 'The data source panel-config is not built in this version.'],
            [['job_back_up' => 'whole', 'job_sources' => ['nonsense']], 'Sources entry must be one of files, db, mail, panel-config, server-settings, extra-folders.'],
            [['job_back_up' => 'whole', 'job_sources' => [['files']]], 'Sources entry must be one of files, db, mail, panel-config, server-settings, extra-folders.'],
            [['job_back_up' => null, 'job_sources' => ['panel-config']], 'The data source panel-config is not built in this version.'],
            // A value that is no word at all is refused, not read as missing.
            [['job_back_up' => ['whole']], 'Back up must be the whole subscription or only these parts.'],
            [['job_covers' => ['server']], 'Subscriptions must be the whole server.'],
            // Ticks posted as one plain value, not a list, are refused, not
            // read as no ticks (which would make the whole subscription).
            [['job_back_up' => null, 'job_sources' => 'panel-config'], 'Sources must be a list.'],
            [['job_back_up' => 'whole', 'job_sources' => 'panel-config'], 'Sources must be a list.'],
            [['job_back_up' => 'parts', 'job_sources' => 'panel-config'], 'Sources must be a list.'],
            [['job_back_up' => 'parts', 'job_sources' => 'files'], 'Sources must be a list.'],
        ] as [$changes, $message]) {
            $calls = [];
            $outcome = BackupJobsView::saveNew(self::post($fields, $base + $changes), ['d1'], 'admin', self::jobsPhp($calls));
            self::assertSame([], $calls, json_encode($changes) . ': nothing is sent');
            self::assertFalse($outcome['stored']);
            self::assertSame(['job_name' => $message], $outcome['errors'], json_encode($changes));
            self::assertSame($message, $outcome['message']);
            self::assertSame('error', $outcome['level']);
        }

        // "Only these parts:" with nothing ticked: the message under the ticks.
        $calls = [];
        $outcome = BackupJobsView::saveNew(self::post($fields, $base + ['job_back_up' => 'parts', 'job_sources' => []]), ['d1'], 'admin', self::jobsPhp($calls));
        self::assertSame([], $calls);
        self::assertSame(['job_sources' => 'Tick at least one part.'], $outcome['errors']);
    }

    /**
     * Duplicate of a job of releases 1 to 3 opens on "Only these parts:"
     * with its parts ticked and Mail unticked, because such a record has no
     * whole_subscription (SCREENS-3 6a).
     */
    public function testDuplicateOfAReleaseThreeJobOpensOnItsParts(): void
    {
        $values = self::values(BackupJobsView::addFields(self::DESTINATIONS, self::fixtureRecords()[0]));
        self::assertSame('parts', $values('job_back_up'));
        self::assertSame(['files', 'db'], $values('job_sources'));

        $html = self::add(self::DESTINATIONS, [], 334, self::fixtureRecords()[0]);
        self::assertStringContainsString('<input type="radio" name="job_back_up" value="parts" checked>Only these parts:', $html);
        self::assertStringContainsString('<input type="checkbox" name="job_sources[]" value="mail">Mail', $html, 'Mail unticked');
        self::assertStringContainsString('<input type="checkbox" name="job_sources[]" value="files" checked>Website files', $html);

        // Duplicate of a whole-subscription job opens on the whole subscription.
        $whole = self::values(BackupJobsView::addFields(self::DESTINATIONS, self::wholeJob()));
        self::assertSame('whole', $whole('job_back_up'));
        self::assertSame(['mail', 'files', 'db'], $whole('job_sources'), 'the greyed ticks open as a blank job\'s');
    }

    // ----- Save and run now -----

    /**
     * SCREENS-3 6j and section 10: Save goes to the Jobs list with J1;
     * Save and run now goes to the job's page with J2 when the run
     * started, or J3 when it did not. The job stays stored either way.
     */
    public function testSaveAndRunNowSaysJ1J2OrJ3(): void
    {
        self::assertSame(['level' => 'info', 'message' => 'Job Daily backup saved'], BackupJobsView::added('Daily backup', null), 'J1');
        self::assertSame(
            ['level' => 'info', 'message' => 'Job Daily backup saved. Daily backup started. This page shows when it has finished.'],
            BackupJobsView::added('Daily backup', ['level' => 'info', 'message' => BackupJobsView::started('Daily backup'), 'started' => true]),
            'J2'
        );
        self::assertSame(
            ['level' => 'error', 'message' => 'Job Daily backup saved. Daily backup could not be started: job-run: no such unit.'],
            BackupJobsView::added('Daily backup', ['level' => 'error', 'message' => BackupJobsView::notStarted('Daily backup', 'job-run: no such unit'), 'started' => false]),
            'J3'
        );
    }

    /**
     * SAFETY (SCREENS-3 6j): Save and run now stores the job through a
     * recording jobs.php, then starts the stored job by the id jobs.php
     * gave back, through a recording start, and leads to its page with J2;
     * a refused start says J3 and still leads there, the job stored. Plain
     * Save starts nothing and goes to the Jobs list with J1; a refused save
     * starts nothing.
     */
    public function testSaveAndRunNowStartsTheStoredJobAndOnlyThen(): void
    {
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        $stored = ['ok' => true, 'message' => '', 'record' => ['id' => 'j7', 'name' => 'Daily backup']];
        $starter = static function (array &$starts, ?string $why): callable {
            return static function () use (&$starts, $why): ?string {
                $starts[] = 'start';
                return $why;
            };
        };

        foreach ([
            'started' => [null, ['started' => true, 'level' => 'info', 'message' => 'Job Daily backup saved. Daily backup started. This page shows when it has finished.']],
            'refused' => ['job-run: no such unit', ['started' => false, 'level' => 'error', 'message' => 'Job Daily backup saved. Daily backup could not be started: job-run: no such unit.']],
        ] as $case => [$why, $said]) {
            $calls = [];
            $starts = [];
            $outcome = BackupJobsView::saveNew(self::post($fields, ['job_name' => 'Daily backup', 'job_run_now' => '1']), ['d1'], 'admin', self::jobsPhp($calls, $stored));
            self::assertTrue($outcome['stored'], $case);
            $after = BackupJobsView::afterAdd($outcome, true, static fn (): array => self::locks(), $starter($starts, $why));
            self::assertSame($said, $after, $case);
            self::assertSame(['start'], $starts, $case . ': the stored job is started once');
            self::assertCount(1, $calls, $case . ': jobs.php only stored it; nothing removes it after a refused start');
            self::assertSame('add', $calls[0][0]);
            self::assertTrue(BackupJobsView::addedGoesToJob(true, $outcome), $case . ': to the job\'s page');
        }

        // The start is asked for the id jobs.php gave back.
        $calls = [];
        $outcome = BackupJobsView::saveNew(self::post($fields, ['job_name' => 'Daily backup']), ['d1'], 'admin', self::jobsPhp($calls, $stored));
        $asked = [];
        BackupJobsView::afterAdd($outcome, true, static function () use (&$asked): array {
            $asked[] = 'locks';
            return self::locks(false, ['j7']);
        }, static fn (): ?string => null);
        self::assertSame(['locks'], $asked);
        self::assertSame(
            ['started' => false, 'level' => 'error', 'message' => 'Job Daily backup saved. Daily backup is running already. Press Run now again when it has finished.'],
            BackupJobsView::afterAdd($outcome, true, static fn (): array => self::locks(false, ['j7']), static fn (): ?string => null),
            'the job of that id holds its lock: not started again'
        );

        // Plain Save: nothing starts, to the Jobs list with J1.
        $starts = [];
        $after = BackupJobsView::afterAdd($outcome, false, static fn (): array => self::locks(), $starter($starts, null));
        self::assertSame(['started' => false, 'level' => 'info', 'message' => 'Job Daily backup saved'], $after);
        self::assertSame([], $starts);
        self::assertFalse(BackupJobsView::addedGoesToJob(false, $outcome), 'Save goes to the Jobs list');

        // Nothing stored: nothing to start, back to the form.
        $calls = [];
        $refused = BackupJobsView::saveNew(self::post($fields, ['job_name' => '', 'job_run_now' => '1']), ['d1'], 'admin', self::jobsPhp($calls, $stored));
        self::assertFalse($refused['stored']);
        self::assertSame([], $calls);
        self::assertFalse(BackupJobsView::addedGoesToJob(true, $refused));
    }

    /** The names a blank Add a job compares its "Daily backup" with: none when the list could not be read. */
    public function testTheNamesOfTheJobsComeFromTheListAlreadyRead(): void
    {
        self::assertSame(['Website backup', 'Hourly sites'], BackupJobsView::namesOf([['id' => 'j1', 'name' => 'Website backup'], ['id' => 'j2', 'name' => 'Hourly sites']]));
        self::assertSame([], BackupJobsView::namesOf('The jobs could not be read: timed out'));
        self::assertSame('Daily backup 2', BackupJobsView::defaultName(BackupJobsView::namesOf([['id' => 'j1', 'name' => 'Daily backup']])));
    }

    /**
     * The stored job comes back with its id and name, so Add a job can
     * start it and go to its page.
     */
    public function testAStoredJobComesBackWithItsIdAndName(): void
    {
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        $calls = [];
        $outcome = BackupJobsView::saveNew(
            self::post($fields, ['job_name' => 'Daily backup']),
            ['d1'],
            'admin',
            self::jobsPhp($calls, ['ok' => true, 'message' => '', 'record' => ['id' => 'j7', 'name' => 'Daily backup']])
        );

        self::assertTrue($outcome['stored']);
        self::assertSame('j7', $outcome['id']);
        self::assertSame('Daily backup', $outcome['name']);
        self::assertSame('Job Daily backup saved', $outcome['message']);
    }

    /**
     * The hidden field Save and run now sets, and the button the page
     * script puts before Plesk's Save (without the script it is not shown
     * and Save still works).
     */
    public function testSaveAndRunNowIsAHiddenFieldAndAButtonOfOurOwn(): void
    {
        $html = self::add();

        self::assertStringContainsString('<input type="hidden" name="job_run_now" value="" id="job_run_now">', $html);
        self::assertSame(['id' => 'relical-save-run', 'label' => 'Save and run now'], PageMarkup::config($html, 'relical-job')['saveRun']);
        $script = PageMarkup::script($html, 'relical-job');
        self::assertMatchesRegularExpression(
            "/var runNow = field\\('run_now'\\); var send = document\\.getElementById\\('btn-send'\\);.*?"
            . "button\\.addEventListener\\('click', function \\(\\) \\{ viaSaveRun = true; send\\.click\\(\\); \\}\\);"
            . ' send\\.parentNode\\.insertBefore\\(button, send\\);/',
            $script,
            'the button sends the one Plesk form through its Save'
        );
        // The field is 1 only for a press of Save and run now: every press of
        // Plesk's Save sets it, before Plesk's own listener (capture on the
        // document), so a plain Save after a refused Save and run now starts nothing.
        self::assertStringContainsString(
            "var viaSaveRun = false; var pressed = false; runNow.value = ''; document.addEventListener('click', function (event) { if (send.contains(event.target)) { runNow.value = viaSaveRun ? '1' : ''; viaSaveRun = false; pressed = true;",
            $script
        );
        // A send that is no press of Save (Enter in a box, a submit event
        // without that press) clears the field: after a refused Save and run
        // now the page is not reloaded, and such a send starts nothing.
        self::assertStringContainsString(
            "form.addEventListener('keydown', function (event) { if (event.key === 'Enter' && !viaSaveRun) { runNow.value = ''; } }, true);",
            $script
        );
        self::assertStringContainsString(
            "form.addEventListener('submit', function () { if (!pressed) { runNow.value = ''; } }, true);",
            $script
        );
        self::assertStringNotContainsString('id="relical-save-run"', $html, 'no button in the markup: the script makes it');
    }

    // ----- the word "cover" -----

    /**
     * SCREENS-3 terms: "cover" is an internal word. No screen of the Jobs
     * pages says it, in any of its forms; "Recover" and the record key
     * `covers` are no screen words (open point 12).
     */
    public function testNoJobsScreenSaysTheWordCover(): void
    {
        $pages = [
            'the Jobs list' => self::index(BackupJobsView::rows([self::wholeJob(), self::job()], self::DESTINATIONS, self::fixtureResults(), self::locks(), [self::class, 'jobUrl'], self::zone(), 334)),
            'Add a job' => self::add(),
            'Add a job after Duplicate' => self::add(self::DESTINATIONS, [], 334, self::fixtureRecords()[0]),
            'a saved job\'s page' => self::edit(self::wholeJob(), self::fixtureResults(), self::locks()),
            'a release 3 job\'s page' => self::edit(self::job(), self::fixtureResults(), self::locks()),
        ];
        foreach ($pages as $page => $html) {
            $text = self::screenWords($html);
            self::assertDoesNotMatchRegularExpression('/\bcover(s|ed|ing)?\b/i', $text, $page);
            self::assertStringNotContainsString('For each covered subscription', $text, $page);
        }
        // The check itself: "Recover" passes, "covers" does not.
        self::assertSame(1, preg_match('/\bcover(s|ed|ing)?\b/i', 'what it covers'));
        self::assertSame(0, preg_match('/\bcover(s|ed|ing)?\b/i', 'Recover a lost server'));
    }

    /** What a page shows as words: its markup without tags, attributes, scripts and styles. */
    private static function screenWords(string $html): string
    {
        $text = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#s', ' ', $html);

        return html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
    }

    // ----- Turn off and Turn on -----

    public function testTurnOffAndTurnOnAskJobsPhpWithThePagesRevisionAndSaySo(): void
    {
        $hourly = self::fixtureRecords()[0];
        $calls = [];
        self::assertSame(
            ['level' => 'info', 'message' => 'Hourly sites is off: it makes no new backups. What it stored stays restorable; nothing is deleted.'],
            BackupJobsView::switchJob(true, false, $hourly, '2', 'admin', self::jobsPhp($calls))
        );
        self::assertSame([['turn-off', 'j1', 'admin', '{"rev":2}']], $calls);
        self::assertSame(2, BackupJobRules::revPayload($calls[0][3]));

        $calls = [];
        self::assertSame(
            ['level' => 'info', 'message' => 'Weekly sites is on.'],
            BackupJobsView::switchJob(true, true, self::fixtureRecords()[1], '2', 'admin', self::jobsPhp($calls))
        );
        self::assertSame([['turn-on', 'j2', 'admin', '{"rev":2}']], $calls);
    }

    public function testTurnOffWithoutPlesksFormTokenChangesNothing(): void
    {
        $calls = [];
        self::assertSame(['level' => '', 'message' => ''], BackupJobsView::switchJob(false, false, self::fixtureRecords()[0], '2', 'admin', self::jobsPhp($calls)));
        self::assertSame([], $calls);
    }

    public function testATurnOffJobsPhpRefusesSaysWhy(): void
    {
        $calls = [];
        self::assertSame(
            ['level' => 'error', 'message' => 'Hourly sites could not be turned off: This job was changed since the page was opened; open it again and repeat the change.'],
            BackupJobsView::switchJob(true, false, self::fixtureRecords()[0], 'x', 'admin', self::jobsPhp($calls, ['error' => 'refused: this job was changed since the page was opened; open it again and repeat the change'], 2))
        );
        // A revision that is no number is sent as 0, which jobs.php refuses.
        self::assertSame('{"rev":0}', $calls[0][3]);
        $calls = [];
        BackupJobsView::switchJob(true, true, self::fixtureRecords()[1], null, 'admin', self::jobsPhp($calls, ['error' => 'refused: rev must be a whole number from 1'], 2));
        self::assertSame('{"rev":0}', $calls[0][3]);
    }

    // ----- running -----

    public function testWhileTheJobRunsItsPageSaysRunningAndReloadsItself(): void
    {
        foreach ([[true, ['j1']], [false, ['j1']]] as [$running, $jobs]) {
            $html = self::edit(self::job(), self::fixtureResults(), self::locks($running, $jobs));
            self::assertStringContainsString('<span class="relical-pill relical-pill-info">Running</span>', $html);
            self::assertStringContainsString('<meta http-equiv="refresh" content="5;url=/jobs/edit?id=j1">', $html);
            self::assertSame(BackupJobsView::REFRESH_SECONDS, BackupJobsView::facts(self::job(), self::fixtureResults(), self::locks($running, $jobs), self::zone())['refresh_seconds']);
        }
    }

    public function testAnotherRunIsNotThisJobsRunAndTheJobPageDoesNotReloadItself(): void
    {
        // relical.lock (the nightly 0.3.0 run) or another job's lock: this
        // job is not running, and its page shows its last result.
        foreach ([[true, []], [true, ['j2']], [false, ['j2']]] as [$running, $jobs]) {
            $facts = BackupJobsView::facts(self::job(), self::fixtureResults(), self::locks($running, $jobs), self::zone());
            self::assertSame(0, $facts['refresh_seconds']);
            self::assertFalse($facts['running']);
            self::assertSame('OK', $facts['status']['word']);
            $html = self::edit(self::job(), self::fixtureResults(), self::locks($running, $jobs));
            self::assertStringNotContainsString('http-equiv="refresh"', $html);
            self::assertStringNotContainsString('Running', $html);
            self::assertStringNotContainsString('another backup run', $html);
        }
        self::assertSame(0, BackupJobsView::facts(self::job(), self::fixtureResults(), self::locks(), self::zone())['refresh_seconds']);
    }

    public function testBeforeTheFirstRunTheJobPageHasNoResult(): void
    {
        $results = BackupJobsView::results(0, '{"jobs":[{"job":"j1","name":"Website backup","ok":false,"subscriptions":0,"failed":0,"last_run":null,"last_success":null,"rows":[],"warning":"never run"}]}', false);
        $html = self::edit(self::job(), $results, self::locks());

        self::assertMatchesRegularExpression('#<td>Status</td>\s*<td>&ndash; &middot; <a href="/index/log">Log</a></td>#', $html);
        self::assertStringContainsString('<td>Newest good backup</td><td>—</td>', $html);
    }

    public function testRunNowWaitsOnlyForItsOwnJob(): void
    {
        self::assertNull(BackupJobsView::busy('j1', self::locks()));
        self::assertSame('job', BackupJobsView::busy('j1', self::locks(true, ['j1'])));
        self::assertSame('job', BackupJobsView::busy('j1', self::locks(false, ['j1'])));
        self::assertNull(BackupJobsView::busy('j1', self::locks(true)), 'relical.lock is no job\'s');
        self::assertNull(BackupJobsView::busy('j1', self::locks(true, ['j2'])));
        self::assertNull(BackupJobsView::busy('j1', self::locks(false, ['j2'])));
        self::assertSame('Website backup started. This page shows when it has finished.', BackupJobsView::started('Website backup'), 'J4');

        $unknown = BackupJobsView::locks(null, 'exit 1');
        self::assertFalse($unknown['known']);
        self::assertSame('Whether a run is in progress could not be read: exit 1', $unknown['message']);
        self::assertSame(['j1'], BackupJobsView::locks(['running' => false, 'jobs' => ['j1', '../x', 7]], '')['jobs']);
    }

    /**
     * Run now's decision, branch by branch: what it says, and whether it
     * starts. $locks and $start count their calls.
     *
     * @return array{0: array{level: string, message: string, started: bool}, 1: int, 2: int}
     */
    private static function runNow(bool $formValid, array $locks, ?string $startFails = null): array
    {
        $read = 0;
        $starts = 0;
        $decision = BackupJobsView::runNow(
            $formValid,
            'j1',
            'Website backup',
            static function () use ($locks, &$read): array {
                $read++;

                return $locks;
            },
            static function () use ($startFails, &$starts): ?string {
                $starts++;

                return $startFails;
            }
        );

        return [$decision, $read, $starts];
    }

    public function testRunNowStartsOnlyWithAValidFormAndNoRunHoldingALock(): void
    {
        [$decision, $read, $starts] = self::runNow(true, self::locks());
        self::assertSame(['level' => 'info', 'message' => 'Website backup started. This page shows when it has finished.', 'started' => true], $decision);
        self::assertSame([1, 1], [$read, $starts]);

        // Another job's lock alone does not stop this one.
        [$decision, , $starts] = self::runNow(true, self::locks(false, ['j2']));
        self::assertTrue($decision['started']);
        self::assertSame(1, $starts);
    }

    public function testRunNowWithoutPlesksFormTokenStartsNothingAndReadsNothing(): void
    {
        [$decision, $read, $starts] = self::runNow(false, self::locks());
        self::assertSame(['level' => '', 'message' => '', 'started' => false], $decision);
        self::assertSame([0, 0], [$read, $starts]);
    }

    public function testRunNowWhileTheJobRunsSaysSoAndStartsNothing(): void
    {
        [$decision, , $starts] = self::runNow(true, self::locks(true, ['j1']));
        self::assertSame(['level' => 'warning', 'message' => 'Website backup is running already. Press Run now again when it has finished.', 'started' => false], $decision);
        self::assertSame(0, $starts);
        [$decision, , $starts] = self::runNow(true, self::locks(false, ['j1']));
        self::assertSame('warning', $decision['level']);
        self::assertSame(0, $starts);
    }

    /**
     * A job's run no longer waits for relical.lock (contract 0.4.0 "The
     * repository lock"): while the nightly 0.3.0 run or another job holds
     * it, Run now starts this job, which waits for a free place itself.
     */
    public function testRunNowWhileRelicalLockIsHeldStartsTheJob(): void
    {
        foreach ([[], ['j2']] as $jobs) {
            [$decision, , $starts] = self::runNow(true, self::locks(true, $jobs));
            self::assertSame(['level' => 'info', 'message' => 'Website backup started. This page shows when it has finished.', 'started' => true], $decision);
            self::assertSame(1, $starts);
        }
        self::assertFalse(method_exists(BackupJobsView::class, 'anotherRun'), 'the refusal and its message are gone');
    }

    public function testRunNowWhenTheLocksCannotBeReadStartsNothing(): void
    {
        [$decision, , $starts] = self::runNow(true, BackupJobsView::locks(null, 'exit 1'));
        self::assertSame(['level' => 'error', 'message' => 'Website backup could not be started: Whether a run is in progress could not be read: exit 1.', 'started' => false], $decision);
        self::assertSame(0, $starts);
    }

    public function testRunNowWhoseStartIsRefusedSaysWhy(): void
    {
        [$decision, , $starts] = self::runNow(true, self::locks(), 'job-run: systemd-run relical-job-j1.service: Unit relical-job-j1.service was already loaded or has a fragment file.');
        self::assertSame(['level' => 'error', 'message' => 'Website backup could not be started: job-run: systemd-run relical-job-j1.service: Unit relical-job-j1.service was already loaded or has a fragment file.', 'started' => false], $decision);
        self::assertSame(1, $starts);
    }
}
