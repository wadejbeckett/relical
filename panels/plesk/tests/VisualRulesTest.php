<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Noiz\Relical\BackupJobRules;
use Noiz\Relical\BackupJobsView;
use Noiz\Relical\DestinationsView;
use Noiz\Relical\NotAvailable;
use Noiz\Relical\Overview;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The rules of the visual pass of 16 November 2026 (SCREENS-4 section 0a)
 * that S4-V1a builds: a label in Plesk's colour on the rows that can be
 * used now and on its control's line (V1, V1a, V2), Plesk's own main
 * buttons (V3, V3a), helper lines and results as Plesk's hint (V4), each
 * result under its button (V4a), and a saved destination's Last test
 * written by its Test connection (C13); and those S4-V1b builds: dates in
 * the list form in every list and the Jobs tile (V5), lists that keep
 * their parts together, take the page's width and scroll in their own box
 * (V6, V6a, V6b), Overview's steps in one set of columns with one rule
 * under them and step 3's "Not available yet" said once (V10, V11), a job
 * that is off named on Overview (8a), and messages with a full stop (V13);
 * and those S4-V1c builds: a refusal said once and gone when its field
 * changes (V7, V8), phrases that stay together (V9, C15, C16), facts on
 * the label column (V12), a job that is off (C17) and the restore pages'
 * job row (C18). The pages are rendered with the
 * view stand-ins of the tests that own them (their private helpers,
 * called by reflection), so every page is drawn as those tests draw it.
 */
final class VisualRulesTest extends TestCase
{
    private const VIEWS = __DIR__ . '/../plib/views/scripts/';

    /**
     * The colour values each style partial held at 7959ea5 (slice 3's fix
     * pass), less the two relical-primary rules that V3 removes: no rule
     * of this slice adds a colour of its own (V1, V3, V4: Plesk's colours,
     * never ours).
     */
    private const COLOURS = [
        'index/_destination-style.phtml' => ['#777', '#c0c0c0', '#fafafa', '#333', '#f0f0f0', '#777', '#ddd', '#ececec', '#777', '#e3f4e3', '#2f7d2f', '#fbe4e4', '#b22', '#999', '#d44', '#f3f3f3', '#777', '#555', '#b5b5b5', '#fff', '#1f8fbd'],
        'jobs/_style.phtml' => ['#fdf0d5', '#8a5a00', '#e1effa', '#1f6fa8', '#eee', '#666', '#1f8fbd'],
        'index/index.phtml' => ['#ddd', '#777', '#777', '#ececec', '#eee', '#555', '#ddd'],
        'index/_not-available-style.phtml' => ['#999', '#f4f4f4', '#ddd', '#aaa', '#eee', '#666'],
        'restore/_style.phtml' => ['#777', '#ddd', '#ececec', '#3a9c3a', '#d44', '#999', '#f6f8fa', '#e0e0e0', '#c0c0c0', '#fafafa', '#333', '#f0f0f0'],
    ];

