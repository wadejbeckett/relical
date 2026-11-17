<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Noiz\Relical\DestinationRecord;
use Noiz\Relical\DestinationsView;
use Noiz\Relical\Tabs;
use PHPUnit\Framework\TestCase;

/**
 * The tab frame and the Destinations tab's pages rendered with what
 * IndexController hands them, in the words of SCREENS-3.md (section 3, the
 * list; section 4, Add a destination; section 5, a saved destination's
 * page), and the scan that keeps every storage company's name out of them.
 */
final class DestinationsViewTest extends TestCase
{
    private const VIEWS = __DIR__ . '/../plib/views/scripts/index/';
    private const PUBLIC_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8g relical@example.test';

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

            /** pm_View_Helper_RenderTabs, drawn here as a list that says which tab is active. */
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

    /** @return array<string, mixed> */
    private static function record(string $id, string $name, bool $second, ?array $test): array
    {
        $values = $second ? DestinationFakes::BOX : DestinationFakes::VALUES;

        return DestinationRecord::create($id, ['name' => $name] + $values, $test ?? ['time' => DestinationFakes::NOW, 'ok' => true, 'message' => 'Connected.'], 'admin', DestinationFakes::NOW)
            + ['last_test' => $test];
    }

    private static function zone(): DateTimeZone
    {
        return new DateTimeZone('Africa/Johannesburg');
    }

    /**
     * Overview, Destinations, Jobs, Recovery, Settings, Log: a destination
     * comes before the job that uses it (the owner, 12 November 2026), and
     * every tab is shown from the start (SCREENS-3.md 1a), on every tab
     * page.
     */
    public function testTheTabFrameHasTheSixTabsWithTheCurrentOneMarked(): void
    {
        $titles = ['Overview', 'Destinations', 'Jobs', 'Recovery', 'Settings', 'Log'];
        $tabs = Tabs::admin('destinations', [self::class, 'url']);

        self::assertSame($titles, array_column($tabs, 'title'));
        self::assertSame([false, true, false, false, false, false], array_column($tabs, 'active'));
        self::assertSame(['/modules/relical/index.php/index/index', '/modules/relical/index.php/index/destinations', '/modules/relical/index.php/jobs/index', '/modules/relical/index.php/recovery/index', '/modules/relical/index.php/settings/index', '/modules/relical/index.php/log/index'], array_column($tabs, 'link'));
        self::assertSame(['relical-tab-overview', 'relical-tab-destinations', 'relical-tab-jobs', 'relical-tab-recovery', 'relical-tab-settings', 'relical-tab-log'], array_column($tabs, 'id'));
        foreach (['overview' => 0, 'destinations' => 1, 'jobs' => 2, 'recovery' => 3, 'settings' => 4, 'log' => 5] as $current => $at) {
            $active = array_fill(0, 6, false);
            $active[$at] = true;
            $page = Tabs::admin($current, [self::class, 'url']);
            self::assertSame($titles, array_column($page, 'title'), $current);
            self::assertSame($active, array_column($page, 'active'), $current);
        }
        $this->expectException(\InvalidArgumentException::class);
        Tabs::admin('archive', [self::class, 'url']);
    }

    public function testTheOverviewDrawsTheTabBarAndTheSettingsPageNone(): void
    {
        self::assertStringContainsString("?>\n<?php echo \$this->renderTabs(\$this->tabs); ?>\n", (string) file_get_contents(self::VIEWS . 'index.phtml'), 'always, outside any condition');
        // The 0.3.0 page at index/settings is an inner page, unchanged: no tab bar.
        self::assertStringNotContainsString('renderTabs', (string) file_get_contents(self::VIEWS . 'settings.phtml'));
    }

    /** @return array<string, mixed> a folder on this server */
    private static function folderRecord(string $id, ?array $test): array
    {
        return array_replace(
            DestinationRecord::create($id, DestinationFakes::FOLDER, $test ?? ['time' => DestinationFakes::NOW, 'ok' => true, 'message' => 'Written.'], 'admin', DestinationFakes::NOW, DestinationRecord::TYPE_FOLDER),
            ['last_test' => $test]
        );
    }

    /**
     * The form as pm_Form_Simple draws it (measured on the lab's Plesk,
     * docs/build/v2: a row <element>-form-row, its name box with the
     * label and Plesk's required mark, its value box with the field, the
     * errors and the description; a select as Zend's FormSelect draws it,
     * a disable list as disabled options).
     */
    private static function pleskForm(?array $record): string
    {
        $html = '';
        foreach (DestinationsView::formFields($record) as $field) {
            $html .= sprintf(
                '<div id="%1$s-form-row" class="form-row"><div class="field-name"><label for="%1$s">%2$s&nbsp;%3$s</label></div><div class="field-value">',
                $field['name'],
                htmlspecialchars($field['label']),
                $field['required'] ? '<span class="required">*</span>' : ''
            );
            if ($field['type'] === 'select') {
                $html .= sprintf('<select name="%1$s" id="%1$s">', $field['name']);
                foreach ($field['options'] as $value => $label) {
                    $html .= sprintf(
                        "\n    <option value=\"%s\"%s%s>%s</option>",
                        $value,
                        (string) $value === $field['value'] ? ' selected="selected"' : '',
                        in_array((string) $value, $field['disabled'], true) ? ' disabled="disabled"' : '',
                        htmlspecialchars($label)
                    );
                }
                $html .= "\n</select>";
            } else {
                $html .= sprintf('<input type="text" name="%1$s" id="%1$s" value="%2$s" class="input-text">', $field['name'], htmlspecialchars($field['value']));
            }
            $html .= sprintf('<span id="%s-errors" class="field-errors" style="display:none;"></span>', $field['name']);
            if ($field['description'] !== '') {
                $html .= '<span class="hint">' . htmlspecialchars($field['description']) . '</span>';
            }
            $html .= '</div></div>';
        }
        $html .= '<input type="hidden" name="dest_fingerprint" value="" id="dest_fingerprint">';

        return PageMarkup::pleskForm($html);
    }

