<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use DateTimeImmutable;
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
    private static function index(array $rows, string $error = '', string $resultsMessage = '', bool $hasDestination = true, string $destinationsError = ''): string
    {
        return self::render(self::VIEWS . 'index.phtml', [
            'tabs' => Tabs::admin('jobs', [self::class, 'url']),
            'zone' => 'Server time: SAST (UTC+2)',
            'addUrl' => '/jobs/add',
            'destinationAddUrl' => '/index/destination-add',
            'hasDestination' => $hasDestination,
            'destinationsError' => $destinationsError,
            'runAllUrl' => '/modules/relical/index.php/jobs/run-all',
            'tokenForm' => PageMarkup::pleskForm('', 'Run all jobs now'),
            'rows' => $rows,
            'error' => $error,
            'resultsMessage' => $resultsMessage,
            'refreshSeconds' => BackupJobsView::listRefreshSeconds($rows),
            'refreshUrl' => '/modules/relical/index.php/jobs/index',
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

    /**
     * The lines of Run this job and Keep as the controller renders them:
     * one call of a cli.php that answers as the core's next-runs would,
     * on Thursday 12 November 2026 at 10:20 UTC (SCREENS-3 6e).
     */
    private static function forecast(callable $value, ?array $savedKeep, bool $off = false): array
    {
        $cli = static function (array $args): array {
            $data = [
                'slots' => ['2026-11-13T01:00:00Z', '2026-11-14T01:00:00Z', '2026-11-15T01:00:00Z'],
                'slots_local' => ['2026-11-13T01:00:00+00:00', '2026-11-14T01:00:00+00:00', '2026-11-15T01:00:00+00:00'],
                'kept' => in_array('--keep', $args, true) ? 29 : null,
                'oldest_hours' => in_array('--keep', $args, true) ? 7608 : null,
            ];

            return ['code' => 0, 'data' => $data, 'stdout' => (string) json_encode($data), 'stderr' => '', 'timed_out' => false];
        };

        return BackupJobsView::forecast($value, $savedKeep, $cli, new DateTimeImmutable('2026-11-12T10:20:00Z'), $off);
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
            'forecast' => self::forecast(self::values($fields), null),
            'runsZone' => BackupJobsView::runsZone('Server time: SAST (UTC+2)'),
            'nextRunsUrl' => '/modules/relical/index.php/jobs/next-runs',
            'coverageUrl' => '/modules/relical/index.php/jobs/coverage',
            'jobId' => '',
            'form' => self::form($fields, $errors),
            'backUrl' => '/jobs/index',
        ]);
    }

    /**
     * The subscriptions in a job as jobs.php reads them (JobMembersView):
     * by default example.test alone, in the list, never missed.
     *
     * @param list<array{0: string, 1?: ?bool, 2?: ?string}> $names name, locked, missed
     * @param list<array{0: string, 1: string}> $left name, time
     * @return array{count: int, subscriptions: list<array<string, mixed>>, left: list<array{name: string, time: string}>}
     */
    private static function inJob(array $names = [['example.test']], array $left = [], ?int $count = null): array
    {
        $subscriptions = [];
        foreach ($names as $i => $n) {
            $subscriptions[] = ['guid' => sprintf('6f1c2d3e-0000-4000-8000-%012d', $i + 1), 'name' => $n[0], 'locked' => $n[1] ?? false, 'missed' => $n[2] ?? null];
        }

        return ['count' => $count ?? count($subscriptions), 'subscriptions' => $subscriptions, 'left' => array_map(static fn (array $l): array => ['name' => $l[0], 'time' => $l[1]], $left)];
    }

    /**
     * The members part of jobs.php list as the Jobs list reads it: each
     * job id with its count of subscriptions (none listed by name).
     *
     * @param array<string, ?int> $counts job id => count, null for a job without a list yet
     * @return array{error: string, jobs: array<string, ?array<string, mixed>>}
     */
    private static function listed(array $counts, string $error = ''): array
    {
        $jobs = [];
        foreach ($counts as $id => $count) {
            $jobs[$id] = $count === null ? null : ['count' => $count, 'subscriptions' => [], 'left' => []];
        }

        return ['error' => $error, 'jobs' => $jobs];
    }

    /** The restore page of a subscription for job j1, as the controller gives it; none for a subscription Plesk does not list. */
    public static function restoreUrl(string $name): ?string
    {
        $ids = ['example.test' => 3, 'a.example.test' => 4, 'shop.example.test' => 5];

        return isset($ids[$name]) ? '/restore/index?dom_id=' . $ids[$name] . '&job=j1' : null;
    }

    /**
     * @param ?array<string, mixed> $members the job's list (inJob()); null when unknown
     * @param array<string, mixed>  $words   CoverageWords::read()
     */
    private static function edit(array $record, array $results, array $locks, ?array $members = null, array $words = [], string $reason = '', bool $known = true): string
    {
        $members = $known ? ($members ?? self::inJob()) : null;
        $facts = BackupJobsView::facts($record, $results, $locks, self::zone(), $members);
        $fields = BackupJobsView::jobFields($record);
        $now = new DateTimeImmutable('2026-11-12T10:20:00Z');

        return self::render(self::VIEWS . 'edit.phtml', [
            'hasLogsTick' => in_array('leave_out_logs', BackupJobRules::changeable($record), true),
            'zone' => 'Server time: SAST (UTC+2)',
            'facts' => $facts,
            'resultsMessage' => $results['message'],
            'fixedLine' => BackupJobsView::fixedLine($record),
            'members' => BackupJobsView::members($record, $members, $results, self::zone(), $now, [self::class, 'restoreUrl'], $reason),
            'leavers' => BackupJobsView::leavers($members, self::zone(), $now, [self::class, 'restoreUrl']),
            'savedRows' => BackupJobsView::savedRows($record, self::DESTINATIONS, $members, $words, $reason),
            'savedKeep' => BackupJobsView::savedKeep($record),
            'jobScript' => BackupJobsView::jobScript($record),
            'forecast' => self::forecast(self::values($fields), (array) $record['keep'], $record['enabled'] !== true),
            'runsZone' => BackupJobsView::runsZone('Server time: SAST (UTC+2)'),
            'nextRunsUrl' => '/modules/relical/index.php/jobs/next-runs',
            'form' => self::form($fields),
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

    /** The Jobs list's "now" in the tests: Wednesday 11 November 2026, 09:00 UTC. */
    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }

    public function testTheJobsTabListsTheJobInTheColumnsOfScreensEight(): void
    {
        $rows = BackupJobsView::rows([self::job()], self::DESTINATIONS, self::fixtureResults(), self::locks(), [self::class, 'jobUrl'], self::zone(), null, self::now());
        $html = self::index($rows);

        self::assertSame(['Name', 'Backs up', 'Subscriptions', 'Destination', 'Runs', 'Keeps', 'Last run', 'Next run'], BackupJobsView::COLUMNS);
        self::assertStringContainsString('<li class="active"><a href="/modules/relical/index.php/jobs/index">Jobs</a></li>', $html);
        self::assertStringContainsString('<th>Name</th><th>Backs up</th><th>Subscriptions</th><th>Destination</th><th>Runs</th><th>Keeps</th><th class="relical-list-last-run">Last run</th><th class="relical-list-next-run">Next run</th>', $html);
        // SCREENS-4 V5 and V6: Last run in the list form; a name, a pill with its time and each Keep part whole.
        self::assertMatchesRegularExpression(
            '#<td class="relical-nowrap"><a href="/jobs/edit\?id=j1">Website backup</a></td>\s*<td>Website files and databases</td>\s*<td>The whole <span class="relical-nowrap">server</span></td>\s*<td class="relical-nowrap">Backup server</td>\s*<td>Daily <span class="relical-nowrap">at 01:00</span></td>\s*<td><span class="relical-nowrap">14 days ·</span> <span class="relical-nowrap">8 weeks ·</span> <span class="relical-nowrap">12 months</span></td>\s*'
            . '<td class="relical-list-last-run"><span class="relical-nowrap"><span class="relical-pill relical-pill-ok">OK</span> today 04:00</span></td>\s*<td class="relical-list-next-run relical-nowrap">–</td>#u',
            $html
        );
        self::assertStringContainsString('1 item total', $html);
        self::assertStringContainsString('Server time: SAST (UTC+2)', $html);
        foreach (['Backup type', 'Rebuilds server', '<th>Status</th>', '<th>Keep</th>', 'next '] as $gone) {
            self::assertStringNotContainsString($gone, $html, $gone);
        }
        self::assertSame([], PageMarkup::duplicateIds($html));
    }

    /**
     * SCREENS-3 8c's three example rows, from records in the demo shapes
     * (a whole-subscription job as slice 3 saves one, and S3-E5a's release
     * 3 records Hourly sites and Site archive) against the core's golden
     * report (report-jobs-runs.json): its j1 and j3 have a next run, its
     * j2 none (the report cannot say).
     */
    public function testTheExampleRowsOfScreensEightFromTheDemoRecordsAndTheGoldenReport(): void
    {
        $daily = self::record(['id' => 'j3'] + self::wholeJob());
        $hourly = self::releaseThree('job-record-release-3-hourly.json', 'j1');
        $archive = self::releaseThree('job-record-release-3-archive.json', 'j2');
        $rows = BackupJobsView::rows([$hourly, $archive, $daily], ['d1' => 'Lab SFTP server'], self::runsResults(), self::locks(), [self::class, 'jobUrl'], self::zone(), self::listed(['j1' => 1, 'j2' => 1, 'j3' => 1]), self::now());

        self::assertSame(['Daily backup', 'Hourly sites', 'Site archive'], array_column($rows, 'name'));
        self::assertSame([
            ['text' => 'The whole subscription', 'line' => ''],
            ['text' => 'Website files and databases', 'line' => ''],
            ['text' => 'Website files and databases', 'line' => ''],
        ], array_column($rows, 'backs_up'));
        self::assertSame(array_fill(0, 3, ['head' => '', 'lead' => 'The whole', 'tail' => 'server (1)', 'except' => '']), array_column($rows, 'covers'));
        self::assertSame(['Lab SFTP server', 'Lab SFTP server', 'Lab SFTP server'], array_column($rows, 'destination'));
        self::assertSame(['Daily at 01:00', 'Hourly, every hour at minute 0', 'Daily at 01:00'], array_column($rows, 'runs'));
        self::assertSame(['14 days · 8 weeks · 12 months', '24 hours · 7 days', 'Every backup'], array_column($rows, 'keep'));
        self::assertSame([
            ['word' => '', 'class' => '', 'text' => 'Thu 12 Nov 01:00'],
            ['word' => '', 'class' => '', 'text' => 'Thu 12 Nov 12:15'],
            ['word' => '', 'class' => '', 'text' => '–'],
        ], array_column($rows, 'next_run'));

        $html = self::index($rows);
        self::assertMatchesRegularExpression(
            '#<td class="relical-nowrap"><a href="/jobs/edit\?id=j3">Daily backup</a></td>\s*<td>The whole subscription</td>\s*<td>The whole <span class="relical-nowrap">server \(1\)</span></td>\s*<td class="relical-nowrap">Lab SFTP server</td>\s*'
            . '<td>Daily <span class="relical-nowrap">at 01:00</span></td>\s*<td><span class="relical-nowrap">14 days ·</span> <span class="relical-nowrap">8 weeks ·</span> <span class="relical-nowrap">12 months</span></td>\s*<td class="relical-list-last-run"><span class="relical-muted relical-nowrap">Not backed up yet</span></td>\s*<td class="relical-list-next-run relical-nowrap">Thu 12 Nov 01:00</td>#u',
            $html
        );
        self::assertMatchesRegularExpression(
            '#<td class="relical-nowrap"><a href="/jobs/edit\?id=j1">Hourly sites</a></td>\s*<td>Website files and databases</td>\s*<td>The whole <span class="relical-nowrap">server \(1\)</span></td>\s*<td class="relical-nowrap">Lab SFTP server</td>\s*'
            . '<td>Hourly, every hour <span class="relical-nowrap">at minute 0</span></td>\s*<td><span class="relical-nowrap">24 hours ·</span> <span class="relical-nowrap">7 days</span></td>\s*<td class="relical-list-last-run"><span class="relical-muted relical-nowrap">Not backed up yet</span></td>\s*<td class="relical-list-next-run relical-nowrap">Thu 12 Nov 12:15</td>#u',
            $html
        );
        self::assertMatchesRegularExpression('#>Site archive</a></td>.*?<td><span class="relical-nowrap">Every backup</span></td>\s*<td class="relical-list-last-run"><span class="relical-muted relical-nowrap">Not backed up yet</span></td>\s*<td class="relical-list-next-run relical-nowrap">–</td>#su', $html);
        self::assertStringContainsString('3 items total', $html);
        self::assertSame([], PageMarkup::duplicateIds($html));
    }

    /** A release 3 record of S3-E5a's fixtures, under the id $id. */
    private static function releaseThree(string $file, string $id): array
    {
        $record = json_decode((string) file_get_contents(__DIR__ . '/fixtures/' . $file), true);

        return self::record(['id' => $id] + $record);
    }

    /**
     * Next run: the list's time ("today 01:00", "Fri 13 Nov 01:00", "Fri 1
     * Jan 2027 01:00") in the wall time the core wrote; "–" for a job that
     * runs only by Run now, and when the report cannot say; the pill Off
     * for a job that is off. The job page's Next run fact keeps the built
     * form "12 Nov 2026 12:15".
     */
    public function testNextRunIsTheListTimeOrADashOrOff(): void
    {
        $results = self::runsResults();
        $hourly = self::releaseThree('job-record-release-3-hourly.json', 'j1');
        $cell = static fn (array $record, DateTimeImmutable $now, ?array $report = null): array => BackupJobsView::rows([$record], self::DESTINATIONS, $report ?? $results, self::locks(), [self::class, 'jobUrl'], self::zone(), null, $now)[0]['next_run'];

        self::assertSame(['word' => '', 'class' => '', 'text' => 'today 12:15'], $cell($hourly, new DateTimeImmutable('2026-11-12T08:00:00Z')));
        self::assertSame(['word' => '', 'class' => '', 'text' => 'Thu 12 Nov 12:15'], $cell($hourly, self::now()));
        self::assertSame(['word' => '', 'class' => '', 'text' => 'Thu 12 Nov 2026 12:15'], $cell($hourly, new DateTimeImmutable('2025-12-31T12:00:00Z')));
        // The report's time is the core's wall time (UTC+1), not the panel's PHP zone (UTC+2).
        self::assertSame('12 Nov 2026 12:15', BackupJobsView::facts($hourly, $results, self::locks(), self::zone())['next_run']);

        $runNowOnly = self::record(['runs' => null, 'runs_since' => null] + $hourly);
        self::assertSame(['word' => '', 'class' => '', 'text' => '–'], $cell($runNowOnly, self::now()));
        self::assertSame(['word' => '', 'class' => '', 'text' => '–'], $cell(self::sliceOneRecord(), self::now()));
        self::assertSame(['word' => '', 'class' => '', 'text' => '–'], $cell($hourly, self::now(), BackupJobsView::results(1, '', false)), 'the report cannot be read');
        self::assertSame(['word' => '', 'class' => '', 'text' => '–'], $cell(['id' => 'j9'] + $hourly, self::now()), 'the report does not name the job');

        $off = BackupJobRules::switched($hourly, false, 'admin', self::NOW);
        self::assertSame(['word' => 'Off', 'class' => 'relical-pill-off', 'text' => ''], $cell($off, self::now()));
        $html = self::index(BackupJobsView::rows([$off], self::DESTINATIONS, $results, self::locks(), [self::class, 'jobUrl'], self::zone(), null, self::now()));
        self::assertMatchesRegularExpression('#<td><span class="relical-nowrap">24 hours ·</span> <span class="relical-nowrap">7 days</span></td>\s*<td class="relical-list-last-run"><span class="relical-muted relical-nowrap">Not backed up yet</span></td>\s*<td class="relical-list-next-run relical-nowrap"><span class="relical-pill relical-pill-off">Off</span></td>#u', $html);
        self::assertSame('–', BackupJobsView::facts($off, $results, self::locks(), self::zone())['next_run']);
    }

    /** Backs up: the whole subscription with its grey line, or one, two or three parts in 6c's order. */
    public function testBacksUpNamesTheWholeSubscriptionOrItsParts(): void
    {
        $cell = static fn (array $record): array => BackupJobsView::backsUpCell($record);

        // SCREENS-4 6a: with Plesk configuration built, no grey line.
        self::assertContains('panel-config', BackupJobRules::BUILT_SOURCES);
        self::assertSame(['text' => 'The whole subscription', 'line' => ''], $cell(self::wholeJob()));
        self::assertSame(['text' => 'Mail only', 'line' => ''], $cell(self::job('Mail', BackupJobRules::DEFAULT_KEEP, ['mail'])));
        self::assertSame(['text' => 'Website files only', 'line' => ''], $cell(self::job('Sites', BackupJobRules::DEFAULT_KEEP, ['files'])));
        self::assertSame(['text' => 'Databases only', 'line' => ''], $cell(self::job('Databases', BackupJobRules::DEFAULT_KEEP, ['db'])));
        self::assertSame(['text' => 'Website files and databases', 'line' => ''], $cell(self::job()));
        self::assertSame(['text' => 'Mail and website files', 'line' => ''], $cell(self::job('Two', BackupJobRules::DEFAULT_KEEP, ['files', 'mail'])));
        self::assertSame(['text' => 'Mail, website files and databases', 'line' => ''], $cell(self::job('Three', BackupJobRules::DEFAULT_KEEP, ['db', 'files', 'mail'])));
        // Plesk configuration keeps its capital P wherever it stands.
        self::assertSame('Plesk configuration, mail and website files', BackupJobsView::partsText(['files', 'mail', 'panel-config']));
        self::assertSame('Plesk configuration only', BackupJobsView::partsText(['panel-config']));
        self::assertSame('Plesk configuration and mail', BackupJobsView::partsText(['mail', 'panel-config']));
        self::assertSame('', BackupJobsView::partsText([]));
        // The saved job's page keeps 7b's words.
        self::assertSame('Only these parts: Website files, Databases', BackupJobsView::backUpText(self::job()));
    }

    public function testRunsReadAsOneLineForEachForm(): void
    {
        $runs = static fn (array $r): string => BackupJobsView::runsText(BackupJobRules::runs($r + ['hours' => 0, 'minute' => 0, 'at' => '', 'weekday' => '', 'month_day' => '']));

        self::assertSame('Daily at 01:00', $runs(['every' => 'daily', 'at' => '01:00']));
        self::assertSame('Hourly, every 2 hours at minute 15', $runs(['every' => 'hours', 'hours' => 2, 'minute' => 15]));
        self::assertSame('Hourly, every 6 hours at minute 5', $runs(['every' => 'hours', 'hours' => 6, 'minute' => 5]));
        self::assertSame('Hourly, every hour at minute 0', $runs(['every' => 'hours', 'hours' => 1, 'minute' => 0]));
        self::assertSame('Weekly on Sunday at 03:00', $runs(['every' => 'weekly', 'weekday' => 'sunday', 'at' => '03:00']));
        self::assertSame('Monthly on day 1 at 01:00', $runs(['every' => 'monthly', 'month_day' => '1', 'at' => '01:00']));
        self::assertSame('Monthly on the last day at 23:30', $runs(['every' => 'monthly', 'month_day' => 'last', 'at' => '23:30']));
        self::assertSame('Only when I press Run now', BackupJobsView::runsText(null));
    }

    /** A job slice 1 saved without Runs: "Only when I press Run now" and no next run. */
    public function testAJobSavedWithoutRunsReadsRunNowAndHasNoNextRun(): void
    {
        $record = self::sliceOneRecord();
        self::assertNull($record['runs']);
        $rows = BackupJobsView::rows([$record], self::DESTINATIONS, self::fixtureResults(), self::locks(), [self::class, 'jobUrl'], self::zone(), null, self::now());

        self::assertSame('Only when I press Run now', $rows[0]['runs']);
        self::assertSame(['word' => '', 'class' => '', 'text' => '–'], $rows[0]['next_run']);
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

    /**
     * SCREENS-3 8a: Add a job (#relical-add-job), and Run all jobs now as
     * a form of our own markup posting Plesk's token and return=jobs,
     * shown once a job exists. The page echoes no Plesk form.
     */
    public function testTheToolbarIsAddAJobAndRunAllJobsNow(): void
    {
        $rows = BackupJobsView::rows([self::job()], self::DESTINATIONS, self::fixtureResults(), self::locks(), [self::class, 'jobUrl'], self::zone(), null, self::now());
        $html = self::index($rows);

        self::assertStringContainsString('<a class="btn action" id="relical-add-job" href="/jobs/add">Add a job</a>', $html);
        self::assertStringContainsString('<form method="post" action="/modules/relical/index.php/jobs/run-all" id="relical-run-all-form" class="relical-run-now">', $html);
        self::assertStringContainsString('<input type="hidden" name="forgery_protection_token" value="' . PageMarkup::TOKEN . '">', $html);
        self::assertStringContainsString('<input type="hidden" name="return" value="jobs">', $html);
        self::assertStringContainsString('<button type="submit" class="relical-button" id="relical-run-all">Run all jobs now</button>', $html);
        self::assertStringNotContainsString('btn-send', $html, 'the token form is never echoed');
        self::assertSame(1, substr_count($html, '<form'));
        // The script that falls back to the page's token stands after the form.
        $script = strpos($html, "querySelectorAll('#relical-run-all-form input[name=\"forgery_protection_token\"]')");
        self::assertIsInt($script);
        self::assertGreaterThan(strpos($html, 'id="relical-run-all-form"'), $script);
        self::assertLessThan(strpos($html, '<table'), strpos($html, 'id="relical-run-all"'), 'on the toolbar, above the list');
        self::assertSame([], PageMarkup::duplicateIds($html));

        // No job: no Run all jobs now; no destination: Add a job disabled with its reason.
        $empty = self::index([]);
        self::assertStringContainsString('id="relical-add-job" href="/jobs/add">Add a job</a>', $empty);
        self::assertStringNotContainsString('relical-run-all', $empty);
        $none = self::index([], '', '', false);
        // SCREENS-4 X15: the empty list's sentence says "Add a destination first."; the button carries no note.
        self::assertStringContainsString('<span class="relical-button" aria-disabled="true" id="relical-add-job">Add a job</span></div>', $none);
        self::assertStringNotContainsString('href="/jobs/add"', $none);
        self::assertStringNotContainsString('relical-run-all', $none);
    }

    /** SCREENS-3 8b: the empty list with a destination, and without one with its link. */
    public function testTheEmptyListSaysWhatAJobIsAndWithoutADestinationWhatToDoFirst(): void
    {
        $html = self::index([]);
        self::assertStringContainsString('<p>No jobs yet. A job says what is backed up, which subscriptions, when, and how long backups are kept.</p>', $html);
        self::assertStringNotContainsString('Add a destination', $html);
        self::assertStringNotContainsString('<table', $html);
        self::assertStringNotContainsString('items total', $html);

        $none = self::index([], '', '', false);
        self::assertStringContainsString('<p>No jobs yet. A job says what is backed up, which subscriptions, when, and how long backups are kept. <a href="/index/destination-add">Add a destination</a> first.</p>', $none);
        self::assertStringNotContainsString('<table', $none);
    }

    /**
     * destinations.php's answer: the names, or why they could not be read.
     * A failed read is never "no destination" (S3-E7 review): only a read
     * that succeeded with an empty list is.
     */
    public function testADestinationListThatCannotBeReadIsAnErrorNotNoDestination(): void
    {
        $ok = static fn (array $destinations): array => ['code' => 0, 'data' => ['destinations' => $destinations], 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        self::assertSame(['names' => [], 'error' => ''], BackupJobsView::destinationRead($ok([])));
        self::assertSame(
            ['names' => ['d2' => 'archive', 'd1' => 'Offsite'], 'error' => ''],
            BackupJobsView::destinationRead($ok([['id' => 'd1', 'name' => 'Offsite'], ['id' => 'd2', 'name' => 'archive'], ['id' => 'd3'], 'x']))
        );

        $timedOut = ['code' => -1, 'data' => null, 'stdout' => '', 'stderr' => '', 'timed_out' => true];
        self::assertSame(['names' => [], 'error' => 'The destinations could not be read: the server did not finish in time'], BackupJobsView::destinationRead($timedOut));
        $failed = ['code' => 1, 'data' => ['error' => 'destinations: the record d1.json cannot be read'], 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        self::assertSame(['names' => [], 'error' => 'The destinations could not be read: destinations: the record d1.json cannot be read'], BackupJobsView::destinationRead($failed));
        $garbled = ['code' => 0, 'data' => null, 'stdout' => 'not json', 'stderr' => '', 'timed_out' => false];
        self::assertSame(['names' => [], 'error' => 'The destinations could not be read: exit 0'], BackupJobsView::destinationRead($garbled));
        $noList = ['code' => 0, 'data' => ['destinations' => 'none'], 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        self::assertSame('The destinations could not be read: exit 0', BackupJobsView::destinationRead($noList)['error']);
    }

    /**
     * When the destinations cannot be read the Jobs tab says so in the
     * built error line and keeps Add a job: it never claims there is no
     * destination (S3-E7 review).
     */
    public function testDestinationsThatCannotBeReadSayWhyAndKeepAddAJob(): void
    {
        $why = 'The destinations could not be read: the server did not finish in time';
        $empty = self::index([], '', '', true, $why);
        self::assertStringContainsString('<p class="relical-error">' . $why . '</p>', $empty);
        self::assertStringContainsString('id="relical-add-job" href="/jobs/add">Add a job</a>', $empty);
        self::assertStringNotContainsString('Add a destination', $empty);
        self::assertStringContainsString('<p>No jobs yet. A job says what is backed up, which subscriptions, when, and how long backups are kept.</p>', $empty);

        $rows = self::index(BackupJobsView::rows([self::job()], [], self::fixtureResults(), self::locks(), [self::class, 'jobUrl'], self::zone()), '', '', true, $why);
        self::assertStringContainsString('<p class="relical-error">' . $why . '</p>', $rows);
        self::assertStringContainsString('<table', $rows);
        self::assertStringContainsString('id="relical-run-all"', $rows);

        self::assertStringNotContainsString('<p class="relical-error">', self::index([]));

        // The controller decides "no destination" only from a read that succeeded.
        $source = (string) file_get_contents(__DIR__ . '/../plib/controllers/JobsController.php');
        self::assertSame(1, preg_match('/public function indexAction\(\)\s*\{(.*?)\n    \}/s', $source, $m));
        self::assertStringContainsString("\$read = BackupJobsView::destinationRead(RootScripts::run('destinations.php', ['list'], self::SCRIPT_TIMEOUT));", $m[1]);
        self::assertStringContainsString("\$this->view->destinationsError = \$read['error'];", $m[1]);
        self::assertStringContainsString("\$this->view->hasDestination = \$read['error'] !== '' || \$read['names'] !== [];", $m[1]);
        self::assertStringNotContainsString('destinationNames()', $m[1]);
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
        self::assertSame(['word' => 'Running', 'class' => 'relical-pill-info', 'time' => '', 'reason' => '', 'none' => ''], $own[0]['last_run']);
        self::assertStringContainsString('<span class="relical-pill relical-pill-info">Running</span>', self::index($own));

        $jobLockOnly = BackupJobsView::rows([self::job()], self::DESTINATIONS, self::fixtureResults(), self::locks(false, ['j1']), [self::class, 'jobUrl'], self::zone());
        self::assertSame(['word' => 'Running', 'class' => 'relical-pill-info', 'time' => '', 'reason' => '', 'none' => ''], $jobLockOnly[0]['last_run']);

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
        $row = static fn (array $results): array => BackupJobsView::rows([self::job()], self::DESTINATIONS, $results, self::locks(), [self::class, 'jobUrl'], self::zone(), null, self::now())[0]['last_run'];

        // SCREENS-4 X1: before the first run the cell says so; the job's list is not known here.
        self::assertSame(['word' => '', 'class' => '', 'time' => '', 'reason' => '', 'none' => 'Not backed up yet'], $row($report(['ok' => false, 'failed' => 0, 'last_run' => null, 'last_success' => null, 'rows' => [], 'warning' => 'never run'])));
        self::assertSame(
            ['word' => 'Failed', 'class' => 'relical-pill-fail', 'time' => 'today 04:00', 'reason' => 'example.test db:example_wp: mysqldump: access denied', 'none' => ''],
            $row($report(['ok' => false, 'failed' => 1, 'last_run' => '2026-11-11T02:00:04Z', 'last_success' => null, 'warning' => 'no good backup yet', 'rows' => [
                ['subscription' => 'example.test', 'unit' => 'db:example_wp', 'ok' => false, 'time' => '2026-11-11T02:00:04Z', 'error' => 'mysqldump: access denied'],
            ]]))
        );
        self::assertSame(
            ['word' => 'Warning', 'class' => 'relical-pill-warn', 'time' => 'today 04:00', 'reason' => 'the newest good backup (2026-11-08T02:00:04Z) is older than 48 hours', 'none' => ''],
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
        self::assertSame('14 days · 8 weeks · 12 months', BackupJobsView::keepShort(BackupJobRules::DEFAULT_KEEP));
        self::assertSame('12 hours · 7 days · 4 weeks', BackupJobsView::keepShort(['hourly' => 12, 'daily' => 7, 'weekly' => 4, 'monthly' => 0, 'last' => 0]));
        self::assertSame('4 weeks · 3 months', BackupJobsView::keepShort(['hourly' => 0, 'daily' => 0, 'weekly' => 4, 'monthly' => 3, 'last' => 0]));
        self::assertSame('newest 10', BackupJobsView::keepShort(['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 10]));
        self::assertSame(['One backup a day for the last 14 days', 'One backup a week for the last 8 weeks', 'One backup a month for the last 12 months'], BackupJobsView::keepLong(BackupJobRules::DEFAULT_KEEP + ['everything' => false]));
        self::assertSame('Every backup', BackupJobsView::keepColumn(['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 0, 'everything' => true]));
        self::assertSame('14 days · 8 weeks · 12 months', BackupJobsView::keepColumn(BackupJobRules::DEFAULT_KEEP + ['everything' => false]));
        self::assertSame('1 hour · 1 day · 1 week · 1 month · 1 year · newest 1', BackupJobsView::keepColumn(['hourly' => 1, 'daily' => 1, 'weekly' => 1, 'monthly' => 1, 'yearly' => 1, 'last' => 1, 'everything' => false]));
        self::assertSame('2 years', BackupJobsView::keepColumn(['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'yearly' => 2, 'last' => 0, 'everything' => false]));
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
            '<input type="checkbox" name="job_sources[]" value="panel-config" checked>Plesk configuration',
            '<input type="checkbox" name="job_sources[]" value="mail" checked>Mail',
            '<input type="checkbox" name="job_sources[]" value="files" checked>Website files',
            '<input type="checkbox" name="job_sources[]" value="db" checked>Databases',
            '<input type="radio" name="job_covers" value="server" checked>The whole server',
            '<input type="radio" name="job_covers" value="switched_on">Subscriptions that have Relical switched on<',
            '<input type="radio" name="job_covers" value="plans">Subscriptions on these service plans<',
            '<input type="radio" name="job_covers" value="clients">Subscriptions of these customers or resellers<',
            '<input type="radio" name="job_covers" value="subscriptions">Only these subscriptions<',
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
        self::assertDoesNotMatchRegularExpression('/<input name="job_name"[^>]*placeholder=/', $html, 'the name field opens filled, with no placeholder');
        // 6c: the whole subscription chosen, its helper line (SCREENS-4 4), the ticks' helper.
        self::assertStringContainsString('<input type="radio" name="job_back_up" value="whole" checked>The whole subscription', $html);
        self::assertStringContainsString('<input type="radio" name="job_back_up" value="parts">Only these parts:', $html);
        self::assertStringContainsString('<span class="relical-hint hint">Website files, databases, mail and Plesk configuration of each subscription.</span>', $html);
        self::assertStringNotContainsString('Plesk configuration is not available yet', $html);
        self::assertStringContainsString(self::escaped(BackupJobsView::PARTS_HELP), $html);
        self::assertStringContainsString('MySQL and MariaDB databases on this server; PostgreSQL and remote databases are skipped and listed on Overview', $html);
        // 6d, SCREENS-4 3a: the count, Show them, the helpers and the Except line (S4-E4b pins them in full).
        self::assertStringContainsString('<span class="relical-count" id="relical-job-count">334 subscriptions</span>', $html);
        self::assertStringContainsString('id="relical-job-show-them" aria-expanded="false" aria-controls="relical-job-list-server">Show them</button>', $html);
        self::assertStringContainsString('<span class="relical-hint hint" id="relical-job-help-server">Every subscription. New ones are included as they are created.</span>', $html);
        self::assertStringContainsString('<span class="relical-hint hint" id="relical-job-help-switched-on">Switched on by their service plan or an add-on plan, for example from your billing system.</span>', $html);
        self::assertStringContainsString('id="relical-job-choose-plans" aria-expanded="false" aria-controls="relical-job-picker-plans">Choose service plans</button>', $html);
        self::assertStringContainsString('id="relical-job-choose-clients" aria-expanded="false" aria-controls="relical-job-picker-clients">Choose</button>', $html);
        self::assertStringContainsString('id="relical-job-choose-subscriptions" aria-expanded="false" aria-controls="relical-job-picker-subscriptions">Choose subscriptions</button>', $html);
        self::assertStringContainsString('<span class="relical-except-word">Except</span>', $html);
        self::assertStringContainsString('<span class="relical-hint hint" id="relical-job-except-help">Left out of this job although the choice above includes them.</span>', $html);
        // 6i: More options with the live Log files tick and the four greyed rows.
        self::assertStringContainsString('<input type="checkbox" name="job_leave_out_logs" value="1" checked>', $html);
        foreach ([
            'More options: leave out log files and folders, warnings, what customers may restore',
            '<span class="relical-label relical-label-live">Leave out</span>',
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
        // The Keep table's defaults (decisions 040, 041; 6g) and its helper.
        foreach (['job_keep_hourly' => '0', 'job_keep_daily' => '14', 'job_keep_weekly' => '8', 'job_keep_monthly' => '12', 'job_keep_yearly' => '0', 'job_keep_last' => '0'] as $name => $value) {
            self::assertStringContainsString(sprintf('<input name="%s" value="%s">', $name, $value), $html);
        }
        self::assertStringContainsString('<span class="relical-hint hint" id="relical-keep-help">Days, weeks, months and years without a backup are not counted. A backup that any line keeps stays.</span>', $html);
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
     * SCREENS-3 6e: one select, Daily · Hourly · Weekly · Monthly · Only
     * when I press Run now, Daily chosen, and the selects each choice
     * needs: at [01] : [00]; every [1, 2, 3, 4, 6, 8, 12] hours at minute
     * [00, 15, 30, 45]; on [Sunday first] at [01] : [00]; on day [1 to 28,
     * the last day] at [01] : [00]. Under it the zone line and the Next
     * runs line, rendered for the values the page opens with.
     */
    public function testRunsIsOneRowWithItsSelectItsFieldsAndItsLine(): void
    {
        $html = self::add();

        self::assertStringContainsString('<label for="job_runs_every">Run this job *</label><select name="job_runs_every"><option value="daily" selected>Daily</option><option value="hours">Hourly</option><option value="weekly">Weekly</option><option value="monthly">Monthly</option><option value="none">Only when I press Run now</option></select>', $html);
        self::assertStringContainsString('<label for="job_runs_hours">every</label><select name="job_runs_hours"><option value="1">1</option><option value="2">2</option><option value="3">3</option><option value="4">4</option><option value="6" selected>6</option><option value="8">8</option><option value="12">12</option></select>', $html);
        self::assertStringContainsString('<label for="job_runs_minute">hours at minute</label><select name="job_runs_minute"><option value="0" selected>00</option><option value="15">15</option><option value="30">30</option><option value="45">45</option></select>', $html);
        self::assertStringContainsString('<label for="job_runs_weekday">on</label><select name="job_runs_weekday"><option value="sunday" selected>Sunday</option><option value="monday">Monday</option>', $html);
        self::assertStringContainsString('<option value="saturday">Saturday</option></select>', $html);
        self::assertStringContainsString('<label for="job_runs_month_day">on day</label><select name="job_runs_month_day"><option value="1" selected>1</option>', $html);
        self::assertStringContainsString('<option value="28">28</option><option value="last">the last day</option></select>', $html);
        self::assertStringContainsString('<label for="job_runs_at_hour">at</label><select name="job_runs_at_hour"><option value="00">00</option><option value="01" selected>01</option>', $html);
        self::assertStringContainsString('<option value="23">23</option></select>', $html);
        self::assertStringContainsString('<label for="job_runs_at_minute">:</label><select name="job_runs_at_minute"><option value="00" selected>00</option><option value="15">15</option><option value="30">30</option><option value="45">45</option></select>', $html);
        self::assertStringNotContainsString('name="job_runs_at"', $html);
        self::assertSame(1, preg_match('#<div class="relical-dest-rows relical-job-plain" id="relical-job-runs">\s*<div class="relical-row"><span class="relical-label relical-label-live">Run this job</span><div><div class="relical-runs" id="relical-runs-fields"></div>'
            . '<span class="relical-hint hint" id="relical-never-runs" hidden>This job never runs by itself.</span>'
            . '<span class="relical-hint hint" id="relical-runs-zone">Time zone: SAST \(UTC\+2\), the server&\#039;s.</span>'
            . '<span class="relical-hint hint" id="relical-next-runs" aria-live="polite">Next runs: Fri 13 Nov 01:00 · Sat 14 Nov 01:00 · Sun 15 Nov 01:00.</span></div></div>#u', $html));
        self::assertStringNotContainsString('A run stores what it finds.', $html);

        // The script puts the fields in the row and shows those of the chosen choice.
        $config = PageMarkup::config($html, 'relical-runs');
        self::assertSame(['job_runs_every', 'job_runs_hours', 'job_runs_minute', 'job_runs_weekday', 'job_runs_month_day', 'job_runs_at_hour', 'job_runs_at_minute'], $config['fields']);
        self::assertSame(['job_runs_hours', 'job_runs_minute'], $config['shows']['hours']);
        self::assertSame(['job_runs_at_hour', 'job_runs_at_minute'], $config['shows']['daily']);
        self::assertSame(['job_runs_weekday', 'job_runs_at_hour', 'job_runs_at_minute'], $config['shows']['weekly']);
        self::assertSame(['job_runs_month_day', 'job_runs_at_hour', 'job_runs_at_minute'], $config['shows']['monthly']);
        self::assertSame([], $config['shows']['none']);
        self::assertSame('/modules/relical/index.php/jobs/next-runs', $config['url']);
        self::assertSame('', $config['jobId']);
        self::assertSame(['next' => 'relical-next-runs', 'never' => 'relical-never-runs', 'result' => 'relical-keep-result'], $config['lines']);
        self::assertSame('Next runs: working them out…', $config['waiting']);
        self::assertSame(array_merge(BackupJobsView::RUNS_ELEMENTS, ['job_keep_mode'], array_values(BackupJobsView::KEEP_ELEMENTS)), $config['send']);
        $script = PageMarkup::script($html, 'relical-runs');
        self::assertStringContainsString("names.forEach(function (name) { var row = rowOf(name); if (row) { rows[name] = row; group.appendChild(row); } }); groups.push({node: group, names: names}); if (fields) { fields.appendChild(group); } });", $script, 'each field goes into the row, in its phrase (SCREENS-4 V9)');
        self::assertMatchesRegularExpression("/var shown = cfg\\.shows\\[choice\\] \\|\\| \\[\\];.*?rows\\[name\\]\\.style\\.display = shown\\.indexOf\\(name\\) < 0 \\? 'none' : '';/", $script, 'only the chosen choice\'s fields show');
        // Only the answer to the latest request is shown.
        self::assertMatchesRegularExpression('/if \(request\.readyState !== 4 \|\| mine !== seq\) \{ return; \}/', $script);
        self::assertStringContainsString("request.open('POST', cfg.url, true);", $script);
        self::assertStringContainsString("'forgery_protection_token=' + encodeURIComponent(token())", $script);
        self::assertStringContainsString("document.addEventListener('change', asks);", $script);
    }

    /**
     * SCREENS-3 6g: the radios "Keep these, and remove older backups:"
     * (chosen on a blank job) with the six sentences and their helper, and
     * "Keep every backup"; the result line under them, rendered for the
     * values the page opens with.
     */
    public function testKeepIsTwoRadiosWithTheTableAndKeepEverythingsLine(): void
    {
        $html = self::add();

        self::assertStringContainsString('<label><input type="radio" name="job_keep_mode" value="table" checked>Keep these, and remove older backups:</label><br>', $html);
        self::assertStringContainsString('<label><input type="radio" name="job_keep_mode" value="everything">Keep every backup</label><br>', $html);
        self::assertStringContainsString('<span class="relical-hint hint" id="relical-keep-result" aria-live="polite">After a year of daily runs this keeps 29 backups; the oldest is about 10 months old. The newest backup always stays.</span>', $html);
        self::assertStringNotContainsString('relical-keep-everything', $html);

        $script = PageMarkup::script($html, 'relical-job');
        self::assertMatchesRegularExpression('/if \(choice && modeRow\) \{ choice\.appendChild\(modeRow\); \} if \(table && tableRadio\) \{ under\(table, tableRadio\); \}/', $script, 'the radios in the Keep row, the sentences under the first');
        self::assertMatchesRegularExpression('/table\.classList\.toggle\(cfg\.greyed, !!all\);.*?input\.disabled = !!all;/', $script, 'Keep every backup greys the sentences');
        self::assertSame('relical-not-available', PageMarkup::config($html, 'relical-job')['greyed']);

        // Keep every backup chosen: the result line says nothing is removed.
        $fields = BackupJobsView::addFields(self::DESTINATIONS, self::fixtureRecords()[2]);
        self::assertSame(BackupJobsView::KEEP_EVERYTHING_LINE, self::forecast(self::values($fields), null)['result']);
    }

    /** SCREENS-3 6f: Backup type is read only, with its helper; 6d: the count. */
    public function testAddAJobShowsBackupTypeAsPlainTextAndCountsTheSubscriptions(): void
    {
        $html = self::add();

        self::assertStringContainsString('<span class="relical-label">Backup type</span><div><span>Incremental</span><span class="relical-hint hint">Each run stores only what changed; every backup restores on its own.</span></div>', $html);
        self::assertStringContainsString('<span class="relical-count" id="relical-job-count">334 subscriptions</span>', $html);
        self::assertSame('1 subscription', BackupJobsView::subscriptionCount(1));

        // Plesk cannot count: no count, and the helper says the job still takes every subscription (SCREENS-4 3b).
        $unknown = self::add(self::DESTINATIONS, [], null);
        self::assertStringContainsString('<span class="relical-count" id="relical-job-count"></span>', $unknown);
        self::assertStringContainsString('Every subscription. New ones are included as they are created. The number of subscriptions could not be worked out now: Plesk did not list the subscriptions. The job still takes every subscription.', $unknown);
    }

    public function testAddJobLeavesOffEveryFieldThatIsNotBuilt(): void
    {
        $html = self::add();

        foreach (['Start from', 'Blank job', 'Server settings', 'Extra folders', 'Mail failures to', 'plan item', 'Storage Box', 'Type</label>', 'Filled from'] as $absent) {
            self::assertStringNotContainsString($absent, $html, $absent);
        }
        // What is not built is shown greyed, never left off and never as working.
        foreach (['Files and folders (not yet available)', 'Warn me (not yet available)', 'Customers (not yet available)'] as $greyed) {
            self::assertStringContainsString($greyed, $html, $greyed);
        }
    }

    /**
     * SCREENS-3 6g: the hours row shows while Hourly is chosen or when its
     * count was above 0 as the page opened, the newest row only then; a
     * row the script hides sends 0, and Hourly sets an hours count of 0 to
     * 24. The script's data says so.
     */
    public function testTheHiddenKeepRowsAndHourlysTwentyFour(): void
    {
        $config = PageMarkup::config(self::add(), 'relical-job');
        self::assertSame(BackupJobsView::KEEP_ELEMENTS, $config['keep']);
        self::assertSame(['hourly', 'last'], $config['hideable']);
        self::assertSame(['every' => 'hours', 'count' => '24'], $config['hourly']);
        self::assertSame('job_keep_hourly', $config['names']['hourly']);
        self::assertArrayNotHasKey('g13', $config, 'the G13 lines are gone');
        self::assertArrayNotHasKey('group', $config, 'the group line "For each covered subscription:" is gone');
        $script = PageMarkup::script(self::add(), 'relical-job');
        self::assertMatchesRegularExpression("/var shown = opened\\[tier\\] \\|\\| \\(tier === 'hourly' && everyValue\\(\\) === cfg\\.hourly\\.every\\);/", $script);
        self::assertMatchesRegularExpression("/if \\(!shown && row\\.style\\.display !== 'none'\\) \\{ typed\\[tier\\] = input\\.value; input\\.value = '0'; \\}/", $script, 'a hidden row sends 0');
        self::assertMatchesRegularExpression("/else if \\(shown && row\\.style\\.display === 'none' && typed\\[tier\\] !== undefined\\) \\{ input\\.value = typed\\[tier\\]; \\}/", $script, 'the typed value comes back');
        self::assertMatchesRegularExpression("/if \\(every\\.value === cfg\\.hourly\\.every && hours && count\\.trim\\(\\) === '0'\\) \\{ hours\\.value = cfg\\.hourly\\.count;/", $script, 'Hourly sets 0 to 24');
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
            'job_keep_hourly' => '0', 'job_keep_daily' => '0', 'job_keep_weekly' => '0', 'job_keep_monthly' => '0', 'job_keep_yearly' => '0', 'job_keep_last' => '0',
        ]), ['d1'], 'admin', self::jobsPhp($calls));
        self::assertSame([], $calls, 'nothing is sent');
        self::assertFalse($outcome['stored']);
        $errors = $outcome['errors'];
        self::assertSame([
            'job_name' => 'Give the job a name.',
            'job_sources' => 'Tick at least one part.',
            'job_destination' => 'Choose a destination.',
            'job_keep_yearly' => 'Keep at least one backup: set one line above 0.',
        ], $errors);

        $html = self::add(self::DESTINATIONS, $errors);
        foreach ($errors as $element => $message) {
            self::assertMatchesRegularExpression('#name="' . $element . '(\[\])?"[^<]*>(?:(?!<div class="form-row">).)*<ul class="errors"><li>' . preg_quote($message, '#') . '</li></ul>#s', $html, $element);
        }

        $keep = ['hourly' => '0', 'daily' => 'x', 'weekly' => '8', 'monthly' => '1000', 'yearly' => '0', 'last' => '0'];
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
        self::assertStringContainsString("BackupJobsView::saveNew([\$form, 'getValue'], array_keys(\$destinations), \$this->actor(), \$this->jobsPhp(), self::coverageAtSave())", $source);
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
            'job_keep_hourly' => ' 0', 'job_keep_daily' => '14', 'job_keep_weekly' => '8', 'job_keep_monthly' => '12', 'job_keep_yearly' => '1', 'job_keep_last' => '2'];
        $posted = BackupJobsView::posted(static fn (string $element): mixed => $values[$element] ?? null, BackupJobRules::DEFAULT_RUNS, false);

        self::assertSame(['name' => 'Nightly sites', 'whole_subscription' => false, 'sources' => ['db', 'files', 'mail'], 'leave_out_logs' => false,
            'covers' => ['kind' => 'server', 'items' => []], 'except' => [], 'destination' => 'd1',
            'runs' => BackupJobRules::DEFAULT_RUNS,
            'keep' => ['hourly' => '0', 'daily' => '14', 'weekly' => '8', 'monthly' => '12', 'yearly' => '1', 'last' => '2', 'everything' => false]], $posted, 'the ticks as posted');
        $payload = BackupJobsView::addPayload($posted);
        // The years line is sent between months and newest (SCREENS-3 6g).
        self::assertSame($posted, BackupJobRules::addPayload($payload), 'jobs.php reads it as sent');
        self::assertSame(['files', 'db', 'mail'], BackupJobRules::values($posted, ['d1'])['sources'], 'the rules put the parts in run order');
        self::assertSame(['rev' => 3, 'name' => 'Bäckerei', 'runs' => BackupJobRules::DEFAULT_RUNS, 'leave_out_logs' => true], BackupJobRules::setPayload(BackupJobsView::setPayload(3, 'Bäckerei', BackupJobRules::DEFAULT_RUNS, true)));
        self::assertSame(['rev' => 3, 'name' => 'Bäckerei', 'runs' => null, 'leave_out_logs' => false], BackupJobRules::setPayload(BackupJobsView::setPayload(3, 'Bäckerei', null, false)), 'a job slice 1 saved keeps no Runs');
        self::assertMatchesRegularExpression('/^[\x20-\x7e]+$/D', BackupJobsView::setPayload(3, 'Bäckerei', null, true), 'printable ASCII, as mod_wrapper carries it');
        self::assertSame('Job Nightly sites saved.', BackupJobsView::saved('Nightly sites'));
    }

    /** Each form of Runs as Add job posts it, and what jobs.php add receives. */
    public function testEachFormOfRunsIsSentAsTheCoreTakesIt(): void
    {
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        $base = ['job_name' => 'Shops', 'job_sources' => ['files']];
        foreach ([
            [['job_runs_every' => 'hours', 'job_runs_hours' => '2', 'job_runs_minute' => '15'], ['every' => 'hours', 'hours' => 2, 'minute' => 15, 'at' => '', 'weekday' => '', 'month_day' => '']],
            [['job_runs_every' => 'daily', 'job_runs_at_hour' => '1', 'job_runs_at_minute' => '30'], ['every' => 'daily', 'hours' => 0, 'minute' => 0, 'at' => '01:30', 'weekday' => '', 'month_day' => '']],
            [['job_runs_every' => 'weekly', 'job_runs_weekday' => 'monday', 'job_runs_at_hour' => '03', 'job_runs_at_minute' => '00'], ['every' => 'weekly', 'hours' => 0, 'minute' => 0, 'at' => '03:00', 'weekday' => 'monday', 'month_day' => '']],
            [['job_runs_every' => 'monthly', 'job_runs_month_day' => 'last', 'job_runs_at_hour' => '23', 'job_runs_at_minute' => '59'], ['every' => 'monthly', 'hours' => 0, 'minute' => 0, 'at' => '23:59', 'weekday' => '', 'month_day' => 'last']],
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
            [['job_runs_every' => 'daily', 'job_runs_at_hour' => '24'], ['job_runs_at_hour' => 'Use a time from 00:00 to 23:59, as HH:MM.']],
            [['job_runs_every' => 'weekly', 'job_runs_at_minute' => ''], ['job_runs_at_hour' => 'Use a time from 00:00 to 23:59, as HH:MM.']],
            [['job_runs_every' => 'hours', 'job_runs_hours' => '5'], ['job_runs_every' => 'Runs hours is not a value the form offers.']],
            [['job_runs_every' => 'monthly', 'job_runs_month_day' => '31'], ['job_runs_every' => 'Runs month_day is not a value the form offers.']],
            [['job_runs_every' => 'yearly'], ['job_runs_every' => 'Runs every must be one of hours, daily, weekly, monthly.']],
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
        self::assertSame('Job Site archive saved.', $outcome['message']);
        self::assertSame(['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0, 'last' => 0, 'everything' => true], self::sentPayload($calls[0])['keep']);
        $stored = BackupJobRules::values(self::sentPayload($calls[0]), ['d1'])['keep'];
        self::assertSame(['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0, 'last' => 0, 'everything' => true], $stored, 'stored as Keep everything');

        // Keep everything with the hidden table at 0 is no refusal: the counts are not read.
        $calls = [];
        $zero = ['job_keep_hourly' => '0', 'job_keep_daily' => '0', 'job_keep_weekly' => '0', 'job_keep_monthly' => '0', 'job_keep_yearly' => '0', 'job_keep_last' => '0'];
        self::assertTrue(BackupJobsView::saveNew(self::post($fields, $base + $zero + ['job_keep_mode' => 'everything']), ['d1'], 'admin', self::jobsPhp($calls))['stored']);
        self::assertTrue(self::sentPayload($calls[0])['keep']['everything']);

        $calls = [];
        self::assertTrue(BackupJobsView::saveNew(self::post($fields, $base + ['job_keep_mode' => 'table', 'job_keep_hourly' => '24']), ['d1'], 'admin', self::jobsPhp($calls))['stored']);
        self::assertSame(['hourly' => '24', 'daily' => '14', 'weekly' => '8', 'monthly' => '12', 'yearly' => '0', 'last' => '0', 'everything' => false], self::sentPayload($calls[0])['keep'], 'the years line is sent as typed');

        foreach ([null, '', 'archive', ['everything']] as $mode) {
            $calls = [];
            $outcome = BackupJobsView::saveNew(self::post($fields, $base + ['job_keep_mode' => $mode]), ['d1'], 'admin', self::jobsPhp($calls));
            self::assertSame([], $calls, 'no Keep choice: nothing is sent, ' . json_encode($mode));
            self::assertSame(['stored' => false, 'errors' => ['job_keep_mode' => 'Choose one: Keep these, and remove older backups, or Keep every backup.'], 'level' => '', 'message' => '', 'id' => '', 'name' => ''], $outcome);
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
            'Add job' => [self::add(), 'relical-job', ['relical-runs-fields', 'relical-keep-fields', 'relical-keep-choice', 'relical-job-covers-choice']],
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
            . 'Object\\.keys\\(cfg\\.keep\\)\\.forEach\\(function \\(tier\\) \\{ var row = rowOf\\(cfg\\.keep\\[tier\\]\\); var unit = document\\.getElementById\\(cfg\\.units\\[tier\\]\\); '
            . 'if \\(!row\\) \\{ return; \\} keepRows\\[tier\\] = row; keep\\.appendChild\\(row\\); if \\(unit\\) \\{ row\\.appendChild\\(unit\\); \\} \\}\\);/',
            $script,
            'the six Keep boxes go into the Keep row, each followed by its words'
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
            "/if \\(cfg\\.backUp\\.built\\.indexOf\\(tick\\.value\\) < 0\\) \\{ return; \\} if \\(parts\\) \\{ .*? tick\\.disabled = false; return; \\} .*? tick\\.disabled = true;/",
            $script,
            'the ticks are greyed unless "Only these parts:" is chosen'
        );
        self::assertMatchesRegularExpression(
            "/if \\(partsBox && partsRadio\\) \\{ under\\(partsBox, partsRadio\\); if \\(sourcesRow\\) \\{ partsBox\\.insertBefore\\(sourcesRow, partsBox\\.firstChild\\); \\} \\}/",
            $script,
            'the ticks stand under "Only these parts:"'
        );
        self::assertMatchesRegularExpression(
            "/if \\(coversRow && choice\\) \\{ choice\\.appendChild\\(coversRow\\); \\}/",
            PageMarkup::script(self::add(), 'relical-job-subscriptions'),
            'the Subscriptions radios stand in their row (the row\'s own script, SCREENS-4 3a)'
        );
        self::assertStringNotContainsString('G13', $script, 'the G13 lines are gone');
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

        self::assertSame(BackupJobsView::KEEP_ELEMENTS, $config['keep']);
        self::assertSame(1, preg_match('#<div class="relical-dest-rows relical-job-plain" id="relical-job-keep">(.*?)</div></div>\s*</div>#s', $html, $m));
        self::assertMatchesRegularExpression(
            '#^\s*<div class="relical-row"><span class="relical-label relical-label-live">Keep</span><div><div id="relical-keep-choice"></div>\s*'
            . '<div class="relical-sub-option" id="relical-keep-table"><div class="relical-keep" id="relical-keep-fields"></div>'
            . '<div id="relical-keep-units"><span class="relical-keep-unit" id="relical-keep-unit-hourly">hours</span> <span class="relical-keep-unit" id="relical-keep-unit-daily">days</span> '
            . '<span class="relical-keep-unit" id="relical-keep-unit-weekly">weeks</span> <span class="relical-keep-unit" id="relical-keep-unit-monthly">months</span> '
            . '<span class="relical-keep-unit" id="relical-keep-unit-yearly">years</span> <span class="relical-keep-unit" id="relical-keep-unit-last">backups, whatever their age</span> </div>'
            . '<span class="relical-hint hint" id="relical-keep-help">Days, weeks, months and years without a backup are not counted. A backup that any line keeps stays.</span></div>\s*'
            . '<span class="relical-hint hint" id="relical-keep-result" aria-live="polite">After a year of daily runs this keeps 29 backups; the oldest is about 10 months old. The newest backup always stays.</span>\s*$#u',
            $m[1]
        );
        self::assertSame(['hourly' => 'relical-keep-unit-hourly', 'daily' => 'relical-keep-unit-daily', 'weekly' => 'relical-keep-unit-weekly', 'monthly' => 'relical-keep-unit-monthly', 'yearly' => 'relical-keep-unit-yearly', 'last' => 'relical-keep-unit-last'], $config['units']);
        self::assertSame(1, substr_count($html, BackupJobsView::KEEP_HELP), 'the helper is the row\'s');
        foreach (BackupJobsView::KEEP_ELEMENTS as $tier => $name) {
            self::assertSame(1, substr_count($html, 'name="' . $name . '"'), $name);
            self::assertStringContainsString(sprintf('<label for="%s">%s</label>', $name, BackupJobsView::KEEP_LABELS[$tier]), $html);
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
        self::assertSame(['24', '7', '0', '0', '0', '0'], array_map($values, array_values(BackupJobsView::KEEP_ELEMENTS)));

        $values = self::values(BackupJobsView::addFields(self::DESTINATIONS, $weekly));
        self::assertSame(['weekly', 'sunday', '03', '00'], [$values('job_runs_every'), $values('job_runs_weekday'), $values('job_runs_at_hour'), $values('job_runs_at_minute')]);

        $html = self::add(['d1' => 'Backup server', 'd2' => 'Second server'], [], 334, $archive);
        self::assertStringContainsString('<p class="relical-muted" id="relical-filled-from">Filled from the job Site archive. Saved, the new job backs up again on its own; it does not copy what Site archive has already stored.</p>', $html);
        self::assertStringContainsString('<input name="job_name" value="Copy of Site archive"', $html);
        self::assertStringContainsString('<option value="d1" selected>Backup server</option>', $html, 'the job\'s destination, not "Choose a destination"');
        self::assertStringContainsString('<option value="daily" selected>Daily</option>', $html);
        self::assertStringContainsString('<option value="01" selected>01</option>', $html);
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

        self::assertStringContainsString('<label><input type="radio" name="job_keep_mode" value="everything" checked>Keep every backup</label>', $html);
        self::assertStringContainsString('<label><input type="radio" name="job_keep_mode" value="table">Keep these, and remove older backups:</label>', $html);
        self::assertStringContainsString('id="relical-keep-result" aria-live="polite">' . BackupJobsView::KEEP_EVERYTHING_LINE . '</span>', $html);
        // Its table shows the blank job's counts, should the table be chosen.
        self::assertSame(['0', '14', '8', '12', '0', '0'], array_map(self::values($fields), array_values(BackupJobsView::KEEP_ELEMENTS)));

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
    /** SCREENS-3 6a: Duplicate of a job without Runs opens on "Only when I press Run now". */
    public function testDuplicateOfAJobSavedWithoutRunsOpensOnRunNowOnly(): void
    {
        $values = self::values(BackupJobsView::addFields(self::DESTINATIONS, self::sliceOneRecord()));
        self::assertSame(['none', '01', '00'], [$values('job_runs_every'), $values('job_runs_at_hour'), $values('job_runs_at_minute')]);
        $html = self::add(self::DESTINATIONS, [], 334, self::sliceOneRecord());
        self::assertStringContainsString('<span class="relical-hint hint" id="relical-never-runs">This job never runs by itself.</span>', $html);
        self::assertStringContainsString('id="relical-next-runs" aria-live="polite" hidden></span>', $html);
        self::assertStringContainsString('id="relical-keep-result" aria-live="polite">The newest backup always stays.</span>', $html);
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
        self::assertStringContainsString('display: flex', $body('#relical-keep-fields .form-row'), 'each Keep sentence is one line');
        // The Runs row's own form rows take no box (a field error then
        // stands under the row): their fields are the flex items of the
        // phrase they stand in, inside #relical-runs-fields (SCREENS-4 V9;
        // testAFieldErrorStandsOnItsOwnLineUnderTheRunsAndKeepRows).
        self::assertStringContainsString('display: contents', $body('#relical-runs-fields .form-row'));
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
                '/if \\(choice && modeRow\\) \\{ choice\\.appendChild\\(modeRow\\); \\} if \\(table && tableRadio\\) \\{ under\\(table, tableRadio\\); \\}/',
                $script,
                $page
            );
            self::assertStringNotContainsString('after(table, tableRadio)', $script, $page . ': not after the radio input, before its label');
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
            // The select's name is the row's label, "Run this job"; "every"
            // and the other words stand before their selects (6e).
            $body = self::cssBody($rules, '#job_runs_every-form-row > .field-name');
            self::assertStringContainsString('position: absolute;', $body, $page);
            self::assertStringContainsString('width: 1px;', $body, $page);
            self::assertSame('', self::cssBody($rules, '#job_runs_hours-form-row > .field-name'), $page . ': "every" shows');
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

        self::assertMatchesRegularExpression('#<td>Status</td>\s*<td><span class="relical-pill relical-pill-ok">OK</span> last run 11 Nov 2026 04:00&nbsp;&middot; <a href="/index/log">Log</a></td>#', $html);
        self::assertMatchesRegularExpression('#<td>Newest good backup</td><td>11 Nov 2026 04:00</td>#', $html);
        // report-jobs.json gives j1 no next run.
        self::assertMatchesRegularExpression('#<td>Next run</td><td>–</td>#', $html);
        self::assertStringContainsString('<button type="submit" class="relical-button" id="relical-run-now">Run now</button>', $html);
        self::assertStringNotContainsString('http-equiv="refresh"', $html);

        // Name, Runs and Leave out log files are fields; Back up,
        // Subscriptions, Backup type, Keep and Destination are text, each
        // its own row (SCREENS-3 7b).
        preg_match_all('/<input name="([^"]+)"/', $html, $m);
        self::assertSame(['job_name'], $m[1]);
        preg_match_all('/<select name="([^"]+)"/', $html, $m);
        self::assertSame(BackupJobsView::RUNS_ELEMENTS, $m[1]);
        self::assertStringContainsString('<select name="job_runs_every"><option value="daily" selected>Daily</option><option value="hours">Hourly</option>', $html);
        foreach ([
            ['relical-job-saved', 'Back up', 'Only these parts: Website files, Databases'],
            ['relical-job-saved-subscriptions', 'Subscriptions', 'The whole server'],
            ['relical-job-saved-except', 'Except', 'None'],
            ['relical-job-type', 'Backup type', 'Incremental'],
            ['relical-job-saved-destination', 'Destination', 'Backup server'],
        ] as [$id, $label, $value]) {
            self::assertStringContainsString(sprintf('id="%s">' . "\n", $id), $html, $id);
            self::assertStringContainsString(sprintf('<span class="relical-label">%s</span><div><span>%s</span>', $label, $value), $html, $label);
        }
        self::assertStringContainsString('<span class="relical-label">Keep</span><div><span class="relical-saved-line">One backup a day for the last 14 days</span><span class="relical-saved-line">One backup a week for the last 8 weeks</span><span class="relical-saved-line">One backup a month for the last 12 months</span>'
            . '<span class="relical-hint hint" id="relical-keep-result" aria-live="polite">After a year of daily runs this keeps 29 backups; the oldest is about 10 months old. The newest backup always stays.</span>', $html);
        // The number of subscriptions in the job now, from its list (SCREENS-4 5a).
        self::assertStringContainsString('<span class="relical-label">Subscriptions</span><div><span>The whole server</span><span class="relical-hint hint">1 subscription</span></div>', $html);
        self::assertStringContainsString('<span class="relical-label">Except</span><div><span>None</span></div>', $html);
        self::assertStringContainsString('<span class="relical-label relical-label-live">Run this job</span>', $html);
        self::assertStringContainsString('Next runs: Fri 13 Nov 01:00 · Sat 14 Nov 01:00 · Sun 15 Nov 01:00.', $html);
        self::assertStringNotContainsString('A run stores what it finds.', $html);
        // The next-runs request names this job, so the saved Keep is counted.
        self::assertSame('j1', PageMarkup::config($html, 'relical-runs')['jobId']);
        // J5's hint, hidden until the select changes; the saved Runs and Keep for it.
        self::assertStringContainsString('<span class="relical-hint hint" id="relical-runs-j5" hidden>' . self::escaped(BackupJobRules::HOURLY_NOT_KEPT) . '</span>', $html);
        self::assertSame(['every' => 'daily', 'everything' => false, 'hourly' => 0, 'message' => BackupJobRules::HOURLY_NOT_KEPT], PageMarkup::config($html, 'relical-job')['j5']);
        // The line that says what cannot be changed yet, under Name, with Except (SCREENS-4 5c).
        self::assertStringContainsString('<p class="relical-muted" id="relical-job-fixed">' . self::escaped(BackupJobsView::FIXED_LINE_EXCEPT) . '</p>', $html);
        // Delete is shown disabled with its grey note (7a).
        self::assertStringContainsString('<span class="relical-button" aria-disabled="true" id="relical-job-delete">Delete</span> <span class="relical-not-available">Not available yet</span>', $html);
        // Leave out log files is the live tick of More options, not a text row.
        self::assertStringContainsString('<input type="checkbox" name="job_leave_out_logs" value="1" checked>', $html);
        self::assertStringNotContainsString('<span class="relical-label">Leave out log files</span>', $html);
        self::assertStringNotContainsString('name="job_keep_mode"', $html, 'Keep is no field of a saved job');
        self::assertStringNotContainsString('name="job_keep_daily"', $html);
        foreach (['Check now', 'What it covers', 'When you save', 'When you press Run now', 'Save and run now', 'G13'] as $absent) {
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
            . '<span class="relical-hint hint">Website files, databases, mail and Plesk configuration of each subscription.</span></div>', $whole);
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
        self::assertMatchesRegularExpression('#<td>Status</td>\s*<td>Nothing backed up yet\.&nbsp;&middot; <a href="/index/log">Log</a></td>#', $html, 'on, never run');
        self::assertMatchesRegularExpression('#<td>Next run</td><td>12 Nov 2026 12:15</td>#', $html, 'the report\'s wall time');
    }

    /** An off job: Status Off with when it was turned off, Next run "–", Turn on in place of Turn off; Run now stays. */
    public function testTheJobPageOfAnOffJob(): void
    {
        $weekly = self::fixtureRecords()[1];
        self::assertFalse($weekly['enabled']);
        $html = self::edit($weekly, self::runsResults(), self::locks());

        self::assertMatchesRegularExpression('#<td>Status</td>\s*<td><span class="relical-pill relical-pill-off">Off</span> Turned off 10 Nov 2026 14:30&nbsp;&middot; <a href="/index/log">Log</a></td>#', $html);
        self::assertMatchesRegularExpression('#<td>Next run</td><td>–</td>#', $html);
        self::assertStringContainsString('action="/modules/relical/index.php/jobs/turn-on" id="relical-switch-form"', $html);
        self::assertStringContainsString('<button type="submit" class="relical-button" id="relical-turn-on">Turn on</button>', $html);
        self::assertStringNotContainsString('Turn off', $html);
        self::assertStringContainsString('id="relical-run-now">Run now</button>', $html);
        self::assertStringContainsString('<select name="job_runs_every"><option value="daily">Daily</option><option value="hours">Hourly</option><option value="weekly" selected>Weekly</option>', $html);

        // Its own run still shows Running.
        self::assertStringContainsString('<span class="relical-pill relical-pill-info">Running</span>', self::edit($weekly, self::runsResults(), self::locks(false, ['j2'])));
    }

    /** A job that keeps everything shows it as text with its grey line. */
    public function testTheJobPageOfAKeepEverythingJob(): void
    {
        $html = self::edit(self::fixtureRecords()[2], self::runsResults(), self::locks());

        self::assertStringContainsString('<span class="relical-label">Keep</span><div><span class="relical-saved-line">Keep every backup</span><span class="relical-hint hint" id="relical-keep-result" aria-live="polite">Nothing is ever removed. Every backup stays, so anything deleted later can still be restored. Space used grows with every run.</span>', $html);
        self::assertMatchesRegularExpression('#<td>Next run</td><td>12 Nov 2026 01:00</td>#', $html);
    }

    /** A job slice 1 saved without Runs: one more choice in the Runs select, chosen; Next run "–". */
    public function testTheJobPageOfAJobSavedWithoutRuns(): void
    {
        $html = self::edit(self::sliceOneRecord(), self::fixtureResults(), self::locks());

        self::assertStringContainsString('<option value="monthly">Monthly</option><option value="none" selected>Only when I press Run now</option></select>', $html);
        self::assertMatchesRegularExpression('#<td>Next run</td><td>–</td>#', $html);
        self::assertStringContainsString('<span class="relical-label">Keep</span><div><span class="relical-saved-line">One backup a day for the last 14 days</span><span class="relical-saved-line">One backup a week for the last 8 weeks</span><span class="relical-saved-line">One backup a month for the last 12 months</span><span class="relical-hint hint" id="relical-keep-result" aria-live="polite">The newest backup always stays.</span>', $html);
        self::assertStringContainsString('<span class="relical-hint hint" id="relical-never-runs">This job never runs by itself.</span>', $html);
        self::assertSame([], PageMarkup::duplicateIds($html));
        self::assertSame('none', self::values(BackupJobsView::jobFields(self::sliceOneRecord()))('job_runs_every'));
        self::assertStringContainsString('<option value="none">Only when I press Run now</option>', self::edit(self::job(), self::fixtureResults(), self::locks()), 'a saved job may be set to Run now only');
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
            // In the markup the Runs row follows the saved Keep, so its script stands after the result line; the order list puts it first.
            foreach (['id="relical-job-fixed"', 'id="relical-job-saved"', 'id="relical-job-saved-subscriptions"', 'id="relical-job-saved-keep"', 'id="relical-job-runs"', 'id="relical-job-more"'] as $part) {
                self::assertGreaterThan($at, $at = (int) strpos($html, $part), $part . ' follows');
            }
        }
        $html = self::edit(self::job(), self::fixtureResults(), self::locks());
        self::assertSame(
            ['job_name', '#relical-job-fixed', '#relical-job-saved', '#relical-job-saved-subscriptions', '#relical-job-saved-except', '#relical-job-runs', '#relical-job-type', '#relical-job-saved-keep', '#relical-job-saved-destination', '#relical-job-more'],
            PageMarkup::config($html, 'relical-job')['order']
        );
        $script = PageMarkup::script($html, 'relical-job');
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
        self::assertSame(['stored' => true, 'errors' => [], 'level' => 'info', 'message' => 'Job Shops hourly saved.', 'id' => '', 'name' => 'Shops hourly'], $outcome);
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

        // A job with Runs may be set to Run now only (SCREENS-3 open point 4), and a bad time is refused under its field.
        $calls = [];
        self::assertTrue(BackupJobsView::saveJob(self::post($fields, ['job_runs_every' => 'none']), $hourly, 'admin', self::jobsPhp($calls))['stored']);
        self::assertNull(BackupJobRules::setPayload($calls[0][3])['runs']);
        $calls = [];
        self::assertSame(['job_runs_minute' => 'Use a minute from 0 to 59.'], BackupJobsView::saveJob(self::post($fields, ['job_runs_minute' => '75']), $hourly, 'admin', self::jobsPhp($calls))['errors']);
        self::assertSame(['job_runs_every' => 'Runs every must be one of hours, daily, weekly, monthly.'], BackupJobsView::saveJob(self::post($fields, ['job_runs_every' => 'yearly']), $hourly, 'admin', self::jobsPhp($calls))['errors']);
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
        self::assertSame(['files', 'db', 'mail', 'panel-config'], $sent['sources']);
        self::assertSame(['files', 'db', 'mail', 'panel-config'], BackupJobRules::BUILT_SOURCES);

        // The ticks are greyed with the whole subscription, so whatever
        // they hold the parts sent are the built ones.
        $calls = [];
        BackupJobsView::saveNew(self::post($fields, $base + ['job_back_up' => 'whole', 'job_sources' => ['db']]), ['d1'], 'admin', self::jobsPhp($calls));
        self::assertSame(['files', 'db', 'mail', 'panel-config'], self::sentPayload($calls[0])['sources']);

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
        self::assertSame(['files', 'db', 'mail', 'panel-config'], self::sentPayload($calls[0])['sources']);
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
            [['job_covers' => 'plan_item'], 'Subscriptions must be one of the choices on the form.'],
            [['job_covers' => 'domains'], 'Subscriptions must be one of the choices on the form.'],
            [['job_back_up' => 'parts', 'job_sources' => ['files', 'extra-folders']], 'The data source extra-folders is not built in this version.'],
            [['job_back_up' => 'parts', 'job_sources' => ['server-settings']], 'The data source server-settings is not built in this version.'],
            [['job_back_up' => 'parts', 'job_sources' => ['files', 'nonsense']], 'Sources entry must be one of files, db, mail, panel-config, server-settings, extra-folders.'],
            // The whole subscription does not hide a part no screen offers.
            [['job_back_up' => 'whole', 'job_sources' => ['mail', 'files', 'db', 'panel-config', 'server-settings']], 'The data source server-settings is not built in this version.'],
            [['job_back_up' => 'whole', 'job_sources' => ['nonsense']], 'Sources entry must be one of files, db, mail, panel-config, server-settings, extra-folders.'],
            [['job_back_up' => 'whole', 'job_sources' => [['files']]], 'Sources entry must be one of files, db, mail, panel-config, server-settings, extra-folders.'],
            [['job_back_up' => null, 'job_sources' => ['extra-folders']], 'The data source extra-folders is not built in this version.'],
            // A value that is no word at all is refused, not read as missing.
            [['job_back_up' => ['whole']], 'Back up must be the whole subscription or only these parts.'],
            [['job_covers' => ['server']], 'Subscriptions must be one of the choices on the form.'],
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
        self::assertSame(['panel-config', 'mail', 'files', 'db'], $whole('job_sources'), 'the greyed ticks open as a blank job\'s');
    }

    // ----- Save and run now -----

    /**
     * SCREENS-3 6j and section 10: Save goes to the Jobs list with J1;
     * Save and run now goes to the job's page with J2 when the run
     * started, or J3 when it did not. The job stays stored either way.
     */
    public function testSaveAndRunNowSaysJ1J2OrJ3(): void
    {
        self::assertSame(['level' => 'info', 'message' => 'Job Daily backup saved.'], BackupJobsView::added('Daily backup', null), 'J1');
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
        self::assertSame(['started' => false, 'level' => 'info', 'message' => 'Job Daily backup saved.'], $after);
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
        self::assertSame('Job Daily backup saved.', $outcome['message']);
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
            'the Jobs list' => self::index(BackupJobsView::rows([self::wholeJob(), self::job()], self::DESTINATIONS, self::fixtureResults(), self::locks(), [self::class, 'jobUrl'], self::zone(), self::listed(['j1' => 334]))),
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

        self::assertMatchesRegularExpression('#<td>Status</td>\s*<td>Nothing backed up yet\.&nbsp;&middot; <a href="/index/log">Log</a></td>#', $html);
        self::assertStringContainsString('<td>Newest good backup</td><td>–</td>', $html);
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

    // ----- the browser pass of 16 November 2026 (browser-check.md, slice 3) -----

    /**
     * Finding 4: Add a job's result line never changed, because the Runs
     * script took #relical-keep-result as it ran, before the element was
     * drawn. No script of a jobs page looks an element up before it
     * stands in the page, on any page and in any state, and the Runs
     * script looks its three lines up when it uses them.
     */
    public function testNoJobsPageScriptLooksUpAnElementBeforeItStands(): void
    {
        $pages = [
            'Add a job' => self::add(),
            'Add a job with no destination' => self::add([]),
            'Add a job refused' => self::add(self::DESTINATIONS, ['job_keep_yearly' => 'Keep at least one backup: set one line above 0.']),
            'Add a job after Duplicate' => self::add(self::DESTINATIONS, [], 334, self::fixtureRecords()[2]),
            'a saved job' => self::edit(self::job(), self::runsResults(), self::locks()),
            'a saved whole-subscription job' => self::edit(self::wholeJob(), self::runsResults(), self::locks()),
            'a saved job while it runs' => self::edit(self::job(), self::runsResults(), self::locks(false, ['j1'])),
            'a job saved without Runs' => self::edit(self::sliceOneRecord(), self::runsResults(), self::locks()),
            'the Jobs list' => self::index(BackupJobsView::rows([self::job()], self::DESTINATIONS, self::fixtureResults(), self::locks(), [self::class, 'jobUrl'], self::zone())),
            'the empty Jobs list' => self::index([]),
        ];
        foreach ($pages as $page => $html) {
            self::assertSame([], PageMarkup::idsLookedUpBeforeTheyStand($html), $page);
        }

        // The Runs script stands after the result line, and asks for each
        // line when it shows an answer.
        foreach (['Add a job' => $pages['Add a job'], 'a saved job' => $pages['a saved job']] as $page => $html) {
            $result = strpos($html, 'id="relical-keep-result"');
            self::assertIsInt($result, $page);
            self::assertGreaterThan($result, strpos($html, '<script', (int) strpos($html, 'id="relical-runs"')), $page . ': the Runs script follows the result line');
            $script = PageMarkup::script($html, 'relical-runs');
            self::assertStringContainsString("function show(answer) { var next = document.getElementById(cfg.lines.next); var never = document.getElementById(cfg.lines.never); var result = document.getElementById(cfg.lines.result); if (next) { next.textContent = answer.next_runs; next.hidden = answer.never === true; } if (never) { never.hidden = answer.never !== true; } if (result) { result.textContent = keepRefused() ? '' : answer.result; }", $script, $page);
            self::assertStringContainsString('function showRuns() { var choice = every ? every.value : \'\'; var shown = cfg.shows[choice] || []; var next = document.getElementById(cfg.lines.next); var never = document.getElementById(cfg.lines.never);', $script, $page);
            self::assertSame(3, substr_count($script, 'document.getElementById(cfg.lines.next)'), $page . ': in showRuns, show and ask, each when it runs');
            self::assertSame(2, substr_count($script, 'document.getElementById(cfg.lines.result)'), $page . ': in show and in quiet (SCREENS-4 V7), each when it runs');
            self::assertSame(['next' => 'relical-next-runs', 'never' => 'relical-never-runs', 'result' => 'relical-keep-result'], PageMarkup::config($html, 'relical-runs')['lines'], $page);
        }

        // The check itself: the order as it was, a lookup that runs later,
        // and a function that is never called.
        $box = '<div id="relical-runs" data-config="' . htmlspecialchars('{"lines":{"result":"late"}}', ENT_QUOTES) . '"></div>';
        $asItWas = $box . "<script>(function () { var box = document.getElementById('relical-runs'); var cfg = JSON.parse(box.getAttribute('data-config')); var result = document.getElementById(cfg.lines.result); })();</script><span id=\"late\"></span>";
        self::assertSame(['late (script 1)'], PageMarkup::idsLookedUpBeforeTheyStand($asItWas));
        $called = $box . "<script>(function () { var box = document.getElementById('relical-runs'); var cfg = JSON.parse(box.getAttribute('data-config')); function show() { var x = document.getElementById('late'); } [1].forEach(function () { show(); }); })();</script><span id=\"late\"></span>";
        self::assertSame(['late (script 1)'], PageMarkup::idsLookedUpBeforeTheyStand($called));
        $later = $box . "<script>(function () { var box = document.getElementById('relical-runs'); var cfg = JSON.parse(box.getAttribute('data-config')); function show() { var x = document.getElementById(cfg.lines.result); } function never() { document.getElementById('late'); } document.addEventListener('change', function () { show(); }); window.setTimeout(show, 0); })();</script><span id=\"late\"></span>";
        self::assertSame([], PageMarkup::idsLookedUpBeforeTheyStand($later));
    }

    /**
     * Findings 6 and 7: a field error that Plesk writes into a field's box
     * widened that box in our flex rows and pushed the words and selects
     * after it away. The rules proved in the lab's browser: the boxes and
     * (in the Runs row) the rows themselves take no box of their own, and
     * an error stands on a line of its own under the row.
     */
    public function testAFieldErrorStandsOnItsOwnLineUnderTheRunsAndKeepRows(): void
    {
        foreach (['Add a job' => self::add(), 'a saved job' => self::edit(self::job(), self::runsResults(), self::locks())] as $page => $html) {
            $rules = self::cssRules($html);
            self::assertStringContainsString('flex-wrap: wrap;', self::cssBody($rules, '#relical-keep-fields .form-row'), $page);
            self::assertStringContainsString('display: flex;', self::cssBody($rules, '#relical-keep-fields .form-row'), $page);
            self::assertStringContainsString('display: contents;', self::cssBody($rules, '#relical-keep-fields .form-row > .field-value'), $page);
            $keepError = self::cssBody($rules, '#relical-keep-fields .form-row .field-errors');
            self::assertStringContainsString('order: 9;', $keepError, $page);
            self::assertStringContainsString('flex: 0 0 100%;', $keepError, $page);
            foreach (['#relical-runs-fields .form-row', '#relical-runs-fields .form-row > .field-value'] as $selector) {
                self::assertStringContainsString('display: contents;', self::cssBody($rules, $selector), $page . ': ' . $selector);
                self::assertStringNotContainsString('display: flex', self::cssBody($rules, $selector), $page . ': ' . $selector);
            }
            $runsError = self::cssBody($rules, '#relical-runs-fields .field-errors');
            self::assertStringContainsString('order: 9;', $runsError, $page);
            self::assertStringContainsString('flex: 0 0 100%;', $runsError, $page);

            // A row the scripts hide (style.display = 'none' on the row)
            // stays hidden: an inline style outranks every rule here, as
            // long as none of them is !important.
            foreach ($rules as [$selector, $body]) {
                if (str_starts_with($selector, '#relical-runs-fields') || str_starts_with($selector, '#relical-keep-fields')) {
                    self::assertStringNotContainsString('!important', $body, $page . ': ' . $selector);
                }
            }
            self::assertStringContainsString("rows[name].style.display = shown.indexOf(name) < 0 ? 'none' : '';", PageMarkup::script($html, 'relical-runs'), $page);
        }
        self::assertStringContainsString("row.style.display = shown ? '' : 'none';", PageMarkup::script(self::add(), 'relical-job'));
    }

    /**
     * Finding 6: after a refused Save the red field error and the grey
     * J5 hint said the same sentence one under the other, and the red one
     * stayed when the select moved on. At most one of them shows: the
     * hint hides while the Run this job row carries a field error, and a
     * change of the select clears that error and shows the hint by J5's
     * rule. The refusal and its words are the server's, unchanged.
     */
    public function testJ5IsSaidOnceOnASavedJobsPage(): void
    {
        $html = self::edit(self::job(), self::runsResults(), self::locks());
        // The page's own script (the Runs script stands inside #relical-job; the refusals' script after it).
        $script = PageMarkup::script($html, 'relical-job');

        self::assertStringContainsString("var runsRow = every && every.closest ? every.closest('.form-row') : null;", $script);
        self::assertStringContainsString(
            "function rowError() { if (!runsRow) { return false; } if (runsRow.classList.contains('error')) { return true; } return Array.prototype.some.call(runsRow.querySelectorAll('.field-errors'), function (span) { return span.style.display !== 'none' && span.textContent.trim() !== ''; }); }",
            $script
        );
        self::assertStringContainsString(
            "function clearRowError() { if (!runsRow) { return; } Array.prototype.forEach.call(runsRow.querySelectorAll('.field-errors'), function (span) { span.innerHTML = ''; span.style.display = 'none'; }); runsRow.classList.remove('error'); }",
            $script
        );
        self::assertStringContainsString("var j5Applies = !j5.everything && j5.hourly === 0 && j5.every !== 'hours';", $script);
        self::assertStringContainsString("function showHint() { if (hint) { hint.hidden = !(changed && j5Applies && every && every.value === 'hours') || rowError(); } }", $script);
        self::assertStringContainsString("if (every) { every.addEventListener('change', function () { changed = true; clearRowError(); showHint(); }); }", $script);
        self::assertStringContainsString("if (runsRow && window.MutationObserver) { new MutationObserver(showHint).observe(runsRow, {attributes: true, attributeFilter: ['class'], childList: true, characterData: true, subtree: true}); }", $script);
        self::assertStringNotContainsString("hint.hidden = every.value !== 'hours';", $script, 'the old hint that ignored the error is gone');
        // The hint stands outside the row the observer watches, so showing it changes nothing there.
        self::assertStringContainsString('if (hint && runsFields && runsFields.parentNode) { runsFields.parentNode.insertBefore(hint, runsFields.nextSibling); }', $script);
        self::assertStringContainsString('<span class="relical-hint hint" id="relical-runs-j5" hidden>', $html);
    }

    /**
     * Finding 5: Save and run now, our own button, stood against Plesk's
     * Save in another blue and size with no gap. On Add a job it takes
     * Plesk's own primary classes and Plesk's Save is drawn as an
     * ordinary button; a saved job's page has no Save and run now and its
     * Save stays Plesk's primary button.
     */
    public function testAddAJobsThreeButtonsShareOneStyle(): void
    {
        $html = self::add();
        $script = PageMarkup::script($html, 'relical-job');
        self::assertStringContainsString("button.className = 'btn action';", $script);
        self::assertStringNotContainsString('relical-primary', $script);
        self::assertStringContainsString("if (send.classList.contains('action') && document.getElementById(cfg.saveRun.id)) { send.classList.remove('action'); }", $script);
        self::assertLessThan(strpos($script, 'followSave();'), strpos($script, 'send.parentNode.insertBefore(button, send);'), 'only once the button is placed');
        $rule = self::cssBody(self::cssRules($html), '#relical-save-run');
        self::assertStringContainsString('margin: 0 8px 4px 0;', $rule);
        self::assertStringContainsString('vertical-align: middle;', $rule);
        self::assertStringNotContainsString('id="relical-save-run"', $html, 'without the script there is no such button and Save stays primary');

        $saved = self::edit(self::job(), self::runsResults(), self::locks());
        self::assertStringNotContainsString("classList.remove('action')", $saved);
        self::assertStringNotContainsString("button.className = 'btn action';", $saved, 'no Save and run now here');
    }

    /**
     * Finding 5, second pass: while the form is being sent Plesk's form
     * script disables its Save (the property and its class 'disabled')
     * while Save and run now stayed live, and after a refused save it
     * gives its Save the class 'action' back, so two primary buttons
     * stood side by side. On Add a job the script watches Plesk's Save
     * for as long as the page lives: it takes 'action' off whenever it
     * comes back while Save and run now stands on the page, and Save and
     * run now follows Save in being disabled and enabled again. A saved
     * job's page has no such watch; without the script nothing changes.
     */
    public function testSaveAndRunNowFollowsPlesksSaveWhileTheFormIsSent(): void
    {
        $html = self::add();
        $script = PageMarkup::script($html, 'relical-job');

        // (1) the class 'action' comes off whenever it comes back, only
        // while Save and run now stands on the page (a remove of a class
        // that is not there would still be a change of the attribute, and
        // the watch would wake itself without end).
        self::assertStringContainsString(
            "function followSave() { if (send.classList.contains('action') && document.getElementById(cfg.saveRun.id)) { send.classList.remove('action'); }",
            $script
        );
        // (2) Save and run now disabled, with Plesk's class, while Save is,
        // and both taken back when Save is enabled again.
        self::assertStringContainsString(
            "var off = send.disabled || send.classList.contains('disabled'); button.disabled = off; button.classList.toggle('disabled', off); }",
            $script
        );
        // The watch on Save's class and disabled state, for as long as the
        // page lives: an observer that is never disconnected.
        self::assertStringContainsString(
            "followSave(); if (window.MutationObserver) { new MutationObserver(followSave).observe(send, {attributes: true, attributeFilter: ['class', 'disabled']}); } if (document.readyState !== 'complete') { window.addEventListener('load', followSave); }",
            $script
        );
        self::assertStringNotContainsString('disconnect(', $script);
        self::assertStringNotContainsString('plainSave', $script, 'the one-off removal is gone');
        self::assertLessThan(
            strpos($script, 'new MutationObserver(followSave)'),
            strpos($script, 'send.parentNode.insertBefore(button, send);'),
            'the watch starts once the button is placed'
        );
        // A press still posts as before: the button sends through Save.
        self::assertStringContainsString("button.addEventListener('click', function () { viaSaveRun = true; send.click(); });", $script);

        // (3) only on Add a job.
        $saved = self::edit(self::job(), self::runsResults(), self::locks());
        self::assertStringNotContainsString('followSave', $saved);
        self::assertStringNotContainsString('.observe(send', $saved);
        self::assertStringNotContainsString("button.classList.toggle('disabled'", $saved);

        // (4) without the script: Plesk's Save as Plesk draws it, no button
        // of ours, nothing disabled.
        self::assertStringContainsString('<button type="submit" id="btn-send"></button>', $html);
        self::assertStringNotContainsString('id="relical-save-run"', $html);
        self::assertDoesNotMatchRegularExpression('/<button[^>]*id="btn-send"[^>]*disabled/', $html);
    }

    /**
     * Finding 8: after the three ticks were unticked under "Only these
     * parts:", "The whole subscription" showed three empty greyed ticks
     * under a choice that backs up all three. Under "The whole
     * subscription" the built ticks show ticked and greyed (greyed ticks
     * are not posted, and the server reads 'whole'); "Only these parts:"
     * gives them back as the administrator left them.
     */
    public function testTheWholeSubscriptionShowsItsTicksTicked(): void
    {
        $script = PageMarkup::script(self::add(), 'relical-job');
        self::assertStringContainsString("var leftAs = {}; Array.prototype.forEach.call(ticks, function (tick) { leftAs[tick.value] = tick.checked; });", $script);
        self::assertStringContainsString(
            'function showSources() { var parts = partsRadio && partsRadio.checked; Array.prototype.forEach.call(ticks, function (tick) { if (cfg.backUp.built.indexOf(tick.value) < 0) { return; } '
            . 'if (parts) { if (tick.disabled) { tick.checked = leftAs[tick.value]; } tick.disabled = false; return; } '
            . 'if (!tick.disabled) { leftAs[tick.value] = tick.checked; } tick.checked = true; tick.disabled = true; }); }',
            $script
        );
        self::assertSame(BackupJobRules::BUILT_SOURCES, PageMarkup::config(self::add(), 'relical-job')['backUp']['built'], 'Plesk configuration is not built: its tick is left as it is');
    }

    /**
     * Finding 9: the Jobs list said Running until it was reloaded by
     * hand. While any listed job's own run holds its lock it reloads
     * itself as a saved job's page does; not otherwise. The rows say
     * which, from the one read of the locks the list already makes.
     */
    public function testTheJobsListReloadsItselfWhileAJobsOwnRunHoldsItsLock(): void
    {
        $meta = '<meta http-equiv="refresh" content="5;url=/modules/relical/index.php/jobs/index">';
        $jobs = [self::job(), array_replace(self::job('Second'), ['id' => 'j2'])];
        foreach ([['j1'], ['j2'], ['j1', 'j2']] as $held) {
            $rows = BackupJobsView::rows($jobs, self::DESTINATIONS, self::fixtureResults(), self::locks(false, $held), [self::class, 'jobUrl'], self::zone());
            self::assertSame(BackupJobsView::REFRESH_SECONDS, BackupJobsView::listRefreshSeconds($rows), implode(',', $held));
            self::assertSame(1, substr_count(self::index($rows), $meta), implode(',', $held));
            foreach ($rows as $row) {
                self::assertSame(in_array($row['url'] === '/jobs/edit?id=j1' ? 'j1' : 'j2', $held, true), $row['running']);
            }
        }
        // relical.lock alone (the nightly 0.3.0 run), another job's lock, no lock, locks unread: no reload.
        foreach ([self::locks(true), self::locks(false, ['j9']), self::locks(), BackupJobsView::locks(null, 'exit 1')] as $locks) {
            $rows = BackupJobsView::rows($jobs, self::DESTINATIONS, self::fixtureResults(), $locks, [self::class, 'jobUrl'], self::zone());
            self::assertSame(0, BackupJobsView::listRefreshSeconds($rows));
            self::assertStringNotContainsString('http-equiv="refresh"', self::index($rows));
        }
        self::assertStringNotContainsString('http-equiv="refresh"', self::index([]));

        // The controller: one read of the locks for the rows, and the reload from those rows.
        $source = (string) file_get_contents(__DIR__ . '/../plib/controllers/JobsController.php');
        self::assertSame(1, preg_match('/public function indexAction\(\)\s*\{(.*?)\n    \}/s', $source, $m));
        self::assertSame(1, substr_count($m[1], '$this->locks()'), 'no extra root call per row');
        self::assertStringContainsString('$this->view->refreshSeconds = 0;', $m[1], 'no reload unless the rows say so');
        self::assertStringContainsString("\$this->view->refreshUrl = pm_Context::getActionUrl('jobs', 'index');", $m[1]);
        self::assertStringContainsString('$this->view->refreshSeconds = BackupJobsView::listRefreshSeconds($this->view->rows);', $m[1]);
        self::assertLessThan(strpos($m[1], 'listRefreshSeconds('), strpos($m[1], 'BackupJobsView::rows('));
    }

    // S4-V1a

    // S4-V1b

    // S4-V1c

    // S4-C5

    /** The core's refusal of a repository recorded as another id's (keys.go:141-143). */
    private const CORE_OTHER_ID = 'the repository for example.test belongs to subscription id "17" (recorded in /etc/relical/keys/example.test.id), but the inventory gives id "42": '
        . 'the name was reused or another subscription was renamed onto it. To start a new repository for this subscription, move /etc/relical/keys/example.test.key, '
        . '/etc/relical/keys/example.test.id and the repository itself aside; relical never deletes them';

    /** The core's refusal of a key without an owner file under inventory_command (run.go:456-457). */
    private const CORE_NO_OWNER = 'the repository for example.test has a key (/etc/relical/keys/example.test.key) but no owner file, so it may belong to an earlier subscription of the same name: '
        . 'if it is this subscription\'s (id "42"), run relical adopt --subscription example.test once to record the id';

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function recreatedRows(): iterable
    {
        $row = ['subscription' => 'example.test', 'ok' => false, 'time' => '2026-11-11T02:00:04Z'];
        yield 'another id, website files' => [$row + ['unit' => 'files', 'error' => self::CORE_OTHER_ID]];
        yield 'another id, a database' => [$row + ['unit' => 'db:example_wp', 'error' => self::CORE_OTHER_ID]];
        yield 'no owner file, website files' => [$row + ['unit' => 'files', 'error' => self::CORE_NO_OWNER]];
        yield 'another id, the forget' => [$row + ['unit' => 'repository', 'error' => self::CORE_OTHER_ID]];
        yield 'no owner file, the forget without a unit' => [$row + ['error' => self::CORE_NO_OWNER]];
    }

    /**
     * SCREENS-4 5d: when the first failed row is the core's refusal of a
     * re-created subscription, the Jobs list's Last run and the job page's
     * Status give "{subscription}: " and the sentence, without the unit and
     * without the core's text.
     *
     * @dataProvider recreatedRows
     * @param array<string, mixed> $failed
     */
    public function testARecreatedSubscriptionIsNamedInPlainWords(array $failed): void
    {
        $results = BackupJobsView::results(0, (string) json_encode(['jobs' => [[
            'job' => 'j1', 'name' => 'Website backup', 'subscriptions' => 2, 'ok' => false, 'failed' => 2,
            'last_run' => '2026-11-11T02:00:04Z', 'last_success' => null, 'warning' => 'no good backup yet',
            'rows' => [
                ['subscription' => 'other.example.test', 'unit' => 'files', 'ok' => true, 'time' => '2026-11-11T02:00:02Z', 'error' => ''],
                $failed,
                ['subscription' => 'third.example.test', 'unit' => 'files', 'ok' => false, 'time' => '2026-11-11T02:00:05Z', 'error' => 'restic: unable to open repository'],
            ],
        ]]]), false);
        $want = 'example.test: This repository belongs to an earlier subscription of the same name.';

        self::assertSame('example.test: ' . BackupJobsView::RECREATED_SENTENCE, $want);
        self::assertSame($want, BackupJobsView::failureReason($failed));
        $lastRun = BackupJobsView::rows([self::job()], self::DESTINATIONS, $results, self::locks(), [self::class, 'jobUrl'], self::zone(), null, self::now())[0]['last_run'];
        self::assertSame(['word' => 'Failed', 'class' => 'relical-pill-fail', 'time' => 'today 04:00', 'reason' => $want, 'none' => ''], $lastRun);
        self::assertSame($want, BackupJobsView::facts(self::job(), $results, self::locks(), self::zone())['status']['reason']);
    }

    /**
     * The page knows the refusal by the core's two fragments, and every
     * other failure keeps the built reason; the first failed row decides.
     */
    public function testOnlyTheCoresTwoRefusalsAreNamedAsARecreatedSubscription(): void
    {
        self::assertSame('belongs to subscription id', BackupJobsView::RECREATED_OTHER_ID);
        self::assertSame('but no owner file, so it may belong to an earlier subscription of the same name', BackupJobsView::RECREATED_NO_OWNER);
        self::assertStringContainsString(BackupJobsView::RECREATED_OTHER_ID, self::CORE_OTHER_ID);
        self::assertStringContainsString(BackupJobsView::RECREATED_NO_OWNER, self::CORE_NO_OWNER);

        self::assertSame('example.test db:example_wp: mysqldump: access denied', BackupJobsView::failureReason(['subscription' => 'example.test', 'unit' => 'db:example_wp', 'ok' => false, 'error' => 'mysqldump: access denied']));
        self::assertSame('example.test files: failed', BackupJobsView::failureReason(['subscription' => 'example.test', 'unit' => 'files', 'ok' => false, 'error' => '']));
        self::assertSame('restic: exit 1', BackupJobsView::failureReason(['ok' => false, 'error' => 'restic: exit 1']));
        self::assertSame(BackupJobsView::RECREATED_SENTENCE, BackupJobsView::failureReason(['ok' => false, 'error' => self::CORE_OTHER_ID]));

        $report = static fn (array $rows): array => BackupJobsView::results(0, (string) json_encode(['jobs' => [[
            'job' => 'j1', 'name' => 'Website backup', 'subscriptions' => 2, 'ok' => false, 'failed' => count($rows),
            'last_run' => '2026-11-11T02:00:04Z', 'last_success' => null, 'warning' => 'no good backup yet', 'rows' => $rows,
        ]]]), false);
        $reason = static fn (array $results): string => BackupJobsView::facts(self::job(), $results, self::locks(), self::zone())['status']['reason'];
        $dump = ['subscription' => 'example.test', 'unit' => 'db:example_wp', 'ok' => false, 'time' => '2026-11-11T02:00:04Z', 'error' => 'mysqldump: access denied'];
        $recreated = ['subscription' => 'other.example.test', 'unit' => 'files', 'ok' => false, 'time' => '2026-11-11T02:00:05Z', 'error' => str_replace('example.test', 'other.example.test', self::CORE_OTHER_ID)];

        self::assertSame('example.test db:example_wp: mysqldump: access denied', $reason($report([$dump, $recreated])));
        self::assertSame('other.example.test: This repository belongs to an earlier subscription of the same name.', $reason($report([$recreated, $dump])));
    }

    // S4-E4a

    private const COV_G1 = 'c5c5c5c5-0000-4000-8000-000000000005';
    private const COV_G2 = '7d1eb050-d9e7-11f1-9a94-063fd813c4b4';
    private const COV_G3 = '00000002-0000-4000-8000-000000000002';

    /**
     * jobs/coverage's decision (task S4-E4a) with a stand-in for
     * coverage.php: the posted fields, the arguments it ran with (null
     * when it ran nothing) and the answer.
     *
     * @param array<string, mixed> $post
     * @param ?array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $result
     * @return array{0: array<string, mixed>, 1: ?list<list<string>>}
     */
    private static function coverage(bool $formValid, array $post, ?array $result = null): array
    {
        $ran = [];
        $answer = BackupJobsView::coverage(
            $formValid,
            static fn (string $element): mixed => $post[$element] ?? null,
            static function (array $args) use (&$ran, $result): array {
                $ran[] = $args;

                return $result ?? ['code' => 0, 'data' => ['counts' => ['server' => 7]], 'stdout' => '', 'stderr' => '', 'timed_out' => false];
            }
        );

        return [$answer, $ran === [] ? null : $ran];
    }

    public function testCoverageRunsNothingWhenPleskRefusesTheToken(): void
    {
        [$answer, $ran] = self::coverage(false, ['seq' => '7', 'op' => 'count', 'kind' => 'server']);

        self::assertNull($ran);
        self::assertSame(['ok' => false, 'seq' => 7, 'reason' => 'the page has expired; open it again'], $answer);
        self::assertSame(BackupJobsView::NEXT_RUNS_REFUSED, $answer['reason']);
    }

    public function testCoverageHandsThePostedChipsToTheScriptOneGuidAnArgument(): void
    {
        [$answer, $ran] = self::coverage(true, [
            'seq' => '12',
            'op' => 'count',
            'kind' => 'plans',
            'job_covers_plans' => self::COV_G1 . ',' . self::COV_G2,
            'job_covers_clients' => '',
            'job_covers_subscriptions' => self::COV_G3,
            'job_except' => self::COV_G2,
        ]);

        self::assertSame([['count', 'plans', '--plan', self::COV_G1, '--plan', self::COV_G2, '--subscription', self::COV_G3, '--except', self::COV_G2]], $ran);
        self::assertSame(['ok' => true, 'seq' => 12, 'counts' => ['server' => 7]], $answer);
        self::assertSame(['job_covers_plans' => '--plan', 'job_covers_clients' => '--client', 'job_covers_subscriptions' => '--subscription', 'job_except' => '--except'], BackupJobsView::COVERAGE_LISTS);

        [, $ran] = self::coverage(true, ['seq' => '1', 'op' => 'list', 'kind' => 'switched_on']);
        self::assertSame([['list', 'switched_on']], $ran);
        [, $ran] = self::coverage(true, ['seq' => '1', 'op' => 'choices', 'picker' => 'plans', 'kind' => 'server']);
        self::assertSame([['choices', 'plans']], $ran);
        [, $ran] = self::coverage(true, ['seq' => '1', 'op' => 'choices', 'picker' => 'except', 'kind' => 'clients', 'job_covers_clients' => self::COV_G1]);
        self::assertSame([['choices', 'except', 'clients', '--client', self::COV_G1]], $ran);
    }

    public function testCoverageEchoesSeqAsPosted(): void
    {
        self::assertSame(4, self::coverage(true, ['seq' => '4', 'op' => 'count', 'kind' => 'server'])[0]['seq']);
        self::assertSame(0, self::coverage(true, ['seq' => 'x', 'op' => 'count', 'kind' => 'server'])[0]['seq']);
        self::assertSame(0, self::coverage(false, ['op' => 'count'])[0]['seq']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refusedCoveragePosts(): iterable
    {
        yield 'no operation' => [[], 'coverage.php takes count <kind>, list <kind> or choices <picker>'];
        yield 'an unknown kind' => [['op' => 'count', 'kind' => 'plan_item'], 'coverage.php count takes a kind: server, switched_on, plans, clients, subscriptions, not "plan_item"'];
        yield 'a kind that is not text' => [['op' => 'list', 'kind' => ['server']], 'coverage.php list takes a kind: server, switched_on, plans, clients, subscriptions'];
        yield 'an unknown picker' => [['op' => 'choices', 'picker' => 'domains'], 'coverage.php choices takes a picker: plans, clients, subscriptions, except, not "domains"'];
        yield 'a GUID with a capital' => [['op' => 'count', 'kind' => 'plans', 'job_covers_plans' => strtoupper(self::COV_G1)], 'job_covers_plans must be GUIDs in lower case joined by ","'];
        yield 'a list with an empty GUID' => [['op' => 'count', 'kind' => 'plans', 'job_except' => self::COV_G1 . ','], 'job_except must be GUIDs in lower case joined by ","'];
        yield 'a list that is not text' => [['op' => 'count', 'kind' => 'clients', 'job_covers_clients' => [self::COV_G1]], 'job_covers_clients must be GUIDs in lower case joined by ","'];
        yield 'an option in a list' => [['op' => 'count', 'kind' => 'server', 'job_covers_subscriptions' => '--all'], 'job_covers_subscriptions must be GUIDs in lower case joined by ","'];
    }

    /**
     * A post no page sends is refused, never filtered: nothing runs.
     *
     * @dataProvider refusedCoveragePosts
     * @param array<string, mixed> $post
     */
    public function testCoverageRefusesAPostNoPageSends(array $post, string $reason): void
    {
        [$answer, $ran] = self::coverage(true, ['seq' => '3'] + $post);

        self::assertNull($ran);
        self::assertSame(['ok' => false, 'seq' => 3, 'reason' => $reason], $answer);
    }

    /** @return iterable<string, array{array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool}, string}> */
    public static function failedCoverageRuns(): iterable
    {
        yield 'no answer within 21 seconds' => [['code' => -1, 'data' => null, 'stdout' => '', 'stderr' => '', 'timed_out' => true], 'the server did not finish in time'];
        yield 'refused by the script' => [['code' => 2, 'data' => ['error' => 'refused: --plan takes a GUID in lower case, not "x".'], 'stdout' => '', 'stderr' => '', 'timed_out' => false], '--plan takes a GUID in lower case, not "x"'];
        yield 'Plesk could not be read' => [['code' => 1, 'data' => ['error' => 'The subscriptions could not be read from Plesk: Plesk API-RPC error: busy.'], 'stdout' => '', 'stderr' => '', 'timed_out' => false], 'the subscriptions could not be read from Plesk: Plesk API-RPC error: busy'];
        yield 'relical-root missing' => [['code' => -1, 'data' => null, 'stdout' => '', 'stderr' => 'Cannot start the process', 'timed_out' => false], 'cannot start the process'];
        yield 'an answer that is not JSON' => [['code' => 0, 'data' => null, 'stdout' => 'Warning', 'stderr' => '', 'timed_out' => false], 'the answer of coverage.php could not be read'];
        yield 'an answer with an error' => [['code' => 0, 'data' => ['error' => 'odd'], 'stdout' => '', 'stderr' => '', 'timed_out' => false], 'the answer of coverage.php could not be read'];
    }

    /**
     * @dataProvider failedCoverageRuns
     * @param array{code: int, data: ?array<mixed>, stdout: string, stderr: string, timed_out: bool} $result
     */
    public function testCoverageThatFailsAnswersWithTheReason(array $result, string $reason): void
    {
        [$answer, $ran] = self::coverage(true, ['seq' => '9', 'op' => 'count', 'kind' => 'server'], $result);

        self::assertSame([['count', 'server']], $ran);
        self::assertSame(['ok' => false, 'seq' => 9, 'reason' => $reason], $answer);
    }

    // S4-E4b

    /** The Subscriptions row of a blank Add a job, read as a browser reads it. */
    private static function subscriptionsRow(string $html): \DOMXPath
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $dom->loadHTML('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new \DOMXPath($dom);
    }

    /** The markup of the Subscriptions row alone, from its opening tag to the script after it. */
    private static function subscriptionsMarkup(string $html): string
    {
        $start = strpos($html, '<div class="relical-dest-rows relical-job-plain" id="relical-job-subscriptions"');
        self::assertNotFalse($start, 'the row is on the page');
        // The row ends at its own script, the one that reads the row: the
        // script of _switch-help.phtml stands inside the row, before the
        // pickers and Except, and is taken out rather than cut at.
        $reads = strpos($html, "document.getElementById('relical-job-subscriptions')", $start);
        self::assertNotFalse($reads, 'the row has its script');
        $end = strrpos(substr($html, 0, $reads), '<script');
        self::assertNotFalse($end);
        self::assertGreaterThan($start, $end);
        $row = (string) preg_replace('#<script\b.*?</script>#s', '', substr($html, $start, $end - $start));
        foreach (['relical-job-except', 'relical-job-picker-except', 'relical-job-picker-plans', 'relical-job-picker-clients', 'relical-job-picker-subscriptions'] as $id) {
            self::assertStringContainsString('id="' . $id . '"', $row, 'the cut row holds #' . $id);
        }

        return $row;
    }

    /**
     * SCREENS-4 3a to 3e: the five choices in their order, each count and
     * Show them, the pickers with their search boxes and chips, the live
     * Except line, "How to switch Relical on" with its box, every button
     * of the row a button that never sends the form, and the four hidden
     * elements empty as the page opens.
     */
    public function testAddAJobsSubscriptionsRowHasEveryChoiceLive(): void
    {
        $html = self::add(self::DESTINATIONS, [], 1);
        $x = self::subscriptionsRow($html);
        $node = static function (string $id) use ($x): \DOMElement {
            $found = $x->query('//*[@id="' . $id . '"]');
            self::assertSame(1, $found->length, '#' . $id . ' stands once');

            return $found->item(0);
        };

        // The five radios, in 3a's order and with 3a's words.
        $values = [];
        foreach ($x->query('//input[@type="radio"][@name="job_covers"]') as $radio) {
            $values[] = $radio->getAttribute('value');
        }
        self::assertSame(['server', 'switched_on', 'plans', 'clients', 'subscriptions'], $values);
        self::assertSame(['server' => 'The whole server', 'switched_on' => 'Subscriptions that have Relical switched on', 'plans' => 'Subscriptions on these service plans', 'clients' => 'Subscriptions of these customers or resellers', 'subscriptions' => 'Only these subscriptions'], BackupJobsView::COVERS_MODES);
        // The lines and boxes of the choices stand in the same order, Except last.
        $at = -1;
        foreach (['relical-job-count-line', 'relical-job-covers-server', 'relical-job-count-line-switched-on', 'relical-job-covers-switched-on', 'relical-job-line-plans', 'relical-job-covers-plans', 'relical-job-line-clients', 'relical-job-covers-clients', 'relical-job-line-subscriptions', 'relical-job-covers-subscriptions', 'relical-job-except'] as $id) {
            $next = strpos($html, 'id="' . $id . '"');
            self::assertNotFalse($next, $id);
            self::assertGreaterThan($at, $next, $id . ' follows');
            $at = $next;
        }

        // The whole server: the built count written in, then " · " and a live Show them.
        self::assertSame('1 subscription', $node('relical-job-count')->textContent);
        self::assertSame(' · ', $x->query('//*[@id="relical-job-count-line"]/*[@class="relical-count-sep"]')->item(0)->textContent);
        $show = $node('relical-job-show-them');
        self::assertSame('button', $show->tagName);
        self::assertSame('button', $show->getAttribute('type'));
        self::assertSame('Show them', $show->textContent);
        self::assertFalse($show->hasAttribute('hidden') || $show->hasAttribute('disabled') || $show->hasAttribute('aria-disabled'));
        self::assertSame('relical-job-list-server', $show->getAttribute('aria-controls'));
        // The other choices: their counts and Show them, empty until the first answer.
        foreach (['switched-on', 'plans', 'clients', 'subscriptions'] as $kind) {
            self::assertSame('', $node('relical-job-count-' . $kind)->textContent, $kind);
            $other = $node('relical-job-show-them-' . $kind);
            self::assertSame('button', $other->getAttribute('type'), $kind);
            self::assertSame('Show them', $other->textContent);
            self::assertTrue($other->hasAttribute('hidden'), $kind . ': Show them waits for a count');
            self::assertSame('relical-job-list-' . $kind, $other->getAttribute('aria-controls'));
            $node('relical-job-list-' . $kind);
            $node('relical-job-help-' . $kind);
        }
        // Each choice's line stands in a grey hint line (V4).
        foreach (['relical-job-count-line', 'relical-job-count-line-switched-on', 'relical-job-count-line-plans', 'relical-job-count-line-clients', 'relical-job-count-line-subscriptions'] as $id) {
            self::assertSame('relical-count-line relical-hint hint', $node($id)->getAttribute('class'), $id);
        }

        // The pickers: the button that opens each, its search box (never posted) and its chips.
        $placeholders = ['plans' => 'Search service plans', 'clients' => 'Search customers and resellers', 'subscriptions' => 'Search subscriptions', 'except' => 'Search subscriptions'];
        $buttons = ['plans' => ['relical-job-choose-plans', 'Choose service plans'], 'clients' => ['relical-job-choose-clients', 'Choose'], 'subscriptions' => ['relical-job-choose-subscriptions', 'Choose subscriptions'], 'except' => ['relical-job-except-button', 'Choose subscriptions']];
        foreach ($placeholders as $kind => $placeholder) {
            $picker = $node('relical-job-picker-' . $kind);
            $search = $node('relical-job-search-' . $kind);
            self::assertSame($picker, $search->parentNode, $kind . ': the search box is the picker\'s');
            self::assertSame('input', $search->tagName);
            self::assertSame('text', $search->getAttribute('type'));
            self::assertFalse($search->hasAttribute('name'), $kind . ': the search box is never posted');
            self::assertSame($placeholder, $search->getAttribute('placeholder'), $kind);
            self::assertSame($picker, $node('relical-job-chips-' . $kind)->parentNode, $kind);
            [$id, $words] = $buttons[$kind];
            $button = $node($id);
            self::assertSame('button', $button->tagName, $id);
            self::assertSame('button', $button->getAttribute('type'), $id);
            self::assertSame($words, $button->textContent, $id);
            self::assertFalse($button->hasAttribute('disabled') || $button->hasAttribute('aria-disabled'), $id . ' is live');
            self::assertSame('relical-job-picker-' . $kind, $button->getAttribute('aria-controls'));
        }
        self::assertSame(BackupJobsView::PICKER_SEARCH, $placeholders);

        // Except: live, its count empty until it has chips, its helper.
        $except = $node('relical-job-except');
        self::assertStringNotContainsString('relical-not-available', $except->getAttribute('class'));
        self::assertSame('Except', $x->query('//*[@id="relical-job-except"]/span[@class="relical-except-word"]')->item(0)->textContent);
        self::assertSame('', $node('relical-job-except-count')->textContent);
        self::assertSame('Left out of this job although the choice above includes them.', $node('relical-job-except-help')->textContent);

        // How to switch Relical on: the link-button and its box with 3e's five paragraphs.
        $how = $node('relical-switch-how');
        self::assertSame('button', $how->getAttribute('type'));
        self::assertSame('› How to switch Relical on', $how->textContent);
        self::assertSame('relical-switch-help', $how->getAttribute('aria-controls'));
        self::assertSame('false', $how->getAttribute('aria-expanded'));
        $help = $node('relical-switch-help');
        self::assertTrue($help->hasAttribute('hidden'), 'the box opens closed');
        $paragraphs = [];
        foreach ($x->query('//*[@id="relical-switch-help"]/p') as $p) {
            $paragraphs[] = $p->textContent;
        }
        self::assertSame([
            'Relical is switched on for a subscription by the permission "Backup with Relical" on its service plan or on one of its add-on plans. It is off on every plan until you tick it.',
            // SCREENS-4 3e as changed on 17 November 2026 (X20): where the tick stands, how a plan's Permissions tab is reached, where "Unlock & sync" is.
            '1. In Plesk, open Service Plans and press "Add an Add-on". Name the add-on plan, for example "Backup". On its Permissions tab tick "Backup with Relical", at the foot of the list, and press OK.',
            '2. Add that add-on plan to a subscription: Subscriptions, tick the subscription, Change Plan, choose "add" beside the add-on plan, then OK. Your billing system can add and remove it for you when a customer buys or cancels backups.',
            '3. Or open a service plan in Service Plans, tick "Backup with Relical" on its Permissions tab and press Update & Sync: every subscription on that plan is then switched on.',
            '4. Come back here: the count follows. A subscription whose permissions were changed by hand is locked and keeps its own value until you press "Unlock & sync" in the Account box at the side of its page in Plesk.',
        ], $paragraphs);
        self::assertSame(BackupJobsView::SWITCH_HELP, $paragraphs);
        // Plesk's Service Plans has no tab Add-on Plans (SCREENS-4 0a-quater W1).
        self::assertStringNotContainsString('Add-on Plans', implode("\n", $paragraphs));

        // Every button of the row is type="button": pressing one never sends the form.
        $all = $x->query('//*[@id="relical-job-subscriptions"]//button');
        self::assertGreaterThanOrEqual(10, $all->length);
        foreach ($all as $button) {
            self::assertSame('button', $button->getAttribute('type'), '#' . $button->getAttribute('id'));
        }

        // The four hidden elements are the form's, and post empty as the page opens.
        foreach (['job_covers_plans', 'job_covers_clients', 'job_covers_subscriptions', 'job_except'] as $name) {
            $input = $x->query('//form[@id="plesk-form"]//input[@name="' . $name . '"]');
            self::assertSame(1, $input->length, $name . ' is in the form');
            self::assertSame('hidden', $input->item(0)->getAttribute('type'));
            self::assertSame('', $input->item(0)->getAttribute('value'));
        }
        self::assertSame(['job_covers_plans' => '--plan', 'job_covers_clients' => '--client', 'job_covers_subscriptions' => '--subscription', 'job_except' => '--except'], BackupJobsView::COVERAGE_LISTS);
        self::assertSame(array_keys(BackupJobsView::COVERAGE_LISTS), array_values(BackupJobsView::subscriptionsScript('')['lists']));
        self::assertSame('/modules/relical/index.php/jobs/coverage', PageMarkup::config($html, 'relical-job-subscriptions')['url']);
        self::assertSame([], PageMarkup::duplicateIds($html));
        self::assertSame([], PageMarkup::scriptsBeforeForm($html));
        self::assertSame([], PageMarkup::idsLookedUpBeforeTheyStand($html));
    }

    /**
     * Nothing on the choices' lines, Show them or Except says "Not
     * available yet", and since S4-E5a no radio does either: every
     * choice is live (finding F12).
     */
    public function testNoChoiceOfTheSubscriptionsRowSaysItIsNotAvailableYet(): void
    {
        $html = self::add();
        $row = self::subscriptionsMarkup($html);
        self::assertStringNotContainsString('(not yet available)', $row);
        self::assertStringNotContainsString('aria-disabled', $row);
        self::assertStringNotContainsString(' disabled', $row);
        self::assertSame(BackupJobsView::COVERS_MODES, BackupJobsView::coversOptions());
        foreach (['switched_on', 'plans', 'clients', 'subscriptions'] as $value) {
            self::assertStringContainsString('<input type="radio" name="job_covers" value="' . $value . '">', $html, $value);
            self::assertStringNotContainsString('<input type="radio" name="job_covers" value="' . $value . '" disabled>', $html, $value);
        }
        self::assertStringContainsString('<input type="radio" name="job_covers" value="server" checked>The whole server<', $html);
    }

    /** Every word the row's script writes is SCREENS-4 3b, 3c and 3e's, letter for letter, and comes from the view. */
    public function testTheSubscriptionsScriptsWordsAreTheSheetsLetterForLetter(): void
    {
        $words = BackupJobsView::subscriptionsScript('/jobs/coverage')['words'];
        self::assertSame('Counting…', $words['counting']);
        self::assertSame('1 subscription · Show them', $words['one'] . $words['separator'] . $words['show']);
        self::assertSame('334 subscriptions · Show them', str_replace('%d', '334', $words['many']) . $words['separator'] . $words['show']);
        self::assertSame(BackupJobsView::subscriptionCount(1), $words['one']);
        self::assertSame(BackupJobsView::subscriptionCount(0), str_replace('%d', '0', $words['many']));
        self::assertSame('Hide them', $words['hide']);
        self::assertSame('1 more is not shown.', $words['moreOne']);
        self::assertSame('{n} more are not shown.', str_replace('%d', '{n}', $words['more']));
        self::assertSame(\Noiz\Relical\DestinationsView::itemsTotal(1), $words['totalOne']);
        self::assertSame(\Noiz\Relical\DestinationsView::itemsTotal(7), str_replace('%d', '7', $words['total']));
        self::assertSame(['Subscription', 'Customer or reseller', 'Service plan'], $words['columns']);
        self::assertSame('Locked', $words['locked']);
        self::assertSame('Set on the subscription itself: changes to its service plan and add-on plans reach it only after it is unlocked and synced in Plesk.', $words['lockedLine']);
        self::assertSame('The list could not be worked out now: {reason}.', str_replace('%s', '{reason}', $words['listFailed']));
        self::assertSame('1 more match. Type more to narrow the list.', $words['matchMoreOne']);
        self::assertSame('{n} more match. Type more to narrow the list.', str_replace('%d', '{n}', $words['matchMore']));
        self::assertSame('Nothing matches {text}.', str_replace('%s', '{text}', $words['matchNone']));
        self::assertSame('Remove {words}', str_replace('%s', '{words}', $words['remove']));
        self::assertSame(' (not in the choice above)', $words['notInChoice']);
        self::assertSame('No longer in Plesk', $words['gone']);
        self::assertSame('1 left out', $words['leftOutOne']);
        self::assertSame('{n} left out', str_replace('%d', '{n}', $words['leftOut']));
        self::assertSame('Except is not used with Only these subscriptions.', $words['exceptNotUsed']);
        self::assertSame('Left out of this job although the choice above includes them.', $words['exceptHelp']);
        self::assertSame('The number of subscriptions could not be worked out now: {reason}. The job still takes {what}.', sprintf($words['failed'], '{reason}', '{what}'));
        self::assertSame([
            'server' => 'every subscription',
            'switched_on' => 'every subscription that has Relical switched on',
            'plans' => 'the subscriptions on these service plans',
            'clients' => 'the subscriptions of these customers or resellers',
            'subscriptions' => 'the subscriptions chosen',
        ], $words['what']);
        self::assertSame('The number of subscriptions could not be worked out now: the server did not finish in time. The job still takes the subscriptions chosen.', BackupJobsView::countFailed('subscriptions', 'the server did not finish in time'));
        self::assertSame(BackupJobsView::NEXT_RUNS_UNREACHABLE, $words['unreachable']);
        self::assertSame('How to switch Relical on', BackupJobsView::SWITCH_HOW);
        $cfg = BackupJobsView::subscriptionsScript('/jobs/coverage');
        self::assertSame(25000, $cfg['wait']);
        self::assertSame(300, $cfg['settle']);
        self::assertSame(50, $cfg['matchLimit']);
        self::assertSame(['op' => 'op', 'kind' => 'kind', 'picker' => 'picker'], $cfg['post']);
        self::assertSame('relical-pill relical-pill-warn', $cfg['pills']['zero']);
        self::assertSame('relical-pill relical-pill-info', $cfg['pills']['locked']);

        // The script's own text holds none of the words: they all come from its config.
        $script = PageMarkup::script(self::add(), 'relical-job-subscriptions');
        self::assertStringContainsString("var cfg = JSON.parse(row.getAttribute('data-config'));", $script);
        foreach (['Counting', 'subscription ', 'Show them', 'Hide them', 'not shown', 'item total', 'items total', 'Locked', 'match.', 'Nothing matches', 'Remove ', 'not in the choice', 'No longer in Plesk', 'left out', 'Except is not used', 'could not be worked out', 'the page got no answer', '×'] as $word) {
            self::assertStringNotContainsString($word, $script, $word);
        }
    }

    /** The row's script: one request a burst of changes, the newest answer only, 25 s, Enter adds and never sends, chips written and refusals taken away. */
    public function testTheSubscriptionsScriptAsksTheServerAndKeepsTheNewestAnswer(): void
    {
        $script = PageMarkup::script(self::add(), 'relical-job-subscriptions');
        foreach ([
            // Plesk's forgery token, the four lists and a raised seq with every request.
            "seq += 1; var mine = seq; var parts = ['forgery_protection_token=' + encodeURIComponent(token()), 'seq=' + mine];",
            "pickers.forEach(function (picker) { var input = list(picker); if (input && input.value !== '') { parts.push(encodeURIComponent(cfg.lists[picker]) + '=' + encodeURIComponent(input.value)); } });",
            "request.setRequestHeader('X-Requested-With', 'XMLHttpRequest'); request.timeout = cfg.wait;",
            // No JSON, or no answer in time: the reason is the page's own.
            "if (!answer || typeof answer !== 'object') { answer = {ok: false, reason: words.unreachable}; } if (typeof answer.seq === 'number' && answer.seq !== mine) { return; }",
            "request.ontimeout = end;",
            // Only the newest count, list and items are used.
            "countSeq = ask({op: 'count', kind: chosenKind()}, function (answer, mine) { if (mine !== countSeq) { return; }",
            "listSeq[kind] = ask({op: 'list', kind: kind}, function (answer, mine) { if (listSeq[kind] !== mine) { return; }",
            "itemsSeq[picker] = ask(fields, function (answer, mine) { if (itemsSeq[picker] !== mine) { return; }",
            // The failure sentence with the choice's {what}.
            "var extra = typeof reason === 'string' ? says(words.failed, reason, words.what[kind]) : '';",
            // The chips written into the hidden element; Except empty with Only these subscriptions.
            "input.value = picker === 'except' && exceptUnused() ? '' : chips[picker].map(function (chip) { return chip.guid; }).join(',');",
            // A chip added or removed: written, the refusal of job_covers taken away, the counts asked again.
            "function changed(picker) { write(picker); clearRefusal();",
            // Enter adds the first match and never sends the form.
            "if (event.key !== 'Enter' && event.keyCode !== 13) { return; } event.preventDefault(); event.stopPropagation(); var first = matches(picker)[0]; if (first) { add(picker, first); }",
            // The amber 0 of the switched-on line, with How to switch Relical on (X3: only while nothing is switched on before Except).
            "node.className = 'relical-count' + (amber ? ' ' + cfg.pills.zero : '');",
            "if (kind === 'switched_on' && how) { how.hidden = !amber;",
            // The chips are rebuilt from the hidden elements as the page opens.
            "(input ? input.value.split(',') : []).forEach(function (guid) {",
            // A burst of changes asks once, cfg.settle after the last; a newer request aborts the one it supersedes.
            "if (timer) { window.clearTimeout(timer); } timer = window.setTimeout(function () {",
            "}, cfg.settle);",
            "function ask(fields, done, slot) { if (out[slot]) { out[slot](); }",
            "out[slot] = function () { ended = true; out[slot] = null; request.abort(); };",
            "}, 'count');",
            // A choice that needs chips and has none shows no count and no failure sentence (3b).
            "touched.forEach(function (kind) { setCount(kind, empty(kind) ? null : 'counting'); });",
            "touched.forEach(function (kind) { setCount(kind, null, empty(kind) ? undefined : answer.reason); });",
        ] as $part) {
            self::assertStringContainsString($part, $script);
        }
        // The script never writes markup from an answer: only text nodes.
        self::assertStringNotContainsString('innerHTML = answer', $script);
        self::assertStringNotContainsString('.innerHTML = item', $script);
    }

    /**
     * SCREENS-4 0a-quinquies X3, the row's three cases: 0 with nothing
     * switched on before Except (switched_on_all 0, or no key, as before)
     * draws the amber pill and "How to switch Relical on"; 0 by Except
     * (switched_on_all above 0) the grey count of the other lines, no
     * link and its box closed; above 0 as before. Before the first answer
     * the switched-on line is built with no count and no amber class.
     */
    public function testTheAmberCountShowsOnlyWhenNothingIsSwitchedOnBeforeExcept(): void
    {
        $html = self::add();
        $script = PageMarkup::script($html, 'relical-job-subscriptions');
        foreach ([
            // The number before Except, from each count answer; none when the answer has no key or failed.
            "var switchedOnAll = null;",
            "switchedOnAll = typeof answer.switched_on_all === 'number' ? answer.switched_on_all : null; var counts = answer.counts || {};",
            "if (answer.ok !== true) { switchedOnAll = null;",
            // Amber only for 0 when nothing is switched on before Except.
            "var amber = zero && kind === 'switched_on' && !(typeof switchedOnAll === 'number' && switchedOnAll > 0);",
            "node.className = 'relical-count' + (amber ? ' ' + cfg.pills.zero : '');",
            // The link only with the amber count; its box closed otherwise.
            "if (kind === 'switched_on' && how) { how.hidden = !amber; if (!amber && howBox) { howBox.hidden = true; how.setAttribute('aria-expanded', 'false'); } }",
        ] as $part) {
            self::assertStringContainsString($part, $script);
        }
        self::assertStringNotContainsString("(zero && kind === 'switched_on' ? ' ' + cfg.pills.zero : '')", $script);
        self::assertStringNotContainsString('how.hidden = !zero', $script);

        // The count built into the page before the first answer: empty, plain, and the link hidden.
        $ids = BackupJobsView::subscriptionIds()['kinds']['switched_on'];
        self::assertStringContainsString('<span class="relical-count" id="' . $ids['count'] . '"></span>', $html);
        self::assertStringContainsString('id="relical-switch-how" aria-expanded="false" aria-controls="relical-switch-help" hidden>', $html);
    }

    /**
     * Without the page's script (layout rule 12) Add a job still saves
     * "The whole server": the four hidden elements post empty and nothing
     * of the pickers is a field of the form.
     */
    public function testWithoutTheScriptAddAJobStillSavesTheWholeServer(): void
    {
        $html = self::add();
        self::assertStringNotContainsString(' name="', self::subscriptionsMarkup($html), 'no control of the row is posted');
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        $calls = [];
        $outcome = BackupJobsView::saveNew(self::post($fields, ['job_destination' => 'd1']), ['d1'], 'admin', self::jobsPhp($calls));
        self::assertTrue($outcome['stored']);
        self::assertCount(1, $calls);
        $payload = self::sentPayload($calls[0]);
        self::assertSame(BackupJobRules::addPayload($calls[0][2]), $payload);
        foreach (['job_covers_plans', 'job_covers_clients', 'job_covers_subscriptions', 'job_except'] as $name) {
            self::assertSame('', self::values($fields)($name), $name);
        }
        self::assertSame('server', self::values($fields)('job_covers'));
        self::assertSame(self::sentPayloadWithout($fields), $payload, 'the empty hidden elements change nothing in what is saved');
    }

    /** The payload Add a job sends when the four hidden elements are left out of the post entirely, as before slice 4. */
    private static function sentPayloadWithout(array $fields): array
    {
        $calls = [];
        $without = array_values(array_filter($fields, static fn (array $f): bool => !array_key_exists($f['name'], BackupJobsView::COVERAGE_LISTS)));
        BackupJobsView::saveNew(self::post($without, ['job_destination' => 'd1']), ['d1'], 'admin', self::jobsPhp($calls));

        return self::sentPayload($calls[0]);
    }

    /** "How to switch Relical on" is one partial a saved job's page can include as well (S4-E5b), with its own script. */
    public function testTheSwitchHelpIsAPartialWithItsOwnScript(): void
    {
        $html = self::render(self::VIEWS . '_switch-help.phtml', []);
        self::assertStringContainsString('<button type="button" class="relical-link" id="relical-switch-how" aria-expanded="false" aria-controls="relical-switch-help" hidden>', $html);
        $shown = (static function (): string {
            $relicalSwitchShown = true;
            ob_start();
            include __DIR__ . '/../plib/views/scripts/jobs/_switch-help.phtml';

            return (string) ob_get_clean();
        })();
        self::assertStringContainsString('aria-controls="relical-switch-help">', $shown, 'shown when the page says so');
        self::assertStringContainsString("how.addEventListener('click', function () { help.hidden = !help.hidden; how.setAttribute('aria-expanded', help.hidden ? 'false' : 'true'); });", PageMarkup::script($html, 'relical-switch-how'));
        self::assertSame([], PageMarkup::idsLookedUpBeforeTheyStand($html));
        self::assertStringContainsString("<?php include __DIR__ . '/_switch-help.phtml'; ?>", (string) file_get_contents(self::VIEWS . '_subscriptions.phtml'));
    }

    // S4-E5a

    /** A lower-case GUID as Plesk gives one, numbered. */
    private static function guid(int $n): string
    {
        return sprintf('6f1c2d3e-0000-4000-8000-%012d', $n);
    }

    /**
     * A recording coverage.php for the check at Save: each call's
     * arguments, answered with $data (a count answer; null: Plesk's
     * answer for one subscription switched on), or failing.
     *
     * @param list<list<string>> $asked
     */
    private static function coverageAtSave(array &$asked, ?array $data = null, int $code = 0, bool $timedOut = false): callable
    {
        return static function (array $args) use (&$asked, $data, $code, $timedOut): array {
            $asked[] = $args;
            $data ??= [
                'counts' => ['server' => 1, 'switched_on' => 1, 'plans' => null, 'clients' => null, 'subscriptions' => null],
                'except' => 0,
                'unknown' => ['plans' => [], 'clients' => [], 'subscriptions' => [], 'except' => []],
                'skipped' => [],
            ];
            if ($code !== 0) {
                $data = ['error' => 'the subscriptions could not be read from Plesk: Plesk is busy'];
            }

            return ['code' => $code, 'data' => $timedOut ? null : $data, 'stdout' => (string) json_encode($data), 'stderr' => '', 'timed_out' => $timedOut];
        };
    }

    /** A count answer of coverage.php with $counts and $unknown over the defaults. */
    private static function countAnswer(array $counts, int $except = 0, array $unknown = []): array
    {
        return [
            'counts' => $counts + ['server' => 1, 'switched_on' => 1, 'plans' => null, 'clients' => null, 'subscriptions' => null],
            'except' => $except,
            'unknown' => $unknown + ['plans' => [], 'clients' => [], 'subscriptions' => [], 'except' => []],
            'skipped' => [],
        ];
    }

    /**
     * SCREENS-4 4 (rule 22): a blank Add a job opens with all four ticks
     * ticked, Plesk configuration first and live, and one helper line
     * under "The whole subscription"; Save sends every part this version
     * builds, Plesk configuration last.
     */
    public function testABlankJobTicksAllFourPartsAndTheWholeSubscriptionSendsThemAll(): void
    {
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        self::assertSame(['panel-config', 'mail', 'files', 'db'], self::values($fields)('job_sources'));
        self::assertSame(['files', 'db', 'mail', 'panel-config'], BackupJobRules::BUILT_SOURCES);
        self::assertSame(['panel-config' => 'Plesk configuration', 'mail' => 'Mail', 'files' => 'Website files', 'db' => 'Databases'], BackupJobsView::sourceOptions());
        self::assertSame([], BackupJobsView::notBuiltSources());
        self::assertSame(['Website files, databases, mail and Plesk configuration of each subscription.'], BackupJobsView::WHOLE_HELP);

        $html = self::add();
        foreach (['panel-config' => 'Plesk configuration', 'mail' => 'Mail', 'files' => 'Website files', 'db' => 'Databases'] as $value => $label) {
            self::assertStringContainsString('<input type="checkbox" name="job_sources[]" value="' . $value . '" checked>' . $label . '<', $html, $value);
        }
        self::assertStringNotContainsString('Plesk configuration (not yet available)', $html);
        self::assertStringNotContainsString('Plesk configuration is not available yet', $html);
        self::assertSame(1, substr_count($html, 'Website files, databases, mail and Plesk configuration of each subscription.'));
        self::assertSame(['files', 'db', 'mail', 'panel-config'], PageMarkup::config($html, 'relical-job')['backUp']['built'], 'the script leaves no tick greyed under Only these parts:');

        $calls = [];
        self::assertTrue(BackupJobsView::saveNew(self::post($fields, ['job_back_up' => 'whole']), ['d1'], 'admin', self::jobsPhp($calls))['stored']);
        $sent = self::sentPayload($calls[0]);
        self::assertTrue($sent['whole_subscription']);
        self::assertSame(['files', 'db', 'mail', 'panel-config'], $sent['sources']);
        $record = BackupJobRules::create('j1', BackupJobRules::values($sent, ['d1']), 'admin', self::NOW);
        self::assertSame(['files', 'db', 'mail', 'panel-config'], $record['sources']);
        self::assertTrue($record['whole_subscription']);

        // Only these parts: Plesk configuration alone is a job.
        $calls = [];
        self::assertTrue(BackupJobsView::saveNew(self::post($fields, ['job_back_up' => 'parts', 'job_sources' => ['panel-config']]), ['d1'], 'admin', self::jobsPhp($calls))['stored']);
        $sent = self::sentPayload($calls[0]);
        self::assertSame([false, ['panel-config']], [$sent['whole_subscription'], $sent['sources']]);
        self::assertSame(['panel-config'], BackupJobRules::configEntry(BackupJobRules::create('j2', BackupJobRules::values($sent, ['d1']), 'admin', self::NOW))['sources']);
    }

    /**
     * SCREENS-4 4: Duplicate of a job saved by releases 1 to 4 with "Only
     * these parts:" opens with its own ticks; Plesk configuration is
     * unticked, because that job never had it. Duplicate of a whole
     * subscription opens as a blank job's four.
     */
    public function testDuplicateOfAReleaseFourPartsJobLeavesPleskConfigurationUnticked(): void
    {
        $parts = self::job('Sites', BackupJobRules::DEFAULT_KEEP, ['files', 'db']);
        self::assertSame(['files', 'db'], self::values(BackupJobsView::addFields(self::DESTINATIONS, $parts))('job_sources'));
        $html = self::add(self::DESTINATIONS, [], 334, $parts);
        self::assertStringContainsString('<input type="checkbox" name="job_sources[]" value="panel-config">Plesk configuration<', $html);
        self::assertStringContainsString('<input type="checkbox" name="job_sources[]" value="files" checked>Website files<', $html);

        $release4 = BackupJobRules::decode((string) file_get_contents(__DIR__ . '/fixtures/job-record-release-4-whole.json'), 'j4');
        self::assertSame(['panel-config', 'mail', 'files', 'db'], self::values(BackupJobsView::addFields(self::DESTINATIONS, $release4))('job_sources'));
    }

    /** SCREENS-4 6a: the Jobs list's whole-subscription cell has no grey line. */
    public function testTheWholeSubscriptionCellHasNoGreyLine(): void
    {
        self::assertSame(['text' => 'The whole subscription', 'line' => ''], BackupJobsView::backsUpCell(self::wholeJob()));
        $release4 = BackupJobRules::decode((string) file_get_contents(__DIR__ . '/fixtures/job-record-release-4-whole.json'), 'j4');
        self::assertSame(['text' => 'The whole subscription', 'line' => ''], BackupJobsView::backsUpCell($release4));
        self::assertFalse(defined(BackupJobsView::class . '::WHOLE_NOT_BUILT'));
        $html = self::index(BackupJobsView::rows([$release4], self::DESTINATIONS, self::fixtureResults(), self::locks(), [self::class, 'jobUrl'], self::zone(), self::listed(['j4' => 1]), self::now()));
        self::assertStringNotContainsString('Plesk configuration is not available yet', $html);
        self::assertStringNotContainsString('not available', $html);
    }

    /** SCREENS-4 3a: every choice of Subscriptions is live: no suffix, nothing disabled. */
    public function testEverySubscriptionsChoiceIsLive(): void
    {
        self::assertSame(BackupJobsView::COVERS_MODES, BackupJobsView::coversOptions());
        $covers = array_values(array_filter(BackupJobsView::addFields(self::DESTINATIONS), static fn (array $f): bool => $f['name'] === 'job_covers'))[0];
        self::assertSame('server', $covers['value'], 'a blank job opens on the whole server');
        self::assertArrayNotHasKey('disable', $covers['attributes']);
        $html = self::add();
        foreach (BackupJobsView::COVERS_MODES as $value => $label) {
            self::assertStringContainsString('<input type="radio" name="job_covers" value="' . $value . '"' . ($value === 'server' ? ' checked' : '') . '>' . $label . '<', $html, $value);
        }
        foreach (BackupJobsView::COVERS_MODES as $label) {
            self::assertStringNotContainsString($label . ' (not yet available)', $html);
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function chippedChoices(): iterable
    {
        yield 'service plans' => ['plans', 'job_covers_plans', '--plan'];
        yield 'customers or resellers' => ['clients', 'job_covers_clients', '--client'];
        yield 'only these subscriptions' => ['subscriptions', 'job_covers_subscriptions', '--subscription'];
    }

    /**
     * SCREENS-4 3c, 3f: each choice is saved with the chips of its own
     * hidden element, the GUIDs in the order posted, each once, and
     * Except unless the choice is "Only these subscriptions"; the chips
     * of the other choices are not stored.
     *
     * @dataProvider chippedChoices
     */
    public function testEachChoiceSavesItsOwnChipsAndExcept(string $kind, string $element, string $flag): void
    {
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        $others = ['job_covers_plans' => self::guid(91), 'job_covers_clients' => self::guid(92), 'job_covers_subscriptions' => self::guid(93)];
        unset($others[$element]);
        $except = $kind === 'subscriptions' ? '' : self::guid(3) . ',' . self::guid(4) . ',' . self::guid(3);
        $post = ['job_covers' => $kind, $element => self::guid(2) . ',' . self::guid(1) . ',' . self::guid(2), 'job_except' => $except] + $others;
        $calls = [];
        $asked = [];
        $outcome = BackupJobsView::saveNew(self::post($fields, $post), ['d1'], 'admin', self::jobsPhp($calls), self::coverageAtSave($asked, self::countAnswer([$kind => 2])));
        self::assertTrue($outcome['stored'], $kind);
        $sent = self::sentPayload($calls[0]);
        self::assertSame(['kind' => $kind, 'items' => [self::guid(2), self::guid(1)]], $sent['covers']);
        self::assertSame($kind === 'subscriptions' ? [] : [self::guid(3), self::guid(4)], $sent['except']);
        $record = BackupJobRules::create('j1', BackupJobRules::values($sent, ['d1']), 'admin', self::NOW);
        self::assertSame($sent['covers'], $record['covers']);
        self::assertSame($sent['except'], $record['except']);
        self::assertSame([$sent['covers'], $sent['except']], [BackupJobRules::configEntry($record)['covers'], BackupJobRules::configEntry($record)['except']]);
        $want = ['count', $kind, $flag, self::guid(2), $flag, self::guid(1)];
        if ($kind !== 'subscriptions') {
            array_push($want, '--except', self::guid(3), '--except', self::guid(4));
        }
        self::assertSame([$want], $asked, 'one count, with this choice\'s chips and Except only');
    }

    /** The whole server and the switched-on subscriptions list no item; Except is saved with both. */
    public function testTheWholeServerAndSwitchedOnSaveExceptAndNoItems(): void
    {
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        foreach (['server', 'switched_on'] as $kind) {
            $calls = [];
            $asked = [];
            $post = ['job_covers' => $kind, 'job_covers_plans' => self::guid(91), 'job_covers_subscriptions' => self::guid(93), 'job_except' => self::guid(5)];
            self::assertTrue(BackupJobsView::saveNew(self::post($fields, $post), ['d1'], 'admin', self::jobsPhp($calls), self::coverageAtSave($asked))['stored'], $kind);
            $sent = self::sentPayload($calls[0]);
            self::assertSame(['kind' => $kind, 'items' => []], $sent['covers'], $kind);
            self::assertSame([self::guid(5)], $sent['except'], $kind);
            self::assertSame([['count', $kind, '--except', self::guid(5)]], $asked, $kind);
        }

        // No job_covers at all (a post no page makes, or the lab's helpers): the whole server, as built.
        foreach ([null, ''] as $none) {
            $calls = [];
            $asked = [];
            self::assertTrue(BackupJobsView::saveNew(self::post($fields, ['job_covers' => $none]), ['d1'], 'admin', self::jobsPhp($calls), self::coverageAtSave($asked))['stored']);
            self::assertSame([['kind' => 'server', 'items' => []], []], [self::sentPayload($calls[0])['covers'], self::sentPayload($calls[0])['except']]);
            self::assertSame([], $asked, 'the whole server without Except asks nothing');
        }
    }

    /**
     * SAFETY (SCREENS-4 3f): a Subscriptions value no screen offers, Except
     * with "Only these subscriptions", or a hidden value that is not GUIDs
     * joined by "," refuses the whole save under Name, never filtered.
     */
    public function testASubscriptionsPostNoScreenSendsRefusesTheWholeSave(): void
    {
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        $bad = 'The value of job_covers_plans must be GUIDs in lower case joined by ",".';
        foreach ([
            [['job_covers' => 'plan_item'], 'Subscriptions must be one of the choices on the form.'],
            [['job_covers' => 'Server'], 'Subscriptions must be one of the choices on the form.'],
            [['job_covers' => 'everything'], 'Subscriptions must be one of the choices on the form.'],
            [['job_covers' => ['server']], 'Subscriptions must be one of the choices on the form.'],
            [['job_covers' => 'subscriptions', 'job_covers_subscriptions' => self::guid(1), 'job_except' => self::guid(2)], 'Except is not used with Only these subscriptions.'],
            [['job_covers' => 'plans', 'job_covers_plans' => strtoupper(self::guid(1))], $bad],
            [['job_covers' => 'plans', 'job_covers_plans' => self::guid(1) . ',,' . self::guid(2)], $bad],
            [['job_covers' => 'plans', 'job_covers_plans' => self::guid(1) . ','], $bad],
            [['job_covers' => 'plans', 'job_covers_plans' => ' ' . self::guid(1)], $bad],
            [['job_covers' => 'plans', 'job_covers_plans' => self::guid(1) . ';' . self::guid(2)], $bad],
            [['job_covers' => 'plans', 'job_covers_plans' => [self::guid(1)]], $bad],
            [['job_covers' => 'server', 'job_except' => 'example.test'], 'The value of job_except must be GUIDs in lower case joined by ",".'],
        ] as [$changes, $message]) {
            $calls = [];
            $asked = [];
            $outcome = BackupJobsView::saveNew(self::post($fields, $changes), ['d1'], 'admin', self::jobsPhp($calls), self::coverageAtSave($asked));
            self::assertFalse($outcome['stored'], json_encode($changes));
            self::assertSame(['job_name' => $message], $outcome['errors'], json_encode($changes));
            self::assertSame([[], []], [$calls, $asked], json_encode($changes) . ': nothing is asked or sent');
        }
        self::assertSame('Subscriptions must be one of the choices on the form.', BackupJobsView::COVERS_BAD);
    }

    /** SCREENS-4 3f: a choice that needs chips and has none is refused under the radios, and nothing is asked. */
    public function testAChoiceWithoutChipsIsRefusedUnderTheRadios(): void
    {
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        foreach ([
            'plans' => 'Choose at least one service plan.',
            'clients' => 'Choose at least one customer or reseller.',
            'subscriptions' => 'Choose at least one subscription.',
        ] as $kind => $message) {
            $calls = [];
            $asked = [];
            // The chips of another choice do not count.
            $outcome = BackupJobsView::saveNew(self::post($fields, ['job_covers' => $kind, 'job_covers_' . ($kind === 'plans' ? 'clients' : 'plans') => self::guid(1)]), ['d1'], 'admin', self::jobsPhp($calls), self::coverageAtSave($asked));
            self::assertFalse($outcome['stored'], $kind);
            self::assertSame(['job_covers' => $message], $outcome['errors'], $kind);
            self::assertSame([[], []], [$calls, $asked], $kind);
            self::assertSame($message, BackupJobRules::COVERS_NONE[$kind]);
        }
        // Shown with the other fields' refusals, each under its own field.
        $calls = [];
        $outcome = BackupJobsView::saveNew(self::post($fields, ['job_covers' => 'plans', 'job_name' => '']), ['d1'], 'admin', self::jobsPhp($calls));
        self::assertSame(['job_name' => 'Give the job a name.', 'job_covers' => 'Choose at least one service plan.'], $outcome['errors']);
    }

    /**
     * SCREENS-4 3f: the check at Save asks coverage.php once and refuses
     * under the radios: Except that leaves nothing of a count above 0, and
     * every chip Plesk no longer has; when the count cannot be had the
     * save goes on.
     */
    public function testTheCheckAtSaveRefusesUnderTheRadios(): void
    {
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        $plans = ['job_covers' => 'plans', 'job_covers_plans' => self::guid(1), 'job_except' => self::guid(3)];
        $leavesNone = 'Except leaves no subscription in this job. Take at least one subscription out of Except.';
        foreach ([
            'Except leaves none' => [$plans, self::countAnswer(['plans' => 0], 2), $leavesNone],
            'Except leaves none of the whole server' => [['job_covers' => 'server', 'job_except' => self::guid(3)], self::countAnswer(['server' => 0], 1), $leavesNone],
            'a plan gone' => [$plans, self::countAnswer(['plans' => 0], 0, ['plans' => [self::guid(1)]]), 'A service plan you chose is no longer in Plesk. Remove it, then save again.'],
            'a customer gone' => [['job_covers' => 'clients', 'job_covers_clients' => self::guid(1)], self::countAnswer(['clients' => 1], 0, ['clients' => [self::guid(1)]]), 'A customer or reseller you chose is no longer in Plesk. Remove it, then save again.'],
            'a subscription gone' => [['job_covers' => 'subscriptions', 'job_covers_subscriptions' => self::guid(1)], self::countAnswer(['subscriptions' => 0], 0, ['subscriptions' => [self::guid(1)]]), 'A subscription you chose is no longer in Plesk. Remove it, then save again.'],
            'an Except gone' => [$plans, self::countAnswer(['plans' => 1], 0, ['except' => [self::guid(3)]]), 'A subscription in Except is no longer in Plesk. Remove it, then save again.'],
            'a plan and an Except gone' => [$plans, self::countAnswer(['plans' => 0], 0, ['plans' => [self::guid(1)], 'except' => [self::guid(3)]]),
                'A service plan you chose is no longer in Plesk. Remove it, then save again. A subscription in Except is no longer in Plesk. Remove it, then save again.'],
        ] as $case => [$post, $answer, $message]) {
            $calls = [];
            $asked = [];
            $outcome = BackupJobsView::saveNew(self::post($fields, $post), ['d1'], 'admin', self::jobsPhp($calls), self::coverageAtSave($asked, $answer));
            self::assertFalse($outcome['stored'], $case);
            self::assertSame(['job_covers' => $message], $outcome['errors'], $case);
            self::assertSame([], $calls, $case . ': nothing stored');
            self::assertCount(1, $asked, $case . ': one call');
        }

        // A count of 0 without Except, or Except that leaves some, is saved.
        foreach ([self::countAnswer(['plans' => 0], 0), self::countAnswer(['plans' => 1], 1)] as $answer) {
            $calls = [];
            $asked = [];
            self::assertTrue(BackupJobsView::saveNew(self::post($fields, $plans), ['d1'], 'admin', self::jobsPhp($calls), self::coverageAtSave($asked, $answer))['stored']);
            self::assertCount(1, $calls);
        }

        // When the count cannot be worked out, the save goes on (3f; open point 11).
        foreach (['fails' => [1, false], 'times out' => [0, true]] as $case => [$code, $timedOut]) {
            $calls = [];
            $asked = [];
            $outcome = BackupJobsView::saveNew(self::post($fields, $plans), ['d1'], 'admin', self::jobsPhp($calls), self::coverageAtSave($asked, null, $code, $timedOut));
            self::assertTrue($outcome['stored'], $case);
            self::assertSame(['info', 'Job Site archive saved.'], [$outcome['level'], $outcome['message']], $case);
            self::assertCount(1, $asked, $case);
        }
        // An answer that is not a count is no count either.
        $calls = [];
        $asked = [];
        self::assertTrue(BackupJobsView::saveNew(self::post($fields, $plans), ['d1'], 'admin', self::jobsPhp($calls), self::coverageAtSave($asked, ['counts' => 'many']))['stored']);

        // A refused field asks nothing: the check runs only on a form that can be saved.
        $asked = [];
        $calls = [];
        BackupJobsView::saveNew(self::post($fields, ['job_name' => ''] + $plans), ['d1'], 'admin', self::jobsPhp($calls), self::coverageAtSave($asked, self::countAnswer(['plans' => 0], 2)));
        self::assertSame([[], []], [$asked, $calls]);
    }

    /**
     * SCREENS-4 section 9: plain Save of a switched-on job while no
     * subscription has Relical switched on says J15 (warning) in place of
     * J1; with the count unknown, J1; Save and run now keeps J2 and J3.
     */
    public function testJ15AfterSavingASwitchedOnJobThatNoSubscriptionHasYet(): void
    {
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        $stored = ['ok' => true, 'message' => '', 'record' => ['id' => 'j7', 'name' => 'Switched on backup']];
        $post = ['job_name' => 'Switched on backup', 'job_covers' => 'switched_on'];
        $j15 = 'Job Switched on backup saved. No subscription has Relical switched on yet, so it backs up nothing until one has.';
        self::assertSame($j15, BackupJobsView::noneSwitchedOn('Switched on backup'));

        $calls = [];
        $asked = [];
        $outcome = BackupJobsView::saveNew(self::post($fields, $post), ['d1'], 'admin', self::jobsPhp($calls, $stored), self::coverageAtSave($asked, self::countAnswer(['switched_on' => 0])));
        self::assertTrue($outcome['stored']);
        self::assertSame([['count', 'switched_on']], $asked);
        $none = static fn (): array => self::locks();
        self::assertSame(['started' => false, 'level' => 'warning', 'message' => $j15], BackupJobsView::afterAdd($outcome, false, $none, static fn (): ?string => null));
        self::assertSame(
            ['started' => true, 'level' => 'info', 'message' => 'Job Switched on backup saved. Switched on backup started. This page shows when it has finished.'],
            BackupJobsView::afterAdd($outcome, true, $none, static fn (): ?string => null),
            'J2'
        );
        self::assertSame(
            ['started' => false, 'level' => 'error', 'message' => 'Job Switched on backup saved. Switched on backup could not be started: job-run: no such unit.'],
            BackupJobsView::afterAdd($outcome, true, $none, static fn (): ?string => 'job-run: no such unit'),
            'J3'
        );

        // The count unknown, or above 0: J1.
        foreach ([self::coverageAtSave($asked, null, 1), self::coverageAtSave($asked, null, 0, true), self::coverageAtSave($asked, self::countAnswer(['switched_on' => 1]))] as $coverage) {
            $calls = [];
            $outcome = BackupJobsView::saveNew(self::post($fields, $post), ['d1'], 'admin', self::jobsPhp($calls, $stored), $coverage);
            self::assertSame(['started' => false, 'level' => 'info', 'message' => 'Job Switched on backup saved.'], BackupJobsView::afterAdd($outcome, false, $none, static fn (): ?string => null));
        }
        // J15 is the switched-on choice's alone: 0 subscriptions of the whole server is J1.
        $calls = [];
        $asked = [];
        $outcome = BackupJobsView::saveNew(self::post($fields, ['job_covers' => 'server', 'job_except' => self::guid(1)] + $post), ['d1'], 'admin', self::jobsPhp($calls, $stored), self::coverageAtSave($asked, self::countAnswer(['server' => 0, 'switched_on' => 0])));
        self::assertSame('info', $outcome['level']);
    }

    /**
     * A webspace Plesk could not report is in no count (contract,
     * coverage.php `skipped`), so a count of 0 beside a skipped list is
     * no 0: Except-leaves-none does not refuse and J15 is not said (the
     * save goes on, 3f and open point 11). A chip Plesk no longer has is
     * still refused, since coverage.php names it only when it may.
     */
    public function testACountWithSkippedWebspacesIsNoZero(): void
    {
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        $skipped = [['name' => 'example.test', 'reason' => 'Plesk did not report its hosting']];
        $plans = ['job_covers' => 'plans', 'job_covers_plans' => self::guid(1), 'job_except' => self::guid(3)];

        $answer = self::countAnswer(['plans' => 0], 1);
        $answer['skipped'] = $skipped;
        $calls = [];
        $asked = [];
        $outcome = BackupJobsView::saveNew(self::post($fields, $plans), ['d1'], 'admin', self::jobsPhp($calls), self::coverageAtSave($asked, $answer));
        self::assertTrue($outcome['stored'], 'Except-leaves-none is not said of a partial count');
        self::assertSame([], $outcome['errors']);
        self::assertCount(1, $calls);

        $stored = ['ok' => true, 'message' => '', 'record' => ['id' => 'j7', 'name' => 'Switched on backup']];
        $answer = self::countAnswer(['switched_on' => 0]);
        $answer['skipped'] = $skipped;
        $calls = [];
        $asked = [];
        $outcome = BackupJobsView::saveNew(self::post($fields, ['job_name' => 'Switched on backup', 'job_covers' => 'switched_on']), ['d1'], 'admin', self::jobsPhp($calls, $stored), self::coverageAtSave($asked, $answer));
        self::assertTrue($outcome['stored']);
        self::assertSame(
            ['started' => false, 'level' => 'info', 'message' => 'Job Switched on backup saved.'],
            BackupJobsView::afterAdd($outcome, false, static fn (): array => self::locks(), static fn (): ?string => null),
            'J1, not J15, of a partial count'
        );

        $answer = self::countAnswer(['plans' => 0], 0, ['plans' => [self::guid(1)]]);
        $answer['skipped'] = $skipped;
        $calls = [];
        $asked = [];
        $outcome = BackupJobsView::saveNew(self::post($fields, $plans), ['d1'], 'admin', self::jobsPhp($calls), self::coverageAtSave($asked, $answer));
        self::assertSame(['job_covers' => 'A service plan you chose is no longer in Plesk. Remove it, then save again.'], $outcome['errors']);
        self::assertSame([], $calls);
    }

    /** The controller hands saveNew the check at Save: coverage.php as root within the page limit. */
    public function testAddAJobsSaveAsksCoveragePhpThroughTheRootScripts(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/controllers/JobsController.php');
        self::assertStringContainsString(
            "BackupJobsView::saveNew([\$form, 'getValue'], array_keys(\$destinations), \$this->actor(), \$this->jobsPhp(), self::coverageAtSave())",
            $source
        );
        self::assertStringContainsString("return static fn (array \$args): array => RootScripts::run('coverage.php', \$args, Overview::TIMEOUT);", $source);
    }

    /**
     * Duplicate opens on the job's own choice, its chips in the hidden
     * element of that choice and Except in job_except, each the GUIDs
     * joined by ","; the page's script draws the chips from them.
     */
    public function testDuplicateOpensOnTheJobsChoiceWithItsChipsAndExcept(): void
    {
        $fixture = static fn (string $kind, string $id): array => BackupJobRules::decode((string) file_get_contents(__DIR__ . '/fixtures/job-record-' . $kind . '.json'), $id);
        $plans = self::values(BackupJobsView::addFields(self::DESTINATIONS, $fixture('plans', 'j3')));
        self::assertSame(['plans', '7d1e0000-0000-4000-8000-000000000001,7d1e0000-0000-4000-8000-000000000002', '', '', ''],
            [$plans('job_covers'), $plans('job_covers_plans'), $plans('job_covers_clients'), $plans('job_covers_subscriptions'), $plans('job_except')]);
        $except = self::values(BackupJobsView::addFields(self::DESTINATIONS, $fixture('except', 'j6')));
        self::assertSame(['switched_on', '', self::guid(3) . ',' . self::guid(4)], [$except('job_covers'), $except('job_covers_plans'), $except('job_except')]);
        $only = self::values(BackupJobsView::addFields(self::DESTINATIONS, $fixture('subscriptions', 'j5')));
        self::assertSame(['subscriptions', self::guid(1) . ',' . self::guid(2), ''], [$only('job_covers'), $only('job_covers_subscriptions'), $only('job_except')]);
        $html = self::add(self::DESTINATIONS, [], 334, $fixture('clients', 'j4'));
        self::assertStringContainsString('<input type="radio" name="job_covers" value="clients" checked>', $html);
        self::assertStringContainsString('<input type="hidden" name="job_covers_clients" value="c9280000-0000-4000-8000-000000000001" id="job_covers_clients">', $html);

        // Saved again unchanged, the copy holds the same choice and Except.
        $calls = [];
        $asked = [];
        $fields = BackupJobsView::addFields(self::DESTINATIONS, $fixture('except', 'j6'));
        self::assertTrue(BackupJobsView::saveNew(self::post($fields, []), ['d1'], 'admin', self::jobsPhp($calls), self::coverageAtSave($asked))['stored']);
        self::assertSame([['kind' => 'switched_on', 'items' => []], [self::guid(3), self::guid(4)]], [self::sentPayload($calls[0])['covers'], self::sentPayload($calls[0])['except']]);
    }

    /**
     * More than 800 picks (the chips of the choice and of Except together)
     * are refused under the Subscriptions radios in plain words, nothing
     * asked or sent, whether or not the payload would still cross
     * mod_wrapper (SCREENS-4 3f); 800 are saved. The payload's own limit
     * stays the last guard, with its own words under Name, for picks whose
     * GUIDs are long enough to pass it within 800.
     */
    public function testMoreChipsThanThePayloadCarriesRefuseTheWholeSave(): void
    {
        $fields = BackupJobsView::addFields(self::DESTINATIONS);
        $chips = static fn (int $from, int $to): string => implode(',', array_map(static fn (int $i): string => self::guid($i), range($from, $to)));
        $tooMany = ['job_covers' => 'A job can hold at most 800 picks: the service plans, customers or subscriptions chosen, together with Except. Choose fewer, or use a wider choice with a shorter Except.'];
        $calls = [];
        $asked = [];
        foreach ([
            ['job_covers' => 'subscriptions', 'job_covers_subscriptions' => $chips(1, 1000)],
            ['job_covers' => 'subscriptions', 'job_covers_subscriptions' => $chips(1, 801)],
            ['job_covers' => 'plans', 'job_covers_plans' => $chips(1, 801)],
            ['job_covers' => 'server', 'job_except' => $chips(1, 801)],
            ['job_covers' => 'clients', 'job_covers_clients' => $chips(1, 401), 'job_except' => $chips(402, 801)],
        ] as $post) {
            $outcome = BackupJobsView::saveNew(self::post($fields, $post), ['d1'], 'admin', self::jobsPhp($calls), self::coverageAtSave($asked));
            self::assertSame($tooMany, $outcome['errors'], (string) $post['job_covers']);
        }
        // A refused name is shown beside it, as any two refusals are.
        $outcome = BackupJobsView::saveNew(self::post($fields, ['job_name' => '', 'job_covers' => 'subscriptions', 'job_covers_subscriptions' => $chips(1, 1000)]), ['d1'], 'admin', self::jobsPhp($calls), self::coverageAtSave($asked));
        self::assertSame(['job_name' => 'Give the job a name.'] + $tooMany, $outcome['errors']);
        // 800 GUIDs of 64 characters pass the limit and not mod_wrapper.
        $long = implode(',', array_map(static fn (int $i): string => sprintf('%064d', $i), range(1, 800)));
        $outcome = BackupJobsView::saveNew(self::post($fields, ['job_covers' => 'subscriptions', 'job_covers_subscriptions' => $long]), ['d1'], 'admin', self::jobsPhp($calls), self::coverageAtSave($asked));
        self::assertSame(['job_name' => 'The job must be a JSON object of at most 32768 bytes of printable ASCII.'], $outcome['errors']);
        self::assertSame([[], []], [$calls, $asked]);
        $chips = static fn (int $n): string => implode(',', array_map(static fn (int $i): string => self::guid($i), range(1, $n)));
        $outcome = BackupJobsView::saveNew(self::post($fields, ['job_covers' => 'subscriptions', 'job_covers_subscriptions' => $chips(800)]), ['d1'], 'admin', self::jobsPhp($calls), self::coverageAtSave($asked, self::countAnswer(['subscriptions' => 800])));
        self::assertTrue($outcome['stored']);
        self::assertCount(800, self::sentPayload($calls[0])['covers']['items']);
    }

    /**
     * Rule 29: a saved job's Subscriptions and Except stay outside what it
     * may change; set's payload cannot carry them.
     */
    public function testSubscriptionsAndExceptStayOutsideWhatASavedJobMayChange(): void
    {
        $record = BackupJobRules::decode((string) file_get_contents(__DIR__ . '/fixtures/job-record-plans.json'), 'j3');
        self::assertSame(['name', 'runs', 'leave_out_logs', 'enabled'], BackupJobRules::changeable($record));
        self::assertSame(['rev', 'name', 'runs', 'leave_out_logs'], BackupJobRules::SET_FIELDS);
        foreach (['covers' => ['kind' => 'server', 'items' => []], 'except' => []] as $key => $value) {
            $payload = json_encode(['rev' => 1, 'name' => 'Plans', 'runs' => null, 'leave_out_logs' => true, $key => $value]);
            try {
                BackupJobRules::setPayload((string) $payload);
                self::fail($key . ' is taken by set');
            } catch (\InvalidArgumentException $e) {
                self::assertSame('the job has the unknown key "' . $key . '"', $e->getMessage());
            }
        }
    }

    // S4-E5b

    private const P1 = '7d1e0000-0000-4000-8000-000000000001';
    private const P2 = '7d1e0000-0000-4000-8000-000000000002';
    private const C1 = 'c9280000-0000-4000-8000-000000000001';
    private const C2 = 'c9280000-0000-4000-8000-000000000002';
    private const C3 = 'c9280000-0000-4000-8000-000000000003';
    private const S1 = '6f1c2d3e-0000-4000-8000-000000000001';
    private const S2 = '6f1c2d3e-0000-4000-8000-000000000002';
    private const S3 = '6f1c2d3e-0000-4000-8000-000000000003';
    private const GONE_GUID = '6f1c2d3e-0000-4000-8000-0000000000ff';

    /**
     * A saved job of one Subscriptions choice, read back as jobs.php gives it.
     *
     * @param list<string> $items
     * @param list<string> $except
     */
    private static function choice(string $kind, array $items = [], array $except = []): array
    {
        $record = self::job();
        $record['covers'] = ['kind' => $kind, 'items' => $items];
        $record['except'] = $except;

        return self::record($record);
    }

    /** The words CoverageWords gives for the GUIDs above; GONE_GUID and the second plan have none. */
    private static function itemWords(): array
    {
        return [
            'plans' => [self::P1 => 'Default Domain'],
            'clients' => [
                self::C1 => ['type' => 'customer', 'login' => 'cust1', 'reseller' => null],
                self::C2 => ['type' => 'reseller', 'login' => 'Webco', 'reseller' => null],
                self::C3 => ['type' => 'customer', 'login' => 'cust2', 'reseller' => 'Webco'],
            ],
            'subscriptions' => [self::S1 => 'example.test', self::S2 => 'shop.example.test', self::S3 => 'a.example.test'],
        ];
    }

    /** @return iterable<string, array{0: string, 1: list<string>, 2: list<string>, 3: ?int, 4: string, 5: string, 6: string, 7: string}> */
    public static function subscriptionsCells(): iterable
    {
        yield 'the whole server' => ['server', [], [], 1, '', 'The whole', 'server (1)', ''];
        yield 'the whole server without a count' => ['server', [], [], null, '', 'The whole', 'server', ''];
        yield 'switched on' => ['switched_on', [], [], 1, '', 'Relical switched', 'on (1)', ''];
        yield 'switched on, none' => ['switched_on', [], [], 0, '', 'Relical switched', 'on (0)', ''];
        yield 'switched on without a count' => ['switched_on', [], [], null, '', 'Relical switched', 'on', ''];
        yield 'one service plan' => ['plans', [self::P1], [], 1, 'Service plan', '', 'Default Domain (1)', ''];
        yield 'two service plans' => ['plans', [self::P1, self::P2], [], 4, '', '', '2 service plans (4)', ''];
        yield 'a service plan no longer in Plesk' => ['plans', [self::P2], [], 0, '1 service plan', 'no longer in', 'Plesk (0)', ''];
        yield 'a customer' => ['clients', [self::C1], [], 2, 'Customer', '', 'cust1 (2)', ''];
        yield 'a reseller' => ['clients', [self::C2], [], 3, 'Reseller', '', 'Webco (3)', ''];
        yield 'a reseller\'s customer' => ['clients', [self::C3], [], 1, 'Customer', '', 'cust2 of reseller Webco (1)', ''];
        yield 'three customers or resellers' => ['clients', [self::C1, self::C2, self::C3], [], 3, '', '', '3 customers or resellers (3)', ''];
        yield 'three customers or resellers without a count' => ['clients', [self::C1, self::C2, self::C3], [], null, '', '', '3 customers or resellers', ''];
        yield 'one subscription, never a count' => ['subscriptions', [self::S1], [], 1, '', '', 'example.test', ''];
        yield 'two subscriptions, never a count' => ['subscriptions', [self::S1, self::S2], [], 2, '', '', '2 subscriptions', ''];
        yield 'Except one' => ['server', [], [self::S2], 2, '', 'The whole', 'server (2)', 'Except shop.example.test'];
        yield 'Except one no longer in Plesk' => ['switched_on', [], [self::GONE_GUID], 1, '', 'Relical switched', 'on (1)', 'Except 1 subscription no longer in Plesk'];
        yield 'two service plans without a count' => ['plans', [self::P1, self::P2], [], null, '', '', '2 service plans', ''];
        yield 'a customer or reseller no longer in Plesk' => ['clients', ['c9280000-0000-4000-8000-0000000000f1'], [], 2, '1 customer or reseller', 'no longer in', 'Plesk (2)', ''];
        yield 'a subscription no longer in Plesk' => ['subscriptions', [self::GONE_GUID], [], 1, '1 subscription', 'no longer in', 'Plesk', ''];
        yield 'Except several' => ['plans', [self::P1], [self::S1, self::S2], 0, 'Service plan', '', 'Default Domain (0)', 'Except 2 subscriptions'];
    }

    /**
     * SCREENS-4 6a and 0a-ter: the Jobs list's Subscriptions cell names
     * the choice with the number in the job now; the count in brackets
     * stays with the word before it (V6), "(0)" in plain text; a grey
     * second line for Except; without a list the words without " ({n})".
     *
     * @dataProvider subscriptionsCells
     * @param list<string> $items
     * @param list<string> $except
     */
    public function testTheSubscriptionsCellOfEachChoice(string $kind, array $items, array $except, ?int $count, string $head, string $lead, string $tail, string $line): void
    {
        $record = self::choice($kind, $items, $except);
        $members = self::listed(['j1' => $count]);
        $rows = BackupJobsView::rows([$record], self::DESTINATIONS, self::fixtureResults(), self::locks(), [self::class, 'jobUrl'], self::zone(), $members, self::now(), self::itemWords());

        self::assertSame(['head' => $head, 'lead' => $lead, 'tail' => $tail, 'except' => $line], $rows[0]['covers']);
        // A number never stands apart from its unit (V6): it is in a part that never breaks.
        self::assertDoesNotMatchRegularExpression('/^[0-9]/', $lead);
        $html = self::index($rows);
        $cell = ($head === '' ? '' : '<span class="relical-nowrap">' . self::escaped($head) . '</span> ')
            . ($lead === '' ? '' : self::escaped($lead) . ' ') . '<span class="relical-nowrap">' . self::escaped($tail) . '</span>'
            . ($line === '' ? '' : '<br><span class="relical-muted">' . self::escaped($line) . '</span>');
        self::assertStringContainsString('<td>' . $cell . '</td>', $html);
        self::assertStringNotContainsString('relical-pill', $cell, '"(0)" is plain text');
    }

    /**
     * An item no request answered about (a request that failed, or a
     * reseller not asked) is not said to be gone: the pages say it could
     * not be read from Plesk now, counted after the gone ones; with one
     * Except subscription unread, Except's "left out" line is not said.
     */
    public function testAnItemPleskWasNotAskedAboutIsNotSaidToBeGone(): void
    {
        $words = self::itemWords();
        $words['unread'] = ['plans' => [self::P2], 'clients' => ['c9280000-0000-4000-8000-0000000000f1'], 'subscriptions' => [self::GONE_GUID]];

        self::assertSame(['head' => '1 service plan', 'lead' => 'that could not be read from Plesk', 'tail' => 'now (3)', 'except' => ''], BackupJobsView::coversCell(self::choice('plans', [self::P2]), ['count' => 3], $words));
        self::assertSame(['head' => '1 customer or reseller', 'lead' => 'that could not be read from Plesk', 'tail' => 'now (3)', 'except' => ''], BackupJobsView::coversCell(self::choice('clients', ['c9280000-0000-4000-8000-0000000000f1']), ['count' => 3], $words));
        self::assertSame('1 subscription that could not be read from Plesk now', implode(' ', array_filter(array_slice(BackupJobsView::coversCell(self::choice('subscriptions', [self::GONE_GUID]), null, $words), 0, 3))));
        self::assertSame('Except 1 subscription that could not be read from Plesk now', BackupJobsView::coversCell(self::choice('server', [], [self::GONE_GUID]), ['count' => 1], $words)['except']);

        self::assertSame('Subscriptions on these service plans: Default Domain, 1 service plan no longer in Plesk', BackupJobsView::savedCovers(self::choice('plans', [self::P1, 'deadbeef-0000-4000-8000-000000000001']), $words));
        self::assertSame('Subscriptions on these service plans: Default Domain, 1 service plan no longer in Plesk, 1 service plan that could not be read from Plesk now', BackupJobsView::savedCovers(self::choice('plans', [self::P2, self::P1, 'deadbeef-0000-4000-8000-000000000001']), $words));
        $words['unread']['plans'][] = 'deadbeef-0000-4000-8000-000000000001';
        self::assertSame('Subscriptions on these service plans: Default Domain, 2 service plans that could not be read from Plesk now', BackupJobsView::savedCovers(self::choice('plans', [self::P2, self::P1, 'deadbeef-0000-4000-8000-000000000001']), $words));

        $rows = array_column(BackupJobsView::savedRows(self::choice('server', [], [self::S2, self::GONE_GUID]), self::DESTINATIONS, self::inJob([]), $words), null, 'id');
        self::assertSame(['shop.example.test, 1 subscription that could not be read from Plesk now', []], [$rows['relical-job-saved-except']['value'], $rows['relical-job-saved-except']['lines']]);

        // Words read before "unread" was kept (no key) still count an unanswered item as gone.
        self::assertSame('Subscriptions on these service plans: 1 service plan no longer in Plesk', BackupJobsView::savedCovers(self::choice('plans', [self::P2]), self::itemWords()));
    }

    /** The cell's words, letter for letter, for the list's examples (SCREENS-4 6a) and every kind. */
    public function testTheSubscriptionsCellReadsAsTheSheetSays(): void
    {
        $words = static function (array $cell): string {
            return implode(' ', array_filter([$cell['head'], $cell['lead'], $cell['tail']], static fn (string $part): bool => $part !== ''));
        };
        $cell = static fn (string $kind, array $items, ?int $count): array => BackupJobsView::coversCell(self::choice($kind, $items), $count === null ? null : ['count' => $count], self::itemWords());
        self::assertSame('The whole server (1)', $words($cell('server', [], 1)));
        self::assertSame('Relical switched on (1)', $words($cell('switched_on', [], 1)));
        self::assertSame('Relical switched on (0)', $words($cell('switched_on', [], 0)));
        self::assertSame('Service plan Default Domain (1)', $words($cell('plans', [self::P1], 1)));
        self::assertSame('Customer cust1 (1)', $words($cell('clients', [self::C1], 1)));
        self::assertSame('Reseller Webco (1)', $words($cell('clients', [self::C2], 1)));
        self::assertSame('Customer cust2 of reseller Webco (1)', $words($cell('clients', [self::C3], 1)));
        self::assertSame('example.test', $words($cell('subscriptions', [self::S1], 1)));
        self::assertSame('2 subscriptions', $words($cell('subscriptions', [self::S1, self::S2], 2)));
    }

    /** @return iterable<string, array{0: string, 1: list<string>, 2: string}> */
    public static function savedChoices(): iterable
    {
        yield 'the whole server' => ['server', [], 'The whole server'];
        yield 'switched on' => ['switched_on', [], 'Subscriptions that have Relical switched on'];
        yield 'service plans, one gone, named last' => ['plans', [self::P2, self::P1], 'Subscriptions on these service plans: Default Domain, 1 service plan no longer in Plesk'];
        yield 'customers or resellers, by name' => ['clients', [self::C3, self::C2, self::C1], 'Subscriptions of these customers or resellers: cust1, cust2 (customer of reseller Webco), Webco (reseller)'];
        yield 'two customers gone' => ['clients', ['c9280000-0000-4000-8000-0000000000f1', 'c9280000-0000-4000-8000-0000000000f2'], 'Subscriptions of these customers or resellers: 2 customers or resellers no longer in Plesk'];
        yield 'only these subscriptions' => ['subscriptions', [self::S2, self::GONE_GUID, self::S1], 'Only these subscriptions: example.test, shop.example.test, 1 subscription no longer in Plesk'];
    }

    /**
     * SCREENS-4 5a: Subscriptions in words with the items' words by name,
     * those Plesk no longer has counted last; Except "None" or names, not
     * shown for "Only these subscriptions"; the count line.
     *
     * @dataProvider savedChoices
     * @param list<string> $items
     */
    public function testASavedJobsSubscriptionsAndExceptInWords(string $kind, array $items, string $value): void
    {
        $record = self::choice($kind, $items, $kind === 'subscriptions' ? [] : [self::S2, self::S3]);
        $rows = array_column(BackupJobsView::savedRows($record, self::DESTINATIONS, self::inJob([['example.test'], ['b.example.test']]), self::itemWords()), null, 'id');

        self::assertSame($value, $rows['relical-job-saved-subscriptions']['value']);
        self::assertSame(['2 subscriptions'], $rows['relical-job-saved-subscriptions']['lines']);
        self::assertFalse($rows['relical-job-saved-subscriptions']['warn']);
        if ($kind === 'subscriptions') {
            self::assertArrayNotHasKey('relical-job-saved-except', $rows);
        } else {
            self::assertSame(['label' => 'Except', 'value' => 'a.example.test, shop.example.test'], ['label' => $rows['relical-job-saved-except']['label'], 'value' => $rows['relical-job-saved-except']['value']]);
            // Left out: said where the page knows it, under the whole server.
            self::assertSame($kind === 'server' ? ['2 left out'] : [], $rows['relical-job-saved-except']['lines']);
        }
        $html = self::edit($record, self::fixtureResults(), self::locks(), self::inJob([['example.test'], ['b.example.test']]), self::itemWords());
        self::assertStringContainsString('id="relical-job-saved-subscriptions">' . "\n" . '        <div class="relical-row"><span class="relical-label">Subscriptions</span><div><span>' . self::escaped($value) . '</span><span class="relical-hint hint">2 subscriptions</span></div></div>', $html);
        self::assertSame($kind !== 'subscriptions', str_contains($html, 'id="relical-job-saved-except"'));
        self::assertSame([], PageMarkup::duplicateIds($html));
    }

    public function testExceptReadsNoneOneLeftOutAndTheCountLineSaysOneOrNone(): void
    {
        $rows = static fn (array $record, ?array $members): array => array_column(BackupJobsView::savedRows($record, self::DESTINATIONS, $members, self::itemWords()), null, 'id');

        $none = $rows(self::choice('server'), self::inJob());
        self::assertSame(['None', []], [$none['relical-job-saved-except']['value'], $none['relical-job-saved-except']['lines']]);
        self::assertSame(['1 subscription'], $none['relical-job-saved-subscriptions']['lines']);
        $one = $rows(self::choice('server', [], [self::S2, self::GONE_GUID]), self::inJob([]));
        self::assertSame(['shop.example.test, 1 subscription no longer in Plesk', ['1 left out']], [$one['relical-job-saved-except']['value'], $one['relical-job-saved-except']['lines']]);
        self::assertSame(['0 subscriptions'], $one['relical-job-saved-subscriptions']['lines']);
        self::assertFalse($one['relical-job-saved-subscriptions']['warn'], 'amber only for switched on');

        // A list that is not known: 3b's sentence with the reason.
        $unknown = $rows(self::choice('plans', [self::P1]), null);
        self::assertSame([BackupJobsView::countFailed('plans', BackupJobsView::MEMBERS_NOT_YET)], $unknown['relical-job-saved-subscriptions']['lines']);
        $why = array_column(BackupJobsView::savedRows(self::choice('switched_on'), self::DESTINATIONS, null, [], '/var/lib/relical/job-members.json cannot be read (it is not valid JSON)'), null, 'id');
        self::assertSame(['The number of subscriptions could not be worked out now: /var/lib/relical/job-members.json cannot be read (it is not valid JSON). The job still takes every subscription that has Relical switched on.'], $why['relical-job-saved-subscriptions']['lines']);
    }

    /** SCREENS-4 5a and 0b: "0 subscriptions" in amber with "How to switch Relical on" for a switched-on job. */
    public function testASwitchedOnJobWithNoneShowsTheAmberCountAndHowToSwitchItOn(): void
    {
        $record = self::choice('switched_on');
        $html = self::edit($record, self::fixtureResults(), self::locks(), self::inJob([]));

        self::assertStringContainsString('<span>Subscriptions that have Relical switched on</span><div class="relical-hint hint" id="relical-job-saved-count"><span class="relical-pill relical-pill-warn">0 subscriptions</span>', $html);
        self::assertStringContainsString('<button type="button" class="relical-link" id="relical-switch-how" aria-expanded="false" aria-controls="relical-switch-help">', $html);
        foreach (BackupJobsView::SWITCH_HELP as $paragraph) {
            self::assertStringContainsString('<p>' . self::escaped($paragraph) . '</p>', $html);
        }
        self::assertSame([], PageMarkup::idsLookedUpBeforeTheyStand($html));
        self::assertSame([], PageMarkup::duplicateIds($html));

        $one = self::edit($record, self::fixtureResults(), self::locks(), self::inJob());
        self::assertStringNotContainsString('<span class="relical-pill relical-pill-warn">', $one);
        self::assertStringNotContainsString('id="relical-switch-how"', $one);
        self::assertStringContainsString('<span class="relical-hint hint">1 subscription</span>', $one);
    }

    /**
     * SCREENS-4 0a-quinquies X3: a switched-on job with an Except whose
     * list holds none reads the grey "0 subscriptions" of the other
     * choices, with no "How to switch Relical on": the page makes no root
     * call, so it cannot tell "none switched on" from "none left by
     * Except", and with an Except the amber word would mislead.
     */
    public function testASwitchedOnJobWithExceptAndNoneShowsTheGreyCount(): void
    {
        $record = self::choice('switched_on', [], [self::S2]);
        $rows = array_column(BackupJobsView::savedRows($record, self::DESTINATIONS, self::inJob([]), self::itemWords()), null, 'id');
        self::assertSame(['0 subscriptions'], $rows['relical-job-saved-subscriptions']['lines']);
        self::assertFalse($rows['relical-job-saved-subscriptions']['warn']);

        $html = self::edit($record, self::fixtureResults(), self::locks(), self::inJob([]), self::itemWords());
        self::assertStringNotContainsString('<span class="relical-pill relical-pill-warn">', $html);
        self::assertStringNotContainsString('id="relical-switch-how"', $html);
        self::assertStringContainsString('<span class="relical-hint hint">0 subscriptions</span>', $html);

        // Without Except it stays amber with the link.
        $plain = array_column(BackupJobsView::savedRows(self::choice('switched_on'), self::DESTINATIONS, self::inJob([]), self::itemWords()), null, 'id');
        self::assertTrue($plain['relical-job-saved-subscriptions']['warn']);
    }

    /** SCREENS-4 5c: the line under Name names Except for every choice but "Only these subscriptions". */
    public function testTheLineUnderNameNamesExceptButForOnlyTheseSubscriptions(): void
    {
        self::assertSame('Back up, Subscriptions, Except, Keep and Destination cannot be changed yet: a change there would leave earlier backups outside this job\'s Keep, and the list that keeps them safe is not built yet. To change them, use Duplicate, change the new job, then turn this one off. This job\'s backups stay restorable.', BackupJobsView::FIXED_LINE_EXCEPT);
        self::assertSame('Back up, Subscriptions, Keep and Destination cannot be changed yet: a change there would leave earlier backups outside this job\'s Keep, and the list that keeps them safe is not built yet. To change them, use Duplicate, change the new job, then turn this one off. This job\'s backups stay restorable.', BackupJobsView::FIXED_LINE);
        foreach (['server' => [], 'switched_on' => [], 'plans' => [self::P1], 'clients' => [self::C1]] as $kind => $items) {
            self::assertSame(BackupJobsView::FIXED_LINE_EXCEPT, BackupJobsView::fixedLine(self::choice($kind, $items)), $kind);
        }
        self::assertSame(BackupJobsView::FIXED_LINE, BackupJobsView::fixedLine(self::choice('subscriptions', [self::S1])));
        $html = self::edit(self::choice('subscriptions', [self::S1]), self::fixtureResults(), self::locks());
        self::assertStringContainsString('<p class="relical-muted" id="relical-job-fixed">' . self::escaped(BackupJobsView::FIXED_LINE) . '</p>', $html);
    }

    /** A report whose j1 has the given result rows. */
    private static function jobReport(array $rows): array
    {
        $failed = count(array_filter($rows, static fn (array $r): bool => $r['ok'] === false));

        return BackupJobsView::results(0, (string) json_encode(['jobs' => [[
            'job' => 'j1', 'name' => 'Website backup', 'subscriptions' => count($rows), 'ok' => $failed === 0, 'failed' => $failed,
            'last_run' => '2026-11-12T02:00:04Z', 'last_success' => $failed === 0 ? '2026-11-12T02:00:04Z' : null, 'warning' => '', 'rows' => $rows,
        ]]]), false);
    }

    /**
     * SCREENS-4 5b: "Subscriptions in this job", by name, with Last backup
     * by this job (as Overview's, for this job alone, in the list form),
     * the Restore link to the built route, and the line of one missing at
     * a check.
     */
    public function testTheSubscriptionsInThisJob(): void
    {
        $results = self::jobReport([
            ['subscription' => 'example.test', 'unit' => 'files', 'ok' => true, 'time' => '2026-11-12T02:00:02Z', 'error' => ''],
            ['subscription' => 'example.test', 'unit' => 'db:example_wp', 'ok' => true, 'time' => '2026-11-12T02:00:04Z', 'error' => ''],
            ['subscription' => 'shop.example.test', 'unit' => 'files', 'ok' => false, 'time' => '2026-11-11T02:00:03Z', 'error' => 'restic: exit 1'],
        ]);
        $members = self::inJob([['a.example.test'], ['example.test', false, '2026-11-12T09:00:00Z'], ['shop.example.test'], ['gone.example.test']]);
        $html = self::edit(self::choice('server'), $results, self::locks(), $members);

        self::assertStringContainsString('<div id="relical-job-lists">' . "\n" . '<h3>Subscriptions in this job</h3>' . "\n" . '<div id="relical-job-members">', $html);
        self::assertStringContainsString('<tr><th>Subscription</th><th>Last backup by this job</th><th></th></tr>', $html);
        self::assertMatchesRegularExpression('#<td><span class="relical-nowrap">a.example.test</span></td>\s*<td><span class="relical-nowrap"><span class="relical-pill relical-pill-off">Not backed up</span></span></td>\s*<td>–</td>#u', $html);
        self::assertMatchesRegularExpression('#<td><span class="relical-nowrap">example.test</span><br><span class="relical-muted">Missing at the check of today 11:00. It leaves this job if it is still missing at a check an hour or more later.</span></td>\s*'
            . '<td><span class="relical-nowrap"><span class="relical-pill relical-pill-ok">OK</span> today 04:00</span></td>\s*<td><a href="/restore/index\?dom_id=3&amp;job=j1">Restore</a></td>#', $html);
        self::assertMatchesRegularExpression('#<td><span class="relical-nowrap">shop.example.test</span></td>\s*<td><span class="relical-nowrap"><span class="relical-pill relical-pill-fail">Failed</span> Wed 11 Nov 04:00</span><br><span class="relical-muted">shop.example.test files: restic: exit 1</span></td>#', $html);
        self::assertMatchesRegularExpression('#<td><span class="relical-nowrap">gone.example.test</span></td>\s*<td>.*?</td>\s*<td>–</td>#', $html);
        self::assertStringContainsString('<p class="relical-muted">4 items total</p>', $html);
        // By name, as the list gives them.
        self::assertLessThan(strpos($html, '>example.test<'), strpos($html, '>a.example.test<'));
        self::assertLessThan(strpos($html, '>shop.example.test<'), strpos($html, '>example.test<'));
        // Below the form, after More options; not posted.
        self::assertGreaterThan(strpos($html, 'id="relical-job-more-box"'), strpos($html, 'id="relical-job-members"'));
        self::assertGreaterThan(strpos($html, '</form>'), strpos($html, 'id="relical-job-members"'));
        self::assertStringNotContainsString('No longer in this job', $html, 'no leaver, no heading');
        self::assertSame([], PageMarkup::duplicateIds($html));

        self::assertSame(['word' => 'OK', 'class' => 'relical-pill-ok', 'time' => 'today 04:00', 'reason' => ''], BackupJobsView::lastBackupBy('j1', 'example.test', $results, self::zone(), new DateTimeImmutable('2026-11-12T10:20:00Z')));
        self::assertSame(['word' => '', 'class' => '', 'time' => '', 'reason' => ''], BackupJobsView::lastBackupBy('j1', 'example.test', BackupJobsView::results(1, 'not json', false), self::zone(), new DateTimeImmutable('2026-11-12T10:20:00Z')));
        self::assertSame('Not backed up', BackupJobsView::lastBackupBy('j2', 'example.test', $results, self::zone(), new DateTimeImmutable('2026-11-12T10:20:00Z'))['word'], 'another job\'s backups are not this job\'s');
    }

    public function testNoSubscriptionInTheJobSaysSoAndASwitchedOnJobSaysHowOnesJoin(): void
    {
        $server = self::edit(self::choice('server'), self::fixtureResults(), self::locks(), self::inJob([]));
        self::assertStringContainsString('<div id="relical-job-members">' . "\n" . '<p>No subscription is in this job now.</p>', $server);
        $switched = self::edit(self::choice('switched_on'), self::fixtureResults(), self::locks(), self::inJob([]));
        self::assertStringContainsString('<p>No subscription is in this job now. Subscriptions join it when Relical is switched on for them.</p>', $switched);
        self::assertStringNotContainsString('<table class="relical-table">' . "\n" . '    <thead>' . "\n" . '        <tr><th>Subscription</th>', $switched);
    }

    public function testAListThatIsNotKnownSaysWhy(): void
    {
        $html = self::edit(self::choice('plans', [self::P1]), self::fixtureResults(), self::locks(), null, [], 'the subscriptions could not be read from Plesk: busy', false);
        self::assertStringContainsString('<p class="relical-muted">The list could not be worked out now: the subscriptions could not be read from Plesk: busy.</p>', $html);
        self::assertStringContainsString('The number of subscriptions could not be worked out now: the subscriptions could not be read from Plesk: busy. The job still takes the subscriptions on these service plans.', $html);
        self::assertStringNotContainsString('No longer in this job', $html);
    }

    /** At most 100 rows, then 3b's grey line; the foot counts every one. */
    public function testTheListStopsAtAHundredRows(): void
    {
        $names = [];
        for ($i = 1; $i <= 102; $i++) {
            $names[] = [sprintf('s%03d.example.test', $i)];
        }
        $members = BackupJobsView::members(self::choice('server'), self::inJob($names), self::fixtureResults(), self::zone(), self::now(), [self::class, 'restoreUrl']);
        self::assertCount(100, $members['rows']);
        self::assertSame(['2 more are not shown.', '102 items total'], [$members['more'], $members['total']]);
        $one = BackupJobsView::members(self::choice('server'), self::inJob(array_slice($names, 0, 101)), self::fixtureResults(), self::zone(), self::now(), [self::class, 'restoreUrl']);
        self::assertSame(['1 more is not shown.', '101 items total'], [$one['more'], $one['total']]);
        $hundred = BackupJobsView::members(self::choice('server'), self::inJob(array_slice($names, 0, 100)), self::fixtureResults(), self::zone(), self::now(), [self::class, 'restoreUrl']);
        self::assertSame(['', '100 items total'], [$hundred['more'], $hundred['total']]);
        $html = self::edit(self::choice('server'), self::fixtureResults(), self::locks(), self::inJob($names));
        self::assertStringContainsString('<p class="relical-muted">2 more are not shown.</p><p class="relical-muted">102 items total</p>', $html);
        self::assertStringNotContainsString('s101.example.test', $html);

        $left = [];
        for ($i = 1; $i <= 101; $i++) {
            $left[] = [sprintf('l%03d.example.test', $i), '2026-11-10T01:00:00Z'];
        }
        $leavers = BackupJobsView::leavers(self::inJob([], $left), self::zone(), self::now(), [self::class, 'restoreUrl']);
        self::assertCount(100, $leavers['rows']);
        self::assertSame(['1 more is not shown.', '101 items total'], [$leavers['more'], $leavers['total']]);
    }

    /**
     * SCREENS-4 5b: "No longer in this job", only while one left: its line,
     * its rows from jobs-copied.json with the time this job last backed
     * each up, "No longer in Plesk." and "–" for a deleted one.
     */
    public function testTheSubscriptionsNoLongerInThisJob(): void
    {
        $members = self::inJob([['example.test']], [['old.example.test', '2026-11-09T01:00:12Z'], ['shop.example.test', '2026-11-12T01:00:09Z']]);
        $html = self::edit(self::choice('switched_on'), self::fixtureResults(), self::locks(), $members);

        self::assertStringContainsString('<h3>No longer in this job</h3>' . "\n" . '<div id="relical-job-leavers">' . "\n" . '<p class="relical-hint hint">These subscriptions were backed up by this job and are no longer in it. Their backups in this job are kept as they are: nothing thins or removes them, and they can still be restored.</p>', $html);
        self::assertMatchesRegularExpression('#<td><span class="relical-nowrap">old.example.test</span><br><span class="relical-muted">No longer in Plesk.</span></td>\s*<td class="relical-nowrap">Mon 9 Nov 03:00</td>\s*<td>–</td>#', $html);
        self::assertMatchesRegularExpression('#<td><span class="relical-nowrap">shop.example.test</span></td>\s*<td class="relical-nowrap">today 03:00</td>\s*<td><a href="/restore/index\?dom_id=5&amp;job=j1">Restore</a></td>#', $html);
        self::assertSame(2, substr_count($html, '<tr><th>Subscription</th><th>Last backup by this job</th><th></th></tr>'));
        self::assertGreaterThan(strpos($html, 'id="relical-job-members"'), strpos($html, 'id="relical-job-leavers"'));
        self::assertStringContainsString('<p class="relical-muted">2 items total</p>' . "\n" . '</div>' . "\n" . '</div>', $html);
        self::assertSame([], PageMarkup::duplicateIds($html));

        // Plesk could not list the subscriptions: no link, and none said to be gone.
        $unsure = BackupJobsView::leavers($members, self::zone(), self::now(), static fn (string $name): ?string => '');
        self::assertSame([[false, ''], [false, '']], array_map(static fn (array $r): array => [$r['gone'], $r['restore']], $unsure['rows']));

        self::assertSame(['line' => '', 'rows' => [], 'more' => '', 'total' => ''], BackupJobsView::leavers(null, self::zone(), self::now(), [self::class, 'restoreUrl']));
        self::assertSame(['line' => '', 'rows' => [], 'more' => '', 'total' => ''], BackupJobsView::leavers(self::inJob(), self::zone(), self::now(), [self::class, 'restoreUrl']));
    }

    /** SCREENS-4 5d in 5b: a subscription the core refused as re-created reads as S4-C5's sentence, through its helper. */
    public function testARecreatedSubscriptionInTheListReadsAsItsSentence(): void
    {
        $results = self::jobReport([['subscription' => 'example.test', 'unit' => 'files', 'ok' => false, 'time' => '2026-11-12T02:00:04Z', 'error' => self::CORE_OTHER_ID]]);
        $html = self::edit(self::choice('server'), $results, self::locks(), self::inJob());

        self::assertStringContainsString('<span class="relical-pill relical-pill-fail">Failed</span> today 04:00</span><br><span class="relical-muted">example.test: This repository belongs to an earlier subscription of the same name.</span>', $html);
        self::assertStringNotContainsString('belongs to subscription id', $html);
    }

    /** SCREENS-4 5b and 3b: in a switched-on job, a switch set on the subscription itself reads "Locked" with its line. */
    public function testALockedSubscriptionOfASwitchedOnJob(): void
    {
        $members = self::inJob([['example.test', true], ['shop.example.test', false], ['a.example.test', null]]);
        $html = self::edit(self::choice('switched_on'), self::fixtureResults(), self::locks(), $members);

        self::assertSame(1, substr_count($html, '<span class="relical-pill relical-pill-info">Locked</span>'));
        self::assertStringContainsString('<span class="relical-nowrap">example.test</span> <span class="relical-pill relical-pill-info">Locked</span><br><span class="relical-muted">' . self::escaped(BackupJobsView::LIST_LOCKED_LINE) . '</span>', $html);
        self::assertSame(['word' => 'Locked', 'class' => 'relical-pill-info'], BackupJobsView::pill('Locked'));
        $server = self::edit(self::choice('server'), self::fixtureResults(), self::locks(), $members);
        self::assertStringNotContainsString('>Locked<', $server, 'only a switched-on job says it');
    }

    /** A job without a list yet: the page asks coverage.php list once for its choice, and reads its answer as the list. */
    public function testAJobWithoutAListTakesWhatItsChoiceTakesNow(): void
    {
        self::assertSame(['list', 'plans', '--plan', self::P1, '--plan', self::P2, '--except', self::S1], BackupJobsView::coverageListArgs(self::choice('plans', [self::P1, self::P2], [self::S1])));
        self::assertSame(['list', 'subscriptions', '--subscription', self::S1], BackupJobsView::coverageListArgs(self::choice('subscriptions', [self::S1])));
        self::assertSame(['list', 'switched_on'], BackupJobsView::coverageListArgs(self::choice('switched_on')));

        $data = ['kind' => 'switched_on', 'rows' => [['id' => 3, 'name' => 'example.test', 'owner' => 'cust1', 'plan' => 'Default Domain', 'locked' => true]], 'total' => 1];
        $read = BackupJobsView::coverageMembers(['code' => 0, 'data' => $data, 'stdout' => (string) json_encode($data), 'stderr' => '', 'timed_out' => false]);
        self::assertSame(['members' => ['count' => 1, 'subscriptions' => [['guid' => '', 'name' => 'example.test', 'locked' => true, 'missed' => null]], 'left' => []], 'reason' => ''], $read);

        $failed = BackupJobsView::coverageMembers(['code' => 1, 'data' => ['error' => 'the subscriptions could not be read from Plesk: Busy.'], 'stdout' => '', 'stderr' => '', 'timed_out' => false]);
        self::assertSame(['members' => null, 'reason' => 'the subscriptions could not be read from Plesk: Busy'], $failed);
        $late = BackupJobsView::coverageMembers(['code' => 1, 'data' => null, 'stdout' => '', 'stderr' => '', 'timed_out' => true]);
        self::assertSame(['members' => null, 'reason' => 'the server did not finish in time'], $late);
    }

    // ----- S4-V5a: after the look at the finished screens (SCREENS-4 0a-quinquies) -----

    /** A report whose j1 has no result yet: never run, or a run that backed nothing up. */
    private static function noResult(): array
    {
        return BackupJobsView::results(0, '{"jobs":[{"job":"j1","name":"Website backup","ok":false,"subscriptions":0,"failed":0,"last_run":null,"last_success":null,"rows":[],"warning":"never run"}]}', false);
    }

    /**
     * X1: a job with no result to show says why: on its page in the Status
     * fact (no pill; " · Log" stays), in the Jobs list's Last run cell in
     * grey, unbroken. Its list known and empty: nothing to back up; a
     * member, or a list not known: nothing backed up yet.
     */
    public function testAJobWithNoResultSaysWhyOnItsPage(): void
    {
        $left = self::inJob([], [['example.test', '2026-11-12T01:00:09Z']]);
        $facts = BackupJobsView::facts(self::choice('switched_on'), self::noResult(), self::locks(), self::zone(), $left);
        self::assertSame(['word' => '', 'class' => '', 'time' => '', 'reason' => '', 'none' => 'Nothing to back up: no subscription is in this job now.', 'text' => ''], $facts['status']);
        // Newest good backup: the leaver's last backup by this job.
        self::assertSame('12 Nov 2026 03:00', $facts['newest_good']);
        $html = self::edit(self::choice('switched_on'), self::noResult(), self::locks(), $left);
        self::assertMatchesRegularExpression('#<td>Status</td>\s*<td>Nothing to back up: no subscription is in this job now\.&nbsp;&middot; <a href="/index/log">Log</a></td>#', $html);
        self::assertStringContainsString('<td>Newest good backup</td><td>12 Nov 2026 03:00</td>', $html);
        self::assertStringNotContainsString('relical-pill relical-pill-', substr($html, (int) strpos($html, '<td>Status</td>'), 200));

        // A member and no result yet; a list not known.
        $member = BackupJobsView::facts(self::choice('server'), self::noResult(), self::locks(), self::zone(), self::inJob());
        self::assertSame('Nothing backed up yet.', $member['status']['none']);
        self::assertSame('–', $member['newest_good']);
        self::assertSame('Nothing backed up yet.', BackupJobsView::facts(self::choice('server'), self::noResult(), self::locks(), self::zone(), null)['status']['none']);
        self::assertSame('Nothing backed up yet.', BackupJobsView::facts(self::choice('server'), self::noResult(), self::locks(), self::zone())['status']['none']);
        $html = self::edit(self::choice('server'), self::noResult(), self::locks(), self::inJob());
        self::assertMatchesRegularExpression('#<td>Status</td>\s*<td>Nothing backed up yet\.&nbsp;&middot; <a href="/index/log">Log</a></td>#', $html);
        $unknown = self::edit(self::choice('server'), self::noResult(), self::locks(), null, [], 'busy', false);
        self::assertMatchesRegularExpression('#<td>Status</td>\s*<td>Nothing backed up yet\.&nbsp;&middot; <a href="/index/log">Log</a></td>#', $unknown);

        // A run going on still reads Running.
        $running = BackupJobsView::facts(self::choice('server'), self::noResult(), self::locks(false, ['j1']), self::zone(), self::inJob([], [['example.test', '2026-11-12T01:00:09Z']]));
        self::assertSame(['Running', ''], [$running['status']['word'], $running['status']['none']]);

        // A job with a result: as before.
        $ok = BackupJobsView::facts(self::job(), self::fixtureResults(), self::locks(), self::zone(), self::inJob([]));
        self::assertSame(['OK', '', '11 Nov 2026 04:00'], [$ok['status']['word'], $ok['status']['none'], $ok['newest_good']]);
        self::assertMatchesRegularExpression('#<td>Status</td>\s*<td><span class="relical-pill relical-pill-ok">OK</span> last run 11 Nov 2026 04:00&nbsp;&middot; <a href="/index/log">Log</a></td>#', self::edit(self::job(), self::fixtureResults(), self::locks()));

        // The report cannot be read: the job's results are not known, as before.
        $unreadable = BackupJobsView::facts(self::job(), BackupJobsView::results(1, '', false), self::locks(), self::zone(), self::inJob([]));
        self::assertSame(['', ''], [$unreadable['status']['word'], $unreadable['status']['none']]);
        self::assertMatchesRegularExpression('#<td>Status</td>\s*<td>–&nbsp;&middot; The results of the job runs could not be read \(exit 1\)\.&nbsp;&middot; <a href="/index/log">Log</a></td>#u', self::edit(self::job(), BackupJobsView::results(1, '', false), self::locks()));
    }

    /** X1: Newest good backup is the newest of the job's own good backup and the last backups of those that left it. */
    public function testNewestGoodBackupTakesTheSubscriptionsThatLeftTheJob(): void
    {
        $report = static fn (string $success): array => BackupJobsView::results(0, (string) json_encode(['jobs' => [[
            'job' => 'j1', 'name' => 'Website backup', 'ok' => true, 'failed' => 0, 'last_run' => $success, 'last_success' => $success, 'warning' => '', 'rows' => [],
        ]]]), false);
        $members = self::inJob([['example.test']], [['old.example.test', '2026-11-09T01:00:12Z'], ['shop.example.test', '2026-11-11T01:00:09Z']]);
        self::assertSame('11 Nov 2026 03:00', BackupJobsView::facts(self::job(), $report('2026-11-10T02:00:04Z'), self::locks(), self::zone(), $members)['newest_good']);
        self::assertSame('12 Nov 2026 04:00', BackupJobsView::facts(self::job(), $report('2026-11-12T02:00:04Z'), self::locks(), self::zone(), $members)['newest_good']);
        self::assertSame('12 Nov 2026 04:00', BackupJobsView::facts(self::job(), $report('2026-11-12T02:00:04Z'), self::locks(), self::zone(), null)['newest_good']);
    }

    /** X1: the Jobs list's Last run cell, grey and unbroken, for the same cases. */
    public function testAJobWithNoResultSaysWhyInTheJobsList(): void
    {
        $cell = static fn (?int $count, array $results, array $locks): array => BackupJobsView::rows([self::choice('switched_on')], self::DESTINATIONS, $results, $locks, [self::class, 'jobUrl'], self::zone(), self::listed(['j1' => $count]), self::now())[0]['last_run'];

        self::assertSame(['word' => '', 'class' => '', 'time' => '', 'reason' => '', 'none' => 'No subscription'], $cell(0, self::noResult(), self::locks()));
        self::assertSame('Not backed up yet', $cell(1, self::noResult(), self::locks())['none']);
        self::assertSame('Not backed up yet', $cell(null, self::noResult(), self::locks())['none']);
        self::assertSame('Not backed up yet', BackupJobsView::rows([self::choice('server')], self::DESTINATIONS, self::noResult(), self::locks(), [self::class, 'jobUrl'], self::zone(), null, self::now())[0]['last_run']['none']);
        self::assertSame(['Running', ''], [$cell(0, self::noResult(), self::locks(false, ['j1']))['word'], $cell(0, self::noResult(), self::locks(false, ['j1']))['none']]);
        self::assertSame(['OK', ''], [$cell(0, self::fixtureResults(), self::locks())['word'], $cell(0, self::fixtureResults(), self::locks())['none']]);

        $rows = BackupJobsView::rows([self::choice('switched_on')], self::DESTINATIONS, self::noResult(), self::locks(), [self::class, 'jobUrl'], self::zone(), self::listed(['j1' => 0]), self::now());
        self::assertStringContainsString('<td class="relical-list-last-run"><span class="relical-muted relical-nowrap">No subscription</span></td>', self::index($rows));
        $rows = BackupJobsView::rows([self::choice('switched_on')], self::DESTINATIONS, self::noResult(), self::locks(), [self::class, 'jobUrl'], self::zone(), self::listed(['j1' => 2]), self::now());
        self::assertStringContainsString('<td class="relical-list-last-run"><span class="relical-muted relical-nowrap">Not backed up yet</span></td>', self::index($rows));
        // The report cannot be read: "–" with its reason, as before.
        $rows = BackupJobsView::rows([self::choice('switched_on')], self::DESTINATIONS, BackupJobsView::results(1, '', false), self::locks(), [self::class, 'jobUrl'], self::zone(), self::listed(['j1' => 0]), self::now());
        self::assertStringContainsString('<td class="relical-list-last-run">–<br><span class="relical-muted">The results of the job runs could not be read (exit 1).</span></td>', self::index($rows, '', 'The results of the job runs could not be read (exit 1).'));
    }

    /** X2: one mark for none, "–" (U+2013), through one constant; "—" is never an empty value of ours. */
    public function testOneMarkForNone(): void
    {
        self::assertSame("\u{2013}", BackupJobsView::NO_VALUE);
        self::assertSame(BackupJobsView::NO_VALUE, BackupJobsView::NO_NEXT_RUN);
        self::assertSame(BackupJobsView::NO_VALUE, BackupJobsView::NO_RESTORE);
        $facts = BackupJobsView::facts(self::job(), self::noResult(), self::locks(), self::zone(), self::inJob());
        self::assertSame(['–', '–'], [$facts['newest_good'], $facts['next_run']]);
        $off = self::fixtureRecords()[1];
        self::assertSame('–', BackupJobsView::facts($off, self::runsResults(), self::locks(), self::zone())['next_run']);

        $files = array_merge(glob(__DIR__ . '/../plib/library/Relical/*.php') ?: [], glob(__DIR__ . '/../plib/views/scripts/*/*.phtml') ?: []);
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            $text = (string) file_get_contents($file);
            self::assertDoesNotMatchRegularExpression('/[\'"]\x{2014}[\'"]|&mdash;|&#8212;|>\x{2014}</u', $text, basename($file) . ' draws "—" for none');
        }
        // The jobs pages write the mark through the constant, not their own entity.
        foreach (['index.phtml', 'edit.phtml', '_members.phtml'] as $view) {
            self::assertStringNotContainsString('&ndash;', (string) file_get_contents(self::VIEWS . $view), $view);
        }
    }

    /** X5: in the Keeps cell each " ·" stays with the part before it; a line never starts with "·". */
    public function testTheKeepsCellKeepsEachSeparatorWithThePartBeforeIt(): void
    {
        $rows = BackupJobsView::rows([self::job()], self::DESTINATIONS, self::fixtureResults(), self::locks(), [self::class, 'jobUrl'], self::zone(), null, self::now());
        $html = self::index($rows);
        self::assertStringContainsString('<td><span class="relical-nowrap">14 days ·</span> <span class="relical-nowrap">8 weeks ·</span> <span class="relical-nowrap">12 months</span></td>', $html);
        self::assertStringNotContainsString('</span> · <span', $html);
        self::assertDoesNotMatchRegularExpression('/<span class="relical-nowrap">\s*·/u', $html);
    }

    /** X6: one item's whole name stays with its count; the cell may break after "Service plan", "Customer" or "Reseller". */
    public function testOneItemsWholeNameStaysWithItsCount(): void
    {
        $cell = static fn (string $kind, array $items, ?int $count): array => BackupJobsView::coversCell(self::choice($kind, $items), $count === null ? null : ['count' => $count], self::itemWords());
        self::assertSame(['head' => 'Service plan', 'lead' => '', 'tail' => 'Default Domain (1)', 'except' => ''], $cell('plans', [self::P1], 1));
        self::assertSame(['head' => 'Service plan', 'lead' => '', 'tail' => 'Default Domain', 'except' => ''], $cell('plans', [self::P1], null));
        self::assertSame(['head' => 'Customer', 'lead' => '', 'tail' => 'cust1 (2)', 'except' => ''], $cell('clients', [self::C1], 2));
        self::assertSame(['head' => 'Reseller', 'lead' => '', 'tail' => 'Webco (3)', 'except' => ''], $cell('clients', [self::C2], 3));
        self::assertSame(['head' => 'Customer', 'lead' => '', 'tail' => 'cust2 of reseller Webco (1)', 'except' => ''], $cell('clients', [self::C3], 1));
        self::assertSame(['head' => '', 'lead' => '', 'tail' => 'example.test', 'except' => ''], $cell('subscriptions', [self::S1], 1));
        // Several items, the whole server and the switched-on choice stay as they were.
        self::assertSame(['head' => '', 'lead' => '', 'tail' => '2 service plans (4)', 'except' => ''], $cell('plans', [self::P1, self::P2], 4));
        self::assertSame(['head' => '', 'lead' => 'The whole', 'tail' => 'server (1)', 'except' => ''], $cell('server', [], 1));
        self::assertSame(['head' => '', 'lead' => 'Relical switched', 'tail' => 'on (1)', 'except' => ''], $cell('switched_on', [], 1));

        $rows = BackupJobsView::rows([self::choice('plans', [self::P1])], self::DESTINATIONS, self::fixtureResults(), self::locks(), [self::class, 'jobUrl'], self::zone(), self::listed(['j1' => 1]), self::now(), self::itemWords());
        self::assertStringContainsString('<td><span class="relical-nowrap">Service plan</span> <span class="relical-nowrap">Default Domain (1)</span></td>', self::index($rows));
    }

    /** X8: while members are missing at a check, the saved page's count says how many, and stays with it. */
    public function testTheCountLineSaysHowManyAreMissing(): void
    {
        $one = self::inJob([['example.test', false, '2026-11-12T09:00:00Z'], ['shop.example.test']]);
        $rows = array_column(BackupJobsView::savedRows(self::choice('server'), self::DESTINATIONS, $one), null, 'id');
        self::assertSame(['2 subscriptions · 1 missing at the last check'], $rows['relical-job-saved-subscriptions']['lines']);
        self::assertTrue($rows['relical-job-saved-subscriptions']['nowrap']);
        $two = self::inJob([['example.test', false, '2026-11-12T09:00:00Z'], ['shop.example.test', false, '2026-11-12T09:00:00Z'], ['a.example.test']]);
        $rows = array_column(BackupJobsView::savedRows(self::choice('server'), self::DESTINATIONS, $two), null, 'id');
        self::assertSame(['3 subscriptions · 2 missing at the last check'], $rows['relical-job-saved-subscriptions']['lines']);
        $none = array_column(BackupJobsView::savedRows(self::choice('server'), self::DESTINATIONS, self::inJob()), null, 'id');
        self::assertSame(['1 subscription'], $none['relical-job-saved-subscriptions']['lines']);
        self::assertFalse($none['relical-job-saved-subscriptions']['nowrap']);
        self::assertSame([false], array_values(array_unique(array_column(array_filter($none, static fn (array $row): bool => $row['id'] !== 'relical-job-saved-subscriptions'), 'nowrap'))));

        $html = self::edit(self::choice('server'), self::fixtureResults(), self::locks(), $one);
        self::assertStringContainsString('<span class="relical-hint hint relical-nowrap">2 subscriptions · 1 missing at the last check</span>', $html);
        self::assertStringContainsString('<span class="relical-hint hint">1 subscription</span>', self::edit(self::choice('server'), self::fixtureResults(), self::locks(), self::inJob()));
        self::assertSame('white-space: nowrap;', trim(self::cssBody(self::cssRules($html), '#relical-job-saved-subscriptions .relical-hint.relical-nowrap')));
    }

    /** X9: one row under "No longer in this job" takes the singular sentence. */
    public function testOneLeaverTakesTheSingularSentence(): void
    {
        $one = BackupJobsView::leavers(self::inJob([], [['shop.example.test', '2026-11-12T01:00:09Z']]), self::zone(), self::now(), [self::class, 'restoreUrl']);
        self::assertSame('This subscription was backed up by this job and is no longer in it. Its backups in this job are kept as they are: nothing thins or removes them, and they can still be restored.', $one['line']);
        $two = BackupJobsView::leavers(self::inJob([], [['shop.example.test', '2026-11-12T01:00:09Z'], ['old.example.test', '2026-11-09T01:00:12Z']]), self::zone(), self::now(), [self::class, 'restoreUrl']);
        self::assertSame(BackupJobsView::LEAVERS_LINE, $two['line']);
        $html = self::edit(self::choice('server'), self::fixtureResults(), self::locks(), self::inJob([], [['shop.example.test', '2026-11-12T01:00:09Z']]));
        self::assertStringContainsString('<p class="relical-hint hint">This subscription was backed up by this job and is no longer in it. Its backups in this job are kept as they are: nothing thins or removes them, and they can still be restored.</p>', $html);
        self::assertStringNotContainsString(BackupJobsView::LEAVERS_LINE, $html);
    }

    /** X10: a row that reads "Not backed up" has nothing to restore: its Restore cell is "–". */
    public function testARowNotBackedUpHasNothingToRestore(): void
    {
        $results = self::jobReport([['subscription' => 'example.test', 'unit' => 'files', 'ok' => true, 'time' => '2026-11-12T02:00:02Z', 'error' => '']]);
        $members = BackupJobsView::members(self::choice('server'), self::inJob([['a.example.test'], ['example.test']]), $results, self::zone(), self::now(), [self::class, 'restoreUrl']);
        self::assertSame([['Not backed up', ''], ['OK', '/restore/index?dom_id=3&job=j1']], array_map(static fn (array $r): array => [$r['last']['word'], $r['restore']], $members['rows']));
        $html = self::edit(self::choice('server'), $results, self::locks(), self::inJob([['a.example.test'], ['example.test']]));
        self::assertMatchesRegularExpression('#<td><span class="relical-nowrap">a.example.test</span></td>\s*<td><span class="relical-nowrap"><span class="relical-pill relical-pill-off">Not backed up</span></span></td>\s*<td>–</td>#u', $html);
    }

    /** X15: on the empty Jobs tab without a destination the sentence says it once; the greyed button carries no note. */
    public function testTheEmptyJobsListSaysAddADestinationFirstOnce(): void
    {
        $none = self::index([], '', '', false);
        self::assertStringContainsString('<span class="relical-button" aria-disabled="true" id="relical-add-job">Add a job</span>', $none);
        self::assertStringNotContainsString('class="relical-not-available"', $none);
        self::assertSame(1, substr_count($none, 'Add a destination</a> first.') + substr_count($none, 'Add a destination first'));
        self::assertStringContainsString('<a href="/index/destination-add">Add a destination</a> first.', $none);
    }

    /**
     * X15's condition: the note is left out only where the empty list's
     * sentence says it. When the jobs cannot be read, or jobs are listed,
     * with no destination, the greyed Add a job keeps its reason.
     */
    public function testTheGreyedAddAJobKeepsItsReasonWhenNoEmptySentenceSaysIt(): void
    {
        $greyed = '<span class="relical-greyed"><span class="relical-button" aria-disabled="true" id="relical-add-job">Add a job</span> <span class="relical-not-available">Add a destination first</span></span>';

        $unread = self::index([], 'The jobs could not be read: jobs: the job record j1.json cannot be read', '', false);
        self::assertStringContainsString($greyed, $unread);
        self::assertStringNotContainsString('Add a destination</a> first.', $unread);

        $listed = self::index(BackupJobsView::rows([self::job()], [], self::fixtureResults(), self::locks(), [self::class, 'jobUrl'], self::zone()), '', '', false);
        self::assertStringContainsString($greyed, $listed);
        self::assertSame(1, substr_count($listed, 'Add a destination first'));
    }

    /** X16: the helper under the Databases tick ends with a full stop. */
    public function testTheDatabasesHelperEndsWithAFullStop(): void
    {
        self::assertSame('MySQL and MariaDB databases on this server; PostgreSQL and remote databases are skipped and listed on Overview.', BackupJobsView::DATABASES_HELP);
    }
}
