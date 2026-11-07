<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Relical\Whmcs\Tests\Stubs\HookRegistry;
use WHMCS\Module\Server\Relical\Admin\AddonView;
use WHMCS\Module\Server\Relical\Support\Settings;
use WHMCS\Module\Server\Relical\Text\ClientText;
use WHMCS\Module\Server\Relical\Whmcs\DateFormat;

/**
 * The administrator documentation (plan W22, D8): README.md,
 * docs/INSTALL.md and docs/BILLING.md. An administrator installs and runs
 * the module from these alone, so every setting the module reads and every
 * hook it registers must be explained there, and the documents must hold
 * example names only and no tax wording in what a client's invoice shows.
 */
final class DocumentationTest extends ModuleTestCase
{
    private const ROOT = __DIR__ . '/../..';

    private const DOCUMENTS = ['README.md', 'docs/INSTALL.md', 'docs/BILLING.md'];

    /** The settings of plan 4.2, in its order. */
    private const PLAN_SETTINGS = [
        'archive_addon_id',
        'archive_block_price',
        'archive_prices_other',
        'archive_block_gb',
        'archive_floor_blocks',
        'archive_billed_size',
        'recovery_fee',
        'stale_alert_days',
        'catchup_days',
        'pending_alert_hours',
        'overdue_fallback',
        'scope_client_ids',
        'billing_paused',
        'verbose_usage_log',
        'tls_pins',
        'alert_type',
    ];

    /** Hosts a document may name: WHMCS's and Plesk's documentation, and example hosts. */
    private const ALLOWED_HOSTS = [
        'developers.whmcs.com',
        'docs.whmcs.com',
        'docs.plesk.com',
        'semver.org',
        'www.gnu.org',
    ];

