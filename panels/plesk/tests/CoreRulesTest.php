<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use Noiz\Relical\BackupJobRules;
use Noiz\Relical\ConfigWriter;
use Noiz\Relical\CoreRules;
use PHPUnit\Framework\TestCase;

/**
 * Runs the shared accept/refuse cases in fixtures/core-rules.json, which the
 * core's inventory tests are meant to read as well.
 */
final class CoreRulesTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function fixture(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/core-rules.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: bool}> */
    public static function cases(): iterable
    {
        $fixture = self::fixture();
        foreach (['subscription_names', 'sys_users', 'databases'] as $kind) {
            foreach (['accept' => true, 'refuse' => false] as $key => $want) {
                foreach ($fixture[$kind][$key] as $value) {
                    yield sprintf('%s %s %s', $kind, $key, json_encode($value)) => [$kind, $value, $want];
                }
            }
        }
    }

    /** @dataProvider cases */
    public function testSharedCases(string $kind, string $value, bool $want): void
    {
        $got = match ($kind) {
            'subscription_names' => CoreRules::validDomain($value),
            'sys_users' => CoreRules::validSysUser($value),
            'databases' => CoreRules::validDatabase($value),
        };

        self::assertSame($want, $got);
    }

    public function testSharedHomes(): void
    {
        $homes = self::fixture()['homes'];
        foreach (['accept' => true, 'refuse' => false] as $key => $want) {
            foreach ($homes[$key] as $case) {
                $got = CoreRules::cleanAbs($case['home']) && CoreRules::webspaceOf($case['home'], $case['name'], $homes['files_roots']);
                self::assertSame($want, $got, $case['home']);
            }
        }
    }

    /** @return iterable<string, array{0: string, 1: string, 2: bool}> */
    public static function archiveCases(): iterable
    {
        $fixture = self::fixture();
        foreach (['domain_guids', 'panel_ids', 'owner_logins'] as $kind) {
            self::assertNotEmpty($fixture[$kind]['accept'], $kind);
            self::assertNotEmpty($fixture[$kind]['refuse'], $kind);
            foreach (['accept' => true, 'refuse' => false] as $key => $want) {
                foreach ($fixture[$kind][$key] as $value) {
                    yield sprintf('%s %s %s', $kind, $key, json_encode($value)) => [$kind, $value, $want];
                }
            }
        }
    }

    /**
     * The archive rules of 4.2 the inventory applies before the core
     * does: a domain GUID, a panel id and an owner's login.
     *
     * @dataProvider archiveCases
     */
    public function testSharedArchiveCases(string $kind, string $value, bool $want): void
    {
        $got = match ($kind) {
            'domain_guids' => CoreRules::validGuid($value),
            'panel_ids' => CoreRules::validPanelId($value),
            'owner_logins' => CoreRules::validLogin($value),
        };

        self::assertSame($want, $got);
    }

    public function testAnArchivedDomainIsOneOfTheMailDomains(): void
    {
        $case = self::fixture()['archive_domain_names'];
        foreach ($case['accept'] as $name) {
            self::assertTrue(CoreRules::archiveDomainName($name, $case['mail_domains']), $name);
        }
        foreach ($case['refuse'] as $name) {
            self::assertFalse(CoreRules::archiveDomainName($name, $case['mail_domains']), $name);
        }
    }

    public function testRulesMatchTheCoreSource(): void
    {
        $core = dirname(__DIR__, 3) . '/core/internal/inventory/inventory.go';
        if (!is_file($core)) {
            self::markTestSkipped('the core source is not beside the extension');
        }
        $source = (string) file_get_contents($core);

        self::assertSame(1, preg_match('/dbNameRE\s*=\s*regexp\.MustCompile\(`([^`]*)`\)/', $source, $m));
        self::assertSame('/' . $m[1] . '/D', CoreRules::DB_NAME);
        foreach (['panelIDRE' => CoreRules::PANEL_ID, 'loginRE' => CoreRules::LOGIN] as $name => $mirror) {
            self::assertSame(1, preg_match('/' . $name . '\s*=\s*regexp\.MustCompile\(`([^`]*)`\)/', $source, $m), $name);
            self::assertSame('/' . $m[1] . '/D', $mirror, $name);
        }
        // The GUID rule is the config's (config.GUIDPattern), which the
        // inventory's ValidGUID and a job's covers and except share.
        $jobs = (string) file_get_contents(dirname(__DIR__, 3) . '/core/internal/config/jobs.go');
        self::assertSame(1, preg_match('/GUIDPattern\s*=\s*`([^`]*)`/', $jobs, $m), 'GUIDPattern');
        self::assertSame('/' . $m[1] . '/D', CoreRules::GUID, 'GUIDPattern');
        self::assertStringContainsString('return config.ValidGUID(g)', $source);
        self::assertSame(1, preg_match('/OwnerTypes\s*=\s*\[\]string\{([^}]*)\}/', $source, $m), 'OwnerTypes');
        preg_match_all('/"([^"]*)"/', $m[1], $words);
        self::assertSame($words[1], CoreRules::OWNER_TYPES);
        // The archived domain's name is checked against mail_domains.
        self::assertStringContainsString('is not one of this subscription\'s mail_domains', $source);

        self::assertSame(1, preg_match('/var reservedDatabases = map\[string\]bool\{(.*?)\n\}/s', $source, $m));
        preg_match_all('/"([^"]*)"/', $m[1], $words);
        self::assertEqualsCanonicalizing($words[1], CoreRules::RESERVED_DB);
        self::assertStringContainsString('strings.HasPrefix(n, "' . CoreRules::RESERVED_DB_PREFIX . '")', $source);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: bool}> */
    public static function configCases(): iterable
    {
        $fixture = self::fixture();
        foreach (['sftp_hosts', 'sftp_users', 'repository_paths', 'escrow_recipients'] as $kind) {
            self::assertNotEmpty($fixture[$kind]['accept'], $kind);
            self::assertNotEmpty($fixture[$kind]['refuse'], $kind);
            foreach (['accept' => true, 'refuse' => false] as $key => $want) {
                foreach ($fixture[$kind][$key] as $value) {
                    yield sprintf('%s %s %s', $kind, $key, json_encode($value)) => [$kind, $value, $want];
                }
            }
        }
    }

    /**
     * The config rules of 4.1: the host and the escrow recipients exactly as
     * the core, the path exactly as the core for the repository the
     * extension renders, and the user at least as strict as the core.
     *
     * @dataProvider configCases
     */
    public function testSharedConfigCases(string $kind, string $value, bool $want): void
    {
        $accepts = static function (callable $check) use ($value): bool {
            try {
                $check($value);

                return true;
            } catch (\InvalidArgumentException $e) {
                return false;
            }
        };
        switch ($kind) {
            case 'sftp_hosts':
                self::assertSame($want, CoreRules::validSftpHost($value));
                self::assertSame($want, $accepts(static fn (string $v) => ConfigWriter::host($v)), 'ConfigWriter::host()');
                break;
            case 'sftp_users':
                self::assertSame($want, CoreRules::validSftpUser($value));
                $writer = $accepts(static fn (string $v) => ConfigWriter::user($v));
                if ($want) {
                    // Stricter is allowed: ConfigWriter::user() refuses ".".
                    self::assertSame(!str_contains($value, '.'), $writer, 'ConfigWriter::user()');
                } else {
                    self::assertFalse($writer, 'ConfigWriter::user() accepts what the core refuses');
                }
                break;
            case 'repository_paths':
                self::assertSame($want, $accepts(static fn (string $v) => ConfigWriter::path($v)), 'ConfigWriter::path()');
                break;
            case 'escrow_recipients':
                self::assertSame($want, CoreRules::validAgeRecipient($value));
                self::assertSame($want, $accepts(static fn (string $v) => ConfigWriter::escrowRecipients([$v])), 'ConfigWriter::escrowRecipients()');
                break;
        }
    }

    public function testSftpRulesMatchTheCoreSource(): void
    {
        $core = dirname(__DIR__, 3) . '/core/internal/config/config.go';
        self::assertFileExists($core);
        $source = (string) file_get_contents($core);
        foreach (['sftpHostRE' => CoreRules::SFTP_HOST, 'sftpUserRE' => CoreRules::SFTP_USER] as $name => $mirror) {
            self::assertSame(1, preg_match('/' . $name . '\s*=\s*regexp\.MustCompile\(`([^`]*)`\)/', $source, $m), $name);
            self::assertSame('/' . $m[1] . '/D', $mirror, $name);
        }
        self::assertSame(1, preg_match('/const MaxEscrowRecipients = (\d+)/', $source, $m));
        self::assertSame((int) $m[1], CoreRules::MAX_ESCROW_RECIPIENTS);
        self::assertSame(1, preg_match('/var reservedComponents = \[\]string\{([^}]*)\}/', $source, $m));
        preg_match_all('/"([^"]*)"/', $m[1], $words);
        self::assertSame($words[1], CoreRules::RESERVED_COMPONENTS);
    }

    public function testSysUserIsAtMostAsLenientAsTheCore(): void
    {
        $core = dirname(__DIR__, 3) . '/core/internal/inventory/inventory.go';
        if (!is_file($core)) {
            self::markTestSkipped('the core source is not beside the extension');
        }
        self::assertSame(1, preg_match('/sysUserRE\s*=\s*regexp\.MustCompile\(`([^`]*)`\)/', (string) file_get_contents($core), $m));
        $coreRe = '/' . $m[1] . '/D';
        // Everything the extension accepts, the core must accept too. Until
        // the core's "." change is merged, "john.smith" is the one expected
        // difference.
        foreach (self::fixture()['sys_users']['accept'] as $user) {
            if (str_contains($user, '.') && preg_match($coreRe, $user) !== 1) {
                continue;
            }
            self::assertSame(1, preg_match($coreRe, $user), $user);
        }
    }

    /**
     * The sftp_args the extension renders are among those the core's
     * config.Validate and destination.Build accept (the core reads the
     * same fixture section in TestSharedSftpArgs).
     */
    public function testRenderedSftpArgsAreAcceptedByTheCore(): void
    {
        self::assertContains(ConfigWriter::sftpArgs(23), self::fixture()['sftp_args']['accept']);
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function keepCases(): iterable
    {
        $keep = self::fixture()['keep'];
        self::assertNotEmpty($keep['accept']);
        self::assertNotEmpty($keep['refuse']);
        foreach (['accept' => true, 'refuse' => false] as $key => $want) {
            foreach ($keep[$key] as $case) {
                yield sprintf('keep %s %s', $key, json_encode($case)) => [$case, $want];
            }
        }
    }

    /**
     * A job's Keep: the extension's rules take and refuse exactly what the
     * core's jobKeep does (the core reads the same section of the fixture).
     * A record file is the strict reading of the two: a Keep the core
     * refuses must not reach a record.
     *
     * @dataProvider keepCases
     * @param array<string, mixed> $keep
     */
    public function testSharedKeepCases(array $keep, bool $want): void
    {
        $record = BackupJobRules::create(
            'j1',
            BackupJobRules::values(BackupJobStoreTest::FORM, ['d1']),
            'admin',
            '2026-11-13T09:00:00Z'
        );
        // The record file as the extension writes it: `yearly` only above
        // 0 (a record that writes `yearly` 0 fails the read).
        $record['keep'] = ($keep['yearly'] ?? null) === 0 ? array_diff_key($keep, ['yearly' => 0]) : $keep;
        $file = json_encode(array_diff_key($record, ['whole_subscription' => true]), JSON_THROW_ON_ERROR);
        $read = true;
        try {
            BackupJobRules::decode($file, 'j1');
        } catch (\InvalidArgumentException $e) {
            $read = false;
        }
        self::assertSame($want, $read, 'the record file');

        if (($keep['everything'] ?? false) === true) {
            // Keep everything stores every count as 0, so a count above 0
            // beside it is refused in the record, not at Save.
            return;
        }
        $errors = BackupJobRules::errors(['keep' => $keep] + BackupJobStoreTest::FORM, ['d1']);
        self::assertSame($want, !array_key_exists('keep', $errors), 'refused at Save');
    }
}