    private static function addPage(): string
    {
        return self::render(self::VIEWS . 'destination-add.phtml', [
            'zone' => 'Server time: SAST (UTC+2)', 'form' => self::pleskForm(null), 'checkUrl' => '/check',
            'publicKey' => ['key' => self::PUBLIC_KEY, 'error' => ''],
        ]);
    }

    /** @param array<string, mixed> $record */
    private static function savedPage(array $record, ?string $hostKey): string
    {
        return self::render(self::VIEWS . 'destination.phtml', [
            'zone' => 'Server time: SAST (UTC+2)', 'destinationId' => (string) $record['id'], 'destinationType' => (string) $record['type'],
            'facts' => DestinationsView::facts($record, $hostKey, self::zone()), 'form' => self::pleskForm($record),
            'checkUrl' => '/check', 'publicKey' => ['key' => self::PUBLIC_KEY, 'error' => ''],
        ]);
    }

    /** The text of $html without tags, with its white space made single spaces. */
    private static function text(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** The markup of the element with $id, up to its matching end tag. */
    private static function element(string $html, string $id): string
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $dom->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html><body>' . $html . '</body></html>');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $node = (new \DOMXPath($dom))->query('//*[@id="' . $id . '"]');
        self::assertNotFalse($node);
        self::assertSame(1, $node->length, '#' . $id . ' once');

        return (string) $dom->saveHTML($node->item(0));
    }

    /** SCREENS-3.md section 3. */
    public function testTheDestinationsListHasTheColumnsOfSection3(): void
    {
        $records = [
            self::record('d2', 'Backup host', false, ['time' => '2026-11-11T07:00:00Z', 'ok' => false, 'message' => 'No answer.']),
            self::folderRecord('d3', null),
            self::record('d1', 'Storage two', true, ['time' => DestinationFakes::NOW, 'ok' => true, 'message' => 'Connected.']),
        ];
        $html = self::render(self::VIEWS . 'destinations.phtml', [
            'tabs' => Tabs::admin('destinations', [self::class, 'url']),
            'zone' => DestinationsView::zoneLine(self::zone(), new DateTimeImmutable(DestinationFakes::NOW)),
            'addUrl' => '/add',
            'error' => '',
            'rows' => DestinationsView::rows($records, static fn (string $id): string => '/destination?id=' . $id, self::zone(), new DateTimeImmutable(DestinationFakes::NOW)),
        ]);

        self::assertStringContainsString('<li class="active"><a href="/modules/relical/index.php/index/destinations">Destinations</a></li>', $html);
        self::assertStringContainsString('Server time: SAST (UTC+2)', $html);
        self::assertStringContainsString('<a class="btn action" id="relical-add-destination" href="/add">Add a destination</a>', $html);
        self::assertStringContainsString('<th>Name</th><th>Destination type</th><th>Where</th><th>Last test</th></tr>', $html);
        self::assertStringNotContainsString('Owner', $html, 'no Owner column');
        self::assertStringNotContainsString('Provider', $html);
        // SCREENS-4 V5 and V6: Last test in the list form, the name and the pill with its time whole.
        self::assertMatchesRegularExpression('#<td class="relical-nowrap"><a href="/destination\?id=d1">Storage two</a></td>\s*<td>SFTP server</td>\s*<td>backup2@sftp2\.example\.test, port 23, folder relical</td>\s*<td><span class="relical-nowrap"><span class="relical-pill relical-pill-ok">OK</span> today 11:00</span></td>#', $html);
        self::assertMatchesRegularExpression('#<td class="relical-nowrap"><a href="/destination\?id=d2">Backup host</a></td>\s*<td>SFTP server</td>\s*<td>relical@backup\.example\.test, port 22, folder relical</td>\s*<td><span class="relical-nowrap"><span class="relical-pill relical-pill-fail">Failed</span> today 09:00</span></td>#', $html);
        self::assertMatchesRegularExpression('#<td class="relical-nowrap"><a href="/destination\?id=d3">Local disk</a></td>\s*<td>A folder on this server</td>\s*<td>/var/backups/relical</td>\s*<td>&ndash;</td>#', $html);
        self::assertStringContainsString('3 items total', $html);
        self::assertSame(['Name', 'Destination type', 'Where', 'Last test'], DestinationsView::COLUMNS);

        $empty = self::render(self::VIEWS . 'destinations.phtml', [
            'tabs' => Tabs::admin('destinations', [self::class, 'url']), 'zone' => '', 'addUrl' => '/add', 'error' => '', 'rows' => [],
        ]);
        self::assertStringContainsString('<p>No destinations yet. A destination is where backups are stored.</p>', $empty);
        self::assertStringNotContainsString('<table', $empty);
        self::assertStringNotContainsString('items total', $empty, 'no "items total" on an empty list');
        self::assertStringContainsString('id="relical-add-destination"', $empty);
        self::assertSame('1 item total', DestinationsView::itemsTotal(1));

        $error = self::render(self::VIEWS . 'destinations.phtml', [
            'tabs' => Tabs::admin('destinations', [self::class, 'url']), 'zone' => '', 'addUrl' => '/add',
            'error' => 'The destinations could not be read: exit 1', 'rows' => [],
        ]);
        self::assertStringContainsString('<p class="relical-error">The destinations could not be read: exit 1</p>', $error);
        self::assertStringNotContainsString('No destinations yet', $error);
    }

