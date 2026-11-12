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
 * IndexController hands them, in CONTENT's words (s-destinations,
 * s-destination-add, s-destination-storagebox), and the scan that keeps
 * "Storage Box" to the preset.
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
    private static function record(string $id, string $name, string $preset, ?array $test): array
    {
        $values = $preset === 'hetzner' ? DestinationFakes::BOX : DestinationFakes::VALUES;

        return DestinationRecord::create($id, ['name' => $name, 'preset' => $preset] + $values, $test ?? ['time' => DestinationFakes::NOW, 'ok' => true, 'message' => 'Connected.'], 'admin', DestinationFakes::NOW)
            + ['last_test' => $test];
    }

    /** The form as pm_Form_Simple would draw its elements, enough for the page to name them. */
    private static function form(?array $record): string
    {
        $html = '';
        foreach (DestinationsView::formFields($record) as $field) {
            $html .= sprintf('<div class="form-row"><label>%s%s</label>', $field['label'], $field['required'] ? ' *' : '');
            if ($field['type'] === 'select') {
                $html .= '<select name="' . $field['name'] . '">';
                foreach ($field['options'] as $value => $label) {
                    $html .= sprintf('<option value="%s"%s>%s</option>', $value, $value === $field['value'] ? ' selected' : '', $label);
                }
                $html .= '</select>';
            } else {
                $html .= sprintf('<input name="%s" value="%s">', $field['name'], htmlspecialchars($field['value']));
            }
            $html .= '</div>';
        }

        return PageMarkup::pleskForm($html);
    }

    private static function zone(): DateTimeZone
    {
        return new DateTimeZone('Africa/Johannesburg');
    }

    public function testTheTabFrameHasOverviewJobsAndDestinationsWithTheCurrentOneMarked(): void
    {
        $tabs = Tabs::admin('destinations', [self::class, 'url']);

        self::assertSame(['Overview', 'Jobs', 'Destinations'], array_column($tabs, 'title'));
        self::assertSame([false, false, true], array_column($tabs, 'active'));
        self::assertSame(['/modules/relical/index.php/index/index', '/modules/relical/index.php/jobs/index', '/modules/relical/index.php/index/destinations'], array_column($tabs, 'link'));
        self::assertSame([true, false, false], array_column(Tabs::admin('overview', [self::class, 'url']), 'active'));
        $this->expectException(\InvalidArgumentException::class);
        Tabs::admin('settings', [self::class, 'url']);
    }

    public function testTheOverviewDrawsTheTabBarAndTheSettingsPageNone(): void
    {
        self::assertStringContainsString("?>\n<?php echo \$this->renderTabs(\$this->tabs); ?>\n", (string) file_get_contents(self::VIEWS . 'index.phtml'), 'always, outside any condition');
        // The 0.3.0 page at index/settings is an inner page, unchanged: no tab bar.
        self::assertStringNotContainsString('renderTabs', (string) file_get_contents(self::VIEWS . 'settings.phtml'));
    }

    public function testTheDestinationsTabListsTheRecords(): void
    {
        $records = [
            self::record('d2', 'Backup host', 'none', ['time' => '2026-11-11T07:00:00Z', 'ok' => false, 'message' => 'No answer.']),
            self::record('d1', 'Storage two', 'hetzner', ['time' => DestinationFakes::NOW, 'ok' => true, 'message' => 'Connected.']),
        ];
        $html = self::render(self::VIEWS . 'destinations.phtml', [
            'tabs' => Tabs::admin('destinations', [self::class, 'url']),
            'zone' => DestinationsView::zoneLine(self::zone(), new DateTimeImmutable(DestinationFakes::NOW)),
            'addUrl' => '/add',
            'error' => '',
            'rows' => DestinationsView::rows($records, static fn (string $id): string => '/destination?id=' . $id, self::zone()),
        ]);

        self::assertStringContainsString('<li class="active"><a href="/modules/relical/index.php/index/destinations">Destinations</a></li>', $html);
        self::assertStringContainsString('Server time: SAST (UTC+2)', $html);
        self::assertMatchesRegularExpression('#<a class="relical-button relical-primary" href="/add">Add destination</a>#', $html);
        self::assertMatchesRegularExpression('#<th>Name</th><th>Destination type</th><th>Owner</th><th>Last test</th></tr>#', $html);
        foreach (['Restore only', 'Recovery file', 'Used by', 'Stored'] as $notBuilt) {
            self::assertStringNotContainsString($notBuilt, $html, 'a column not built in this version is left off');
        }
        self::assertMatchesRegularExpression('#<a href="/destination\?id=d1">Storage two</a></td>\s*<td>SFTP \(Hetzner Storage Box\)</td>\s*<td>Provider</td>\s*<td><span class="relical-pill relical-pill-ok">OK</span> 11 Nov 2026 11:00</td>#', $html);
        self::assertMatchesRegularExpression('#<a href="/destination\?id=d2">Backup host</a></td>\s*<td>SFTP</td>\s*<td>Provider</td>\s*<td><span class="relical-pill relical-pill-fail">Failed</span> 11 Nov 2026 09:00</td>#', $html);
        self::assertStringContainsString('2 items total', $html);

        $empty = self::render(self::VIEWS . 'destinations.phtml', [
            'tabs' => Tabs::admin('destinations', [self::class, 'url']), 'zone' => '', 'addUrl' => '/add', 'error' => '', 'rows' => [],
        ]);
        self::assertStringContainsString('No destinations yet.', $empty);
        self::assertStringContainsString('0 items total', $empty);
        self::assertSame('1 item total', DestinationsView::itemsTotal(1));
    }

    public function testAddDestinationShowsTheFormInContentsWords(): void
    {
        $html = self::render(self::VIEWS . 'destination-add.phtml', [
            'zone' => 'Server time: SAST (UTC+2)',
            'form' => self::form(null),
            'checkUrl' => '/check',
            'publicKey' => ['key' => self::PUBLIC_KEY, 'error' => ''],
        ]);

        self::assertStringNotContainsString('class="tabs"', $html, 'an inner page has no tab bar');
        foreach (['Name *', 'Preset', 'Host *', 'Port', 'User *', 'Path *'] as $label) {
            self::assertStringContainsString('<label>' . $label . '</label>', $html);
        }
        self::assertStringContainsString('<option value="none" selected>None</option><option value="hetzner">Hetzner Storage Box</option>', $html);
        self::assertStringContainsString('<input name="dest_port" value="22">', $html);
        self::assertMatchesRegularExpression('#<span class="relical-label">Destination type</span><span>SFTP</span>#', $html);
        self::assertMatchesRegularExpression('#<span class="relical-label">Authentication</span><span>This server&\#039;s key</span>#', $html);
        self::assertMatchesRegularExpression('#<label class="relical-label" for="relical-public-key">This server&\#039;s public key</label>#', $html);
        self::assertStringContainsString('value="' . self::PUBLIC_KEY . '"', $html);
        self::assertStringContainsString('<button type="button" class="relical-button" id="relical-copy">Copy</button>', $html);
        self::assertStringContainsString('Add it to <span class="relical-code">authorized_keys</span> of the SFTP user', $html);
        self::assertStringContainsString('>Check host key</button>', $html);
        self::assertMatchesRegularExpression('#<span class="relical-label">Owner</span><span>Provider</span>#', $html);
        self::assertStringContainsString('>Test connection</button>', $html);
        self::assertStringContainsString('<span class="relical-hint">Save also runs the test</span>', $html);
        foreach (['Restore only', 'Remove', 'A client'] as $notBuilt) {
            self::assertStringNotContainsString($notBuilt, $html);
        }

        $config = self::config($html);
        self::assertSame('add', $config['mode']);
        self::assertSame('', $config['id']);
        self::assertSame('/check', $config['checkUrl']);
        self::assertSame('Saving trusts this key', $config['words']['trusts']);
        self::assertSame('Host key fingerprint:', $config['words']['fingerprint']);
        self::assertSame(['port' => 23, 'path' => 'relical', 'host_hint' => 'uNNNNNN.your-storagebox.de', 'user_hint' => 'uNNNNNN', 'user_help' => 'uNNNNNN or uNNNNNN-subN'], $config['presets']['hetzner']);
        self::assertSame(['name' => 'dest_name', 'preset' => 'dest_preset', 'host' => 'dest_host', 'port' => 'dest_port', 'user' => 'dest_user', 'path' => 'dest_path', 'fingerprint' => 'dest_fingerprint'], $config['names']);
        // The page script posts with the form's own forgery token.
        self::assertStringContainsString("document.querySelector('input[name=\"forgery_protection_token\"]')", $html);

        $broken = self::render(self::VIEWS . 'destination-add.phtml', [
            'zone' => '', 'form' => '', 'checkUrl' => '/check', 'publicKey' => ['key' => '', 'error' => '/etc/relical/ssh/id_ed25519.pub is missing'],
        ]);
        self::assertStringContainsString('The public key could not be read: /etc/relical/ssh/id_ed25519.pub is missing', $broken);
    }

    public function testADestinationsPageShowsItsFactsAndTheSavedValues(): void
    {
        $record = self::record('d1', 'Storage two', 'hetzner', ['time' => DestinationFakes::NOW, 'ok' => true, 'message' => 'Connected.']);
        $html = self::render(self::VIEWS . 'destination.phtml', [
            'zone' => 'Server time: SAST (UTC+2)',
            'destinationId' => 'd1',
            'facts' => DestinationsView::facts($record, DestinationFakes::FINGERPRINT, self::zone()),
            'form' => self::form($record),
            'checkUrl' => '/check',
            'publicKey' => ['key' => self::PUBLIC_KEY, 'error' => ''],
        ]);

        self::assertStringNotContainsString('class="tabs"', $html);
        self::assertMatchesRegularExpression('#<td>Last test</td>\s*<td><span class="relical-pill relical-pill-ok">OK</span> 11 Nov 2026 11:00</td>#', $html);
        self::assertMatchesRegularExpression('#<td>Host key</td>\s*<td>trusted, <span class="relical-code">' . preg_quote(DestinationFakes::FINGERPRINT, '#') . '</span></td>#', $html);
        self::assertStringContainsString('<button type="button" class="relical-button" id="relical-probe">Test connection</button>', $html);
        self::assertStringContainsString('>Check host key</button>', $html);
        self::assertStringContainsString('<input name="dest_name" value="Storage two">', $html);
        self::assertStringContainsString('<option value="hetzner" selected>Hetzner Storage Box</option>', $html);
        self::assertStringContainsString('<input name="dest_host" value="u000000-sub1.your-storagebox.example">', $html);
        self::assertStringContainsString('<input name="dest_port" value="23">', $html);
        self::assertStringContainsString('<input name="dest_user" value="u000000-sub1">', $html);
        self::assertStringContainsString('<input name="dest_path" value="relical">', $html);
        self::assertMatchesRegularExpression('#<span class="relical-label">Destination type</span><span>SFTP</span>#', $html);
        self::assertStringContainsString('Add it to <span class="relical-code">authorized_keys</span> of the SFTP user', $html);
        self::assertStringNotContainsString('Save also runs the test', $html, 'Test connection is in the toolbar here');
        foreach (['Stored', 'Used by', 'Held copies', 'Recovery file', 'Restore only', 'Remove'] as $notBuilt) {
            self::assertStringNotContainsString($notBuilt, $html);
        }
        $config = self::config($html);
        self::assertSame('edit', $config['mode']);
        self::assertSame('d1', $config['id']);
        self::assertSame('matches the trusted key', $config['words']['matches']);

        $failed = DestinationsView::facts(['last_test' => ['time' => DestinationFakes::NOW, 'ok' => false, 'message' => 'No answer.']] + $record, null, self::zone());
        $html = self::render(self::VIEWS . 'destination.phtml', [
            'zone' => '', 'destinationId' => 'd1', 'facts' => $failed, 'form' => '', 'checkUrl' => '/check', 'publicKey' => ['key' => self::PUBLIC_KEY, 'error' => ''],
        ]);
        self::assertStringContainsString('<span class="relical-pill relical-pill-fail">Failed</span> 11 Nov 2026 11:00 &middot; No answer.', $html);
        self::assertStringContainsString('<td>not trusted yet</td>', $html);
    }

    /**
     * The rows of the destination form that are no fields of Plesk's form
     * are placed by the page script, which must run once the form's markup
     * exists: it stands after the form, and places them in CONTENT's order
     * (s-destination-add; the destination page has no Connection row, its
     * Test connection stands above the form).
     */
    public function testTheDestinationPagesScriptStandsAfterTheFormAndPlacesTheRowsInContentsOrder(): void
    {
        $record = self::record('d1', 'Storage two', 'hetzner', null);
        $pages = [
            'add' => self::render(self::VIEWS . 'destination-add.phtml', [
                'zone' => '', 'form' => self::form(null), 'checkUrl' => '/check', 'publicKey' => ['key' => self::PUBLIC_KEY, 'error' => ''],
            ]),
            'edit' => self::render(self::VIEWS . 'destination.phtml', [
                'zone' => '', 'destinationId' => 'd1', 'facts' => DestinationsView::facts($record, null, self::zone()), 'form' => self::form($record),
                'checkUrl' => '/check', 'publicKey' => ['key' => self::PUBLIC_KEY, 'error' => ''],
            ]),
        ];
        $order = ['dest_name', '#relical-dest-type', 'dest_preset', 'dest_host', 'dest_port', 'dest_user', 'dest_path',
            '#relical-dest-auth', '#relical-dest-key', '#relical-dest-host-key', '#relical-dest-owner'];
        foreach ($pages as $mode => $html) {
            self::assertSame([], PageMarkup::scriptsBeforeForm($html), $mode);
            self::assertSame([], PageMarkup::duplicateIds($html), $mode);
            $config = self::config($html);
            $expected = $mode === 'add' ? array_merge($order, ['#relical-dest-connection']) : $order;
            self::assertSame($expected, $config['order'], $mode);
            foreach ($config['order'] as $part) {
                if ($part[0] === '#') {
                    self::assertSame(1, substr_count($html, 'id="' . substr($part, 1) . '"'), $mode . ' ' . $part);
                } else {
                    self::assertStringContainsString('name="' . $part . '"', $html, $mode . ' ' . $part);
                }
            }
        }
        self::assertStringNotContainsString('relical-dest-connection', $pages['edit']);
        // Check host key and Test connection come after the Host, Port and User they read.
        $add = $pages['add'];
        self::assertLessThan(strpos($add, 'id="relical-dest-host-key"'), strpos($add, 'id="relical-dest-auth"'));
        self::assertLessThan(strpos($add, 'id="relical-dest-connection"'), strpos($add, 'id="relical-dest-owner"'));
    }

    /**
     * What the page script does with its order list: it walks it and puts
     * each row after the one before it. The list alone proves nothing if
     * the script stops reading it.
     */
    public function testTheDestinationPagesScriptMovesTheRowsInItsOrder(): void
    {
        $pages = [
            'add' => self::render(self::VIEWS . 'destination-add.phtml', [
                'zone' => '', 'form' => self::form(null), 'checkUrl' => '/check', 'publicKey' => ['key' => self::PUBLIC_KEY, 'error' => ''],
            ]),
            'edit' => self::render(self::VIEWS . 'destination.phtml', [
                'zone' => '', 'destinationId' => 'd1', 'facts' => DestinationsView::facts(self::record('d1', 'Storage two', 'hetzner', null), null, self::zone()),
                'form' => self::form(self::record('d1', 'Storage two', 'hetzner', null)), 'checkUrl' => '/check', 'publicKey' => ['key' => self::PUBLIC_KEY, 'error' => ''],
            ]),
        ];
        foreach ($pages as $mode => $html) {
            self::assertMatchesRegularExpression(
                '/function after\(row, node\) \{ if \(row && node && row\.parentNode\) \{ row\.parentNode\.insertBefore\(node, row\.nextSibling\); \} \}/',
                PageMarkup::script($html, 'relical-dest'),
                $mode . ': after() puts a node after a row'
            );
            self::assertMatchesRegularExpression(
                '/var previous = null; cfg\.order\.forEach\(function \(part\) \{ var node = .*? if \(!node\) \{ return; \} after\(previous, node\); previous = node; \}\);/',
                PageMarkup::script($html, 'relical-dest'),
                $mode . ': each row of the order list goes after the one before it'
            );
        }
    }

    public function testTheMessagesOfASave(): void
    {
        self::assertSame('Destination Storage two saved; test OK', DestinationsView::saved('Storage two', true));
        self::assertSame('Destination saved; test OK', DestinationsView::saved('Storage two', false));
        self::assertSame(
            "Not saved: the test failed. Permission denied (publickey). Add this server's public key to authorized_keys of the SFTP user, check the host key, and save again.",
            DestinationsView::notSaved('Permission denied (publickey).')
        );
        self::assertSame('Name is already used by another destination', DestinationsView::refusal('refused: Name is already used by another destination'));
        self::assertSame(
            '{"rev":3,"name":"B' . '\\' . 'u00fcro","preset":"none","host":"backup.example.test","port":22,"user":"relical","path":"relical","fingerprint":""}',
            DestinationsView::savePayload(['name' => 'Büro'] + DestinationFakes::VALUES, '', 3)
        );
        self::assertSame(
            ['rev' => 3, 'values' => ['name' => 'Büro'] + DestinationFakes::VALUES, 'fingerprint' => ''],
            DestinationRecord::savePayload(DestinationsView::savePayload(['name' => 'Büro'] + DestinationFakes::VALUES, '', 3), true),
            'what the page sends is what the script reads'
        );
        self::assertSame('Server time: UTC', DestinationsView::zoneLine(new DateTimeZone('UTC'), new DateTimeImmutable(DestinationFakes::NOW)));
        self::assertSame('Server time: UTC-3', DestinationsView::zoneLine(new DateTimeZone('America/Sao_Paulo'), new DateTimeImmutable(DestinationFakes::NOW)));
    }

    /**
     * The page script's buttons (destination-check). Check host key sends
     * only the host and port, as the page does before User and Path are
     * typed; Test connection sends every connection field and the key.
     * Found in the lab: Check host key answered "User is required." on an
     * empty User, so a key could never be checked before it was typed.
     */
    public function testTheButtonsPayloadsTakeWhatThePageSends(): void
    {
        $scan = DestinationsView::checkPayload('scan', ['op' => 'scan', 'id' => '', 'host' => ' sftp.example.test ', 'port' => '2222']);
        self::assertSame('{"id":"","host":"sftp.example.test","port":2222}', $scan);
        self::assertSame(['id' => null, 'host' => 'sftp.example.test', 'port' => 2222], DestinationRecord::scanPayload($scan), 'what the page sends is what the script reads');
        self::assertSame(
            '{"id":"d1","host":"sftp.example.test","port":22}',
            DestinationsView::checkPayload('scan', ['id' => 'd1', 'host' => 'sftp.example.test', 'port' => '22', 'user' => '', 'path' => '']),
            'an empty User or Path does not stop Check host key'
        );

        $test = DestinationsView::checkPayload('test', ['id' => '', 'host' => 'sftp.example.test', 'port' => '2222', 'user' => 'u000000-sub1', 'path' => 'relical', 'fingerprint' => DestinationFakes::FINGERPRINT]);
        self::assertSame(
            ['id' => null, 'connection' => ['host' => 'sftp.example.test', 'port' => 2222, 'user' => 'u000000-sub1', 'path' => 'relical'], 'fingerprint' => DestinationFakes::FINGERPRINT],
            DestinationRecord::testPayload($test)
        );

        foreach ([
            ['scan', ['host' => '', 'port' => '22'], 'Host is required'],
            ['scan', ['host' => 'sftp.example.test', 'port' => '70000'], 'Port'],
            ['test', ['host' => 'sftp.example.test', 'port' => '22', 'user' => '', 'path' => 'relical'], 'User is required'],
            ['probe', ['host' => 'sftp.example.test'], 'Unknown request'],
        ] as [$op, $post, $message]) {
            try {
                DestinationsView::checkPayload($op, $post);
                self::fail("$op with " . json_encode($post) . ' was not refused');
            } catch (\InvalidArgumentException $e) {
                self::assertStringStartsWith($message, $e->getMessage());
            }
        }
    }

    /**
     * Relical for Plesk is standalone: the destination code and pages never
     * name a storage company, apart from the Hetzner Storage Box preset.
     */
    public function testStorageBoxAppearsOnlyInThePreset(): void
    {
        $root = __DIR__ . '/../plib/';
        $files = [
            'library/Relical/DestinationRecord.php', 'library/Relical/DestinationStore.php', 'library/Relical/DestinationSave.php',
            'library/Relical/DestinationUse.php',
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
            if (preg_match_all('/storage[\s_-]*box/i', $text, $m, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($m[0] as [$word, $offset]) {
                    $line = substr($text, (int) strrpos(substr($text, 0, $offset), "\n") + 1);
                    $found[] = $file . ': ' . trim(strtok($line, "\n"));
                }
            }
        }
        self::assertSame([
            "library/Relical/DestinationRecord.php: 'label' => 'Hetzner Storage Box', 'port' => 23, 'path' => 'relical',",
            "library/Relical/DestinationRecord.php: 'host_hint' => 'uNNNNNN.your-storagebox.de', 'user_hint' => 'uNNNNNN', 'user_help' => 'uNNNNNN or uNNNNNN-subN',",
        ], $found);

        // Every message the pages can show for a destination, and every refusal of its fields.
        $messages = array_merge(
            array_values(DestinationRecord::errors(['name' => '', 'preset' => 'x', 'host' => 'X', 'port' => 0, 'user' => '@', 'path' => '..'])),
            [DestinationsView::saved('x', true), DestinationsView::saved('x', false), DestinationsView::notSaved('x'), DestinationsView::EMPTY]
        );
        foreach ($messages as $message) {
            self::assertStringNotContainsStringIgnoringCase('storage box', $message);
        }
    }

    /** @return array<string, mixed> the page script's configuration */
    private static function config(string $html): array
    {
        self::assertSame(1, preg_match('/<div id="relical-dest" data-config="([^"]*)">/', $html, $m));

        return json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true, 512, JSON_THROW_ON_ERROR);
    }
}
