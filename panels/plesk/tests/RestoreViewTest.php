<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The administrator's and the customer's restore pages
 * (views/scripts/restore/) rendered with what RestoreController hands
 * them. Without a job (a customer, or a server without jobs) each page is
 * the 0.3.0 page byte for byte: fixtures/restore-views-0.3.0/ holds what
 * the 0.3.0 views (3d96470) render for the same values. With a job the
 * administrator chooses it on the restore points page, and every page
 * names it (contract 0.4.0, "Reading a job").
 */
final class RestoreViewTest extends TestCase
{
    public const VIEWS = __DIR__ . '/../plib/views/scripts';
    private const GOLDEN = __DIR__ . '/fixtures/restore-views-0.3.0/';

    private const FILES = 'aaaaaaaabbbbbbbbccccccccddddddddeeeeeeeeffffffff0000000011111111';
    private const DB = 'dddddddd00000000000000000000000000000000000000000000000000000001';

    /**
     * Renders one view as Plesk would: `$this` is the view, and
     * `$this->render()` includes a partial from the same directory.
     *
     * @param string               $dir  the views directory (its `restore/` holds the pages)
     * @param array<string, mixed> $vars what the controller sets on the view
     */
    public static function render(string $dir, string $view, array $vars): string
    {
        $object = new #[\AllowDynamicProperties] class ($dir) extends \stdClass {
            public function __construct(private string $viewsDir)
            {
            }

            public function render(string $name): string
            {
                $file = $this->viewsDir . '/' . $name;
                ob_start();
                try {
                    include $file;
                } finally {
                    $html = (string) ob_get_clean();
                }

                return $html;
            }
        };
        foreach ($vars as $name => $value) {
            $object->{$name} = $value;
        }