    /** SCREENS-3.md 4a, 4b: Add a destination as a browser gets it, before its script runs. */
    public function testAddADestinationShowsTheRowsOf4a(): void
    {
        $html = self::addPage();

        self::assertStringNotContainsString('class="tabs"', $html, 'an inner page has no tab bar');
        self::assertStringContainsString('<label for="dest_name">Name&nbsp;<span class="required">*</span></label>', $html);
        self::assertStringContainsString('<label for="dest_type">Destination type&nbsp;<span class="required">*</span></label>', $html);
        self::assertStringContainsString('<label for="dest_path">Folder&nbsp;<span class="required">*</span></label>', $html);
        self::assertStringContainsString('<label for="dest_folder_path">Path&nbsp;<span class="required">*</span></label>', $html);
        self::assertStringContainsString('<label for="dest_port">Port&nbsp;</label>', $html);
        self::assertStringContainsString('<span class="hint">For example: Offsite backup server</span>', $html);
        self::assertStringContainsString('<span class="hint">Created if it does not exist. A folder name starts in the user&#039;s home folder; a name starting with / is a full path.</span>', $html);
        self::assertStringContainsString('<span class="hint">An absolute path on this server, for example a disk or share you mounted. Created if it does not exist.</span>', $html);
        self::assertStringContainsString('<input type="text" name="dest_port" id="dest_port" value="22" class="input-text">', $html, 'Port starts at 22');
        self::assertStringContainsString(
            '<select name="dest_type" id="dest_type">'
            . "\n    <option value=\"sftp\" selected=\"selected\">SFTP server</option>"
            . "\n    <option value=\"folder\">A folder on this server</option>"
            . "\n    <option value=\"s3\" disabled=\"disabled\">S3-compatible storage (not yet available)</option>"
            . "\n    <option value=\"other-cloud\" disabled=\"disabled\">Other cloud storage (not yet available)</option>"
            . "\n    <option value=\"rest\" disabled=\"disabled\">restic REST server (not yet available)</option>"
            . "\n    <option value=\"rclone\" disabled=\"disabled\">FTP and other services, through rclone (not yet available)</option>"
            . "\n</select>",
            $html
        );
        self::assertNoPreset($html);
        self::assertStringNotContainsString('id="relical-dest-type"', $html, 'the type is the select here');

        // Row 7: Sign in with.
        self::assertSame("Sign in with This server's key (recommended) Password (not yet available)", self::text(self::element($html, 'relical-dest-auth')));
        self::assertMatchesRegularExpression('#<input type="radio" id="relical-dest-auth-key" checked>#', $html);
        self::assertMatchesRegularExpression('#<label class="relical-choice relical-not-available"><input type="radio" id="relical-dest-auth-password" disabled> Password \(not yet available\)</label>#', $html);
        // Row 8: This server's key, with Copy and the helper.
        self::assertSame("This server's key Copy Add this line to the file .ssh/authorized_keys of this user on the backup server.", self::text(self::element($html, 'relical-dest-key')));
        self::assertStringContainsString('<label class="relical-label relical-label-live" for="relical-public-key">This server&#039;s key</label>', $html);
        self::assertStringContainsString('value="' . self::PUBLIC_KEY . '"', $html);
        self::assertStringContainsString('<button type="button" class="relical-button" id="relical-copy">Copy</button>', $html);
        // Row 9: Test.
        self::assertSame('Test Test connection Save runs the test again.', self::text(self::element($html, 'relical-dest-connection')));
        self::assertStringContainsString('<button type="button" class="relical-button" id="relical-test">Test connection</button>', $html);
        self::assertStringContainsString('<span class="relical-result relical-hint hint" id="relical-test-result" role="status"></span>', $html);
        // Rows 10 to 12: More options, its box with Belongs to and Use only to restore from.
        self::assertSame('› More options: who it belongs to, use only to restore from', self::text(self::element($html, 'relical-dest-more')));
        self::assertStringContainsString('<button type="button" class="relical-link" id="relical-dest-more" aria-expanded="false" aria-controls="relical-dest-more-box">', $html);
        self::assertSame(
            "Belongs to You, the server administrator A customer (not yet available) A customer's destination holds only that customer's subscriptions. "
            . 'Use only to restore from Never write to this destination (not yet available) Used to read the backups of an old server. Jobs cannot choose it.',
            self::text(self::element($html, 'relical-dest-more-box'))
        );
        self::assertMatchesRegularExpression('#<input type="radio" id="relical-dest-owner-you" checked> You, the server administrator</label>#', $html);
        self::assertMatchesRegularExpression('#<input type="radio" id="relical-dest-owner-customer" disabled> A customer \(not yet available\)</label>#', $html);
        self::assertMatchesRegularExpression('#<input type="checkbox" id="relical-dest-restore-only" disabled> Never write to this destination \(not yet available\)</label>#', $html);
        self::assertStringNotContainsString('relical-dest-restore-only" checked', $html, 'unticked');
        // Rows 7, 8, 11 and 12 post nothing: no control of the page's own rows has a name.
        self::assertSame(0, preg_match('/\sname="/', self::element($html, 'relical-dest')), 'the page\'s own rows post nothing');
        // The four greyed choices of the page say so, and none is checked.
        self::assertSame(3, substr_count(self::element($html, 'relical-dest'), '(not yet available)'));
        self::assertStringContainsString('<style type="text/css">' . "\n" . '.relical-not-available { color: #999; }', $html, 'the shared Not available yet style');

        // Check host key and its result line, in the HTML as it arrives.
        self::assertMatchesRegularExpression(
            '#<div id="relical-dest-host-key">\s*<button type="button" class="relical-button" id="relical-check-host-key">Check host key</button>\s*'
            . '<div id="relical-host-key-line"><span class="relical-result relical-hint hint" id="relical-host-key" role="status"></span></div>\s*</div>#',
            $html
        );

        $config = self::config($html);
        self::assertSame('add', $config['mode']);
        self::assertSame('', $config['id']);
        self::assertSame('', $config['type']);
        self::assertSame('/check', $config['checkUrl']);
        self::assertSame(['name' => 'dest_name', 'type' => 'dest_type', 'host' => 'dest_host', 'port' => 'dest_port', 'user' => 'dest_user', 'path' => 'dest_path', 'folder_path' => 'dest_folder_path', 'fingerprint' => 'dest_fingerprint'], $config['names']);
        self::assertSame(DestinationsView::typeRows(), $config['rows']);
        self::assertSame(['button' => 'relical-dest-more', 'box' => 'relical-dest-more-box'], $config['more']);
        // The page script posts with the form's own forgery token.
        self::assertStringContainsString("document.querySelector('input[name=\"forgery_protection_token\"]')", $html);

        $broken = self::render(self::VIEWS . 'destination-add.phtml', [
            'zone' => '', 'form' => '', 'checkUrl' => '/check', 'publicKey' => ['key' => '', 'error' => '/etc/relical/ssh/id_ed25519.pub is missing'],
        ]);
        self::assertStringContainsString('The public key could not be read: /etc/relical/ssh/id_ed25519.pub is missing', $broken);
    }

