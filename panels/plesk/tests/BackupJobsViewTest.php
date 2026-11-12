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
 * state, s-job-add, "The page of one job"), and what they read from the
 * report and running.php.
 */
final class BackupJobsViewTest extends TestCase
{
    private const VIEWS = __DIR__ . '/../plib/views/scripts/jobs/';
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

    private static function zone(): DateTimeZone
    {
        return new DateTimeZone('Africa/Johannesburg');
    }

    /** @return array<string, mixed> a saved job, as jobs.php returns it */
    private static function job(string $name = 'Website backup', array $keep = BackupJobRules::DEFAULT_KEEP, array $sources = ['files', 'db'], bool $leaveOutLogs = true): array
    {
        return BackupJobRules::create('j1', BackupJobRules::values([
            'name' => $name, 'sources' => $sources, 'leave_out_logs' => $leaveOutLogs, 'destination' => 'd1', 'runs' => BackupJobRules::DEFAULT_RUNS, 'keep' => $keep,
        ], ['d1']), 'admin', self::NOW);
    }

    /** The core's report from the contract fixture (contract 0.4.0 "Reading a job"). */
    private static function fixtureResults(): array
    {
        $report = (string) file_get_contents(__DIR__ . '/fixtures/contract/report-jobs.json');

        return BackupJobsView::results(0, $report, false);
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
            $html .= sprintf('<div class="form-row"><label>%s%s</label>', $field['label'], $field['required'] ? ' *' : '');
            if ($field['type'] === 'select') {
                $html .= '<select name="' . $field['name'] . '">';
                foreach ($field['options'] as $value => $label) {
                    $html .= sprintf('<option value="%s"%s>%s</option>', $value, (string) $value === $field['value'] ? ' selected' : '', $label);
                }
                $html .= '</select>';
            } elseif ($field['type'] === 'multiCheckbox') {
                foreach ($field['options'] as $value => $label) {
                    $html .= sprintf('<label><input type="checkbox" name="%s[]" value="%s"%s>%s</label>', $field['name'], $value, in_array($value, $field['value'], true) ? ' checked' : '', $label);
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

    private static function add(array $destinations = self::DESTINATIONS, array $errors = [], ?int $count = 334): string
    {
        return self::render(self::VIEWS . 'add.phtml', [
            'zone' => 'Server time: SAST (UTC+2)',
            'error' => '',
            'plainRows' => BackupJobsView::plainRows($count),
            'g13' => BackupJobsView::g13Line(BackupJobRules::DEFAULT_KEEP),
            'form' => self::form(BackupJobsView::addFields($destinations), $errors),
            'backUrl' => '/jobs/index',
        ]);
    }

    private static function edit(array $record, array $results, array $locks): string
    {
        $facts = BackupJobsView::facts($record, $results, $locks, self::zone());

        return self::render(self::VIEWS . 'edit.phtml', [
            'zone' => 'Server time: SAST (UTC+2)',
            'facts' => $facts,
            'resultsMessage' => $results['message'],
            'savedRows' => BackupJobsView::savedRows($record, self::DESTINATIONS, 334),
            'form' => PageMarkup::pleskForm('<div class="form-row"><label>Name *</label><input name="job_name" value="' . htmlspecialchars((string) $record['name']) . '"></div><input type="hidden" name="job_rev" value="1">'),
            'runUrl' => '/modules/relical/index.php/jobs/run',
            'jobId' => (string) $record['id'],
            'logUrl' => '/index/log',
            'refreshSeconds' => $facts['refresh_seconds'],
            'refreshUrl' => '/jobs/edit?id=j1',
        ]);
    }

    // ----- s-jobs -----

    public function testTheJobsTabListsTheJobInContentsColumns(): void
    {
        $rows = BackupJobsView::rows([self::job()], self::DESTINATIONS, self::fixtureResults(), self::locks(), [self::class, 'jobUrl'], self::zone());
        $html = self::index($rows);

        self::assertStringContainsString('<li class="active"><a href="/modules/relical/index.php/jobs/index">Jobs</a></li>', $html);
        self::assertStringContainsString('<a class="relical-button relical-primary" href="/jobs/add">Add job</a>', $html);
        self::assertStringContainsString('<th>Name</th><th>Backs up</th><th>Covers</th><th>Destination</th><th>Runs</th><th>Keep</th><th>Last run</th><th>Status</th>', $html);
        self::assertMatchesRegularExpression(
            '#<td><a href="/jobs/edit\?id=j1">Website backup</a></td>\s*<td>Website files, Databases</td>\s*<td>Whole server</td>\s*<td>Backup server</td>\s*<td>When you press Run now</td>\s*<td>14d · 8w · 12m</td>\s*'
            . '<td><span class="relical-pill relical-pill-ok">OK</span> 11 Nov 2026 04:00</td>\s*<td><span class="relical-pill relical-pill-ok">On</span></td>#u',
            $html
        );
        self::assertStringContainsString('1 item total', $html);
        self::assertStringContainsString('Server time: SAST (UTC+2)', $html);
        // No Type, no Backup type column, no actions column, no grouping (D045).
        self::assertStringNotContainsString('Type', $html);
        self::assertStringNotContainsString('Rebuilds server', $html);
    }

    public function testNothingSetUpShowsTheLineWithItsLinkInPlaceOfTheList(): void
    {
        $html = self::index([]);

        self::assertStringContainsString('Add job</a>', $html);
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

    public function testLastRunIsRunningWhileTheJobsLockOrTheRunLockIsHeld(): void
    {
        $own = BackupJobsView::rows([self::job()], self::DESTINATIONS, self::fixtureResults(), self::locks(true, ['j1']), [self::class, 'jobUrl'], self::zone());
        self::assertSame(['word' => 'Running', 'class' => 'relical-pill-info', 'time' => '', 'reason' => ''], $own[0]['last_run']);
        self::assertStringContainsString('<span class="relical-pill relical-pill-info">Running</span>', self::index($own));

        $jobLockOnly = BackupJobsView::rows([self::job()], self::DESTINATIONS, self::fixtureResults(), self::locks(false, ['j1']), [self::class, 'jobUrl'], self::zone());
        self::assertSame('Running', $jobLockOnly[0]['last_run']['word'], 'the job takes its own lock before relical.lock');

        $other = BackupJobsView::rows([self::job()], self::DESTINATIONS, self::fixtureResults(), self::locks(true), [self::class, 'jobUrl'], self::zone());
        self::assertSame('Running', $other[0]['last_run']['word']);
        self::assertSame('another backup run is in progress', $other[0]['last_run']['reason']);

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

    public function testTheKeepColumnNamesTheTiersThatAreSet(): void
    {
        self::assertSame('14d · 8w · 12m', BackupJobsView::keepShort(BackupJobRules::DEFAULT_KEEP));
        self::assertSame('12h · 7d · 4w', BackupJobsView::keepShort(['hourly' => 12, 'daily' => 7, 'weekly' => 4, 'monthly' => 0, 'last' => 0]));
        self::assertSame('4w · 3m', BackupJobsView::keepShort(['hourly' => 0, 'daily' => 0, 'weekly' => 4, 'monthly' => 3, 'last' => 0]));
        self::assertSame('10 last', BackupJobsView::keepShort(['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 10]));
        self::assertSame('Hourly 0 · Daily 14 · Weekly 8 · Monthly 12 · Last 0', BackupJobsView::keepLong(BackupJobRules::DEFAULT_KEEP + ['everything' => false]));
    }

    public function testTheListIsSortedByName(): void
    {
        $b = ['id' => 'j2', 'name' => 'b nightly'] + self::job();
        $a = ['id' => 'j1', 'name' => 'A weekly'] + self::job();
        $rows = BackupJobsView::rows([$b, $a], self::DESTINATIONS, self::fixtureResults(), self::locks(), [self::class, 'jobUrl'], self::zone());

        self::assertSame(['A weekly', 'b nightly'], array_column($rows, 'name'));
    }

    // ----- s-job-add -----

    public function testAddJobShowsTheBuiltFieldsInContentsOrderAndWords(): void
    {
        $html = self::add();

        $order = ['<label>Name *</label>', '<label>Back up *</label>', 'Website files', 'Databases', '<label>Leave out log files</label>', '<label>Destination *</label>', '<label>Hourly</label>', '<label>Daily</label>', '<label>Weekly</label>', '<label>Monthly</label>', '<label>Last</label>'];
        $at = -1;
        foreach ($order as $part) {
            $next = strpos($html, $part);
            self::assertNotFalse($next, $part);
            self::assertGreaterThan($at, $next, $part . ' follows');
            $at = $next;
        }
        self::assertStringContainsString('placeholder="For example: Nightly sites"', $html);
        // The blank job: nothing ticked, Leave out log files on.
        self::assertStringContainsString('<input type="checkbox" name="job_sources[]" value="files">Website files', $html);
        self::assertStringContainsString('<input type="checkbox" name="job_sources[]" value="db">Databases', $html);
        self::assertStringContainsString('<input type="checkbox" name="job_leave_out_logs" value="1" checked>', $html);
        self::assertStringContainsString('MySQL and MariaDB databases on this server; PostgreSQL and remote databases are skipped and listed on Overview', $html);
        // The one destination is chosen; with two, "Choose a destination" is.
        self::assertStringContainsString('<option value="">Choose a destination</option><option value="d1" selected>Backup server</option>', $html);
        self::assertStringContainsString('<option value="" selected>Choose a destination</option>', self::add(['d1' => 'Backup server', 'd2' => 'Second server']));
        // The Keep table's defaults (decisions 040, 041) and its helper.
        foreach (['job_keep_hourly' => '0', 'job_keep_daily' => '14', 'job_keep_weekly' => '8', 'job_keep_monthly' => '12', 'job_keep_last' => '0'] as $name => $value) {
            self::assertStringContainsString(sprintf('<input name="%s" value="%s">', $name, $value), $html);
        }
        self::assertStringContainsString('Last keeps the newest backups, whatever their age', $html);
    }

    public function testAddJobShowsEachChoiceWithOneBuiltOptionAsPlainText(): void
    {
        $html = self::add();

        self::assertMatchesRegularExpression('#<span class="relical-label">Covers</span><div><span>The whole server</span><span class="relical-hint">334 subscriptions</span></div>#', $html);
        // The Backup type line, word for word (decision 045).
        self::assertStringContainsString('<span class="relical-label">Backup type</span><div><span>Incremental. The first run copies everything; each later run stores only what changed. Every copy restores on its own, as a full copy would.</span>', $html);
        self::assertStringContainsString('<span class="relical-label">Runs</span><div><span>When you press Run now</span>', $html);
        // The G13 line: with Hourly 0 and Daily above 0, Run now several times a day keeps each day's last copy.
        self::assertStringContainsString('<span class="relical-hint" id="relical-g13">Hourly is 0, so of each day only its last copy is kept.</span>', $html);
        self::assertStringContainsString('<span class="relical-label">Covers</span><div><span>The whole server</span></div>', self::add(self::DESTINATIONS, [], null), 'no count when Plesk cannot say');
        self::assertSame('1 subscription', BackupJobsView::subscriptionCount(1));
    }

    public function testAddJobLeavesOffEveryFieldThatIsNotBuilt(): void
    {
        $html = self::add();

        foreach (['Start from', 'Blank job', 'Mail', 'Plesk configuration', 'Server settings', 'Extra folders', 'Leave out</label>', 'Except', 'Keep everything',
            'Warn when older than', 'Customers may restore', 'Mail failures to', 'Every N hours', 'Daily at', 'service plan', 'plan item', 'Storage Box', 'Type</label>'] as $absent) {
            self::assertStringNotContainsString($absent, $html, $absent);
        }
    }

    public function testTheG13LineFollowsTheKeepTable(): void
    {
        self::assertSame('Hourly is 0, so of each day only its last copy is kept.', BackupJobsView::g13Line(BackupJobRules::DEFAULT_KEEP));
        self::assertSame('Hourly is 0, so of each day only its last copy is kept.', BackupJobsView::g13Line(['hourly' => '0', 'daily' => '3', 'weekly' => '', 'monthly' => '', 'last' => '']));
        self::assertSame('', BackupJobsView::g13Line(['hourly' => 24, 'daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0]));
        self::assertSame('', BackupJobsView::g13Line(['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 1]));
        $config = json_decode(html_entity_decode((string) preg_replace('/^.*<div id="relical-job" data-config="([^"]*)">.*$/s', '$1', self::add()), ENT_QUOTES), true);
        self::assertSame('Hourly is 0, so of each day only its last copy is kept.', $config['g13'], 'the page script keeps the line true as the counts are typed');
        self::assertSame('For each covered subscription:', $config['group']);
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
        $posted = BackupJobsView::posted(static fn (string $element): mixed => match ($element) {
            'job_name' => '  ',
            'job_sources' => null,
            'job_leave_out_logs' => '1',
            'job_destination' => '',
            default => '0',
        });
        $errors = BackupJobsView::errorElements(BackupJobRules::errors($posted, ['d1']), $posted['keep']);
        self::assertSame([
            'job_name' => 'Give the job a name.',
            'job_sources' => 'Tick at least one thing to back up.',
            'job_destination' => 'Choose a destination.',
            'job_keep_last' => 'Keep at least one copy: set one count above 0.',
        ], $errors);

        $html = self::add(self::DESTINATIONS, $errors);
        foreach ($errors as $element => $message) {
            self::assertMatchesRegularExpression('#name="' . $element . '(\[\])?"[^<]*>(?:(?!<div class="form-row">).)*<ul class="errors"><li>' . preg_quote($message, '#') . '</li></ul>#s', $html, $element);
        }

        $keep = ['hourly' => '0', 'daily' => 'x', 'weekly' => '8', 'monthly' => '1000', 'last' => '0'];
        self::assertSame(
            ['job_keep_daily' => 'Use a whole number from 0 to 999.', 'job_keep_monthly' => 'Use a whole number from 0 to 999.'],
            BackupJobsView::errorElements(BackupJobRules::errors(['name' => 'a', 'sources' => ['db'], 'leave_out_logs' => true, 'destination' => 'd1', 'keep' => $keep], ['d1']), $keep)
        );
        self::assertSame(['job_name' => 'Use at most 100 characters, without control characters, "<" or ">".'], BackupJobsView::errorElements(['name' => BackupJobRules::NAME_BAD], []));
    }

    /**
     * Zend never answers a refusal in its own words: a required field gets
     * no NotEmpty validator and the Back up ticks no InArray, so the
     * message under each field is GENERIC-JOB 2.6's.
     */
    public function testTheControllerLeavesEveryRefusalToTheJobRules(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../plib/controllers/JobsController.php');

        self::assertSame(2, substr_count($source, "'autoInsertNotEmptyValidator'] = false;") + substr_count($source, "'autoInsertNotEmptyValidator' => false,"));
        self::assertStringContainsString("\$options['registerInArrayValidator'] = false;", $source);
        self::assertStringContainsString('BackupJobRules::errors($posted, array_keys($destinations))', $source);
        self::assertStringContainsString('BackupJobsView::errorElements(', $source);
    }

    public function testThePostedFormBecomesJobsPhpsPayload(): void
    {
        $values = ['job_name' => 'Nightly sites', 'job_sources' => ['db', 'files', 'mail'], 'job_leave_out_logs' => '0', 'job_destination' => 'd1',
            'job_keep_hourly' => ' 0', 'job_keep_daily' => '14', 'job_keep_weekly' => '8', 'job_keep_monthly' => '12', 'job_keep_last' => '2'];
        $posted = BackupJobsView::posted(static fn (string $element): mixed => $values[$element] ?? null);

        self::assertSame(['name' => 'Nightly sites', 'sources' => ['files', 'db'], 'leave_out_logs' => false, 'destination' => 'd1',
            'runs' => BackupJobRules::DEFAULT_RUNS,
            'keep' => ['hourly' => '0', 'daily' => '14', 'weekly' => '8', 'monthly' => '12', 'last' => '2', 'everything' => false]], $posted, 'a source no tick offers is not sent');
        $payload = BackupJobsView::addPayload($posted);
        self::assertSame($posted, BackupJobRules::addPayload($payload), 'jobs.php reads it as sent');
        self::assertSame(['rev' => 3, 'name' => 'Bäckerei', 'runs' => BackupJobRules::DEFAULT_RUNS], BackupJobRules::setPayload(BackupJobsView::setPayload(3, 'Bäckerei', BackupJobRules::DEFAULT_RUNS)));
        self::assertSame(['rev' => 3, 'name' => 'Bäckerei', 'runs' => null], BackupJobRules::setPayload(BackupJobsView::setPayload(3, 'Bäckerei', null)), 'a job slice 1 saved keeps no Runs');
        self::assertMatchesRegularExpression('/^[\x20-\x7e]+$/D', BackupJobsView::setPayload(3, 'Bäckerei', null), 'printable ASCII, as mod_wrapper carries it');
        self::assertSame('Job Nightly sites saved', BackupJobsView::saved('Nightly sites'));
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
            ['job_name', 'job_sources', '#relical-job-covers', '#relical-job-type', 'job_destination', '#relical-job-runs', '#relical-job-keep'],
            $config['order']
        );
        foreach ($config['order'] as $part) {
            if ($part[0] === '#') {
                self::assertStringContainsString('id="' . substr($part, 1) . '"', $html, $part);
            } else {
                self::assertMatchesRegularExpression('/name="' . $part . '(\[\])?"/', $html, $part);
            }
        }
        $at = -1;
        foreach (['id="relical-job-covers"', 'id="relical-job-type"', 'id="relical-job-runs"', 'id="relical-job-keep"'] as $part) {
            self::assertGreaterThan($at, $at = (int) strpos($html, $part), $part . ' follows');
        }
        // Leave out log files stands under Website files, and the group line above the ticks.
        self::assertSame('job_leave_out_logs', $config['names']['leave_out_logs']);
        self::assertStringContainsString('<div class="relical-sub-option" id="relical-job-logs" hidden></div>', $html, 'shown only while Website files is ticked');
        self::assertSame('For each covered subscription:', $config['group']);
        self::assertSame([], PageMarkup::duplicateIds($html));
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
            "/var logs = document\\.getElementById\\('relical-job-logs'\\); var logsRow = rowOf\\(cfg\\.names\\.leave_out_logs\\);.*?"
            . 'anchor\\.parentNode\\.insertBefore\\(logs, anchor\\.nextSibling\\); logs\\.appendChild\\(logsRow\\);/',
            $script,
            'Leave out log files goes under Website files'
        );
        self::assertMatchesRegularExpression(
            '/logs\\.hidden = !files\\.checked;.*?files\\.addEventListener\\(\'change\', showLogs\\);.*?showLogs\\(\\);/',
            $script,
            'it shows only while Website files is ticked'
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
        self::assertSame(1, preg_match('#<div class="relical-dest-rows relical-job-plain" id="relical-job-keep">(.*?)</div>\s*</div>\s*</div>#s', $html, $m));
        self::assertMatchesRegularExpression(
            '#^\s*<div class="relical-row"><span class="relical-label">Keep</span><div><div class="relical-keep" id="relical-keep-fields"></div>'
            . '<span class="relical-hint">Last keeps the newest backups, whatever their age</span>'
            . '<span class="relical-hint" id="relical-g13">Hourly is 0, so of each day only its last copy is kept.</span>#',
            $m[1]
        );
        self::assertStringNotContainsString('<span>Keep table</span>', $html, 'Keep is no plain row');
        self::assertSame(1, substr_count($html, 'Last keeps the newest backups, whatever their age'), 'the helper is the row\'s, not the Last field\'s');
        foreach (BackupJobsView::KEEP_ELEMENTS as $name) {
            self::assertSame(1, substr_count($html, 'name="' . $name . '"'), $name);
        }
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

    // ----- the page of one job -----

    public function testTheJobPageShowsItsFactsRunNowAndTheSavedJobAsText(): void
    {
        $html = self::edit(self::job(), self::fixtureResults(), self::locks());

        self::assertMatchesRegularExpression('#<td>Status</td>\s*<td><span class="relical-pill relical-pill-ok">OK</span> last run 11 Nov 2026 04:00 &middot; <a href="/index/log">Log</a></td>#', $html);
        self::assertMatchesRegularExpression('#<td>Newest good backup</td><td>11 Nov 2026 04:00</td>#', $html);
        self::assertMatchesRegularExpression('#<td>Next run</td><td>When you press Run now</td>#', $html);
        self::assertStringContainsString('<button type="submit" class="relical-button" id="relical-run-now">Run now</button>', $html);
        self::assertStringNotContainsString('http-equiv="refresh"', $html);

        // Only the name is a field; Destination, the ticks and Keep are text.
        self::assertSame(1, preg_match_all('/<input name=/', $html));
        foreach ([
            ['Back up', 'Website files, Databases'],
            ['Leave out log files', 'On'],
            ['Covers', 'The whole server'],
            ['Backup type', BackupJobsView::BACKUP_TYPE],
            ['Destination', 'Backup server'],
            ['Runs', 'When you press Run now'],
            ['Keep', 'Hourly 0 · Daily 14 · Weekly 8 · Monthly 12 · Last 0'],
        ] as [$label, $value]) {
            self::assertStringContainsString(sprintf('<span class="relical-label">%s</span><div><span>%s</span>', $label, $value), $html, $label);
        }
        self::assertStringContainsString('<span class="relical-hint">334 subscriptions</span>', $html);
        self::assertStringContainsString('<span class="relical-hint">Hourly is 0, so of each day only its last copy is kept.</span>', $html);
        foreach (['<select', 'type="checkbox"', 'Turn off', 'Duplicate', 'Delete', 'Check now', 'What it covers', 'When you save'] as $absent) {
            self::assertStringNotContainsString($absent, $html, $absent);
        }
    }

    /**
     * The job page carries one Plesk form, its own; Run now is a control
     * of its own, with its own ids and its words in the markup, posting
     * the job and Plesk's forgery token to jobs/run as a Plesk form would.
     * CONTENT: the facts, then the toolbar, then the form.
     */
    public function testTheJobPageHasOnePleskFormAndRunNowOfItsOwn(): void
    {
        $html = self::edit(self::job(), self::fixtureResults(), self::locks());

        self::assertSame([], PageMarkup::duplicateIds($html));
        self::assertSame(1, substr_count($html, 'id="btn-send"'));
        self::assertSame(2, preg_match_all('#<form\b#', $html), 'one Plesk form and Run now');
        self::assertSame(1, preg_match(
            '#<form method="post" action="/modules/relical/index.php/jobs/run" id="relical-run-now-form" class="relical-run-now">\s*'
            . '<input type="hidden" name="forgery_protection_token" value="' . PageMarkup::TOKEN . '">\s*'
            . '<input type="hidden" name="job_id" value="j1">\s*'
            . '<button type="submit" class="relical-button" id="relical-run-now">Run now</button>\s*</form>#',
            $html
        ));
        self::assertLessThan(strpos($html, 'id="relical-run-now-form"'), strpos($html, '<td>Next run</td>'), 'the facts, then the toolbar');
        self::assertLessThan(strpos($html, 'id="plesk-form"'), strpos($html, 'id="relical-run-now-form"'), 'the toolbar, then the form');
        self::assertSame([], PageMarkup::scriptsBeforeForm($html));
    }

    public function testRunNowTakesPlesksTokenFromTheJobsForm(): void
    {
        self::assertSame(PageMarkup::TOKEN, BackupJobsView::formToken(PageMarkup::pleskForm('')));
        self::assertSame('ab12', BackupJobsView::formToken('<input value="ab12" type="hidden" name="forgery_protection_token">'));
        self::assertSame('', BackupJobsView::formToken('<form></form>'));
        self::assertSame('', BackupJobsView::formToken('<input type="hidden" name="forgery_protection_token" value="a&quot;b">'), 'a token is hex digits only');
    }

    public function testTheJobPageWithDatabasesOnlyHasNoLogFilesLine(): void
    {
        $html = self::edit(self::job('Databases', BackupJobRules::DEFAULT_KEEP, ['db']), self::fixtureResults(), self::locks());

        self::assertStringContainsString('<span class="relical-label">Back up</span><div><span>Databases</span>', $html);
        self::assertStringNotContainsString('Leave out log files', $html);
    }

    public function testTheJobPageShowsLeaveOutLogFilesAsSaved(): void
    {
        $off = self::edit(self::job('Website backup', BackupJobRules::DEFAULT_KEEP, ['files', 'db'], false), self::fixtureResults(), self::locks());
        self::assertStringContainsString('<span class="relical-label">Leave out log files</span><div><span>Off</span>', $off);
        self::assertStringNotContainsString('<span class="relical-label">Leave out log files</span><div><span>On</span>', $off);

        $on = self::edit(self::job('Website backup', BackupJobRules::DEFAULT_KEEP, ['files', 'db'], true), self::fixtureResults(), self::locks());
        self::assertStringContainsString('<span class="relical-label">Leave out log files</span><div><span>On</span>', $on);
        self::assertStringNotContainsString('<span class="relical-label">Leave out log files</span><div><span>Off</span>', $on);
    }

    public function testWhileTheJobRunsItsPageSaysRunningAndReloadsItself(): void
    {
        foreach ([[true, ['j1']], [false, ['j1']]] as [$running, $jobs]) {
            $html = self::edit(self::job(), self::fixtureResults(), self::locks($running, $jobs));
            self::assertStringContainsString('<span class="relical-pill relical-pill-info">Running</span>', $html);
            self::assertStringContainsString('<meta http-equiv="refresh" content="5;url=/jobs/edit?id=j1">', $html);
            self::assertSame(BackupJobsView::REFRESH_SECONDS, BackupJobsView::facts(self::job(), self::fixtureResults(), self::locks($running, $jobs), self::zone())['refresh_seconds']);
        }
    }

    public function testAnotherRunShowsRunningButTheJobPageDoesNotReloadItself(): void
    {
        // relical.lock only (the nightly 0.3.0 run, or another job): each
        // reload would run four root scripts and a full report beside it.
        foreach ([[true, []], [true, ['j2']], [false, ['j2']]] as [$running, $jobs]) {
            $facts = BackupJobsView::facts(self::job(), self::fixtureResults(), self::locks($running, $jobs), self::zone());
            self::assertSame(0, $facts['refresh_seconds']);
            self::assertStringNotContainsString('http-equiv="refresh"', self::edit(self::job(), self::fixtureResults(), self::locks($running, $jobs)));
        }
        $html = self::edit(self::job(), self::fixtureResults(), self::locks(true));
        self::assertStringContainsString('Running</span> &middot; another backup run is in progress', $html);
        self::assertSame(0, BackupJobsView::facts(self::job(), self::fixtureResults(), self::locks(), self::zone())['refresh_seconds']);
    }

    public function testBeforeTheFirstRunTheJobPageHasNoResult(): void
    {
        $results = BackupJobsView::results(0, '{"jobs":[{"job":"j1","name":"Website backup","ok":false,"subscriptions":0,"failed":0,"last_run":null,"last_success":null,"rows":[],"warning":"never run"}]}', false);
        $html = self::edit(self::job(), $results, self::locks());

        self::assertMatchesRegularExpression('#<td>Status</td>\s*<td>&ndash; &middot; <a href="/index/log">Log</a></td>#', $html);
        self::assertStringContainsString('<td>Newest good backup</td><td>—</td>', $html);
    }

    public function testRunNowWaitsForEveryRunThatHoldsTheLock(): void
    {
        self::assertNull(BackupJobsView::busy('j1', self::locks()));
        self::assertSame('job', BackupJobsView::busy('j1', self::locks(true, ['j1'])));
        self::assertSame('run', BackupJobsView::busy('j1', self::locks(true)));
        self::assertSame('run', BackupJobsView::busy('j1', self::locks(true, ['j2'])));
        self::assertNull(BackupJobsView::busy('j1', self::locks(false, ['j2'])));
        self::assertSame('Website backup started. Follow it on the Log.', BackupJobsView::started('Website backup'));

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
        self::assertSame(['level' => 'info', 'message' => 'Website backup started. Follow it on the Log.', 'started' => true], $decision);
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

    public function testRunNowWhileAnotherRunHoldsRelicalLockSaysSoAndStartsNothing(): void
    {
        foreach ([[], ['j2']] as $jobs) {
            [$decision, , $starts] = self::runNow(true, self::locks(true, $jobs));
            self::assertSame(['level' => 'warning', 'message' => 'Another backup run is in progress. Press Run now again when it has finished.', 'started' => false], $decision);
            self::assertSame(0, $starts);
        }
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