    private static function read(string $document): string
    {
        $path = self::ROOT . '/' . $document;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    public function testTheModuleReadsExactlyThePlansSettings(): void
    {
        // A setting added to the code without the plan (or the reverse)
        // fails here, so the next test cannot pass on a stale list.
        self::assertSame(self::PLAN_SETTINGS, Settings::KEYS);
        self::assertSame(self::PLAN_SETTINGS, array_keys(relicalbilling_config()['fields']));
    }

    public function testInstallGuideExplainsEverySettingByKeyAndByItsLabel(): void
    {
        $guide = self::read('docs/INSTALL.md');
        foreach (relicalbilling_config()['fields'] as $key => $field) {
            self::assertStringContainsString('`' . $key . '`', $guide, 'docs/INSTALL.md does not name the setting ' . $key);
            self::assertStringContainsString(
                (string) $field['FriendlyName'],
                $guide,
                'docs/INSTALL.md does not give the label of ' . $key . ' as the Configure page shows it'
            );
        }
    }

    public function testInstallGuideExplainsEveryHookTheAddonModuleRegisters(): void
    {
        $this->loadHooks();
        $hooks = array_keys(HookRegistry::all());
        self::assertNotSame([], $hooks);

        $guide = self::read('docs/INSTALL.md');
        foreach ($hooks as $hook) {
            self::assertStringContainsString('`' . $hook . '`', $guide, 'docs/INSTALL.md does not name the hook ' . $hook);
        }
    }

    public function testInstallGuideNamesTheAddonsButtons(): void
    {
        $guide = self::read('docs/INSTALL.md');
        foreach (array_keys(AddonView::buttons()) as $label) {
            self::assertStringContainsString('"' . $label . '"', $guide);
        }
    }

    public function testInstallGuideStatesTheKeysFullReachAndItsRotation(): void
    {
        $guide = self::read('docs/INSTALL.md');
        self::assertStringContainsString('plesk bin secret_key --create -ip-address', $guide);
        self::assertStringContainsString('plesk bin secret_key --delete', $guide);
        self::assertStringContainsString('full XML API rights of the Plesk administrator', $guide);
        self::assertDoesNotMatchRegularExpression(
            '/key[^.\n]*\b(only|limited to|restricted to)\b[^.\n]*Relical/i',
            $guide,
            'docs/INSTALL.md describes the secret key as limited to Relical'
        );
    }

    public function testTheOldKeyIsDeletedByAValueTheAdministratorStillHolds(): void
    {
        // Plesk keeps only a hash of a key and WHMCS's server record holds
        // the only other copy, so every step that deletes a key must come
        // before the step that replaces or removes that copy, and must use
        // a value kept outside WHMCS.
        $guide = self::read('docs/INSTALL.md');
        self::assertStringContainsString('Store it in your password manager now', $guide);

        $rotation = self::section($guide, '### Rotating the key');
        $taken = strpos($rotation, 'current key\'s value from your password manager');
        $replaced = strpos($rotation, 'put the new key in the **Password** field');
        $deleted = strpos($rotation, 'secret_key --delete -key <old key>');
        self::assertIsInt($taken, 'the rotation does not take the old key from the password manager');
        self::assertIsInt($replaced);
        self::assertIsInt($deleted);
        self::assertLessThan($replaced, $taken, 'the rotation replaces WHMCS\'s copy before the old key is taken');
        self::assertStringContainsString('by the value from step 1', $rotation);

        $uninstall = self::section($guide, '## 15. Uninstalling');
        $deleted = strpos($uninstall, 'secret_key --delete -key <key>');
        $removed = strpos($uninstall, 'Remove the server records');
        self::assertIsInt($deleted);
        self::assertIsInt($removed);
        self::assertLessThan($removed, $deleted, 'the uninstall removes the server records before the key is deleted');

        // Only the forms the plan's live run confirms (docs/TESTING.md).
        self::assertStringNotContainsString('secret_key --list', $guide);
        self::assertStringContainsString('secret_key --delete -key', self::read('docs/TESTING.md'));
    }

    /** The text of a document from $heading to the next heading of its level or higher. */
    private static function section(string $document, string $heading): string
    {
        $start = strpos($document, "\n" . $heading . "\n");
        self::assertIsInt($start, 'no section ' . $heading);
        $level = strlen((string) strstr($heading, ' ', true));
        $rest = substr($document, $start + strlen($heading) + 2);
        if (preg_match('/^#{1,' . $level . '} /m', $rest, $m, PREG_OFFSET_CAPTURE) === 1) {
            $rest = substr($rest, 0, $m[0][1]);
        }

        return $rest;
    }

    public function testTheReadmeLeadsToTheGuides(): void
    {
        $readme = self::read('README.md');
        self::assertStringContainsString('(docs/INSTALL.md)', $readme);
        self::assertStringContainsString('(docs/BILLING.md)', $readme);
    }

    public function testDocumentsNameOnlyExampleHosts(): void
    {
        foreach (self::DOCUMENTS as $document) {
            $text = self::read($document);
            self::assertDoesNotMatchRegularExpression('/noiz/i', $text, $document . ' names the author\'s company');

            // Every host name of a real top-level domain is a documentation page.
            preg_match_all(
                '/\b(?:[a-z0-9-]+\.)+(?:com|net|org|io|co|za|de|ie|uk|eu|info|biz|dev|app|cloud|host|online|site)\b/i',
                $text,
                $m
            );
            foreach (array_unique($m[0]) as $host) {
                self::assertContains(strtolower($host), self::ALLOWED_HOSTS, $document . ' names the host ' . $host);
            }
            // Addresses are documentation ranges (RFC 5737) only.
            preg_match_all('/\b\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}\b/', $text, $ips);
            foreach ($ips[0] as $ip) {
                self::assertMatchesRegularExpression('/^(192\.0\.2|198\.51\.100|203\.0\.113)\./', $ip, $document . ' names the address ' . $ip);
            }
        }
    }

    /**
     * The one sentence of BILLING.md that may name tax: it tells the
     * administrator how a storage line follows the add-on's own taxed flag.
     */
    private const BILLING_TAX_SENTENCE = 'Each storage line is added as taxable or not exactly as the add-on\'s own line on that invoice is.';

    public function testExampleInvoicesCarryNoTaxWording(): void
    {
        foreach (self::DOCUMENTS as $document) {
            $text = self::read($document);
            self::assertDoesNotMatchRegularExpression('/\bVAT\b/', $text, $document . ' mentions VAT');

            $inBlock = false;
            foreach (explode("\n", $text) as $number => $line) {
                if (str_starts_with(ltrim($line), '```')) {
                    $inBlock = !$inBlock;
                    continue;
                }
                // Tables, code blocks, indented lines, and prose that sets
                // out what an invoice carries or totals.
                $example = $inBlock
                    || str_starts_with(ltrim($line), '|')
                    || str_starts_with($line, '    ')
                    || preg_match('/carries:|\bTotal\b/', $line) === 1;
                if ($example) {
                    self::assertDoesNotMatchRegularExpression(
                        '/\btax/i',
                        $line,
                        sprintf('%s line %d: an example carries tax wording', $document, $number + 1)
                    );
                }
            }
        }
    }

    public function testTheBillingGuideNamesTaxOnlyInItsOneSentenceAboutTheTaxedFlag(): void
    {
        // Every worked example in BILLING.md is an invoice a client reads,
        // most of them written as prose, so the whole guide is held to it.
        $guide = self::read('docs/BILLING.md');
        self::assertSame(1, substr_count($guide, self::BILLING_TAX_SENTENCE), 'docs/BILLING.md lost its sentence about the taxed flag');
        $rest = str_replace(self::BILLING_TAX_SENTENCE, '', $guide);
        self::assertDoesNotMatchRegularExpression('/\btax/i', $rest, 'docs/BILLING.md carries tax wording outside its sentence about the taxed flag');
    }

    public function testEveryInvoiceLineQuotedInTheGuidesIsOneTheModuleWrites(): void
    {
        // The lines the module writes for the guide's own example inputs,
        // in the date format the guide states (DD/MM/YYYY).
        $text = new ClientText(DateFormat::of('DD/MM/YYYY'));
        $written = [
            'advance' => $text->advance('example.test', 200, '2026-12-03', '2027-01-02'),
            'top-up' => $text->additional('example.test', 100, '2026-11-03', '2026-12-02'),
            'final' => $text->final('example.test', 100, '2027-07-26'),
            'recovery' => $text->recovery('old.example.test'),
        ];

        $guide = self::read('docs/BILLING.md');
        preg_match_all('/`(Email archiv[^`]+)`/', $guide, $m);
        self::assertNotSame([], $m[1], 'docs/BILLING.md quotes no invoice line');
        foreach ($m[1] as $line) {
            self::assertContains($line, $written, 'docs/BILLING.md quotes a line the module does not write: ' . $line);
        }
        foreach ($written as $kind => $line) {
            self::assertContains($line, $m[1], 'docs/BILLING.md does not quote the ' . $kind . ' line the module writes');
        }

        // INSTALL.md quotes the recovery line with a placeholder domain.
        $install = self::read('docs/INSTALL.md');
        preg_match_all('/`(Email archiv[^`]+)`/', $install, $i);
        self::assertNotSame([], $i[1], 'docs/INSTALL.md quotes no invoice line');
        foreach ($i[1] as $line) {
            self::assertSame(
                $text->recovery('example.test'),
                str_replace('<domain>', 'example.test', $line),
                'docs/INSTALL.md quotes a line the module does not write: ' . $line
            );
        }
    }
}