    /** SCREENS-3.md 4c: the words of the host key line, which the page script writes. */
    public function testTheHostKeyLineHasTheWordsOf4c(): void
    {
        $config = self::config(self::addPage());
        self::assertSame('Host key: ED25519', $config['words']['hostKey']);
        self::assertSame('Saving trusts this host key. If it changes later, backups stop until you check it again.', $config['words']['trusts']);
        self::assertSame('This is the trusted host key.', $config['words']['matches']);
        self::assertSame("This is not the trusted host key. Saving trusts this one instead. Save only if you know the backup server's key changed.", $config['words']['other']);
        self::assertSame('Checking…', $config['words']['checking']);
        self::assertSame('Testing…', $config['words']['testing']);
        self::assertSame('The server did not answer.', $config['words']['noAnswer']);
        self::assertSame('Port', $config['words']['port']);

        $script = PageMarkup::script(self::addPage(), 'relical-dest');
        // First line "Host key: ED25519 " then the fingerprint in the code style; the second line says what Save does with it.
        self::assertStringContainsString("line.textContent = cfg.words.hostKey + ' '; var code = document.createElement('span'); code.className = 'relical-code'; code.textContent = answer.fingerprint; line.appendChild(code);", $script);
        self::assertStringContainsString("note.className = 'relical-hint hint'; note.textContent = answer.trusted === 'same' ? cfg.words.matches : (answer.trusted === 'other' ? cfg.words.other : cfg.words.trusts); line.appendChild(note);", $script);
        // No answer, a refused field (the answer's message) or no answer from the page: the pill Failed and the message.
        self::assertStringContainsString('if (!answer.ok) { pill(line, false, answer.message || cfg.words.noAnswer); return; }', $script);
        self::assertStringContainsString("then(done, function () { done({ ok: false, message: cfg.words.noAnswer }); });", $script);
        // Typing in Host or Port clears the line and forgets the checked key.
        self::assertStringContainsString("['host', 'port'].forEach(function (key) { var input = field(key); if (input) { input.addEventListener('input', forget); } });", $script);
        self::assertStringNotContainsString('pinned', $script);
    }

    /** SCREENS-3.md 4a, 4b, 4d: what the page script does on Add a destination. */
    public function testThePageScriptShowsTheRowsOfTheChosenTypeAndPostsPerType(): void
    {
        $script = PageMarkup::script(self::addPage(), 'relical-dest');
        // The rows of the chosen type shown, the other's hidden; a change of type clears the test result and keeps Name.
        self::assertStringContainsString("function showType(type) { Object.keys(cfg.rows).forEach(function (each) { cfg.rows[each].forEach(function (part) { var row = rowOf(part); if (row) { row.style.display = each === type ? '' : 'none'; } }); }); }", $script);
        self::assertStringContainsString("var typeField = field('type'); var chosen = function () { return cfg.type !== '' ? cfg.type : (typeField ? typeField.value : 'sftp'); }; showType(chosen());", $script);
        self::assertStringContainsString("if (typeField) { typeField.addEventListener('change', function () { showType(chosen()); clearResult(); }); }", $script);
        self::assertStringNotContainsString("field('name')", $script, 'Name is never touched');
        // Changing Destination type, Host, Port, User, Folder or Path clears the result.
        self::assertStringContainsString("['host', 'port', 'user', 'path', 'folder_path'].forEach(function (key) { var input = field(key); if (input) { input.addEventListener('input', clearResult); } });", $script);
        // The test posts per type (4d).
        self::assertStringContainsString(
            "var params = chosen() === 'folder' ? { op: 'test', type: 'folder', id: cfg.id, path: value('folder_path') } : { op: 'test', type: 'sftp', id: cfg.id, host: value('host'), port: value('port'), user: value('user'), path: value('path'), fingerprint: fp ? fp.value : '' };",
            $script
        );
        // More options: closed at first, the arrow turned down while open.
        self::assertStringContainsString("var more = document.getElementById(cfg.more.button); var moreBox = document.getElementById(cfg.more.box); if (more && moreBox) { moreBox.hidden = true; more.addEventListener('click', function () { moreBox.hidden = !moreBox.hidden; more.setAttribute('aria-expanded', moreBox.hidden ? 'false' : 'true'); }); }", $script);
        self::assertStringContainsString('#relical-dest-more[aria-expanded="true"] .relical-more-arrow { display: inline-block; transform: rotate(90deg); }', self::addPage());
        self::assertStringContainsString('#relical-dest-more-box[hidden] { display: none; }', self::addPage());
    }

