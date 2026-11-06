<?php

declare(strict_types=1);

namespace Noiz\Relical\Tests;

use InvalidArgumentException;
use Noiz\Relical\ConfigWriter;
use Noiz\Relical\Paths;
use PHPUnit\Framework\TestCase;

final class ConfigWriterTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function input(array $override = []): array
    {
        return array_merge([
            'sftp_host' => 'u000000-sub1.your-storagebox.example',
            'sftp_port' => 23,
            'sftp_user' => 'u000000-sub1',
            'sftp_path' => 'relical',
            'retention' => ['daily' => 14, 'weekly' => 8, 'monthly' => 12],
            'backup_time' => '02:30',
            'limit_upload_kib' => 20480,
        ], $override);
    }

    private static function render(array $override = []): array
    {
        return ConfigWriter::render(self::input($override), 'plesk.example.test');
    }

    public function testRendersTheVersion2Configuration(): void
    {
        $config = self::render();

        self::assertSame(2, $config['version']);
        self::assertSame('plesk.example.test', $config['server_id']);
        self::assertSame('/usr/local/lib/relical/restic', $config['restic_bin']);
        self::assertSame('/var/lib/relical', $config['state_dir']);
        self::assertSame('/etc/relical/keys', $config['keys_dir']);
        self::assertSame('INBOX.', $config['mail_folder_prefix']);
        self::assertSame(['defaults_file' => '/etc/relical/mysql.cnf'], $config['mysql']);
        self::assertSame(
            Paths::inventoryCommand(),
            $config['inventory_command']
        );
        self::assertSame('storagebox', $config['default_destination']);
        self::assertSame(['daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0], $config['retention']);
        self::assertSame(20480, $config['limit_upload_kib']);
        self::assertTrue($config['low_priority']);
        self::assertArrayNotHasKey('subscriptions', $config, 'the inventory comes from inventory_command only');

        $destination = $config['destinations']['storagebox'];
        self::assertSame('sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/{subscription}', $destination['repository']);
        self::assertSame('local', $destination['prune']);
    }

    public function testRepositoryHasSubscriptionPlaceholderOnceAndNoDomain(): void
    {
        $json = ConfigWriter::toJson(self::render(['sftp_path' => '/home/relical/']));

        self::assertSame(1, substr_count($json, '{subscription}'));
        self::assertStringNotContainsString('{domain}"', str_replace('/var/qmail/mailnames/{domain}/{mailbox}', '', $json));
        self::assertStringContainsString('"repository": "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:/home/relical/{subscription}"', $json);
        self::assertStringContainsString('"env": {}', $json, 'env encodes as an object, not a list');
    }

    public function testSftpArgsPinTheHostKey(): void
    {
        self::assertSame(
            '-F /dev/null -p 2222 -i /etc/relical/ssh/id_ed25519 -o IdentitiesOnly=yes -o UserKnownHostsFile=/etc/relical/ssh/known_hosts -o StrictHostKeyChecking=yes'
            . ' -o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o BatchMode=yes',
            self::render(['sftp_port' => 2222])['destinations']['storagebox']['sftp_args']
        );
    }

    /**
     * The contract's config fixture is a whole rendered 0.3.0 config; the
     * core's contract test loads the same file through config.Load, so
     * what the extension writes is what the core accepts.
     */
    public function testRendersTheContractConfigFixture(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/config.json'), true, 32, JSON_THROW_ON_ERROR);
        $config = ConfigWriter::render(self::input([
            'limit_upload_kib' => 0,
            'retention' => ['daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0],
            'archive_hold_days' => 365,
            'archive_auto_purge' => false,
            'escrow_recipients' => $fixture['escrow']['recipients'],
        ]), 'host.example.test');

        self::assertSame($fixture, json_decode(ConfigWriter::toJson($config), true, 32, JSON_THROW_ON_ERROR));
    }

    public function testTheArchiveRepositorySitsBelowTheBackupBase(): void
    {
        $destination = self::render(['sftp_path' => '/home/relical/'])['destinations']['storagebox'];

        self::assertSame('sftp:u000000-sub1@u000000-sub1.your-storagebox.example:/home/relical/{subscription}', $destination['repository']);
        self::assertSame('sftp:u000000-sub1@u000000-sub1.your-storagebox.example:/home/relical/_archive/{archive}', $destination['archive_repository']);
        self::assertSame('provider', $destination['owner']);
    }

    public function testArchiveAndEscrowTakeTheirDefaultsWhenNotGiven(): void
    {
        $config = self::render();

        self::assertSame(['daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 0], $config['retention']);
        self::assertSame('/var/qmail/mailnames/.relical-archive', $config['archive']['stage_dir']);
        self::assertSame(365, $config['archive']['hold_days']);
        self::assertFalse($config['archive']['auto_purge']);
        self::assertSame(['recipients' => [], 'destination' => '', 'keep_daily' => 30, 'keep_monthly' => 12], $config['escrow']);
        self::assertStringContainsString('"recipients": []', ConfigWriter::toJson($config), 'recipients encode as a list');
    }

    public function testRendersTheAdministratorsArchiveAndEscrowSettings(): void
    {
        $recipients = ['age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqs3290gq'];
        $config = self::render([
            'retention' => ['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 40],
            'archive_hold_days' => 3650,
            'archive_auto_purge' => true,
            'escrow_recipients' => $recipients,
        ]);

        self::assertSame(['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 40], $config['retention']);
        self::assertSame(3650, $config['archive']['hold_days']);
        self::assertTrue($config['archive']['auto_purge']);
        self::assertSame($recipients, $config['escrow']['recipients']);
        self::assertSame(30, self::render(['archive_hold_days' => 30])['archive']['hold_days']);
    }

    public function testConfigurationHoldsNoSecrets(): void
    {
        $json = ConfigWriter::toJson(self::render());

        self::assertStringNotContainsStringIgnoringCase('password', $json);
        self::assertStringNotContainsString('.psa.shadow', $json);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function badInputs(): iterable
    {
        yield 'host with upper case' => [['sftp_host' => 'Box.example.test']];
        yield 'host with a space' => [['sftp_host' => 'box.example.test -oProxyCommand=x']];
        yield 'host starting with a dash' => [['sftp_host' => '-oProxyCommand=x']];
        yield 'empty host' => [['sftp_host' => '']];
        yield 'host with @' => [['sftp_host' => 'a@b.example.test']];
        yield 'user with @' => [['sftp_user' => 'u0@x']];
        yield 'user with upper case' => [['sftp_user' => 'U000000']];
        yield 'user starting with a dash' => [['sftp_user' => '-u']];
        yield 'empty user' => [['sftp_user' => '']];
        yield 'path with ..' => [['sftp_path' => 'relical/../etc']];
        yield 'path that is ..' => [['sftp_path' => '..']];
        yield 'path with a space' => [['sftp_path' => 'my backups']];
        yield 'path with a brace' => [['sftp_path' => 'x/{subscription}']];
        yield 'path with a colon' => [['sftp_path' => 'a:b']];
        yield 'empty path' => [['sftp_path' => '']];
        yield 'port 0' => [['sftp_port' => 0]];
        yield 'port 65536' => [['sftp_port' => 65536]];
        yield 'port as a string' => [['sftp_port' => '23']];
        yield 'port -1 (unparseable setting)' => [['sftp_port' => -1]];
        yield 'retention keeps nothing' => [['retention' => ['daily' => 0, 'weekly' => 0, 'monthly' => 0]]];
        yield 'retention negative' => [['retention' => ['daily' => -1, 'weekly' => 8, 'monthly' => 12]]];
        yield 'retention missing' => [['retention' => null]];
        yield 'backup time 24:00' => [['backup_time' => '24:00']];
        yield 'backup time free text' => [['backup_time' => 'tonight']];
        yield 'upload limit negative' => [['limit_upload_kib' => -1]];
        // The core's sftp host rule (4.1), which 0.2.1 did not mirror.
        yield 'host with a trailing dot' => [['sftp_host' => 'box.example.test.']];
        yield 'host with a label ending in -' => [['sftp_host' => 'box-.example.test']];
        yield 'host with an inner label ending in -' => [['sftp_host' => 'box.example-.test']];
        yield 'host with an underscore' => [['sftp_host' => 'box_1.example.test']];
        // The core's repository path rule (4.1).
        yield 'path with an _archive component' => [['sftp_path' => 'relical/_archive']];
        yield 'path that is _archive' => [['sftp_path' => '_archive']];
        yield 'path with an _escrow component' => [['sftp_path' => '_escrow/x']];
        yield 'path with an empty component' => [['sftp_path' => 'a//b']];
        yield 'path with a . component' => [['sftp_path' => 'a/./b']];
        yield 'path that is .' => [['sftp_path' => '.']];
        yield 'path that is /' => [['sftp_path' => '/']];
        yield 'retention last negative' => [['retention' => ['daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => -1]]];
        yield 'retention last too high' => [['retention' => ['daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => 10001]]];
        yield 'retention last as a string' => [['retention' => ['daily' => 14, 'weekly' => 8, 'monthly' => 12, 'last' => '5']]];
        yield 'retention keeps nothing with last 0' => [['retention' => ['daily' => 0, 'weekly' => 0, 'monthly' => 0, 'last' => 0]]];
        yield 'hold days below 30' => [['archive_hold_days' => 29]];
        yield 'hold days above 3650' => [['archive_hold_days' => 3651]];
        yield 'hold days as a string' => [['archive_hold_days' => '365']];
        yield 'auto purge as a string' => [['archive_auto_purge' => '1']];
        yield 'escrow recipients not a list' => [['escrow_recipients' => 'age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqs3290gq']];
        yield 'escrow recipient with a bad checksum' => [['escrow_recipients' => ['age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqs3290gp']]];
        yield 'escrow recipient that is a secret key' => [['escrow_recipients' => ['AGE-SECRET-KEY-1QYQSZQGPQYQSZQGPQYQSZQGPQYQSZQGPQYQSZQGPQYQSZQGPQYQSZQGPQY']]];
        yield 'escrow recipient twice' => [['escrow_recipients' => ['age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqs3290gq', 'age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqs3290gq']]];
        yield 'eleven escrow recipients' => [['escrow_recipients' => array_fill(0, 11, 'age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqs3290gq')]];
    }

    /**
     * @dataProvider badInputs
     * @param array<string, mixed> $override
     */
    public function testRefusesBadValues(array $override): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::render($override);
    }

    public function testPortBoundsAreAccepted(): void
    {
        self::assertStringStartsWith('-F /dev/null -p 1 ', self::render(['sftp_port' => 1])['destinations']['storagebox']['sftp_args']);
        self::assertStringStartsWith('-F /dev/null -p 65535 ', self::render(['sftp_port' => 65535])['destinations']['storagebox']['sftp_args']);
    }

    public function testTheHostRuleIsTheCoresAndKeepsAPlainAddress(): void
    {
        foreach (['a', 'localhost', '192.0.2.10', 'xn--bcher-kva.example.test', 'u000000-sub1.your-storagebox.example'] as $host) {
            self::assertSame($host, ConfigWriter::host($host));
        }
        foreach (['box.example.test.', 'box-.example.test', '-box.example.test', 'box..example.test'] as $host) {
            try {
                ConfigWriter::host($host);
                self::fail($host . ' was accepted');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('host', $e->getMessage());
            }
        }
    }

    public function testRefusesABadServerName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ConfigWriter::render(self::input(), 'bad host name');
    }

    public function testMysqlOptionFileQuotesThePassword(): void
    {
        self::assertSame(
            "[client]\nuser=admin\npassword=\"a#b;c\\\"d\\\\e f\"\n",
            ConfigWriter::mysqlOptionFile('a#b;c"d\\e f')
        );
    }

    public function testMysqlOptionFileRefusesNewlinesAndEmpty(): void
    {
        foreach (["s3cr3tV4lue\nmore", ''] as $bad) {
            try {
                ConfigWriter::mysqlOptionFile($bad);
                self::fail('accepted ' . json_encode($bad));
            } catch (InvalidArgumentException $e) {
                self::assertStringNotContainsString('s3cr3tV4lue', $e->getMessage(), 'the message never repeats the password');
            }
        }
    }
}
