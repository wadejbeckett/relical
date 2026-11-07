<?php

// SPDX-License-Identifier: GPL-3.0-or-later

declare(strict_types=1);

namespace Relical\Whmcs\Tests\Module;

use Relical\Whmcs\Tests\Stubs\HookRegistry;
use WHMCS\Module\Server\Relical\Admin\AddonView;
use WHMCS\Module\Server\Relical\Support\Settings;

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
                $example = $inBlock || str_starts_with(ltrim($line), '|') || str_starts_with($line, '    ');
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

    public function testEveryInvoiceLineQuotedInTheBillingGuideIsOneTheModuleWrites(): void
    {
        $guide = self::read('docs/BILLING.md');
        preg_match_all('/`(Email archiv[^`]+)`/', $guide, $m);
        self::assertNotSame([], $m[1], 'docs/BILLING.md quotes no invoice line');
        $patterns = [
            '/^Email archiving storage for [a-z0-9.-]+\.test: \d+ GB, \d\d\/\d\d\/\d{4} - \d\d\/\d\d\/\d{4}$/',
            '/^Email archiving storage for [a-z0-9.-]+\.test: additional \d+ GB used, \d\d\/\d\d\/\d{4} - \d\d\/\d\d\/\d{4}$/',
            '/^Email archiving storage for [a-z0-9.-]+\.test: additional \d+ GB used to \d\d\/\d\d\/\d{4}$/',
            '/^Email archive recovery for [a-z0-9.-]+\.test$/',
        ];
        foreach ($m[1] as $line) {
            $matched = false;
            foreach ($patterns as $pattern) {
                $matched = $matched || preg_match($pattern, $line) === 1;
            }
            self::assertTrue($matched, 'docs/BILLING.md quotes a line the module does not write: ' . $line);
        }
    }
}