    /**
     * Host, Port and Check host key on one row (4a row 3; the owner, 12
     * November 2026: "Host key button should be next to the hostname
     * surely?"): the page script puts Host's error line, the word Port,
     * Port's own row and the box of Check host key into the Host row's
     * value, right after the Host field; Port's name box leaves the flow by
     * its row id. The rules were measured in the lab's browser
     * (browser-check.md, slice 3, findings 1 and 3): the Host row's value is
     * a wrapping flex line, Port's row gives its children to it, Port's
     * row draws no ::before or ::after (Plesk's ::after is a block that
     * broke the line after Port), and the errors take lines of their own
     * under the row. Since the visual pass (SCREENS-4 V4a) the line is on
     * one baseline, and since S4-V2 the host key result takes a line of its
     * own under the whole row, after the two errors, at the field column.
     */
    public function testHostPortAndCheckHostKeyStandOnOneRow(): void
    {
        $pages = ['add' => self::addPage(), 'edit' => self::savedPage(self::record('d1', 'Storage two', true, null), DestinationFakes::FINGERPRINT)];
        $rules = [
            '#dest_host-form-row > .field-value { display: flex; flex-wrap: wrap; align-items: baseline; }',
            '#dest_host-form-row > .field-value > #dest_host { margin-bottom: 0; }',
            '#dest_host-form-row #dest_port-form-row, #dest_host-form-row #dest_port-form-row > .field-value { display: contents; }',
            '#dest_host-form-row #dest_port-form-row::before, #dest_host-form-row #dest_port-form-row::after { content: none; display: none; }',
            // SCREENS-4 V4a (S4-V2): the host key box gives its button and its result line to the Host row's line.
            '#relical-dest-host-key { display: contents; }',
            '#relical-host-key { overflow-wrap: anywhere; }',
            // Under the row, each on a line of its own at the field column: Host's error, Port's error, the result.
            '#dest_host-errors, #dest_port-errors, #relical-host-key-line { flex: 0 0 100%; }',
            '#dest_host-errors { order: 5; } #dest_port-errors { order: 6; } #relical-host-key-line { order: 7; }',
            '#dest_host-form-row.error #dest_port-form-row:not(.error) #dest_port { border-color: #b5b5b5; background-color: #fff; }',
            // Kept from slice 3: Port's name box out of the flow, its width, the word Port's margin, the button's gap.
            '#dest_host-form-row #dest_port-form-row > .field-name { position: absolute; width: 1px; height: 1px; margin: 0; padding: 0; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }',
            '#dest_host-form-row #dest_port { width: 6em; }',
            '#relical-dest-port-word { margin: 0 6px 0 12px; }',
            '#relical-check-host-key { margin: 0 0 0 8px; vertical-align: baseline; white-space: nowrap; }',
        ];
        foreach ($pages as $mode => $html) {
            self::assertNotContains('#relical-dest-host-key', DestinationsView::formOrder($mode), $mode . ': no row of its own');
            self::assertSame(['box' => 'relical-dest-host-key', 'field' => 'dest_host', 'port' => 'dest_port'], self::config($html)['hostKey'], $mode);
            self::assertStringNotContainsString('<span class="relical-label">Host key</span>', $html, $mode);
            foreach ($rules as $rule) {
                self::assertStringContainsString("\n" . $rule . "\n", $html, $mode);
            }
            // Port's row, its value and the host key box are never drawn inline: Plesk's ::after of an inline row breaks the line.
            self::assertDoesNotMatchRegularExpression('/(#dest_port-form-row|#dest_port-form-row > \.field-value|#relical-dest-host-key) \{[^}]*display: inline[;\s]/', $html, $mode);
            // Port's name hides only once Port stands in the Host row beside the word "Port"; without the script Port keeps its own row and its name (layout rule 12).
            self::assertStringNotContainsString("\n#dest_port-form-row > .field-name", $html, $mode);
            $script = PageMarkup::script($html, 'relical-dest');
            // Host's error line first, right after Host: Plesk writes Host's error into the first .field-errors of the Host row's value.
            self::assertStringContainsString(
                "var hostKey = document.getElementById(cfg.hostKey.box); var hostField = document.querySelector('[name=\"' + cfg.hostKey.field + '\"]'); "
                . "var hostValue = hostField && hostField.closest ? hostField.closest('.field-value') : null; var portRow = rowOf(cfg.hostKey.port); "
                . "var hostErrors = document.getElementById(cfg.hostKey.field + '-errors'); "
                . 'if (hostValue && hostField.parentNode === hostValue) { var anchor = hostField; '
                . 'if (hostErrors && hostErrors.parentNode === hostValue) { hostValue.insertBefore(hostErrors, anchor.nextSibling); anchor = hostErrors; } '
                . "if (portRow) { var word = document.createElement('span'); word.id = 'relical-dest-port-word'; word.textContent = cfg.words.port; "
                . 'hostValue.insertBefore(word, anchor.nextSibling); hostValue.insertBefore(portRow, word.nextSibling); anchor = portRow; } if (hostKey) { hostValue.insertBefore(hostKey, anchor.nextSibling); } }',
                $script,
                $mode
            );
            $moved = strpos($script, 'hostValue.insertBefore(hostErrors, anchor.nextSibling)');
            self::assertNotFalse($moved, $mode);
            foreach (['hostValue.insertBefore(word, ', 'hostValue.insertBefore(portRow, ', 'hostValue.insertBefore(hostKey, '] as $later) {
                self::assertGreaterThan($moved, strpos($script, $later), $mode . ': Host\'s error line stands before ' . $later);
            }
        }
        // Both pages draw the Host row the same.
        self::assertNotSame('', self::hostRowStyle($pages['add']));
        self::assertSame(self::hostRowStyle($pages['add']), self::hostRowStyle($pages['edit']));
    }

    /**
     * Typing in Host or Port, and pressing Check host key, clear the field
     * errors of both rows, as they clear the host key line: a red "Check
     * the host key first" never stays under a host whose key was just
     * checked (browser-check.md, slice 3).
     */
    public function testTypingInHostOrPortAndCheckingTheKeyClearTheirFieldErrors(): void
    {
        foreach (['add' => self::addPage(), 'edit' => self::savedPage(self::record('d1', 'Storage two', true, null), DestinationFakes::FINGERPRINT)] as $mode => $html) {
            $script = PageMarkup::script($html, 'relical-dest');
            self::assertStringContainsString(
                "function clearErrors() { [cfg.hostKey.field, cfg.hostKey.port].forEach(function (name) { var span = document.getElementById(name + '-errors'); if (span) { span.textContent = ''; span.style.display = 'none'; } var row = document.getElementById(name + '-form-row'); if (row && row.classList) { row.classList.remove('error'); } }); }",
                $script,
                $mode
            );
            self::assertStringContainsString("var forget = function () { var fp = field('fingerprint'); if (fp) { fp.value = ''; } text(line, ''); clearErrors(); };", $script, $mode);
            self::assertStringContainsString("['host', 'port'].forEach(function (key) { var input = field(key); if (input) { input.addEventListener('input', forget); } });", $script, $mode);
            self::assertStringContainsString("check.addEventListener('click', function () { clearErrors(); text(line, cfg.words.checking);", $script, $mode);
        }
    }