        return $object->render('restore/' . $view . '.phtml');
    }

    /**
     * The values of each 0.3.0 page the goldens hold: what the controller
     * sets without a job.
     *
     * @return array<string, array{view: string, vars: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $point = static fn (string $id, string $label, string $database = ''): array => [
            'id' => $id, 'short' => substr($id, 0, 8), 'time' => '2026-10-28T01:02:00+00:00', 'label' => $label, 'database' => $database,
        ];
        $points = [
            'mail' => [$point('2222222222222222', '2026-10-28 01:00')],
            'files' => [$point(self::FILES, '2026-10-28 01:02'), $point('aaaaaaaa00000000', '2026-10-27 01:02')],
            'db' => [$point(self::DB, '2026-10-28 01:03', 'example_wp')],
        ];
        $index = [
            'error' => '',
            'points' => $points,
            'features' => ['mail', 'files', 'db'],
            'withoutHosting' => [],
            'running' => false,
            'mailUrl' => '/modules/relical/index.php/restore/mail?dom_id=17',
            'databaseUrl' => '/modules/relical/index.php/restore/database?dom_id=17',
            'browseUrls' => [
                self::FILES => '/modules/relical/index.php/restore/files?dom_id=17&snapshot=' . self::FILES,
                'aaaaaaaa00000000' => '/modules/relical/index.php/restore/files?dom_id=17&snapshot=aaaaaaaa00000000',
            ],
        ];

        return [
            'index' => ['view' => 'index', 'vars' => $index],
            'index-empty' => ['view' => 'index', 'vars' => ['points' => ['mail' => [], 'files' => [], 'db' => []], 'running' => true, 'withoutHosting' => ['files', 'db'], 'features' => ['mail']] + $index],
            'index-error' => ['view' => 'index', 'vars' => ['error' => 'the list of backups could not be read', 'points' => ['mail' => [], 'files' => [], 'db' => []]] + $index],
            'files' => ['view' => 'files', 'vars' => [
                'backUrl' => '/modules/relical/index.php/index',
                'error' => '',
                'point' => $points['files'][0],
                'path' => 'httpdocs',
                'crumbs' => [
                    ['name' => '', 'path' => '', 'url' => '/modules/relical/index.php/restore/files?dom_id=17&snapshot=' . self::FILES . '&path='],
                    ['name' => 'httpdocs', 'path' => 'httpdocs', 'url' => '/modules/relical/index.php/restore/files?dom_id=17&snapshot=' . self::FILES . '&path=httpdocs'],
                ],
                'entries' => [
                    ['name' => 'assets', 'type' => 'dir', 'size' => 0, 'mtime' => '2026-10-20T10:00:00Z', 'browse' => 'httpdocs/assets', 'url' => '/modules/relical/index.php/restore/files?dom_id=17&snapshot=' . self::FILES . '&path=httpdocs%2Fassets', 'size_label' => ''],
                    ['name' => 'index.html', 'type' => 'file', 'size' => 2048, 'mtime' => '2026-10-21T10:00:00Z', 'browse' => '', 'url' => '', 'size_label' => '2.0 KiB'],
                ],
                'truncated' => false,
                'form' => '<form id="restore-files"></form>',
            ]],
            'files-error' => ['view' => 'files', 'vars' => [
                'backUrl' => '/modules/relical/index.php/index', 'error' => 'snapshot not found', 'form' => null, 'entries' => [], 'truncated' => false, 'crumbs' => [],
            ]],
            'database' => ['view' => 'database', 'vars' => [
                'backUrl' => '/modules/relical/index.php/index', 'error' => '', 'empty' => false, 'form' => '<form id="restore-database"></form>',
            ]],
            'database-empty' => ['view' => 'database', 'vars' => [
                'backUrl' => '/modules/relical/index.php/index', 'error' => '', 'empty' => true, 'form' => null,
            ]],
        ];
    }

    /** @return iterable<string, array{string}> */
    public static function goldens(): iterable
    {
        foreach (array_keys(self::cases()) as $name) {
            yield $name => [$name];
        }
    }

    /**
     * Without a job the controller sets none of the job values, and each
     * page is the 0.3.0 page byte for byte; so is a page given an empty
     * job list and no job, as a customer's and a server's without jobs.
     *
     * @dataProvider goldens
     */
    public function testWithoutAJobEveryPageIsThe030PageByteForByte(string $name): void
    {
        $case = self::cases()[$name];
        $golden = (string) file_get_contents(self::GOLDEN . $name . '.html');
        self::assertNotSame('', $golden);
        self::assertSame($golden, self::render(self::VIEWS, $case['view'], $case['vars']), $name);
        self::assertSame($golden, self::render(self::VIEWS, $case['view'], $case['vars'] + self::noJob()), $name . ', with an empty job list');
    }

    /** @return array<string, mixed> what the controller sets when there is no job to choose */
    private static function noJob(): array
    {
        return ['jobs' => [], 'jobChoices' => [], 'job' => '', 'jobName' => '', 'jobsError' => '', 'jobFormUrl' => '', 'domainId' => 17];
    }

    /**
     * @param bool $nightly whether "No job (the nightly backup)" is offered (the 0.3.0 settings are saved)
     * @param array<string, array{name: string, sources: list<string>}> $jobs
     * @return array<string, mixed>
     */
    private static function withJob(string $job, bool $nightly = true, array $jobs = ['j1' => ['name' => 'Website <backup>', 'sources' => ['files', 'db']]]): array
    {
        return [
            'jobs' => $jobs,
            'jobChoices' => \Noiz\Relical\RestoreRequest::jobChoices($jobs, $nightly),
            'job' => $job,
            'jobName' => $job === '' ? '' : $jobs[$job]['name'],
            'jobsError' => '',
            'jobFormUrl' => '/modules/relical/index.php/restore/index',
            'domainId' => 17,
        ];
    }

    public function testAnAdministratorChoosesTheJobOnTheRestorePointsPage(): void
    {
        $case = self::cases()['index'];
        $html = self::render(self::VIEWS, 'index', array_merge($case['vars'], self::withJob('j1'), ['features' => ['files', 'db']]));

        self::assertStringContainsString('<form method="get" action="/modules/relical/index.php/restore/index"', $html);
        self::assertStringContainsString('<input type="hidden" name="dom_id" value="17">', $html);
        self::assertStringContainsString('<label for="relical-job">Job</label>', $html);
        self::assertStringContainsString('<option value="j1" selected>Website &lt;backup&gt;</option>', $html);
        self::assertStringContainsString('<option value="">' . \Noiz\Relical\RestoreRequest::NO_JOB_LABEL . '</option>', $html);
        self::assertStringContainsString('<button type="submit" class="relical-button">Show</button>', $html);
        self::assertStringContainsString('These are the backups of the job <strong>Website &lt;backup&gt;</strong>.', $html);
        self::assertStringNotContainsString('every night', $html, 'a job runs when Run now is pressed');
        self::assertStringNotContainsString('<h3 class="relical-section">Mail</h3>', $html);
        self::assertStringContainsString('<h3 class="relical-section">Website files</h3>', $html);
        self::assertStringContainsString('<h3 class="relical-section">Databases</h3>', $html);
        self::assertLessThan(strpos($html, 'Website files</h3>'), strpos($html, '<select'), 'the choice comes first');
    }

    public function testTheCopiesWithoutAJobStayChoosable(): void
    {
        $case = self::cases()['index'];
        $html = self::render(self::VIEWS, 'index', array_merge($case['vars'], self::withJob('')));

        self::assertStringContainsString('<option value="j1">Website &lt;backup&gt;</option>', $html);
        self::assertStringContainsString('<option value="" selected>' . \Noiz\Relical\RestoreRequest::NO_JOB_LABEL . '</option>', $html);
        // Below the choice the page is the 0.3.0 one.
        $golden = (string) file_get_contents(self::GOLDEN . 'index.html');
        self::assertStringEndsWith(substr($golden, (int) strpos($golden, '<p>')), $html);
    }

    /**
     * Without the 0.3.0 settings there is no nightly backup, so its choice
     * is not offered; with two jobs the choice is between them.
     */
    public function testTheNightlyBackupIsOfferedOnlyWithThe030Settings(): void
    {
        $case = self::cases()['index'];
        $two = ['j1' => ['name' => 'Website <backup>', 'sources' => ['files', 'db']], 'j2' => ['name' => 'Databases', 'sources' => ['db']]];
        $html = self::render(self::VIEWS, 'index', array_merge($case['vars'], self::withJob('j1', false, $two), ['features' => ['files', 'db']]));

        self::assertStringNotContainsString(\Noiz\Relical\RestoreRequest::NO_JOB_LABEL, $html);
        self::assertStringNotContainsString('<option value="">', $html);
        self::assertStringContainsString('<option value="j1" selected>Website &lt;backup&gt;</option>', $html);
        self::assertStringContainsString('<option value="j2">Databases</option>', $html);
        self::assertStringContainsString('<button type="submit" class="relical-button">Show</button>', $html);
    }

    /**
     * Several jobs (an off job and a Keep-everything job among them): each
     * is offered in the list's order with the chosen one selected, the
     * page says whose copies it shows, and every page of the chosen job
     * names it. No id twice, no Plesk form on the restore points page (its
     * Job choice is a plain GET form), and every control's text in the
     * markup.
     */
    public function testSeveralJobsAreOfferedAndEachPageNamesItsJob(): void
    {
        $jobs = [
            'j1' => ['name' => 'Hourly sites', 'sources' => ['files', 'db']],
            'j2' => ['name' => 'Site archive', 'sources' => ['files', 'db']],
            'j3' => ['name' => 'Weekly databases', 'sources' => ['db']],
        ];
        $case = self::cases()['index'];
        foreach (['j1' => ['files', 'db'], 'j2' => ['files', 'db'], 'j3' => ['db']] as $job => $features) {
            $html = self::render(self::VIEWS, 'index', array_merge($case['vars'], self::withJob($job, false, $jobs), ['features' => $features]));

            preg_match_all('#<option value="(j\d)"( selected)?>([^<]*)</option>#', $html, $m, PREG_SET_ORDER);
            self::assertSame(['j1', 'j2', 'j3'], array_column($m, 1), 'every job, in the list\'s order');
            self::assertSame(['Hourly sites', 'Site archive', 'Weekly databases'], array_column($m, 3));
            self::assertSame([$job], array_values(array_column(array_filter($m, static fn (array $o): bool => $o[2] !== ''), 1)), 'the chosen one is selected');
            self::assertStringNotContainsString('<option value="">', $html, 'no nightly backup without the 0.3.0 settings');
            self::assertStringContainsString('These are the backups of the job <strong>' . $jobs[$job]['name'] . '</strong>.', $html);
            self::assertStringContainsString('<button type="submit" class="relical-button">Show</button>', $html);
            self::assertSame($job !== 'j3', str_contains($html, '<h3 class="relical-section">Website files</h3>'), $job);
            self::assertSame([], PageMarkup::duplicateIds($html), $job);
            self::assertStringNotContainsString('btn-send', $html);
            self::assertSame(1, substr_count($html, '<form'), 'the Job choice only');
        }

        foreach (['files', 'database'] as $name) {
            foreach (['j1', 'j2', 'j3'] as $job) {
                $case = self::cases()[$name];
                $html = self::render(self::VIEWS, $case['view'], array_merge($case['vars'], self::withJob($job, false, $jobs)));
                self::assertStringContainsString('<p>Job: <strong>' . $jobs[$job]['name'] . '</strong></p>', $html, $name . ' ' . $job);
                self::assertSame([], PageMarkup::duplicateIds($html), $name . ' ' . $job);
            }
        }
    }

    /** A choice with one built option is plain text: no select and no Show. */
    public function testOneJobAndNoNightlyBackupIsPlainText(): void
    {
        $case = self::cases()['index'];
        $html = self::render(self::VIEWS, 'index', array_merge($case['vars'], self::withJob('j1', false), ['features' => ['files', 'db']]));

        self::assertStringContainsString('<p>Job: <strong>Website &lt;backup&gt;</strong></p>', $html);
        foreach (['<select', '<form', 'Show</button>', \Noiz\Relical\RestoreRequest::NO_JOB_LABEL] as $absent) {
            self::assertStringNotContainsString($absent, $html, $absent);
        }
        self::assertStringContainsString('These are the backups of the job <strong>Website &lt;backup&gt;</strong>.', $html);
        self::assertLessThan(strpos($html, 'These are the backups'), strpos($html, '<p>Job: '));
    }

    public function testAJobListThatCannotBeReadIsSaidAndThe030PageStays(): void
    {
        $case = self::cases()['index'];
        $html = self::render(self::VIEWS, 'index', array_merge($case['vars'], self::noJob(), ['jobsError' => 'the job records cannot be read']));

        self::assertStringContainsString('<p class="relical-error">The backup jobs could not be read: the job records cannot be read</p>', $html);
        self::assertStringNotContainsString('<select', $html);
        $golden = (string) file_get_contents(self::GOLDEN . 'index.html');
        self::assertStringEndsWith(substr($golden, (int) strpos($golden, '<p>')), $html);
    }

    public function testTheFilesAndDatabasePagesNameTheJob(): void
    {
        foreach (['files', 'database'] as $name) {
            $case = self::cases()[$name];
            $html = self::render(self::VIEWS, $case['view'], array_merge($case['vars'], self::withJob('j1')));
            self::assertStringContainsString('<p>Job: <strong>Website &lt;backup&gt;</strong></p>', $html, $name);
            $golden = (string) file_get_contents(self::GOLDEN . $name . '.html');
            self::assertSame($golden, str_replace("<p>Job: <strong>Website &lt;backup&gt;</strong></p>\n", '', $html), $name . ': nothing else changes');
        }
    }

    /**
     * SCREENS-3 9: with a job chosen the restore points page says whose
     * backups it shows and where mail, website files and databases go; a
     * job that backs up mail has the Mail section with the built words.
     */
    public function testTheJobParagraphAndTheMailSectionOfAJob(): void
    {
        $case = self::cases()['index'];
        $jobs = ['j1' => ['name' => 'Daily backup', 'sources' => ['files', 'db', 'mail']]];
        $html = self::render(self::VIEWS, 'index', array_merge($case['vars'], self::withJob('j1', true, $jobs), ['features' => ['mail', 'files', 'db']]));

        $text = self::words($html);
        self::assertStringContainsString(
            "These are the backups of the job Daily backup. A restore puts a copy of the backed-up data beside the live data: mail goes into a new folder in the mailbox, website files and databases into a new folder in the subscription's home directory. Nothing live is overwritten or changed, so you can compare the copy and take what you need from it.",
            $text
        );
        self::assertStringContainsString('These are the backups of the job <strong>Daily backup</strong>.', $html);
        self::assertStringNotContainsString('copies of the job', $html);
        self::assertStringNotContainsString('every night', $html);
        self::assertStringContainsString('<h3 class="relical-section">Mail</h3>', $html);
        self::assertStringContainsString('1 restore point,', $html);
        self::assertStringContainsString('the latest from 2026-10-28 01:00.', $html);
        self::assertStringContainsString('<a class="relical-button" href="/modules/relical/index.php/restore/mail?dom_id=17">Restore mail</a>', $html);
        self::assertSame([], PageMarkup::duplicateIds($html));
    }

    /** @return array<string, mixed> the mail page as the controller sets it */
    private static function mailVars(): array
    {
        return [
            'backUrl' => '/modules/relical/index.php/restore/index?dom_id=17',
            'error' => '',
            'empty' => false,
            'form' => '<form id="restore-mail"></form>',
        ];
    }

    /**
     * SCREENS-3 9: with a job chosen the mail page opens with the line
     * #relical-mail-job, then the built text, form and back link; with the
     * copies without a job (and for a customer) it is the built page.
     * A job list that cannot be read is said as on the restore points
     * page, and the page goes on with the nightly backup's copies.
     */
    public function testTheMailPageNamesTheJobAndOtherwiseStaysAsBuilt(): void
    {
        $built = self::render(self::VIEWS, 'mail', self::mailVars());
        self::assertSame($built, self::render(self::VIEWS, 'mail', self::mailVars() + self::noJob()), 'no job: as built');
        self::assertSame($built, self::render(self::VIEWS, 'mail', array_merge(self::mailVars(), self::withJob(''))), 'No job (the nightly backup): as built');
        self::assertStringNotContainsString('relical-mail-job', $built);
        self::assertStringContainsString('<code>Restored 2026-10-28 1a2b3c4d</code>', $built);

        $jobs = ['j1' => ['name' => 'Daily <backup>', 'sources' => ['files', 'db', 'mail']]];
        $html = self::render(self::VIEWS, 'mail', array_merge(self::mailVars(), self::withJob('j1', true, $jobs)));
        $line = '<p id="relical-mail-job">These are the backups of the job <strong>Daily &lt;backup&gt;</strong>.</p>' . "\n";
        self::assertStringContainsString($line, $html);
        self::assertSame($built, str_replace($line, '', $html), 'only the job line is added');
        self::assertLessThan(strpos($html, 'The messages from the restore point'), strpos($html, 'relical-mail-job'), 'the first line');
        self::assertStringContainsString('These are the backups of the job Daily <backup>.', self::words($html));

        $error = self::render(self::VIEWS, 'mail', array_merge(self::mailVars(), self::noJob(), ['jobsError' => 'the job records cannot be read: busy']));
        $errorLine = '<p class="relical-error">The backup jobs could not be read: the job records cannot be read: busy</p>' . "\n";
        self::assertStringContainsString($errorLine, $error);
        self::assertSame($built, str_replace($errorLine, '', $error));
    }

    /**
     * SCREENS-3 terms: "cover" is an internal word; no restore page an
     * administrator sees with a job says it (open point 12), as on the
     * Jobs pages (BackupJobsViewTest).
     */
    public function testNoRestorePageOfAJobSaysTheWordCover(): void
    {
        $jobs = ['j1' => ['name' => 'Daily backup', 'sources' => ['files', 'db', 'mail']]];
        $pages = [];
        foreach (['index', 'index-empty', 'index-error', 'files', 'files-error', 'database', 'database-empty'] as $name) {
            $case = self::cases()[$name];
            $pages[$name] = self::render(self::VIEWS, $case['view'], array_merge($case['vars'], self::withJob('j1', true, $jobs)));
        }
        $pages['mail'] = self::render(self::VIEWS, 'mail', array_merge(self::mailVars(), self::withJob('j1', true, $jobs)));
        $pages['mail-error'] = self::render(self::VIEWS, 'mail', array_merge(self::mailVars(), self::noJob(), ['jobsError' => 'busy']));
        $pages['nothing'] = self::render(self::VIEWS, 'nothing', ['subscription' => 'example.test', 'isAdmin' => true, 'jobsUrl' => '/modules/relical/index.php/jobs/index']);
        foreach ($pages as $page => $html) {
            self::assertDoesNotMatchRegularExpression('/\bcover(s|ed|ing)?\b/i', self::words($html), $page);
        }
        self::assertSame(1, preg_match('/\bcover(s|ed|ing)?\b/i', 'job j1 does not cover example.test'));
    }

    /** What a page shows as words, one space between them: its markup without tags, scripts and styles. */
    private static function words(string $html): string
    {
        $text = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#s', ' ', $html);

        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8')));
    }

    /**
     * The Backups page of a subscription nothing backs up (RestoreFlow::
     * backups() NOTHING): for an administrator, that no job backs it up
     * yet, with a link to the Jobs tab; for a customer, that there are no
     * backups to restore yet. No 0.3.0 words, no core error.
     */
    public function testThePageOfASubscriptionNothingBacksUp(): void
    {
        $admin = self::render(self::VIEWS, 'nothing', ['subscription' => 'example.test', 'isAdmin' => true, 'jobsUrl' => '/modules/relical/index.php/jobs/index']);
        self::assertStringContainsString('No job backs up example.test yet, so there is nothing to restore here.', $admin);
        self::assertStringContainsString('<a href="/modules/relical/index.php/jobs/index">Jobs</a>', $admin);

        $customer = self::render(self::VIEWS, 'nothing', ['subscription' => 'example.test', 'isAdmin' => false, 'jobsUrl' => '/modules/relical/index.php/jobs/index']);
        self::assertStringContainsString('There are no backups of example.test to restore here yet.', $customer);
        self::assertStringNotContainsString('<a ', $customer, 'no link for a customer');
        self::assertStringNotContainsString('No job', $customer);

        foreach (['administrator' => $admin, 'customer' => $customer] as $who => $html) {
            foreach (['every night', 'config.json', '<form', '<script'] as $word) {
                self::assertStringNotContainsString($word, $html, $who);
            }
            self::assertSame([], PageMarkup::duplicateIds($html), $who);
        }
        $escaped = self::render(self::VIEWS, 'nothing', ['subscription' => 'a<b>.test', 'isAdmin' => false, 'jobsUrl' => '']);
        self::assertStringContainsString('a&lt;b&gt;.test', $escaped);
    }

    /**
     * The status page's reload, Reload now and Back to the backups are the
     * URLs the controller builds, with the job a restore was started from
     * (RestoreJobPagesTest::testAStatusPageKeepsTheJobItWasStartedFrom),
     * escaped; once the restore has finished only Back is left.
     */
    public function testTheStatusPageLinksCarryTheURLsItIsGiven(): void
    {
        $id = '20261116120000-0123456789abcdef01234567';
        $status = '/modules/relical/index.php/restore/status?dom_id=17&id=' . $id . '&job=j2';
        $back = '/modules/relical/index.php/restore/index?dom_id=17&job=j2';
        $vars = ['id' => $id, 'refreshUrl' => $status, 'refreshSeconds' => 5, 'backUrl' => $back, 'readError' => ''];
        $running = \Noiz\Relical\RestoreRecord::view(['subscription' => 'example.test', 'unit' => 'mail', 'state' => 'running', 'request' => []], 'example.test', null, 0, true);
        $html = self::render(self::VIEWS, 'status', ['restore' => $running] + $vars);
        $amp = static fn (string $url): string => str_replace('&', '&amp;', $url);
        self::assertStringContainsString('<meta http-equiv="refresh" content="5;url=' . $amp($status) . '">', $html);
        self::assertStringContainsString('<a class="relical-button" href="' . $amp($status) . '">Reload now</a>', $html);
        self::assertStringContainsString('<a href="' . $amp($back) . '">Back to the backups</a>', $html);

        $done = \Noiz\Relical\RestoreRecord::view(['subscription' => 'example.test', 'unit' => 'files', 'state' => 'done', 'request' => [], 'result' => ['restored_to' => 'restored-20261116-01234567']], 'example.test', null, 0, true);
        $html = self::render(self::VIEWS, 'status', ['restore' => $done] + $vars);
        self::assertStringContainsString('The restore has finished.', $html);
        self::assertStringNotContainsString('http-equiv="refresh"', $html);
        self::assertStringNotContainsString('Reload now', $html);
        self::assertStringContainsString('<a href="' . $amp($back) . '">Back to the backups</a>', $html);
    }
}
