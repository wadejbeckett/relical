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
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The rules of the visual pass of 16 November 2026 (SCREENS-4 section 0a)
 * that S4-V1a builds: a label in Plesk's colour on the rows that can be
 * used now and on its control's line (V1, V1a, V2), Plesk's own main
 * buttons (V3, V3a), helper lines and results as Plesk's hint (V4), each
 * result under its button (V4a), and a saved destination's Last test
 * written by its Test connection (C13). The pages are rendered with the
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
        // V4: the helper line keeps its block, its top margin and Plesk's width, and sets no size or colour.
        self::assertSame('display: block; margin-top: 4px; max-width: 500px;', $rules['.relical-hint'] ?? null);
        self::assertDoesNotMatchRegularExpression('/(^|;)\s*(color|font-size|font)\s*:/', $rules['.relical-hint']);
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
        self::assertMatchesRegularExpression('#<div id="relical-dest-host-key">\s*<button [^>]*id="relical-check-host-key"[^>]*>Check host key</button>\s*<span [^>]*id="relical-host-key"#', $add);
        self::assertMatchesRegularExpression('#<button [^>]*id="relical-test"[^>]*>Test connection</button>\s*<span [^>]*id="relical-test-result"[^>]*></span>\s*<span class="relical-hint hint">#', $add);
        $rules = self::rules('index/_destination-style.phtml');
        // The host key box is a column: the button, then its result at the button's x.
        // It takes what is left of Host's line (flex basis 0), so a long result
        // wraps inside it and never widens the box: Check host key keeps its
        // place beside Port when the result appears (V9), at any window width.
        self::assertSame('display: inline-flex; flex-direction: column; align-items: flex-start; flex: 1 1 0; margin: 0 0 0 8px;', $rules['#relical-dest-host-key'] ?? null);
        self::assertSame('margin: 0; vertical-align: baseline; white-space: nowrap;', $rules['#relical-check-host-key'] ?? null);
        self::assertSame('overflow-wrap: anywhere;', $rules['#relical-host-key'] ?? null);
        self::assertSame('display: flex; flex-wrap: wrap; align-items: baseline;', $rules['#dest_host-form-row > .field-value'] ?? null);
        foreach (array_keys($rules) as $selector) {
            if ($selector !== '#relical-host-key') {
                self::assertStringNotContainsString('#relical-host-key', $selector, 'the host key line is no longer a line of the Host row');
            }
        }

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
}