    /** The style rules of the Host row on $html, in their order. */
    private static function hostRowStyle(string $html): string
    {
        preg_match_all('/^(#dest_\S*|#relical-dest-host-key|#relical-host-key|#relical-host-key-line|#relical-check-host-key|#relical-dest-port-word) .*$/m', $html, $m);

        return implode("\n", $m[0]);
    }

    /** SCREENS-3.md section 5: a saved SFTP destination's page. */
    public function testASavedSftpDestinationsPage(): void
    {
        $record = self::record('d1', 'Storage two', true, ['time' => DestinationFakes::NOW, 'ok' => true, 'message' => 'Connected.']);
        $html = self::savedPage($record, DestinationFakes::FINGERPRINT);

        self::assertStringNotContainsString('class="tabs"', $html);
        self::assertMatchesRegularExpression('#<td>Last test</td>\s*<td id="relical-dest-last-test"><span class="relical-pill relical-pill-ok">OK</span> 11 Nov 2026 11:00</td>#', $html);
        self::assertMatchesRegularExpression('#<td>Host key</td>\s*<td>trusted, <span class="relical-code">' . preg_quote(DestinationFakes::FINGERPRINT, '#') . '</span></td>#', $html);
        self::assertStringContainsString('<button type="button" class="relical-button" id="relical-probe">Test connection</button>', $html);
        self::assertStringContainsString('<span class="relical-button" aria-disabled="true" id="relical-dest-remove">Remove</span> <span class="relical-not-available">Not available yet</span>', $html);
        self::assertSame('Destination type SFTP server', self::text(self::element($html, 'relical-dest-type')));
        self::assertStringNotContainsString('name="dest_type"', $html, 'a saved type never changes');
        self::assertStringNotContainsString('relical-dest-connection', $html, 'no Test row: Test connection is in the toolbar');
        self::assertStringNotContainsString('Save runs the test again.', $html);
        self::assertStringContainsString('value="Storage two"', $html);
        self::assertStringContainsString('name="dest_host" id="dest_host" value="sftp2.example.test"', $html);
        self::assertStringContainsString('name="dest_port" id="dest_port" value="23"', $html);
        self::assertStringContainsString('name="dest_user" id="dest_user" value="backup2"', $html);
        self::assertStringContainsString('name="dest_path" id="dest_path" value="relical"', $html);
        self::assertStringNotContainsString('name="dest_folder_path"', $html);
        self::assertStringContainsString('id="relical-dest-auth"', $html);
        self::assertStringContainsString('id="relical-dest-key"', $html);
        self::assertStringContainsString('id="relical-check-host-key"', $html);
        self::assertStringContainsString('id="relical-dest-more-box"', $html);
        self::assertNoPreset($html);
        $config = self::config($html);
        self::assertSame('edit', $config['mode']);
        self::assertSame('d1', $config['id']);
        self::assertSame('sftp', $config['type']);
        self::assertSame(DestinationsView::formOrder('edit', 'sftp'), $config['order']);

        $failed = DestinationsView::facts(['last_test' => ['time' => DestinationFakes::NOW, 'ok' => false, 'message' => 'No answer.']] + $record, null, self::zone());
        $html = self::render(self::VIEWS . 'destination.phtml', [
            'zone' => '', 'destinationId' => 'd1', 'destinationType' => 'sftp', 'facts' => $failed, 'form' => '', 'checkUrl' => '/check', 'publicKey' => ['key' => self::PUBLIC_KEY, 'error' => ''],
        ]);
        self::assertStringContainsString('<span class="relical-pill relical-pill-fail">Failed</span> 11 Nov 2026 11:00 &middot; No answer.', $html);
        self::assertStringContainsString('<td>not trusted yet</td>', $html);
    }

    /** SCREENS-3.md section 5: a saved folder destination's page has Name and Path, and no host key. */
    public function testASavedFolderDestinationsPage(): void
    {
        $html = self::savedPage(self::folderRecord('d2', ['time' => DestinationFakes::NOW, 'ok' => true, 'message' => 'Written.']), null);

        self::assertSame('Destination type A folder on this server', self::text(self::element($html, 'relical-dest-type')));
        self::assertStringContainsString('name="dest_folder_path" id="dest_folder_path" value="/var/backups/relical"', $html);
        self::assertStringContainsString('<label for="dest_folder_path">Path&nbsp;<span class="required">*</span></label>', $html);
        foreach (['name="dest_host"', 'name="dest_port"', 'name="dest_user"', 'name="dest_path"', 'id="relical-dest-auth"', 'id="relical-dest-key"', 'id="relical-dest-host-key"', 'id="relical-check-host-key"', '<td>Host key</td>', 'relical-dest-connection'] as $sftpOnly) {
            self::assertStringNotContainsString($sftpOnly, $html, $sftpOnly);
        }
        self::assertStringContainsString('id="relical-probe"', $html);
        self::assertStringContainsString('id="relical-dest-remove"', $html);
        self::assertStringContainsString('id="relical-dest-more-box"', $html);
        $config = self::config($html);
        self::assertSame('folder', $config['type']);
        self::assertSame(['dest_name', '#relical-dest-type', 'dest_folder_path', '#relical-dest-more', '#relical-dest-more-box'], $config['order']);
    }