    /** A private static helper of another test class, called as that class calls it. */
    private static function call(string $class, string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod($class, $method))->invoke(null, ...$args);
    }

    private static function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $dom->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html><body>' . $html . '</body></html>');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($dom);
    }

    /** The XPath test for an element that has class $class. */
    private static function hasClass(string $class): string
    {
        return "contains(concat(' ', normalize-space(@class), ' '), ' " . $class . " ')";
    }

    /** @return list<string> the classes of $node */
    private static function classes(DOMElement $node): array
    {
        return preg_split('/\s+/', trim($node->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * The rows of our own markup (.relical-dest-rows with an id) whose
     * label carries relical-label-live, and those whose label does not.
     *
     * @return array{live: list<string>, grey: list<string>}
     */
    private static function labelRows(string $html): array
    {
        $x = self::xpath($html);
        $out = ['live' => [], 'grey' => []];
        foreach ($x->query('//*[@id and ' . self::hasClass('relical-dest-rows') . ']') as $row) {
            $label = $x->query('.//*[' . self::hasClass('relical-label') . ']', $row)->item(0);
            if (!$label instanceof DOMElement) {
                continue;
            }
            $out[in_array('relical-label-live', self::classes($label), true) ? 'live' : 'grey'][] = $row->getAttribute('id');
        }
        sort($out['live']);
        sort($out['grey']);

        return $out;
    }

    /** @return array<string, string> the destination pages: Add a destination, a saved SFTP destination */
    private static function destinationPages(): array
    {
        $record = self::call(DestinationsViewTest::class, 'record', 'd1', 'Storage two', true, ['time' => DestinationFakes::NOW, 'ok' => true, 'message' => 'Connected.']);

        return [
            'Add a destination' => self::call(DestinationsViewTest::class, 'addPage'),
            'a saved destination' => self::call(DestinationsViewTest::class, 'savedPage', $record, DestinationFakes::FINGERPRINT),
        ];
    }

    private static function zone(): DateTimeZone
    {
        return new DateTimeZone('Africa/Johannesburg');
    }

    /** A saved job as jobs.php returns it, with these parts. */
    private static function job(array $sources): array
    {
        return BackupJobRules::create('j1', BackupJobRules::values([
            'name' => 'Website backup', 'sources' => $sources, 'leave_out_logs' => true, 'destination' => 'd1', 'runs' => BackupJobRules::DEFAULT_RUNS, 'keep' => BackupJobRules::DEFAULT_KEEP,
        ], ['d1']), 'admin', '2026-11-11T09:00:00Z');
    }

    private static function jobPage(array $sources): string
    {
        return self::call(
            BackupJobsViewTest::class,
            'edit',
            self::job($sources),
            self::call(BackupJobsViewTest::class, 'fixtureResults'),
            self::call(BackupJobsViewTest::class, 'locks')
        );
    }

    /** @return array<string, string> every rendered page of ours this slice's rules reach */
    private static function pages(): array
    {
        $pages = self::destinationPages();
        $pages['Add a job'] = self::call(BackupJobsViewTest::class, 'add');
        $pages['Add a job, no destination'] = self::call(BackupJobsViewTest::class, 'add', []);
        $pages['a job\'s page'] = self::jobPage(['files', 'db']);
        $pages['a job\'s page, databases only'] = self::jobPage(['db']);
        $rows = BackupJobsView::rows([self::job(['files', 'db'])], ['d1' => 'Backup server'], self::call(BackupJobsViewTest::class, 'fixtureResults'), self::call(BackupJobsViewTest::class, 'locks'), [BackupJobsViewTest::class, 'jobUrl'], self::zone(), null, new DateTimeImmutable('2026-11-11T09:00:00Z'));
        $pages['the Jobs list'] = self::call(BackupJobsViewTest::class, 'index', $rows);
        $pages['the Jobs list, empty'] = self::call(BackupJobsViewTest::class, 'index', []);
        $pages['Overview'] = self::call(OverviewPageTest::class, 'render', self::call(OverviewPageTest::class, 'vars'));
        $pages['Overview, nothing set up'] = self::call(OverviewPageTest::class, 'render', self::call(OverviewPageTest::class, 'noJob', []));
        $jobs = ['j1' => ['name' => 'Daily backup', 'sources' => ['files', 'db', 'mail']]];
        foreach (['index', 'files', 'database'] as $name) {
            $case = RestoreViewTest::cases()[$name];
            $pages['restore ' . $name] = RestoreViewTest::render(RestoreViewTest::VIEWS, $case['view'], array_merge($case['vars'], self::call(RestoreViewTest::class, 'withJob', 'j1', true, $jobs)));
        }

        return $pages;
    }

    // ----- (1) the style rules -----

    /** @return array<string, string> the selector of each rule of the style blocks of $file, with its body */
    private static function rules(string $file): array
    {
        preg_match_all('#<style[^>]*>(.*?)</style>#s', (string) file_get_contents(self::VIEWS . $file), $blocks);
        $rules = [];
        foreach ($blocks[1] as $css) {
            preg_match_all('/([^{}]+)\{([^}]*)\}/', (string) preg_replace('#/\*.*?\*/#s', '', $css), $m, PREG_SET_ORDER);
            foreach ($m as $rule) {
                $rules[trim($rule[1])] = trim($rule[2]);
            }
        }

        return $rules;
    }

    public function testTheStyleSetsNoColourOfItsOwnForHintsLabelsOrMainButtons(): void
    {
        $file = (string) file_get_contents(self::VIEWS . 'index/_destination-style.phtml');
        $rules = self::rules('index/_destination-style.phtml');

        // V3: relical-primary and its two colour rules are gone.
        self::assertStringNotContainsString('relical-primary', $file);
        // V4: the helper line keeps its block, its top margin and Plesk's width, and sets no colour; its size is S4-V2's.
        self::assertSame('display: block; margin-top: 4px; max-width: 500px; font-size: 12px;', $rules['.relical-hint'] ?? null);
        self::assertDoesNotMatchRegularExpression('/(^|;)\s*(color|font)\s*:/', $rules['.relical-hint']);
        // V1: the one rule, after the grey label rule, so it wins.
        $grey = strpos($file, "\n.relical-dest-rows .relical-label { width: 216px; flex: none; color: #555; }\n");
        $live = strpos($file, "\n.relical-dest-rows .relical-label-live { color: inherit; }\n");
        self::assertNotFalse($grey);
        self::assertNotFalse($live);
        self::assertGreaterThan($grey, $live);
        // V2: a label stands on the baseline of its row's first control or text.
        self::assertSame('display: flex; align-items: baseline; margin: 8px 0;', $rules['.relical-dest-rows .relical-row'] ?? null);
        // V4a: the result of a button is no longer pushed to the right of it.
        self::assertArrayNotHasKey('.relical-result', $rules);
    }

    public function testNoStylePartialHoldsAColourItDidNotHoldBefore(): void
    {
        foreach (self::COLOURS as $file => $before) {
            $now = [];
            foreach (self::rules($file) as $body) {
                preg_match_all('/#[0-9a-fA-F]{3,8}\b|(?:rgb|hsl)a?\([^)]*\)/', $body, $m);
                foreach ($m[0] as $colour) {
                    $now[] = strtolower($colour);
                }
            }
            $left = $before;
            foreach ($now as $colour) {
                $at = array_search($colour, $left, true);
                self::assertNotFalse($at, $file . ' holds the colour ' . $colour . ' more often than it did at 7959ea5');
                unset($left[$at]);
            }
        }
    }

    // ----- (2) labels -----

    public function testExactlyTheRowsThatCanBeUsedNowHaveALiveLabel(): void
    {
        $destination = self::destinationPages();
        self::assertSame(
            ['live' => ['relical-dest-auth', 'relical-dest-connection', 'relical-dest-key', 'relical-dest-owner'], 'grey' => ['relical-dest-restore-only-row']],
            self::labelRows($destination['Add a destination'])
        );
        self::assertSame(
            ['live' => ['relical-dest-auth', 'relical-dest-key', 'relical-dest-owner'], 'grey' => ['relical-dest-restore-only-row', 'relical-dest-type']],
            self::labelRows($destination['a saved destination'])
        );

        $add = self::labelRows(self::call(BackupJobsViewTest::class, 'add', []));
        self::assertSame(['relical-job-keep', 'relical-job-leave-out-row', 'relical-job-runs', 'relical-job-subscriptions'], $add['live']);
        // Backup type (text), Destination with no destination (text and a link) and the greyed rows of More options.
        foreach (['relical-job-type', 'relical-job-destination-none', 'relical-job-warn-row', 'relical-job-notify-row', 'relical-job-customers-row'] as $grey) {
            self::assertContains($grey, $add['grey'], 'Add a job: ' . $grey . ' stays grey');
        }

        $files = self::labelRows(self::jobPage(['files', 'db']));
        self::assertSame(['relical-job-leave-out-row', 'relical-job-runs'], $files['live'], 'a job\'s page: Run this job, and Leave out while its Log files tick shows');
        self::assertContains('relical-job-saved-keep', $files['grey']);
        $databases = self::labelRows(self::jobPage(['db']));
        self::assertSame(['relical-job-runs'], $databases['live'], 'a job without Website files has no Log files tick');
        self::assertContains('relical-job-leave-out-row', $databases['grey']);
    }

    public function testOnAddAJobLeaveOutsLabelFollowsTheLogFilesTick(): void
    {
        $script = PageMarkup::script(self::call(BackupJobsViewTest::class, 'add'), 'relical-job');
        self::assertStringContainsString(
            "var leaveOutLabel = document.querySelector('#relical-job-leave-out-row .relical-label'); function showLogs() { if (!logsRow) { return; } "
            . "var on = (wholeRadio && wholeRadio.checked) || (files && files.checked); logsRow.style.display = on ? '' : 'none'; "
            . "if (leaveOutLabel) { leaveOutLabel.classList.toggle('relical-label-live', !!on); } }",
            $script
        );
    }

    // ----- (3) helper lines -----

    public function testEveryHelperLineOfEveryPageIsAlsoPlesksHint(): void
    {
        $seen = 0;
        foreach (self::pages() as $page => $html) {
            foreach (self::xpath($html)->query('//*[' . self::hasClass('relical-hint') . ']') as $node) {
                ++$seen;
                self::assertContains('hint', self::classes($node), $page . ': ' . $node->getAttribute('id') . ' "' . trim($node->textContent) . '"');
            }
        }
        self::assertGreaterThan(20, $seen, 'the pages have helper lines');

        // The lines V4 names as results take the class too.
        $pages = self::destinationPages();
        foreach (['relical-host-key', 'relical-test-result'] as $id) {
            self::assertSame(['relical-result', 'relical-hint', 'hint'], self::classes(self::xpath($pages['Add a destination'])->query('//*[@id="' . $id . '"]')->item(0)), $id);
        }
        self::assertSame(['relical-result', 'relical-hint', 'hint'], self::classes(self::xpath($pages['a saved destination'])->query('//*[@id="relical-probe-result"]')->item(0)));
        $add = self::xpath(self::call(BackupJobsViewTest::class, 'add'));
        foreach (['relical-runs-zone', 'relical-next-runs', 'relical-never-runs', 'relical-keep-result'] as $id) {
            self::assertContains('hint', self::classes($add->query('//*[@id="' . $id . '"]')->item(0)), $id);
        }
        self::assertContains('hint', self::classes(self::xpath(self::jobPage(['files', 'db']))->query('//*[@id="relical-runs-j5"]')->item(0)), 'J5');
    }

    /** Also the lines no rendered state draws, and the one the script writes: every class list that names relical-hint names hint. */
    public function testEveryHelperLineInTheViewsSourceIsAlsoPlesksHint(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::VIEWS, \FilesystemIterator::SKIP_DOTS));
        $count = 0;
        foreach ($files as $file) {
            $source = (string) file_get_contents((string) $file);
            preg_match_all('/class(?:Name)?\s*=\s*(["\'])([^"\']*\brelical-hint\b[^"\']*)\1/', $source, $m);
            foreach ($m[2] as $list) {
                ++$count;
                self::assertContains('hint', preg_split('/\s+/', trim($list)), $file . ': ' . $list);
            }
        }
        self::assertGreaterThan(20, $count);
        self::assertStringContainsString("note.className = 'relical-hint hint';", (string) file_get_contents(self::VIEWS . 'index/_destination-tools.phtml'), 'the note under a checked host key');
    }

    // ----- (4) main buttons -----

    public function testTheMainButtonsArePlesksOwnAndTheOthersStayOurs(): void
    {
        $add = self::xpath(self::call(DestinationsViewTest::class, 'render', self::VIEWS . 'index/destinations.phtml', [
            'tabs' => [], 'zone' => '', 'addUrl' => '/add', 'error' => '', 'rows' => [],
        ]));
        self::assertSame('btn action', $add->query('//*[@id="relical-add-destination"]')->item(0)->getAttribute('class'));
        $jobs = self::xpath(self::call(BackupJobsViewTest::class, 'index', []));
        self::assertSame('btn action', $jobs->query('//*[@id="relical-add-job"]')->item(0)->getAttribute('class'));

        $overview = self::xpath(self::call(OverviewPageTest::class, 'render', self::call(OverviewPageTest::class, 'vars')));
        self::assertSame('btn action', $overview->query('//*[@id="relical-run-all"]')->item(0)->getAttribute('class'));
        // Both steps done: their buttons are ordinary ones.
        self::assertSame('relical-button', $overview->query('//*[@id="relical-step-add-destination"]')->item(0)->getAttribute('class'));
        self::assertSame('relical-button', $overview->query('//*[@id="relical-step-add-job"]')->item(0)->getAttribute('class'));
        // Nothing set up: step 1 is the step to take.
        $empty = self::xpath(self::call(OverviewPageTest::class, 'render', self::call(OverviewPageTest::class, 'noJob', [])));
        self::assertSame('btn action', $empty->query('//*[@id="relical-step-add-destination"]')->item(0)->getAttribute('class'));

        foreach (self::pages() as $page => $html) {
            self::assertStringNotContainsString('relical-primary', $html, $page);
        }
        // Ordinary buttons keep relical-button.
        $pages = self::destinationPages();
        foreach (['relical-copy', 'relical-check-host-key', 'relical-test'] as $id) {
            self::assertSame('relical-button', self::xpath($pages['Add a destination'])->query('//*[@id="' . $id . '"]')->item(0)->getAttribute('class'), $id);
        }
        self::assertSame('relical-button', self::xpath($pages['a saved destination'])->query('//*[@id="relical-probe"]')->item(0)->getAttribute('class'));
        $job = self::xpath(self::jobPage(['files', 'db']));
        foreach (['relical-run-now', 'relical-turn-off', 'relical-duplicate'] as $id) {
            self::assertSame('relical-button', $job->query('//*[@id="' . $id . '"]')->item(0)->getAttribute('class'), $id);
        }
        // The toolbars keep a gap after a main button.
        self::assertSame('margin-right: 8px;', self::rules('index/_destination-style.phtml')['.relical-toolbar .btn.action'] ?? null);
    }

    // ----- V4a: a result under its button -----

    public function testEachResultStandsUnderItsButton(): void
    {
        $pages = self::destinationPages();
        $add = $pages['Add a destination'];
        // The host key box holds Check host key and the line of its result (S4-V2: the line stands under the whole Host row).
        self::assertMatchesRegularExpression('#<div id="relical-dest-host-key">\s*<button [^>]*id="relical-check-host-key"[^>]*>Check host key</button>\s*<div id="relical-host-key-line"><span [^>]*id="relical-host-key"#', $add);
        self::assertMatchesRegularExpression('#<button [^>]*id="relical-test"[^>]*>Test connection</button>\s*<span [^>]*id="relical-test-result"[^>]*></span>\s*<span class="relical-hint hint">#', $add);
        $rules = self::rules('index/_destination-style.phtml');
        self::assertSame('display: flex; flex-wrap: wrap; align-items: baseline;', $rules['#dest_host-form-row > .field-value'] ?? null);

        // A saved destination: the result right after Test connection, before Remove, on the line under the toolbar.
        $saved = $pages['a saved destination'];
        $probe = strpos($saved, 'id="relical-probe"');
        $result = strpos($saved, 'id="relical-probe-result"');
        $remove = strpos($saved, 'id="relical-dest-remove"');
        self::assertNotFalse($probe);
        self::assertGreaterThan($probe, $result);
        self::assertGreaterThan($result, $remove);
        self::assertMatchesRegularExpression('#<div class="relical-toolbar" id="relical-dest-toolbar">\s*<button [^>]*id="relical-probe"[^>]*>Test connection</button>\s*<div id="relical-probe-line"><span class="relical-result relical-hint hint" id="relical-probe-result" role="status"></span></div>#', $saved);
        self::assertSame('display: flex; flex-wrap: wrap; align-items: baseline;', $rules['#relical-dest-toolbar'] ?? null);
        self::assertSame('order: 1; flex: 0 0 100%;', $rules['#relical-dest-toolbar > #relical-probe-line'] ?? null);
    }

    // ----- (11) C13: the Last test row after Test connection -----

    public function testTestConnectionOfASavedDestinationAnswersItsTimeInTheFactForm(): void
    {
        $now = new DateTimeImmutable('2026-11-16T12:40:31Z');
        $reply = static fn (int $code, ?array $data, string $stderr = ''): callable => static fn (array $args): array => ['code' => $code, 'data' => $data, 'stdout' => '', 'stderr' => $stderr, 'timed_out' => false];

        self::assertSame(
            ['ok' => true, 'message' => 'Relical wrote, read back and removed a test file in relical on sftp.example.test.', 'time' => '16 Nov 2026 14:40'],
            DestinationsView::check(['op' => 'probe', 'id' => 'd1'], 'admin', $reply(0, ['ok' => true, 'message' => 'Relical wrote, read back and removed a test file in relical on sftp.example.test.']), self::zone(), $now)
        );
        self::assertSame(
            ['ok' => false, 'message' => 'No answer.', 'time' => '16 Nov 2026 12:40'],
            DestinationsView::check(['op' => 'probe', 'id' => 'd1'], 'admin', $reply(0, ['ok' => false, 'message' => 'No answer.']), new DateTimeZone('UTC'), $now),
            'a failed test is kept as the last test too'
        );
        // A test that never ran was not kept: no time.
        self::assertArrayNotHasKey('time', DestinationsView::check(['op' => 'probe', 'id' => 'd1'], 'admin', $reply(2, null, 'refused: no such destination'), self::zone(), $now));
        self::assertArrayNotHasKey('time', DestinationsView::check(['op' => 'probe', 'id' => ''], 'admin', $reply(0, ['ok' => true, 'message' => 'x']), self::zone(), $now));
        // Test connection on Add a destination stores nothing: no time.
        self::assertArrayNotHasKey('time', DestinationsView::check(['op' => 'test', 'type' => 'folder', 'id' => '', 'path' => '/var/backups/relical'], 'admin', $reply(0, ['ok' => true, 'message' => 'x']), self::zone(), $now));
        // The clock is read once test-saved has answered, in the server's zone.
        $view = (string) file_get_contents(__DIR__ . '/../plib/library/Relical/DestinationsView.php');
        self::assertStringContainsString("\$answer['time'] = self::time((\$now ?? new DateTimeImmutable('now'))->format(DATE_ATOM), \$zone ?? new DateTimeZone('UTC'));", $view);
        self::assertStringContainsString('self::SCRIPT_TIMEOUT), self::zone()));', (string) file_get_contents(__DIR__ . '/../plib/controllers/IndexController.php'));
    }

    public function testThePageWritesTheTestIntoTheLastTestRow(): void
    {
        $saved = self::destinationPages()['a saved destination'];
        self::assertMatchesRegularExpression('#<td>Last test</td>\s*<td id="relical-dest-last-test"><span class="relical-pill relical-pill-ok">OK</span> 11 Nov 2026 11:00</td>#', $saved);
        $script = PageMarkup::script($saved, 'relical-dest');
        self::assertStringContainsString(
            "post({ op: 'probe', id: cfg.id }, function (answer) { pill(probeResult, answer.ok === true, answer.message || cfg.words.noAnswer); "
            . "var lastTest = document.getElementById('relical-dest-last-test'); if (lastTest && typeof answer.time === 'string' && answer.time !== '') { pill(lastTest, answer.ok === true, answer.time); "
            . "if (answer.ok !== true && answer.message) { lastTest.appendChild(document.createTextNode(' \\u00b7 ' + answer.message)); } } });",
            $script
        );
        // The browser's clock is never read.
        foreach (['new Date', 'Date.now', 'toLocale'] as $clock) {
            self::assertStringNotContainsString($clock, $script, $clock);
        }
    }

    // ----- S4-V1b: (5) dates in lists -----

    /** The fixed clock of S4-V1b's tests: Monday 16 November 2026, 14:40 in the server's zone. */
    private const V1B_NOW = '2026-11-16T12:40:00Z';

    /** The three list forms against V1B_NOW, each with the UTC time it is made from. */
    private const LIST_TIMES = [
        'today 14:40' => '2026-11-16T12:40:00Z',
        'Fri 13 Nov 14:40' => '2026-11-13T12:40:00Z',
        'Fri 1 Jan 2027 14:40' => '2027-01-01T12:40:00Z',
    ];

    /** The report's `jobs` with one entry for job j1 that last ran at $time, OK, with one good row for example.test. */
    private static function ranAt(string $time, string $job = 'j1'): array
    {
        return ['job' => $job, 'ok' => true, 'failed' => 0, 'last_run' => $time, 'last_success' => $time, 'warning' => '', 'rows' => [
            ['subscription' => 'example.test', 'unit' => 'files', 'ok' => true, 'time' => $time, 'error' => ''],
        ]];
    }

    /** @param list<array<string, mixed>> $entries */
    private static function report(array $entries): array
    {
        return BackupJobsView::results(0, (string) json_encode(['jobs' => $entries]), false);
    }

    private static function v1bNow(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::V1B_NOW);
    }

    public function testEveryListAndTheTileGiveTheListFormAndTheFactsKeepTheFactForm(): void
    {
        $now = self::v1bNow();
        $record = self::job(['files', 'db']);
        $locks = self::call(BackupJobsViewTest::class, 'locks');
        foreach (self::LIST_TIMES as $want => $utc) {
            $results = self::report([self::ranAt($utc)]);
            $jobs = BackupJobsView::rows([$record], ['d1' => 'Backup server'], $results, $locks, [BackupJobsViewTest::class, 'jobUrl'], self::zone(), null, $now);
            self::assertSame($want, $jobs[0]['last_run']['time'], 'the Jobs list\'s Last run');

            $destination = self::call(DestinationsViewTest::class, 'record', 'd1', 'Storage two', false, ['time' => $utc, 'ok' => true, 'message' => 'Connected.']);
            self::assertSame($want, DestinationsView::rows([$destination], static fn (string $id): string => '/' . $id, self::zone(), $now)[0]['test']['time'], 'the Destinations list\'s Last test');

            $subscriptions = Overview::subscriptionRows([['id' => 3, 'name' => 'example.test']], [$record], $results, static fn (int $id): string => '/r/' . $id, self::zone(), $now);
            self::assertSame($want, $subscriptions[0]['last_backup']['time'], 'Overview\'s Last backup');

            $tile = Overview::jobsTile([$record], $results, self::zone(), $now);
            self::assertSame($want, $tile['last_run'], 'the Jobs tile');
            // The facts and the tile's hover title keep the fact form.
            $fact = (new DateTimeImmutable($utc))->setTimezone(self::zone())->format('j M Y H:i');
            self::assertSame($fact, $tile['last_run_full'], 'the tile\'s title');
            self::assertSame($fact, BackupJobsView::facts($record, $results, $locks, self::zone())['status']['time'], 'the job\'s Status');
            self::assertSame($fact, DestinationsView::facts($destination, null, self::zone())['test']['time'], 'the destination\'s Last test');
        }
        self::assertSame('16 Nov 2026 14:40', BackupJobsView::facts($record, self::report([self::ranAt('2026-11-16T12:40:00Z')]), $locks, self::zone())['status']['time']);
        self::assertSame('16 Nov 2026 14:40', DestinationsView::facts(self::call(DestinationsViewTest::class, 'record', 'd1', 'Storage two', false, ['time' => '2026-11-16T12:40:00Z', 'ok' => true, 'message' => 'Connected.']), null, self::zone())['test']['time']);
        // A Failed or Warning Last run takes the same form.
        $failed = self::ranAt('2026-11-13T12:40:00Z');
        $failed['ok'] = false;
        $failed['rows'][0]['ok'] = false;
        $failed['rows'][0]['error'] = 'restic backup: exit 1';
        $row = BackupJobsView::rows([$record], [], self::report([$failed]), $locks, [BackupJobsViewTest::class, 'jobUrl'], self::zone(), null, $now)[0]['last_run'];
        self::assertSame(['Failed', 'Fri 13 Nov 14:40'], [$row['word'], $row['time']]);
        $failedRow = Overview::subscriptionRows([['id' => 3, 'name' => 'example.test']], [$record], self::report([$failed]), static fn (int $id): string => '/r/' . $id, self::zone(), $now)[0]['last_backup'];
        self::assertSame(['Failed', 'Fri 13 Nov 14:40'], [$failedRow['word'], $failedRow['time']]);
    }

    public function testTheJobsListWithoutAClockStillGivesLastRunInTheListForm(): void
    {
        // rows() takes the current time when no clock is given, so a
        // caller that leaves $now out never gets the fact form in a list.
        $row = BackupJobsView::rows([self::job(['files', 'db'])], [], self::report([self::ranAt('2020-11-13T12:40:00Z')]), self::call(BackupJobsViewTest::class, 'locks'), [BackupJobsViewTest::class, 'jobUrl'], self::zone())[0]['last_run'];
        self::assertSame(['OK', 'Fri 13 Nov 2020 14:40'], [$row['word'], $row['time']]);
    }

    // ----- S4-V1b: (5) and (6) lists that keep their parts together -----

    /** @return array<string, string> the three lists, each with a row, as their pages draw them */
    private static function lists(): array
    {
        $now = self::v1bNow();
        $record = self::job(['files', 'db']);
        $results = self::report([self::ranAt('2026-11-13T12:40:00Z')]);
        $rows = BackupJobsView::rows([$record], ['d1' => 'Backup server'], $results, self::call(BackupJobsViewTest::class, 'locks'), [BackupJobsViewTest::class, 'jobUrl'], self::zone(), null, $now);
        $destination = self::call(DestinationsViewTest::class, 'record', 'd1', 'Storage two', false, ['time' => '2026-11-13T12:40:00Z', 'ok' => true, 'message' => 'Connected.']);
        $overview = self::call(OverviewPageTest::class, 'vars', [
            'rows' => Overview::subscriptionRows([['id' => 3, 'name' => 'example.test']], [$record], $results, static fn (int $id): string => '/r/' . $id, self::zone(), $now),
        ]);

        return [
            'jobs' => self::call(BackupJobsViewTest::class, 'index', $rows),
            'destinations' => self::call(DestinationsViewTest::class, 'render', self::VIEWS . 'index/destinations.phtml', [
                'tabs' => [], 'zone' => '', 'addUrl' => '/add', 'error' => '',
                'rows' => DestinationsView::rows([$destination], static fn (string $id): string => '/' . $id, self::zone(), $now),
            ]),
            'overview' => self::call(OverviewPageTest::class, 'render', $overview),
        ];
    }

    public function testEachListScrollsInItsOwnBoxAndKeepsItsPartsTogether(): void
    {
        $lists = self::lists();
        $ids = ['jobs' => 'relical-jobs-table', 'destinations' => 'relical-destinations-table', 'overview' => 'relical-subscriptions-table'];
        foreach ($ids as $page => $id) {
            $x = self::xpath($lists[$page]);
            $table = $x->query('//table[@id="' . $id . '"]')->item(0);
            self::assertInstanceOf(DOMElement::class, $table, $page);
            self::assertSame(['relical-table'], self::classes($table), $page . ': the list keeps its class');
            $box = $table->parentNode;
            self::assertInstanceOf(DOMElement::class, $box);
            self::assertSame(['relical-list'], self::classes($box), $page . ': the table stands in its own box');
        }
        $rules = self::rules('index/_destination-style.phtml');
        // V6b: the box scrolls sideways, never the page; V6: the list takes the page's width.
        self::assertSame('overflow-x: auto; margin: 6px 0 12px;', $rules['.relical-list'] ?? null);
        self::assertSame('width: 100%; margin: 0;', $rules['.relical-list > .relical-table'] ?? null);
        // V6: a name, a date with its time, a number with its unit and a pill never break inside.
        self::assertSame('white-space: nowrap;', $rules['.relical-list .relical-nowrap, .relical-list .relical-pill'] ?? null);

        // The Jobs list: Name and Destination whole; Keeps breaks only after " ·", which stays with the part before it (X5); Last run's pill with its time; Next run whole.
        $jobs = $lists['jobs'];
        self::assertStringContainsString('<td class="relical-nowrap"><a href="/jobs/edit?id=j1">Website backup</a></td>', $jobs);
        self::assertStringContainsString('<td class="relical-nowrap">Backup server</td>', $jobs);
        self::assertStringContainsString('<td><span class="relical-nowrap">14 days ·</span> <span class="relical-nowrap">8 weeks ·</span> <span class="relical-nowrap">12 months</span></td>', $jobs);
        self::assertStringContainsString('<td class="relical-list-last-run"><span class="relical-nowrap"><span class="relical-pill relical-pill-ok">OK</span> Fri 13 Nov 14:40</span></td>', $jobs);
        self::assertMatchesRegularExpression('#<td class="relical-list-next-run relical-nowrap">[^<]*</td>\s*</tr>#', $jobs);
        // V6a: Last run and Next run each have a width of their own (S4-V2).
        self::assertStringContainsString('<th>Runs</th><th>Keeps</th><th class="relical-list-last-run">Last run</th><th class="relical-list-next-run">Next run</th>', $jobs);

        // The Destinations list: Name whole, the pill with its time.
        $destinations = $lists['destinations'];
        self::assertStringContainsString('<td class="relical-nowrap"><a href="/d1">Storage two</a></td>', $destinations);
        self::assertStringContainsString('<td><span class="relical-nowrap"><span class="relical-pill relical-pill-ok">OK</span> Fri 13 Nov 14:40</span></td>', $destinations);

        // Overview's Subscriptions: the name and the Jobs whole, the pill with its time.
        $overview = $lists['overview'];
        self::assertStringContainsString('<td class="relical-nowrap">example.test</td>', $overview);
        self::assertStringContainsString('<td><span class="relical-nowrap"><span class="relical-pill relical-pill-ok">OK</span> Fri 13 Nov 14:40</span></td>', $overview);
        self::assertStringContainsString('<td class="relical-nowrap">Website backup</td>', $overview);
    }

    public function testAKeepsCellOfOnePartIsOneGroup(): void
    {
        $record = self::job(['files', 'db']);
        $record['keep'] = ['hourly' => 0, 'daily' => 0, 'weekly' => 0, 'monthly' => 0, 'yearly' => 0, 'last' => 0, 'everything' => true];
        $rows = BackupJobsView::rows([$record], [], self::report([]), self::call(BackupJobsViewTest::class, 'locks'), [BackupJobsViewTest::class, 'jobUrl'], self::zone(), null, self::v1bNow());
        self::assertStringContainsString('<td><span class="relical-nowrap">Every backup</span></td>', self::call(BackupJobsViewTest::class, 'index', $rows));
    }

    // ----- S4-V1b: (6) Overview's steps -----

    public function testOverviewsStepsShareOneSetOfColumnsAndStep3SaysNotAvailableYetOnce(): void
    {
        foreach (['both steps done' => self::call(OverviewPageTest::class, 'vars'), 'nothing set up' => self::call(OverviewPageTest::class, 'noJob', [])] as $state => $vars) {
            $html = self::call(OverviewPageTest::class, 'render', $vars);
            $x = self::xpath($html);
            $step3 = $x->query('//*[@id="relical-step-recovery"]')->item(0);
            self::assertInstanceOf(DOMElement::class, $step3);
            self::assertSame(1, substr_count($step3->textContent, NotAvailable::NOTE), $state . ': step 3 says "Not available yet" once');
            self::assertSame(1, $x->query('.//*[' . self::hasClass('relical-pill') . ' and normalize-space()="Not available yet"]', $step3)->length, $state . ': the pill stays');
            self::assertSame(0, $x->query('.//*[' . self::hasClass(NotAvailable::NOTE_CLASS) . ']', $step3)->length, $state . ': no grey note');
            self::assertSame('Set up recovery', $x->query('//*[@id="relical-step-recovery-button"]')->item(0)->textContent);
            self::assertSame(1, $x->query('//hr[' . self::hasClass('relical-rule') . ']')->length, $state . ': one rule');
            // Every step has its four cells in the same order: number, text, button, pill.
            foreach ($x->query('//*[' . self::hasClass('relical-step') . ']') as $step) {
                $cells = [];
                foreach ($step->childNodes as $child) {
                    if ($child instanceof DOMElement) {
                        $cells[] = self::classes($child)[0] ?? '';
                    }
                }
                self::assertSame(['relical-step-number', 'relical-step-main', 'relical-step-action', 'relical-step-state'], $cells, $state . ': ' . $step->getAttribute('id'));
            }
        }
        $rules = self::rules('index/index.phtml');
        // V10: one grid on the block; each step takes its columns (subgrid), with fixed columns where subgrid is not known.
        self::assertSame('max-width: 900px; margin: 0 0 20px; display: grid; grid-template-columns: 24px minmax(0, 1fr) auto auto; column-gap: 14px;', $rules['#relical-setup'] ?? null);
        self::assertSame('grid-column: 1 / -1;', $rules['#relical-setup > *'] ?? null);
        self::assertSame('display: grid; grid-template-columns: 24px minmax(0, 1fr) 11em 9em; grid-template-columns: subgrid; column-gap: 14px; align-items: center; padding: 10px 0; border-bottom: 1px solid #ececec;', $rules['#relical-setup > .relical-step'] ?? null);
        // The number stands at the top of its step; button and pill on the row's centre line (align-items: center).
        self::assertStringStartsWith('align-self: start;', $rules['.relical-step-number'] ?? '');
        self::assertSame('text-align: right;', $rules['.relical-step-state'] ?? null);
        // The last step draws no line of its own: the rule under it is the one line.
        self::assertSame('border-bottom: 0;', $rules['#relical-setup > .relical-step:last-of-type'] ?? null);
        self::assertArrayNotHasKey('.relical-step', $rules, 'the flex row of slice 3 is gone');
    }

    public function testADisabledButtonWithAnEmptyNotePrintsNoNote(): void
    {
        self::assertSame('<span class="relical-button" aria-disabled="true" id="x">Set up recovery</span>', NotAvailable::button('Set up recovery', 'x', ''));
        self::assertSame('<span class="relical-greyed"><span class="relical-button" aria-disabled="true" id="x">Add a job</span> <span class="relical-not-available">Add a destination first</span></span>', NotAvailable::button('Add a job', 'x', 'Add a destination first'));
        self::assertSame('<span class="relical-greyed"><span class="relical-button" aria-disabled="true" id="x">Recover a lost server</span> <span class="relical-not-available">Not available yet</span></span>', NotAvailable::button('Recover a lost server', 'x'));
        $steps = Overview::setupSteps([], [], self::zone());
        self::assertSame(['', 'Add a destination first', ''], array_column($steps, 'note'));
        self::assertSame(NotAvailable::NOTE, $steps[2]['pill']);
    }

    // ----- S4-V1b: (8) a job that is off on Overview -----

    public function testOverviewNamesAJobThatIsOff(): void
    {
        $now = self::v1bNow();
        $on = self::job(['files', 'db']);
        $off = BackupJobRules::create('j2', BackupJobRules::values([
            'name' => 'Big sites', 'sources' => ['files'], 'leave_out_logs' => true, 'destination' => 'd1', 'runs' => BackupJobRules::DEFAULT_RUNS, 'keep' => BackupJobRules::DEFAULT_KEEP,
        ], ['d1']), 'admin', '2026-11-11T09:00:00Z');
        $off['enabled'] = false;
        $results = self::report([self::ranAt('2026-11-16T10:00:00Z'), self::ranAt('2026-11-16T11:00:00Z', 'j2')]);
        $destination = self::call(DestinationsViewTest::class, 'record', 'd1', 'Storage two', false, null);

        // The tile: an off job still counts by its last run; the notes add "1 off" after the others.
        $tile = Overview::jobsTile([$on, $off], $results, self::zone(), $now);
        self::assertSame('2 OK · 0 failed', $tile['line']);
        self::assertSame(['1 off'], $tile['notes']);
        $warned = self::ranAt('2026-11-01T01:00:00Z', 'j2');
        $warned['warning'] = 'the newest good backup (2026-11-01T01:00:00Z) is older than 48 hours';
        $both = Overview::jobsTile([$on, $off], self::report([self::ranAt('2026-11-16T10:00:00Z'), $warned]), self::zone(), $now, ['j1']);
        self::assertSame(['1 warning', '1 running', '1 off'], $both['notes'], 'after the warnings and running notes');
        $off2 = $off;
        $off2['id'] = 'j3';
        self::assertSame(['2 off'], Overview::jobsTile([$on, $off, $off2], $results, self::zone(), $now)['notes']);
        self::assertSame([], Overview::jobsTile([$on], $results, self::zone(), $now)['notes'], 'no job off, no note');

        // Step 2's grey line.
        self::assertSame('2 jobs, 1 off', Overview::setupSteps([$destination], [$on, $off], self::zone())[1]['done']);
        self::assertSame('Big sites, off', Overview::setupSteps([$destination], [$off], self::zone())[1]['done']);
        self::assertSame('Website backup', Overview::setupSteps([$destination], [$on], self::zone())[1]['done']);
        self::assertSame('2 jobs', Overview::setupSteps([$destination], [$on, $on], self::zone())[1]['done']);

        // The Subscriptions table's Jobs column.
        $rows = Overview::subscriptionRows([['id' => 3, 'name' => 'example.test']], [$on, $off], $results, static fn (int $id): string => '/r/' . $id, self::zone(), $now);
        self::assertSame('Big sites, off, Website backup', $rows[0]['jobs']);
        self::assertSame('Big sites, off', Overview::subscriptionRows([['id' => 3, 'name' => 'example.test']], [$off], $results, static fn (int $id): string => '/r/' . $id, self::zone(), $now)[0]['jobs']);
        $third = self::job(['db']);
        $third['id'] = 'j4';
        self::assertSame('3 jobs, 1 off', Overview::subscriptionRows([['id' => 3, 'name' => 'example.test']], [$on, $off, $third], $results, static fn (int $id): string => '/r/' . $id, self::zone(), $now)[0]['jobs']);

        // The page shows them.
        $html = self::call(OverviewPageTest::class, 'render', self::call(OverviewPageTest::class, 'vars', [
            'steps' => Overview::setupSteps([$destination], [$on, $off], self::zone()),
            'tile' => $tile,
            'rows' => $rows,
        ]));
        self::assertStringContainsString('<div class="relical-muted" id="relical-step-jobs-done">2 jobs, 1 off</div>', $html);
        self::assertStringContainsString('<div class="relical-tile-note">1 off · last run', $html);
        self::assertStringContainsString('<td class="relical-nowrap">Big sites, off, Website backup</td>', $html);
    }

    // ----- S4-V1b: (10) messages with a full stop -----

    public function testTheMessagesEndWithAFullStop(): void
    {
        self::assertSame('Job Website backup saved.', BackupJobsView::saved('Website backup'));
        self::assertSame(['level' => 'info', 'message' => 'Job Website backup saved.'], BackupJobsView::added('Website backup', null), 'J1');
        self::assertSame(
            ['level' => 'info', 'message' => 'Job Website backup saved. Website backup started. This page shows when it has finished.'],
            BackupJobsView::added('Website backup', ['level' => 'info', 'message' => 'Website backup started. This page shows when it has finished.', 'started' => true]),
            'J2, unchanged'
        );
        self::assertSame(
            ['level' => 'error', 'message' => 'Job Website backup saved. Website backup could not be started: the jobs timer is missing.'],
            BackupJobsView::added('Website backup', ['level' => 'error', 'message' => 'Website backup could not be started: the jobs timer is missing.', 'started' => false]),
            'J3, unchanged'
        );
        self::assertSame('Destination Storage two saved; test OK.', DestinationsView::saved('Storage two', true), 'D1');
        self::assertSame('Destination saved; test OK.', DestinationsView::saved('Storage two', false), 'D2');
        self::assertSame('Back up must be the whole subscription or only these parts.', BackupJobsView::BACK_UP_BAD);
        // A refused Back up says it once, with one stop.
        $outcome = BackupJobsView::saveNew(
            self::call(BackupJobsViewTest::class, 'post', BackupJobsView::addFields(['d1' => 'Backup server']), ['job_name' => 'Daily backup', 'job_back_up' => 'everything']),
            ['d1'],
            'admin',
            static fn (array $args): array => throw new \LogicException('nothing is sent')
        );
        self::assertSame('Back up must be the whole subscription or only these parts.', $outcome['message']);
    }

    // ----- S4-V1c: (7) a job that is off -----

    /** The three slots of BackupJobsViewTest's next-runs stand-in, in the list form. */
    private const SLOTS = 'Fri 13 Nov 01:00 · Sat 14 Nov 01:00 · Sun 15 Nov 01:00';

    public function testAJobThatIsOffGivesItsNextRunsOnceItIsTurnedOn(): void
    {
        self::assertSame('Next runs once it is turned on: %s.', BackupJobsView::NEXT_RUNS_OFF);
        self::assertSame('Next runs: %s.', BackupJobsView::NEXT_RUNS);
        $results = self::call(BackupJobsViewTest::class, 'fixtureResults');
        $locks = self::call(BackupJobsViewTest::class, 'locks');
        $on = self::job(['files', 'db']);
        $off = array_merge($on, ['enabled' => false]);

        $offPage = self::call(BackupJobsViewTest::class, 'edit', $off, $results, $locks);
        self::assertStringContainsString('<span class="relical-hint hint" id="relical-next-runs" aria-live="polite">Next runs once it is turned on: ' . self::SLOTS . '.</span>', $offPage);
        self::assertStringContainsString('<tr><td>Next run</td><td>–</td></tr>', $offPage, 'the fact stays the dash, one mark for none (SCREENS-4 X2)');
        $onPage = self::call(BackupJobsViewTest::class, 'edit', $on, $results, $locks);
        self::assertStringContainsString('<span class="relical-hint hint" id="relical-next-runs" aria-live="polite">Next runs: ' . self::SLOTS . '.</span>', $onPage);
        self::assertStringNotContainsString('once it is turned on', $onPage);

        // jobs/next-runs on the page of a job that is off: the job's own record says it is off.
        $cli = static function (array $args): array {
            $data = ['slots' => ['2026-11-13T01:00:00Z', '2026-11-14T01:00:00Z', '2026-11-15T01:00:00Z'], 'slots_local' => ['2026-11-13T01:00:00+00:00', '2026-11-14T01:00:00+00:00', '2026-11-15T01:00:00+00:00'], 'kept' => 29, 'oldest_hours' => 7608];

            return ['code' => 0, 'data' => $data, 'stdout' => (string) json_encode($data), 'stderr' => '', 'timed_out' => false];
        };
        $values = array_merge(array_column(BackupJobsView::jobFields($off), 'value', 'name'), ['job_id' => 'j1', 'seq' => '3']);
        $post = static fn (string $element): mixed => $values[$element] ?? null;
        $now = new DateTimeImmutable('2026-11-12T10:20:00Z');
        self::assertSame('Next runs once it is turned on: ' . self::SLOTS . '.', BackupJobsView::nextRuns(true, $post, static fn (string $id): array => $off, $cli, $now)['next_runs']);
        self::assertSame('Next runs: ' . self::SLOTS . '.', BackupJobsView::nextRuns(true, $post, static fn (string $id): array => $on, $cli, $now)['next_runs']);
        // The controller draws the page of a job that is off with the same words.
        self::assertStringContainsString("BackupJobsView::forecast([\$form, 'getValue'], (array) \$record['keep'], self::nextRunsCli(), new DateTimeImmutable('now'), \$record['enabled'] !== true)", (string) file_get_contents(__DIR__ . '/../plib/controllers/JobsController.php'));
    }

    // ----- S4-V1c: V12 the facts on the label column -----

    public function testTheFactsAboveAFormStandOnTheLabelColumn(): void
    {
        self::assertSame('color: #777; width: 216px; box-sizing: border-box; padding-right: 16px;', self::rules('index/_destination-style.phtml')['.relical-facts td:first-child'] ?? null);
        $saved = self::destinationPages()['a saved destination'];
        self::assertStringContainsString('<table class="relical-table relical-facts">', $saved);
        self::assertStringContainsString('<table class="relical-table relical-facts" id="relical-job-facts">', self::jobPage(['files', 'db']));
    }

    // ----- S4-V1c: (9) the restore pages' job row -----

    public function testTheRestorePagesNameTheJobInOneSentence(): void
    {
        $one = ['j1' => ['name' => 'Website <backup>', 'sources' => ['files', 'db']]];
        $two = $one + ['j2' => ['name' => 'Site archive', 'sources' => ['files', 'db']]];
        $case = RestoreViewTest::cases()['index'];

        // One job choice: no "Job:" line; the paragraph names the job.
        $html = RestoreViewTest::render(RestoreViewTest::VIEWS, 'index', array_merge($case['vars'], self::call(RestoreViewTest::class, 'withJob', 'j1', false, $one)));
        self::assertStringNotContainsString('Job:', $html);
        self::assertStringNotContainsString('<form', $html);
        self::assertStringNotContainsString('relical-restore-job', $html, 'no row and no style of the row');
        self::assertSame(1, substr_count($html, 'These are the backups of the job <strong>Website &lt;backup&gt;</strong>.'));

        // Two choices: the select and Show on one line, at one height, the paragraph's usual gap under the row.
        $html = RestoreViewTest::render(RestoreViewTest::VIEWS, 'index', array_merge($case['vars'], self::call(RestoreViewTest::class, 'withJob', 'j2', false, $two)));
        self::assertMatchesRegularExpression('#<form method="get" action="[^"]*" id="relical-restore-job">\s*<input type="hidden" name="dom_id" value="17">\s*<label for="relical-job">Job</label>\s*<select id="relical-job" name="job">#', $html);
        self::assertStringContainsString('<button type="submit" class="relical-button">Show</button>', $html);
        preg_match_all('#<style[^>]*>(.*?)</style>#s', $html, $styles);
        $rules = [];
        foreach ($styles[1] as $css) {
            preg_match_all('/([^{}]+)\{([^}]*)\}/', $css, $m, PREG_SET_ORDER);
            foreach ($m as $rule) {
                $rules[trim($rule[1])] = trim($rule[2]);
            }
        }
        self::assertSame('display: flex; flex-wrap: wrap; align-items: stretch; gap: 8px; margin: 0 0 1em;', $rules['#relical-restore-job'] ?? null);
        self::assertSame('align-self: center;', $rules['#relical-restore-job > label'] ?? null);
        self::assertSame('padding-top: 0; padding-bottom: 0;', $rules['#relical-restore-job > .relical-button'] ?? null);
        // The shared style of the 0.3.0 and customer pages is not changed (their goldens hold it).
        self::assertStringNotContainsString('relical-restore-job', (string) file_get_contents(self::VIEWS . 'restore/_style.phtml'));

        // The files and database pages: the job in the sentence of the mail page.
        foreach (['files' => 'relical-files-job', 'database' => 'relical-database-job'] as $name => $id) {
            $page = RestoreViewTest::cases()[$name];
            $html = RestoreViewTest::render(RestoreViewTest::VIEWS, $page['view'], array_merge($page['vars'], self::call(RestoreViewTest::class, 'withJob', 'j1', false, $one)));
            self::assertStringContainsString('<p id="' . $id . '">These are the backups of the job <strong>Website &lt;backup&gt;</strong>.</p>', $html, $name);
            self::assertStringNotContainsString('Job:', $html, $name);
        }
    }

    // ----- S4-V1c: V9, C15, C16 phrases that stay together -----

    public function testThePhrasesOfRunThisJobStayTogether(): void
    {
        self::assertSame(
            [['job_runs_every'], ['job_runs_hours', 'job_runs_minute'], ['job_runs_weekday'], ['job_runs_month_day'], ['job_runs_at_hour', 'job_runs_at_minute']],
            BackupJobsView::runsScript()['groups']
        );
        // Every field of the row is in exactly one phrase.
        self::assertEqualsCanonicalizing(BackupJobsView::RUNS_ELEMENTS, array_merge(...BackupJobsView::runsScript()['groups']));
        $rules = self::rules('jobs/_style.phtml');
        self::assertSame('display: inline-flex; flex-wrap: wrap; align-items: baseline; gap: 4px 8px; max-width: 100%; white-space: nowrap;', $rules['#relical-runs-fields > .relical-phrase'] ?? null);
        self::assertSame('display: none;', $rules['#relical-runs-fields > .relical-phrase[hidden]'] ?? null);
        // A field error inside a phrase takes a line of its own under it and wraps as text does.
        self::assertSame('order: 9; flex: 0 0 100%; white-space: normal;', $rules['#relical-runs-fields .field-errors'] ?? null);
        foreach (['add' => self::call(BackupJobsViewTest::class, 'add'), 'a job\'s page' => self::jobPage(['files', 'db'])] as $page => $html) {
            $script = PageMarkup::script($html, 'relical-runs');
            self::assertStringContainsString(
                "cfg.groups.forEach(function (names) { var group = document.createElement('span'); group.className = 'relical-phrase'; "
                . "names.forEach(function (name) { var row = rowOf(name); if (row) { rows[name] = row; group.appendChild(row); } }); "
                . "groups.push({node: group, names: names}); if (fields) { fields.appendChild(group); } });",
                $script,
                $page
            );
            // A phrase whose fields the choice does not show takes no place in the row.
            self::assertStringContainsString(
                "groups.forEach(function (group) { group.node.hidden = !group.names.some(function (name) { return name === cfg.every || shown.indexOf(name) >= 0; }); });",
                $script,
                $page
            );
        }
    }

    public function testTheCountAndShowThemStandOnTheRadiosLine(): void
    {
        $html = self::call(BackupJobsViewTest::class, 'add');
        // SCREENS-4 3a, 3b (S4-E4b): the built count, then " · " and a live Show them.
        self::assertStringContainsString(
            '<span class="relical-count-line relical-hint hint" id="relical-job-count-line"><span class="relical-count" id="relical-job-count">334 subscriptions</span><span class="relical-count-sep"> · </span>'
            . '<button type="button" class="relical-show-them" id="relical-job-show-them" aria-expanded="false" aria-controls="relical-job-list-server">Show them</button></span>',
            $html
        );
        // The helper stays under the radio, after the line.
        self::assertMatchesRegularExpression('#id="relical-job-count-line">.*?</button></span>\s*<div class="relical-sub-option" id="relical-job-covers-server">\s*<span class="relical-hint hint" id="relical-job-help-server">Every subscription\. New ones are included as they are created\.</span>#s', $html);
        // A count that cannot be read: no count and no Show them (3b).
        self::assertStringContainsString(
            '<span class="relical-count-line relical-hint hint" id="relical-job-count-line"><span class="relical-count" id="relical-job-count"></span><span class="relical-count-sep" hidden> · </span>'
            . '<button type="button" class="relical-show-them" id="relical-job-show-them" aria-expanded="false" aria-controls="relical-job-list-server" hidden>Show them</button></span>',
            self::call(BackupJobsViewTest::class, 'add', ['d1' => 'Backup server'], [], null)
        );
        // The script puts each choice's line after its radio's label.
        self::assertStringContainsString(
            "var label = box ? box.querySelector('label') : null; var line = byId(ids.kinds[kind].line); "
            . "if (label && line && label.parentNode) { label.parentNode.insertBefore(line, label.nextSibling); }",
            PageMarkup::script($html, 'relical-job-subscriptions')
        );
        self::assertSame('relical-job-count-line', PageMarkup::config($html, 'relical-job-subscriptions')['ids']['kinds']['server']['line']);
        $rules = self::rules('jobs/_style.phtml');
        self::assertSame('display: inline; margin: 0 0 0 8px; white-space: nowrap;', $rules['#relical-job-count-line'] ?? null);
        // C16: the Log files tick stands at the field column; the Keep boxes keep the indent of a box under a radio.
        self::assertSame('margin: 2px 0 6px;', $rules['#relical-job-logs'] ?? null);
        self::assertSame('margin: 2px 0 6px 24px;', $rules['#relical-keep-table'] ?? null);
        self::assertArrayNotHasKey('#relical-keep-table, #relical-job-logs', $rules);
    }

    // ----- S4-V1c: (12) a refusal said once and gone when its field changes -----

    /** @return array<string, string> the four forms of ours */
    private static function forms(): array
    {
        $pages = self::destinationPages();

        return [
            'Add a destination' => $pages['Add a destination'],
            'a saved destination' => $pages['a saved destination'],
            'Add a job' => self::call(BackupJobsViewTest::class, 'add'),
            'a job\'s page' => self::jobPage(['files', 'db']),
        ];
    }

    public function testEveryFormTakesAFieldsRefusalAwayWhenTheFieldChanges(): void
    {
        $keep = array_merge(['job_keep_mode'], array_values(BackupJobsView::KEEP_ELEMENTS));
        self::assertSame($keep, BackupJobsView::keepFields());
        foreach (self::forms() as $page => $html) {
            // Once on the page, after the form, so the fields exist when it runs.
            self::assertSame(1, substr_count($html, 'id="relical-refusals"'), $page);
            self::assertGreaterThan(strrpos($html, '</form>'), strpos($html, 'id="relical-refusals"'), $page);
            self::assertSame([], PageMarkup::scriptsBeforeForm($html), $page);
            self::assertSame($page === 'Add a job' ? [$keep] : [], PageMarkup::config($html, 'relical-refusals')['together'], $page);
            $script = PageMarkup::script($html, 'relical-refusals');
            self::assertStringContainsString(
                "function clearRefusal(row) { if (!row) { return; } Array.prototype.forEach.call(row.querySelectorAll('.field-errors'), function (span) { if (span.closest('.form-row') !== row) { return; } span.innerHTML = ''; span.style.display = 'none'; }); row.classList.remove('error'); }",
                $script,
                $page
            );
            self::assertStringContainsString(
                "function changed(event) { var field = event.target; if (!field || !field.name) { return; } var name = field.name.replace(/\[\]$/, ''); clearRefusal(rowOf(field)); "
                . "cfg.together.forEach(function (names) { if (names.indexOf(name) < 0) { return; } names.forEach(function (other) { clearRefusal(rowOf(document.querySelector('[name=\"' + other + '\"], [name=\"' + other + '[]\"]'))); }); }); } "
                . "document.addEventListener('input', changed, true); document.addEventListener('change', changed, true);",
                $script,
                $page
            );
        }
    }

    public function testTheLineUnderKeepIsEmptyWhileAKeepFieldIsRefused(): void
    {
        // The page script: the line is emptied while a Keep field carries a field error, and the answer is not written then.
        $script = PageMarkup::script(self::call(BackupJobsViewTest::class, 'add'), 'relical-runs');
        self::assertStringContainsString(
            "function keepRefused() { return cfg.keep.some(function (name) { var input = document.querySelector('[name=\"' + name + '\"]'); var row = input && input.closest ? input.closest('.form-row') : null; "
            . "if (!row) { return false; } if (row.classList.contains('error')) { return true; } return Array.prototype.some.call(row.querySelectorAll('.field-errors'), function (span) { return span.closest('.form-row') === row && span.style.display !== 'none' && span.textContent.trim() !== ''; }); }); }",
            $script
        );
        self::assertStringContainsString("if (result) { result.textContent = keepRefused() ? '' : answer.result; }", $script);
        self::assertStringContainsString(
            "function quiet() { var result = document.getElementById(cfg.lines.result); if (result && result.textContent !== '' && keepRefused()) { result.textContent = ''; } } "
            . "var keepRow = document.getElementById(cfg.keepRow); if (keepRow && window.MutationObserver) { new MutationObserver(quiet).observe(keepRow, {attributes: true, attributeFilter: ['class', 'style'], childList: true, characterData: true, subtree: true}); } quiet();",
            $script
        );
        self::assertSame(BackupJobsView::keepFields(), BackupJobsView::runsScript()['keep']);
        self::assertSame('relical-job-keep', BackupJobsView::runsScript()['keepRow']);

        // The page drawn after a refused save: no line under Keep while a Keep field is refused.
        $forecast = ['ok' => true, 'next_runs' => 'Next runs: x.', 'result' => BackupJobRules::KEEP_ZERO];
        self::assertSame(['ok' => true, 'next_runs' => 'Next runs: x.', 'result' => ''], BackupJobsView::keepSaidOnce($forecast, static fn (string $element): bool => $element === 'job_keep_yearly'));
        self::assertSame(['ok' => true, 'next_runs' => 'Next runs: x.', 'result' => ''], BackupJobsView::keepSaidOnce($forecast, static fn (string $element): bool => $element === 'job_keep_mode'));
        self::assertSame($forecast, BackupJobsView::keepSaidOnce($forecast, static fn (string $element): bool => $element === 'job_name'), 'a refusal elsewhere leaves the line');
        self::assertStringContainsString(
            "\$forecast = BackupJobsView::keepSaidOnce(\$forecast, static fn (string \$element): bool => \$form->getElement(\$element) !== null && \$form->getElement(\$element)->hasErrors());",
            (string) file_get_contents(__DIR__ . '/../plib/controllers/JobsController.php')
        );
    }

    // ----- S4-V2: the corrections after the look at the held lab (17 November 2026) -----

    /** (1) V4: every helper line of ours is 12 px, the size of Plesk's span.hint in a .form-row, wherever it stands. */
    public function testEveryHelperLineIsTwelvePixelsWhereverItStands(): void
    {
        $rules = self::rules('index/_destination-style.phtml');
        self::assertSame('display: block; margin-top: 4px; max-width: 500px; font-size: 12px;', $rules['.relical-hint'] ?? null);
        // No other rule of ours changes a helper line's size.
        foreach (array_keys(self::COLOURS) as $file) {
            foreach (self::rules($file) as $selector => $body) {
                if ($selector !== '.relical-hint' && str_contains($selector, 'relical-hint')) {
                    self::assertDoesNotMatchRegularExpression('/(^|;)\s*(font-size|font)\s*:/', $body, $file . ': ' . $selector);
                }
            }
        }
        // Each page with helper lines carries the rule.
        $pages = self::destinationPages();
        $pages['Add a job'] = self::call(BackupJobsViewTest::class, 'add');
        $pages['a job\'s page'] = self::jobPage(['files', 'db']);
        foreach ($pages as $page => $html) {
            self::assertGreaterThan(0, self::xpath($html)->query('//*[' . self::hasClass('relical-hint') . ']')->length, $page);
            self::assertStringContainsString("\n.relical-hint { display: block; margin-top: 4px; max-width: 500px; font-size: 12px; }\n", $html, $page);
        }
    }

    /** (2) V3: a main button of our own markup outside a Plesk form is as tall as an ordinary button of ours beside it. */
    public function testMainButtonsOutsideAFormAreAsTallAsTheOrdinaryOnes(): void
    {
        $selector = '.relical-toolbar .btn.action, .relical-step-action .btn.action';
        $rules = self::rules('index/_destination-style.phtml');
        // .relical-button: padding 6px 12px inside a 1 px border, font: inherit (34 px at 14 px).
        // Plesk's btn has no border, so the border's pixel goes into the padding: the same outer box.
        self::assertSame('padding: 6px 12px; border: 1px solid #c0c0c0; background: #fafafa; border-radius: 4px; text-decoration: none; color: #333; cursor: pointer; font: inherit;', preg_replace('/^display: inline-block; /', '', $rules['.relical-button'] ?? ''));
        self::assertSame('padding: 7px 13px; font: inherit; vertical-align: baseline;', $rules[$selector] ?? null);
        self::assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,8}\b|rgba?\(|\b(color|background|border)[a-z-]*\s*:/', $rules[$selector]);

        $destinations = self::call(DestinationsViewTest::class, 'render', self::VIEWS . 'index/destinations.phtml', ['tabs' => [], 'zone' => '', 'addUrl' => '/add', 'error' => '', 'rows' => []]);
        $rows = BackupJobsView::rows([self::job(['files', 'db'])], ['d1' => 'Backup server'], self::call(BackupJobsViewTest::class, 'fixtureResults'), self::call(BackupJobsViewTest::class, 'locks'), [BackupJobsViewTest::class, 'jobUrl'], self::zone(), null, new DateTimeImmutable('2026-11-11T09:00:00Z'));
        $pages = [
            'the Destinations list' => $destinations,
            'the Jobs list' => self::call(BackupJobsViewTest::class, 'index', $rows),
            'Overview' => self::call(OverviewPageTest::class, 'render', self::call(OverviewPageTest::class, 'vars')),
            'Overview, nothing set up' => self::call(OverviewPageTest::class, 'render', self::call(OverviewPageTest::class, 'noJob', [])),
        ];
        $seen = 0;
        foreach ($pages as $page => $html) {
            self::assertStringContainsString("\n" . $selector . ' { padding: 7px 13px; font: inherit; vertical-align: baseline; }' . "\n", $html, $page);
            $x = self::xpath($html);
            foreach ($x->query('//*[' . self::hasClass('btn') . ' and ' . self::hasClass('action') . ']') as $button) {
                ++$seen;
                $inside = $x->query('ancestor::*[' . self::hasClass('relical-toolbar') . ' or ' . self::hasClass('relical-step-action') . ']', $button)->length;
                self::assertGreaterThan(0, $inside, $page . ': ' . $button->getAttribute('id') . ' stands where the rule reaches it');
            }
        }
        // Add a destination, Add a job, Run all jobs now on Overview, Overview's step 1 while not done.
        self::assertSame(4, $seen);
        // The Jobs list: Add a job and Run all jobs now in one toolbar.
        $jobs = self::xpath($pages['the Jobs list']);
        self::assertSame('btn action', $jobs->query('//div[@class="relical-toolbar"]/a[@id="relical-add-job"]')->item(0)->getAttribute('class'));
        self::assertSame('relical-button', $jobs->query('//div[@class="relical-toolbar"]/form/button[@id="relical-run-all"]')->item(0)->getAttribute('class'));
        // Save and run now stands in the form's button row, which the rule does not reach: it keeps Plesk's 40 px.
        $script = PageMarkup::script(self::call(BackupJobsViewTest::class, 'add'), 'relical-job');
        self::assertStringContainsString("button.className = 'btn action';", $script);
        self::assertStringContainsString('send.parentNode.insertBefore(button, send);', $script);
    }

    /** (3) V4a: the host key result stands on a line of its own under the whole Host row, at the field column. */
    public function testTheHostKeyResultStandsUnderTheWholeHostRow(): void
    {
        $add = self::destinationPages()['Add a destination'];
        self::assertMatchesRegularExpression(
            '#<div id="relical-dest-host-key">\s*<button type="button" class="relical-button" id="relical-check-host-key">Check host key</button>\s*'
            . '<div id="relical-host-key-line"><span class="relical-result relical-hint hint" id="relical-host-key" role="status"></span></div>\s*</div>#',
            $add
        );
        $rules = self::rules('index/_destination-style.phtml');
        // The box gives its button and its line to the Host row's flex line.
        self::assertSame('display: contents;', $rules['#relical-dest-host-key'] ?? null);
        // Host, Port and Check host key on one line; the button 8 px after Port.
        self::assertSame('margin: 0 0 0 8px; vertical-align: baseline; white-space: nowrap;', $rules['#relical-check-host-key'] ?? null);
        // Under the row, each on a line of its own: Host's refusal, Port's refusal, the result (release 4's order 5, 6, 7).
        self::assertSame('flex: 0 0 100%;', $rules['#dest_host-errors, #dest_port-errors, #relical-host-key-line'] ?? null);
        self::assertSame('order: 5;', $rules['#dest_host-errors'] ?? null);
        self::assertSame('order: 6;', $rules['#dest_port-errors'] ?? null);
        self::assertSame('order: 7;', $rules['#relical-host-key-line'] ?? null);
        // The result starts at the line's left, which is the Host field's, and is at most the helper width.
        self::assertSame('display: block; margin-top: 4px; max-width: 500px; font-size: 12px;', $rules['.relical-hint'] ?? null);
        self::assertSame('overflow-wrap: anywhere;', $rules['#relical-host-key'] ?? null);
        // The lab checks the same rules on the pages Plesk draws.
        preg_match('/^HOST_ROW_RULES=\(\n(.*?)\n\)$/ms', (string) file_get_contents(__DIR__ . '/docker/v2-lab.sh'), $m);
        self::assertNotEmpty($m);
        preg_match_all("/^\s*'([^']*)'$/m", $m[1], $lab);
        self::assertContains('#relical-dest-host-key { display: contents; }', $lab[1]);
        self::assertContains('#dest_host-errors { order: 5; } #dest_port-errors { order: 6; } #relical-host-key-line { order: 7; }', $lab[1]);
        foreach ($lab[1] as $rule) {
            self::assertStringContainsString("\n" . $rule . "\n", $add, 'the lab\'s rule ' . $rule);
        }
    }

    /** (4) V6, V6a: the Runs cell keeps a time with its word; Last run and Next run each as wide as their own widest cell. */
    public function testTheJobsListKeepsTimesWithTheirWordsAndSizesItsTimeColumnsApart(): void
    {
        self::assertSame(['Daily', 'at 01:00'], BackupJobsView::runsParts('Daily at 01:00'));
        self::assertSame(['Hourly, every hour', 'at minute 0'], BackupJobsView::runsParts('Hourly, every hour at minute 0'));
        self::assertSame(['Hourly, every 6 hours', 'at minute 15'], BackupJobsView::runsParts('Hourly, every 6 hours at minute 15'));
        self::assertSame(['Weekly', 'on Sunday', 'at 01:00'], BackupJobsView::runsParts('Weekly on Sunday at 01:00'));
        self::assertSame(['Monthly', 'on day 1', 'at 01:00'], BackupJobsView::runsParts('Monthly on day 1 at 01:00'));
        self::assertSame(['Monthly', 'on the last day', 'at 01:00'], BackupJobsView::runsParts('Monthly on the last day at 01:00'));
        self::assertSame(['Only when I press Run now'], BackupJobsView::runsParts('Only when I press Run now'));

        $jobs = self::lists()['jobs'];
        self::assertStringContainsString('<td>Daily <span class="relical-nowrap">at 01:00</span></td>', $jobs);
        $record = self::job(['files', 'db']);
        $record['runs'] = ['every' => 'weekly', 'hours' => 0, 'minute' => 0, 'at' => '01:00', 'weekday' => 'sunday', 'month_day' => ''];
        $rows = BackupJobsView::rows([$record], [], self::report([]), self::call(BackupJobsViewTest::class, 'locks'), [BackupJobsViewTest::class, 'jobUrl'], self::zone(), null, self::v1bNow());
        self::assertStringContainsString('<td>Weekly <span class="relical-nowrap">on Sunday</span> <span class="relical-nowrap">at 01:00</span></td>', self::call(BackupJobsViewTest::class, 'index', $rows));

        $rules = self::rules('jobs/_style.phtml');
        self::assertArrayNotHasKey('#relical-jobs-table .relical-list-when', $rules);
        // S4-V6: each reserves for its widest cell with a date of this year (worked out in the next test).
        self::assertSame('width: 13.5em;', $rules['#relical-jobs-table .relical-list-last-run'] ?? null);
        self::assertSame('width: 8.6em;', $rules['#relical-jobs-table .relical-list-next-run'] ?? null);
    }

    // ----- S4-V6: the Jobs list's widths after the look of 17 November -----

    /**
     * Advance widths of Open Sans, Plesk's font, in em of the cell's size
     * (the regular face; a pill's word in the 600 face at 0.85em with 8 px
     * of padding on each side at 14 px). Kerning only narrows these.
     */
    private const OPEN_SANS = [
        'space' => 0.2598,
        // The widest time of this year in the list form: the digits are all one width, Mon and May the widest day and month.
        'Mon 28 May 23:59' => 8.5596,
        'today 23:59' => 5.4429,
        'Mon 28 May 2027 23:59' => 11.1064,
        'pill Warning' => 4.5952,
        'pill Running' => 4.5541,
        'pill Failed' => 3.5816,
        'pill OK' => 2.3552,
        'pill Off' => 2.4286,
        BackupJobsView::LAST_RUN_NOT_YET => 8.4785,
        BackupJobsView::LAST_RUN_NO_SUBSCRIPTION => 7.3721,
        BackupJobsView::NO_VALUE => 0.5,
        // Two parts of a Keep on one line: a part before another keeps its " ·"; the last part has none.
        '14 days · 8 weeks ·' => 8.5981,
        '24 hours · 14 days ·' => 8.9849,
        '8 weeks · 12 months' => 9.5141,
    ];

    /** @return float the width a rule gives, in em */
    private static function em(string $declaration, string $property): float
    {
        self::assertMatchesRegularExpression('/^' . $property . ': (\d+(?:\.\d+)?)em;$/', $declaration);
        preg_match('/(\d+(?:\.\d+)?)em/', $declaration, $m);

        return (float) $m[1];
    }

    /**
     * Last run and Next run are fixed widths (width, the same on the
     * header and every cell), each as wide as its widest cell with a date
     * of this year, so neither column moves when "Running" turns into
     * "OK today 12:07" or "Warning Mon 28 May 23:59" at a reload; a date of
     * another year widens its column on that page (accepted, SCREENS-4 V6a).
     */
    public function testTheJobsListsTimeColumnsReserveForADateOfThisYear(): void
    {
        $rules = self::rules('jobs/_style.phtml');
        $w = self::OPEN_SANS;
        $last = self::em($rules['#relical-jobs-table .relical-list-last-run'] ?? '', 'width');
        $next = self::em($rules['#relical-jobs-table .relical-list-next-run'] ?? '', 'width');

        $lastCells = [
            'Warning with a time' => $w['pill Warning'] + $w['space'] + $w['Mon 28 May 23:59'],
            'Failed with a time' => $w['pill Failed'] + $w['space'] + $w['Mon 28 May 23:59'],
            'OK today' => $w['pill OK'] + $w['space'] + $w['today 23:59'],
            'Running' => $w['pill Running'],
            'Not backed up yet' => $w[BackupJobsView::LAST_RUN_NOT_YET],
            'No subscription' => $w[BackupJobsView::LAST_RUN_NO_SUBSCRIPTION],
        ];
        foreach ($lastCells as $cell => $width) {
            self::assertGreaterThanOrEqual($width, $last, 'Last run holds ' . $cell);
        }
        self::assertLessThan(max($lastCells) + 0.1, $last, 'Last run is no wider than its widest cell of this year');
        self::assertLessThan($w['pill Warning'] + $w['space'] + $w['Mon 28 May 2027 23:59'], $last, 'a date of another year is not reserved for');

        $nextCells = ['a time' => $w['Mon 28 May 23:59'], 'Off' => $w['pill Off'], 'the dash' => $w[BackupJobsView::NO_VALUE]];
        foreach ($nextCells as $cell => $width) {
            self::assertGreaterThanOrEqual($width, $next, 'Next run holds ' . $cell);
        }
        self::assertLessThan(max($nextCells) + 0.1, $next, 'Next run is no wider than its widest cell of this year');

        // S4-V2's widths for a date of another year are gone from the Jobs list.
        foreach (['#relical-jobs-table .relical-list-last-run', '#relical-jobs-table .relical-list-next-run'] as $selector) {
            self::assertStringNotContainsString('16em', $rules[$selector] ?? '');
            self::assertStringNotContainsString('11.2em', $rules[$selector] ?? '');
        }
        $jobsRules = array_filter($rules, static fn (string $selector): bool => str_contains($selector, '#relical-jobs-table'), ARRAY_FILTER_USE_KEY);
        self::assertSame([], array_filter($jobsRules, static fn (string $body): bool => str_contains($body, ' 16em') || str_contains($body, ' 11.2em')));

        // The header and every cell carry the class, so the width is the column's in every state.
        $jobs = self::lists()['jobs'];
        self::assertStringContainsString('<th class="relical-list-last-run">Last run</th><th class="relical-list-next-run">Next run</th>', $jobs);
        $x = self::xpath($jobs);
        foreach ($x->query('//table[@id="relical-jobs-table"]/tbody/tr') as $row) {
            self::assertSame(1, $x->query('./td[7][@class="relical-list-last-run"]', $row)->length);
            self::assertSame(1, $x->query('./td[8][contains(concat(" ", @class, " "), " relical-list-next-run ")]', $row)->length);
        }
    }

    /**
     * The Keeps cell holds two parts of a Keep on a line: its column's
     * least width holds the widest line of two of the default Keeps, a
     * daily job's "14 days · 8 weeks ·" / "12 months" and a new hourly
     * job's "24 hours · 14 days ·" / "8 weeks · 12 months".
     */
    public function testTheKeepsColumnHoldsTwoPartsOnALine(): void
    {
        self::assertSame(5, array_search('Keeps', BackupJobsView::COLUMNS, true), 'Keeps is the sixth column');
        $rules = self::rules('jobs/_style.phtml');
        $least = self::em($rules['#relical-jobs-table > tbody > tr > td:nth-child(6)'] ?? '', 'min-width');
        $w = self::OPEN_SANS;
        foreach (['14 days · 8 weeks ·', '24 hours · 14 days ·', '8 weeks · 12 months'] as $line) {
            self::assertGreaterThanOrEqual($w[$line], $least, 'Keeps holds "' . $line . '" on one line');
        }
        self::assertLessThan(max($w['14 days · 8 weeks ·'], $w['24 hours · 14 days ·'], $w['8 weeks · 12 months']) + 0.1, $least, 'and no more');

        // The cell itself is unchanged: it still breaks only after " ·".
        $x = self::xpath(self::lists()['jobs']);
        $cell = $x->query('//table[@id="relical-jobs-table"]/tbody/tr[1]/td[6]')->item(0);
        self::assertInstanceOf(DOMElement::class, $cell);
        self::assertSame('14 days · 8 weeks · 12 months', $cell->textContent);
    }

    /** (5) C16: the Log files tick stands at the field column; Plesk's .form-row::after no longer takes a flex gap before it. */
    public function testTheLogFilesTickStandsAtTheFieldColumn(): void
    {
        $rules = self::rules('jobs/_style.phtml');
        self::assertSame('flex-direction: row-reverse; justify-content: flex-end; align-items: center;', $rules['#relical-job-logs .form-row'] ?? null);
        self::assertSame('content: none; display: none;', $rules['#relical-job-logs .form-row::after'] ?? null);
        foreach (['Add a job' => self::call(BackupJobsViewTest::class, 'add'), 'a job\'s page' => self::jobPage(['files', 'db'])] as $page => $html) {
            self::assertStringContainsString("\n#relical-job-logs .form-row::after { content: none; display: none; }\n", $html, $page);
        }
    }

    // ----- S4-V3: the Subscriptions row after the look in the browser (17 November 2026) -----

    /** The selector of a Subscriptions radio by its value, inside our row. */
    private static function coversRadio(string $value): string
    {
        return '#relical-job-subscriptions .indent-box > input[name="job_covers"][value="' . $value . '"]';
    }

    /** The selector of that radio's label: Plesk draws .indent-box > input + .indent-box-content > label. */
    private static function coversLabel(string $value): string
    {
        return self::coversRadio($value) . ' + .indent-box-content > label';
    }

    /** (1) SCREENS-4 3a, V9: on a line that holds a button, the radio and the label's first line of words share a centre. */
    public function testTheRadioOfALineThatHoldsAButtonIsLevelWithItsWords(): void
    {
        $rules = self::rules('jobs/_style.phtml');
        $buttons = ['plans', 'clients', 'subscriptions'];
        // The label is a box as high as the button (7 + 20 + 7 = 34 px), its words on its centre line;
        // its first line is 34 px high whether the button stands beside it or wraps under it.
        $labels = implode(', ', array_map([self::class, 'coversLabel'], $buttons));
        self::assertSame('display: inline-block; padding: 7px 0; line-height: 20px;', $rules[$labels] ?? null);
        // The radio (20 px) stands 7 px lower: its centre 7 + 10 = 17 px, the words' 7 + 20 / 2 = 17 px.
        $radios = implode(', ', array_map([self::class, 'coversRadio'], $buttons));
        self::assertSame('margin-top: 7px;', $rules[$radios] ?? null);
        // The two lines without a button keep Plesk's radio and label.
        foreach ($rules as $selector => $body) {
            foreach (['server', 'switched_on'] as $value) {
                if (str_contains($selector, '[value="' . $value . '"]')) {
                    self::assertDoesNotMatchRegularExpression('/(^|;)\s*(display|padding|line-height|margin-top|margin)\s*:/', $body, $selector);
                }
            }
        }
        // The button stays 34 px: padding 6 px and a 1 px border round a 20 px line.
        self::assertStringContainsString('padding: 6px 12px; border: 1px solid #c0c0c0;', self::rules('index/_destination-style.phtml')['.relical-button'] ?? '');
        // The page carries the rules; the selectors name the radios by the element's name and values
        // (Plesk draws each as .indent-box > input + .indent-box-content > label, the stand-in form does not).
        $html = self::call(BackupJobsViewTest::class, 'add');
        self::assertStringContainsString("\n" . $labels . ' { display: inline-block; padding: 7px 0; line-height: 20px; }' . "\n", $html);
        self::assertStringContainsString("\n" . $radios . ' { margin-top: 7px; }' . "\n", $html);
        self::assertSame('job_covers', BackupJobsView::ELEMENTS['covers']);
        self::assertSame($buttons, array_keys(BackupJobsView::COVERS_CHOOSE));
        $x = self::xpath($html);
        foreach (['server', 'switched_on', 'plans', 'clients', 'subscriptions'] as $value) {
            self::assertSame(1, $x->query('//input[@type="radio"][@name="job_covers"][@value="' . $value . '"]')->length, $value);
        }
    }

    /** (2) V4: Except's count takes the counts' 12 px from the class they take it from, not from a size rule of its own. */
    public function testExceptsCountIsTheSizeOfTheOtherCounts(): void
    {
        $html = self::call(BackupJobsViewTest::class, 'add');
        $x = self::xpath($html);
        $lines = ['relical-job-count-line', 'relical-job-count-line-switched-on', 'relical-job-count-line-plans', 'relical-job-count-line-clients', 'relical-job-count-line-subscriptions', 'relical-job-except-count-line'];
        foreach ($lines as $id) {
            $line = $x->query('//*[@id="' . $id . '"]')->item(0);
            self::assertInstanceOf(DOMElement::class, $line, $id);
            // Our helper line's class (.relical-hint: 12 px wherever it stands) and Plesk's hint.
            self::assertSame(['relical-count-line', 'relical-hint', 'hint'], self::classes($line), $id);
            self::assertSame(1, $x->query('./*[' . self::hasClass('relical-count') . ']', $line)->length, $id);
        }
        self::assertSame('relical-job-except-count-line', $x->query('//*[@id="relical-job-except-count"]')->item(0)->parentNode->getAttribute('id'));
        self::assertSame('display: block; margin-top: 4px; max-width: 500px; font-size: 12px;', self::rules('index/_destination-style.phtml')['.relical-hint'] ?? null);
        // No rule of the row sizes a count or its line: the size is the class's.
        foreach (self::rules('jobs/_style.phtml') as $selector => $body) {
            if (preg_match('/relical-count|except-count|count-line/', $selector) === 1) {
                self::assertDoesNotMatchRegularExpression('/(^|;)\s*(font-size|font)\s*:/', $body, $selector);
                // The id rules keep the line inline and set its margin, so the class's block and top margin do not reach it.
                if (str_contains($selector, 'count-line')) {
                    self::assertMatchesRegularExpression('/(^|;)\s*display: inline;/', $body, $selector);
                    self::assertMatchesRegularExpression('/(^|;)\s*margin: /', $body, $selector);
                }
            }
        }
    }

    /** (3) What wraps under a label starts at the label's left edge; the 8 px beside the label are the label's own. */
    public function testWhatWrapsUnderALabelStartsAtTheLabelsEdge(): void
    {
        $rules = self::rules('jobs/_style.phtml');
        // The line after each label has no left margin of its own.
        self::assertSame('display: inline; margin: 0; white-space: nowrap;', $rules['#relical-job-count-line-switched-on, #relical-job-line-plans, #relical-job-line-clients, #relical-job-line-subscriptions'] ?? null);
        // The 8 px between a label and what follows it on its line: a right margin of the label.
        $labels = implode(', ', array_map([self::class, 'coversLabel'], ['switched_on', 'plans', 'clients', 'subscriptions']));
        self::assertSame('margin-right: 8px;', $rules[$labels] ?? null);
        // Inside a line, the count after a button keeps its 8 px; Except's count after its button too.
        self::assertSame('display: inline; margin: 0 0 0 8px; white-space: nowrap;', $rules['#relical-job-count-line-plans, #relical-job-count-line-clients, #relical-job-count-line-subscriptions, #relical-job-except-count-line'] ?? null);
        // No other rule gives one of the four lines a left margin.
        foreach ($rules as $selector => $body) {
            foreach (['#relical-job-count-line-switched-on', '#relical-job-line-plans', '#relical-job-line-clients', '#relical-job-line-subscriptions'] as $id) {
                if (preg_match('/' . preg_quote($id, '/') . '(?![\w-])/', $selector) === 1 && $body !== 'display: inline; margin: 0; white-space: nowrap;') {
                    self::assertDoesNotMatchRegularExpression('/(^|;)\s*margin(-left)?\s*:/', $body, $selector);
                }
            }
        }
        // The whole server's line stays as S4-V1c measured it (C15).
        self::assertSame('display: inline; margin: 0 0 0 8px; white-space: nowrap;', $rules['#relical-job-count-line'] ?? null);
        $html = self::call(BackupJobsViewTest::class, 'add');
        self::assertStringContainsString("\n" . $labels . ' { margin-right: 8px; }' . "\n", $html);
    }

    /**
     * SCREENS-4 0a-quinquies X4: after a refusal of job_covers Plesk marks
     * the Subscriptions row div.form-row.error, and main.css's
     * ".error input[type=text]:not(:where(.pul-select input))" gives every
     * text box in it border-color var(--pul-color-text-danger) (#b30122)
     * and background-color var(--pul-color-bg-danger-subtle) (#ffdee0).
     * A picker's search box keeps the ordinary look of Plesk's text input
     * (its border and background variables, plesk-ui-library.css's
     * .pul-input__input; main.css's ordinary rule computes #b5b5b5 and
     * #fff), and with the focus main.css's focus colours, which the error
     * rule would otherwise outrank, as it stands after them. Plesk's
     * variables only, so the dark theme inverts them with the page.
     */
    public function testAPickersSearchBoxKeepsItsOrdinaryLookInARowWithAnError(): void
    {
        $rules = self::rules('jobs/_style.phtml');
        self::assertSame(
            'border-color: var(--pul-input--border-color, var(--pul-color-border-subtle)); background-color: var(--pul-input--bg-color, var(--pul-color-bg-input));',
            $rules['#relical-job-subscriptions .form-row.error .relical-picker-search'] ?? null
        );
        self::assertSame(
            'border-color: var(--pul-color-bg-primary); background-color: var(--pul-color-bg-primary-subtler);',
            $rules['#relical-job-subscriptions .form-row.error .relical-picker-search:focus'] ?? null
        );
        foreach (['#relical-job-subscriptions .form-row.error .relical-picker-search', '#relical-job-subscriptions .form-row.error .relical-picker-search:focus'] as $selector) {
            self::assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,8}\b|(?:rgb|hsl)a?\(|danger/', $rules[$selector] ?? '', $selector);
        }
        // The search boxes are text inputs of the row, so the rule meets them where Plesk's error rule does.
        self::assertStringContainsString('<input type="text" class="relical-picker-search" id="relical-job-search-plans"', self::call(BackupJobsViewTest::class, 'add'));
    }

    /** (4) The matches of a picker are a list to pick from: one bordered box as wide as the search box, a row each, Plesk's colours. */
    public function testThePickersMatchesAreAListToPickFrom(): void
    {
        $rules = self::rules('jobs/_style.phtml');
        // The search box: 20em, 280 px at Plesk's 14 px; the list as wide, right under it.
        self::assertSame('width: 20em; max-width: 100%;', $rules['#relical-job-subscriptions .relical-picker-search'] ?? null);
        self::assertSame('margin: 0;', $rules['#relical-job-subscriptions .relical-picker-matches'] ?? null);
        // The border of Plesk's text input (--pul-color-border-subtle, #b5b5b5 in the light theme).
        self::assertSame(
            'width: 20em; max-width: 100%; box-sizing: border-box; max-height: 16em; overflow-y: auto; margin: 0; border: 1px solid var(--pul-input--border-color, var(--pul-color-border-subtle));',
            $rules['#relical-job-subscriptions .relical-match-list'] ?? null
        );
        // Each match a row as wide as the box, never underlined.
        self::assertSame(
            'display: block; width: 100%; margin: 0; padding: 4px 8px; border: 0; background: none; color: inherit; font: inherit; text-align: left; text-decoration: none; cursor: pointer;',
            $rules['#relical-job-subscriptions .relical-match'] ?? null
        );
        // The row under the mouse and the row with the keyboard's focus: the backgrounds of Plesk's own menu items.
        self::assertSame('background-color: var(--pul-menu--bg-color-hover, var(--pul-color-bg-secondary-subtler-hover)); text-decoration: none;', $rules['#relical-job-subscriptions .relical-match:hover'] ?? null);
        self::assertSame('background-color: var(--pul-menu--active-bg-color, var(--pul-color-bg-secondary-subtler-pressed)); text-decoration: none;', $rules['#relical-job-subscriptions .relical-match:focus'] ?? null);
        self::assertArrayNotHasKey('#relical-job-subscriptions .relical-match:hover, #relical-job-subscriptions .relical-match:focus', $rules);
        foreach ($rules as $selector => $body) {
            if (str_contains($selector, 'relical-match')) {
                self::assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,8}\b|(?:rgb|hsl)a?\(|underline/', $body, $selector);
            }
        }
        // The script draws the box only round at least one match; the grey lines stay outside it.
        $script = PageMarkup::script(self::call(BackupJobsViewTest::class, 'add'), 'relical-job-subscriptions');
        self::assertStringContainsString(
            "if (shown.length === 0) { if (search(picker) !== '') { box.appendChild(grey(says(words.matchNone, search(picker)))); } return; } "
            . "var rows = document.createElement('div'); rows.className = 'relical-match-list'; "
            . "shown.slice(0, cfg.matchLimit).forEach(function (item) { var button = document.createElement('button'); button.type = 'button'; button.className = 'relical-match'; "
            . "button.textContent = item.words; button.addEventListener('click', function () { add(picker, item); }); rows.appendChild(button); }); "
            . "box.appendChild(rows); var more = shown.length - cfg.matchLimit; "
            . "if (more > 0) { box.appendChild(grey(more === 1 ? words.matchMoreOne : number(words.matchMore, more))); }",
            $script
        );
    }

    // ----- S4-V5a: after the look at the finished screens (SCREENS-4 0a-quinquies) -----

    /**
     * X7: the grey line under a subscription's name is at most 500 px and
     * wraps (the built relical-muted, given the helper's width); both
     * lists of a job's page share one rule per column on
     * #relical-job-lists in jobs/_style.phtml: since S4-V7 the first
     * column is 500 px (518 with its padding) and the second 16em, and
     * the Restore column has no width and takes the rest of the list's
     * width, so the last two columns start at the same x in both lists
     * and in every state.
     */
    public function testTheJobPagesTwoListsHaveFixedColumns(): void
    {
        $rules = self::rules('jobs/_style.phtml');
        self::assertSame('display: inline-block; max-width: 500px; white-space: normal;', $rules['#relical-job-lists .relical-table td > .relical-muted'] ?? null);
        // S4-V5a's width, the widest pill with the widest time of any year (Open Sans: "Warning" 4.60em, a space 0.26em,
        // "Mon 28 May 2027 23:59" 11.11em). One rule for both lists, so they stay equal; since S4-V6 it is no longer the
        // Jobs list's Last run width, which reserves only for a date of this year.
        self::assertSame('width: 16em;', $rules['#relical-job-lists .relical-table > tbody > tr > td:nth-child(2)'] ?? null);
        self::assertNotSame($rules['#relical-jobs-table .relical-list-last-run'] ?? '', $rules['#relical-job-lists .relical-table > tbody > tr > td:nth-child(2)']);
        // S4-V7: the Restore column has no width of its own; it takes the rest of the list's width (see the test below).
        self::assertArrayNotHasKey('#relical-job-lists .relical-table > tbody > tr > td:nth-child(3)', $rules);
        // Both lists draw the same three columns inside #relical-job-lists.
        $members = self::call(BackupJobsViewTest::class, 'inJob', [['example.test', false, '2026-11-12T09:00:00Z']], [['shop.example.test', '2026-11-12T01:00:09Z']]);
        $page = self::call(BackupJobsViewTest::class, 'edit', self::job(['files', 'db']), self::call(BackupJobsViewTest::class, 'fixtureResults'), self::call(BackupJobsViewTest::class, 'locks'), $members);
        $x = self::xpath($page);
        self::assertSame(2, $x->query('//div[@id="relical-job-lists"]//table[contains(concat(" ", @class, " "), " relical-table ")]')->length);
        foreach ($x->query('//div[@id="relical-job-lists"]//table/tbody/tr') as $row) {
            self::assertSame(3, $x->query('./td', $row)->length);
        }
        self::assertSame(1, $x->query('//div[@id="relical-job-members"]//td/span[@class="relical-muted"][starts-with(., "Missing at the check of")]')->length);
    }

    /**
     * S4-V7: a subscription's name and its last backup stand side by
     * side. The Subscription column is as wide as the grey line it may
     * hold, the helper's 500 px (V4), and no wider; with the cell's 18 px
     * of right padding it is 518 px, so at 1440 px the three columns start
     * at x 248, 766 and 1008 in both lists and in every state. The Restore
     * column has no width: it takes the rest of the list's width, which
     * stays the page's (V6). Both lists share the same three rules: no rule
     * sizes a column of one list alone.
     */
    public function testTheJobPagesSubscriptionColumnIsTheGreyLinesWidth(): void
    {
        $rules = self::rules('jobs/_style.phtml');
        // The first column: the grey line's own width, the same number as its max-width.
        self::assertSame('width: 500px;', $rules['#relical-job-lists .relical-table > tbody > tr > td:nth-child(1)'] ?? null);
        self::assertStringContainsString('max-width: 500px;', $rules['#relical-job-lists .relical-table td > .relical-muted'] ?? '');
        self::assertSame('display: block; margin-top: 4px; max-width: 500px; font-size: 12px;', self::rules('index/_destination-style.phtml')['.relical-hint'] ?? null);
        // The 18 px of right padding that makes the column 518 px.
        self::assertSame('padding: 8px 18px 8px 0; border-bottom: 1px solid #ececec; vertical-align: top;', self::rules('index/_destination-style.phtml')['.relical-table td'] ?? null);
        // The second keeps S4-V5a's width; the third has none and takes the rest.
        self::assertSame('width: 16em;', $rules['#relical-job-lists .relical-table > tbody > tr > td:nth-child(2)'] ?? null);
        self::assertArrayNotHasKey('#relical-job-lists .relical-table > tbody > tr > td:nth-child(3)', $rules);
        // The lists stay as wide as the page.
        self::assertSame('width: 100%; margin: 0;', self::rules('index/_destination-style.phtml')['.relical-list > .relical-table'] ?? null);
        // Every rule that sizes a column of a job page's list is one of the shared ones, set on #relical-job-lists.
        $sizing = [];
        foreach ($rules as $selector => $body) {
            if (preg_match('/#relical-job-(?:lists|members|leavers)\b/', $selector) === 1 && preg_match('/(^|;)\s*(?:min-|max-)?width\s*:/', $body) === 1 && str_contains($selector, 'td')) {
                $sizing[$selector] = $body;
            }
        }
        self::assertSame([
            '#relical-job-lists .relical-table td > .relical-muted' => 'display: inline-block; max-width: 500px; white-space: normal;',
            '#relical-job-lists .relical-table > tbody > tr > td:nth-child(1)' => 'width: 500px;',
            '#relical-job-lists .relical-table > tbody > tr > td:nth-child(2)' => 'width: 16em;',
        ], $sizing);
        // Both lists are inside #relical-job-lists, so the shared rules reach both.
        $members = self::call(BackupJobsViewTest::class, 'inJob', [['example.test', false, '2026-11-12T09:00:00Z']], [['shop.example.test', '2026-11-12T01:00:09Z']]);
        $page = self::call(BackupJobsViewTest::class, 'edit', self::job(['files', 'db']), self::call(BackupJobsViewTest::class, 'fixtureResults'), self::call(BackupJobsViewTest::class, 'locks'), $members);
        $x = self::xpath($page);
        self::assertSame(1, $x->query('//div[@id="relical-job-lists"]/div[@id="relical-job-members"]//table[contains(concat(" ", @class, " "), " relical-table ")]')->length);
        self::assertSame(1, $x->query('//div[@id="relical-job-lists"]/div[@id="relical-job-leavers"]//table[contains(concat(" ", @class, " "), " relical-table ")]')->length);
    }

    /** X12: one gap, 12 px, after every greyed button of ours that carries a grey note, whatever holds it. */
    public function testTheGreyNoteStandsTwelvePixelsAfterItsGreyedButton(): void
    {
        self::assertSame('<span class="relical-greyed"><span class="relical-button" aria-disabled="true" id="x">Delete</span> <span class="relical-not-available">Not available yet</span></span>', NotAvailable::button('Delete', 'x'));
        $rules = self::rules('index/_not-available-style.phtml');
        // The pair is one flex box: the space between them takes no width, the button no margin; the gap is the box's 12 px.
        self::assertSame('display: inline-flex; flex-wrap: wrap; align-items: baseline; gap: 4px 12px;', $rules['.relical-greyed'] ?? null);
        self::assertSame('margin: 0;', $rules['.relical-greyed > .relical-button[aria-disabled="true"]'] ?? null);
        self::assertSame('margin-right: 8px;', $rules['.relical-toolbar > .relical-greyed'] ?? null);
        // No rule of ours gives the note a margin or padding of its own.
        foreach (['index/_not-available-style.phtml', 'index/_destination-style.phtml', 'jobs/_style.phtml', 'index/index.phtml', 'restore/index.phtml', 'restore/_style.phtml'] as $file) {
            foreach (self::rules($file) as $selector => $body) {
                if (str_contains($selector, 'relical-not-available')) {
                    self::assertDoesNotMatchRegularExpression('/(^|;)\s*(margin|padding)/', $body, $file . ': ' . $selector);
                }
            }
        }
        // The three pages the walk measured, and a destination's page: each note stands in its pair.
        $jobs = ['j1' => ['name' => 'Daily backup', 'sources' => ['panel-config', 'mail', 'files', 'db']]];
        $config = array_merge(RestoreViewTest::cases()['index']['vars'], self::call(RestoreViewTest::class, 'withJob', 'j1', true, $jobs), self::call(RestoreViewTest::class, 'configSection', self::call(RestoreViewTest::class, 'configPoints')));
        $pages = [
            'Overview' => self::call(OverviewPageTest::class, 'render', self::call(OverviewPageTest::class, 'noJob', [])),
            'a job\'s page' => self::jobPage(['files', 'db']),
            'a saved destination' => self::destinationPages()['a saved destination'],
            'the restore page' => RestoreViewTest::render(RestoreViewTest::VIEWS, 'index', $config),
        ];
        foreach ($pages as $page => $html) {
            // Every grey note after a greyed button stands in its pair.
            self::assertGreaterThan(0, substr_count($html, '</span> <span class="relical-not-available">'), $page);
            self::assertSame(substr_count($html, '</span> <span class="relical-not-available">'), substr_count($html, '<span class="relical-greyed"><span class="relical-button" aria-disabled="true"'), $page);
            self::assertDoesNotMatchRegularExpression('#(?<!<span class="relical-greyed">)<span class="relical-button" aria-disabled="true" id="[^"]*">[^<]*</span> <span class="relical-not-available">#', $html, $page);
            self::assertStringContainsString('.relical-greyed { display: inline-flex; flex-wrap: wrap; align-items: baseline; gap: 4px 12px; }', $html, $page);
        }
    }

    /** X13, X14: the fact block and the line under Name are the form's own width, 716 px (the 216 px label column and 500 px). */
    public function testTheFactBlockAndTheLineUnderNameHaveTheFormsWidth(): void
    {
        $rules = self::rules('jobs/_style.phtml');
        self::assertSame('width: 716px; max-width: 100%; table-layout: fixed;', $rules['#relical-job-facts'] ?? null);
        self::assertSame('overflow-wrap: anywhere;', $rules['#relical-job-facts td'] ?? null);
        self::assertSame('margin: 6px 0 14px; max-width: 716px;', $rules['#relical-job-fixed'] ?? null);
        // The label column stays the form's, so the values start at the field column (V12).
        self::assertSame('color: #777; width: 216px; box-sizing: border-box; padding-right: 16px;', self::rules('index/_destination-style.phtml')['.relical-facts td:first-child'] ?? null);
        $page = self::jobPage(['files', 'db']);
        self::assertStringContainsString('<table class="relical-table relical-facts" id="relical-job-facts">', $page);
        self::assertStringContainsString('<p class="relical-muted" id="relical-job-fixed">', $page);
    }
}