    /** A record saved by releases 1 to 3, with preset, opens as an SFTP server with its values. */
    public function testAnOlderRecordOpensAsAnSftpServer(): void
    {
        foreach (['release-1-preset-hetzner.json', 'release-2-preset-none.json', 'release-3.json'] as $file) {
            $record = DestinationRecord::decode((string) file_get_contents(__DIR__ . '/fixtures/destination-records/' . $file), 'd1');
            $html = self::savedPage($record, DestinationFakes::FINGERPRINT);
            self::assertSame('Destination type SFTP server', self::text(self::element($html, 'relical-dest-type')), $file);
            self::assertStringContainsString('name="dest_host" id="dest_host" value="' . $record['sftp']['host'] . '"', $html, $file);
            self::assertStringContainsString('name="dest_path" id="dest_path" value="' . $record['sftp']['path'] . '"', $html, $file);
            self::assertNoPreset($html);
        }
    }

    /**
     * The rows of the destination form that are no fields of Plesk's form
     * are placed by the page script, which must run once the form's markup
     * exists: it stands after the form and the rows, and places them in
     * 4a's order.
     */
    public function testTheDestinationPagesScriptStandsAfterTheFormAndPlacesTheRowsIn4asOrder(): void
    {
        $pages = [
            'add' => self::addPage(),
            'edit' => self::savedPage(self::record('d1', 'Storage two', true, null), null),
            'edit folder' => self::savedPage(self::folderRecord('d2', null), null),
        ];
        foreach ($pages as $mode => $html) {
            self::assertSame([], PageMarkup::scriptsBeforeForm($html), $mode);
            self::assertSame([], PageMarkup::duplicateIds($html), $mode);
            self::assertSame([], PageMarkup::orderedIdsAfterScript($html, 'relical-dest'), $mode);
            self::assertSame(1, substr_count($html, '<form'), $mode . ': one Plesk form');
            preg_match_all('#<button\b[^>]*>(.*?)</button>#s', $html, $buttons);
            foreach ($buttons[1] as $i => $inner) {
                if (!str_contains($buttons[0][$i], 'btn-send')) {
                    self::assertNotSame('', trim(strip_tags($inner)), $mode . ': no button without text');
                }
            }
            $config = self::config($html);
            foreach ($config['order'] as $part) {
                if ($part[0] === '#') {
                    self::assertSame(1, substr_count($html, 'id="' . substr($part, 1) . '"'), $mode . ' ' . $part);
                } else {
                    self::assertStringContainsString('name="' . $part . '"', $html, $mode . ' ' . $part);
                }
            }
        }
        self::assertSame(DestinationsView::formOrder('add'), self::config($pages['add'])['order']);
        // Test connection comes after the Host, Port, User and Folder it reads.
        $order = DestinationsView::formOrder('add');
        self::assertGreaterThan(array_search('dest_folder_path', $order, true), array_search('#relical-dest-connection', $order, true));
        self::assertGreaterThan(array_search('#relical-dest-connection', $order, true), array_search('#relical-dest-more', $order, true));
    }

    /**
     * What the page script does with its order list: it walks it and puts
     * each row after the one before it. The list alone proves nothing if
     * the script stops reading it.
     */
    public function testTheDestinationPagesScriptMovesTheRowsInItsOrder(): void
    {
        foreach (['add' => self::addPage(), 'edit' => self::savedPage(self::record('d1', 'Storage two', true, null), null)] as $mode => $html) {
            $script = PageMarkup::script($html, 'relical-dest');
            self::assertStringContainsString('function after(row, node) { if (row && node && row.parentNode) { row.parentNode.insertBefore(node, row.nextSibling); } }', $script, $mode);
            self::assertMatchesRegularExpression(
                '/var previous = null; cfg\.order\.forEach\(function \(part\) \{ var node = .*? if \(!node\) \{ return; \} after\(previous, node\); previous = node; \}\);/',
                $script,
                $mode . ': each row of the order list goes after the one before it'
            );
            self::assertStringContainsString("function rowOf(part) { if (part.charAt(0) === '#') { return document.getElementById(part.slice(1)); } var input = document.querySelector('[name=\"' + part + '\"]'); return input && input.closest ? input.closest('.form-row') : null; }", $script, $mode);
        }
    }

    public function testTheMessagesOfASave(): void
    {
        self::assertSame('Destination Storage two saved; test OK.', DestinationsView::saved('Storage two', true));
        self::assertSame('Destination saved; test OK.', DestinationsView::saved('Storage two', false));
        self::assertSame('Not saved: the test failed. Permission denied (publickey).', DestinationsView::notSaved('Permission denied (publickey). '));
        self::assertSame('Name is already used by another destination', DestinationsView::refusal('refused: Name is already used by another destination'));
        self::assertSame(
            '{"rev":3,"name":"B' . '\\' . 'u00fcro","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":""}',
            DestinationsView::savePayload(['name' => 'Büro'] + DestinationFakes::VALUES, '', 3)
        );
        self::assertSame(
            ['type' => 'sftp', 'rev' => 3, 'values' => ['name' => 'Büro'] + DestinationFakes::VALUES, 'fingerprint' => ''],
            DestinationRecord::savePayload(DestinationsView::savePayload(['name' => 'Büro'] + DestinationFakes::VALUES, '', 3), true),
            'what the page sends is what the script reads'
        );
        self::assertSame('Server time: UTC', DestinationsView::zoneLine(new DateTimeZone('UTC'), new DateTimeImmutable(DestinationFakes::NOW)));
        self::assertSame('Server time: UTC-3', DestinationsView::zoneLine(new DateTimeZone('America/Sao_Paulo'), new DateTimeImmutable(DestinationFakes::NOW)));
    }

    /**
     * Check host key sends only the host and port, as the page does before
     * User and Folder are typed. Found in the lab: Check host key answered
     * "User is required." on an empty User, so a key could never be
     * checked before it was typed.
     */
    public function testCheckHostKeySendsOnlyTheHostAndPort(): void
    {
        $sent = [];
        $run = static function (array $args) use (&$sent): array {
            $sent[] = $args[1];

            return ['code' => 0, 'data' => ['ok' => true, 'fingerprint' => DestinationFakes::FINGERPRINT, 'trusted' => 'none'], 'stdout' => '', 'stderr' => '', 'timed_out' => false];
        };
        DestinationsView::check(['op' => 'scan', 'id' => '', 'host' => ' sftp.example.test ', 'port' => '2222'], 'admin', $run);
        DestinationsView::check(['op' => 'scan', 'id' => 'd1', 'host' => 'sftp.example.test', 'port' => '22', 'user' => '', 'path' => ''], 'admin', $run);
        self::assertSame(['{"id":"","host":"sftp.example.test","port":2222}', '{"id":"d1","host":"sftp.example.test","port":22}'], $sent);
        self::assertSame(['id' => null, 'host' => 'sftp.example.test', 'port' => 2222], DestinationRecord::scanPayload($sent[0]), 'what the page sends is what the script reads');
        self::assertSame(['ok' => false, 'message' => 'User is required.'], DestinationsView::check(['op' => 'test', 'id' => '', 'host' => 'sftp.example.test', 'port' => '22', 'user' => '', 'path' => 'relical'], 'admin', $run));
        self::assertStringStartsWith('Port', DestinationsView::check(['op' => 'scan', 'id' => '', 'host' => 'sftp.example.test', 'port' => '70000'], 'admin', $run)['message']);
    }

    /**
     * Relical for Plesk is standalone: the destination code and pages never
     * name a storage company (the owner, 12 November 2026: a preset for one
     * storage company makes no sense in a generic product).
     */
    public function testNoStorageCompanyIsNamed(): void
    {
        $root = __DIR__ . '/../plib/';
        $files = [
            'library/Relical/DestinationRecord.php', 'library/Relical/DestinationStore.php', 'library/Relical/DestinationSave.php',
            'library/Relical/DestinationUse.php', 'library/Relical/FolderPath.php',
            'library/Relical/DestinationsView.php', 'library/Relical/KnownHosts.php', 'library/Relical/ConnectionTest.php',
            'library/Relical/Tabs.php', 'scripts/destinations.php',
            'views/scripts/index/destinations.phtml', 'views/scripts/index/destination-add.phtml', 'views/scripts/index/destination.phtml',
            'views/scripts/index/_destination-tools.phtml', 'views/scripts/index/_destination-style.phtml',
        ];
        $texts = [];
        foreach ($files as $file) {
            $texts[$file] = (string) file_get_contents($root . $file);
        }
        $controller = (string) file_get_contents($root . 'controllers/IndexController.php');
        $start = strpos($controller, '// ----- destinations');
        $end = strpos($controller, 'GET: asks to confirm a backup');
        self::assertNotFalse($start);
        self::assertNotFalse($end);
        $texts['the controller\'s destination actions'] = substr($controller, $start, $end - $start);

        $found = [];
        foreach ($texts as $file => $text) {
            // The route id s-destination-storagebox names a screen of CONTENT, not a company.
            $text = str_replace('s-destination-storagebox', '', $text);
            if (preg_match_all('/storage[\s_-]*box|hetzner|unnnnnn|backblaze|wasabi|amazon|google drive|dropbox|onedrive/i', $text, $m, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($m[0] as [$word, $offset]) {
                    $line = substr($text, (int) strrpos(substr($text, 0, $offset), "\n") + 1);
                    $found[] = $file . ': ' . trim(strtok($line, "\n"));
                }
            }
        }
        self::assertSame([], $found);
        // The preset is gone: only DestinationRecord names it, to read a record or a payload of an earlier package.
        foreach ($texts as $file => $text) {
            if ($file !== 'library/Relical/DestinationRecord.php') {
                self::assertStringNotContainsStringIgnoringCase('preset', $text, $file);
            }
        }
        self::assertStringNotContainsString('PRESETS', $texts['library/Relical/DestinationRecord.php']);
        self::assertStringNotContainsString('PRESET_NONE', $texts['library/Relical/DestinationRecord.php']);

        // Every message the pages can show for a destination, and every refusal of its fields.
        $messages = array_merge(
            array_values(DestinationRecord::errors(['name' => '', 'host' => 'X', 'port' => 0, 'user' => '@', 'path' => '..'])),
            array_values(DestinationRecord::errors(['type' => 'folder', 'name' => '', 'folder_path' => '/var/www/vhosts/x'])),
            array_values(DestinationsView::typeOptions()),
            [DestinationsView::saved('x', true), DestinationsView::saved('x', false), DestinationsView::notSaved('x'), DestinationsView::EMPTY]
        );
        foreach ($messages as $message) {
            self::assertStringNotContainsStringIgnoringCase('storage box', $message);
            self::assertStringNotContainsStringIgnoringCase('hetzner', $message);
        }
    }

    /** Add a destination and a destination's page as a browser gets them: no preset in any form. */
    private static function assertNoPreset(string $html): void
    {
        self::assertStringNotContainsString('Preset', $html, 'no Preset row');
        self::assertStringNotContainsString('dest_preset', $html, 'no element named dest_preset');
        self::assertArrayNotHasKey('presets', self::config($html), 'no preset data in the page script\'s config');
        foreach (['Hetzner', 'Storage Box', 'uNNNNNN', 'storagebox'] as $word) {
            self::assertStringNotContainsStringIgnoringCase($word, $html);
        }
        self::assertStringNotContainsString('showPreset', $html);
        self::assertStringNotContainsString('placeholder', $html);
    }

    /** @return array<string, mixed> the page script's configuration */
    private static function config(string $html): array
    {
        self::assertSame(1, preg_match('/<div id="relical-dest" data-config="([^"]*)">/', $html, $m));

        return json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true, 512, JSON_THROW_ON_ERROR);
    }
}
